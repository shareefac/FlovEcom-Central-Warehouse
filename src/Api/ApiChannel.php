<?php

declare(strict_types=1);

namespace CW\Api;

/** The authenticated site behind a request; `kind` (0089, HY1): `site` or `orders_only` (CW\ChannelKind). */
final class ApiChannel
{
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $mode,
        public readonly string $kind = \CW\ChannelKind::SITE,
    ) {
    }

    public function ordersOnly(): bool
    {
        return $this->kind === \CW\ChannelKind::ORDERS_ONLY;
    }
}
