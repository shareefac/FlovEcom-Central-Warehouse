<?php

declare(strict_types=1);

namespace CW\Ui;

/**
 * A chart's markup as Ui\Charts drew it (CW-1198; docs/decisions.md OV13): its <svg> marks (geometry numbers only) and, since LOOK2 (1 Dec 2026),
 * its words as HTML around them; every text escaped by Charts. The one value a template may print as it is, through the view helper `svg` (never
 * a string from anywhere else: the type says who made it).
 */
final class Svg
{
    /** @internal Ui\Charts only */
    public function __construct(public readonly string $markup)
    {
    }
}
