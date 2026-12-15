<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1198 (0088; docs/decisions.md OV7, OV9; PLAN 2.4, 2.5, 7.3 T5, T6, T7, T11): the business owner sees ONE section, Profit, always open,
 * the Dashboard first, no Home, no Find box, no bell, no "+ New", the phone bar Dashboard / Real profit / Products / More; a page that is not his
 * is refused in his own frame with a way to the Dashboard; every link of his pages opens (none is refused) and no write form is drawn but
 * Sign out and his password; no item card, no scan and no "Show deleted". The scan of an expense, by its own address or the general file
 * address, and a deleted expense, are closed to him and open to Finance.
 */
final class OwnerMenuTest extends OwnerViewTestCase
{
    private const PDF = "%PDF-1.4\n% made-up test invoice\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    private string $dir = '';
    private string|false $prevStore = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cw_owner_ui_' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/store', 0700, true);
        $this->prevStore = getenv('CW_FILE_STORE_DIR');
        putenv('CW_FILE_STORE_DIR=' . $this->dir . '/store');
    }

    protected function tearDown(): void
    {
        putenv($this->prevStore === false ? 'CW_FILE_STORE_DIR' : 'CW_FILE_STORE_DIR=' . $this->prevStore);
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** An expense with a scan (added by the Expenses job through its form) and a deleted one: [id with scan, its file id, deleted id]. @return array{0: int, 1: int, 2: int} */
    private function expenses(array $shops): array
    {
        $job = $this->signIn($this->uiUser('expenses'));
        $type = (string) self::$db->value("SELECT id FROM expense_type WHERE kind = 'expense' AND name = 'Stationery and packaging'");
        $ids = [];
        foreach (['58812290' => [true, '64.20', '12.84'], '58812291' => [false, '21.50', '4.30']] as $no => [$withFile, $net, $vat]) {
            $page = $job->get('/ui/profit/expenses/new');
            self::assertSame(200, $page->status, $page->describe());
            $form = ['shop' => (string) $shops['vapeandgo'], 'supplier' => 'Viking Direct ' . $no, 'new_supplier' => '1', 'type' => $type, 'invoice_date' => '2026-11-12',
                'invoice_no' => $no, 'net' => $net, 'vat' => $vat, 'note' => 'labels', 'then' => 'done'] + $page->form('/ui/profit/expenses/new');
            $path = $this->dir . '/' . $no . '.pdf';
            file_put_contents($path, self::PDF);
            $r = $job->postMultipart('/ui/profit/expenses/new', $form, $withFile ? ['file' => ['path' => $path, 'name' => 'viking.pdf']] : []);
            self::assertSame(303, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
            self::assertSame(1, preg_match('#^/ui/profit/expenses/(\d+)#', (string) $r->location(), $m), "the expense {$no} was stored: " . $r->location());
            $ids[] = (int) $m[1];
        }
        $del = $job->get("/ui/profit/expenses/{$ids[1]}")->form("/ui/profit/expenses/{$ids[1]}/delete");
        self::assertSame(303, $job->post("/ui/profit/expenses/{$ids[1]}/delete", ['reason' => 'entered twice', 'sure' => '1'] + $del)->status);
        return [$ids[0], (int) self::$db->value('SELECT file_id FROM expense WHERE id = ?', [$ids[0]]), $ids[1]];
    }

    /** @return list<string> the main menu's section labels */
    private static function sections(UiResponse $r): array
    {
        return array_keys(self::nav($r));
    }

    /** Fable L5: the refusal of an expense's scan names the jobs that can open it (the scans' permission), never the business owner's job. */
    public function testTheScanRefusalNamesTheJobsThatCanOpenIt(): void
    {
        $shops = self::threeShops();
        [, $fileId] = $this->expenses($shops);
        self::switchOwner(true);
        $web = $this->signIn($this->uiUser('warehouse'));
        $r = $web->get("/ui/files/{$fileId}");
        self::assertSame(403, $r->status, $r->describe());
        self::assertStringContainsString(Words::ROLE_PLURAL['finance'], $r->text(), 'the jobs that can open it');
        self::assertStringNotContainsString(Words::ROLE_PLURAL['owner_view'], $r->text(), 'never the business owner, who cannot');
    }

    public function testOneSectionNoHomeAndEveryLinkOpens(): void
    {
        $shops = self::threeShops();
        [$scanned, $fileId, $deleted] = $this->expenses($shops);
        $owner = $this->ownerUser();
        $web = $this->signIn($owner);
        $dash = $web->follow($web->get('/ui/'));
        self::assertSame(200, $dash->status, $dash->describe() . ' ' . implode(' | ', self::$log));
        // T5: the menu
        self::assertSame([Words::SECTION['profit']], self::sections($dash), 'one section, Profit');
        self::assertSame(array_map(static fn (string $k): string => Words::MENU[$k], ['profit_dashboard', 'profit_summary', 'profit_real', 'profit_periods',
            'profit_breakdown', 'profit_orders', 'profit_swaps', 'profit_replacements', 'profit_no_cost', 'profit_delivery', 'profit_expenses', 'profit_regular', 'profit_card_fees', 'profit_paypal']),
            array_column(self::sectionTabs($dash), 'label'), 'the Dashboard first, then the Profit pages');
        self::assertStringNotContainsString('side-find', $dash->body, 'no Find box');
        self::assertStringNotContainsString('href="/ui/approvals"', $dash->body, 'no bell');
        $xp = new \DOMXPath($dash->dom());
        self::assertSame(['Dashboard', 'Real profit', 'Products', 'More'], array_map(static fn (\DOMNode $n): string => trim($n->textContent),
            iterator_to_array($xp->query('//nav[@class="tabbar"]/a/span[not(@class)]') ?: [])), 'the phone bar');
        $menuOnOtherPage = $web->get('/ui/password');
        self::assertSame([Words::SECTION['profit']], self::sections($menuOnOtherPage));
        self::assertNotSame([], self::sectionTabs($menuOnOtherPage), 'the one section stays open on every page');

        // T6: a refused page in his own frame, with the way to the Dashboard
        foreach (['/ui/stock', '/ui/people', '/ui/reference/settings', '/ui/approvals', "/ui/profit/expenses/{$scanned}/file", "/ui/files/{$fileId}"] as $path) {
            $r = $web->get($path);
            self::assertSame(403, $r->status, "{$path}: " . $r->describe());
            self::assertSame([Words::SECTION['profit']], self::sections($r), "{$path}: his frame");
            self::assertContains('/ui/profit/dashboard', $r->hrefs(), "{$path}: the way to the Dashboard");
        }
        $back = $this->browser();
        $sign = $back->get('/ui/stock');
        self::assertSame(303, $sign->status);

        // T11: the deleted expense and the scan, closed to him; open to Finance
        self::assertSame(404, $web->get("/ui/profit/expenses/{$deleted}")->status, 'a deleted expense is not there for him');
        self::assertSame(200, $web->get('/ui/profit/expenses', ['deleted' => '1'])->status);
        self::assertStringNotContainsString('58812291', $web->get('/ui/profit/expenses', ['deleted' => '1', 'month' => '2026-11'])->body, 'deleted=1 is ignored');
        $fin = $this->signIn($this->uiUser('finance'));
        self::assertSame(200, $fin->get("/ui/profit/expenses/{$scanned}/file")->status, 'Finance opens the scan');
        self::assertSame(200, $fin->get("/ui/profit/expenses/{$deleted}")->status, 'Finance sees the deleted expense');
        self::assertStringContainsString('58812291', $fin->get('/ui/profit/expenses', ['deleted' => '1', 'month' => '2026-11'])->body);

        // T7: every link of his pages opens; no write form but Sign out and his password; no item card, no scan link, no "Show deleted"
        $seen = [];
        $queue = ['/ui/profit/dashboard', '/ui/profit/expenses?month=2026-11', "/ui/profit/expenses/{$scanned}"];
        foreach (self::sectionTabs($dash) as $t) {
            if ($t['href'] !== null) {
                $queue[] = $t['href'];
            }
        }
        $refused = [];
        while ($queue !== [] && count($seen) < 120) {
            $href = html_entity_decode((string) array_shift($queue));
            if (isset($seen[$href]) || !str_starts_with($href, '/ui/') || str_starts_with($href, '/ui/logout')) {
                continue;
            }
            $seen[$href] = true;
            parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
            /** @var array<string, string> $q */
            $r = $web->get((string) parse_url($href, PHP_URL_PATH), $q);
            if ($r->status === 303) {
                $r = $web->follow($r);
            }
            if ($r->status === 403) {
                $refused[] = $href;
                continue;
            }
            self::assertLessThan(500, $r->status, $href);
            if (!str_starts_with((string) $r->header('content-type'), 'text/html')) {
                continue; // a download
            }
            $x = new \DOMXPath($r->dom());
            foreach ($x->query('//form[translate(@method, "POST", "post") = "post"]') ?: [] as $f) {
                \assert($f instanceof \DOMElement);
                self::assertContains($f->getAttribute('action'), ['/ui/logout', '/ui/password'], "{$href}: a write form {$f->getAttribute('action')}");
            }
            self::assertStringNotContainsString('name="deleted"', $r->body, "{$href}: no Show deleted");
            foreach ($r->hrefs() as $link) {
                self::assertDoesNotMatchRegularExpression('#^/ui/items/\d+|/file$|^/ui/files/|^/ui/reference/#', (string) parse_url($link, PHP_URL_PATH), "{$href}: a link he may not follow: {$link}");
                if (str_starts_with($link, '/ui/profit')) {
                    $queue[] = $link;
                }
            }
        }
        self::assertSame([], $refused, 'no link of his pages is refused');
        self::assertGreaterThan(10, count($seen));
    }
}
