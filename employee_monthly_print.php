<?php
declare(strict_types=1);

$_GET['page'] = 'employee_profiles';
require_once __DIR__ . '/admin_bootstrap.php';

$employeeNumber = normalize_employee_number((string) ($_GET['employee'] ?? ''));
$profileEmployee = $employeeNumber !== '' ? find_employee($employeeNumber) : ($employees[0] ?? null);

$autoPrint = isset($_GET['print']) && $_GET['print'] === '1';
$monthLabel = date('F Y', strtotime($selectedMonth . '-01'));

$monthRows = $profileEmployee !== null
    ? attendance_for_employee_month((string) $profileEmployee['employee_number'], $selectedMonth)
    : [];

$completeCount = 0;
$incompleteCount = 0;
$lateCount = 0;
$totalWorkedMinutes = 0;

foreach ($monthRows as $record) {
    if (($record['status'] ?? '') === 'Complete') {
        $completeCount++;
    } else {
        $incompleteCount++;
    }

    $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
    if (!empty($flags['late'])) {
        $lateCount++;
    }

    $worked = worked_hours($record);
    if ($worked !== '') {
        [$hVal, $mVal] = array_map('intval', explode(':', $worked));
        $totalWorkedMinutes += ($hVal * 60) + $mVal;
    }
}

$pageTitle = $profileEmployee !== null
    ? 'Monthly Attendance - ' . (string) $profileEmployee['employee_name'] . ' (' . $monthLabel . ')'
    : 'Employee Monthly Attendance Print';
$extraHeadHtml = '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';

require_once __DIR__ . '/admin_shell_start.php';
?>
<div class="dashboard-hero panel employee-monthly-no-print">
    <div class="dashboard-title">
        <span class="eyebrow">Employee Monthly Attendance</span>
        <h1>Monthly Attendance Print</h1>
        <p class="muted">
            <?php if ($profileEmployee !== null): ?>
                Printable monthly attendance sheet for <strong><?= h($profileEmployee['employee_name']) ?></strong> (<?= h($profileEmployee['employee_number']) ?>) — <?= h($monthLabel) ?>.
            <?php else: ?>
                Select an employee to view and print their monthly attendance sheet.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($profileEmployee === null): ?>
    <div class="empty">Employee record was not found. <a href="employee_profiles.php">Return to Employee Profiles</a>.</div>
<?php else: ?>
    <?php
        $empParam = urlencode((string) $profileEmployee['employee_number']);
        $monthParam = urlencode($selectedMonth);
    ?>
    <section class="admin-box department-monthly-controls employee-monthly-no-print">
        <form method="get" class="row g-3 align-items-end">
            <input type="hidden" name="employee" value="<?= h($profileEmployee['employee_number']) ?>">
            <div class="col-12 col-md-4">
                <label class="form-label" for="emp_print_month">Select Month</label>
                <input class="form-control" id="emp_print_month" name="month" type="month" value="<?= h($selectedMonth) ?>" required>
            </div>
            <div class="col-6 col-md-2">
                <button class="btn btn-primary w-100" type="submit">View Month</button>
            </div>
            <div class="col-6 col-md-2">
                <button class="btn btn-outline-primary w-100" type="button" onclick="window.print()">Print</button>
            </div>
            <div class="col-12 col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <a class="btn btn-outline-secondary" href="employee_attendance_export.php?employee=<?= h($empParam) ?>&amp;month=<?= h($monthParam) ?>&amp;format=pdf">Monthly PDF</a>
                <a class="btn btn-outline-secondary" href="employee_attendance_export.php?employee=<?= h($empParam) ?>&amp;month=<?= h($monthParam) ?>&amp;format=csv">Monthly CSV</a>
                <a class="btn btn-outline-dark" href="employee_profiles.php?employee=<?= h($empParam) ?>&amp;month=<?= h($monthParam) ?>">Back to Profile</a>
            </div>
        </form>
    </section>

    <section class="employee-monthly-paper" aria-label="Employee monthly attendance print report">
        <header class="department-monthly-header">
            <strong>REPUBLIC OF LIBERIA</strong>
            <h2>Ministry of Youth and Sports</h2>
            <h3>Monthly Employee Attendance Report</h3>
            <p><b>Month:</b> <?= h($monthLabel) ?></p>
        </header>

        <div class="employee-monthly-meta">
            <div><span>Full Name</span><strong><?= h($profileEmployee['employee_name']) ?></strong></div>
            <div><span>Employee ID</span><strong><?= h($profileEmployee['employee_number']) ?></strong></div>
            <div><span>Department</span><strong><?= h($profileEmployee['department_name'] ?: 'Unassigned') ?></strong></div>
            <div><span>Position / Title</span><strong><?= h($profileEmployee['position'] ?: '-') ?></strong></div>
            <div><span>Staff Type</span><strong><?= h($profileEmployee['employee_type'] ?? 'Employee') ?></strong></div>
        </div>

        <div class="department-monthly-summary">
            <div class="department-monthly-stat">
                <span>Days Recorded</span>
                <strong><?= count($monthRows) ?></strong>
            </div>
            <div class="department-monthly-stat">
                <span>Complete</span>
                <strong><?= $completeCount ?></strong>
            </div>
            <div class="department-monthly-stat">
                <span>Incomplete</span>
                <strong><?= $incompleteCount ?></strong>
            </div>
            <div class="department-monthly-stat">
                <span>Late Days</span>
                <strong><?= $lateCount ?></strong>
            </div>
            <div class="department-monthly-stat">
                <span>Hours Worked</span>
                <strong><?= h($formatWorkedMinutes($totalWorkedMinutes)) ?></strong>
            </div>
        </div>

        <div class="department-monthly-table-wrap">
            <table class="department-monthly-table employee-monthly-table">
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Date</th>
                        <th>Day</th>
                        <th>Clock In</th>
                        <th>Clock Out</th>
                        <th>Worked Hours</th>
                        <th>Flags</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $rowIndex = 1; ?>
                    <?php foreach ($monthRows as $record): ?>
                        <?php
                            $recDate = (string) ($record['date'] ?? '');
                            $dayName = $recDate !== '' ? date('D', strtotime($recDate)) : '-';
                            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
                            $flagParts = [];
                            if (!empty($flags['late'])) {
                                $flagParts[] = 'Late ' . (int) ($flags['late_minutes'] ?? 0) . 'm';
                            }
                            if (!empty($flags['early_out'])) {
                                $flagParts[] = 'Early Out ' . (int) ($flags['early_out_minutes'] ?? 0) . 'm';
                            }
                        ?>
                        <tr>
                            <td><?= $rowIndex++ ?></td>
                            <td><?= h($recDate ?: '-') ?></td>
                            <td><?= h($dayName) ?></td>
                            <td><?= h(($record['clock_in'] ?? '') ?: '-') ?></td>
                            <td><?= h(($record['clock_out'] ?? '') ?: '-') ?></td>
                            <td><?= h(worked_hours($record) ?: '-') ?></td>
                            <td><?= h($flagParts !== [] ? implode(' | ', $flagParts) : '-') ?></td>
                            <td><?= h((string) ($record['status'] ?? 'Incomplete')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (count($monthRows) === 0): ?>
                        <tr>
                            <td class="department-monthly-empty" colspan="8">No attendance records found for <?= h($profileEmployee['employee_name']) ?> in <?= h($monthLabel) ?>.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <footer class="department-monthly-footer">
            <span>Generated: <?= h(date('M j, Y H:i')) ?></span>
            <span>Prepared by: ____________________</span>
            <span>Approved by: ____________________</span>
        </footer>
    </section>
<?php endif; ?>
<?php
require_once __DIR__ . '/admin_shell_end.php';

if ($autoPrint && $profileEmployee !== null):
?>
<script>
window.addEventListener('load', () => {
    window.print();
});
</script>
<?php endif; ?>
