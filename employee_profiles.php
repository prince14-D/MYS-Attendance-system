<?php
declare(strict_types=1);

$_GET['page'] = 'employee_profiles';
require_once __DIR__ . '/admin_bootstrap.php';

$pageTitle = 'Employee Profiles';
$extraHeadHtml = '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
require_once __DIR__ . '/admin_shell_start.php';

$requestedEmployeeNumber = normalize_employee_number((string) ($_GET['employee'] ?? ''));
$profileEmployee = $requestedEmployeeNumber !== '' ? find_employee($requestedEmployeeNumber) : ($employees[0] ?? null);
$profileDocuments = $profileEmployee !== null ? employee_documents_for((string) $profileEmployee['employee_number']) : [];
$profileRecords = $profileEmployee !== null ? attendance_for_employee((string) $profileEmployee['employee_number']) : [];
$completedCount = count(array_filter($profileRecords, static fn (array $record): bool => ($record['status'] ?? '') === 'Complete'));
$incompleteCount = count($profileRecords) - $completedCount;
$latestPhoto = '';
foreach ($profileRecords as $record) {
    if (($record['clock_in_photo'] ?? '') !== '') {
        $latestPhoto = (string) $record['clock_in_photo'];
        break;
    }
}
$requestedProfileMonth = trim((string) ($_GET['month'] ?? ''));
if (preg_match('/^\d{4}-\d{2}$/', $requestedProfileMonth) === 1) {
    $profileMonth = $requestedProfileMonth;
} elseif (isset($profileRecords[0]['date']) && preg_match('/^\d{4}-\d{2}/', (string) $profileRecords[0]['date'])) {
    $profileMonth = substr((string) $profileRecords[0]['date'], 0, 7);
} else {
    $profileMonth = $selectedMonth;
}
$historyScope = ($_GET['scope'] ?? '') === 'month' ? 'month' : 'all';
$displayedProfileRecords = $historyScope === 'month'
    ? array_values(array_filter($profileRecords, static fn (array $record): bool => str_starts_with((string) ($record['date'] ?? ''), $profileMonth . '-')))
    : array_slice($profileRecords, 0, 20);
$profileMonthLabel = date('F Y', strtotime($profileMonth . '-01'));
$canOverrideAttendance = in_array(current_user_role(), ['admin', 'hr', 'supervisor'], true);
?>
<div class="dashboard-hero panel">
    <div class="dashboard-title">
        <span class="eyebrow">Human Resource</span>
        <h1>Employee Profiles</h1>
        <p class="muted">Update staff details and employee numbers safely without altering attendance history, manage documents, and complete or override employee attendance.</p>
    </div>
</div>

<?php if ($registrationResult !== null): ?>
    <div class="alert <?= $registrationResult['ok'] ? 'success' : 'error' ?>">
        <?= h($registrationResult['message']) ?>
    </div>
<?php endif; ?>

<div class="employee-profiles-layout">
    <aside class="admin-box employee-profile-directory">
        <label class="form-label" for="profileSearch">Find employee</label>
        <input class="form-control mb-3" id="profileSearch" type="search" placeholder="Name, number, or department">
        <div class="profile-directory-list">
            <?php foreach ($employees as $employee): ?>
                <?php
                    $dirSearch = strtolower(implode(' ', [
                        (string) ($employee['employee_name'] ?? ''),
                        (string) ($employee['employee_number'] ?? ''),
                        (string) ($employee['department_name'] ?? ''),
                        (string) ($employee['position'] ?? ''),
                    ]));
                ?>
                <a class="profile-directory-item <?= $profileEmployee !== null && $employee['employee_number'] === $profileEmployee['employee_number'] ? 'active' : '' ?>"
                   data-profile-search="<?= h($dirSearch) ?>"
                   href="employee_profiles.php?employee=<?= h(urlencode($employee['employee_number'])) ?>">
                    <strong><?= h($employee['employee_name']) ?></strong>
                    <small><?= h($employee['employee_number']) ?> · <?= h($employee['department_name'] ?: 'Unassigned') ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </aside>

    <section>
        <?php if ($profileEmployee === null): ?>
            <div class="empty">No employees have been registered yet.</div>
        <?php else: ?>
            <section class="admin-box employee-profile-card">
                <div class="employee-profile-heading">
                    <div class="employee-profile-avatar">
                        <?php if ($latestPhoto !== ''): ?>
                            <img src="<?= h($latestPhoto) ?>" alt="Latest clock-in photo">
                        <?php else: ?>
                            <span><?= h(strtoupper(substr($profileEmployee['employee_name'], 0, 1))) ?></span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <span class="eyebrow">Employee Profile</span>
                        <h2><?= h($profileEmployee['employee_name']) ?></h2>
                        <p class="muted mb-0">
                            <?= h($profileEmployee['position'] ?: 'Position not recorded') ?>
                            · <?= h($profileEmployee['employee_type'] ?? 'Employee') ?>
                        </p>
                    </div>
                </div>

                <dl class="employee-profile-details">
                    <div>
                        <dt>Employee ID</dt>
                        <dd><?= h($profileEmployee['employee_number']) ?></dd>
                    </div>
                    <div>
                        <dt>Department</dt>
                        <dd><?= h($profileEmployee['department_name'] ?: 'Unassigned') ?></dd>
                    </div>
                    <div>
                        <dt>Staff Type</dt>
                        <dd><?= h($profileEmployee['employee_type'] ?? 'Employee') ?></dd>
                    </div>
                    <div>
                        <dt>Attendance</dt>
                        <dd><?= $completedCount ?> complete / <?= count($profileRecords) ?> total<?= $incompleteCount > 0 ? ' (' . $incompleteCount . ' incomplete)' : '' ?></dd>
                    </div>
                </dl>

                <div class="employee-profile-actions">
                    <form method="get" action="employee_profiles.php" class="row g-2 align-items-end mb-3">
                        <input type="hidden" name="employee" value="<?= h($profileEmployee['employee_number']) ?>">
                        <input type="hidden" name="scope" value="month">
                        <div class="col-12 col-sm-6 col-md-4">
                            <label class="form-label mb-1" for="profileMonthlyPicker">Monthly Attendance Print / Export</label>
                            <input class="form-control form-control-sm" id="profileMonthlyPicker" name="month" type="month" value="<?= h($profileMonth) ?>" required>
                        </div>
                        <div class="col-12 col-sm-6 col-md-8 d-flex flex-wrap gap-2">
                            <a class="btn btn-sm btn-primary" id="profilePrintMonthBtn" target="_blank" rel="noopener"
                               href="employee_monthly_print.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>&amp;print=1">Print Monthly Attendance</a>
                            <a class="btn btn-sm btn-outline-primary" id="profilePreviewMonthBtn"
                               href="employee_monthly_print.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>">Preview Sheet</a>
                            <a class="btn btn-sm btn-outline-secondary" id="profilePdfMonthBtn"
                               href="employee_attendance_export.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>&amp;format=pdf">Monthly PDF</a>
                            <a class="btn btn-sm btn-outline-secondary" id="profileCsvMonthBtn"
                               href="employee_attendance_export.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>&amp;format=csv">Monthly CSV</a>
                            <button class="btn btn-sm btn-outline-dark" type="submit">Filter History</button>
                        </div>
                    </form>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if (in_array(current_user_role(), ['admin', 'hr'], true)): ?>
                            <a class="btn btn-sm btn-outline-primary" href="employee_attendance_export.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;format=csv">All-Time CSV</a>
                            <a class="btn btn-sm btn-outline-secondary" href="employee_attendance_export.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;format=pdf">All-Time PDF</a>
                        <?php endif; ?>
                        <?php if ($canOverrideAttendance): ?>
                            <a class="btn btn-sm btn-outline-primary" href="attendance_override.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;date=<?= h(urlencode($selectedDate)) ?>&amp;mode=override">Override Attendance</a>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <section class="admin-box employee-profile-card" id="updateProfileCard">
                <div class="section-heading">
                    <div>
                        <span class="eyebrow">Profile Details</span>
                        <h2>Update Employee Profile</h2>
                    </div>
                    <p class="muted">Changing the employee number keeps all attendance history completely unchanged.</p>
                </div>

                <form method="post" action="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>" class="row g-3">
                    <input type="hidden" name="admin_action" value="update_employee_profile">
                    <input type="hidden" name="original_employee_number" value="<?= h($profileEmployee['employee_number']) ?>">

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="profile_employee_number">Register / Employee Number</label>
                        <input class="form-control" id="profile_employee_number" name="employee_number" value="<?= h($profileEmployee['employee_number']) ?>" required>
                        <div class="form-text">Updating this number safely keeps every existing attendance record unchanged (same dates, times, statuses, photos, and flags).</div>
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="profile_employee_name">Full Name</label>
                        <input class="form-control" id="profile_employee_name" name="employee_name" value="<?= h($profileEmployee['employee_name']) ?>" required>
                    </div>

                    <div class="col-12 col-md-4">
                        <label class="form-label" for="profile_position">Position / Title</label>
                        <input class="form-control" id="profile_position" name="position" value="<?= h($profileEmployee['position'] ?? '') ?>">
                    </div>

                    <div class="col-12 col-md-4">
                        <label class="form-label" for="profile_employee_type">Employee Type</label>
                        <select class="form-select" id="profile_employee_type" name="employee_type">
                            <?php foreach (['Employee', 'Contractor', 'Volunteer'] as $typeOpt): ?>
                                <option value="<?= h($typeOpt) ?>" <?= ($profileEmployee['employee_type'] ?? 'Employee') === $typeOpt ? 'selected' : '' ?>><?= h($typeOpt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12 col-md-4">
                        <label class="form-label" for="profile_department">Department</label>
                        <select class="form-select" id="profile_department" name="department_id">
                            <option value="">Unassigned</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?= h($department['department_id']) ?>" <?= ($profileEmployee['department_id'] ?? '') === $department['department_id'] ? 'selected' : '' ?>>
                                    <?= h($department['department_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <small class="text-muted">Registered: <?= h(date('M j, Y', strtotime($profileEmployee['registered_at'] ?? 'now'))) ?></small>
                        <button class="btn btn-primary" type="submit">Save Profile Changes</button>
                    </div>
                </form>
            </section>

            <section class="admin-box employee-history-card">
                <div class="section-heading">
                    <div>
                        <span class="eyebrow">Attendance History</span>
                        <h2><?= $historyScope === 'month' ? 'Attendance for ' . h($profileMonthLabel) : 'Recent Attendance' ?></h2>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <p class="muted mb-0">
                            <?php if ($historyScope === 'month'): ?>
                                Showing <?= count($displayedProfileRecords) ?> record<?= count($displayedProfileRecords) === 1 ? '' : 's' ?> for <?= h($profileMonthLabel) ?>.
                            <?php else: ?>
                                Showing latest <?= count($displayedProfileRecords) ?> of <?= count($profileRecords) ?> records.
                            <?php endif; ?>
                        </p>
                        <?php if ($historyScope === 'month'): ?>
                            <a class="btn btn-sm btn-outline-secondary" href="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>">Show Recent All-Time</a>
                        <?php else: ?>
                            <a class="btn btn-sm btn-outline-secondary" href="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&amp;month=<?= h(urlencode($profileMonth)) ?>&amp;scope=month">Filter to <?= h($profileMonthLabel) ?></a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($canOverrideAttendance): ?>
                    <details class="employee-profile-edit mb-3" style="border-top: 0; margin-top: 0; padding-top: 0;">
                        <summary>+ Add, Complete, or Override Attendance for <?= h($profileEmployee['employee_name']) ?></summary>
                        <form method="post" action="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>" class="row g-2 mt-2 align-items-end">
                            <input type="hidden" name="employee_number" value="<?= h($profileEmployee['employee_number']) ?>">
                            <div class="col-12 col-md-3">
                                <label class="form-label" for="profile_att_action">Action</label>
                                <select class="form-select form-select-sm" id="profile_att_action" name="admin_action">
                                    <option value="add_attendance">Add Attendance</option>
                                    <option value="complete_attendance">Complete Attendance</option>
                                    <option value="override_attendance" selected>Override Attendance</option>
                                </select>
                            </div>
                            <div class="col-12 col-md-2">
                                <label class="form-label" for="profile_att_date">Date</label>
                                <input class="form-control form-control-sm" id="profile_att_date" name="date" type="date" value="<?= h(date('Y-m-d')) ?>" required>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="profile_att_in">Clock In</label>
                                <input class="form-control form-control-sm" id="profile_att_in" name="clock_in" type="time" step="1" value="09:00:00">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="profile_att_out">Clock Out</label>
                                <input class="form-control form-control-sm" id="profile_att_out" name="clock_out" type="time" step="1" value="17:00:00">
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label" for="profile_att_reason">Reason / Note</label>
                                <input class="form-control form-control-sm" id="profile_att_reason" name="reason" type="text" placeholder="Optional override note">
                            </div>
                            <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2 mt-1">
                                <div class="d-flex flex-wrap gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" id="profile_att_waive_late" name="waive_late" type="checkbox" value="1">
                                        <label class="form-check-label small" for="profile_att_waive_late">Waive Late</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" id="profile_att_waive_early" name="waive_early_out" type="checkbox" value="1">
                                        <label class="form-check-label small" for="profile_att_waive_early">Waive Early Out</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" id="profile_att_replace" name="allow_replace" type="checkbox" value="1" checked>
                                        <label class="form-check-label small" for="profile_att_replace">Replace if date exists</label>
                                    </div>
                                </div>
                                <button class="btn btn-sm btn-primary" type="submit">Save Attendance</button>
                            </div>
                        </form>
                    </details>
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Clock In</th>
                                <th>Clock Out</th>
                                <th>Worked</th>
                                <th>Status</th>
                                <?php if ($canOverrideAttendance): ?>
                                    <th>Actions</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($displayedProfileRecords as $record): ?>
                                <tr>
                                    <td><?= h($record['date'] ?? '-') ?></td>
                                    <td><?= h($record['clock_in'] ?: '-') ?></td>
                                    <td><?= h($record['clock_out'] ?: '-') ?></td>
                                    <td><?= h(worked_hours($record) ?: '-') ?></td>
                                    <td>
                                        <span class="badge <?= ($record['status'] ?? '') === 'Complete' ? 'complete' : 'incomplete' ?>">
                                            <?= h($record['status'] ?? 'Incomplete') ?>
                                        </span>
                                    </td>
                                    <?php if ($canOverrideAttendance): ?>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php if (($record['status'] ?? '') !== 'Complete'): ?>
                                                    <form method="post" action="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>" class="inline-form">
                                                        <input type="hidden" name="admin_action" value="complete_attendance">
                                                        <input type="hidden" name="employee_number" value="<?= h($profileEmployee['employee_number']) ?>">
                                                        <input type="hidden" name="date" value="<?= h((string) ($record['date'] ?? '')) ?>">
                                                        <input type="hidden" name="clock_in" value="<?= h((string) (($record['clock_in'] ?? '') ?: '09:00:00')) ?>">
                                                        <input type="hidden" name="clock_out" value="<?= h((string) (($record['clock_out'] ?? '') ?: SHIFT_END_TIME)) ?>">
                                                        <input type="hidden" name="reason" value="Completed from Employee Profile">
                                                        <button class="btn btn-sm btn-success" type="submit">Complete</button>
                                                    </form>
                                                <?php endif; ?>
                                                <a class="btn btn-sm btn-outline-primary" href="attendance_override.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>&date=<?= h(urlencode((string) ($record['date'] ?? ''))) ?>&mode=override">Override</a>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (count($displayedProfileRecords) === 0): ?>
                                <tr>
                                    <td class="text-center text-muted py-4" colspan="<?= $canOverrideAttendance ? '6' : '5' ?>">
                                        <?= $historyScope === 'month' ? 'No attendance records found for ' . h($profileMonthLabel) . '.' : 'No attendance records yet.' ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="admin-box employee-document-card">
                <div class="section-heading">
                    <div>
                        <span class="eyebrow">Document Vault</span>
                        <h2>Employee Documents</h2>
                    </div>
                    <p class="muted">PDF, image, Word, and Excel files up to 10 MB.</p>
                </div>
                <form method="post" action="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
                    <input type="hidden" name="admin_action" value="upload_employee_document">
                    <input type="hidden" name="employee_number" value="<?= h($profileEmployee['employee_number']) ?>">
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="document_label">Document title</label>
                        <input class="form-control" id="document_label" name="document_label" placeholder="Example: Employment letter">
                    </div>
                    <div class="col-12 col-md-5">
                        <label class="form-label" for="employee_document">Choose file</label>
                        <input class="form-control" id="employee_document" name="employee_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx" required>
                    </div>
                    <div class="col-12 col-md-3">
                        <button class="btn btn-primary w-100" type="submit">Upload Document</button>
                    </div>
                </form>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Document</th>
                                <th>File</th>
                                <th>Uploaded</th>
                                <th>Size</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($profileDocuments as $document): ?>
                                <tr>
                                    <td><strong><?= h($document['label']) ?></strong></td>
                                    <td><?= h($document['original_name']) ?></td>
                                    <td><?= h(date('M j, Y H:i', strtotime($document['uploaded_at']))) ?></td>
                                    <td><?= h(number_format(((int) $document['size']) / 1024, 1)) ?> KB</td>
                                    <td>
                                        <div class="d-flex gap-2">
                                            <a class="btn btn-sm btn-outline-primary" href="employee_document.php?id=<?= h(urlencode($document['document_id'])) ?>" target="_blank" rel="noopener">View</a>
                                            <form method="post" action="employee_profiles.php?employee=<?= h(urlencode($profileEmployee['employee_number'])) ?>" onsubmit="return confirm('Delete this document permanently?');">
                                                <input type="hidden" name="admin_action" value="delete_employee_document">
                                                <input type="hidden" name="employee_number" value="<?= h($profileEmployee['employee_number']) ?>">
                                                <input type="hidden" name="document_id" value="<?= h($document['document_id']) ?>">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (count($profileDocuments) === 0): ?>
                                <tr>
                                    <td class="text-center text-muted py-4" colspan="5">No documents have been uploaded for this employee.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </section>
</div>

<script>
const profileSearch = document.getElementById('profileSearch');
profileSearch?.addEventListener('input', () => {
    const value = profileSearch.value.trim().toLowerCase();
    document.querySelectorAll('[data-profile-search]').forEach((item) => {
        item.hidden = value !== '' && !item.dataset.profileSearch.includes(value);
    });
});

(() => {
    const picker = document.getElementById('profileMonthlyPicker');
    if (!picker) return;
    const empNumber = <?= json_encode($profileEmployee !== null ? (string) $profileEmployee['employee_number'] : '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const printBtn = document.getElementById('profilePrintMonthBtn');
    const previewBtn = document.getElementById('profilePreviewMonthBtn');
    const pdfBtn = document.getElementById('profilePdfMonthBtn');
    const csvBtn = document.getElementById('profileCsvMonthBtn');

    function syncMonthlyLinks() {
        const month = picker.value || <?= json_encode($profileMonth, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const emp = encodeURIComponent(empNumber);
        const m = encodeURIComponent(month);
        if (printBtn) printBtn.href = `employee_monthly_print.php?employee=${emp}&month=${m}&print=1`;
        if (previewBtn) previewBtn.href = `employee_monthly_print.php?employee=${emp}&month=${m}`;
        if (pdfBtn) pdfBtn.href = `employee_attendance_export.php?employee=${emp}&month=${m}&format=pdf`;
        if (csvBtn) csvBtn.href = `employee_attendance_export.php?employee=${emp}&month=${m}&format=csv`;
    }

    picker.addEventListener('change', syncMonthlyLinks);
    picker.addEventListener('input', syncMonthlyLinks);
})();
</script>
<?php require_once __DIR__ . '/admin_shell_end.php'; ?>
