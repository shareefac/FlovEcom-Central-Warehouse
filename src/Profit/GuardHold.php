<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Caller;
use CW\CwException;

/**
 * How long ONE guarded delivery write may hold its order guards (DeliveryBills::guardedWrite; docs/decisions.md DL41, DL92).
 *
 *  standard()  what every write holds: DeliveryBills::HOLD_SEC (2.5 s: within the 3 s a snapshot's money work waits for an order's guard,
 *              OrderSnapshots::QUEUE_LOCK_WAIT_SEC), tried again within DeliveryBills::GUARD_BUDGET_SEC (5 s). The screen, the nightly, DPD,
 *              Parcel2Go and PayPal always use it.
 *  long()      a LONGER hold for one Royal Mail bill stored from the server (bin/rm_bill.php --hold-sec=N, DL92): N whole seconds, LONG_MIN_SEC to
 *              LONG_MAX_SEC, its retry budget N + GUARD_BUDGET_SEC. Only for a server tool (Caller::system: no person, no shop, no shop's job),
 *              and bound to that caller: RoyalMailBills refuses it with any other caller (check()). Nothing else changes: a row wait is still
 *              HOLD_WAIT_SEC (1 s) at most, the guards are still taken without waiting, every guard is still let go at once on any wait.
 *
 * What waits meanwhile (DL92): the money work of a snapshot of a guarded order (bin/apply_order_snapshots.php) waits its own 3 s and leaves the
 * order queued for the next minute (busy, never refused); the API's snapshot intake never takes these guards (it answers at once); the other
 * delivery writes wait 10 s for the bills' lock, then "busy, try again".
 */
final class GuardHold
{
    /** The shortest and the longest long hold, in whole seconds (bin/rm_bill.php --hold-sec). */
    public const LONG_MIN_SEC = 5;
    public const LONG_MAX_SEC = 60;

    private function __construct(
        public readonly float $holdSec,
        public readonly float $budgetSec,
        /** the server tool a long hold was made for (Caller::actor); null: the standard hold */
        public readonly ?string $actor,
    ) {
    }

    /** The hold of every write (DL41): HOLD_SEC, tried again within GUARD_BUDGET_SEC. */
    public static function standard(): self
    {
        return new self(DeliveryBills::HOLD_SEC, DeliveryBills::GUARD_BUDGET_SEC, null);
    }

    /**
     * A long hold of $sec whole seconds for a server tool's ONE Royal Mail store (DL92). A person, a shop or a shop's job: 403
     * long_hold_server_only; seconds outside LONG_MIN_SEC..LONG_MAX_SEC: InvalidArgumentException (the tool's usage error). Nothing is read
     * or written here.
     */
    public static function long(Caller $caller, int $sec): self
    {
        if (!self::server($caller)) {
            throw new CwException('long_hold_server_only', 'a longer hold of the order guards is for a server tool only (bin/rm_bill.php --hold-sec), '
                . 'never a person or a shop: nothing was saved.', 403);
        }
        if ($sec < self::LONG_MIN_SEC || $sec > self::LONG_MAX_SEC) {
            throw new \InvalidArgumentException(sprintf('the hold must be a whole number of seconds from %d to %d', self::LONG_MIN_SEC, self::LONG_MAX_SEC));
        }
        return new self((float) $sec, (float) ($sec + DeliveryBills::GUARD_BUDGET_SEC), $caller->actor);
    }

    public function isLong(): bool
    {
        return $this->actor !== null;
    }

    /**
     * A long hold is used only by the server tool it was made for (RoyalMailBills::upload / replace / undo, before anything is read or
     * written): any other caller (a person, a shop, another tool) is refused 403 long_hold_server_only. The standard hold: anyone.
     */
    public function check(Caller $caller): void
    {
        if ($this->actor !== null && (!self::server($caller) || $caller->actor !== $this->actor)) {
            throw new CwException('long_hold_server_only', 'a longer hold of the order guards is for the server tool it was made for only, never a '
                . 'person or a shop: nothing was saved.', 403);
        }
    }

    /** A server tool (Caller::system): no person, no shop, no shop's job (Caller::channelJob is system: too, but acts as its shop). */
    private static function server(Caller $caller): bool
    {
        return $caller->staffUserId === null && $caller->channelId === null && str_starts_with($caller->actor, 'system:');
    }
}
