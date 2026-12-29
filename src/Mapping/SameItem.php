<?php

declare(strict_types=1);

namespace CW\Mapping;

use CW\Matching\Normalizer;
use CW\Matching\Text;
use CW\Matching\Veto;

/**
 * Whether two names that share their details (ItemSuggestions::sameDetails(): brand family, flavour, strength, size, kind) are one product,
 * nearly one, or two (docs/decisions.md SX9; tracker CW-1333). The details alone said "the same" of "Finebar" and "Liora" pods (one brand,
 * one flavour) and of a 1.2ohm and a 0.8ohm pod: this class reads the two NAMES, word by word, and answers
 *
 *   other  proven to be two products: both names say an ohm, a size, a strength, a number of puffs, a pack or a VG/PG mix and they differ;
 *          or each name has a telling word the other lacks ("Finebar" | "Liora", "TPP" | "PnP", "F1" | "F2");
 *   same   the names agree but for words that say nothing about which product it is, their order and punctuation;
 *   near   everything else: a telling word, a size or an ohm on ONE side only ("RTA", "Mood", "Black Edition", "Expired"), or words that
 *          differ on both sides but prove nothing (SOFT, words in brackets). `condition`: all that differs is the state of the stock ("Expired",
 *          "Clearance stock") and only the option says it, which is nearly always one product.
 *
 * How a name is read (read()): the quantities are taken out of it first (values()), then its words, lower case. A word is there on the
 * other side when that side's name, or what is known of it besides (its brand, its card, the option's attributes), has it: the same word,
 * its plural, one letter typed wrong in a long word (never in a word with a number), written as two words or as one, or without its vowels
 * ("Blck Edtn"). A page's list of choices in both names ("F1/F2/F3/M1 - F1" | "F1/F2/F3/M1 - M1") is told apart by counting: the option's
 * own choice is said once more.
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
        'pouch', 'stick', 'tobacco', 'coil', 'cartridge', 'cart', 'system', 'starter', 'bottle', 'prefilled', 'pre', 'filled', 'refill', 'refillable', 'refilled',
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

    /** At most this many words of a side are kept in the answer (what a person is told). */
    private const MAX_WORDS = 4;

    /**
     * The answer for a pair: an option as a store names it (option()) and an item (item()), each read once.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array{look: string, here: list<string>, there: list<string>, twice_here: list<string>, twice_there: list<string>, values: list<array{0: string, 1: ?string, 2: ?string}>, telling: bool, condition: bool}
     *   here / there: the words only the option / only the item says, as written; twice_*: words one side says once more; values: [kind, here, there] as
     *   people write them (null: that side does not say it); telling: a word or a value that says which product it is differs (not only SOFT ones);
     *   condition: nearly the same, and all that differs is the state of the stock (CONDITION), which only the option says
     */
    public static function compare(array $a, array $b): array
    {
        [$values, $proof] = self::compareValues($a, $b);
        $telling = $proof;
        foreach ($values as $v) {
            $telling = $telling || ($v[1] !== null && $v[2] !== null);
        }

        $onlyA = self::only($a['words'], $b);
        $onlyB = self::only($b['words'], $a);
        $hard = static fn (array $ws): array => array_values(array_filter($ws, static fn (array $w): bool => !$w['soft']));
        $ha = $hard($onlyA);
        $hb = $hard($onlyB);
        // "4 in 1" is a model's word too
        $in1 = array_values(array_filter($values, static fn (array $v): bool => $v[0] === 'in1'))[0] ?? null;
        $modelA = $ha !== [] || ($in1[1] ?? null) !== null;
        $modelB = $hb !== [] || ($in1[2] ?? null) !== null;
        if ($modelA && $modelB && !self::aliases($ha, $hb) && !self::slip($ha, $hb)) {
            $proof = true;
        }
        $telling = $telling || $ha !== [] || $hb !== [];

        // a word both say, said once more on one side: the option's own choice of a page's list, or a mix of two flavours
        [$moreA, $moreB] = self::more($a['words'], $b['words'], array_merge($a['family'], $b['family']));
        if ($moreA !== [] && $moreB !== []) {
            $proof = true;
            $telling = true;
        }
        $flavour = array_flip(array_map(Text::stem(...), array_merge($a['flavour'], $b['flavour'])));
        $twice = static fn (array $ws): array => array_values(array_filter($ws, static fn (array $w): bool => isset($flavour[Text::stem($w['t'])])));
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
        $facts = [];
        foreach ($attrs as $a) {
            $v = Text::clean(is_scalar($a['value'] ?? null) ? (string) $a['value'] : '');
            if ((int) ($a['is_variable'] ?? 1) === 1) {
                $known[] = $v;
            } else {
                $facts[] = $v;
            }
        }
        $family = self::brand((string) ($p['brand'] ?? ''));
        // An option title of its own ("Banana Ice / 10mg") is read with its page's name; one that names the product already is the whole
        // name, and the page's other words (its list of choices) are other options'.
        $page = $variant !== '' && $product !== '' && !self::whole($variant, $product, $family) ? $product : '';
        return self::read($variant === '' ? $product : $variant, $page, $known, $facts, $card, $family);
    }

    /**
     * An item as compare() reads it: an sku row (name, brand, line, flavour, strength_mg, volume_ml, puffs, pack_units).
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed> read()'s side
     */
    public static function item(array $s): array
    {
        return self::read(Text::clean((string) ($s['name'] ?? '')), '', [(string) ($s['brand'] ?? '')], [], $s, self::brand((string) ($s['brand'] ?? '')));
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
     * One side, read: values (the quantities its name says), known_values (those known of it besides), words (its name's, in order), seq
     * (their texts), known (the words known of it besides), numbers (of its range), flavour (its card's flavour words), strength, family.
     *
     * @param list<string> $known texts about the thing itself (its brand, the option's own choice)
     * @param list<string> $facts texts of its page, read for their quantities only
     * @param array<string, mixed> $card
     * @param list<string> $family the brand's telling words
     * @return array<string, mixed>
     */
    private static function read(string $name, string $page, array $known, array $facts, array $card, array $family): array
    {
        [$values, $rest] = self::values($name);
        $words = self::words($rest);
        if ($page !== '') {
            [$pv, $pr] = self::values($page);
            $values += $pv;
            $words = array_merge(self::words($pr), $words);
        }
        [$kv, $kr] = self::values(implode(' | ', [...$known, (string) ($card['line'] ?? ''), (string) ($card['flavour'] ?? '')]));
        $kv += self::values(implode(' | ', $facts))[0];
        $besides = array_column(self::words($kr), 't');
        // what the card says of the quantities a name leaves out
        foreach (['mg' => 'strength_mg', 'ml' => 'volume_ml', 'puffs' => 'puffs', 'pack' => 'pack_units'] as $k => $field) {
            if (($card[$field] ?? null) !== null && $card[$field] !== '') {
                $kv[$k] = [Text::num((string) $card[$field])];
            }
        }
        $seq = array_column($words, 't');
        $numbers = [];
        foreach ([...$seq, ...$besides] as $t) {
            if (preg_match('/^[a-z]*(\d{3,})[a-z]*$/', $t, $m) === 1) {
                $numbers[] = $m[1];
            }
        }
        return ['values' => $values, 'known_values' => $kv, 'words' => $words, 'seq' => $seq, 'known' => $besides, 'numbers' => $numbers,
            'flavour' => Text::tokens(self::plain((string) ($card['flavour'] ?? ''))), 'strength' => (float) ($card['strength_mg'] ?? 0), 'family' => $family];
    }

    /**
     * The quantities a text says, by kind (every value in its order), and the text without them.
     *
     * @return array{0: array<string, list<string>>, 1: string}
     */
    private static function values(string $s): array
    {
        $w = ' ' . (preg_replace('/\br\s*(?:and|&|n)\s*m\b/iu', 'RandM', $s) ?? $s) . ' ';
        $w = preg_replace('/\b(?:e[\s-]*liquids?|e[\s-]*juice|vape\s*juice|(?:type|usb)[\s-]*c)\b/iu', ' ', $w) ?? $w;
        $w = preg_replace("/'(?=s\\b)/iu", '', $w) ?? $w;
        $v = [];
        $take = static function (string $re, string $kind, ?callable $f = null) use (&$w, &$v): void {
            $w = preg_replace_callback($re, static function (array $m) use (&$v, $kind, $f): string {
                $x = $f === null ? Text::num($m[1]) : $f($m);
                if ($x === null) {
                    return $m[0];
                }
                if ($x !== '') {
                    $v[$kind][] = $x;
                }
                return ' ';
            }, $w) ?? $w;
        };
        // packs first, while the text still says where an "x5" stands ("Coils 0.17ohm x5" is a pack, "Coils - X6 0.17ohm" a model)
        foreach (['/\bpack\s*of\s*(\d{1,3})\b/iu', '/\bbox\s*of\s*(\d{1,3})\b/iu', '/\b(\d{1,3})\s*\/\s*pack\b/iu', '/\b(\d{1,3})\s*(?:[a-z]+\s+)?per\s+pack\b/iu',
            '/\b(\d{1,3})\s*-?\s*(?:packs?|pk|pcs|pieces|pouches)\b/iu', '/\bx\s*(\d{1,2})\s*(?=\)|$)/u', '/\(\s*x\s*(\d{1,2})\s*(?=\))/iu', '/\b(\d{1,2})\s*x\s*(?=pods?\b|coils?\b|\d)/iu'] as $re) {
            $take($re, 'pack');
        }
        // "70/30", "50-50", "70VG/30PG", "70% VG"
        $take('/\b(\d{1,3})\s*%?\s*vg\b(?:\s*[\/-]?\s*\d{1,3}\s*%?\s*pg\b)?|\b\d{1,3}\s*%?\s*pg\b/iu', 'mix', static fn (array $m): string => ($m[1] ?? '') === '' ? '' : self::mix((int) $m[1]));
        $take('/\b(\d{2})\s*[\/-]\s*(\d{2})\b(?!\s*(?:mg|ml|%|k\b))/iu', 'mix', static fn (array $m): ?string => (int) $m[1] + (int) $m[2] === 100 ? self::mix((int) $m[1]) : null);
        $take('/\b(\d)\s*-?\s*in\s*-?\s*1\b/iu', 'in1');
        $take('/(?<![\d.])(\d+(?:[.,]\d+)?)\s*ohms?(?![a-z])/iu', 'ohm');
        $take('/(?<![\d.])(\d+(?:\.\d+)?)\s*mg(?:\s*\/\s*(?:ml|g|pouch))?(?![a-z])/iu', 'mg');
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
        return [$v, $w];
    }

    /** A VG/PG mix by its larger half: "30/70" and "70/30" are written for one mix. */
    private static function mix(int $vg): string
    {
        return (string) max($vg, 100 - $vg);
    }

    /**
     * The words of a text (without its quantities), in order: t = the word as compared (lower case, accents aside), w = as written, soft = it
     * proves nothing (SOFT, or in brackets), empty = it says nothing (EMPTY). A word in other letters than ours is a word like any other.
     *
     * @return list<array{t: string, w: string, soft: bool, empty: bool}>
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
                $out[] = ['t' => $t, 'w' => $raw === 'xmodel' ? 'X' : $raw, 'soft' => $depth > 0 || in_array($t, self::SOFT, true), 'empty' => self::isEmpty($t)];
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
                if (strlen($e) >= 8 && Text::osa($t, $e, 1) <= 1) {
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
            if ($x === [] && $y === []) {
                continue;
            }
            $say = static fn (array $v): string => sprintf($write, $kind === 'mix' ? end($v) . '/' . (100 - (int) end($v)) : (string) end($v));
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
                $out[] = [$kind, null, $say($more)];
            }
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

    /** A liquid with nicotine is sold in 10ml bottles only (the law): "10ml" said on one side only says nothing. */
    private static function tenMl(array $a, array $b, array $said): bool
    {
        return max($a['strength'], $b['strength']) > 0 && array_unique($said) === ['10'];
    }

    /** The words of one side the other side does not have, each once. @param list<array<string, mixed>> $words @return list<array<string, mixed>> */
    private static function only(array $words, array $other): array
    {
        $out = [];
        $n = count($words);
        foreach ($words as $i => $w) {
            if ($w['empty'] || isset($out[$w['t']]) || self::has($w['t'], $other)) {
                continue;
            }
            // two words here, one there ("gun metal" | "gunmetal")
            if (($i + 1 < $n && self::joined($w['t'] . $words[$i + 1]['t'], $other)) || ($i > 0 && self::joined($words[$i - 1]['t'] . $w['t'], $other))) {
                continue;
            }
            $out[$w['t']] = $w + ['at' => $i];
        }
        return array_values($out);
    }

    private static function joined(string $t, array $other): bool
    {
        return in_array($t, $other['seq'], true) || in_array($t, $other['known'], true);
    }

    /** Whether a side has a word: in its name, or in what is known of it besides. */
    private static function has(string $t, array $side): bool
    {
        foreach (['seq', 'known'] as $where) {
            foreach ($side[$where] as $i => $s) {
                if (self::alike($t, (string) $s) || (isset($side[$where][$i + 1]) && $s . $side[$where][$i + 1] === $t)) {
                    return true;
                }
            }
        }
        // a number that is the side's puffs, and two words typed as one ("IceHayati")
        if (ctype_digit($t)) {
            return in_array($t, $side['values']['puffs'] ?? $side['known_values']['puffs'] ?? [], true);
        }
        $all = [...$side['seq'], ...$side['known']];
        for ($k = 3, $len = strlen($t); $k <= $len - 3; $k++) {
            if (in_array(substr($t, 0, $k), $all, true) && in_array(substr($t, $k), $all, true)) {
                return true;
            }
        }
        return false;
    }

    /** Two spellings of one word: the same, its plural, one letter wrong in a long word without a number, or without its vowels ("blck"). */
    private static function alike(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $x = Text::stem($a);
        $y = Text::stem($b);
        if ($x === $y) {
            return true;
        }
        if (preg_match('/\d/', $x . $y) === 1) {
            return false;
        }
        if (min(strlen($x), strlen($y)) >= 5 && max(strlen($x), strlen($y)) >= 6 && Text::osa($x, $y, 1) <= 1) {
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
     * The telling words both sides say, but one says once more, each side's (the brand's own words aside: "IVG Bar by IVG").
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function more(array $wa, array $wb, array $brand): array
    {
        $count = static function (array $ws): array {
            $c = [];
            foreach ($ws as $w) {
                $c[Text::stem($w['t'])] = ($c[Text::stem($w['t'])] ?? 0) + 1;
            }
            return $c;
        };
        $ca = $count($wa);
        $cb = $count($wb);
        $brand = array_flip(array_map(Text::stem(...), $brand));
        $side = static function (array $ws, array $mine, array $theirs) use ($brand): array {
            $out = [];
            foreach ($ws as $i => $w) {
                $k = Text::stem($w['t']);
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
            return min(strlen($x), strlen($y)) >= 4 && Text::osa($x, $y, 1) <= 1;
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
