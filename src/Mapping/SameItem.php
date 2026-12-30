<?php

declare(strict_types=1);

namespace CW\Mapping;

use CW\Matching\Form;
use CW\Matching\Normalizer;
use CW\Matching\Text;
use CW\Matching\Veto;

/**
 * Whether two names that share their details (ItemSuggestions::sameDetails(): brand family, flavour, strength, size, kind) are one product,
 * nearly one, or two (docs/decisions.md SX9; tracker CW-1333). The details alone said "the same" of "Finebar" and "Liora" pods (one brand,
 * one flavour) and of a 1.2ohm and a 0.8ohm pod: this class reads the two NAMES, word by word, and answers
 *
 *   other  proven to be two products: both sides say an ohm, a size, a strength, a number of puffs, a pack or a VG/PG mix and they differ;
 *          or each name has a telling word the other lacks ("Finebar" | "Liora", "TPP" | "PnP", "F1" | "F2"), or has only in its card's range,
 *          which lists the page's products ("Standard" | "Nord");
 *   same   the names agree but for words that say nothing about which product it is, their order and punctuation;
 *   near   everything else: a telling word, a size or an ohm on ONE side only ("RTA", "Mood", "Black Edition", "Expired"), words that
 *          differ on both sides but prove nothing (SOFT, words in brackets), a disposable and a kit or pods, a strength per gram and one per
 *          pouch. `condition`: all that differs is the state of the stock ("Expired",
 *          "Clearance stock") and only the option says it, which is nearly always one product.
 *
 * How a name is read (read()): the quantities are taken out of it first (values()), then its words, lower case. A word is there on the
 * other side when that side's name, or what is known of it besides (its brand, its card, the option's attributes), has it: the same word,
 * its plural, one letter typed wrong in a long word (alike(): never in a word with a number or with a model's capitals behind it, "ArmourGS",
 * never a letter more at its end), written as two words or as one, or without its vowels ("Blck Edtn"). A quantity the option's own choice says
 * is the option's, and the last one an item's name says is the item's, whatever their names list beside it (`own`). A page's list of choices in
 * both names ("F1/F2/F3/M1 - F1" | "F1/F2/F3/M1 - M1") is told apart by counting: the option's own choice is said once more, by its name or by
 * the choice itself (picked()).
 *
 * Pure: no I/O, no state. No product is named here: a word is telling unless it is in one of the lists below.
 */
final class SameItem
{
    public const SAME = 'same';
    public const NEAR = 'near';
    public const OTHER = 'other';

    /** Words that say nothing about which product it is: the kind and the form of it, a shop's words, small words. */
    private const EMPTY = [
        // the kind of product (its form class is compared by the details)
        'disposable', 'vape', 'vaping', 'vaper', 'pod', 'kit', 'device', 'liquid', 'eliquid', 'ejuice', 'shortfill', 'longfill', 'nic', 'salt', 'nicsalt', 'nicotine',
        'pouch', 'tobacco', 'coil', 'cartridge', 'cart', 'system', 'starter', 'prefilled', 'pre', 'filled', 'refill', 'refillable', 'refilled',
        'replacement', 'replaceable', 'reusable', 'rechargeable', 'puffs', 'pack', 'flavour', 'flavor', 'flavoured', 'flavored', 'colour', 'color', 'ohm', 'resistance', 'strength',
        // a shop's and a maker's words
        'new', 'uk', 'tpd', 'compliant', 'version', 'range', 'series', 'co', 'company', 'ltd', 'brand', 'official', 'genuine',
        // small words
        'and', 'n', 'the', 'by', 'of', 'for', 'with', 'in', 'on', 'from', 'to',
    ];

    /** Words that say the state the stock is in, not which product it is (with a date beside them: "Expired April 2023"). */
    private const CONDITION = ['expired', 'expiry', 'expiring', 'expires', 'exp', 'clearance', 'stock'];
    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'january', 'february', 'march', 'april', 'june', 'july',
        'august', 'september', 'october', 'november', 'december'];

    /** Letters with an accent, by the plain letters they are read as. */
    private const ACCENTS = ['a' => 'àáâãäåāăą', 'c' => 'çćč', 'd' => 'ďđ', 'e' => 'èéêëēęě', 'g' => 'ğ', 'i' => 'ìíîïīı', 'l' => 'ł', 'n' => 'ñńň', 'o' => 'òóôõöøōő',
        'r' => 'ř', 's' => 'śšşș', 't' => 'ťţț', 'u' => 'ùúûüūůű', 'y' => 'ýÿ', 'z' => 'źżž', 'ss' => 'ß', 'ae' => 'æ', 'oe' => 'œ'];

    /** Words that make a pair doubtful when one side has them, but never prove two products (they describe, or are read two ways). */
    private const SOFT = ['a', 'x', 'edition', 'limited', 'special', 'only', 'empty', ...self::CONDITION, 'sale', 'offer', 'deal', 'bundle', 'old', 'free', 'juice', 'option', 'puff'];

    /** Spellings of one word (as Veto::LINE_DESCRIPTORS and the shops write them). */
    private const SPELLING = ['edtn' => 'edition', 'edt' => 'edition', 'gray' => 'grey', 'liquids' => 'liquid', 'flavours' => 'flavour'];

    /** The quantities compared, in the order they are said, with how a value is written. */
    private const KINDS = ['mg' => '%smg', 'ohm' => '%sohm', 'ml' => '%sml', 'puffs' => '%s puffs', 'pack' => 'pack of %s', 'mix' => '%s', 'in1' => '%s in 1', 'mah' => '%smAh', 'watt' => '%sW'];

    /** Quantities the stores write for one product in more than one way: said on one side only they say nothing, and they never prove two products. */
    private const LOOSE = ['mah', 'watt'];

    /** The quantities an option's own choice, or the last word of an item's name, settles: a list of others beside it says nothing. */
    private const OWN = ['mg', 'ohm', 'ml', 'puffs', 'pack'];

    /** How a list writes a value just before another of its kind ("10mg/20mg", "0.8 / 0.4 Ohm"): the number's unit, by kind. */
    private const UNIT = ['mg' => 'mg|%', 'ohm' => 'ohms?', 'ml' => 'ml', 'puffs' => 'k|puffs?', 'pack' => 'packs?|pk|pcs|pieces|pouches'];

    /** A bottle that holds liquid ("Refill Bottle", "10ml bottle"), not a flavour ("Cola Bottles"): there the word says nothing. */
    private const BOTTLE = '/\b(refill|\d+\s*ml)\s+bottles?\b/iu';

    /** What a strength is per, by how it is written. */
    private const PER = ['ml' => 'ml', 'g' => 'g', 'gram' => 'g', 'pouch' => 'pouch', 'portion' => 'pouch'];

    /** A model's letters typed onto a word ("ArmourGS", "PockeX"): such a word is the same only as it stands, as one with a number is. */
    private const GLUED = '/^\p{Lu}?\p{Ll}+\p{Lu}+$/u';

    /** At most this many words of a side are kept in the answer (what a person is told). */
    private const MAX_WORDS = 4;

    /** The longest word (in bytes) compared letter by letter: a longer one is the same only when it is the very same (the work grows with its square). */
    private const MAX_FUZZY = 40;

    /** At most this many words of the other side are compared letter by letter with one word (the most in the stores' names and CW's is far under it). */
    private const MAX_LEFT = 40;

    /**
     * The answer for a pair: an option as a store names it (option()) and an item (item()), each read once.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array{look: string, here: list<string>, there: list<string>, twice_here: list<string>, twice_there: list<string>, values: list<array{0: string, 1: ?string, 2: ?string}>, telling: bool, condition: bool}
     *   here / there: the words only the option / only the item says, as written; twice_*: words one side says once more; values: [kind, here, there] as
     *   people write them (null: that side does not say it), of the kinds of KINDS, `per` (what the strength is per) and `sort` (a disposable, a kit, pods);
     *   telling: a word or a value that says which product it is differs (not only SOFT ones);
     *   condition: nearly the same, and all that differs is the state of the stock (CONDITION), which only the option says
     */
    public static function compare(array $a, array $b): array
    {
        [$values, $proof] = self::compareValues($a, $b);
        $telling = $proof;
        foreach ($values as $v) {
            // (a mix that is no proof is a shop's field written the other way round; a doubt (4th) is a list that holds the other's value too: compareValues())
            $telling = $telling || ($v[0] !== 'mix' && $v[1] !== null && $v[2] !== null && !isset($v[3]));
        }

        [$onlyA, $rangeA] = self::only($a['words'], $b);
        [$onlyB, $rangeB] = self::only($b['words'], $a);
        $hard = static fn (array $ws): array => array_values(array_filter($ws, static fn (array $w): bool => !$w['soft']));
        $ha = $hard($onlyA);
        $hb = $hard($onlyB);
        // A word the other side has only in its card's range is not agreement when each name has a word of its own ("Standard" | "Nord", both
        // cards "rpm standard nord"): the range lists the page's products.
        [$ra, $rb] = [$hard($rangeA), $hard($rangeB)];
        if (($ra !== [] || $rb !== []) && ($ha !== [] || $ra !== []) && ($hb !== [] || $rb !== [])) {
            $proof = true;
            [$onlyA, $onlyB, $ha, $hb] = [[...$onlyA, ...$ra], [...$onlyB, ...$rb], [...$ha, ...$ra], [...$hb, ...$rb]];
        }
        // "4 in 1" is a model's word too
        $in1 = array_values(array_filter($values, static fn (array $v): bool => $v[0] === 'in1'))[0] ?? null;
        $modelA = $ha !== [] || ($in1[1] ?? null) !== null;
        $modelB = $hb !== [] || ($in1[2] ?? null) !== null;
        if ($modelA && $modelB && !self::aliases($ha, $hb) && !self::slip($ha, $hb)) {
            $proof = true;
        }
        $telling = $telling || $ha !== [] || $hb !== [];

        // a word both say, said once more on one side: the option's own choice of a page's list, or a mix of two flavours
        $family = array_merge($a['family'], $b['family']);
        [$moreA, $moreB] = self::more([...$a['words'], ...$a['picked']], [...$b['words'], ...$b['picked']], $family);
        if (($moreA === []) !== ($moreB === [])) {
            // one side alone says more: the other says no other one of the list, so "Button / Round / Black" may be the parts of one name (picked())
            [$moreA, $moreB] = self::more($a['words'], $b['words'], $family);
        }
        if ($moreA !== [] && $moreB !== []) {
            $proof = true;
            $telling = true;
        }
        $flavour = array_flip(array_map(self::stem(...), array_merge($a['flavour'], $b['flavour'])));
        $twice = static fn (array $ws): array => array_values(array_filter($ws, static fn (array $w): bool => isset($flavour[self::stem($w['t'])])));
        $twiceA = $proof ? $moreA : $twice($moreA);
        $twiceB = $proof ? $moreB : $twice($moreB);

        $look = match (true) {
            $proof => self::OTHER,
            $values === [] && $onlyA === [] && $onlyB === [] && $twiceA === [] && $twiceB === [] => self::SAME,
            default => self::NEAR,
        };
        return ['look' => $look, 'here' => self::said($onlyA), 'there' => self::said($onlyB), 'twice_here' => self::said($twiceA), 'twice_there' => self::said($twiceB),
            'values' => $values, 'telling' => $telling,
            'condition' => $look === self::NEAR && $values === [] && $twiceA === [] && $twiceB === [] && $onlyB === [] && self::isCondition($onlyA)];
    }

    /** Whether words say only the state of the stock: "Expired", "Clearance stock", "Expired April 2023". @param list<array<string, mixed>> $words */
    private static function isCondition(array $words): bool
    {
        $rest = array_values(array_diff(array_column($words, 't'), self::CONDITION));
        if (count($rest) === count($words)) {
            return false;
        }
        // a date, only beside a word of an expiry
        $dated = array_filter($words, static fn (array $w): bool => str_starts_with($w['t'], 'exp')) !== [];
        return array_filter($rest, static fn (string $t): bool => !$dated || (!in_array($t, self::MONTHS, true) && preg_match('/^(?:\d{1,2}|20\d\d)$/', $t) !== 1)) === [];
    }

    /**
     * Of these words, those a side says nowhere: not in its name, its brand, its own choice, its flavour or its range.
     *
     * @param array<string, mixed> $side option() or item()
     * @param list<string> $words lower case
     * @return list<string>
     */
    public static function lacks(array $side, array $words, bool $range = true): array
    {
        return array_values(array_filter($words, static fn (string $w): bool => !self::has(self::SPELLING[$w] ?? $w, $side, $range)));
    }

    /** Whether two short texts have a word in common, however each writes it (a letter wrong, "black jack" | "blackjack"). */
    public static function share(string $x, string $y): bool
    {
        $side = static fn (string $t): array => ['seq' => array_column(self::words($t), 't'), 'known' => [], 'range' => [], 'exact' => [], 'values' => [], 'known_values' => []];
        [$a, $b] = [$side($x), $side($y)];
        return count(self::lacks($b, $a['seq'])) < count($a['seq']) || count(self::lacks($a, $b['seq'])) < count($b['seq']);
    }

    /** A quantity as people write it ("10mg", "pack of 5"). */
    public static function write(string $kind, string $value): string
    {
        return sprintf(self::KINDS[$kind], $value);
    }

    /**
     * The words that tell which product a side's name says, each once, for a search of the items' names (ItemSuggestions::sameNameItems()): no
     * empty words, no numbers ("10K" is 10000 here), no word that is spelled in two ways (SPELLING).
     *
     * @param array<string, mixed> $side option() or item()
     * @return list<string>
     */
    public static function telling(array $side): array
    {
        $out = [];
        foreach ($side['words'] as $w) {
            if (!$w['empty'] && preg_match('/\d/', $w['t']) !== 1 && mb_strlen($w['t']) >= 2 && !in_array($w['t'], self::SPELLING, true)) {
                $out[$w['t']] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * What differs, as compare() found it, to keep with a row and to say on a page: only the parts that are there ([] when nothing does).
     *
     * @param array<string, mixed> $r compare()'s answer
     * @return array{here?: list<string>, there?: list<string>, twice_here?: list<string>, twice_there?: list<string>, values?: list<array{0: ?string, 1: ?string}>}
     */
    public static function diff(array $r): array
    {
        $values = array_map(static fn (array $v): array => [$v[1], $v[2]], $r['values']);
        return array_filter(['here' => $r['here'], 'there' => $r['there'], 'twice_here' => $r['twice_here'], 'twice_there' => $r['twice_there'], 'values' => $values],
            static fn (array $x): bool => $x !== []);
    }

    /**
     * Whether two options of one product page are two products by their names: a telling word, or a value both say, differs. A word that
     * proves nothing (SOFT), or a size only one of them says, does not tell them apart (a page's option made again under a fuller name).
     *
     * @param array<string, mixed> $a option()
     * @param array<string, mixed> $b option()
     */
    public static function apart(array $a, array $b): bool
    {
        return self::compare($a, $b)['telling'];
    }

    /**
     * An option as compare() reads it: a profile row (product_title, variant_title, brand, attributes as JSON text) with its card
     * (ItemSuggestions::card()).
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $card
     * @return array<string, mixed> read()'s side
     */
    public static function option(array $p, array $card): array
    {
        $product = Text::clean((string) ($p['product_title'] ?? ''));
        $variant = Text::clean((string) ($p['variant_title'] ?? ''));
        $attrs = is_string($p['attributes'] ?? null) ? json_decode((string) $p['attributes'], true) : null;
        $attrs = is_array($attrs) ? (is_array($attrs['items'] ?? null) ? $attrs['items'] : (array_is_list($attrs) ? $attrs : [])) : [];
        // The words of the option's own choice are known of it; what its page says of every option ("Flavour Profile: Candy, Fruity", the other
        // choices' values) is not: of that only the quantities are read ("PG/VG: 50/50").
        $known = [(string) ($p['brand'] ?? '')];
        $facts = $choices = [];
        foreach ($attrs as $a) {
            $v = self::withUnit(Text::clean(is_scalar($a['name'] ?? null) ? (string) $a['name'] : ''), Text::clean(is_scalar($a['value'] ?? null) ? (string) $a['value'] : ''));
            if ((int) ($a['is_variable'] ?? 1) === 1) {
                $known[] = $v;
                $choices[] = $v;
            } else {
                $facts[] = $v;
            }
        }
        $family = self::brand((string) ($p['brand'] ?? ''));
        // An option title of its own ("Banana Ice / 10mg") is read with its page's name; one that names the product already is the whole
        // name, and the page's other words (its list of choices) are other options'.
        $page = $variant !== '' && $product !== '' && !self::whole($variant, $product, $family) ? $product : '';
        $side = self::read($variant === '' ? $product : $variant, $page, $known, $facts, $card, $family);
        $side['own'] = self::chosen($choices, $side['values']);
        // The page's name is left out: what it says of the model, for ItemSuggestions::differs().
        $side['page'] = $page !== '' || $variant === '' || $product === '' ? [] : self::pageModel($product, array_merge($side['seq'], array_filter(array_merge(...array_values($side['values'])), static fn (mixed $x): bool => strlen((string) $x) > 1)));
        $side['sort'] = self::sort($variant, $product, $card['form'] ?? null);
        $side['fill'] = self::fill($variant) ?? self::fill($product);
        $side['picked'] = self::picked(($page === '' ? '' : $page . ' - ') . ($variant === '' ? $product : $variant), implode(' | ', $choices));
        return $side;
    }

    /**
     * The words of a list of models in an option's name ("F1/F2/F3") that its own choice says ("F1 0.2ohm") and the name does not say again after
     * the list: the option's own model, as "F1/F2/F3 - F1" would name it.
     *
     * @return list<array<string, mixed>>
     */
    private static function picked(string $name, string $choice): array
    {
        $chosen = array_column(self::words(self::values($choice)[1]), 't');
        $rest = self::values($name)[1];
        // (three or more of any words, or models of a letter and a number: "F1/F2"; two words may be one name: "Fruit Bomb/Cola")
        if ($chosen === [] || preg_match_all('~[\w.+-]+(?:(?:\s*/\s*[\w.+-]+){2,}|(?:\s*\|\s*[\w.+-]+){2,})|\b[a-z]{1,3}\d{1,2}\s*[/|]\s*[a-z]{1,3}\d{1,2}\b~iu', $rest, $m) < 1) {
            return [];
        }
        $said = array_count_values(array_column(self::words($rest), 't'));
        $out = array_values(array_filter(self::words(implode(' ', $m[0])), static fn (array $w): bool => in_array($w['t'], $chosen, true)));
        // said again after the list, or the whole list chosen ("Blue/Black"): the name says it as it is
        $again = $out !== [] && min(array_map(static fn (array $w): int => $said[$w['t']] ?? 1, $out)) > 1;
        return $again || count($out) === count(self::words(implode(' ', $m[0]))) ? [] : $out;
    }

    /**
     * An attribute's value with what only its name says of the number: "PG/VG" = "70/30" (or "70-30") is 30VG, "Strength (mg/g)" = "16" (or "16mg") is
     * 16mg/g, "Resistance" = "1.2" is 1.2ohm.
     */
    private static function withUnit(string $name, string $value): string
    {
        if (preg_match('~^\d\d\s*%?\s*[/:-]\s*\d\d\s*%?$~', $value) === 1 && preg_match('~\b[vp]g\s*/\s*[vp]g\b~i', $name, $m) === 1) {
            return $m[0] . ' ' . $value;
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(mg)?$/i', $value, $n) !== 1) {
            return $value;
        }
        if (preg_match('~\bmg\s*/\s*(?:g|ml|gram|pouch|portion)\b~i', $name, $m) === 1) {
            return $n[1] . $m[0];
        }
        if (isset($n[2])) {
            return $value;
        }
        return $value . (preg_match('/resist|ohm/i', $name) === 1 ? 'ohm' : '');
    }

    /**
     * What an option's own choices say of each quantity: its value, whatever the page or the name lists beside it. Not known when the choices say
     * several, or when the option's name says it otherwise (the shop contradicts itself).
     *
     * @param list<string> $choices withUnit()'s
     * @param array<string, list<string>> $said the values the option's name says
     * @return array<string, string>
     */
    private static function chosen(array $choices, array $said): array
    {
        $has = [];
        foreach ($choices as $value) {
            $v = self::values($value)[0];
            foreach (self::OWN as $kind) {
                foreach ($v[$kind] ?? [] as $x) {
                    $has[$kind][$x] = true;
                }
            }
        }
        $out = [];
        foreach ($has as $kind => $xs) {
            $x = (string) array_key_first($xs);
            if (count($xs) === 1 && (!isset($said[$kind]) || in_array($x, $said[$kind], true))) {
                $out[$kind] = $x;
            }
        }
        return $out;
    }

    /**
     * An item as compare() reads it: an sku row (name, brand, line, flavour, strength_mg, volume_ml, puffs, pack_units).
     * Of several values its name says, the last one is its own ("0.8ohm/1.2ohm - 0.8ohm", "2ml/4ml - RGC Pod (4ml)"), unless it only ends a list
     * ("10mg Blueberry Nic Salt (10mg/20mg)"): then nobody knows, and the lists are compared.
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed> read()'s side
     */
    public static function item(array $s): array
    {
        $name = Text::clean((string) ($s['name'] ?? ''));
        $side = self::read($name, '', [(string) ($s['brand'] ?? '')], [], $s, self::brand((string) ($s['brand'] ?? '')));
        $side['own'] = array_map(static fn (array $v): string => (string) end($v), array_diff_key(array_intersect_key($side['values'], array_flip(self::OWN)), $side['listed']));
        $side['page'] = $side['picked'] = [];
        $side['sort'] = self::sort($name, '', $s['form'] ?? null);
        $side['fill'] = self::fill($name);
        return $side;
    }

    /**
     * Whether a thing is a disposable or a kit / pods for one, with how its name says it; null when its name says both or nothing, or only a bottle ("Pod Kit with
     * 10ml Refill Bottle" is a kit). The card's word is taken for a kit or pods only: "disposable" stands on many cards of kits.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function sort(string $name, string $page, mixed $form): ?array
    {
        foreach ([$name, $page] as $text) {
            $t = Text::tokens(preg_replace(self::BOTTLE, ' ', $text) ?? $text);
            $once = array_intersect($t, ['disposable', 'disposables']) !== [];
            $kit = array_intersect($t, ['kit', 'kits']) !== [];
            // ("Prefilled Disposable" is a disposable)
            $pods = array_intersect($t, ['pod', 'pods', 'refill', 'refills', 'refillable', 'cartridge', 'cartridges']) !== [] || (!$once && in_array('prefilled', $t, true));
            if ($once || $kit || $pods) {
                return $once === ($kit || $pods) ? null : ($once ? ['once', 'disposable'] : ['kit', $kit ? ($pods ? 'pod kit' : 'kit') : 'pods']);
            }
            if (self::isBottle($text)) {
                return null; // a liquid is neither
            }
        }
        return match ($form) {
            'pod_kit' => ['kit', 'pod kit'],
            'prefilled_pod', 'refill_pod_cartridge' => ['kit', 'pods'],
            default => null,
        };
    }

    /** Whether a name says that the thing comes filled or that people fill it; null when it says neither, or both. ("Refill Pods" say nothing: the stores call prefilled ones so.) */
    private static function fill(string $name): ?string
    {
        $full = preg_match('/\bpre[\s-]?filled\b/iu', $name) === 1;
        return $full === (preg_match('/\brefillable\b/iu', $name) === 1) ? null : ($full ? 'prefilled' : 'refillable');
    }

    /**
     * The model numbers and modifiers ("Pro", "2") a page's name says and the option's own name leaves out. A part of it that is a list ("Q4 | M4 | X6",
     * "F1/F2/F3") names the other options' models: not read. A sign with nothing but quantities or empty words beside it makes no list ("Pro 2 Pod Kit | 2ml").
     *
     * @param list<string> $said the option's own words and quantities ("Range 100" of a 100ml bottle; of one digit none: "Pro 2" is not the 2 of 2ml)
     * @return list<array<string, mixed>>
     */
    private static function pageModel(string $page, array $said): array
    {
        $out = [];
        $says = static fn (string $x): bool => array_filter(self::words($x), static fn (array $w): bool => !$w['empty']) !== [];
        $parts = array_filter(preg_split('/\s-\s/u', self::values($page)[1]) ?: [],
            static fn (string $x): bool => count(array_filter(preg_split('~[|/,]~', $x) ?: [], $says)) < 2);
        foreach (self::words(implode(' - ', $parts)) as $i => $w) {
            if (!$w['soft'] && (in_array($w['t'], Normalizer::LINE_MODIFIERS, true) || preg_match('/\d/', $w['t']) === 1) && !in_array($w['t'], $said, true)) {
                $out[] = $w + ['at' => $i];
            }
        }
        return $out;
    }

    /** Whether an option's title names its product by itself: it holds the page's name, or a word of its brand. @param list<string> $brand */
    private static function whole(string $variant, string $product, array $brand): bool
    {
        $squash = static fn (string $s): string => (string) preg_replace('/[^\p{L}0-9]+/u', '', self::plain($s));
        if (str_contains($squash($variant), $squash($product))) {
            return true;
        }
        $has = self::words($variant);
        foreach ($brand as $w) {
            foreach ($has as $h) {
                if ($h['t'] === $w) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The telling words of a brand. @return list<string> */
    private static function brand(string $brand): array
    {
        return array_values(array_map('strval', Normalizer::familyTokens(Normalizer::brandTokens($brand))));
    }

    // ------------------------------------------------------------------------------------------
    // Reading a side
    // ------------------------------------------------------------------------------------------

    /**
     * One side, read: values (the quantities its name says), known_values (those known of it besides), vg (its VG share, where VG or PG is written
     * beside the number), vg_named (its name writes it), per (what its strength is per), listed (the quantities whose last value in the name ends a
     * list), words (its name's, in order), exact (those compared only as they stand), seq (their texts), known (the words known of it besides: its
     * brand, its own choice, its flavour), range (those of its card's range), numbers (of its range), flavour (its card's flavour words), strength,
     * liquid (whether it is one; null: not known), family.
     *
     * @param list<string> $known texts about the thing itself (its brand, the option's own choice)
     * @param list<string> $facts texts of its page, read for their quantities only
     * @param array<string, mixed> $card
     * @param list<string> $family the brand's telling words
     * @return array<string, mixed>
     */
    private static function read(string $name, string $page, array $known, array $facts, array $card, array $family): array
    {
        [$values, $rest, $more] = self::values($name);
        $listed = $more['listed'];
        $words = self::words($rest);
        if ($page !== '') {
            [$pv, $pr, $pm] = self::values($page);
            $values += $pv;
            $more += $pm;
            $words = array_merge(self::words($pr), $words);
        }
        [$kv, $kr, $km] = self::values(implode(' | ', [...$known, (string) ($card['flavour'] ?? '')]));
        [$rv, $rr] = self::values((string) ($card['line'] ?? ''));
        [$fv, , $fm] = self::values(implode(' | ', $facts));
        $named = isset($more['vg']);
        foreach ($rv as $k => $v) {
            $kv[$k] = array_merge($kv[$k] ?? [], $v);
        }
        $kv += $fv;
        $more += $km + $fm;
        if (!$named && isset($more['vg'], $values['mix']) && !in_array(self::mix($more['vg']), $values['mix'], true)) {
            unset($more['vg']); // the shop contradicts itself: its name goes first
        }
        $besides = array_column(self::words($kr), 't');
        $range = array_column(self::words($rr), 't');
        // what the card says of the quantities a name leaves out
        foreach (['mg' => 'strength_mg', 'ml' => 'volume_ml', 'puffs' => 'puffs', 'pack' => 'pack_units'] as $k => $field) {
            if (($card[$field] ?? null) !== null && $card[$field] !== '') {
                $kv[$k] = [Text::num((string) $card[$field])];
            }
        }
        $seq = array_column($words, 't');
        $numbers = [];
        foreach ([...$seq, ...$besides, ...$range] as $t) {
            if (preg_match('/^[a-z]*(\d{3,})[a-z]*$/', $t, $m) === 1) {
                $numbers[] = $m[1];
            }
        }
        $class = Form::classOf(is_string($card['form'] ?? null) ? $card['form'] : null);
        $exact = array_fill_keys(array_column(array_filter([...$words, ...self::words($kr)], static fn (array $w): bool => $w['exact']), 't'), true);
        return ['values' => $values, 'known_values' => $kv, 'vg' => $more['vg'] ?? null, 'vg_named' => $named, 'per' => $more['per'] ?? null, 'listed' => $listed,
            'words' => $words, 'exact' => $exact, 'seq' => $seq, 'known' => $besides, 'range' => $range, 'numbers' => $numbers,
            'flavour' => Text::tokens(self::plain((string) ($card['flavour'] ?? ''))), 'strength' => (float) ($card['strength_mg'] ?? 0),
            'liquid' => $class !== null ? in_array($class, ['liquid', 'nic_shot'], true) : (preg_match('/\b(?:e?-?liquids?|e?-?juice|nic-?salts?|salts?)\b/iu', $name) === 1 || self::isBottle($name) ? true : null),
            'family' => $family];
    }

    /** Whether a name says a bottle of liquid (BOTTLE). */
    public static function isBottle(string $name): bool
    {
        return preg_match(self::BOTTLE, $name) === 1;
    }

    /**
     * The quantities a text says, by kind (every value, in the order the text says them), the text without them, and what it says of two of them
     * besides: vg = the VG share, where VG or PG is written beside the number ("70VG/30PG"); per = what its strength is per (g, pouch, ml);
     * listed = the kinds whose last value ends a list of them ("10mg/20mg").
     *
     * @return array{0: array<string, list<string>>, 1: string, 2: array{vg?: int, per?: string, listed: array<string, true>}}
     */
    private static function values(string $s): array
    {
        $w = ' ' . (preg_replace('/\br\s*(?:and|&|n)\s*m\b/iu', 'RandM', $s) ?? $s) . ' ';
        $w = preg_replace('/\b(?:e[\s-]*liquids?|e[\s-]*juice|vape\s*juice|(?:type|usb)[\s-]*c)\b/iu', ' ', $w) ?? $w;
        $w = preg_replace("/'(?=s\\b)/iu", '', $w) ?? $w;
        $w = self::mixLetters(preg_replace(self::BOTTLE, '$1', $w) ?? $w);
        // "0,8ohm", "0,15ohm", "1,2/0,8ohm", "9,6mg": a decimal comma ("10,20mg" is a list, "G2,2ml" a model and a size)
        $w = preg_replace('~(?<![\w.,])(\d{1,2}),(\d|(?<=\b0,)\d\d)(?=\s*(?:[/&|]\s*\d{1,2},\d{1,2}\s*)*(?:ohm|mg|ml)s?\b)~iu', '$1.$2', $w) ?? $w;
        // numbers before one unit they share are a list of it: "1.6/1.8/2.1 ohm", "0.13 & 0.15 Ohm". With a decimal point only: a whole number before the
        // sign may be a model, a pack, a mix or a range ("XROS 4 / 0.6ohm", "Pack of 20 / 28mg", "50/50 / 100ml", "Elf Bar 600 / 20mg")
        // ("|" stands between the parts of a name too: only ohms behind a number with a point are a list there; "Version 1.0" is no quantity)
        $w = $whole = preg_replace_callback('~(?<![\w.])(?<!\bversion )((?:\d\d?\.\d+\s*[/&]\s*)+\d+(?:\.\d+)?(?=\s*(?:ohm|mg|ml))|(?:\d\.\d+\s*\|\s*)+\d(?:\.\d+)?(?=\s*ohm))\s*(ohm|mg|ml)(?=s?\b)~iu',
            static fn (array $m): string => (string) preg_replace('~\d+(?:\.\d+)?~', '$0' . $m[2], $m[1]), $w) ?? $w;
        $v = [];
        $more = ['listed' => []];
        $pg = null;
        $take = static function (string $re, string $kind, ?callable $f = null) use (&$w, &$v): void {
            $w = preg_replace_callback($re, static function (array $at) use (&$v, $kind, $f): string {
                $m = array_map(static fn (array $g): string => (string) $g[0], $at);
                $x = $f === null ? Text::num($m[1]) : $f($m);
                if ($x === null) {
                    return $m[0];
                }
                if ($x !== '') {
                    $v[$kind][$at[0][1]] = $x;
                }
                // (as many spaces as it is long, so that what follows stays where it was)
                return str_repeat(' ', strlen($m[0]));
            }, $w, -1, $n, PREG_OFFSET_CAPTURE) ?? $w;
        };
        // packs first, while the text still says where an "x5" stands ("Coils 0.17ohm x5" is a pack, "Coils - X6 0.17ohm" a model)
        foreach (['/\bpack\s*of\s*(\d{1,3})\b/iu', '/\bbox\s*of\s*(\d{1,3})\b/iu', '/\b(\d{1,3})\s*\/\s*pack\b/iu', '/\b(\d{1,3})\s*(?:[a-z]+\s+)?per\s+pack\b/iu',
            '/\b(\d{1,3})\s*-?\s*(?:packs?|pk|pcs|pieces|pouches)\b/iu', '/\bx\s*(\d{1,2})\s*(?=\)|$)/u', '/\(\s*x\s*(\d{1,2})\s*(?=\))/iu', '/\b(\d{1,2})\s*x\s*(?=pods?\b|coils?\b|\d)/iu'] as $re) {
            $take($re, 'pack');
        }
        // "70/30", "50-50", "70VG/30PG", "70% VG"
        $take('/\b(\d{1,3})\s*%?\s*vg\b(?:\s*[\/-]?\s*\d{1,3}\s*%?\s*pg\b)?|\b(\d{1,3})\s*%?\s*pg\b/iu', 'mix', static function (array $m) use (&$more, &$pg): string {
            if (($m[1] ?? '') === '') {
                $pg ??= (int) $m[2];
                return '';
            }
            $more['vg'] ??= (int) $m[1];
            return self::mix((int) $m[1]);
        });
        if ($pg !== null && !isset($more['vg']) && $pg <= 100) {
            $more['vg'] = 100 - $pg;
            $v['mix'][0] = self::mix($more['vg']);
        }
        $take('/\b(\d{2})\s*[\/-]\s*(\d{2})\b(?!\s*(?:mg|ml|%|k\b))/iu', 'mix', static fn (array $m): ?string => (int) $m[1] + (int) $m[2] === 100 ? self::mix((int) $m[1]) : null);
        $take('/\b(\d)\s*-?\s*in\s*-?\s*1\b/iu', 'in1');
        $take('/(?<![\d.])(\d+(?:[.,]\d+)?)\s*ohms?(?![a-z])/iu', 'ohm');
        $take('/(?<![\d.])(\d+(?:\.\d+)?)\s*mg(?:\s*(?:\/|\bper\b)\s*(ml|g|gram|pouch|portion))?(?![a-z])/iu', 'mg', static function (array $m) use (&$more): string {
            if (($m[2] ?? '') !== '') {
                $more['per'] ??= self::PER[Text::lower($m[2])];
            }
            return Text::num($m[1]);
        });
        $take('/(?<![\d.])(\d+(?:\.\d+)?)\s*%/u', 'mg', static fn (array $m): ?string => (float) $m[1] <= 5.0 ? Text::num((float) $m[1] * 10) : null);
        $take('/\b(?:zero\s*nic\w*|nic(?:otine)?[\s-]*free|no\s*nicotine)\b/iu', 'mg', static fn (): string => '0');
        $take('/(?<![\d.])(\d+(?:\.\d+)?)\s*ml\b/iu', 'ml');
        $take('/(?<![\d.])(\d{3,5})\s*mah\b/iu', 'mah');
        $take('/(?<![\d.])(\d+(?:\.\d+)?)\s*w(?:atts?)?\b/iu', 'watt');
        $take('/(?<![\d.])(\d{1,3}(?:,\d{3})+|\d+(?:\.\d+)?)\s*(k)?\s*\+?\s*puffs?\b/iu', 'puffs',
            static fn (array $m): string => Text::num((float) str_replace(',', '', $m[1]) * (($m[2] ?? '') === '' ? 1 : 1000)));
        // a bare 0.4 is an ohm ("Sakers Coils - 0.4 Mesh"), "6K" is 6000
        $take('/(?<![\d.])(0\.\d{1,2})(?![\d.])/u', 'ohm');
        $w = preg_replace_callback('/\b(\d{1,3}(?:\.\d)?)\s*k\b\+?/iu', static fn (array $m): string => ' ' . Text::num((float) $m[1] * 1000) . ' ', $w) ?? $w;
        foreach ($v as $kind => $xs) {
            ksort($xs);
            $v[$kind] = array_values($xs);
            // ("|" only after the same unit: "0.8ohm | 1.2ohm", not "Bar Juice 5000 | 20mg")
            if (isset(self::UNIT[$kind]) && preg_match('~\d\s*(?:(?:' . self::UNIT[$kind] . ')?\s*(?:[/,&+]|\band\b|\bor\b)|(?:' . self::UNIT[$kind] . ')\s*\|)\s*$~iu',
                substr($whole, 0, (int) array_key_last($xs))) === 1) {
                $more['listed'][$kind] = true;
            }
        }
        return [$v, $w, $more];
    }

    /** A VG/PG mix whose letters stand apart from its numbers ("70/30 VG/PG", "PG/VG: 30/70", "VG 70 PG 30") as "70VG/30PG", so that a number gets its own letters. */
    private static function mixLetters(string $s): string
    {
        foreach (['~\b(?<a>\d\d)\s*%?\s*[/:-]\s*(?<b>\d\d)\s*%?\s*(?<open>\()?\s*(?<x>[vp])g\s*[/:&-]?\s*(?<y>[vp])g\b(?(open)\s*\))~iu',
            '~\b(?<x>[vp])g\s*[/:&-]?\s*(?<y>[vp])g\s*:?\s*(?<a>\d\d)\s*%?\s*[/:-]\s*(?<b>\d\d)\b(?:\s*%)?~iu',
            '~(?<![\d%])(?<![\d%]\s)\b(?<x>[vp])g\s*[:-]?\s*(?<a>\d\d)\s*%?\s*[/,&-]?\s*(?<y>[vp])g\s*[:-]?\s*(?<b>\d\d)\b(?:\s*%)?~iu'] as $re) {
            $s = preg_replace_callback($re, static function (array $m): string {
                [$a, $b] = [(int) $m['a'], (int) $m['b']];
                $vg = strcasecmp($m['x'], 'v') === 0 ? $a : $b;
                return $a + $b !== 100 || strcasecmp($m['x'], $m['y']) === 0 ? $m[0] : sprintf(' %dVG/%dPG ', $vg, 100 - $vg);
            }, $s) ?? $s;
        }
        return $s;
    }

    /** A VG/PG mix by its larger half: "30/70" and "70/30" are written for one mix. */
    private static function mix(int $vg): string
    {
        return (string) max($vg, 100 - $vg);
    }

    /**
     * The words of a text (without its quantities), in order: t = the word as compared (lower case, accents aside), w = as written, soft = it
     * proves nothing (SOFT, or in brackets), empty = it says nothing (EMPTY), exact = it is compared only as it stands (a number, GLUED). A word in
     * other letters than ours is a word like any other.
     *
     * @return list<array{t: string, w: string, soft: bool, empty: bool, exact: bool}>
     */
    private static function words(string $s): array
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = preg_replace('/\b([a-z]+\d*)\+(?=\s|$)/iu', '$1 plus', $s) ?? $s;
        // an "x" that is a model's letter ("PnP X Replacement", "Luxe X Pro", "Uforce-X"), not "times" or "together with"
        $s = preg_replace('/(?<=[a-z])([\s-])x(?=\s*(?:[-|(,\/]|$))/iu', '$1xmodel', rtrim($s)) ?? $s;
        $out = [];
        $depth = 0;
        foreach (preg_split('/([()\[\]])/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
            if ($part === '(' || $part === '[') {
                $depth++;
                continue;
            }
            if ($part === ')' || $part === ']') {
                $depth = max(0, $depth - 1);
                continue;
            }
            // decimals stay one word ("2.0"), as Text::tokens() reads them; "#2" is the word 2
            foreach (preg_split('/(?:[^\p{L}\p{M}0-9.,]|(?<![0-9])[.,]|[.,](?![0-9]))+/u', str_replace('&', ' and ', $part), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
                $raw = str_replace(',', '.', $raw);
                $t = self::plain($raw);
                $t = preg_match('/^[a-z0-9.]+$/', $t) === 1 ? (Text::tokens($t)[0] ?? '') : $t;
                if ($t === '') {
                    continue;
                }
                $t = preg_match('/^\d+(?:\.\d+)?$/', $t) === 1 ? Text::num($t) : (self::SPELLING[$t] ?? $t);
                $out[] = ['t' => $t, 'w' => $raw === 'xmodel' ? 'X' : $raw, 'soft' => $depth > 0 || in_array($t, self::SOFT, true), 'empty' => self::isEmpty($t),
                    'exact' => preg_match('/\d/', $t) === 1 || preg_match(self::GLUED, $raw) === 1];
            }
        }
        // "X" before a word that is empty or a modifier is the model's too
        $n = count($out);
        foreach ($out as $i => $w) {
            if ($w['t'] === 'xmodel') {
                $out[$i]['t'] = 'x';
                $out[$i]['soft'] = $depth > 0;
            } elseif ($w['t'] === 'x' && $i > 0 && $i + 1 < $n && ($out[$i + 1]['empty'] || in_array($out[$i + 1]['t'], Normalizer::LINE_MODIFIERS, true))) {
                $out[$i]['soft'] = false;
            }
        }
        return $out;
    }

    /** Lower case, accents aside ("Crème Brûlée" -> "creme brulee"); letters that have no plain one stay. */
    private static function plain(string $s): string
    {
        static $map = [];
        if ($map === []) {
            foreach (self::ACCENTS as $plain => $letters) {
                $map += array_fill_keys(mb_str_split($letters), $plain);
            }
        }
        return strtr(preg_replace('/\p{Mn}+/u', '', Text::lower($s)) ?? Text::lower($s), $map);
    }

    private static function isEmpty(string $t): bool
    {
        if (in_array($t, self::EMPTY, true) || in_array(rtrim($t, 's'), self::EMPTY, true) || $t === 'pouches') {
            return true;
        }
        // "Replacment": one letter wrong in a long empty word
        if (strlen($t) >= 8 && !preg_match('/\d/', $t)) {
            foreach (self::EMPTY as $e) {
                if (strlen($e) >= 8 && self::oneEdit($t, $e)) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------------------------------
    // Comparing
    // ------------------------------------------------------------------------------------------

    /**
     * The quantities that differ, as people write them, and whether one of them proves two products (both sides say it, with no value in
     * common; or each says one of its own besides the values both say: "2ml/5ml Pod - 2ml" | "2ml/5ml Pod - 5ml").
     *
     * @return array{0: list<array{0: string, 1: ?string, 2: ?string}>, 1: bool}
     */
    private static function compareValues(array $a, array $b): array
    {
        $out = [];
        $proof = false;
        foreach (self::KINDS as $kind => $write) {
            $x = $a['values'][$kind] ?? [];
            $y = $b['values'][$kind] ?? [];
            // Each side's own value, when both are known, settles it: what else both names list is other options' ("0.8ohm/1.2ohm - 0.8ohm" |
            // "0.8ohm/1ohm - 0.8ohm"). A value that only one of them says besides, and the other is not known to have, still makes doubt.
            $ox = $a['own'][$kind] ?? null;
            $oy = $b['own'][$kind] ?? null;
            if ($ox !== null && $oy !== null) {
                $moreX = array_values(array_diff($x, [$ox], $y, $b['known_values'][$kind] ?? []));
                $moreY = array_values(array_diff($y, [$oy], $x, $a['known_values'][$kind] ?? []));
                if ($ox !== $oy) {
                    $proof = true;
                    $out[] = [$kind, sprintf($write, $ox), sprintf($write, $oy)];
                } elseif (($moreX === []) !== ($moreY === [])) {
                    $out[] = [$kind, $moreX === [] ? null : sprintf($write, end($moreX)), $moreY === [] ? null : sprintf($write, end($moreY))];
                }
                continue;
            }
            // a VG/PG mix both sides label is compared by its VG
            if ($kind === 'mix' && $a['vg'] !== null && $b['vg'] !== null) {
                if ($a['vg'] !== $b['vg']) {
                    // (a shop's attribute is no proof: two shops write one item's mix the other way round, "70/30" and "30/70" of one "PG/VG")
                    $proof = $proof || ($a['vg_named'] && $b['vg_named']);
                    $out[] = [$kind, $a['vg'] . 'VG/' . (100 - $a['vg']) . 'PG', $b['vg'] . 'VG/' . (100 - $b['vg']) . 'PG'];
                }
                continue;
            }
            if ($x === [] && $y === []) {
                continue;
            }
            $x = $ox !== null && $x !== [] ? [$ox] : $x;
            $say = static fn (array $v): string => sprintf($write, $kind === 'mix' ? end($v) . '/' . (100 - (int) end($v)) : (string) end($v));
            $all = static fn (array $v): string => implode('/', array_map(static fn (string $one): string => $say([$one]), array_values(array_unique($v))));
            if ($x === [] || $y === []) {
                // One name does not say it: what is known of that side besides answers (the option's attributes, the item's card).
                $said = $x === [] ? $y : $x;
                $known = self::known($kind, $said, $x === [] ? $a : $b);
                if (array_diff($said, $known) === []) {
                    continue;
                }
                if ($known === []) {
                    if (in_array($kind, self::LOOSE, true) || ($kind === 'pack' && array_unique($said) === ['1']) || ($kind === 'ml' && self::tenMl($a, $b, $said))) {
                        continue;
                    }
                    $out[] = [$kind, $x === [] ? null : $say($x), $y === [] ? null : $say($y)];
                    continue;
                }
                if (array_diff($known, $said) === []) {
                    // the other name lists it beside others ("10mg" | "20mg/10mg"): a doubt, and the whole list is said
                    $out[] = [$kind, $all($x === [] ? $known : $x), $all($y === [] ? $known : $y), true];
                    continue;
                }
                // (a pod's or a kit's size besides its name is often its page's: it proves nothing)
                $proof = $proof || ($kind !== 'ml' && !in_array($kind, self::LOOSE, true));
                $out[] = [$kind, $say($x === [] ? $known : $x), $say($y === [] ? $known : $y)];
                continue;
            }
            // what is left once the values both say are taken out: on both sides, it is their own ("2ml/5ml Pod - 2ml" | "2ml/5ml Pod - 5ml")
            $leftX = self::without($x, $y);
            $leftY = self::without($y, $x);
            if ($leftX !== [] && $leftY !== []) {
                $proof = $proof || !in_array($kind, self::LOOSE, true);
                $out[] = [$kind, $say($leftX), $say($leftY)];
            } elseif (($more = array_values(array_diff($leftX, $y))) !== []) {
                // (a value both say, said once more, is not what differs: "0.8ohm/1.2ohm - 0.8ohm" | "0.8ohm" lacks the 1.2ohm)
                $out[] = [$kind, $say($more), null];
            } elseif (($more = array_values(array_diff($leftY, $x))) !== []) {
                // (the option's own value is known: its name may list the others too)
                $out[] = $ox !== null ? [$kind, $say([$ox]), $all($y), true] : [$kind, null, $say($more)];
            }
        }
        // one strength per gram and per pouch is not one strength; a disposable is not a kit, nor pods for one
        if ($a['per'] !== null && $b['per'] !== null && $a['per'] !== $b['per'] && !in_array('mg', array_column($out, 0), true)) {
            $mg = static fn (array $s): string => ($s['own']['mg'] ?? (string) (($s['values']['mg'] ?? $s['known_values']['mg'] ?? [''])[0])) . 'mg/' . $s['per'];
            $out[] = ['per', $mg($a), $mg($b)];
        }
        if ($a['sort'] !== null && $b['sort'] !== null && $a['sort'][0] !== $b['sort'][0]) {
            $out[] = ['sort', $a['sort'][1], $b['sort'][1]];
        } elseif ($a['fill'] !== null && $b['fill'] !== null && $a['fill'] !== $b['fill']) {
            $out[] = ['sort', $a['fill'], $b['fill'], true];
        }
        return [$out, $proof];
    }

    /** What a side whose name does not say a quantity is known to hold of it; for puffs, the range number that is the other side's puffs. @return list<string> */
    private static function known(string $kind, array $said, array $side): array
    {
        $have = $side['known_values'][$kind] ?? [];
        if ($kind === 'puffs' && array_diff($said, $have) !== []) {
            return array_values(array_intersect($said, $side['numbers'])) ?: $have;
        }
        return $have;
    }

    /** A list without the values of another, one for one. @param list<string> $x @param list<string> $y @return list<string> */
    private static function without(array $x, array $y): array
    {
        foreach ($y as $v) {
            $i = array_search($v, $x, true);
            if ($i !== false) {
                unset($x[$i]);
            }
        }
        return array_values($x);
    }

    /** A liquid with nicotine is sold in 10ml bottles only (the law): "10ml" said on one side only says nothing. Pods and kits have a size of their own. */
    private static function tenMl(array $a, array $b, array $said): bool
    {
        return max($a['strength'], $b['strength']) > 0 && array_unique($said) === ['10'] && $a['liquid'] !== false && $b['liquid'] !== false && ($a['liquid'] || $b['liquid']);
    }

    /**
     * The words of one side the other side does not have, and those it has only in its card's range, each once.
     *
     * @param list<array<string, mixed>> $words
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function only(array $words, array $other): array
    {
        $out = $range = [];
        $n = count($words);
        // the words both sides say as they stand are each other's, as often as both say them: only what is left is compared letter by letter
        $theirs = array_count_values($other['seq']);
        $paired = array_filter(array_count_values(array_column($words, 't')), static fn (int $times, int|string $t): bool => ($theirs[$t] ?? 0) <= $times, ARRAY_FILTER_USE_BOTH);
        // words of the other side's range that this side says too
        $both = array_values(array_filter(array_intersect($other['range'], array_column($words, 't')), static fn (string $t): bool => strlen($t) >= 3));
        foreach ($words as $i => $w) {
            if ($w['empty'] || isset($out[$w['t']]) || isset($range[$w['t']]) || self::has($w['t'], $other, false, $w['exact'], $paired)) {
                continue;
            }
            // two words here, one there ("gun metal" | "gunmetal")
            $next = $i + 1 < $n ? $w['t'] . $words[$i + 1]['t'] : null;
            $last = $i > 0 ? $words[$i - 1]['t'] . $w['t'] : null;
            if (self::joined($next, $other, ['seq', 'known']) || self::joined($last, $other, ['seq', 'known'])) {
                continue;
            }
            // typed there as one with a word of the range ("Pink EditionAngel 1200" | "Angel 1200 - Pink Edition")
            foreach ($both as $r) {
                if (self::joined($w['t'] . $r, $other, ['seq']) || self::joined($r . $w['t'], $other, ['seq'])) {
                    continue 2;
                }
            }
            if (self::has($w['t'], $other, true, $w['exact'], $paired) || self::joined($next, $other, ['range']) || self::joined($last, $other, ['range'])) {
                $range[$w['t']] = $w + ['at' => $i];
            } else {
                $out[$w['t']] = $w + ['at' => $i];
            }
        }
        return [array_values($out), array_values($range)];
    }

    /** @param list<string> $where */
    private static function joined(?string $t, array $other, array $where): bool
    {
        foreach ($where as $k) {
            if ($t !== null && in_array($t, $other[$k], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a side has a word: in its name, or in what is known of it besides (its brand, its own choice, its flavour; with $range, its card's range too).
     * The word as it stands first; only then, and not for an exact one, letter by letter with what is left of that side.
     *
     * @param array<string, int> $paired the words that are the asking side's own already (only())
     */
    private static function has(string $t, array $side, bool $range = false, bool $exact = false, array $paired = []): bool
    {
        $in = $range ? ['seq', 'known', 'range'] : ['seq', 'known'];
        foreach ($in as $where) {
            if (in_array($t, $side[$where], true)) {
                return true;
            }
        }
        $left = self::MAX_LEFT;
        foreach ($in as $where) {
            foreach ($side[$where] as $i => $s) {
                if ((!$exact && !isset($side['exact'][$s]) && !isset($paired[$s]) && $left-- > 0 && self::alike($t, (string) $s))
                    || (isset($side[$where][$i + 1]) && $s . $side[$where][$i + 1] === $t)) {
                    return true;
                }
            }
        }
        // a number that is the side's puffs, and two words typed as one ("IceHayati")
        if (ctype_digit($t)) {
            return in_array($t, $side['values']['puffs'] ?? $side['known_values']['puffs'] ?? [], true);
        }
        $all = [...$side['seq'], ...$side['known'], ...($range ? $side['range'] : [])];
        for ($k = 3, $len = strlen($t); $k <= $len - 2; $k++) {
            if (in_array(substr($t, 0, $k), $all, true) && in_array(substr($t, $k), $all, true)) {
                return true;
            }
        }
        return false;
    }

    /** Two spellings of one word: the same, its plural, one letter wrong in a long word, or without its vowels ("blck"); a word with a number only as it is. */
    private static function alike(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (preg_match('/\d/', $a . $b) === 1) {
            return false;
        }
        $x = Text::stem($a);
        $y = Text::stem($b);
        if ($x === $y) {
            return true;
        }
        if (min(strlen($x), strlen($y)) >= 5 && max(strlen($x), strlen($y)) >= 6 && self::oneOff($x, $y)) {
            return true;
        }
        foreach ([[$x, $y], [$y, $x]] as [$short, $long]) {
            if (strlen($short) >= 4 && strlen($long) > strlen($short) && preg_match('/[aeiou]/', substr($short, 1)) !== 1
                && $short[0] . preg_replace('/[aeiou]/', '', substr($long, 1)) === $short) {
                return true;
            }
        }
        return false;
    }

    /**
     * One letter typed wrong. Not a letter more at the END, which is how makers name another model ("LuxeX" | "LuxeXR"), unless it is the last one
     * typed twice ("cloudd"); and never asked of a very long word (MAX_FUZZY).
     */
    private static function oneOff(string $x, string $y): bool
    {
        if (max(strlen($x), strlen($y)) > self::MAX_FUZZY || !self::oneEdit($x, $y)) {
            return false;
        }
        [$short, $long] = strlen($x) < strlen($y) ? [$x, $y] : [$y, $x];
        return strlen($short) === strlen($long) || !str_starts_with($long, $short) || $long[-1] === $long[-2];
    }

    /** Whether two words differ by at most one letter (wrong, missing, or two that changed places: Text::osa() of 1), read once, from the first that differs. */
    private static function oneEdit(string $x, string $y): bool
    {
        if (strlen($x) > strlen($y)) {
            [$x, $y] = [$y, $x];
        }
        $i = strspn($x ^ $y, "\0");
        return match (strlen($y) - strlen($x)) {
            0 => substr($x, $i + 1) === substr($y, $i + 1) || (substr($x, $i, 2) === strrev(substr($y, $i, 2)) && substr($x, $i + 2) === substr($y, $i + 2)),
            1 => substr($x, $i) === substr($y, $i + 1),
            default => false,
        };
    }

    /** A word without its plural; one with a number as it is ("RPM2S" is a model). */
    private static function stem(string $t): string
    {
        return preg_match('/\d/', $t) === 1 ? $t : Text::stem($t);
    }

    /**
     * The telling words both sides say, but one says once more, each side's (the brand's own words aside: "IVG Bar by IVG").
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function more(array $wa, array $wb, array $brand): array
    {
        $count = static function (array $ws): array {
            $c = [];
            foreach ($ws as $w) {
                $k = $w['exact'] ? $w['t'] : self::stem($w['t']);
                $c[$k] = ($c[$k] ?? 0) + 1;
            }
            return $c;
        };
        $ca = $count($wa);
        $cb = $count($wb);
        $brand = array_flip(array_map(self::stem(...), $brand));
        $side = static function (array $ws, array $mine, array $theirs) use ($brand): array {
            $out = [];
            foreach ($ws as $i => $w) {
                $k = $w['exact'] ? $w['t'] : self::stem($w['t']);
                if (!$w['soft'] && !$w['empty'] && !isset($brand[$k]) && isset($theirs[$k]) && $mine[$k] > $theirs[$k]) {
                    $out[$k] ??= $w + ['at' => $i];
                }
            }
            return array_values($out);
        };
        return [$side($wa, $ca, $cb), $side($wb, $cb, $ca)];
    }

    /** Whether the words that differ are two names of one range, as the matching knows them (Veto::PENDING_LINE_ALIASES). */
    private static function aliases(array $ha, array $hb): bool
    {
        $x = array_column($ha, 't');
        $y = array_column($hb, 't');
        foreach (Veto::PENDING_LINE_ALIASES as $al) {
            if ((array_diff($x, $al['a']) === [] && array_diff($y, $al['b']) === []) || (array_diff($x, $al['b']) === [] && array_diff($y, $al['a']) === [])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the one word that differs on each side may be one word written two ways, which proves nothing: a model's number with its first
     * letters left out ("V8 Baby" | "TFV8 Baby", "BM6000" | "6000"), or one letter typed wrong in a short word ("Xlim" | "Xlin").
     */
    private static function slip(array $ha, array $hb): bool
    {
        if (count($ha) !== 1 || count($hb) !== 1) {
            return false;
        }
        [$x, $y] = [$ha[0]['t'], $hb[0]['t']];
        if (preg_match('/\d/', $x . $y) !== 1) {
            return min(strlen($x), strlen($y)) >= 4 && !$ha[0]['exact'] && !$hb[0]['exact'] && self::oneOff($x, $y);
        }
        return preg_match('/^[a-z]*\d/', $x) === 1 && preg_match('/^[a-z]*\d/', $y) === 1 && (str_ends_with($x, $y) || str_ends_with($y, $x));
    }

    /**
     * The words as people read them: those that stand together in the name as one ("Black Edition"), at most MAX_WORDS words.
     *
     * @param list<array<string, mixed>> $words
     * @return list<string>
     */
    private static function said(array $words): array
    {
        $out = [];
        $last = -2;
        foreach (array_slice($words, 0, self::MAX_WORDS) as $w) {
            $text = mb_substr((string) $w['w'], 0, 40);
            if ($w['at'] === $last + 1) {
                $out[count($out) - 1] .= ' ' . $text;
            } else {
                $out[] = $text;
            }
            $last = $w['at'];
        }
        return $out;
    }
}
