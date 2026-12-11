<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Ui\Controller\InboxController;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1259 tester: the Inbox's notice after a supplier invoice / credit note check is answered there (ReviewsController words 'invoice' for
 * SINV and SCN). The same file runs on the base (cd6429b4) and on the tip: it must pass on both.
 */
final class Cw1259TesterInboxNoticeTest extends TestCase
{
    public function testAnInvoiceCheckAnsweredInTheInboxStillSaysDone(): void
    {
        self::assertSame(Words::RECORD_NOTICE['approved'], InboxController::notice('invoice', 'approved'), 'an invoice check said OK in the Inbox');
        self::assertSame(Words::RECORD_NOTICE['rejected_review'], InboxController::notice('invoice', 'rejected_review'));
        self::assertSame(Words::INVOICE_NOTICE['created'], InboxController::notice('invoice', 'created'), 'the invoice page\'s own words first');
        // The hand-over's and every other kind's still work.
        self::assertSame(Words::RECORD_NOTICE['approved'], InboxController::notice('handover', 'approved'));
        self::assertSame(Words::RECORD_NOTICE['approved'], InboxController::notice('return', 'approved'));
    }
}
