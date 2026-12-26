<?php
declare(strict_types=1);

/**
 * Smart Building Management - Lightweight Pure-PHP PDF 1.4 Receipt Generator
 * Generates standards-compliant A4 PDF receipts without external dependencies.
 */

function pdf_escape_text(string $text): string
{
    // Normalize UTF-8 to ASCII-safe representation for standard Type1 Helvetica
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    if ($ascii === false) {
        $ascii = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    }
    $ascii = str_replace(["\r", "\n", "\t"], ' ', $ascii);
    $ascii = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    return $ascii;
}

/**
 * Render and stream a PDF payment receipt to the browser for download.
 *
 * @param array $data Keys: receipt_number, building_name, building_address, building_phone,
 *                    tenant_name, tenant_phone, unit_number, bill_label, bill_period,
 *                    payment_date, payment_method, transaction_id, amount, issued_at, notes
 */
function output_receipt_pdf(array $data, string $filename = 'receipt.pdf'): never
{
    $lines = [];
    // A4 page size: 595 x 842 pt
    $addText = static function (float $x, float $y, string $text, string $font = 'F1', int $size = 10, string $rgb = '0.12 0.16 0.23') use (&$lines): void {
        $esc = pdf_escape_text($text);
        $lines[] = sprintf('BT /%s %d Tf %s rg %.2f %.2f Td (%s) Tj ET', $font, $size, $rgb, $x, $y, $esc);
    };

    $addRect = static function (float $x, float $y, float $w, float $h, string $fillRgb, ?string $strokeRgb = null) use (&$lines): void {
        $lines[] = sprintf('q %s rg %.2f %.2f %.2f %.2f re f Q', $fillRgb, $x, $y, $w, $h);
        if ($strokeRgb !== null) {
            $lines[] = sprintf('q %s RG 0.8 w %.2f %.2f %.2f %.2f re S Q', $strokeRgb, $x, $y, $w, $h);
        }
    };

    $addLine = static function (float $x1, float $y1, float $x2, float $y2, string $rgb = '0.85 0.88 0.92') use (&$lines): void {
        $lines[] = sprintf('q %s RG 0.7 w %.2f %.2f m %.2f %.2f l S Q', $rgb, $x1, $y1, $x2, $y2);
    };

    // Header banner
    $addRect(40, 725, 515, 78, '0.06 0.09 0.16');
    $addText(58, 774, 'Smart Building Management - Official Payment Receipt', 'F2', 14, '1 1 1');
    $addText(58, 754, (string)($data['building_name'] ?? 'Building Management'), 'F2', 11, '0.78 0.83 0.95');
    $addText(58, 738, (string)($data['building_address'] ?? '') . ' | ' . (string)($data['building_phone'] ?? ''), 'F1', 9, '0.75 0.80 0.88');

    // Receipt meta box
    $addRect(40, 648, 515, 62, '0.96 0.97 0.99', '0.85 0.88 0.92');
    $addText(56, 688, 'Receipt Number:', 'F2', 10, '0.39 0.45 0.55');
    $addText(160, 688, (string)$data['receipt_number'], 'F2', 12, '0.31 0.27 0.90');
    $addText(340, 688, 'Issued At:', 'F2', 10, '0.39 0.45 0.55');
    $addText(410, 688, (string)$data['issued_at'], 'F1', 10);

    $addText(56, 664, 'Payment Date:', 'F2', 10, '0.39 0.45 0.55');
    $addText(160, 664, (string)$data['payment_date'], 'F1', 10);
    $addText(340, 664, 'Status:', 'F2', 10, '0.39 0.45 0.55');
    $addText(410, 664, 'PAID / VERIFIED', 'F2', 10, '0.06 0.60 0.42');

    // Resident & Flat section
    $addText(40, 616, 'RECEIVED FROM', 'F2', 9, '0.39 0.45 0.55');
    $addLine(40, 610, 555, 610);
    $addText(40, 592, 'Tenant Name:', 'F2', 10);
    $addText(155, 592, (string)$data['tenant_name'], 'F1', 10);
    $addText(340, 592, 'Flat / Unit:', 'F2', 10);
    $addText(425, 592, 'Flat ' . (string)$data['unit_number'], 'F2', 10);

    $addText(40, 572, 'Phone:', 'F2', 10);
    $addText(155, 572, (string)($data['tenant_phone'] ?? 'N/A'), 'F1', 10);
    $addText(340, 572, 'Method:', 'F2', 10);
    $addText(425, 572, (string)$data['payment_method'], 'F1', 10);

    $addText(40, 552, 'Transaction Ref:', 'F2', 10);
    $addText(155, 552, (string)($data['transaction_id'] ?: 'N/A'), 'F1', 10);

    // Payment Breakdown Table
    $addRect(40, 495, 515, 26, '0.93 0.95 0.98', '0.82 0.85 0.90');
    $addText(52, 504, 'Description', 'F2', 10);
    $addText(290, 504, 'Billing Period', 'F2', 10);
    $addText(460, 504, 'Amount', 'F2', 10);

    $addRect(40, 455, 515, 40, '1 1 1', '0.82 0.85 0.90');
    $addText(52, 472, (string)$data['bill_label'], 'F1', 10);
    $addText(290, 472, (string)$data['bill_period'], 'F1', 10);
    $addText(455, 472, (string)$data['amount'], 'F2', 10);

    // Total bar
    $addRect(330, 412, 225, 32, '0.93 0.99 0.96', '0.06 0.72 0.51');
    $addText(344, 424, 'TOTAL PAID:', 'F2', 10, '0.05 0.45 0.32');
    $addText(445, 424, (string)$data['amount'], 'F2', 12, '0.05 0.45 0.32');

    if (!empty($data['notes'])) {
        $addText(40, 380, 'Notes: ' . (string)$data['notes'], 'F1', 9, '0.39 0.45 0.55');
    }

    // Footer
    $addLine(40, 120, 555, 120);
    $addText(40, 102, 'This is a computer-generated digital receipt issued by Smart Building Management.', 'F1', 8, '0.45 0.50 0.58');
    $addText(40, 88, 'Thank you for your prompt payment.', 'F1', 8, '0.45 0.50 0.58');

    $stream = implode("\n", $lines);
    $objects = [];
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objects[] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>\nendobj\n";
    $objects[] = sprintf("4 0 obj\n<< /Length %d >>\nstream\n%s\nendstream\nendobj\n", strlen($stream), $stream);
    $objects[] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
    $objects[] = "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefOffset = strlen($pdf);
    $pdf .= sprintf("xref\n0 %d\n", count($objects) + 1);
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF", count($objects) + 1, $xrefOffset);

    $safeFilename = preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) ?: 'receipt.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdf;
    exit;
}
