<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Admin\ConfigHistory;
use CW\Audit;
use CW\Auth\Permissions;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Idempotency;
use CW\Receiving\ReceiptMath;
use CW\Settings;
use CW\Staff\StaffRoles;
use CW\Stock;
use DateTimeImmutable;

/**
 * The bonded warehouse's own records and set-up (CW-1279; docs/decisions.md BW1-; PLAN cw_work/cw1279_bond/PLAN.md s1-s5, s8, s12, s18).
 * The ONLY code that writes the bond's stock: every write goes through Stock::applyBond() with the pass this class draws (Stock::apply() refuses
 * the bond to everyone else), and never through Documents (no reversal, no review rejection: a mistake is put right by a CORRECTION).
 *
 * The records (each one transaction, one Stock::lock() and one flush(); FormOnce's key kept on the record, unique; every rule re-checked under
 * the locks; the permission re-read inside the transaction):
 *   putIn()    MAIN -> a bond place (bond.record): only admitted items, only up to bond.put_in_from_main_until (UK day), never more than MAIN holds
 *              (MAIN never goes below 0 by a put-in). The first put-in of an item on a LEVEL (its lines included) is its opening (bond_opening);
 *              a second one, or one after the item's opening was closed, needs bond.correct and a reason (#9, R3-1).
 *   takeOut()  a bond place -> MAIN (bond.record): never more than the place holds; from the release list never more than the paid shortage
 *              here, read under the MAIN lock (R3-9). Each line keeps its ml, duty status, rate and duty (rounded once on the line) and whether it
 *              is a trial (posted before bond.duty_from).
 *   move()     place -> place inside the bond (bond.record); no stock ledger row (the bond's figure does not change).
 *   openCount() / postCount() / abandonCount()   ONE place per sheet (R3-7): opening it freezes the place (bond_place.open_count_doc_id, set
 *              under the place lock) until it is posted or abandoned (audited); every record checks the freeze under the same lock. Posting:
 *              every item the place holds must be on the sheet (unchanged lines are recorded too); each place figure becomes the count; the
 *              difference is booked as an adjustment at the bond only (never MAIN, never the warehouse's count time: R3-11) with its reason; a
 *              gain only for an admitted item (R3-6).
 *   correct()  a recording mistake (bond.correct, a reason): the exact inverse legs of part of a put-in, take-out or move line; the corrections of
 *              one line never add up to more than the line; refused when the place was counted, or (put-in, take-out) the item here was counted,
 *              after the original; a take-out posted on or after bond.duty_from is never corrected (duty-paid stock never goes back into the bond,
 *              #13, BW12).
 * Set-up (bond.setup): createWarehouse() (the one bond warehouse), admit() / withdraw() (the item row FOR UPDATE, as a merge takes it: R3-6),
 * closeOpening() (the item's reconcile: what was counted here = CW here; BW8), addBay() / addLevel() / addLine() (CW-1283: the places are named
 * BAY LEVEL [- LINE], A1 / A1-3, PlaceCode), renamePlace(), setPlaceActive() (off only when empty, with its lines), splitLevel() (a level into N
 * lines, its stock moved to line 1 in a MOVE, R3-7).
 *
 * Lock order (PLAN s3; one rule): the series row (a new record's number) -> the record row -> the bond_place rows touched, ascending id, with their
 * levels -> Stock::lock() of every (MAIN, item) and (bond, item) the record touches (so every bond record is serialised with the reservations,
 * dispatches and counts of the item here) -> the bond_stock rows, ascending (place, item) -> flush(). Every record and a count's posting hold the
 * bond's warehouse row FOR SHARE from before their places (newDoc, postCount; L7: the switch-off takes it FOR UPDATE before its balances). Set-up
 * of places takes the bond warehouse row first (FOR UPDATE); admit takes the item row (as a merge; it locks no balance); withdraw takes the
 * item's bond balance, then its row, then its admission (#14, BW51); closeOpening takes the balances, then the item's admission row (L2). Nothing with a foreign key is written after the stock locks but a
 * record's lines (their key is the record row this transaction holds): bond_stock, bond_journal and bond_opening have none (I21).
 *
 * After every posting the touched pairs are checked (PLAN s12): each place figure = the sum of its journal = its last qty_after, and each item's
 * places add up to the bond's on hand. The whole check runs every night (BondInvariants).
 *
 * One instant per posting (fix round 2, #10; docs/decisions.md BW44): a record takes its time ONCE, after its locks (instant()); that time is
 * its posted_at, its lines', journal rows' and ledger rows' times, the UK day its trial flag and its put-in deadline are judged on. The bond
 * warehouse is re-checked switched on under its own row lock (#11, BW45). A place holds at most PLACE_ITEMS_MAX different items, so every place
 * can be counted on one sheet (#3, BW46).
 */
final class BondService
{
    /** The prefix of each kind's numbers (bond_series). */
    public const PREFIX = ['put_in' => 'BPI', 'take_out' => 'BTO', 'move' => 'BMV', 'count' => 'BCN', 'correction' => 'BCR'];
    /** Lines of one record at most. */
    public const MAX_LINES = 200;
    /** Different items one place holds at most (fix round 2, #3; BW46): a record or a count that would bring more onto a place is refused. */
    public const PLACE_ITEMS_MAX = 100;
    /** Lines of one count sheet at most: a full place and lines for items found there (#3; BW46). More is refused, never cut. */
    public const COUNT_LINES_MAX = 150;
    /** Units of one line at most. */
    public const MAX_QTY = 1_000_000;
    public const NOTE_MAX = 255;
    public const REASON_MIN = 3;
    public const REASON_MAX = 500;
    /**
     * The place names (CW-1283, 0108 ck_bond_place_code; PlaceCode): levels of a bay 1-9 ("A1 will be the bottom"), lines of a level 1-99, bays
     * A .. ZZ (702) within bond.bays_max (its baseline BAYS_DEFAULT: A to AZ). No shelves any more: the old row and shelf are the bay.
     */
    public const LEVELS_MAX = 9;
    public const LINES_MAX = 99;
    public const BAYS_ALLOWED = PlaceCode::BAYS_ALLOWED;
    public const BAYS_DEFAULT = 52;
    /**
     * The most places the bond may have (CW-1283 round 2, the Codex final review M5): every add past it is refused whole under the bond's row lock
     * (409 places_full), so the places list (BondViews::places, its LIMIT) always holds every place.
     */
    public const PLACES_MAX = 5000;
    /** The duty rate when the setting is missing (pence per ml; receiving.duty_pence_per_ml as seeded). */
    public const DEFAULT_PENCE_PER_ML = 22;

    private readonly Stock $stock;
    private readonly BondPass $pass;
    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;
    /** The posting's one instant (#10, BW44): set by instant() after a record's locks, cleared at every transaction's start and end. */
    private ?DateTimeImmutable $instant = null;

    /** @param (\Closure(): DateTimeImmutable)|null $clock CW's clock (tests pin it) */
    public function __construct(private readonly Db $db, ?Stock $stock = null, ?\Closure $clock = null)
    {
        $this->stock = $stock ?? new Stock($db);
        $this->pass = BondPass::issue();
        $this->clock = $clock ?? static fn (): DateTimeImmutable => Clock::now();
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------------------------------------------------------------------------

    /** @return array{id: int, code: string, name: string, is_active: bool}|null the bond warehouse (at most one: uq_warehouse_one_bond) */
    public static function bondWarehouse(Db $db): ?array
    {
        $w = $db->one("SELECT id, code, name, is_active FROM warehouse WHERE kind = 'bond'");
        return $w === null ? null : ['id' => (int) $w['id'], 'code' => (string) $w['code'], 'name' => (string) $w['name'], 'is_active' => (int) $w['is_active'] === 1];
    }

    /** @return list<array{sku_id: int, qty: int}> what a place holds now (qty > 0), by item */
    public static function heldAt(Db $db, int $placeId): array
    {
        return array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'qty' => (int) $r['qty']],
            $db->all('SELECT sku_id, qty FROM bond_stock WHERE place_id = ? AND qty > 0 ORDER BY sku_id', [$placeId]));
    }

    /**
     * The hash of a line as posted (bond_line.line_hash; BondInvariants recomputes it): every column a later change could move.
     *
     * @param array<string, mixed> $l a bond_line row (or what is about to be written)
     */
    public static function lineHash(string $number, array $l): string
    {
        $v = static fn (mixed $x): ?string => $x === null ? null : (string) $x;
        return hash('sha256', Idempotency::json([
            'number' => $number, 'line_no' => (int) $l['line_no'], 'sku_id' => (int) $l['sku_id'], 'from' => $v($l['from_place_id']), 'to' => $v($l['to_place_id']),
            'qty' => (int) $l['qty'], 'expected' => $v($l['expected']), 'counted' => $v($l['counted']), 'reason' => $v($l['reason']),
            'ml' => $l['liquid_ml'] === null ? null : number_format((float) $l['liquid_ml'], 1, '.', ''), 'liable' => $v($l['duty_liable']),
            'rate' => (int) $l['pence_per_ml'], 'duty' => $v($l['duty_pence']), 'trial' => (int) $l['trial'],
        ]));
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Set-up: the warehouse, the admitted items
    // ------------------------------------------------------------------------------------------------------------------------------------

    /** Adds THE bond warehouse (bond.setup): never sellable, our own stock, kind bond (never changed). 409 bond_exists when there is one. */
    public function createWarehouse(Caller $caller, string $code, string $name, string $reason): int
    {
        $reason = ConfigHistory::reason($reason);
        $code = strtoupper(trim($code));
        if (preg_match(\CW\Admin\Warehouses::CODE_PATTERN, $code) !== 1) {
            throw new CwException('bad_code', 'a warehouse code is 2 to 32 capital letters, digits or _, starting with a letter', 400, ['field' => 'code']);
        }
        $name = self::name($name);
        return $this->tx(function (Db $db) use ($caller, $code, $name, $reason): int {
            $this->authorise($db, $caller, 'bond.setup');
            if (self::bondWarehouse($db) !== null) {
                throw new CwException('bond_exists', 'there is a bonded warehouse already (one only)', 409);
            }
            if ($db->value('SELECT id FROM warehouse WHERE code = ? FOR UPDATE', [$code]) !== null) {
                throw new CwException('warehouse_exists', "there is a warehouse {$code} already", 409, ['field' => 'code']);
            }
            $sort = (int) ($db->value('SELECT MAX(sort_order) FROM warehouse') ?? 0) + 10;
            try {
                $id = $db->insert("INSERT INTO warehouse (code, name, is_sellable, is_active, stock_owner, owner_entity, note, sort_order, kind) "
                    . "VALUES (?, ?, 0, 1, 'own', NULL, NULL, ?, 'bond')", [$code, $name, min(65535, $sort)]);
            } catch (\PDOException $e) {
                if (Db::driverCode($e) === 1062) {
                    throw new CwException('bond_exists', 'there is a bonded warehouse already (one only)', 409);
                }
                throw $e;
            }
            $after = ConfigHistory::state($db, 'warehouse', $code) ?? throw new \LogicException('the warehouse just added is missing');
            $v = ConfigHistory::record($db, $caller, 'warehouse', $code, 'add', null, $after, $reason);
            Audit::write($db, $caller, 'bond.warehouse', 'warehouse', $code, null, ['id' => $id, 'kind' => 'bond', 'after' => $after, 'reason' => $reason,
                'version' => $v['version']]);
            return $id;
        });
    }

    /** Admits an item to the bond (bond.setup): its row FOR UPDATE (a merge's lock, R3-6); never a merged-away item; once per open period. */
    public function admit(Caller $caller, int $skuId, ?string $note = null): int
    {
        $note = self::note($note);
        return $this->tx(function (Db $db) use ($caller, $skuId, $note): int {
            $this->authorise($db, $caller, 'bond.setup');
            $this->bond($db);
            $s = $db->one('SELECT id, merged_into_sku_id FROM sku WHERE id = ? FOR UPDATE', [$skuId]) ?? throw new CwException('unknown_sku', 'there is no such item', 404);
            if ($s['merged_into_sku_id'] !== null) {
                throw new CwException('merged_item', "item {$skuId} was joined into item {$s['merged_into_sku_id']}: admit that one", 409,
                    ['merged_into' => (int) $s['merged_into_sku_id']]);
            }
            // Fix round 2 (#12, BW50): the bond holds our own stock only; a shop's own item (CW-1153, an open item_owner period) is never admitted.
            // Read under the item's row, the lock ItemOwners::add / markItems take before they mark one (and they refuse an admitted item).
            if ($db->value('SELECT 1 FROM item_owner WHERE sku_id = ? AND to_at IS NULL LIMIT 1', [$skuId]) !== null) {
                throw new CwException('own_item', "item {$skuId} is a shop's own item (Settings > Own items): the bond holds our own stock only", 409, ['sku_id' => $skuId]);
            }
            if ($db->value('SELECT id FROM bond_item WHERE active_sku_id = ?', [$skuId]) !== null) {
                throw new CwException('already_admitted', "item {$skuId} is admitted already", 409);
            }
            $id = $db->insert('INSERT INTO bond_item (sku_id, admitted_by, admitted_actor, admitted_at, note) VALUES (?, ?, ?, ?, ?)',
                [$skuId, $caller->staffUserId, $caller->actor, $this->nowDb(), $note]);
            Audit::write($db, $caller, 'bond.admit', 'sku', (string) $skuId, null, ['bond_item' => $id, 'note' => $note]);
            return $id;
        });
    }

    /** The items one form allows at most (admitAll). */
    public const ADMIT_MAX = 50;

    /**
     * Admits several items at once (CW-1306, docs/decisions.md BE12): each through admit() as it is (its permission, its locks, its refusals, its own
     * bond_item row and audit row, the same note), all in ONE transaction, in the order of their ids: all of them or none. A refusal names the item it
     * is about (`sku_id`).
     *
     * @param list<int> $skuIds
     * @return list<int> the bond_item ids, in the order of the items' ids
     */
    public function admitAll(Caller $caller, array $skuIds, ?string $note = null): array
    {
        $ids = array_values(array_unique($skuIds));
        sort($ids);
        if ($ids === [] || $ids[0] < 1) {
            throw new CwException('unknown_sku', 'no item to admit', 422);
        }
        if (count($ids) > self::ADMIT_MAX) {
            throw new CwException('admit_too_many', 'at most ' . self::ADMIT_MAX . ' items are admitted at once', 422);
        }
        return $this->tx(function () use ($caller, $ids, $note): array {
            $out = [];
            foreach ($ids as $id) {
                try {
                    $out[] = $this->admit($caller, $id, $note);
                } catch (CwException $e) {
                    throw new CwException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->detail + ['sku_id' => $id]);
                }
            }
            return $out;
        });
    }

    /**
     * Ends an item's admission (bond.setup): only when the bond holds none of it. Its history stays (it is never merged or split). Lock order
     * (fix round 2, #14; BW51): the item's bond balance, THEN its row (the stock core's order: Stock::setPolicy, reservations), then the admission
     * row FOR UPDATE, read again under them.
     */
    public function withdraw(Caller $caller, int $skuId, string $reason): void
    {
        $reason = self::reason($reason);
        $this->tx(function (Db $db) use ($caller, $skuId, $reason): void {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->bond($db);
            $db->value('SELECT id FROM sku WHERE id = ?', [$skuId]) ?? throw new CwException('unknown_sku', 'there is no such item', 404);
            $db->value('SELECT id FROM bond_item WHERE active_sku_id = ?', [$skuId]) ?? throw new CwException('not_admitted', "item {$skuId} is not admitted", 409);
            $this->stock->lock([[$bond['id'], $skuId]]);
            $db->one('SELECT id FROM sku WHERE id = ? FOR UPDATE', [$skuId]) ?? throw new CwException('unknown_sku', 'there is no such item', 404);
            $item = $db->one('SELECT id FROM bond_item WHERE active_sku_id = ? FOR UPDATE', [$skuId])
                ?? throw new CwException('not_admitted', "item {$skuId} is not admitted", 409);
            $held = (int) $db->value('SELECT COALESCE(SUM(s.qty), 0) FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.sku_id = ?',
                [$bond['id'], $skuId]);
            if ($held !== 0 || $this->stock->row($bond['id'], $skuId)['on_hand'] !== 0) {
                throw new CwException('item_in_bond', "the bond still holds item {$skuId}: take it out first", 409);
            }
            $db->exec('UPDATE bond_item SET withdrawn_at = ?, withdrawn_by = ?, withdrawn_actor = ?, withdraw_reason = ? WHERE id = ?',
                [$this->nowDb(), $caller->staffUserId, $caller->actor, $reason, (int) $item['id']]);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.withdraw', 'sku', (string) $skuId, null, ['bond_item' => (int) $item['id'], 'reason' => $reason]);
        });
    }

    /**
     * Closes an item's opening (bond.setup; BW8, R3-1): the reconcile "what was counted here + what the bond's places hold = CW's total" must hold,
     * i.e. the units counted here now are what CW holds here. 409 reconcile_differs (with the figures) otherwise: count here first. Afterwards a
     * put-in of the item is a second one (bond.correct and a reason). Lock order (L2, BW38): the balances (MAIN, the bond: Stock::lock) and then
     * the item's admission row (bond_item FOR UPDATE), the order of a reservation (balances, then the item); never the item's sku row (a merge or
     * split of an admitted item is refused anyway; the admission row keeps it apart from a withdrawal and a second close).
     *
     * @return array{main_counted: int, main_on_hand: int, bond_on_hand: int, bond_places: int, total: int}
     */
    public function closeOpening(Caller $caller, int $skuId, int $mainCounted, string $reason): array
    {
        $reason = self::reason($reason);
        if ($mainCounted < 0 || $mainCounted > self::MAX_QTY) {
            throw new CwException('bad_qty', 'the units counted here are a whole number, 0 or more', 400, ['field' => 'main_counted']);
        }
        return $this->tx(function (Db $db) use ($caller, $skuId, $mainCounted, $reason): array {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->bond($db);
            $here = $this->hereId();
            $db->value('SELECT id FROM sku WHERE id = ?', [$skuId]) ?? throw new CwException('unknown_sku', 'there is no such item', 404);
            $db->value('SELECT id FROM bond_item WHERE active_sku_id = ?', [$skuId]) ?? throw new CwException('not_admitted', "item {$skuId} is not admitted", 409);
            $this->stock->lock([[$here, $skuId], [$bond['id'], $skuId]]);
            $item = $db->one('SELECT id, opening_closed_at FROM bond_item WHERE active_sku_id = ? FOR UPDATE', [$skuId])
                ?? throw new CwException('not_admitted', "item {$skuId} is not admitted", 409);
            if ($item['opening_closed_at'] !== null || $this->admitted($db, [$skuId])[$skuId]['opening_closed']) {
                // #6 (BW49): closed in this admission or an earlier one: closed for good
                throw new CwException('opening_closed', "the opening of item {$skuId} is closed already", 409);
            }
            $places = (int) $db->value('SELECT COALESCE(SUM(s.qty), 0) FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.sku_id = ?',
                [$bond['id'], $skuId]);
            $fig = ['main_counted' => $mainCounted, 'main_on_hand' => $this->stock->row($here, $skuId)['on_hand'],
                'bond_on_hand' => $this->stock->row($bond['id'], $skuId)['on_hand'], 'bond_places' => $places];
            $fig['total'] = $fig['main_on_hand'] + $fig['bond_on_hand'];
            if ($fig['bond_places'] !== $fig['bond_on_hand']) {
                throw new \LogicException("item {$skuId}: the bond's places hold {$places}, its on hand is {$fig['bond_on_hand']}");
            }
            if ($mainCounted !== $fig['main_on_hand']) {
                throw new CwException('reconcile_differs', "item {$skuId}: {$mainCounted} counted here, CW holds {$fig['main_on_hand']} here "
                    . "({$fig['bond_on_hand']} in the bond, {$fig['total']} in all): count here first", 409, $fig);
            }
            $db->exec('UPDATE bond_item SET opening_closed_at = ?, opening_closed_by = ?, opening_closed_actor = ?, opening_reconcile = ? WHERE id = ?',
                [$this->nowDb(), $caller->staffUserId, $caller->actor, Idempotency::json($fig + ['reason' => $reason]), (int) $item['id']]);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.opening_close', 'sku', (string) $skuId, null, $fig + ['reason' => $reason]);
            return $fig;
        });
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Set-up: places
    // ------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Adds a bay of places (bond.setup; CW-1283, docs/decisions.md BW68): $bay its letters (A .. ZZ within bond.bays_max, any case), $levels 1-9
     * levels "A1" (the floor) .. "A<n>", and on each level $linesEach lines "A1-1" .. (0: none yet, the level holds stock itself until it is
     * split; N: each level made split already, so it never holds stock itself). One audited action; refused when the bay has places already
     * (409 bay_exists: add a level to it).
     *
     * @return list<int> the new places' ids, in the walking order (a level, then its lines)
     */
    public function addBay(Caller $caller, string $bay, int $levels, int $linesEach, string $reason): array
    {
        $reason = self::reason($reason);
        if ($levels < 1 || $levels > self::LEVELS_MAX || $linesEach < 0 || $linesEach > self::LINES_MAX) {
            throw new CwException('bad_size', 'a bay has 1 to ' . self::LEVELS_MAX . ' levels with 0 to ' . self::LINES_MAX . ' lines on each', 400);
        }
        return $this->tx(function (Db $db) use ($caller, $bay, $levels, $linesEach, $reason): array {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->lockBond($db);
            $bay = $this->bay($db, $bay);
            if ($this->bayLevels($db, $bond['id'], $bay) !== []) {
                throw new CwException('bay_exists', "bay {$bay} has places already: add a level to it", 409);
            }
            $this->checkRoom($db, $bond['id'], $levels * (1 + $linesEach));
            $ids = [];
            for ($l = 1; $l <= $levels; $l++) {
                $code = PlaceCode::level($bay, $l);
                $ids[] = $level = $this->insertPlace($db, $caller, $bond['id'], $code, null);
                for ($n = 1; $n <= $linesEach; $n++) {
                    $ids[] = $this->insertPlace($db, $caller, $bond['id'], PlaceCode::line($code, $n), $level);
                }
            }
            Audit::write($db, $caller, 'bond.bay_add', 'bond_place', $bay, null, ['bay' => $bay, 'levels' => $levels, 'lines_each' => $linesEach,
                'places' => count($ids), 'reason' => $reason]);
            return $ids;
        });
    }

    /** Adds the next level on top of a bay (bond.setup): A3 after A2; a bay has 9 at most (409 bay_full). */
    public function addLevel(Caller $caller, string $bay, string $reason): int
    {
        $reason = self::reason($reason);
        return $this->tx(function (Db $db) use ($caller, $bay, $reason): int {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->lockBond($db);
            $bay = $this->bay($db, $bay);
            $levels = $this->bayLevels($db, $bond['id'], $bay);
            if ($levels === []) {
                throw new CwException('no_bay', "bay {$bay} has no places yet: add the bay", 409);
            }
            $last = max($levels);
            if ($last >= self::LEVELS_MAX) {
                throw new CwException('bay_full', "bay {$bay} has " . self::LEVELS_MAX . ' levels already', 409);
            }
            $this->checkRoom($db, $bond['id'], 1);
            $code = PlaceCode::level($bay, $last + 1);
            $id = $this->insertPlace($db, $caller, $bond['id'], $code, null);
            Audit::write($db, $caller, 'bond.level_add', 'bond_place', $code, null, ['id' => $id, 'reason' => $reason]);
            return $id;
        });
    }

    /**
     * Adds the next line to a level that is split already (bond.setup): A1-4 after A1-3, 99 at most (409 level_full). The new line is switched on,
     * so (fix round 2, #5; BW48) the level's locked checks of switching a line on (setPlaceActive) apply: the level switched on, holding no stock,
     * not being counted (a level with a switched-on line holds nothing and is not counted: BI3, BW36).
     */
    public function addLine(Caller $caller, int $levelId, string $reason): int
    {
        $reason = self::reason($reason);
        return $this->tx(function (Db $db) use ($caller, $levelId, $reason): int {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->lockBond($db);
            $level = $this->lockPlaces($db, $bond['id'], [$levelId])[$levelId];
            if ($level['parent_id'] !== null) {
                throw new CwException('not_a_level', "{$level['code']} is a line: lines are added to a level", 409);
            }
            if (!$level['is_active']) {
                throw new CwException('place_off', "{$level['code']} is switched off: switch it on first", 409);
            }
            if ($level['open_count_doc_id'] !== null) {
                throw new CwException('place_counting', "{$level['code']} is being counted: post or abandon its count first", 409);
            }
            if ($db->value('SELECT 1 FROM bond_stock WHERE place_id = ? AND qty <> 0 LIMIT 1', [$levelId]) !== null) {
                throw new CwException('level_holds_stock', "{$level['code']} holds stock: move it to another place first (a level with a line switched on "
                    . 'holds none)', 409);
            }
            $last = 0;
            foreach ($db->column('SELECT code FROM bond_place WHERE parent_id = ?', [$levelId]) as $c) {
                $last = max($last, (int) (PlaceCode::parse((string) $c)['line'] ?? 0));
            }
            if ($last === 0) {
                throw new CwException('not_split', "{$level['code']} has no lines: split it first (its stock goes to line 1)", 409);
            }
            if ($last >= self::LINES_MAX) {
                throw new CwException('level_full', "{$level['code']} has " . self::LINES_MAX . ' lines already', 409);
            }
            $this->checkRoom($db, $bond['id'], 1);
            $code = PlaceCode::line($level['code'], $last + 1);
            $id = $this->insertPlace($db, $caller, $bond['id'], $code, $levelId);
            Audit::write($db, $caller, 'bond.line_add', 'bond_place', $code, null, ['id' => $id, 'reason' => $reason]);
            return $id;
        });
    }

    public function renamePlace(Caller $caller, int $placeId, string $name, string $reason): void
    {
        $reason = self::reason($reason);
        $name = self::name($name);
        $this->tx(function (Db $db) use ($caller, $placeId, $name, $reason): void {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->lockBond($db);
            $p = $this->lockPlaces($db, $bond['id'], [$placeId])[$placeId];
            if ($p['name'] === $name) {
                return;
            }
            $db->exec('UPDATE bond_place SET name = ? WHERE id = ?', [$name, $placeId]);
            Audit::write($db, $caller, 'bond.place_rename', 'bond_place', $p['code'], null, ['id' => $placeId, 'before' => $p['name'], 'after' => $name, 'reason' => $reason]);
        });
    }

    /**
     * Switches a place off (bond.setup; only when it and its lines hold nothing and none is being counted; a level's lines go off with it) or
     * on again (a line only while its level is on, holds no stock and is not being counted: a level with a switched-on line holds nothing, BI3;
     * M3, BW36). The level is locked with its line (lockPlaces), as every record that puts stock on it locks it.
     */
    public function setPlaceActive(Caller $caller, int $placeId, bool $active, string $reason): void
    {
        $reason = self::reason($reason);
        $this->tx(function (Db $db) use ($caller, $placeId, $active, $reason): void {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->lockBond($db);
            $lines = array_map('intval', $db->column('SELECT id FROM bond_place WHERE parent_id = ? ORDER BY id', [$placeId]));
            $locked = $this->lockPlaces($db, $bond['id'], [$placeId, ...($active ? [] : $lines)]);
            $p = $locked[$placeId];
            if ($active) {
                $level = $p['parent_id'] === null ? null : $locked[$p['parent_id']];
                if ($level !== null && !$level['is_active']) {
                    throw new CwException('level_off', "{$p['code']}'s level is switched off: switch it on first", 409);
                }
                if ($p['is_active']) {
                    return;
                }
                if ($level !== null) {
                    if ($level['open_count_doc_id'] !== null) {
                        throw new CwException('place_counting', "{$level['code']} is being counted: post or abandon its count first", 409);
                    }
                    if ($db->value('SELECT 1 FROM bond_stock WHERE place_id = ? AND qty <> 0 LIMIT 1', [$level['id']]) !== null) {
                        throw new CwException('level_holds_stock', "{$level['code']} holds stock: move it to another place first (a level with a line switched on "
                            . 'holds none)', 409);
                    }
                }
                $db->exec('UPDATE bond_place SET is_active = 1 WHERE id = ?', [$placeId]);
            } else {
                $all = [$placeId, ...$lines];
                foreach ($all as $id) {
                    if ($locked[$id]['open_count_doc_id'] !== null) {
                        throw new CwException('place_counting', "{$locked[$id]['code']} is being counted: post or abandon its count first", 409);
                    }
                }
                if ($db->value('SELECT 1 FROM bond_stock WHERE place_id IN (' . implode(',', array_fill(0, count($all), '?')) . ') AND qty <> 0 LIMIT 1', $all) !== null) {
                    throw new CwException('place_not_empty', "{$p['code']} still holds stock: move it out first", 409);
                }
                $db->exec('UPDATE bond_place SET is_active = 0 WHERE id IN (' . implode(',', array_fill(0, count($all), '?')) . ')', $all);
            }
            Audit::write($db, $caller, $active ? 'bond.place_on' : 'bond.place_off', 'bond_place', $p['code'], null, ['id' => $placeId, 'reason' => $reason]
                + ($active ? [] : ['lines' => $lines]));
        });
    }

    /**
     * Splits a level into $lines lines "A1-1" .. (bond.setup; R3-7): only a level with no lines yet, switched on, not being counted. Its stock
     * moves to line 1 in a MOVE record of its own (a BMV number) in the same transaction; from then on the level holds nothing.
     *
     * @return array{lines: list<int>, move: ?array{doc_id: int, number: string}}
     */
    public function splitLevel(Caller $caller, int $levelId, int $lines, string $reason, ?string $formKey = null): array
    {
        $reason = self::reason($reason);
        if ($lines < 2 || $lines > self::LINES_MAX) {
            throw new CwException('bad_size', 'a level is split into 2 to ' . self::LINES_MAX . ' lines', 400, ['field' => 'lines']);
        }
        $formKey = $formKey === null ? null : self::formKey($formKey);
        return $this->tx(function (Db $db) use ($caller, $levelId, $lines, $reason, $formKey): array {
            $this->authorise($db, $caller, 'bond.setup');
            $bond = $this->bond($db);
            // The move's number first (the series comes before every place in the lock order): read before the lock whether the level holds
            // anything, and re-check under it (a record that changed it meanwhile: 409 place_changed, nothing kept, the number with it).
            $had = $db->value('SELECT 1 FROM bond_stock WHERE place_id = ? AND qty > 0 LIMIT 1', [$levelId]) !== null;
            $doc = null;
            if ($had) {
                // newDoc takes the bond's row FOR SHARE after the series row (the records' lock order); another split with stock waits at the
                // series row (BMV), a set-up action or an empty level's split at the bond's row: the count of places below is one at a time.
                $doc = $this->newDoc($db, $caller, $bond['id'], 'move', 'posted', $formKey, null, null,
                    mb_substr("split of a level into {$lines} lines: {$reason}", 0, self::REASON_MAX), null);
            } else {
                // Round 2 (Codex M7): an empty level's split takes the bond's row too, before its places: FOR UPDATE as every other set-up of
                // places (switched on, re-read under the lock: 409 bond_off), so its count of places (M5) is one at a time with theirs.
                $this->lockBond($db);
            }
            $level = $this->lockPlaces($db, $bond['id'], [$levelId])[$levelId];
            if ($level['parent_id'] !== null) {
                throw new CwException('not_a_level', "{$level['code']} is a line: only a level is split", 409);
            }
            if (!$level['is_active']) {
                throw new CwException('place_off', "{$level['code']} is switched off", 409);
            }
            if ($level['open_count_doc_id'] !== null) {
                throw new CwException('place_counting', "{$level['code']} is being counted: post or abandon its count first", 409);
            }
            if ($db->value('SELECT 1 FROM bond_place WHERE parent_id = ? LIMIT 1', [$levelId]) !== null) {
                throw new CwException('already_split', "{$level['code']} has lines already: add a line instead", 409);
            }
            $held = self::heldAt($db, $levelId);
            if (($held !== []) !== $had) {
                throw new CwException('place_changed', "{$level['code']} changed while it was split: try again", 409);
            }
            $this->checkRoom($db, $bond['id'], $lines);
            $ids = [];
            for ($i = 1; $i <= $lines; $i++) {
                $ids[] = $this->insertPlace($db, $caller, $bond['id'], PlaceCode::line($level['code'], $i), $levelId);
            }
            $move = null;
            if ($doc !== null) {
                $here = $this->hereId();
                $skus = array_column($held, 'sku_id');
                $this->stock->lock(self::pairs($here, $bond['id'], $skus));
                $rows = $this->lockStock($db, array_merge(...array_map(static fn (int $s): array => [[$levelId, $s], [$ids[0], $s]], $skus)));
                $this->instant($db, $doc);
                $snap = $this->snapshotContext($db);
                $no = 0;
                $touched = [];
                foreach ($held as $h) {
                    $lineId = $this->writeLine($db, $doc, ++$no, ['sku_id' => $h['sku_id'], 'from_place_id' => $levelId, 'to_place_id' => $ids[0], 'qty' => $h['qty']],
                        $snap, null);
                    $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $levelId, $h['sku_id'], -$h['qty'], null, null);
                    $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $ids[0], $h['sku_id'], $h['qty'], null, null);
                    $touched[] = [$levelId, $h['sku_id']];
                    $touched[] = [$ids[0], $h['sku_id']];
                }
                $this->checkTouched($db, $bond['id'], $touched);
                $this->stock->flush('bond');
                $move = ['doc_id' => $doc['id'], 'number' => $doc['number']];
            }
            Audit::write($db, $caller, 'bond.split', 'bond_place', $level['code'], null, ['id' => $levelId, 'lines' => $ids, 'reason' => $reason]
                + ($move === null ? [] : ['move' => $move['number'], 'held' => $held]));
            return ['lines' => $ids, 'move' => $move];
        });
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Records
    // ------------------------------------------------------------------------------------------------------------------------------------

    /**
     * PUT-IN: stock from the warehouse here into bond places (bond.record; a second put-in on a level, or after the item's opening closed:
     * bond.correct and a reason).
     *
     * @param list<array{sku_id: int, place_id: int, qty: int}> $lines
     * @return array{doc_id: int, number: string, lines: int, openings: int}
     */
    public function putIn(Caller $caller, string $formKey, array $lines, ?string $reason = null, ?string $note = null): array
    {
        $formKey = self::formKey($formKey);
        $lines = self::lines($lines, ['sku_id', 'place_id', 'qty']);
        $reason = $reason === null || trim($reason) === '' ? null : self::reason($reason);
        $note = self::note($note);
        return $this->tx(function (Db $db) use ($caller, $formKey, $lines, $reason, $note): array {
            $roles = $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $here = $this->hereId();
            $doc = $this->newDoc($db, $caller, $bond['id'], 'put_in', 'posted', $formKey, null, null, $reason, $note);
            $places = $this->lockPlaces($db, $bond['id'], array_column($lines, 'place_id'));
            foreach ($lines as $i => $l) {
                $this->checkInto($db, $places[$l['place_id']], $i + 1);
            }
            $skus = array_values(array_unique(array_column($lines, 'sku_id')));
            $this->stock->lock(self::pairs($here, $bond['id'], $skus));
            $want = [];
            foreach ($lines as $l) {
                $want[$l['sku_id']] = ($want[$l['sku_id']] ?? 0) + $l['qty'];
            }
            $items = $this->admitted($db, $skus);
            foreach ($want as $sku => $q) {
                if (!isset($items[$sku])) {
                    throw new CwException('not_admitted', "item {$sku} is not admitted to the bond", 409, ['sku_id' => $sku]);
                }
                $onHand = $this->stock->row($here, $sku)['on_hand'];
                if ($q > $onHand) {
                    throw new CwException('short_here', "item {$sku}: {$q} to put in, {$onHand} here", 409, ['sku_id' => $sku, 'on_hand' => $onHand, 'qty' => $q]);
                }
            }
            // The openings (R3-1): one per LEVEL and item, kept for ever. A level and item with one already, or an item whose opening is closed:
            // a second put-in, the stock controller's with a reason (#9).
            $groups = [];
            foreach ($lines as $i => $l) {
                $level = $places[$l['place_id']]['parent_id'] ?? $l['place_id'];
                $groups[$level . ':' . $l['sku_id']] ??= ['level' => $level, 'sku' => $l['sku_id'], 'qty' => 0, 'first' => $i];
                $groups[$level . ':' . $l['sku_id']]['qty'] += $l['qty'];
            }
            $second = [];
            foreach ($groups as $k => $g) {
                $had = $db->value('SELECT 1 FROM bond_opening WHERE level_id = ? AND sku_id = ?', [$g['level'], $g['sku']]) !== null;
                if ($had || $items[$g['sku']]['opening_closed']) {
                    $second[] = $k;
                }
            }
            if ($second !== []) {
                if (!Permissions::can($roles, 'bond.correct') && $caller->staffUserId !== null) {
                    throw new CwException('second_put_in', 'a level holds an opening of this item already (or its opening is closed): a second put-in is the '
                        . 'stock controller\'s, with a reason', 403, ['groups' => $second]);
                }
                if ($reason === null) {
                    throw new CwException('reason_required', 'a second put-in of an item on a level needs a reason', 422, ['field' => 'reason']);
                }
            }
            $rows = $this->lockStock($db, array_map(static fn (array $l): array => [$l['place_id'], $l['sku_id']], $lines));
            $this->checkPlaceItems($db, array_map(static fn (array $l): array => [$l['place_id'], $l['sku_id']], $lines), $places);
            // #10 (BW44): the posting's instant, after the locks; the deadline is judged on its UK day.
            $this->instant($db, $doc);
            $until = (string) (new Settings($db))->get('bond.put_in_from_main_until');
            if ($this->ukDay() > $until) {
                throw new CwException('put_in_closed', "stock goes into the bond from here only until {$until} (bond.put_in_from_main_until)", 409, ['until' => $until]);
            }
            $snap = $this->snapshotContext($db);
            $lineIds = [];
            $touched = [];
            foreach ($lines as $i => $l) {
                $lineId = $this->writeLine($db, $doc, $i + 1, ['sku_id' => $l['sku_id'], 'from_place_id' => null, 'to_place_id' => $l['place_id'], 'qty' => $l['qty']], $snap, null);
                $lineIds[$i] = $lineId;
                $main = $this->leg($caller, $here, $l['sku_id'], -$l['qty'], 'transfer_out', $doc, $i + 1);
                $bondLeg = $this->leg($caller, $bond['id'], $l['sku_id'], $l['qty'], 'transfer_in', $doc, $i + 1);
                $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $l['place_id'], $l['sku_id'], $l['qty'], $bondLeg, $main);
                $touched[] = [$l['place_id'], $l['sku_id']];
            }
            $openings = 0;
            foreach ($groups as $k => $g) {
                if (in_array($k, $second, true)) {
                    continue;
                }
                $db->exec('INSERT INTO bond_opening (level_id, sku_id, doc_id, line_id, qty, staff_user_id, actor, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$g['level'], $g['sku'], $doc['id'], $lineIds[$g['first']], $g['qty'], $caller->staffUserId, $caller->actor, $doc['at']]);
                $openings++;
            }
            $this->checkTouched($db, $bond['id'], $touched);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.put_in', 'bond_doc', $doc['number'], null, ['id' => $doc['id'], 'lines' => count($lines), 'units' => array_sum($want),
                'openings' => $openings, 'second' => $second, 'reason' => $reason]);
            return ['doc_id' => $doc['id'], 'number' => $doc['number'], 'lines' => count($lines), 'openings' => $openings];
        });
    }

    /**
     * TAKE-OUT: stock from bond places to the warehouse here (bond.record). $fromReleaseList: started from the release list, capped per item by
     * the paid shortage here read under the MAIN lock (R3-9: units of paid orders not covered by what is here).
     *
     * @param list<array{sku_id: int, place_id: int, qty: int}> $lines
     * @return array{doc_id: int, number: string, lines: int}
     */
    public function takeOut(Caller $caller, string $formKey, array $lines, ?string $note = null, bool $fromReleaseList = false): array
    {
        $formKey = self::formKey($formKey);
        $lines = self::lines($lines, ['sku_id', 'place_id', 'qty']);
        $note = self::note($note);
        return $this->tx(function (Db $db) use ($caller, $formKey, $lines, $note, $fromReleaseList): array {
            $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $here = $this->hereId();
            $doc = $this->newDoc($db, $caller, $bond['id'], 'take_out', 'posted', $formKey, null, null, null, $note, $fromReleaseList);
            $places = $this->lockPlaces($db, $bond['id'], array_column($lines, 'place_id'));
            foreach ($lines as $i => $l) {
                $this->checkFrom($places[$l['place_id']], $i + 1);
            }
            $skus = array_values(array_unique(array_column($lines, 'sku_id')));
            $this->stock->lock(self::pairs($here, $bond['id'], $skus));
            $rows = $this->lockStock($db, array_map(static fn (array $l): array => [$l['place_id'], $l['sku_id']], $lines));
            $this->checkEnough($rows, $lines, 'place_id', $places);
            if ($fromReleaseList) {
                $want = [];
                foreach ($lines as $l) {
                    $want[$l['sku_id']] = ($want[$l['sku_id']] ?? 0) + $l['qty'];
                }
                foreach ($want as $sku => $q) {
                    // R3-9 + fix round 2 (#2, BW43): the release list's own rule (ReleaseList::releasable), read under the MAIN lock: never while
                    // the records here are below 0 (a take-out would fill that deficit first and the same paid orders would read short again).
                    $r = $this->stock->row($here, $sku);
                    if ($r['on_hand'] < 0) {
                        throw new CwException('deficit_here', "item {$sku}: the records here are {$r['on_hand']} (below 0): count it here before a take-out from the release "
                            . 'list', 409, ['sku_id' => $sku, 'on_hand' => $r['on_hand']]);
                    }
                    $short = ReleaseList::releasable($r['on_hand'], $r['allocated']);
                    if ($q > $short) {
                        throw new CwException('over_shortage', "item {$sku}: {$q} to take out, the paid orders here are short of {$short} now", 409,
                            ['sku_id' => $sku, 'short' => $short, 'qty' => $q]);
                    }
                }
            }
            $this->instant($db, $doc);
            $snap = $this->snapshotContext($db);
            $touched = [];
            foreach ($lines as $i => $l) {
                $lineId = $this->writeLine($db, $doc, $i + 1, ['sku_id' => $l['sku_id'], 'from_place_id' => $l['place_id'], 'to_place_id' => null, 'qty' => $l['qty']],
                    $snap, $l['qty']);
                $bondLeg = $this->leg($caller, $bond['id'], $l['sku_id'], -$l['qty'], 'transfer_out', $doc, $i + 1);
                $main = $this->leg($caller, $here, $l['sku_id'], $l['qty'], 'transfer_in', $doc, $i + 1);
                $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $l['place_id'], $l['sku_id'], -$l['qty'], $bondLeg, $main);
                $touched[] = [$l['place_id'], $l['sku_id']];
            }
            $this->checkTouched($db, $bond['id'], $touched);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.take_out', 'bond_doc', $doc['number'], null, ['id' => $doc['id'], 'lines' => count($lines),
                'units' => array_sum(array_column($lines, 'qty')), 'release_list' => $fromReleaseList]);
            return ['doc_id' => $doc['id'], 'number' => $doc['number'], 'lines' => count($lines)];
        });
    }

    /**
     * MOVE: stock from one bond place to another (bond.record). No stock ledger row: the bond's figure does not change.
     *
     * @param list<array{sku_id: int, from_place_id: int, to_place_id: int, qty: int}> $lines
     * @return array{doc_id: int, number: string, lines: int}
     */
    public function move(Caller $caller, string $formKey, array $lines, ?string $note = null): array
    {
        $formKey = self::formKey($formKey);
        $lines = self::lines($lines, ['sku_id', 'from_place_id', 'to_place_id', 'qty']);
        foreach ($lines as $i => $l) {
            if ($l['from_place_id'] === $l['to_place_id']) {
                throw new CwException('same_place', 'line ' . ($i + 1) . ': a move goes to another place', 422, ['line' => $i + 1]);
            }
        }
        $note = self::note($note);
        return $this->tx(function (Db $db) use ($caller, $formKey, $lines, $note): array {
            $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $here = $this->hereId();
            $doc = $this->newDoc($db, $caller, $bond['id'], 'move', 'posted', $formKey, null, null, null, $note);
            $places = $this->lockPlaces($db, $bond['id'], [...array_column($lines, 'from_place_id'), ...array_column($lines, 'to_place_id')]);
            foreach ($lines as $i => $l) {
                $this->checkFrom($places[$l['from_place_id']], $i + 1);
                $this->checkInto($db, $places[$l['to_place_id']], $i + 1);
            }
            $skus = array_values(array_unique(array_column($lines, 'sku_id')));
            $this->stock->lock(self::pairs($here, $bond['id'], $skus));
            $rows = $this->lockStock($db, [...array_map(static fn (array $l): array => [$l['from_place_id'], $l['sku_id']], $lines),
                ...array_map(static fn (array $l): array => [$l['to_place_id'], $l['sku_id']], $lines)]);
            $this->checkEnough($rows, $lines, 'from_place_id', $places);
            $this->checkPlaceItems($db, array_map(static fn (array $l): array => [$l['to_place_id'], $l['sku_id']], $lines), $places);
            $this->instant($db, $doc);
            $snap = $this->snapshotContext($db);
            $touched = [];
            foreach ($lines as $i => $l) {
                $lineId = $this->writeLine($db, $doc, $i + 1, ['sku_id' => $l['sku_id'], 'from_place_id' => $l['from_place_id'], 'to_place_id' => $l['to_place_id'],
                    'qty' => $l['qty']], $snap, null);
                $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $l['from_place_id'], $l['sku_id'], -$l['qty'], null, null);
                $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $l['to_place_id'], $l['sku_id'], $l['qty'], null, null);
                $touched[] = [$l['from_place_id'], $l['sku_id']];
                $touched[] = [$l['to_place_id'], $l['sku_id']];
            }
            $this->checkTouched($db, $bond['id'], $touched);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.move', 'bond_doc', $doc['number'], null, ['id' => $doc['id'], 'lines' => count($lines)]);
            return ['doc_id' => $doc['id'], 'number' => $doc['number'], 'lines' => count($lines)];
        });
    }

    /**
     * Opens a count sheet of ONE place (bond.record; R3-7): the place is frozen until the sheet is posted or abandoned. Not a level that has
     * lines (count its lines), not a place being counted.
     *
     * @return array{doc_id: int, number: string, version: int, place_id: int, held: list<array{sku_id: int, qty: int}>}
     */
    public function openCount(Caller $caller, string $formKey, int $placeId, ?string $note = null): array
    {
        $formKey = self::formKey($formKey);
        $note = self::note($note);
        return $this->tx(function (Db $db) use ($caller, $formKey, $placeId, $note): array {
            $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $doc = $this->newDoc($db, $caller, $bond['id'], 'count', 'open', $formKey, $placeId, null, null, $note);
            $p = $this->lockPlaces($db, $bond['id'], [$placeId])[$placeId];
            if (!$p['is_active']) {
                throw new CwException('place_off', "{$p['code']} is switched off", 409);
            }
            if ($p['open_count_doc_id'] !== null) {
                throw new CwException('place_counting', "{$p['code']} is being counted already", 409, ['doc_id' => $p['open_count_doc_id']]);
            }
            if ($p['parent_id'] === null && $db->value('SELECT 1 FROM bond_place WHERE parent_id = ? AND is_active = 1 LIMIT 1', [$placeId]) !== null) {
                throw new CwException('level_has_spots', "{$p['code']} is split into lines: count each line", 409);
            }
            $db->exec('UPDATE bond_place SET open_count_doc_id = ? WHERE id = ?', [$doc['id'], $placeId]);
            Audit::write($db, $caller, 'bond.count_open', 'bond_doc', $doc['number'], null, ['id' => $doc['id'], 'place' => $p['code']]);
            return ['doc_id' => $doc['id'], 'number' => $doc['number'], 'version' => 1, 'place_id' => $placeId, 'held' => self::heldAt($db, $placeId)];
        });
    }

    /**
     * Posts a count sheet (bond.record): $lines = every item counted at the place (each once): sku_id, counted (>= 0) and, for a difference, a
     * reason. Every item the place holds must be on it (unchanged ones too: 422 count_missing_item). A gain only for an admitted item.
     *
     * @param list<array{sku_id: int, counted: int, reason?: ?string}> $lines
     * @return array{doc_id: int, number: string, lines: int, differences: int}
     */
    public function postCount(Caller $caller, int $docId, int $expectedVersion, array $lines): array
    {
        if (!array_is_list($lines)) {
            throw new CwException('bad_lines', 'a count\'s lines are a list', 400);
        }
        if (count($lines) > self::COUNT_LINES_MAX) {
            // #3 (BW46): refused whole, never cut (a place holds at most PLACE_ITEMS_MAX items, so a full place always fits)
            throw new CwException('count_too_long', 'a count sheet has at most ' . self::COUNT_LINES_MAX . ' lines: ' . count($lines) . ' were sent, nothing was posted', 422,
                ['lines' => count($lines), 'max' => self::COUNT_LINES_MAX]);
        }
        $clean = [];
        foreach ($lines as $i => $l) {
            $sku = $l['sku_id'] ?? null;
            $counted = $l['counted'] ?? null;
            if (!is_int($sku) || $sku <= 0 || !is_int($counted) || $counted < 0 || $counted > self::MAX_QTY) {
                throw new CwException('bad_lines', 'line ' . ($i + 1) . ': an item and a count (0 or more)', 400, ['line' => $i + 1]);
            }
            if (isset($clean[$sku])) {
                throw new CwException('item_twice', 'line ' . ($i + 1) . ": item {$sku} is on the sheet twice", 422, ['line' => $i + 1]);
            }
            $r = $l['reason'] ?? null;
            $clean[$sku] = ['sku_id' => $sku, 'counted' => $counted, 'reason' => $r === null || trim((string) $r) === '' ? null : self::reason((string) $r), 'line' => $i + 1];
        }
        return $this->tx(function (Db $db) use ($caller, $docId, $expectedVersion, $clean): array {
            $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $here = $this->hereId();
            // L7 (BW40): a count's gain can bring an item into the bond, as a put-in can: the bond's row FOR SHARE first, as every record's row takes
            // it (newDoc), so switching the bond off the shops (BondSwitch, FOR UPDATE) never misses it.
            self::shareBond($db, $bond['id']);
            $doc = $this->lockOpenCount($db, $docId, $expectedVersion);
            $p = $this->lockPlaces($db, $bond['id'], [$doc['place_id']])[$doc['place_id']];
            if ($p['open_count_doc_id'] !== $docId) {
                throw new \LogicException("count {$doc['number']} is open but {$p['code']} is not frozen by it");
            }
            $heldNow = [];
            foreach (self::heldAt($db, $p['id']) as $h) {
                $heldNow[$h['sku_id']] = $h['qty'];
            }
            $skus = array_values(array_unique([...array_keys($clean), ...array_keys($heldNow)]));
            sort($skus);
            $this->stock->lock(self::pairs($here, $bond['id'], $skus));
            $rows = $this->lockStock($db, array_map(static fn (int $s): array => [$p['id'], $s], $skus));
            $missing = [];
            foreach ($rows as $r) {
                if ($r['qty'] > 0 && !isset($clean[$r['sku_id']])) {
                    $missing[] = $r['sku_id'];
                }
            }
            if ($missing !== []) {
                throw new CwException('count_missing_item', "{$p['code']} holds items not on the sheet (" . implode(', ', $missing) . '): count them too, 0 if none is there',
                    422, ['items' => $missing]);
            }
            $items = $this->admitted($db, array_keys($clean));
            // #3 (BW46): what the place holds after the count (each item counted above 0) stays within PLACE_ITEMS_MAX
            $after = count(array_filter($clean, static fn (array $c): bool => $c['counted'] > 0));
            if ($after > self::PLACE_ITEMS_MAX && $after > count(array_filter($heldNow, static fn (int $q): bool => $q > 0))) {
                throw new CwException('place_full', "{$p['code']} would hold {$after} different items: a place holds at most " . self::PLACE_ITEMS_MAX, 409,
                    ['max' => self::PLACE_ITEMS_MAX]);
            }
            $this->instant($db);
            $snap = $this->snapshotContext($db);
            $no = 0;
            $diffs = 0;
            $touched = [];
            ksort($clean);
            foreach ($clean as $sku => $c) {
                $expected = $rows[$p['id'] . ':' . $sku]['qty'];
                $diff = $c['counted'] - $expected;
                if ($diff !== 0 && $c['reason'] === null) {
                    throw new CwException('reason_required', "line {$c['line']}: a difference needs a reason", 422, ['line' => $c['line']]);
                }
                if ($diff > 0 && !isset($items[$sku])) {
                    // R3-6: a gain of an item that is not admitted never enters the bond (admit it first, or it is not bond stock).
                    throw new CwException('not_admitted', "line {$c['line']}: item {$sku} is not admitted to the bond: admit it first", 409, ['line' => $c['line']]);
                }
                $lineId = $this->writeLine($db, $doc, ++$no, ['sku_id' => $sku, 'from_place_id' => null, 'to_place_id' => $p['id'], 'qty' => $diff, 'expected' => $expected,
                    'counted' => $c['counted'], 'reason' => $c['reason']], $snap, $diff < 0 ? -$diff : null);
                if ($diff !== 0) {
                    $diffs++;
                    $bondLeg = $this->leg($caller, $bond['id'], $sku, $diff, 'adjustment', $doc, $no);
                    $this->placeChange($db, $caller, $rows, $doc['id'], $lineId, $p['id'], $sku, $diff, $bondLeg, null);
                }
                $touched[] = [$p['id'], $sku];
            }
            $db->exec('UPDATE bond_place SET open_count_doc_id = NULL WHERE id = ?', [$p['id']]);
            $now = $this->nowDb();
            $db->exec("UPDATE bond_doc SET status = 'posted', version = version + 1, posted_by = ?, posted_actor = ?, posted_at = ? WHERE id = ?",
                [$caller->staffUserId, $caller->actor, $now, $docId]);
            $this->checkTouched($db, $bond['id'], $touched);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.count_post', 'bond_doc', $doc['number'], null, ['id' => $docId, 'place' => $p['code'], 'lines' => $no, 'differences' => $diffs]);
            return ['doc_id' => $docId, 'number' => $doc['number'], 'lines' => $no, 'differences' => $diffs];
        });
    }

    /** Abandons an open count sheet (bond.record; audited with its reason): the place is free again, nothing is booked. */
    public function abandonCount(Caller $caller, int $docId, int $expectedVersion, string $reason): void
    {
        $reason = self::reason($reason);
        $this->tx(function (Db $db) use ($caller, $docId, $expectedVersion, $reason): void {
            $this->authorise($db, $caller, 'bond.record');
            $bond = $this->bond($db);
            $doc = $this->lockOpenCount($db, $docId, $expectedVersion);
            $p = $this->lockPlaces($db, $bond['id'], [$doc['place_id']])[$doc['place_id']];
            if ($p['open_count_doc_id'] !== $docId) {
                throw new \LogicException("count {$doc['number']} is open but {$p['code']} is not frozen by it");
            }
            $db->exec('UPDATE bond_place SET open_count_doc_id = NULL WHERE id = ?', [$p['id']]);
            $db->exec("UPDATE bond_doc SET status = 'abandoned', version = version + 1, abandoned_by = ?, abandoned_actor = ?, abandoned_at = ?, abandon_reason = ? "
                . 'WHERE id = ?', [$caller->staffUserId, $caller->actor, $this->nowDb(), $reason, $docId]);
            Audit::write($db, $caller, 'bond.count_abandon', 'bond_doc', $doc['number'], null, ['id' => $docId, 'place' => $p['code'], 'reason' => $reason]);
        });
    }

    /**
     * CORRECTION of a recording mistake (bond.correct, a reason): $qty units of put-in, take-out or move line $lineId booked the other way
     * round (the exact inverse legs). The class docblock says when it is refused.
     *
     * @return array{doc_id: int, number: string, corrected: int, left: int}
     */
    public function correct(Caller $caller, string $formKey, int $lineId, int $qty, string $reason, ?string $note = null): array
    {
        $formKey = self::formKey($formKey);
        $reason = self::reason($reason);
        $note = self::note($note);
        if ($qty < 1 || $qty > self::MAX_QTY) {
            throw new CwException('bad_qty', 'a correction puts right 1 or more units', 400, ['field' => 'qty']);
        }
        return $this->tx(function (Db $db) use ($caller, $formKey, $lineId, $qty, $reason, $note): array {
            $this->authorise($db, $caller, 'bond.correct');
            $bond = $this->bond($db);
            $here = $this->hereId();
            $doc = $this->newDoc($db, $caller, $bond['id'], 'correction', 'posted', $formKey, null, $lineId, $reason, $note);
            // The original line as posted (bond_line is INSERT-only): its snapshot is the correction's (M1, BW34).
            $o = $db->one('SELECT l.id, l.doc_id, l.sku_id, l.from_place_id, l.to_place_id, l.qty, CAST(l.liquid_ml AS CHAR) AS liquid_ml, l.duty_liable, l.pence_per_ml, '
                . 'l.duty_pence, l.trial, d.kind, d.status, d.number, d.posted_at FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE l.id = ?', [$lineId])
                ?? throw new CwException('unknown_line', 'there is no such line', 404);
            // The original record's row: the corrections of one line are decided one after the other (the BCR series serialises them too).
            $db->one('SELECT id FROM bond_doc WHERE id = ? FOR UPDATE', [(int) $o['doc_id']]);
            if (!in_array($o['kind'], ['put_in', 'take_out', 'move'], true) || $o['status'] !== 'posted') {
                throw new CwException('not_correctable', "line {$lineId} is not a posted put-in, take-out or move: a count is put right by counting again", 409);
            }
            $sku = (int) $o['sku_id'];
            $from = $o['from_place_id'] === null ? null : (int) $o['from_place_id'];
            $to = $o['to_place_id'] === null ? null : (int) $o['to_place_id'];
            $postedAt = (string) $o['posted_at'];
            if ($o['kind'] === 'take_out' && (int) $o['trial'] === 0) {
                // BW12 (#13) + fix round 2 (#4, BW47): duty is owed on it (its line says so, as posted: never today's bond.duty_from, which may have
                // moved since); duty-paid stock never goes back into the bond.
                throw new CwException('duty_paid', "{$o['number']} was taken out when duty is owed: it is never put back into the bond", 409);
            }
            $sofar = $db->one("SELECT COALESCE(SUM(l.qty), 0) AS qty, COALESCE(SUM(l.duty_pence), 0) AS duty FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id "
                . "WHERE d.kind = 'correction' AND d.status = 'posted' AND d.corrects_line_id = ?", [$lineId]) ?? ['qty' => 0, 'duty' => 0];
            $done = (int) $sofar['qty'];
            $left = (int) $o['qty'] - $done;
            if ($qty > $left) {
                throw new CwException('over_correction', "line {$lineId} has {$left} units left to correct", 409, ['left' => $left]);
            }
            $bondPlaces = array_values(array_filter([$from, $to], static fn (?int $p): bool => $p !== null));
            $places = $this->lockPlaces($db, $bond['id'], $bondPlaces);
            // R3-2: a count of the place, or (a move between the buildings) of the item here, made after the original holds what it found. Read
            // under the place's lock (a count posts under it too).
            $in = implode(',', array_fill(0, count($bondPlaces), '?'));
            if ($db->value("SELECT 1 FROM bond_doc WHERE kind = 'count' AND status = 'posted' AND place_id IN ({$in}) AND posted_at > ? LIMIT 1",
                [...$bondPlaces, $postedAt]) !== null) {
                throw new CwException('counted_since', "the place was counted after {$o['number']}: put it right with a move or a count", 409);
            }
            $this->stock->lock(self::pairs($here, $bond['id'], [$sku]));
            if ($o['kind'] === 'take_out' && $this->admitted($db, [$sku]) === []) {
                throw new CwException('not_admitted', "item {$sku} is not admitted to the bond: admit it again first, then put {$o['number']} right", 409, ['sku_id' => $sku]);
            }
            if ($o['kind'] !== 'move') {
                $counted = $this->stock->row($here, $sku)['counted_at'];
                if ($counted !== null && $counted >= $postedAt) {
                    throw new CwException('counted_since', "item {$sku} was counted here after {$o['number']}: put it right with a count", 409);
                }
            }
            // The inverse: units leave where the original put them and go back where they came from.
            $back = ['from' => $to, 'to' => $from];
            if ($back['from'] !== null) {
                $this->checkFrom($places[$back['from']], 1);
            }
            if ($back['to'] !== null) {
                $this->checkInto($db, $places[$back['to']], 1);
            }
            $rows = $this->lockStock($db, array_map(static fn (int $p): array => [$p, $sku], $bondPlaces));
            if ($back['from'] !== null && $rows[$back['from'] . ':' . $sku]['qty'] < $qty) {
                throw new CwException('short_place', "{$places[$back['from']]['code']} holds {$rows[$back['from'] . ':' . $sku]['qty']} of item {$sku}", 409);
            }
            if ($back['from'] === null && $this->stock->row($here, $sku)['on_hand'] < $qty) {
                throw new CwException('short_here', "item {$sku}: {$qty} to correct, {$this->stock->row($here, $sku)['on_hand']} here", 409);
            }
            if ($back['to'] !== null) {
                $this->checkPlaceItems($db, [[(int) $back['to'], $sku]], $places);
            }
            $this->instant($db, $doc);
            if ($o['kind'] === 'take_out') {
                // L1 (BW37): units of a take-out's correction go back INTO the bond: only as a put-in could take them there (the item admitted, read
                // above under its balance lock, and up to bond.put_in_from_main_until, judged on the posting's instant: #10, BW44).
                $until = (string) (new Settings($db))->get('bond.put_in_from_main_until');
                if ($this->ukDay() > $until) {
                    throw new CwException('put_in_closed', "stock goes into the bond from here only until {$until} (bond.put_in_from_main_until): "
                        . "{$o['number']} is not put back into it", 409, ['until' => $until]);
                }
            }
            $newLine = $this->writeLine($db, $doc, 1, ['sku_id' => $sku, 'from_place_id' => $back['from'], 'to_place_id' => $back['to'], 'qty' => $qty],
                ['rate' => (int) $o['pence_per_ml'], 'trial' => (int) $o['trial'] === 1], null, self::correctionSnapshot($o, $done, $qty, (int) $sofar['duty']));
            $touched = [];
            if ($o['kind'] === 'move') {
                $this->placeChange($db, $caller, $rows, $doc['id'], $newLine, (int) $back['from'], $sku, -$qty, null, null);
                $this->placeChange($db, $caller, $rows, $doc['id'], $newLine, (int) $back['to'], $sku, $qty, null, null);
                $touched = [[(int) $back['from'], $sku], [(int) $back['to'], $sku]];
            } elseif ($o['kind'] === 'put_in') {
                $bondLeg = $this->leg($caller, $bond['id'], $sku, -$qty, 'transfer_out', $doc, 1);
                $main = $this->leg($caller, $here, $sku, $qty, 'transfer_in', $doc, 1);
                $this->placeChange($db, $caller, $rows, $doc['id'], $newLine, (int) $back['from'], $sku, -$qty, $bondLeg, $main);
                $touched = [[(int) $back['from'], $sku]];
            } else {
                $main = $this->leg($caller, $here, $sku, -$qty, 'transfer_out', $doc, 1);
                $bondLeg = $this->leg($caller, $bond['id'], $sku, $qty, 'transfer_in', $doc, 1);
                $this->placeChange($db, $caller, $rows, $doc['id'], $newLine, (int) $back['to'], $sku, $qty, $bondLeg, $main);
                $touched = [[(int) $back['to'], $sku]];
            }
            $this->checkTouched($db, $bond['id'], $touched);
            $this->stock->flush('bond');
            Audit::write($db, $caller, 'bond.correct', 'bond_doc', $doc['number'], null, ['id' => $doc['id'], 'corrects' => $o['number'], 'line_id' => $lineId,
                'qty' => $qty, 'reason' => $reason]);
            return ['doc_id' => $doc['id'], 'number' => $doc['number'], 'corrected' => $done + $qty, 'left' => $left - $qty];
        });
    }

    /**
     * M1 (BW34): a correction line's snapshot is its ORIGINAL line's (the card's ml and duty status, the rate and the trial flag as that line was
     * posted), never today's. Its duty (a take-out's, given back) is the original's duty of the units corrected so far, less what the earlier
     * corrections of the line gave back already: floor((done + qty) x ml x rate) - given back (the line's own floor when it is all put right), so
     * the corrections of a line give back exactly its duty, to the penny, however it is split (10 x 1.2 ml x 22p = 264p: 1, 2, 7 -> 26, 53, 185).
     * NULL when the original's duty is not known (or it is a put-in or a move: no unit left duty suspension).
     *
     * @param array<string, mixed> $o the original line (liquid_ml, duty_liable, pence_per_ml, duty_pence, trial, qty, kind)
     * @param int $givenBack the SUM of the earlier corrections' duty_pence (0 or below)
     * @return array{liquid_ml: ?string, duty_liable: ?int, pence_per_ml: int, trial: int, duty_pence: ?int}
     */
    private static function correctionSnapshot(array $o, int $done, int $qty, int $givenBack): array
    {
        $duty = null;
        if ($o['kind'] === 'take_out' && $o['duty_pence'] !== null && $o['liquid_ml'] !== null) {
            $whole = (int) $o['qty'];
            $through = $done + $qty === $whole ? (int) $o['duty_pence']
                : intdiv(($done + $qty) * ReceiptMath::mlTenths((string) $o['liquid_ml']) * (int) $o['pence_per_ml'], 10);
            $duty = -($through + $givenBack);
            if ($duty > 0 || $through > (int) $o['duty_pence']) {
                throw new \LogicException("line {$o['id']}: a correction would give back {$duty}p of {$o['duty_pence']}p ({$givenBack}p given back already)");
            }
        }
        return ['liquid_ml' => $o['liquid_ml'] === null ? null : (string) $o['liquid_ml'], 'duty_liable' => $o['duty_liable'] === null ? null : (int) $o['duty_liable'],
            'pence_per_ml' => (int) $o['pence_per_ml'], 'trial' => (int) $o['trial'], 'duty_pence' => $duty];
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // The posting's parts
    // ------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Who may: a staff caller holding $perm now (re-read inside the transaction, I12), or a system job; never a site.
     *
     * @return list<string> the staff caller's jobs ([] for a system job)
     */
    private function authorise(Db $db, Caller $caller, string $perm): array
    {
        if ($caller->isChannel()) {
            throw new CwException('staff_required', 'the bond is worked by staff', 403);
        }
        if ($caller->staffUserId === null) {
            if (!str_starts_with($caller->actor, 'system:')) {
                throw new CwException('staff_required', 'the bond is worked by staff', 403);
            }
            return [];
        }
        $roles = StaffRoles::active($db, $caller->staffUserId);
        if (!Permissions::can($roles, $perm)) {
            throw new CwException('role_not_allowed', "this needs the permission {$perm}", 403, ['permission' => $perm]);
        }
        return $roles;
    }

    /** @return array{id: int, code: string} the bond warehouse, switched on (409 no_bond / bond_off) */
    private function bond(Db $db): array
    {
        $w = self::bondWarehouse($db) ?? throw new CwException('no_bond', 'there is no bonded warehouse yet', 409);
        if (!$w['is_active']) {
            throw new CwException('bond_off', "the bonded warehouse {$w['code']} is switched off", 409);
        }
        return ['id' => $w['id'], 'code' => $w['code']];
    }

    /**
     * The bond warehouse row FOR SHARE (L7, BW40): taken by every record (newDoc) and a count's posting before their places and balances, so
     * switching the bond off the shops, which takes it FOR UPDATE before its balance locks, waits for them (and they for it). Fix round 2 (#11,
     * BW45): it is switched on, read under this lock (Warehouses::setActive switches it off under its FOR UPDATE, after notEmpty()): a record
     * that read it on before the switch-off committed is refused here (409 bond_off), never booked into a switched-off warehouse.
     */
    private static function shareBond(Db $db, int $bondId): void
    {
        $w = $db->one('SELECT code, is_active FROM warehouse WHERE id = ? FOR SHARE', [$bondId]);
        if ($w === null || (int) $w['is_active'] !== 1) {
            throw new CwException('bond_off', 'the bonded warehouse ' . ($w['code'] ?? $bondId) . ' is switched off', 409);
        }
    }

    /** The bond warehouse row FOR UPDATE, switched on (#11): the place set-up actions run one after the other. @return array{id: int, code: string} */
    private function lockBond(Db $db): array
    {
        $b = $this->bond($db);
        if ((int) $db->value('SELECT is_active FROM warehouse WHERE id = ? FOR UPDATE', [$b['id']]) !== 1) {
            throw new CwException('bond_off', "the bonded warehouse {$b['code']} is switched off", 409);
        }
        return $b;
    }

    /**
     * Every transaction of the service: the posting's instant is cleared at its start (a deadlock's retry takes a new one) and at its end.
     *
     * @template T
     * @param \Closure(Db): T $fn
     * @return T
     */
    private function tx(\Closure $fn): mixed
    {
        return $this->db->transaction(function (Db $db) use ($fn): mixed {
            $this->instant = null;
            try {
                return $fn($db);
            } finally {
                $this->instant = null;
            }
        });
    }

    /**
     * The posting's ONE instant (fix round 2, #10; BW44), taken after the record's locks (its places, the balances, its bond_stock rows): from
     * here every time of the posting is this one (now(), nowDb(), ukDay()): the put-in deadline and the trial flag are judged on its UK day, and
     * the record's posted_at, its lines, journal rows and ledger rows carry it. A record made posted in this transaction ($doc) gets it as its
     * posted_at (its created_at stays when its row and number were taken, before the locks).
     *
     * @param array{id: int, number: string, at: string}|null $doc
     */
    private function instant(Db $db, ?array &$doc = null): void
    {
        $this->instant = ($this->clock)()->setTimezone(Clock::utc());
        if ($doc !== null) {
            $doc['at'] = Clock::db($this->instant);
            $db->exec("UPDATE bond_doc SET posted_at = ? WHERE id = ? AND status = 'posted'", [$doc['at'], $doc['id']]);
        }
    }

    private function hereId(): int
    {
        return $this->stock->warehouseId(BondGuard::HERE);
    }

    /** @return list<array{0: int, 1: int}> (here, item) and (bond, item) of every item */
    private static function pairs(int $here, int $bond, array $skus): array
    {
        $out = [];
        foreach ($skus as $s) {
            $out[] = [$here, (int) $s];
            $out[] = [$bond, (int) $s];
        }
        return $out;
    }

    /**
     * A new record row (its number from its kind's series, the series row X-locked to commit: numbers in commit order, no gap). A posted one
     * carries its posting now. 409 form_used when the form's key made a record already.
     *
     * @return array{id: int, number: string, at: string}
     */
    private function newDoc(Db $db, Caller $caller, int $bondId, string $kind, string $status, ?string $formKey, ?int $placeId, ?int $correctsLine, ?string $reason,
        ?string $note, bool $releaseList = false): array
    {
        $prefix = self::PREFIX[$kind];
        $db->exec('INSERT INTO bond_series (prefix, last_no) VALUES (?, 1) ON DUPLICATE KEY UPDATE last_no = last_no + 1', [$prefix]);
        $no = (int) $db->value('SELECT last_no FROM bond_series WHERE prefix = ?', [$prefix]);
        // The record row's key takes the bond's row FOR SHARE anyway (fk_bond_doc_warehouse); said here so it stays before every place and balance
        // lock whatever the schema (L7, BW40: the switch-off's lock).
        self::shareBond($db, $bondId);
        $number = sprintf('%s-%06d', $prefix, $no);
        $at = $this->nowDb();
        $posted = $status === 'posted';
        try {
            $id = $db->insert('INSERT INTO bond_doc (warehouse_id, number, kind, status, form_key, place_id, corrects_line_id, release_list, reason, note, created_by, '
                . 'created_actor, created_at, posted_by, posted_actor, posted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$bondId, $number, $kind, $status, $formKey, $placeId, $correctsLine, $releaseList ? 1 : 0, $reason, $note, $caller->staffUserId, $caller->actor, $at,
                    $posted ? $caller->staffUserId : null, $posted ? $caller->actor : null, $posted ? $at : null]);
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1062 && $formKey !== null) {
                throw new CwException('form_used', 'this form made a record already: open the record, or reload the page for a new one', 409);
            }
            throw $e;
        }
        return ['id' => $id, 'number' => $number, 'at' => $at];
    }

    /** @return array{id: int, number: string, place_id: int} an open count sheet FOR UPDATE at its version (409 otherwise) */
    private function lockOpenCount(Db $db, int $docId, int $expectedVersion): array
    {
        $d = $db->one('SELECT id, number, kind, status, version, place_id FROM bond_doc WHERE id = ? FOR UPDATE', [$docId])
            ?? throw new CwException('unknown_record', 'there is no such record', 404);
        if ($d['kind'] !== 'count' || $d['status'] !== 'open') {
            throw new CwException('not_open', "{$d['number']} is not an open count sheet", 409);
        }
        if ((int) $d['version'] !== $expectedVersion) {
            throw new CwException('version_conflict', "{$d['number']} changed since you opened it: reload it", 409);
        }
        return ['id' => (int) $d['id'], 'number' => (string) $d['number'], 'place_id' => (int) $d['place_id']];
    }

    /**
     * The places FOR UPDATE, with their levels, in ascending id (the lock order); each in the bond warehouse.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, code: string, name: string, parent_id: ?int, is_active: bool, open_count_doc_id: ?int}>
     */
    private function lockPlaces(Db $db, int $bondId, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $parents = array_map('intval', $db->column("SELECT parent_id FROM bond_place WHERE id IN ({$in}) AND parent_id IS NOT NULL", $ids));
        $all = array_values(array_unique([...$ids, ...$parents]));
        sort($all);
        $out = [];
        foreach ($db->all('SELECT id, warehouse_id, code, name, parent_id, is_active, open_count_doc_id FROM bond_place WHERE id IN ('
            . implode(',', array_fill(0, count($all), '?')) . ') ORDER BY id FOR UPDATE', $all) as $r) {
            if ((int) $r['warehouse_id'] !== $bondId) {
                throw new CwException('unknown_place', "place {$r['id']} is not one of the bond's", 422);
            }
            $out[(int) $r['id']] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
                'parent_id' => $r['parent_id'] === null ? null : (int) $r['parent_id'], 'is_active' => (int) $r['is_active'] === 1,
                'open_count_doc_id' => $r['open_count_doc_id'] === null ? null : (int) $r['open_count_doc_id']];
        }
        foreach ($ids as $id) {
            if (!isset($out[$id])) {
                throw new CwException('unknown_place', "there is no bond place {$id}", 422);
            }
        }
        return $out;
    }

    /** A place stock may go INTO: switched on, not being counted, not a level with lines (its stock is on its lines, R3-7). @param array<string, mixed> $p */
    private function checkInto(Db $db, array $p, int $line): void
    {
        if (!$p['is_active']) {
            throw new CwException('place_off', "line {$line}: {$p['code']} is switched off", 409, ['line' => $line, 'place_id' => (int) $p['id'], 'place' => (string) $p['code']]);
        }
        if ($p['open_count_doc_id'] !== null) {
            throw new CwException('place_counting', "line {$line}: {$p['code']} is being counted: wait until its count is posted or abandoned", 409,
                ['line' => $line, 'place_id' => (int) $p['id'], 'place' => (string) $p['code']]);
        }
        if ($p['parent_id'] === null && $db->value('SELECT 1 FROM bond_place WHERE parent_id = ? AND is_active = 1 LIMIT 1', [$p['id']]) !== null) {
            throw new CwException('level_has_spots', "line {$line}: {$p['code']} is split into lines: put the stock on a line", 409,
                ['line' => $line, 'place_id' => (int) $p['id'], 'place' => (string) $p['code']]);
        }
    }

    /** A place stock may come OUT of: not being counted. @param array<string, mixed> $p */
    private function checkFrom(array $p, int $line): void
    {
        if ($p['open_count_doc_id'] !== null) {
            throw new CwException('place_counting', "line {$line}: {$p['code']} is being counted: wait until its count is posted or abandoned", 409,
                ['line' => $line, 'place_id' => (int) $p['id'], 'place' => (string) $p['code']]);
        }
    }

    /**
     * The bond_stock rows FOR UPDATE in ascending (place, item), made when missing.
     *
     * @param list<array{0: int, 1: int}> $pairs
     * @return array<string, array{place_id: int, sku_id: int, qty: int}> "place:sku" => row
     */
    private function lockStock(Db $db, array $pairs): array
    {
        $uniq = [];
        foreach ($pairs as [$p, $s]) {
            $uniq[$p . ':' . $s] = [(int) $p, (int) $s];
        }
        uasort($uniq, static fn (array $a, array $b): int => $a <=> $b);
        $out = [];
        foreach ($uniq as $k => [$p, $s]) {
            $r = $db->one('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ? FOR UPDATE', [$p, $s]);
            if ($r === null) {
                $db->exec('INSERT INTO bond_stock (place_id, sku_id, qty) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE qty = qty', [$p, $s]);
                $r = $db->one('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ? FOR UPDATE', [$p, $s])
                    ?? throw new \RuntimeException("bond_stock {$k} could not be made");
            }
            $out[$k] = ['place_id' => $p, 'sku_id' => $s, 'qty' => (int) $r['qty']];
        }
        return $out;
    }

    /**
     * Each (place, item) gives no more than it holds, all its lines together.
     *
     * @param array<string, array{qty: int}> $rows
     * @param list<array<string, int>> $lines
     * @param array<int, array<string, mixed>> $places
     */
    private function checkEnough(array $rows, array $lines, string $placeKey, array $places): void
    {
        $want = [];
        foreach ($lines as $l) {
            $k = $l[$placeKey] . ':' . $l['sku_id'];
            $want[$k] = ($want[$k] ?? 0) + $l['qty'];
        }
        foreach ($want as $k => $q) {
            if ($q > $rows[$k]['qty']) {
                [$p, $s] = array_map('intval', explode(':', $k));
                throw new CwException('short_place', "{$places[$p]['code']} holds {$rows[$k]['qty']} of item {$s}, not {$q}", 409,
                    ['place_id' => $p, 'sku_id' => $s, 'holds' => $rows[$k]['qty'], 'qty' => $q]);
            }
        }
    }

    /**
     * Fix round 2 (#3, BW46): a place never holds more than PLACE_ITEMS_MAX different items, so it is always counted whole on one sheet. $pairs:
     * (place, item) the record puts units on; read under the places' locks (every record that changes a place locks its row).
     *
     * @param list<array{0: int, 1: int}> $pairs
     * @param array<int, array<string, mixed>> $places the locked places
     */
    private function checkPlaceItems(Db $db, array $pairs, array $places): void
    {
        $into = [];
        foreach ($pairs as [$p, $s]) {
            $into[(int) $p][(int) $s] = true;
        }
        foreach ($into as $placeId => $skus) {
            $held = array_map('intval', $db->column('SELECT sku_id FROM bond_stock WHERE place_id = ? AND qty > 0', [$placeId]));
            $new = array_values(array_diff(array_keys($skus), $held));
            $after = count($held) + count($new);
            if ($after > self::PLACE_ITEMS_MAX && $after > count($held)) {
                throw new CwException('place_full', ($places[$placeId]['code'] ?? "place {$placeId}") . " would hold {$after} different items: a place holds at most "
                    . self::PLACE_ITEMS_MAX . ' (use another place)', 409, ['place_id' => $placeId, 'place' => $places[$placeId]['code'] ?? null,
                    'sku_id' => $new[max(0, self::PLACE_ITEMS_MAX - count($held))], 'max' => self::PLACE_ITEMS_MAX]); // (the item it goes over at)
            }
        }
    }

    /**
     * @param list<int> $skus
     * @return array<int, array{opening_closed: bool}> the admitted ones (an open admission)
     */
    private function admitted(Db $db, array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $out = [];
        // Fix round 2 (#6, BW49): an item's opening, once closed, stays closed for good, whatever admission period closed it (a withdrawal and a
        // new admission never open it again).
        foreach ($db->all('SELECT i.sku_id, EXISTS (SELECT 1 FROM bond_item o WHERE o.sku_id = i.sku_id AND o.opening_closed_at IS NOT NULL) AS closed '
            . 'FROM bond_item i WHERE i.active_sku_id IN (' . implode(',', array_fill(0, count($skus), '?')) . ')', array_values($skus)) as $r) {
            $out[(int) $r['sku_id']] = ['opening_closed' => (int) $r['closed'] === 1];
        }
        return $out;
    }

    /** @return array{rate: int, trial: bool} what every line of the posting snapshots besides its item card */
    private function snapshotContext(Db $db): array
    {
        $rate = Settings::number($db, 'receiving.duty_pence_per_ml', self::DEFAULT_PENCE_PER_ML);
        return ['rate' => $rate, 'trial' => $this->ukDay() < (string) (new Settings($db))->get('bond.duty_from')];
    }

    /**
     * Writes one line, once, with its snapshot (PLAN s2; #24, BW13): the card's ml and the bond's duty status (BW64: liable when the card has ml,
     * whatever its duty answer; not known without ml), the rate, the duty of $dutyUnits units
     * (signed: a correction of a take-out gives it back) rounded ONCE on the line (floor, as ReceiptMath rounds a unit), null when the card
     * does not make it knowable or no unit leaves duty suspension; the trial flag; the hash.
     *
     * $copy (a correction, M1 / BW34): the snapshot is not read from today's card and settings but copied, duty included
     * (correctionSnapshot()).
     *
     * @param array{id: int, number: string} $doc
     * @param array<string, mixed> $l sku_id, from_place_id, to_place_id, qty (+ expected, counted, reason of a count line)
     * @param array{rate: int, trial: bool} $snap
     * @param array{liquid_ml: ?string, duty_liable: ?int, pence_per_ml: int, trial: int, duty_pence: ?int}|null $copy
     */
    private function writeLine(Db $db, array $doc, int $no, array $l, array $snap, ?int $dutyUnits, ?array $copy = null): int
    {
        if ($copy !== null) {
            return $this->insertLine($db, $doc, $no, $l, $copy['liquid_ml'], $copy['duty_liable'], $copy['pence_per_ml'], $copy['duty_pence'], $copy['trial']);
        }
        $card = $db->one('SELECT liquid_ml, duty_liable, CAST(product_type AS CHAR) AS product_type FROM item_card WHERE sku_id = ?', [$l['sku_id']]);
        $ml = $card === null || $card['liquid_ml'] === null ? null : (string) $card['liquid_ml'];
        // DUTY-1 (BW64, the lead's decision 18 Dec 2026): every item the bond admits is a vaping liquid that owes duty when it leaves the bond, so a
        // card with ml is duty-liable here WHATEVER its duty answer (every nic salt card on live says "No": the owner's 16 Dec default for Goods In,
        // which this never changes). No ml: not known (liable only if the card says so; never "no duty"). A correction copies its line (BW34).
        $liable = $ml !== null || ($card !== null && (int) ($card['duty_liable'] ?? 0) === 1) ? 1 : null;
        $duty = null;
        if ($dutyUnits !== null && $dutyUnits !== 0 && $ml !== null) {
            $perUnit = ReceiptMath::dutyPencePerUnit(['product_type' => $card['product_type'], 'liquid_ml' => $ml, 'duty_liable' => true], $snap['rate']);
            if ($perUnit !== null) {
                $sign = $dutyUnits < 0 ? -1 : 1;
                $duty = $sign * intdiv(abs($dutyUnits) * ReceiptMath::mlTenths($ml) * $snap['rate'], 10);
            }
        }
        return $this->insertLine($db, $doc, $no, $l, $ml, $liable, $snap['rate'], $duty, $snap['trial'] ? 1 : 0);
    }

    /**
     * @param array{id: int, number: string} $doc
     * @param array<string, mixed> $l
     */
    private function insertLine(Db $db, array $doc, int $no, array $l, ?string $ml, ?int $liable, int $rate, ?int $duty, int $trial): int
    {
        $row = ['line_no' => $no, 'sku_id' => (int) $l['sku_id'], 'from_place_id' => $l['from_place_id'], 'to_place_id' => $l['to_place_id'], 'qty' => (int) $l['qty'],
            'expected' => $l['expected'] ?? null, 'counted' => $l['counted'] ?? null, 'reason' => $l['reason'] ?? null, 'liquid_ml' => $ml, 'duty_liable' => $liable,
            'pence_per_ml' => $rate, 'duty_pence' => $duty, 'trial' => $trial];
        return $db->insert('INSERT INTO bond_line (doc_id, line_no, sku_id, from_place_id, to_place_id, qty, expected, counted, reason, liquid_ml, duty_liable, '
            . 'pence_per_ml, duty_pence, trial, line_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$doc['id'], $no, $row['sku_id'], $row['from_place_id'], $row['to_place_id'], $row['qty'], $row['expected'], $row['counted'], $row['reason'], $ml, $liable,
                $rate, $duty, $trial, self::lineHash($doc['number'], $row), $this->nowDb()]);
    }

    /** One stock_ledger row of a record (no document id, doc_ref = the bond number, R2 #8), through the guarded method. @param array{number: string} $doc */
    private function leg(Caller $caller, int $warehouseId, int $skuId, int $delta, string $type, array $doc, int $line): int
    {
        return $this->stock->applyBond($this->pass, $warehouseId, $skuId, $delta, ['type' => $type, 'actor' => $caller->actor, 'doc_ref' => $doc['number'],
            'idem_key' => 'bond:' . $doc['number'], 'effective_at' => $this->nowDb(), 'note' => "bond {$doc['number']} #{$line}"]);
    }

    /**
     * A place's figure moves by $delta (bond_stock) and the journal gets its row, with the ledger rows of the bond's leg and of the leg here.
     *
     * @param array<string, array{place_id: int, sku_id: int, qty: int}> $rows the locked rows (kept current)
     */
    private function placeChange(Db $db, Caller $caller, array &$rows, int $docId, int $lineId, int $placeId, int $skuId, int $delta, ?int $ledgerId, ?int $mainLedgerId): void
    {
        $k = $placeId . ':' . $skuId;
        $after = $rows[$k]['qty'] + $delta;
        if ($after < 0) {
            throw new \LogicException("bond place {$placeId} would hold {$after} of item {$skuId}");
        }
        $db->exec('UPDATE bond_stock SET qty = ? WHERE place_id = ? AND sku_id = ?', [$after, $placeId, $skuId]);
        $rows[$k]['qty'] = $after;
        $db->exec('INSERT INTO bond_journal (doc_id, line_id, place_id, sku_id, delta, qty_after, ledger_id, main_ledger_id, staff_user_id, actor, at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$docId, $lineId, $placeId, $skuId, $delta, $after, $ledgerId, $mainLedgerId, $caller->staffUserId,
                $caller->actor, $this->nowDb()]);
    }

    /**
     * The touched pairs after a posting (PLAN s12, "touched pairs at posting"): each place figure = the sum of its journal = its last qty_after;
     * each item's places = the bond's on hand. A mismatch is a bug: \LogicException, nothing is kept.
     *
     * @param list<array{0: int, 1: int}> $pairs
     */
    private function checkTouched(Db $db, int $bondId, array $pairs): void
    {
        $skus = [];
        foreach ($pairs as [$p, $s]) {
            $r = $db->one('SELECT s.qty, (SELECT COALESCE(SUM(delta), 0) FROM bond_journal WHERE place_id = s.place_id AND sku_id = s.sku_id) AS j, '
                . '(SELECT qty_after FROM bond_journal WHERE place_id = s.place_id AND sku_id = s.sku_id ORDER BY id DESC LIMIT 1) AS last '
                . 'FROM bond_stock s WHERE s.place_id = ? AND s.sku_id = ?', [$p, $s]);
            if ($r === null || (int) $r['qty'] !== (int) $r['j'] || (int) $r['qty'] !== (int) ($r['last'] ?? 0)) {
                throw new \LogicException("bond place {$p} item {$s}: figure " . ($r['qty'] ?? 'none') . ', journal ' . ($r['j'] ?? '?') . ', last ' . ($r['last'] ?? 'none'));
            }
            $skus[$s] = true;
        }
        foreach (array_keys($skus) as $s) {
            $places = (int) $db->value('SELECT COALESCE(SUM(s.qty), 0) FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.sku_id = ?',
                [$bondId, $s]);
            $onHand = $this->stock->row($bondId, $s)['on_hand'];
            if ($places !== $onHand) {
                throw new \LogicException("item {$s}: the bond's places hold {$places}, its on hand is {$onHand}");
            }
        }
    }

    private function insertPlace(Db $db, Caller $caller, int $bondId, string $code, ?int $parentId): int
    {
        try {
            return $db->insert('INSERT INTO bond_place (warehouse_id, code, parent_id, name, is_active, created_by, created_actor, created_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?)',
                [$bondId, $code, $parentId, $code, $caller->staffUserId, $caller->actor, $this->nowDb()]);
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1062) {
                throw new CwException('place_exists', "the bond has a place {$code} already", 409, ['code' => $code]);
            }
            throw $e;
        }
    }

    /**
     * Room for $adding more places (round 2, Codex M5): the bond holds PLACES_MAX at most, counted under the bond's row lock the caller holds
     * (FOR UPDATE for set-up, FOR SHARE after the series row for a split with stock); 409 places_full, nothing added.
     */
    private function checkRoom(Db $db, int $bondId, int $adding): void
    {
        $now = (int) $db->value('SELECT COUNT(*) FROM bond_place WHERE warehouse_id = ?', [$bondId]);
        if ($now + $adding > self::PLACES_MAX) {
            throw new CwException('places_full', "the bond has {$now} places: {$adding} more would pass the most it may have (" . self::PLACES_MAX . ')', 409);
        }
    }

    /** The bays allowed now: bond.bays_max, read within 1 .. BAYS_ALLOWED (its baseline BAYS_DEFAULT when it is not there). */
    public static function baysMax(Db $db): int
    {
        return max(1, min(self::BAYS_ALLOWED, Settings::number($db, 'bond.bays_max', self::BAYS_DEFAULT)));
    }

    /** A bay's letters (1-2, any case: stored in capitals) within bond.bays_max (400 bad_bay). */
    private function bay(Db $db, string $bay): string
    {
        $bay = strtoupper(trim($bay));
        $n = PlaceCode::bayNumber($bay);
        $max = self::baysMax($db);
        if ($n === null || $n > $max) {
            throw new CwException('bad_bay', 'a bay is one or two letters from A to ' . PlaceCode::bayLetters($max) . ' (bond.bays_max)', 400, ['field' => 'bay']);
        }
        return $bay;
    }

    /** @return list<int> the levels a bay has (its level places' numbers), read under the bond's lock by the walking order's index */
    private function bayLevels(Db $db, int $bondId, string $bay): array
    {
        $from = (int) PlaceCode::bayNumber($bay) * 1000;
        $out = [];
        foreach ($db->column('SELECT code FROM bond_place WHERE warehouse_id = ? AND parent_id IS NULL AND sort_key BETWEEN ? AND ? ORDER BY sort_key',
            [$bondId, $from, $from + 999]) as $c) {
            $p = PlaceCode::parse((string) $c);
            if ($p !== null && $p['bay'] === $bay) {
                $out[] = $p['level'];
            }
        }
        return $out;
    }

    /**
     * @param list<mixed> $lines
     * @param list<string> $keys the int fields of a line
     * @return list<array<string, int>>
     */
    private static function lines(mixed $lines, array $keys): array
    {
        if (!is_array($lines) || $lines === [] || !array_is_list($lines) || count($lines) > self::MAX_LINES) {
            throw new CwException('bad_lines', 'a record has 1 to ' . self::MAX_LINES . ' lines', 400);
        }
        $out = [];
        foreach ($lines as $i => $l) {
            $n = [];
            foreach ($keys as $k) {
                $v = is_array($l) ? ($l[$k] ?? null) : null;
                if (!is_int($v) || $v <= 0 || ($k === 'qty' && $v > self::MAX_QTY)) {
                    throw new CwException('bad_lines', 'line ' . ($i + 1) . ": {$k} must be a whole number above 0" . ($k === 'qty' ? ' (at most ' . self::MAX_QTY . ')' : ''),
                        400, ['line' => $i + 1, 'field' => $k]);
                }
                $n[$k] = $v;
            }
            $out[] = $n;
        }
        return $out;
    }

    private static function formKey(string $key): string
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $key) !== 1) {
            throw new CwException('bad_form_key', 'the form has no valid key: reload the page', 400);
        }
        return $key;
    }

    private static function reason(string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX || !mb_check_encoding($reason, 'UTF-8')) {
            throw new CwException('bad_reason', 'say why in ' . self::REASON_MIN . ' to ' . self::REASON_MAX . ' characters (it is kept with the record)', 400,
                ['field' => 'reason']);
        }
        return $reason;
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));
        if ($note === '') {
            return null;
        }
        if (mb_strlen($note) > self::NOTE_MAX || !mb_check_encoding($note, 'UTF-8')) {
            throw new CwException('bad_note', 'a note is at most ' . self::NOTE_MAX . ' characters', 400, ['field' => 'note']);
        }
        return $note;
    }

    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || !mb_check_encoding($name, 'UTF-8')) {
            throw new CwException('bad_name', 'a name is 2 to 100 characters', 400, ['field' => 'name']);
        }
        return $name;
    }

    /** The posting's instant once it is taken (instant()), else CW's clock now. */
    private function now(): DateTimeImmutable
    {
        return $this->instant ?? ($this->clock)()->setTimezone(Clock::utc());
    }

    private function nowDb(): string
    {
        return Clock::db($this->now());
    }

    /** Today's UK day (Y-m-d): the dates of the bond's settings are UK days. */
    private function ukDay(): string
    {
        return $this->now()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
    }
}
