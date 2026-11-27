<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/storage.php';

require_admin();

$report = strtolower($_GET['report'] ?? 'daily');
$date = $_GET['date'] ?? date('Y-m-d');
$month = $_GET['month'] ?? date('Y-m');
$format = strtolower($_GET['format'] ?? 'csv');
$departmentId = normalize_department_id($_GET['department'] ?? '');
$employeeType = normalize_employee_type_filter((string) ($_GET['employee_type'] ?? ''));
$employeeNumber = normalize_employee_number((string) ($_GET['employee_number'] ?? ''));
$statusFilter = normalize_attendance_status_filter((string) ($_GET['status'] ?? 'all'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
}

if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = date('Y-m');
}

$department = $departmentId !== '' ? find_department($departmentId) : null;

if ($departmentId !== '' && $department === null) {
    $departmentId = '';
}

if ($report === 'department_monthly') {
    $registerDepartmentId = $departmentId;

    if (current_user_is_department_scoped()) {
        $registerDepartmentId = current_user_department_id();
    }

    $registerDepartment = $registerDepartmentId !== '' ? find_department($registerDepartmentId) : null;
    $registerDepartmentName = $registerDepartment['department_name'] ?? (current_user_is_department_scoped() ? 'Assigned Department' : 'All Departments');
    $registerScopeName = $registerDepartmentName . ($employeeType !== '' ? ' | Type: ' . $employeeType : '');
    $monthRecords = current_user_is_department_scoped() && $registerDepartmentId === ''
        ? []
        : attendance_for_month($month, $registerDepartmentId);
    $rows = export_department_monthly_rows($monthRecords, $month, $registerDepartmentName, $employeeType);

    match ($format) {
        'csv' => download_department_monthly_csv($rows, $month),
        'pdf' => download_department_monthly_pdf($rows, $month, $registerScopeName),
        default => download_department_monthly_csv($rows, $month),
    };
}

$records = attendance_for_date($date, $departmentId);
$departmentName = $department ? $department['department_name'] : 'All Departments';

if (current_user_is_department_scoped()) {
    $departmentId = current_user_department_id();
    $records = attendance_for_date($date, $departmentId);
    $scopeDepartment = $departmentId !== '' ? find_department($departmentId) : null;
    $departmentName = $scopeDepartment ? $scopeDepartment['department_name'] : 'Assigned Department';
}

$records = filter_attendance_records($records, $employeeType, $employeeNumber, $statusFilter);

$dailyScopeParts = [];

if ($employeeType !== '') {
    $dailyScopeParts[] = 'Type: ' . $employeeType;
}

if ($employeeNumber !== '') {
    $employee = find_employee($employeeNumber);
    $employeeLabel = $employee !== null
        ? trim((string) ($employee['employee_name'] ?? ''))
        : '';
    $dailyScopeParts[] = $employeeLabel !== ''
        ? 'Employee: ' . $employeeLabel . ' (' . $employeeNumber . ')'
        : 'Employee: ' . $employeeNumber;
}

if ($statusFilter !== 'all') {
    $dailyScopeParts[] = 'Status: ' . ucfirst($statusFilter);
}

if ($dailyScopeParts !== []) {
    $departmentName .= ' | ' . implode(' | ', $dailyScopeParts);
}

function export_resolve_record(array $record, array $employees): array
{
    $employeeNumber = normalize_employee_number((string) ($record['employee_number'] ?? ''));
    $employee = $employeeNumber !== '' ? ($employees[$employeeNumber] ?? null) : null;
    $clockIn = trim((string) ($record['clock_in'] ?? ''));
    $clockOut = trim((string) ($record['clock_out'] ?? ''));
    $status = trim((string) ($record['status'] ?? ''));

    if ($status === '') {
        $status = $clockIn !== '' && $clockOut !== '' ? 'Complete' : 'Incomplete';
    }

    return [
        'date' => (string) ($record['date'] ?? ''),
        'employee_number' => $employeeNumber !== '' ? $employeeNumber : '-',
        'employee_name' => trim((string) ($record['employee_name'] ?? ($employee['employee_name'] ?? ''))),
        'position' => trim((string) ($record['position'] ?? ($employee['position'] ?? ''))),
        'department_name' => trim((string) ($record['department_name'] ?? ($employee['department_name'] ?? 'Unassigned'))),
        'clock_in' => $clockIn,
        'clock_out' => $clockOut,
        'status' => $status,
        'worked_hours' => worked_hours($record),
        'clock_in_photo' => (string) ($record['clock_in_photo'] ?? ''),
    ];
}

function export_rows(array $records, string $date, string $departmentName): array
{
    $employees = read_employees();
    $rows = [
        [APP_NAME],
        ['Daily Attendance Records'],
        ['Date: ' . $date],
        ['Department: ' . $departmentName],
        [''],
    ];

    $rows[] = [
        'Date',
        'Employee Number',
        'Employee Name',
        'Position',
        'Department',
        'Clock In',
        'Clock Out',
        'Worked Hours',
        'Status',
    ];

    foreach ($records as $record) {
        $resolved = export_resolve_record($record, $employees);

        $rows[] = [
            $resolved['date'] !== '' ? $resolved['date'] : $date,
            $resolved['employee_number'],
            $resolved['employee_name'] !== '' ? $resolved['employee_name'] : '-',
            $resolved['position'] !== '' ? $resolved['position'] : '-',
            $resolved['department_name'] !== '' ? $resolved['department_name'] : 'Unassigned',
            $resolved['clock_in'] !== '' ? $resolved['clock_in'] : '-',
            $resolved['clock_out'] !== '' ? $resolved['clock_out'] : '-',
            $resolved['worked_hours'] !== '' ? $resolved['worked_hours'] : '-',
            $resolved['status'] !== '' ? $resolved['status'] : '-',
        ];
    }

    if (count($records) === 0) {
        $rows[] = ['No attendance records found for this date.', '', '', '', '', '', '', '', ''];
    }

    return $rows;
}

function export_monthly_rows(array $monthRecords, string $month, string $departmentName): array
{
    $employees = read_employees();
    $rows = [
        [APP_NAME],
        ['Monthly Attendance Report'],
        ['Month: ' . date('F Y', strtotime($month . '-01'))],
        ['Department: ' . $departmentName],
        [''],
    ];

    $rows[] = [
        'Date',
        'Day',
        'Total Records',
        'Complete',
        'Late',
        'Incomplete',
        'Worked Hours',
        'Top Staff',
    ];

    $grandComplete = 0;
    $grandLate = 0;
    $grandIncomplete = 0;
    $grandWorkedMinutes = 0;

    foreach ($monthRecords as $date => $dayRecords) {
        $complete = 0;
        $late = 0;
        $incomplete = 0;
        $workedMinutes = 0;
        $staffNames = [];

        foreach ($dayRecords as $record) {
            $resolved = export_resolve_record($record, $employees);
            $staffNames[] = $resolved['employee_name'] !== '' ? $resolved['employee_name'] : $resolved['employee_number'];

            if (($record['status'] ?? '') === 'Complete') {
                $complete++;
            } else {
                $incomplete++;
            }

            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];

            if (($flags['late'] ?? false) === true) {
                $late++;
            }

            $worked = worked_hours($record);

            if ($worked !== '') {
                [$hours, $minutes] = array_map('intval', explode(':', $worked));
                $workedMinutes += ($hours * 60) + $minutes;
            }
        }

        $grandComplete += $complete;
        $grandLate += $late;
        $grandIncomplete += $incomplete;
        $grandWorkedMinutes += $workedMinutes;

        $rows[] = [
            $date,
            date('D', strtotime($date)),
            (string) count($dayRecords),
            (string) $complete,
            (string) $late,
            (string) $incomplete,
            sprintf('%02d:%02d', intdiv($workedMinutes, 60), $workedMinutes % 60),
            implode(', ', array_slice(array_unique(array_filter($staffNames)), 0, 3)),
        ];
    }

    $rows[] = [''];
    $rows[] = ['Totals', '', '', (string) $grandComplete, (string) $grandLate, (string) $grandIncomplete, sprintf('%02d:%02d', intdiv($grandWorkedMinutes, 60), $grandWorkedMinutes % 60), ''];

    if (count($monthRecords) === 0) {
        $rows[] = ['No attendance records found for this month.', '', '', '', '', '', '', ''];
    }

    return $rows;
}

function export_department_monthly_rows(array $monthRecords, string $month, string $departmentName, string $employeeType): array
{
    $employees = read_employees();
    $records = [];

    foreach ($monthRecords as $date => $dayRecords) {
        foreach ($dayRecords as $record) {
            $resolved = export_resolve_record($record, $employees);
            $employee = $employees[$resolved['employee_number']] ?? null;
            $recordType = trim((string) ($record['employee_type'] ?? ($employee['employee_type'] ?? 'Employee')));

            if ($employeeType !== '' && $recordType !== $employeeType) {
                continue;
            }

            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
            $status = $resolved['status'];

            $records[] = [
                $resolved['date'] !== '' ? $resolved['date'] : (string) $date,
                $resolved['employee_number'],
                $resolved['employee_name'] !== '' ? $resolved['employee_name'] : '-',
                $resolved['position'] !== '' ? $resolved['position'] : '-',
                $resolved['department_name'] !== '' ? $resolved['department_name'] : 'Unassigned',
                $resolved['clock_in'] !== '' ? $resolved['clock_in'] : '-',
                $resolved['clock_out'] !== '' ? $resolved['clock_out'] : '-',
                $resolved['worked_hours'] !== '' ? $resolved['worked_hours'] : '-',
                $status !== '' ? $status : '-',
                ($flags['late'] ?? false) === true ? 'Yes' : 'No',
            ];
        }
    }

    usort($records, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    $rows = [
        [APP_NAME],
        ['Department Monthly Attendance Register'],
        ['Month: ' . date('F Y', strtotime($month . '-01'))],
        ['Department: ' . $departmentName . ($employeeType !== '' ? ' | Type: ' . $employeeType : '')],
        [''],
        ['Date', 'Employee Number', 'Employee Name', 'Position', 'Department', 'Clock In', 'Clock Out', 'Worked Hours', 'Status', 'Late'],
    ];

    foreach ($records as $record) {
        $rows[] = $record;
    }

    if ($records === []) {
        $rows[] = ['No attendance records found for this month and department.'];
    }

    return $rows;
}

function download_csv(array $rows, string $date): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $date . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

function download_monthly_csv(array $rows, string $month): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $month . '-monthly.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

function download_department_monthly_csv(array $rows, string $month): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="department-attendance-' . $month . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

function download_xls(array $rows, string $date): never
{
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $date . '.xls"');

    $columnCount = 9;

    echo "\xEF\xBB\xBF";
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta charset="utf-8">';
    echo '<style>';
    echo '@page{mso-page-orientation:landscape;size:landscape;margin:.35in .25in .35in .25in;}';
    echo 'body{font-family:Arial,Helvetica,sans-serif;color:#111827;}';
    echo 'table{border-collapse:collapse;width:100%;}';
    echo 'th,td{border:1px solid #b9c7d8;padding:7px 9px;font-size:11pt;vertical-align:middle;mso-number-format:"\\@";}';
    echo '.title th{background:#123f7a;color:#ffffff;font-size:16pt;text-align:left;padding:12px 10px;}';
    echo '.subtitle th{background:#eaf1fb;color:#123f7a;text-align:left;font-size:12pt;}';
    echo '.meta th{background:#f5f7fb;color:#40504b;text-align:left;font-weight:700;}';
    echo '.spacer td{border:0;height:10px;}';
    echo '.header th{background:#c81e32;color:#ffffff;text-align:left;}';
    echo '.empty td{text-align:center;color:#61708a;font-style:italic;}';
    echo '</style>';
    echo '<!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet><x:Name>Attendance</x:Name><x:WorksheetOptions><x:PageSetup><x:Layout x:Orientation="Landscape"/></x:PageSetup><x:FitToPage/><x:Print><x:FitWidth>1</x:FitWidth><x:FitHeight>0</x:FitHeight></x:Print><x:FreezePanes/><x:FrozenNoSplit/><x:SplitHorizontal>6</x:SplitHorizontal><x:TopRowBottomPane>6</x:TopRowBottomPane><x:ActivePane>2</x:ActivePane></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->';
    echo '</head><body>';
    echo '<table>';
    echo '<colgroup>';
    echo '<col style="width:95px"><col style="width:135px"><col style="width:220px"><col style="width:190px"><col style="width:190px"><col style="width:95px"><col style="width:95px"><col style="width:100px"><col style="width:95px">';
    echo '</colgroup>';

    foreach ($rows as $index => $row) {
        if ($index === 0) {
            echo '<tr class="title"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 1) {
            echo '<tr class="subtitle"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 2 || $index === 3) {
            echo '<tr class="meta"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 4) {
            echo '<tr class="spacer"><td colspan="' . $columnCount . '"></td></tr>';
            continue;
        }

        $rowClass = $index === 5 ? ' class="header"' : (str_starts_with((string) ($row[0] ?? ''), 'No attendance records') ? ' class="empty"' : '');
        $tag = $index === 5 ? 'th' : 'td';
        echo '<tr' . $rowClass . '>';

        foreach ($row as $cell) {
            echo '<' . $tag . '>' . h((string) $cell) . '</' . $tag . '>';
        }

        echo '</tr>';
    }

    echo '</table></body></html>';
    exit;
}

function download_monthly_xls(array $rows, string $month): never
{
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $month . '-monthly.xls"');

    $columnCount = 8;

    echo "\xEF\xBB\xBF";
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta charset="utf-8">';
    echo '<style>';
    echo '@page{mso-page-orientation:landscape;size:landscape;margin:.35in .25in .35in .25in;}';
    echo 'body{font-family:Arial,Helvetica,sans-serif;color:#111827;}';
    echo 'table{border-collapse:collapse;width:100%;}';
    echo 'th,td{border:1px solid #b9c7d8;padding:7px 9px;font-size:11pt;vertical-align:middle;mso-number-format:"\\@";}';
    echo '.title th{background:#123f7a;color:#ffffff;font-size:16pt;text-align:left;padding:12px 10px;}';
    echo '.subtitle th{background:#eaf1fb;color:#123f7a;text-align:left;font-size:12pt;}';
    echo '.meta th{background:#f5f7fb;color:#40504b;text-align:left;font-weight:700;}';
    echo '.spacer td{border:0;height:10px;}';
    echo '.header th{background:#c81e32;color:#ffffff;text-align:left;}';
    echo '.empty td{text-align:center;color:#61708a;font-style:italic;}';
    echo '</style>';
    echo '</head><body>';
    echo '<table>';
    echo '<colgroup>';
    echo '<col style="width:105px"><col style="width:80px"><col style="width:110px"><col style="width:95px"><col style="width:95px"><col style="width:110px"><col style="width:100px"><col style="width:220px">';
    echo '</colgroup>';

    foreach ($rows as $index => $row) {
        if ($index === 0) {
            echo '<tr class="title"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 1) {
            echo '<tr class="subtitle"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 2 || $index === 3) {
            echo '<tr class="meta"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 4) {
            echo '<tr class="spacer"><td colspan="' . $columnCount . '"></td></tr>';
            continue;
        }

        $rowClass = $index === 5 ? ' class="header"' : (str_starts_with((string) ($row[0] ?? ''), 'No attendance records') ? ' class="empty"' : '');
        $tag = $index === 5 ? 'th' : 'td';
        echo '<tr' . $rowClass . '>';

        foreach ($row as $cell) {
            echo '<' . $tag . '>' . h((string) $cell) . '</' . $tag . '>';
        }

        echo '</tr>';
    }

    echo '</table></body></html>';
    exit;
}

function pdf_escape(string $text): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pdf_text(string $text, int $x, int $y, int $size = 10, string $font = 'F1'): string
{
    return "BT\n/" . $font . ' ' . $size . " Tf\n" . $x . ' ' . $y . " Td\n(" . pdf_escape($text) . ") Tj\nET\n";
}

function pdf_estimate_text_width(string $text, int $size): float
{
    return strlen($text) * ($size * 0.6);
}

function pdf_fit_text(string $text, int $x, int $y, int $maxWidth, int $size = 10, string $font = 'F1', int $minSize = 8): string
{
    $text = trim($text);

    while ($size > $minSize && pdf_estimate_text_width($text, $size) > $maxWidth) {
        $size--;
    }

    return pdf_text($text, $x, $y, $size, $font);
}

function pdf_shorten_text(string $text, int $maxWidth, int $size = 10): string
{
    $text = trim($text);

    if ($text === '') {
        return '-';
    }

    if (pdf_estimate_text_width($text, $size) <= $maxWidth) {
        return $text;
    }

    while ($text !== '' && pdf_estimate_text_width($text . '...', $size) > $maxWidth) {
        $text = substr($text, 0, -1);
    }

    return $text === '' ? '-' : $text . '...';
}

function pdf_line(int $x1, int $y1, int $x2, int $y2): string
{
    return $x1 . ' ' . $y1 . ' m ' . $x2 . ' ' . $y2 . " l S\n";
}

function pdf_rect(int $x, int $y, int $width, int $height, string $fill = ''): string
{
    return $fill . "\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re " . ($fill === '' ? 'S' : 'f') . "\n";
}

function pdf_logo_block(int $x, int $y): string
{
    $content = "0.07 0.25 0.48 rg\n";
    $content .= pdf_rect($x, $y, 34, 34, '0.07 0.25 0.48 rg');
    $content .= pdf_rect($x + 2, $y + 2, 30, 30, '1 1 1 rg');
    $content .= pdf_rect($x, $y, 34, 8, '0.78 0.12 0.20 rg');
    $content .= pdf_rect($x + 9, $y + 11, 16, 4, '0.07 0.25 0.48 rg');
    $content .= pdf_rect($x + 9, $y + 18, 16, 4, '0.07 0.25 0.48 rg');
    $content .= pdf_rect($x + 9, $y + 25, 11, 4, '0.07 0.25 0.48 rg');
    $content .= pdf_rect($x + 22, $y + 22, 6, 6, '0.78 0.12 0.20 rg');

    return $content;
}

function build_pdf_content_for_page(
    array $records,
    array $employees,
    string $date,
    string $departmentName,
    int $pageNumber,
    int $pageCount,
    int $completeCount,
    int $incompleteCount,
    int $lateCount,
    int $offset,
    int $perPage
): string {
    $formattedDate = date('l, F j, Y', strtotime($date));
    $content = "0.98 0.99 1 rg\n0 0 842 595 re f\n";

    // Top navy banner + crimson institutional stripe
    $content .= "0.07 0.22 0.45 rg\n0 518 842 77 re f\n";
    $content .= "0.78 0.12 0.20 rg\n0 513 842 5 re f\n";
    $content .= pdf_logo_block(34, 536);

    $content .= "1 1 1 rg\n";
    $content .= pdf_text(APP_NAME, 84, 569, 15, 'F2');
    $content .= "0.84 0.90 0.98 rg\n";
    $content .= pdf_text('OFFICIAL DAILY ATTENDANCE REPORT', 84, 552, 9, 'F2');
    $content .= "1 1 1 rg\n";
    $content .= pdf_text('Date: ' . $formattedDate, 84, 532, 9);
    $content .= pdf_text('Scope: ' . pdf_shorten_text($departmentName, 250, 9), 345, 532, 9);
    $content .= pdf_text('Page ' . $pageNumber . ' of ' . $pageCount, 742, 569, 9, 'F2');
    $content .= "0.84 0.90 0.98 rg\n";
    $content .= pdf_text('Generated: ' . date('M j, Y H:i'), 690, 532, 8);

    // Executive KPI Summary Cards (page 1 only for maximum table space on later pages)
    $tableHeaderY = 472;
    if ($pageNumber === 1) {
        $completionPct = count($records) > 0 ? (int) round(($completeCount / count($records)) * 100) : 0;
        $summaryCards = [
            [34, 444, 148, 52, 'TOTAL RECORDS', (string) count($records), '0.07 0.22 0.45 rg', '0.94 0.96 0.99 rg'],
            [192, 444, 148, 52, 'COMPLETE SHIFTS', (string) $completeCount . ' (' . $completionPct . '%)', '0.04 0.47 0.28 rg', '0.91 0.98 0.94 rg'],
            [350, 444, 148, 52, 'INCOMPLETE', (string) $incompleteCount, '0.74 0.14 0.18 rg', '0.99 0.93 0.93 rg'],
            [508, 444, 148, 52, 'LATE ARRIVALS', (string) $lateCount, '0.68 0.41 0.05 rg', '0.99 0.96 0.89 rg'],
            [666, 444, 142, 52, 'SHIFT HOURS', '09:00 - 17:00', '0.07 0.22 0.45 rg', '0.94 0.96 0.99 rg'],
        ];

        foreach ($summaryCards as [$x, $y, $width, $height, $label, $value, $accentColor, $bgColor]) {
            $content .= $bgColor . "\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re f\n";
            $content .= "0.82 0.87 0.93 RG\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re S\n";
            $content .= $accentColor . "\n" . $x . ' ' . ($y + $height - 3) . ' ' . $width . " 3 re f\n";
            $content .= "0.35 0.42 0.52 rg\n";
            $content .= pdf_text($label, $x + 10, $y + 34, 7, 'F2');
            $content .= $accentColor . "\n";
            $content .= pdf_text(pdf_shorten_text($value, $width - 18, 13), $x + 10, $y + 13, 13, 'F2');
        }
        $tableHeaderY = 408;
    }

    // Table Header
    $content .= "0.07 0.22 0.45 rg\n34 " . $tableHeaderY . " 774 24 re f\n";
    $content .= "1 1 1 rg\n";
    $headers = [
        ['#', 42],
        ['Emp No.', 64],
        ['Employee Name', 132],
        ['Position', 282],
        ['Department', 402],
        ['Clock In', 534],
        ['Clock Out', 594],
        ['Worked', 654],
        ['Late', 706],
        ['Status', 748],
    ];

    foreach ($headers as [$label, $x]) {
        $content .= pdf_text($label, $x, $tableHeaderY + 8, 8, 'F2');
    }

    $y = $tableHeaderY - 14;
    $rowHeight = 18;
    $visibleRecords = array_slice($records, $offset, $perPage);

    foreach ($visibleRecords as $index => $record) {
        $resolved = export_resolve_record($record, $employees);
        $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
        $lateMin = (int) ($flags['late_minutes'] ?? 0);
        $lateLabel = $lateMin > 0 ? ($lateMin . 'm') : '-';

        if ($index % 2 === 0) {
            $content .= "1 1 1 rg\n34 " . ($y - 5) . " 774 " . $rowHeight . " re f\n";
        } else {
            $content .= "0.95 0.97 0.99 rg\n34 " . ($y - 5) . " 774 " . $rowHeight . " re f\n";
        }

        $content .= "0.86 0.89 0.93 RG\n";
        $content .= pdf_line(34, $y - 5, 808, $y - 5);

        $content .= "0.14 0.18 0.25 rg\n";
        $content .= pdf_text((string) ($offset + $index + 1), 42, $y, 8);
        $content .= pdf_text(pdf_shorten_text($resolved['employee_number'], 64, 8), 64, $y, 8, 'F2');
        $content .= pdf_text(pdf_shorten_text($resolved['employee_name'] !== '' ? $resolved['employee_name'] : '-', 144, 8), 132, $y, 8);
        $content .= pdf_text(pdf_shorten_text($resolved['position'] !== '' ? $resolved['position'] : '-', 114, 8), 282, $y, 8);
        $content .= pdf_text(pdf_shorten_text($resolved['department_name'] !== '' ? $resolved['department_name'] : '-', 126, 8), 402, $y, 8);
        $content .= pdf_text($resolved['clock_in'] !== '' ? $resolved['clock_in'] : '-', 534, $y, 8);
        $content .= pdf_text($resolved['clock_out'] !== '' ? $resolved['clock_out'] : '-', 594, $y, 8);
        $content .= pdf_text($resolved['worked_hours'] !== '' ? $resolved['worked_hours'] : '-', 654, $y, 8);

        if ($lateMin > 0) {
            $content .= "0.68 0.41 0.05 rg\n" . pdf_text($lateLabel, 706, $y, 8, 'F2');
        } else {
            $content .= "0.45 0.52 0.60 rg\n" . pdf_text('-', 706, $y, 8);
        }

        $statusText = $resolved['status'] !== '' ? $resolved['status'] : 'Incomplete';
        if ($statusText === 'Complete') {
            $content .= "0.04 0.47 0.28 rg\n" . pdf_text('Complete', 748, $y, 8, 'F2');
        } else {
            $content .= "0.74 0.14 0.18 rg\n" . pdf_text('Incomplete', 748, $y, 8, 'F2');
        }

        $y -= $rowHeight;
    }

    if (count($records) === 0) {
        $content .= "0.35 0.42 0.52 rg\n";
        $content .= pdf_text('No attendance records found for this date and filter selection.', 46, $tableHeaderY - 34, 10, 'F2');
    }

    // Clean Authorization & Official Footer
    $content .= "0.82 0.86 0.92 RG\n" . pdf_line(34, 72, 808, 72);
    $content .= "0.07 0.22 0.45 rg\n" . pdf_text('Prepared By:', 34, 52, 8, 'F2');
    $content .= "0.30 0.36 0.44 RG\n" . pdf_line(96, 50, 276, 50);
    $content .= "0.07 0.22 0.45 rg\n" . pdf_text('Approved By:', 316, 52, 8, 'F2');
    $content .= "0.30 0.36 0.44 RG\n" . pdf_line(382, 50, 562, 50);
    $content .= "0.07 0.22 0.45 rg\n" . pdf_text('Date:', 602, 52, 8, 'F2');
    $content .= "0.30 0.36 0.44 RG\n" . pdf_line(630, 50, 740, 50);

    $content .= "0.42 0.49 0.58 rg\n";
    $content .= pdf_text(APP_NAME . '  |  Official Attendance Record', 34, 24, 7.5 > 0 ? 8 : 8);
    $content .= pdf_text('Page ' . $pageNumber . ' of ' . $pageCount, 746, 24, 8, 'F2');

    return $content;
}

function build_simple_pdf(array $records, string $date, string $departmentName): string
{
    $employees = read_employees();
    $completeCount = count(array_filter($records, static fn (array $record): bool => ($record['status'] ?? '') === 'Complete'));
    $incompleteCount = count($records) - $completeCount;
    $lateCount = count(array_filter($records, static fn (array $record): bool => (bool) (($record['flags']['late'] ?? false) === true)));

    $firstPageCapacity = 17;
    $otherPageCapacity = 21;
    $totalRecords = count($records);
    $pageSlices = [];

    if ($totalRecords <= $firstPageCapacity) {
        $pageSlices[] = [0, $firstPageCapacity];
    } else {
        $pageSlices[] = [0, $firstPageCapacity];
        for ($offset = $firstPageCapacity; $offset < $totalRecords; $offset += $otherPageCapacity) {
            $pageSlices[] = [$offset, $otherPageCapacity];
        }
    }

    $pageCount = count($pageSlices);

    $objects = [];
    $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';

    $fontRegularObjectNumber = 3;
    $fontBoldObjectNumber = 4;
    $firstPageObjectNumber = 5;

    $pageObjectNumbers = [];
    $contentObjectNumbers = [];

    for ($index = 0; $index < $pageCount; $index++) {
        $pageObjectNumbers[] = $firstPageObjectNumber + ($index * 2);
        $contentObjectNumbers[] = $firstPageObjectNumber + ($index * 2) + 1;
    }

    $kids = implode(' ', array_map(static fn (int $number): string => $number . ' 0 R', $pageObjectNumbers));
    $objects[] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . $pageCount . ' >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

    foreach ($pageSlices as $pageIndex => [$offset, $limit]) {
        $content = build_pdf_content_for_page(
            $records,
            $employees,
            $date,
            $departmentName,
            $pageIndex + 1,
            $pageCount,
            $completeCount,
            $incompleteCount,
            $lateCount,
            $offset,
            $limit
        );

        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 ' . $fontRegularObjectNumber . ' 0 R /F2 ' . $fontBoldObjectNumber . ' 0 R >> >> /Contents ' . $contentObjectNumbers[$pageIndex] . ' 0 R >>';
        $objects[] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream";
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $number => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($number + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";

    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

function download_pdf(array $records, string $date, string $departmentName): never
{
    $pdf = build_simple_pdf($records, $date, $departmentName);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-' . $date . '.pdf"');
    header('Content-Length: ' . strlen($pdf));

    echo $pdf;
    exit;
}

function build_monthly_simple_pdf(array $monthRecords, string $month, string $departmentName): string
{
    $monthLabel = date('F Y', strtotime($month . '-01'));
    $rows = [];
    $totalRecords = 0;
    $completeCount = 0;
    $lateCount = 0;

    foreach ($monthRecords as $date => $dayRecords) {
        $dayComplete = 0;
        $dayLate = 0;

        foreach ($dayRecords as $record) {
            $totalRecords++;

            if (($record['status'] ?? '') === 'Complete') {
                $completeCount++;
                $dayComplete++;
            }

            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];

            if (($flags['late'] ?? false) === true) {
                $lateCount++;
                $dayLate++;
            }
        }

        $rows[] = [
            $date,
            date('D', strtotime($date)),
            (string) count($dayRecords),
            (string) $dayComplete,
            (string) $dayLate,
        ];
    }

    $objects = [];
    $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[] = '<< /Type /Pages /Kids [5 0 R] /Count 1 >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>';
    $fontCourierObjectNumber = 3;
    $fontBoldObjectNumber = 4;

    $content = "0.97 0.98 1 rg\n0 0 842 595 re f\n";
    $content .= "0.07 0.25 0.48 rg\n0 522 842 73 re f\n";
    $content .= "0.78 0.12 0.20 rg\n0 517 842 5 re f\n";
    $content .= pdf_logo_block(36, 536);
    $content .= "1 1 1 rg\n";
    $content .= pdf_text(APP_NAME, 86, 566, 16, 'F2');
    $content .= pdf_text('Monthly Attendance Report', 86, 549, 11, 'F2');
    $content .= pdf_text('Month: ' . $monthLabel, 86, 533, 10);
    $content .= pdf_text('Department: ' . $departmentName, 300, 533, 10);
    $content .= pdf_text('Generated: ' . date('Y-m-d H:i'), 606, 533, 9);

    $summaryCards = [
        [38, 443, 172, 42, 'Total Records', (string) $totalRecords],
        [228, 443, 172, 42, 'Complete', (string) $completeCount],
        [418, 443, 172, 42, 'Late', (string) $lateCount],
        [608, 443, 196, 42, 'Scope', substr($departmentName, 0, 28)],
    ];

    foreach ($summaryCards as [$x, $y, $width, $height, $label, $value]) {
        $content .= "0.93 0.95 0.98 rg\n" . $x . ' ' . $y . ' ' . $width . ' ' . $height . " re f\n";
        $content .= "0.07 0.25 0.48 rg\n";
        $content .= pdf_text($label, $x + 12, $y + 24, 8, 'F2');
        $content .= pdf_text($value, $x + 12, $y + 10, 13, 'F2');
    }

    $content .= "0.07 0.25 0.48 rg\n38 391 790 24 re f\n";
    $content .= "1 1 1 rg\n";
    $headers = [
        ['Date', 50],
        ['Day', 145],
        ['Total', 220],
        ['Complete', 295],
        ['Late', 395],
        ['Worked', 475],
    ];

    foreach ($headers as [$label, $x]) {
        $content .= pdf_text($label, $x, 399, 9, 'F2');
    }

    $content .= "0 0 0 rg\n";
    $y = 373;
    foreach ($rows as $index => $row) {
        if ($index % 2 === 0) {
            $content .= "0.97 0.98 0.99 rg\n38 " . ($y - 12) . " 790 17 re f\n";
        }

        $content .= "0.84 0.87 0.91 RG\n";
        $content .= pdf_line(38, $y - 12, 828, $y - 12);
        $content .= "0 0 0 rg\n";

        $values = [
            [substr((string) ($row[0] ?? ''), 0, 18), 50, 84],
            [$row[1] ?? '-', 145, 50],
            [$row[2] ?? '-', 220, 60],
            [$row[3] ?? '-', 295, 60],
            [$row[4] ?? '-', 395, 60],
            [sprintf('%02d:%02d', intdiv((int) ($row[2] ?? 0) * 15, 60), ((int) ($row[2] ?? 0) * 15) % 60), 475, 70],
        ];

        foreach ($values as [$value, $x, $maxWidth]) {
            $content .= pdf_text(pdf_shorten_text((string) $value, $maxWidth, 9), $x, $y, 9);
        }

        $y -= 17;
    }

    if (count($rows) === 0) {
        $content .= pdf_text('No attendance records found for this month and department.', 58, 335, 10, 'F2');
    }

    $content .= "0.07 0.25 0.48 rg\n";
    $content .= pdf_text('Authorization', 38, 90, 11, 'F2');
    $content .= "0 0 0 rg\n";
    $content .= pdf_line(250, 74, 430, 74);
    $content .= pdf_text('Prepared By', 295, 57, 9);
    $content .= pdf_line(525, 74, 705, 74);
    $content .= pdf_text('Approved By', 572, 57, 9);

    $pdf = "%PDF-1.4\n";
    $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 ' . $fontCourierObjectNumber . ' 0 R /F2 ' . $fontBoldObjectNumber . ' 0 R >> >> /Contents 6 0 R >>';
    $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
    $offsets = [0];

    foreach ($objects as $number => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($number + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";

    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

function download_monthly_pdf(array $monthRecords, string $month, string $departmentName): never
{
    $pdf = build_monthly_simple_pdf($monthRecords, $month, $departmentName);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-' . $month . '-monthly.pdf"');
    header('Content-Length: ' . strlen($pdf));

    echo $pdf;
    exit;
}

function build_department_monthly_register_pdf(array $rows, string $month, string $departmentName): string
{
    $dataRows = array_slice($rows, 6);
    if (count($dataRows) === 1 && str_starts_with((string) ($dataRows[0][0] ?? ''), 'No attendance records')) {
        $dataRows = [];
    }

    $rowsPerPage = 22;
    $pageCount = max(1, (int) ceil(max(1, count($dataRows)) / $rowsPerPage));
    $monthLabel = date('F Y', strtotime($month . '-01'));
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
    ];
    $pageObjectNumbers = [];
    $contentObjectNumbers = [];
    $columnHeaders = [
        ['Date', 34, 48],
        ['Employee No.', 86, 64],
        ['Employee Name', 154, 126],
        ['Position', 284, 100],
        ['Department', 388, 115],
        ['Clock In', 507, 57],
        ['Clock Out', 566, 60],
        ['Worked', 628, 52],
        ['Status', 682, 68],
        ['Late', 754, 40],
    ];

    for ($pageIndex = 0; $pageIndex < $pageCount; $pageIndex++) {
        $content = "0.97 0.98 1 rg\n0 0 842 595 re f\n";
        $content .= "0.07 0.25 0.48 rg\n0 510 842 85 re f\n";
        $content .= "0.78 0.12 0.20 rg\n0 505 842 5 re f\n";
        $content .= pdf_logo_block(36, 536);
        $content .= "1 1 1 rg\n";
        $content .= pdf_text(APP_NAME, 86, 566, 15, 'F2');
        $content .= pdf_text('Department Monthly Attendance Register', 86, 549, 11, 'F2');
        $content .= pdf_text('Month: ' . $monthLabel, 86, 530, 9);
        $content .= pdf_text('Department: ' . pdf_shorten_text($departmentName, 380, 9), 240, 530, 9);
        $content .= pdf_text('Generated: ' . date('Y-m-d H:i'), 620, 530, 8);
        $content .= "0.07 0.25 0.48 rg\n28 478 786 20 re f\n1 1 1 rg\n";

        foreach ($columnHeaders as [$label, $x, $width]) {
            $content .= pdf_text(pdf_shorten_text($label, $width, 7), $x, 485, 7, 'F2');
        }

        $start = $pageIndex * $rowsPerPage;
        $pageRows = array_slice($dataRows, $start, $rowsPerPage);
        $y = 464;
        $content .= "0 0 0 rg\n";

        foreach ($pageRows as $rowIndex => $row) {
            if ($rowIndex % 2 === 0) {
                $content .= "0.97 0.98 0.99 rg\n28 " . ($y - 4) . " 786 15 re f\n";
            }

            $content .= "0.84 0.87 0.91 RG\n" . pdf_line(28, $y - 5, 814, $y - 5) . "0 0 0 rg\n";
            foreach ($columnHeaders as $columnIndex => [$label, $x, $width]) {
                $cell = trim((string) ($row[$columnIndex] ?? '-'));
                $content .= pdf_text(pdf_shorten_text($cell, $width, 7), $x, $y, 7);
            }

            $y -= 15;
        }

        if ($dataRows === []) {
            $content .= pdf_text('No attendance records found for this month and department.', 38, 450, 10, 'F2');
        }

        $content .= "0 0 0 rg\n";
        $content .= pdf_line(28, 62, 814, 62);
        $content .= pdf_text('Prepared By: ____________________', 34, 46, 8);
        $content .= pdf_text('Approved By: ____________________', 330, 46, 8);
        $content .= pdf_text('Page ' . ($pageIndex + 1) . ' of ' . $pageCount, 740, 46, 8);

        $pageObjectNumbers[] = count($objects) + 1;
        $contentObjectNumbers[] = count($objects) + 2;
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentObjectNumbers[$pageIndex] . ' 0 R >>';
        $objects[] = '<< /Length ' . strlen($content) . ">>\nstream\n" . $content . 'endstream';
    }

    $kids = implode(' ', array_map(static fn (int $number): string => $number . ' 0 R', $pageObjectNumbers));
    $objects[1] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . $pageCount . ' >>';
    $pdf = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $number => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($number + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";

    for ($index = 1; $index <= count($objects); $index++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$index]);
    }

    return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF";
}

function download_department_monthly_pdf(array $rows, string $month, string $departmentName): never
{
    $pdf = build_department_monthly_register_pdf($rows, $month, $departmentName);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="department-attendance-' . $month . '.pdf"');
    header('Content-Length: ' . strlen($pdf));

    echo $pdf;
    exit;
}

function build_excuse_pdf(array $excuse): string
{
    $field = static fn (string $key, string $fallback = '-'): string => trim((string) ($excuse[$key] ?? '')) ?: $fallback;
    $reason = $field('reason');
    if ($reason === 'Other' && $field('other_reason', '') !== '') {
        $reason .= ': ' . $field('other_reason', '');
    }
    $documents = implode(', ', (array) ($excuse['supporting_documents'] ?? [])) ?: 'None';
    $lines = [
        ['Employee Information', true],
        ['Full Name: ' . $field('employee_name'), false], ['Position/Title: ' . $field('position'), false], ['Department/Division: ' . $field('department_name'), false], ['Employee ID: ' . $field('employee_number'), false],
        ['Excuse Details', true],
        ['Date(s) of Absence: ' . $field('absence_start') . ' to ' . $field('absence_end'), false], ['Time (if partial absence): ' . $field('absence_time'), false], ['Reason for Excuse: ' . $reason, false],
        ['Supporting Documentation', true], ['Attached Documents: ' . $documents, false],
        ['Supervisor Section', true], ['Supervisor Name: ' . $field('supervisor_name'), false], ['Decision: ' . $field('supervisor_decision', 'Pending'), false], ['Comments: ' . $field('supervisor_comments'), false],
        ['HR/Administration Section', true], ['Reviewed By: ' . $field('hr_reviewed_by'), false], ['Approved: ' . $field('hr_approved', 'Pending'), false],
    ];
    $content = "1 1 1 rg\n0 0 595 842 re f\n0.07 0.25 0.48 rg\n0 770 595 72 re f\n" . pdf_logo_block(34, 786) . "1 1 1 rg\n";
    $content .= pdf_text('REPUBLIC OF LIBERIA', 185, 816, 14, 'F2') . pdf_text('Ministry of Youth and Sports', 142, 796, 16, 'F2') . pdf_text('Office of the Human Resource', 190, 780, 10) . pdf_text('Employee Excuse Form', 204, 750, 13, 'F2');
    $y = 720;
    foreach ($lines as [$text, $heading]) {
        if ($heading) { $content .= "0.92 0.95 0.99 rg\n34 " . ($y - 5) . " 527 21 re f\n0.07 0.25 0.48 rg\n" . pdf_text($text, 43, $y, 10, 'F2'); }
        else { $content .= "0 0 0 rg\n" . pdf_text(pdf_shorten_text($text, 490, 10), 48, $y, 10); }
        $y -= $heading ? 29 : 20;
    }
    $content .= "0 0 0 rg\n" . pdf_line(238, 82, 505, 82) . pdf_text('Human Resource Division', 235, 108, 10, 'F2') . pdf_text('Signature & Date', 52, 78, 10);
    $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [5 0 R] /Count 1 >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents 6 0 R >>', '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream'];
    $pdf = "%PDF-1.4\n"; $offsets = [0];
    foreach ($objects as $number => $object) { $offsets[] = strlen($pdf); $pdf .= ($number + 1) . " 0 obj\n" . $object . "\nendobj\n"; }
    $xref = strlen($pdf); $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) { $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]); }
    return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
}

function download_excuse_pdf(array $excuse): never
{
    $pdf = build_excuse_pdf($excuse);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="employee-excuse-' . preg_replace('/[^A-Za-z0-9_-]/', '-', (string) ($excuse['excuse_id'] ?? 'form')) . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

function export_employee_rows(array $employees): array
{
    $rows = [
        [APP_NAME],
        ['Employee Directory'],
        ['Generated: ' . date('Y-m-d H:i')],
        [''],
        ['Employee ID', 'Name', 'Position', 'Department'],
    ];

    foreach ($employees as $employee) {
        $rows[] = [
            trim((string) ($employee['employee_number'] ?? '')) !== '' ? trim((string) ($employee['employee_number'] ?? '')) : '-',
            trim((string) ($employee['employee_name'] ?? '')) !== '' ? trim((string) ($employee['employee_name'] ?? '')) : '-',
            trim((string) ($employee['position'] ?? '')) !== '' ? trim((string) ($employee['position'] ?? '')) : '-',
            trim((string) ($employee['department_name'] ?? '')) !== '' ? trim((string) ($employee['department_name'] ?? '')) : 'Unassigned',
        ];
    }

    if (count($employees) === 0) {
        $rows[] = ['No employees found.', '', '', ''];
    }

    return $rows;
}

function download_employees_csv(array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="employees-directory.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

function download_employees_xls(array $rows): never
{
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="employees-directory.xls"');

    $columnCount = 4;

    echo "\xEF\xBB\xBF";
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta charset="utf-8">';
    echo '<style>';
    echo '@page{mso-page-orientation:portrait;size:portrait;margin:.35in .25in .35in .25in;}';
    echo 'body{font-family:Arial,Helvetica,sans-serif;color:#111827;}';
    echo 'table{border-collapse:collapse;width:100%;}';
    echo 'th,td{border:1px solid #b9c7d8;padding:7px 9px;font-size:11pt;vertical-align:middle;mso-number-format:"\\@";}';
    echo '.title th{background:#123f7a;color:#ffffff;font-size:16pt;text-align:left;padding:12px 10px;}';
    echo '.subtitle th{background:#eaf1fb;color:#123f7a;text-align:left;font-size:12pt;}';
    echo '.meta th{background:#f5f7fb;color:#40504b;text-align:left;font-weight:700;}';
    echo '.spacer td{border:0;height:10px;}';
    echo '.header th{background:#c81e32;color:#ffffff;text-align:left;}';
    echo '.empty td{text-align:center;color:#61708a;font-style:italic;}';
    echo '</style>';
    echo '</head><body><table>';
    echo '<colgroup><col style="width:150px"><col style="width:240px"><col style="width:220px"><col style="width:220px"></colgroup>';

    foreach ($rows as $index => $row) {
        if ($index === 0) {
            echo '<tr class="title"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 1) {
            echo '<tr class="subtitle"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 2) {
            echo '<tr class="meta"><th colspan="' . $columnCount . '">' . h((string) ($row[0] ?? '')) . '</th></tr>';
            continue;
        }

        if ($index === 3) {
            echo '<tr class="spacer"><td colspan="' . $columnCount . '"></td></tr>';
            continue;
        }

        $rowClass = $index === 4 ? ' class="header"' : (str_starts_with((string) ($row[0] ?? ''), 'No employees found') ? ' class="empty"' : '');
        $tag = $index === 4 ? 'th' : 'td';
        echo '<tr' . $rowClass . '>';

        foreach ($row as $cell) {
            echo '<' . $tag . '>' . h((string) $cell) . '</' . $tag . '>';
        }

        echo '</tr>';
    }

    echo '</table></body></html>';
    exit;
}

function build_employees_pdf_content(array $employees, int $pageNumber, int $pageCount, int $offset, int $perPage): string
{
    $content = "0.97 0.98 1 rg\n0 0 842 595 re f\n";
    $content .= "0.07 0.25 0.48 rg\n0 522 842 73 re f\n";
    $content .= "0.78 0.12 0.20 rg\n0 517 842 5 re f\n";
    $content .= pdf_logo_block(36, 536);
    $content .= "1 1 1 rg\n";
    $content .= pdf_text(APP_NAME, 86, 566, 16, 'F2');
    $content .= pdf_text('Employee Directory', 86, 549, 11, 'F2');
    $content .= pdf_text('Generated: ' . date('Y-m-d H:i'), 86, 533, 10);
    $content .= pdf_text('Page ' . $pageNumber . ' of ' . $pageCount, 700, 549, 9, 'F2');

    $content .= "0.93 0.95 0.98 rg\n38 443 220 42 re f\n";
    $content .= "0.07 0.25 0.48 rg\n";
    $content .= pdf_text('Total Employees', 50, 467, 8, 'F2');
    $content .= pdf_text((string) count($employees), 50, 453, 13, 'F2');

    $content .= "0.07 0.25 0.48 rg\n38 391 790 24 re f\n";
    $content .= "1 1 1 rg\n";
    $headers = [
        ['Employee ID', 50],
        ['Name', 198],
        ['Position', 430],
        ['Department', 632],
    ];

    foreach ($headers as [$label, $x]) {
        $content .= pdf_text($label, $x, 399, 9, 'F2');
    }

    $content .= "0 0 0 rg\n";
    $y = 373;
    $rowHeight = 17;
    $visibleEmployees = array_slice($employees, $offset, $perPage);

    foreach ($visibleEmployees as $index => $employee) {
        if ($index % 2 === 0) {
            $content .= "0.97 0.98 0.99 rg\n38 " . ($y - 12) . " 790 " . $rowHeight . " re f\n";
        }

        $content .= "0.84 0.87 0.91 RG\n";
        $content .= pdf_line(38, $y - 12, 828, $y - 12);
        $content .= "0 0 0 rg\n";

        $employeeNumber = trim((string) ($employee['employee_number'] ?? ''));
        $employeeName = trim((string) ($employee['employee_name'] ?? ''));
        $position = trim((string) ($employee['position'] ?? ''));
        $departmentName = trim((string) ($employee['department_name'] ?? ''));

        $values = [
            [$employeeNumber !== '' ? $employeeNumber : '-', 50, 132],
            [$employeeName !== '' ? $employeeName : '-', 198, 218],
            [$position !== '' ? $position : '-', 430, 182],
            [$departmentName !== '' ? $departmentName : 'Unassigned', 632, 176],
        ];

        foreach ($values as [$value, $x, $maxWidth]) {
            $content .= pdf_text(pdf_shorten_text((string) $value, $maxWidth, 9), $x, $y, 9);
        }

        $y -= $rowHeight;
    }

    if (count($employees) === 0) {
        $content .= pdf_text('No employees found.', 58, 335, 10, 'F2');
    }

    return $content;
}

function build_employees_pdf(array $employees): string
{
    $perPage = 15;
    $pageCount = max(1, (int) ceil(max(1, count($employees)) / $perPage));

    $objects = [];
    $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';

    $fontCourierObjectNumber = 3;
    $fontBoldObjectNumber = 4;
    $firstPageObjectNumber = 5;
    $pagesObjectNumber = $firstPageObjectNumber + ($pageCount * 2);

    $pageObjectNumbers = [];
    $contentObjectNumbers = [];

    for ($index = 0; $index < $pageCount; $index++) {
        $pageObjectNumbers[] = $firstPageObjectNumber + ($index * 2);
        $contentObjectNumbers[] = $firstPageObjectNumber + ($index * 2) + 1;
    }

    $kids = implode(' ', array_map(static fn (int $number): string => $number . ' 0 R', $pageObjectNumbers));
    $objects[] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . $pageCount . ' >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>';

    for ($pageIndex = 0; $pageIndex < $pageCount; $pageIndex++) {
        $content = build_employees_pdf_content(
            $employees,
            $pageIndex + 1,
            $pageCount,
            $pageIndex * $perPage,
            $perPage
        );

        $objects[] = '<< /Type /Page /Parent ' . $pagesObjectNumber . ' 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 ' . $fontCourierObjectNumber . ' 0 R /F2 ' . $fontBoldObjectNumber . ' 0 R >> >> /Contents ' . $contentObjectNumbers[$pageIndex] . ' 0 R >>';
        $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $number => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($number + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";

    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

function download_employees_pdf(array $employees): never
{
    $pdf = build_employees_pdf($employees);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="employees-directory.pdf"');
    header('Content-Length: ' . strlen($pdf));

    echo $pdf;
    exit;
}

if ($report === 'employees') {
    $employees = all_employees();
    $rows = export_employee_rows($employees);

    match ($format) {
        'csv' => download_employees_csv($rows),
        'xls', 'excel' => download_employees_xls($rows),
        'pdf' => download_employees_pdf($employees),
        default => download_employees_pdf($employees),
    };
}

if ($report === 'excuse') {
    $excuseId = trim((string) ($_GET['id'] ?? ''));
    foreach (read_excuses() as $excuse) {
        if (($excuse['excuse_id'] ?? '') === $excuseId) {
            download_excuse_pdf($excuse);
        }
    }
    http_response_code(404);
    exit('Excuse form not found.');
}

if ($report === 'monthly') {
    $monthRecords = attendance_for_month($month, $departmentId);
    $filteredMonthRecords = [];

    foreach ($monthRecords as $day => $dayRecords) {
        $filteredMonthRecords[$day] = filter_attendance_records($dayRecords, $employeeType, $employeeNumber, $statusFilter);
    }

    $monthScopeParts = [];

    if ($employeeType !== '') {
        $monthScopeParts[] = 'Type: ' . $employeeType;
    }

    if ($employeeNumber !== '') {
        $employee = find_employee($employeeNumber);
        $employeeLabel = $employee !== null
            ? trim((string) ($employee['employee_name'] ?? ''))
            : '';
        $monthScopeParts[] = $employeeLabel !== ''
            ? 'Employee: ' . $employeeLabel . ' (' . $employeeNumber . ')'
            : 'Employee: ' . $employeeNumber;
    }

    if ($statusFilter !== 'all') {
        $monthScopeParts[] = 'Status: ' . ucfirst($statusFilter);
    }

    $monthlyDepartmentName = $departmentName;

    if ($monthScopeParts !== []) {
        $monthlyDepartmentName .= ' | ' . implode(' | ', $monthScopeParts);
    }

    $rows = export_monthly_rows($filteredMonthRecords, $month, $monthlyDepartmentName);

    match ($format) {
        'csv' => download_monthly_csv($rows, $month),
        'xls', 'excel' => download_monthly_xls($rows, $month),
        'pdf' => download_monthly_pdf($filteredMonthRecords, $month, $monthlyDepartmentName),
        default => download_monthly_csv($rows, $month),
    };
}

$rows = export_rows($records, $date, $departmentName);

match ($format) {
    'csv' => download_csv($rows, $date),
    'xls', 'excel' => download_xls($rows, $date),
    'pdf' => download_pdf($records, $date, $departmentName),
    default => download_csv($rows, $date),
};
