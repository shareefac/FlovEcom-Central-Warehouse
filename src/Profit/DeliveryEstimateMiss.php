<?php

declare(strict_types=1);

namespace CW\Profit;

/**
 * A page's snapshot found no kept delivery estimate of its must-match stamp (DE18): ProfitDays::snapshot, outside the snapshot, works it out under
 * the estimate's lock in a snapshot of its own (DeliveryEstimates::fill) and runs the page's reads again whole.
 */
final class DeliveryEstimateMiss extends \RuntimeException
{
}
