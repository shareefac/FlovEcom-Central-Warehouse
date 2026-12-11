<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Handovers\TakebackHandler;
use CW\Movements;
use CW\Ops\RollbackExport;
use CW\Reports\ReportRefresh;
use CW\Stock;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1259 (0101; docs/decisions.md PH22-PH30), pure: the take-back's words (each group the take-back's own over the hand-over's, every
 * notice and refusal a sentence, the credit note invents no legal wording), its movement word (document-only, plus, no cost, not a sale,
 * carried by the way back to ERPNext as stock that came in), who keeps it (the hand-overs' jobs, never admin), and the shared views ask
 * their word group only for words both groups have.
 */
final class TakebackUnitTest extends TestCase
{
    public function testTheWordsAreTheHandoversWithTheTakebacksOwnOverThem(): void
    {
        foreach (['TAKEBACK' => 'HANDOVER', 'TAKEBACK_NOTICE' => 'HANDOVER_NOTICE', 'TAKEBACK_ERROR' => 'HANDOVER_ERROR', 'TAKEBACK_PDF' => 'HANDOVER_PDF'] as $mine => $theirs) {
            self::assertSame([], array_values(array_diff(array_keys(Words::group($theirs)), array_keys(Words::group($mine)))), "{$mine}: every word of {$theirs}");
        }
        self::assertSame(['Credit note %s', 'Credit note', 'DRAFT — NOT A CREDIT NOTE'], [Words::TAKEBACK_PDF['title'], Words::TAKEBACK_PDF['details'],
            Words::TAKEBACK_PDF['not_an_invoice']]);
        foreach (Words::TAKEBACK_PDF as $code => $text) {
            self::assertDoesNotMatchRegularExpression('/VAT invoice|VAT credit|tax point|payment terms|days net|Invoice/i', $text, "{$code}: no legal wording, never an invoice");
        }
        foreach ([Words::TAKEBACK_NOTICE, Words::TAKEBACK_ERROR] as $texts) {
            foreach ($texts as $code => $text) {
                self::assertMatchesRegularExpression('/^[A-Z%"].*[.:]$/s', $text, "{$code}: a full sentence (writing rule 7)");
            }
        }
        foreach (['TRB' => ['Take-back', 'Take-backs']] as $type => [$one, $many]) {
            self::assertSame([$one, $many], [Words::DOC_TYPE[$type], Words::DOC_TYPES[$type]]);
        }
        self::assertSame('Take back', Words::SEGMENT['takebacks']);
        self::assertSame('Take-back TRB-000001', Words::docTitle('TRB', 'TRB-000001'));
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0101_handover_takeback.sql');
        self::assertSame(1, preg_match("/MODIFY COLUMN kind ENUM\\(([^)]*)\\)/", $sql, $m));
        foreach (explode(',', str_replace("''", "'", $m[1])) as $kind) {
            self::assertTrue(Words::has('BALANCE_KIND', trim($kind, " '")), "BALANCE_KIND {$kind}");
        }
        foreach (['takeback.create', 'takeback.header', 'takeback.copy'] as $action) {
            self::assertTrue(Words::has('AUDIT_ACTION', $action), $action);
        }
        self::assertTrue(Words::has('AUDIT_FAMILY', 'takeback'));
    }

    public function testTheBuyBackIsADocumentMovementInWithoutACostAndNeverASale(): void
    {
        self::assertSame('trade_buyback', TakebackHandler::MOVEMENT);
        self::assertContains('trade_buyback', Movements::DOCUMENT_TYPES);
        self::assertNotContains('trade_buyback', Movements::TYPES, 'never from a site or the API: record() refuses it');
        self::assertNotContains('trade_buyback', Stock::COST_TYPES, 'no cost of its own: it comes in at the buying price of the moment');
        self::assertNotContains('trade_buyback', ReportRefresh::SALE_MOVES);
        self::assertContains('trade_buyback', RollbackExport::CARRIED_TYPES);
        self::assertSame(['Taken back from a shop', 'Taken back', 'done'], [Words::MOVEMENT['trade_buyback'], Words::MOVE_KIND['trade_buyback'],
            Words::tone('MOVE_KIND', 'trade_buyback')]);
    }

    public function testWhoKeepsTakeBacks(): void
    {
        self::assertSame(Permissions::MAP['doc.TRD.post'], Permissions::MAP['doc.TRB.post'], 'the jobs that keep hand-overs');
        self::assertFalse(Documents::mayPost(['admin'], 'TRB'));
        self::assertFalse(Documents::mayPost(['buyer', 'stock_controller', 'reviewer', 'goods_in'], 'TRB'));
        self::assertTrue(Documents::mayPost(['purchasing_desk'], 'TRB'));
        self::assertTrue(Words::has('PERMISSION', 'doc.TRB.post'));
        self::assertSame(['TRD' => '/ui/stock/handovers', 'TRB' => '/ui/stock/handovers/takeback'], array_map(static fn (array $k): string => $k['path'], Handovers::KINDS));
    }

    /** The shared views (hand-over and take-back) ask $wg for a word: every such word is in both groups, so neither page falls back to a code. */
    public function testTheSharedViewsAskOnlyForWordsBothGroupsHave(): void
    {
        $seen = 0;
        foreach (['handovers', 'handover', 'handover_bar', 'handover_fields'] as $view) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/views/' . $view . '.php');
            self::assertStringNotContainsString("'HANDOVER', ", $src, "{$view}: every hand-over word through \$wg");
            self::assertStringNotContainsString('Words::HANDOVER[', $src, $view);
            preg_match_all("/\\$(?:word|say)\\(\\\$wg, '([a-z_]+)'/", $src, $m);
            preg_match_all("/Words::group\\(\\\$wg\\)\\['([a-z_]+)'\\]/", $src, $g);
            foreach ([...$m[1], ...$g[1]] as $key) {
                $seen++;
                self::assertTrue(Words::has('TAKEBACK', $key), "{$view}: TAKEBACK {$key}");
                if (!in_array($key, ['line_buying', 'line_no_cost'], true)) { // shown only beside a take-back's line (its buying price, or none known)
                    self::assertTrue(Words::has('HANDOVER', $key), "{$view}: HANDOVER {$key}");
                }
            }
        }
        self::assertGreaterThan(80, $seen);
    }
}
