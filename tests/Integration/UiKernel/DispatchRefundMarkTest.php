<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Clock;
use CW\Db;
use CW\Profit\OrderSnapshots;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;
use CW\Tests\Support\UiResponse;
use CW\Ui\Kernel;
use CW\Ui\SalesViews;

/**
 * CW-1208 (the owner, 2 Dec 2026: "Yes, build it"): Sales > Shipments (Dispatch) marks a paid order the shop refunded while CW still holds
 * its items to send, through the real /ui kernel as cw_app. A waiting unit is tied to its sale line by the shop's line id (one line = one
 * unit); a whole refunded line says the items will not be sent and to cancel them in the shop's admin; a part refund, the order-level refund
 * and a refund CW cannot tie say "please check"; a line the shop cancelled while CW still holds its unit (a lost cancel, R1) says so; a
 * refund on a sent, cancelled or returned unit, a delivery refund, a free line and an order with no refund say nothing; Hayati Vapes
 * (orders_only) is never marked or counted. Above the list, for the store chosen, each kind apart and only when not zero ("Refunded, to
 * cancel: N orders, M items", "Part refunded, to check: K orders", "Cancelled on the shop, still held: N orders, M items", R1) with a link
 * to those orders only; nothing when there are none. The page's statements
 * and time at November's size. Every order is made by the engine (reserve, commit, ship, cancel, return) and every money record by the
 * snapshot service, never by an INSERT (but Hayati's, which the service refuses, and the size test's). The wording added by the release is
 * written here as literals (the file runs on the base and fails there on its assertions).
 */
final class DispatchRefundMarkTest extends KernelUiTestCase
{
    private const DISPATCH = '/ui/stock/sales/dispatch';
    private const CANCEL_MANY = 'These items will not be sent. Cancel them in the shop\'s admin to free the stock.';
    private const CANCEL_ONE = 'This item will not be sent. Cancel it in the shop\'s admin to free the stock.';
    private const LOST = 'Cancelled on the shop but still held here - tell the office.';

    private Caller $vpg;
    private Caller $vb;
    private Caller $ef;
    private Caller $hy;
    private \DateTimeImmutable $real;

    protected function setUp(): void
    {
        parent::setUp();
        // The page reads the real clock (late, today), so the engine works at the real time here.
        $this->now = Clock::now();
        $this->real = $this->now;
    }

    /** @return array<string, mixed> one shop line of a snapshot (one unit) */
    private static function sl(string $id, int $price, int $refund = 0, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => '40123', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false,
            'refund_inc' => $refund, 'free' => false];
    }

    /** The shop's money snapshot of one order, stored by the service the API uses. @param list<array<string, mixed>> $lines */
    private function snap(Caller $site, string $ref, array $lines, array $over = []): void
    {
        $at = Clock::iso(Clock::db($this->real->modify('-1 hour')));
        $raw = $over + ['v' => 1, 'version' => 1000, 'order_no' => $ref, 'status' => 'processing', 'placed_at' => $at, 'paid_at' => $at, 'gateway' => 'globalpay',
            'currency' => 'GBP', 'parent_ref' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 0, 'parcels' => []];
        self::assertSame('stored', (new OrderSnapshots(self::$db))->store((int) $site->channelId, $ref, $raw, 'api')['result'], $ref);
    }

    /** Reserve, then pay. @param list<array<string, mixed>> $lines */
    private function paid(Caller $site, string $ref, array $lines): void
    {
        $this->ok($this->reserve($site, $ref, $lines));
        $this->ok($this->commit($site, $ref, $lines));
    }

    /** A dispatch time today in UK time and not after now. */
    private function sentAt(): string
    {
        $today = Clock::fromDb(SalesViews::since($this->real)['today']);
        $t = $this->real->modify('-1 minute');
        return Clock::iso(Clock::db($t < $today ? $today : $t)) ?? '';
    }

    /** @return list<string> */
    private static function units(string $first, int $n): array
    {
        return array_map(static fn (int $i): string => (string) ((int) $first + $i), range(0, $n - 1));
    }

    /**
     * Three websites and Hayati Vapes, every order paid now (on time):
     *   VPG 1376920  2 units waiting, both lines refunded in full (2 x £5.34)              -> Refunded £10.68 (2 items)
     *   VB  42045    20 units waiting, every line refunded in full (£64.52 in all)         -> Refunded £64.52 (20 items)
     *   VPG 1376921  1 unit waiting, its £12.99 line refunded £5                          -> Part refunded £5.00
     *   VPG 1376922  1 unit sent and refunded in full, 1 waiting not refunded              -> nothing
     *   VPG 1376923  1 unit waiting, no refund (a normal order)                            -> nothing
     *   VPG 1376924  1 unit cancelled in CW, 1 the shop cancelled (still waiting in CW),
     *                both refunded; 1 waiting not refunded                                 -> Cancelled on the shop but still held (R1)
     *   VPG 1376925  2 units waiting, £3 refunded on the order, not on a line              -> Part refunded £3.00
     *   VPG 1376926  1 unit waiting, the delivery refunded                                 -> nothing
     *   VPG 1376927  a free line and a paid line waiting, no refund                        -> nothing
     *   VPG 1376928  2 units waiting, one has no line of its own; a line no unit CW
     *                knows refunded £2.50                                                  -> Part refunded £2.50
     *   VPG 1376929  2 units waiting: one line refunded in full (£6), one in part (£1)     -> Refunded £6.00 (1 item) + Part refunded £1.00
     *   VPG 1376930  1 unit sent, returned and refunded in full, 1 waiting not refunded    -> nothing
     *   VPG 1376931  1 unit waiting, no money record yet                                   -> nothing
     *   VPG 1376932  4 units waiting: one line refunded in full (£6), one in part (£1), one
     *                the shop cancelled, one plain: the three marks on one row (R1)        -> all three
     *   VPG 1376933  1 unit cancelled in CW and on the shop, 1 waiting, no refund          -> nothing (R1: not a lost cancel)
     *   EF  5550001  1 unit waiting, no refund                                             -> nothing
     *   EF  5550002  1 unit waiting, its £6.99 line refunded £2                           -> Part refunded £2.00
     *   HY  W900.1   1 unit waiting, a money record with a full refund (the service refuses one: written here as it could never be)
     *                                                                                      -> nothing, never counted
     */
    private function orders(): void
    {
        $this->vpg = $this->site('vapeandgo', 'live');
        $this->vb = $this->site('vapebig', 'live');
        $this->ef = $this->site('electrofag', 'live');
        $this->hy = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$this->hy->channelId]);
        $a = $this->item('strict', 500, 'Alpha liquid 10ml');
        foreach ([$this->vpg, $this->vb, $this->ef] as $site) {
            $this->listing($site, '40123', $a);
        }
        $sent = $this->sentAt();

        $this->paid($this->vpg, '1376920', [self::line('40123', '7101', '7102')]);
        $this->snap($this->vpg, '1376920', [self::sl('7101', 534, 534), self::sl('7102', 534, 534)]);

        $vb = self::units('8001', 20);
        $this->paid($this->vb, '42045', [self::line('40123', ...$vb)]);
        $this->snap($this->vb, '42045', array_map(static fn (string $u): array => $u === '8020' ? self::sl($u, 315, 315) : self::sl($u, 323, 323), $vb));

        $this->paid($this->vpg, '1376921', [self::line('40123', '7201')]);
        $this->snap($this->vpg, '1376921', [self::sl('7201', 1299, 500)]);

        $this->paid($this->vpg, '1376922', [self::line('40123', '7301', '7302')]);
        $this->ok($this->ship($this->vpg, '1376922', ['7301'], $sent));
        $this->snap($this->vpg, '1376922', [self::sl('7301', 699, 699), self::sl('7302', 699)]);

        $this->paid($this->vpg, '1376923', [self::line('40123', '7351')]);
        $this->snap($this->vpg, '1376923', [self::sl('7351', 699)]);

        $this->paid($this->vpg, '1376924', [self::line('40123', '7401', '7402', '7403')]);
        $this->ok($this->res->cancel($this->vpg, '1376924', ['7401'], true, $this->key('cancel')));
        $this->snap($this->vpg, '1376924', [self::sl('7401', 450, 450, ['cancelled' => true]), self::sl('7402', 450, 450, ['cancelled' => true]), self::sl('7403', 450)]);

        $this->paid($this->vpg, '1376925', [self::line('40123', '7501', '7502')]);
        $this->snap($this->vpg, '1376925', [self::sl('7501', 999), self::sl('7502', 999)], ['order_refund_inc' => 300]);

        $this->paid($this->vpg, '1376926', [self::line('40123', '7601')]);
        $this->snap($this->vpg, '1376926', [self::sl('7601', 999)], ['delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 399,
            'refund_inc' => 399]]);

        $this->paid($this->vpg, '1376927', [self::line('40123', '7701', '7702')]);
        $this->snap($this->vpg, '1376927', [self::sl('7701', 0, 0, ['free' => true]), self::sl('7702', 999)]);

        $this->paid($this->vpg, '1376928', [self::line('40123', '7801', '7802')]);
        $this->snap($this->vpg, '1376928', [self::sl('7801', 999), self::sl('7899', 250, 250)]);

        $this->paid($this->vpg, '1376929', [self::line('40123', '7901', '7902')]);
        $this->snap($this->vpg, '1376929', [self::sl('7901', 600, 600), self::sl('7902', 800, 100)]);

        $this->paid($this->vpg, '1376930', [self::line('40123', '7951', '7952')]);
        $this->ok($this->ship($this->vpg, '1376930', ['7951'], $sent));
        $this->ok($this->res->returnUnits($this->vpg, '1376930', ['7951'], $this->key('return')));
        $this->snap($this->vpg, '1376930', [self::sl('7951', 699, 699), self::sl('7952', 699)]);

        $this->paid($this->vpg, '1376931', [self::line('40123', '7981')]);

        $this->paid($this->vpg, '1376932', [self::line('40123', '7991', '7992', '7993', '7994')]);
        $this->snap($this->vpg, '1376932', [self::sl('7991', 600, 600), self::sl('7992', 800, 100), self::sl('7993', 450, 0, ['cancelled' => true]), self::sl('7994', 450)]);

        $this->paid($this->vpg, '1376933', [self::line('40123', '7995', '7996')]);
        $this->ok($this->res->cancel($this->vpg, '1376933', ['7995'], true, $this->key('cancel')));
        $this->snap($this->vpg, '1376933', [self::sl('7995', 450, 0, ['cancelled' => true]), self::sl('7996', 450)]);

        $this->paid($this->ef, '5550001', [self::line('40123', '9001')]);
        $this->snap($this->ef, '5550001', [self::sl('9001', 699)]);

        $this->paid($this->ef, '5550002', [self::line('40123', '9002')]);
        $this->snap($this->ef, '5550002', [self::sl('9002', 699, 200)]);

        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]);
        $this->ok($this->commit($this->hy, 'W900.1', [self::line($code, 'W900.1.1')], 'unreserved'));
        $this->hayatiMoney();
        $this->changedAgo('-1 hour');
    }

    /** combined-0421 (the lost cancels' grace): every unit and shop line (or only $ids) last changed at real time + $ago. @param list<string> $ids */
    private function changedAgo(string $ago, array $ids = []): void
    {
        $t = Clock::db($this->real->modify($ago));
        $in = $ids === [] ? '' : ' WHERE unit_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        self::$db->exec('UPDATE reservation_unit SET updated_at = ?' . $in, [$t, ...$ids]);
        self::$db->exec('UPDATE sale_line SET updated_at = ?' . str_replace('unit_id', 'line_id', $in), [$t, ...$ids]);
    }

    /** Hayati's order W900.1 with a full refund on its unit's line, as the snapshot service never writes one (HY7). */
    private function hayatiMoney(): void
    {
        $now = Clock::db($this->real);
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, status, placed_at, paid_at, day, vat_bp, line_count, units, goods_inc, line_refund_inc, "
            . "snapshot_version, first_at, updated_at) VALUES (?, 'W900.1', '', 'processing', ?, ?, ?, 2000, 1, 1, 999, 999, 1, ?, ?)",
            [$this->hy->channelId, $now, $now, substr($now, 0, 10), $now, $now]);
        self::$db->exec("INSERT INTO sale_line (channel_id, line_id, order_ref, variant_id, qty, units, price_inc, refund_inc, updated_at) "
            . "VALUES (?, 'W900.1.1', 'W900.1', '1', 1, 1, 999, 999, ?)", [$this->hy->channelId, $now]);
    }

    /** Hayati's money rows taken away again (the invariants: an orders_only shop has none, HY12). */
    private function noHayatiMoney(): void
    {
        self::$db->exec("DELETE FROM sale_line WHERE channel_id = ? AND order_ref = 'W900.1'", [$this->hy->channelId]);
        self::$db->exec("DELETE FROM sale_order WHERE channel_id = ? AND order_ref = 'W900.1'", [$this->hy->channelId]);
    }

    /** @param array<string, string> $query */
    private function page(KernelBrowser $web, array $query = []): UiResponse
    {
        $r = $web->get(self::DISPATCH, $query);
        self::assertSame(200, $r->status, json_encode($query) . ' ' . $r->describe());
        return $r;
    }

    private static function squash(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @return list<string> the waiting orders' references, in the list's order */
    private static function refs(UiResponse $r): array
    {
        return array_map('strval', array_keys(self::marks($r)));
    }

    /** @return array<string, list<string>> each waiting order's reference => the refund marks under its number, in order */
    private static function marks(UiResponse $r): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query('//table[contains(@class, "dispatch-waiting")]/tbody/tr/th') as $th) {
            $ref = self::squash((string) $xp->evaluate('string(a[contains(@class, "row-link")])', $th));
            $out[$ref] = array_map(static fn (\DOMNode $s): string => self::squash((string) $s->textContent),
                iterator_to_array($xp->query('span[contains(@class, "refund-mark")]', $th)));
        }
        return $out;
    }

    /** @return array{0: string, 1: list<array{0: string, 1: string}>}|null the count line above the list and its links [words, href]; null: none */
    private static function heldNote(UiResponse $r): ?array
    {
        $xp = new \DOMXPath($r->dom());
        $box = $xp->query('//main//div[contains(@class, "refund-held")]')->item(0);
        if ($box === null) {
            return null;
        }
        $links = array_map(static fn (\DOMElement $a): array => [self::squash((string) $a->textContent), $a->getAttribute('href')],
            iterator_to_array($xp->query('.//a', $box)));
        return [self::squash((string) $box->textContent), $links];
    }

    public function testTheMarksSayWhatTheShopRefundedOfWhatCwStillHolds(): void
    {
        $this->orders();
        try {
            $web = $this->signIn($this->uiUser('warehouse'));
            $page = $this->page($web);
            self::assertSame([
                '1376920' => ['Refunded £10.68 (2 items). ' . self::CANCEL_MANY],
                '42045' => ['Refunded £64.52 (20 items). ' . self::CANCEL_MANY],
                '1376921' => ['Part refunded £5.00 - please check.'],
                '1376922' => [],
                '1376923' => [],
                '1376924' => [self::LOST],
                '1376925' => ['Part refunded £3.00 - please check.'],
                '1376926' => [],
                '1376927' => [],
                '1376928' => ['Part refunded £2.50 - please check.'],
                '1376929' => ['Refunded £6.00 (1 item). ' . self::CANCEL_ONE, 'Part refunded £1.00 - please check.'],
                '1376930' => [],
                '1376931' => [],
                '1376932' => ['Refunded £6.00 (1 item). ' . self::CANCEL_ONE, 'Part refunded £1.00 - please check.', self::LOST],
                '1376933' => [],
                '5550001' => [],
                '5550002' => ['Part refunded £2.00 - please check.'],
                'W900.1' => [],
            ], self::marks($page), 'whole refunded unsent lines: the cancel words with the amount and items; the rest "please check"; a line the shop '
                . 'cancelled while CW holds its unit: the lost cancel (R1), not when CW cancelled the unit too; nothing for a refund on a sent, cancelled or '
                . 'returned unit, a delivery refund, a free line, no refund or no money record; Hayati never');
            // The row keeps its own cells: the units still waiting (all 20 of Vape Big's), its store, on time.
            $xp = new \DOMXPath($page->dom());
            $row = static function (string $ref) use ($xp): string {
                foreach ($xp->query('//table[contains(@class, "dispatch-waiting")]/tbody/tr') as $tr) {
                    if (self::squash((string) $xp->evaluate('string(th/a[contains(@class, "row-link")])', $tr)) === $ref) {
                        return self::squash((string) $tr->textContent);
                    }
                }
                return '';
            };
            self::assertStringEndsWith(' 20', $row('42045'));
            self::assertStringEndsWith(' 1', $row('1376922'), 'the unit sent is not waiting');
            self::assertStringContainsString('Hayati Vapes', $row('W900.1'), 'Hayati\'s order is on the list as before, unmarked');
            // The mark is a line under the order's number (its own class; the page's warning ink in app.css), never a pill or a style.
            foreach (['refund-full' => 4, 'refund-check' => 6, 'refund-lost' => 2] as $class => $n) {
                self::assertSame($n, $xp->query('//table[contains(@class, "dispatch-waiting")]//th/span[contains(@class, "o-sub") and contains(@class, "refund-mark") and contains(@class, "'
                    . $class . '")]')->length, $class);
            }
            // R1, the phone width with the three marks on one row: each a block line (o-sub) of the order's cell, in the row's order, the cell the
            // card's first column (table.stack .c-head, beside the status pill's own column); every mark rule wraps and none says nowrap.
            $three = $xp->query('//table[contains(@class, "dispatch-waiting")]/tbody/tr[th/a[normalize-space(.) = "1376932"]]/th/*');
            self::assertSame(['a', 'span', 'span', 'span'], array_map(static fn (\DOMElement $el): string => $el->tagName, iterator_to_array($three)));
            self::assertSame(['refund-full', 'refund-check', 'refund-lost'], array_map(static fn (\DOMElement $el): string => (string) preg_replace('/^.*\b(refund-(?:full|check|lost))\b.*$/',
                '$1', $el->getAttribute('class')), array_slice(iterator_to_array($three), 1)));
            self::assertSame(0, $xp->query('//main//*[@style]')->length, 'no inline style');
            $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
            self::assertMatchesRegularExpression('/table\.board \.o-sub\.refund-mark \{[^}]*white-space: normal;[^}]*\}/', $css, 'the mark wraps inside its cell (a phone too)');
            self::assertMatchesRegularExpression('/table\.board \.o-sub\.refund-mark \{[^}]*color: var\(--needs-ink\)/', $css, 'in a CW token');
            self::assertMatchesRegularExpression('/table\.board \.o-sub\.refund-lost \{[^}]*color: var\(--[a-z-]+\)/', $css, 'the lost cancel in a CW token of its own');
            self::assertSame(1, preg_match('/^\s*table\.stack \.c-head, table\.rtable \.c-head \{ grid-column: 1;/m', $css), 'a phone card: the order\'s cell is the first column');
            preg_match_all('/^table\.board \.o-sub\.refund-[a-z]+[^{]*\{[^}]*\}/m', $css, $rules);
            self::assertCount(5, $rules[0], 'the mark rules');
            self::assertSame([], array_values(array_filter($rules[0], static fn (string $r): bool => str_contains($r, 'nowrap'))), 'no mark rule keeps a line from wrapping');
            // Read only: still no form that posts.
            self::assertSame(0, $xp->query('//main//form[translate(@method, "POST", "post") = "post"]')->length);
            // The gate can fail: the same Hayati rows on a website would be marked; only the shop's kind keeps them out.
            self::$db->exec("UPDATE channel SET kind = 'site' WHERE id = ?", [$this->hy->channelId]);
            self::assertSame(['Refunded £9.99 (1 item). ' . self::CANCEL_ONE], self::marks($this->page($web))['W900.1'] ?? null);
            self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$this->hy->channelId]);
            self::assertSame([], self::marks($this->page($web))['W900.1'] ?? null);
        } finally {
            self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$this->hy->channelId]);
            $this->noHayatiMoney();
        }
    }

    /**
     * combined-0421 (the final review, top model Low 1): "Cancelled on the shop, still held" only when the shop's line AND CW's unit were both
     * last changed more than 15 minutes ago (an item staff just un-cancelled, a cancel still in the shop's outbox), in the mark and the count.
     */
    public function testALostCancelIsShownOnlyWhenTheLineAndTheUnitWereQuietForFifteenMinutes(): void
    {
        $this->orders();
        try {
            $web = $this->signIn($this->uiUser('warehouse'));
            self::assertSame([self::LOST], self::marks($this->page($web))['1376924'] ?? null, 'both quiet for an hour: marked');
            $count = static fn (UiResponse $p): string => (string) (self::heldNote($p)[0] ?? '');
            foreach ([['line', ['7402'], 'sale_line'], ['unit', ['7402'], 'reservation_unit']] as [$what, $ids, $table]) {
                foreach (['-14 minutes' => false, '-16 minutes' => true] as $ago => $shown) {
                    $this->changedAgo('-1 hour');
                    $col = $table === 'sale_line' ? 'line_id' : 'unit_id';
                    self::$db->exec("UPDATE {$table} SET updated_at = ? WHERE {$col} = ?", [Clock::db($this->real->modify($ago)), $ids[0]]);
                    $page = $this->page($web);
                    self::assertSame($shown ? [self::LOST] : [], self::marks($page)['1376924'] ?? null, "the {$what} last changed {$ago}");
                    self::assertStringContainsString($shown ? 'Cancelled on the shop, still held: 2 orders, 2 items.' : 'Cancelled on the shop, still held: 1 order, 1 item.',
                        $count($page), "the count, the {$what} last changed {$ago}");
                }
            }
            // a lost cancel that just happened on both sides: not marked, not counted, until it has been quiet
            $this->changedAgo('-1 hour');
            $this->changedAgo('-1 minute', ['7402', '7993']);
            $page = $this->page($web);
            self::assertSame([[], ['Refunded £6.00 (1 item). ' . self::CANCEL_ONE, 'Part refunded £1.00 - please check.']],
                [self::marks($page)['1376924'] ?? null, self::marks($page)['1376932'] ?? null]);
            self::assertStringNotContainsString('Cancelled on the shop', $count($page));
        } finally {
            $this->noHayatiMoney();
        }
    }

    /**
     * combined-0421 (the final review, Codex 9): the page's marks, its rows and their units are read at ONE moment: a unit shipped right after the
     * marks were read (another connection) shows on the next page, never as "cancel" beside an item already sent on this one.
     */
    public function testTheMarksAndTheUnitsAreReadAtOneMoment(): void
    {
        $vpg = $this->site('vapeandgo', 'live');
        $this->listing($vpg, '40123', $this->item('strict', 50, 'Delta liquid'));
        $this->paid($vpg, '1500001', [self::line('40123', '8101', '8102')]);
        $this->snap($vpg, '1500001', [self::sl('8101', 699, 699), self::sl('8102', 699)]);
        $web = $this->signIn($this->uiUser('warehouse'));
        $units = static function (UiResponse $p, string $ref): string {
            $xp = new \DOMXPath($p->dom());
            foreach ($xp->query('//table[contains(@class, "dispatch-waiting")]/tbody/tr') as $tr) {
                if (self::squash((string) $xp->evaluate('string(th/a[contains(@class, "row-link")])', $tr)) === $ref) {
                    return (string) preg_replace('/^.* (\d+)$/', '$1', self::squash((string) $tr->textContent));
                }
            }
            return 'no row';
        };
        $cancel = ['Refunded £6.99 (1 item). ' . self::CANCEL_ONE];
        $sent = $this->sentAt();
        \CW\Ui\Controller\DispatchController::$afterRefunds = function () use ($vpg, $sent): void {
            \CW\Ui\Controller\DispatchController::$afterRefunds = null;
            $this->ok($this->ship($vpg, '1500001', ['8101'], $sent)); // the engine's own connection: committed at once
        };
        try {
            $page = $this->page($web);
            self::assertSame([$cancel, '2'], [self::marks($page)['1500001'] ?? null, $units($page, '1500001')],
                'one moment: the refunded unit still waiting there, so its mark and both units (never the mark beside 1 unit when that one was sent)');
        } finally {
            \CW\Ui\Controller\DispatchController::$afterRefunds = null;
        }
        $after = $this->page($web);
        self::assertSame([[], '1'], [self::marks($after)['1500001'] ?? null, $units($after, '1500001')], 'the next page: sent, nothing to cancel');
    }

    public function testTheCountFollowsTheStoreChosenAndShowsThoseOrdersOnly(): void
    {
        $this->orders();
        try {
            $web = $this->signIn($this->uiUser('manager'));
            $all = $this->page($web);
            $every = 'Refunded, to cancel: 4 orders, 24 items. Part refunded, to check: 6 orders. Cancelled on the shop, still held: 2 orders, 2 items.';
            self::assertSame([$every . ' Show only these orders', [['Show only these orders', self::DISPATCH . '?refunded=1']]],
                self::heldNote($all), 'every website (Hayati never counted), each kind apart (R1): the items refunded in full (2 + 20 + 1 + 1), the orders to '
                . 'check, the lost cancels (7402, 7993; not 7995, cancelled in CW too)');
            self::assertSame(['Refunded, to cancel: 3 orders, 4 items. Part refunded, to check: 5 orders. Cancelled on the shop, still held: 2 orders, 2 items. '
                . 'Show only these orders', [['Show only these orders', self::DISPATCH . '?channel=vapeandgo&refunded=1']]], self::heldNote($this->page($web, ['channel' => 'vapeandgo'])));
            self::assertSame(['Refunded, to cancel: 1 order, 20 items. Show only these orders', [['Show only these orders', self::DISPATCH . '?channel=vapebig&refunded=1']]],
                self::heldNote($this->page($web, ['channel' => 'vapebig'])), 'one order: the singular; a kind at 0 is not shown (never "0 orders")');
            self::assertSame(['Part refunded, to check: 1 order. Show only these orders', [['Show only these orders', self::DISPATCH . '?channel=electrofag&refunded=1']]],
                self::heldNote($this->page($web, ['channel' => 'electrofag'])), 'only orders to check: never "N orders, 0 items" (R1)');
            self::assertNull(self::heldNote($this->page($web, ['channel' => 'hayativapes'])), 'Hayati Vapes: nothing shown, its refund never counted');
            self::assertSame([$every . ' Show only these orders', [['Show only these orders', self::DISPATCH . '?refunded=1']]],
                self::heldNote($this->page($web, ['show' => 'today'])), 'at the top of every list of the page');
            foreach ([$all, $this->page($web, ['channel' => 'vapebig']), $this->page($web, ['channel' => 'electrofag'])] as $p) {
                self::assertDoesNotMatchRegularExpression('/\b0 (orders|items)\b/', (string) (self::heldNote($p)[0] ?? ''), 'no figure of 0');
            }

            // Those orders only, oldest first, with their marks; the store chosen kept; the way back to every order.
            $only = $this->page($web, ['refunded' => '1']);
            self::assertSame(['1376920', '42045', '1376921', '1376924', '1376925', '1376928', '1376929', '1376932', '5550002'], self::refs($only), 'every order with a mark');
            self::assertSame([$every . ' Only the orders with a mark are shown. Show every order waiting to ship',
                [['Show every order waiting to ship', self::DISPATCH]]], self::heldNote($only));
            self::assertSame('1', (new \DOMXPath($only->dom()))->evaluate('string(//main//form[contains(@class, "toolbar")]//input[@type="hidden"][@name="refunded"]/@value)'),
                'the filter kept when another store is chosen');
            $vb = $this->page($web, ['refunded' => '1', 'channel' => 'vapebig']);
            self::assertSame(['42045' => ['Refunded £64.52 (20 items). ' . self::CANCEL_MANY]], self::marks($vb));
            self::assertSame([['Show every order waiting to ship', self::DISPATCH . '?channel=vapebig']], self::heldNote($vb)[1] ?? null);
            // None for the store chosen: the empty list says so, and the way back is there.
            $none = $this->page($web, ['refunded' => '1', 'channel' => 'hayativapes']);
            self::assertSame([], self::marks($none));
            self::assertStringContainsString('Nothing to cancel or check.', $none->text());
            self::assertSame(['Only the orders with a mark are shown. Show every order waiting to ship', [['Show every order waiting to ship',
                self::DISPATCH . '?channel=hayativapes']]], self::heldNote($none));
            // The filter is the waiting list's only: another list ignores it.
            self::assertCount(14, self::marks($this->page($web, ['channel' => 'vapeandgo'])), 'without it: every Vape and Go order waiting');
            $today = $this->page($web, ['refunded' => '1', 'show' => 'today']);
            self::assertSame(['1376930', '1376922'], array_map(static fn (\DOMNode $a): string => self::squash((string) $a->textContent),
                iterator_to_array((new \DOMXPath($today->dom()))->query('//table[contains(@class, "dispatch-sent")]/tbody/tr/th/a'))), 'sent today: the list as before');
            self::assertSame([['Show only these orders', self::DISPATCH . '?refunded=1']], self::heldNote($today)[1] ?? null, 'not filtered there');
            // The same permission as the page today: a person without sales.view is refused, the count included.
            $mapper = $this->signIn($this->uiUser('mapper'));
            $refused = $mapper->get(self::DISPATCH, ['refunded' => '1']);
            self::assertSame(403, $refused->status);
            self::assertStringNotContainsString('Refunded', $refused->body);
        } finally {
            $this->noHayatiMoney();
        }
        // No refund anywhere: nothing shown.
        TestDb::clean(self::$db);
        $site = $this->site('vapeandgo', 'live');
        $this->listing($site, '40123', $this->item('strict', 5, 'Gamma'));
        $this->paid($site, '1400001', [self::line('40123', '9901')]);
        $this->snap($site, '1400001', [self::sl('9901', 699)]);
        self::assertNull(self::heldNote($this->page($this->signIn($this->uiUser('warehouse')))));
    }

    // ------------------------------------------------------------------------------------------
    // The page's cost at November's size
    // ------------------------------------------------------------------------------------------

    /** The data statements MySQL counted on this connection so far (the SHOW itself is none of them). */
    private static function dataStatements(Db $db): int
    {
        $n = 0;
        foreach ($db->pdo()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_insert', 'Com_update', 'Com_delete', 'Com_replace')", \PDO::FETCH_NUM) ?: [] as $r) {
            $n += (int) $r[1];
        }
        return $n;
    }

    /** Rows inserted $chunk at a time: $row($i) gives row $i's values as SQL (numbers and fixed words only). */
    private static function bulk(string $head, int $n, \Closure $row, int $chunk = 2000): void
    {
        for ($i = 0; $i < $n; $i += $chunk) {
            $vals = [];
            for ($j = $i; $j < min($n, $i + $chunk); $j++) {
                $vals[] = '(' . $row($j) . ')';
            }
            self::$db->exec($head . ' VALUES ' . implode(', ', $vals));
        }
    }

    /**
     * One store's orders at size, written straight (synthetic numbers, no person): $shipped orders of $perShipped units sent over the last 30
     * days and $waiting orders of $perWaiting units paid and not sent, each with its money record when $money; among the waiting ones (w = the
     * waiting order's number) every 10th refunded in full on 2 lines, every 10th (+3) in part on 1 line, every 20th (+5) on the order, every
     * 40th (+7) a unit with no line and a line no unit CW knows refunded, every 40th (+13) a line the shop cancelled while CW holds its unit
     * (R1), every 40th (+20) all three kinds on one order (R1), every 40th (+27) a line cancelled on the shop AND in CW (R1: no mark).
     *
     * @return array{orders: int, cancel_orders: int, cancel_items: int, check_orders: int, lost_orders: int, lost_items: int} what the page must count
     */
    private function sized(Caller $site, int $listing, int $sku, int $firstId, int $firstRef, int $shipped, int $perShipped, int $waiting, int $perWaiting, bool $money): array
    {
        $ch = (int) $site->channelId;
        $wh = self::warehouseId('MAIN');
        $total = $shipped + $waiting;
        $now = $this->real;
        $at = static fn (int $i): string => "'" . Clock::db($now->modify('-' . (int) (($total - $i) * 2592000 / $total) . ' seconds')) . "'";
        $isWaiting = static fn (int $i): bool => $i >= $shipped;
        // combined-0421 (the lost cancels' 15-minute grace): every seeded unit and line was last changed at its order's time, or an hour ago
        $changed = static fn (int $i): string => 'LEAST(' . $at($i) . ", '" . Clock::db($now->modify('-1 hour')) . "')";
        $per = static fn (int $i): int => $isWaiting($i) ? $perWaiting : $perShipped;
        self::bulk('INSERT INTO reservation (id, channel_id, order_ref, status, attempt, origin, committed_at, created_at)', $total,
            static fn (int $i): string => ($firstId + $i) . ", {$ch}, '" . ($firstRef + $i) . "', 'committed', 1, 'reserved', " . $at($i) . ', ' . $at($i));
        // units: order i's k-th unit id = firstRef * 100 + i * 20 + k (at most 20 a order)
        $units = [];
        for ($i = 0; $i < $total; $i++) {
            for ($k = 0; $k < $per($i); $k++) {
                $units[] = [$i, $k];
            }
        }
        $uid = static fn (int $i, int $k): string => (string) ($firstRef * 100 + $i * 20 + $k);
        self::bulk('INSERT INTO reservation_unit (channel_id, unit_id, reservation_id, listing_id, sku_id, units_per_item, warehouse_id, state, dispatched_at, created_at, updated_at)',
            count($units), static function (int $n) use ($units, $ch, $uid, $firstId, $listing, $sku, $wh, $isWaiting, $at, $shipped, $changed): string {
                [$i, $k] = $units[$n];
                $w = $isWaiting($i);
                $state = !$w ? 'shipped' : (($i - $shipped) % 40 === 27 && $k === 1 ? 'cancelled' : 'allocated');
                return "{$ch}, '" . $uid($i, $k) . "', " . ($firstId + $i) . ", {$listing}, {$sku}, 1, {$wh}, '{$state}', " . ($w ? 'NULL' : $at($i)) . ', ' . $at($i) . ', ' . $changed($i);
            });
        if (!$money) {
            return ['orders' => 0, 'cancel_orders' => 0, 'cancel_items' => 0, 'check_orders' => 0, 'lost_orders' => 0, 'lost_items' => 0];
        }
        $w = static fn (int $i): int => $i - $shipped; // the waiting order's number
        $full = static fn (int $i): bool => $isWaiting($i) && $w($i) % 10 === 0;
        $part = static fn (int $i): bool => $isWaiting($i) && $w($i) % 10 === 3;
        $order = static fn (int $i): bool => $isWaiting($i) && $w($i) % 20 === 5;
        $untied = static fn (int $i): bool => $isWaiting($i) && $w($i) % 40 === 7;
        $lost = static fn (int $i): bool => $isWaiting($i) && $w($i) % 40 === 13;
        $three = static fn (int $i): bool => $isWaiting($i) && $w($i) % 40 === 20;
        $gone = static fn (int $i): bool => $isWaiting($i) && $w($i) % 40 === 27;
        $cancelled = static fn (int $i, int $k): bool => (($lost($i) || $gone($i)) && $k === 1) || ($three($i) && $k === 3);
        self::bulk('INSERT INTO sale_order (channel_id, order_ref, order_no, status, placed_at, paid_at, day, vat_bp, line_count, units, goods_inc, line_refund_inc, '
            . 'order_refund_inc, snapshot_version, first_at, updated_at)', $total, static function (int $i) use ($ch, $firstRef, $per, $at, $full, $part, $order, $untied, $three): string {
                $lineRefund = ($full($i) ? 598 : 0) + ($part($i) ? 100 : 0) + ($untied($i) ? 250 : 0) + ($three($i) ? 100 : 0);
                return "{$ch}, '" . ($firstRef + $i) . "', '" . ($firstRef + $i) . "', 'processing', " . $at($i) . ', ' . $at($i) . ', DATE(' . $at($i) . '), 2000, '
                    . $per($i) . ', ' . $per($i) . ', ' . (299 * $per($i)) . ", {$lineRefund}, " . ($order($i) ? 300 : 0) . ', 1, ' . $at($i) . ', ' . $at($i);
            });
        // lines: one per unit (the untied order's last unit has none; a line 19 with no unit holds its refund)
        $lines = [];
        foreach ($units as [$i, $k]) {
            if ($untied($i) && $k === $per($i) - 1) {
                $lines[] = [$i, 19];
                continue;
            }
            $lines[] = [$i, $k];
        }
        self::bulk('INSERT INTO sale_line (channel_id, line_id, order_ref, variant_id, listing_id, sku_id, qty, units, price_inc, refund_inc, cancelled, day, updated_at)',
            count($lines), static function (int $n) use ($lines, $ch, $uid, $firstRef, $listing, $sku, $at, $full, $part, $untied, $three, $cancelled, $changed): string {
                [$i, $k] = $lines[$n];
                $refund = ($full($i) && $k < 2) ? 299 : (($part($i) && $k === 0) ? 100 : (($untied($i) && $k === 19) ? 250 : (($three($i) && $k === 2) ? 100 : 0)));
                $c = $cancelled($i, $k);
                return "{$ch}, '" . $uid($i, $k) . "', '" . ($firstRef + $i) . "', '40123', {$listing}, {$sku}, 1, " . ($c ? 0 : 1) . ", 299, {$refund}, " . ($c ? 1 : 0)
                    . ', DATE(' . $at($i) . '), ' . $changed($i);
            });
        $out = ['orders' => 0, 'cancel_orders' => 0, 'cancel_items' => 0, 'check_orders' => 0, 'lost_orders' => 0, 'lost_items' => 0];
        for ($i = $shipped; $i < $total; $i++) {
            $out['orders'] += ($full($i) || $part($i) || $order($i) || $untied($i) || $lost($i) || $three($i)) ? 1 : 0;
            $out['cancel_orders'] += $full($i) ? 1 : 0;
            $out['cancel_items'] += $full($i) ? 2 : 0;
            $out['check_orders'] += ($part($i) || $order($i) || $untied($i) || $three($i)) ? 1 : 0;
            $out['lost_orders'] += ($lost($i) || $three($i)) ? 1 : 0;
            $out['lost_items'] += ($lost($i) || $three($i)) ? 1 : 0;
        }
        return $out;
    }

    /**
     * November's size (the brief: about 43,000 Vape and Go orders a month, a few thousand units waiting): Vape and Go 43,000 orders sent
     * over 30 days (3 units each: the units outside the waiting range are never read by the page) and 400 waiting of 12 units (4,800 units
     * waiting), Vape Big and Electrofag 4,000 sent and 60 waiting each, Hayati Vapes 500 and 50 (no money). The page as a person with the
     * warehouse job sees it (a full menu: the manager), every list and filter: its data statements (as MySQL counts them) and its time.
     */
    public function testThePagesCostAtNovembersSize(): void
    {
        $this->vpg = $this->site('vapeandgo', 'live');
        $this->vb = $this->site('vapebig', 'live');
        $this->ef = $this->site('electrofag', 'live');
        $this->hy = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$this->hy->channelId]);
        $sku = $this->item('legacy', 0, 'Sized liquid');
        $t0 = microtime(true);
        try {
            $want = ['orders' => 0, 'cancel_orders' => 0, 'cancel_items' => 0, 'check_orders' => 0, 'lost_orders' => 0, 'lost_items' => 0];
            $id = 1;
            foreach ([[$this->vpg, 1000000, 43000, 3, 400, 12, true], [$this->vb, 3000000, 4000, 3, 60, 5, true], [$this->ef, 4000000, 4000, 3, 60, 5, true],
                [$this->hy, 6000000, 500, 2, 50, 2, false]] as [$site, $ref, $shipped, $perS, $waiting, $perW, $money]) {
                $listing = $this->listing($site, '40123', $sku);
                $r = $this->sized($site, $listing, $sku, $id, $ref, $shipped, $perS, $waiting, $perW, $money);
                foreach ($r as $k => $v) {
                    $want[$k] += $v;
                }
                $id += $shipped + $waiting;
            }
            self::$db->exec('ANALYZE TABLE reservation, reservation_unit, sale_order, sale_line');
            fwrite(STDERR, sprintf("CW-1208 size: seeded in %.1f s: %d orders, %d units (%d waiting), %d sale lines\n", microtime(true) - $t0,
                (int) self::$db->value('SELECT COUNT(*) FROM reservation'), (int) self::$db->value('SELECT COUNT(*) FROM reservation_unit'),
                (int) self::$db->value("SELECT COUNT(*) FROM reservation_unit WHERE state = 'allocated'"), (int) self::$db->value('SELECT COUNT(*) FROM sale_line')));

            $db = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
            $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
            $key = self::$uiKey;
            $results = [];
            foreach (['warehouse', 'manager'] as $role) {
                $signedIn = $this->signIn($this->uiUser($role));
                $web = new KernelBrowser(new Kernel(static fn (): Db => $db, static fn (): string => $key, static function (string $m): void {
                }, fn (Db $d): array => $this->handlers($d)));
                $web->cookies = $signedIn->cookies;
                foreach (['all stores' => [], 'Vape and Go' => ['channel' => 'vapeandgo'], 'Hayati' => ['channel' => 'hayativapes'], 'refunded only' => ['refunded' => '1'],
                    'refunded, next page' => ['refunded' => '1', 'after' => '43010'], 'sent today' => ['show' => 'today'], 'sent this week' => ['show' => 'week'],
                    'undone' => ['show' => 'undone']] as $label => $q) {
                    $times = [];
                    $stmts = [];
                    for ($run = 0; $run < 4; $run++) {
                        RecordingStatement::$sql = [];
                        $c0 = self::dataStatements($db);
                        $s = microtime(true);
                        $r = $web->get(self::DISPATCH, $q);
                        $ms = (microtime(true) - $s) * 1000;
                        self::assertSame(200, $r->status, "{$role} / {$label}: " . $r->describe());
                        if ($run > 0) { // the first one warms up
                            $times[] = $ms;
                            $stmts[] = self::dataStatements($db) - $c0;
                        }
                        $last = $r;
                    }
                    sort($times);
                    $marks = self::marks($last);
                    $results[$role][$label] = ['ms' => $times[1], 'statements' => max($stmts), 'note' => self::heldNote($last), 'rows' => count($marks),
                        'marked' => count(array_filter($marks))];
                    fwrite(STDERR, sprintf("CW-1208 size: %s / %s: %d statements, median %.0f ms\n", $role, $label, max($stmts), $times[1]));
                }
            }
            $text = sprintf('Refunded, to cancel: %s orders, %s items. Part refunded, to check: %s orders. Cancelled on the shop, still held: %s orders, %s items. '
                . 'Show only these orders', ...array_map('number_format', [$want['cancel_orders'], $want['cancel_items'], $want['check_orders'], $want['lost_orders'],
                $want['lost_items']]));
            self::assertSame($text, $results['warehouse']['all stores']['note'][0] ?? null, 'the count at size: every website, Hayati never');
            self::assertNull($results['warehouse']['Hayati']['note'], 'Hayati Vapes chosen: nothing');
            self::assertSame([50, 50], [$results['manager']['refunded only']['rows'], $results['manager']['refunded only']['marked']], 'a page of them, each marked');
            foreach ($results as $role => $pages) {
                foreach ($pages as $label => $p) {
                    // The budget (CW-1208): the base page's statements + 3 at most (which shops are websites; the refund read; the untied orders'
                    // read, only when there are such orders), never one a row; the base measured on 85b90ab3 (the red run): BUILDER_REPORT.md.
                    self::assertLessThanOrEqual(self::BUDGET[$role][$label], $p['statements'], "{$role} / {$label}: statements");
                    self::assertLessThan(1500.0, $p['ms'], "{$role} / {$label}: the page at size (ms, the test box)");
                }
            }
            // The refund read alone (one statement and the untied orders' second one), median of 5 on the app login.
            $views = new SalesViews(self::$appDb);
            $sites = $views->siteStores([(int) $this->vpg->channelId, (int) $this->vb->channelId, (int) $this->ef->channelId, (int) $this->hy->channelId]);
            $reads = [];
            for ($run = 0; $run < 6; $run++) {
                $s = microtime(true);
                $held = $views->refundsHeld($sites);
                $reads[] = (microtime(true) - $s) * 1000;
            }
            array_shift($reads);
            sort($reads);
            fwrite(STDERR, sprintf("CW-1208 size: refundsHeld over %d waiting units: median %.1f ms, worst %.1f ms, %d orders marked\n",
                (int) self::$db->value("SELECT COUNT(*) FROM reservation_unit WHERE state = 'allocated'"), $reads[2], $reads[4], count($held)));
            self::assertCount($want['orders'], $held);
            self::assertLessThan(250.0, $reads[2], 'the refund read at size (ms, median, the test box)');
            // Its plan: the waiting range alone, then primary keys (and one order's units by its index); never a scan of a table.
            RecordingStatement::$sql = [];
            (new SalesViews($db))->refundsHeld($sites);
            $main = array_values(array_filter(RecordingStatement::$sql, static fn (string $q): bool => str_contains($q, 'JOIN_FIXED_ORDER')));
            self::assertCount(1, $main, 'one statement for every store');
            $quiet = Clock::db(Clock::now()->modify('-' . SalesViews::LOST_GRACE_MIN . ' minutes'));
            $plan = self::$db->all('EXPLAIN ' . $main[0], array_merge(...array_map(static fn (int $id): array => [$id, $id, $quiet, $quiet], $sites))); // each store: its refunds, its lost cancels (R1, combined-0421: quiet for 15 minutes)
            $seen = [];
            foreach ($plan as $p) {
                $t = (string) $p['table'];
                $seen[$t] = true;
                fwrite(STDERR, sprintf("CW-1208 plan: %s %s key=%s rows=%s\n", $t, (string) $p['type'], (string) ($p['key'] ?? ''), (string) ($p['rows'] ?? '')));
                if ($t === 'ru') {
                    self::assertSame('ix_reservation_unit_store_state', $p['key'], 'the waiting range');
                } elseif (in_array($t, ['r', 'so', 'sl'], true)) {
                    self::assertSame(['eq_ref', 'PRIMARY'], [$p['type'], $p['key']], "{$t}: by its primary key");
                } elseif ($t === 'u') {
                    self::assertSame(['ref', 'ix_reservation_unit_reservation'], [$p['type'], $p['key']], 'one order\'s units');
                }
            }
            foreach (['ru', 'r', 'so', 'u', 'sl'] as $t) {
                self::assertArrayHasKey($t, $seen, "{$t} in the plan");
            }
        } finally {
            TestDb::clean(self::$db); // the size rows are written straight (no ledger): never left for the invariants
        }
    }

    /**
     * The statement budget per job and page: the base page's, measured on 85b90ab3 at this size (the red run, 2 Dec 2026: warehouse 39 / 30 /
     * 30 / 39 / 39 / 38 / 38 / 37, manager 35 / 26 / 26 / 35 / 35 / 34 / 34 / 33), + 3 at most (siteStores, refundsHeld, the untied orders'
     * read), never one a row. CW-1271 (docs/decisions.md CH24): + 1 on every page, the page frame's ONE statement for the staff chat's bubble (the
     * chat's settings and the person's own row, by key; read whether the chat is on or off). CW-1327 (docs/decisions.md RW1): + 1 on the warehouse
     * person's pages, the menu's count of the count differences: one short COUNT per kind of question it lists (CountReviews::LISTED_SOURCES, the open
     * ones by their index), and "goods came back" (orders_only_back) is a new kind. The manager's menu has no such count: as before.
     */
    private const BUDGET = [
        'warehouse' => ['all stores' => 44, 'Vape and Go' => 35, 'Hayati' => 35, 'refunded only' => 44, 'refunded, next page' => 44, 'sent today' => 43,
            'sent this week' => 43, 'undone' => 42],
        'manager' => ['all stores' => 39, 'Vape and Go' => 30, 'Hayati' => 30, 'refunded only' => 39, 'refunded, next page' => 39, 'sent today' => 38,
            'sent this week' => 38, 'undone' => 37],
    ];
}
