<?php

declare(strict_types=1);

namespace CW\Profit;

/**
 * The delivery estimate's own tables could not be read or written on this request (a missing table, a grant refused, a lock or connection error:
 * the lead's decision after the production timing of d5c5c848). ProfitDays::snapshot logs it and draws the page WITHOUT the estimate ("updating");
 * the refresh fails (its command exits non-zero) and health says so. Never a failed page.
 */
final class DeliveryEstimateUnavailable extends \RuntimeException
{
}
