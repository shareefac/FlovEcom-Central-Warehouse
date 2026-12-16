<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Mapping\StoreChoices;
use CW\Tests\Support\KernelUiTestCase;
use CW\Ui\Words;

/**
 * CW-1272 (docs/decisions.md I180, I182) through the real /ui kernel: a brand-new item's page shows its product card with "Vaping duty
 * applies: no", not "No card yet"; who made it is a person's name, or "CW" for the store-choice job (never its code); the card's history
 * says it is the owner's default for a new product; the card form no longer says nothing is ever filled in by itself.
 */
final class NewItemDutyScreensTest extends KernelUiTestCase
{
    private function variant(Caller $site, string $id, string $title): int
    {
        $lid = $this->listing($site, $id, null);
        self::$db->exec("INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, ?, ?, 'Velo', '[]')", [$lid, $title, $title]);
        return $lid;
    }

    /** "Last changed by <who>" as the card's state line says it. */
    private static function changedBy(string $who): string
    {
        return strstr(Words::CARD['unconfirmed'], '%s', true) . $who . ' on ';
    }

    public function testANewItemsPageShowsItsCardWithDutyNoAndWhoMadeItInWords(): void
    {
        $shop = $this->site('vapeandgo');
        $lid = $this->variant($shop, '8001', 'Velo Freeze Max Nicotine Pouches');
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '8001', 'choice' => 'new', 'pack_of' => null, 'units' => null, 'staff' => ['id' => '17', 'name' => 'Aswin'],
            'chosen_at' => '2026-12-16T10:42:00Z']]);
        $svc->run(true);
        $byJob = (int) $this->link($lid)['sku_id'];
        self::assertGreaterThan(0, $byJob);

        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get("/ui/items/{$byJob}");
        self::assertSame(200, $page->status, $page->describe());
        $text = $page->text();
        self::assertStringNotContainsString(Words::CARD['none'], $text, 'not "nothing filled in": the card is there');
        self::assertStringContainsString(Words::CARD_FIELD['duty_liable'] . ' no', $text);
        self::assertStringContainsString(Words::ITEM_PAGE['card'] . ' ' . Words::CARD_STATE['unconfirmed'], $text, 'a card nobody confirmed yet');
        self::assertStringContainsString(self::changedBy(Words::CARD['by_cw']), $text);
        self::assertStringContainsString(Words::CARD['h_new_item'], $text, 'the history says it is the owner\'s default');
        self::assertStringNotContainsString('system:', $text, 'never the job\'s code');

        // A mapper's new item: the mapper's name.
        $mapper = $this->uiUser('mapper');
        $other = $this->variant($this->site('alt', 'live'), '8002', 'Velo Ruby Berry Nicotine Pouches');
        $made = $this->decide(Caller::staff($mapper['id']), 'new_item', $other);
        $name = (string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$mapper['id']]);
        $text = $web->get("/ui/items/{$made['sku_id']}")->text();
        self::assertStringContainsString(self::changedBy($name), $text);
        self::assertStringContainsString(Words::CARD['h_new_item'], $text);

        // The card form: a new product's duty is the one thing filled in by itself, and the form says so.
        $form = $web->get("/ui/items/{$byJob}/card");
        self::assertSame(200, $form->status, $form->describe());
        self::assertStringContainsString(Words::CARD['form_intro'], $form->text());
    }
}
