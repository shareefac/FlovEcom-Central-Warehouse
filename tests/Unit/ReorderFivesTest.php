<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Reorder\Explain;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderMath;
use CW\Settings;
use CW\Ui\ReorderWhy;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1303: best sellers first (docs/decisions.md RF1) and single items in 5s (RF2), without a database: ReorderMath, a stored line worked out again
 * for other days (ReorderList::forDays), its compact inputs, and what "Why this amount?" and the maths say.
 */
final class ReorderFivesTest extends TestCase
{
    /** 1 a day bought singly, 14 days of cover (2 + 7 + 5), $need short of it. @param array<string, mixed> $over @return array<string, mixed> */
    private static function math(int $need, array $over = []): array
    {
        return ReorderMath::line($over + ['rate_e4' => 100_000, 'factor_e2' => 100, 'lead' => 2, 'review' => 7, 'safety' => 5, 'min_stock' => null, 'max_stock' => null,
            'available' => 140 - $need, 'on_order' => 0, 'in_drafts' => 0, 'upp' => 1, 'moq' => 1, 'mult' => 1, 'rounding' => 'up', 'never' => false, 'pack_price_e4' => 20_000,
            'round_to' => 5]);
    }

    public function testSingleItemsAreInFivesAndNeverBelowFive(): void
    {
        foreach ([1 => 5, 2 => 5, 3 => 5, 4 => 5, 5 => 5, 6 => 5, 7 => 5, 8 => 10, 12 => 10, 13 => 15, 17 => 15, 18 => 20, 60 => 60, 62 => 60, 63 => 65] as $need => $buy) {
            $l = self::math($need);
            self::assertSame([$need, $buy, $buy, $buy * 20_000, $buy !== $need], [$l['need'], $l['packs'], $l['units'], $l['value_e4'], $l['round_applied']], "need {$need}");
        }
        self::assertSame([0, 0, false], [self::math(0)['packs'], self::math(0)['units'], self::math(0)['round_applied']], 'nothing needed: nothing, never 5');
        self::assertSame([0, false], [self::math(13, ['never' => true])['packs'], self::math(13, ['never' => true])['round_applied']], 'never suggested');
        self::assertSame(20, self::math(13, ['round_to' => 10])['packs'] + self::math(3, ['round_to' => 10])['packs'], '10s: 13 -> 10, 3 -> 10');
        // An even step's half goes up; 1, or no step at all (a caller from before, a line stored before), is the exact amount.
        self::assertSame(4, self::math(2, ['round_to' => 4])['packs']);
        self::assertSame(8, self::math(6, ['round_to' => 4])['packs']);
        self::assertSame([13, false], [self::math(13, ['round_to' => 1])['packs'], self::math(13, ['round_to' => 1])['round_applied']]);
        $in = ['rate_e4' => 100_000, 'factor_e2' => 100, 'lead' => 2, 'review' => 7, 'safety' => 5, 'min_stock' => null, 'max_stock' => null, 'available' => 127, 'on_order' => 0,
            'in_drafts' => 0, 'upp' => 1, 'moq' => 1, 'mult' => 1, 'rounding' => 'up', 'never' => false, 'pack_price_e4' => null];
        self::assertSame([13, false], [ReorderMath::line($in)['packs'], ReorderMath::line($in)['round_applied']]);
    }

    /** A pack, a smallest order, steps, or the product's own smallest or largest stock: today's amount, untouched. */
    public function testAnythingThatSaysOtherwiseKeepsTheExactAmount(): void
    {
        foreach ([['upp' => 6], ['moq' => 2], ['mult' => 4], ['min_stock' => 10], ['min_stock' => 0], ['max_stock' => 139], ['upp' => 6, 'rounding' => 'nearest']] as $over) {
            $five = self::math(13, $over);
            $one = self::math(13, ['round_to' => 1] + $over);
            self::assertSame($one, $five, json_encode($over, JSON_THROW_ON_ERROR));
            self::assertFalse($five['round_applied']);
        }
    }

    public function testTheListOrderIsUrgentThenSalesADayThenDaysLeft(): void
    {
        $row = static fn (int $id, bool $urgent, int $d, ?int $cover, ?int $value = 0): array => ['sku_id' => $id, 'urgent' => $urgent, 'd_e6' => $d, 'cover_now_e1' => $cover, 'value_e4' => $value];
        $rows = [$row(1, false, 9_000_000, 80, 100), $row(2, true, 1_000_000, 0, 900_000), $row(3, false, 0, null, 900), $row(4, true, 7_000_000, 30, null), $row(5, true, 7_000_000, -10, null),
            $row(6, false, 0, null), $row(7, true, 7_000_000, 30, 999_999), $row(8, false, 200_000, -50)];
        usort($rows, ReorderMath::compare(...));
        self::assertSame([5, 4, 7, 2, 1, 8, 3, 6], array_column($rows, 'sku_id'),
            'urgent first, the fastest seller first, then the fewest days left, then the item; the cost has no say; no sales last');
    }

    /** @param array<string, mixed> $over @return array<string, mixed> a stored line, 1 a day, 13 short */
    private static function line(array $over = []): array
    {
        $in = ['rate_e4' => 10_000, 'factor_e2' => 100, 'lead' => 2, 'review' => 7, 'safety' => 5, 'min_stock' => null, 'max_stock' => null, 'available' => 1, 'on_order' => 0, 'in_drafts' => 0,
            'upp' => 1, 'moq' => 1, 'mult' => 1, 'rounding' => 'up', 'round_to' => 5];
        $l = $over + $in;
        return ReorderMath::line($l + ['never' => false, 'pack_price_e4' => null]) + $l + ['sku_id' => 7, 'never' => null, 'pack_price' => null, 'rate_raw_30_e4' => 0, 'stock_source' => 'cw',
            'flags' => [], 'purchase_unit' => 'each', 'no_supplier' => false, 'demand_detail' => ['listings' => []]];
    }

    /** A line bought for other days uses the step the line was stored with, never the setting; a line stored before this has none: exact. */
    public function testALineWorkedOutAgainKeepsItsStep(): void
    {
        $two = ReorderList::forDays(self::line(), 14);
        self::assertSame([20, 20, false], [$two['need'], $two['packs'], $two['round_applied']]);
        $two = ReorderList::forDays(self::line(['round_to' => 10]), 16);
        self::assertSame([22, 20, true, 10], [$two['need'], $two['packs'], $two['round_applied'], $two['round_to']]);
        $old = self::line();
        unset($old['round_to']);
        self::assertSame([22, 22], [ReorderList::forDays($old, 16)['need'], ReorderList::forDays($old, 16)['packs']]);
        self::assertSame('round_to', array_slice(ReorderLines::INPUTS, -1)[0]);
        self::assertSame(5, array_slice(ReorderLines::inputs(self::line()), -1)[0]);
        self::assertSame(5, array_slice(ReorderLines::inputs(self::line(['upp' => 6])), -1)[0], 'the setting, also where it does not apply (E4)');
        self::assertNull(array_slice(ReorderLines::inputs($old), -1)[0]);
    }

    public function testTheWhyAndTheMathsSayIt(): void
    {
        $why = static fn (array $l): string => implode(' ', ReorderWhy::sentences($l));
        self::assertStringContainsString('So buy 13 → 15 single items (rounded to the nearest 5).', $why(self::line()));
        self::assertStringContainsString('Need 13 → 15 units (nearest 5, at least 5).', Explain::supply(self::line()));
        self::assertStringContainsString('So buy 1 → 5 single items (never fewer than 5).', $why(self::line(['available' => 13])));
        self::assertStringContainsString('Need 1 → 5 units (nearest 5, at least 5).', Explain::supply(self::line(['available' => 13])));
        self::assertStringContainsString('So buy 10 → 10 single items.', $why(self::line(['available' => 4])), 'already a five: nothing to say');
        self::assertStringContainsString('Need 10 → 10 units.', Explain::supply(self::line(['available' => 4])));
        self::assertStringContainsString('So buy 13 → 3 packs of 6 = 18.', $why(self::line(['upp' => 6])));
    }

    public function testTheSettingHasItsRangeAndItsWords(): void
    {
        self::assertSame(['min' => 1, 'max' => 100, 'required' => true], Settings::RULES['reorder.round_to']);
        self::assertSame('Suggest single items in steps of', Words::SETTING['reorder.round_to']);
        self::assertStringContainsString('1: exact amounts', Words::SETTING_HELP['reorder.round_to']);
        self::assertSame('Reorder', Words::settingTopic('reorder.round_to'));
    }
}
