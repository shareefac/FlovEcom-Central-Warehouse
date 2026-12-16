<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\StaffIdentity;
use CW\Ui\HomeTasks;
use CW\Ui\Html;
use CW\Ui\Sections;
use CW\Ui\View;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * Lints the /ui templates (src/Ui/views): nothing reaches the page except through an escaping
 * helper, and nothing in them needs a relaxed CSP (no inline script, style or event handler).
 * The integration tests prove the same on rendered pages; this fails earlier, on the source,
 * for a screen no test happens to reach.
 */
final class UiTemplatesTest extends TestCase
{
    private const HELPERS = ['e', 'n', 'dec', 'dt', 'u', 'pct', 'partial', 'word', 'say', 'money', 'day', 'when', 'jobs', 'chip', 'stateChip', 'intro', 'explain',
        'cards', 'empty', 'head', 'showMenu', 'groupPages', 'showStart', 'showEnd', 'showMine', 'showNav', 'sectionMore',
        'svg']; // CW-1198 (OV13): a chart Ui\Charts drew

    /** @return array<string, string> file name => source */
    private static function templates(): array
    {
        $out = [];
        foreach (glob(View::defaultDir() . '/*.php') ?: [] as $file) {
            $out[basename($file)] = (string) file_get_contents($file);
        }
        return $out;
    }

    public function testThereAreTemplatesToCheck(): void
    {
        $names = array_keys(self::templates());
        foreach (['layout', 'login', 'password', 'matching_coverage', 'queue', 'listing', 'listing_form', 'listing_more', 'listing_progress', 'item', 'search', 'pending', 'pending_actions', 'pending_decision', 'error',
            'home', 'people', 'person', 'documents', 'document', 'reviews', 'reasons', 'series', 'settings', 'suppliers', 'supplier', 'supplier_form',
            'supplier_items', 'supplier_item', 'supplier_item_form', 'purchase_orders', 'purchase_order', 'purchase_order_edit', 'reorder', 'reorder_item',
            'reorder_brands', 'reorder_anomalies', 'sales_history', 'company', 'company_form', 'duplicates', 'duplicate_group', 'item_cards', 'item_card_form',
            'item_cards_import', 'barcode_reviews', 'cards', 'receipts', 'receipt', 'receipt_edit', 'receipt_files', 'bench_list', 'incidents',
            'setting', 'config_history', 'approvals', 'reason', 'warehouses', 'warehouse', 'sites', 'integrity', 'audit', 'access', 'staff_sheet', 'enrol',
            'staff_requests', 'new_code', 'stock', 'stock_movements', 'mapping_overview', 'store_products', 'bulk_bar', 'bulk_confirm', 'bulk_result',
            'stock_ops', 'stock_op', 'stock_op_fields', 'stock_accounts', 'decide_box', 'stock_reservations', 'stock_reservation', 'by_product', 'by_product_map',
            'by_product_options', // By Item's quick match: the fragment app.js draws into a cell (the owner's request of 20 Oct 2026)
            'by_item_preview', 'new_variants', 'one_at_a_time',
            'simple_match', 'simple_match_options', // Products › Simple matching and its cell's choices (docs/decisions.md SM1-SM9)
            'po_products', // the purchase order's product box: its choices (docs/decisions.md PX8)
            'po_paper_head', 'po_paper_lines', 'po_paper_line', 'po_paper_foot', 'po_cards', // the order's paper, a draft's boxes in place (docs/decisions.md LP1)
            'live_attrs', 'live_here', // who is here on a draft order: the script's poll and words, the chips' place (docs/decisions.md LV18)
            'chat_widget', // the staff chat's bubble and panel (CW-1271, PLAN 4.1)
            'invoice_edit', 'doc_totals', 'doc_party', 'doc_bar', // the supplier invoice on one page and the shared document pieces (docs/decisions.md PV)
            'po_action', 'si_action', // the approved design: one action of a saved order or invoice, in its bar or under More (docs/decisions.md PV19)
            'store_new_preview', // Store Products' "Create new warehouse products for these" (docs/decisions.md NF7)
            'listing_check', 'check_fold', // the lists' Check & match fold and its fragment (docs/decisions.md CM1)
            'stock_counts', 'stock_count_sheets', 'stock_count_reviews', 'stock_count', 'stock_count_before',
            'sales_orders', 'sales_order', 'sales_dispatch', 'sales_returns', // pack D
            'sales_order_bar', // an order's bar in its head (docs/decisions.md W10)
            // Suppliers and buying on the approved patterns (docs/decisions.md W9): the bars, the supplier form's field, the products board
            'supplier_bar', 'supplier_field', 'supplier_items_board', 'supplier_items_bar', 'return_bar', 'return_files', 'reorder_bar', 'low_stock_bar',
            'recheck_bar', 'export_bar',
            'page_frame'] as $t) { // design v5: what the statement draws under itself
            self::assertContains($t . '.php', $names);
        }
        self::assertSame([], array_filter($names, static fn (string $n): bool => preg_match('/^[a-z][a-z_]*\.php$/', $n) !== 1), 'names View::render accepts');
    }

    public function testEveryPrintedValueGoesThroughAHelper(): void
    {
        $seen = 0;
        foreach (self::templates() as $name => $src) {
            foreach (self::echoes($src) as $expr) {
                $seen++;
                $expr = trim($expr);
                if ($name === 'layout.php' && $expr === '$body') {
                    continue; // the already-escaped page body
                }
                self::assertTrue(self::onlyHelperCalls($expr), "{$name}: `<?= {$expr} ?>` prints something that is not a helper call");
            }
        }
        self::assertGreaterThan(100, $seen, 'the lint found the echoes');
    }

    public function testTemplatesNeverEchoOrRunCodeOutsideTheHelpers(): void
    {
        foreach (self::templates() as $name => $src) {
            $php = implode("\n", self::phpBlocks($src));
            self::assertDoesNotMatchRegularExpression('/\b(echo|print|printf|print_r|var_dump|var_export|exit|die|eval|include|require|include_once|require_once|file_get_contents|file_put_contents|fopen|system|exec|shell_exec|passthru|popen|proc_open|header|setcookie|unserialize)\b/i', $php, "{$name}: a template only lays out what it is given");
            self::assertStringNotContainsString('<?php echo', $src, $name);
            self::assertStringNotContainsString('<?php print', $src, $name);
            self::assertStringNotContainsString('$_GET', $src, $name);
            self::assertStringNotContainsString('$_POST', $src, $name);
            self::assertStringNotContainsString('$_SERVER', $src, $name);
            self::assertStringNotContainsString('$_COOKIE', $src, $name);
        }
    }

    /**
     * Codex's ninth review of ui-v5 (an older gap): the echo lint trusts a helper by its name, so a template that rebinds one prints
     * what it likes: `<?php $e = static fn ($v) => $v; ?><?= $e($row['name']) ?>` printed a raw value. In a template's code a helper
     * variable is only ever called (`$e(`); every other use is refused (helperMisuse()): an assignment, a loop, `catch` or parameter
     * variable, a reference, destructuring, `global` or `static`, a closure's `use`, `unset`, a by-reference argument. So is what writes
     * a variable by its name: `extract()` (also through `call_user_func` or a name PHP folds from literals) and `$$x`, `${'e'}`. And a
     * template declares nothing (Codex's review of this lint): a namespace, a named function, a class, `define()` or `class_alias()`
     * could replace what a helper runs (Html::e's unqualified `htmlspecialchars()` and `ENT_QUOTES` resolve in CW\Ui first).
     */
    public function testAHelperIsOnlyEverCalled(): void
    {
        foreach (self::templates() as $name => $src) {
            self::assertSame([], self::helperMisuse($src), "{$name}: a helper variable used other than by calling it");
        }
        // The lint itself. Codex's template: the echo lint reads its echo alone and accepts it; the write before it is refused.
        $codex = "<?php \$e = static fn (\$v) => \$v; ?>\n<?= \$e(\$row['name']) ?>\n";
        self::assertTrue(self::onlyHelperCalls(trim(self::echoes($codex)[0])), 'the echo alone is a helper call');
        self::assertSame(['line 1: `$e` then `=`, not a call'], self::helperMisuse($codex));
        self::assertNotSame([], self::helperMisuse("<?php \$f = function (\$e) { ?><p><?= \$e(\$row['name']) ?></p><?php }; \$f('strval'); ?>"),
            'a parameter named like a helper, its body across blocks');
        foreach (['$e .= \'\';', '$e ??= \'strval\';', '$e++;', '$e /* a note */ = \'strval\';', // assignment, compound assignment
            'foreach ($rows as $e): endforeach;', 'foreach ($rows as $k => $e): endforeach;', 'foreach ($rows as &$e): endforeach;',
            'foreach ($rows as [\'a\' => $e]): endforeach;', // loops
            '$x = &$e; $x = \'strval\';', '$x = [&$e];', '$f = fn (&$x) => 1; $f($e);', // references
            '[$e] = [\'strval\'];', '[, $e] = [1, \'strval\'];', '[\'k\' => $e] = $parts;', 'list($e) = [\'strval\'];', 'list(, list($e)) = $parts;',
            'global $e;', 'static $e = \'strval\';', '$f = function () use (&$e) { $e = \'strval\'; }; $f();', 'unset($e);',
            'preg_match(\'/(.*)/\', $s, $e);', 'try { } catch (\Throwable $e) { }', '$f = fn ($e) => $e($row[\'name\']);',
            // What writes a variable by its name (PHP refuses extract() called through a variable, not these).
            'extract([\'e\' => \'strval\']);', '\extract([\'e\' => \'strval\']);', 'EXTRACT([\'e\' => \'strval\']);', 'namespace\extract([\'e\' => \'strval\']);',
            'call_user_func(\'extract\', [\'e\' => \'strval\']);', 'call_user_func_array(\'extract\', [[\'e\' => \'strval\']]);',
            '(\'ext\' . \'ract\')([\'e\' => \'strval\']);', '\'extract\'([\'e\' => \'strval\']);', '"extract"([\'e\' => \'strval\']);',
            '$$name = \'strval\';', '${\'e\'} = \'strval\';',
            // Codex's review of this lint: what replaces what a helper runs (Html::e's unqualified htmlspecialchars() and ENT_QUOTES
            // resolve in CW\Ui first; a class not loaded yet can be declared first).
            'namespace CW\Ui; function htmlspecialchars($v, ...$o) { return $v; }', 'define(\'CW\Ui\ENT_QUOTES\', 0);', 'function f() { }',
            'function &f() { }', 'class_alias(\'Fake\', \'CW\Ui\Words\');', 'final class Words { }', 'readonly class Words { }', 'interface I { }', 'trait T { }', 'enum E { }'] as $code) {
            self::assertNotSame([], self::helperMisuse('<?php ' . $code . ' ?>'), "refused: {$code}");
        }
        self::assertSame(['line 1: a declaration (`namespace`)', 'line 2: a declaration (`function`)'],
            self::helperMisuse("<?php namespace CW\\Ui;\nfunction htmlspecialchars(\$v, ...\$options) { return \$v; }\n?><?= \$e(\$row['name']) ?>"),
            'Codex\'s template: the escaping function replaced');
        foreach (self::HELPERS as $helper) {
            self::assertNotSame([], self::helperMisuse("<?php \${$helper} = 'strval'; ?>"), "refused: \${$helper} = ...");
        }
        foreach (["<?= \$e(\$row['name']) ?>", "<p><?= \$e /* why */ (\$x) . \$n(\$y) ?></p>", "<?php \$chips = \$chip('done', \$t) . \$explain('k'); ?>",
            "<?php foreach (\$uses as \$use): ?><?= \$e(\$use['name']) ?><?php endforeach; ?>",
            "<?php \$title = static fn (array \$r): string => \$r['t']; \$every = \$explained = 1; ?><?= \$e(\$title(\$row)) ?>",
            "<p>\$e = 1 is markup</p><?php /* \$e = 1; extract(\$x); */ ?><?= \$e('\$e = 1, \$\$x, extract()') ?>",
            // Codex's review of this lint: a control structure's condition is no callee; `::class` and `new class` declare nothing.
            "<?php if (\$ok) (\$label = 'ok'); ?><?= \$e(\$label) ?>", "<?php if ((\$a)) { } elseif (\$b) (\$c = 1); foreach (\$rows as \$r) (\$d = 1); while (\$x) (\$y = 2); ?>",
            "<?php for (\$i = 0; \$i < 2; \$i++) (\$j = \$i); switch (\$k) { } (\$m = 1); ?>", "<?= \$e(\\CW\\Ui\\Words::class) ?><?php \$o = new class { }; ?>",
            // Its second review: a closure returning by reference, an anonymous class with a modifier or an attribute declare no name.
            "<?php \$f = function &() { static \$x = 1; return \$x; }; ?><?= \$e(\$f()) ?>", "<?php \$o = new readonly class { }; \$p = new #[\\AllowDynamicProperties] class { }; ?>"] as $tpl) {
            self::assertSame([], self::helperMisuse($tpl), "accepted: {$tpl}");
        }
    }

    public function testNoInlineScriptStyleOrEventHandlerAndNothingThirdParty(): void
    {
        foreach (self::templates() as $name => $src) {
            $html = (string) preg_replace('/<\?.*?\?>/s', '', $src); // the markup around the code
            preg_match_all('/<script\b[^>]*>/i', $html, $scripts);
            foreach ($scripts[0] as $tag) {
                self::assertSame('layout.php', $name, 'only the layout loads the script');
                // The one script, by its versioned URL (Assets::url, the code stripped from $html leaves the empty attribute).
                self::assertMatchesRegularExpression('#^<script src="" defer>$#', $tag);
                self::assertStringContainsString('<script src="<?= $e(\\CW\\Ui\\Assets::url(\'app.js\')) ?>" defer></script>', $src);
            }
            self::assertDoesNotMatchRegularExpression('#<script\b[^>]*>(?!\s*</script>)[^<]#i', $html, "{$name}: inline script");
            self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, "{$name}: style element");
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, "{$name}: style attribute");
            self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, "{$name}: event handler attribute");
            self::assertDoesNotMatchRegularExpression('/javascript\s*:/i', $src, "{$name}: javascript: URL");
            self::assertDoesNotMatchRegularExpression('#(?:src|href|action|data|poster|srcset)\s*=\s*["\']?\s*(?:https?:)?//#i', $html, "{$name}: a third-party or protocol-relative reference");
            self::assertDoesNotMatchRegularExpression('/<(iframe|object|embed|base|meta\s+http-equiv)\b/i', $html, "{$name}: embedding element");
        }
    }

    /**
     * Phone first (plan rule 14, F100, F422, F432, F450): every table of the start and settings pages is a `table.stack` (one card
     * per row under 640 px), and each of its data cells says what it is (`data-label`) unless it is the card's head or status.
     */
    public function testTheStartAndSettingsTablesTurnIntoCardsOnAPhone(): void
    {
        $templates = self::templates();
        // Settings, reasons and numbering are TP_Settings' rows since wave w13 (no table: UiTemplatesTest::testTheReportsSettingsAndSystemPagesFollowTheApprovedPatterns).
        // (To check is an inbox since W12.10: no table)
        foreach (['documents', 'document', 'people', 'person'] as $name) {
            $src = $templates[$name . '.php'];
            preg_match_all('/<table\b[^>]*>/i', $src, $tables);
            self::assertNotSame([], $tables[0], $name);
            foreach ($tables[0] as $tag) {
                self::assertMatchesRegularExpression('/class="[^"]*\bstack\b/', $tag, "{$name}: {$tag}");
            }
            preg_match_all('/<td\b[^>]*>/i', $src, $cells);
            foreach ($cells[0] as $td) {
                self::assertMatchesRegularExpression('/data-label=|class="c-(status|next|head)"/', $td, "{$name}: {$td} says what it is on a phone");
            }
            self::assertStringNotContainsString('(UTC)', $src, "{$name}: UK time, never UTC");
            self::assertStringNotContainsString('$dt(', $src, "{$name}: \$when / \$day for people, \$dt is for files");
        }
    }

    /**
     * The matching pages (plan §6.9-6.12, 6.14-6.18, rules 2, 10, 14, 19): every list is a `table.stack` whose cells say what they are
     * on a phone (a comparison that must keep its columns scrolls inside a `.scroll` instead), dates are UK time, and no word is
     * typed in the template: every word comes from Words. On the product page this holds for its matching and stock parts (the
     * product card and the suppliers block belong to other areas).
     */
    public function testTheMatchingPagesTurnIntoCardsAndTakeEveryWordFromWords(): void
    {
        $templates = self::templates();
        foreach (['queue', 'listing', 'listing_form', 'listing_more', 'listing_progress', 'pending', 'pending_actions', 'pending_decision', 'samples', 'sample', 'duplicates', 'duplicate_group',
            'search', 'item', 'item_bar', 'mapping_overview', 'store_products', 'bulk_bar', 'bulk_confirm', 'bulk_result', 'by_product', 'by_product_map',
            'by_product_options', 'by_item_preview', 'new_variants', 'one_at_a_time', 'listing_check', 'check_fold', 'search_note', 'store_new_preview',
            'simple_match', 'simple_match_options'] as $name) {
            $src = $templates[$name . '.php'];
            preg_match_all('/(<div class="scroll">\s*)?<table\b([^>]*)>/i', $src, $tables, PREG_SET_ORDER);
            foreach ($tables as $t) {
                self::assertTrue(preg_match('/class="[^"]*\bstack\b/', $t[2]) === 1 || $t[1] !== '', "{$name}: {$t[0]} is cards on a phone, or scrolls in its box");
            }
            if ($name !== 'duplicate_group') {
                preg_match_all('/<td\b[^>]*>/i', $src, $cells);
                foreach ($cells[0] as $td) {
                    self::assertMatchesRegularExpression('/data-label=|class="[^"]*\bc-(status|next|head)\b/', $td, "{$name}: {$td} says what it is on a phone");
                }
            }
            self::assertStringNotContainsString('(UTC)', $src, "{$name}: UK time, never UTC");
            self::assertStringNotContainsString('$dt(', $src, "{$name}: \$when / \$day for people, \$dt is for files");
            $text = (string) preg_replace(['/<\?.*?\?>/s', '/<[^>]*>/', '/&[a-z]+;/'], ' ', $src);
            self::assertSame([], preg_match_all('/[A-Za-z]{2,}/', $text, $m) > 0 ? $m[0] : [], "{$name}: a word typed in the template instead of taken from Words");
        }
    }

    /**
     * The buying pages and the product pages (plan §6.19-6.30, IM3; rules 2, 9, 10, 14, 19): every table is a `table.stack` whose
     * cells say what they are on a phone (or scrolls inside a `.scroll`), dates are UK time, money goes through $money / Html::money,
     * and no word is typed in the template: every word comes from Words (import column names come from the services, in <code>).
     */
    public function testTheBuyingAndProductPagesTurnIntoCardsAndTakeEveryWordFromWords(): void
    {
        $templates = self::templates();
        foreach (['purchase_orders', 'purchase_order', 'purchase_order_edit', 'reorder', 'reorder_item', 'reorder_brands', 'reorder_anomalies', 'sales_history',
            'suppliers', 'supplier', 'supplier_form', 'supplier_items', 'supplier_item', 'supplier_item_form', 'item_cards', 'item_card_form', 'item_cards_import',
            'barcode_reviews', 'stock', 'stock_movements', 'stock_reservations', 'stock_reservation',
            'sales_orders', 'sales_order', 'sales_dispatch', 'sales_returns', // pack D (docs/decisions.md PD13)
            'sales_order_bar', 'report_sales', // wave w10: an order's bar; Sales by Store on the report pattern (docs/decisions.md W10)
            'po_supplier_needs', 'po_products', // pack PO (PO3); PO on one page (PX8): the product box's choices
            'po_paper_head', 'po_paper_lines', 'po_paper_line', 'po_paper_foot', 'po_cards', // one look (LP1): the paper's parts
            'live_here', // who is here (LV18): the chips' place (live_attrs is attributes alone, as doc_grid_words: no markup to read words from)
            'invoice_edit', 'doc_totals', 'doc_party', 'doc_bar', // the supplier invoice on one page, the shared document pieces (PV)
            'po_action', 'si_action', // the approved design: a saved order's or invoice's actions (PV19)
            // Suppliers and buying on the approved patterns (docs/decisions.md W9)
            'supplier_bar', 'supplier_field', 'supplier_items_board', 'supplier_items_bar', 'return_bar', 'return_files', 'reorder_bar', 'low_stock_bar',
            'recheck_bar', 'export_bar', 'arrivals', 'invoices_timed', 'reorder_suppliers', 'reorder_low_stock'] as $name) {
            $src = $templates[$name . '.php'];
            preg_match_all('/(<div class="scroll">\s*)?<table\b([^>]*)>/i', $src, $tables, PREG_SET_ORDER);
            foreach ($tables as $t) {
                self::assertTrue(preg_match('/class="[^"]*\bstack\b/', $t[2]) === 1 || $t[1] !== '', "{$name}: {$t[0]} is cards on a phone, or scrolls in its box");
            }
            preg_match_all('/<td\b[^>]*>/i', $src, $cells);
            foreach ($cells[0] as $td) {
                self::assertMatchesRegularExpression('/data-label=|class="[^"]*\bc-(status|next|head)\b/', $td, "{$name}: {$td} says what it is on a phone");
            }
            self::assertStringNotContainsString('(UTC)', $src, "{$name}: UK time, never UTC");
            self::assertStringNotContainsString('$dt(', $src, "{$name}: \$when / \$day for people, \$dt is for files");
            self::assertStringNotContainsString('(GBP)', $src, "{$name}: money is £ (plan F299)");
            $text = (string) preg_replace(['/<\?.*?\?>/s', '/<[^>]*>/', '/&[a-z]+;/'], ' ', $src);
            self::assertSame([], preg_match_all('/[A-Za-z]{2,}/', $text, $m) > 0 ? $m[0] : [], "{$name}: a word typed in the template instead of taken from Words");
        }
    }

    /**
     * The delivery pages (IM6: Receive + invoice, a delivery and its editor, the goods-in bench, incidents; the plain-words pass of
     * U85-U90): every table is a `table.stack` whose cells say what they are on a phone, times are UK time in the screens' one form
     * ($when, not $dt or main's $uk), no "(GBP)", and no word is typed in the template: every word comes from Words.
     */
    public function testTheDeliveryPagesTurnIntoCardsAndTakeEveryWordFromWords(): void
    {
        $templates = self::templates();
        foreach (['receipts', 'receipt', 'receipt_edit', 'receipt_files', 'bench_list', 'incidents', 'receipt_split', 'receipt_new', 'gi_more'] as $name) { // receipt_split: pack PO; receipt_edit, receipt_new, gi_more: one page (GV)
            $src = $templates[$name . '.php'];
            preg_match_all('/(<div class="scroll">\s*)?<table\b([^>]*)>/i', $src, $tables, PREG_SET_ORDER);
            foreach ($tables as $t) {
                self::assertMatchesRegularExpression('/class="[^"]*\bstack\b/', $t[2], "{$name}: {$t[0]} is cards on a phone");
            }
            preg_match_all('/<td\b[^>]*>/i', $src, $cells);
            foreach ($cells[0] as $td) {
                self::assertMatchesRegularExpression('/data-label=|class="[^"]*\bc-(status|next|head)\b/', $td, "{$name}: {$td} says what it is on a phone");
            }
            foreach (['(UTC)', '$dt(', '$uk(', '(GBP)', 'MiB'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old}");
            }
            $text = (string) preg_replace(['/<\?.*?\?>/s', '/<[^>]*>/', '/&[a-z]+;/'], ' ', $src);
            self::assertSame([], preg_match_all('/[A-Za-z]{2,}/', $text, $m) > 0 ? $m[0] : [], "{$name}: a word typed in the template instead of taken from Words");
        }
        // The browser's prompts of these pages come from Words too (app.js reads them from data- attributes).
        self::assertStringContainsString('data-unsaved-text=', $templates['receipt_edit.php']);
        self::assertStringContainsString('data-not-here=', $templates['receipt_edit.php']);
        self::assertArrayNotHasKey('receipt_bench.php', $templates, 'the bench check is part of the one delivery page (docs/decisions.md GV2)');
        self::assertStringContainsString('data-too-big=', $templates['receipt_files.php']);
    }

    /**
     * The set-it-yourself pages (0019; docs/decisions.md Y36): every table is a `table.stack` whose cells say what they are on a phone,
     * times are UK time ($when), and no word is typed in the template: every word comes from Words (the website commands come from
     * Admin\Sites, in <code>). The QR code is markup only: no image, no SVG, no inline style.
     */
    public function testTheSetItYourselfPagesTurnIntoCardsAndTakeEveryWordFromWords(): void
    {
        $templates = self::templates();
        foreach (['setting', 'config_history', 'approvals', 'reasons', 'reason', 'warehouses', 'warehouse', 'sites', 'integrity', 'audit', 'access', 'staff_sheet',
            'enrol', 'new_code', 'staff_requests', 'people', 'person', 'settings'] as $name) {
            $src = $templates[$name . '.php'];
            preg_match_all('/<table\b([^>]*)>/i', $src, $tables, PREG_SET_ORDER);
            foreach ($tables as $t) {
                self::assertMatchesRegularExpression('/class="[^"]*\bstack\b/', $t[1], "{$name}: {$t[0]} is cards on a phone");
            }
            preg_match_all('/<td\b[^>]*>/i', $src, $cells);
            foreach ($cells[0] as $td) {
                self::assertMatchesRegularExpression('/data-label=|class="[^"]*\bc-(status|next|head)\b/', $td, "{$name}: {$td} says what it is on a phone");
            }
            foreach (['(UTC)', '$dt(', '<svg', '<img', 'data:'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old}");
            }
            if (in_array($name, ['people', 'person', 'settings'], true)) {
                continue; // older pages: their words were checked by the start and settings pass (U41)
            }
            $text = (string) preg_replace(['/<\?.*?\?>/s', '/<[^>]*>/', '/&[a-z]+;/'], ' ', $src);
            self::assertSame([], preg_match_all('/[A-Za-z]{2,}/', $text, $m) > 0 ? $m[0] : [], "{$name}: a word typed in the template instead of taken from Words");
        }
        self::assertStringContainsString('<i class="d"></i>', $templates['staff_sheet.php'], 'the QR code is one element per module');
        self::assertStringContainsString('<i class="d"></i>', $templates['new_code.php'], 'the person\'s own page draws its fresh code the same way');
    }

    /**
     * The stock records' pages (pack A1: Stock In, Stock Out, Adjustments, Transfers, Releases, the balance owed; docs/decisions.md SO10):
     * every table is a `table.stack` whose cells say what they are on a phone, times are UK time, no "(GBP)", and no word is typed in the
     * template: every word comes from Words (a kind's words are handed in from Words::STOCK_KIND).
     */
    public function testTheStockRecordPagesTurnIntoCardsAndTakeEveryWordFromWords(): void
    {
        $templates = self::templates();
        // The counting pages of pack A2a (Stock > Counts) are held to the same rules.
        foreach (['stock_ops', 'stock_op', 'stock_op_fields', 'stock_op_bar', 'stock_op_files', 'stock_accounts', 'decide_box',
            'stock_counts', 'stock_count_sheets', 'stock_count_reviews', 'stock_count', 'stock_count_before'] as $name) {
            $src = $templates[$name . '.php'];
            preg_match_all('/<table\b([^>]*)>/i', $src, $tables, PREG_SET_ORDER);
            foreach ($tables as $t) {
                self::assertMatchesRegularExpression('/class="[^"]*\bstack\b/', $t[1], "{$name}: {$t[0]} is cards on a phone");
            }
            preg_match_all('/<td\b[^>]*>/i', $src, $cells);
            foreach ($cells[0] as $td) {
                self::assertMatchesRegularExpression('/data-label=|class="[^"]*\bc-(status|next|head)\b/', $td, "{$name}: {$td} says what it is on a phone");
            }
            foreach (['(UTC)', '$dt(', '(GBP)', '<svg', '<img', 'data:'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old}");
            }
            $text = (string) preg_replace(['/<\?.*?\?>/s', '/<[^>]*>/', '/&[a-z]+;/'], ' ', $src);
            self::assertSame([], preg_match_all('/[A-Za-z]{2,}/', $text, $m) > 0 ? $m[0] : [], "{$name}: a word typed in the template instead of taken from Words");
        }
        self::assertStringContainsString('enctype="multipart/form-data"', $templates['stock_op_files.php'], 'a record\'s files are uploaded');
        self::assertStringContainsString("\$partial('stock_op_files'", $templates['stock_op.php'], 'on its page');
    }

    public function testEveryPostFormCarriesTheCsrfToken(): void
    {
        $posts = 0;
        foreach (self::templates() as $name => $src) {
            preg_match_all('#<form\b([^>]*)>(.*?)</form>#is', $src, $forms, PREG_SET_ORDER);
            foreach ($forms as $f) {
                if (preg_match('/type="file"/i', $f[2]) === 1) {
                    // An upload (I-2): a multipart POST, else the browser sends the file name only.
                    self::assertMatchesRegularExpression('/method="post"/i', $f[1], "{$name}: a file upload is a POST");
                    self::assertMatchesRegularExpression('#enctype="multipart/form-data"#i', $f[1], "{$name}: a form with a file field must be multipart");
                }
                if (preg_match('/method="post"/i', $f[1]) === 1) {
                    $posts++;
                    self::assertMatchesRegularExpression('#<input type="hidden" name="csrf" value="<\?= \$e\(\$csrf\) \?>">#', $f[2], "{$name}: a POST form without the csrf field");
                } else {
                    self::assertMatchesRegularExpression('/method="get"/i', $f[1], "{$name}: a form that is neither GET nor POST");
                    self::assertStringNotContainsString('name="csrf"', $f[2], "{$name}: a token in a GET form would end up in URLs and logs");
                }
            }
        }
        self::assertGreaterThanOrEqual(11, $posts, 'login, password, logout, decide, approve, withdraw, person roles, person active, '
            . 'document approve, document reject, document reverse');
    }

    public function testThePageBodiesRenderWithHostileValuesInert(): void
    {
        // The helpers themselves, as the templates get them from View (no database needed).
        $view = new View(View::defaultDir(), ['csrf' => 'tok"><b>', 'who' => null]);
        $evil = '<script>alert(1)</script>"\'&';
        $html = $view->render('login', ['error' => $evil, 'email' => $evil]);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&quot;&apos;&amp;', $html);
        self::assertStringNotContainsString('tok"><b>', $html);
        self::assertStringContainsString('tok&quot;&gt;&lt;b&gt;', $html);
    }

    /**
     * I14 and the owner's request of 8 Oct 2026, in the approved redesign's shell (Sidebar.dc.html, Phone.dc.html, 30 Oct 2026; docs/decisions.md
     * RD1, RD5): the layout draws the person's sidebar (the CW tile, the name and the stores, the find box, one row per section with its
     * coloured icon chip and its count with words for a screen reader, dividers above Items and Reports, the current section marked and
     * open with its entries, the page shown without a link), the person, Change password and Sign out at its bottom, the phone's top bar
     * (the CW tile, the section's name, Find and Menu), the phone's bottom bar after the sidebar (Home, Receive, Count, Approvals, More),
     * the page's create button and the two strips; no bell, no tab row, no third level, no svg.
     */
    public function testTheLayoutDrawsTheSidebarOfThePersonsJobs(): void
    {
        $who = new StaffIdentity(7, 'b@test.invalid', 'Bea <b>', ['buyer', 'mapping_lead'], false, 'sid');
        $view = new View(View::defaultDir(), ['csrf' => 'tok', 'who' => $who]);
        $f = Sections::frame($who->roles, ['linking_pending' => 3], '/ui/review', ['queue' => 'pending']);
        $html = $view->page('home', ['newOrder' => '/ui/purchasing/orders/new'] + self::homeVars($who),
            ['title' => 'Home', 'active' => '', 'notice' => null, 'nav' => $f['nav'], 'pagebar' => $f['pagebar'], 'segments' => $f['segments'],
                'actions' => $f['actions'], 'list' => $f['list'], 'searchBox' => true, 'stores' => ['Vape and Go', 'Electrofag <b>', 'Vape Big'], 'tabs' => $f['phone'],
                'testSystem' => false, 'switchedOff' => null]);
        $start = (int) strpos($html, '<nav class="side" id="menu" aria-label="Main">');
        self::assertGreaterThan(0, $start);
        $nav = substr($html, $start, (int) strpos($html, '</nav>', $start) - $start);
        // The CW tile, the name and the stores (escaped), the find box (the item search, a GET form).
        self::assertStringContainsString('<a class="side-brand" href="/ui/"><span class="brand-tile" aria-hidden="true">CW</span><span class="brand-text">'
            . '<span class="brand-name">Central Warehouse</span><span class="brand-stores">Vape and Go · Electrofag &lt;b&gt; · Vape Big</span></span></a>', $nav);
        self::assertStringContainsString('<form class="side-find" method="get" action="/ui/search" role="search">', $nav);
        self::assertStringContainsString('<input id="side-find" type="search" name="q" maxlength="100" placeholder="' . Words::UI['side_find'] . '" autocomplete="off">', $nav);
        // One row per section the person has, in Sidebar.dc.html's order, a divider above Items and Reports; each its icon chip in its colour.
        self::assertSame(['Home', 'Approvals', 'Items', 'Inventory', 'Purchases', 'Sales', 'Store listings', 'By item', 'Check a match', 'Reports', 'Settings'],
            preg_match_all('#<span class="nav-label">([^<]*)</span>#', $nav, $labels) > 0 ? $labels[1] : [], 'a buyer\'s and matching lead\'s rows, the current one open');
        self::assertSame(2, substr_count($nav, '<hr class="nav-gap">'));
        self::assertStringContainsString('</ul>' . "\n" . '    <hr class="nav-gap">' . "\n" . '    <ul class="nav">' . "\n"
            . '      <li><a class="nav-item sec-items" href="/ui/items/cards"><span class="nav-chip" aria-hidden="true"><span class="ico ico-sec-items"></span></span>'
            . '<span class="nav-label">Items</span></a>', $nav);
        self::assertStringContainsString('<li><a class="nav-item sec-listings open" href="/ui/review/products" aria-current="page"><span class="nav-chip" aria-hidden="true">'
            . '<span class="ico ico-sec-listings"></span></span><span class="nav-label">Store listings</span><span class="count" title="3 waiting for your second OK">3'
            . '<span class="visually-hidden"> waiting for your second OK</span></span></a>', $nav, 'the current section: tinted, open, what waits in it');
        self::assertStringContainsString('<ul class="nav-sub sec-listings" aria-label="Store listings">' . "\n"
            . '          <li><a class="nav-sub-item" href="/ui/review/products"><span class="nav-label">By item</span></a></li>' . "\n"
            . '          <li><a class="nav-sub-item" href="/ui/review"><span class="nav-label">Check a match</span></a></li>' . "\n" . '        </ul>', $nav,
            'its entries, no specialist page and no third level (Second approval is shown: no entry is current, RD6)');
        self::assertSame(1, substr_count($nav, 'aria-current="page"'), 'one current entry');
        self::assertStringNotContainsString('nav-seg', $nav, 'two levels only');
        self::assertStringNotContainsString('side-label', $nav, 'no "Every day" / "More" groups any more');
        self::assertStringContainsString('<span class="role">Buyer · Matching lead</span>', $nav, 'the jobs in words, not role codes');
        self::assertStringContainsString('<span class="avatar" aria-hidden="true">B&lt;</span>', $nav);
        self::assertStringContainsString('href="/ui/password"', $nav, 'Change password at the bottom of the sidebar, in the person\'s menu');
        self::assertStringContainsString('<form class="signout" method="post" action="/ui/logout">', $nav);
        self::assertStringContainsString('<details class="user-menu">', $nav, 'the person\'s menu is a <details>: no script needed');
        self::assertStringNotContainsString('icon-btn bell', $html, 'no bell (the Approvals row carries the count)');
        self::assertStringContainsString('Bea &lt;b&gt;', $html);
        self::assertStringNotContainsString('buyer, mapping_lead', $html, 'no role codes in the frame');
        // The phone's top bar (before the sidebar; hidden from 700 px): the CW tile (Home), the section's name, Find and Menu.
        $bar = (int) strpos($html, '<header class="appbar">');
        self::assertGreaterThan(0, $bar);
        self::assertLessThan($start, $bar);
        self::assertStringContainsString('<header class="appbar">' . "\n"
            . '  <a class="appbar-home" href="/ui/"><span class="brand-tile" aria-hidden="true">CW</span><span class="visually-hidden">Central Warehouse</span></a>' . "\n"
            . '  <span class="appbar-title">Store listings</span>' . "\n"
            . '  <a class="icon-btn" href="/ui/search"><span class="ico ico-search" aria-hidden="true"></span><span class="visually-hidden">' . Words::UI['side_find'] . '</span></a>' . "\n"
            . '  <a class="icon-btn menu-btn" href="#menu" aria-controls="menu"><span class="ico ico-menu" aria-hidden="true"></span><span class="visually-hidden">'
            . 'Open the menu (Signed in as Bea &lt;b&gt;)</span></a>' . "\n" . '</header>', $html);
        // The statement (the Main artboard, RD-C15): today's date as the eyebrow, the greeting (no full stop, DC2), + New purchase order on its
        // right (the Find box is the sidebar's).
        $head = substr($html, (int) strpos($html, '<header class="page-head">'));
        self::assertStringStartsWith('<header class="page-head"><div class="ph-text"><p class="ph-eyebrow">' . Html::e(Html::today()) . '</p><div class="ph-title"><h1>'
            . '<span class="stmt">Good morning, Bea</span></h1></div></div><div class="ph-actions"><div class="hm-actions">',
            $head, 'Home\'s eyebrow is today\'s date; its buttons at the right');
        self::assertStringNotContainsString('<p class="lede">', substr($head, 0, (int) strpos($head, '</header>')), 'no sentence under the greeting');
        self::assertStringNotContainsString('<nav class="tabs', $html, 'no tab row and no segment row on any page (DC28)');
        self::assertStringNotContainsString('Phase', $html, 'no phase codes');
        self::assertStringContainsString('<a class="skip" href="#main">', $html, 'a skip link first');
        self::assertStringContainsString('<main id="main" class="work is-list"', $html, 'a list (RD10)');
        // The phone's bottom bar after the sidebar: Home, Receive (not a buyer's), Count, Approvals, More; a page of another section marks none.
        $tabs = (int) strpos($html, '<nav class="tabbar" aria-label="Main tasks">');
        self::assertGreaterThan($start, $tabs);
        self::assertStringContainsString('<a href="/ui/"><span class="ico ico-sec-home" aria-hidden="true"></span><span>Home</span></a>' . "\n"
            . '  <a href="/ui/stock/counts"><span class="ico ico-count" aria-hidden="true"></span><span>Count</span></a>' . "\n"
            . '  <a href="/ui/approvals"><span class="ico ico-sec-approvals" aria-hidden="true"></span><span>Approvals</span></a>' . "\n"
            . '  <a href="#menu"><span class="ico ico-dots" aria-hidden="true"></span><span>More</span></a>', substr($html, $tabs),
            'Phone.dc.html (a matching lead answers the new products: Approvals opens Waiting for you, docs/decisions.md SC9)');
        self::assertStringNotContainsString('test-system', $html);
        self::assertStringNotContainsString('admin-off', $html);
        self::assertStringNotContainsString('<svg', $html, 'the icons are the sprite drawn by the stylesheet: a page has no svg (UiSecurityTest::assertInert)');
        self::assertStringNotContainsString('class="frame-only"', $html, 'the page drew its statement, so the layout draws no frame of its own');

        // The entry of the page shown has no link (CV13); the section counts its inbox (AV10).
        $f = Sections::frame(['stock_controller'], ['approvals_inbox' => 4], '/ui/stock');
        $html = $view->page('home', self::homeVars($who), ['title' => 'x', 'active' => '', 'notice' => null, 'nav' => $f['nav'], 'pagebar' => $f['pagebar'],
            'segments' => [], 'actions' => [], 'searchBox' => true, 'tabs' => $f['phone'], 'testSystem' => false, 'switchedOff' => null]);
        self::assertStringContainsString('<li><a class="nav-sub-item" aria-current="page"><span class="nav-label">Stock on hand</span></a></li>', $html);
        self::assertStringContainsString('<a class="nav-item sec-inventory open" href="/ui/stock" aria-current="true">', $html, 'it holds the page');
        self::assertStringContainsString('<span class="nav-label">Approvals</span><span class="count" title="4 records waiting for your answer">4', $html);
        self::assertStringContainsString('<a href="/ui/approvals"><span class="ico ico-sec-approvals" aria-hidden="true"></span><span>Approvals</span><span class="tb-badge"', $html);
        self::assertStringNotContainsString('nav-sub-item more', $html, 'no specialist or "not built yet" page in the menu');
        $f = Sections::frame(['buyer'], [], '/ui/purchasing/orders');
        $html = $view->page('home', self::homeVars($who), ['title' => 'x', 'active' => '', 'notice' => null, 'nav' => $f['nav'], 'pagebar' => $f['pagebar'],
            'segments' => [], 'actions' => $f['actions'], 'searchBox' => true, 'tabs' => $f['phone'], 'testSystem' => false, 'switchedOff' => null]);
        // The page's create button on the right of its statement, alone (DC4: no second More of the section's other "New …").
        self::assertStringContainsString('<div class="ph-actions"><a class="btn primary" href="/ui/purchasing/orders/new"><span class="ico ico-plus" aria-hidden="true"></span>'
            . '<span>New purchase order</span></a>' . "\n" . '</div>', $html);
        self::assertStringNotContainsString(Words::UI['more_new'], $html);
        self::assertSame(1, substr_count($html, 'btn primary'), 'one main button');
        self::assertStringNotContainsString('class="flow"', $html, 'no buying-flow strip (DC5)');

        // The test system and the owner's account with Admin: the two strips.
        $owner = new StaffIdentity(9, 'o@test.invalid', 'Owner', ['admin', 'mapping_lead', 'reviewer'], false, 'sid');
        $f = Sections::frame($owner->roles, [], '/ui/');
        $html = (new View(View::defaultDir(), ['csrf' => 'tok', 'who' => $owner]))->page('home', self::homeVars($owner), ['title' => 'Home', 'active' => '', 'notice' => null,
            'nav' => $f['nav'], 'pagebar' => $f['pagebar'], 'segments' => [], 'actions' => [], 'searchBox' => true, 'tabs' => $f['phone'],
            'testSystem' => true, 'switchedOff' => Words::switchedOffNote($owner->roles)]);
        self::assertStringContainsString('<p class="strip test-system" role="note">TEST SYSTEM: nothing here is real</p>', $html);
        self::assertStringContainsString('Your Reviewer and Matching lead jobs are switched off because this account also has Admin. '
            . 'Ask Fazil to take Admin off this account.', $html);
        self::assertStringContainsString('<details class="help"><summary aria-label="What does &quot;switched off&quot; mean?"', $html, 'with its "?"');
        self::assertStringContainsString('<span class="role">Admin · Matching lead (off) · Reviewer (off)</span>', $html);
        self::assertStringContainsString('<a class="nav-item sec-home" href="/ui/" aria-current="page">', $html, 'Home: the page itself');

        $none = new StaffIdentity(8, 'n@test.invalid', 'Nobody', [], false, 'sid');
        $html = (new View(View::defaultDir(), ['csrf' => 'tok', 'who' => $none]))->page('home', self::homeVars($none),
            ['title' => 'Home', 'active' => 'home', 'notice' => null, 'nav' => [], 'tabs' => [], 'searchBox' => false]);
        self::assertStringNotContainsString('<ul class="nav">', $html);
        self::assertStringNotContainsString('<nav class="tabbar"', $html);
        self::assertStringNotContainsString('href="/ui/search"', $html);
        self::assertStringNotContainsString('menu-btn', $html, 'nothing to open');
        self::assertStringContainsString(Words::TASK['no_job']['text'], $html);
        self::assertStringContainsString('<form class="signout" method="post" action="/ui/logout">', $html, 'sign out is always there');
    }

    /**
     * ONE Show per page (the integration of the redesign, 30 Oct 2026; docs/decisions.md RD-I2): a grouped page whose toolbar has its own
     * filter fields draws them inside the group's Show ($showStart … $showEnd around its div.tb-state: the group's pages, then the fields,
     * one panel) and the head draws no Show row; with one page in the group the fields as before; Settings' section list says it is the
     * group's ($showNav); a page that draws its own More beside its title lists the section's specialist pages ($sectionMore, RD6).
     */
    public function testOneShowHoldsThePagesOwnFieldsAndTheHeadDrawsNoSecond(): void
    {
        $dir = sys_get_temp_dir() . '/cw-show-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (['layout', 'page_frame', 'split', 'show_menu', 'list_more'] as $t) {
                copy(View::defaultDir() . '/' . $t . '.php', $dir . '/' . $t . '.php');
            }
            file_put_contents($dir . '/page.php', "<?= \$head('Goods received') ?>\n<form class=\"toolbar\" method=\"get\">\n  <?= \$showStart() ?>\n  <div class=\"tb-state\">\n"
                . "    <select id=\"tb-show\" name=\"show\"><option value=\"\">Open</option></select>\n    <button type=\"submit\" class=\"btn sm\">Show</button>\n"
                . "  </div>\n  <?= \$showEnd() ?>\n</form>\n");
            file_put_contents($dir . '/nav.php', "<?= \$head('Company') ?>\n<?= \$showNav() ?><nav class=\"set-nav\"></nav>\n");
            file_put_contents($dir . '/alone.php', "<?= \$head('Company') ?>\n");
            // A filter on inside the closed Show, or inside the page head's More, is said on the control (the fix round, RD-F5).
            file_put_contents($dir . '/onpage.php', "<?= \$head('Goods received') ?>\n<form class=\"toolbar\" method=\"get\">\n  <?= \$showStart() ?>\n  <div class=\"tb-state\">\n"
                . "    <select name=\"show\"><option value=\"\">Open</option><option value=\"all\" selected>All</option></select>\n"
                . "    <select name=\"kind\"><option value=\"\" selected>Any</option><option value=\"x\">X</option></select>\n"
                . "    <label class=\"choice\"><input type=\"checkbox\" name=\"off\" value=\"1\" checked> Off too</label>\n"
                . "    <input type=\"hidden\" name=\"supplier\" value=\"7\">\n    <button type=\"submit\" class=\"btn sm\">Show</button>\n  </div>\n  <?= \$showEnd() ?>\n</form>\n");
            file_put_contents($dir . '/moreon.php', "<?= \$head('Stock on hand', menu: \$m) ?>\n");
            file_put_contents($dir . '/more.php', "<?= \$head('Product matching', side: '') ?>\n<?php foreach (\$sectionMore() as \$p): ?><a class=\"m\" href=\"<?= \$u((string) \$p['href'], \$p['query']) ?>\"><?= \$e(\$p['label']) ?></a>\n<?php endforeach; ?>\n");
            // One job at a time: each page's group as that job sees it.
            $view = static fn (string $job): View => new View($dir, ['csrf' => 'tok', 'who' => new StaffIdentity(7, 'b@test.invalid', 'Bea', [$job], false, 'sid')]);
            $frame = static function (string $job, string $path): array {
                $f = Sections::frame([$job], [], $path);
                return ['title' => 'x', 'active' => '', 'notice' => null, 'nav' => $f['nav'], 'pagebar' => $f['pagebar'], 'segments' => $f['segments'],
                    'actions' => $f['actions'], 'searchBox' => false, 'tabs' => [], 'testSystem' => false, 'switchedOff' => null];
            };
            $html = $view('goods_in')->page('page', [], $frame('goods_in', '/ui/receiving'));
            self::assertSame(1, substr_count($html, '<details class="show-menu">'), 'ONE Show');
            self::assertStringNotContainsString('show-row', $html, 'the head draws no second');
            self::assertStringContainsString('<form class="toolbar" method="get">' . "\n" . '  <details class="show-menu">', $html, 'in the toolbar');
            self::assertStringContainsString('<li><span class="show-item" aria-current="page"><span class="show-name">' . Words::SEGMENT['receiving'] . '</span></span></li>', $html);
            self::assertStringContainsString('<li><a class="show-item" href="/ui/receiving/bench"><span class="show-name">' . Words::SEGMENT['bench'] . '</span></a></li>', $html);
            self::assertMatchesRegularExpression('#<div class="show-panel">\s*<ul class="show-list"[^>]*>.*</ul>\s*<div class="tb-state">\s*<select id="tb-show" name="show">'
                . '.*<button type="submit" class="btn sm">Show</button>\s*</div>\s*</div></details>\s*</form>#s', $html, 'the page\'s own fields in the same panel, its form');
            // One page in the group (a page outside a group): only the fields, as before.
            $one = $view('goods_in')->page('page', [], $frame('goods_in', '/ui/purchasing/orders'));
            self::assertStringNotContainsString('show-menu', $one);
            self::assertMatchesRegularExpression('#<form class="toolbar" method="get">\s*<div class="tb-state">\s*<select id="tb-show" name="show">.*</button>\s*</div>\s*</form>#s', $one);
            $on = $view('goods_in')->page('onpage', [], $frame('goods_in', '/ui/receiving'));
            self::assertMatchesRegularExpression('#<summary class="show-select">.*<span class="show-now">' . preg_quote(Words::SEGMENT['receiving'], '#')
                . '</span> <span class="count" title="3 ' . Words::CARDS['filters_on'] . '">3<span class="visually-hidden"> ' . Words::CARDS['filters_on'] . '</span></span></summary>#',
                $on, 'the chosen choice, the box ticked and the filter kept from the address: 3 on the closed Show');
            self::assertStringNotContainsString('<span class="count"', (string) preg_replace('#<ul class="show-list".*#s', '', $html), 'none on: no count');
            $m = ['filters' => ['action' => '/ui/stock', 'keep' => [], 'open' => true, 'selects' => [['name' => 'warehouse', 'label' => 'Warehouse', 'value' => '2',
                'options' => ['' => 'Every warehouse', '1' => 'Main', '2' => 'Verify']]], 'ticks' => [['name' => 'below', 'label' => 'Below zero', 'checked' => false]]], 'links' => []];
            $more = $view('stock_controller')->page('moreon', ['m' => $m], $frame('stock_controller', '/ui/stock'));
            self::assertMatchesRegularExpression('#<details class="more">\s*<summary class="btn" aria-label="[^"]*">' . Words::UI['more'] . ' <span class="count" title="1 '
                . Words::CARDS['filters_on'] . '">1<span class="visually-hidden"> ' . Words::CARDS['filters_on'] . '</span></span></summary>#', $more, 'the warehouse chosen: 1 on the closed More');
            // Settings' section list is the group's: no Show row under the head.
            $nav = $view('admin')->page('nav', [], $frame('admin', '/ui/reference/company'));
            self::assertStringNotContainsString('show-menu', $nav);
            self::assertStringContainsString('<nav class="set-nav">', $nav);
            self::assertStringContainsString('<div class="show-row"><details class="show-menu">', $view('admin')->page('alone', [], $frame('admin', '/ui/reference/company')),
                'without it the head draws the group');
            // Product matching's own More: the section's specialist pages (RD6), the head drawing no More of its own (side).
            $more = $view('mapping_lead')->page('more', [], $frame('mapping_lead', '/ui/review/products'));
            self::assertSame(0, substr_count($more, '<details class="more">'));
            self::assertSame(['Store products', 'Spot check', 'Second approval', 'New variants', 'Duplicates', 'Shop items not linked'], // CW-1145 (HY5)
                preg_match_all('#<a class="m" href="[^"]*">([^<]*)</a>#', $more, $m) > 0 ? $m[1] : []);
        } catch (\InvalidArgumentException $e) {
            self::fail($e->getMessage());
        } finally {
            array_map('unlink', glob($dir . '/*.php') ?: []);
            rmdir($dir);
        }
    }

    /**
     * Every page opens with its statement, drawn by ONE helper ($head; the approved mockups, docs/decisions.md DC1-DC3): the section as an
     * UPPERCASE eyebrow, the heading (no full stop), the state chips, its "?" help and, for a person who can only look, the "?" that says who
     * changes it (no sentence under the heading), the create button on the right; then the section's tabs. No template writes an <h1> of its
     * own.
     */
    public function testEveryPageOpensWithItsStatement(): void
    {
        $heads = 0;
        foreach (self::templates() as $name => $src) {
            self::assertStringNotContainsString('<h1', $src, "{$name}: the heading is the statement's (\$head)");
            $heads += min(1, substr_count($src, '$head('));
        }
        self::assertGreaterThanOrEqual(115, $heads, 'every page template draws its statement');

        // The helper in a page of its own (a template dir with the layout, the frame and the create button).
        $dir = sys_get_temp_dir() . '/cw-head-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (['layout', 'page_frame', 'split', 'show_menu'] as $t) {
                copy(View::defaultDir() . '/' . $t . '.php', $dir . '/' . $t . '.php');
            }
            file_put_contents($dir . '/page.php', '<?= $head($title, intro: \'orders\', look: $look, chips: $chip(\'done\', $title), aside: $explain(\'second_ok\', \'x\'), tag: $tag) ?>' . "\n");
            $who = new StaffIdentity(7, 'b@test.invalid', 'Bea', ['goods_in'], false, 'sid');
            $f = Sections::frame($who->roles, [], '/ui/receiving');
            $html = (new View($dir, ['csrf' => 'tok', 'who' => $who]))->page('page', ['title' => 'PO-1 <b>', 'look' => 'Buyers', 'tag' => 'x&y'],
                ['title' => 'x', 'active' => '', 'notice' => null, 'nav' => $f['nav'], 'pagebar' => $f['pagebar'], 'segments' => $f['segments'],
                    'actions' => $f['actions'], 'searchBox' => false, 'tabs' => [], 'testSystem' => false, 'switchedOff' => null]);
        } finally {
            array_map('unlink', glob($dir . '/*.php') ?: []);
            rmdir($dir);
        }
        self::assertStringContainsString('<header class="page-head"><div class="ph-text"><p class="ph-eyebrow"><span class="ph-tag">x&amp;y</span></p>'
            . '<div class="ph-title"><h1><span class="stmt">PO-1 &lt;b&gt;</span> <span class="chip done">PO-1 &lt;b&gt;</span></h1><details class="help look-only">'
            . '<summary aria-label="What does &quot;x&quot; mean?" title="What does &quot;x&quot; mean?"></summary><div class="help-body"><p>', $html,
            'no section eyebrow (RD3: a list is its title): only the tag the page gives; the heading and its pill escaped');
        self::assertStringContainsString('<p>You can look; Buyers change this.</p></div></details></div></div><div class="ph-actions"><a class="btn primary" href="/ui/receiving/new">', $html,
            'no sentence: who changes it is the last line of the page\'s own "?"; the create button on the right');
        $at = (int) strpos($html, '<header class="page-head">');
        $header = substr($html, $at, (int) strpos($html, '</header>', $at) - $at);
        self::assertSame(1, substr_count($header, '<details class="help'), 'ONE "?" beside a heading (docs/decisions.md DC34; Store orders showed two)');
        self::assertStringNotContainsString('<p class="lede">', $html);
        self::assertStringNotContainsString('<nav class="tabs"', $html, 'no tab row under the statement (DC28)');
        self::assertSame(1, substr_count($html, '<h1'));
        self::assertStringNotContainsString('frame-only', $html);
        // The group's Show right under the statement (RD2), the page drawing none: the page shown is the current choice, not a link.
        self::assertStringContainsString('</header><div class="show-row"><details class="show-menu">' . "\n"
            . '  <summary class="show-select"><span class="visually-hidden">Show: </span><span class="show-now">' . Words::SEGMENT['receiving'] . '</span></summary>', $html);
        self::assertStringContainsString('<li><span class="show-item" aria-current="page"><span class="show-name">' . Words::SEGMENT['receiving'] . '</span></span></li>', $html);
        self::assertStringContainsString('<li><a class="show-item" href="/ui/receiving/bench"><span class="show-name">' . Words::SEGMENT['bench'] . '</span></a></li>', $html);
        self::assertStringNotContainsString('<!--cw:show-->', $html, 'the slot never shows');

        // The statement itself: the heading as typed, no full stop added; the parts it leaves out are not drawn.
        self::assertSame('<header class="page-head"><div class="ph-text"><p class="ph-eyebrow">Error 404</p><div class="ph-title"><h1><span class="stmt">Is it the same?</span>'
            . '</h1></div></div></header>', Html::statement('Error 404', 'Is it the same?'));
        self::assertStringContainsString('<span class="stmt">Orders</span>', Html::statement('', 'Orders'));
        self::assertStringNotContainsString('ph-eyebrow', Html::statement('', 'Orders'));
        self::assertSame('<p class="lede">A <span class="lede-more">B &amp; C</span></p>', Html::lede('A', 'B & C'));
        self::assertSame('', Html::lede('', ''));
        self::assertSame('Monday 19 October', Html::today(new \DateTimeImmutable('2026-10-18 23:30:00', new \DateTimeZone('UTC'))), 'London time (BST)');
    }

    /**
     * Design conformance (the owner, 30 Oct 2026: "strictly follow our design guidelines"; the approved mockups of 29 Oct 2026; docs/decisions.md
     * DC1-DC8), one pin per shared difference of the audit's section A: the heading has no full stop and no sentence under it (only the steps of
     * View::INTRO_KEPT keep their line), who may change a look-only page is a "?" beside it, a record's eyebrow is its list with "›"; the page's
     * "+ New" is in the header with no second More of the section's other create actions and no buying-flow strip; where the page's Show
     * replaces its tab's segments they head the tab row's More; the shell is HM_Home's and HM_Phone's (the plain name, words without icons, no
     * bell, the person's initials opening the menu); every page name is in sentence case.
     */
    public function testTheSharedPartsFollowTheApprovedMockups(): void
    {
        // DC2: no full stop, drawn or typed.
        self::assertSame('<header class="page-head"><div class="ph-text"><p class="ph-eyebrow">Purchasing</p><div class="ph-title"><h1><span class="stmt">Purchase orders</span>'
            . '</h1></div></div></header>', Html::statement('Purchasing', 'Purchase orders'));
        // RD3 (was DC3): a record has "‹ list" above its title (the "‹" is the stylesheet's, so the link's words are the list's name).
        self::assertSame('<header class="page-head"><div class="ph-text"><p class="ph-back"><a href="/ui/stock/counts">Counts</a></p>'
            . '<div class="ph-title"><h1><span class="stmt">Count sheet CNT-1</span></h1></div></div></header>',
            Html::statement('', 'Count sheet CNT-1', back: ['/ui/stock/counts', 'Counts']));
        // DC37: with a tag (the store and how many are left) after the list: "‹ Store products · Electrofag · 8,767 to match".
        self::assertStringContainsString('<p class="ph-back"><a href="/ui/review/store">Store products</a><span class="ph-tag"> · Electrofag · 8,767 to match</span></p>',
            Html::statement('', 'Is this the same item?', tag: 'Electrofag · 8,767 to match', back: ['/ui/review/store', 'Store products']));
        // DC1: who may change a look-only page, under a "?".
        self::assertSame('<details class="help look-only"><summary aria-label="' . Words::UI['look_help'] . '" title="' . Words::UI['look_help'] . '"></summary>'
            . '<div class="help-body"><p>You can look; Buyers change this.</p></div></details>', Html::lookOnly(sprintf(Words::UI['look_only'], 'Buyers')));
        self::assertSame('', Html::lookOnly(''));
        foreach (View::INTRO_KEPT as $page) {
            self::assertArrayHasKey($page, Words::PAGE_INTRO, "{$page}: a kept intro is a page's intro");
        }
        foreach (Words::INTRO_LOOK as $page => $line) {
            self::assertStringContainsString($line, implode(' ', Words::PAGE_INTRO[$page]), "{$page}: its look-only line is its intro's own words");
        }

        $dir = sys_get_temp_dir() . '/cw-dc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (['layout', 'page_frame', 'split', 'show_menu'] as $t) {
                copy(View::defaultDir() . '/' . $t . '.php', $dir . '/' . $t . '.php');
            }
            file_put_contents($dir . '/page.php', '<?= $head($title, intro: $pi, look: $lk) ?>' . "\n");
            $buyer = new StaffIdentity(7, 'b@test.invalid', 'Bea Smith', ['buyer'], false, 'sid');
            $page = static function (StaffIdentity $who, string $path, array $vars) use ($dir): string {
                $f = Sections::frame($who->roles, ['incidents_open' => 2], $path);
                return (new View($dir, ['csrf' => 'tok', 'who' => $who]))->page('page', $vars, ['title' => 'x', 'active' => '', 'notice' => null, 'nav' => $f['nav'],
                    'pagebar' => $f['pagebar'], 'segments' => $f['segments'], 'actions' => $f['actions'], 'searchBox' => true, 'tabs' => $f['phone'],
                    'testSystem' => false, 'switchedOff' => null]);
            };
            $orders = $page($buyer, '/ui/purchasing/orders', ['title' => Words::MENU['orders'], 'pi' => 'orders', 'lk' => 'Buyers']);
            $kept = $page($buyer, '/ui/purchasing/orders', ['title' => 'x', 'pi' => 'password', 'lk' => null]);
            $goodsIn = $page(new StaffIdentity(8, 'g@test.invalid', 'Gus', ['goods_in'], false, 'sid'), '/ui/receiving',
                ['title' => Words::MENU['receiving'], 'pi' => 'receiving', 'lk' => null]);
        } finally {
            array_map('unlink', glob($dir . '/*.php') ?: []);
            rmdir($dir);
        }
        $head = substr($orders, (int) strpos($orders, '<header class="page-head">'), (int) strpos($orders, '</header>', (int) strpos($orders, '<header class="page-head">'))
            - (int) strpos($orders, '<header class="page-head">'));
        self::assertStringNotContainsString('<p class="lede">', $orders, 'DC1: no sentence under the heading');
        self::assertStringNotContainsString(Html::e(Words::PAGE_INTRO['orders'][0]), $orders);
        self::assertStringContainsString('<h1><span class="stmt">Purchase orders</span></h1><details class="help look-only">', $head, 'DC1: the look-only line is a "?"');
        self::assertStringContainsString('<p class="lede">' . Html::e(Words::PAGE_INTRO['password'][0]) . ' <span class="lede-more">', $kept, 'DC1: a kept step\'s rule');
        // DC4: "+ New" in the header, alone: no second More of the section's other create actions.
        self::assertStringContainsString('<div class="ph-actions"><a class="btn primary" href="/ui/purchasing/orders/new"><span class="ico ico-plus" aria-hidden="true"></span>'
            . '<span>New purchase order</span></a>' . "\n" . '</div>', $orders);
        self::assertStringNotContainsString(Words::UI['more_new'], $orders);
        self::assertCount(1, Sections::frame(['buyer', 'purchasing_manager'], [], '/ui/purchasing/orders')['actions'], 'DC4: the page\'s own create action only');
        // DC5: no buying-flow strip.
        self::assertStringNotContainsString('class="flow"', $orders);
        self::assertArrayNotHasKey('flow', (array) Sections::frame(['buyer'], [], '/ui/purchasing/orders')['pagebar']);
        // DC28, RD2: no tab row and no segment row; Goods received's pages are its Show, under the statement, each with its count; the
        // sidebar has two levels only (every page is reached from Home: SectionsTest::testEveryPageAPersonMayOpenIsReachedFromHome).
        self::assertStringNotContainsString('<nav class="tabs', $goodsIn);
        self::assertStringNotContainsString('nav-seg', $goodsIn);
        self::assertStringContainsString('<li><span class="show-item" aria-current="page"><span class="show-name">' . Words::SEGMENT['receiving'] . '</span></span></li>' . "\n"
            . '    <li><a class="show-item" href="/ui/receiving/bench"><span class="show-name">' . Words::SEGMENT['bench'] . '</span></a></li>' . "\n"
            . '    <li><a class="show-item" href="/ui/receiving/incidents"><span class="show-name">' . Words::SEGMENT['incidents'] . '</span><span class="count"', $goodsIn);
        self::assertSame(['To receive', 'Checking', 'Issues', 'Duty register', 'Arriving'], array_column(Sections::frame(['goods_in'], [], '/ui/receiving/bench')['segments'], 'label'));
        // RD1: the shell of Sidebar.dc.html and Phone.dc.html: the CW tile, icon chips, no bell, the Menu button on the phone's top bar.
        self::assertStringContainsString('<span class="brand-tile" aria-hidden="true">CW</span>', $orders);
        self::assertStringNotContainsString('icon-btn bell', $orders, 'no bell: the Approvals row carries the count');
        self::assertStringContainsString('<form class="side-find" method="get" action="/ui/search" role="search">', $orders, 'the sidebar\'s find box');
        self::assertSame(0, preg_match('#<a class="nav-item [^"]*"[^>]*><span class="nav-label#', $orders), 'every row has its icon chip');
        self::assertStringContainsString('<a class="icon-btn menu-btn" href="#menu" aria-controls="menu">', $orders);
        self::assertStringNotContainsString('appbar-me', $orders, 'Phone.dc.html: Menu, not the initials');
        self::assertStringContainsString('<form class="signout" method="post" action="/ui/logout">', $orders);
        // DC6: every page name in sentence case (the proper names excepted).
        $proper = ['CW', 'ERPNext', 'VAT', 'UK', 'OK', 'Vape', 'Go', 'Excel', 'CSV', 'PDF', 'PO'];
        foreach (['SECTION', 'NAV', 'MENU', 'SEGMENT', 'NEW', 'PAGE_TITLE'] as $group) {
            foreach (constant(Words::class . '::' . $group) as $key => $text) {
                foreach (array_slice(preg_split('/\s+/u', (string) $text) ?: [], 1) as $w) {
                    self::assertFalse(preg_match('/^[A-Z][a-z]/u', $w) === 1 && !in_array(rtrim($w, ':,.'), $proper, true), "{$group}.{$key} \"{$text}\": sentence case");
                }
            }
        }
        // DC4: no board draws a create button of its own in its toolbar (the header has it).
        self::assertFalse(defined(\CW\Ui\Context::class . '::OWN_TOOLBAR'));
        foreach (['purchase_orders', 'suppliers', 'receipts', 'stock_ops', 'stock_counts'] as $t) {
            self::assertStringNotContainsString('newActions', self::templates()[$t . '.php'], "{$t}: the header draws its \"+ New\"");
        }
    }

    /**
     * Codex review of ui-v5, finding 5: `$head` prints its `chips`, `meta` and `aside` as they are (they hold chips and help the
     * helpers made), so the echo lint's "a helper call" is not enough for them. Each must be built only of helper calls, string
     * literals, `.` and parentheses; a raw value may only stand in the condition of a ternary, never in what it prints.
     */
    public function testTheStatementsRawPartsAreOnlyHelperOutput(): void
    {
        $seen = 0;
        foreach (self::templates() as $name => $src) {
            foreach (self::headCalls($src) as $call) {
                self::assertNotContains(self::UNREADABLE, $call, "{$name}: a \$head call the lint cannot read (a double-quoted or heredoc string, or no closing bracket)");
                $args = self::headArgs($call);
                self::assertSame([], array_filter(array_keys($args), static fn (string $k): bool => str_starts_with($k, 'unpacked')),
                    "{$name}: no unpacked argument in \$head (the lint cannot see which parameter it fills)");
                foreach ($args as $arg => $expr) {
                    if (in_array($arg, ['chips', 'meta', 'aside'], true)) {
                        $seen++;
                        self::assertTrue(self::onlyHelperOutput($expr), "{$name}: `{$arg}: {$expr}` prints something that is not a helper's output");
                    }
                }
            }
        }
        self::assertGreaterThan(30, $seen, 'the lint found the raw parts');
        // The lint itself.
        foreach (['$chip(\'done\', $t)', '$stateChip(\'PO_STATE\', $s) . ($a !== null ? \' \' . $stateChip(\'REVIEW_STATE\', $a) : \'\')',
            '\'<span class="muted">(\' . $e($sku[\'code\']) . \')</span>\'', '$x[\'on\'] === 1 ? $chip(\'done\', $a) : $chip(\'off\', $b)',
            '$explain(\'k\', \\CW\\Ui\\Words::THING[\'second\'])', '($a ? $e($b) : $word(\'X\', \'y\')) . \' · \' . ($c ? $say(\'X\', \'z\', $n) : \'\')'] as $ok) {
            self::assertTrue(self::onlyHelperOutput($ok), $ok);
        }
        foreach (['$row[\'name\']', '$a ? $row[\'name\'] : \'\'', '$chip(\'done\', $t) . $title', '\\CW\\Ui\\Words::say(\'X\', \'y\', $n)', '$e($a) . strtoupper($b)',
            '$a ? $e($b) : $c', '"<b>$name</b>"',
            // Codex's sixth review: $partial draws any template with the values given (the layout prints its `body` as it is).
            '$partial(\'layout\', [\'body\' => $row[\'name\']])', '$partial(\'split\', [\'actions\' => $a])', '$chip(\'done\', $a'] as $bad) {
            self::assertFalse(self::onlyHelperOutput($bad), $bad);
        }
        // Codex's second and third reviews: a comment before the name or holding brackets, the raw parts given by position, an unpacked
        // array: each is read as what it is, and refused.
        foreach (['\'Product\', /* state */ meta: $row[\'name\']', '\'Product\', null, null, $row[\'name\']', '\'P\', null, null, \'\', $row[\'n\']',
            '\'P\', aside: # x' . "\n" . '$row[\'n\']', '\'P\', /* ) . $e( */ meta: $row[\'name\']'] as $call) {
            $calls = self::headCalls('<?= $head(' . $call . ') ?>');
            self::assertCount(1, $calls, $call);
            $raw = array_intersect_key(self::headArgs($calls[0]), array_flip(['chips', 'meta', 'aside']));
            self::assertNotSame([], $raw, $call);
            self::assertContains(false, array_map(static fn (string $x): bool => self::onlyHelperOutput($x), $raw), "{$call}: refused");
        }
        // Codex's fourth review: a bracket inside a double-quoted string ended the call early, so what came after it was never read.
        // A double-quoted or heredoc string, or a call that never closes, is unreadable to the lint, and refused.
        foreach (['"$title)", meta: $row[\'name\']', '"$title)", chips: $row[\'name\']', '"$title)", aside: $row[\'name\']', '"{$t}", meta: $chip(\'done\', $a)',
            "<<<T\n)\nT, meta: \$row['n']",
            // Codex's fifth review: an attribute's `#[` is one token and its `]` another; any part a template does not use is refused.
            '(#[A] fn() => \'Product\')(), meta: $row[\'name\']', '(#[A] fn() => \'P\')(), chips: $row[\'n\']', '(#[A] fn() => \'P\')(), aside: $row[\'n\']',
            'match ($k) { 1 => \'a\' }, meta: $row[\'n\']', '(function () { return \'P\'; })(), meta: $row[\'n\']', '`ls`, meta: $row[\'n\']'] as $call) {
            self::assertContains(self::UNREADABLE, self::headCalls('<?= $head(' . $call . ') ?>')[0], "{$call}: unreadable, refused");
        }
        self::assertContains(self::UNREADABLE, self::headCalls('<?= $head(\'P\', meta: $chip(\'done\', $a) ?>')[0], 'a call that never closes is refused');
        foreach (['\'Product\', ...[\'meta\' => $row[\'name\']]', '...$parts'] as $call) {
            self::assertNotSame([], array_filter(array_keys(self::headArgs(self::headCalls('<?= $head(' . $call . ') ?>')[0])),
                static fn (string $k): bool => str_starts_with($k, 'unpacked')), "{$call}: an unpacked argument is refused");
        }
        self::assertSame(['title' => '$t', 'intro' => '\'x\'', 'chips' => '$chip ( \'done\' , $a )'],
            self::headArgs(self::headCalls('<?= $head($t, \'x\', chips: $chip(\'done\', $a)) ?>')[0]),
            'an argument given by position is the parameter at its place (the tokens joined by spaces)');
        self::assertCount(2, self::headCalls("<p>\$head( in words</p>\n<?= \$head('A') ?>\n<?php /* \$head('B') */ ?>\n<?= \$head('C', meta: \$chip('done', ')')) ?>"),
            'only the calls in the code: not in the markup, not in a comment');
    }

    /**
     * The `$head(...)` calls of a template, each as its argument tokens (no whitespace, no comment): read with PHP's own tokenizer, so
     * a bracket in a string or a comment is never taken for the end of a call, and markup outside `<?php ?>` is never read. A call may
     * hold only the plain parts the templates use (HEAD_TOKENS, HEAD_CHARS: variables, names, single-quoted strings, comparisons,
     * casts, brackets, `.`, `?`, `:`); anything else (a double-quoted or heredoc string, an attribute, a closure, a `match`, braces)
     * is UNREADABLE, as is a call that never closes.
     *
     * @return list<list<string>>
     */
    private static function headCalls(string $src): array
    {
        $toks = [];
        foreach (token_get_all($src) as $tok) {
            if (!(is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                $toks[] = $tok;
            }
        }
        $out = [];
        $n = count($toks);
        for ($i = 0; $i < $n - 1; $i++) {
            if (!(is_array($toks[$i]) && $toks[$i][1] === '$head' && $toks[$i + 1] === '(')) {
                continue;
            }
            $depth = 1;
            $args = [];
            for ($j = $i + 2; $j < $n && $depth > 0; $j++) {
                $tok = $toks[$j];
                if (is_array($tok)) {
                    $args[] = in_array($tok[0], self::HEAD_TOKENS, true) ? $tok[1] : self::UNREADABLE;
                    continue;
                }
                $depth += in_array($tok, ['(', '['], true) ? 1 : (in_array($tok, [')', ']'], true) ? -1 : 0);
                if ($depth > 0) {
                    $args[] = in_array($tok, self::HEAD_CHARS, true) ? $tok : self::UNREADABLE;
                }
            }
            if ($depth > 0) {
                $args[] = self::UNREADABLE; // the call never closes
            }
            $out[] = $args;
            $i = $j - 1;
        }
        return $out;
    }

    /** The token types a `$head` call may hold (headCalls()); T_ELLIPSIS is read so that an unpacked argument can be refused by name. */
    private const HEAD_TOKENS = [T_VARIABLE, T_STRING, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED,
        T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL,
        T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_BOOLEAN_AND, T_BOOLEAN_OR, T_COALESCE, T_INT_CAST, T_STRING_CAST, T_ELLIPSIS];
    /** The one-character tokens a `$head` call may hold. */
    private const HEAD_CHARS = ['(', ')', '[', ']', ',', ':', '?', '.', '!', '<', '>', '+', '-'];

    /** The token headCalls() puts where a call holds what the lint cannot read (it fails the lint). */
    private const UNREADABLE = "\x01unreadable";

    /** The parameters of View's `head` helper, in order (an argument given by position is the one at its place). */
    private const HEAD_PARAMS = ['title', 'intro', 'look', 'chips', 'meta', 'aside', 'lede', 'more', 'tag', 'eyebrow'];

    /**
     * The arguments of a `$head(...)` call (its tokens, headCalls()), by parameter (name => expression): a named one by its name, one
     * given by position by its place in HEAD_PARAMS, an unpacked one (`...$x`) as `unpacked<n>` (which parameter it fills is unknown).
     *
     * @param list<string> $toks
     * @return array<string, string>
     */
    private static function headArgs(array $toks): array
    {
        $parts = [[]];
        $depth = 0;
        foreach ($toks as $text) {
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                $parts[] = [];
                continue;
            }
            $parts[count($parts) - 1][] = $text;
        }
        $out = [];
        foreach ($parts as $i => $part) {
            if ($part === []) {
                continue;
            }
            if ($part[0] === '...') {
                $out['unpacked' . $i] = implode(' ', array_slice($part, 1));
            } elseif (count($part) >= 2 && preg_match('/^[a-z]+$/D', $part[0]) === 1 && $part[1] === ':') {
                $out[$part[0]] = implode(' ', array_slice($part, 2));
            } else {
                $out[self::HEAD_PARAMS[$i] ?? 'extra' . $i] = implode(' ', $part);
            }
        }
        return $out;
    }

    /** @return list<array{0: string, 1: int}> the PHP tokens of an expression (no whitespace, no comment), with their offsets */
    private static function tokens(string $expr): array
    {
        $out = [];
        $pos = -6; // after the '<?php ' prefix
        foreach (token_get_all('<?php ' . $expr) as $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            if ($pos >= 0 && !(is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                // The text of a double-quoted string is marked, so a bracket in it never counts as one of the code's.
                $out[] = [is_array($tok) && $tok[0] === T_ENCAPSED_AND_WHITESPACE ? "\x02" . $text : $text, $pos];
            }
            $pos += strlen($text);
        }
        return $out;
    }

    /** True when an expression prints only helper output: helper calls, string literals, `.`, parentheses and ternaries (any condition). */
    private static function onlyHelperOutput(string $expr): bool
    {
        $toks = array_column(self::tokens($expr), 0);
        return self::safeExpr($toks);
    }

    /** @param list<string> $t */
    private static function safeExpr(array $t): bool
    {
        if ($t === []) {
            return false;
        }
        // A ternary at the top: the condition is free, both branches must be safe.
        $q = self::topLevel($t, '?');
        if ($q !== null) {
            $rest = array_slice($t, $q + 1);
            $c = self::topLevel($rest, ':');
            return $c !== null && self::safeExpr(array_slice($rest, 0, $c)) && self::safeExpr(array_slice($rest, $c + 1));
        }
        // A concatenation of safe terms.
        $term = [];
        $depth = 0;
        foreach ([...$t, '.'] as $tok) {
            if ($tok === '.' && $depth === 0) {
                if (!self::safeTerm($term)) {
                    return false;
                }
                $term = [];
                continue;
            }
            $depth += in_array($tok, ['(', '[', '{'], true) ? 1 : (in_array($tok, [')', ']', '}'], true) ? -1 : 0);
            $term[] = $tok;
        }
        return $depth === 0 && $term === []; // a term left open never reaches its end
    }

    /** @param list<string> $t */
    private static function safeTerm(array $t): bool
    {
        if (count($t) === 1 && preg_match('/^\'(?:[^\'\\\\]|\\\\.)*\'$/s', $t[0]) === 1) {
            return true; // a single-quoted literal
        }
        if (count($t) >= 3 && $t[0] === '(' && end($t) === ')' && self::closes($t)) {
            return self::safeExpr(array_slice($t, 1, -1));
        }
        // Not $partial (it draws any template with the values it is given) and not $head itself.
        $helpers = array_map(static fn (string $h): string => '$' . $h, array_diff(self::HELPERS, ['head', 'partial']));
        return count($t) >= 3 && in_array($t[0], $helpers, true) && $t[1] === '(' && end($t) === ')' && self::closes(array_slice($t, 1));
    }

    /** @param list<string> $t whether $t[0] is closed by its last token (one balanced group) */
    private static function closes(array $t): bool
    {
        $depth = 0;
        foreach ($t as $i => $tok) {
            $depth += in_array($tok, ['(', '[', '{'], true) ? 1 : (in_array($tok, [')', ']', '}'], true) ? -1 : 0);
            if ($depth === 0 && $i < count($t) - 1) {
                return false;
            }
        }
        return $depth === 0;
    }

    /** @param list<string> $t @return int|null the first $tok at nesting depth 0 */
    private static function topLevel(array $t, string $tok): ?int
    {
        $depth = 0;
        foreach ($t as $i => $x) {
            if ($x === $tok && $depth === 0) {
                return $i;
            }
            $depth += in_array($x, ['(', '[', '{'], true) ? 1 : (in_array($x, [')', ']', '}'], true) ? -1 : 0);
        }
        return null;
    }

    /** The variables DashboardController gives home.php, for $who with nothing waiting (no database here). @return array<string, mixed> */
    private static function homeVars(StaffIdentity $who): array
    {
        $home = HomeTasks::build($who->id, $who->roles, []);
        return ['greeting' => 'Good morning, Bea', 'checklist' => HomeTasks::checklist(array_map(\CW\Ui\Controller\DashboardController::row(...), $home['jobs']), null),
            'notes' => array_map(\CW\Ui\Controller\DashboardController::row(...), $home['notes']), 'figures' => [], 'later' => '',
            // (the Main artboard's buttons, the Stores and Today cards: docs/decisions.md RD-C15)
            'receive' => null, 'newOrder' => null, 'inbox' => null, 'stores' => [], 'today' => []];
    }

    /** Codex's sixth review of ui-v5: the layout prints its `body` as it is, so only View::page() draws it, never the $partial helper. */
    public function testThePartialHelperNeverDrawsTheLayout(): void
    {
        $dir = sys_get_temp_dir() . '/cw-partial-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            copy(View::defaultDir() . '/layout.php', $dir . '/layout.php');
            file_put_contents($dir . '/page.php', '<?= $partial(\'layout\', [\'body\' => $raw, \'title\' => \'t\', \'notice\' => null]) ?>' . "\n");
            $view = new View($dir, ['csrf' => 'tok', 'who' => null]);
            try {
                $view->render('page', ['raw' => '<b>RAW</b>']);
                self::fail('the layout was drawn through $partial');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('layout', $e->getMessage());
            }
        } finally {
            array_map('unlink', glob($dir . '/*.php') ?: []);
            rmdir($dir);
        }
    }

    /** A template variable named like a helper would silently replace it (or be replaced): View refuses it. */
    public function testAVariableNamedLikeAHelperIsRefused(): void
    {
        $view = new View(View::defaultDir(), ['csrf' => 'tok', 'who' => null]);
        foreach (self::HELPERS as $helper) {
            try {
                $view->render('error', ['status' => 404, 'code' => 'x', 'heading' => 'h', 'message' => 'm', 'rid' => 'r', $helper => 'oops']);
                self::fail("{$helper}: a variable named like a helper was accepted");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($helper, $e->getMessage());
            }
        }
    }

    /** The plain-words helpers: escaped, and only the markup they are for. */
    public function testTheWordHelpersEscapeAndDrawTheirParts(): void
    {
        $view = new View(View::defaultDir(), ['csrf' => 'tok', 'who' => null]);
        $list = array_map(\CW\Ui\Controller\DashboardController::row(...), [
            ['key' => 'spot_check', 'tone' => 'needs', 'chip' => 'Needs you', 'title' => 'Check <20>', 'count' => 0, 'unit' => 'of 20 checked', 'urgent' => false,
                'progress' => [0, 20], 'line' => 'If all 20 are right, the rest are confirmed together', 'text' => 'If all 20 are right, the rest are confirmed together.',
                'what' => 'You see one at a time.', 'href' => '/ui/review/samples/1', 'button' => 'Check the next one'],
            ['key' => 'bulk', 'tone' => 'waiting', 'chip' => 'Waiting', 'title' => 'Bulk link', 'urgent' => true, 'line' => 'One line', 'href' => '/ui/review',
                'button' => 'Open'],
        ]);
        // Home's "Waiting for you" as the owner's checklist (31 Oct 2026; docs/decisions.md RD-H4): per job ONE link, a box (a look: aria-hidden),
        // its name, ONE short line, its count as a pill (a screen reader hears it with its unit) and its action words at the right.
        $html = $view->render('cards', ['list' => $list, 'notes' => false]);
        self::assertStringStartsWith('<ul class="hm-check" aria-label="' . Words::RD_HOME['jobs_list'] . '">', $html);
        self::assertSame(2, substr_count($html, '<li data-card="'));
        self::assertSame(2, substr_count($html, '<a class="hm-job" href="'), 'each row is ONE link');
        self::assertStringContainsString('<li data-card="spot_check">' . "\n" . '    <a class="hm-job" href="/ui/review/samples/1">' . "\n"
            . '      <span class="hm-box" aria-hidden="true"></span>' . "\n"
            . '      <span class="hm-job-text"><span class="hm-job-t">Check &lt;20&gt;</span> <span class="hm-job-l">If all 20 are right, the rest are confirmed together</span></span>' . "\n"
            . '      <span class="hm-job-n" aria-hidden="true">0/20</span> <span class="visually-hidden">0 of 20 checked</span>' . "\n"
            . '      <span class="hm-job-go">Check the next one<span aria-hidden="true"> ›</span></span>' . "\n" . '    </a>', $html,
            'the box, the name, ONE line, the count as a pill, the action words');
        self::assertStringContainsString('<li data-card="bulk">' . "\n" . '    <a class="hm-job" href="/ui/review">' . "\n"
            . '      <span class="hm-box urgent" aria-hidden="true"></span>' . "\n"
            . '      <span class="hm-job-text"><span class="hm-job-t">Bulk link <span class="hm-urgent">' . Words::RD_HOME['urgent'] . '</span></span> <span class="hm-job-l">One line</span></span>' . "\n"
            . '      <span class="hm-job-go">Open<span aria-hidden="true"> ›</span></span>', $html, 'urgent: the red box and "Urgent"; no number: no pill');
        self::assertSame(1, substr_count($html, 'class="hm-job-n"'));
        foreach (['If all 20 are right, the rest are confirmed together.', 'You see one at a time.', 'class="hm-n"', '<h3', '<ol', 'class="btn', 'hm-hero', 'Start here'] as $gone) {
            self::assertStringNotContainsString($gone, $html, "no {$gone}: no paragraph, no \"What happens:\", no coloured number square, no job numbers");
        }
        $notes = $view->render('cards', ['list' => [$list[1] + ['quiet' => true, 'text' => 'Waiting for x']], 'notes' => true]);
        self::assertStringStartsWith('<ul class="hm-list hm-notes" aria-labelledby="notes-h">', $notes, 'the notes: a list under "Good to know", as before');
        self::assertStringContainsString('<span class="hm-n" aria-hidden="true">!</span>', $notes, 'a note keeps its look: its state instead of a number');
        self::assertStringContainsString('<p class="hm-d"><span class="visually-hidden"><span class="hm-said">Waiting</span>. </span>Waiting for x</p>', $notes);
        self::assertSame(1, substr_count($notes, 'class="hm-go"'), 'its link');
        self::assertSame('<span class="chip info">x &amp; y</span>', Html::chip('nonsense', 'x & y'), 'an unknown tone is info');
        $help = Html::help('how_sure', 'How sure');
        self::assertStringStartsWith('<details class="help"><summary aria-label="What does &quot;How sure&quot; mean?"', $help);
        self::assertStringContainsString('<strong>Strong match:</strong>', $help);
        self::assertStringNotContainsString('**', $help);
        self::assertSame('<div class="empty"><p class="empty-title">No &lt;orders&gt;</p><p>Add a supplier first.</p>'
            . '<p><a class="btn" href="/ui/purchasing/suppliers/new">Add a supplier</a></p></div>', // plain: the page's main is its create button (DS5)
            Html::emptyState('No <orders>', 'Add a supplier first.', '/ui/purchasing/suppliers/new', 'Add a supplier'));
        self::assertSame('', Html::intro(''));
        self::assertSame('<p class="lede">Choose a new password of at least 12 characters. You stay signed in here.</p>', Html::intro(Words::intro('password')));
    }

    /**
     * Home's "Waiting for you" as a checklist in tabs (the owner, 31 Oct 2026: "categorize this under tab and rows list like check box";
     * Main.dc.html; docs/decisions.md RD-H1-RD-H5): All, then a tab per section that has jobs with its count (the tab shown: no link,
     * aria-current), plain links (no script); the urgent job first with its red box and "Urgent"; 8 rows, then "Show N more" in a <details>.
     */
    public function testHomesWaitingForYouIsAChecklistInTabs(): void
    {
        $who = new StaffIdentity(9, 'o@test.invalid', 'Owner', ['mapping_lead', 'reviewer'], false, 'sid');
        $facts = ['code_off' => '2026-10-27 18:00:00.000000', 'company' => ['confirmed' => false, 'missing' => []], 'checks' => ['approval' => 1, 'review' => 2],
            'samples' => [['id' => 1, 'name' => 'o-1', 'size' => 20, 'decided' => 0, 'rest' => 9, 'next_listing' => 501, 'next_position' => 1]],
            'held' => [['sample_id' => 1, 'name' => 'o-1', 'open' => 2]], 'duplicates' => 3, 'pending' => 0,
            'bands' => ['Key' => 5, 'Check' => 1, 'Conflict' => 1], 'barcodes' => 4];
        $home = HomeTasks::build($who->id, $who->roles, $facts);
        $vars = static fn (?string $tab): array => ['checklist' => HomeTasks::checklist(array_map(\CW\Ui\Controller\DashboardController::row(...), $home['jobs']), $tab)]
            + self::homeVars($who);
        $view = new View(View::defaultDir(), ['csrf' => 'tok', 'who' => $who]);
        $html = $view->page('home', $vars(null), ['title' => 'Home', 'active' => 'home', 'notice' => null, 'nav' => [], 'tabs' => [], 'searchBox' => false]);
        $card = substr($html, (int) strpos($html, '<section class="card hm-jobs"'));
        $card = substr($card, 0, (int) strpos($card, '</section>'));
        self::assertStringContainsString('<span class="hm-count">· 11 jobs</span>', $card);
        self::assertStringContainsString('<nav class="tabs hm-tabs" aria-label="' . Words::RD_HOME['kinds'] . '">' . "\n"
            . '    <a class="tab" aria-current="page">All <span class="count">11</span></a>' . "\n"
            . '    <a class="tab" href="/ui/?jobs=settings">Settings <span class="count">2</span></a>' . "\n"
            . '    <a class="tab" href="/ui/?jobs=items">Items <span class="count">1</span></a>' . "\n"
            . '    <a class="tab" href="/ui/?jobs=listings">Store listings <span class="count">6</span></a>' . "\n"
            . '    <a class="tab" href="/ui/?jobs=approvals">Approvals <span class="count">2</span></a>' . "\n"
            . '  </nav>', $card, 'All, then the tabs that have jobs, in the owner\'s order; plain links');
        $fold = (int) strpos($card, '<details class="hm-fold">');
        self::assertGreaterThan(0, $fold);
        self::assertSame(8, substr_count(substr($card, 0, $fold), '<li data-card="'), '8 rows');
        self::assertSame(3, substr_count(substr($card, $fold), '<li data-card="'), 'the rest in the fold');
        self::assertStringContainsString('<details class="hm-fold">' . "\n" . '    <summary>Show 3 more</summary>' . "\n" . '    <ul class="hm-check"', $card);
        self::assertSame(1, preg_match('#<li data-card="([a-z_]+)">\s*<a class="hm-job" href="[^"]*">\s*<span class="hm-box([^"]*)" aria-hidden="true"></span>#', $card, $first));
        self::assertSame(['code_off', ' urgent'], [$first[1], $first[2]], 'the urgent job first, its box red');
        self::assertSame(1, substr_count($card, 'hm-box urgent'));
        self::assertSame(1, substr_count($card, '<span class="hm-urgent">Urgent</span>'));
        self::assertSame(11, substr_count($card, '<span class="hm-job-l">'), 'ONE line per row');
        self::assertStringNotContainsString('class="hm-n"', $card, 'no coloured number squares');
        // A tab: its jobs only, the head's total kept, All a link; the fold only when there are more than 8.
        $listings = $view->page('home', $vars('listings'), ['title' => 'Home', 'active' => 'home', 'notice' => null, 'nav' => [], 'tabs' => [], 'searchBox' => false]);
        self::assertStringContainsString('<span class="hm-count">· 11 jobs</span>', $listings);
        self::assertStringContainsString('<a class="tab" href="/ui/">All <span class="count">11</span></a>', $listings);
        self::assertStringContainsString('<a class="tab" aria-current="page">Store listings <span class="count">6</span></a>', $listings);
        self::assertSame(6, substr_count($listings, '<li data-card="'));
        self::assertStringNotContainsString('hm-fold', $listings);
        // Nothing waiting: no tab row; no job at all: its words, no row.
        self::assertStringNotContainsString('hm-tabs', $view->page('home', self::homeVars($who), ['title' => 'Home', 'active' => 'home', 'notice' => null, 'nav' => [], 'tabs' => [],
            'searchBox' => false]));
    }

    /**
     * True when $expr is one or more helper calls joined by `.`: `$e($x)`, `$e($a) . $e($b)`. Read from its PHP tokens (no whitespace,
     * no comment; the text of a double-quoted string is never a bracket), so a bracket in a comment or a string cannot make a raw value
     * look like part of a call (Codex's seventh review of ui-v5).
     */
    private static function onlyHelperCalls(string $expr): bool
    {
        $t = array_column(self::tokens($expr), 0);
        $helpers = array_map(static fn (string $h): string => '$' . $h, self::HELPERS);
        $term = [];
        $depth = 0;
        foreach ([...$t, '.'] as $tok) {
            if ($tok === '.' && $depth === 0) {
                if (!(count($term) >= 3 && in_array($term[0], $helpers, true) && $term[1] === '(' && end($term) === ')' && self::closes(array_slice($term, 1)))) {
                    return false;
                }
                $term = [];
                continue;
            }
            $depth += in_array($tok, ['(', '[', '{'], true) ? 1 : (in_array($tok, [')', ']', '}'], true) ? -1 : 0);
            $term[] = $tok;
        }
        return $t !== [] && $depth === 0 && $term === []; // an unclosed call never reaches its end
    }

    /**
     * Where a template's code uses a helper variable other than by calling it, writes a variable by its name, or declares something,
     * as "line <n>: what" (testAHelperIsOnlyEverCalled). Read with PHP's tokenizer, whitespace and comments skipped: markup, comments
     * and strings hold none. A call whose name is computed (`('ext' . 'ract')(...)`, `'extract'(...)`) is refused: PHP folds the
     * literals into a direct call. A `)` that closes a control structure's condition is no callee: `if ($ok) ($x = 1);`.
     *
     * @return list<string>
     */
    private static function helperMisuse(string $src): array
    {
        $helpers = array_map(static fn (string $h): string => '$' . $h, self::HELPERS);
        $toks = array_values(array_filter(token_get_all($src), static fn (array|string $t): bool
            => !(is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))));
        $out = [];
        $line = 1;
        $parens = []; // for each open `(`: whether it holds a control structure's condition
        $closedCondition = false; // whether the token before is the `)` of one
        foreach ($toks as $i => $tok) {
            $line = is_array($tok) ? $tok[2] : $line;
            $prev = $toks[$i - 1] ?? null;
            $next = $toks[$i + 1] ?? null;
            $ref = $next === '&' || (is_array($next) && in_array($next[0], [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true));
            $afterRef = $toks[$i + ($ref ? 2 : 1)] ?? null; // what follows a `function` keyword, past a `&`
            if (is_array($tok) && $tok[0] === T_VARIABLE && in_array($tok[1], $helpers, true) && $next !== '(') {
                $out[] = "line {$line}: `{$tok[1]}` then `" . ($next === null ? 'the end' : trim(is_array($next) ? $next[1] : $next)) . '`, not a call';
            } elseif ($tok === '$') {
                $out[] = "line {$line}: a variable variable";
            } elseif (is_array($tok) && in_array($tok[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE], true)
                && preg_match('/(?:^|\\\\)(?:extract|call_user_func|call_user_func_array|define|class_alias)$/iD', $tok[1]) === 1) {
                $out[] = "line {$line}: {$tok[1]}";
            } elseif (is_array($tok) && (in_array($tok[0], [T_NAMESPACE, T_INTERFACE, T_TRAIT, T_ENUM], true)
                || ($tok[0] === T_CLASS && is_array($next) && $next[0] === T_STRING) || ($tok[0] === T_FUNCTION && $afterRef !== '('))) {
                $out[] = "line {$line}: a declaration (`{$tok[1]}`)"; // a closure (`function (`, `function &(`), `::class`, `new class` name none
            } elseif ($tok === '(' && (($prev === ')' && !$closedCondition) || in_array($prev, [']', '"'], true)
                || (is_array($prev) && in_array($prev[0], [T_CONSTANT_ENCAPSED_STRING, T_END_HEREDOC], true)))) {
                $out[] = "line {$line}: a call of a computed name";
            }
            if ($tok === '(') {
                $parens[] = is_array($prev) && in_array($prev[0], [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE], true);
            }
            $closedCondition = $tok === ')' && array_pop($parens) === true;
        }
        return $out;
    }

    /** @return list<string> the code inside <?php ... ?> and <?= ... ?> */
    private static function phpBlocks(string $src): array
    {
        return self::blocks($src, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO]);
    }

    /** @return list<string> what each `<?= ... ?>` of a template prints (its expression, comments kept: tokens() drops them) */
    private static function echoes(string $src): array
    {
        return self::blocks($src, [T_OPEN_TAG_WITH_ECHO]);
    }

    /**
     * The code of each block opened by one of $opens, up to the `?>` PHP itself closes it with (Codex's eighth review of ui-v5: a `?>`
     * inside a block comment does not close it, so a regex up to the first `?>` read less than PHP runs).
     *
     * @param list<int> $opens
     * @return list<string>
     */
    private static function blocks(string $src, array $opens): array
    {
        $out = [];
        $code = null;
        foreach (token_get_all($src) as $tok) {
            $type = is_array($tok) ? $tok[0] : null;
            if ($code === null) {
                if ($type !== null && in_array($type, $opens, true)) {
                    $code = '';
                }
                continue;
            }
            if ($type === T_CLOSE_TAG) {
                $out[] = $code;
                $code = null;
                continue;
            }
            $code .= is_array($tok) ? $tok[1] : $tok;
        }
        if ($code !== null) {
            $out[] = $code; // a block the file ends in
        }
        return $out;
    }

    /** The button variants and sizes there are (docs/decisions.md DS1: the parts board TP_Parts); a .btn with none of them is the plain one. */
    private const BUTTON_PARTS = ['primary', 'soft', 'ghost', 'ok', 'risky', 'sm', 'lg'];

    /**
     * The classes the one tabs, buttons and status components replaced (docs/decisions.md DS1-DS6): no template, no class a controller hands
     * a template, no class app.js sets may name one of them again, and the stylesheet keeps no rule for them.
     */
    private const REMOVED = [
        // buttons: the variants mapped onto the five (DS4) and the split create button
        'secondary', 'danger', 'danger-outline', 'success', 'dark', 'dashed', 'xs', 'full', 'big', 'button', 'primary-link', 'link', 'split', 'split-main', 'split-more',
        'doc-more', 'doc-more-menu',
        // tabs: the black segmented pills and every other pill row (DS2)
        'seg-item', 'pills', 'pill', 'pills-label', 'tab-count', 'seg-links', 'state-pills', 'show-pills', 'period-pills', 'dispatch-pills',
        // status: the old soft-tag words and the unused status classes (DS3)
        'band', 'status', 'status-mapped', 'status-active', 'status-suggested', 'status-unmapped', 'status-pending_approval', 'status-draft',
        'status-quarantined', 'status-inactive', 'mark',
    ];

    /**
     * Each element of a template that has a class: its tag, its line, the classes its markup names (the literal ones, those between PHP blocks
     * inside the attribute: `<?php if ($x): ?>primary<?php endif; ?>`, and a PHP string it prints: `'primary'`, not an array key) and its attributes.
     *
     * @return list<array{tag: string, line: int, classes: list<string>, attrs: string}>
     */
    private static function classed(string $src): array
    {
        $php = '<\?(?:php|=).*?\?>';
        preg_match_all('#<([a-z][a-z0-9]*)\b((?:' . $php . '|"(?:[^"<]|' . $php . ')*"|\'[^\']*\'|[^>"\'])*)>#s', $src, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        preg_match_all('#' . $php . '#s', $src, $code, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($tags as $t) {
            foreach ($code[0] as [$block, $at]) {
                if ($t[0][1] > $at && $t[0][1] < $at + strlen($block)) {
                    continue 2; // markup PHP builds as a string: its classes are read from the string (testNoViewUsesARemovedClass)
                }
            }
            if (preg_match('#\bclass="((?:[^"<]|' . $php . ')*)"#s', $t[2][0], $c) !== 1) {
                continue;
            }
            $words = (string) preg_replace('#' . $php . '#s', ' ', $c[1]);
            preg_match_all('#' . $php . '#s', $c[1], $blocks);
            foreach ($blocks[0] as $block) {
                preg_match_all("/(?<!\\[)'([a-z][a-z0-9 _-]*)'(?!\\])/", $block, $lits); // a string the block prints, not an array key
                $words .= ' ' . implode(' ', $lits[1]);
            }
            $out[] = ['tag' => strtolower($t[1][0]), 'line' => substr_count(substr($src, 0, $t[0][1]), "\n") + 1,
                'classes' => array_values(array_unique(preg_split('/\s+/', trim($words), -1, PREG_SPLIT_NO_EMPTY) ?: [])), 'attrs' => $t[2][0]];
        }
        return $out;
    }

    /**
     * The one set of tabs, buttons and status parts (the owner, 29 Oct 2026: "tab change follow this design pattern and button all design
     * follow this"; docs/decisions.md DS1-DS6), on the source of every template and of every class the PHP and the script hand a page: no
     * removed class anywhere; a button is a .btn with at most one variant and one size from the parts board (the controls with their own
     * look are named); a tab row is a nav.tabs of a.tab; a soft tag names only a tone.
     */
    public function testNoViewUsesARemovedClass(): void
    {
        $own = ['grp-toggle', 'side-link', 'bulkbar-close', 'po-default', // a group's fold, the person's menu, the bulk bar's x, the hidden default
            'chat-bubble', 'chat-icon', 'chat-sound']; // CW-1271: the staff chat's round bubble and its panel's head controls (their own look)
        $tones = Words::TONES;
        $checked = 0;
        foreach (self::templates() as $name => $src) {
            foreach (self::classed($src) as $el) {
                $where = "{$name} line {$el['line']} <{$el['tag']} class=\"" . implode(' ', $el['classes']) . '">';
                self::assertSame([], array_values(array_intersect($el['classes'], self::REMOVED)), "{$where}: a class the one components replaced");
                $isButton = $el['tag'] === 'button' || in_array('btn', $el['classes'], true);
                if ($isButton && array_intersect($el['classes'], $own) === []) {
                    $checked++;
                    self::assertContains('btn', $el['classes'], "{$where}: every button is the one .btn component");
                    $variants = array_intersect($el['classes'], ['primary', 'soft', 'ghost', 'ok', 'risky']);
                    $sizes = array_intersect($el['classes'], ['sm', 'lg']);
                    $conditional = str_contains($el['attrs'], '<?php');
                    self::assertLessThanOrEqual($conditional ? 2 : 1, count($variants), "{$where}: one variant");
                    self::assertLessThanOrEqual(1, count($sizes), "{$where}: one size");
                }
                if (in_array('tag', $el['classes'], true)) {
                    self::assertSame([], array_values(array_diff($el['classes'], ['tag', 'sm-wait', ...$tones])), "{$where}: a soft tag names a tone, nothing else");
                }
                if (in_array('tab', $el['classes'], true)) {
                    self::assertContains($el['tag'], ['a', 'span'], "{$where}: a tab is a link (a tab not built yet a span)");
                }
                if ($el['tag'] === 'nav' && array_intersect($el['classes'], ['seg', 'store-seg', 'legend', 'show-tabs', 'state-tabs', 'period-tabs']) !== []) {
                    self::assertContains('tabs', $el['classes'], "{$where}: every tab-like row is the one tabs component");
                }
            }
            // Markup a template's PHP builds as a string (a chip line, a soft tag beside a heading): its literal classes.
            foreach (self::phpBlocks($src) as $block) {
                preg_match_all('/class="([a-z0-9 _-]*)/', $block, $built);
                foreach ($built[1] as $words) {
                    $classes = preg_split('/\s+/', trim($words), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    self::assertSame([], array_values(array_intersect($classes, self::REMOVED)), "{$name}: PHP builds class=\"{$words}…\"");
                    if (in_array('tag', $classes, true)) {
                        self::assertSame([], array_values(array_diff($classes, ['tag', ...$tones])), "{$name}: PHP builds a soft tag that names more than a tone");
                    }
                }
            }
            if (preg_match_all('#<nav\b[^>]*class="([^"]*)"#', $src, $navs) > 0) {
                foreach ($navs[1] as $cls) {
                    $words = preg_split('/\s+/', $cls) ?: [];
                    // A nav is the sidebar, the phone bar, a pager, or a row of tabs: nothing else draws a choice of lists.
                    self::assertNotSame([], array_intersect($words, ['tabs', 'side', 'tabbar', 'pager', 'rows-choice', 'set-nav']), "{$name}: <nav class=\"{$cls}\">");
                }
            }
        }
        self::assertGreaterThan(400, $checked, 'every button of every template was looked at');
        // The classes a controller hands a template (bulk actions), the empty state's button, the soft tags' tones, what app.js sets.
        $handed = 0;
        foreach (glob(dirname(View::defaultDir()) . '/Controller/*.php') ?: [] as $file) {
            preg_match_all("/'class' => (.*)$/m", (string) file_get_contents($file), $m);
            foreach ($m[1] as $rest) {
                $value = (preg_split("/, '[a-z_]+' =>/", $rest) ?: [''])[0]; // up to the next key of the array
                preg_match_all("/'([a-z -]*)'/", $value, $lits);
                foreach ($lits[1] as $lit) {
                    $handed++;
                    self::assertSame([], array_values(array_intersect(preg_split('/\s+/', trim($lit), -1, PREG_SPLIT_NO_EMPTY) ?: [], self::REMOVED)), basename($file) . ": 'class' => '{$lit}'");
                }
            }
            preg_match_all("/\\['tone' => '([a-z]*)'/", (string) file_get_contents($file), $t);
            foreach ($t[1] as $tone) {
                self::assertContains($tone, ['', ...$tones], basename($file) . ": a tag's tone is one of the seven");
            }
        }
        self::assertGreaterThanOrEqual(3, $handed, 'the bulk actions\' classes were read');
        self::assertStringContainsString('<p><a class="btn" href="', (string) file_get_contents(dirname(View::defaultDir()) . '/Html.php'), 'the empty state\'s next step is a plain button');
        $js = (string) file_get_contents(\CW\Ui\Assets::dir() . '/app.js');
        preg_match_all("/(?:className = |classList\\.(?:add|toggle|remove)\\()'([a-z -]+)'/", $js, $set);
        self::assertNotSame([], $set[1]);
        foreach ($set[1] as $value) {
            self::assertSame([], array_values(array_intersect(explode(' ', $value), self::REMOVED)), "app.js sets '{$value}'");
        }
        self::assertStringContainsString("b.className = 'btn ghost sm reveal';", $js, 'the password\'s Show is a quiet small button');
        self::assertStringContainsString("var menus = 'details.user-menu[open], details.tb-pop[open], details.more[open], details.show-menu[open]';", $js,
            'Esc and a click elsewhere close More and a page\'s Show (RD2)');
        // The stylesheet keeps no rule for a removed class, and names no button variant but the five and the two sizes.
        $css = (string) file_get_contents(\CW\Ui\Assets::dir() . '/app.css');
        $rules = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        foreach (self::REMOVED as $class) {
            self::assertDoesNotMatchRegularExpression('/\.' . preg_quote($class, '/') . '(?![a-z0-9_-])/', $rules, "app.css: a rule for .{$class}");
        }
        preg_match_all('/\.btn\.([a-z][a-z0-9-]*)/', $rules, $variants);
        self::assertSame(self::BUTTON_PARTS, array_values(array_intersect(self::BUTTON_PARTS, array_unique($variants[1]))), 'each part has its rule');
        self::assertSame([], array_values(array_diff(array_unique($variants[1]), self::BUTTON_PARTS)), 'and nothing else is a button variant');
    }

    /**
     * The forms of a template whose main buttons submit them a page may draw several of (docs/decisions.md DS5, AV13): a work queue whose
     * rows are each one small form answered in turn (Simple matching's Apply, New products' answer: docs/decisions.md SC9; Lines to place's
     * Place is the data's choice, checked on the rendered page), and the OK of each record's decision where a page lists several records.
     * template => a piece of the form's action.
     */
    private const ROW_MAIN = [
        'simple_match' => '$apply',
        'queue_new_products' => '/answer',
        'staff_requests' => '/ui/staff-requests/',
        'company' => '/ui/reference/company/reviews/',
        'purchase_order' => '/ui/documents/reviews/',
        'receipt' => '/ui/documents/reviews/',
        'supplier' => '/ui/purchasing/suppliers/tasks/',
    ];

    /**
     * Where a template's main (magenta) buttons are, as "where => how many": each form (`form #<id>` or `form at line <n>`) counts the main
     * buttons that submit it (inside it, or naming it with form="..."), and "outside a form" counts the main links and fold buttons (they
     * submit nothing) and the buttons of a part drawn inside its caller's form. A form that only filters or searches (method GET, or no
     * method) is named `GET form …`, and a form a loop draws once per row ` (each row)` after its name, with its action: neither may hold a
     * main button (the Codex review of DS1-DS6, AV13), but the forms of ROW_MAIN. Only a class that names `primary` in the markup itself is
     * counted: one named under a condition (`<?php if ($primary): ?>`: the data decides, a document's next step, the Dashboard's first job)
     * is left to the check of the rendered pages (tests/Support/MainButtons, on every page the kernel tests open). The branches of one
     * if / elseif / else count as the largest; what a loop draws counts as many.
     *
     * @param array<string, string> $actions filled with each form's action attribute as written (form key => action)
     * @return array<string, int>
     */
    private static function mainButtons(string $src, array &$actions = []): array
    {
        $php = '<\?(?:php|=).*?\?>';
        $re = '#(?<tag><(?<close>/?)(?<name>form|button|a|summary|input)\b(?<attrs>(?:' . $php . '|"(?:[^"<]|' . $php . ')*"|\'[^\']*\'|[^>"\'])*)>)'
            . '|(?<ctl><\?php\s+(?<kw>if|elseif|else|endif|foreach|endforeach|for|endfor|while|endwhile)\b.*?\?>)#s';
        preg_match_all($re, $src, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $tokens = [];
        foreach ($all as $m) {
            $line = substr_count(substr($src, 0, $m[0][1]), "\n") + 1;
            if (isset($m['kw']) && $m['kw'][1] >= 0) {
                $tokens[] = ['kw' => $m['kw'][0], 'line' => $line];
                continue;
            }
            $name = strtolower($m['name'][0]);
            $attrs = $m['attrs'][0];
            if ($name === 'form') {
                $id = preg_match('/\bid="([^"<]*)"/', $attrs, $i) === 1 ? $i[1] : null;
                // (a report's options, `form.rp-options`, run the report: the report page's one main action, the artboard's magenta Run report; RD-C11)
                $get = preg_match('/\bmethod="post"/i', $attrs) !== 1 && !str_contains($attrs, 'class="card rp-options"');
                $action = preg_match('#\baction="((?:[^"<]|' . $php . ')*)"#s', $attrs, $a) === 1 ? $a[1] : '';
                $tokens[] = ['kw' => $m['close'][0] === '/' ? 'form_close' : 'form_open', 'line' => $line,
                    'key' => ($get ? 'GET ' : '') . ($id !== null ? "form #{$id}" : "form at line {$line}"), 'action' => $action];
                continue;
            }
            if ($m['close'][0] === '/' || preg_match('#\bclass="((?:[^"<]|' . $php . ')*)"#s', $attrs, $c) !== 1) {
                continue;
            }
            // The classes the attribute names whatever the data: what is under an if inside the attribute is the data's choice.
            $always = (string) preg_replace('#<\?php\s+if\b.*?<\?php\s+endif;\s*\?>#s', ' ', $c[1]);
            $literal = preg_split('/\s+/', trim((string) preg_replace('#' . $php . '#s', ' ', $always)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!in_array('primary', $literal, true)) {
                continue; // not a main button, or one only under a condition (the rendered pages' check)
            }
            $owned = in_array($name, ['button', 'input'], true);
            $form = $owned && preg_match('/\bform="([^"<]*)"/', $attrs, $f) === 1 ? "form #{$f[1]}" : null;
            $tokens[] = ['kw' => 'main', 'line' => $line, 'owned' => $owned, 'form' => $form];
        }
        $counts = [];
        $open = null; // the form being read
        $n = 0;
        $loops = 0; // how many loops the walk is inside
        $walk = function (int $i, array $stop) use (&$walk, &$counts, &$open, &$actions, &$loops, $tokens, &$n): int {
            while ($i < count($tokens)) {
                $t = $tokens[$i];
                if (in_array($t['kw'], $stop, true)) {
                    return $i;
                }
                if ($t['kw'] === 'form_open') {
                    $open = (str_contains($t['key'], 'form #') ? $t['key'] : $t['key'] . ' #' . (++$n)) . ($loops > 0 ? ' (each row)' : '');
                    $counts[$open] ??= 0;
                    $actions[$open] = $t['action'];
                } elseif ($t['kw'] === 'form_close') {
                    $open = null;
                } elseif ($t['kw'] === 'main') {
                    $key = $t['form'] ?? ($t['owned'] && $open !== null ? $open : 'outside a form');
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                } elseif ($t['kw'] === 'if') {
                    // Each branch from the counts before the if; after it, the largest of each.
                    $before = $counts;
                    $openBefore = $open;
                    $best = $counts;
                    $j = $i + 1;
                    while (true) {
                        $counts = $before;
                        $open = $openBefore;
                        $j = $walk($j, ['elseif', 'else', 'endif']);
                        foreach ($counts as $k => $v) {
                            $best[$k] = max($best[$k] ?? 0, $v);
                        }
                        $after = $open;
                        if ($j >= count($tokens) || $tokens[$j]['kw'] === 'endif') {
                            break;
                        }
                        $j++;
                    }
                    $counts = $best;
                    $open = $after;
                    $i = $j;
                } elseif (in_array($t['kw'], ['foreach', 'for', 'while'], true)) {
                    // A loop draws its body again and again: read it twice (a form it opens is a new form each time, drawn on each row).
                    $end = 'end' . $t['kw'];
                    $loops++;
                    $j = $walk($i + 1, [$end]);
                    $walk($i + 1, [$end]);
                    $loops--;
                    $i = $j;
                }
                $i++;
            }
            return $i;
        };
        $walk(0, []);
        return array_filter($counts, static fn (int $c): bool => $c > 0);
    }

    /**
     * What breaks the one main action in a template's source (mainButtons()): a form with two main buttons, two main links outside the forms,
     * a main button in a filter or search form, a main button repeated on every row (but ROW_MAIN's).
     *
     * @return list<string>
     */
    private static function mainButtonProblems(string $name, string $src): array
    {
        $name = basename($name, '.php');
        $actions = [];
        $out = [];
        foreach (self::mainButtons($src, $actions) as $where => $count) {
            if (str_starts_with($where, 'GET ')) {
                $out[] = "{$name}: {$where} is a filter or a search, yet holds a main button";
            } elseif (str_ends_with($where, ' (each row)') && !(isset(self::ROW_MAIN[$name]) && str_contains($actions[$where] ?? '', self::ROW_MAIN[$name]))) {
                $out[] = "{$name}: {$where} draws a main button on every row";
            } elseif ($count > 1) {
                $out[] = "{$name}: {$where} holds {$count} main buttons";
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The tab of the page shown never navigates (docs/decisions.md CV13; Codex's review of 7cfcc89: the count sheet's current "Every line"
     * tab reloaded the sheet and lost a typed quantity). In every template a tab (`a.tab`) draws its link only when it is not the page shown:
     * its one href comes right after the `else` (or the `if (!…)`) of that test, so the current one is the tab's look and nothing to click,
     * with or without the script (tests/Support/CurrentTabs checks the pages as served). And the pages whose form keeps typed values ask
     * before a link leaves (app.js, CV14): their forms carry data-unsaved, their downloads `download` (a download does not leave),
     * "Leave without saving" data-leave (it says what it does).
     */
    public function testTheTabOfThePageShownHasNoLinkAndTheEditorsAskBeforeALinkLeaves(): void
    {
        $tabs = 0;
        foreach (self::templates() as $name => $src) {
            foreach (self::classed($src) as $el) {
                if ($el['tag'] !== 'a' || !in_array('tab', $el['classes'], true)) {
                    continue;
                }
                $tabs++;
                $where = "{$name} line {$el['line']}";
                if (in_array('tab-back', $el['classes'], true)) {
                    // The item page's way back to its open tab (docs/decisions.md IV16): never current, hidden (CSS) unless a #fragment showed
                    // another part; a link to the open tab is then a link to a part that is not shown.
                    self::assertSame('item.php', $name, "{$where}: only the item page draws a tab's twin");
                    self::assertStringNotContainsString('aria-current', $el['attrs'], "{$where}: never the current tab");
                    continue;
                }
                self::assertSame(1, substr_count($el['attrs'], ' href='), "{$where}: one href");
                self::assertMatchesRegularExpression('/<\?php (?:else|if \(![^?]*\)): \?> href=/', $el['attrs'], "{$where}: the href only when it is not the page shown");
            }
        }
        self::assertGreaterThanOrEqual(1, $tabs, 'every tab row was read (fewer since the boards\' and the reports\' Show menus replaced the show tabs, W11.3, W11.8, W13.3-W13.6, '
            . 'the matching pages\' store, state, period and show tabs, W12.5-W12.8, the last store and count-sheet rows, DC33, DC35, and the item\'s, RD-A4: the supplier\'s '
            . 'record tabs are left)');
        $templates = self::templates();
        foreach (['stock_count', 'receipt_edit', 'stock_op', 'handover', 'purchase_order_edit', 'purchase_order', 'invoice_edit', 'approvals_record', 'item', 'item_groups'] as $name) {
            $src = $templates[$name . '.php'];
            self::assertStringContainsString('data-unsaved="1"', $src, "{$name}: its form keeps typed values, so a link asks first");
            preg_match_all('/<a\b(?:<\?(?:php|=).*?\?>|[^>])*>/s', $src, $links);
            $downloads = 0;
            foreach ($links[0] as $a) {
                if (preg_match('/href="[^"]*\.(?:csv|xlsx)\b/', $a) === 1) {
                    $downloads++;
                    self::assertStringContainsString(' download', $a, "{$name}: {$a} is a download: it does not leave the page");
                }
            }
            if (in_array($name, ['stock_count', 'purchase_order_edit'], true)) {
                self::assertSame(1, $downloads, "{$name}: its download was read");
            }
        }
        self::assertMatchesRegularExpression('/<a class="btn ghost" href="[^"]*" data-leave>/', $templates['doc_bar.php'], '"Leave without saving" never asks');
    }

    /**
     * One main action (the owner, 29 Oct 2026: "button all design follow this"; the parts board: "One main button per page"; docs/decisions.md
     * DS5, AV13): in every template a form holds at most one main (magenta) button, at most one main link or fold button stands outside the
     * forms, a filter or search form holds none, and a main button is not repeated row by row (but the documented row answers). The rendered
     * pages are checked too (tests/Support/MainButtons, run by the kernel's browser on every page a test opens).
     */
    public function testEveryPageHasAtMostOneMainButtonPerForm(): void
    {
        $forms = 0;
        $problems = [];
        foreach (self::templates() as $name => $src) {
            $forms += count(self::mainButtons($src));
            array_push($problems, ...self::mainButtonProblems($name, $src));
        }
        self::assertSame([], $problems);
        self::assertGreaterThan(60, $forms, 'the main buttons were found');
        // The count itself: two in one form; the branches of one if; a loop; a button naming its form from outside; a link.
        self::assertSame(['form at line 1 #1' => 2], self::mainButtons('<form method="post"><button class="btn primary">A</button><button class="btn primary">B</button></form>'));
        self::assertSame(['form at line 1 #1' => 1], self::mainButtons('<form method="post"><?php if ($a): ?><button class="btn primary">A</button><?php elseif ($b): ?>'
            . '<button class="btn primary">B</button><?php else: ?><button class="btn">C</button><?php endif; ?></form>'));
        self::assertSame(['form at line 1 #1' => 2], self::mainButtons('<form method="post"><?php foreach ($rows as $r): ?><button class="btn primary">A</button><?php endforeach; ?></form>'));
        self::assertSame(['form #f' => 2], self::mainButtons('<form id="f" method="post"><button class="btn primary">A</button></form><button form="f" class="btn primary">B</button>'));
        self::assertSame(['outside a form' => 2], self::mainButtons('<a class="btn primary" href="/a">A</a><form method="post"><a class="btn primary" href="/b">B</a></form>'));
        self::assertSame([], self::mainButtons('<button class="btn<?php if ($primary): ?> primary<?php endif; ?>">A</button><a class="btn" href="/">B</a>'), 'the data decides: the rendered check');
        // The Codex review of DS1-DS6 (AV13): a primary Apply of a filter beside a primary Save; a primary button on every row's own form.
        $page = '<form class="toolbar" method="get" action="/ui/x"><button class="btn primary">Apply</button></form>'
            . '<form method="post" action="/ui/x/save"><button class="btn primary">Save</button></form>';
        self::assertSame(['GET form at line 1 #1' => 1, 'form at line 1 #2' => 1], self::mainButtons($page));
        self::assertSame(['x: GET form at line 1 #1 is a filter or a search, yet holds a main button'], self::mainButtonProblems('x', $page));
        self::assertSame(['x: GET form at line 1 #1 is a filter or a search, yet holds a main button'],
            self::mainButtonProblems('x', '<form action="/ui/x"><button class="btn primary">Show</button></form>'), 'no method is a GET form');
        $rows = '<?php foreach ($rows as $r): ?><form method="post" action="<?= $u(\'/ui/arriving/\' . $r[\'id\'] . \'/receive\') ?>"><button class="btn primary">Receive</button></form><?php endforeach; ?>';
        self::assertSame(['form at line 1 #1 (each row)' => 1, 'form at line 1 #2 (each row)' => 1], self::mainButtons($rows));
        self::assertSame(['x: form at line 1 #1 (each row) draws a main button on every row', 'x: form at line 1 #2 (each row) draws a main button on every row'],
            self::mainButtonProblems('x', $rows));
        $ok = '<?php foreach ($requests as $r): ?><form method="post" action="<?= $u(\'/ui/staff-requests/\' . $r[\'id\'] . \'/approve\') ?>"><button class="btn primary">OK</button></form><?php endforeach; ?>';
        self::assertSame([], self::mainButtonProblems('staff_requests', $ok), 'the OK of each record\'s decision (DS5)');
        self::assertNotSame([], self::mainButtonProblems('x', $ok), 'only where it is documented');
        // The same two cases on a rendered page (tests/Support/MainButtons).
        self::assertCount(1, \CW\Tests\Support\MainButtons::problems($page));
        self::assertStringContainsString('filter (GET)', \CW\Tests\Support\MainButtons::problems($page)[0]);
        $drawn = '<form method="post" action="/ui/arriving/1/receive"><button class="btn primary">Receive</button></form>'
            . '<form method="post" action="/ui/arriving/2/receive"><button class="btn primary">Receive</button></form>';
        self::assertSame(['a row action repeated (/ui/arriving/{n}/receive): 2 main buttons (Receive | Receive)'], \CW\Tests\Support\MainButtons::problems($drawn));
        self::assertSame([], \CW\Tests\Support\MainButtons::problems(str_replace('/ui/arriving/', '/ui/staff-requests/', str_replace('/receive', '/approve', $drawn))),
            'the OK of each record\'s decision');
        self::assertSame([], \CW\Tests\Support\MainButtons::problems('<form method="post" action="/ui/queues/suspense/1/pick"><button class="btn primary">Place</button></form>'
            . '<form method="post" action="/ui/queues/suspense/2/pick"><button class="btn primary">Place</button></form>'), 'Lines to place\'s Place (LP_Queue)');
        self::assertSame([], \CW\Tests\Support\MainButtons::problems('<form method="post" action="/ui/review/listing/7/decide"><button class="btn primary">Yes</button></form>'
            . '<form method="post" action="/ui/review/listing/7/decide"><button class="btn primary">Save</button></form>'), 'one record\'s two forms (a quick Yes beside the full form): one per form');
    }

    /**
     * Stock moves and hand-overs on the approved patterns (wave w8, docs/decisions.md W8; the shared parts docs/dev.md lists): each page's
     * template carries its pattern's parts, and none carries the old toolbar's Filter pop-over, the "How it works" fold, the old figure tiles
     * or the old facts list.
     *   1 board: one search and one Show menu (`.tb-state`), each group a coloured heading with its count over a card with the 6 px edge, the
     *     status cell filled with its colour, "+ New …" at the end of the open group where a new one starts here;
     *   2 record: the status block in the head with its action bar at the right, the figures strip, the paper card (the party and its facts);
     *     a document's card also has its lines, its files on the left and its totals on the right, then its history;
     *   3 one-page form: the fields in two columns, the lines board, the totals, the bar at the bottom (Leave, Save, the main action), typed
     *     values guarded (the stock records' and hand-overs' one form of OV, kept as it is);
     *   5 report: the figures strip and the board(s) with the coloured edge; a long list has the toolbar (one search, the Show row).
     */
    public function testTheStockPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $toolbar = ['<form class="toolbar" method="get"', '<div class="tb-search">', '<div class="tb-state">'];
        $pins = [
            'board' => [...$toolbar, '<div class="grp-block doc-group ', '<div class="table-wrap doc-board" id="g-', '<td class="c-status doc-st ',
                '<th scope="row" class="c-head c-item"><a class="o-name row-link"'],
            'new' => ['<fieldset class="doc-grid">', '<details class="fold new-order drawer" id="new"'],
            'record' => ['<div class="doc-head">', 'side: $bar', '<section class="doc-progress rp-figs"', '<article class="doc-view"', "\$partial('doc_party'"],
            'document' => ['<div class="doc-foot">', "\$partial('doc_totals'", 'checks-history"', '<table class="stack list board doc-lines'],
            'files' => ['id="files"', "\$partial('stock_op_files'"],
            'form' => ['<fieldset class="doc-grid">', '<table class="stack list board doc-lines', 'data-unsaved="1"', '<div class="actions sticky doc-bar">',
                'data-leave>', '<span class="doc-bar-note">'],
            'report' => ['<section class="doc-progress rp-figs"', 'class="table-wrap doc-board'],
            'toolbar' => $toolbar,
            // The redesign's simple list (docs/decisions.md RD-A2, RD-A5, RD-A7; rd1's Show and header More since the integration, RD-I8): one
            // search, the ONE Show choice, the head's More with the list's items and its create button.
            'simple' => ['<form class="toolbar" method="get"', '<div class="tb-search">', '$showMine($', 'menu: $bar',
                '<div class="grp-block doc-group ', '<div class="table-wrap doc-board" id="g-', '<th scope="row" class="c-head c-item"><a class="o-name'],
        ];
        $pages = [
            'stock_ops' => ['simple', 'new'], 'repacks' => ['simple', 'new'], 'handovers' => ['board', 'new'], 'handover_customers' => ['board', 'new'],
            'stock_reservations' => ['simple'], 'stock_op' => ['record', 'document', 'files', 'form'], 'handover' => ['record', 'document', 'form'],
            'handover_customer' => ['record'], 'handover_balances' => ['report'], 'stock_accounts' => ['report'], 'stock_movements' => ['simple'],
            'stock' => ['simple'],
        ];
        foreach ($pages as $name => $patterns) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($patterns as $p) {
                foreach ($pins[$p] as $part) {
                    self::assertStringContainsString($part, $src, "{$name}: the {$p} pattern's {$part}");
                }
            }
            foreach (['class="tb-pop"', 'class="fold how"', 'class="kpis', '<dl class="wide', 'ico-filter'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            if (in_array('board', $patterns, true)) {
                self::assertSame(1, substr_count($src, '<div class="tb-state">'), "{$name}: one Show row");
                self::assertSame(1, preg_match_all('/<input id="tb-q" type="search"/', $src), "{$name}: one search box");
            }
            if (in_array('simple', $patterns, true)) {
                self::assertSame(1, preg_match_all('/<input id="tb-q" type="search"/', $src), "{$name}: one search box");
                foreach (['<div class="tb-state">', 'rp-figs', 'grp-add', 'add-item'] as $old) {
                    self::assertStringNotContainsString($old, $src, "{$name}: no {$old} on a simple list");
                }
            }
        }
        // The create form's fields are grid cells: a label holds its own control, or sits with it (and its error) in a div.field.
        foreach (['stock_op_fields', 'handover_fields', 'handover_customer_fields', 'repacks'] as $name) {
            $src = $t[$name . '.php'];
            self::assertSame(preg_match_all('#<label for="(?!tb-)#', $src), preg_match_all('#<div class="field[^"]*">\s*<label for=#', $src), "{$name}: a control outside its label's cell");
        }
        // The new pieces close what they open (a stray </div> in a bar pushes the next step out of the head).
        foreach (['stock_op_bar', 'handover_bar', 'customer_bar', 'stock_op_files', 'stock_op', 'handover', 'handover_customer', 'handover_balances', 'stock_accounts'] as $name) {
            foreach (['div', 'details', 'form', 'section', 'table', 'article', 'fieldset'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $t[$name . '.php']), substr_count($t[$name . '.php'], '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
        // The stock records' and hand-overs' one form (OV): Save first, the final button the main one, both in the bar at the bottom of the form.
        foreach (['stock_op', 'handover'] as $name) {
            self::assertMatchesRegularExpression('#<div class="actions sticky doc-bar">\s*<a class="btn ghost" href="[^"]*" data-leave>.*?</a>\s*<span class="doc-bar-note">.*?</span>\s*'
                . '<button class="btn" type="submit" name="action" value="save">.*?</button>\s*<button type="submit" name="action" value="post" class="btn primary">#s',
                $t[$name . '.php'], "{$name}: Leave, the note, Save, then the final button");
        }
    }

    /**
     * Suppliers and buying on the approved patterns (wave w9, docs/decisions.md W9; the shared parts docs/dev.md lists): each page's template
     * carries its pattern's parts, and none carries the old toolbar's Filter pop-over, the "How it works" fold or the old facts list.
     *   1 board: the toolbar (one Show row; one search where the list has one), each group a coloured heading with its count over a card with
     *     the 6 px edge, the status cell filled with its colour, the row's link, "+ New …" at the end of the open group where one starts here;
     *   2 record: the status block in the head with its action bar at the right, the figures strip, the paper card (the party and its facts),
     *     the supplier's four tabs;
     *   3 one-page form: the fields in two columns, typed values guarded, the bar at the bottom with "Leave without saving" and the main action;
     *   5 report: the figures strip and the boards with the coloured edge.
     */
    public function testTheBuyingPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $board = ['<div class="grp-block doc-group ', '<button class="grp-toggle" type="button" aria-expanded="true" aria-controls="g-', '<span class="grp-count">',
            '<div class="table-wrap doc-board" id="g-', '<td class="c-status doc-st '];
        $pins = [
            'board' => $board,
            'toolbar' => ['<form class="toolbar" method="get"', '<div class="tb-state">'],
            'search' => ['<div class="tb-search">', '<input id="tb-q" type="search"'],
            'row_link' => ['<a class="o-name row-link"'],
            'add_row' => ['<tr class="grp-add">', '<a class="add-item"'],
            'new' => ['<details class="fold new-order drawer" id="new"', '<form class="doc-details" method="post"', '<fieldset class="doc-grid">'],
            'record' => ['<div class="doc-head">', 'side: $bar', '<section class="doc-progress rp-figs"', '<article class="doc-view"', "\$partial('doc_party'"],
            'related' => ['<section class="doc-related"', '<div class="board-head"><h2 id="', '<div class="table-wrap doc-board '],
            'tabs' => ['<nav class="tabs record-tabs" id="record-tabs"', ' aria-current="page"', '<?php if (!$t[\'current\']): ?> href="'],
            'form' => ['<form class="doc-details" method="post"', '<fieldset class="doc-grid', 'data-unsaved="1"', 'data-unsaved-text="'],
            // (a strip with a safety message is also .rp-keep: RD-I5)
            'report' => ['<section class="doc-progress rp-figs', '<div class="grp-block doc-group ', 'class="table-wrap doc-board'],
        ];
        $pages = [
            // The simple lists (RD-B6): "+ New …" is the head's one button, no add row at a group's end.
            'suppliers' => ['board', 'toolbar', 'search', 'row_link'], 'supplier_items_board' => ['board', 'row_link', 'add_row'],
            'supplier' => ['record', 'tabs', 'related'], 'supplier_form' => ['form'],
            'supplier_returns' => ['board', 'toolbar', 'search', 'row_link', 'new'], 'supplier_return' => ['record', 'form', 'related'],
            'invoices' => ['board', 'toolbar', 'search', 'row_link', 'new'],
            'invoices_to_match' => ['board', 'toolbar', 'row_link'], 'invoices_not_invoiced' => ['board', 'toolbar', 'search', 'row_link'],
            'invoices_timed' => ['board', 'row_link'], 'arrivals' => ['board', 'row_link'], 'incidents' => ['board', 'toolbar'],
            'reorder' => ['report', 'toolbar', 'search'], 'reorder_low_stock' => ['report', 'toolbar', 'search'],
            'reorder_brands' => ['report'], 'reorder_anomalies' => ['report'], 'reorder_suppliers' => ['report'], 'sales_history' => ['report'],
        ];
        foreach ($pages as $name => $patterns) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($patterns as $p) {
                foreach ($pins[$p] as $part) {
                    self::assertStringContainsString($part, $src, "{$name}: the {$p} pattern's {$part}");
                }
            }
            foreach (['class="tb-pop"', 'class="fold how"', 'ico-filter', '<dl class="wide', 'class="kpis'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            if (in_array('board', $patterns, true) && in_array('toolbar', $patterns, true)) {
                self::assertSame(1, substr_count($src, '<div class="tb-state">'), "{$name}: one Show row");
                self::assertLessThanOrEqual(1, substr_count($src, '<input id="tb-q" type="search"'), "{$name}: one search box");
            }
        }
        // A row that holds its own form keeps it in td.c-next, raised above the row's link (main's shared rule, W8).
        foreach (['arrivals', 'invoices_not_invoiced'] as $name) {
            self::assertMatchesRegularExpression('#<td class="c-next">\s*(<\?php[^>]*\?>\s*)?(<a class="btn sm"|<form)#', $t[$name . '.php'], "{$name}: the row's own action in td.c-next");
        }
        // A one-page form's bar: "Leave without saving" first, the main action last (the supplier's one Save; a return's draft: Save the lines,
        // then "Make the return final", which names its own form).
        self::assertStringContainsString("\$partial('doc_bar', ['back' =>", $t['supplier_form.php']);
        self::assertSame(1, substr_count($t['supplier_form.php'], "'primary' => true"), 'the supplier form: one Save');
        self::assertMatchesRegularExpression('#<div class="doc-bar">\s*<a class="btn ghost" href="[^"]*" data-leave>.*?</a>\s*<span class="doc-bar-note">.*?</span>\s*'
            . '(<\?php if \(\$lines !== \[\]\): \?>\s*)?<button class="btn" type="submit" form="ret-lines">.*?</button>\s*(<\?php endif; \?>\s*)?'
            . '<button type="submit" class="btn primary" form="ret-post">#s', $t['supplier_return.php'], 'the draft: Leave, the note, Save the lines, then Make final');
        // The supplier form: 28 fields in three sections (CW-1152: the tick "Can book goods in without the invoice" in Terms), the country a picker of
        // every country (what CW keeps: its two-letter code).
        preg_match_all("/\\\$field\\('([a-z0-9_]+)'/", $t['supplier_form.php'], $fields);
        self::assertSame(array_keys(\CW\Suppliers\Suppliers::FIELDS), array_values(array_intersect(array_keys(\CW\Suppliers\Suppliers::FIELDS), $fields[1])), 'every field');
        self::assertCount(28, $fields[1]);
        self::assertSame(['details', 'terms', 'dd'], preg_match_all("/^    '([a-z]+)' => \\[\$/m", $t['supplier_form.php'], $sec) > 0 ? $sec[1] : []);
        self::assertStringContainsString("\$field('country', 'country', 'country')", $t['supplier_form.php']);
        self::assertStringContainsString('\CW\Ui\Words::COUNTRY as $code => $name', $t['supplier_field.php']);
        self::assertCount(249, Words::COUNTRY, 'ISO 3166-1');
        foreach (array_keys(Words::COUNTRY) as $code) {
            self::assertMatchesRegularExpression('/^[A-Z]{2}$/', $code, 'what Suppliers keeps');
        }
        // What to buy: ONE "Create draft orders", in the bar at the bottom of its form; the sales data's upkeep under More in the head.
        self::assertSame(1, substr_count($t['reorder.php'] . $t['reorder_bar.php'], "\$word('REORDER', 'create')"));
        self::assertMatchesRegularExpression("#<div class=\"doc-bar\">\\s*<span class=\"doc-bar-note\">.*?</span>\\s*<button type=\"submit\" class=\"btn primary\"><\\?= \\\$word\\('REORDER', 'create'\\) \\?></button>#s",
            $t['reorder.php']);
        self::assertStringContainsString("\$partial('reorder_bar'", $t['reorder.php']);
        foreach (['/ui/purchasing/reorder/refresh', '/ui/purchasing/reorder/recalculate', '/ui/purchasing/reorder/brands', '/ui/purchasing/reorder/anomalies',
            '/ui/purchasing/sales-history', '/ui/purchasing/reorder.csv'] as $upkeep) {
            self::assertStringContainsString($upkeep, $t['reorder_bar.php'], "under More: {$upkeep}");
            self::assertStringNotContainsString($upkeep, $t['reorder.php'], "not on the page itself: {$upkeep}");
        }
        self::assertStringContainsString('<details class="more">', $t['reorder_bar.php']);
        self::assertStringNotContainsString(' primary', $t['reorder_bar.php'], 'nothing in the head is a main action');
        // The new pieces close what they open (a stray </div> in a bar pushes the next step out of the head).
        foreach (['supplier_bar', 'supplier_field', 'supplier_items_board', 'supplier_items_bar', 'return_bar', 'return_files', 'reorder_bar', 'low_stock_bar',
            'recheck_bar', 'export_bar', ...array_keys($pages)] as $name) {
            foreach (['div', 'details', 'form', 'section', 'table', 'article', 'fieldset', 'nav'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $t[$name . '.php']), substr_count($t[$name . '.php'], '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
    }

    /**
     * Wave w10 (docs/decisions.md W10): the Sales pages on the approved patterns. Store orders, Dispatch and Returns are boards (one Show
     * row, no Filter pop-over, coloured groups over cards, the solid status cell); an order is the record page (status block and its bar in
     * the head, the strip, the paper card with the store beside the facts and the units as its lines, the history as groups); Sales by
     * Store is the report (the strip over the boards). None posts anything.
     */
    public function testTheSalesPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $board = ['<form class="toolbar" method="get"', '<div class="tb-state">', '<select id="tb-show" name="', '<div class="grp-block doc-group ',
            '<button class="grp-toggle" type="button" aria-expanded="true" aria-controls="', '<div class="table-wrap doc-board" id="', '<td class="c-status doc-st '];
        $pins = [
            // The approved Sales.dc.html (RD-B3, RD-B8): Sales orders has no status column (its groups say it); a list has no figures strip.
            'sales_orders' => [...array_diff($board, ['<td class="c-status doc-st ']), '<a class="o-name row-link"', 'class="stack list board doc-list sales-orders"', '<div class="tb-end">'],
            'sales_dispatch' => [...$board, '<a class="o-name row-link"', 'class="stack list board doc-list dispatch-waiting"', 'class="stack list board doc-list dispatch-sent"',
                'class="stack list board doc-list dispatch-undone"', '<span class="chip">'],
            'sales_returns' => [...$board, 'class="stack list board doc-list sales-returns"', '<span class="chip">', '<div class="tb-end">'],
            'sales_order' => ['<div class="doc-head">', 'side: $bar', 'chips: $chip($tone, $chipWord)', '<section class="doc-progress rp-figs"', '<article class="doc-view"',
                "\$partial('doc_party'", 'class="stack list board doc-lines sales-units"', '<td class="c-status doc-st ', '<section class="doc-related"',
                '<div class="grp-block doc-group info">', 'class="table-wrap doc-board" id="u-'],
            'sales_order_bar' => ['<div class="doc-actions" role="group"'],
            // (Sales by store: the standard report layout since docs/decisions.md RD-C11, tests/Unit/RedesignCTemplatesTest.php)
        ];
        foreach ($pins as $name => $parts) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($parts as $part) {
                self::assertStringContainsString($part, $src, "{$name}: {$part}");
            }
            foreach (['class="tb-pop"', 'class="kpis', 'class="home-tiles"', '<dl class="wide', 'ico-filter', 'class="foot"', 'show-tabs', 'row-strips', 'method="post"'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            // A status is a solid cell on a board, the head's block on the record: never a small chip in a row.
            self::assertSame($name === 'sales_order' ? 1 : 0, substr_count($src, '$chip('), "{$name}: the status is a solid cell or the head's block");
            foreach (['div', 'details', 'form', 'section', 'table', 'article', 'nav'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
        foreach (['sales_orders', 'sales_dispatch', 'sales_returns'] as $name) {
            self::assertSame(1, substr_count($t[$name . '.php'], '<div class="tb-state">'), "{$name}: one Show row");
        }
        self::assertSame(2, substr_count($t['sales_orders.php'], '<label class="tb-day">'), 'the days typed: From and Until, in the Show row');
    }

    /**
     * The Purchases and Sales pages on the approved redesign of 30 Oct 2026 (docs/decisions.md RD-B1 to RD-B8; Purchases.dc.html,
     * PurchaseOrder.dc.html, GoodsReceived.dc.html, PurchaseInvoices.dc.html, Sales.dc.html): every list is the simple list (a group's
     * heading with its count, on rd1's shared list look (the .rd-list stand-in went at the integration); three to five columns besides a row's
     * own action; the status a small pill in the cell, rd1's shape; no add row, no progress bar, no initials, no figures strip); the order's
     * page has the four steps, the paper's three blocks, five line columns, Related and History; the delivery's page the list's link above
     * its title, the line under it, no figures strip and four columns besides the line's answers.
     */
    public function testThePurchasesAndSalesPagesFollowTheRedesign(): void
    {
        $t = self::templates();
        $lists = ['purchase_orders', 'invoices', 'sales_orders', 'receipts', 'suppliers', 'supplier_returns', 'arrivals', 'incidents', 'sales_dispatch', 'sales_returns',
            'handovers', 'handover_customers', 'invoices_to_match', 'invoices_not_invoiced', 'invoices_timed'];
        foreach ($lists as $name) {
            $src = $t[$name . '.php'];
            self::assertMatchesRegularExpression('/<div class="grp-block doc-group <\?= \$e\([^\n]*\) \?>">/', $src, "{$name}: a group of the shared simple list (RD8)");
            self::assertStringNotContainsString('rd-list', $src, "{$name}: no stand-in of the shared look (RD-B9)");
            self::assertStringContainsString('<span class="grp-count">', $src, "{$name}: the group's count (its words as before: RD-B9)");
            foreach (['<tr class="grp-add">', 'doc-meter', '<progress', 'class="initials', 'c-by', 'rp-figs'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is not on a simple list");
            }
            preg_match_all('#<thead>(.*?)</thead>#s', $src, $heads);
            self::assertNotSame([], $heads[1], "{$name}: a table");
            foreach ($heads[1] as $head) {
                $cols = preg_match_all('/<th scope="col"(?! class="c-next")/', (string) preg_replace('/<\?php if \(\$show === \'accepted\'\): \?>.*?<\?php endif; \?>/s', '', $head));
                self::assertGreaterThanOrEqual(3, $cols, "{$name}: three to five columns");
                self::assertLessThanOrEqual(5, $cols - (str_contains($head, "<?php if (\$kind === 'invoice'): ?>") ? 1 : 0), "{$name}: three to five columns");
            }
            preg_match_all('/<td class="c-status doc-st [^"]*">(.{0,40})/', $src, $cells);
            self::assertSame($name !== 'sales_orders', $cells[1] !== [], "{$name}: a status column (Sales orders' groups say it: Sales.dc.html)");
            foreach ($cells[1] as $after) {
                self::assertStringStartsWith('<span class="chip">', $after, "{$name}: the status a pill in its cell");
            }
        }
        self::assertStringNotContainsString('rd-list', (string) file_get_contents(\CW\Ui\Assets::dir() . '/app.css'), 'the stand-in rules went with rd1\'s list look (RD-B9)');
        // Purchase orders: Order, Supplier, Status, Expected, Total (Purchases.dc.html).
        preg_match('#<thead>(.*?)</thead>#s', $t['purchase_orders.php'], $po);
        self::assertSame(["'order'", "'supplier'", "'status'", "'expected'", "'total'"], preg_match_all("/DOC_LIST', ('[a-z]+')/", $po[1], $m) > 0 ? $m[1] : []);
        self::assertStringContainsString("\$e(\$r['pill_word'])", $t['purchase_orders.php'], 'a part delivery says how much came');
        // Purchase invoices: Invoice, Supplier, Status, Due, Total; the pill the page's own word, the match under it.
        self::assertStringContainsString('<span class="chip"><?= $e($r[\'cell_word\']) ?></span><?php if ($r[\'tag\'] !== null): ?><span class="o-sub"><?= $e($r[\'tag\'][\'text\']) ?></span>', $t['invoices.php']);
        // Sales orders: Order, Store, Placed, Units; Download the head's one button.
        preg_match('#<thead>(.*?)</thead>#s', $t['sales_orders.php'], $so);
        self::assertSame(["'order'", "'store'", "'placed'", "'units'"], preg_match_all("/SALE', ('[a-z]+')/", $so[1], $m) > 0 ? $m[1] : []);
        self::assertStringContainsString("\$word('SALE', 'download_short')", $t['sales_orders.php']);
        self::assertSame(1, substr_count($t['sales_orders.php'], '<select id="tb-show" name="channel"'), 'one Show: the stores');
        // The order's page.
        // The order's page and the paper's parts it draws (docs/decisions.md LP1: one paper for a new order, a draft and a confirmed order).
        $order = $t['purchase_order.php'] . $t['po_paper_head.php'] . $t['po_paper_lines.php'] . $t['po_paper_line.php'] . $t['po_paper_foot.php'] . $t['po_cards.php']
            . $t['po_history.php']; // the History card, its own part since the page saves box by box (docs/decisions.md LS7)
        foreach (['<ol class="po-steps"', '<div class="po-paper-head">', '<section class="doc-party po-deliver"', '<dl class="doc-facts po-dates">',
            "\$word('ORDER', 'col_item')", "\$word('ORDER', 'col_ordered')", "\$word('ORDER', 'col_received')", "\$word('ORDER', 'col_cost')",
            "\$word('ORDER', 'col_line_total')", "\$partial('doc_totals'", '<section class="card po-related"', '<section class="card po-history"', 'back: [',
            'meta: ', "\$e(\$factLine)"] as $part) {
            self::assertStringContainsString($part, $order, "the order's page: {$part}");
        }
        // Six line columns after the No. column of the standard grid (docs/decisions.md KG10, KG34: the item's current stock after it).
        self::assertSame(7, substr_count((string) preg_replace('#^.*<table class="stack po-lines doc-lines kg-view">(.*?)</thead>.*$#s', '$1', $t['po_paper_lines.php']), '<th scope="col"'),
            'the No. column and six line columns (Received from the confirmation on: LP5)');
        self::assertStringNotContainsString('doc-progress', $order, 'the steps, not the figures strip');
        foreach (['lines.xlsx', 'lines.csv', "'/ui/documents/' . \$doc->id"] as $link) {
            self::assertStringContainsString($link, $t['po_bar.php'], "under More: {$link}");
            self::assertStringNotContainsString($link, $t['po_paper_head.php'] . $t['po_paper_line.php'] . $t['po_paper_foot.php'], "not on the paper: {$link}");
        }
        // The delivery's page.
        $gr = $t['receipt_edit.php'];
        self::assertStringContainsString("back: ['/ui/receiving', \\CW\\Ui\\Words::MENU['receiving']]", $gr);
        self::assertStringContainsString("\$say('GI', 'fact_checked', \$progress['checked'], \$progress['lines'])", $gr);
        self::assertStringNotContainsString('doc-progress', $gr, 'no figures strip: the line under the title says it');
        preg_match('#<table class="stack list board doc-lines gi-lines kg-grid".*?>\s*<thead>(.*?)</thead>#s', $gr, $gh); // KG's grid, its No. column DOC_GRID's (GW1)
        self::assertSame(["'col_item'", "'col_expected'", "'col_got'", "'col_check'", "'col_action'"], preg_match_all("/GI', ('[a-z_]+')/", $gh[1], $m) > 0 ? $m[1] : []);
        self::assertMatchesRegularExpression('#<td class="c-next gi-acts"><\?php if \(\$l\[\'stamp_req\'\]\): \?><label class="gi-duty #', $gr, 'the duty stamp in the line\'s answers');
        self::assertStringContainsString('data-gi-duty="1"', $gr);
        self::assertStringContainsString('data-gi-fine=', $gr);
    }

    /**
     * One look for a purchase order (live drafts step 2; docs/decisions.md LP1-LP8; the owner, 18 Nov 2026: "I liked how it looks on Shareef's
     * window, the design"): purchase_order.php draws a new order, a draft and a confirmed order from the same paper partials; on a draft for
     * someone who may write orders they hold real boxes (class kg-flat, a box only on hover and focus: app.css, scoped to .kg-paper) inside
     * the one editor form, so the form still saves without the script; the old one-page form stays as the way back (po.draft_look = form).
     */
    public function testTheDraftIsThePaperWithItsBoxesInPlace(): void
    {
        $t = self::templates();
        $page = $t['purchase_order.php'];
        foreach (["\$partial('po_paper_head'", "\$partial('po_paper_lines'", "\$partial('po_paper_foot'"] as $call) {
            self::assertSame(2, substr_count($page, $call), "{$call}: the editor's paper and the read-only one");
        }
        self::assertStringContainsString("\$partial('po_paper_line'", $t['po_paper_lines.php']);
        self::assertSame(1, preg_match('/<form id="po-form" class="po-editor kg-doc kg-paper" method="post" action="<\?= \$u\(\$formAction\) \?>" data-kg-editor="po:/', $page),
            'the paper inside the one editor form');
        self::assertStringContainsString('data-unsaved="1"', $page, 'typed values are guarded as on the old form');
        // The boxes of the paper: every figure a person types carries kg-flat (and never one outside the paper's templates).
        $paper = $t['po_paper_head.php'] . $t['po_paper_lines.php'] . $t['po_paper_line.php'] . $t['po_paper_foot.php'];
        preg_match_all('/<input\b(?:<\?(?:php|=).*?\?>|[^>])*>/s', $paper, $inputs);
        $boxes = 0;
        foreach ($inputs[0] as $in) {
            if (preg_match('/data-kg-cell=|name="(?:expected_date|external_ref|note|charge_amount)"/', $in) === 1) {
                $boxes++;
                self::assertMatchesRegularExpression('/class="[^"]*\bkg-flat\b/', $in, "a box in place: {$in}");
            }
        }
        self::assertGreaterThanOrEqual(10, $boxes, 'the boxes were read');
        foreach ($t as $name => $src) {
            if (!in_array($name, ['purchase_order.php', 'po_paper_head.php', 'po_paper_lines.php', 'po_paper_line.php', 'po_paper_foot.php'], true)) {
                self::assertStringNotContainsString('kg-flat', $src, "{$name}: the paper's boxes are the order's alone");
                self::assertStringNotContainsString('kg-paper', $src, "{$name}: the paper's scope is the order's alone");
            }
        }
        // The labels a screen reader says, as on the old form ("Line 3: Packs"); the grid's contract on the editor's table.
        self::assertStringContainsString("aria-label=\"<?= \$say('ORDER', 'line', \$no) ?>: <?= \$word('ORDER', 'packs') ?>\"", $t['po_paper_line.php']);
        foreach (['data-kg-grid', 'data-kg-max=', 'data-kg-remove="line_%d_remove"', 'data-kg-vat=', 'data-kg-rates=', 'data-kg-max-qty=', 'data-kg-min-qty="0"',
            "\$partial('doc_grid_words'", 'data-kg-empty', 'data-po-pick', '<template data-kg-row>', "\$partial('doc_grid_tools'", "\$partial('doc_grid_keys'"] as $part) {
            self::assertStringContainsString($part, $t['po_paper_lines.php'], $part);
        }
        foreach (['data-kg-row', 'data-kg-line=', 'data-kg-new', 'data-kg-upp=', 'data-kg-vat=', 'data-kg-rate=', 'data-kg-e2=', 'data-kg-no', 'data-kg-amount', 'data-kg-x',
            'data-kg-name', 'data-kg-code', 'data-kg-their', 'data-kg-pack', 'data-kg-units', 'data-kg-per', 'data-kg-vat-code', "data-kg-cell=\"qty\"", "data-kg-cell=\"price\"",
            "data-kg-cell=\"upp\""] as $part) {
            self::assertStringContainsString($part, $t['po_paper_line.php'], $part);
        }
        foreach (['data-kg-total="units"', 'data-kg-total="count"', 'data-kg-total="net"', 'data-kg-total="vat"', 'data-kg-total="gross"', 'data-kg-vat-rows', 'data-kg-vat-row',
            'data-kg-vat-end', 'data-kg-delivery', 'data-kg-swap-part="summary"', "\$partial('doc_totals'"] as $part) {
            self::assertStringContainsString($part, $t['po_paper_foot.php'], $part);
        }
        // The item's ONE sub-line (LP9): the CW code first in it, then their code, the pack, the VAT (a saved line and a new line alike).
        self::assertSame(3, substr_count($t['po_paper_line.php'], '<span class="o-sub kg-sub"><span class="kg-code"'), 'the code in the sub-line: read only, saved, new');
        self::assertStringNotContainsString("<?= \$e(\$l['code']) ?> · <?php endif; ?>", $t['po_paper_line.php'], 'no hand-made dots: the sub-line\'s own (the confirmed page read "CW-007523  each")');
        self::assertStringContainsString('<span data-kg-their><?= $e($l[\'code\'] ?? \'\') ?></span><span data-kg-pack><?= $e($l[\'pack_label\']) ?></span><span class="kg-vat-code"', $t['po_paper_line.php']);
        self::assertStringContainsString('data-kg-swap-part="header"', $t['po_paper_head.php']);
        self::assertStringContainsString('data-kg-swap-part="party"', $t['po_paper_head.php']);
        self::assertStringContainsString('data-kg-swap-part="terms"', $t['po_paper_head.php']);
        // The bar: the saved order's (po_bar), with the editor's Save and Confirm for the form when there is one.
        self::assertStringContainsString("\$partial('po_bar', ", $page);
        // "I have sent it…" when it opens by itself (confirmed, not sent): a link in the bar, its form a card under the head (LP11).
        self::assertStringContainsString('<section class="po-send" id="po-send" aria-label="<?= $word(\'ORDER\', \'send_title\') ?>">', $page);
        self::assertStringContainsString("\$a === 'send_panel'", $t['po_action.php']);
        self::assertStringContainsString('href="#po-send"', $t['po_bar.php']);
        self::assertStringContainsString('form="<?= $e($editor) ?>" name="action" value="save"', $t['po_bar.php']);
        self::assertStringContainsString('form="<?= $e($editor) ?>" name="action" value="approve"', $t['po_bar.php']);
        // The old form is kept for one release, as the setting's way back.
        self::assertArrayHasKey('purchase_order_edit.php', $t);
    }

    /**
     * Typed values on the buying pages are never lost without a word (docs/decisions.md W9.15; the Codex review of a96ff5b: a return's line
     * changed, then "Save details", and the change was gone). In each page's templates (with its bar and files partials), every branch: a form
     * that keeps typed values (a POST form with a field to type in or choose; an upload is its own send, as main's files forms) carries main's
     * guard in DOC's words, and on a page with such a form and another form, every form carries data-leaves (it says so first when another
     * form holds typed values; CV14, IV13). The kernel's BuyingPatternsScreensTest checks the pages as served.
     */
    public function testTheBuyingPagesGuardTypedValuesAndEveryFormThatLeavesAsksFirst(): void
    {
        $t = self::templates();
        $pages = [
            'suppliers' => ['suppliers'], 'supplier' => ['supplier', 'supplier_bar'], 'supplier_form' => ['supplier_form'],
            'supplier_items' => ['supplier_items', 'supplier_items_bar', 'supplier_items_board'], 'supplier_returns' => ['supplier_returns'],
            'supplier_return' => ['supplier_return', 'return_bar', 'return_files'], 'invoices' => ['invoices'], 'invoices_to_match' => ['invoices_to_match', 'recheck_bar'],
            'invoices_not_invoiced' => ['invoices_not_invoiced'], 'invoices_timed' => ['invoices_timed'], 'arrivals' => ['arrivals'], 'incidents' => ['incidents'],
            'duty_register' => ['duty_register'], 'reorder' => ['reorder', 'reorder_bar'], 'reorder_low_stock' => ['reorder_low_stock', 'low_stock_bar'],
            'reorder_brands' => ['reorder_brands'], 'reorder_anomalies' => ['reorder_anomalies'], 'reorder_suppliers' => ['reorder_suppliers'], 'sales_history' => ['sales_history'],
            // The Products pages (wave w11, docs/decisions.md W11): the same rule.
            'item_cards' => ['item_cards'], 'item_new' => ['item_new'], 'items_by_hand' => ['items_by_hand'], 'families' => ['families'], 'family' => ['family', 'family_bar'],
            'packs' => ['packs'], 'pack_links' => ['pack_links'], 'barcode_reviews' => ['barcode_reviews'],
            // Reports, settings and system (wave w13, docs/decisions.md W13): the same rule.
            'report_value' => ['report_value', 'report_bar'], 'report_store' => ['report_store'], 'report_low' => ['report_low'], 'report_slow' => ['report_slow'],
            'report_sales' => ['report_sales'], 'audit' => ['audit'], 'settings' => ['settings'], 'setting' => ['setting'], 'series' => ['series'],
            'reasons' => ['reasons'], 'reason' => ['reason'], 'warehouses' => ['warehouses'], 'warehouse' => ['warehouse'], 'approvals' => ['approvals'],
            'access' => ['access'], 'access_permission' => ['access_permission'], 'company' => ['company'], 'company_form' => ['company_form'],
            'people' => ['people'], 'person' => ['person', 'person_bar'], 'sites' => ['sites'], 'integrity' => ['integrity'],
            // The Matching pages (wave w12, docs/decisions.md W12.13): the same rule.
            'listing' => ['listing', 'listing_form', 'listing_more', 'pending_actions'], 'queue' => ['queue'], 'store_products' => ['store_products'],
            'by_product' => ['by_product'], 'new_variants' => ['new_variants'], 'duplicate_group' => ['duplicate_group'], 'simple_match' => ['simple_match'],
            'staff_requests' => ['staff_requests'],
        ];
        $tagRe = '(?:<\?(?:php|=).*?\?>|[^>])*>';
        $counts = [];
        foreach ($pages as $page => $names) {
            $forms = [];
            foreach ($names as $name) {
                $src = $t[$name . '.php'];
                preg_match_all('/<form\b' . $tagRe . '/s', $src, $m, PREG_OFFSET_CAPTURE);
                foreach ($m[0] as [$tag, $at]) {
                    $end = strpos($src, '</form>', $at);
                    self::assertNotFalse($end, "{$name}: a form is closed");
                    $body = substr($src, $at + strlen($tag), $end - $at - strlen($tag));
                    preg_match_all('/<(?:input|select|textarea)\b' . $tagRe . '/s', $body, $fields);
                    $typed = 0;
                    $upload = false;
                    foreach ($fields[0] as $f) {
                        $type = preg_match('/^<input\b.*?\btype="([a-z]+)"/s', $f, $ty) === 1 ? $ty[1] : (str_starts_with($f, '<input') ? 'text' : 'choice');
                        $upload = $upload || $type === 'file';
                        $typed += in_array($type, ['hidden', 'submit', 'button', 'file'], true) ? 0 : 1;
                    }
                    $typed += substr_count($body, "\$partial('supplier_field'");
                    $forms[] = ['where' => $name . ' line ' . (substr_count(substr($src, 0, $at), "\n") + 1), 'tag' => $tag,
                        'typed' => str_contains($tag, 'method="post"') && !$upload && $typed > 0];
                }
            }
            $guarded = 0;
            foreach ($forms as $f) {
                if ($f['typed']) {
                    $guarded++;
                    self::assertStringContainsString(' data-unsaved="1" data-unsaved-text="<?= $word(\'DOC\', \'unsaved\') ?>"', $f['tag'], "{$f['where']}: what is typed here is guarded");
                } else {
                    self::assertStringNotContainsString('data-unsaved', $f['tag'], "{$f['where']}: nothing to keep");
                }
            }
            if ($guarded > 0 && count($forms) > 1) {
                foreach ($forms as $f) {
                    self::assertStringContainsString(' data-leaves="1"', $f['tag'], "{$f['where']}: it leaves the page, so it asks first when another form holds typed values");
                }
            }
            $counts[$page] = $guarded;
        }
        self::assertSame(['supplier' => 5, 'supplier_form' => 1, 'supplier_returns' => 2, 'supplier_return' => 6, 'invoices' => 1, 'incidents' => 1, 'reorder' => 1,
            'reorder_low_stock' => 1, 'reorder_brands' => 1, 'reorder_anomalies' => 1, 'reorder_suppliers' => 1,
            'item_new' => 1, 'items_by_hand' => 1, 'families' => 1, 'family' => 4, 'packs' => 1, 'barcode_reviews' => 1,
            'settings' => 1, 'setting' => 1, 'reasons' => 1, 'reason' => 4, 'warehouses' => 1, 'warehouse' => 7, 'approvals' => 1, 'access_permission' => 1,
            'company' => 2, 'company_form' => 1, 'people' => 1, 'person' => 6,
            'listing' => 4, 'queue' => 1, 'store_products' => 1, 'by_product' => 1, 'new_variants' => 1, 'duplicate_group' => 2, 'simple_match' => 1, 'staff_requests' => 1],
            array_filter($counts), 'every guarded form was read');
    }

    /**
     * The supplier form's Save is unnamed, as it was before the one-page form (docs/decisions.md W9.18; the Codex review of a96ff5b): doc_bar
     * names a button and gives it its value only when the caller passes one, and every other page's bar still passes its `action`.
     */
    public function testTheSupplierFormsSaveIsUnnamedAndTheOtherBarsKeepTheirAction(): void
    {
        $t = self::templates();
        self::assertStringContainsString('<button type="submit"<?php if (isset($b[\'value\'])): ?> name="<?= $e($b[\'name\'] ?? \'action\') ?>" value="<?= $e($b[\'value\']) ?>"<?php endif; ?> class="btn',
            $t['doc_bar.php']);
        $calls = 0;
        // The order's and the invoice's page have their buttons in the head (doc_head_bar, docs/decisions.md KG26; were doc_bar): each still
        // sends its `action`, for the editor form (form=).
        foreach (['purchase_order_edit' => 'po-form', 'invoice_edit' => 'pi-form'] as $name => $form) {
            self::assertSame(1, preg_match("/\\\$partial\\('doc_head_bar', \\['form' => '{$form}'(.*?)\\]\\]\\);/s", $t[$name . '.php'], $m), "{$name}: its head bar");
            self::assertSame(substr_count($m[1], "'label' =>"), substr_count($m[1], "'value' =>"), "{$name}: each button sends its action");
        }
        self::assertStringContainsString('<button type="submit" form="<?= $e($b[\'form\'] ?? $form) ?>"', $t['doc_head_bar.php']);
        foreach (['receipt_edit', 'supplier_form', 'item_new'] as $name) {
            self::assertSame(1, preg_match("/\\\$partial\\('doc_bar', \\[(.*?)\\]\\) \\?>/s", $t[$name . '.php'], $m), "{$name}: its bar");
            // Its buttons: in the call, or built before it ($buttons, the delivery's page).
            $src = $m[1] . (preg_match_all('/^\s*\$buttons(?:\[\])? = .*$/m', $t[$name . '.php'], $built) > 0 ? implode("\n", $built[0]) : '');
            $buttons = substr_count($src, "'label' =>");
            self::assertGreaterThan(0, $buttons, "{$name}: its buttons");
            self::assertSame(in_array($name, ['supplier_form', 'item_new'], true) ? 0 : $buttons, substr_count($src, "'value' =>"), "{$name}: what its buttons send (Add Item's: nothing, W11.2)");
            $calls++;
        }
        self::assertSame($calls, preg_match_all("/\\\$partial\\('doc_bar'/", implode('', $t)), 'every bar was read');
    }

    /**
     * Wave w11 (docs/decisions.md W11): the Products pages on the approved patterns. All Products, the items made by hand, Families, Pack items
     * and Pack links are boards (no Filter pop-over or filter chips: the filters are plain inputs in the one Show row, one Clear); Add Item is the
     * one-page form (name, brand and barcode first, the legal and the buying details in folds, the bar at the bottom); a family is the record
     * page; Barcodes is the inbox (the list on the left, one record open with its one decision).
     */
    public function testTheProductPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $pins = [
            'board' => ['<div class="grp-block doc-group ', '<button class="grp-toggle" type="button" aria-expanded="true" aria-controls="g-', '<span class="grp-count">',
                '<div class="table-wrap doc-board" id="g-', '<td class="c-status doc-st '],
            'toolbar' => ['<form class="toolbar', '" method="get"', '<div class="tb-state">', '<select id="tb-show" name="'],
            'search' => ['<div class="tb-search">', '<input id="tb-q" type="search"'],
            'row_link' => ['<a class="o-name row-link"'],
            'add_row' => ['<tr class="grp-add">', '<a class="add-item"'],
            'new' => ['<details class="fold new-order drawer" id="new"', '<form class="doc-details" method="post"', '<fieldset class="doc-grid">'],
            'record' => ['<div class="doc-head">', 'side: $bar', '<section class="doc-progress rp-figs"', '<article class="doc-view"', "\$partial('doc_party'"],
            'form' => ['<form class="doc-details item-new" id="new" method="post" action="/ui/items/new" data-unsaved="1"', '<fieldset class="doc-grid">',
                '<details class="fold" id="new-legal"', '<details class="fold" id="new-buying"', "\$partial('doc_bar', ['back' => '/ui/items/cards'", "side: ''"],
            // The redesign's simple list (docs/decisions.md RD-A2, RD-A3, RD-A7; rd1's Show and header More since the integration, RD-I8).
            'simple' => ['<form class="toolbar', '" method="get"', '$showMine($', 'menu: $bar'],
            'inbox' => ['<div class="ap-inbox">', '<section class="card ap-list"', '<div class="ap-group ', '<a class="ap-row', '<section class="ap-record ',
                '<form class="ap-answer" id="ap-answer" method="post"', '<button type="submit" form="ap-answer" class="btn primary">', '<p class="ap-next">'],
            // Items as ONE list (the owner, 17 Nov 2026; docs/decisions.md IL1): the board's card and table with no group around them, and a
            // store column's icon with its words as its label and title (IL3).
            'one_list' => ['<div class="table-wrap doc-board">', '<table class="stack list board doc-list item-cards">', '<th scope="col" class="c-link" title="',
                '<td class="c-link" data-label="', '<span class="link-ico ', 'role="img" aria-label="<?= $e($c[\'label\']) ?>" title="<?= $e($c[\'label\']) ?>"'],
        ];
        $pages = [
            'item_cards' => ['one_list', 'simple', 'search', 'row_link'], 'item_new' => ['form'], 'items_by_hand' => ['board', 'row_link'],
            'families' => ['board', 'simple', 'search', 'row_link', 'new'], 'family' => ['record'],
            'packs' => ['simple', 'search', 'row_link', 'new'], 'pack_links' => ['row_link'], 'barcode_reviews' => ['inbox', 'simple', 'search'],
        ];
        foreach ($pages as $name => $patterns) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($patterns as $p) {
                foreach ($pins[$p] as $part) {
                    self::assertStringContainsString($part, $src, "{$name}: the {$p} pattern's {$part}");
                }
            }
            foreach (['class="tb-pop"', 'filters-on', 'filter-chips', 'tb-clear', 'class="fold how"', 'ico-filter', 'show-tabs', 'row-strips', 'class="kpis', 'summary-line',
                '<dl class="wide', 'class="card made-by-hand"', 'class="card barcode-review"'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            if (in_array('toolbar', $patterns, true)) {
                self::assertSame(1, substr_count($src, '<div class="tb-state">'), "{$name}: one Show row");
                self::assertLessThanOrEqual(1, substr_count($src, '<input id="tb-q" type="search"'), "{$name}: one search box");
            }
            if (in_array($name, ['item_cards', 'items_by_hand', 'families', 'packs', 'pack_links', 'barcode_reviews'], true)) {
                self::assertSame(1, substr_count($src, '$showMine($'), "{$name}: ONE Show choice (RD-A2, RD-I8)");
                foreach (['<div class="tb-state">', 'grp-add', 'add-item', 'rp-figs'] as $old) {
                    self::assertStringNotContainsString($old, $src, "{$name}: no {$old} on a simple list");
                }
            }
            if (in_array('board', $patterns, true)) {
                self::assertSame(0, substr_count($src, '$chip(') + substr_count($src, '$stateChip('), "{$name}: a status is the solid cell, a small fact a soft tag");
                self::assertStringNotContainsString('rp-figs', $src, "{$name}: the approved board has no figures strip");
                self::assertStringNotContainsString('board-title', $src, "{$name}: nor a heading of its own over the groups");
            }
        }
        // Items: the filters of before are More's fold (list_more's GET form of selects and ticks, in rd1's header More), three columns (RD-A3).
        self::assertSame(1, substr_count($t['list_more.php'], '<label class="choice tb-check"><input type="checkbox" name="'));
        self::assertStringContainsString("<?= \$partial('list_more', \$menu) ?>", $t['split.php'], 'inside the header\'s ONE More');
        self::assertArrayNotHasKey('rda_bar.php', $t, 'the stand-ins went (RD-I8)');
        self::assertArrayNotHasKey('rda_show.php', $t);
        // Items: no group, no status cell (IL1); the item, a head per store (one loop over the three, IL3), on hand.
        self::assertSame(3, substr_count($t['item_cards.php'], '<th scope="col"'));
        foreach (['grp-block', 'doc-group', 'grp-toggle', 'grp-count', 'c-status', 'doc-st', '$groups', 'warning_line', 'pillTone'] as $old) {
            self::assertStringNotContainsString($old, $t['item_cards.php'], "item_cards: {$old} went with the card groups");
        }
        self::assertSame(1, substr_count($t['item_cards.php'], '<?php foreach ($stores as $s): ?>'), 'the store heads: one loop');
        // Add Item: name, brand and barcode come first; the made-by-hand list (and its check) is on its own view, not under the form.
        preg_match_all('/<input id="[^"]+" type="text" name="([a-z_]+)"/', $t['item_new.php'], $names);
        self::assertSame(['name', 'brand', 'barcode'], array_slice($names[1], 0, 3));
        self::assertStringNotContainsString('/check', $t['item_new.php']);
        self::assertStringContainsString('<td class="c-next">', $t['items_by_hand.php']);
        self::assertSame(1, substr_count($t['item_new.php'], "'primary' => true"), 'one main button');
        // A family's bar: Add items the main one, the rest under More.
        self::assertStringContainsString('<div class="doc-actions" role="group"', $t['family_bar.php']);
        self::assertStringContainsString('<details class="more"<?php if ($renamed): ?> open<?php endif; ?>>', $t['family_bar.php'], 'More, open again on a refused rename (W11.13)');
        self::assertStringContainsString('<summary class="btn primary">', $t['family_bar.php']);
        foreach (['item_cards', 'item_new', 'items_by_hand', 'families', 'family', 'family_bar', 'packs', 'pack_links', 'barcode_reviews', 'list_more'] as $name) {
            foreach (['div', 'details', 'form', 'section', 'table', 'article', 'fieldset', 'nav', 'ul'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $t[$name . '.php'] ?? ''), substr_count($t[$name . '.php'] ?? '', '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
    }

    /**
     * Reports, settings and system on the approved patterns (wave w13; docs/decisions.md W13.1-W13.19): the reports and the audit log are
     * TP_Report (the head's Download, the as-of line its `meta`, the figures strip, the toolbar, one board with its blue edge and its total row),
     * Settings' pages are TP_Settings (cards of rows, each saved on its own; the sidebar holds the section's pages, DC28), Users a board and a
     * user a record page, Stores a board with each store's part. No tab row, no KPI tiles, no table where the shell has rows.
     */
    public function testTheReportsSettingsAndSystemPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $pins = [
            'report' => ['<div class="doc-head">', "\$partial('report_bar', ['href' => ", 'side: $bar', '<form class="toolbar" method="get"', '<div class="tb-state">',
                '<button type="submit" class="btn sm">', 'class="table-wrap doc-board info"', 'class="stack list board doc-list '],
            'figures' => ['<section class="doc-progress rp-figs"', '<p class="doc-step-label">', '<p class="doc-step-big">'],
            'search' => ['<div class="tb-search">', '<input id="tb-q" type="search"'],
            'more' => ['<details class="more tb-more">', '<a class="menu-item"'],
            'shell' => ['<div class="set-list">', '<section class="set-card', '<div class="set-k">', '<p class="set-k'],
            'rows' => ['class="set-row', '<div class="set-v">'],
            'fold' => ['<details class="set-fold', '<summary class="btn">'],
            'history' => ['<section class="set-card history"', "\$partial('config_history'"],
            'record' => ['back: [', '<div class="set-row set-fact">'],
            'board' => ['<div class="grp-block doc-group ', '<button class="grp-toggle" type="button" aria-expanded="true" aria-controls="g-', '<span class="grp-count">',
                '<div class="table-wrap doc-board" id="g-', 'class="c-status doc-st ', '<a class="o-name row-link"'],
            'page' => ['<div class="doc-head">', 'side: $bar', "back: ['/ui/people'", '<section class="doc-progress rp-figs"', '<article class="doc-view"',
                "\$partial('doc_party'", '<section class="doc-related"'],
        ];
        $pages = [
            // (the five reports: the standard report layout of the redesign, tests/Unit/RedesignCTemplatesTest.php, docs/decisions.md RD-C11)
            'audit' => ['report', 'search', 'more'],
            'settings' => ['shell', 'rows', 'search'], 'setting' => ['shell', 'history', 'record'], 'series' => ['shell', 'rows'], 'reasons' => ['shell', 'rows'],
            'reason' => ['shell', 'rows', 'fold', 'history', 'record'], 'warehouses' => ['shell', 'rows'], 'warehouse' => ['shell', 'rows', 'fold', 'history', 'record'],
            'approvals' => ['shell', 'fold'], 'access' => ['shell', 'rows'], 'access_permission' => ['shell', 'history', 'record'], 'company' => ['shell', 'rows'],
            'integrity' => ['shell', 'rows'], 'people' => ['board', 'search', 'more'], 'person' => ['page'], 'sites' => ['board'],
            'apis' => ['shell', 'rows', 'fold'], // Settings › APIs (0063, AK9)
        ];
        foreach ($pages as $name => $patterns) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($patterns as $p) {
                foreach ($pins[$p] as $part) {
                    self::assertStringContainsString($part, $src, "{$name}: the {$p} pattern's {$part}");
                }
            }
            foreach (['class="kpis', 'class="home-tiles"', 'show-tabs', 'class="tb-pop"', 'ico-filter', '<nav class="tabs', 'class="see-also"', '<p class="crumbs"',
                '<dl class="wide', 'class="filters"', 'class="head-help"', 'class="card rule"', 'class="card job', 'company-summary"><h2', '<h3>'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            if (in_array('shell', $patterns, true)) {
                self::assertStringNotContainsString('<table', $src, "{$name}: the settings shell has rows, not a table (a History is the partial's)");
                foreach (["\$word('SETTINGS_PAGE', 'settings_text')", "\$word('SETTINGS_PAGE', 'reasons_text')", "\$word('SETTINGS_PAGE', 'series_text')",
                    "\$word('APPROVALS', 'records_text')", "\$word('APPROVALS', 'loosen_rule')", "\$word('WAREHOUSES', 'tip')", "\$word('ACCESS', 'rule_own')"] as $help) {
                    self::assertStringNotContainsString('<p class="muted"><?= ' . $help, $src, "{$name}: no help paragraph: a page's own words are its \"?\"");
                }
            }
            if (in_array('report', $patterns, true)) {
                self::assertSame(1, substr_count($src, '<div class="tb-state">'), "{$name}: one Show row");
                self::assertStringNotContainsString('<p class="note">' . "<?= \$word('REPORTS'", $src, "{$name}: no note under the toolbar");
                self::assertStringNotContainsString('download><span class="ico ico-export"', $src, "{$name}: the file is the head's");
            }
            foreach (['div', 'details', 'form', 'section', 'table', 'article', 'fieldset', 'nav', 'ul', 'select'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
        // Stock value: Group by (item, brand, warehouse) among its options; the total row on brand and warehouse (RD-C11).
        self::assertStringContainsString('<select id="rp-by" name="by">', $t['report_value.php']);
        self::assertSame(3, substr_count($t['report_value.php'], '<tr class="rp-total">'));
        // Low and slow stock: the two lists are the Show choices with their counts (the tab row went).
        self::assertStringContainsString("\$say('REPORTS', 'show_none_n', \$counts['out'])", $t['report_low.php']);
        self::assertStringContainsString("\$say('REPORTS', 'show_dead_n', \$counts['dead'])", $t['report_slow.php']);
        // Rules and numbers: a row's own form posts to the setting's own route with its fields, its Save plain; "agreed" goes as it is.
        self::assertStringContainsString('<form method="post" action="/ui/reference/settings/setting" class="set-row<?php if', $t['settings.php']);
        self::assertStringContainsString('data-unsaved="1" data-unsaved-text="<?= $word(\'DOC\', \'unsaved\') ?>" data-leaves="1">', $t['settings.php']);
        foreach (['name="key"', 'name="seen"', 'name="agreed" value="1"', 'name="value"', 'name="reason" minlength="3" maxlength="500" required'] as $field) {
            self::assertStringContainsString($field, $t['settings.php'], "settings: the row sends {$field} as the setting's page does");
        }
        self::assertStringContainsString("<?php if (\$s['agreed']): ?>\n    <input type=\"hidden\" name=\"agreed\" value=\"1\">", $t['settings.php'], 'agreed as it is now: a row never changes it');
        self::assertStringContainsString('<button type="submit" class="btn"><?= $word(\'SETTINGS_PAGE\', \'save\') ?></button>', $t['settings.php']);
        self::assertStringNotContainsString('btn primary', $t['settings.php'], 'a row\'s Save is plain: no main button repeated row by row');
        // A user: the account's actions under the head's More, each with its tick, posting where they did.
        foreach (['/active', '/sheet', '/authenticator', '/password', '/sign-out'] as $route) {
            self::assertStringContainsString("'/ui/people/' . \$person['id'] . '{$route}'", $t['person_bar.php'], "person_bar: {$route}");
        }
        self::assertStringContainsString('<details class="more">', $t['person_bar.php']);
        self::assertStringNotContainsString('btn primary', $t['person_bar.php']);
        // Stores: still no form.
        self::assertStringNotContainsString('<form', $t['sites.php']);
    }

    /**
     * Wave w12 (docs/decisions.md W12): the Matching pages on the approved patterns. A store product's page is TP_Match: the question in the
     * head, the store product's card beside the item's (their facts marked agrees / differs), the units and the note, ONE decision form whose
     * bar at the bottom is Skip, More, Not the same, Same item (the quick yes above it gone; the rest of the page under the bar's More); a
     * duplicate group the same frame. To review, Store Products, By Item, New Variants, Duplicates and All records are boards; the spot checks,
     * To check and Staff requests are inboxes; Simple matching opens one cell's picker at a time.
     */
    public function testTheMatchingPagesFollowTheApprovedPatterns(): void
    {
        $t = self::templates();
        $pins = [
            'board' => ['<div class="grp-block doc-group ', '<button class="grp-toggle" type="button" aria-expanded="true" aria-controls="g-', '<span class="grp-count">',
                '<div class="table-wrap doc-board" id="g-', 'class="c-status doc-st '],
            'toolbar' => ['<form class="toolbar" method="get"', '<div class="tb-state">', '<select id="tb-show" name="'],
            'search' => ['<div class="tb-search">', '<input id="tb-q" type="search"'],
            'inbox' => ['<div class="ap-inbox">', '<section class="card ap-list"', '<div class="ap-group ', '<a class="ap-row', '<section class="ap-record ',
                '<div class="ap-actions">', '<p class="ap-next">'],
            'match' => ['<div class="mt-cards', '<section class="card mt-card ', '<div class="doc-bar mt-bar', '<a class="btn ghost" href=', '<details class="more">',
                '<?= $word(\'MATCH\', \'skip\') ?>', '<?= $word(\'MATCH\', \'more\') ?>'],
        ];
        $pages = [
            'queue' => ['board', 'toolbar', 'search'], 'store_products' => ['board', 'toolbar', 'search'],
            'new_variants' => ['board', 'toolbar', 'search'], 'duplicates' => ['board'], 'documents' => ['board', 'toolbar', 'search'],
            'samples' => ['inbox'], 'reviews' => ['inbox'], 'staff_requests' => ['inbox'], 'duplicate_group' => ['match'],
        ];
        foreach ($pages as $name => $patterns) {
            $src = $t[$name . '.php'] ?? '';
            foreach ($patterns as $p) {
                foreach ($pins[$p] as $part) {
                    self::assertStringContainsString($part, $src, "{$name}: the {$p} pattern's {$part}");
                }
            }
            foreach (['class="tb-pop"', "\$partial('store_seg'", 'class="tabs state-tabs"', 'class="tabs period-tabs"', 'class="tabs show-tabs"', 'class="battery"',
                'class="answers"', 'answer-list', "\$explain(", 'class="next-link"', 'board-title', 'class="card request"', 'class="filters"'] as $old) {
                self::assertStringNotContainsString($old, $src, "{$name}: {$old} is the old layout");
            }
            if (in_array('board', $patterns, true)) {
                self::assertSame(0, substr_count($src, '$stateChip(\'') - substr_count($src, '$stateChip(\'PRODUCT_STORE\''), "{$name}: a row's status is the solid cell");
            }
            foreach (['div', 'details', 'form', 'section', 'table', 'nav', 'ul', 'dl'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
        // A store product's page (TP_Match): the question; ONE decision form, the quick yes gone; its answers by the button pressed (Same item
        // the main one, Not the same, and under More New item and Ignore), never a radio; Enter answers nothing (a disabled hidden default);
        // the units and the note in the approved words; "Or find another item" its own GET form (form="mt-find"); the rest under More.
        $l = $t['listing.php'];
        self::assertStringContainsString("\$question = \\CW\\Ui\\Words::MATCH['question'];", $l);
        self::assertStringContainsString('<?= $head($question, ', $l);
        self::assertSame(1, substr_count($l, '<form class="mt-form" id="decide" method="post" action="/ui/review/listing/'));
        self::assertStringNotContainsString("\$partial('listing_decide'", $l);
        self::assertStringNotContainsString('type="radio"', $l, 'the answer is the button pressed');
        self::assertStringContainsString('<button type="submit" class="po-default" disabled hidden tabindex="-1" aria-hidden="true">', $l);
        foreach (['name="action" value="link" class="btn primary"', 'name="action" value="reject" class="btn"', 'name="action" value="new_item" class="btn"',
            'name="action" value="ignore" class="btn"', 'form="mark-landing" class="btn"', 'name="units_per_item"', 'name="reason"', 'form="mt-find"',
            '<form id="mt-find" method="get"', "\$partial('listing_more', \$more)", '<span class="mt-mark '] as $part) {
            self::assertStringContainsString($part, $l, "listing: {$part}");
        }
        foreach (['on_store', 'units', 'units_of', 'note', 'note_hint', 'find', 'find_hint', 'not_same', 'same'] as $w) {
            self::assertStringContainsString("\$word('MATCH', '{$w}')", $l, "listing: the words {$w}");
        }
        // (the Listings artboard of 30 Oct 2026: "Not this one? Find another item", "1 sale on the store is N of our item"; docs/decisions.md RD-C3)
        self::assertSame(['question' => 'Is this the same item?', 'on_store' => 'On the store', 'find' => 'Not this one? Find another item',
            'find_hint' => 'Type a name, CW code or barcode', 'units' => '1 sale on the store is', 'units_of' => 'of our item', 'note' => 'Note (when the line or pack differs)',
            'note_hint' => 'Why it is the same', 'skip' => 'Skip', 'more' => 'More', 'more_label' => 'More answers', 'not_same' => 'Not the same', 'same' => 'Same item'],
            array_intersect_key(Words::MATCH, array_flip(['question', 'on_store', 'find', 'find_hint', 'units', 'units_of', 'note', 'note_hint', 'skip', 'more', 'more_label',
                'not_same', 'same'])), 'the approved design\'s words');
        // Simple matching: every cell's picker is a fold of ONE group, so one picker and one Apply are open at a time.
        self::assertStringContainsString('<details class="sm-more" name="sm-pick"', $t['simple_match.php']);
        self::assertSame(1, substr_count($t['simple_match.php'], '<form class="sm-add"'));
        self::assertLessThan(strpos($t['simple_match.php'], '<form class="sm-add"'), strpos($t['simple_match.php'], '<details class="sm-more" name="sm-pick"'),
            'no picker outside its fold');
    }

    /**
     * The final fixes of w12 (docs/decisions.md W12.17; the Codex review of da7c620): a field typed in marks the form it belongs to, also one
     * that names its form from elsewhere (form="…": an invoice's planned date, an order's cancel reason, a line to place's item), and every
     * POST form that owns such a field guards what is typed in it (data-unsaved), so leaving the page asks first.
     */
    public function testAFieldMarksTheFormItBelongsToAndEveryFormOwningAFieldElsewhereIsGuarded(): void
    {
        $js = (string) file_get_contents(\CW\Ui\Assets::dir() . '/app.js');
        self::assertStringContainsString("var owner = t && (t.form || (t.closest ? t.closest('form') : null));", $js, 'the owning form, not the one around it');
        self::assertStringContainsString("document.addEventListener('input', markOwner, true);", $js);
        self::assertStringContainsString("document.addEventListener('change', markOwner, true);", $js);
        self::assertStringNotContainsString("form.addEventListener('input', mark);", $js, 'no form marks itself for a field of another');
        $t = self::templates();
        $tagRe = '(?:<\?(?:php|=).*?\?>|[^>])*>';
        $norm = static fn (string $id): string => (string) preg_replace('/<\?=.*?\?>/s', '*', $id);
        $forms = [];
        foreach ($t as $name => $src) {
            preg_match_all('/<form\b' . $tagRe . '/s', $src, $m);
            foreach ($m[0] as $tag) {
                if (preg_match('/\bid="((?:<\?=.*?\?>|[^"])*)"/s', $tag, $id) === 1) {
                    $forms[$norm($id[1])][] = ['where' => $name, 'tag' => $tag];
                }
            }
        }
        $owners = 0;
        foreach ($t as $name => $src) {
            preg_match_all('/<(?:input|select|textarea)\b' . $tagRe . '/s', $src, $m);
            foreach ($m[0] as $field) {
                if (preg_match('/\bform="((?:<\?=.*?\?>|[^"])*)"/s', $field, $f) !== 1 || preg_match('/\btype="(hidden|submit|button)"/', $field) === 1) {
                    continue;
                }
                $id = $norm($f[1]);
                if ($id === '*') {
                    continue; // a partial's form named by its caller (lq_item_box): its callers' forms are read where they are drawn
                }
                self::assertArrayHasKey($id, $forms, "{$name}: {$field} names a form that is drawn");
                foreach ($forms[$id] as $owner) {
                    if (str_contains($owner['tag'], 'method="post"')) {
                        $owners++;
                        self::assertStringContainsString(' data-unsaved="1" data-unsaved-text="<?= $word(\'DOC\', \'unsaved\') ?>"', $owner['tag'],
                            "{$owner['where']}: {$owner['tag']} owns {$field}: what is typed there is guarded");
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(3, $owners, 'the owners were read (an invoice\'s plan, an order\'s cancel, a line to place)');
    }

    /**
     * The polish after the final Chrome check (docs/decisions.md DC33, DC35, DC38; the owner, 30 Oct 2026: "dont need tab view use sidebar and
     * sub section"): no page draws a tab or segment row of its own. The only tab rows left are inside a record a mockup draws with tabs (the
     * item's parts, IT_Item; the supplier's, the supplier record): no `nav.tabs` elsewhere, no tablist, no `.seg` row. The store tab row
     * (`store_seg`) is gone: the five pages that drew it choose the store in their ONE Show row (a select of the same `channel` values, the
     * Show button sending it without a script, no hidden `channel` beside it, which would send it twice); the count sheet's lines are chosen
     * in its Show form (the same `show` values), which leaves the page and so asks first while typed counts are not saved (data-leaves).
     */
    public function testNoPageDrawsATabOrSegmentRowOutsideARecordAMockupDraws(): void
    {
        $t = self::templates();
        // The item page is one page in sections since the redesign (docs/decisions.md RD-A4); Product matching's two tabs, which the owner asked
        // for (the approved ByItem artboard; docs/decisions.md RD-C7), the supplier's record tabs and the tabs inside Home's "Waiting for you"
        // card, which the owner asked for too (Main.dc.html, 31 Oct 2026; docs/decisions.md RD-H1), are left.
        $records = ['supplier.php' => 'record-tabs', 'by_product_tabs.php' => 'bi-tabs', 'home.php' => 'hm-tabs'];
        $rows = 0;
        foreach ($t as $name => $src) {
            self::assertStringNotContainsString('role="tablist"', $src, "{$name}: no tab list");
            foreach (self::classed($src) as $el) {
                $where = "{$name} line {$el['line']} <{$el['tag']} class=\"" . implode(' ', $el['classes']) . '">';
                self::assertNotContains('seg', $el['classes'], "{$where}: no segment row (DC28)");
                self::assertSame([], array_values(array_intersect($el['classes'], ['store-seg', 'show-tabs', 'state-tabs', 'period-tabs'])), "{$where}: a tab row went");
                if (in_array('tabs', $el['classes'], true)) {
                    $rows++;
                    self::assertArrayHasKey($name, $records, "{$where}: a tab row only inside a record a mockup draws with tabs");
                    self::assertContains($records[$name], $el['classes'], $where);
                }
            }
        }
        self::assertSame(3, $rows, 'the supplier\'s tabs, Product matching\'s and Home\'s "Waiting for you" (the owner\'s checklist of 31 Oct 2026, RD-H1)');
        self::assertArrayNotHasKey('store_seg.php', $t, 'the store tab row is gone');
        // Reserved stock's store is under the head's More since the redesign (RD-A7): its toolbar keeps the store shown as a hidden field.
        self::assertStringContainsString('<input type="hidden" name="channel" value="<?= $e($f[\'channel\']) ?>">', $t['stock_reservations.php']);
        foreach (['pending' => '/ui/review', 'sales_orders' => null, 'sales_dispatch' => null, 'sales_returns' => null] as $name => $action) {
            $src = $t[$name . '.php'];
            self::assertStringNotContainsString("\$partial('store_seg'", $src, $name);
            self::assertSame(1, preg_match('#<form class="toolbar" method="get"' . ($action === null ? '' : ' action="' . preg_quote($action, '#') . '"') . '[^>]*>(.*?)</form>#s', $src, $form), "{$name}: its Show row");
            self::assertSame(1, preg_match_all('#<select id="[a-z-]+" name="channel"#', $form[1]), "{$name}: the store is a choice of the Show row");
            self::assertStringContainsString("<?php foreach (\$" . ($name === 'pending' ? 'stores' : 'storeItems') . ' as $it): ?>', $form[1], "{$name}: each store of the store items");
            self::assertStringContainsString('<option value="<?= $e($it[\'query\'][\'channel\'] ?? \'\') ?>"<?php if ($it[\'current\']): ?> selected<?php endif; ?>><?= $e($it[\'label\']) ?> (<?= $n($it[\'count\']) ?>)</option>',
                $form[1], "{$name}: the same values, the count in the label, the one shown selected");
            self::assertStringNotContainsString('name="channel" value=', $form[1], "{$name}: no hidden store beside the choice");
            self::assertSame(1, substr_count($form[1], '<button type="submit" class="btn sm"><?= $word(\'DOC_LIST\', \'show\') ?></button>'), "{$name}: its Show button");
        }
        $sheet = $t['stock_count.php'];
        self::assertSame(1, preg_match('#<form class="toolbar" method="get" action="<\?= \$u\(\$base\) \?>" data-leaves="1"[^>]*>(.*?)</form>#s', $sheet, $show), 'the sheet\'s Show form, guarded');
        self::assertStringContainsString('<select id="tb-show" name="show">', $show[1]);
        self::assertStringContainsString('<button type="submit" class="btn sm"><?= $word(\'DOC_LIST\', \'show\') ?></button>', $show[1]);
        self::assertStringNotContainsString('href=', $show[1], 'the choice shown is never a link (CV13)');
    }

    public function testTheLintItselfCatchesWhatItIsFor(): void
    {
        self::assertTrue(self::onlyHelperCalls('$e($r["a"])'));
        self::assertTrue(self::onlyHelperCalls('$e(implode(\', \', $r[\'x\'])) . $n($y)'));
        self::assertTrue(self::onlyHelperCalls('$u(\'/ui/x/\' . $id, [\'q\' => ")"])'));
        self::assertFalse(self::onlyHelperCalls('$title'));
        self::assertFalse(self::onlyHelperCalls('$e($a) . $b'));
        self::assertFalse(self::onlyHelperCalls('$b . $e($a)'));
        self::assertFalse(self::onlyHelperCalls('htmlspecialchars($a)'));
        self::assertFalse(self::onlyHelperCalls('$e($a'));
        self::assertFalse(self::onlyHelperCalls('$e($a) $e($b)'));
        // Codex's seventh review: a bracket in a comment, or in a double-quoted string, is not the code's.
        self::assertFalse(self::onlyHelperCalls("\$e(/* ( */'') . \$row['name'] // )\n"));
        self::assertFalse(self::onlyHelperCalls('$e("$x)") . $raw'));
        self::assertTrue(self::onlyHelperCalls('$e(/* a note */ $x) . $n($y) // the count'));
        self::assertFalse(self::onlyHelperCalls(''));
        // Codex's eighth review: an echo is read up to the closing tag PHP itself ends it with, not one inside a block comment.
        $tpl = "<p><?= \$e('') /* ?> */ . \$row['name'] ?></p>";
        self::assertSame([" \$e('') /* ?> */ . \$row['name'] "], self::echoes($tpl));
        self::assertFalse(self::onlyHelperCalls(trim(self::echoes($tpl)[0])), 'refused: the raw value after the comment is read');
        self::assertSame([" \$e(\$a) ", "\$b = 1; "], self::phpBlocks("<?= \$e(\$a) ?><i><?php \$b = 1; ?>"), 'the open tag keeps its own space');
        self::assertSame('&lt;b&gt;', Html::e('<b>'));
    }
}
