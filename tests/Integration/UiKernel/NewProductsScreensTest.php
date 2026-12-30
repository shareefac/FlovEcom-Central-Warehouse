<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Mapping\StoreChoices;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\InboxController;
use CW\Ui\Words;

/**
 * Approvals › New products (docs/decisions.md SC9; the owner's drawing "CW asks first" of 3 Nov 2026) through the real /ui kernel as cw_app:
 * a store's choice at Add product that waits for a person is on its page (why, whose choice, the variant beside the item found) and in
 * Waiting for you; each answer (the same item, a new item, not stock) works from both, as that person, with the page's notice; a variant
 * that changed since the page was drawn is refused in the kind's words with nothing saved; who looks without answering sees no answer and
 * the route refuses them; the badge counts what waits for who answers.
 */
final class NewProductsScreensTest extends KernelUiTestCase
{
    private const PATH = '/ui/queues/new-products';

    /**
     * Three choices of Vape and Go that wait for a person: a barcode on an item (1001), a name close to an item's (1002), a pack of a CW
     * number that is no item (1003, refused).
     *
     * @return array{shop: Caller, item: int, code: string, close: int, ids: array<string, int>, lids: array<string, int>}
     */
    private function fill(): array
    {
        $shop = $this->site('vapeandgo');
        $item = $this->item('legacy', 25, 'Banana Ice Nic Salt E-Liquid by Elux Legend 10ml - 10mg');
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5059000999999', 1)", [$item]);
        $close = $this->item('legacy', 0, 'Menthol Nic-Salt E Liquid by Elux Legend 10ml (10mg)');
        $profile = static fn (string $title, array $barcodes = []): array => ['product_title' => 'Elux Legend Nic Salt E-Liquid 10ml', 'variant_title' => $title,
            'brand' => 'Elux Legend', 'barcodes' => $barcodes];
        $lids = [
            '1001' => $this->profiled($shop, '1001', $profile('Banana Ice / 10mg', ['5059000999999'])),
            '1002' => $this->profiled($shop, '1002', $profile('Menthol Nic Salt E-Liquid by Elux Legend 10ml - 10mg')),
            '1003' => $this->profiled($shop, '1003', $profile('Mystery pack')),
        ];
        $svc = new StoreChoices(self::$db, $this->ds);
        $who = ['staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-11-03T10:42:00Z'];
        $svc->receive($shop, [['variant_id' => '1001', 'choice' => 'new', 'pack_of' => null, 'units' => null] + $who,
            ['variant_id' => '1002', 'choice' => 'new', 'pack_of' => null, 'units' => null] + $who,
            ['variant_id' => '1003', 'choice' => 'pack', 'pack_of' => 'CW-999999', 'units' => 5] + $who]);
        $svc->run(true);
        $ids = [];
        foreach (array_keys($lids) as $v) {
            $ids[(string) $v] = (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$shop->channelId, (string) $v]);
        }
        self::assertSame(3, $svc->openCount(), 'three wait for a person');
        return ['shop' => $shop, 'item' => $item, 'code' => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]), 'close' => $close, 'ids' => $ids,
            'lids' => $lids];
    }

    /** @return array{state: string, outcome: string, settled_by: ?int, note: ?string} */
    private static function row(int $id): array
    {
        $r = self::$db->one('SELECT CAST(state AS CHAR) AS state, outcome, settled_by, CAST(detail AS CHAR) AS detail FROM store_choice WHERE id = ?', [$id]);
        return ['state' => (string) $r['state'], 'outcome' => (string) $r['outcome'], 'settled_by' => $r['settled_by'] === null ? null : (int) $r['settled_by'],
            'note' => json_decode((string) $r['detail'], true)['note'] ?? null];
    }

    /** The groups of the inbox, in order: name => count. @return array<string, int> */
    private static function kindsShown(UiResponse $page): array
    {
        $xp = new \DOMXPath($page->dom());
        $out = [];
        foreach ($xp->query('//div[contains(concat(" ", @class, " "), " ap-group ")]/h2') ?: [] as $h) {
            $out[trim((string) $xp->evaluate('string(span[@class="ap-gname"])', $h))] = (int) trim((string) $xp->evaluate('string(span[@class="ap-gcount"])', $h));
        }
        return $out;
    }

    /** The open record's title, its main action and its main button (words, value). @return array{title: string, action: string, main: string, value: string} */
    private static function open(UiResponse $page): array
    {
        $xp = new \DOMXPath($page->dom());
        return ['title' => trim((string) $xp->evaluate('string(//h2[@id="ap-h"])')), 'action' => (string) $xp->evaluate('string(//form[@id="ap-answer"]/@action)'),
            'main' => trim((string) $xp->evaluate('string(//button[@form="ap-answer" and contains(@class, "primary")])')),
            'value' => (string) $xp->evaluate('string(//button[@form="ap-answer" and contains(@class, "primary")]/@value)')];
    }

    public function testThePageListsWhatWaitsAndTheBadgeCountsItForWhoAnswers(): void
    {
        $f = $this->fill();
        $web = $this->signIn($this->uiUser('mapper'));
        $page = $web->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        $text = $page->text();
        self::assertStringContainsString(Words::NEW_PRODUCTS['heading'], $text);
        foreach (['barcode_on_item', 'close_name', 'no_such_item'] as $why) {
            self::assertStringContainsString(Words::NEW_PRODUCT_WHY[$why], $text, $why);
        }
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'chosen', 'Aswin', Words::NEW_PRODUCTS['choice_new']), $text);
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'chosen', 'Aswin', Words::say('NEW_PRODUCTS', 'choice_pack', 5, 'CW-999999')), $text);
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'same_barcode', '5059000999999'), $text, 'the barcode they share');
        $xp = new \DOMXPath($page->dom());
        $card = '//article[@id="new-products-' . $f['ids']['1001'] . '"]';
        self::assertSame($f['code'], trim((string) $xp->evaluate('string(' . $card . '//a[@href="/ui/items/' . $f['item'] . '"])')), 'the item found, with its link');
        self::assertSame('25', trim((string) $xp->evaluate('string(' . $card . '//dt[.="' . Words::NEW_PRODUCTS['on_hand'] . '"]/following-sibling::dd[1])')));
        // The item found is the main answer; without one, a new item is.
        $main = static fn (int $id): array => [trim((string) $xp->evaluate('string(//form[@action="' . self::PATH . '/' . $id . '/answer"]//button[contains(@class, "primary")])')),
            (string) $xp->evaluate('string(//form[@action="' . self::PATH . '/' . $id . '/answer"]//button[contains(@class, "primary")]/@value)')];
        self::assertSame([Words::say('NEW_PRODUCTS', 'same', $f['code']), 'same'], $main($f['ids']['1001']));
        self::assertSame([Words::NEW_PRODUCTS['make_new'], 'new'], $main($f['ids']['1003']));
        self::assertSame(['same', 'new', 'none'], array_map(static fn (\DOMElement $b): string => $b->getAttribute('value'),
            iterator_to_array($xp->query('//form[@action="' . self::PATH . '/' . $f['ids']['1001'] . '/answer"]//button'))));
        self::assertSame('/ui/review/listing/' . $f['lids']['1003'], (string) $xp->evaluate('string(//form[@action="' . self::PATH . '/' . $f['ids']['1003'] . '/answer"]//a/@href)'),
            'a pack is said on the variant\'s own page');

        // The badge: the inbox counts them for who answers them, and the page's Show choice too.
        self::assertSame(['href' => InboxController::PATH, 'count' => 3], self::nav($page)['Approvals']);
        self::assertSame([['Waiting for you', 3], ['New products', 3]], array_map(static fn (array $s): array => [$s['label'], $s['count']], self::segments($page)));

        // Who looks at the queues sees it, with no answer and no count; anyone else is refused.
        $buyer = $this->signIn($this->uiUser('buyer'));
        $look = $buyer->get(self::PATH);
        self::assertSame(200, $look->status, $look->describe());
        self::assertStringContainsString('You can look', $look->text());
        self::assertFalse($look->hasForm(self::PATH . '/' . $f['ids']['1001'] . '/answer'));
        self::assertSame(0, array_column(self::segments($look), 'count', 'label')['New products']);
        foreach (['admin', 'viewer'] as $role) {
            $r = $this->signIn($this->uiUser($role))->get(self::PATH);
            self::assertSame(403, $r->status, $role);
            self::assertStringContainsString(Words::NEW_PRODUCTS['not_yours'], $r->text(), $role);
        }
    }

    public function testEachAnswerFromTheInboxAndThePageIsThePersonsOwnDecision(): void
    {
        $f = $this->fill();
        $user = $this->uiUser('mapper');
        $web = $this->signIn($user);
        $inbox = $web->get(InboxController::PATH);
        self::assertSame(200, $inbox->status, $inbox->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame(['New products' => 3], self::kindsShown($inbox), 'a Matcher answers the new products only');

        // The same item, from the inbox: the record says why and what each answer does; the main answer is the item found.
        $route = self::PATH . '/' . $f['ids']['1001'] . '/answer';
        $page = $web->get(InboxController::PATH, ['open' => 'new_products-' . $f['ids']['1001']]);
        self::assertSame(['title' => 'Banana Ice / 10mg', 'action' => $route, 'main' => Words::say('NEW_PRODUCTS', 'same', $f['code']), 'value' => 'same'], self::open($page));
        self::assertStringContainsString(Words::NEW_PRODUCT_WHY['barcode_on_item'], $page->text());
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'line_same', $f['code']), $page->text());
        $xp = new \DOMXPath($page->dom());
        self::assertSame(['new', 'none'], array_map(static fn (\DOMElement $b): string => $b->getAttribute('value'),
            iterator_to_array($xp->query('//details[contains(@class, "more")]//button[@form="ap-answer" and @formaction="' . $route . '"]'))), 'the other answers under More');
        self::assertSame('/ui/review/listing/' . $f['lids']['1001'], (string) $xp->evaluate('string(//details[contains(@class, "more")]//a[.="' . Words::NEW_PRODUCTS['pack'] . '"]/@href)'));
        $form = $page->form($route);
        self::assertSame('1', $form['inbox'] ?? null);
        $r = $web->post($route, ['answer' => 'same'] + $form);
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertStringStartsWith(InboxController::PATH . '?', (string) $r->location(), 'back to the inbox');
        $next = $web->follow($r);
        self::assertStringContainsString(Words::say('QUEUE_NOTICE', 'joined', $f['code']), $next->text());
        self::assertSame(self::PATH . '/' . $f['ids']['1002'] . '/answer', self::open($next)['action'], 'the next record opens');
        self::assertSame([$f['item'], 'mapped', 1], [$this->link($f['lids']['1001'])['sku_id'], $this->link($f['lids']['1001'])['status'], $this->link($f['lids']['1001'])['units_per_item']]);
        self::assertSame(['done', 'joined', $user['id']], array_slice(array_values(self::row($f['ids']['1001'])), 0, 3));
        self::assertSame($user['id'], (int) self::$db->value("SELECT decided_by FROM match_decision WHERE listing_id = ? AND action = 'link'", [$f['lids']['1001']]));

        // A new item, on the page: the notice names the item made.
        $page = $web->get(self::PATH);
        $route = self::PATH . '/' . $f['ids']['1002'] . '/answer';
        $r = $web->post($route, ['answer' => 'new'] + $page->form($route));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        $made = $this->link($f['lids']['1002']);
        self::assertSame('mapped', $made['status']);
        self::assertNotContains($made['sku_id'], [$f['item'], $f['close']], 'a new item');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$made['sku_id']]);
        self::assertSame(self::PATH . '?notice=made_new&item=' . $code, $r->location());
        self::assertStringContainsString(Words::say('QUEUE_NOTICE', 'made_new', $code), $web->follow($r)->text());
        self::assertSame(['done', 'made_by_person'], array_slice(array_values(self::row($f['ids']['1002'])), 0, 2));

        // Not stock, from the inbox under More, with a note.
        $route = self::PATH . '/' . $f['ids']['1003'] . '/answer';
        $page = $web->get(InboxController::PATH, ['open' => 'new_products-' . $f['ids']['1003']]);
        self::assertSame([Words::NEW_PRODUCTS['make_new'], 'new'], [self::open($page)['main'], self::open($page)['value']], 'nothing found: a new item is the main answer');
        $r = $web->post($route, ['answer' => 'none', 'note' => 'A page only'] + $page->form($route));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        $after = $web->follow($r);
        self::assertStringContainsString(Words::QUEUE_NOTICE['not_stock'], $after->text());
        self::assertStringContainsString(Words::INBOX['none'], $after->text(), 'nothing is left');
        self::assertSame('landing', $this->link($f['lids']['1003'])['status']);
        self::assertSame(['done', 'not_stock_by_person', $user['id'], 'A page only'], array_values(self::row($f['ids']['1003'])));

        // Done: how each ended and who answered; Answered today lists them.
        $done = $web->get(self::PATH, ['status' => 'resolved']);
        self::assertSame(200, $done->status, $done->describe());
        foreach (['joined', 'made_by_person', 'not_stock_by_person'] as $outcome) {
            self::assertStringContainsString(Words::NEW_PRODUCT_DONE[$outcome] . ' on ', $done->text(), $outcome);
        }
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'note_line', 'A page only'), $done->text());
        self::assertFalse($done->hasForm(self::PATH . '/' . $f['ids']['1003'] . '/answer'), 'a done one has no answer');
        self::assertSame(['New products' => 3], self::kindsShown($web->get(InboxController::PATH, ['show' => 'answered'])));
        self::assertSame(0, self::nav($done)['Approvals']['count']);
    }

    public function testAVariantThatChangedIsRefusedInTheKindsWordsAndNothingIsSaved(): void
    {
        $f = $this->fill();
        $web = $this->signIn($this->uiUser('mapping_lead'));
        $route = self::PATH . '/' . $f['ids']['1001'] . '/answer';
        $page = $web->get(self::PATH);
        $inbox = $web->get(InboxController::PATH, ['open' => 'new_products-' . $f['ids']['1001']]);
        self::$db->exec('UPDATE channel_listing SET map_version = map_version + 1 WHERE id = ?', [$f['lids']['1001']]);

        // On the page: 409, the kind's words, the row as it was.
        $r = $web->post($route, ['answer' => 'same'] + $page->form($route));
        self::assertSame(409, $r->status, $r->describe());
        self::assertStringContainsString(Words::QUEUE_ERROR['map_version_conflict'], $r->text());
        self::assertSame(['to_check', 'barcode_on_item', null], array_slice(array_values(self::row($f['ids']['1001'])), 0, 3));
        self::assertSame('unmapped', $this->link($f['lids']['1001'])['status']);

        // From the inbox: back on the same record, in the same words, the note as typed.
        $r = $web->post($route, ['answer' => 'same', 'note' => 'looked at the box'] + $inbox->form($route));
        self::assertSame(409, $r->status, $r->describe());
        self::assertSame('Banana Ice / 10mg', self::open($r)['title']);
        self::assertStringContainsString(Words::QUEUE_ERROR['map_version_conflict'], (string) (new \DOMXPath($r->dom()))->evaluate('string(//section[contains(@class, "ap-record")]//p[@role="alert"])'));
        self::assertSame('looked at the box', $r->form($route)['note'] ?? null);
        self::assertSame('to_check', self::row($f['ids']['1001'])['state']);

        // A form that is not the page's (no answer, no version) is refused whole.
        $bad = $web->post($route, ['answer' => 'maybe'] + $page->form($route));
        self::assertSame(400, $bad->status);
        self::assertStringContainsString(Words::QUEUE_ERROR['bad_answer'], $bad->text());
        // Drawn again from now, the answer goes through.
        $again = $web->get(self::PATH);
        self::assertSame(303, $web->post($route, ['answer' => 'same'] + $again->form($route))->status);
        self::assertSame('joined', self::row($f['ids']['1001'])['outcome']);
    }

    public function testAConflictIsAMatchingLeadsAndAVariantSetAsideIsDecidedOnItsOwnPage(): void
    {
        $f = $this->fill();
        // Two items look like it (a Conflict suggestion): no "same" answer; a new item or not stock, by a matching lead.
        $lid = $this->profiled($f['shop'], '1004', ['product_title' => 'Elux Legend Nic Salt E-Liquid 10ml', 'variant_title' => 'Cola Ice / 10mg']);
        $this->propose($lid, 'Conflict', $f['close']);
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($f['shop'], [['variant_id' => '1004', 'choice' => 'new', 'pack_of' => null, 'units' => null, 'staff' => ['id' => '17', 'name' => 'Aswin'],
            'chosen_at' => '2026-11-03T10:42:00Z']]);
        $svc->run(true);
        $id = (int) self::$db->value("SELECT id FROM store_choice WHERE external_variant_id = '1004'");
        self::assertSame(['to_check', 'conflict'], array_slice(array_values(self::row($id)), 0, 2));
        $route = self::PATH . '/' . $id . '/answer';
        $mapper = $this->signIn($this->uiUser('mapper'));
        $page = $mapper->get(self::PATH);
        self::assertStringContainsString(Words::NEW_PRODUCT_WHY['conflict'], $page->text());
        $xp = new \DOMXPath($page->dom());
        self::assertSame(['new', 'none'], array_map(static fn (\DOMElement $b): string => $b->getAttribute('value'), iterator_to_array($xp->query('//form[@action="' . $route . '"]//button'))),
            'no "same" answer');
        $r = $mapper->post($route, ['answer' => 'new'] + $page->form($route));
        self::assertSame(403, $r->status, $r->describe());
        self::assertStringContainsString(Words::MATCH_ERROR['lead_required'], $r->text(), 'the matching pages\' words');
        $lead = $this->signIn($this->uiUser('mapping_lead'));
        self::assertSame(303, $lead->post($route, ['answer' => 'new'] + $lead->get(self::PATH)->form($route))->status);
        self::assertSame('made_by_person', self::row($id)['outcome']);

        // Set aside (as the job writes a variant held back or in a spot check): no answer here, on the page or in the inbox; its own page.
        self::$db->exec("UPDATE store_choice SET outcome = 'held', detail = JSON_OBJECT('seen', 'held') WHERE id = ?", [$f['ids']['1002']]);
        $route = self::PATH . '/' . $f['ids']['1002'] . '/answer';
        $page = $mapper->get(self::PATH);
        self::assertFalse($page->hasForm($route));
        $card = '//article[@id="new-products-' . $f['ids']['1002'] . '"]';
        $xp = new \DOMXPath($page->dom());
        self::assertStringContainsString(Words::NEW_PRODUCTS['held_line'], (string) $xp->evaluate('string(' . $card . ')'));
        self::assertSame('/ui/review/listing/' . $f['lids']['1002'], (string) $xp->evaluate('string(' . $card . '//a[.="' . Words::NEW_PRODUCTS['open_page'] . '"]/@href)'));
        $inbox = $mapper->get(InboxController::PATH, ['open' => 'new_products-' . $f['ids']['1002']]);
        self::assertSame(200, $inbox->status, $inbox->describe());
        $xp = new \DOMXPath($inbox->dom());
        self::assertSame(0, $xp->query('//form[@id="ap-answer"]')->length, 'nothing to answer here');
        self::assertSame('/ui/review/listing/' . $f['lids']['1002'], (string) $xp->evaluate('string(//section[contains(@class, "ap-record")]//a[contains(@class, "primary")]/@href)'),
            'the main action is its own page');
        self::assertStringContainsString(Words::NEW_PRODUCTS['held_line'], $inbox->text());
        // A refusal of an answer to it (StoreChoices::answer(), 409 one_at_a_time) says the same.
        self::assertSame(Words::QUEUE_ERROR['one_at_a_time'], \CW\Ui\Controller\StoreQueuesController::plain(new \CW\CwException('one_at_a_time', 'set aside', 409)));
    }

    public function testWhoDoesNotAnswerSeesNoAnswerAndTheRouteRefusesThem(): void
    {
        $f = $this->fill();
        $route = self::PATH . '/' . $f['ids']['1001'] . '/answer';
        $sc = $this->signIn($this->uiUser('stock_controller'));
        self::assertArrayNotHasKey('New products', self::kindsShown($sc->get(InboxController::PATH)), 'a stock controller does not answer them');
        $look = $sc->get(self::PATH);
        self::assertSame(200, $look->status);
        self::assertFalse($look->hasForm($route));
        $fields = ['answer' => 'same', 'version' => (string) $this->version($f['lids']['1001']), 'proposal' => ''];
        self::assertSame(403, $sc->post($route, ['csrf' => $this->token($sc)] + $fields)->status, 'the route needs mapping.decide');
        $mapper = $this->signIn($this->uiUser('mapper'));
        self::assertSame(403, $mapper->post($route, $fields)->status, 'no token');
        self::assertSame(403, $mapper->post($route, ['csrf' => 'forged'] + $fields)->status, 'a forged token');
        self::assertSame(3, (new StoreChoices(self::$db, $this->ds))->openCount(), 'nothing was answered');
    }

    public function testTheSameDetailsAndAnExistingItemShowInTheStoresWordsWithTheMainAnswer(): void
    {
        // SX6 / SX8 (CW-1138): an item with the same details is the main answer; an existing item the store named that is not an item waits too.
        $shop = $this->site('vapeandgo');
        $item = $this->item('legacy', 12, 'Elux Legend Nic Salt - Lemon & Lime - 10ml - 5mg');
        self::$db->exec("UPDATE sku SET brand = 'Elux Nic Salt (Legend Salts) E-Liquids', flavour = 'lemon lime', strength_mg = 5, volume_ml = 10, form = 'nic_salt', "
            . "nic_type = 'salt', line = 'elux legend' WHERE id = ?", [$item]);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        $this->profiled($shop, '2001', ['product_title' => 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'variant_title' => 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml - 5mg',
            'brand' => 'Elux Legend']);
        $this->profiled($shop, '2002', ['product_title' => 'Something', 'variant_title' => 'Something 10ml']);
        $svc = new StoreChoices(self::$db, $this->ds);
        $who = ['staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-11-03T10:42:00Z'];
        $svc->receive($shop, [['variant_id' => '2001', 'choice' => 'new'] + $who, ['variant_id' => '2002', 'choice' => 'existing', 'pack_of' => 'CW-999998'] + $who]);
        $svc->run(true);
        $ids = [];
        foreach (['2001', '2002'] as $v) {
            $ids[$v] = (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$shop->channelId, $v]);
        }
        $page = $this->signIn($this->uiUser('mapper'))->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe());
        $text = $page->text();
        self::assertStringContainsString(Words::NEW_PRODUCT_WHY['same_features'], $text);
        self::assertStringContainsString(Words::NEW_PRODUCT_WHY['no_such_item'], $text);
        self::assertStringContainsString(Words::say('NEW_PRODUCTS', 'chosen', 'Aswin', Words::say('NEW_PRODUCTS', 'choice_existing', 'CW-999998')), $text);
        $xp = new \DOMXPath($page->dom());
        $main = static fn (int $id): string => trim((string) $xp->evaluate('string(//form[@action="' . self::PATH . '/' . $id . '/answer"]//button[contains(@class, "primary")])'));
        self::assertSame(Words::say('NEW_PRODUCTS', 'same', $code), $main($ids['2001']), 'the item with the same details is the main answer');
        self::assertSame(Words::NEW_PRODUCTS['make_new'], $main($ids['2002']));
        self::assertSame('12', trim((string) $xp->evaluate('string(//article[@id="new-products-' . $ids['2001'] . '"]//dt[.="' . Words::NEW_PRODUCTS['on_hand']
            . '"]/following-sibling::dd[1])')));
    }

    public function testCw1333ANearlyTheSameItemSaysWhatDiffersAndANewItemIsTheMainAnswer(): void
    {
        $shop = $this->site('vapeandgo');
        $who = ['choice' => 'new', 'staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-12-24T10:42:00Z'];
        $items = $codes = $lids = $ids = [];
        foreach (['Silver', 'Blue', 'Red'] as $i => $colour) {
            $items[$colour] = $this->item('legacy', 6 + $i, "VooPoo PnP RTA Pod Tank - {$colour}");
            self::$db->exec("UPDATE sku SET brand = 'VooPoo', flavour = ?, form = 'prefilled_pod', line = 'voopoo pnp rta tank' WHERE id = ?", [strtolower($colour), $items[$colour]]);
            $codes[$colour] = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$items[$colour]]);
            $lids[$colour] = $this->profiled($shop, (string) (3001 + $i), ['product_title' => 'VooPoo PnP Pod Tank', 'variant_title' => "VooPoo PnP Pod Tank - {$colour}", 'brand' => 'VooPoo']);
        }
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, array_map(static fn (string $v): array => ['variant_id' => $v] + $who, ['3001', '3002', '3003']));
        $svc->run(true);
        foreach (array_keys($lids) as $i => $colour) {
            $ids[$colour] = (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$shop->channelId, (string) (3001 + $i)]);
            self::assertSame(['to_check', 'same_features'], array_slice(array_values(self::row($ids[$colour])), 0, 2), $colour);
        }
        // the last one as a row of the version before: no look and no difference kept with it
        self::$db->exec("UPDATE store_choice SET detail = JSON_REMOVE(detail, '$.look', '$.diff') WHERE id = ?", [$ids['Red']]);

        $user = $this->uiUser('mapper');
        $web = $this->signIn($user);
        $page = $web->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        $xp = new \DOMXPath($page->dom());
        self::assertStringNotContainsString(Words::NEW_PRODUCT_WHY['same_features'], $page->text());
        foreach ($ids as $colour => $id) {
            $card = '//article[@id="new-products-' . $id . '"]';
            $text = (string) preg_replace('/\s+/', ' ', (string) $xp->evaluate('string(' . $card . ')'));
            self::assertStringContainsString("Nearly the same as {$codes[$colour]}", $text, $colour);
            self::assertStringContainsString("Different: {$codes[$colour]} says RTA, this one does not.", $text, $colour);
            $buttons = array_map(static fn (\DOMElement $b): array => [$b->getAttribute('value'), trim($b->textContent), str_contains($b->getAttribute('class'), 'primary')],
                iterator_to_array($xp->query($card . '//form//button')));
            self::assertSame([['new', 'Make a new item', true], ['same', "It is the same: use {$codes[$colour]}", false]], array_slice($buttons, 0, 2), $colour);
            self::assertSame('none', $buttons[2][0], $colour);
        }

        // Waiting for you: the list's line, what differs, the filled button makes a new item, the plain one beside it uses the item found.
        $route = self::PATH . '/' . $ids['Silver'] . '/answer';
        $inbox = $web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['Silver']]);
        self::assertSame(['main' => 'Make a new item', 'value' => 'new'], array_slice(self::open($inbox), 2));
        $xp = new \DOMXPath($inbox->dom());
        self::assertStringContainsString("Nearly the same as {$codes['Silver']}", (string) $xp->evaluate('string(//section[contains(@class, "ap-list")]//a[@aria-current="true"])'));
        self::assertStringContainsString("Different: {$codes['Silver']} says RTA, this one does not.", $inbox->text());
        $second = $xp->query('//div[@class="ap-actions"]/button[not(contains(@class, "primary"))]');
        self::assertSame(1, $second->length);
        self::assertSame(['answer', 'same', "It is the same: use {$codes['Silver']}"],
            [$second->item(0)->getAttribute('name'), $second->item(0)->getAttribute('value'), trim((string) $second->item(0)->textContent)]);
        self::assertSame('new', (string) $xp->evaluate('string(//form[@id="ap-answer"]/button[1]/@value)'), 'Enter sends the main answer');
        self::assertSame(['none'], array_map(static fn (\DOMElement $b): string => $b->getAttribute('value'),
            iterator_to_array($xp->query('//details[contains(@class, "more")]//button[@form="ap-answer"]'))), 'under More: not stock');

        // "It is the same": linked to the item found. "Make a new item": its own item.
        $r = $web->post($route, ['answer' => 'same'] + $inbox->form($route));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame([$items['Silver'], 'mapped', 1], [$this->link($lids['Silver'])['sku_id'], $this->link($lids['Silver'])['status'], $this->link($lids['Silver'])['units_per_item']]);
        self::assertSame(['done', 'joined', $user['id']], array_slice(array_values(self::row($ids['Silver'])), 0, 3));
        foreach (['Blue', 'Red'] as $colour) {
            $route = self::PATH . '/' . $ids[$colour] . '/answer';
            $r = $web->post($route, ['answer' => 'new'] + $web->get(self::PATH)->form($route));
            self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
            self::assertSame(['done', 'made_by_person'], array_slice(array_values(self::row($ids[$colour])), 0, 2), $colour);
            self::assertNotSame($items[$colour], $this->link($lids[$colour])['sku_id'], $colour);
        }
        self::assertStringNotContainsString('Nearly the same', $web->get(self::PATH, ['status' => 'resolved'])->text(), 'a done row says how it ended');
    }

    public function testCw1333TheWordsOfADifferenceSayWhichSideSaysWhat(): void
    {
        $say = static function (array $diff): ?string {
            $m = new \ReflectionMethod(\CW\Ui\Controller\StoreQueuesController::class, 'difference');
            return $m->invoke(null, $diff, 'CW-002039');
        };
        self::assertSame('Different: 1.2ohm here, 0.8ohm there.', $say(['values' => [['1.2ohm', '0.8ohm']]]));
        self::assertSame('Different: this one says Black Edition, CW-002039 does not.', $say(['here' => ['Black Edition']]));
        self::assertSame('Different: CW-002039 says RTA, pack of 2, this one does not.', $say(['there' => ['RTA'], 'values' => [[null, 'pack of 2']]]));
        self::assertSame('Different: this one says X, CW-002039 says Tank.', $say(['here' => ['X'], 'there' => ['Tank']]));
        self::assertSame('Different: this one says Strawberry Ice once more than CW-002039.', $say(['twice_here' => ['Strawberry Ice']]));
        self::assertSame('Different: CW-002039 says Black once more than this one.', $say(['twice_there' => ['Black']]));
        // the cards and the page, where the names say nothing of it
        self::assertSame('Different: this one is pods, CW-002039 is a kit.', $say(['cards' => [['kind', 'pod_refill', 'kit']]]));
        self::assertSame('Different: 10mg here, 20mg there; nic salt here, freebase there.', $say(['values' => [['10mg', '20mg']], 'cards' => [['nic', 'salt', 'freebase']]]));
        self::assertSame('Different: the flavour is cherry ice here, peach ice there.', $say(['cards' => [['flavour', 'cherry ice', 'peach ice']]]));
        self::assertSame('Different: the brand is Elux here, IVG there.', $say(['cards' => [['brand', 'Elux', 'IVG']]]));
        self::assertSame('Different: this one\'s page says Pro 2, CW-002039 does not.', $say(['cards' => [['page', 'Pro 2', null]]]));
        self::assertSame('Different: this one is a disposable, CW-002039 is pods; this one says X, CW-002039 does not.', $say(['here' => ['X'], 'cards' => [['kind', 'disposable', 'pod_refill']]]));
        self::assertNull($say([]));
        self::assertNull($say(['here' => 'broken', 'values' => ['broken', [1, 2]]]), 'a detail that is not ours is not said');
    }

    public function testCw1333WhatTheCardsTellApartIsSaidAndANewItemIsTheMainAnswerOnBothPages(): void
    {
        // A 10mg option waits beside the 10mg item, an option of pods beside the pods; then the items' cards are put right in CW (20mg, a kit) and neither
        // name says so: "Yes, the same" was still the filled answer.
        $shop = $this->site('vapeandgo');
        $who = ['choice' => 'new', 'staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-12-29T10:42:00Z'];
        $legend = $this->item('legacy', 12, 'Elux Legend Nic Salt - Lemon & Lime - 10ml');
        self::$db->exec("UPDATE sku SET brand = 'Elux Nic Salt (Legend Salts) E-Liquids', flavour = 'lemon lime', strength_mg = 10, volume_ml = 10, form = 'nic_salt', nic_type = 'salt', "
            . "line = 'elux legend' WHERE id = ?", [$legend]);
        $mango = $this->item('legacy', 3, 'Triple Mango Lost Mary BM6000 20mg');
        self::$db->exec("UPDATE sku SET brand = 'Lost Mary', flavour = 'triple mango', strength_mg = 20, form = 'prefilled_pod', line = 'lost mary 6000' WHERE id = ?", [$mango]);
        foreach ([['5001', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend Lemon & Lime Nic Salt E-liquid 10ml', 'Elux Legend', 'Nicotine Strength', '10mg'],
            ['5002', 'Lost Mary BM6000 Pods', 'Lost Mary BM6000 Pods - Triple Mango 20mg', 'Lost Mary', 'Flavour', 'Triple Mango']] as [$v, $product, $title, $brand, $name, $value]) {
            self::$db->exec('UPDATE listing_profile SET attributes = ? WHERE listing_id = ?', [json_encode(['items' => [['name' => $name, 'value' => $value, 'is_variable' => 1]]], JSON_THROW_ON_ERROR),
                $this->profiled($shop, $v, ['product_title' => $product, 'variant_title' => $title, 'brand' => $brand])]);
        }
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '5001'] + $who, ['variant_id' => '5002'] + $who]);
        $svc->run(true);
        $ids = $codes = [];
        foreach (['5001' => $legend, '5002' => $mango] as $v => $item) {
            $ids[$v] = (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$shop->channelId, (string) $v]);
            $codes[$v] = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
        }
        $web = $this->signIn($this->uiUser('mapper'));
        $page = $web->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        foreach ($ids as $v => $id) {
            self::assertSame(['same', Words::say('NEW_PRODUCTS', 'same', $codes[$v]), true], self::buttons($page, $id)[0], "{$v}: the same, as long as the cards say so");
        }

        self::$db->exec('UPDATE sku SET strength_mg = 20 WHERE id = ?', [$legend]);
        self::$db->exec("UPDATE sku SET form = 'pod_kit' WHERE id = ?", [$mango]);
        $page = $web->get(self::PATH);
        $said = ['5001' => 'Different: 10mg here, 20mg there.', '5002' => "Different: this one is pods, {$codes['5002']} is a kit."];
        foreach ($ids as $v => $id) {
            $text = (string) preg_replace('/\s+/', ' ', (string) (new \DOMXPath($page->dom()))->evaluate('string(//article[@id="new-products-' . $id . '"])'));
            self::assertStringContainsString("Nearly the same as {$codes[$v]}", $text, (string) $v);
            self::assertStringContainsString($said[$v], $text, (string) $v);
            self::assertSame([['new', 'Make a new item', true], ['same', "It is the same: use {$codes[$v]}", false]], array_slice(self::buttons($page, $id), 0, 2), (string) $v);

            $inbox = $web->get(InboxController::PATH, ['open' => 'new_products-' . $id]);
            self::assertSame(200, $inbox->status, $inbox->describe() . ' ' . implode(' | ', self::$log));
            self::assertSame(['main' => 'Make a new item', 'value' => 'new'], array_slice(self::open($inbox), 2), (string) $v);
            self::assertStringContainsString($said[$v], $inbox->text(), (string) $v);
        }
    }

    /** The buttons of a row on the page: value, text, filled. @return list<array{0: string, 1: string, 2: bool}> */
    private static function buttons(UiResponse $page, int $id): array
    {
        return array_map(static fn (\DOMElement $b): array => [$b->getAttribute('value'), trim($b->textContent), str_contains($b->getAttribute('class'), 'primary')],
            iterator_to_array((new \DOMXPath($page->dom()))->query('//article[@id="new-products-' . $id . '"]//form//button')));
    }

    public function testCw1333TheFilledButtonIsTheItemWhenOnlyTheStateOfTheStockDiffersOrItsNameSaysTheSame(): void
    {
        $shop = $this->site('vapeandgo');
        $who = ['choice' => 'new', 'staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-12-24T10:42:00Z'];
        $code = static fn (int $id): string => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$id]);
        $expired = $this->item('legacy', 6, 'VooPoo PnP Pod Tank - Silver');
        self::$db->exec("UPDATE sku SET brand = 'VooPoo', flavour = 'silver', form = 'prefilled_pod', line = 'voopoo pnp tank' WHERE id = ?", [$expired]);
        $old = $this->item('legacy', 8, 'VooPoo PnP Pod Tank - Blue (Expired)');
        self::$db->exec("UPDATE sku SET brand = 'VooPoo', flavour = 'blue', form = 'prefilled_pod', line = 'voopoo pnp tank' WHERE id = ?", [$old]);
        $named = $this->item('legacy', 7, 'Uwell Caliburn A3 Pod Kit - Black');
        self::$db->exec("UPDATE sku SET brand = 'Uwell', flavour = 'black', form = 'pod_kit', line = 'caliburn a3' WHERE id = ?", [$named]);
        $lids = ['4001' => $this->profiled($shop, '4001', ['product_title' => 'VooPoo PnP Pod Tank', 'variant_title' => 'VooPoo PnP Pod Tank - Silver (Expired)', 'brand' => 'VooPoo']),
            '4004' => $this->profiled($shop, '4004', ['product_title' => 'VooPoo PnP Pod Tank', 'variant_title' => 'VooPoo PnP Pod Tank - Blue', 'brand' => 'VooPoo']),
            '4002' => $this->profiled($shop, '4002', ['product_title' => 'Uwell Caliburn A3 Vape Pod Kit', 'variant_title' => 'Uwell Caliburn A3 Vape Pod Kit - Black', 'brand' => 'Uwell'])];
        // (the item's very name but for a sign; its card is wrong: the name says e-liquid)
        $ivg = $this->item('legacy', 9, 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml - 3mg');
        self::$db->exec("UPDATE sku SET brand = 'IVG Nic Salts', flavour = 'strawberry sensation original', strength_mg = 3, volume_ml = 10, form = 'e_liquid', nic_type = 'salt', line = 'ivg' WHERE id = ?", [$ivg]);
        $this->profiled($shop, '4005', ['product_title' => 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml', 'variant_title' => 'Strawberry Sensation 50/50 Original E-Liquid by IVG 10ml | 3mg',
            'brand' => 'IVG']);
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '4001'] + $who, ['variant_id' => '4002'] + $who, ['variant_id' => '4004'] + $who, ['variant_id' => '4005'] + $who]);
        $svc->run(true);
        $ids = [];
        foreach (['4001', '4002', '4004', '4005'] as $v) {
            $ids[$v] = (int) self::$db->value('SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ?', [$shop->channelId, $v]);
        }
        $web = $this->signIn($this->uiUser('mapper'));
        $page = $web->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));

        // The item found is the expired stock, the option is not: a new item is the main answer, as for any other difference.
        self::assertStringContainsString("Different: {$code($old)} says Expired, this one does not.", $page->text());
        self::assertSame([['new', 'Make a new item', true], ['same', "It is the same: use {$code($old)}", false]], array_slice(self::buttons($page, $ids['4004']), 0, 2));
        // The option is the expired stock: what differs is said, the item found is the main answer, a new item the plain button beside it, on both pages.
        self::assertStringContainsString("Different: this one says Expired, {$code($expired)} does not.", $page->text());
        self::assertSame([['same', "It is the same: use {$code($expired)}", true], ['new', 'Make a new item', false]], array_slice(self::buttons($page, $ids['4001']), 0, 2));
        $inbox = $web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['4001']]);
        self::assertSame(['main' => "It is the same: use {$code($expired)}", 'value' => 'same'], array_slice(self::open($inbox), 2));
        $second = (new \DOMXPath($inbox->dom()))->query('//div[@class="ap-actions"]/button[not(contains(@class, "primary"))]');
        self::assertSame([1, 'new', 'Make a new item'], [$second->length, $second->item(0)?->getAttribute('value'), trim((string) $second->item(0)?->textContent)]);
        $route = self::PATH . '/' . $ids['4001'] . '/answer';
        $r = $web->post($route, ['answer' => 'same'] + $inbox->form($route));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame($expired, $this->link($lids['4001'])['sku_id']);

        // The name in other words: said as a very close name, the item found is the main answer.
        self::assertStringContainsString(Words::NEW_PRODUCT_WHY['close_name'], $page->text());
        self::assertSame(['same', Words::say('NEW_PRODUCTS', 'same', $code($named)), true], self::buttons($page, $ids['4002'])[0]);
        self::assertSame(['main' => Words::say('NEW_PRODUCTS', 'same', $code($named)), 'value' => 'same'],
            array_slice(self::open($web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['4002']])), 2));
        self::assertSame(['same', Words::say('NEW_PRODUCTS', 'same', $code($ivg)), true], self::buttons($page, $ids['4005'])[0], 'the item\'s very name: its wrong card does not turn the answer');
        self::assertSame(['main' => Words::say('NEW_PRODUCTS', 'same', $code($ivg)), 'value' => 'same'],
            array_slice(self::open($web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['4005']])), 2));
    }

    public function testCw1333AWaitingOptionThatLostItsTitleDoesNotTakeThePagesDown(): void
    {
        $shop = $this->site('vapeandgo');
        $item = $this->item('legacy', 6, 'VooPoo PnP RTA Pod Tank - Silver');
        self::$db->exec("UPDATE sku SET brand = 'VooPoo', flavour = 'silver', form = 'prefilled_pod', line = 'voopoo pnp rta tank' WHERE id = ?", [$item]);
        $lid = $this->profiled($shop, '4003', ['product_title' => 'VooPoo PnP Pod Tank', 'variant_title' => 'VooPoo PnP Pod Tank - Silver', 'brand' => 'VooPoo']);
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '4003', 'choice' => 'new', 'staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-12-24T10:42:00Z']]);
        $svc->run(true);
        // a row of the version before (no look kept with it), and the shop sent the option again without a title
        self::$db->exec("UPDATE store_choice SET detail = JSON_REMOVE(detail, '$.look', '$.diff')");
        self::$db->exec('UPDATE listing_profile SET product_title = NULL, variant_title = NULL WHERE listing_id = ?', [$lid]);
        $id = (int) self::$db->value('SELECT id FROM store_choice');
        $web = $this->signIn($this->uiUser('mapper'));
        foreach ([$web->get(self::PATH), $web->get(InboxController::PATH), $web->get(InboxController::PATH, ['open' => 'new_products-' . $id])] as $page) {
            self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
            self::assertStringContainsString(Words::LISTING['no_title'], $page->text());
            self::assertStringNotContainsString('Different:', $page->text());
        }
    }

    public function testCw1333AnOptionOfTheItemsExactNameThatChoseAnotherStrengthIsNotOfferedAsTheSame(): void
    {
        // Real (shop 3's options 11969 to 11974): the item's exact name, which says no strength; the option chose 10mg, the item's card says 20mg. Beside it one
        // whose card agrees.
        $shop = $this->site('vapeandgo');
        $who = ['choice' => 'new', 'staff' => ['id' => '17', 'name' => 'Aswin'], 'chosen_at' => '2026-12-30T10:42:00Z'];
        $rows = ['6001' => ['Cherry Berry', 20], '6002' => ['Fruit Punch', 10]];
        foreach ($rows as $v => [$flavour, $mg]) {
            $name = "{$flavour} SKE Bar 15K Prefilled Pods";
            $item = $this->item('legacy', 5, $name);
            self::$db->exec("UPDATE sku SET brand = 'SKE Crystal Bar', flavour = ?, strength_mg = ?, form = 'prefilled_pod', puffs = 15000 WHERE id = ?", [strtolower($flavour), $mg, $item]);
            $codes[$v] = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$item]);
            $lids[$v] = $this->profiled($shop, (string) $v, ['product_title' => 'SKE Bar 15k Prefilled Pods', 'variant_title' => $name, 'brand' => 'SKE Crystal Bar']);
            self::$db->exec('UPDATE listing_profile SET attributes = ? WHERE listing_id = ?',
                [json_encode(['items' => [['name' => 'Nicotine Strength', 'value' => '10mg', 'is_variable' => 1]]], JSON_THROW_ON_ERROR), $lids[$v]]);
        }
        $svc = new StoreChoices(self::$db, $this->ds);
        $svc->receive($shop, [['variant_id' => '6001'] + $who, ['variant_id' => '6002'] + $who]);
        $svc->run(true);
        foreach (array_keys($rows) as $v) {
            $ids[$v] = (int) self::$db->value("SELECT id FROM store_choice WHERE channel_id = ? AND external_variant_id = ? AND outcome = 'same_name'", [$shop->channelId, (string) $v]);
            self::assertGreaterThan(0, $ids[$v], "{$v} waits by its exact name");
        }
        $web = $this->signIn($this->uiUser('mapper'));
        $page = $web->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        $inbox = $web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['6001']]);
        self::assertSame(200, $inbox->status, $inbox->describe() . ' ' . implode(' | ', self::$log));

        $text = (string) preg_replace('/\s+/', ' ', (string) (new \DOMXPath($page->dom()))->evaluate('string(//article[@id="new-products-' . $ids['6001'] . '"])'));
        foreach ([$text, $inbox->text()] as $said) {
            self::assertStringContainsString("Nearly the same as {$codes['6001']}", $said);
            self::assertStringContainsString('Different: 10mg here, 20mg there.', $said);
        }
        self::assertSame([['new', 'Make a new item', true], ['same', "It is the same: use {$codes['6001']}", false]], array_slice(self::buttons($page, $ids['6001']), 0, 2));
        self::assertSame(['main' => 'Make a new item', 'value' => 'new'], array_slice(self::open($inbox), 2));

        // the card agrees: the exact name is the main answer, as before
        self::assertSame(['same', Words::say('NEW_PRODUCTS', 'same', $codes['6002']), true], self::buttons($page, $ids['6002'])[0]);
        self::assertSame(['main' => Words::say('NEW_PRODUCTS', 'same', $codes['6002']), 'value' => 'same'],
            array_slice(self::open($web->get(InboxController::PATH, ['open' => 'new_products-' . $ids['6002']])), 2));

        // the filled answer, sent from the inbox, makes the 10mg item
        $items = (int) self::$db->value('SELECT COUNT(*) FROM sku');
        $route = self::PATH . '/' . $ids['6001'] . '/answer';
        $r = $web->post($route, ['answer' => self::open($inbox)['value']] + $inbox->form($route));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame($items + 1, (int) self::$db->value('SELECT COUNT(*) FROM sku'));
        self::assertNotSame($codes['6001'], (string) self::$db->value('SELECT s.code FROM channel_listing cl JOIN sku s ON s.id = cl.sku_id WHERE cl.id = ?', [$lids['6001']]));
    }
}
