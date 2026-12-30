<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Mapping;

use CW\Caller;
use CW\Mapping\StoreChoices;
use CW\Tests\Support\MappingTestCase;
use CW\Tests\Support\TestDb;

/**
 * A store's choice at Add product (docs/decisions.md SC1-SC12; tracker CW-217): taken from the store once (receive), followed once the
 * variant has arrived (a new item, a pack's link, not stock) as system:store_choice with the store's staff member in the decision, never
 * on a variant someone decided, never making a second item of a barcode or a name the warehouse has: those wait for a person, whose
 * answer goes through DecisionService as that person.
 */
final class StoreChoicesTest extends MappingTestCase
{
    private Caller $shop;
    /** @var array<string, string> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->site('vapeandgo');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
        }
        parent::tearDown();
    }

    private function setting(string $key, string $json): void
    {
        $this->saved[$key] ??= (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
    }

    private function svc(): StoreChoices
    {
        return new StoreChoices(self::$db, $this->ds);
    }

    /** A variant as the store pushes it: its unmapped listing and its profile. @param list<string> $barcodes */
    private function variant(string $id, string $title, array $barcodes = [], ?Caller $site = null): int
    {
        $lid = $this->listing($site ?? $this->shop, $id, null);
        self::$db->exec('INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, ?, ?, ?, ?)',
            [$lid, 'Elux Legend Nic Salt E-Liquid 10ml', $title, 'Elux Legend', json_encode($barcodes)]);
        return $lid;
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private static function choice(string $variant, string $choice = 'new', array $over = []): array
    {
        return $over + ['variant_id' => $variant, 'choice' => $choice, 'pack_of' => null, 'units' => null, 'staff' => ['id' => '17', 'name' => 'Aswin'],
            'chosen_at' => '2026-11-03T10:42:00Z'];
    }

    /** @return array<string, mixed> */
    private function row(string $variant): array
    {
        $r = self::$db->one('SELECT CAST(state AS CHAR) AS state, outcome, CAST(detail AS CHAR) AS detail, listing_id, decision_id, settled_by FROM store_choice '
            . 'WHERE channel_id = ? AND external_variant_id = ?', [$this->shop->channelId, $variant]);
        self::assertNotNull($r, "no choice for {$variant}");
        $r['detail'] = $r['detail'] === null ? [] : json_decode((string) $r['detail'], true);
        return $r;
    }

    private function idOf(string $variant): int
    {
        return (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$this->shop->channelId, $variant]);
    }

    public function testTheStoreSendsEachVariantsFirstChoiceOnceAndAMalformedCallIsRefusedWhole(): void
    {
        $r = $this->svc()->receive($this->shop, [self::choice('1001'), self::choice('1002', 'none'),
            self::choice('1003', 'pack', ['pack_of' => 'CW-000123', 'units' => 10])]);
        self::assertSame(['accepted' => 3, 'ignored' => []], $r);
        $again = $this->svc()->receive($this->shop, [self::choice('1001', 'none'), self::choice('1004')]);
        self::assertSame(['accepted' => 1, 'ignored' => [['variant_id' => '1001', 'why' => 'already_received']]], $again);
        self::assertSame('new', (string) self::$db->value("SELECT CAST(choice AS CHAR) FROM store_choice WHERE external_variant_id = '1001'"), 'the first choice is kept');
        $p = self::$db->one("SELECT pack_of_code, units, staff_ref, staff_name, chosen_at, CAST(state AS CHAR) AS state FROM store_choice WHERE external_variant_id = '1003'");
        self::assertSame(['CW-000123', 10, '17', 'Aswin', '2026-11-03 10:42:00.000000', 'waiting'], [$p['pack_of_code'], (int) $p['units'], $p['staff_ref'], $p['staff_name'],
            $p['chosen_at'], $p['state']]);
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'store_choice.receive'"));

        $before = (int) self::$db->value('SELECT COUNT(*) FROM store_choice');
        foreach ([
            [self::choice('2001', 'pack', ['pack_of' => 'CW-000123'])],                      // a pack says how many
            [self::choice('2002', 'pack', ['pack_of' => 'CW-000123', 'units' => 1])],        // a pack of one is not a pack
            [self::choice('2003', 'new', ['pack_of' => 'CW-000123'])],                       // only a pack names an item
            [self::choice('2004', 'maybe')],
            [self::choice('V-1')],                                                            // the store's variant number is digits
            [self::choice('2005', 'new', ['staff' => ['id' => '17']])],                      // who chose it, by name
            [self::choice('2006', 'new', ['chosen_at' => '3 Nov'])],
            [self::choice('2010', 'new', ['chosen_at' => '2026-02-31T10:00:00Z'])],          // a day that does not exist is not moved to March
            [self::choice('2011', 'new', ['chosen_at' => '9999-12-31T23:59:59-05:00'])],
            [self::choice('2012', 'new', ['chosen_at' => "2026-11-03T10:42:00Z\0"])],
            [self::choice('2013', 'new', ['chosen_at' => '2026-11-03T10:42:00'])],           // a time without its zone
            [self::choice('2007'), self::choice('2007')],
            [self::choice('2008'), self::choice('2009', 'pack', ['pack_of' => 'X', 'units' => 5])], // one bad choice: the whole call is refused
        ] as $i => $bad) {
            self::refused(400, 'bad_request', fn () => $this->svc()->receive($this->shop, $bad));
        }
        self::assertSame($before, (int) self::$db->value('SELECT COUNT(*) FROM store_choice'), 'nothing of a refused call is kept');
        self::refused(403, 'channel_required', fn () => $this->svc()->receive($this->staffUser('mapping_lead'), [self::choice('3001')]));
    }

    public function testANewItemIsMadeFromTheVariantAsTheStoresChoiceWithWhoseChoiceItWas(): void
    {
        $lid = $this->variant('1001', 'Mr Blue Nic Salt E-Liquid by Elux Legend 10ml - 10mg', ['5059000123456']);
        $this->svc()->receive($this->shop, [self::choice('1001'), self::choice('1009')]);
        $dry = $this->svc()->run(false);
        self::assertSame(['made' => 1], $dry['counts']);
        self::assertSame('unmapped', $this->link($lid)['status'], 'a dry run writes nothing');
        self::assertSame('waiting', $this->row('1001')['state']);

        $r = $this->svc()->run(true);
        self::assertSame(1, $r['looked'], 'the variant that has not arrived (1009) waits');
        $link = $this->link($lid);
        self::assertSame(['mapped', 1], [$link['status'], $link['units_per_item']]);
        $sku = self::$db->one('SELECT code, name, origin_listing_id FROM sku WHERE id = ?', [$link['sku_id']]);
        self::assertSame(['Mr Blue Nic Salt E-Liquid by Elux Legend 10ml - 10mg', $lid], [$sku['name'], (int) $sku['origin_listing_id']]);
        $d = self::$db->one("SELECT decided_by, actor, reason, CAST(detail AS CHAR) AS detail FROM match_decision WHERE listing_id = ? AND action = 'new_item'", [$lid]);
        self::assertSame([null, 'system:store_choice'], [$d['decided_by'], $d['actor']]);
        self::assertSame('Aswin (Add product)', (new \CW\Ui\Queries(self::$db))->decisionsOf($lid)[0]['decider']);
        self::assertSame('Chosen at Add product on VAPEANDGO test site by Aswin: a new item.', $d['reason'], 'the store by its name, not its code');
        $who = json_decode((string) $d['detail'], true)['store_choice'];
        self::assertSame(['Aswin', '17', 'vapeandgo', $this->idOf('1001')], [$who['staff_name'], $who['staff_ref'], $who['store'], $who['id']]);
        $row = $this->row('1001');
        self::assertSame(['done', 'made', $sku['code'], $lid], [$row['state'], $row['outcome'], $row['detail']['sku'], (int) $row['listing_id']]);
        self::assertSame('waiting', $this->row('1009')['state']);

        // It arrives later: followed then. Its name is the first one's: it waits for a person instead of making a second item.
        $this->variant('1009', 'Mr Blue Nic Salt E-Liquid by Elux Legend 10ml - 10mg');
        $this->svc()->run(true);
        self::assertSame(['to_check', 'same_name', $sku['code']], [$this->row('1009')['state'], $this->row('1009')['outcome'], $this->row('1009')['detail']['sku']]);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM sku'), 'no second item');
    }

    public function testABarcodeOrANameTheWarehouseHasWaitsForAPersonWhoseAnswerIsTheirOwnDecision(): void
    {
        $item = $this->item('legacy', 0, 'Banana Ice Nic Salt E-Liquid by Elux Legend 10ml - 10mg');
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5059000999999', 1)", [$item]);
        $close = $this->item('legacy', 0, 'Menthol Nic-Salt E Liquid by Elux Legend 10ml (10mg)');
        $byCode = $this->variant('1001', 'Banana Ice / 10mg', ['5059000999999']);
        $byName = $this->variant('1002', 'Menthol Nic Salt E-Liquid by Elux Legend 10ml - 10mg');
        $other = $this->site('electrofag');
        $this->variant('77', 'Something else', ['5059000777777'], $other);
        $byOther = $this->variant('1003', 'Watermelon / 20mg', ['5059000777777']);
        $this->svc()->receive($this->shop, [self::choice('1001'), self::choice('1002'), self::choice('1003')]);
        $this->svc()->run(true);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        self::assertSame(['to_check', 'barcode_on_item', $code, '5059000999999'], [$this->row('1001')['state'], $this->row('1001')['outcome'],
            $this->row('1001')['detail']['sku'], $this->row('1001')['detail']['barcode']]);
        self::assertSame(['to_check', 'close_name', $close], [$this->row('1002')['state'], $this->row('1002')['outcome'], $this->row('1002')['detail']['sku_id']]);
        self::assertSame(['to_check', 'barcode_on_listing', 'electrofag', '77'], [$this->row('1003')['state'], $this->row('1003')['outcome'],
            $this->row('1003')['detail']['store'], $this->row('1003')['detail']['variant']]);
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM sku'), 'nothing was made');
        self::assertSame(3, $this->svc()->openCount());
        $list = $this->svc()->list();
        self::assertSame([$item, $close, null], array_map(static fn (array $r): ?int => $r['found'] === null ? null : (int) $r['found']['id'], $list));

        // A person answers: the same item (a link, one sale one item, as that person), a new item, not stock.
        $lead = $this->staffUser('mapping_lead');
        $r = $this->svc()->answer($lead, $this->idOf('1001'), 'same', $this->version($byCode), null);
        self::assertSame('joined', $r['outcome']);
        self::assertSame([$item, 'mapped', 1], [$this->link($byCode)['sku_id'], $this->link($byCode)['status'], $this->link($byCode)['units_per_item']]);
        self::assertSame($lead->staffUserId, (int) self::$db->value("SELECT decided_by FROM match_decision WHERE listing_id = ? AND action = 'link'", [$byCode]));
        self::assertSame(['done', 'joined', $lead->staffUserId], [$this->row('1001')['state'], $this->row('1001')['outcome'], (int) $this->row('1001')['settled_by']]);
        self::assertSame('made_by_person', $this->svc()->answer($lead, $this->idOf('1002'), 'new', $this->version($byName), null)['outcome']);
        self::assertSame('mapped', $this->link($byName)['status']);
        self::assertSame('not_stock_by_person', $this->svc()->answer($lead, $this->idOf('1003'), 'none', $this->version($byOther), null, 'A page only')['outcome']);
        self::assertSame('landing', $this->link($byOther)['status']);
        self::assertSame(0, $this->svc()->openCount());
        self::refused(409, 'already_settled', fn () => $this->svc()->answer($lead, $this->idOf('1003'), 'new', $this->version($byOther), null));
        self::refused(403, 'staff_required', fn () => $this->svc()->answer(Caller::system('test'), $this->idOf('1003'), 'new', 0, null));
    }

    public function testAPersonsAnswerIsRefusedWhenTheVariantChangedAndAPersonWithoutTheRoleCannotAnswer(): void
    {
        $this->item('legacy', 0, 'Grape Ice / 10mg');
        $lid = $this->variant('1001', 'Grape Ice / 10mg');
        $this->svc()->receive($this->shop, [self::choice('1001')]);
        $this->svc()->run(true);
        self::assertSame('same_name', $this->row('1001')['outcome']);
        $seen = $this->version($lid);
        self::$db->exec('UPDATE channel_listing SET map_version = map_version + 1 WHERE id = ?', [$lid]);
        self::refused(409, 'map_version_conflict', fn () => $this->svc()->answer($this->staffUser('mapping_lead'), $this->idOf('1001'), 'same', $seen, null));
        self::assertSame('to_check', $this->row('1001')['state'], 'the refused answer left the row as it was');
        self::refused(403, 'role_not_allowed', fn () => $this->svc()->answer($this->staffUser('viewer'), $this->idOf('1001'), 'same', $this->version($lid), null));
    }

    public function testAnAnswerNeverMovesAVariantDecidedElsewhere(): void
    {
        $item = $this->item('legacy', 0, 'Peach Ice / 10mg');
        $other = $this->item('legacy', 0, 'Something else 10mg');
        $lid = $this->variant('1001', 'Peach Ice / 10mg');
        $this->svc()->receive($this->shop, [self::choice('1001')]);
        $this->svc()->run(true);
        self::assertSame('same_name', $this->row('1001')['outcome']);
        $lead = $this->staffUser('mapping_lead');
        // Linked on its own page meanwhile; a form naming the version as it is now still moves nothing.
        $this->decide($lead, 'link', $lid, ['sku_id' => $other]);
        self::refused(409, 'decided_elsewhere', fn () => $this->svc()->answer($lead, $this->idOf('1001'), 'same', $this->version($lid), null, null, ''));
        self::assertSame([$other, 'mapped'], [$this->link($lid)['sku_id'], $this->link($lid)['status']]);
        self::assertSame('to_check', $this->row('1001')['state'], 'the job settles it (decided_elsewhere)');
        unset($item);
    }

    public function testAPackLinksToItsItemAndWaitsForAMatchingLeadWhileTheRuleIsOn(): void
    {
        $single = $this->item('legacy', 0, 'Nic Nic 10ml 18mg');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$single]);
        $ten = $this->variant('1001', 'Nic Nic 10 x 10ml 18mg');
        $twenty = $this->variant('1002', 'Nic Nic 20 x 10ml 18mg');
        $this->variant('1003', 'Mystery pack');
        $this->svc()->receive($this->shop, [self::choice('1001', 'pack', ['pack_of' => $code, 'units' => 10]),
            self::choice('1002', 'pack', ['pack_of' => $code, 'units' => 20]), self::choice('1003', 'pack', ['pack_of' => 'CW-999999', 'units' => 5])]);
        $this->setting('approvals.match_multiple', 'true');
        $this->svc()->run(true, 1);
        $pending = self::$db->one("SELECT id, decided_by, actor, CAST(state AS CHAR) AS state, units_per_item FROM match_decision WHERE listing_id = ?", [$ten]);
        self::assertSame([null, 'system:store_choice', 'pending_second', 10], [$pending['decided_by'], $pending['actor'], $pending['state'], (int) $pending['units_per_item']]);
        self::assertSame(['done', 'waiting_second'], [$this->row('1001')['state'], $this->row('1001')['outcome']]);
        self::assertSame('unmapped', $this->link($ten)['status'], 'nothing linked until a matching lead says yes');
        $q = new \CW\Ui\Queries(self::$db);
        self::assertSame(['Aswin (Add product)'], array_column($q->pendingDecisions(), 'decider'), 'the screens name the store\'s staff member');
        // One matching lead approves: the staff member chose it, the lead says yes (two people).
        $this->ds->approve($this->staffUser('mapping_lead'), (int) $pending['id']);
        self::assertSame([$single, 'mapped', 10], [$this->link($ten)['sku_id'], $this->link($ten)['status'], $this->link($ten)['units_per_item']]);

        $this->setting('approvals.match_multiple', 'false');
        $this->svc()->run(true);
        self::assertSame([$single, 'mapped', 20], [$this->link($twenty)['sku_id'], $this->link($twenty)['status'], $this->link($twenty)['units_per_item']]);
        self::assertSame(['done', 'linked', $code, 20], [$this->row('1002')['state'], $this->row('1002')['outcome'], $this->row('1002')['detail']['sku'],
            $this->row('1002')['detail']['units']]);
        self::assertSame(['refused', 'no_such_item'], [$this->row('1003')['state'], $this->row('1003')['outcome']]);
        self::assertSame(1, $this->svc()->openCount(), 'a refused choice waits for a person too');
    }

    public function testAPackOfAnItemJoinedIntoAnotherLinksToTheItemItIsNow(): void
    {
        $kept = $this->item('legacy', 0, 'Kept 10mg');
        $gone = $this->item('legacy', 0, 'Gone 10mg');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $gone]);
        $lid = $this->variant('1001', 'A 5 pack');
        $goneCode = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$gone]);
        $this->setting('approvals.match_multiple', 'false');
        $this->svc()->receive($this->shop, [self::choice('1001', 'pack', ['pack_of' => $goneCode, 'units' => 5])]);
        $this->svc()->run(true);
        self::assertSame($kept, $this->link($lid)['sku_id']);
        self::assertSame($goneCode, $this->row('1001')['detail']['named']);
    }

    public function testNotStockIsTheLandingMarkWithTheStoresChoiceAsWhy(): void
    {
        $lid = $this->variant('1001', 'Elux Legend Nic Salt E-Liquid 10ml');
        $this->propose($lid, "Can't tell");
        $this->svc()->receive($this->shop, [self::choice('1001', 'none')]);
        $this->svc()->run(true);
        self::assertSame('landing', $this->link($lid)['status']);
        $d = self::$db->one("SELECT decided_by, actor, CAST(detail AS CHAR) AS detail FROM match_decision WHERE listing_id = ? AND action = 'landing'", [$lid]);
        $detail = json_decode((string) $d['detail'], true);
        self::assertSame([null, 'system:store_choice', 'store_choice', 'Aswin'], [$d['decided_by'], $d['actor'], $detail['landing']['reason'],
            $detail['store_choice']['staff_name']]);
        self::assertSame(['done', 'not_stock'], [$this->row('1001')['state'], $this->row('1001')['outcome']]);
    }

    public function testAVariantSomeoneDecidedIsNeverTouchedAndOneWithAHistoryWaitsForAPerson(): void
    {
        $item = $this->item('legacy', 0, 'Linked 10mg');
        $linked = $this->variant('1001', 'Linked by hand');
        $this->decide($this->staffUser('mapping_lead'), 'link', $linked, ['sku_id' => $item]);
        $landing = $this->variant('1002', 'A landing page');
        $this->decide($this->staffUser('mapping_lead'), 'landing', $landing);
        $rejected = $this->variant('1003', 'Rejected once');
        $p = $this->propose($rejected, 'Check', $item);
        $this->decide($this->staffUser('mapping_lead'), 'reject', $rejected, ['sku_id' => $item, 'proposal_id' => $p]);
        $suggested = $this->variant('1004', 'Suggested by the check');
        $this->propose($suggested, 'Check', $item);
        $this->svc()->receive($this->shop, [self::choice('1001'), self::choice('1002'), self::choice('1003'), self::choice('1004')]);
        $this->svc()->run(true);
        self::assertSame(['done', 'already_decided'], [$this->row('1001')['state'], $this->row('1001')['outcome']]);
        self::assertSame(['done', 'already_decided', 'landing'], [$this->row('1002')['state'], $this->row('1002')['outcome'], $this->row('1002')['detail']['status']]);
        self::assertSame(['to_check', 'has_history'], [$this->row('1003')['state'], $this->row('1003')['outcome']]);
        self::assertSame(['to_check', 'suggested_match', $item], [$this->row('1004')['state'], $this->row('1004')['outcome'], $this->row('1004')['detail']['sku_id']]);
        self::assertSame([$item, 'mapped'], [$this->link($linked)['sku_id'], $this->link($linked)['status']]);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM sku'), 'nothing was made');

        // The person decides 1004 on its own page: the row leaves the list and the job settles it.
        $open = (int) self::$db->value('SELECT id FROM match_proposal WHERE open_listing_id = ?', [$suggested]);
        $this->decide($this->staffUser('mapping_lead'), 'link', $suggested, ['sku_id' => $item, 'proposal_id' => $open]);
        self::assertSame(1, $this->svc()->openCount(), 'only 1003 now');
        self::assertSame(['decided_elsewhere' => 1], $this->svc()->run(true)['counts']);
        self::assertSame(['done', 'decided_elsewhere'], [$this->row('1004')['state'], $this->row('1004')['outcome']]);
    }

    public function testAConflictAndAPersonsDecisionUnderTheLockStopTheJob(): void
    {
        $item = $this->item('legacy', 0, 'Conflicted 10mg');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        $conflict = $this->variant('1001', 'Two items look like it');
        $this->propose($conflict, 'Conflict');
        $pack = $this->variant('1002', 'A conflicted pack');
        $this->propose($pack, 'Conflict');
        $this->setting('approvals.match_multiple', 'false');
        $this->svc()->receive($this->shop, [self::choice('1001'), self::choice('1002', 'pack', ['pack_of' => $code, 'units' => 5])]);
        $this->svc()->run(true);
        self::assertSame(['to_check', 'conflict'], [$this->row('1001')['state'], $this->row('1001')['outcome']]);
        self::assertSame(['to_check', 'conflict'], [$this->row('1002')['state'], $this->row('1002')['outcome']]);
        self::assertSame(['suggested', 'suggested'], [$this->link($conflict)['status'], $this->link($pack)['status']]);

        // The job's own look found nothing; a person's "not this item" (it moves no version) lands before the decision: refused under the lock.
        $lid = $this->variant('1003', 'Rejected meanwhile');
        $p = $this->propose($lid, 'Check', $item);
        $this->decide($this->staffUser('mapping_lead'), 'reject', $lid, ['sku_id' => $item, 'proposal_id' => $p]);
        $who = ['id' => 9, 'store' => 'vapeandgo', 'staff_ref' => '17', 'staff_name' => 'Aswin', 'chosen_at' => '2026-11-03 10:42:00.000000'];
        $open = self::$db->value('SELECT id FROM match_proposal WHERE open_listing_id = ?', [$lid]);
        self::refused(409, 'has_history', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'new_item', $lid,
            ['store_choice' => $who, 'proposal_id' => $open === null ? null : (int) $open]));
        $c = self::refused(403, 'lead_required', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'new_item', $conflict,
            ['store_choice' => $who, 'proposal_id' => (int) self::$db->value('SELECT id FROM match_proposal WHERE open_listing_id = ?', [$conflict])]));
        self::assertStringContainsString('Conflict', $c->getMessage());
    }

    public function testOnlyTheStoreChoiceJobMakesADecisionWithNoPersonAndOnlyOnAVariantNobodyDecided(): void
    {
        $lid = $this->variant('1001', 'Grape 10mg');
        $who = ['id' => 1, 'store' => 'vapeandgo', 'staff_ref' => '17', 'staff_name' => 'Aswin', 'chosen_at' => '2026-11-03 10:42:00.000000'];
        self::refused(403, 'staff_required', fn () => $this->decide(Caller::system('landing_pages'), 'new_item', $lid));
        self::refused(400, 'bad_request', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'new_item', $lid));
        self::refused(400, 'bad_request', fn () => $this->decide($this->staffUser('mapping_lead'), 'new_item', $lid, ['store_choice' => $who]));
        self::refused(400, 'bad_request', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'new_item', $lid, ['store_choice' => $who + ['extra' => 1]]));
        self::refused(403, 'staff_required', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'ignore', $lid, ['store_choice' => $who]));
        $item = $this->item('legacy', 0, 'Grape 10mg item');
        $this->decide($this->staffUser('mapping_lead'), 'link', $lid, ['sku_id' => $item]);
        self::refused(409, 'not_open', fn () => $this->decide(Caller::system(StoreChoices::JOB), 'new_item', $lid, ['store_choice' => $who]));
        // The database's own rule: a decision with no person is a suggestion, a landing mark, or the store choice job's new item or link.
        try {
            self::$db->exec("INSERT INTO match_decision (listing_id, action, sku_id, units_per_item, decided_by, actor, state, expected_map_version, applied_at) "
                . "VALUES (?, 'link', ?, 1, NULL, 'system:other', 'applied', 0, NOW(6))", [$lid, $item]);
            self::fail('the CHECK lets a decision with no person through');
        } catch (\PDOException $e) {
            self::assertStringContainsString('ck_match_decision_decider', $e->getMessage());
        }
    }

    public function testTheJobLooksAgainUnderTheLockAndNamesTheSuggestionOpenThen(): void
    {
        $lid = $this->variant('1001', 'Strawberry 10mg');
        $this->svc()->receive($this->shop, [self::choice('1001')]);
        $p = $this->propose($lid, "Can't tell", null, [], true, 'first');
        self::assertSame('made', $this->svc()->plan($this->idOf('1001'))['outcome']);
        // Another suggestion replaces the first before the job runs: the job's own look, under the row's lock, names the one open then.
        self::$db->exec("UPDATE match_proposal SET status = 'superseded' WHERE id = ?", [$p]);
        $second = $this->propose($lid, "Can't tell", null, [], true, 'second');
        self::assertSame(['made' => 1], $this->svc()->run(true)['counts']);
        self::assertSame('mapped', $this->link($lid)['status']);
        self::assertSame('decided', (string) self::$db->value('SELECT status FROM match_proposal WHERE id = ?', [$second]));
    }

    public function testTheToolsDryRunWritesNothingAndApplyFollows(): void
    {
        $lid = $this->variant('1001', 'Cola Ice 10mg');
        $this->svc()->receive($this->shop, [self::choice('1001')]);
        $dry = self::tool('apply_store_choices.php', '--list');
        self::assertSame(0, $dry['code'], $dry['err']);
        self::assertStringContainsString('DRY RUN (nothing written) looked=1 made=1', $dry['err'] . $dry['out']);
        self::assertSame('unmapped', $this->link($lid)['status']);
        $one = self::tool('apply_store_choices.php', '--choice=' . $this->idOf('1001'));
        self::assertStringContainsString('"outcome":"made"', $one['err'] . $one['out']);
        $run = self::tool('apply_store_choices.php', '--apply');
        self::assertSame(0, $run['code'], $run['err']);
        self::assertSame('mapped', $this->link($lid)['status']);
        self::assertSame(2, self::tool('apply_store_choices.php', '--choice=1', '--apply')['code'], '--choice is always dry');
    }

    // ------------------------------------------------------------------------------------------
    // Existing item (SX1, SX4) and the same details before a new item (SX6; tracker CW-1138)
    // ------------------------------------------------------------------------------------------

    /** An item with an identity card as the matching fills it. @param array<string, mixed> $card */
    private function carded(string $name, array $card, string $policy = 'legacy', int $onHand = 0): int
    {
        $id = $this->item($policy, $onHand, $name);
        $set = [];
        $vals = [];
        foreach ($card as $k => $v) {
            $set[] = "{$k} = ?";
            $vals[] = $v;
        }
        self::$db->exec('UPDATE sku SET ' . implode(', ', $set) . ' WHERE id = ?', [...$vals, $id]);
        return $id;
    }

    /** The Elux Legend 5mg card of CW-1138 (CW-011468 on production). @return array<string, mixed> */
    private static function legendCard(string $strength = '5.00'): array
    {
        return ['brand' => 'Elux Nic Salt (Legend Salts) E-Liquids', 'flavour' => 'lemon lime', 'strength_mg' => $strength, 'volume_ml' => '10.00',
            'form' => 'nic_salt', 'nic_type' => 'salt', 'line' => 'elux legend'];
    }

    /** A variant as a store pushes it, with its option. @param list<array{name: string, value: string}> $attrs */
    private function storeVariant(string $id, string $product, string $title, string $brand, array $attrs = [], array $barcodes = [], ?Caller $site = null): int
    {
        $lid = $this->listing($site ?? $this->shop, $id, null);
        $items = array_map(static fn (array $a): array => $a + ['is_variable' => 1], $attrs);
        self::$db->exec('INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, attributes, barcodes) VALUES (?, ?, ?, ?, ?, ?)',
            [$lid, $product, $title, $brand, json_encode(['items' => $items]), json_encode($barcodes)]);
        return $lid;
    }

    public function testAnExistingItemIsSentWithItsCwNumberAndNoUnits(): void
    {
        $r = $this->svc()->receive($this->shop, [self::choice('4001', 'existing', ['pack_of' => 'CW-011468'])]);
        self::assertSame(['accepted' => 1, 'ignored' => []], $r);
        $row = self::$db->one("SELECT CAST(choice AS CHAR) AS choice, pack_of_code, units FROM store_choice WHERE external_variant_id = '4001'");
        self::assertSame(['existing', 'CW-011468', null], [$row['choice'], $row['pack_of_code'], $row['units']]);
        $before = (int) self::$db->value('SELECT COUNT(*) FROM store_choice');
        foreach ([
            [self::choice('4002', 'existing')],                                                  // which item
            [self::choice('4003', 'existing', ['pack_of' => 'CW-12'])],                         // a CW number
            [self::choice('4004', 'existing', ['pack_of' => '11468'])],                         // as CW writes it (the store normalises)
            [self::choice('4005', 'existing', ['pack_of' => 'CW-011468', 'units' => 1])],       // one for one: no units
            [self::choice('4006', 'existing', ['pack_of' => 'CW-011468', 'units' => 10])],      // that is a pack
            [self::choice('4007', 'none', ['pack_of' => 'CW-011468'])],
        ] as $bad) {
            self::refused(400, 'bad_request', fn () => $this->svc()->receive($this->shop, $bad));
        }
        self::assertSame($before, (int) self::$db->value('SELECT COUNT(*) FROM store_choice'));
        // the database's own rule (0073): an existing item names its item and no units
        foreach ([
            "INSERT INTO store_choice (channel_id, external_variant_id, choice, staff_ref, staff_name, chosen_at) VALUES (?, '4010', 'existing', '17', 'A', UTC_TIMESTAMP(6))",
            "INSERT INTO store_choice (channel_id, external_variant_id, choice, pack_of_code, units, staff_ref, staff_name, chosen_at) VALUES (?, '4011', 'existing', 'CW-000001', 2, '17', 'A', UTC_TIMESTAMP(6))",
        ] as $sql) {
            try {
                self::$db->exec($sql, [$this->shop->channelId]);
                self::fail('store_choice let through: ' . $sql);
            } catch (\PDOException $e) {
                self::assertStringContainsString('ck_store_choice_pack', $e->getMessage());
            }
        }
    }

    public function testAnExistingItemLinksOneForOneToTheItemItIsNowWithoutLookingFurther(): void
    {
        $item = $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml - 5mg', self::legendCard());
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5061026755072', 1)", [$item]);
        $kept = $this->item('legacy', 0, 'Kept 10mg');
        $gone = $this->item('legacy', 0, 'Gone 10mg');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $gone]);
        $goneCode = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$gone]);
        $legend = $this->storeVariant('13869', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 5mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '5mg']]);
        $joined = $this->variant('4002', 'Something the store named by an old number');
        $unknown = $this->variant('4003', 'A number CW does not have');
        $linked = $this->variant('4004', 'Linked by hand first');
        $this->decide($this->staffUser('mapping_lead'), 'link', $linked, ['sku_id' => $kept]);
        $this->svc()->receive($this->shop, [self::choice('13869', 'existing', ['pack_of' => $code]), self::choice('4002', 'existing', ['pack_of' => $goneCode]),
            self::choice('4003', 'existing', ['pack_of' => 'CW-999999']), self::choice('4004', 'existing', ['pack_of' => $code])]);
        self::assertSame('linked_existing', $this->svc()->plan($this->idOf('13869'))['outcome'], 'a dry run says it');
        $this->svc()->run(true);

        self::assertSame([$item, 'mapped', 1], [$this->link($legend)['sku_id'], $this->link($legend)['status'], $this->link($legend)['units_per_item']]);
        $d = self::$db->one("SELECT decided_by, actor, reason, units_per_item, CAST(state AS CHAR) AS state FROM match_decision WHERE listing_id = ? AND action = 'link'", [$legend]);
        self::assertSame([null, 'system:store_choice', 1, 'applied'], [$d['decided_by'], $d['actor'], (int) $d['units_per_item'], $d['state']]);
        self::assertSame("Chosen at Add product on VAPEANDGO test site by Aswin: the existing item {$code}.", $d['reason']);
        self::assertSame(['done', 'linked_existing', $code], [$this->row('13869')['state'], $this->row('13869')['outcome'], $this->row('13869')['detail']['sku']]);
        self::assertSame([$kept, 'mapped', 1], [$this->link($joined)['sku_id'], $this->link($joined)['status'], $this->link($joined)['units_per_item']]);
        self::assertSame($goneCode, $this->row('4002')['detail']['named'], 'joined: followed to the item it is now');
        self::assertSame(['refused', 'no_such_item', 'CW-999999'], [$this->row('4003')['state'], $this->row('4003')['outcome'], $this->row('4003')['detail']['sku']]);
        self::assertSame('unmapped', $this->link($unknown)['status']);
        self::assertSame(['done', 'already_decided', $kept], [$this->row('4004')['state'], $this->row('4004')['outcome'], $this->link($linked)['sku_id']]);
        self::assertSame(3, (int) self::$db->value('SELECT COUNT(*) FROM sku'), 'nothing was made');
        // The unknown number waits for a person: a new item or not stock (no item was found to join it to).
        self::assertSame(1, $this->svc()->openCount());
        self::refused(409, 'nothing_found', fn () => $this->svc()->answer($this->staffUser('mapping_lead'), $this->idOf('4003'), 'same', $this->version($unknown), null));
        self::assertSame('made_by_person', $this->svc()->answer($this->staffUser('mapping_lead'), $this->idOf('4003'), 'new', $this->version($unknown), null)['outcome']);
    }

    public function testAnExistingItemThatIsProtectedWaitsForAMatchingLead(): void
    {
        $counted = $this->item('strict', 5, 'Counted Grape 10mg');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$counted]);
        $lid = $this->variant('4101', 'Grape 10mg on the store');
        $this->svc()->receive($this->shop, [self::choice('4101', 'existing', ['pack_of' => $code])]);
        $this->svc()->run(true);
        $pending = self::$db->one("SELECT id, decided_by, actor, CAST(state AS CHAR) AS state, units_per_item FROM match_decision WHERE listing_id = ?", [$lid]);
        self::assertSame([null, 'system:store_choice', 'pending_second', 1], [$pending['decided_by'], $pending['actor'], $pending['state'], (int) $pending['units_per_item']]);
        self::assertSame(['done', 'waiting_second'], [$this->row('4101')['state'], $this->row('4101')['outcome']]);
        self::assertSame('unmapped', $this->link($lid)['status'], 'nothing linked until a matching lead says yes');
        $this->ds->approve($this->staffUser('mapping_lead'), (int) $pending['id']);
        self::assertSame([$counted, 'mapped', 1], [$this->link($lid)['sku_id'], $this->link($lid)['status'], $this->link($lid)['units_per_item']]);
    }

    public function testCw1138ANewItemWithTheSameDetailsAsAnItemWaitsForAPersonInsteadOfMakingASecondItem(): void
    {
        // CW-1138 (19 Nov 2026): Vape Big's 5mg, "New item", no barcode; CW had it as CW-011468 under another name, with two barcodes and the
        // other stores' variants on it. The name checks found nothing, so CW made an empty CW-015324. Now the same details stop it.
        $item = $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml - 5mg', self::legendCard(), 'legacy', 12);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5061026755072', 1), (?, '5061026755270', 1)", [$item, $item]);
        $this->listing($this->site('electrofag'), '5183', $item);
        $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml - 10mg', self::legendCard('10.00'));
        $vapebig = $this->site('vapebig');
        $lid = $this->storeVariant('13869', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 5mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '5mg']], [], $vapebig);
        $twenty = $this->storeVariant('13870', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 20mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '20mg']], [], $vapebig);
        $this->svc()->receive($vapebig, [self::choice('13869'), self::choice('13870')]);
        $skus = (int) self::$db->value('SELECT COUNT(*) FROM sku');
        $this->svc()->run(true);

        $row = self::$db->one("SELECT CAST(state AS CHAR) AS state, outcome, CAST(detail AS CHAR) AS detail FROM store_choice WHERE channel_id = ? AND external_variant_id = '13869'",
            [$vapebig->channelId]);
        $detail = json_decode((string) $row['detail'], true);
        self::assertSame(['to_check', 'same_features', $code, $item], [$row['state'], $row['outcome'], $detail['sku'], $detail['sku_id']]);
        self::assertSame('Elux Legend Nic Salt - Lemon & Lime - 10ml - 5mg', $detail['item_name']);
        self::assertSame('unmapped', $this->link($lid)['status']);
        // 20mg: no item has those details, so it is made as before (strength is never "close enough").
        self::assertSame('mapped', $this->link($twenty)['status']);
        self::assertSame($skus + 1, (int) self::$db->value('SELECT COUNT(*) FROM sku'), 'only the 20mg was made');

        // Approvals > New products: the item found, and "Yes, the same" links it one for one, as the person.
        $open = array_values(array_filter($this->svc()->list(), static fn (array $r): bool => $r['external_variant_id'] === '13869'));
        self::assertSame([$item, 12], [(int) $open[0]['found']['id'], (int) $open[0]['found']['on_hand']]);
        $id = (int) self::$db->value("SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = '13869'", [$vapebig->channelId]);
        self::assertSame('joined', $this->svc()->answer($this->staffUser('mapping_lead'), $id, 'same', $this->version($lid), null)['outcome']);
        self::assertSame([$item, 'mapped', 1], [$this->link($lid)['sku_id'], $this->link($lid)['status'], $this->link($lid)['units_per_item']]);
    }

    /** A Voopoo pod tank's card as CW has it. @return array<string, mixed> */
    private static function tank(string $colour, string $line = 'voopoo pnp rta tank'): array
    {
        return ['brand' => 'VooPoo', 'flavour' => strtolower($colour), 'form' => 'prefilled_pod', 'line' => $line];
    }

    /** "VooPoo PnP Pod Tank" in a colour, as Vape and Go sends it, and the store's choice of a new item. */
    private function tankVariant(string $id, string $colour, ?Caller $site = null): int
    {
        $lid = $this->storeVariant($id, 'VooPoo PnP Pod Tank', "VooPoo PnP Pod Tank - {$colour}", 'VooPoo', [['name' => 'Colour', 'value' => $colour]], [], $site);
        $this->svc()->receive($site ?? $this->shop, [self::choice($id)]);
        return $lid;
    }

    public function testCw1333AnItemWhoseNameProvesAnotherProductDoesNotStopANewItem(): void
    {
        // 24 Dec 2026: six new options waited beside an item that is not theirs. An ohm or a model of its own in both names: the item is made at once.
        $this->carded('Smok Novo Replacements Pod - 0.8ohm - Meshed', ['brand' => 'Smok', 'flavour' => 'meshed', 'volume_ml' => '2.00', 'form' => 'refill_pod_cartridge',
            'line' => 'smok novo replacements']);
        $this->carded('Voopoo TPP X Pod Tank - Blue', self::tank('Blue', 'voopoo tpp tank'));
        $novo = $this->storeVariant('48190', 'Smok Novo Replacements Pod', 'Smok Novo Replacements Pod - 1.2ohm - Meshed', 'Smok', [['name' => 'Type', 'value' => '1.2ohm - Meshed']]);
        $pnp = $this->storeVariant('48214', 'Voopoo PNP X Replacement Pod', 'Voopoo PNP X Replacement Pod - Blue - 5ml', 'VooPoo', [['name' => 'Colour', 'value' => 'Blue - 5ml']]);
        $this->svc()->receive($this->shop, [self::choice('48190'), self::choice('48214')]);
        $this->svc()->run(true);
        foreach (['48190' => $novo, '48214' => $pnp] as $v => $lid) {
            self::assertSame(['done', 'made'], [$this->row((string) $v)['state'], $this->row((string) $v)['outcome']], (string) $v);
            self::assertSame('mapped', $this->link($lid)['status'], (string) $v);
        }
        self::assertSame(0, $this->svc()->openCount());
    }

    public function testCw1333ANearlyTheSameItemWaitsWithWhatDiffersAndTheSameItemComesBeforeIt(): void
    {
        $rta = $this->carded('VooPoo PnP RTA Pod Tank - Silver', self::tank('Silver'), 'legacy', 4);
        $near = $this->tankVariant('48216', 'Silver');
        $this->carded('VooPoo PnP RTA Pod Tank - Gold', self::tank('Gold'));
        $gold = $this->carded('Gold Voopoo PnP Pod Tank', self::tank('Gold', 'voopoo pnp tank'));
        $same = $this->tankVariant('48217', 'Gold');
        $this->svc()->run(true);

        $row = $this->row('48216');
        self::assertSame(['to_check', 'same_features'], [$row['state'], $row['outcome']], 'the outcome is the old one: a release back still reads the row');
        self::assertSame([$rta, 'near', ['there' => ['RTA']]], [$row['detail']['sku_id'], $row['detail']['look'], $row['detail']['diff']]);
        $row = $this->row('48217');
        self::assertSame(['to_check', 'same_features'], [$row['state'], $row['outcome']]);
        self::assertSame([$gold, 'same'], [$row['detail']['sku_id'], $row['detail']['look']], 'the same product comes before the older, nearly the same one');
        self::assertArrayNotHasKey('diff', $row['detail']);
        self::assertSame(['unmapped', 'unmapped'], [$this->link($near)['status'], $this->link($same)['status']]);

        // The list says it; a row made before this was kept is worked out; an item joined into another since is compared as the one it is now.
        $look = fn (): array => array_column(array_map(static fn (array $r): array => [$r['external_variant_id'], $r['look'], $r['diff']], $this->svc()->list()), null, 0);
        $now = [['48216', 'near', ['there' => ['RTA']]], ['48217', 'same', []]];
        self::assertSame($now, array_values($look()));
        self::$db->exec("UPDATE store_choice SET detail = JSON_REMOVE(detail, '$.look', '$.diff')");
        self::assertSame($now, array_values($look()), 'a row from before');
        self::$db->exec("UPDATE store_choice SET detail = JSON_SET(detail, '$.look', 'broken', '$.diff', 'broken')");
        self::assertSame($now, array_values($look()), 'a detail that is not ours is not believed');
        $kept = $this->carded('VooPoo PnP Pod Tank - Silver', self::tank('Silver', 'voopoo pnp tank'));
        self::$db->exec("UPDATE store_choice SET detail = JSON_SET(detail, '$.look', 'near', '$.diff', JSON_OBJECT('there', JSON_ARRAY('RTA'))) WHERE external_variant_id = '48216'");
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $rta]);
        self::assertSame(['48216', 'same', []], $look()['48216'], 'the item it is now has the variant\'s name');
        self::assertSame([['48216', null, []]], array_values(array_map(static fn (array $r): array => [$r['external_variant_id'], $r['look'], $r['diff']],
            $this->settledAs('48216', $near))), 'a done row has no look');
    }

    /** Answers a choice "the same" and gives the done list. @return list<array<string, mixed>> */
    private function settledAs(string $variant, int $lid): array
    {
        self::assertSame('joined', $this->svc()->answer($this->staffUser('mapping_lead'), $this->idOf($variant), 'same', $this->version($lid), null)['outcome']);
        return $this->svc()->list('done');
    }

    public function testCw1333AnItemAnotherLiveOptionOfThePageSellsIsNotNearlyThisOne(): void
    {
        // The page has "Pod Tank" and "RTA Pod Tank": the RTA's item is the RTA option's, so the new "Pod Tank" option is a new product. Only a
        // live option of the same page of the same store, linked one for one, says so.
        $ef = $this->site('electrofag');
        $old = \CW\Clock::db(\CW\Clock::now()->modify('-60 days'));
        $cases = [
            // colour => [site of the other option, its page, units, its state, its name; the outcome]
            'Silver' => [$this->shop, 'same', 1, [], 'VooPoo PnP RTA Pod Tank - Silver', 'made'],
            'Blue' => [$this->shop, 'same', 1, ['site_variant_status' => 'Bin'], 'VooPoo PnP RTA Pod Tank - Blue', 'same_features'],
            'Red' => [$ef, 'same', 1, [], 'VooPoo PnP RTA Pod Tank - Red', 'same_features'],
            'Black' => [$this->shop, 'same', 2, [], 'VooPoo PnP RTA Pod Tank - Black', 'same_features'],
            'Green' => [$this->shop, 'other', 1, [], 'VooPoo PnP RTA Pod Tank - Green', 'same_features'],
            'Gold' => [$this->shop, 'same', 1, ['site_state_at' => $old], 'VooPoo PnP RTA Pod Tank - Gold', 'same_features'],
            'White' => [$this->shop, 'same', 1, ['site_product_status' => 'Draft'], 'VooPoo PnP RTA Pod Tank - White', 'same_features'],
            // the website never said the product's own status: not known is not "on sale"
            'Purple' => [$this->shop, 'same', 1, ['site_product_status' => null], 'VooPoo PnP RTA Pod Tank - Purple', 'same_features'],
            // the other option stands on the item by mistake: it is a TPP tank, the item is not, so the item is not its own
            'Grey' => [$this->shop, 'same', 1, [], 'VooPoo TPP Pod Tank - Grey', 'same_features'],
            'Pink' => [$this->shop, 'none', 1, [], 'VooPoo PnP RTA Pod Tank - Pink', 'same_features'],
            // the option made again under the same words: the names do not tell the two apart
            'Rainbow' => [$this->shop, 'same', 1, [], 'VooPoo PnP Pod Tank - Rainbow (Clearance stock)', 'same_features'],
        ];
        $n = 500;
        foreach ($cases as $colour => [$site, $page, $units, $state, $name]) {
            $item = $this->carded("VooPoo PnP RTA Pod Tank - {$colour}", self::tank($colour));
            $new = $this->tankVariant((string) ++$n, $colour);
            $ids[$colour] = (string) $n;
            if ($page !== 'none') {
                self::siteState($new, ['site_product_id' => "p-{$colour}"]);
            }
            $other = $this->listing($site, (string) (1000 + $n), $item, $units);
            self::$db->exec("INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, 'VooPoo PnP Pod Tank', ?, 'VooPoo', '[]')", [$other, $name]);
            self::siteState($other, $state + ['site_product_id' => $page === 'other' ? 'p-elsewhere' : "p-{$colour}"]);
        }
        $this->svc()->run(true);
        foreach ($cases as $colour => $c) {
            self::assertSame($c[5], $this->row($ids[$colour])['outcome'], $colour);
        }
    }

    public function testCw1333AnOptionOfThePageOnTheWrongItemIsNoReasonToDropTheItem(): void
    {
        // The item is a 10mg one by its card (its name says no strength) and nearly the new 10mg option's. The page's other option of it says 20mg: a wrong
        // link, so the item may still be the new option's and a person looks. Where the other option says 10mg too, the item is that option's.
        foreach (['Lemon & Lime' => ['20mg', '611', ['to_check', 'same_features']], 'Blue Razz' => ['10mg', '613', ['done', 'made']]] as $flavour => [$mg, $v, $want]) {
            $item = $this->carded("Elux Legend Nic Salt - {$flavour} Prime - 10ml", ['flavour' => $flavour === 'Blue Razz' ? 'blue razz' : 'lemon lime'] + self::legendCard('10.00'));
            $name = "Elux Legend {$flavour} Nic Salt E-liquid 10ml";
            self::siteState($this->storeVariant($v, $name, $name, 'Elux Legend', [['name' => 'Nicotine Strength', 'value' => '10mg']]), ['site_product_id' => "p-{$v}"]);
            $other = $this->storeVariant((string) ((int) $v + 1), $name, "Elux Legend {$flavour} Prime Nic Salt E-liquid 10ml - {$mg}", 'Elux Legend', [['name' => 'Nicotine Strength', 'value' => $mg]]);
            self::siteState($other, ['site_product_id' => "p-{$v}"]);
            self::$db->exec("UPDATE channel_listing SET sku_id = ?, status = 'mapped' WHERE id = ?", [$item, $other]);
            $this->svc()->receive($this->shop, [self::choice($v)]);
            $this->svc()->run(true);
            self::assertSame($want, [$this->row($v)['state'], $this->row($v)['outcome']], $flavour);
        }
        self::assertSame(['near', ['there' => ['Prime']]], [$this->row('611')['detail']['look'], $this->row('611')['detail']['diff']]);
    }

    public function testCw1333AnItemWithTheVariantsOwnNameWaitsWhateverIsLinkedToIt(): void
    {
        // The 20mg option of the page stands on the 10mg item by mistake: the new 10mg option is still that item, so a person decides (a new
        // item would be its second).
        $ten = $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml - 10mg', self::legendCard('10.00'));
        $lid = $this->storeVariant('601', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 10mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '10mg']]);
        self::siteState($lid, ['site_product_id' => 'p-ll']);
        $twenty = $this->storeVariant('602', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 20mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '20mg']]);
        self::siteState($twenty, ['site_product_id' => 'p-ll']);
        self::$db->exec("UPDATE channel_listing SET sku_id = ?, status = 'mapped' WHERE id = ?", [$ten, $twenty]);
        $this->svc()->receive($this->shop, [self::choice('601')]);
        $this->svc()->run(true);
        $row = $this->row('601');
        self::assertSame(['to_check', 'same_features', $ten, 'same'], [$row['state'], $row['outcome'], $row['detail']['sku_id'], $row['detail']['look']]);
    }

    public function testCw1333AnItemWithTheVariantsNameInOtherWordsWaitsThoughItsDetailsDoNotSaySo(): void
    {
        // 29 Dec 2026: the item is there, but its card reads the range and the kind otherwise; before, only another item (the G3) stopped the
        // job, so without that wrong guess a second "Caliburn A3" would be made.
        $a3 = $this->carded('Uwell Caliburn A3 Pod Kit - Black', ['brand' => 'Uwell', 'line' => 'caliburn a3', 'form' => 'pod_kit', 'flavour' => 'black', 'volume_ml' => '2.00'], 'legacy', 7);
        $this->carded('Uwell Caliburn G3 Vape Kit - Black', ['brand' => 'Uwell', 'line' => 'uwell caliburn 3', 'form' => 'kit', 'flavour' => 'black', 'volume_ml' => '2.00']);
        $this->storeVariant('26791', 'Uwell Caliburn A3 Vape Pod Kit', 'Uwell Caliburn A3 Vape Pod Kit - Black', 'Uwell', [['name' => 'Colour', 'value' => 'Black']]);
        // the item with the very words (its strength is on its card only) comes before one that is nearly the same by its details
        $cl = $this->carded('Cherry Ice SKE Crystal CL6000 Prefilled Pods', ['brand' => 'SKE Crystal Bar', 'strength_mg' => '20.00', 'line' => 'ske crystal 6000', 'form' => 'prefilled_pod',
            'flavour' => 'cherry ice', 'volume_ml' => '2.00', 'puffs' => 6000], 'legacy', 30);
        $this->carded('Cherry Ice SKE Bar 6k Prefilled Pod', ['brand' => 'SKE Crystal Bar', 'line' => 'ske bar 6000', 'form' => 'prefilled_pod', 'flavour' => 'cherry ice', 'puffs' => 6000]);
        $this->storeVariant('7423', 'SKE Crystal CL6000 Prefilled Pod', 'SKE Crystal CL6000 Prefilled Pod - Cherry Ice', 'Crystal Bar', [['name' => 'Flavour', 'value' => 'Cherry Ice']]);
        // an item without a card: its name is all there is
        $bare = $this->item('legacy', 0, 'Pablo Nicotine Pouches 6mg - Tropical Punch');
        self::$db->exec("UPDATE sku SET brand = 'Pablo Nicotine Pouches' WHERE id = ?", [$bare]);
        $this->storeVariant('47924', 'Pablo Nicotine Pouches 6mg', 'Tropical Punch Pablo Nicotine Pouches 6mg', 'Pablo Nicotine Pouches', [['name' => 'Pouch Flavours', 'value' => 'Tropical Punch']]);
        // an item joined into another is not looked at: the item it is now has another name
        $old = $this->item('legacy', 0, 'Purple Smok Vape Pen 22 Kit');
        self::$db->exec("UPDATE sku SET brand = 'Smok', merged_into_sku_id = ? WHERE id = ?", [$a3, $old]);
        $this->storeVariant('901', 'Smok Vape Pen 22 Kit', 'Smok Vape Pen 22 Kit - Purple', 'Smok', [['name' => 'Colour', 'value' => 'Purple']]);
        // the refill of a kit, the same words but for "Refill": another product
        $refill = $this->item('legacy', 0, 'H Bubba Lost Mary BM6000 Refill - 20mg');
        self::$db->exec("UPDATE sku SET brand = 'Lost Mary', strength_mg = 20 WHERE id = ?", [$refill]);
        $this->storeVariant('47734', 'Lost Mary BM6000 Pod Kit', 'Lost Mary BM6000 Pod Kit - H Bubba | 20mg', 'Lost Mary', [['name' => 'Nicotine Strength', 'value' => '20mg'], ['name' => 'Flavour', 'value' => 'H Bubba']]);
        $this->svc()->receive($this->shop, array_map(self::choice(...), ['26791', '7423', '47924', '901', '47734']));
        $this->svc()->run(true);
        foreach (['26791' => $a3, '7423' => $cl, '47924' => $bare] as $v => $item) {
            $row = $this->row((string) $v);
            self::assertSame(['to_check', 'close_name', $item, 'same'], [$row['state'], $row['outcome'], $row['detail']['sku_id'] ?? null, $row['detail']['look'] ?? null], (string) $v);
        }
        foreach (['901', '47734'] as $v) {
            self::assertSame(['done', 'made'], [$this->row($v)['state'], $this->row($v)['outcome']], $v);
        }
        $listed = array_column($this->svc()->list(), null, 'external_variant_id');
        self::assertSame(['same', [], false], [$listed['26791']['look'], $listed['26791']['diff'], $listed['26791']['condition']]);
    }

    /** What the list says of a waiting row now. @return array{0: ?string, 1: array<string, mixed>, 2: bool} */
    private function lookNow(string $variant): array
    {
        $r = array_column($this->svc()->list(), null, 'external_variant_id')[$variant];
        self::assertArrayNotHasKey('attributes', $r);
        return [$r['look'] ?? null, $r['diff'] ?? null, $r['condition'] ?? null];
    }

    public function testCw1333ARowSaysHowTheNamesAreNowNotWhenItWasMade(): void
    {
        // the item's name put right in CW, the option's name put right in the shop, and a value of one: all while the row waits
        $rta = $this->carded('VooPoo PnP RTA Pod Tank - Silver', self::tank('Silver'));
        $this->tankVariant('9001', 'Silver');
        $this->carded('VooPoo PnP RTA Pod Tank - Gold', self::tank('Gold'));
        $gold = $this->tankVariant('9002', 'Gold');
        $this->carded('Smok Novo Replacements Pod - 0.8ohm - Meshed', ['brand' => 'Smok', 'flavour' => 'meshed', 'volume_ml' => '2.00', 'form' => 'refill_pod_cartridge',
            'line' => 'smok novo replacements']);
        $novo = $this->storeVariant('9003', 'Smok Novo Replacement Pods', 'Smok Novo Replacement Pods - Meshed 0.8ohm', 'Smok', [['name' => 'Type', 'value' => 'Meshed 0.8ohm']]);
        $this->svc()->receive($this->shop, [self::choice('9003')]);
        $this->svc()->run(true);
        $near = ['near', ['there' => ['RTA']], false];
        self::assertSame([$near, $near, ['same', [], false]], [$this->lookNow('9001'), $this->lookNow('9002'), $this->lookNow('9003')]);

        self::$db->exec("UPDATE sku SET name = 'VooPoo PnP Pod Tank Silver' WHERE id = ?", [$rta]);
        self::$db->exec("UPDATE listing_profile SET product_title = 'VooPoo PnP RTA Pod Tank', variant_title = 'VooPoo PnP RTA Pod Tank - Gold' WHERE listing_id = ?", [$gold]);
        self::$db->exec("UPDATE listing_profile SET variant_title = 'Smok Novo Replacement Pods - Meshed 1.2ohm', attributes = ? WHERE listing_id = ?",
            [json_encode(['items' => [['name' => 'Type', 'value' => 'Meshed 1.2ohm', 'is_variable' => 1]]]), $novo]);
        self::assertSame(['same', [], false], $this->lookNow('9001'), 'CW does not say RTA any more');
        self::assertSame(['same', [], false], $this->lookNow('9002'), 'the shop says RTA too now');
        self::assertSame(['near', ['values' => [['1.2ohm', '0.8ohm']]], false], $this->lookNow('9003'), 'a 1.2ohm option is never offered the 0.8ohm item as the same');
        self::assertSame('near', $this->row('9001')['detail']['look'], 'the row keeps what the job saw');
    }

    public function testCw1333ARowSaysWhatTheCardsTellApartWhereTheNamesSayNothing(): void
    {
        // Three rows wait, each beside an item that is the same by its name and its card. Then the item's card is put right in CW: neither name says it, the
        // page does (as the job would, were it to look again).
        $ten = $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml', self::legendCard('10.00'));
        $this->storeVariant('9011', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '10mg']]);
        $pods = $this->carded('Triple Mango Lost Mary BM6000 20mg', ['brand' => 'Lost Mary', 'flavour' => 'triple mango', 'strength_mg' => '20.00', 'form' => 'prefilled_pod', 'line' => 'lost mary 6000']);
        $this->storeVariant('9012', 'Lost Mary BM6000 Pods', 'Lost Mary BM6000 Pods - Triple Mango 20mg', 'Lost Mary', [['name' => 'Flavour', 'value' => 'Triple Mango']]);
        $xlim = $this->carded('Black OXVA XLIM Pod Kit', ['brand' => 'OXVA', 'flavour' => 'black', 'form' => 'pod_kit', 'line' => 'oxva xlim']);
        $page = $this->storeVariant('9013', 'OXVA XLIM Pod Kit', 'OXVA XLIM - Black', 'OXVA', [['name' => 'Colour', 'value' => 'Black']]);
        $this->svc()->receive($this->shop, [self::choice('9011'), self::choice('9012'), self::choice('9013')]);
        $this->svc()->run(true);
        foreach (['9011' => $ten, '9012' => $pods, '9013' => $xlim] as $v => $item) {
            self::assertSame(['to_check', $item, 'same'], [$this->row((string) $v)['state'], $this->row((string) $v)['detail']['sku_id'], $this->row((string) $v)['detail']['look']], (string) $v);
            self::assertSame(['same', [], false], $this->lookNow((string) $v), (string) $v);
        }

        self::$db->exec("UPDATE sku SET strength_mg = 20, nic_type = 'freebase' WHERE id = ?", [$ten]);
        self::assertSame(['near', ['values' => [['10mg', '20mg']], 'cards' => [['nic', 'salt', 'freebase']]], false], $this->lookNow('9011'), 'a 10mg option is never offered the 20mg item as the same');
        self::$db->exec("UPDATE sku SET form = 'pod_kit' WHERE id = ?", [$pods]);
        self::assertSame(['near', ['cards' => [['kind', 'pod_refill', 'kit']]], false], $this->lookNow('9012'), 'pods and a kit');
        self::$db->exec("UPDATE listing_profile SET product_title = 'OXVA XLIM Pro 2 Pod Kit' WHERE listing_id = ?", [$page]);
        self::assertSame(['near', ['cards' => [['page', 'Pro 2', null]]], false], $this->lookNow('9013'), 'the shop\'s page says another model');

        // said once: what the names say already is not said again from the cards; and with both, a row is never "only the state of the stock"
        self::$db->exec("UPDATE sku SET name = 'Elux Legend Nic Salt - Lemon & Lime - 10ml - 20mg', nic_type = 'salt' WHERE id = ?", [$ten]);
        self::assertSame(['near', ['values' => [['10mg', '20mg']]], false], $this->lookNow('9011'));
        self::$db->exec("UPDATE sku SET name = 'Elux Legend Nic Salt - Lemon & Lime - 10ml' WHERE id = ?", [$ten]);
        self::$db->exec("UPDATE listing_profile SET variant_title = CONCAT(variant_title, ' (Expired)') WHERE listing_id = ?", [(int) $this->row('9011')['listing_id']]);
        self::assertSame(['near', ['here' => ['Expired'], 'values' => [['10mg', '20mg']]], false], $this->lookNow('9011'), 'the expired 10mg stock is not the 20mg item');
        self::$db->exec('UPDATE sku SET strength_mg = 10 WHERE id = ?', [$ten]);
        self::assertSame(['near', ['here' => ['Expired']], true], $this->lookNow('9011'), 'put right again: only the state of the stock differs');
    }

    public function testCw1333ARowOfTheItemsVeryNameIsTheSameThoughTheItemsCardIsWrong(): void
    {
        // Real (shop 3's option 9331, CW-011176): only a sign differs; the name says e-liquid, the item's card nic salt. The page showed "freebase here, nic
        // salt there" with "Make a new item" filled: a second item of one product.
        $ivg = $this->carded('Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg', ['brand' => 'IVG Nic Salts', 'flavour' => 'strawberry sensation original', 'strength_mg' => '3.00',
            'volume_ml' => '10.00', 'form' => 'e_liquid', 'nic_type' => 'salt', 'line' => 'ivg']);
        $this->storeVariant('9331', 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml', 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml | 3mg', 'IVG',
            [['name' => 'Nicotine Strength', 'value' => '3mg']]);
        // the very name says no strength and no kind: the option chose 10mg, and its page says pods
        $peach = $this->carded('Elux Legend Peach Nic Salt - 10ml', ['flavour' => 'peach'] + self::legendCard('10.00'));
        $this->storeVariant('9332', 'Elux Legend Peach Nic Salt', 'Elux Legend Peach Nic Salt | 10ml', 'Elux Legend', [['name' => 'Nicotine Strength', 'value' => '10mg']]);
        $mango = $this->carded('Lost Mary BM6000 - Triple Mango', ['brand' => 'Lost Mary', 'flavour' => 'triple mango', 'form' => 'prefilled_pod', 'line' => 'lost mary 6000']);
        $this->storeVariant('9333', 'Lost Mary BM6000 Prefilled Pods', 'Lost Mary BM6000 | Triple Mango', 'Lost Mary', [['name' => 'Flavour', 'value' => 'Triple Mango']]);
        $this->svc()->receive($this->shop, [self::choice('9331'), self::choice('9332'), self::choice('9333')]);
        $this->svc()->run(true);
        foreach (['9331' => $ivg, '9332' => $peach, '9333' => $mango] as $v => $item) {
            self::assertSame(['to_check', 'close_name', $item], [$this->row((string) $v)['state'], $this->row((string) $v)['outcome'], $this->row((string) $v)['detail']['sku_id']], (string) $v);
            self::assertSame(['same', [], false], $this->lookNow((string) $v), (string) $v);
        }
        self::$db->exec("UPDATE sku SET flavour = 'tobacco', form = 'pod_kit', strength_mg = 6 WHERE id = ?", [$ivg]);
        self::assertSame(['same', [], false], $this->lookNow('9331'), 'whatever else its card has wrong: both names say it is the 3mg e-liquid');
        self::$db->exec('UPDATE sku SET strength_mg = 20 WHERE id = ?', [$peach]);
        self::assertSame(['near', ['values' => [['10mg', '20mg']]], false], $this->lookNow('9332'), 'neither name says the strength: the choice and the card do');
        self::$db->exec("UPDATE sku SET form = 'pod_kit' WHERE id = ?", [$mango]);
        self::assertSame(['near', ['cards' => [['kind', 'pod_refill', 'kit']]], false], $this->lookNow('9333'), 'neither name says the kind: the shop\'s page and the card do');
    }

    public function testCw1333AnOptionWithoutATitleStopsNeitherTheListNorTheJob(): void
    {
        $this->carded('VooPoo PnP RTA Pod Tank - Silver', self::tank('Silver'));
        $silver = $this->tankVariant('9004', 'Silver');
        $this->carded('VooPoo PnP RTA Pod Tank - Gold', self::tank('Gold'));
        $this->tankVariant('9005', 'Gold');
        $this->svc()->run(true);
        self::$db->exec('UPDATE listing_profile SET product_title = NULL, variant_title = NULL WHERE listing_id = ?', [$silver]);
        self::assertSame(['near', [], false], $this->lookNow('9004'), 'it cannot be told: nearly the same, with nothing to say');
        self::assertSame(['near', ['there' => ['RTA']], false], $this->lookNow('9005'), 'the other rows are as they were');

        // another option of the page, linked to the item found, has no title: the page says nothing of the new one
        $item = $this->carded('VooPoo PnP RTA Pod Tank - Blue', self::tank('Blue'));
        self::siteState($this->tankVariant('9006', 'Blue'), ['site_product_id' => 'p-1']);
        $other = $this->listing($this->shop, '9007', $item);
        self::$db->exec("INSERT INTO listing_profile (listing_id, product_title, variant_title, brand, barcodes) VALUES (?, NULL, NULL, 'VooPoo', '[]')", [$other]);
        self::siteState($other, ['site_product_id' => 'p-1']);
        $this->svc()->run(true);
        self::assertSame(['to_check', 'same_features'], [$this->row('9006')['state'], $this->row('9006')['outcome']]);
    }

    public function testCw1333OnlyTheStateOfTheStockDiffers(): void
    {
        $this->carded('VooPoo PnP Pod Tank - Silver (Expired 2025)', self::tank('Silver', 'voopoo pnp tank'));
        $this->tankVariant('9008', 'Silver');
        $this->svc()->run(true);
        self::assertSame(['to_check', 'same_features', 'near'], [$this->row('9008')['state'], $this->row('9008')['outcome'], $this->row('9008')['detail']['look']]);
        self::assertSame(['near', ['there' => ['Expired 2025']], false], $this->lookNow('9008'), 'the item is the expired stock, the variant is not');
        self::$db->exec("UPDATE sku SET name = 'VooPoo PnP Pod Tank - Silver' WHERE name = 'VooPoo PnP Pod Tank - Silver (Expired 2025)'");
        self::$db->exec("UPDATE listing_profile SET variant_title = CONCAT(variant_title, ' (Expired 2025)') WHERE listing_id = ?", [(int) $this->row('9008')['listing_id']]);
        self::assertSame(['near', ['here' => ['Expired 2025']], true], $this->lookNow('9008'), 'the variant is the expired stock of the item');
    }

    public function testTheOlderChecksStillComeFirstAndDetailsAreNeverReadOfAnItemWithoutACard(): void
    {
        // A barcode found is said as before (barcode_on_item), even with an item of the same details there too.
        $byCode = $this->carded('Old name 5mg', self::legendCard());
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5061026755072', 1)", [$byCode]);
        $this->carded('Elux Legend Nic Salt - Lemon & Lime - 10ml - 5mg (copy)', self::legendCard());
        $this->storeVariant('4201', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 5mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '5mg']], ['5061026755072']);
        // An item with only a name (no card) is never "the same details"; it stops a new item by its name alone (SX9; here it is another product's).
        $this->item('legacy', 0, 'Peach Mango Ice Elux Legend 10ml 5mg');
        $peach = $this->storeVariant('4202', 'Elux Legend Peach Mango Nic Salt E-liquid 10ml', 'Elux Legend Peach Mango Nic Salt E-liquid 10ml - 5mg', 'Elux Legend',
            [['name' => 'Nicotine Strength', 'value' => '5mg']]);
        $this->svc()->receive($this->shop, [self::choice('4201'), self::choice('4202')]);
        $this->svc()->run(true);
        self::assertSame(['to_check', 'barcode_on_item'], [$this->row('4201')['state'], $this->row('4201')['outcome']]);
        self::assertSame(['done', 'made'], [$this->row('4202')['state'], $this->row('4202')['outcome']]);
        self::assertSame('mapped', $this->link($peach)['status']);
    }

    /** @return array{code: int, out: string, err: string} */
    private static function tool(string $script, string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, "{$root}/bin/{$script}", '--db=' . TestDb::name(), '--admin', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    public function testCw1333ARowOfTheItemsExactNameIsNotTheSameWhenTheOptionChoseAnotherStrength(): void
    {
        // Real (shop 3's options 11969 to 11974, CW-013230 to CW-013235): one name, which says no strength; the option chose 10mg, the item's card says 20mg.
        $pods = $this->carded('Cherry Berry SKE Bar 15K Prefilled Pods', ['brand' => 'SKE Crystal Bar', 'flavour' => 'cherry berry', 'strength_mg' => '20.00', 'form' => 'prefilled_pod', 'puffs' => 15000]);
        $this->storeVariant('9401', 'SKE Bar 15k Prefilled Pods', 'Cherry Berry SKE Bar 15K Prefilled Pods', 'SKE Crystal Bar', [['name' => 'Nicotine Strength', 'value' => '10mg']]);
        // the item's very name with another kind on its card: the name is right (as in the test above)
        $ivg = $this->carded('Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg', ['brand' => 'IVG Nic Salts', 'flavour' => 'strawberry sensation original', 'strength_mg' => '3.00',
            'volume_ml' => '10.00', 'form' => 'nic_salt', 'nic_type' => 'salt', 'line' => 'ivg']);
        $this->storeVariant('9402', 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml', 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg', 'IVG',
            [['name' => 'Nicotine Strength', 'value' => '3mg']]);
        $this->svc()->receive($this->shop, [self::choice('9401'), self::choice('9402')]);
        $this->svc()->run(true);
        foreach (['9401' => $pods, '9402' => $ivg] as $v => $item) {
            self::assertSame(['to_check', 'same_name', $item], [$this->row((string) $v)['state'], $this->row((string) $v)['outcome'], $this->row((string) $v)['detail']['sku_id']], (string) $v);
        }
        self::assertSame(['near', ['values' => [['10mg', '20mg']]], false], $this->lookNow('9401'), 'the choice and the card say two strengths');
        self::assertSame(['same', [], false], $this->lookNow('9402'), 'a wrong kind on the card does not turn it');
        self::$db->exec('UPDATE sku SET strength_mg = 10 WHERE id = ?', [$pods]);
        self::assertSame(['same', [], false], $this->lookNow('9401'), 'the card put right');
    }

    public function testCw1333AnItemOfAnotherBrandWithTheSameDetailsWaitsAsNearlyTheSame(): void
    {
        // Neither name says a brand and both ranges are read "blue raspberry": the details agree, the brands do not.
        $card = ['flavour' => 'blue raspberry ice', 'strength_mg' => '20.00', 'volume_ml' => '10.00', 'form' => 'nic_salt', 'nic_type' => 'salt', 'line' => 'blue raspberry'];
        $ivg = $this->carded('Blue Raspberry 20mg Nic Salt 10ml', ['brand' => 'IVG'] + $card);
        $attrs = [['name' => 'Flavour', 'value' => 'Blue Raspberry Ice'], ['name' => 'Nicotine Strength', 'value' => '20mg']];
        $this->storeVariant('9411', 'Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', 'Elux', $attrs);
        $this->svc()->receive($this->shop, [self::choice('9411')]);
        $this->svc()->run(true);
        $row = $this->row('9411');
        self::assertSame(['to_check', 'same_features', $ivg, 'near', ['cards' => [['brand', 'Elux', 'IVG']]]],
            [$row['state'], $row['outcome'], $row['detail']['sku_id'], $row['detail']['look'], $row['detail']['diff']], 'the job says it as the page does');
        self::assertSame(['near', ['cards' => [['brand', 'Elux', 'IVG']]], false], $this->lookNow('9411'));
        // the brand's own item is there too: that one is the same, though it is the newer one
        $own = $this->carded('Blue Raspberry 20mg Nic Salt 10ml', ['brand' => 'Elux'] + $card);
        $this->storeVariant('9412', 'Blue Raspberry Nic Salt 10ml', 'Blue Raspberry Nic Salt 10ml - 20mg', 'Elux', $attrs);
        $this->svc()->receive($this->shop, [self::choice('9412')]);
        $this->svc()->run(true);
        self::assertSame([$own, 'same'], [$this->row('9412')['detail']['sku_id'], $this->row('9412')['detail']['look']]);
    }

    public function testCw1333ADisposableOfThePageDoesNotTakeAKitAway(): void
    {
        // The item is nearly the new option's ("Twist"). The page's other option on it says the Twist too: where that one is a disposable and the item a kit, the
        // link is a wrong one and proves nothing, so a person looks; where it is a kit, the item is that option's and the new one is made.
        foreach (['Cherry Ice' => ['Disposable Vape', '9421', ['to_check', 'same_features']], 'Blue Razz' => ['Pod Kit', '9423', ['done', 'made']]] as $flavour => [$kind, $v, $want]) {
            $attrs = [['name' => 'Flavour', 'value' => $flavour]];
            $item = $this->carded("Lost Mary BM600 Twist Pod Kit - {$flavour}", ['brand' => 'Lost Mary', 'flavour' => strtolower($flavour), 'form' => 'pod_kit', 'line' => 'lost mary 600']);
            self::siteState($this->storeVariant($v, 'Lost Mary BM600 Pod Kit', "Lost Mary BM600 Pod Kit - {$flavour}", 'Lost Mary', $attrs), ['site_product_id' => "p-{$v}"]);
            $other = $this->storeVariant((string) ((int) $v + 1), 'Lost Mary BM600 Pod Kit', "Lost Mary BM600 Twist {$kind} - {$flavour}", 'Lost Mary', $attrs);
            self::siteState($other, ['site_product_id' => "p-{$v}"]);
            self::$db->exec("UPDATE channel_listing SET sku_id = ?, status = 'mapped' WHERE id = ?", [$item, $other]);
            $this->svc()->receive($this->shop, [self::choice($v)]);
            $this->svc()->run(true);
            self::assertSame($want, [$this->row($v)['state'], $this->row($v)['outcome']], $flavour);
        }
        self::assertSame(['near', ['there' => ['Twist']]], [$this->row('9421')['detail']['look'], $this->row('9421')['detail']['diff']]);
    }
}
