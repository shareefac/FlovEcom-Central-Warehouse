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

    /**
     * The lead's decision (16 Dec 2026) on Products > Add item: the duty answer starts at "No" (the owner's default), so the form shows what
     * the item gets; "Not known yet" is sent as a real answer and leaves the new item's duty not known; "Yes" is saved as yes.
     */
    public function testTheAddItemFormStartsWithDutyNoAndKeepsNotKnownYetWhenChosen(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get('/ui/items/new');
        self::assertSame(200, $page->status, $page->describe());
        self::assertSame('no', $page->form('/ui/items/new', true)['c_duty_liable'] ?? null, 'the duty answer starts at "No"');
        $xp = new \DOMXPath($page->dom());
        self::assertSame(['yes', 'no', 'unknown'], array_map(static fn (\DOMElement $i): string => $i->getAttribute('value'),
            iterator_to_array($xp->query('//input[@name="c_duty_liable"]'), false)), '"Not known yet" sends a value of its own');
        self::assertSame(0, $xp->query('//details[@id="new-legal" and @open]')->length, 'the legal fold stays shut: "No" is the default, not something typed');
        $made = [];
        // (the single-use answer's "Not known yet" has the value "", which the test client sends as "on": a browser sends "")
        foreach (['untouched' => [], 'not known' => ['c_duty_liable' => 'unknown'], 'yes' => ['c_duty_liable' => 'yes']] as $what => $over) {
            $r = $web->post('/ui/items/new', ['name' => "Velo pouches {$what}", 'c_single_use' => ''] + $over + $web->get('/ui/items/new')->form('/ui/items/new', true));
            self::assertSame(303, $r->status, "{$what}: " . $r->describe());
            $made[$what] = (int) self::$db->value('SELECT id FROM sku WHERE name = ?', ["Velo pouches {$what}"]);
        }
        $card = static fn (int $sku): array => array_values(self::$db->one('SELECT version, duty_liable FROM item_card WHERE sku_id = ?', [$sku]));
        self::assertSame([1, 0], $card($made['untouched']), 'nothing touched: the default "No", nothing saved on top of it');
        self::assertSame([2, null], $card($made['not known']), '"Not known yet" chosen: saved over the default');
        self::assertSame([2, 1], $card($made['yes']));
        $text = $web->get('/ui/items/' . $made['not known'])->text();
        self::assertStringContainsString(Words::CARD_FIELD['duty_liable'] . ' ' . Words::CARD['not_known'], $text);
        self::assertStringContainsString(Words::CARD['h_new_item'], $text, 'the history: the default, then the person\'s answer');

        // A refused form comes back with "Not known yet" still chosen, and the legal fold open with it.
        $r = $web->post('/ui/items/new', ['name' => 'Velo pouches refused', 'c_single_use' => '', 'c_duty_liable' => 'unknown', 'c_liquid_ml' => 'nine']
            + $web->get('/ui/items/new')->form('/ui/items/new', true));
        self::assertSame(422, $r->status, $r->describe());
        self::assertSame(1, (new \DOMXPath($r->dom()))->query('//details[@id="new-legal" and @open]//input[@name="c_duty_liable" and @value="unknown" and @checked]')->length);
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
