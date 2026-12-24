<?php

declare(strict_types=1);

namespace CW\Output;

/**
 * FPDF (setasign/fpdf, MIT; I24) with CW's page footer and the two measurements PdfWriter needs to repeat a table's header
 * after a page break. The footer is "Central Warehouse · generated <UTC> · page n/{nb}", or, given a footer text (a PO's
 * "<legal name> · Company no. · VAT no. · <number>", spec §6.7), that text followed by " · page n/{nb}"; a footer text too
 * wide for the page (a long legal name) is cut with "…" so that the page number always shows (I96). Use it through
 * PdfWriter (or PurchaseOrderPdf): text given to FPDF must already be Windows-1252 (PdfWriter::text()).
 */
final class Fpdf extends \FPDF
{
    private readonly string $stamp;
    private bool $stickers = false;

    /** @param string|null $footer UTF-8 footer text (null: CW's own footer) */
    public function __construct(private readonly ?string $footer = null)
    {
        parent::__construct('P', 'mm', 'A4');
        $this->stamp = gmdate('Y-m-d H:i') . ' UTC';
    }

    /**
     * The file is a sheet of stickers (CW-1312): no foot line (it would stand on the last stickers), and the print window starts at the actual size, not at
     * "fit to page", which would print every sticker a little too small and off its place, and at one side: a second page on the back of the first is lost.
     */
    public function stickers(): void
    {
        $this->stickers = true;
        $this->PDFVersion = '1.7'; // the first with Duplex; PrintScaling is of 1.6
        $this->AliasNbPages(''); // no page numbers here: a place named "{nb}" keeps its name
    }

    protected function _putcatalog(): void
    {
        parent::_putcatalog();
        if ($this->stickers) {
            $this->_put('/ViewerPreferences <</PrintScaling /None /Duplex /Simplex>>');
        }
    }

    public function Footer(): void
    {
        if ($this->stickers) {
            return;
        }
        $this->SetY(-12);
        $this->SetFont('Helvetica', '', 7);
        $this->SetTextColor(110, 110, 110);
        $text = PdfWriter::text($this->footer === null ? 'Central Warehouse · generated ' . $this->stamp : $this->footer);
        $page = PdfWriter::text(' · page ' . $this->PageNo() . '/{nb}');
        $room = $this->innerWidth() - 2 * $this->cellPadding();
        if ($this->GetStringWidth($text . $page) > $room) {
            while ($text !== '' && $this->GetStringWidth($text . "\x85" . $page) > $room) {
                $text = substr($text, 0, -1);
            }
            $text .= "\x85";
        }
        $this->Cell(0, 5, $text . $page, 0, 0, 'C');
        $this->SetTextColor(0, 0, 0);
    }

    /** The y position at which FPDF breaks the page (a row taller than what is left goes to the next page). */
    public function breakAt(): float
    {
        return (float) $this->PageBreakTrigger;
    }

    /** The cell padding on each side, in mm (what a cell's text may not use of its width). */
    public function cellPadding(): float
    {
        return (float) $this->cMargin;
    }

    /** The width between the margins, in mm. */
    public function innerWidth(): float
    {
        return (float) ($this->w - $this->lMargin - $this->rMargin);
    }
}
