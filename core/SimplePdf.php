<?php
/**
 * core/SimplePdf.php
 *
 * Minimal, dependency-free single-page PDF writer. This project has no
 * Composer/vendor directory, so rather than introduce a new dependency
 * manager just for invoice PDFs, this writes raw PDF 1.4 syntax
 * directly (a single page, Helvetica text lines, and simple ruled
 * rows) — enough for a clean invoice layout without any library.
 *
 * Usage:
 *   $pdf = new SimplePdf();
 *   $pdf->text(50, 800, 'Hello', 12, true);
 *   $pdf->line(50, 780, 545, 780);
 *   $bytes = $pdf->output();
 */

declare(strict_types=1);

class SimplePdf
{
    private const PAGE_WIDTH = 595;  // A4 portrait, points
    private const PAGE_HEIGHT = 842;

    /** @var array<int, string> Content-stream operators, built up in order. */
    private array $ops = [];

    /** Draws a line of text. $x/$y are in points from the bottom-left. */
    public function text(float $x, float $y, string $text, int $size = 10, bool $bold = false): void
    {
        $font = $bold ? '/F2' : '/F1';
        $escaped = $this->escape($text);
        $this->ops[] = sprintf('BT %s %d Tf %.2f %.2f Td (%s) Tj ET', $font, $size, $x, $y, $escaped);
    }

    /** Draws a straight line (used for table rules and section dividers). */
    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.75): void
    {
        $this->ops[] = sprintf('%.2f w %.2f %.2f m %.2f %.2f l S', $width, $x1, $y1, $x2, $y2);
    }

    /** Draws a filled rectangle (used for the header band). */
    public function filledRect(float $x, float $y, float $w, float $h, float $gray = 0.9): void
    {
        $this->ops[] = sprintf('%.2f g %.2f %.2f %.2f %.2f re f 0 g', $gray, $x, $y, $w, $h);
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    /** Assembles the final PDF byte string. */
    public function output(): string
    {
        $stream = implode("\n", $this->ops);

        $objects = [];
        $objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $objects[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
        $objects[3] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> "
            . "/MediaBox [0 0 " . self::PAGE_WIDTH . ' ' . self::PAGE_HEIGHT . "] /Contents 4 0 R >>\nendobj\n";
        $objects[4] = "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n";
        $objects[5] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
        $objects[6] = "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $body;
        }

        $xrefStart = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefStart}\n%%EOF";

        return $pdf;
    }
}
