<?php

declare(strict_types=1);

namespace CW\Output;

/**
 * Simple, printable PDFs (documents, lists) with FPDF (I24): A4 portrait, 15 mm margins, Helvetica (a PDF core font:
 * nothing embedded, nothing fetched), a title block, headings, key/value blocks, paragraphs and tables whose header
 * repeats after a page break. No HTML, no images, no remote resources: what is drawn is only what the code says.
 *
 * FPDF's core fonts are Windows-1252, so every string goes through text(): UTF-8 in, Windows-1252 out (£, é, ™, €,
 * curly quotes and · survive; other characters become their closest ASCII or "?"), control characters out. A text
 * the PDF must show exactly in another script (Chinese, Greek) is outside what this writer does.
 */
final class PdfWriter
{
    private const MARGIN = 15.0;
    private const ROW_H = 6.0;
    private const ALIGNS = ['L', 'C', 'R'];

    private readonly Fpdf $pdf;

    /** @param bool $titleBlock false: no first page and no title block (labels(): every page is a sheet of labels; the title is the file's only) */
    public function __construct(string $title, string $subtitle = '', bool $compress = true, bool $titleBlock = true)
    {
        $pdf = new Fpdf();
        $pdf->SetCompression($compress);
        $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AliasNbPages();
        $pdf->SetCreator('Central Warehouse', true);
        $pdf->SetTitle(self::clean($title), true);
        if (!$titleBlock) {
            $this->pdf = $pdf;
            return;
        }
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 15);
        $pdf->MultiCell(0, 7, self::text($title), 0, 'L');
        if ($subtitle !== '') {
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->SetTextColor(80, 80, 80);
            $pdf->MultiCell(0, 5, self::text($subtitle), 0, 'L');
            $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->Ln(3);
        $pdf->SetFont('Helvetica', '', 9);
        $this->pdf = $pdf;
    }

    public function heading(string $text): self
    {
        $this->pdf->Ln(2);
        $this->pdf->SetFont('Helvetica', 'B', 11);
        $this->pdf->MultiCell(0, 6, self::text($text), 0, 'L');
        $this->pdf->SetFont('Helvetica', '', 9);
        return $this;
    }

    /** Label: value lines (the value wraps). @param array<string, scalar|null> $pairs */
    public function keyValues(array $pairs): self
    {
        foreach ($pairs as $label => $value) {
            $this->pdf->SetFont('Helvetica', 'B', 9);
            $this->pdf->Cell(45, 5, $this->fit(self::text((string) $label), 45));
            $this->pdf->SetFont('Helvetica', '', 9);
            $this->pdf->MultiCell(0, 5, self::text(self::scalar($value)), 0, 'L');
        }
        $this->pdf->Ln(1);
        return $this;
    }

    public function paragraph(string $text): self
    {
        $this->pdf->SetFont('Helvetica', '', 9);
        $this->pdf->MultiCell(0, 5, self::text($text), 0, 'L');
        $this->pdf->Ln(1);
        return $this;
    }

    /**
     * A table: one line per row, each cell cut to its column with "…" when it does not fit; the header is drawn again
     * at the top of every page the table runs onto.
     *
     * @param list<array{title: string, width_mm: int|float, align?: string}> $cols
     * @param list<list<scalar|null>> $rows
     */
    public function table(array $cols, array $rows): self
    {
        foreach ($cols as $c) {
            if (!is_string($c['title'] ?? null) || !is_numeric($c['width_mm'] ?? null) || (float) $c['width_mm'] <= 0
                || !in_array($c['align'] ?? 'L', self::ALIGNS, true)) {
                throw new \InvalidArgumentException('a table column is {title, width_mm > 0, align L|C|R}');
            }
        }
        $pdf = $this->pdf;
        $header = function () use ($pdf, $cols): void {
            $pdf->SetFont('Helvetica', 'B', 8);
            $pdf->SetFillColor(232, 232, 232);
            foreach ($cols as $c) {
                $pdf->Cell((float) $c['width_mm'], self::ROW_H, $this->fit(self::text($c['title']), (float) $c['width_mm']), 1, 0, 'L', true);
            }
            $pdf->Ln(self::ROW_H);
            $pdf->SetFont('Helvetica', '', 8);
        };
        $header();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('a table row is a list of cells');
            }
            if ($pdf->GetY() + self::ROW_H > $pdf->breakAt()) {
                $pdf->AddPage();
                $header();
            }
            foreach ($cols as $i => $c) {
                $w = (float) $c['width_mm'];
                $pdf->Cell($w, self::ROW_H, $this->fit(self::text(self::scalar($row[$i] ?? null)), $w), 1, 0, $c['align'] ?? 'L');
            }
            $pdf->Ln(self::ROW_H);
        }
        $pdf->Ln(2);
        return $this;
    }

    /** The sheets of labels() may hold this many labels a page (a grid of 1 x 1 to 2 x 4 on A4). */
    public const LABELS_PER_PAGE = [1 => [1, 1], 2 => [1, 2], 4 => [2, 2], 6 => [2, 3], 8 => [2, 4]];

    /**
     * Sheets of labels (CW-1279: the bond's places; docs/decisions.md BW29): each label a box with its CODE as big as the box allows (bold, read
     * from a distance), its name under it and the same code as a scan code (QR, CW-1288: a phone or a handheld reads "A1-1", nothing else);
     * $perPage of LABELS_PER_PAGE, a new A4 page for each $perPage labels. Plain text and drawn boxes only.
     *
     * @param list<array{code: string, name: string}> $labels
     */
    public function labels(array $labels, int $perPage): self
    {
        [$cols, $rows] = self::LABELS_PER_PAGE[$perPage] ?? throw new \InvalidArgumentException('labels per page: ' . implode(', ', array_keys(self::LABELS_PER_PAGE)));
        $pdf = $this->pdf;
        $pdf->SetAutoPageBreak(false);
        $gap = 4.0;
        $w = ($pdf->innerWidth() - ($cols - 1) * $gap) / $cols;
        $h = (297.0 - 2 * self::MARGIN - 6.0 - ($rows - 1) * $gap) / $rows;
        foreach (array_values($labels) as $i => $l) {
            $at = $i % $perPage;
            if ($at === 0) {
                $pdf->AddPage();
            }
            $x = self::MARGIN + ($at % $cols) * ($w + $gap);
            $y = self::MARGIN + intdiv($at, $cols) * ($h + $gap);
            $pdf->SetDrawColor(0, 0, 0);
            $pdf->SetLineWidth(0.6);
            $pdf->Rect($x, $y, $w, $h);
            // the scan code (CW-1288): at the left of a wide label with the code and name beside it, else under them; its light border counts in $side
            $wide = $w > 1.25 * $h;
            $side = $wide ? min($h - 6, $w * 0.42) : min($w - 6, $h * 0.5);
            $textW = $wide ? $w - $side - 6 : $w - 10;
            $textX = $wide ? $x + 2 + $side : $x + 5;
            $code = self::text((string) $l['code']);
            $name = (string) $l['name'];
            $named = $name !== '' && $name !== (string) $l['code'];
            // the code: the largest bold size that fits the room for text and leaves the name (a third of its size) and the scan code theirs; its
            // line is 1.12 of the size, so the lowest letter keeps clear of what is under it
            $room = ($wide ? $h : $h - $side) - 6 - ($named ? 4 : 0);
            $size = min(400.0, min($h * ($wide ? 0.5 : 0.33), $room / ($named ? 1.12 + 1 / 3 : 1.12)) / 0.3528);
            $pdf->SetFont('Helvetica', 'B', $size);
            while ($size > 8 && $pdf->GetStringWidth($code) + 2 * $pdf->cellPadding() > $textW) {
                $size -= 2;
                $pdf->SetFont('Helvetica', 'B', $size);
            }
            $codeH = $size * 0.3528 * 1.12;
            $nameSize = max(9.0, min(28.0, $size / 3));
            $lines = $named ? $this->nameLines(self::text($name), $textW, $nameSize) : [];
            $nameH = $named ? count($lines) * $nameSize * 0.3528 * 1.12 + 1 : 0.0;
            $textY = $y + ($h - $codeH - ($named ? $nameH + 2 : 0.0) - ($wide ? 0.0 : $side)) / 2;
            $pdf->SetFont('Helvetica', 'B', $size); // nameLines measured in the name's font
            $pdf->SetXY($textX, $textY);
            $pdf->Cell($textW, $codeH, $code, 0, 0, 'C');
            if ($named) {
                $pdf->SetFont('Helvetica', '', $nameSize);
                foreach ($lines as $n => $line) {
                    $pdf->SetXY($textX, $textY + $codeH + 2 + $n * $nameSize * 0.3528 * 1.12);
                    $pdf->Cell($textW, $nameSize * 0.3528 * 1.12, $line, 0, 0, 'C');
                }
            }
            $this->scanCode((string) $l['code'], $wide ? $x + 2 : $x + ($w - $side) / 2, $wide ? $y + ($h - $side) / 2 : $textY + $codeH + ($named ? $nameH + 2 : 0.0), $side);
        }
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetAutoPageBreak(true, 18);
        return $this;
    }

    /**
     * A place's name on its label (CW-1288): smaller, to 10 points, until it fits $w mm; else on two lines (at a space, or inside a word wider than the label), the second cut with "…" if
     * it is still too long. $size: the size to start from in, the size used out.
     *
     * @return list<string> one line or two (Windows-1252)
     */
    private function nameLines(string $name, float $w, float &$size): array
    {
        $pdf = $this->pdf;
        $room = $w - 2 * $pdf->cellPadding();
        $pdf->SetFont('Helvetica', '', $size);
        while ($pdf->GetStringWidth($name) > $room && $size > 10) {
            $size = max(10.0, $size - 1);
            $pdf->SetFont('Helvetica', '', $size);
        }
        if ($pdf->GetStringWidth($name) <= $room) {
            return [$name];
        }
        $first = '';
        foreach (explode(' ', $name) as $word) {
            $longer = $first === '' ? $word : $first . ' ' . $word;
            if ($pdf->GetStringWidth($longer) > $room) {
                break;
            }
            $first = $longer;
        }
        if ($first === '') {
            // one word wider than the label: on to the second line after its last hyphen that fits, else after the last letter that fits
            for ($n = strlen($name); $n > 1 && $pdf->GetStringWidth(substr($name, 0, $n)) > $room; $n--);
            $hyphen = strrpos(substr($name, 0, $n), '-');
            $first = substr($name, 0, $hyphen === false || $hyphen === 0 ? $n : $hyphen + 1);
        }
        return [$first, $this->fit(ltrim(substr($name, strlen($first))), $w)];
    }

    /**
     * $text as a QR code in black at ($x, $y), $side mm wide with its light border (QrCode::matrix): each row's neighbouring dark modules as ONE
     * filled box, so a printer leaves no hairlines inside them. Drawn, no image.
     */
    private function scanCode(string $text, float $x, float $y, float $side): void
    {
        $rows = QrCode::matrix($text);
        $m = $side / count($rows);
        $this->pdf->SetFillColor(0, 0, 0);
        foreach ($rows as $r => $row) {
            for ($c = 0, $n = count($row); $c < $n; $c++) {
                if (!$row[$c]) {
                    continue;
                }
                $from = $c;
                while ($c + 1 < $n && $row[$c + 1]) {
                    $c++;
                }
                $this->pdf->Rect($x + $from * $m, $y + $r * $m, ($c - $from + 1) * $m, $m, 'F');
            }
        }
    }

    /** The PDF file's bytes. */
    public function output(): string
    {
        return $this->pdf->Output('S');
    }

    /**
     * UTF-8 to the Windows-1252 bytes FPDF's core fonts print: control characters removed (a tab becomes a space,
     * line feeds stay for paragraphs), invalid UTF-8 repaired, and a character Windows-1252 lacks turned into its
     * closest ASCII or "?" (iconv //TRANSLIT, falling back to mbstring's "?"); never raw UTF-8 bytes.
     */
    public static function text(string $utf8): string
    {
        $s = self::clean($utf8);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        if (!is_string($out)) {
            $out = (string) mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        }
        return $out;
    }

    /** Valid UTF-8 without control characters (C0 except line feed, DEL, C1); a tab becomes a space. */
    private static function clean(string $utf8): string
    {
        $s = str_replace("\t", ' ', mb_scrub($utf8, 'UTF-8'));
        return (string) preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', '', $s);
    }

    private static function scalar(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'yes' : 'no',
            is_scalar($v) => (string) $v,
            default => throw new \InvalidArgumentException('a PDF cell is a scalar or null, not ' . get_debug_type($v)),
        };
    }

    /** $s (Windows-1252) on one line, cut with "…" (0x85) to fit a cell of $w mm. */
    private function fit(string $s, float $w): string
    {
        $s = str_replace(["\r", "\n"], ' ', $s);
        $room = $w - 2 * $this->pdf->cellPadding();
        if ($this->pdf->GetStringWidth($s) <= $room) {
            return $s;
        }
        $ellipsis = "\x85";
        while ($s !== '' && $this->pdf->GetStringWidth($s . $ellipsis) > $room) {
            $s = substr($s, 0, -1);
        }
        return $s . $ellipsis;
    }
}
