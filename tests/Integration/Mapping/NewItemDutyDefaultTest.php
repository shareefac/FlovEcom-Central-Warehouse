<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Mapping;

use CW\Caller;
use CW\Catalogue\CatalogueInvariants;
use CW\Catalogue\ItemCards;
use CW\Catalogue\ItemCompliance;
use CW\Db;
use CW\Items\HandMade;
use CW\Mapping\StoreChoices;
use CW\Tests\Support\MappingTestCase;

/**
 * CW-1272 (docs/decisions.md I180-I182; the owner, 16 Dec 2026, "Yes, by default"): every path that makes an item makes its product card in
 * the same transaction, "Vaping duty applies: No" and nothing else (not confirmed), version 1, with one history row and one audit row; the
 * one making it needs no catalogue.edit (a mapper, the store-choice job); a card that exists is never overwritten; a making rolled back
 * leaves neither the item nor its card; Goods In then asks no duty stamp for the new item. The invariants (IC1, IC2 with the rest) are
 * checked after every test (StockTestCase).
 */
final class NewItemDutyDefaultTest extends MappingTestCase
{
    /** A website variant nobody decided, with the profile a new item takes its name from. */
    private function variant(Caller $site, string $id, string $title): int
    {
        $lid = $this->listing($site, $id, null);
        self::$db->exec("INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, ?, ?, 'Velo', '[]')", [$lid, $title, $title]);
        return $lid;
    }

    /** @return array{cards: int, history: int, audits: int, skus: int} */
    private static function counts(): array
    {
        return ['cards' => (int) self::$db->value('SELECT COUNT(*) FROM item_card'), 'history' => (int) self::$db->value('SELECT COUNT(*) FROM item_card_change'),
            'audits' => (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'item_card.change'"), 'skus' => (int) self::$db->value('SELECT COUNT(*) FROM sku')];
    }

    /** The new-item card of $sku as $by wrote it: duty "no", every other field empty, not confirmed, one history row, one audit row. */
    private static function assertDefaultCard(int $sku, Caller $by): void
    {
        $c = self::$db->one('SELECT * FROM item_card WHERE sku_id = ?', [$sku]);
        self::assertNotNull($c, "item {$sku} was made without its product card");
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        self::assertSame([1, 0, 0, $by->staffUserId, $by->actor], [(int) $c['version'], $int($c['duty_liable']), (int) $c['discontinued'], $int($c['updated_by']), $c['updated_actor']]);
        foreach (['product_type', 'liquid_ml', 'nicotine_mg', 'single_use', 'ecid', 'manufacturer', 'brand', 'flavour', 'flavour_status', 'confirmed_by', 'confirmed_actor',
            'confirmed_at', 'confirmed_breaches', 'first_confirmed_at'] as $k) {
            self::assertNull($c[$k], "{$k} stays empty: only the duty is the owner's default");
        }
        $change = ['duty_liable' => ['before' => null, 'after' => 0]];
        $detail = ['default' => ItemCards::NEW_ITEM_DEFAULT];
        $h = self::$db->all('SELECT version, kind, CAST(changes AS CHAR) AS changes, CAST(card AS CHAR) AS card, CAST(detail AS CHAR) AS detail, staff_user_id, actor '
            . 'FROM item_card_change WHERE sku_id = ?', [$sku]);
        self::assertCount(1, $h, 'one history row');
        self::assertSame([1, 'change', $by->staffUserId, $by->actor], [(int) $h[0]['version'], $h[0]['kind'], $int($h[0]['staff_user_id']), $h[0]['actor']]);
        self::assertEquals([$change, $detail], [json_decode((string) $h[0]['changes'], true), json_decode((string) $h[0]['detail'], true)]);
        self::assertEquals(ItemCards::snapshot(ItemCards::fromRow($c)), json_decode((string) $h[0]['card'], true), 'the history holds the card as stored (IC2)');
        $a = self::$db->all("SELECT actor, staff_user_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'item_card.change' AND entity_type = 'item_card' "
            . 'AND entity_id = ?', [(string) $sku]);
        self::assertCount(1, $a, 'one audit row');
        self::assertSame([$by->actor, $by->staffUserId], [$a[0]['actor'], $int($a[0]['staff_user_id'])]);
        self::assertEquals(['kind' => 'change', 'version' => 1, 'changes' => $change, 'unconfirmed' => false, 'detail' => $detail], json_decode((string) $a[0]['detail'], true));
        // What Goods In reads for the item (ReceiptPlan: ItemCompliance::receiving): the duty is answered, so no stamp is asked.
        $r = (new ItemCompliance(self::$db))->receiving([$sku])[$sku];
        self::assertSame([false, false, [], []], [$r['stamp_required'], $r['duty_unknown'], $r['blocked'], $r['warnings']]);
        self::assertSame([], CatalogueInvariants::check(self::$db));
    }

    public function testAMappersNewItemGetsTheCardThoughTheMapperMayNotChangeCards(): void
    {
        $vpg = $this->site('alt', 'live');
        $mapper = $this->staffUser('mapper');
        self::refused(403, 'role_not_allowed', fn () => ItemCards::editor(self::$db, $mapper));
        $lid = $this->variant($vpg, '7001', 'Velo Freeze Max Nicotine Pouches');
        $before = self::counts();

        $r = $this->decide($mapper, 'new_item', $lid);
        self::assertSame(['applied', 'mapped'], [$r['state'], $r['status']]);
        self::assertDefaultCard($r['sku_id'], $mapper);
        self::assertSame(['cards' => $before['cards'] + 1, 'history' => $before['history'] + 1, 'audits' => $before['audits'] + 1, 'skus' => $before['skus'] + 1], self::counts());
        // The mapper still cannot change a card by hand: only the making writes it.
        self::refused(403, 'role_not_allowed', fn () => (new ItemCards(self::$db))->save($mapper, $r['sku_id'], 1, ['duty_liable' => 'yes']));
    }

    public function testAnApprovedNewItemAndASplitToANewItemGetTheCardWhenTheyAreMade(): void
    {
        $vpg = $this->site('alt', 'live');
        [$mapper, $lead, $lead2] = [$this->staffUser('mapper'), $this->staffUser('mapping_lead'), $this->staffUser('mapping_lead')];
        $lid = $this->variant($vpg, '7002', 'Oxva Xlim Pods 0.6 ohm (Pack of 3)');
        $p = $this->decide($mapper, 'new_item', $lid, ['units_per_item' => 3]);
        self::assertSame('pending_second', $p['state']);
        self::assertSame(0, self::counts()['cards'], 'a decision that waits makes no item and no card');
        $ok = $this->ds->approve($lead, $p['decision_id']);
        self::assertDefaultCard($ok['sku_id'], $lead);

        // A split back to a new item (M33) makes an item too.
        $keep = $this->item('legacy', 0, 'Voopoo Argus Pod 0.7 ohm');
        $gone = $this->item('legacy', 0, 'Voopoo Argus Replacement Pod 0.7ohm');
        $this->listing($vpg, '7003', $keep);
        $lg = $this->listing($vpg, '7004', $gone);
        self::$db->exec("INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, 'Voopoo Argus Pod', '0.7ohm', 'Voopoo', '[]')", [$lg]);
        $this->decide($lead2, 'merge_skus', $lg, ['sku_id' => $keep, 'merge_from_sku_id' => $gone]);
        $n = $this->decide($lead2, 'split', $lg, ['split_to' => 'new', 'card' => ['name' => 'Voopoo Argus Pod 0.7ohm (own)']]);
        self::assertSame('applied', $n['state']);
        self::assertNotContains($n['sku_id'], [$keep, $gone]);
        self::assertDefaultCard($n['sku_id'], $lead2);
        self::assertNull(self::$db->value('SELECT sku_id FROM item_card WHERE sku_id IN (?, ?)', [$keep, $gone]), 'the items that were there keep no card');
    }

    public function testTheStoreChoiceJobsNewItemGetsTheCardWithNoPersonBehindIt(): void
    {
        $shop = $this->site('vapeandgo');
        $lid = $this->variant($shop, '7005', 'Hayati Pro Max Zero Nicotine Blue Razz');
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '7005', 'choice' => 'new', 'pack_of' => null, 'units' => null, 'staff' => ['id' => '17', 'name' => 'Aswin'],
            'chosen_at' => '2026-12-16T10:42:00Z']]);
        $svc->run(true);
        $sku = $this->link($lid)['sku_id'];
        self::assertNotNull($sku, 'the job made the item');
        self::assertDefaultCard((int) $sku, Caller::system(StoreChoices::JOB));
    }

    public function testTheSeedMintGetsTheCard(): void
    {
        $vpg = $this->site('vapeandgo', 'live');
        $lead = $this->staffUser('mapping_lead');
        $lid = $this->variant($vpg, '7006', 'Velo Ruby Berry');
        $r = $this->ds->mintAndLink($lead, $lid, $this->version($lid), ['name' => 'Velo Ruby Berry'], 'seed-cw1272');
        self::assertSame('vpg_mint', self::$db->value('SELECT origin FROM sku WHERE id = ?', [$r['sku_id']]));
        self::assertDefaultCard($r['sku_id'], $lead);
    }

    public function testAnItemMadeByHandGetsTheCardAndWhatThePersonTypesIsSavedOnTopOfIt(): void
    {
        $hand = new HandMade(self::$db, $this->ds);
        $sc = $this->staffUser('stock_controller');
        // Products > Add item with only a name (and the purchase order's "+ Add new item", which sends no card): the default card.
        $bare = $hand->create($sc, ['card' => ['name' => 'Velo Polar Mint']]);
        self::assertDefaultCard($bare['sku_id'], $sc);
        // The Add item form as it comes when nothing on the card is filled in (duty "not known", discontinued "no"): the card keeps the default.
        $form = $hand->create($sc, ['card' => ['name' => 'Velo Cool Mint'], 'item_card' => ['product_type' => '', 'duty_liable' => '', 'discontinued' => 'no']]);
        self::assertDefaultCard($form['sku_id'], $sc);
        // A duty typed there replaces the default; another field typed keeps it. The person's save is the card's second version.
        $yes = $hand->create($sc, ['card' => ['name' => 'Elux Legend 10ml Cola 20mg'], 'item_card' => ['product_type' => 'nic salt', 'liquid_ml' => '10',
            'nicotine_mg' => '20', 'duty_liable' => 'yes', 'discontinued' => 'no']]);
        $coil = $hand->create($sc, ['card' => ['name' => 'Voopoo PnP coil 0.3'], 'item_card' => ['product_type' => 'coil', 'duty_liable' => '']]);
        foreach ([[$yes['sku_id'], 1, 'nic_salt'], [$coil['sku_id'], 0, 'coil']] as [$sku, $duty, $type]) {
            $c = self::$db->one('SELECT version, duty_liable, product_type, confirmed_at FROM item_card WHERE sku_id = ?', [$sku]);
            // The duty as stored, NULL told apart from 0 (the review of 277e70a3, L5): another field typed never empties the default.
            self::assertSame([2, $duty, $type, null], [$c['version'], $c['duty_liable'], $c['product_type'], $c['confirmed_at']]);
            self::assertSame($duty, json_decode((string) self::$db->value('SELECT CAST(card AS CHAR) FROM item_card_change WHERE sku_id = ? AND version = 2', [$sku]), true)
                ['duty_liable'], 'the history snapshot says the same');
            self::assertSame([[1, 'change'], [2, 'change']], array_map(static fn (array $h): array => [(int) $h['version'], $h['kind']],
                self::$db->all('SELECT version, kind FROM item_card_change WHERE sku_id = ? ORDER BY version', [$sku])));
        }
        self::assertSame([], CatalogueInvariants::check(self::$db));
    }

    /**
     * The lead's decision (16 Dec 2026): on Add item, "Not known yet" is a real answer (HandMade::DUTY_NOT_KNOWN), saved over the new item's
     * "No" as not known, so Goods In checks its stamp as the person asked; a caller that sends no duty keeps the default.
     */
    public function testDutyNotKnownChosenWhenMakingAnItemByHandIsSavedOverTheDefault(): void
    {
        $hand = new HandMade(self::$db, $this->ds);
        $sc = $this->staffUser('stock_controller');
        $r = $hand->create($sc, ['card' => ['name' => 'Oxva Origin pod 0.8'], 'item_card' => ['duty_liable' => HandMade::DUTY_NOT_KNOWN, 'discontinued' => 'no']]);
        $c = self::$db->one('SELECT version, duty_liable, confirmed_at FROM item_card WHERE sku_id = ?', [$r['sku_id']]);
        self::assertSame([2, null, null], [(int) $c['version'], $c['duty_liable'], $c['confirmed_at']]);
        $h = self::$db->all('SELECT version, kind, CAST(changes AS CHAR) AS changes, CAST(detail AS CHAR) AS detail, staff_user_id FROM item_card_change WHERE sku_id = ? '
            . 'ORDER BY version', [$r['sku_id']]);
        self::assertSame([[1, 'change', $sc->staffUserId], [2, 'change', $sc->staffUserId]], array_map(static fn (array $x): array => [(int) $x['version'], $x['kind'],
            (int) $x['staff_user_id']], $h));
        self::assertEquals(['default' => ItemCards::NEW_ITEM_DEFAULT], json_decode((string) $h[0]['detail'], true), 'the default first');
        self::assertEquals(['duty_liable' => ['before' => 0, 'after' => null]], json_decode((string) $h[1]['changes'], true), 'then the person\'s answer');
        // Two audit rows (the review of 277e70a3, L6): the default (null -> 0, version 1), then the person's answer (0 -> null, version 2).
        $audits = self::$db->all("SELECT actor, staff_user_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'item_card.change' AND entity_type = 'item_card' "
            . 'AND entity_id = ? ORDER BY id', [(string) $r['sku_id']]);
        self::assertSame([[$sc->actor, $sc->staffUserId], [$sc->actor, $sc->staffUserId]], array_map(static fn (array $a): array => [$a['actor'], $a['staff_user_id']], $audits));
        $details = array_map(static fn (array $a): array => json_decode((string) $a['detail'], true), $audits);
        self::assertSame([1, 2], array_column($details, 'version'));
        self::assertEquals([['duty_liable' => ['before' => null, 'after' => 0]], ['duty_liable' => ['before' => 0, 'after' => null]]], array_column($details, 'changes'));
        self::assertSame(0, $details[1]['changes']['duty_liable']['before']);
        self::assertNull($details[1]['changes']['duty_liable']['after']);
        $rcv = (new ItemCompliance(self::$db))->receiving([$r['sku_id']])[$r['sku_id']];
        self::assertSame([true, true], [$rcv['stamp_required'], $rcv['duty_unknown']], 'Goods In checks the stamp, as the person asked');
        // A caller that sends no duty (empty, or none: the purchase order's "+ Add new item"): the default stays.
        $none = $hand->create($sc, ['card' => ['name' => 'Oxva Origin pod 1.0'], 'item_card' => ['duty_liable' => '']]);
        self::assertDefaultCard($none['sku_id'], $sc);
        // Any other word is refused, and nothing is made.
        $skus = self::counts()['skus'];
        self::refused(422, 'card_invalid', fn () => $hand->create($sc, ['card' => ['name' => 'Oxva Origin pod 1.2'], 'item_card' => ['duty_liable' => 'perhaps']]));
        self::assertSame($skus, self::counts()['skus']);
    }

    public function testACardThatExistsIsNeverOverwrittenAndTheDefaultIsWrittenOnlyWithTheItem(): void
    {
        $mapper = $this->staffUser('mapper');
        $sku = $this->item('legacy', 0, 'Has its card');
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, 0, ['product_type' => 'e liquid', 'liquid_ml' => '10', 'duty_liable' => 'yes']);
        $card = self::$db->one('SELECT * FROM item_card WHERE sku_id = ?', [$sku]);
        $before = self::counts();
        self::assertNull(self::$db->transaction(static fn (Db $db): ?int => ItemCards::newItemDefault($db, $mapper, $sku)), 'a card there: nothing written');
        self::assertSame($card, self::$db->one('SELECT * FROM item_card WHERE sku_id = ?', [$sku]));
        self::assertSame($before, self::counts());
        // Outside the transaction that makes the item it refuses (a programming error, never a person's).
        try {
            ItemCards::newItemDefault(self::$db, $mapper, $this->item('legacy', 0, 'No transaction'));
            self::fail('newItemDefault() outside a transaction must refuse');
        } catch (\LogicException) {
        }
        self::assertSame($before['cards'], self::counts()['cards']);
    }

    public function testAMakingRolledBackLeavesNeitherTheItemNorItsCard(): void
    {
        $vpg = $this->site('alt', 'live');
        $mapper = $this->staffUser('mapper');
        $lid = $this->variant($vpg, '7007', 'Velo Crispy Peppermint');
        $before = self::counts();
        try {
            self::$db->transaction(function () use ($mapper, $lid, $before): void {
                $this->decide($mapper, 'new_item', $lid);
                self::assertSame($before['cards'] + 1, self::counts()['cards'], 'inside the transaction the card is there');
                throw new \RuntimeException('roll it back');
            });
            self::fail('the transaction must end in the exception');
        } catch (\RuntimeException $e) {
            self::assertSame('roll it back', $e->getMessage());
        }
        self::assertSame($before, self::counts(), 'neither the item, nor its card, history or audit');
        self::assertSame(['sku_id' => null, 'status' => 'unmapped'], array_intersect_key($this->link($lid), ['sku_id' => 1, 'status' => 1]));

        // A making refused after the mint (a card typed on Add item that does not hold together): nothing is kept either.
        $hand = new HandMade(self::$db, $this->ds);
        self::refused(422, 'card_invalid', fn () => $hand->create($this->staffUser('stock_controller'), ['card' => ['name' => 'Single use thing'],
            'item_card' => ['product_type' => 'single use']]));
        self::assertSame($before, self::counts());
    }
}
