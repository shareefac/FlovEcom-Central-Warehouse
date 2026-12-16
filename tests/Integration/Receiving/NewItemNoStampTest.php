<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Receiving;

use CW\Items\HandMade;

/**
 * CW-1272 (docs/decisions.md I180, I182): Goods In no longer asks the duty stamp of a brand-new item. ReceiptPlan treats an item whose card
 * does not say "duty-liable" as duty-liable (I119: stamp_required, duty_unknown); a new item is made with "Vaping duty applies: No", so its
 * line needs no stamp and says nothing about the duty. An older item without a card is asked as before.
 */
final class NewItemNoStampTest extends ReceivingTestCase
{
    public function testABrandNewItemIsReceivedWithoutTheDutyStampQuestion(): void
    {
        ['desk' => $desk, 'supplier' => $s] = $this->people();
        $made = (new HandMade(self::$db))->create($this->staffUser('stock_controller'), ['card' => ['name' => 'Velo Freeze X-Strong 20 pouches']]);
        $old = self::makeSku('Older item with no card');
        $d = $this->receipt($desk, (int) $s['id'], [['sku_id' => $made['sku_id'], 'packs' => 2], ['sku_id' => $old, 'packs' => 1]]);
        $plan = $this->grns->plan($d->id);
        $lines = array_column(array_values($plan['lines']), null, 'sku_id');
        self::assertSame([false, false], [$lines[$made['sku_id']]['stamp_required'], $lines[$made['sku_id']]['duty_unknown']], 'the new item: no stamp asked');
        self::assertSame([true, true], [$lines[$old]['stamp_required'], $lines[$old]['duty_unknown']], 'an older item without a card: asked as before (I119)');
        $warnings = implode(' ', $plan['warnings']);
        self::assertStringNotContainsString("({$made['code']}): no item card says", $warnings);
        self::assertStringNotContainsString("({$made['code']}): its item card does not say", $warnings);
        self::assertStringContainsString('no item card says whether it is duty-liable, so it is treated as duty-liable', $warnings);
    }
}
