<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * The delivery estimate's MUST-MATCH revision (CW-1197, docs/decisions.md DE18; the lead's decision of 30 Nov 2026 after the Codex review of
 * 7ef6aadd, High 1 and High 2): ONE counter row (delivery_est_revision) moved on by every write that makes a must-match change effective (a
 * Royal Mail bill made live, replaced or undone; a DPD bill stored, replaced or undone; an allocation added, ended, re-planned; a DPD line
 * matched again; a report's labels and days in or out; the staff's Parcel2Go "My Orders" import; an estimate setting; the carrier accounts and
 * parties), IN THAT WRITE'S OWN TRANSACTION, as its last statement. A kept evaluation is served only while the revision (and the UK day) it was
 * worked out with is the page's (DeliveryEstimateCache::stamp): the counter is committed with the change or not at all, so no committed change
 * can be missed and no order of commits can hide one. A writer that runs no transaction yet uses inOne(). DeliveryEstimateRevisionGuardTest
 * lists every write of those tables in src/ and bin/ and fails when one is not inside a bump.
 */
final class DeliveryEstimateRevision
{
    /** The revision moved on, in the caller's transaction, as its last statement (the counter row is held only until the commit). */
    public static function bump(Db $db, string $why): void
    {
        if (!$db->inTransaction()) {
            throw new \LogicException('DeliveryEstimateRevision::bump() runs inside the write\'s own transaction (inOne() for a writer with none)');
        }
        try {
            $db->exec('UPDATE delivery_est_revision SET rev = rev + 1, bumped_at = UTC_TIMESTAMP(6), why = ? WHERE id = 1', [mb_substr($why, 0, 48)]);
        } catch (\PDOException $e) {
            if (Db::driverCode($e) !== 1146) {
                throw $e;
            }
            // a schema before 0087: no estimate, nothing to move
        }
    }

    /** $fn (it returns the rows it changed) in ONE transaction, the revision moved on in it only when it changed any. */
    public static function ifChanged(Db $db, string $why, \Closure $fn): int
    {
        return (int) $db->transaction(static function (Db $db) use ($fn, $why): int {
            $n = (int) $fn($db);
            if ($n > 0) {
                self::bump($db, $why);
            }
            return $n;
        });
    }

    /**
     * $fn and the revision moved on in ONE transaction (joined when one is open already).
     *
     * @template T
     * @param \Closure(Db): T $fn
     * @return T
     */
    public static function inOne(Db $db, string $why, \Closure $fn): mixed
    {
        return $db->transaction(static function (Db $db) use ($fn, $why): mixed {
            $r = $fn($db);
            self::bump($db, $why);
            return $r;
        });
    }
}
