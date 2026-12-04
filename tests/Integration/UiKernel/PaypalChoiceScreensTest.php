<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Profit\OrderSnapshots;
use CW\Profit\PaypalApi;
use CW\Profit\PaypalFees;
use CW\Profit\PaypalKey;
use CW\Tests\Support\FakePaypalHttp;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\PaypalTx;
use CW\Tests\Support\UiResponse;
use CW\Ui\FormOnce;
use CW\Ui\Words;

/**
 * Profit > PayPal to look at (CW-1177; docs/decisions.md PPF82) through the real /ui kernel as cw_app: the PayPal rows CW flags, the newest
 * first, with PayPal's own name of the type, money in or out, the fee, why CW flags it and PayPal's whole transaction id; a row of money out
 * with no fee gets a note box and two buttons, Business cost and Not business, for a person with the Expenses job only; every other row says
 * the CW team looks at it; rows from before the first fee day are one line. Closed rows are listed below with the choice, the note, who and
 * when, and Open again. Finance sees the page and is refused the two POSTs (403); CSRF on both; the notices are a fixed list.
 */
final class PaypalChoiceScreensTest extends KernelUiTestCase
{
    private const KEY = ['client_id' => 'AclientIDmadeUp0123456789', 'client_secret' => 'EsecretMadeUp0123456789xyz', 'api_base' => 'https://api-m.paypal.com',
        'shop' => 'vapeandgo', 'account' => 'vapeandgo', 'merchant_id' => 'TESTACCOUNT'];
    private const N1 = '7B0000000000000N1';
    private const PATH = '/ui/profit/paypal';

    /** @var array<string, string> */
    private array $settingsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['profit.paypal_from_vapeandgo' => '"2026-11-01"', 'profit.paypal_merchant_vapeandgo' => '"TESTACCOUNT"'] as $k => $v) {
            $this->settingsBefore[$k] ??= (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$k]);
            self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$v, $k]);
        }
        $vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        (new OrderSnapshots(self::$db))->store($vpg, '1001', ['v' => 1, 'version' => 1, 'order_no' => '1312001', 'status' => 'completed', 'placed_at' => '2026-11-01T09:00:00Z',
            'paid_at' => '2026-11-03T10:00:00Z', 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => [], 'delivery' => null, 'order_refund_inc' => 0,
            'grand_inc' => 5000, 'parcels' => []], 'api');
        $http = new FakePaypalHttp([
            PaypalTx::sale('7B0000000000000A1', '2026-11-03T10:01:00Z', '50.00', '-1.20', '1312001'),
            PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-353.95', null),
            PaypalTx::row('7B0000000000000U1', 'T0107', '2026-11-19T10:00:00Z', '-1.00', null),
            PaypalTx::row('7B0000000000000F1', 'T0006', '2026-11-17T10:00:00Z', '-20.00', '-0.50'),
            PaypalTx::row('7B0000000000000M1', 'T0107', '2026-11-18T10:00:00Z', '5.00', null),
            PaypalTx::row('7B0000000000000O1', 'T0107', '2026-10-31T10:00:00Z', '-2.00', null),
        ]);
        (new PaypalFees(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-25 05:20:00', new \DateTimeZone('UTC'))))
            ->run(Caller::system('paypal_test'), new PaypalApi(PaypalKey::fromArray(self::KEY, 'vapeandgo'), $http, static function (int $s): void {
            }), '2026-10-31', '2026-11-24', 'backfill');
    }

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $k => $v) {
            self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$v, $k]);
        }
        parent::tearDown();
    }

    private static function id(string $txn): int
    {
        return (int) self::$db->value('SELECT id FROM paypal_txn WHERE txn_id = ?', [$txn]);
    }

    /** @return list<list<string>> the rows of the table of this class, each cell's text */
    private static function rows(UiResponse $r, string $class): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query("//table[contains(concat(' ', @class, ' '), ' {$class} ')]/tbody/tr") ?: [] as $tr) {
            $row = [];
            foreach ($xp->query('th|td', $tr) ?: [] as $c) {
                $row[] = trim((string) preg_replace('/\s+/u', ' ', (string) $c->textContent));
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<string> the row of this PayPal id in the table, joined */
    private static function rowText(UiResponse $r, string $class, string $txn): ?string
    {
        foreach (self::rows($r, $class) as $row) {
            if (str_contains(implode(' | ', $row), $txn)) {
                return implode(' | ', $row);
            }
        }
        return null;
    }

    public function testTheListsTheButtonsAndWhoMayPressThem(): void
    {
        $job = $this->signIn($this->uiUser(['finance', 'expenses']));
        $page = $job->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertContains(Words::MENU['profit_paypal'], array_column(self::sectionTabs($page), 'label'), 'in the Profit menu');
        $n1 = self::rowText($page, 'pp-look', self::N1);
        self::assertNotNull($n1, 'the row with PayPal\'s whole transaction id');
        foreach (['PayPal Checkout APIs', Words::say('PROFIT', 'pp_money_out', '£353.95'), Words::PROFIT['pp_no_fee'], Words::PAYPAL_LOOK['sign'], '20 Nov 2026, 22:09'] as $want) {
            self::assertStringContainsString($want, $n1);
        }
        self::assertStringContainsString('A type CW does not know (PayPal code T0107)', (string) self::rowText($page, 'pp-look', '7B0000000000000U1'), 'round 1, R15');
        // round 1, R15: the page says what it is (its intro is drawn), its column says why a row is here
        self::assertStringContainsString('CW could not work out what these PayPal payments are.', $page->text(), 'round 1b, N3 (c)');
        self::assertStringContainsString('a type of PayPal entry CW does not know yet', (string) self::rowText($page, 'pp-look', '7B0000000000000U1'), 'type, never kind');
        self::assertStringContainsString('A payment that went out with no fee can be closed here as a business cost or not business. The CW team looks at the others.',
            $page->text());
        self::assertSame(1, substr_count($page->body, '>Why it is here<'), 'the column of the rows to look at');
        // the newest first
        self::assertSame(['7B0000000000000N1', '7B0000000000000U1', '7B0000000000000M1', '7B0000000000000F1'], array_values(array_filter(array_map(
            static fn (array $row): ?string => preg_match('/7B0+[A-Z][0-9]/', implode(' ', $row), $m) === 1 ? $m[0] : null, self::rows($page, 'pp-look')))));
        // buttons only on a closable row
        foreach (['7B0000000000000N1' => true, '7B0000000000000U1' => true, '7B0000000000000F1' => false, '7B0000000000000M1' => false] as $txn => $closable) {
            $action = self::PATH . '/' . self::id($txn) . '/close';
            self::assertSame($closable, $page->hasForm($action), "{$txn}: buttons or not");
            if ($closable) {
                self::assertSame(['business_cost', 'not_business'], $page->buttons($action, 'choice'), "{$txn}: the two buttons");
                self::assertArrayHasKey('note', $page->form($action));
            } else {
                self::assertStringContainsString(Words::PROFIT['pp_team'], (string) self::rowText($page, 'pp-look', $txn), "{$txn}: the CW team looks at it");
            }
        }
        self::assertStringContainsString('1 older payment, from before CW read PayPal fees, is not listed.', $page->text(), 'the row of 31 Oct: one line (R15)');
        self::assertNull(self::rowText($page, 'pp-look', '7B0000000000000O1'), 'not listed');
        self::assertNull(self::rowText($page, 'pp-look', '7B0000000000000A1'), 'a row that counts is no look');
        self::assertStringContainsString(Words::PROFIT['pp_closed_none'], $page->text());

        // Finance looks only: no buttons, both POSTs refused
        $fin = $this->signIn($this->uiUser('finance'));
        $look = $fin->get(self::PATH);
        self::assertSame(200, $look->status, $look->describe());
        self::assertNotNull(self::rowText($look, 'pp-look', self::N1));
        self::assertStringNotContainsString('action="' . self::PATH . '/', $look->body, 'no form for Finance');
        $token = $this->token($fin);
        self::assertSame(403, $fin->post(self::PATH . '/' . self::id(self::N1) . '/close', ['csrf' => $token, 'choice' => 'not_business', 'seen' => '2'])->status);
        self::assertSame(403, $fin->post(self::PATH . '/' . self::id(self::N1) . '/reopen', ['csrf' => $token, 'seen' => '2'])->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice'));
        // the Expenses job alone (no Profit) is not let into the page
        $exp = $this->signIn($this->uiUser('expenses'));
        self::assertSame(403, $exp->get(self::PATH)->status);
    }

    /**
     * Round 1b, N2: a press of Close that finds the payment already closed by someone before (a release before this one had put it back on the list:
     * round 1, R6) says so: closed with the first person's choice; and a pasted soft hyphen or tab in a note is cleaned, never refused (N3).
     */
    public function testAPressOnAPaymentClosedBeforeSaysSo(): void
    {
        $job = $this->signIn($this->uiUser(['finance', 'expenses']));
        $n1 = self::id(self::N1);
        $page = $job->get(self::PATH);
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business', 'note' => "made-up\u{00AD}\tnote"] + $page->form(self::PATH . "/{$n1}/close"));
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame('made-up note', self::$db->value("SELECT note FROM paypal_txn_choice WHERE state = 'live'"), 'cleaned: the soft hyphen gone, the tab a space');
        // what the release before does at its next decision of the row: a look again, the choice still live
        self::$db->exec("UPDATE paypal_txn SET count_state = 'look', look_reason = 'sign', version = version + 1 WHERE id = ?", [$n1]);
        $page = $job->get(self::PATH);
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'business_cost'] + $page->form(self::PATH . "/{$n1}/close"));
        self::assertSame(409, $r->status, $r->describe());
        self::assertStringContainsString('This payment was already closed by someone before. Check it under Closed by a person.', $r->text());
        self::assertNull(self::rowText($r, 'pp-look', self::N1), 'no longer to look at');
        self::assertStringContainsString('made-up note', (string) self::rowText($r, 'pp-closed', self::N1), 'closed with the first person\'s choice and note');
    }

    /** Round 1b, N1: Open again pressed on a row already opened again (a second press from an old page) says where "done" is: To look at. */
    public function testOpenAgainFromAnOldPageSaysToLookUnderToLookAt(): void
    {
        $job = $this->signIn($this->uiUser(['finance', 'expenses']));
        $n1 = self::id(self::N1);
        $page = $job->get(self::PATH);
        self::assertSame(303, $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business'] + $page->form(self::PATH . "/{$n1}/close"))->status);
        $reopen = $job->get(self::PATH)->form(self::PATH . "/{$n1}/reopen");
        self::assertSame(303, $job->post(self::PATH . "/{$n1}/reopen", $reopen)->status);
        $old = $job->post(self::PATH . "/{$n1}/reopen", ['form_key' => FormOnce::newKey()] + $reopen);
        self::assertSame(409, $old->status, $old->describe());
        self::assertStringContainsString('This payment was changed a moment ago, perhaps by a second press. Check the lists below: if it is under To look at, it is done.',
            $old->text());
        self::assertStringNotContainsString('if it is under Closed by a person, it is done', $old->text());
    }

    /**
     * The final review, row 15: the payments a person can close come FIRST (then the others, each group newest first), so one is never hidden behind
     * 200 newer payments only the CW team looks at; 200 a list; the closed list says how an older close is opened again.
     */
    public function testThePaymentsYouCanCloseComeFirst(): void
    {
        $user = $this->uiUser(['finance', 'expenses']);
        $vpg = (int) self::$db->value("SELECT id FROM channel WHERE code = 'vapeandgo'");
        $run = (int) self::$db->value('SELECT MAX(id) FROM paypal_run');
        $vals = [];
        for ($i = 1; $i <= 205; $i++) {
            // newer than every closable row, in euros: the CW team's
            $vals[] = sprintf("('vapeandgo', %d, 'EU%013d', 'T0006', 'S', '2026-11-23 %02d:%02d:00', '2026-11-23', 'EUR', -100, 0, 'none', 'none', 'sale', 'look', 'currency', 0, %d, %d, "
                . 'NOW(6), NOW(6))', $vpg, $i, intdiv($i, 60), $i % 60, $run, $run);
        }
        self::$db->exec('INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, fee_pence, invoice_state, custom_state, '
            . 'kind, count_state, look_reason, due, first_run, last_run, read_at, changed_at) VALUES ' . implode(', ', $vals));
        $job = $this->signIn($user);
        $page = $job->get(self::PATH);
        self::assertSame(200, $page->status, $page->describe());
        $rows = self::rows($page, 'pp-look');
        self::assertCount(200, $rows, '200 a list');
        self::assertStringContainsString(self::N1, implode(' ', $rows[0]), 'the newest payment a person can close first');
        self::assertStringContainsString('7B0000000000000U1', implode(' ', $rows[1]));
        self::assertTrue($page->hasForm(self::PATH . '/' . self::id(self::N1) . '/close'));
        self::assertStringContainsString('EU0000000000205', implode(' ', $rows[2]), 'then the others, the newest first');
        self::assertStringContainsString('Only the first 200 are listed: the payments you can close first, then the others, the newest first.', $page->text());
        // 201 closes: the newest 200 listed, and a line says how an older one is opened again
        $staff = (int) $user['id'];
        $vals = [];
        for ($i = 1; $i <= 201; $i++) {
            $vals[] = sprintf("('vapeandgo', %d, 'CL%013d', 'T0006', 'S', '2026-11-22 10:00:00', '2026-11-22', 'GBP', -1000, 0, 'none', 'none', 'sale', 'not_counted', 0, %d, %d, "
                . 'NOW(6), NOW(6))', $vpg, $i, $run, $run);
        }
        self::$db->exec('INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, fee_pence, invoice_state, custom_state, '
            . 'kind, count_state, due, first_run, last_run, read_at, changed_at) VALUES ' . implode(', ', $vals));
        $sig = PaypalFees::moneySig(self::$db->one("SELECT * FROM paypal_txn WHERE txn_id = 'CL0000000000001'") ?? []);
        self::$db->exec("INSERT INTO paypal_txn_choice (txn_row, account, choice, look_reason_at, money_sig, state, made_by, made_actor, made_at) SELECT id, 'vapeandgo', 'not_business', "
            . "'sign', ?, 'live', ?, ?, UTC_TIMESTAMP(6) FROM paypal_txn WHERE txn_id LIKE 'CL%'", [$sig, $staff, 'staff:' . $staff]);
        $page = $job->get(self::PATH);
        self::assertCount(200, self::rows($page, 'pp-closed'));
        self::assertStringContainsString('Only the newest 200 closes are listed. To open an older one again, ask the CW team.', $page->text());
    }

    /** Round 1, R14 (tester F8): a closable row shown to a person without the buttons says who can close it. */
    public function testAClosableRowSaysWhoCanCloseIt(): void
    {
        $fin = $this->signIn($this->uiUser('finance'));
        $look = $fin->get(self::PATH);
        self::assertSame(200, $look->status, $look->describe());
        self::assertStringContainsString('A person with the Expenses job can close this one.', (string) self::rowText($look, 'pp-look', self::N1));
        self::assertStringContainsString(Words::PROFIT['pp_team'], (string) self::rowText($look, 'pp-look', '7B0000000000000F1'), 'a row nobody closes here');
    }

    /** Round 1, R4 (Codex 4, tester F2): the Expenses job alone (no Profit) cannot act on the page it cannot see: 403, no list, nothing written. */
    public function testTheExpensesJobAloneCannotActOnThePage(): void
    {
        $exp = $this->signIn($this->uiUser('expenses'));
        self::assertSame(403, $exp->get(self::PATH)->status);
        $token = $this->token($exp);
        $n1 = self::id(self::N1);
        $v = (string) self::$db->value('SELECT version FROM paypal_txn WHERE id = ?', [$n1]);
        foreach (['/close' => ['choice' => 'not_business', 'note' => '', 'seen' => $v], '/reopen' => ['seen' => $v]] as $what => $f) {
            $r = $exp->post(self::PATH . "/{$n1}{$what}", ['csrf' => $token, 'form_key' => FormOnce::newKey()] + $f);
            self::assertSame(403, $r->status, "{$what}: " . $r->describe());
            self::assertStringNotContainsString(self::N1, $r->body, "{$what}: no list in the answer");
            self::assertStringNotContainsString('pp-look', $r->body, $what);
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice'));
    }

    public function testCloseAndOpenAgainThroughThePage(): void
    {
        $user = $this->uiUser(['finance', 'expenses']);
        $job = $this->signIn($user);
        $page = $job->get(self::PATH);
        $n1 = self::id(self::N1);
        $form = $page->form(self::PATH . "/{$n1}/close");
        self::assertSame(['csrf', 'form_key', 'seen', 'note'], array_keys($form), 'one effect per form: a form key (round 1, R12)');
        // CSRF: a form without its token does nothing
        $bad = $job->post(self::PATH . "/{$n1}/close", ['csrf' => 'x', 'choice' => 'business_cost'] + $form);
        self::assertSame(403, $bad->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice'));
        // a refusal comes back as the page with its words: an unknown choice, a long note, an old version
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'count_it'] + $form);
        self::assertSame(422, $r->status, $r->describe());
        self::assertStringContainsString(Words::PROFIT['pp_err_choice'], $r->text());
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business', 'note' => str_repeat('x', 201)] + $form);
        self::assertSame(422, $r->status, $r->describe());
        self::assertStringContainsString('The note can be at most 200 characters.', $r->text(), 'round 1b, N3');
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business', 'seen' => (string) ((int) $form['seen'] - 1)] + $form);
        self::assertSame(409, $r->status, $r->describe());
        self::assertStringContainsString('This payment was changed a moment ago, perhaps by a second press. Check the lists below: if it is under Closed by a person, it is done.',
            $r->text(), 'round 1, R12');
        // a note sent as a list (a hand-made form) is refused, never dropped (round 1, R13)
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business', 'note' => ['made-up']] + $form);
        self::assertSame(422, $r->status, $r->describe());
        self::assertStringContainsString('The note must be text.', $r->text(), 'round 1b, N3');
        $r = $job->post(self::PATH . "/{$n1}/close", ['choice' => 'not_business', 'seen' => 'x'] + $form);
        self::assertSame(400, $r->status, $r->describe());
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice'));

        // Business cost, with a note: 303 back with its notice, which points to Expenses
        $sent = ['choice' => 'business_cost', 'note' => 'made-up office chairs'] + $form;
        $r = $job->post(self::PATH . "/{$n1}/close", $sent);
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame(self::PATH . '?notice=closed_business', $r->location());
        $after = $job->follow($r);
        self::assertSame(200, $after->status, $after->describe());
        self::assertStringContainsString(Words::PROFIT['pp_notice_closed_business'], $after->text());
        self::assertContains('/ui/profit/expenses', $after->hrefs(), 'a link to Expenses');
        self::assertNull(self::rowText($after, 'pp-look', self::N1), 'no longer to look at');
        $closed = (string) self::rowText($after, 'pp-closed', self::N1);
        $made = \CW\Ui\Html::when((string) self::$db->value("SELECT made_at FROM paypal_txn_choice WHERE state = 'live'"));
        foreach ([Words::PROFIT['pp_business'], 'made-up office chairs', 'Finance-expenses', $made, Words::say('PROFIT', 'pp_money_out', '£353.95')] as $want) {
            self::assertStringContainsString($want, $closed);
        }
        self::assertSame(['not_counted', 'business_cost'], [self::$db->value('SELECT count_state FROM paypal_txn WHERE id = ?', [$n1]),
            self::$db->value("SELECT choice FROM paypal_txn_choice WHERE state = 'live'")]);
        $again = $job->post(self::PATH . "/{$n1}/close", $sent);
        self::assertSame([303, self::PATH . '?notice=closed_business'], [$again->status, $again->location()], 'the same form again: the first answer (R12)');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice'), 'one effect per form');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'paypal.look.close'"));

        // Open again
        $reopen = $after->form(self::PATH . "/{$n1}/reopen");
        self::assertSame(['csrf', 'form_key', 'seen'], array_keys($reopen));
        $r = $job->post(self::PATH . "/{$n1}/reopen", ['csrf' => 'x'] + $reopen);
        self::assertSame(403, $r->status, 'CSRF on open again too');
        $r = $job->post(self::PATH . "/{$n1}/reopen", $reopen);
        self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame(self::PATH . '?notice=reopened', $r->location());
        $back = $job->follow($r);
        self::assertStringContainsString(Words::PROFIT['pp_notice_reopened'], $back->text());
        self::assertNotNull(self::rowText($back, 'pp-look', self::N1), 'to look at again');
        self::assertSame('look', self::$db->value('SELECT count_state FROM paypal_txn WHERE id = ?', [$n1]));
        self::assertSame(303, $job->post(self::PATH . "/{$n1}/reopen", $reopen)->status, 'the same form again: the first answer');
        self::assertSame(409, $job->post(self::PATH . "/{$n1}/reopen", ['form_key' => FormOnce::newKey()] + $reopen)->status, 'open again from an old page: refused');

        // Not business: its own notice; an unknown notice is never shown
        $u1 = self::id('7B0000000000000U1');
        $r = $job->post(self::PATH . "/{$u1}/close", ['choice' => 'not_business'] + $back->form(self::PATH . "/{$u1}/close"));
        self::assertSame(self::PATH . '?notice=closed_not_business', $r->location(), $r->describe());
        self::assertStringContainsString(Words::PROFIT['pp_notice_closed_not_business'], $job->follow($r)->text());
        $odd = $job->get(self::PATH, ['notice' => 'Your account is locked']);
        self::assertSame(200, $odd->status);
        self::assertStringNotContainsString('Your account is locked', $odd->text(), 'the notices are a fixed list');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'paypal.look.reopen'"));
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'paypal.look.close'"));
    }
}
