<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Idempotency;
use CW\Items\ItemOwners;
use CW\OpResult;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Reorder\DraftPos;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderRefresh;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Suppliers\SupplierPriceFixtures;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1301 on Reorder (docs/decisions.md SP3, SP4; the owner, 23 Dec 2026: "Yes, build it"): the list, its stored lines and the draft orders use the
 * supplier's price in force and say where it comes from; a product with no price goes on the draft order too, and the result says how many wait
 * for one.
 */
final class ReorderPriceInForceTest extends ArrivalsTestCase
{
    use ReorderFixtures;
    use SupplierPriceFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    /** The receiving tests' own setting() (it also rebuilds the services), not the reorder fixtures'. */
    protected function setting(string $key, string $json): void
    {
        parent::setting($key, $json);
    }

    private function list(): ReorderList
    {
        return new ReorderList(self::$db, $this->pos);
    }

    private function drafts(): DraftPos
    {
        return new DraftPos(self::$db, $this->pos, $this->list(), new ReorderRefresh(self::$db, $this->pos));
    }

    /** A line worked out now, and the stored one after a refresh: the same line. @return array<string, mixed> */
    private function listed(int $sku, string $stock = 'cw'): array
    {
        $now = $this->list()->lines(ReorderList::filters(['show' => 'all', 'stock' => $stock]), [$sku])[0];
        if ($stock === 'cw') {
            $this->refreshLines();
            self::assertEquals($now, array_diff_key((new ReorderLines(self::$db))->lines([$sku])[0], ['read_at' => 1]), 'the stored line is the line worked out now');
        }
        return $now;
    }

    /** A new product on the list (a smallest stock of 10), bought from $supplier in packs of $upp. */
    private function wanted(Caller $buyer, int $supplier, string $name, int $upp, ?string $price): int
    {
        $sku = $this->brandItem($name, 'Elux');
        $this->supply($buyer, $supplier, $sku, $upp, $price, '-20 days', ['is_preferred' => '1']);
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 50, 'system:test')", [$sku]);
        return $sku;
    }

    public function testTheListItsStoredLinesAndTheOrderUseThePriceInForce(): void
    {
        $s = $this->listScenario();
        $sid = (int) $s['s1']['id'];
        $desk = $this->staffUser('purchasing_desk');
        $sku = $this->wanted($s['buyer'], $sid, 'Elux priced by its delivery', 10, '8.0000');
        $none = $this->wanted($s['buyer'], $sid, 'Elux without a price', 10, null);
        $l = $this->listed($sku);
        self::assertSame(['8.0000', 'typed', self::day('-20 days'), null, null], [$l['pack_price'], ...array_values($l['price_from'])]);
        self::assertSame([null, null, true, null], [$this->listed($none)['pack_price'], $this->listed($none)['price_from'], in_array('no_price', $this->listed($none)['flags'], true),
            $this->listed($none)['value_e4']]);

        $g = $this->came($desk, $sid, [self::row($sku, '0.9500'), self::row($none, '1.1000')], 2);
        $l = $this->listed($sku);
        self::assertSame(['9.5000', ['source' => 'delivery', 'on' => self::day('-2 days'), 'ref' => $g->number, 'was' => null]], [$l['pack_price'], $l['price_from']],
            'a pack of 10 at the piece price of the delivery');
        self::assertSame($l['packs'] * 95000, $l['value_e4'], 'the cost follows');
        $n = $this->listed($none);
        self::assertSame(['11.0000', false], [$n['pack_price'], in_array('no_price', $n['flags'], true)]);
        // The website's stock and "Buy for N days": the same price.
        self::assertSame(['9.5000', $l['price_from']], [$this->listed($sku, 'site')['pack_price'], $this->listed($sku, 'site')['price_from']]);
        $for = (new ReorderLines(self::$db))->lines([$sku], 30)[0];
        self::assertSame(['9.5000', $for['packs'] * 95000], [$for['pack_price'], $for['value_e4']]);
        // The draft order's line has it.
        $r = $this->drafts()->create($s['buyer'], [['sku_id' => $sku, 'packs' => 3], ['sku_id' => $none, 'packs' => 1]]);
        self::assertSame([[2, '39.50', 0]], array_map(static fn (array $d): array => [$d['lines'], $d['net'], $d['no_price']], $r['drafts']));
        self::assertSame(['9.5000', '11.0000'], self::$db->column('SELECT pack_price FROM po_line WHERE document_id = ? ORDER BY pack_price', [$r['drafts'][0]['document_id']]));
    }

    public function testAPriceMoreThanTwiceTheOneBeforeSaysWhatItWas(): void
    {
        $s = $this->listScenario();
        $sid = (int) $s['s1']['id'];
        $desk = $this->staffUser('purchasing_desk');
        $sku = $this->wanted($s['buyer'], $sid, 'Elux that jumped', 1, '0.4500');
        $this->came($desk, $sid, [self::row($sku, '0.9500')], 1);
        self::assertSame(['pack_price' => '0.4500', 'on' => self::day('-20 days'), 'source' => 'typed', 'ref' => null], $this->listed($sku)['price_from']['was']);
    }

    public function testAProductWithoutAPriceGoesOnTheDraftAndTheResultCountsIt(): void
    {
        $s = $this->listScenario();
        $sid = (int) $s['s1']['id'];
        $none = $this->wanted($s['buyer'], $sid, 'Elux no price yet', 10, null);
        $this->refreshLines();
        $picks = [['sku_id' => $s['a'], 'packs' => 2], ['sku_id' => $none, 'packs' => 4]];
        $run = fn (array $p, string $key): OpResult => (new Idempotency(self::$db))->run(Caller::staff((int) $s['buyer']->staffUserId), "ui:{$s['buyer']->staffUserId}:{$key}",
            'ui.reorder.draft', '/ui/purchasing/reorder/draft', ['picks' => $p, 'stock' => 'cw'], null, null,
            fn (Db $db): OpResult => OpResult::of(303, $this->drafts()->create($s['buyer'], $p, 'cw', $key)));
        // The setting as it is now (0109: off).
        self::assertSame('false', self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'reorder.draft_skip_no_price'"));
        $one = $run($picks, str_repeat('a', 32));
        $two = $run($picks, str_repeat('a', 32));
        self::assertEquals($one->body, $two->body);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM purchase_order WHERE source = 'reorder'"), 'the same form twice: one draft');
        self::assertSame([[], [[2, 1]]], [$one->body['skipped'], array_map(static fn (array $d): array => [$d['lines'], $d['no_price']], $one->body['drafts'])]);
        self::assertSame([['45.0000', 2], ['0.0000', 4]], array_map(static fn (array $r): array => [$r['pack_price'], (int) $r['packs']], self::$db->all(
            'SELECT pl.pack_price, pl.packs FROM po_line pl JOIN document_line dl ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no WHERE pl.document_id = ? '
            . 'ORDER BY dl.sku_id = ?', [$one->body['drafts'][0]['document_id'], $none])), 'on the order, its price still to be typed');
        // Switched on again: left out and listed, as before.
        $this->setting('reorder.draft_skip_no_price', 'true');
        $r = $this->drafts()->create($s['buyer'], $picks);
        self::assertSame([$none, 'no price yet for its supplier item at ' . $s['s1']['code'] . ': record the price first'], [$r['skipped'][0]['sku_id'], $r['skipped'][0]['reason']]);
        self::assertSame([[1, 0]], array_map(static fn (array $d): array => [$d['lines'], $d['no_price']], $r['drafts']));
    }

    /** A shop's own product, ticked on a list drawn before it became the shop's: left out with the reason, never on our order. */
    public function testAShopsOwnProductIsLeftOutWithItsReason(): void
    {
        $s = $this->listScenario();
        $none = $this->wanted($s['buyer'], (int) $s['s1']['id'], 'Elux of the shop', 10, null);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, NOW(6), 'the shop own', 'system:test', NOW(6))", [$none, $s['vpg']]);
        $r = $this->drafts()->create($s['buyer'], [['sku_id' => $s['a'], 'packs' => 2], ['sku_id' => $none, 'packs' => 4]]);
        self::assertSame([[1, 0]], array_map(static fn (array $d): array => [$d['lines'], $d['no_price']], $r['drafts']));
        $shop = (string) self::$db->value('SELECT name FROM channel WHERE id = ?', [$s['vpg']]);
        self::assertSame([[$none, $shop . '\'s own item (its own purchases, not ours)']], array_map(static fn (array $x): array => [$x['sku_id'], $x['reason']], $r['skipped']));
    }

    /**
     * A product given to a shop while the drafts are being made: the shop's before (left out, with its reason) or after (on the order, the mark waits
     * for it), never both at once. The products are held, in id order, before it is read whose they are.
     */
    public function testAProductGivenToAShopMeanwhileIsNeverTheShopsAndOnOurDraft(): void
    {
        $s = $this->listScenario();
        $sid = (int) $s['s1']['id'];
        $own = [$this->wanted($s['buyer'], $sid, 'Elux given away meanwhile', 10, '8.0000'), $this->wanted($s['buyer'], $sid, 'Elux given away before', 10, '8.0000')];
        $this->setting('stock.own_items_shop', (string) json_encode((string) self::$db->value('SELECT code FROM channel WHERE id = ?', [$s['vpg']])));
        $code = static fn (int $sku): string => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
        $other = TestDb::connect();
        $other->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $give = static function (int $sku) use ($other, $code): string {
            try {
                (new ItemOwners($other))->add(Caller::system('own_items_kit'), $code($sku), 'the shop own');
                return 'given';
            } catch (\PDOException $e) {
                return str_contains($e->getMessage(), 'Lock wait timeout') ? 'waited' : throw $e;
            }
        };
        self::assertSame('given', $give($own[1]));
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []]);
        $pos = new PurchaseOrders($rec, new Documents($rec, DocumentHandlers::all($rec)));
        $drafts = new DraftPos($rec, $pos, new ReorderList($rec, $pos), new ReorderRefresh($rec, $pos));
        $seen = [];
        $did = null;
        HookStatement::$hook = static function (string $sql) use (&$seen, &$did, $give, $own): void {
            if (preg_match('/^SELECT id FROM sku WHERE id IN .* ORDER BY id FOR SHARE$/', $sql) === 1) {
                $seen[] = 'held';
            } elseif ($did === null && str_contains($sql, 'item_owner')) {
                $seen[] = 'whose';
                $did = $give($own[0]); // right after the list read whose the products are
            }
        };
        try {
            $r = $drafts->create($s['buyer'], [['sku_id' => $own[1], 'packs' => 4], ['sku_id' => $own[0], 'packs' => 4], ['sku_id' => $s['a'], 'packs' => 2]]);
        } finally {
            HookStatement::$hook = null;
        }
        $marked = (int) self::$db->value('SELECT COUNT(*) FROM item_owner WHERE sku_id = ? AND to_at IS NULL', [$own[0]]);
        $on = array_map('intval', self::$db->column('SELECT sku_id FROM document_line WHERE document_id = ?', [$r['drafts'][0]['document_id']]));
        self::assertSame(['waited', 0, true], [$did, $marked, in_array($own[0], $on, true)], 'on our order: the mark waited for it');
        self::assertSame(['held', 'whose'], array_slice($seen, 0, 2), 'held before it is read whose they are');
        self::assertSame([$own[1]], array_column($r['skipped'], 'sku_id'));
        self::assertNotContains($own[1], $on);
        self::assertSame('given', $give($own[0]), 'after it: the mark goes through');
    }
}
