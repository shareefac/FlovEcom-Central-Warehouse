<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Company\CompanyDetails;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * Sales › Trade sales › Take back (CW-1259, 0101; docs/decisions.md PH22-PH30) through the real /ui kernel as cw_app, with the production
 * document types: the Show choice beside Trade sales and who sees it; a take-back started once however often the form is sent, an item added
 * at our buying price (shown beside the line), the price changed in the table and made final in the same form, the form sent again refused
 * with nothing booked twice, a form drawn before someone's save refused; the balance below nothing said plainly and its entry leading back;
 * the credit note PDF refused until the company details are confirmed, then printed; the cancellation; staff 1 and staff 2's jobs of
 * production keep it; every POST needs its job and the CSRF token.
 */
final class TakebackScreensTest extends KernelUiTestCase
{
    private const BASE = '/ui/stock/handovers/takeback';

    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    /** Posts a page's form (its fields as drawn, with $over). @param array<string, string> $over */
    private function submit(KernelBrowser $web, string $page, string $action, array $over = []): UiResponse
    {
        $p = $web->get($page);
        self::assertSame(200, $p->status, $p->describe() . ' ' . implode(' | ', self::$log));
        $form = $p->form($action, true);
        self::assertNotSame([], $form, "no {$action} form: " . $p->describe());
        return $web->post($action, $over + $form);
    }

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    private function customer(string $name, string $vat = 'S'): int
    {
        return (int) self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('unit', ?, ?, 'test')", [$name, $vat]);
    }

    /** A take-back started through its form (FormOnce); its page's path. */
    private function started(KernelBrowser $web, int $cp): string
    {
        $r = $web->post(self::BASE, ['counterparty' => (string) $cp] + $web->get(self::BASE)->form(self::BASE, true));
        self::assertSame(303, $r->status, $r->describe());
        return (string) parse_url((string) $r->location(), PHP_URL_PATH);
    }

    public function testTheShowChoiceAndWhoSeesIt(): void
    {
        $desk = $this->signIn($this->uiUser('purchasing_desk'));
        $list = $desk->get(self::BASE);
        self::assertSame(200, $list->status, $list->describe());
        self::assertSame(['Sales', 'Trade sales'], [self::currentSection($list), self::currentTab($list)]);
        $seg = self::segments($list);
        self::assertSame(['Trade sales', 'Take back'], array_column($seg, 'label'));
        self::assertSame([false, true], array_column($seg, 'current'), 'Take back is the page shown');
        self::assertSame('/ui/stock/handovers', $seg[0]['href']);
        self::assertStringContainsString(Words::TAKEBACK['none'], $list->text());
        self::assertSame(['/ui/stock/handovers/takeback#new'], array_map(static fn (\DOMElement $a): string => $a->getAttribute('href'),
            iterator_to_array(self::xp($list)->query('//header[contains(@class, "page-head")]//a[contains(@class, "btn primary")]') ?: [])), 'the head\'s create button: '
            . Words::NEW['takebacks']);
        self::assertStringContainsString(Words::TAKEBACK['no_customers_text'], $list->text(), 'no customer yet: add one first');
        // From the hand-overs' list, the choice leads here.
        self::assertSame(self::BASE, array_column(self::segments($desk->get('/ui/stock/handovers')), 'href', 'label')['Take back']);
        // A buyer reads take-backs and keeps none; a viewer and admin open none of it.
        $buyer = $this->signIn($this->uiUser('buyer'));
        $b = $buyer->get(self::BASE);
        self::assertSame(200, $b->status);
        self::assertFalse($b->hasForm(self::BASE));
        self::assertStringContainsString(sprintf(Words::UI['look_only'], Words::whoCan('doc.TRB.post')), $b->text());
        foreach (['viewer', 'admin'] as $role) {
            self::assertSame(403, $this->signIn($this->uiUser($role))->get(self::BASE)->status, $role);
        }
        // Its rules are on the Approval rules page like every kind's (all off: the owner wants no approval step).
        $rules = $buyer->get('/ui/reference/approvals');
        self::assertSame(200, $rules->status, $rules->describe());
        self::assertNotNull(self::xp($rules)->query('//article[@id="rule-TRB"]')->item(0), 'the take-backs\' rule');
        self::assertStringContainsString(Words::DOC_TYPES['TRB'], $rules->text());
    }

    public function testATakeBackFromTheFormToTheCreditNote(): void
    {
        $sku = $this->item('strict', 5, 'Zeta liquid 10ml');
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, 21000, 'none', '2026-11-16', '2026-11-16')", [$sku]);
        $cp = $this->customer('Unit 6');
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $list = $web->get(self::BASE);
        $start = ['counterparty' => (string) $cp] + $list->form(self::BASE, true);
        $r = $web->post(self::BASE, $start);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame($r->location(), $web->post(self::BASE, $start)->location(), 'one draft however often the form is sent');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM document WHERE doc_type = 'TRB'"));
        $page = (string) parse_url((string) $r->location(), PHP_URL_PATH);
        self::assertStringStartsWith(self::BASE . '/', $page);
        $id = (int) basename($page);
        self::assertStringContainsString(Words::TAKEBACK_NOTICE['created'], $web->follow($r)->text());
        // The item without a price: our buying price (£2.10), shown beside the line.
        $r = $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '4', 'price' => '']);
        self::assertSame(303, $r->status, $r->describe());
        $draft = $web->follow($r);
        self::assertStringContainsString(Words::say('TAKEBACK_NOTICE', 'added', 4, 1), $draft->text());
        self::assertStringContainsString(Words::say('TAKEBACK', 'line_buying', '£2.10'), $draft->text());
        self::assertSame('2.1', $draft->form($page . '/lines', true)['p_1'] ?? null, 'the price box starts at the buying price');
        self::assertStringContainsString(Words::TAKEBACK['final_does'], $draft->text());
        self::assertStringContainsString(Words::TAKEBACK['f_customer'], $draft->text());
        // A form drawn before someone else's save is refused, nothing saved.
        $stale = $draft->form($page . '/lines', true);
        self::assertSame(303, $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '1', 'price' => '9.99'])->status);
        $refused = $web->post($page . '/lines', ['action' => 'post', 'p_1' => '1.50'] + $stale);
        self::assertSame(409, $refused->status, $refused->describe());
        self::assertSame('draft', (string) self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        // The price changed in the table (worn boxes: £1.50) and made final in the same form; the line added meanwhile removed.
        $fresh = $web->get($page)->form($page . '/lines', true);
        $final = ['action' => 'post', 'p_1' => '1.50', 'x_2' => '1'] + $fresh;
        $r = $web->post($page . '/lines', $final);
        self::assertSame(303, $r->status, $r->describe());
        self::assertStringContainsString(Words::say('TAKEBACK_NOTICE', 'posted', 'TRB-000001'), $web->follow($r)->text());
        $again = $web->post($page . '/lines', $final);
        self::assertSame(409, $again->status, $again->describe());
        self::assertStringContainsString(Words::TAKEBACK_ERROR['not_draft'], $again->text());
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$id]), 'booked once');
        self::assertSame(9, (int) self::$db->value("SELECT on_hand FROM stock_balance WHERE sku_id = ? AND warehouse_id = (SELECT id FROM warehouse WHERE code = 'MAIN')", [$sku]));
        // 4 x 1.50 = 6.00 + 20% = 7.20 off: below nothing, said plainly, and the entry leads back to the take-back.
        $bal = $web->get('/ui/stock/handovers/balances');
        self::assertStringContainsString('-£7.20', $bal->text());
        self::assertStringContainsString(Words::BALANCE['credit'], $bal->text());
        self::assertSame(1, self::xp($bal)->query('//a[@href="' . $page . '"][contains(., "' . Words::say('BALANCE_KIND', 'takeback', 'TRB-000001') . '")]')->length);
        // The credit note: refused in words until the company details are confirmed (as the invoice), then printed.
        $pdf = $web->get($page . '/pdf');
        self::assertSame(409, $pdf->status);
        self::assertStringContainsString(Words::TAKEBACK_ERROR['company_not_confirmed_posted'], $pdf->text());
        $svc = new CompanyDetails(self::$db);
        $owner = $this->staffUser('reviewer');
        $c = $svc->save($owner, $svc->current()['version'], ['legal_name' => 'Example Vapes Ltd', 'company_number' => '01234567', 'address' => "1 High Street\nLeeds LS1 1AA",
            'vat_registered' => 'yes', 'vat_number' => 'GB123456782', 'vat_code' => 'S', 'email' => 'buying@example.co.uk', 'delivery_address' => "Unit 4\nLeeds LS2 2BB"]);
        $svc->confirm($owner, $c['version']);
        $r = $this->submit($web, $page, $page . '/copy');
        self::assertSame(303, $r->status, $r->describe());
        $copy = (string) parse_url((string) $r->location(), PHP_URL_PATH);
        self::assertStringStartsWith(self::BASE . '/', $copy);
        self::assertStringContainsString(Words::TAKEBACK_NOTICE['copied'], $web->follow($r)->text());
        self::assertSame(303, $this->submit($web, $copy, $copy . '/lines', ['action' => 'post'])->status);
        $view = $web->get($copy);
        self::assertSame(1, self::xp($view)->query('//a[@href="' . $copy . '/pdf"][contains(., "' . Words::TAKEBACK['pdf'] . '")]')->length, 'the credit note is its main action');
        $inv = $web->get($copy . '/pdf');
        self::assertSame(200, $inv->status, $inv->describe());
        self::assertSame('application/pdf', $inv->header('content-type'));
        self::assertStringStartsWith('%PDF-', $inv->body);
        self::assertSame(409, $web->get('/ui/documents/' . $id . '/pdf')->status, 'the generic record PDF holds to the credit note\'s rule');
        // The cancellation of the first: the stock leaves again, the amount is back on.
        $r = $this->submit($web, $page, $page . '/reverse', ['reason_code' => 'entered_in_error']);
        self::assertSame(303, $r->status, $r->describe());
        self::assertStringContainsString(Words::say('TAKEBACK_NOTICE', 'reversed', 'TRB-000003'), $web->follow($r)->text());
        self::assertSame('-7.20', (new \CW\Handovers\CounterpartyAccounts(self::$db))->balance($cp), 'only the copy\'s 7.20 off now');
        // The list and its download; a hand-over page never opens a take-back.
        self::assertStringContainsString('TRB-000002', $web->get(self::BASE)->text());
        $csv = $web->get(self::BASE . '.csv');
        self::assertSame(200, $csv->status);
        self::assertStringContainsString('TRB-000002', $csv->body);
        self::assertSame(404, $web->get('/ui/stock/handovers/' . $id)->status, 'a hand-over page never opens a take-back');
    }

    /** Lesson 21: staff 1 and staff 2 (their jobs on production, read 11 Dec 2026) both start and finish a take-back on the screens. */
    public function testStaffOneAndTwoKeepTakeBacks(): void
    {
        $sku = $this->item('legacy', 0, 'Staff item');
        $cp = $this->customer('Unit 7', 'Z');
        foreach ([['mapping_lead', 'purchasing_manager', 'stock_controller', 'reviewer', 'accountant', 'people_manager', 'finance', 'delivery_bills', 'expenses'],
            ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant',
                'auditor', 'people_manager', 'finance', 'delivery_bills', 'expenses']] as $n => $roles) {
            $web = $this->signIn($this->uiUser($roles));
            $page = $this->started($web, $cp);
            self::assertSame(303, $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '1', 'price' => '1.00'])->status, "staff " . ($n + 1));
            self::assertSame(303, $this->submit($web, $page, $page . '/lines', ['action' => 'post'])->status, "staff " . ($n + 1));
        }
        self::assertSame(['TRB-000001', 'TRB-000002'], array_map('strval', self::$db->column("SELECT number FROM document WHERE doc_type = 'TRB' ORDER BY id")));
        self::assertSame(2, (int) self::$db->value("SELECT on_hand FROM stock_balance WHERE sku_id = ? AND warehouse_id = (SELECT id FROM warehouse WHERE code = 'MAIN')", [$sku]));
    }

    public function testEveryPostNeedsItsJobAndTheCsrfToken(): void
    {
        $desk = $this->signIn($this->uiUser('purchasing_desk'));
        $cp = $this->customer('Token Test Ltd');
        $page = $this->started($desk, $cp);
        $buyer = $this->signIn($this->uiUser('buyer'));
        $admin = $this->signIn($this->uiUser('admin'));
        // A stock controller reads take-backs and keeps none (the jobs of hand-overs, not of stock records).
        $sc = $this->signIn($this->uiUser('stock_controller'));
        $posts = [self::BASE];
        foreach (['details', 'lines', 'add', 'post', 'cancel', 'reverse', 'copy'] as $action) {
            $posts[] = $page . '/' . $action;
        }
        foreach ($posts as $path) {
            self::assertSame(403, $buyer->post($path, ['csrf' => $this->token($buyer), 'version' => '1', 'form_key' => str_repeat('a', 32)])->status, "buyer {$path}");
            self::assertSame(403, $admin->post($path, ['csrf' => $this->token($admin), 'version' => '1', 'form_key' => str_repeat('b', 32)])->status, "admin {$path}");
            self::assertSame(403, $sc->post($path, ['csrf' => $this->token($sc), 'version' => '1', 'form_key' => str_repeat('d', 32)])->status, "stock controller {$path}");
            self::assertSame(403, $desk->post($path, ['version' => '1', 'form_key' => str_repeat('c', 32)])->status, "no token {$path}");
        }
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM document WHERE doc_type = 'TRB'"), 'nothing was made by a refused POST');
        self::assertSame(200, $sc->get($page)->status);
        self::assertSame(200, $sc->get('/ui/documents/' . basename($page))->status, 'the records\' page shows a take-back too');
        // The take-back's pages are not the hand-overs': a hand-over's action on a take-back's id finds no hand-over.
        self::assertSame(404, $desk->post('/ui/stock/handovers/' . basename($page) . '/post', ['csrf' => $this->token($desk), 'version' => '1'])->status);
    }
}
