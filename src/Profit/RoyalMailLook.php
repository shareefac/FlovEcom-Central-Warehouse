<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;
use CW\Settings;

/**
 * The "needs a look" list of a Royal Mail (pooled) account (docs/decisions.md DL86 3-7): what staff should look at, NEVER money (every penny
 * of every row is allocated by PooledPlanner whatever is on this list). Of the days covered by a report after the main shop's CW start:
 *  parcel_missing  a CW Royal Mail parcel (a manual one with a Royal Mail number too), outbound, labelled that day (UK), in no report of the
 *                  account: it gets no cost, the unit billed for it is in the day's billed-more line (DL86 3; the Codex check r10 #10); not
 *                  one sent through Parcel2Go whose price Parcel2Go's bill already put on that order (and no other carrier's money):
 *                  left off and counted (CW-1246)
 *  odd_service     a label of that day with no service, a service CW does not map, or another than its CW parcel's: it got no price (DL86 4)
 *  billed_more     a day x Tracked product billed more units (every live bill) than its priced labels by MORE than the setting, AND units
 *                  billed found no label when each billed unit takes one label within AROUND_DAYS days either side (unmatched()), more
 *                  than the setting of the day's labels: red (DL86 7; CW-1282, DL86 7a: Royal Mail bills a parcel on its own day, the label is
 *                  on its manifest's day, so a day with no manifest looked billed more while the next manifest's day had its labels).
 *                  A day can only lose its red to this, never gain one.
 *  manifest        a Special Delivery manifest billed more units than its labels by more than the setting (one with no label at all): red
 *  no_labels       a wrong-weight sales order with no label, a Special Delivery row CW cannot put on one manifest: on the main shop's "not on
 *                  an order" (DL86 5, 6; the Special Delivery one red)
 * The alarm is a CW setting (`delivery.rm_billed_more_pct`, the owner's 1%): red when (billed - labels) x 100 > setting x labels.
 */
final class RoyalMailLook
{
    public const SETTING = 'delivery.rm_billed_more_pct';
    /** The alarm while its setting row is not there: 1.0% (the owner, 24 Nov 2026). */
    public const DEFAULT_BP = 100;

    /** The alarm in basis points of the labels (100 = 1%). */
    public static function alarmBp(Db $db): int
    {
        $s = new Settings($db);
        $v = $s->has(self::SETTING) ? $s->get(self::SETTING) : null;
        return (is_string($v) ? ProfitMath::vatBp($v) : null) ?? self::DEFAULT_BP;
    }

    /** The alarm as a person reads it: "1", "2.5" (percent). */
    public static function pctText(int $bp): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($bp, 100), $bp % 100), '0'), '.');
    }

    /** Whether units billed are above the labels by more than the alarm ($bp basis points of the labels; no label and a unit billed: red). */
    public static function red(int $billed, int $labels, int $bp): bool
    {
        return $billed > $labels && ($billed - $labels) * 10000 > $bp * $labels;
    }

    /**
     * CW-1282 (DL86 7a): how many days either side a billed unit may find its label. Royal Mail bills a parcel on its own day (the day it was
     * handed over); the label is on its manifest's day. A shop that does not manifest every day (Vape Big: none on 28-30 Nov 2026, 142 labels
     * on 1 Dec) looked billed more on the days between. Measured on live (20 Dec 2026): with each unit matched to one label within 3 days
     * either side, Vape Big's 26 red days and the main account's 2 are 0; within 2 days, 3 stay red.
     */
    public const AROUND_DAYS = 3;

    /**
     * CW-1282: the days before the first day asked that take part in the matching (never listed), so the first days' units find the labels
     * their earlier days left them (measured on live 20 Dec 2026: with only 2 x AROUND_DAYS, Vape Big's first day billed, 18 Nov, kept 1
     * unit with no label that the whole history matches). Every caller starts at the same day at the latest (today less REPLAN_DAYS and
     * these), so the health alert, a bill's page and a day's list match the same way (the second Codex review, M3).
     */
    public const WARMUP_DAYS = 30;

    /**
     * The list for a stored bill: its rows' days (with every live bill of them).
     *
     * @param ?int $parcel2go set to how many CW parcels the list leaves out as sent through Parcel2Go (forDays)
     * @return list<array<string, mixed>>
     */
    public static function forBill(Db $db, int $invoiceId, ?int &$parcel2go = null): array
    {
        $parcel2go = 0;
        $inv = $db->one('SELECT carrier, account FROM carrier_invoice WHERE id = ?', [$invoiceId]);
        $id = $inv === null ? null : $db->value('SELECT id FROM carrier_account WHERE carrier = ? AND account_no = ?', [(string) $inv['carrier'], (string) $inv['account']]);
        if ($id === null) {
            return [];
        }
        return self::forDays($db, (int) $id, array_map('strval', $db->column('SELECT DISTINCT service_date FROM carrier_bill_row WHERE invoice_id = ?', [$invoiceId])), [], [],
            false, $parcel2go);
    }

    /**
     * The list for the days of an account's live bills within the nightly's days (Profit > Delivery bills, the health alert).
     *
     * @param ?int $parcel2go set to how many CW parcels the list leaves out as sent through Parcel2Go (forDays)
     * @return list<array<string, mixed>>
     */
    public static function recent(Db $db, int $accountId, \DateTimeImmutable $now, int $days = RoyalMailBills::REPLAN_DAYS, bool $redOnly = false,
        ?int &$parcel2go = null): array
    {
        $a = CarrierSettings::account($db, $accountId);
        $since = $now->setTimezone(new \DateTimeZone('Europe/London'))->modify("-{$days} days")->format('Y-m-d');
        // the live bills' days AND the days a report covers (a parcel in no report or an odd label is listed before its bill comes: the final
        // review, F11)
        return self::forDays($db, $accountId, array_values(array_unique(array_map('strval', [...$db->column("SELECT DISTINCT r.service_date FROM carrier_bill_row r "
            . "JOIN carrier_invoice i ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = ? AND i.account = ? WHERE r.service_date >= ?",
            [$a['carrier'], $a['account_no'], $since]), ...$db->column('SELECT DISTINCT day FROM carrier_day_cover WHERE account_id = ? AND day >= ?',
            [$a['id'], $since])]))), [], [], $redOnly, $parcel2go);
    }

    /**
     * The list of these days (service or manifest days, UK): only those covered by a report import, after the main shop's CW start.
     *
     * @param list<string> $days
     * @param list<array<string, mixed>> $newRows the rows of a bill being checked (invoice 0), counted with the live bills
     * @param list<int> $gone bills that stop counting with it (a corrected file's old bill)
     * @param bool $redOnly only what can be red (the health alert, every 2 minutes: the parcels in no report and the odd labels are not read)
     * @param ?int $parcel2go set to how many CW parcels in no report the list leaves out because Parcel2Go's price is on their order (CW-1246;
     *                        0 with $redOnly, which reads no parcel)
     * @return list<array<string, mixed>> each with kind, day, red and its own fields, by day, then kind
     */
    public static function forDays(Db $db, int $accountId, array $days, array $newRows = [], array $gone = [], bool $redOnly = false,
        ?int &$parcel2go = null): array
    {
        $parcel2go = 0;
        $account = CarrierSettings::account($db, $accountId);
        $start = DeliveryBills::startDay($db, (int) $account['main_channel']);
        $marks = static fn (int $n): string => implode(', ', array_fill(0, $n, '?'));
        $days = array_values(array_unique(array_filter(array_map('strval', $days), static fn (string $d): bool => $start !== null && $d > $start)));
        sort($days, SORT_STRING);
        $covered = [];
        foreach (array_chunk($days, 300) as $chunk) {
            foreach ($db->column('SELECT DISTINCT day FROM carrier_day_cover WHERE account_id = ? AND day IN (' . $marks(count($chunk)) . ')', [$account['id'], ...$chunk]) as $d) {
                $covered[(string) $d] = true;
            }
        }
        // the Special Delivery manifests of every day given (a row waiting for its day's report too: the Codex check r12 F6); the rest of the
        // list of the covered days only
        $allDays = $days;
        $days = array_values(array_filter($days, static fn (string $d): bool => isset($covered[$d])));
        if ($allDays === []) {
            return [];
        }
        $products = CarrierSettings::products($db, $account['carrier']);
        $flat = [];
        $band = [];
        $kind = [];
        foreach ($products as $code => $p) {
            $kind[$code] = $p['kind'];
            if ($p['kind'] === 'flat' && $p['service_code'] !== null) {
                $flat[$p['service_code']] = $code;
            } elseif ($p['kind'] === 'band' && $p['service_code'] !== null) {
                $band[] = $p['service_code'];
            }
        }
        $mapped = [...array_keys($flat), ...$band];
        $bp = self::alarmBp($db);
        $out = [];
        // the labels of the days: their counts per day and service, and the odd ones (DL86 4)
        $count = [];
        $odd = [];
        foreach (array_chunk($days, 31) as $chunk) {
            $in = $marks(count($chunk));
            foreach ($db->all("SELECT manifest_day, service_code, COUNT(*) AS n FROM carrier_label WHERE account_id = ? AND manifest_day IN ({$in}) "
                . 'GROUP BY manifest_day, service_code', [$account['id'], ...$chunk]) as $r) {
                if ($r['service_code'] !== null && isset($flat[(string) $r['service_code']])) {
                    $k = $r['manifest_day'] . '|' . $flat[(string) $r['service_code']];
                    $count[$k] = ($count[$k] ?? 0) + (int) $r['n'];
                }
            }
            foreach ($redOnly ? [] : $db->all("SELECT tracking_no, service_code, manifest_day FROM carrier_label WHERE account_id = ? AND manifest_day IN ({$in}) AND (service_code IS NULL"
                . ($mapped === [] ? '' : ' OR service_code NOT IN (' . $marks(count($mapped)) . ')') . ')', [$account['id'], ...$chunk, ...$mapped]) as $r) {
                $odd[] = ['kind' => 'odd_service', 'day' => (string) $r['manifest_day'], 'red' => false, 'tracking_no' => strtoupper((string) $r['tracking_no']),
                    'why' => $r['service_code'] === null ? 'no_service' : 'unknown_service', 'service' => $r['service_code'] === null ? null : (string) $r['service_code'],
                    'cw_service' => null, 'product' => null];
            }
            foreach (self::differs($db, (int) $account['id'], 'l.manifest_day IN (' . $in . ')', $chunk, $mapped) as $r) {
                $product = $flat[(string) $r['service_code']] ?? null;
                if ($product !== null) {
                    $count[$r['manifest_day'] . '|' . $product]--;
                }
                $odd[] = ['kind' => 'odd_service', 'day' => (string) $r['manifest_day'], 'red' => false, 'tracking_no' => strtoupper((string) $r['tracking_no']),
                    'why' => 'service_differs', 'service' => (string) $r['service_code'], 'cw_service' => (string) $r['cw'], 'product' => $product];
            }
        }
        // the rows of the days: every live bill's (the bills going left out, the one being checked in)
        $not = $gone === [] ? '' : ' AND i.id NOT IN (' . $marks(count($gone)) . ')';
        $rows = [];
        foreach (array_chunk($allDays, 300) as $chunk) {
            foreach ($db->all("SELECT r.service_date, r.product_code, r.qty, r.net_pence, r.ref_kind, r.ref_no, r.sales_order FROM carrier_bill_row r JOIN carrier_invoice i "
                . "ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = ? AND i.account = ? WHERE r.service_date IN (" . $marks(count($chunk)) . "){$not}",
                [$account['carrier'], $account['account_no'], ...$chunk, ...$gone]) as $r) {
                $rows[] = ['service_date' => (string) $r['service_date'], 'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net_pence'],
                    'ref_kind' => (string) $r['ref_kind'], 'ref_no' => $r['ref_no'] === null ? null : (string) $r['ref_no'],
                    'sales_order' => $r['sales_order'] === null ? null : (string) $r['sales_order']];
            }
        }
        $here = array_flip($allDays);
        foreach ($newRows as $r) {
            if (isset($here[(string) $r['service_date']])) {
                $rows[] = $r;
            }
        }
        // a day x Tracked product billed more than its priced labels by more than the setting: red (DL86 7)
        $billed = [];
        $credited = [];
        foreach ($rows as $r) {
            if (($kind[(string) $r['product_code']] ?? null) === 'flat' && isset($covered[(string) $r['service_date']])) {
                $k = $r['service_date'] . '|' . $r['product_code'];
                // a charge's units only: a credit is no billed unit (the final review, F1) ...
                $billed[$k] = ($billed[$k] ?? 0) + ((int) $r['qty'] > 0 && (int) $r['net'] > 0 ? (int) $r['qty'] : 0);
                // ... but the units a credit gives back are taken off for red: a day billed one unit too many and credited it is not red (the Fable
                // re-check of b581e70, L4; DL91)
                $credited[$k] = ($credited[$k] ?? 0) + ((int) $r['net'] < 0 ? abs((int) $r['qty']) : 0);
            }
        }
        ksort($billed);
        $redDays = [];
        // CW-1282 (DL86 7a): red only for units billed that find NO label: each billed unit takes ONE label of its product within AROUND_DAYS
        // days either side (unmatched(): the days in order, the earliest free label first, each label once); the units left are shown on the
        // latest day billed more than its own labels at or before them (that day x product), else on their own day; red when they are more
        // than the setting of that day's own labels (a day with no label: any unit left)
        $more = [];
        foreach ($billed as $k => $q) {
            if (self::red(max(0, $q - ($credited[$k] ?? 0)), $count[$k] ?? 0, $bp)) {
                $more[$k] = true;
            }
        }
        $left = $more === [] ? [] : self::unmatched($db, $account, $days, $count, $billed, $credited, $flat, $kind, $mapped, $gone, $newRows, array_keys($billed),
            $more, $bp);
        foreach (array_keys($billed) as $k) {
            [$d, $product] = explode('|', $k);
            $n = $left[$k] ?? ['left' => 0];
            if ($n['left'] > 0 && $n['left'] * 10000 > $bp * max(0, $count[$k] ?? 0)) {
                $redDays[$k] = true;
                $out[] = ['kind' => 'billed_more', 'day' => $d, 'red' => true, 'product' => $product, 'labels' => $count[$k] ?? 0, 'billed' => $billed[$k],
                    'near_from' => $n['from'], 'near_to' => $n['to'], 'unmatched' => $n['left']];
            }
        }
        // Special Delivery by manifest (DL86 5): the units of its rows on every live bill (whatever their day; a row naming only its sales order on
        // the one manifest of that sales order's usable labels: the Codex check r11 M7) against its usable labels (an odd one never counts: H1,
        // M8); a manifest with no usable label is listed whatever its units (a credit too: M8); a row naming only a sales order of no single
        // manifest is the main shop's (listed, red); a wrong weight of a sales order with no usable label too (DL86 6)
        $ctxP = ['products' => $products];
        $usable = static function (array $labels) use ($db, $ctxP): array {
            $odd = RoyalMailBills::odd($db, $ctxP, $labels);
            return array_filter($labels, static fn (array $l): bool => !isset($odd[(int) $l['id']]));
        };
        $labelRows = static function (string $col, array $values) use ($db, $account, $band, $marks): array {
            $out = [];
            foreach (array_chunk(array_values(array_unique($values)), 300) as $chunk) {
                if ($band === [] || $chunk === []) {
                    break;
                }
                // with its day: its service is compared with the CW parcels of its matching window only, as the plan does (DL88 F3)
                foreach ($db->all("SELECT id, tracking_no, service_code, manifest_day, manifest_no, sales_order FROM carrier_label WHERE account_id = ? AND {$col} IN (" . $marks(count($chunk))
                    . ') AND service_code IN (' . $marks(count($band)) . ')', [$account['id'], ...$chunk, ...$band]) as $l) {
                    $out[(int) $l['id']] = ['id' => (int) $l['id'], 'tracking_no' => strtoupper((string) $l['tracking_no']), 'service_code' => (string) $l['service_code'],
                        'manifest_day' => $l['manifest_day'] === null ? null : (string) $l['manifest_day'], 'manifest_no' => $l['manifest_no'] === null ? null : (int) $l['manifest_no'],
                        'sales_order' => $l['sales_order'] === null ? null : (string) $l['sales_order']];
                }
            }
            return $out;
        };
        $manifests = [];
        $redM = [];
        $soRows = [];
        $ww = [];
        foreach ($rows as $r) {
            $k = $kind[(string) $r['product_code']] ?? null;
            if ($k === 'band') {
                if ($r['ref_kind'] === 'manifest') {
                    $manifests[(int) $r['ref_no']] ??= (string) $r['service_date'];
                } elseif (isset($covered[(string) $r['service_date']])) {
                    $soRows[] = $r;
                }
            } elseif ($k === 'wrong_weight' && isset($covered[(string) $r['service_date']])) {
                $ww[] = $r;
            }
        }
        // the usable manifests of the sales orders named
        $soOf = static fn (array $r): ?string => $r['ref_kind'] === 'sales_order' ? $r['ref_no'] : $r['sales_order'];
        $so = [];
        $soManifests = static function (array $sos) use (&$so, $usable, $labelRows): void {
            $need = array_values(array_filter(array_map('strval', $sos), static fn (string $x): bool => !array_key_exists($x, $so)));
            foreach ($need as $x) {
                $so[$x] = [];
            }
            foreach ($usable($labelRows('sales_order', $need)) as $l) {
                if ($l['manifest_no'] !== null) {
                    $so[(string) $l['sales_order']][(int) $l['manifest_no']] = true;
                }
                $so[(string) $l['sales_order']][0] = true; // a usable label of the sales order (wrong weight)
            }
        };
        $soManifests(array_filter(array_map($soOf, [...$soRows, ...$ww]), static fn (?string $x): bool => $x !== null));
        $one = static function (?string $s) use (&$so): ?int {
            $m = array_values(array_filter(array_keys($s === null ? [] : ($so[$s] ?? [])), static fn (int $k): bool => $k !== 0));
            return count($m) === 1 ? $m[0] : null;
        };
        foreach ($soRows as $r) {
            $m = $one($r['sales_order']);
            if ($m !== null) {
                $manifests[$m] ??= (string) $r['service_date'];
            } else {
                // red by its charge's units only: a credit is no billed unit (the astra re-check of b581e70, F1/F11 MEDIUM)
                $out[] = ['kind' => 'no_labels', 'day' => (string) $r['service_date'], 'red' => self::red((int) $r['qty'] > 0 && (int) $r['net'] > 0 ? (int) $r['qty'] : 0, 0, $bp),
                    'product' => (string) $r['product_code'],
                    'manifest' => null, 'sales_order' => $r['sales_order'], 'pence' => (int) $r['net']];
            }
        }
        foreach ($redOnly ? [] : $ww as $r) {
            $s = $soOf($r);
            if ($s === null || !isset($so[(string) $s][0])) {
                $out[] = ['kind' => 'no_labels', 'day' => (string) $r['service_date'], 'red' => false, 'product' => (string) $r['product_code'], 'manifest' => null,
                    'sales_order' => $s === null ? null : (string) $s, 'pence' => (int) $r['net']];
            }
        }
        if ($manifests !== [] && $band !== []) {
            ksort($manifests);
            $ids = array_keys($manifests);
            $units = array_fill_keys($ids, 0);
            $cred = array_fill_keys($ids, 0); // the units credits give back (red only: L4)
            $labels = array_fill_keys($ids, 0);
            $mineSo = [];
            foreach ($usable($labelRows('manifest_no', $ids)) as $l) {
                $labels[(int) $l['manifest_no']]++;
                if ($l['sales_order'] !== null) {
                    $mineSo[] = (string) $l['sales_order'];
                }
            }
            $soManifests($mineSo);
            foreach (array_chunk($ids, 300) as $chunk) {
                // every live bill's rows naming the manifest, whatever their day (DL86 5)
                foreach ($db->all("SELECT r.ref_no, SUM(CASE WHEN r.qty > 0 AND r.net_pence > 0 THEN r.qty ELSE 0 END) AS q, SUM(CASE WHEN r.net_pence < 0 THEN ABS(r.qty) ELSE 0 END) AS c FROM carrier_bill_row r JOIN carrier_invoice i ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = ? "
                    . "AND i.account = ? JOIN carrier_product p ON p.carrier = i.carrier AND p.product_code = r.product_code AND p.kind = 'band' WHERE r.ref_kind = 'manifest' "
                    . 'AND r.ref_no IN (' . $marks(count($chunk)) . "){$not} GROUP BY r.ref_no", [$account['carrier'], $account['account_no'], ...array_map('strval', $chunk), ...$gone]) as $r) {
                    $units[(int) $r['ref_no']] += (int) $r['q'];
                    $cred[(int) $r['ref_no']] += (int) $r['c'];
                }
            }
            // ... and every live row naming only a sales order of its labels, on that manifest alone
            foreach (array_chunk(array_values(array_unique($mineSo)), 300) as $chunk) {
                foreach ($db->all("SELECT r.sales_order, SUM(CASE WHEN r.qty > 0 AND r.net_pence > 0 THEN r.qty ELSE 0 END) AS q, SUM(CASE WHEN r.net_pence < 0 THEN ABS(r.qty) ELSE 0 END) AS c FROM carrier_bill_row r JOIN carrier_invoice i ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = ? "
                    . "AND i.account = ? JOIN carrier_product p ON p.carrier = i.carrier AND p.product_code = r.product_code AND p.kind = 'band' WHERE r.ref_kind <> 'manifest' "
                    . 'AND r.sales_order IN (' . $marks(count($chunk)) . "){$not} GROUP BY r.sales_order", [$account['carrier'], $account['account_no'], ...$chunk, ...$gone]) as $r) {
                    $m = $one((string) $r['sales_order']);
                    if ($m !== null && isset($units[$m])) {
                        $units[$m] += (int) $r['q'];
                        $cred[$m] += (int) $r['c'];
                    }
                }
            }
            foreach ($newRows as $r) {
                if (($kind[(string) $r['product_code']] ?? null) !== 'band') {
                    continue;
                }
                $m = $r['ref_kind'] === 'manifest' ? (int) $r['ref_no'] : $one($r['sales_order']);
                if ($m !== null && isset($units[$m])) {
                    $units[$m] += (int) $r['qty'] > 0 && (int) $r['net'] > 0 ? (int) $r['qty'] : 0;
                    $cred[$m] += (int) $r['net'] < 0 ? abs((int) $r['qty']) : 0;
                }
            }
            foreach ($manifests as $m => $day) {
                $isRed = self::red(max(0, $units[$m] - $cred[$m]), $labels[$m], $bp);
                if ($isRed) {
                    $redM[$m] = true; // its odd labels are red with it (the astra re-check of b581e70, F11 MEDIUM)
                }
                if ($labels[$m] === 0 || $isRed) {
                    $out[] = ['kind' => 'manifest', 'day' => $day, 'red' => $isRed, 'manifest' => $m, 'labels' => $labels[$m], 'billed' => $units[$m]];
                }
            }
            // the odd labels of these manifests, whatever their day (F6): a label of no service or one CW does not map on the manifest too (the
            // final review, F11)
            $seen = array_flip(array_column($odd, 'tracking_no'));
            foreach ($redOnly ? [] : array_chunk($ids, 300) as $chunk) {
                foreach ($db->all('SELECT tracking_no, service_code, manifest_day, manifest_no FROM carrier_label WHERE account_id = ? AND manifest_no IN (' . $marks(count($chunk))
                    . ') AND (service_code IS NULL OR service_code NOT IN (' . $marks(count($mapped)) . '))', [$account['id'], ...$chunk, ...$mapped]) as $r) {
                    $t = strtoupper((string) $r['tracking_no']);
                    if (!isset($seen[$t])) {
                        $seen[$t] = true;
                        $odd[] = ['kind' => 'odd_service', 'day' => (string) $r['manifest_day'], 'red' => false, 'tracking_no' => $t,
                            'why' => $r['service_code'] === null ? 'no_service' : 'unknown_service', 'service' => (string) ($r['service_code'] ?? ''), 'cw_service' => null,
                            'product' => null, 'manifest' => (int) $r['manifest_no']];
                    }
                }
            }
            foreach ($redOnly ? [] : array_chunk($ids, 300) as $chunk) {
                foreach (self::differs($db, (int) $account['id'], 'l.manifest_no IN (' . $marks(count($chunk)) . ')', $chunk, $band) as $r) {
                    $t = strtoupper((string) $r['tracking_no']);
                    if (!isset($seen[$t])) {
                        $seen[$t] = true;
                        $odd[] = ['kind' => 'odd_service', 'day' => (string) $r['manifest_day'], 'red' => false, 'tracking_no' => $t, 'why' => 'service_differs',
                            'service' => (string) $r['service_code'], 'cw_service' => (string) $r['cw'], 'product' => null,
                            'manifest' => $r['manifest_no'] === null ? null : (int) $r['manifest_no']];
                    }
                }
            }
        }
        // CW Royal Mail parcels of the days in no report of the account (DL86 3): royal_mail, or made by hand with a Royal Mail number (check d,
        // DL57); outbound (a return's service is no label of the account); of a shop the account serves. One sent through Parcel2Go (staff typed
        // its Royal Mail number in by hand) is left off and counted when Parcel2Go's bill already has its price on THAT order: live Parcel2Go
        // bills' money on that CW parcel, from a Parcel2Go label of that number pinned to it, holding the label's PRICE row (an Extra Payment
        // alone is not its price) and adding up to more than 0, and no other carrier's live money on that parcel (a parcel another account billed
        // too stays listed) (CW-1246; the owner, 10 Dec 2026: Royal Mail never billed them, Parcel2Go's price is their cost; the Codex final
        // review M1, M2). Its money on no order (two CW parcels with the number, a bill undone, a label refunded): still listed.
        $shops = array_values(array_filter(array_map(static fn (array $p): ?int => $p['channel_id'], CarrierSettings::parties($db, (int) $account['id']))));
        $returns = array_map('strval', array_keys(array_filter($products, static fn (array $p): bool => $p['kind'] === 'return')));
        if ($shops !== [] && !$redOnly) {
            $utc = new \DateTimeZone('UTC');
            $uk = new \DateTimeZone('Europe/London');
            foreach (array_chunk($days, 31) as $chunk) {
                $lo = (new \DateTimeImmutable($chunk[0] . ' 00:00:00', $uk))->setTimezone($utc)->format('Y-m-d H:i:s');
                $hi = (new \DateTimeImmutable(end($chunk) . ' 00:00:00', $uk))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
                $set = array_flip($chunk);
                foreach ($db->all('SELECT p.channel_id, p.order_ref, p.parcel_ref, p.tracking_no, p.service_code, p.label_at, c.name AS shop, '
                    . '(SELECT COALESCE(SUM(a.pence), 0) > 0 AND COALESCE(SUM(g.kind = \'price\'), 0) > 0 FROM p2g_parcel x JOIN p2g_charge g '
                    . "ON g.account_id = x.account_id AND g.order_line_id = x.order_line_id JOIN carrier_invoice i ON i.id = g.invoice_id AND i.status = 'live' "
                    . "AND i.carrier = ? JOIN carrier_allocation a ON a.invoice_id = g.invoice_id AND a.row_no = g.row_no AND a.ended_at IS NULL AND a.dest = 'order' "
                    . 'AND a.channel_id = p.channel_id AND a.order_ref = p.order_ref AND a.parcel_ref = p.parcel_ref WHERE x.cw_channel_id = p.channel_id '
                    . 'AND x.cw_order_ref = p.order_ref AND x.cw_parcel_ref = p.parcel_ref AND x.tracking_no = p.tracking_no) '
                    . 'AND NOT EXISTS (SELECT 1 FROM carrier_allocation o JOIN carrier_invoice oi ON oi.id = o.invoice_id AND oi.status = \'live\' AND oi.carrier <> ? '
                    . "WHERE o.ended_at IS NULL AND o.dest = 'order' AND o.channel_id = p.channel_id AND o.order_ref = p.order_ref AND o.parcel_ref = p.parcel_ref) "
                    . 'AS p2g_costed FROM sale_parcel p '
                    . 'JOIN channel c ON c.id = p.channel_id LEFT JOIN carrier_label l ON l.account_id = ? AND l.tracking_no = p.tracking_no '
                    . "WHERE (p.carrier = 'royal_mail' OR ((p.carrier = 'manual' OR (p.carrier = '' AND p.is_manual = 1)) AND REGEXP_LIKE(UPPER(p.tracking_no), "
                    . "'^[A-Z]{2}[0-9]{9}GB$', 'c'))) AND p.removed_at IS NULL AND p.tracking_no IS NOT NULL AND p.tracking_no <> '' AND p.label_at >= ? AND p.label_at < ? "
                    . 'AND p.channel_id IN (' . $marks(count($shops)) . ')' . ($returns === [] ? '' : ' AND p.service_code NOT IN (' . $marks(count($returns)) . ')')
                    . ' AND l.id IS NULL ORDER BY p.tracking_no', [Parcel2Go::CARRIER, Parcel2Go::CARRIER, $account['id'], $lo, $hi, ...$shops, ...$returns]) as $p) {
                    $d = RoyalMailBills::ukDay((string) $p['label_at']);
                    if (isset($set[$d]) && (int) $p['p2g_costed'] === 1) {
                        $parcel2go++;
                    } elseif (isset($set[$d])) {
                        $product = $flat[(string) $p['service_code']] ?? null;
                        $out[] = ['kind' => 'parcel_missing', 'day' => $d, 'red' => false, 'channel_id' => (int) $p['channel_id'], 'shop' => (string) $p['shop'],
                            'order_ref' => (string) $p['order_ref'], 'parcel_ref' => (string) $p['parcel_ref'], 'tracking_no' => strtoupper((string) $p['tracking_no']),
                            'service' => (string) $p['service_code'], 'product' => $product];
                    }
                }
            }
        }
        // a missing parcel or an odd label is red when its day x product is (DL86 7: "not red unless over the setting")
        foreach ($redOnly ? [] : $odd as $i) {
            $out[] = $i;
        }
        foreach ($out as $n => $i) {
            if (in_array($i['kind'], ['parcel_missing', 'odd_service'], true) && ($i['product'] ?? null) !== null) {
                $out[$n]['red'] = isset($redDays[$i['day'] . '|' . $i['product']]);
            } elseif ($i['kind'] === 'odd_service' && ($i['manifest'] ?? null) !== null) {
                $out[$n]['red'] = isset($redM[(int) $i['manifest']]); // an odd label of a Special Delivery manifest: red with its manifest (F11)
            }
        }
        $order = ['billed_more' => 1, 'manifest' => 2, 'no_labels' => 3, 'parcel_missing' => 4, 'odd_service' => 5];
        usort($out, static fn (array $a, array $b): int => [$a['day'], $order[$a['kind']], (string) ($a['product'] ?? ''), (int) ($a['manifest'] ?? 0),
            (string) ($a['tracking_no'] ?? $a['sales_order'] ?? '')] <=> [$b['day'], $order[$b['kind']], (string) ($b['product'] ?? ''), (int) ($b['manifest'] ?? 0),
            (string) ($b['tracking_no'] ?? $b['sales_order'] ?? '')]);
        return $out;
    }

    /**
     * The labels (of a mapped service) whose CW Royal Mail parcel of the same tracking number has another service (DL86 4), one row a label.
     *
     * @param list<mixed> $params the condition's
     * @param list<string> $services the mapped services the labels have
     * @return list<array<string, mixed>>
     */
    /**
     * CW-1282 (DL86 7a): the units billed that find NO label, shown on the days billed more. Every billed unit of a product takes ONE label of
     * it within AROUND_DAYS days either side, the days in order and the earliest free label first, each label once (with windows of one
     * length this matches as many units as can be matched). A unit left is shown on the latest day billed more than its labels by more than
     * the setting at or before its own day - a day of the list ($more) or another day read here (then it is shown nowhere: that day's page
     * shows it; the second Codex review, M2) - and with no such day it is not shown (no day was billed more: red never was). So a day can
     * only lose its red, never gain one. The days: from the earlier of WARMUP_DAYS before the first key and today less REPLAN_DAYS and
     * WARMUP_DAYS (the same start for every caller: M3) to 2 x AROUND_DAYS after the last key (units counted to AROUND_DAYS after it, their
     * labels to AROUND_DAYS after that: M1); every day covered by a report, also on or before the main shop's start (its labels are real; it
     * is never listed). A day of forDays' list ($days) takes forDays' own figures; another is counted here exactly as forDays counts a day:
     * every live bill but the ones going ($gone) and the rows of a bill being checked ($newRows: M4), each day's units less its own credits
     * (never below 0), the labels of its flat services less the ones whose CW parcel has another service. A day not covered counts nothing.
     *
     * @param array<string, mixed> $account
     * @param list<string> $days the covered days of forDays' list
     * @param array<string, int> $count
     * @param array<string, int> $billed
     * @param array<string, int> $credited
     * @param array<string, string> $flat
     * @param array<string, string> $kind
     * @param list<string> $mapped
     * @param list<int> $gone
     * @param list<array<string, mixed>> $newRows
     * @param list<string> $keys every day x product of forDays' $billed
     * @param array<string, true> $more the keys billed more than their labels by more than the setting
     * @return array<string, array{from: string, to: string, left: int}> for each key of $more
     */
    private static function unmatched(Db $db, array $account, array $days, array $count, array $billed, array $credited, array $flat, array $kind,
        array $mapped, array $gone, array $newRows, array $keys, array $more, int $bp): array
    {
        $uk = new \DateTimeZone('Europe/London');
        $at = static fn (string $d, int $n): string => (new \DateTimeImmutable($d, $uk))->modify(sprintf('%+d days', $n))->format('Y-m-d');
        $keyDays = array_map(static fn (string $k): string => explode('|', $k)[0], $keys);
        $today = (new \DateTimeImmutable('now', $uk))->format('Y-m-d');
        $first = min($at(min($keyDays), -self::WARMUP_DAYS), $at($today, -(RoyalMailBills::REPLAN_DAYS + self::WARMUP_DAYS)));
        $lastUnits = $at(max($keyDays), self::AROUND_DAYS);
        $span = [];
        for ($x = $first, $last = $at(max($keyDays), 2 * self::AROUND_DAYS); $x <= $last; $x = $at($x, 1)) {
            $span[] = $x;
        }
        $known = array_flip($days);
        $extra = array_values(array_filter($span, static fn (string $x): bool => !isset($known[$x])));
        $marks = static fn (int $n): string => implode(', ', array_fill(0, $n, '?'));
        $cov = [];
        $cnt = [];
        $bil = [];
        $cre = [];
        foreach (array_chunk($extra, 300) as $chunk) {
            foreach ($db->column('SELECT DISTINCT day FROM carrier_day_cover WHERE account_id = ? AND day IN (' . $marks(count($chunk)) . ')', [$account['id'], ...$chunk]) as $d) {
                $cov[(string) $d] = true;
            }
        }
        $covDays = array_keys($cov);
        sort($covDays, SORT_STRING);
        foreach (array_chunk($covDays, 31) as $chunk) {
            $in = $marks(count($chunk));
            foreach ($db->all("SELECT manifest_day, service_code, COUNT(*) AS n FROM carrier_label WHERE account_id = ? AND manifest_day IN ({$in}) "
                . 'GROUP BY manifest_day, service_code', [$account['id'], ...$chunk]) as $r) {
                if ($r['service_code'] !== null && isset($flat[(string) $r['service_code']])) {
                    $kk = $r['manifest_day'] . '|' . $flat[(string) $r['service_code']];
                    $cnt[$kk] = ($cnt[$kk] ?? 0) + (int) $r['n'];
                }
            }
            foreach (self::differs($db, (int) $account['id'], 'l.manifest_day IN (' . $in . ')', $chunk, $mapped) as $r) {
                $product = $flat[(string) $r['service_code']] ?? null;
                if ($product !== null) {
                    $kk = $r['manifest_day'] . '|' . $product;
                    $cnt[$kk] = ($cnt[$kk] ?? 0) - 1;
                }
            }
        }
        $rowsOf = [];
        $not = $gone === [] ? '' : ' AND i.id NOT IN (' . $marks(count($gone)) . ')';
        foreach (array_chunk($covDays, 300) as $chunk) {
            foreach ($db->all("SELECT r.service_date, r.product_code, r.qty, r.net_pence FROM carrier_bill_row r JOIN carrier_invoice i ON i.id = r.invoice_id "
                . "AND i.status = 'live' AND i.carrier = ? AND i.account = ? WHERE r.service_date IN (" . $marks(count($chunk)) . "){$not}",
                [$account['carrier'], $account['account_no'], ...$chunk, ...$gone]) as $r) {
                $rowsOf[] = ['service_date' => (string) $r['service_date'], 'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net_pence']];
            }
        }
        foreach ($newRows as $r) {
            if (isset($cov[(string) $r['service_date']])) {
                $rowsOf[] = $r;
            }
        }
        foreach ($rowsOf as $r) {
            if (($kind[(string) $r['product_code']] ?? null) !== 'flat') {
                continue;
            }
            $kk = $r['service_date'] . '|' . $r['product_code'];
            $bil[$kk] = ($bil[$kk] ?? 0) + ((int) $r['qty'] > 0 && (int) $r['net'] > 0 ? (int) $r['qty'] : 0);
            $cre[$kk] = ($cre[$kk] ?? 0) + ((int) $r['net'] < 0 ? abs((int) $r['qty']) : 0);
        }
        $products = [];
        foreach (array_keys($more) as $k) {
            $products[explode('|', $k)[1]] = true;
        }
        $out = [];
        foreach (array_keys($products) as $product) {
            $units = [];
            $free = [];
            $candidate = [];
            foreach ($span as $x) {
                $kk = $x . '|' . $product;
                if (isset($known[$x])) {
                    $units[$x] = max(0, ($billed[$kk] ?? 0) - ($credited[$kk] ?? 0));
                    $free[$x] = max(0, $count[$kk] ?? 0);
                    $candidate[$x] = isset($more[$kk]);
                } elseif (isset($cov[$x])) {
                    $units[$x] = max(0, ($bil[$kk] ?? 0) - ($cre[$kk] ?? 0));
                    $free[$x] = max(0, $cnt[$kk] ?? 0);
                    $candidate[$x] = self::red($units[$x], $free[$x], $bp);
                }
            }
            $shown = null;
            foreach ($span as $x) {
                if ($x > $lastUnits) {
                    break;
                }
                if ($candidate[$x] ?? false) {
                    $shown = $x . '|' . $product;
                    if (isset($more[$shown])) {
                        $out[$shown] = ['from' => $at($x, -self::AROUND_DAYS), 'to' => $at($x, self::AROUND_DAYS), 'left' => 0];
                    }
                }
                $need = $units[$x] ?? 0;
                for ($i = -self::AROUND_DAYS; $i <= self::AROUND_DAYS && $need > 0; $i++) {
                    $y = $at($x, $i);
                    $take = min($need, $free[$y] ?? 0);
                    if ($take > 0) {
                        $free[$y] -= $take;
                        $need -= $take;
                    }
                }
                if ($need > 0 && $shown !== null && isset($out[$shown])) {
                    $out[$shown]['left'] += $need;
                    $out[$shown]['to'] = max($out[$shown]['to'], $at($x, self::AROUND_DAYS));
                }
            }
        }
        return $out;
    }

    private static function differs(Db $db, int $accountId, string $where, array $params, array $services): array
    {
        if ($services === []) {
            return [];
        }
        $out = [];
        foreach ($db->all('SELECT l.id, l.tracking_no, l.service_code, l.manifest_day, l.manifest_no, p.service_code AS cw, p.label_at FROM carrier_label l JOIN sale_parcel p '
            . 'ON p.tracking_no = l.tracking_no AND p.removed_at IS NULL AND p.label_at IS NOT NULL AND ' . RoyalMailBills::RM_PARCEL . " AND p.service_code <> '' "
            . "WHERE l.account_id = ? AND {$where} AND l.service_code IN (" . implode(', ', array_fill(0, count($services), '?')) . ') AND p.service_code <> l.service_code '
            . 'ORDER BY l.id, p.service_code', [$accountId, ...$params, ...$services]) as $r) {
            // only a CW parcel within the label's matching window, as its destination and the plan see it (the Codex check r12 F3)
            if (!isset($out[(int) $r['id']]) && RoyalMailBills::inWindow((string) $r['label_at'], $r['manifest_day'] === null ? null : (string) $r['manifest_day'])) {
                $out[(int) $r['id']] = $r;
            }
        }
        return array_values($out);
    }
}
