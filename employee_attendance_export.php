<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/storage.php';
require_roles(['admin', 'hr']);

$employeeNumber = normalize_employee_number((string) ($_GET['employee'] ?? ''));
$employee = find_employee($employeeNumber);
if ($employee === null) {
    http_response_code(404);
    exit('Employee not found.');
}

$requestedMonth = trim((string) ($_GET['month'] ?? ''));
$hasMonthFilter = preg_match('/^\d{4}-\d{2}$/', $requestedMonth) === 1;
$periodLabel = $hasMonthFilter ? date('F Y', strtotime($requestedMonth . '-01')) : 'All Recorded Dates';

$rows = $hasMonthFilter
    ? attendance_for_employee_month($employeeNumber, $requestedMonth)
    : attendance_for_employee($employeeNumber);
usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));

function employee_pdf_escape(string $text): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function employee_pdf_text(string $text, int $x, int $y, int $size = 10, string $font = 'F1'): string
{
    return "BT\n/" . $font . ' ' . $size . " Tf\n" . $x . ' ' . $y . " Td\n(" . employee_pdf_escape($text) . ") Tj\nET\n";
}

function employee_pdf_rect(int $x, int $y, int $width, int $height, string $fill): string
{
    return $fill . "\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re f\n";
}

function employee_pdf_stroke_rect(int $x, int $y, int $width, int $height, string $stroke): string
{
    return $stroke . "\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re S\n";
}

function employee_pdf_line(int $x1, int $y1, int $x2, int $y2, string $stroke = '0.84 0.88 0.93 RG'): string
{
    return $stroke . "\n" . $x1 . ' ' . $y1 . ' m ' . $x2 . ' ' . $y2 . " l S\n";
}

function employee_pdf_fit_text(string $text, int $x, int $y, int $maxWidth, int $size = 10, string $font = 'F1'): string
{
    $text = trim($text);
    while ($size > 7 && strlen($text) * $size * 0.52 > $maxWidth) {
        $size--;
    }
    if (strlen($text) * $size * 0.52 > $maxWidth) {
        $maxChars = max(1, (int) floor($maxWidth / ($size * 0.52)) - 3);
        $text = substr($text, 0, $maxChars) . '...';
    }
    return employee_pdf_text($text, $x, $y, $size, $font);
}

function employee_build_pdf(array $employee, array $rows, string $employeeNumber, string $periodLabel = 'All Recorded Dates'): string
{
    $complete = count(array_filter($rows, static fn (array $record): bool => ($record['status'] ?? '') === 'Complete'));
    $lateCount = count(array_filter($rows, static fn (array $record): bool => (bool) (($record['flags']['late'] ?? false) === true)));
    $totalMinutes = 0;

    foreach ($rows as $record) {
        $worked = worked_hours($record);
        if ($worked !== '') {
            [$hours, $minutes] = array_map('intval', explode(':', $worked));
            $totalMinutes += ($hours * 60) + $minutes;
        }
    }

    $firstPageCapacity = 19;
    $otherPageCapacity = 26;
    $totalRows = count($rows);
    $pageSlices = [];

    if ($totalRows <= $firstPageCapacity) {
        $pageSlices[] = [0, $firstPageCapacity];
    } else {
        $pageSlices[] = [0, $firstPageCapacity];
        for ($offset = $firstPageCapacity; $offset < $totalRows; $offset += $otherPageCapacity) {
            $pageSlices[] = [$offset, $otherPageCapacity];
        }
    }

    $pageCount = count($pageSlices);
    $contents = [];

    foreach ($pageSlices as $page => [$offset, $limit]) {
        $content = employee_pdf_rect(0, 0, 595, 842, '0.98 0.99 1 rg');
        $content .= employee_pdf_rect(0, 770, 595, 72, '0.07 0.22 0.45 rg');
        $content .= employee_pdf_rect(0, 765, 595, 5, '0.78 0.12 0.20 rg');

        $content .= "1 1 1 rg\n";
        $content .= employee_pdf_text(APP_NAME, 36, 814, 14, 'F2');
        $content .= "0.84 0.90 0.98 rg\n";
        $content .= employee_pdf_text('OFFICIAL EMPLOYEE ATTENDANCE STATEMENT  |  PERIOD: ' . strtoupper($periodLabel), 36, 795, 9, 'F2');
        $content .= "1 1 1 rg\n";
        $content .= employee_pdf_text('Page ' . ($page + 1) . ' of ' . $pageCount, 496, 814, 9, 'F2');
        $content .= "0.84 0.90 0.98 rg\n";
        $content .= employee_pdf_text('Generated: ' . date('M j, Y H:i'), 448, 795, 8);

        if ($page === 0) {
            // Employee Profile Card
            $content .= employee_pdf_rect(36, 682, 523, 68, '1 1 1 rg');
            $content .= employee_pdf_stroke_rect(36, 682, 523, 68, '0.82 0.87 0.93 RG');
            $content .= "0.35 0.42 0.52 rg\n" . employee_pdf_text('EMPLOYEE PROFILE', 50, 732, 8, 'F2');
            $content .= "0.07 0.22 0.45 rg\n" . employee_pdf_fit_text((string) ($employee['employee_name'] ?? ''), 50, 710, 260, 15, 'F2');
            $content .= "0.25 0.31 0.40 rg\n" . employee_pdf_text('Register No: ' . $employeeNumber, 50, 692, 9, 'F2');

            $content .= "0.35 0.42 0.52 rg\n" . employee_pdf_text('DEPARTMENT & POSITION', 330, 732, 8, 'F2');
            $content .= "0.07 0.22 0.45 rg\n" . employee_pdf_fit_text((string) ($employee['department_name'] ?? 'Unassigned'), 330, 710, 215, 11, 'F2');
            $content .= "0.25 0.31 0.40 rg\n" . employee_pdf_fit_text((string) ($employee['position'] ?: 'Position not recorded'), 330, 692, 215, 9);

            // 4 KPI Summary Cards
            $cards = [
                ['RECORDS', (string) $totalRows, '0.07 0.22 0.45 rg', '0.94 0.96 0.99 rg'],
                ['COMPLETE', (string) $complete, '0.04 0.47 0.28 rg', '0.91 0.98 0.94 rg'],
                ['LATE DAYS', (string) $lateCount, '0.68 0.41 0.05 rg', '0.99 0.96 0.89 rg'],
                ['HOURS LOGGED', sprintf('%02d:%02d', intdiv($totalMinutes, 60), $totalMinutes % 60), '0.07 0.22 0.45 rg', '0.94 0.96 0.99 rg'],
            ];
            foreach ($cards as $index => [$label, $value, $accent, $bg]) {
                $x = 36 + ($index * 133);
                $content .= employee_pdf_rect($x, 620, 124, 48, $bg);
                $content .= employee_pdf_stroke_rect($x, 620, 124, 48, '0.82 0.87 0.93 RG');
                $content .= employee_pdf_rect($x, 665, 124, 3, $accent);
                $content .= "0.35 0.42 0.52 rg\n" . employee_pdf_text($label, $x + 10, 650, 7, 'F2');
                $content .= $accent . "\n" . employee_pdf_text($value, $x + 10, 631, 14, 'F2');
            }
        }

        $tableTop = $page === 0 ? 580 : 720;
        $content .= employee_pdf_rect(36, $tableTop, 523, 24, '0.07 0.22 0.45 rg');
        $content .= "1 1 1 rg\n";
        foreach ([['Date', 48], ['Clock In', 152], ['Clock Out', 238], ['Worked', 324], ['Late', 402], ['Status', 474]] as [$label, $x]) {
            $content .= employee_pdf_text($label, $x, $tableTop + 8, 9, 'F2');
        }

        $y = $tableTop - 16;
        $rowHeight = 23;
        foreach (array_slice($rows, $offset, $limit) as $index => $record) {
            $rowBg = $index % 2 === 0 ? '1 1 1 rg' : '0.95 0.97 0.99 rg';
            $content .= employee_pdf_rect(36, $y - 7, 523, $rowHeight, $rowBg);
            $content .= employee_pdf_line(36, $y - 7, 559, $y - 7);

            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
            $lateMin = (int) ($flags['late_minutes'] ?? 0);

            $content .= "0.14 0.18 0.25 rg\n";
            $content .= employee_pdf_fit_text((string) ($record['date'] ?? '-'), 48, $y, 92, 9, 'F2');
            $content .= employee_pdf_fit_text((string) (($record['clock_in'] ?? '') ?: '-'), 152, $y, 76, 9);
            $content .= employee_pdf_fit_text((string) (($record['clock_out'] ?? '') ?: '-'), 238, $y, 76, 9);
            $content .= employee_pdf_fit_text((string) (worked_hours($record) ?: '-'), 324, $y, 68, 9);

            if ($lateMin > 0) {
                $content .= "0.68 0.41 0.05 rg\n" . employee_pdf_text($lateMin . 'm', 402, $y, 9, 'F2');
            } else {
                $content .= "0.45 0.52 0.60 rg\n" . employee_pdf_text('-', 402, $y, 9);
            }

            $status = (string) ($record['status'] ?? 'Incomplete');
            $content .= ($status === 'Complete' ? "0.04 0.47 0.28 rg\n" : "0.74 0.14 0.18 rg\n") . employee_pdf_text($status, 474, $y, 9, 'F2');
            $y -= $rowHeight;
        }

        if ($totalRows === 0) {
            $content .= "0.35 0.42 0.52 rg\n" . employee_pdf_text('No attendance records found for this employee.', 48, $tableTop - 36, 10, 'F2');
        }

        // Signature & Footer
        $content .= employee_pdf_line(36, 78, 559, 78, '0.82 0.86 0.92 RG');
        $content .= "0.07 0.22 0.45 rg\n" . employee_pdf_text('Prepared By:', 36, 56, 8, 'F2');
        $content .= employee_pdf_line(96, 54, 260, 54, '0.35 0.42 0.52 RG');
        $content .= "0.07 0.22 0.45 rg\n" . employee_pdf_text('Approved By:', 295, 56, 8, 'F2');
        $content .= employee_pdf_line(358, 54, 559, 54, '0.35 0.42 0.52 RG');

        $content .= "0.42 0.49 0.58 rg\n" . employee_pdf_text(APP_NAME . '  |  Employee Attendance Record', 36, 26, 8);
        $content .= employee_pdf_text('Page ' . ($page + 1) . ' of ' . $pageCount, 500, 26, 8, 'F2');
        $contents[] = $content;
    }

    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn (int $index): string => (string) ($index + 3) . ' 0 R', range(0, $pageCount - 1))) . '] /Count ' . $pageCount . ' >>',
    ];
    $fontRegularObj = 3 + $pageCount;
    $fontBoldObj = $fontRegularObj + 1;
    $contentObjStart = $fontBoldObj + 1;

    foreach ($contents as $index => $content) {
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 ' . $fontRegularObj . ' 0 R /F2 ' . $fontBoldObj . ' 0 R >> >> /Contents ' . ($contentObjStart + $index) . ' 0 R >>';
    }
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
    foreach ($contents as $content) {
        $objects[] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
$fileSuffix = $hasMonthFilter ? '-' . $requestedMonth : '';
if ($format === 'pdf') {
    $pdf = employee_build_pdf($employee, $rows, $employeeNumber, $periodLabel);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $employeeNumber) . $fileSuffix . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="attendance-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $employeeNumber) . $fileSuffix . '.csv"');
$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, [APP_NAME]);
fputcsv($output, ['Employee Attendance Record']);
fputcsv($output, ['Period', $periodLabel]);
fputcsv($output, ['Employee', $employee['employee_name'] ?? '']);
fputcsv($output, ['Employee Number', $employeeNumber]);
fputcsv($output, ['Department', $employee['department_name'] ?? 'Unassigned']);
fputcsv($output, []);
fputcsv($output, ['Date', 'Clock In', 'Clock Out', 'Worked Hours', 'Status']);
foreach ($rows as $record) {
    fputcsv($output, [
        (string) ($record['date'] ?? ''),
        (string) (($record['clock_in'] ?? '') ?: '-'),
        (string) (($record['clock_out'] ?? '') ?: '-'),
        worked_hours($record) ?: '-',
        (string) ($record['status'] ?? 'Incomplete'),
    ]);
}
if (count($rows) === 0) {
    fputcsv($output, ['No attendance records found.']);
}
fclose($output);
