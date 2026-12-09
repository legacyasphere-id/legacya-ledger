<?php

namespace App\Services\Ledger;

/**
 * Pure zero-dependency PDF 1.4 builder using built-in Type1 fonts (Helvetica, Helvetica-Bold, Courier)
 * for tabular financial statement exports across multi-page A4 documents.
 */
class PdfDocumentBuilder
{
    /**
     * @param array<int, string> $bodyLines
     */
    public function build(string $title, string $subtitle, array $bodyLines): string
    {
        $linesPerPage = 44;
        $chunks = $bodyLines === [] ? [[]] : array_chunk($bodyLines, $linesPerPage);
        $totalPages = count($chunks);

        // Object numbering:
        // 1 = Catalog, 2 = Pages, 3 = Font F1 (Helvetica), 4 = Font F2 (Helvetica-Bold), 5 = Font F3 (Courier)
        // Then per page i (0..N-1): pageObj = 6 + (i * 2), contentObj = 7 + (i * 2)
        $objects = [];
        $pageObjectIds = [];

        for ($i = 0; $i < $totalPages; $i++) {
            $pageObjId = 6 + ($i * 2);
            $contentObjId = 7 + ($i * 2);
            $pageObjectIds[] = $pageObjId;

            $stream = $this->buildPageStream($title, $subtitle, $chunks[$i], $i + 1, $totalPages);
            $len = strlen($stream);

            $objects[$pageObjId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents {$contentObjId} 0 R >>";
            $objects[$contentObjId] = "<< /Length {$len} >>\nstream\n{$stream}\nendstream";
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjectIds));

        $orderedObjects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => "<< /Type /Pages /Kids [{$kids}] /Count {$totalPages} >>",
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
        ] + $objects;

        ksort($orderedObjects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];

        foreach ($orderedObjects as $id => $content) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$content}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = max(array_keys($orderedObjects));
        $count = $maxId + 1;

        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $offset = $offsets[$id] ?? 0;
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param array<int, string> $lines
     */
    private function buildPageStream(
        string $title,
        string $subtitle,
        array $lines,
        int $pageNo,
        int $totalPages,
    ): string {
        $ops = [];

        // Header block
        $ops[] = 'BT';
        $ops[] = '/F2 14 Tf';
        $ops[] = '40 800 Td';
        $ops[] = '('.$this->escapePdfText($title).') Tj';
        $ops[] = 'ET';

        $ops[] = 'BT';
        $ops[] = '/F1 9 Tf';
        $ops[] = '40 784 Td';
        $ops[] = '('.$this->escapePdfText($subtitle).') Tj';
        $ops[] = 'ET';

        // Divider rule
        $ops[] = '0.75 w';
        $ops[] = '40 775 m 555 775 l S';

        // Monospace tabular body lines
        $y = 756;
        foreach ($lines as $line) {
            $ops[] = 'BT';
            $ops[] = '/F3 8.5 Tf';
            $ops[] = "40 {$y} Td";
            $ops[] = '('.$this->escapePdfText($line).') Tj';
            $ops[] = 'ET';
            $y -= 15;
        }

        // Footer
        $footer = sprintf('Legacya Ledger Financial Statement | Page %d of %d', $pageNo, $totalPages);
        $ops[] = 'BT';
        $ops[] = '/F1 8 Tf';
        $ops[] = '40 32 Td';
        $ops[] = '('.$this->escapePdfText($footer).') Tj';
        $ops[] = 'ET';

        return implode("\n", $ops);
    }

    private function escapePdfText(string $text): string
    {
        // Transliterate or strip characters outside basic printable ASCII for Type1 font compatibility
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $clean = is_string($ascii) ? $ascii : preg_replace('/[^\x20-\x7E]/', '', $text);

        return str_replace(
            ['\\', '(', ')', "\r", "\n"],
            ['\\\\', '\\(', '\\)', ' ', ' '],
            (string) $clean,
        );
    }
}
