<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Admin\ConfigHistory;
use CW\Audit;
use CW\Auth\Permissions;
use CW\Caller;
use CW\CwException;
use CW\Db;
use CW\Idempotency;
use CW\Staff\StaffRoles;
use CW\Stock;

/**
 * The switch "Show bond stock on the shops" (CW-1279 B2; PLAN s6, R3-3, R3-4; docs/decisions.md BWS1-BWS4). The owner, 18 Dec 2026: the websites
 * show BOTH buildings ("this one. i am ok with the risk"): the figure of every channel selling from the warehouse here (MAIN) is MAIN free + the
 * bond's on hand while the switch is on (Availability::FIGURE_ROWS); orders still reserve, ship, cancel and return only here.
 *
 * ONE persisted global setting, bond.shown_on_shops (off | on, with its history); the channels' shows_stock rows are DERIVED from it: on = one row
 * (channel, the bond, not sellable, shows) for every channel selling from MAIN, off = none (Bond\BondInvariants BI9 checks both every night). Only
 * set() changes it (the Settings page and bin/settings.php refuse the key: 400 reserved_setting).
 *
 * Lock order (R3-3): the setting row (FOR UPDATE here; FOR SHARE by every channel's move and a new channel: Stock::assignSellableWarehouse,
 * ChannelAdmin::create through shareLock()) -> the channel rows (shared, by the foreign key of the rows written) -> the setting's history
 * (config_change has a key: written before any balance lock, I21) -> switching off only: the bond's warehouse row FOR UPDATE (every bond record
 * and a count's posting hold it FOR SHARE from before their places and balances: BondService::shareBond; L7, docs/decisions.md BW40) -> the
 * balances (MAIN and the bond) of every item the bond holds, read after that lock, Stock::lock -> the oversell rows -> the feed clock
 * (channelChanged per channel, a full re-snapshot of each, in the same transaction: Codex #5). So a channel never moves while the switch decides
 * which channels show the bond, and the switch never sees half a move (two warehouses can never promise the same bond units: Codex #2).
 *
 * Switching OFF (R3-4): every item the bond holds is read again under its balance locks (a reservation or a commit of the item either committed
 * before, and is seen, or waits and then reads the switch off): a strict or stopped item whose figure here is now below 0 while the bond covered it
 * gets one oversell_event of kind OVERSELL_KIND on its balance here (shortfall = what the bond covered of it: min(the bond's on hand, -figure here)),
 * so the orders the shops took on the bond's stock are seen at once (a later commit of a hold converts it and raises nothing). Switching ON
 * needs the bond warehouse (409 no_bond), switched on (409 bond_off).
 */
final class BondSwitch
{
    public const SETTING = 'bond.shown_on_shops';
    /** The oversell kind of an item the switch-off left short (oversell_event.kind is a VARCHAR: no schema change). */
    public const OVERSELL_KIND = 'bond_hidden';

    private readonly Stock $stock;

    public function __construct(private readonly Db $db, ?Stock $stock = null)
    {
        $this->stock = $stock ?? new Stock($db);
    }

    /** Whether the websites show the bond now (the setting, read without a lock; false on a schema without it). */
    public static function isOn(Db $db): bool
    {
        return self::parse($db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [self::SETTING]));
    }

    /**
     * The switch for its page: on, the setting's history version (the page's $seen), the bond (null: none yet), every channel selling from MAIN
     * (by code) with whether it shows the bond now.
     *
     * @return array{on: bool, version: int, bond: ?array{id: int, code: string}, channels: list<array{id: int, code: string, name: string, mode: string, shows: bool}>}
     */
    public static function state(Db $db): array
    {
        $bond = BondService::bondWarehouse($db);
        $channels = [];
        foreach ($db->all('SELECT c.id, c.code, c.name, CAST(c.mode AS CHAR) AS mode, EXISTS (SELECT 1 FROM channel_warehouse s WHERE s.channel_id = c.id AND s.shows_stock = 1) AS shows '
            . 'FROM channel c JOIN channel_warehouse cw ON cw.channel_id = c.id AND cw.is_sellable = 1 JOIN warehouse w ON w.id = cw.warehouse_id AND w.code = ? ORDER BY c.code',
            [BondGuard::HERE]) as $r) {
            $channels[] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'mode' => (string) $r['mode'], 'shows' => (int) $r['shows'] === 1];
        }
        return ['on' => self::isOn($db), 'version' => ConfigHistory::version($db, 'setting', self::SETTING),
            'bond' => $bond === null ? null : ['id' => $bond['id'], 'code' => $bond['code']], 'channels' => $channels];
    }

    /**
     * Switches the bond on or off the shops (bond.setup, re-read in the transaction; a site never; a system job may). $reason 3-500 characters,
     * kept with the change. $seen: the version the page showed (409 changed_meanwhile when someone switched since; null: no check, a tool). The
     * same value: nothing written ({changed: false}).
     *
     * @return array{changed: bool, on: bool, version: int, channels: list<string>, shortages: list<array{sku_id: int, sku_code: string, shortfall: int, available_after: int}>}
     */
    public function set(Caller $caller, bool $on, string $reason, ?int $seen = null): array
    {
        $reason = ConfigHistory::reason($reason);
        return $this->db->transaction(function (Db $db) use ($caller, $on, $reason, $seen): array {
            self::authorise($db, $caller);
            $row = $db->one('SELECT CAST(value_json AS CHAR) AS v, provisional FROM app_setting WHERE setting_key = ? FOR UPDATE', [self::SETTING])
                ?? throw new \LogicException('the setting ' . self::SETTING . ' is missing (0107)');
            ConfigHistory::checkSeen($db, 'setting', self::SETTING, $seen);
            $was = self::parse((string) $row['v']);
            $here = (int) ($db->value('SELECT id FROM warehouse WHERE code = ?', [BondGuard::HERE]) ?? throw new \LogicException('no warehouse ' . BondGuard::HERE));
            $bond = BondService::bondWarehouse($db);
            $channels = [];
            foreach ($db->all('SELECT c.id, c.code FROM channel c JOIN channel_warehouse cw ON cw.channel_id = c.id AND cw.is_sellable = 1 AND cw.warehouse_id = ? ORDER BY c.code',
                [$here]) as $r) {
                $channels[(int) $r['id']] = (string) $r['code'];
            }
            if ($was === $on) {
                return ['changed' => false, 'on' => $on, 'version' => ConfigHistory::version($db, 'setting', self::SETTING), 'channels' => array_values($channels), 'shortages' => []];
            }
            $shortages = [];
            if ($on) {
                if ($bond === null) {
                    throw new CwException('no_bond', 'there is no bonded warehouse yet: add it first', 409);
                }
                if (!$bond['is_active']) {
                    throw new CwException('bond_off', "the bonded warehouse {$bond['code']} is switched off", 409);
                }
                foreach (array_keys($channels) as $id) {
                    self::showOn($db, $id);
                }
            } else {
                // Every channel's rows go, whichever warehouse it sells from (BI9 keeps them on MAIN channels only); then the balances.
                $shownBy = array_map('intval', $db->column('SELECT DISTINCT channel_id FROM channel_warehouse WHERE shows_stock = 1 ORDER BY channel_id'));
                $db->exec('DELETE FROM channel_warehouse WHERE shows_stock = 1');
                foreach ($shownBy as $id) {
                    $channels[$id] ??= (string) $db->value('SELECT code FROM channel WHERE id = ?', [$id]);
                }
            }
            // The setting and its history (config_change has a foreign key: written before any balance lock, I21).
            $old = ConfigHistory::state($db, 'setting', self::SETTING);
            $db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON), updated_actor = ?, updated_at = NOW(6) WHERE setting_key = ?',
                [json_encode($on ? 'on' : 'off', JSON_THROW_ON_ERROR), $caller->actor, self::SETTING]);
            $new = ConfigHistory::state($db, 'setting', self::SETTING) ?? throw new \LogicException('the setting vanished');
            $v = ConfigHistory::record($db, $caller, 'setting', self::SETTING, 'change', $old ?? $new, $new, $reason);
            if (!$on && $bond !== null) {
                $shortages = $this->flagHidden($db, $caller, $here, $bond['id'], $v['version']);
            }
            ksort($channels);
            Audit::write($db, $caller, 'bond.shops_switch', 'app_setting', self::SETTING, null, ['before' => $was ? 'on' : 'off', 'after' => $on ? 'on' : 'off',
                'reason' => $reason, 'version' => $v['version'], 'channels' => array_values($channels), 'shortages' => $shortages]);
            // LAST: the feed clock, one channel-wide row per channel (a full re-snapshot), after every balance lock (D39).
            foreach (array_keys($channels) as $id) {
                $this->stock->channelChanged($id, 'bond');
            }
            $codes = array_values($channels);
            sort($codes, SORT_STRING);
            return ['changed' => true, 'on' => $on, 'version' => $v['version'], 'channels' => $codes, 'shortages' => $shortages];
        });
    }

    /**
     * The switch's lock for a channel's move or a new channel (Stock::assignSellableWarehouse, ChannelAdmin::create): the setting row FOR SHARE,
     * first in their transaction (R3-3). Returns whether the switch is on (false on a schema without the setting: nothing to lock).
     */
    public static function shareLock(Db $db): bool
    {
        return self::parse($db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? FOR SHARE', [self::SETTING]));
    }

    /**
     * The row that makes $channelId's websites show the bond, when it sells from MAIN and there is a bond warehouse (the caller holds the switch's
     * lock and knows it is on). Returns whether a row is there now.
     */
    public static function showOn(Db $db, int $channelId): bool
    {
        $bond = BondService::bondWarehouse($db);
        if ($bond === null || $db->value('SELECT 1 FROM channel_warehouse cw JOIN warehouse w ON w.id = cw.warehouse_id AND w.code = ? '
            . 'WHERE cw.channel_id = ? AND cw.is_sellable = 1', [BondGuard::HERE, $channelId]) === null) {
            return false;
        }
        $db->exec('INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable, shows_stock) VALUES (?, ?, 0, 1) ON DUPLICATE KEY UPDATE shows_stock = 1',
            [$channelId, $bond['id']]);
        return true;
    }

    /**
     * R3-4: under the balance locks of every item the bond holds (MAIN and the bond, Stock::lock's order), the strict / stopped ones now short
     * here that the bond was covering: one oversell_event each (deduplicated per switch version and item).
     *
     * @return list<array{sku_id: int, sku_code: string, shortfall: int, available_after: int}>
     */
    private function flagHidden(Db $db, Caller $caller, int $here, int $bondId, int $version): array
    {
        // L7 (BW40): the item set is read after the bond's row FOR UPDATE: a record that brings an item into the bond (a put-in, a correction of a
        // take-out, a count's gain) holds that row FOR SHARE from before its balance locks, so it committed before this read (and is in the set)
        // or waits for the switch (and then meets the switch off).
        $db->one('SELECT id FROM warehouse WHERE id = ? FOR UPDATE', [$bondId]);
        $skus = array_map('intval', $db->column('SELECT sku_id FROM stock_balance WHERE warehouse_id = ? AND on_hand > 0 ORDER BY sku_id', [$bondId]));
        if ($skus === []) {
            return [];
        }
        $pairs = [];
        foreach ($skus as $s) {
            $pairs[] = [$here, $s];
            $pairs[] = [$bondId, $s];
        }
        $this->stock->lock($pairs);
        $policy = [];
        $codes = [];
        foreach (array_chunk($skus, 1000) as $chunk) {
            foreach ($db->all('SELECT id, code, sell_policy FROM sku WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $policy[(int) $r['id']] = (string) $r['sell_policy'];
                $codes[(int) $r['id']] = (string) $r['code'];
            }
        }
        $out = [];
        foreach ($skus as $sku) {
            $p = $policy[$sku] ?? 'legacy';
            $mainFree = $this->stock->available($here, $sku);
            $covered = $this->stock->row($bondId, $sku)['on_hand'];
            if (!in_array($p, ['strict', 'stopped'], true) || $mainFree >= 0 || $covered <= 0) {
                continue; // legacy: not protected yet; backorder: below zero is intended; not short here, or the bond covered none of it
            }
            $shortfall = min($covered, -$mainFree);
            $db->exec('INSERT INTO oversell_event (warehouse_id, sku_id, channel_id, reservation_id, order_ref, kind, shortfall, available_after, detail, dedupe_key) '
                . 'VALUES (?, ?, NULL, NULL, NULL, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
                [$here, $sku, self::OVERSELL_KIND, $shortfall, $mainFree, Idempotency::json(['policy' => $p, 'bond_on_hand' => $covered, 'actor' => $caller->actor,
                    'setting_version' => $version]), mb_strcut(self::OVERSELL_KIND . ":{$version}:{$here}:{$sku}", 0, 191, 'UTF-8')]);
            $out[] = ['sku_id' => $sku, 'sku_code' => $codes[$sku] ?? '', 'shortfall' => $shortfall, 'available_after' => $mainFree];
        }
        $this->stock->flush('bond');
        return $out;
    }

    /** Who may: a staff caller holding bond.setup now (I12: re-read inside the transaction), or a system job; never a site. */
    private static function authorise(Db $db, Caller $caller): void
    {
        if ($caller->isChannel()) {
            throw new CwException('staff_required', 'the bond is worked by staff', 403);
        }
        if ($caller->staffUserId === null) {
            if (!str_starts_with($caller->actor, 'system:')) {
                throw new CwException('staff_required', 'the bond is worked by staff', 403);
            }
            return;
        }
        if (!Permissions::can(StaffRoles::active($db, $caller->staffUserId), 'bond.setup')) {
            throw new CwException('role_not_allowed', 'this needs the permission bond.setup', 403, ['permission' => 'bond.setup']);
        }
    }

    /** The setting's stored JSON text: on only for exactly "on". */
    private static function parse(mixed $json): bool
    {
        return is_string($json) && json_decode($json, true) === 'on';
    }
}
