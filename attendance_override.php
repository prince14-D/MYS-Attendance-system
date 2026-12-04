<?php
declare(strict_types=1);

$_GET['page'] = 'attendance_override';
require_once __DIR__ . '/admin_bootstrap.php';

$pageTitle = 'Attendance Override';
$extraHeadHtml = '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">';

$preselectedEmployee = normalize_employee_number((string) ($_GET['employee'] ?? ($_POST['employee_number'] ?? '')));
$preselectedMode = strtolower(trim((string) ($_GET['mode'] ?? '')));
if (!in_array($preselectedMode, ['add', 'complete', 'override'], true)) {
    $preselectedMode = 'override';
}

$incompleteScope = ($_GET['incomplete_scope'] ?? 'date') === 'recent' ? 'recent' : 'date';
$incompleteList = $incompleteScope === 'recent'
    ? incomplete_attendance_records(null, $selectedDepartment, 14)
    : incomplete_attendance_records($selectedDate, $selectedDepartment);

$recentOverrides = recent_attendance_overrides(25, $selectedDepartment);

// Map selected-date attendance by employee number for instant JS preview in the override form.
$dayRecordMap = [];
foreach ($records as $record) {
    $empNo = normalize_employee_number((string) ($record['employee_number'] ?? ''));
    if ($empNo !== '') {
        $dayRecordMap[$empNo] = [
            'employee_number' => $empNo,
            'employee_name' => (string) ($record['employee_name'] ?? ''),
            'date' => (string) ($record['date'] ?? $selectedDate),
            'clock_in' => (string) ($record['clock_in'] ?? ''),
            'clock_out' => (string) ($record['clock_out'] ?? ''),
            'status' => (string) ($record['status'] ?? 'Incomplete'),
            'late' => !empty($record['flags']['late']),
            'early_out' => !empty($record['flags']['early_out']),
        ];
    }
}

$preselectedRecord = $preselectedEmployee !== '' ? find_attendance_record($selectedDate, $preselectedEmployee) : null;
$recordedEmployeesCount = count($dayRecordMap);
$missingTodayCount = max(0, count($employees) - $recordedEmployeesCount);

require_once __DIR__ . '/admin_shell_start.php';
?>
<div class="dashboard-hero panel">
    <div class="dashboard-title">
        <span class="eyebrow">Attendance Management</span>
        <h1>Attendance Override</h1>
        <p class="muted">Add missing attendance entries, complete incomplete shifts, or override existing clock-in/clock-out times, statuses, and flags.</p>
    </div>
</div>

<?php if ($registrationResult !== null): ?>
    <div class="alert <?= $registrationResult['ok'] ? 'success' : 'error' ?>">
        <?= h($registrationResult['message']) ?>
    </div>
<?php endif; ?>

<div class="stats-grid" aria-label="Override date summary">
    <div class="stat-card">
        <span>Records on <?= h(date('M j', strtotime($selectedDate))) ?></span>
        <strong><?= count($records) ?></strong>
        <small><?= h($activeFilterLabel) ?></small>
    </div>
    <div class="stat-card">
        <span>Complete Shifts</span>
        <strong><?= $completeRecords ?></strong>
        <small>Both clock-in &amp; clock-out</small>
    </div>
    <div class="stat-card">
        <span>Incomplete Shifts</span>
        <strong><?= $incompleteRecords ?></strong>
        <small>Missing clock-out on <?= h($selectedDate) ?></small>
    </div>
    <div class="stat-card">
        <span>Not Recorded</span>
        <strong><?= $missingTodayCount ?></strong>
        <small>Of <?= count($employees) ?> registered staff</small>
    </div>
</div>

<section class="admin-box mb-3">
    <form method="get" class="row g-2 align-items-end" aria-label="Select date and department for attendance override">
        <div class="col-12 col-md-4 col-lg-3">
            <label class="form-label" for="override_filter_date">Date</label>
            <input class="form-control" id="override_filter_date" name="date" type="date" value="<?= h($selectedDate) ?>" required>
        </div>
        <div class="col-12 col-md-4 col-lg-4">
            <label class="form-label" for="override_filter_department">Department</label>
            <select class="form-select" id="override_filter_department" name="department" <?= $isDepartmentScoped ? 'disabled' : '' ?>>
                <option value="">All Departments</option>
                <?php foreach ($departments as $department): ?>
                    <option value="<?= h($department['department_id']) ?>" <?= $selectedDepartment === $department['department_id'] ? 'selected' : '' ?>>
                        <?= h($department['department_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-4 col-lg-3">
            <label class="form-label" for="override_incomplete_scope">Incomplete Queue</label>
            <select class="form-select" id="override_incomplete_scope" name="incomplete_scope">
                <option value="date" <?= $incompleteScope === 'date' ? 'selected' : '' ?>>Selected Date Only</option>
                <option value="recent" <?= $incompleteScope === 'recent' ? 'selected' : '' ?>>Recent 14 Days</option>
            </select>
        </div>
        <div class="col-12 col-lg-2 d-flex gap-2">
            <button class="btn btn-primary w-100" type="submit">Apply</button>
        </div>
    </form>
</section>

<div class="row g-3 mb-3">
    <div class="col-12">
        <section class="admin-box primary-admin-box" id="overrideEditorCard">
            <div class="toolbar compact-toolbar mb-3">
                <div>
                    <span class="eyebrow">Manual Entry &amp; Override</span>
                    <h2>Add, Complete, or Override Attendance</h2>
                    <p class="muted mb-0">Select any registered employee and date to create a new attendance record, complete an open shift, or override times and status. Existing clock-in photos and GPS coordinates are preserved.</p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-secondary btn-sm" href="attendance_log.php?date=<?= h(urlencode($selectedDate)) ?>&department=<?= h(urlencode($selectedDepartment)) ?>">Back to Attendance Log</a>
                </div>
            </div>

            <form method="post" class="row g-3" id="attendanceOverrideForm">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="override_action">Action Type</label>
                    <select class="form-select" id="override_action" name="admin_action" required>
                        <option value="add_attendance" <?= $preselectedMode === 'add' ? 'selected' : '' ?>>Add New Attendance</option>
                        <option value="complete_attendance" <?= $preselectedMode === 'complete' ? 'selected' : '' ?>>Complete Employee Attendance</option>
                        <option value="override_attendance" <?= $preselectedMode === 'override' ? 'selected' : '' ?>>Override Attendance Record</option>
                    </select>
                    <div class="form-text" id="overrideActionHint">Create or adjust attendance times, status, and flags.</div>
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label" for="override_employee_search">Find Employee</label>
                    <input class="form-control" id="override_employee_search" type="search" placeholder="Type name, number, or department..." autocomplete="off">
                    <div class="form-text">Filters the employee list on the right.</div>
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label" for="override_employee_number">Employee</label>
                    <select class="form-select" id="override_employee_number" name="employee_number" required>
                        <option value="">Select registered employee</option>
                        <?php foreach ($employees as $employee): ?>
                            <?php
                                $empNo = normalize_employee_number((string) ($employee['employee_number'] ?? ''));
                                $empLabel = (string) ($employee['employee_name'] ?? '') . ' (' . $empNo . ') — ' . (string) ($employee['department_name'] ?: 'Unassigned');
                            ?>
                            <option value="<?= h($empNo) ?>" <?= $preselectedEmployee === $empNo ? 'selected' : '' ?>>
                                <?= h($empLabel) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12" id="existingRecordBanner" hidden>
                    <div class="override-existing-banner">
                        <div>
                            <strong id="existingRecordTitle">Existing record found</strong>
                            <div class="small text-muted" id="existingRecordSummary"></div>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="loadExistingRecordBtn">Load Current Times</button>
                    </div>
                </div>

                <div class="col-12 col-md-3">
                    <label class="form-label" for="override_date">Attendance Date</label>
                    <input class="form-control" id="override_date" name="date" type="date" value="<?= h($selectedDate) ?>" required>
                </div>

                <div class="col-6 col-md-3">
                    <label class="form-label" for="override_clock_in">Clock In Time</label>
                    <input class="form-control" id="override_clock_in" name="clock_in" type="time" step="1" value="<?= h((string) ($preselectedRecord['clock_in'] ?? '09:00:00')) ?>">
                </div>

                <div class="col-6 col-md-3">
                    <label class="form-label" for="override_clock_out">Clock Out Time</label>
                    <input class="form-control" id="override_clock_out" name="clock_out" type="time" step="1" value="<?= h((string) ($preselectedRecord['clock_out'] ?? '17:00:00')) ?>">
                </div>

                <div class="col-12 col-md-3">
                    <label class="form-label" for="override_status">Status Override</label>
                    <select class="form-select" id="override_status" name="status_override">
                        <option value="auto">Auto (based on times)</option>
                        <option value="Complete">Force Complete</option>
                        <option value="Incomplete">Force Incomplete</option>
                    </select>
                </div>

                <div class="col-12">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="small fw-semibold text-muted">Quick presets:</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-shift-preset="full">Full Shift (09:00 – 17:00)</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-shift-preset="clockin_only">Clock-In Only (09:00)</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-shift-preset="clockout_end">Set Clock-Out to 17:00</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-shift-preset="clear">Clear Times</button>
                    </div>
                </div>

                <div class="col-12 col-md-6">
                    <label class="form-label" for="override_reason">Override Reason / Note</label>
                    <input class="form-control" id="override_reason" name="reason" type="text" list="overrideReasonSuggestions" maxlength="255" placeholder="Example: Forgot to clock out, Official field assignment, Device issue">
                    <datalist id="overrideReasonSuggestions">
                        <option value="Forgot to clock out">
                        <option value="Forgot to clock in">
                        <option value="Official field assignment">
                        <option value="Device or GPS issue">
                        <option value="Approved schedule adjustment">
                        <option value="Supervisor verified attendance">
                    </datalist>
                </div>

                <div class="col-12 col-md-6 d-flex flex-column justify-content-end gap-1">
                    <div class="form-check">
                        <input class="form-check-input" id="override_waive_late" name="waive_late" type="checkbox" value="1">
                        <label class="form-check-label" for="override_waive_late">Waive / clear Late flag</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" id="override_waive_early_out" name="waive_early_out" type="checkbox" value="1">
                        <label class="form-check-label" for="override_waive_early_out">Waive / clear Early Out flag</label>
                    </div>
                    <div class="form-check" id="allowReplaceWrap">
                        <input class="form-check-input" id="override_allow_replace" name="allow_replace" type="checkbox" value="1">
                        <label class="form-check-label" for="override_allow_replace">Replace existing record if employee already has one for this date</label>
                    </div>
                </div>

                <div class="col-12 d-flex justify-content-end gap-2">
                    <button class="btn btn-primary" type="submit" id="overrideSubmitBtn">Save Attendance Override</button>
                </div>
            </form>
        </section>
    </div>
</div>

<section class="admin-box mb-3">
    <div class="toolbar compact-toolbar mb-3">
        <div>
            <span class="eyebrow">Quick Completion Queue</span>
            <h2>Complete Incomplete Attendance</h2>
            <p class="muted mb-0">
                <?= count($incompleteList) ?> incomplete record<?= count($incompleteList) === 1 ? '' : 's' ?>
                <?= $incompleteScope === 'recent' ? 'across the last 14 days' : 'on ' . h($selectedDate) ?>.
                Set the clock-out time and click <strong>Complete</strong> to finish the shift.
            </p>
        </div>
        <div class="records-filter-item search-item" style="min-width: 240px;">
            <label class="form-label mb-1" for="incompleteSearch">Search Incomplete Queue</label>
            <input class="form-control form-control-sm" id="incompleteSearch" type="search" placeholder="Filter by employee or department">
        </div>
    </div>

    <?php if (count($incompleteList) === 0): ?>
        <div class="empty small-empty">No incomplete attendance records found for this filter.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover table-striped align-middle mb-0">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Department</th>
                        <th>Date</th>
                        <th>Clock In</th>
                        <th>Clock Out</th>
                        <th>Reason / Note</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($incompleteList as $incIndex => $incRecord): ?>
                        <?php
                            $incFormId = 'complete_row_' . $safe_form_id((string) $incRecord['date'] . '_' . (string) $incRecord['employee_number']) . '_' . $incIndex;
                            $incSearch = strtolower(implode(' ', [
                                (string) ($incRecord['employee_number'] ?? ''),
                                (string) ($incRecord['employee_name'] ?? ''),
                                (string) ($incRecord['department_name'] ?? ''),
                                (string) ($incRecord['date'] ?? ''),
                            ]));
                        ?>
                        <tr data-incomplete-row data-incomplete-search="<?= h($incSearch) ?>">
                            <td>
                                <form id="<?= h($incFormId) ?>" method="post" class="inline-form">
                                    <input type="hidden" name="admin_action" value="complete_attendance">
                                    <input type="hidden" name="employee_number" value="<?= h($incRecord['employee_number']) ?>">
                                    <input type="hidden" name="date" value="<?= h($incRecord['date']) ?>">
                                </form>
                                <strong><?= h($incRecord['employee_name'] ?: $incRecord['employee_number']) ?></strong><br>
                                <small class="text-muted"><?= h($incRecord['employee_number']) ?></small>
                            </td>
                            <td><?= h($incRecord['department_name'] ?: 'Unassigned') ?></td>
                            <td><?= h($incRecord['date']) ?></td>
                            <td>
                                <input class="form-control form-control-sm" form="<?= h($incFormId) ?>" name="clock_in" type="time" step="1" value="<?= h($incRecord['clock_in'] ?: '09:00:00') ?>" required>
                            </td>
                            <td>
                                <input class="form-control form-control-sm" form="<?= h($incFormId) ?>" name="clock_out" type="time" step="1" value="<?= h($incRecord['clock_out'] ?: SHIFT_END_TIME) ?>" required>
                            </td>
                            <td>
                                <input class="form-control form-control-sm" form="<?= h($incFormId) ?>" name="reason" type="text" placeholder="Forgot to clock out" value="Shift completed by admin">
                            </td>
                            <td class="action-cell">
                                <button form="<?= h($incFormId) ?>" class="btn btn-sm btn-success" type="submit">Complete</button>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-load-override="<?= h(json_encode([
                                    'employee_number' => $incRecord['employee_number'],
                                    'date' => $incRecord['date'],
                                    'clock_in' => $incRecord['clock_in'],
                                    'clock_out' => $incRecord['clock_out'] ?: SHIFT_END_TIME,
                                    'status' => 'Complete',
                                    'action' => 'complete_attendance',
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>">Edit</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="admin-box mb-3">
    <div class="toolbar compact-toolbar mb-3">
        <div>
            <span class="eyebrow">Selected Date Records</span>
            <h2>Override Existing Attendance (<?= h($selectedDate) ?>)</h2>
            <p class="muted mb-0"><?= count($records) ?> attendance record<?= count($records) === 1 ? '' : 's' ?> available to override for this date.</p>
        </div>
        <div class="records-filter-item search-item" style="min-width: 240px;">
            <label class="form-label mb-1" for="overrideTableSearch">Search Date Records</label>
            <input class="form-control form-control-sm" id="overrideTableSearch" type="search" placeholder="Search employee, number, department">
        </div>
    </div>

    <?php if (count($records) === 0): ?>
        <div class="empty small-empty">No attendance records exist for <?= h($selectedDate) ?> yet. Use the form above to add one.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover table-striped align-middle mb-0">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Department</th>
                        <th>Clock In</th>
                        <th>Clock Out</th>
                        <th>Worked</th>
                        <th>Flags</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($records as $record): ?>
                        <?php
                            $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];
                            $flagLabels = [];
                            if (!empty($flags['late'])) {
                                $flagLabels[] = 'Late ' . (int) ($flags['late_minutes'] ?? 0) . 'm';
                            }
                            if (!empty($flags['early_out'])) {
                                $flagLabels[] = 'Early Out ' . (int) ($flags['early_out_minutes'] ?? 0) . 'm';
                            }
                            $rowHaystack = strtolower(implode(' ', [
                                (string) ($record['employee_number'] ?? ''),
                                (string) ($record['employee_name'] ?? ''),
                                (string) ($record['department_name'] ?? ''),
                                (string) ($record['status'] ?? ''),
                            ]));
                        ?>
                        <tr data-override-row data-override-search="<?= h($rowHaystack) ?>">
                            <td>
                                <strong><?= h($record['employee_name'] ?: $record['employee_number']) ?></strong><br>
                                <small class="text-muted"><?= h($record['employee_number']) ?></small>
                            </td>
                            <td><?= h($record['department_name'] ?: 'Unassigned') ?></td>
                            <td><?= h($record['clock_in'] ?: '-') ?></td>
                            <td><?= h($record['clock_out'] ?: '-') ?></td>
                            <td><?= h(worked_hours($record) ?: '-') ?></td>
                            <td>
                                <?php if ($flagLabels === []): ?>
                                    -
                                <?php else: ?>
                                    <span class="flag-badge"><?= h(implode(' | ', $flagLabels)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= ($record['status'] ?? '') === 'Complete' ? 'complete' : 'incomplete' ?>">
                                    <?= h((string) ($record['status'] ?? 'Incomplete')) ?>
                                </span>
                            </td>
                            <td class="action-cell">
                                <button type="button" class="btn btn-sm btn-outline-primary" data-load-override="<?= h(json_encode([
                                    'employee_number' => $record['employee_number'],
                                    'date' => $record['date'],
                                    'clock_in' => $record['clock_in'],
                                    'clock_out' => $record['clock_out'],
                                    'status' => $record['status'],
                                    'action' => 'override_attendance',
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>">Override</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="admin-box">
    <div class="section-heading">
        <div>
            <span class="eyebrow">Audit Trail</span>
            <h2>Recent Attendance Overrides</h2>
        </div>
        <p class="muted">Tracks manual additions, completions, and overrides.</p>
    </div>

    <?php if (count($recentOverrides) === 0): ?>
        <div class="empty small-empty">No attendance overrides have been recorded yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Employee</th>
                        <th>Attendance Date</th>
                        <th>Action</th>
                        <th>Previous</th>
                        <th>Updated</th>
                        <th>Reason</th>
                        <th>By</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentOverrides as $entry): ?>
                        <tr>
                            <td><small><?= h(date('M j, Y H:i', strtotime($entry['created_at'] ?: 'now'))) ?></small></td>
                            <td>
                                <strong><?= h($entry['employee_name']) ?></strong><br>
                                <small class="text-muted"><?= h($entry['employee_number']) ?></small>
                            </td>
                            <td><?= h($entry['attendance_date']) ?></td>
                            <td><span class="badge text-bg-secondary"><?= h(ucfirst($entry['action_type'])) ?></span></td>
                            <td>
                                <small class="text-muted">
                                    <?php if ($entry['previous_status'] === ''): ?>
                                        None
                                    <?php else: ?>
                                        <?= h(($entry['previous_clock_in'] ?: '-') . ' / ' . ($entry['previous_clock_out'] ?: '-')) ?>
                                        (<?= h($entry['previous_status']) ?>)
                                    <?php endif; ?>
                                </small>
                            </td>
                            <td>
                                <strong><?= h(($entry['new_clock_in'] ?: '-') . ' / ' . ($entry['new_clock_out'] ?: '-')) ?></strong>
                                <span class="badge <?= $entry['new_status'] === 'Complete' ? 'complete' : 'incomplete' ?>"><?= h($entry['new_status']) ?></span>
                                <?php if ($entry['waived_flags']): ?>
                                    <small class="text-muted d-block">Flags waived</small>
                                <?php endif; ?>
                            </td>
                            <td><?= h($entry['reason'] !== '' ? $entry['reason'] : '-') ?></td>
                            <td><?= h($entry['overridden_by'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<script>
(() => {
    const selectedDate = <?= json_encode($selectedDate, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const dayRecords = <?= json_encode($dayRecordMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    const actionSelect = document.getElementById('override_action');
    const actionHint = document.getElementById('overrideActionHint');
    const submitBtn = document.getElementById('overrideSubmitBtn');
    const allowReplaceWrap = document.getElementById('allowReplaceWrap');
    const employeeSearch = document.getElementById('override_employee_search');
    const employeeSelect = document.getElementById('override_employee_number');
    const dateInput = document.getElementById('override_date');
    const clockInInput = document.getElementById('override_clock_in');
    const clockOutInput = document.getElementById('override_clock_out');
    const statusSelect = document.getElementById('override_status');
    const existingBanner = document.getElementById('existingRecordBanner');
    const existingTitle = document.getElementById('existingRecordTitle');
    const existingSummary = document.getElementById('existingRecordSummary');
    const loadExistingBtn = document.getElementById('loadExistingRecordBtn');

    const allOptions = employeeSelect ? Array.from(employeeSelect.options).map((opt) => ({
        value: opt.value,
        text: opt.text,
    })) : [];

    function updateActionUi() {
        const mode = actionSelect?.value || 'override_attendance';
        if (allowReplaceWrap) {
            allowReplaceWrap.hidden = mode !== 'add_attendance';
        }
        if (mode === 'add_attendance') {
            if (actionHint) actionHint.textContent = 'Add a new attendance record for an employee who did not clock in.';
            if (submitBtn) submitBtn.textContent = 'Add Attendance Record';
        } else if (mode === 'complete_attendance') {
            if (actionHint) actionHint.textContent = 'Complete an employee shift by setting the clock-out time (marks status Complete).';
            if (submitBtn) submitBtn.textContent = 'Complete Employee Attendance';
        } else {
            if (actionHint) actionHint.textContent = 'Override clock-in/clock-out times, status, and late/early-out flags.';
            if (submitBtn) submitBtn.textContent = 'Save Attendance Override';
        }
    }

    function updateExistingBanner() {
        if (!existingBanner || !employeeSelect || !dateInput) return;
        const empNo = employeeSelect.value;
        const dateVal = dateInput.value;
        const record = dateVal === selectedDate && empNo ? dayRecords[empNo] : null;

        if (!record) {
            existingBanner.hidden = true;
            return;
        }

        existingTitle.textContent = `Existing record for ${record.employee_name || empNo} on ${record.date}`;
        existingSummary.textContent = `Clock In: ${record.clock_in || '-'} | Clock Out: ${record.clock_out || '-'} | Status: ${record.status}`;
        existingBanner.hidden = false;
    }

    employeeSearch?.addEventListener('input', () => {
        const query = employeeSearch.value.trim().toLowerCase();
        const currentValue = employeeSelect.value;
        employeeSelect.innerHTML = '';

        allOptions.forEach((item, index) => {
            if (index === 0 || query === '' || item.text.toLowerCase().includes(query) || item.value.toLowerCase().includes(query)) {
                const option = document.createElement('option');
                option.value = item.value;
                option.textContent = item.text;
                if (item.value === currentValue) {
                    option.selected = true;
                }
                employeeSelect.appendChild(option);
            }
        });
    });

    loadExistingBtn?.addEventListener('click', () => {
        const empNo = employeeSelect?.value || '';
        const record = dayRecords[empNo];
        if (!record) return;
        if (clockInInput) clockInInput.value = record.clock_in || '';
        if (clockOutInput) clockOutInput.value = record.clock_out || '17:00:00';
        if (actionSelect) actionSelect.value = record.status === 'Incomplete' ? 'complete_attendance' : 'override_attendance';
        updateActionUi();
    });

    document.querySelectorAll('[data-shift-preset]').forEach((button) => {
        button.addEventListener('click', () => {
            const preset = button.dataset.shiftPreset;
            if (preset === 'full') {
                if (clockInInput) clockInInput.value = '09:00:00';
                if (clockOutInput) clockOutInput.value = '17:00:00';
            } else if (preset === 'clockin_only') {
                if (clockInInput) clockInInput.value = '09:00:00';
                if (clockOutInput) clockOutInput.value = '';
            } else if (preset === 'clockout_end') {
                if (clockOutInput) clockOutInput.value = '17:00:00';
            } else if (preset === 'clear') {
                if (clockInInput) clockInInput.value = '';
                if (clockOutInput) clockOutInput.value = '';
            }
        });
    });

    document.querySelectorAll('[data-load-override]').forEach((button) => {
        button.addEventListener('click', () => {
            try {
                const payload = JSON.parse(button.dataset.loadOverride || '{}');
                if (employeeSearch) {
                    employeeSearch.value = '';
                    employeeSearch.dispatchEvent(new Event('input'));
                }
                if (employeeSelect && payload.employee_number) employeeSelect.value = payload.employee_number;
                if (dateInput && payload.date) dateInput.value = payload.date;
                if (clockInInput) clockInInput.value = payload.clock_in || '';
                if (clockOutInput) clockOutInput.value = payload.clock_out || '';
                if (statusSelect) statusSelect.value = 'auto';
                if (actionSelect && payload.action) actionSelect.value = payload.action;
                updateActionUi();
                updateExistingBanner();
                document.getElementById('overrideEditorCard')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            } catch (_) {}
        });
    });

    function wireTableFilter(inputId, rowSelector, attrName) {
        const input = document.getElementById(inputId);
        const rows = Array.from(document.querySelectorAll(rowSelector));
        if (!input || rows.length === 0) return;
        input.addEventListener('input', () => {
            const term = input.value.trim().toLowerCase();
            rows.forEach((row) => {
                const hay = String(row.getAttribute(attrName) || '');
                row.hidden = term !== '' && !hay.includes(term);
            });
        });
    }

    wireTableFilter('incompleteSearch', '[data-incomplete-row]', 'data-incomplete-search');
    wireTableFilter('overrideTableSearch', '[data-override-row]', 'data-override-search');

    actionSelect?.addEventListener('change', updateActionUi);
    employeeSelect?.addEventListener('change', updateExistingBanner);
    dateInput?.addEventListener('change', updateExistingBanner);
    updateActionUi();
    updateExistingBanner();
})();
</script>
<?php
require_once __DIR__ . '/admin_shell_end.php';
