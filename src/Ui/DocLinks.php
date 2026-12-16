<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Handovers\Handovers;
use CW\StockOps\StockOps;

/**
 * The page of a document, by its type (one rule for every link to a document: Approvals › Reviews' rows and the staff chat's CW numbers,
 * CW-1271 PLAN 2.8). A purchase order's and a goods receipt's reversal open the record they cancel; a supplier invoice, credit note or
 * return its Purchasing page; a hand-over or a take-back its page in Stock; a stock record its page in Stock; anything else the document page.
 */
final class DocLinks
{
    public static function path(string $docType, int $id, ?int $reversesId): string
    {
        return match ($docType) {
            'PO' => '/ui/purchasing/orders/' . ($reversesId ?? $id),
            // A receipt (IM6, I141) and its reversal are decided on the receipt's page in Receiving.
            'GRN' => '/ui/receiving/' . ($reversesId ?? $id),
            // Pack C: a supplier invoice, credit note or return on its own page in Purchasing.
            'SINV', 'SCN', 'DN' => self::purchasingPath($docType, $id),
            // Pack H: a hand-over, and a cancellation of one, on its own page in Stock > Hand-overs.
            'TRD' => Handovers::PATH . '/' . $id,
            // CW-1259: a take-back, and a cancellation of one, on its own page in Sales › Trade sales › Take back.
            'TRB' => Handovers::TAKEBACK_PATH . '/' . $id,
            // A stock record (pack A1), and a cancellation of one, on its own page in Stock.
            default => StockOps::kindOf($docType) !== null ? StockOps::PATHS[(string) StockOps::kindOf($docType)] . '/' . $id
                : '/ui/documents/' . $id,
        };
    }

    /** A supplier invoice's, credit note's or return's page in Purchasing. */
    public static function purchasingPath(string $type, int $id): string
    {
        return match ($type) {
            'SINV' => \CW\Invoices\SupplierInvoices::PATHS['invoice'],
            'SCN' => \CW\Invoices\SupplierInvoices::PATHS['credit_note'],
            default => \CW\Invoices\SupplierReturns::PATH,
        } . '/' . $id;
    }
}
