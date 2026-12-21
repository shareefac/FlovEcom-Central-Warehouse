<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Bond\BondService;
use CW\Caller;
use CW\Catalogue\ItemCards;

/**
 * Base for the bonded warehouse's tests (CW-1279, 0107): the bond warehouse BOND, its service on the tests' clock, places and admitted items.
 * The nightly invariants (the bond's BI1-BI8 among them) are asserted after every test (StockTestCase).
 */
abstract class BondTestCase extends MappingTestCase
{
    protected BondService $bond;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bond = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
    }

    protected static function sys(): Caller
    {
        return Caller::system('bond_test');
    }

    protected static function form(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The bond warehouse BOND with bay B: $levels levels B1 (the floor) .. B6, each with $linesEach lines (B1-1 ..; 0: none yet, the level holds
     * stock itself). CW-1283 (0108): was row B of 2 shelves x 3 levels (B1-01 .. B2-03); B1-01 is now B1, B1-02 B2, B1-03 B3, B2-01 B4 ...
     */
    protected function makeBond(int $levels = 6, int $linesEach = 0): int
    {
        $id = $this->bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->bond->addBay(self::sys(), 'B', $levels, $linesEach, 'the first bay');
        return $id;
    }

    protected static function place(string $code): int
    {
        $id = self::$db->value('SELECT id FROM bond_place WHERE code = ?', [$code]);
        self::assertNotNull($id, "place {$code}");
        return (int) $id;
    }

    /** An admitted item with $here units at MAIN, and its card: an e-liquid of $ml ml, duty-liable. */
    protected function bondItem(int $here, string $ml = '10'): int
    {
        $sku = $this->item('strict', $here);
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, 0,
            ['product_type' => 'e-liquid', 'liquid_ml' => $ml, 'nicotine_mg' => '6', 'duty_liable' => 'yes']);
        $this->bond->admit(self::sys(), $sku);
        return $sku;
    }

    /**
     * The bond keeper's job switched on or off (staff.bond_keeper, 0107; CW-1279 BW22: off, the job holds nothing). IntegrationTestCase puts it
     * back off before the next test.
     */
    protected static function switchKeeper(bool $on): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'staff.bond_keeper'", [$on ? '"on"' : '"off"']);
    }

    /** A bond keeper (the job's switch on first): a person holding the job alone. */
    protected function keeper(): Caller
    {
        self::switchKeeper(true);
        return $this->staffUser('bond_keeper');
    }

    protected static function held(string $code, int $sku): int
    {
        return (int) (self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place($code), $sku]) ?? 0);
    }

    protected function putIn(int $sku, string $code, int $qty, ?Caller $who = null, ?string $reason = null): array
    {
        return $this->bond->putIn($who ?? self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]], $reason);
    }

    protected function takeOut(int $sku, string $code, int $qty, bool $releaseList = false): array
    {
        return $this->bond->takeOut(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]], null, $releaseList);
    }
}
