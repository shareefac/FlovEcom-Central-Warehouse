<?php

declare(strict_types=1);

namespace CW\Bond;

/**
 * The context token of the bond's own records (CW-1279, docs/decisions.md BW5; PLAN s5): Stock::apply() refuses every write to a bond
 * warehouse, and only Stock::applyBond(), which needs this pass, books one. Only BondService draws it (issue()); a test reads the source tree
 * and fails when anything else does (BondGuardTest). It is not a secret: it keeps every other writer of the code (documents, counts, the API,
 * the queues, reversals, merges) from reaching the bond by mistake.
 */
final class BondPass
{
    private function __construct()
    {
    }

    /** @internal BondService only (BondGuardTest). */
    public static function issue(): self
    {
        return new self();
    }
}
