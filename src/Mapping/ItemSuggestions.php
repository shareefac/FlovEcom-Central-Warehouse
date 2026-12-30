<?php

declare(strict_types=1);

namespace CW\Mapping;

use CW\Db;
use CW\Matching\Form;
use CW\Matching\Gtin;
use CW\Matching\Normalizer;
use CW\Matching\Text;

/**
 * Which warehouse items a store's new variant may be (tracker CW-1138; docs/decisions.md SX1-SX8): read only, for the store's
 * Existing item box (GET /v1/item-suggestions) and for the store choice job's last look before it makes an item (StoreChoices,
 * outcome same_features).
 *
 * The new variant is described as the store knows it at Add product (its product name, its own option text, the brand, the
 * option names and values, its barcodes): card() reads it as the matching reads a listing (Normalizer, then
 * DecisionService::cardFrom), so it compares with the items' own identity cards (sku.brand, flavour, strength_mg, volume_ml,
 * form, nic_type, line, puffs, pack_units).
 *
 * The order of the suggestions (at most MAX, items not joined into another; one found through a joined item counts as the item
 * it is now):
 *   barcode       a barcode of the variant (any form one scan may take, Gtin::forms) on an item, or on a store variant linked to
 *                 one (the indexes of sku_barcode and listing_profile.barcodes; never a scan);
 *   same_details  the same brand family, flavour, strength, size and kind (sameDetails(): strict, every known field agrees), and names that
 *                 say the same product (SameItem, CW-1333 SX9: `same`);
 *   similar_name  first the items whose name is the variant's in other words (named(): SameItem `same`, and nothing known says otherwise: "Drag S" is not
 *                 "Drag X"), then those with the same details whose names are nearly the same (SameItem `near`: a word, a size or an ohm on one side
 *                 only), then those with most of the name's words in the item's name (a Dice score of the words, at least MIN_SIMILAR).
 * An item whose name proves another product (SameItem `other`: 1.2ohm | 0.8ohm, "Finebar" | "Liora") is not a same-details item at all.
 * `strong`: the first one is a barcode or the same details (the store then shows "CW already has this").
 *
 * The job has one more look before it makes an item (sameNameItems(), SX9): an item whose name says the same product though its card leaves out,
 * or reads differently, what sameDetails() needs.
 */
final class ItemSuggestions
{
    public const MAX = 5;
    public const WHY = ['code', 'barcode', 'same_details', 'similar_name'];
    /** The candidates a same-details look reads (the kind, strength, brand and a flavour word narrow it to a handful in practice). */
    private const DETAIL_POOL = 500;
    /** The most words of a name a look by name asks for (the longest; the names are then compared whole). */
    private const LOOK_WORDS = 12;
    /** The best name matches the database finds (by words found) before they are scored here. */
    private const NAME_POOL = 80;
    /** The fewest words a name candidate shares, and the lowest score shown. */
    private const NAME_WORDS = 6;
    private const MIN_SIMILAR = 0.5;
    /** Words that say nothing about which item it is (beyond Normalizer::STOPWORDS). */
    /** Normalizer::brandTokens()'s one fold ("r & m", "r and m", "r n m" -> randm), as MySQL's ICU REGEXP_REPLACE reads it. */
    private const RANDM = '\\br\\s*(and|&|n)\\s*m\\b';
    private const NAME_NOISE = ['and', 'by', 'the', 'of', 'with', 'e', 'liquid', 'eliquid', 'nic', 'salt', 'salts', 'nicotine', 'vape', 'vapes', 'new', 'uk', 'x'];

    public function __construct(private readonly Db $db)
    {
    }

    // ------------------------------------------------------------------------------------------
    // The store's question (GET /v1/item-suggestions)
    // ------------------------------------------------------------------------------------------

    /**
     * The suggestions for a new variant, and (with $code) what that CW number is.
     *
     * @param array{title?: string, option?: string, brand?: string, attrs?: list<array{name: string, value: string}>, barcodes?: list<string>} $in
     * @return array{suggestions: list<array<string, mixed>>, strong: bool, item?: ?array<string, mixed>}
     */
    public function suggest(int $channelId, array $in, ?string $code = null, int $limit = self::MAX): array
    {
        $limit = max(1, min(self::MAX, $limit));
        $out = [];
        if ($code !== null) {
            $out['item'] = $this->lookup($channelId, $code);
        }
        $found = [];
        foreach ($this->byBarcode($in['barcodes'] ?? []) as $id => $barcode) {
            $found[$id] ??= ['why' => 'barcode', 'barcode' => $barcode];
        }
        $hasText = trim(($in['title'] ?? '') . ($in['option'] ?? '')) !== '';
        if ($hasText && count($found) < $limit) {
            $p = self::profile($in);
            $card = self::card($p);
            // The same product first; then the similar names: one whose name is the variant's in other words before a nearly the same one, which is
            // before the rest (SX9).
            $near = [];
            foreach ($this->sameDetailsItems($p, $card) as $a) {
                if ($a['look'] === SameItem::SAME) {
                    $found[$a['id']] ??= ['why' => 'same_details'];
                } else {
                    $near[] = $a['id'];
                }
            }
            if (count($found) < $limit) {
                [$same, $rest] = $this->similarNames($p, $card, $limit + count($found) + count($near));
                foreach ([...$same, ...$near, ...$rest] as $id) {
                    $found[$id] ??= ['why' => 'similar_name'];
                }
            }
        }
        $found = array_slice($found, 0, $limit, true);
        $items = $this->items(array_keys($found), $channelId);
        $list = [];
        foreach ($found as $id => $f) {
            if (isset($items[$id])) {
                $list[] = $items[$id] + ['why' => $f['why']] + (isset($f['barcode']) ? ['barcode' => $f['barcode']] : []);
            }
        }
        return $out + ['suggestions' => $list, 'strong' => $list !== [] && in_array($list[0]['why'], ['barcode', 'same_details'], true)];
    }

    /**
     * A CW number as people type it: "CW-011468", "cw-11468", "CW 11468" or "11468" -> "CW-011468"; null when it is not one (letters,
     * more than 9 digits, CW-000000). The stores' connector reads it the same way (cw_choices_code).
     */
    public static function code(mixed $typed): ?string
    {
        if (!is_string($typed) || strlen($typed) > 40) {
            return null;
        }
        if (preg_match('/^\s*(?:cw\s*-?\s*)?0*([0-9]{1,9})\s*$/iD', $typed, $m) !== 1 || (int) $m[1] === 0) {
            return null;
        }
        return sprintf('CW-%06d', (int) $m[1]);
    }

    /**
     * The item a CW number names, as it is now (followed to the item it was joined into: `named` says the number asked), with
     * its name and free to sell for the store; null when there is no such item.
     *
     * @return array<string, mixed>|null
     */
    public function lookup(int $channelId, string $code): ?array
    {
        $id = $this->db->value('SELECT id FROM sku WHERE code = ?', [$code]);
        if ($id === null) {
            return null;
        }
        $root = $this->rootOf((int) $id);
        $item = $this->items([$root], $channelId)[$root] ?? null;
        if ($item === null) {
            return null;
        }
        return $item + ['why' => 'code'] + ($root !== (int) $id ? ['named' => $code] : []);
    }

    // ------------------------------------------------------------------------------------------
    // The variant as the matching reads it
    // ------------------------------------------------------------------------------------------

    /**
     * What the store knows of a new variant as a profile row (listing_profile's columns): the option's title is the product's
     * name and the option text, as the stores name a variant ("Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 5mg").
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function profile(array $in): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        $option = trim((string) ($in['option'] ?? ''));
        $items = [];
        foreach ($in['attrs'] ?? [] as $a) {
            $items[] = ['name' => (string) ($a['name'] ?? ''), 'value' => (string) ($a['value'] ?? ''), 'is_variable' => 1];
        }
        return ['product_title' => $title === '' ? $option : $title, 'variant_title' => $option === '' ? $title : ($title === '' ? $option : $title . ' - ' . $option),
            'brand' => trim((string) ($in['brand'] ?? '')), 'attributes' => json_encode(['items' => $items]), 'barcodes' => json_encode(array_values($in['barcodes'] ?? []))];
    }

    /**
     * A profile's identity card, read afresh (Normalizer, then DecisionService::cardFrom: the fields an item made from it would
     * get), with what the comparison needs besides: the brand family words, the line's numbers and modifiers, the name's words.
     *
     * @param array<string, mixed> $p a profile row (product_title, variant_title, brand, attributes and barcodes as JSON text)
     * @return array<string, mixed>
     */
    public static function card(array $p): array
    {
        $attrs = is_string($p['attributes'] ?? null) ? json_decode((string) $p['attributes'], true) : null;
        $attrs = is_array($attrs) ? (is_array($attrs['items'] ?? null) ? $attrs['items'] : (array_is_list($attrs) ? $attrs : [])) : [];
        $codes = is_string($p['barcodes'] ?? null) ? json_decode((string) $p['barcodes'], true) : null;
        try {
            $f = Normalizer::normalize(['site' => '', 'variant_id' => 0, 'product_title' => (string) ($p['product_title'] ?? ''),
                'variant_title' => (string) ($p['variant_title'] ?? ''), 'brand' => (string) ($p['brand'] ?? ''), 'attributes' => $attrs,
                'barcodes' => is_array($codes) ? array_values($codes) : [], 'price' => null, 'sale_price' => null, 'units_30d' => 0]);
        } catch (\Throwable) {
            $f = [];
        }
        $card = DecisionService::cardFrom($p, $f);
        $name = (string) ($card['name'] ?? '');
        return $card + [
            'family' => self::family((string) ($card['brand'] ?? ''), (string) ($card['line'] ?? '')),
            'line_numbers' => self::lineNumbers((string) ($card['line'] ?? '')),
            'modifiers' => self::modifiers((string) ($card['line'] ?? '')),
            'words' => self::words($name),
        ];
    }

    // ------------------------------------------------------------------------------------------
    // The same details (also StoreChoices' look before it makes an item)
    // ------------------------------------------------------------------------------------------

    /**
     * Items (not joined into another) with the same details as the variant (sameDetails()) whose names do not prove another product
     * (SameItem, SX9): the same product (`same`) first, then the nearly same ones (`near`), the closest name first in each (hits()).
     * Reads only items of the same strength and kind that hold its longest flavour word: one pass over the items' cards.
     *
     * @param array<string, mixed> $p the variant's profile row (product_title, variant_title, brand, attributes as JSON text)
     * @param array<string, mixed> $card card($p)
     * @return list<array{id: int, code: string, name: string, look: string, diff: array<string, mixed>}>
     */
    public function sameDetailsItems(array $p, array $card): array
    {
        $flavour = self::flavourSet($card['flavour'] ?? null);
        $class = Form::classOf(is_string($card['form'] ?? null) ? $card['form'] : null);
        if ($flavour === [] || $class === null || $card['family'] === []) {
            return [];
        }
        $forms = array_keys(array_filter(Form::CLASS_OF, static fn (string $c): bool => $c === $class));
        // One pass over the items' cards, narrowed in the database to the same kind and strength, a brand family word in the brand or
        // the range, and a flavour word (a stem: "raspberr" finds raspberry and raspberries); sameDetails() then compares it all.
        $like = static fn (string $w): string => '%' . self::like($w) . '%';
        $fam = array_slice($card['family'], 0, 8);
        $flav = array_slice($flavour, 0, 6);
        $sql = 'SELECT id, code, name, brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units FROM sku '
            . 'WHERE merged_into_sku_id IS NULL AND form IN (' . implode(',', array_fill(0, count($forms), '?')) . ') '
            // the brand as Normalizer::brandTokens() reads it ("R&M" / "R and M" is "randm"), so this narrows exactly as sameDetails() compares
            . 'AND (' . implode(' OR ', array_fill(0, count($fam), "REGEXP_REPLACE(LOWER(COALESCE(brand, '')), ?, 'randm') LIKE ? OR line LIKE ?")) . ') '
            . 'AND (' . implode(' OR ', array_fill(0, count($flav), 'flavour LIKE ?')) . ') AND ';
        $params = $forms;
        foreach ($fam as $w) {
            array_push($params, self::RANDM, $like($w), $like($w));
        }
        foreach ($flav as $w) {
            $params[] = $like(substr($w, 0, max(4, strlen($w) - 2)));
        }
        if ($card['strength_mg'] === null) {
            $sql .= 'strength_mg IS NULL';
        } else {
            $sql .= 'strength_mg = ?';
            $params[] = number_format((float) $card['strength_mg'], 2, '.', '');
        }
        return self::hits($p, $card, $this->db->all($sql . ' ORDER BY id LIMIT ' . self::DETAIL_POOL, $params));
    }

    /**
     * Items (not joined into another) whose NAME is the variant's, written another way (SameItem: `same`), and of which nothing known says
     * another product (differs()): what sameDetailsItems() cannot find because a card leaves something out or reads it differently (no card at
     * all, a strength only one side knows, a range word taken for a flavour). The closest name first. One pass over the items' names: those that
     * hold every telling word of the variant's name, there or on their card (brand, range, flavour), the nearest in length first.
     *
     * @param array<string, mixed> $p the variant's profile row (product_title, variant_title, brand, attributes as JSON text)
     * @param array<string, mixed> $card card($p)
     * @return list<array{id: int, code: string, name: string}>
     */
    public function sameNameItems(array $p, array $card): array
    {
        $words = self::lookWords($p, $card);
        if ($words === []) {
            return [];
        }
        return self::named($p, $card, $this->db->all('SELECT id, code, name, brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units FROM sku '
            . 'WHERE merged_into_sku_id IS NULL' . str_repeat(" AND CONCAT_WS(' ', name, brand, line, flavour) LIKE ?", count($words))
            . ' ORDER BY ABS(CHAR_LENGTH(name) - ?), id LIMIT ' . self::DETAIL_POOL,
            [...array_map(static fn (string $w): string => '%' . self::like($w) . '%', $words), mb_strlen((string) $card['name'])]));
    }

    /**
     * What sameNameItems() asks an item's name and card for: the telling words of the variant's name, the longest first, each without its last
     * letters (a plural, "iced").
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $card card($p)
     * @return list<string>
     */
    public static function lookWords(array $p, array $card): array
    {
        $words = SameItem::telling(SameItem::option($p, $card));
        usort($words, static fn (string $a, string $b): int => [-mb_strlen($a), $a] <=> [-mb_strlen($b), $b]);
        return array_values(array_unique(array_map(static fn (string $w): string => mb_substr($w, 0, max(3, mb_strlen($w) - 2)), array_slice($words, 0, self::LOOK_WORDS))));
    }

    /**
     * Of these items (sku rows), those whose name is the variant's (SameItem: `same`) and of which nothing known says another product
     * (differs()): the closest name first (a Dice score of the words), then the oldest item. Pure.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $card card($p)
     * @param list<array<string, mixed>> $items id, code, name, brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units
     * @return list<array{id: int, code: string, name: string}>
     */
    public static function named(array $p, array $card, array $items): array
    {
        $option = SameItem::option($p, $card);
        $hits = [];
        foreach ($items as $s) {
            $item = SameItem::item($s);
            if (SameItem::compare($option, $item)['look'] !== SameItem::SAME || self::differs($card, $s, $option, $item) !== []) {
                continue;
            }
            $hits[] = ['order' => [-self::dice($card['words'], self::words((string) $s['name'])), (int) $s['id']],
                'hit' => ['id' => (int) $s['id'], 'code' => (string) $s['code'], 'name' => (string) $s['name']]];
        }
        usort($hits, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_column($hits, 'hit');
    }

    /**
     * What is known of a variant and of an item besides their names, where it says two products though the names may say one ("Prefilled Pods" and
     * "Prefilled Pod Kit" are one name to SameItem); [] when nothing does. Only what BOTH sides know counts:
     *   kind     the form class, by the card or else by the name (as called() names it);
     *   mg, ml, puffs, pack   the strength, size, puffs and pack, as people write them;
     *   nic      the nicotine type;
     *   flavour  nothing in common ("black jack" and "blackjack" have), or each side's has a word the other says nowhere ("cherry ice" | "peach
     *            ice"), or one side's has "tobacco" (a kind of product and a flavour) and the other says it nowhere;
     *   brand    neither brand has a word anywhere on the other side, and their ranges share none (one brand may stand in the shop's field and
     *            another in CW's: "Seriously Clear Bar Salt"); or two brands of weak words alone that the names tell apart too ("by Bar Vape" of the
     *            brand "Bar Vape Salts", "by Bar Salts" of "Bar Salts"; not "by My Salts" and "by My E Liquids", whose brand fields are the other
     *            way round);
     *   page     a model number or modifier of the variant's page ("Pro 2") that its own name leaves out and the item has nowhere.
     * An item without a card is read from its name, as a new variant is. When the two names are one but for their signs (StoreChoices::key()), what the
     * variant is known by and its own name says too is no difference: the item's name says it as well, so its card is wrong (ofItsName()).
     *
     * @param array<string, mixed> $c card()
     * @param array<string, mixed> $s an sku row
     * @param array<string, mixed> $option SameItem::option() of the variant
     * @param array<string, mixed> $item SameItem::item($s)
     * @return list<array{0: string, 1: ?string, 2: ?string}> what differs, the variant's, the item's
     */
    public static function differs(array $c, array $s, array $option, array $item): array
    {
        if (($s['form'] ?? null) === null && ($s['flavour'] ?? null) === null) {
            $read = self::card(['product_title' => (string) $s['name'], 'brand' => (string) ($s['brand'] ?? '')]);
            foreach (['strength_mg', 'nic_type', 'form', 'flavour', 'volume_ml', 'puffs', 'pack_units'] as $k) {
                $s[$k] ??= $read[$k] ?? null;
            }
        }
        $out = [];
        $kind = [self::kind($c['form'] ?? null, (string) $c['name']), self::kind($s['form'] ?? null, (string) $s['name'])];
        if ($kind[0] !== null && $kind[1] !== null && $kind[0] !== $kind[1]) {
            $out[] = ['kind', self::called($kind[0], $c['form'] ?? null, $option), self::called($kind[1], $s['form'] ?? null, $item)];
        }
        $numbers = [];
        foreach (['strength_mg' => 'mg', 'volume_ml' => 'ml', 'puffs' => 'puffs', 'pack_units' => 'pack'] as $k => $what) {
            [$a, $b] = [$c[$k] ?? null, $s[$k] ?? null];
            if ($a !== null && $b !== null && Text::num((string) $a) !== Text::num((string) $b)) {
                $out[] = [$what, SameItem::write($what, Text::num((string) $a)), SameItem::write($what, Text::num((string) $b))];
                $numbers[Text::num((string) $a)] = true;
            }
        }
        if (is_string($c['nic_type'] ?? null) && is_string($s['nic_type'] ?? null) && $c['nic_type'] !== $s['nic_type']) {
            $out[] = ['nic', $c['nic_type'], $s['nic_type']];
        }
        [$a, $b] = [self::flavourSet($c['flavour'] ?? null), self::flavourSet($s['flavour'] ?? null)];
        [$la, $lb] = [SameItem::lacks($item, $a), SameItem::lacks($option, $b)];
        // (a word that stands only in the other side's range names the page's products, not its flavour: "cherry ice" | "peach ice" of the range "cherry peach")
        if ($a !== [] && $b !== [] && ((SameItem::lacks($item, $a, false) !== [] && SameItem::lacks($option, $b, false) !== [])
            || in_array('tobacco', $la, true) || in_array('tobacco', $lb, true) || !SameItem::share((string) $c['flavour'], (string) $s['flavour']))) {
            $out[] = ['flavour', (string) $c['flavour'], (string) $s['flavour']];
        }
        if (self::twoBrands($c, $s, $option, $item)) {
            $out[] = ['brand', (string) $c['brand'], (string) $s['brand']];
        }
        // (a number just said as the puffs or the size is not said again as the page's)
        $page = array_diff_key(array_column($option['page'], 'w', 't'), $numbers);
        $page = array_intersect_key($page, array_flip(SameItem::lacks($item, array_map('strval', array_keys($page)))));
        if ($page !== []) {
            $out[] = ['page', implode(' ', array_slice($page, 0, 4)), null];
        }
        if ($out === [] || StoreChoices::key((string) $c['name']) !== StoreChoices::key((string) $s['name'])) {
            return $out;
        }
        $said = self::ofItsName($c);
        return array_values(array_filter($out, static fn (array $d): bool => !in_array($d[0], $said, true)));
    }

    /**
     * What a variant's own name, read alone, says as its card has it, of the kinds of differs(): not what only its page, its choice or its brand
     * field says ("Peach" of "Elux Nic Salt 10ml").
     *
     * @param array<string, mixed> $c card()
     * @return list<string>
     */
    private static function ofItsName(array $c): array
    {
        $name = (string) $c['name'];
        $read = self::card(['product_title' => $name, 'brand' => (string) ($c['brand'] ?? '')]);
        $num = static fn (mixed $v): ?string => $v === null ? null : Text::num((string) $v);
        $out = [];
        foreach (['strength_mg' => 'mg', 'volume_ml' => 'ml', 'puffs' => 'puffs', 'pack_units' => 'pack', 'nic_type' => 'nic'] as $k => $what) {
            if ($k === 'nic_type' ? ($read[$k] ?? null) === ($c[$k] ?? null) : $num($read[$k] ?? null) === $num($c[$k] ?? null)) {
                $out[] = $what;
            }
        }
        if (self::kind($read['form'] ?? null, $name) === self::kind($c['form'] ?? null, $name)) {
            $out[] = 'kind';
        }
        if (array_diff(self::flavourSet($c['flavour'] ?? null), array_map(Text::stem(...), Text::tokens($name))) === []) {
            $out[] = 'flavour';
        }
        return $out;
    }

    /** Whether a variant's and an item's brands are two (differs(): brand). */
    private static function twoBrands(array $c, array $s, array $option, array $item): bool
    {
        [$a, $b] = [(string) ($c['brand'] ?? ''), (string) ($s['brand'] ?? '')];
        if ($a === '' || $b === '') {
            return false;
        }
        [$fa, $fb] = [self::family($a, ''), self::family($b, '')];
        if ($fa !== [] && $fb !== []) {
            // (a range word that is a flavour's says nothing: "Blue Raspberry" stands as the range of many cards)
            $range = array_intersect(self::family('', (string) ($c['line'] ?? '')), self::family('', (string) ($s['line'] ?? '')));
            $flavours = array_merge(self::flavourSet($c['flavour'] ?? null), self::flavourSet($s['flavour'] ?? null));
            return SameItem::lacks($item, $fa) === $fa && SameItem::lacks($option, $fb) === $fb
                && array_filter($range, static fn (string $w): bool => !in_array(Text::stem($w), $flavours, true)) === [];
        }
        if ($fa !== [] || $fb !== []) {
            // one brand of weak words alone ("Bar Juice 5000"): two brands, unless a side says the other's (all of the weak one's words)
            $lacks = static fn (array $side, array $f, string $brand): bool => $f === [] ? SameItem::lacks($side, Text::tokens($brand)) !== [] : SameItem::lacks($side, $f) === $f;
            return $lacks($item, $fa, $a) && $lacks($option, $fb, $b);
        }
        $words = static fn (string $t): array => array_map(Text::stem(...), Text::tokens($t));
        [$a, $b, $nameA, $nameB] = [$words($a), $words($b), $words((string) $c['name']), $words((string) $s['name'])];
        // neither name says a word of its brand: then the brands are all there is ("Bar Series" | "Bar Juice 5000")
        if (array_intersect($a, $nameA) === [] && array_intersect($b, $nameB) === [] && array_diff($a, $b) !== [] && array_diff($b, $a) !== []) {
            return true;
        }
        // a word only one of the two brands has, which that side's own name says and the other name does not
        return array_diff(array_intersect(array_diff($a, $b), $nameA), $nameB) !== [] || array_diff(array_intersect(array_diff($b, $a), $nameB), $nameA) !== [];
    }

    /**
     * The kind of product (form class), as its card knows it, or else as its name says it (a kit, a bottle of liquid, a coil, or pods; pods "with coil" or
     * "no coil" are pods, a coil "for" pods is a coil, pods "for" a kit are pods, a name that says both otherwise is not known).
     */
    private static function kind(mixed $form, string $name): ?string
    {
        $bare = (string) preg_replace(['/\b(?:with(?:out)?|no|w\/o)\s+(?:\d+\s+)?coils?\b/iu', '/(\b(?:coils?|pods?))\s+for\b.*$/iu'], ['', '$1'], $name);
        $t = Text::tokens($bare);
        $coil = array_intersect($t, ['coil', 'coils']) !== [];
        $pods = array_intersect($t, ['pod', 'pods', 'refill', 'refills']) !== [];
        $class = Form::classOf(is_string($form) ? $form : null);
        if ($bare !== $name && $coil !== $pods && in_array($class, [Form::CLASS_OF['coil'], Form::CLASS_OF['prefilled_pod']], true)) {
            $class = null; // the card's word is read from the name too, by either word: the phrase says which it is
        }
        $name = $bare;
        return $class ?? match (true) {
            array_intersect($t, ['kit', 'kits', 'device', 'disposable', 'disposables']) !== [] => Form::CLASS_OF['kit'],
            SameItem::isBottle($name) => Form::CLASS_OF['nic_salt'],
            $coil && !$pods => Form::CLASS_OF['coil'],
            $pods && !$coil => Form::CLASS_OF['prefilled_pod'],
            default => null,
        };
    }

    /** A form class as differs() says it: a device is a disposable or a kit (the name's word first: many a kit's card says disposable). @param array<string, mixed> $side */
    private static function called(string $class, mixed $form, array $side): string
    {
        $sort = $side['sort'][0] ?? null;
        return $class !== Form::CLASS_OF['kit'] ? $class : ($sort === 'once' || ($sort === null && $form === 'disposable') ? 'disposable' : 'kit');
    }

    /**
     * How a variant and an item look, by their names and by what else is known of the two (SX9): the same only when neither says otherwise. One
     * place for the job, both pages and the shops' question.
     *
     * @param array<string, mixed> $r SameItem::compare()'s answer
     * @param list<array{0: string, 1: ?string, 2: ?string}> $differs differs()'s answer for the two
     * @return array{look: string, diff: array<string, mixed>, condition: bool} diff: what differs (SameItem::diff()), and under `cards` what only differs() says
     */
    public static function look(array $r, array $differs): array
    {
        $diff = SameItem::diff($r);
        $said = array_column($r['values'], 0);
        $names = isset($diff['here'], $diff['there']);
        foreach ($differs as $d) {
            // (what the names say already is not said again)
            if (in_array($d[0], $said, true) || ($d[0] === 'kind' && in_array('sort', $said, true)) || ($names && in_array($d[0], ['flavour', 'brand'], true))) {
                continue;
            }
            if (in_array($d[0], ['mg', 'ml', 'puffs', 'pack'], true)) {
                $diff['values'][] = [$d[1], $d[2]];
            } else {
                $diff['cards'][] = $d;
            }
        }
        return ['look' => $r['look'] === SameItem::SAME && $differs !== [] ? SameItem::NEAR : $r['look'], 'diff' => $diff, 'condition' => $r['condition'] && $differs === []];
    }

    /**
     * Of these items (sku rows), those with the variant's details that are the same product or nearly (look()): `same` before `near`, the
     * closest name first (a Dice score of the words), then the oldest item. Pure.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $card card($p)
     * @param list<array<string, mixed>> $items id, code, name, brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units
     * @return list<array{id: int, code: string, name: string, look: string, diff: array<string, mixed>}>
     */
    public static function hits(array $p, array $card, array $items): array
    {
        $option = null;
        $hits = [];
        foreach ($items as $s) {
            if (!self::sameDetails($card, $s)) {
                continue;
            }
            $option ??= SameItem::option($p, $card);
            $item = SameItem::item($s);
            $r = SameItem::compare($option, $item);
            if ($r['look'] === SameItem::OTHER) {
                continue;
            }
            $r = self::look($r, self::differs($card, $s, $option, $item)); // (two brands under one set of details are nearly the same, not the same)
            $hits[] = ['order' => [$r['look'] === SameItem::SAME ? 0 : 1, -self::dice($card['words'], self::words((string) $s['name'])), (int) $s['id']],
                'hit' => ['id' => (int) $s['id'], 'code' => (string) $s['code'], 'name' => (string) $s['name'], 'look' => $r['look'], 'diff' => $r['diff']]];
        }
        usort($hits, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_column($hits, 'hit');
    }

    /**
     * Whether an item's card has the same details as a new variant's (strict: a wrong "same" sends a store's variant to a person,
     * never links it; the names are compared after it, SameItem): the same flavour words (both known), the same kind of product (form class; both known), the same strength
     * (both unknown counts as the same), a brand family word in common (brand or range), the same nicotine type, size and puffs
     * when both say one, the same pack size (unknown = 1), and the same range numbers and modifiers ("Legend 3500" is not
     * "Legend 8000", "Pro" is not plain).
     *
     * @param array<string, mixed> $c card()
     * @param array<string, mixed> $s an sku row (brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units)
     */
    public static function sameDetails(array $c, array $s): bool
    {
        $line = (string) ($s['line'] ?? '');
        $sFamily = self::family((string) ($s['brand'] ?? ''), $line);
        if (array_intersect($c['family'], $sFamily) === []) {
            return false;
        }
        // A brand or range word read as flavour on one side ("Elux Legend Lemon & Lime" under the brand "Elux": "legend lemon lime")
        // is left out of both: the flavour is what is left, and it must be the same and not empty.
        $brandWords = array_merge($c['family'], $sFamily);
        $flavour = array_values(array_diff(self::flavourSet($c['flavour'] ?? null), $brandWords));
        if ($flavour === [] || $flavour !== array_values(array_diff(self::flavourSet($s['flavour'] ?? null), $brandWords))) {
            return false;
        }
        $cf = is_string($c['form'] ?? null) ? $c['form'] : null;
        $sf = is_string($s['form'] ?? null) ? $s['form'] : null;
        if ($cf === null || $sf === null || Form::classOf($cf) === null || Form::classOf($cf) !== Form::classOf($sf)) {
            return false;
        }
        $num = static fn (mixed $v): ?string => $v === null || $v === '' ? null : Text::num((string) $v);
        if ($num($c['strength_mg'] ?? null) !== $num($s['strength_mg'] ?? null)) {
            return false;
        }
        foreach (['volume_ml', 'puffs'] as $k) {
            $a = $num($c[$k] ?? null);
            $b = $num($s[$k] ?? null);
            if ($a !== null && $b !== null && $a !== $b) {
                return false;
            }
        }
        $ct = is_string($c['nic_type'] ?? null) ? $c['nic_type'] : null;
        $st = is_string($s['nic_type'] ?? null) ? $s['nic_type'] : null;
        if ($ct !== null && $st !== null && $ct !== $st) {
            return false;
        }
        if ((int) ($c['pack_units'] ?? 1) !== (int) ($s['pack_units'] ?? 1)) {
            return false;
        }
        return $c['line_numbers'] === self::lineNumbers($line) && $c['modifiers'] === self::modifiers($line);
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    /**
     * Items a barcode of the variant is on (one scan = one unit, usable), or on a store variant linked to one one for one: root id => the
     * barcode, in the order found. A pack's barcode is never suggested as the item itself.
     *
     * @param list<string> $barcodes
     * @return array<int, string>
     */
    private function byBarcode(array $barcodes): array
    {
        $forms = array_slice(Gtin::forms($barcodes), 0, 400);
        if ($forms === []) {
            return [];
        }
        $out = [];
        $in = implode(',', array_fill(0, count($forms), '?'));
        // one scan = one unit only: an outer case's barcode (units_per_scan > 1) or a barcode found on two items (is_usable 0) is never a
        // one-for-one suggestion (Existing item links one for one)
        foreach ($this->db->all("SELECT b.barcode, b.sku_id FROM sku_barcode b WHERE b.barcode IN ({$in}) AND b.units_per_scan = 1 AND b.is_usable = 1 "
            . 'ORDER BY b.sku_id LIMIT 20', $forms) as $r) {
            $out[$this->rootOf((int) $r['sku_id'])] ??= (string) $r['barcode'];
        }
        // a barcode the warehouse holds as an outer case or as found on two items is not taken from a store variant either (Codex re-check)
        // (every form of it: "05000000000017" is "5000000000017" with its leading zero, Gtin::key)
        $badKeys = [];
        foreach ($this->db->column("SELECT DISTINCT b.barcode FROM sku_barcode b WHERE b.barcode IN ({$in}) AND (b.units_per_scan <> 1 OR b.is_usable = 0)", $forms) as $b) {
            $badKeys[Gtin::key($b) ?? (string) $b] = true;
        }
        $forms = array_values(array_filter($forms, static fn (string $f): bool => !isset($badKeys[Gtin::key($f) ?? $f])));
        if ($forms === []) {
            return $out;
        }
        foreach ($this->db->all("SELECT cl.sku_id, CAST(lp.barcodes AS CHAR) AS barcodes FROM listing_profile lp JOIN channel_listing cl ON cl.id = lp.listing_id "
            . "WHERE JSON_OVERLAPS(lp.barcodes, CAST(? AS JSON)) AND cl.sku_id IS NOT NULL AND cl.status IN ('mapped', 'quarantined') AND cl.units_per_item = 1 "
            . 'ORDER BY cl.sku_id LIMIT 20',
            [json_encode($forms, JSON_THROW_ON_ERROR)]) as $r) {
            $have = json_decode((string) $r['barcodes'], true);
            $shared = is_array($have) ? array_values(array_intersect(array_map('strval', $have), $forms)) : [];
            $out[$this->rootOf((int) $r['sku_id'])] ??= (string) ($shared[0] ?? '');
        }
        return $out;
    }

    /**
     * Items whose names hold most of the variant's name words, best first: the database counts the words found in every item's
     * name (one pass, the NAME_WORDS most telling words), the best NAME_POOL are scored here (Dice of the words, plus a little when
     * the strength, the size and the kind agree), those at MIN_SIMILAR or above are kept.
     *
     * @param array<string, mixed> $p the variant's profile row
     * @param array<string, mixed> $card card($p)
     * @return array{0: list<int>, 1: list<int>} of the items found, those whose name is the variant's in other words (named()); and the best $limit of all
     */
    private function similarNames(array $p, array $card, int $limit): array
    {
        $words = $card['words'];
        if ($words === []) {
            return [[], []];
        }
        // the most telling words: letters before numbers, longer before shorter
        $pick = $words;
        usort($pick, static fn (string $a, string $b): int => [ctype_digit($a[0]) ? 1 : 0, -strlen($a), $a] <=> [ctype_digit($b[0]) ? 1 : 0, -strlen($b), $b]);
        $pick = array_slice($pick, 0, self::NAME_WORDS);
        $hit = implode(' + ', array_fill(0, count($pick), '(name LIKE ?)'));
        $need = min(2, count($pick));
        $rows = $this->db->all('SELECT id, code, name, brand, strength_mg, nic_type, line, form, flavour, volume_ml, puffs, pack_units, '
            . "({$hit}) AS hits FROM sku WHERE merged_into_sku_id IS NULL "
            . "HAVING hits >= {$need} ORDER BY hits DESC, id DESC LIMIT " . self::NAME_POOL, array_map(static fn (string $w): string => '%' . self::like($w) . '%', $pick));
        $num = static fn (mixed $v): ?string => $v === null || $v === '' ? null : Text::num((string) $v);
        $scored = [];
        foreach ($rows as $r) {
            $score = self::dice($words, self::words((string) $r['name']));
            foreach (['strength_mg', 'volume_ml'] as $k) {
                if ($num($card[$k] ?? null) !== null && $num($card[$k] ?? null) === $num($r[$k])) {
                    $score += 0.05;
                }
            }
            $class = Form::classOf(is_string($card['form'] ?? null) ? $card['form'] : null);
            if ($class !== null && $class === Form::classOf(is_string($r['form'] ?? null) ? $r['form'] : null)) {
                $score += 0.05;
            }
            if ($score >= self::MIN_SIMILAR) {
                $scored[(int) $r['id']] = $score;
            }
        }
        uksort($scored, static fn (int $a, int $b): int => [$scored[$b], $a] <=> [$scored[$a], $b]);
        return [array_column(self::named($p, $card, array_filter($rows, static fn (array $r): bool => isset($scored[(int) $r['id']]))), 'id'),
            array_slice(array_keys($scored), 0, $limit)];
    }

    /**
     * Code, name and free to sell for the store (on hand + on its way - allocated - held, over the store's sellable warehouses and, CW-1279
     * BWS11, the bond while the shops show it: Availability::FIGURE_ROWS, the store's own figure; 0 without a balance), keyed by id.
     *
     * @param list<int> $ids
     * @return array<int, array{code: string, name: string, free: int}>
     */
    private function items(array $ids, int $channelId): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $free = [];
        foreach ($this->db->all("SELECT b.sku_id, SUM(b.on_hand + b.incoming - b.allocated - b.held) AS free FROM channel_warehouse cw "
            . 'JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id WHERE cw.channel_id = ? AND ' . \CW\Availability::FIGURE_ROWS . " AND b.sku_id IN ({$in}) GROUP BY b.sku_id",
            [$channelId, ...$ids]) as $r) {
            $free[(int) $r['sku_id']] = (int) $r['free'];
        }
        $out = [];
        foreach ($this->db->all("SELECT id, code, name FROM sku WHERE id IN ({$in}) AND code IS NOT NULL", $ids) as $r) {
            $out[(int) $r['id']] = ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'free' => $free[(int) $r['id']] ?? 0];
        }
        return $out;
    }

    /** The item an item is now: itself, or the one it was joined into (as DecisionService::rootOf reads the chain). */
    private function rootOf(int $skuId): int
    {
        $root = $this->db->value(
            'WITH RECURSIVE up (id, nxt, depth) AS (SELECT id, merged_into_sku_id, 0 FROM sku WHERE id = ? '
            . 'UNION ALL SELECT s.id, s.merged_into_sku_id, up.depth + 1 FROM sku s JOIN up ON s.id = up.nxt WHERE up.depth < 100) '
            . 'SELECT id FROM up WHERE nxt IS NULL LIMIT 1',
            [$skuId],
        );
        return $root === null ? $skuId : (int) $root;
    }

    /** Flavour words as a sorted set, plurals folded ("Lemon & Lime" and "lime lemon" are one). @return list<string> */
    private static function flavourSet(mixed $flavour): array
    {
        if (!is_string($flavour) || trim($flavour) === '') {
            return [];
        }
        $set = [];
        foreach (Text::tokens($flavour) as $t) {
            if (!in_array($t, Normalizer::FLAVOUR_NOISE, true)) {
                $set[Text::stem($t)] = true;
            }
        }
        $out = array_map('strval', array_keys($set));
        sort($out, SORT_STRING);
        return $out;
    }

    /** The brand family words of a brand and the words of its range (no numbers, no modifiers, no weak words). @return list<string> */
    private static function family(string $brand, string $line): array
    {
        $out = [];
        foreach (Normalizer::familyTokens(Normalizer::brandTokens($brand)) as $t) {
            $out[$t] = true;
        }
        foreach (Text::tokens($line) as $t) {
            if (!ctype_digit($t[0]) && strlen($t) >= 2 && !in_array($t, Normalizer::BRAND_WEAK, true) && !in_array($t, Normalizer::LINE_MODIFIERS, true)
                && !in_array($t, Normalizer::BRAND_GENERIC, true)) {
                $out[$t] = true;
            }
        }
        $out = array_values(array_filter(array_map('strval', array_keys($out)), static fn (string $t): bool => !in_array($t, Normalizer::BRAND_WEAK, true)));
        sort($out, SORT_STRING);
        return $out;
    }

    /** The numbers of a range ("elux legend 3500" -> ["3500"]), sorted. @return list<string> */
    private static function lineNumbers(string $line): array
    {
        $out = array_values(array_unique(array_filter(Text::tokens($line), static fn (string $t): bool => ctype_digit($t))));
        sort($out, SORT_STRING);
        return $out;
    }

    /** The modifiers of a range ("pro", "max", "plus", ...), sorted. @return list<string> */
    private static function modifiers(string $line): array
    {
        $out = array_values(array_unique(array_filter(Text::tokens($line), static fn (string $t): bool => in_array($t, Normalizer::LINE_MODIFIERS, true))));
        sort($out, SORT_STRING);
        return $out;
    }

    /** A name's telling words: lower case, no stop words, no single letters ("Nic Salt - Lemon & Lime - 10ml - 5mg" -> lemon, lime, 10ml, 5mg). @return list<string> */
    private static function words(string $name): array
    {
        $out = [];
        foreach (Text::tokens($name) as $t) {
            if (strlen($t) >= 2 && !in_array($t, Normalizer::STOPWORDS, true) && !in_array($t, self::NAME_NOISE, true)) {
                $out[$t] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /** Dice of two word lists (2 x shared / (a + b)), 0..1. @param list<string> $a @param list<string> $b */
    private static function dice(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        return 2 * count(array_intersect($a, $b)) / (count($a) + count($b));
    }

    /** A word for LIKE: its own % and _ (and the escape) taken literally. */
    private static function like(string $w): string
    {
        return addcslashes($w, '\\%_');
    }
}
