<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * ---------------------------------------------------------------------
 * MySQL-backed storage layer.
 *
 * All read_*()/write_*()/mutate_*() functions below preserve the exact
 * in-memory array shapes used throughout the app (nested/keyed arrays),
 * but persist to MySQL instead of JSON files. Every write_*() call
 * replaces the full dataset it is given, matching the previous JSON
 * file semantics.
 * ---------------------------------------------------------------------
 */

function attendance_row_to_record(array $row): array
{
    return [
        'employee_number' => (string) $row['employee_number'],
        'employee_name' => (string) $row['employee_name'],
        'position' => (string) $row['position'],
        'department_id' => (string) ($row['department_id'] ?? ''),
        'department_name' => (string) $row['department_name'],
        'date' => (string) $row['attendance_date'],
        'clock_in' => (string) ($row['clock_in'] ?? ''),
        'clock_out' => (string) ($row['clock_out'] ?? ''),
        'clock_in_photo' => (string) $row['clock_in_photo'],
        'clock_in_latitude' => $row['clock_in_latitude'] !== null ? (float) $row['clock_in_latitude'] : null,
        'clock_in_longitude' => $row['clock_in_longitude'] !== null ? (float) $row['clock_in_longitude'] : null,
        'clock_in_accuracy_m' => $row['clock_in_accuracy_m'] !== null ? (float) $row['clock_in_accuracy_m'] : null,
        'status' => (string) $row['status'],
        'flags' => array_filter([
            'late' => (bool) $row['late'] ?: null,
            'late_minutes' => (int) $row['late_minutes'] ?: null,
            'early_out' => (bool) $row['early_out'] ?: null,
            'early_out_minutes' => (int) $row['early_out_minutes'] ?: null,
        ], static fn ($value): bool => $value !== null),
    ];
}

function read_attendance(): array
{
    $rows = db()->query('SELECT * FROM attendance ORDER BY attendance_date, employee_number')->fetchAll();
    $records = [];

    foreach ($rows as $row) {
        $records[(string) $row['attendance_date']][(string) $row['employee_number']] = attendance_row_to_record($row);
    }

    return $records;
}

function write_attendance_record(PDO $pdo, string $date, string $employeeNumber, array $record): void
{
    $flags = is_array($record['flags'] ?? null) ? $record['flags'] : [];

    $stmt = $pdo->prepare(
        'INSERT INTO attendance (employee_number, employee_name, position, department_id, department_name, attendance_date, clock_in, clock_out, clock_in_photo, clock_in_latitude, clock_in_longitude, clock_in_accuracy_m, status, late, late_minutes, early_out, early_out_minutes)
         VALUES (:employee_number, :employee_name, :position, :department_id, :department_name, :attendance_date, :clock_in, :clock_out, :clock_in_photo, :clock_in_latitude, :clock_in_longitude, :clock_in_accuracy_m, :status, :late, :late_minutes, :early_out, :early_out_minutes)
         ON DUPLICATE KEY UPDATE
            employee_name = VALUES(employee_name), position = VALUES(position), department_id = VALUES(department_id),
            department_name = VALUES(department_name), clock_in = VALUES(clock_in), clock_out = VALUES(clock_out),
            clock_in_photo = VALUES(clock_in_photo), clock_in_latitude = VALUES(clock_in_latitude),
            clock_in_longitude = VALUES(clock_in_longitude), clock_in_accuracy_m = VALUES(clock_in_accuracy_m),
            status = VALUES(status), late = VALUES(late), late_minutes = VALUES(late_minutes),
            early_out = VALUES(early_out), early_out_minutes = VALUES(early_out_minutes)'
    );

    $stmt->execute([
        'employee_number' => $employeeNumber,
        'employee_name' => (string) ($record['employee_name'] ?? ''),
        'position' => (string) ($record['position'] ?? ''),
        'department_id' => ($record['department_id'] ?? '') !== '' ? $record['department_id'] : null,
        'department_name' => (string) ($record['department_name'] ?? 'Unassigned'),
        'attendance_date' => $date,
        'clock_in' => ($record['clock_in'] ?? '') !== '' ? $record['clock_in'] : null,
        'clock_out' => ($record['clock_out'] ?? '') !== '' ? $record['clock_out'] : null,
        'clock_in_photo' => (string) ($record['clock_in_photo'] ?? ''),
        'clock_in_latitude' => $record['clock_in_latitude'] ?? null,
        'clock_in_longitude' => $record['clock_in_longitude'] ?? null,
        'clock_in_accuracy_m' => $record['clock_in_accuracy_m'] ?? null,
        'status' => (string) ($record['status'] ?? 'Incomplete'),
        'late' => !empty($flags['late']) ? 1 : 0,
        'late_minutes' => (int) ($flags['late_minutes'] ?? 0),
        'early_out' => !empty($flags['early_out']) ? 1 : 0,
        'early_out_minutes' => (int) ($flags['early_out_minutes'] ?? 0),
    ]);
}

function write_attendance(array $records): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM attendance');

        foreach ($records as $date => $dayRecords) {
            foreach ($dayRecords as $employeeNumber => $record) {
                write_attendance_record($pdo, (string) $date, (string) $employeeNumber, $record);
            }
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function mutate_attendance(callable $mutator): mixed
{
    $pdo = db();
    $pdo->query("SELECT GET_LOCK('mys_attendance_write_lock', 30)")->fetchColumn();

    try {
        $records = read_attendance();
        $result = $mutator($records);
        write_attendance($records);

        return $result;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('mys_attendance_write_lock')")->fetchColumn();
    }
}


function employee_row_to_record(array $row): array
{
    return [
        'employee_number' => (string) $row['employee_number'],
        'employee_name' => (string) $row['employee_name'],
        'position' => (string) $row['position'],
        'employee_type' => in_array(($row['employee_type'] ?? ''), ['Employee', 'Contractor', 'Volunteer'], true) ? $row['employee_type'] : 'Employee',
        'department_id' => (string) ($row['department_id'] ?? ''),
        'department_name' => (string) ($row['department_name'] ?? 'Unassigned'),
        'registered_at' => (string) $row['registered_at'],
        'updated_at' => (string) $row['updated_at'],
    ];
}

function read_employees(): array
{
    $rows = db()->query(
        'SELECT e.*, d.department_name AS department_name
         FROM employees e
         LEFT JOIN departments d ON d.department_id = e.department_id
         ORDER BY e.employee_number'
    )->fetchAll();

    $employees = [];

    foreach ($rows as $row) {
        $row['department_name'] = $row['department_name'] ?? 'Unassigned';
        $employees[(string) $row['employee_number']] = employee_row_to_record($row);
    }

    return $employees;
}

function write_employees(array $employees): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $existingIds = array_column($pdo->query('SELECT employee_number FROM employees')->fetchAll(), 'employee_number');
        $newIds = array_map('strval', array_keys($employees));
        $removedIds = array_diff($existingIds, $newIds);

        if ($removedIds !== []) {
            $placeholders = implode(',', array_fill(0, count($removedIds), '?'));
            $pdo->prepare("DELETE FROM employees WHERE employee_number IN ($placeholders)")->execute(array_values($removedIds));
        }

        $stmt = $pdo->prepare(
            'INSERT INTO employees (employee_number, employee_name, position, employee_type, department_id, registered_at, updated_at)
             VALUES (:employee_number, :employee_name, :position, :employee_type, :department_id, :registered_at, :updated_at)
             ON DUPLICATE KEY UPDATE employee_name = VALUES(employee_name), position = VALUES(position),
                employee_type = VALUES(employee_type), department_id = VALUES(department_id), updated_at = VALUES(updated_at)'
        );

        foreach ($employees as $employeeNumber => $employee) {
            $stmt->execute([
                'employee_number' => (string) $employeeNumber,
                'employee_name' => (string) ($employee['employee_name'] ?? ''),
                'position' => (string) ($employee['position'] ?? ''),
                'employee_type' => in_array(($employee['employee_type'] ?? ''), ['Employee', 'Contractor', 'Volunteer'], true) ? $employee['employee_type'] : 'Employee',
                'department_id' => ($employee['department_id'] ?? '') !== '' ? $employee['department_id'] : null,
                'registered_at' => (string) ($employee['registered_at'] ?? date('Y-m-d H:i:s')),
                'updated_at' => (string) ($employee['updated_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function read_departments(): array
{
    $rows = db()->query('SELECT * FROM departments ORDER BY department_id')->fetchAll();
    $departments = [];

    foreach ($rows as $row) {
        $departments[(string) $row['department_id']] = [
            'department_id' => (string) $row['department_id'],
            'department_name' => (string) $row['department_name'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    return $departments;
}

function write_departments(array $departments): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $existingIds = array_column($pdo->query('SELECT department_id FROM departments')->fetchAll(), 'department_id');
        $newIds = array_map('strval', array_keys($departments));
        $removedIds = array_diff($existingIds, $newIds);

        if ($removedIds !== []) {
            $placeholders = implode(',', array_fill(0, count($removedIds), '?'));
            $pdo->prepare("DELETE FROM departments WHERE department_id IN ($placeholders)")->execute(array_values($removedIds));
        }

        $stmt = $pdo->prepare(
            'INSERT INTO departments (department_id, department_name, created_at, updated_at)
             VALUES (:department_id, :department_name, :created_at, :updated_at)
             ON DUPLICATE KEY UPDATE department_name = VALUES(department_name), updated_at = VALUES(updated_at)'
        );

        foreach ($departments as $departmentId => $department) {
            $stmt->execute([
                'department_id' => (string) $departmentId,
                'department_name' => (string) ($department['department_name'] ?? ''),
                'created_at' => (string) ($department['created_at'] ?? date('Y-m-d H:i:s')),
                'updated_at' => (string) ($department['updated_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function letter_row_to_record(array $row): array
{
    return [
        'letter_id' => (string) $row['letter_id'],
        'employee_number' => (string) $row['employee_number'],
        'employee_name' => (string) $row['employee_name'],
        'position' => (string) $row['position'],
        'department_id' => (string) ($row['department_id'] ?? ''),
        'department_name' => (string) $row['department_name'],
        'letter_type' => (string) $row['letter_type'],
        'subject' => (string) $row['subject'],
        'details' => (string) $row['details'],
        'issued_by' => (string) $row['issued_by'],
        'issued_at' => (string) $row['issued_at'],
        'status' => (string) $row['status'],
        'notes' => (string) $row['notes'],
    ];
}

function read_letters(): array
{
    $rows = db()->query('SELECT * FROM letters ORDER BY issued_at DESC')->fetchAll();

    return array_map('letter_row_to_record', $rows);
}

function write_letters(array $letters): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM letters');

        $stmt = $pdo->prepare(
            'INSERT INTO letters (letter_id, employee_number, employee_name, position, department_id, department_name, letter_type, subject, details, issued_by, issued_at, status, notes)
             VALUES (:letter_id, :employee_number, :employee_name, :position, :department_id, :department_name, :letter_type, :subject, :details, :issued_by, :issued_at, :status, :notes)'
        );

        foreach ($letters as $letter) {
            $stmt->execute([
                'letter_id' => (string) $letter['letter_id'],
                'employee_number' => (string) $letter['employee_number'],
                'employee_name' => (string) ($letter['employee_name'] ?? ''),
                'position' => (string) ($letter['position'] ?? ''),
                'department_id' => ($letter['department_id'] ?? '') !== '' ? $letter['department_id'] : null,
                'department_name' => (string) ($letter['department_name'] ?? 'Unassigned'),
                'letter_type' => (string) $letter['letter_type'],
                'subject' => (string) ($letter['subject'] ?? ''),
                'details' => (string) ($letter['details'] ?? ''),
                'issued_by' => (string) ($letter['issued_by'] ?? ''),
                'issued_at' => (string) ($letter['issued_at'] ?? date('Y-m-d H:i:s')),
                'status' => (string) ($letter['status'] ?? 'Issued'),
                'notes' => (string) ($letter['notes'] ?? ''),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function create_letter(array $input, string $issuedBy): array
{
    $employeeNumber = normalize_employee_number((string) ($input['employee_number'] ?? ''));
    $employee = $employeeNumber !== '' ? find_employee($employeeNumber) : null;
    $letterType = trim((string) ($input['letter_type'] ?? ''));
    $subject = trim((string) ($input['subject'] ?? ''));
    $details = trim((string) ($input['details'] ?? ''));
    $issuer = normalize_person_name((string) ($input['issued_by'] ?? $issuedBy));
    if ($issuer === '') {
        $issuer = normalize_person_name($issuedBy);
    }

    if ($employee === null) {
        return ['ok' => false, 'message' => 'Select a registered employee.'];
    }

    if (!in_array($letterType, ['Warning Letter', 'Transfer Letter'], true)) {
        return ['ok' => false, 'message' => 'Select a valid letter type.'];
    }

    if ($subject === '') {
        $subject = $letterType;
    }

    if ($details === '') {
        $details = 'No additional details were provided.';
    }

    if ($issuer === '') {
        $issuer = current_username();
    }

    $letter = [
        'letter_id' => 'LTR-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)),
        'employee_number' => $employeeNumber,
        'employee_name' => (string) ($employee['employee_name'] ?? ''),
        'position' => (string) ($employee['position'] ?? ''),
        'department_id' => (string) ($employee['department_id'] ?? ''),
        'department_name' => (string) ($employee['department_name'] ?? 'Unassigned'),
        'letter_type' => $letterType,
        'subject' => $subject,
        'details' => $details,
        'issued_by' => $issuer,
        'issued_at' => date('Y-m-d H:i:s'),
        'status' => 'Issued',
        'notes' => trim((string) ($input['notes'] ?? '')),
    ];

    $letters = read_letters();
    $letters[] = $letter;
    write_letters($letters);

    return ['ok' => true, 'message' => $letterType . ' issued successfully.', 'letter' => $letter];
}

function excuse_row_to_record(array $row): array
{
    $supportingDocuments = json_decode((string) ($row['supporting_documents'] ?? '[]'), true);

    return [
        'excuse_id' => (string) $row['excuse_id'],
        'employee_number' => (string) $row['employee_number'],
        'employee_name' => (string) $row['employee_name'],
        'position' => (string) $row['position'],
        'department_id' => (string) ($row['department_id'] ?? ''),
        'department_name' => (string) $row['department_name'],
        'absence_start' => (string) $row['absence_start'],
        'absence_end' => (string) $row['absence_end'],
        'absence_time' => (string) $row['absence_time'],
        'reason' => (string) $row['reason'],
        'other_reason' => (string) $row['other_reason'],
        'supporting_documents' => is_array($supportingDocuments) ? $supportingDocuments : [],
        'supervisor_name' => (string) $row['supervisor_name'],
        'supervisor_decision' => (string) ($row['supervisor_decision'] ?? ''),
        'supervisor_comments' => (string) ($row['supervisor_comments'] ?? ''),
        'hr_reviewed_by' => (string) $row['hr_reviewed_by'],
        'hr_approved' => (string) ($row['hr_approved'] ?? ''),
        'created_at' => (string) $row['created_at'],
        'reviewed_at' => (string) ($row['reviewed_at'] ?? ''),
    ];
}


function read_excuses(): array
{
    $rows = db()->query('SELECT * FROM excuses ORDER BY created_at DESC')->fetchAll();

    return array_map('excuse_row_to_record', $rows);
}

function write_excuses(array $excuses): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM excuses');

        $stmt = $pdo->prepare(
            'INSERT INTO excuses (excuse_id, employee_number, employee_name, position, department_id, department_name, absence_start, absence_end, absence_time, reason, other_reason, supporting_documents, supervisor_name, supervisor_decision, supervisor_comments, hr_reviewed_by, hr_approved, created_at, reviewed_at)
             VALUES (:excuse_id, :employee_number, :employee_name, :position, :department_id, :department_name, :absence_start, :absence_end, :absence_time, :reason, :other_reason, :supporting_documents, :supervisor_name, :supervisor_decision, :supervisor_comments, :hr_reviewed_by, :hr_approved, :created_at, :reviewed_at)'
        );

        foreach ($excuses as $excuse) {
            $stmt->execute([
                'excuse_id' => (string) $excuse['excuse_id'],
                'employee_number' => (string) $excuse['employee_number'],
                'employee_name' => (string) ($excuse['employee_name'] ?? ''),
                'position' => (string) ($excuse['position'] ?? ''),
                'department_id' => ($excuse['department_id'] ?? '') !== '' ? $excuse['department_id'] : null,
                'department_name' => (string) ($excuse['department_name'] ?? ''),
                'absence_start' => (string) $excuse['absence_start'],
                'absence_end' => (string) $excuse['absence_end'],
                'absence_time' => (string) ($excuse['absence_time'] ?? ''),
                'reason' => (string) $excuse['reason'],
                'other_reason' => (string) ($excuse['other_reason'] ?? ''),
                'supporting_documents' => json_encode($excuse['supporting_documents'] ?? []),
                'supervisor_name' => (string) ($excuse['supervisor_name'] ?? ''),
                'supervisor_decision' => ($excuse['supervisor_decision'] ?? '') !== '' ? $excuse['supervisor_decision'] : null,
                'supervisor_comments' => (string) ($excuse['supervisor_comments'] ?? ''),
                'hr_reviewed_by' => (string) ($excuse['hr_reviewed_by'] ?? ''),
                'hr_approved' => ($excuse['hr_approved'] ?? '') !== '' ? $excuse['hr_approved'] : null,
                'created_at' => (string) ($excuse['created_at'] ?? date('Y-m-d H:i:s')),
                'reviewed_at' => ($excuse['reviewed_at'] ?? '') !== '' ? $excuse['reviewed_at'] : null,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function document_dispatch_row_to_record(array $row): array
{
    return [
        'dispatch_id' => (string) $row['dispatch_id'],
        'document_type' => (string) $row['document_type'],
        'subject' => (string) $row['subject'],
        'recipient_name' => (string) $row['recipient_name'],
        'recipient_agency' => (string) $row['recipient_agency'],
        'dispatched_by' => (string) $row['dispatched_by'],
        'dispatched_at' => (string) $row['dispatched_at'],
        'notes' => (string) $row['notes'],
        'original_name' => (string) $row['original_name'],
        'filename' => (string) $row['filename'],
        'mime_type' => (string) $row['mime_type'],
        'size' => (int) $row['size'],
    ];
}

function read_document_dispatches(): array
{
    $rows = db()->query('SELECT * FROM document_dispatches ORDER BY dispatched_at DESC')->fetchAll();

    return array_map('document_dispatch_row_to_record', $rows);
}

function write_document_dispatches(array $dispatches): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM document_dispatches');

        $stmt = $pdo->prepare(
            'INSERT INTO document_dispatches (dispatch_id, document_type, subject, recipient_name, recipient_agency, dispatched_by, dispatched_at, notes, original_name, filename, mime_type, size)
             VALUES (:dispatch_id, :document_type, :subject, :recipient_name, :recipient_agency, :dispatched_by, :dispatched_at, :notes, :original_name, :filename, :mime_type, :size)'
        );

        foreach ($dispatches as $dispatch) {
            $stmt->execute([
                'dispatch_id' => (string) $dispatch['dispatch_id'],
                'document_type' => (string) ($dispatch['document_type'] ?? 'Letter'),
                'subject' => (string) ($dispatch['subject'] ?? ''),
                'recipient_name' => (string) ($dispatch['recipient_name'] ?? ''),
                'recipient_agency' => (string) ($dispatch['recipient_agency'] ?? ''),
                'dispatched_by' => (string) ($dispatch['dispatched_by'] ?? ''),
                'dispatched_at' => (string) ($dispatch['dispatched_at'] ?? date('Y-m-d H:i:s')),
                'notes' => (string) ($dispatch['notes'] ?? ''),
                'original_name' => (string) ($dispatch['original_name'] ?? ''),
                'filename' => (string) ($dispatch['filename'] ?? ''),
                'mime_type' => (string) ($dispatch['mime_type'] ?? ''),
                'size' => (int) ($dispatch['size'] ?? 0),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function find_document_dispatch(string $dispatchId): ?array
{
    foreach (read_document_dispatches() as $dispatch) {
        if (($dispatch['dispatch_id'] ?? '') === $dispatchId) {
            return $dispatch;
        }
    }
    return null;
}

function create_document_dispatch(array $input, array $upload, string $dispatchedBy): array
{
    $documentType = trim((string) ($input['document_type'] ?? ''));
    $subject = trim((string) ($input['subject'] ?? ''));
    $recipientName = normalize_person_name((string) ($input['recipient_name'] ?? ''));
    $recipientAgency = trim((string) ($input['recipient_agency'] ?? ''));
    $dispatchedBy = normalize_person_name((string) ($input['dispatched_by'] ?? $dispatchedBy));
    if ($dispatchedBy === '') {
        $dispatchedBy = normalize_person_name((string) ($input['dispatched_by'] ?? ''));
    }
    $dispatchedAtRaw = trim((string) ($input['dispatched_at'] ?? ''));
    $notes = trim((string) ($input['notes'] ?? ''));

    $allowedTypes = ['Letter', 'Report', 'Memo', 'Certificate', 'Agency Document', 'Other'];
    if (!in_array($documentType, $allowedTypes, true)) {
        return ['ok' => false, 'message' => 'Select a valid document type.'];
    }

    if ($subject === '') {
        return ['ok' => false, 'message' => 'Enter a subject or description of the document.'];
    }

    if ($recipientName === '' && $recipientAgency === '') {
        return ['ok' => false, 'message' => 'Enter who or which agency received the document.'];
    }

    if ($dispatchedBy === '') {
        return ['ok' => false, 'message' => 'Enter who released the document.'];
    }

    $dispatchedAt = date('Y-m-d H:i:s');
    if ($dispatchedAtRaw !== '') {
        $timestamp = strtotime($dispatchedAtRaw);
        if ($timestamp === false) {
            return ['ok' => false, 'message' => 'Enter a valid dispatch date and time.'];
        }
        $dispatchedAt = date('Y-m-d H:i:s', $timestamp);
    }

    $originalName = '';
    $filename = '';
    $mimeType = '';
    $size = 0;

    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
            return ['ok' => false, 'message' => 'Unable to read the uploaded supporting document.'];
        }
        if ((int) ($upload['size'] ?? 0) > 10 * 1024 * 1024) {
            return ['ok' => false, 'message' => 'Supporting document must be 10 MB or smaller.'];
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $upload['tmp_name']);
        $allowedMime = [
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png',
            'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        ];
        if (!isset($allowedMime[$mime])) {
            return ['ok' => false, 'message' => 'Upload a PDF, image, Word, or Excel file for the supporting document.'];
        }

        $storedName = 'DSP-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $allowedMime[$mime];
        if (!move_uploaded_file((string) $upload['tmp_name'], DISPATCH_DOCUMENTS_DIR . '/' . $storedName)) {
            return ['ok' => false, 'message' => 'Unable to save the uploaded supporting document.'];
        }

        $originalName = basename((string) ($upload['name'] ?? 'document'));
        $filename = $storedName;
        $mimeType = $mime;
        $size = (int) $upload['size'];
    }

    $dispatch = [
        'dispatch_id' => 'DSP-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)),
        'document_type' => $documentType,
        'subject' => $subject,
        'recipient_name' => $recipientName,
        'recipient_agency' => $recipientAgency,
        'dispatched_by' => $dispatchedBy,
        'dispatched_at' => $dispatchedAt,
        'notes' => $notes,
        'original_name' => $originalName,
        'filename' => $filename,
        'mime_type' => $mimeType,
        'size' => $size,
    ];

    $dispatches = read_document_dispatches();
    $dispatches[] = $dispatch;
    write_document_dispatches($dispatches);

    return ['ok' => true, 'message' => 'Document dispatch recorded.'];
}

function delete_document_dispatch(string $dispatchId): array
{
    $dispatches = read_document_dispatches();
    $dispatchIndex = null;

    foreach ($dispatches as $index => $dispatch) {
        if (($dispatch['dispatch_id'] ?? '') === $dispatchId) {
            $dispatchIndex = $index;
            break;
        }
    }

    if ($dispatchIndex === null) {
        return ['ok' => false, 'message' => 'Dispatch record was not found.'];
    }

    $filename = basename((string) ($dispatches[$dispatchIndex]['filename'] ?? ''));
    $path = DISPATCH_DOCUMENTS_DIR . '/' . $filename;
    if ($filename !== '' && is_file($path) && !unlink($path)) {
        return ['ok' => false, 'message' => 'Unable to remove the supporting document file.'];
    }

    array_splice($dispatches, $dispatchIndex, 1);
    write_document_dispatches($dispatches);

    return ['ok' => true, 'message' => 'Dispatch record deleted.'];
}


function employee_document_row_to_record(array $row): array
{
    return [
        'document_id' => (string) $row['document_id'],
        'employee_number' => (string) $row['employee_number'],
        'label' => (string) $row['label'],
        'original_name' => (string) $row['original_name'],
        'filename' => (string) $row['filename'],
        'mime_type' => (string) $row['mime_type'],
        'size' => (int) $row['size'],
        'uploaded_at' => (string) $row['uploaded_at'],
    ];
}

function read_employee_documents(): array
{
    $rows = db()->query('SELECT * FROM employee_documents ORDER BY uploaded_at DESC')->fetchAll();

    return array_map('employee_document_row_to_record', $rows);
}

function write_employee_documents(array $documents): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM employee_documents');

        $stmt = $pdo->prepare(
            'INSERT INTO employee_documents (document_id, employee_number, label, original_name, filename, mime_type, size, uploaded_at)
             VALUES (:document_id, :employee_number, :label, :original_name, :filename, :mime_type, :size, :uploaded_at)'
        );

        foreach ($documents as $document) {
            $stmt->execute([
                'document_id' => (string) $document['document_id'],
                'employee_number' => (string) $document['employee_number'],
                'label' => (string) ($document['label'] ?? ''),
                'original_name' => (string) ($document['original_name'] ?? ''),
                'filename' => (string) $document['filename'],
                'mime_type' => (string) ($document['mime_type'] ?? ''),
                'size' => (int) ($document['size'] ?? 0),
                'uploaded_at' => (string) ($document['uploaded_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function employee_documents_for(string $employeeNumber): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $documents = array_values(array_filter(read_employee_documents(), static fn (array $document): bool => ($document['employee_number'] ?? '') === $employeeNumber));
    usort($documents, static fn (array $a, array $b): int => strcmp((string) ($b['uploaded_at'] ?? ''), (string) ($a['uploaded_at'] ?? '')));
    return $documents;
}

function upload_employee_document(string $employeeNumber, array $upload, string $label): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $employee = find_employee($employeeNumber);
    $label = normalize_person_name($label);

    if ($employee === null) {
        return ['ok' => false, 'message' => 'Employee was not found.'];
    }
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
        return ['ok' => false, 'message' => 'Choose a document to upload.'];
    }
    if ((int) ($upload['size'] ?? 0) > 10 * 1024 * 1024) {
        return ['ok' => false, 'message' => 'Documents must be 10 MB or smaller.'];
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $upload['tmp_name']);
    $allowed = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png',
        'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'message' => 'Upload a PDF, image, Word, or Excel file.'];
    }

    $id = 'DOC-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
    $filename = $id . '.' . $allowed[$mime];
    if (!move_uploaded_file((string) $upload['tmp_name'], EMPLOYEE_DOCUMENTS_DIR . '/' . $filename)) {
        return ['ok' => false, 'message' => 'Unable to save the uploaded document.'];
    }
    $documents = read_employee_documents();
    $documents[] = ['document_id' => $id, 'employee_number' => $employeeNumber, 'label' => $label !== '' ? $label : 'Employee document', 'original_name' => basename((string) ($upload['name'] ?? 'document')), 'filename' => $filename, 'mime_type' => $mime, 'size' => (int) $upload['size'], 'uploaded_at' => date('Y-m-d H:i:s')];
    write_employee_documents($documents);
    return ['ok' => true, 'message' => 'Document uploaded successfully.'];
}

function find_employee_document(string $documentId): ?array
{
    foreach (read_employee_documents() as $document) {
        if (($document['document_id'] ?? '') === $documentId) {
            return $document;
        }
    }
    return null;
}

function find_letter(string $letterId): ?array
{
    foreach (read_letters() as $letter) {
        if (($letter['letter_id'] ?? '') === $letterId) {
            return $letter;
        }
    }
    return null;
}

function delete_employee_document(string $documentId, string $employeeNumber): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $documents = read_employee_documents();
    $documentIndex = null;

    foreach ($documents as $index => $document) {
        if (($document['document_id'] ?? '') === $documentId && ($document['employee_number'] ?? '') === $employeeNumber) {
            $documentIndex = $index;
            break;
        }
    }
    if ($documentIndex === null) {
        return ['ok' => false, 'message' => 'Document was not found for this employee.'];
    }

    $filename = basename((string) ($documents[$documentIndex]['filename'] ?? ''));
    $path = EMPLOYEE_DOCUMENTS_DIR . '/' . $filename;
    if ($filename !== '' && is_file($path) && !unlink($path)) {
        return ['ok' => false, 'message' => 'Unable to remove the document file.'];
    }
    array_splice($documents, $documentIndex, 1);
    write_employee_documents($documents);
    return ['ok' => true, 'message' => 'Employee document deleted.'];
}

function excuses_for_month(string $month, string $departmentId = ''): array
{
    $excuses = array_values(array_filter(read_excuses(), static function (array $excuse) use ($month, $departmentId): bool {
        $startDate = (string) ($excuse['absence_start'] ?? '');
        $endDate = (string) ($excuse['absence_end'] ?? $startDate);
        $monthStart = $month . '-01';
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $matchesMonth = $startDate !== '' && $startDate <= $monthEnd && $endDate >= $monthStart;
        $matchesDepartment = $departmentId === '' || (string) ($excuse['department_id'] ?? '') === $departmentId;

        return $matchesMonth && $matchesDepartment;
    }));

    usort($excuses, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

    return $excuses;
}

function create_excuse(array $input): array
{
    $employeeNumber = normalize_employee_number((string) ($input['employee_number'] ?? ''));
    $employee = $employeeNumber !== '' ? find_employee($employeeNumber) : null;
    $absenceStart = trim((string) ($input['absence_start'] ?? ''));
    $absenceEnd = trim((string) ($input['absence_end'] ?? ''));
    $reason = trim((string) ($input['reason'] ?? ''));
    $otherReason = normalize_person_name((string) ($input['other_reason'] ?? ''));

    if ($employee === null) {
        return ['ok' => false, 'message' => 'Select a registered employee.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $absenceStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $absenceEnd) || $absenceEnd < $absenceStart) {
        return ['ok' => false, 'message' => 'Enter a valid absence start and end date.'];
    }

    $allowedReasons = ['Medical Appointment', 'Illness', 'Family Emergency', 'Official Assignment', 'Other'];
    if (!in_array($reason, $allowedReasons, true)) {
        return ['ok' => false, 'message' => 'Choose a valid excuse reason.'];
    }

    if ($reason === 'Other' && $otherReason === '') {
        return ['ok' => false, 'message' => 'Specify the other excuse reason.'];
    }

    $id = 'EXC-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
    $excuse = [
        'excuse_id' => $id,
        'employee_number' => $employeeNumber,
        'employee_name' => (string) ($employee['employee_name'] ?? ''),
        'position' => (string) ($employee['position'] ?? ''),
        'department_id' => (string) ($employee['department_id'] ?? ''),
        'department_name' => (string) ($employee['department_name'] ?? ''),
        'absence_start' => $absenceStart,
        'absence_end' => $absenceEnd,
        'absence_time' => trim((string) ($input['absence_time'] ?? '')),
        'reason' => $reason,
        'other_reason' => $otherReason,
        'supporting_documents' => array_values(array_intersect((array) ($input['supporting_documents'] ?? []), ['Medical Certificate', 'Official Assignment Letter', 'Other'])),
        'supervisor_name' => normalize_person_name((string) ($input['supervisor_name'] ?? '')),
        'supervisor_decision' => in_array(($input['supervisor_decision'] ?? ''), ['Approved', 'Not Approved'], true) ? $input['supervisor_decision'] : '',
        'supervisor_comments' => trim((string) ($input['supervisor_comments'] ?? '')),
        'hr_reviewed_by' => normalize_person_name((string) ($input['hr_reviewed_by'] ?? '')),
        'hr_approved' => in_array(($input['hr_approved'] ?? ''), ['Yes', 'No'], true) ? $input['hr_approved'] : '',
        'created_at' => date('Y-m-d H:i:s'),
    ];

    $excuses = read_excuses();
    $excuses[] = $excuse;
    write_excuses($excuses);

    return ['ok' => true, 'message' => 'Employee excuse form saved.', 'excuse' => $excuse];
}

function review_excuse(string $excuseId, string $reviewedBy, string $decision): array
{
    $decision = $decision === 'Approved' ? 'Yes' : ($decision === 'Denied' ? 'No' : '');
    $reviewedBy = normalize_person_name($reviewedBy);
    if ($excuseId === '' || $decision === '' || $reviewedBy === '') return ['ok' => false, 'message' => 'Enter the reviewer name and an approval decision.'];
    $excuses = read_excuses();
    foreach ($excuses as &$excuse) {
        if (($excuse['excuse_id'] ?? '') === $excuseId) {
            $excuse['hr_reviewed_by'] = $reviewedBy;
            $excuse['hr_approved'] = $decision;
            $excuse['reviewed_at'] = date('Y-m-d H:i:s');
            write_excuses($excuses);
            return ['ok' => true, 'message' => 'Excuse request ' . strtolower($decision === 'Yes' ? 'approved' : 'denied') . '.'];
        }
    }
    return ['ok' => false, 'message' => 'Excuse request not found.'];
}

function normalize_geofence_locations(?array $locations): array
{
    if (!is_array($locations)) {
        return [];
    }

    $normalized = [];

    foreach ($locations as $index => $location) {
        if (!is_array($location)) {
            continue;
        }

        $name = trim((string) ($location['name'] ?? 'Location ' . ($index + 1)));
        $latitude = isset($location['latitude']) && is_numeric($location['latitude']) ? (float) $location['latitude'] : null;
        $longitude = isset($location['longitude']) && is_numeric($location['longitude']) ? (float) $location['longitude'] : null;
        $radiusMeters = isset($location['radius_meters']) && is_numeric($location['radius_meters'])
            ? (int) round((float) $location['radius_meters'])
            : 150;

        if ($latitude === null || $longitude === null) {
            continue;
        }

        if ($latitude < -90 || $latitude > 90) {
            continue;
        }

        if ($longitude < -180 || $longitude > 180) {
            continue;
        }

        $radiusMeters = max(20, min(5000, $radiusMeters));

        $normalized[] = [
            'name' => $name === '' ? 'Location ' . ($index + 1) : $name,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius_meters' => $radiusMeters,
        ];
    }

    return $normalized;
}

function default_geofence_settings(): array
{
    return [
        'enabled' => false,
        'latitude' => null,
        'longitude' => null,
        'radius_meters' => 150,
        'locations' => [],
        'updated_at' => date('Y-m-d H:i:s'),
    ];
}

function read_geofence_settings(): array
{
    $defaults = default_geofence_settings();
    $row = db()->query('SELECT * FROM geofence_settings WHERE id = 1')->fetch();

    if (!$row) {
        return $defaults;
    }

    $locationRows = db()->query('SELECT * FROM geofence_locations ORDER BY sort_order, location_id')->fetchAll();
    $locations = normalize_geofence_locations(array_map(static function (array $locationRow): array {
        return [
            'name' => (string) $locationRow['name'],
            'latitude' => (float) $locationRow['latitude'],
            'longitude' => (float) $locationRow['longitude'],
            'radius_meters' => (int) $locationRow['radius_meters'],
        ];
    }, $locationRows));

    return [
        'enabled' => (bool) $row['enabled'],
        'latitude' => $row['latitude'] !== null ? (float) $row['latitude'] : null,
        'longitude' => $row['longitude'] !== null ? (float) $row['longitude'] : null,
        'radius_meters' => (int) $row['radius_meters'],
        'locations' => $locations,
        'updated_at' => (string) $row['updated_at'],
    ];
}

function write_geofence_settings(array $settings): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO geofence_settings (id, enabled, latitude, longitude, radius_meters, updated_at)
             VALUES (1, :enabled, :latitude, :longitude, :radius_meters, :updated_at)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), latitude = VALUES(latitude),
                longitude = VALUES(longitude), radius_meters = VALUES(radius_meters), updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            'enabled' => !empty($settings['enabled']) ? 1 : 0,
            'latitude' => $settings['latitude'] ?? null,
            'longitude' => $settings['longitude'] ?? null,
            'radius_meters' => (int) ($settings['radius_meters'] ?? 150),
            'updated_at' => (string) ($settings['updated_at'] ?? date('Y-m-d H:i:s')),
        ]);

        $pdo->exec('DELETE FROM geofence_locations');

        $locationStmt = $pdo->prepare(
            'INSERT INTO geofence_locations (name, latitude, longitude, radius_meters, sort_order)
             VALUES (:name, :latitude, :longitude, :radius_meters, :sort_order)'
        );

        foreach (($settings['locations'] ?? []) as $index => $location) {
            $locationStmt->execute([
                'name' => (string) ($location['name'] ?? 'Location ' . ($index + 1)),
                'latitude' => (float) $location['latitude'],
                'longitude' => (float) $location['longitude'],
                'radius_meters' => (int) ($location['radius_meters'] ?? 150),
                'sort_order' => (int) $index,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function update_geofence_settings(string $enabled, string $latitude, string $longitude, string $radiusMeters, ?array $locations = null): array
{
    $isEnabled = $enabled === '1';
    $latitude = trim($latitude);
    $longitude = trim($longitude);
    $radiusMeters = trim($radiusMeters);
    $normalizedLocations = normalize_geofence_locations(is_array($locations) ? $locations : []);

    if ($isEnabled) {
        if ($normalizedLocations === []) {
            if ($latitude === '' || $longitude === '') {
                return ['ok' => false, 'message' => 'Add at least one valid geofence location or fill the primary location fields.'];
            }

            if (!is_numeric($latitude) || !is_numeric($longitude)) {
                return ['ok' => false, 'message' => 'Latitude and longitude must be numeric values.'];
            }

            $parsedLatitude = (float) $latitude;
            $parsedLongitude = (float) $longitude;

            if ($parsedLatitude < -90 || $parsedLatitude > 90) {
                return ['ok' => false, 'message' => 'Latitude must be between -90 and 90.'];
            }

            if ($parsedLongitude < -180 || $parsedLongitude > 180) {
                return ['ok' => false, 'message' => 'Longitude must be between -180 and 180.'];
            }

            $parsedRadius = is_numeric($radiusMeters) ? (int) round((float) $radiusMeters) : 150;

            if ($parsedRadius < 20 || $parsedRadius > 5000) {
                return ['ok' => false, 'message' => 'Radius must be between 20 and 5000 meters.'];
            }

            $normalizedLocations = [[
                'name' => 'Primary Location',
                'latitude' => $parsedLatitude,
                'longitude' => $parsedLongitude,
                'radius_meters' => max(20, min(5000, $parsedRadius)),
            ]];
        }
    }

    $legacyLocation = $normalizedLocations[0] ?? ['name' => 'Primary Location', 'latitude' => null, 'longitude' => null, 'radius_meters' => 150];
    $legacyLatitude = $legacyLocation['latitude'] ?? null;
    $legacyLongitude = $legacyLocation['longitude'] ?? null;
    $legacyRadius = (int) ($legacyLocation['radius_meters'] ?? 150);

    $settings = [
        'enabled' => $isEnabled,
        'latitude' => $legacyLatitude,
        'longitude' => $legacyLongitude,
        'radius_meters' => max(20, min(5000, $legacyRadius)),
        'locations' => $normalizedLocations,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    write_geofence_settings($settings);

    return ['ok' => true, 'message' => 'Geofence settings updated successfully.'];
}

function geofence_public_settings(): array
{
    $settings = read_geofence_settings();
    return [
        'enabled' => (bool) ($settings['enabled'] ?? false),
        'latitude' => $settings['latitude'],
        'longitude' => $settings['longitude'],
        'radius_meters' => (int) ($settings['radius_meters'] ?? 150),
        'locations' => is_array($settings['locations'] ?? null) ? $settings['locations'] : [],
    ];
}

function geo_distance_meters(float $fromLat, float $fromLon, float $toLat, float $toLon): float
{
    $earthRadius = 6371000.0;
    $fromLatRad = deg2rad($fromLat);
    $toLatRad = deg2rad($toLat);
    $deltaLat = deg2rad($toLat - $fromLat);
    $deltaLon = deg2rad($toLon - $fromLon);

    $a = sin($deltaLat / 2) ** 2
        + cos($fromLatRad) * cos($toLatRad) * sin($deltaLon / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

    return $earthRadius * $c;
}

function read_devices(): array
{
    $rows = db()->query('SELECT * FROM devices ORDER BY device_id')->fetchAll();

    return array_map(static function (array $row): array {
        return [
            'device_id' => (string) $row['device_id'],
            'device_name' => (string) $row['device_name'],
            'location_name' => (string) $row['location_name'],
            'registered_at' => (string) $row['registered_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }, $rows);
}

function write_devices(array $devices): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->exec('DELETE FROM devices');

        $stmt = $pdo->prepare(
            'INSERT INTO devices (device_id, device_name, location_name, registered_at, updated_at)
             VALUES (:device_id, :device_name, :location_name, :registered_at, :updated_at)'
        );

        foreach ($devices as $device) {
            if (!is_array($device)) {
                continue;
            }

            $stmt->execute([
                'device_id' => (string) $device['device_id'],
                'device_name' => (string) ($device['device_name'] ?? ''),
                'location_name' => (string) ($device['location_name'] ?? ''),
                'registered_at' => (string) ($device['registered_at'] ?? date('Y-m-d H:i:s')),
                'updated_at' => (string) ($device['updated_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function normalize_device_id(string $deviceId): string
{
    $deviceId = strtolower(trim((string) $deviceId));
    $deviceId = preg_replace('/[^a-z0-9-]+/', '-', $deviceId) ?? '';
    return trim($deviceId, '-');
}

function register_device(string $deviceId, string $deviceName, string $locationName): array
{
    $normalizedId = normalize_device_id($deviceId);
    $deviceName = trim(preg_replace('/\s+/', ' ', (string) $deviceName) ?? '');
    $locationName = trim((string) $locationName);

    if ($normalizedId === '') {
        return ['ok' => false, 'message' => 'A valid device ID is required.'];
    }

    if ($deviceName === '') {
        $deviceName = 'Phone ' . strtoupper(substr($normalizedId, 0, 8));
    }

    if ($locationName === '') {
        return ['ok' => false, 'message' => 'Select the location this device belongs to.'];
    }

    $devices = read_devices();
    $updatedAt = date('Y-m-d H:i:s');
    $existingIndex = null;

    foreach ($devices as $index => $device) {
        if (is_array($device) && normalize_device_id((string) ($device['device_id'] ?? '')) === $normalizedId) {
            $existingIndex = $index;
            break;
        }
    }

    $deviceRecord = [
        'device_id' => $normalizedId,
        'device_name' => $deviceName,
        'location_name' => $locationName,
        'registered_at' => is_array($devices[$existingIndex] ?? null) ? (string) ($devices[$existingIndex]['registered_at'] ?? $updatedAt) : $updatedAt,
        'updated_at' => $updatedAt,
    ];

    if ($existingIndex !== null) {
        $devices[$existingIndex] = $deviceRecord;
    } else {
        $devices[] = $deviceRecord;
    }

    write_devices($devices);

    return ['ok' => true, 'message' => 'Device registered successfully for ' . $locationName . '.'];
}

function update_device(string $originalDeviceId, string $deviceId, string $deviceName, string $locationName): array
{
    $normalizedOriginalId = normalize_device_id($originalDeviceId);
    $normalizedId = normalize_device_id($deviceId);
    $deviceName = trim(preg_replace('/\s+/', ' ', (string) $deviceName) ?? '');
    $locationName = trim((string) $locationName);

    if ($normalizedOriginalId === '' || $normalizedId === '') {
        return ['ok' => false, 'message' => 'A valid device ID is required.'];
    }

    if ($deviceName === '') {
        $deviceName = 'Phone ' . strtoupper(substr($normalizedId, 0, 8));
    }

    if ($locationName === '') {
        return ['ok' => false, 'message' => 'Select the location this device belongs to.'];
    }

    $devices = read_devices();
    $targetIndex = null;

    foreach ($devices as $index => $device) {
        if (!is_array($device)) {
            continue;
        }

        if (normalize_device_id((string) ($device['device_id'] ?? '')) === $normalizedOriginalId) {
            $targetIndex = $index;
            break;
        }
    }

    if ($targetIndex === null) {
        return ['ok' => false, 'message' => 'This device could not be found to update.'];
    }

    foreach ($devices as $index => $device) {
        if ($index === $targetIndex) {
            continue;
        }

        if (is_array($device) && normalize_device_id((string) ($device['device_id'] ?? '')) === $normalizedId) {
            return ['ok' => false, 'message' => 'Another device is already using that ID.'];
        }
    }

    $devices[$targetIndex] = [
        'device_id' => $normalizedId,
        'device_name' => $deviceName,
        'location_name' => $locationName,
        'registered_at' => (string) ($devices[$targetIndex]['registered_at'] ?? date('Y-m-d H:i:s')),
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    write_devices($devices);

    return ['ok' => true, 'message' => 'Device updated successfully.'];
}

function delete_device(string $deviceId): array
{
    $normalizedId = normalize_device_id($deviceId);

    if ($normalizedId === '') {
        return ['ok' => false, 'message' => 'A valid device ID is required.'];
    }

    $devices = read_devices();
    $filteredDevices = [];
    $removed = false;

    foreach ($devices as $device) {
        if (!is_array($device)) {
            continue;
        }

        if (normalize_device_id((string) ($device['device_id'] ?? '')) === $normalizedId) {
            $removed = true;
            continue;
        }

        $filteredDevices[] = $device;
    }

    if (!$removed) {
        return ['ok' => false, 'message' => 'This device could not be found to delete.'];
    }

    write_devices($filteredDevices);

    return ['ok' => true, 'message' => 'Device removed successfully.'];
}

function validate_registered_device(string $deviceId): array
{
    $normalizedId = normalize_device_id((string) $deviceId);

    if ($normalizedId === '') {
        return ['ok' => true, 'device' => null];
    }

    foreach (read_devices() as $device) {
        if (!is_array($device)) {
            continue;
        }

        if (normalize_device_id((string) ($device['device_id'] ?? '')) !== $normalizedId) {
            continue;
        }

        return ['ok' => true, 'device' => $device];
    }

    return ['ok' => false, 'message' => 'This phone is not registered for attendance. Please register the device with admin first.'];
}

function validate_clock_in_geofence(?array $clockInLocation): array
{
    $settings = read_geofence_settings();

    if (!(bool) ($settings['enabled'] ?? false)) {
        return ['ok' => true, 'location' => null];
    }

    if (!is_array($clockInLocation)) {
        return ['ok' => false, 'message' => 'Location is required before clocking in. Please allow GPS and try again.'];
    }

    $sourceLatitude = isset($clockInLocation['latitude']) && is_numeric($clockInLocation['latitude'])
        ? (float) $clockInLocation['latitude']
        : null;
    $sourceLongitude = isset($clockInLocation['longitude']) && is_numeric($clockInLocation['longitude'])
        ? (float) $clockInLocation['longitude']
        : null;
    $accuracyMeters = isset($clockInLocation['accuracy_meters']) && is_numeric($clockInLocation['accuracy_meters'])
        ? max(0.0, (float) $clockInLocation['accuracy_meters'])
        : null;

    if ($sourceLatitude === null || $sourceLongitude === null) {
        return ['ok' => false, 'message' => 'Location is required before clocking in. Please allow GPS and try again.'];
    }

    if ($sourceLatitude < -90 || $sourceLatitude > 90 || $sourceLongitude < -180 || $sourceLongitude > 180) {
        return ['ok' => false, 'message' => 'Clock-in location is invalid. Please refresh your location and try again.'];
    }

    $allowedLocations = is_array($settings['locations'] ?? null) && $settings['locations'] !== []
        ? $settings['locations']
        : [[
            'name' => 'Primary Location',
            'latitude' => $settings['latitude'] ?? null,
            'longitude' => $settings['longitude'] ?? null,
            'radius_meters' => $settings['radius_meters'] ?? 150,
        ]];

    $closestDistance = null;
    $matchedLocation = null;

    foreach ($allowedLocations as $allowedLocation) {
        if (!is_array($allowedLocation)) {
            continue;
        }

        $targetLatitude = isset($allowedLocation['latitude']) && is_numeric($allowedLocation['latitude']) ? (float) $allowedLocation['latitude'] : null;
        $targetLongitude = isset($allowedLocation['longitude']) && is_numeric($allowedLocation['longitude']) ? (float) $allowedLocation['longitude'] : null;
        $radiusMeters = isset($allowedLocation['radius_meters']) && is_numeric($allowedLocation['radius_meters'])
            ? (int) round((float) $allowedLocation['radius_meters'])
            : 150;

        if ($targetLatitude === null || $targetLongitude === null) {
            continue;
        }

        $distanceMeters = geo_distance_meters($sourceLatitude, $sourceLongitude, $targetLatitude, $targetLongitude);

        if ($closestDistance === null || $distanceMeters < $closestDistance) {
            $closestDistance = $distanceMeters;
        }

        if ($distanceMeters <= $radiusMeters) {
            $matchedLocation = [
                'name' => (string) ($allowedLocation['name'] ?? 'Location'),
                'latitude' => $targetLatitude,
                'longitude' => $targetLongitude,
                'radius_meters' => $radiusMeters,
                'distance_meters' => (int) round($distanceMeters),
            ];
            break;
        }
    }

    if ($matchedLocation !== null) {
        return [
            'ok' => true,
            'location' => [
                'latitude' => $sourceLatitude,
                'longitude' => $sourceLongitude,
                'accuracy_meters' => $accuracyMeters,
                'distance_meters' => (int) round((float) $matchedLocation['distance_meters']),
                'reference_latitude' => $matchedLocation['latitude'],
                'reference_longitude' => $matchedLocation['longitude'],
                'allowed_location' => $matchedLocation['name'],
            ],
        ];
    }

    return [
        'ok' => false,
        'message' => 'You are outside the allowed clock-in area. Move closer to an approved location and try again.',
        'distance_meters' => $closestDistance === null ? 0 : (int) round($closestDistance),
        'radius_meters' => 0,
    ];
}

function normalize_employee_number(string $employeeNumber): string
{
    return strtoupper(trim($employeeNumber));
}

function normalize_department_id(string $departmentId): string
{
    return strtolower(trim($departmentId));
}

function normalize_employee_type_filter(string $employeeType): string
{
    $employeeType = trim($employeeType);

    return in_array($employeeType, ['Employee', 'Contractor', 'Volunteer'], true) ? $employeeType : '';
}

function normalize_attendance_status_filter(string $status): string
{
    $status = strtolower(trim($status));

    return in_array($status, ['complete', 'incomplete'], true) ? $status : 'all';
}

function filter_attendance_records(array $records, string $employeeType = '', string $employeeNumber = '', string $statusFilter = 'all'): array
{
    $employeeType = normalize_employee_type_filter($employeeType);
    $employeeNumber = normalize_employee_number($employeeNumber);
    $statusFilter = normalize_attendance_status_filter($statusFilter);

    if ($employeeType === '' && $employeeNumber === '' && $statusFilter === 'all') {
        return $records;
    }

    $employees = read_employees();

    return array_values(array_filter($records, static function (array $record) use ($employeeType, $employeeNumber, $statusFilter, $employees): bool {
        $recordEmployeeNumber = normalize_employee_number((string) ($record['employee_number'] ?? ''));
        $employee = $recordEmployeeNumber !== '' ? ($employees[$recordEmployeeNumber] ?? null) : null;
        $recordEmployeeType = (string) ($employee['employee_type'] ?? 'Employee');

        if ($employeeType !== '' && $recordEmployeeType !== $employeeType) {
            return false;
        }

        if ($employeeNumber !== '' && $recordEmployeeNumber !== $employeeNumber) {
            return false;
        }

        if ($statusFilter !== 'all') {
            $status = strtolower(trim((string) ($record['status'] ?? '')));

            if ($status === '') {
                $clockIn = trim((string) ($record['clock_in'] ?? ''));
                $clockOut = trim((string) ($record['clock_out'] ?? ''));
                $status = ($clockIn !== '' && $clockOut !== '') ? 'complete' : 'incomplete';
            }

            if ($status !== $statusFilter) {
                return false;
            }
        }

        return true;
    }));
}

function department_id_from_name(string $departmentName): string
{
    $departmentId = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $departmentName) ?? ''));
    return trim($departmentId, '-');
}

function normalize_person_name(string $name): string
{
    return trim(preg_replace('/\s+/', ' ', $name) ?? '');
}

function normalize_position(string $position): string
{
    return trim(preg_replace('/\s+/', ' ', $position) ?? '');
}

function register_department(string $departmentName): array
{
    $departmentName = normalize_person_name($departmentName);

    if ($departmentName === '' || !preg_match('/^[A-Za-z0-9 &.\'-]{2,80}$/', $departmentName)) {
        return ['ok' => false, 'message' => 'Enter a valid department name.'];
    }

    $departmentId = department_id_from_name($departmentName);

    if ($departmentId === '') {
        return ['ok' => false, 'message' => 'Enter a valid department name.'];
    }

    $departments = read_departments();
    $isUpdate = isset($departments[$departmentId]);
    $departments[$departmentId] = [
        'department_id' => $departmentId,
        'department_name' => $departmentName,
        'created_at' => $departments[$departmentId]['created_at'] ?? date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    write_departments($departments);

    return [
        'ok' => true,
        'message' => $isUpdate ? 'Department updated successfully.' : 'Department created successfully.',
    ];
}

function ensure_department(string $departmentName): ?array
{
    $departmentName = normalize_person_name($departmentName);

    if ($departmentName === '') {
        return null;
    }

    $departmentId = department_id_from_name($departmentName);
    $departments = read_departments();

    if (isset($departments[$departmentId])) {
        return $departments[$departmentId];
    }

    $result = register_department($departmentName);

    return $result['ok'] ? find_department($departmentId) : null;
}

function update_department(string $departmentId, string $departmentName): array
{
    $departmentId = normalize_department_id($departmentId);
    $departmentName = normalize_person_name($departmentName);
    $departments = read_departments();

    if (!isset($departments[$departmentId])) {
        return ['ok' => false, 'message' => 'Department was not found.'];
    }

    if ($departmentName === '' || !preg_match('/^[A-Za-z0-9 &.\'-]{2,80}$/', $departmentName)) {
        return ['ok' => false, 'message' => 'Enter a valid department name.'];
    }

    $newDepartmentId = department_id_from_name($departmentName);

    if ($newDepartmentId === '') {
        return ['ok' => false, 'message' => 'Enter a valid department name.'];
    }

    if ($newDepartmentId !== $departmentId && isset($departments[$newDepartmentId])) {
        return ['ok' => false, 'message' => 'A department with that name already exists.'];
    }

    $createdAt = $departments[$departmentId]['created_at'] ?? date('Y-m-d H:i:s');
    unset($departments[$departmentId]);
    $departments[$newDepartmentId] = [
        'department_id' => $newDepartmentId,
        'department_name' => $departmentName,
        'created_at' => $createdAt,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    write_departments($departments);

    $employees = read_employees();
    foreach ($employees as $employeeNumber => $employee) {
        if (($employee['department_id'] ?? '') === $departmentId) {
            $employees[$employeeNumber]['department_id'] = $newDepartmentId;
            $employees[$employeeNumber]['department_name'] = $departmentName;
            $employees[$employeeNumber]['updated_at'] = date('Y-m-d H:i:s');
        }
    }
    write_employees($employees);

    $records = read_attendance();
    foreach ($records as $date => $dayRecords) {
        foreach ($dayRecords as $employeeNumber => $record) {
            if (($record['department_id'] ?? '') === $departmentId) {
                $records[$date][$employeeNumber]['department_id'] = $newDepartmentId;
                $records[$date][$employeeNumber]['department_name'] = $departmentName;
            }
        }
    }
    write_attendance($records);

    return ['ok' => true, 'message' => 'Department updated successfully.'];
}

function delete_department(string $departmentId): array
{
    $departmentId = normalize_department_id($departmentId);
    $departments = read_departments();

    if (!isset($departments[$departmentId])) {
        return ['ok' => false, 'message' => 'Department was not found.'];
    }

    unset($departments[$departmentId]);
    write_departments($departments);

    $employees = read_employees();
    foreach ($employees as $employeeNumber => $employee) {
        if (($employee['department_id'] ?? '') === $departmentId) {
            $employees[$employeeNumber]['department_id'] = '';
            $employees[$employeeNumber]['department_name'] = 'Unassigned';
            $employees[$employeeNumber]['updated_at'] = date('Y-m-d H:i:s');
        }
    }
    write_employees($employees);

    $records = read_attendance();
    foreach ($records as $date => $dayRecords) {
        foreach ($dayRecords as $employeeNumber => $record) {
            if (($record['department_id'] ?? '') === $departmentId) {
                $records[$date][$employeeNumber]['department_id'] = '';
                $records[$date][$employeeNumber]['department_name'] = 'Unassigned';
            }
        }
    }
    write_attendance($records);

    return ['ok' => true, 'message' => 'Department deleted. Assigned employees are now unassigned.'];
}

function all_departments(): array
{
    $departments = array_values(read_departments());

    usort($departments, static function (array $a, array $b): int {
        return strcmp($a['department_name'], $b['department_name']);
    });

    return $departments;
}

function find_department(string $departmentId): ?array
{
    $departments = read_departments();
    $departmentId = normalize_department_id($departmentId);

    return $departments[$departmentId] ?? null;
}

function register_employee(string $employeeNumber, string $employeeName, string $departmentId, string $position = '', string $employeeType = 'Employee'): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $employeeName = normalize_person_name($employeeName);
    $position = normalize_position($position);
    $employeeType = in_array($employeeType, ['Employee', 'Contractor', 'Volunteer'], true) ? $employeeType : 'Employee';
    $department = normalize_department_id($departmentId) !== '' ? find_department($departmentId) : null;

    if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber)) {
        return ['ok' => false, 'message' => 'Enter a valid employee number.'];
    }

    if ($employeeName === '' || !preg_match('/^[A-Za-z .\'-]{2,100}$/', $employeeName)) {
        return ['ok' => false, 'message' => 'Enter a valid employee name.'];
    }

    if ($position !== '' && !preg_match('/^[A-Za-z0-9 &.,\'\/()-]{2,100}$/', $position)) {
        return ['ok' => false, 'message' => 'Enter a valid position.'];
    }

    if (normalize_department_id($departmentId) !== '' && $department === null) {
        return ['ok' => false, 'message' => 'Select a registered department.'];
    }

    $deptId = $department['department_id'] ?? '';
    $deptName = $department['department_name'] ?? 'Unassigned';
    $now = date('Y-m-d H:i:s');

    $pdo = db();
    $existingStmt = $pdo->prepare('SELECT registered_at FROM employees WHERE employee_number = :employee_number LIMIT 1');
    $existingStmt->execute(['employee_number' => $employeeNumber]);
    $existingRow = $existingStmt->fetch();
    $isUpdate = $existingRow !== false;

    $upsertStmt = $pdo->prepare(
        'INSERT INTO employees (employee_number, employee_name, position, employee_type, department_id, registered_at, updated_at)
         VALUES (:employee_number, :employee_name, :position, :employee_type, :department_id, :registered_at, :updated_at)
         ON DUPLICATE KEY UPDATE
            employee_name = VALUES(employee_name),
            position = VALUES(position),
            employee_type = VALUES(employee_type),
            department_id = VALUES(department_id),
            updated_at = VALUES(updated_at)'
    );

    $upsertStmt->execute([
        'employee_number' => $employeeNumber,
        'employee_name' => $employeeName,
        'position' => $position,
        'employee_type' => $employeeType,
        'department_id' => $deptId !== '' ? $deptId : null,
        'registered_at' => $isUpdate ? (string) $existingRow['registered_at'] : $now,
        'updated_at' => $now,
    ]);

    sync_employee_details_to_attendance($employeeNumber, [
        'employee_name' => $employeeName,
        'position' => $position,
        'department_id' => $deptId,
        'department_name' => $deptName,
    ]);

    return [
        'ok' => true,
        'message' => $isUpdate ? 'Employee updated successfully.' : 'Employee registered successfully.',
    ];
}

function db_table_exists(PDO $pdo, string $tableName): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name LIMIT 1'
    );
    $stmt->execute(['table_name' => $tableName]);
    return $stmt->fetchColumn() !== false;
}

function update_employee_record(string $originalEmployeeNumber, string $employeeNumber, string $employeeName, string $departmentId, string $position = '', string $employeeType = ''): array
{
    $originalEmployeeNumber = normalize_employee_number($originalEmployeeNumber);
    $employeeNumber = normalize_employee_number($employeeNumber);
    $employeeName = normalize_person_name($employeeName);
    $position = normalize_position($position);

    if ($originalEmployeeNumber === '') {
        return ['ok' => false, 'message' => 'Employee was not found.'];
    }

    if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber)) {
        return ['ok' => false, 'message' => 'Enter a valid employee number.'];
    }

    if ($employeeName === '' || !preg_match('/^[A-Za-z .\'-]{2,100}$/', $employeeName)) {
        return ['ok' => false, 'message' => 'Enter a valid employee name.'];
    }

    if ($position !== '' && !preg_match('/^[A-Za-z0-9 &.,\'\/()-]{2,100}$/', $position)) {
        return ['ok' => false, 'message' => 'Enter a valid position.'];
    }

    $department = normalize_department_id($departmentId) !== '' ? find_department($departmentId) : null;

    if (normalize_department_id($departmentId) !== '' && $department === null) {
        return ['ok' => false, 'message' => 'Select a registered department.'];
    }

    $pdo = db();
    $origStmt = $pdo->prepare('SELECT * FROM employees WHERE employee_number = :employee_number LIMIT 1');
    $origStmt->execute(['employee_number' => $originalEmployeeNumber]);
    $originalEmployee = $origStmt->fetch();

    if ($originalEmployee === false) {
        return ['ok' => false, 'message' => 'Employee was not found.'];
    }

    if ($employeeType === '') {
        $employeeType = (string) ($originalEmployee['employee_type'] ?? 'Employee');
    }
    $employeeType = in_array($employeeType, ['Employee', 'Contractor', 'Volunteer'], true) ? $employeeType : 'Employee';

    $exactOldNumber = (string) ($originalEmployee['employee_number'] ?? $originalEmployeeNumber);
    $deptId = $department['department_id'] ?? '';
    $deptIdOrNull = $deptId !== '' ? $deptId : null;
    $deptName = $department['department_name'] ?? 'Unassigned';
    $now = date('Y-m-d H:i:s');

    // Same employee number (case-insensitive match): update profile and sync non-attendance profile details without touching attendance times or timestamps.
    if (strcasecmp($employeeNumber, $exactOldNumber) === 0) {
        $updateStmt = $pdo->prepare(
            'UPDATE employees
             SET employee_name = :employee_name,
                 position = :position,
                 employee_type = :employee_type,
                 department_id = :department_id,
                 updated_at = :updated_at
             WHERE employee_number = :employee_number'
        );
        $updateStmt->execute([
            'employee_name' => $employeeName,
            'position' => $position,
            'employee_type' => $employeeType,
            'department_id' => $deptIdOrNull,
            'updated_at' => $now,
            'employee_number' => $exactOldNumber,
        ]);

        sync_employee_details_to_attendance($exactOldNumber, [
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $deptId,
            'department_name' => $deptName,
        ]);

        return [
            'ok' => true,
            'message' => 'Employee profile updated successfully.',
            'employee_number' => $exactOldNumber,
        ];
    }

    // Employee number is changing: verify target number is not already taken.
    $conflictStmt = $pdo->prepare('SELECT 1 FROM employees WHERE employee_number = :employee_number LIMIT 1');
    $conflictStmt->execute(['employee_number' => $employeeNumber]);
    if ($conflictStmt->fetchColumn() !== false) {
        return ['ok' => false, 'message' => 'Another employee already uses that employee number.'];
    }

    $hasArchiveTable = db_table_exists($pdo, 'attendance_archive');
    $hasOverrideTable = db_table_exists($pdo, 'attendance_overrides');

    // Atomic migration: insert the new employee_number first, then re-link all child records
    // (attendance, attendance_archive, attendance_overrides, excuses, letters, employee_documents)
    // BEFORE removing the old employee_number row so ON DELETE CASCADE never wipes history,
    // and without altering any attendance times, statuses, flags, photos, GPS, or timestamps.
    $pdo->beginTransaction();

    try {
        $insertStmt = $pdo->prepare(
            'INSERT INTO employees (employee_number, employee_name, position, employee_type, department_id, registered_at, updated_at)
             VALUES (:employee_number, :employee_name, :position, :employee_type, :department_id, :registered_at, :updated_at)'
        );
        $insertStmt->execute([
            'employee_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'employee_type' => $employeeType,
            'department_id' => $deptIdOrNull,
            'registered_at' => (string) ($originalEmployee['registered_at'] ?? $now),
            'updated_at' => $now,
        ]);

        // Re-link attendance records to the new employee_number without changing any attendance data or timestamps.
        $migrateAttendanceStmt = $pdo->prepare(
            'UPDATE attendance
             SET employee_number = :new_number,
                 updated_at = updated_at
             WHERE employee_number = :old_number'
        );
        $migrateAttendanceStmt->execute([
            'new_number' => $employeeNumber,
            'old_number' => $exactOldNumber,
        ]);
        $movedAttendanceCount = $migrateAttendanceStmt->rowCount();

        if ($hasArchiveTable) {
            $migrateArchiveStmt = $pdo->prepare(
                'UPDATE attendance_archive
                 SET employee_number = :new_number,
                     updated_at = updated_at
                 WHERE employee_number = :old_number'
            );
            $migrateArchiveStmt->execute([
                'new_number' => $employeeNumber,
                'old_number' => $exactOldNumber,
            ]);
        }

        if ($hasOverrideTable) {
            $pdo->prepare(
                'UPDATE attendance_overrides
                 SET employee_number = :new_number
                 WHERE employee_number = :old_number'
            )->execute([
                'new_number' => $employeeNumber,
                'old_number' => $exactOldNumber,
            ]);
        }

        $pdo->prepare(
            'UPDATE excuses
             SET employee_number = :new_number,
                 employee_name = :employee_name,
                 position = :position,
                 department_id = :department_id,
                 department_name = :department_name
             WHERE employee_number = :old_number'
        )->execute([
            'new_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $deptIdOrNull,
            'department_name' => $deptName,
            'old_number' => $exactOldNumber,
        ]);

        $pdo->prepare(
            'UPDATE letters
             SET employee_number = :new_number,
                 employee_name = :employee_name,
                 position = :position,
                 department_id = :department_id,
                 department_name = :department_name
             WHERE employee_number = :old_number'
        )->execute([
            'new_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $deptIdOrNull,
            'department_name' => $deptName,
            'old_number' => $exactOldNumber,
        ]);

        $pdo->prepare(
            'UPDATE employee_documents
             SET employee_number = :new_number
             WHERE employee_number = :old_number'
        )->execute([
            'new_number' => $employeeNumber,
            'old_number' => $exactOldNumber,
        ]);

        // Safe to delete the old employee_number row now that all linked records have moved.
        $pdo->prepare('DELETE FROM employees WHERE employee_number = :old_number')
            ->execute(['old_number' => $exactOldNumber]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    $historyNote = $movedAttendanceCount > 0
        ? ' (' . $movedAttendanceCount . ' attendance record' . ($movedAttendanceCount === 1 ? '' : 's') . ' preserved unchanged).'
        : '.';

    return [
        'ok' => true,
        'message' => 'Employee register number updated from ' . $exactOldNumber . ' to ' . $employeeNumber . ' successfully' . $historyNote,
        'employee_number' => $employeeNumber,
    ];
}

function sync_employee_details_to_attendance(string $employeeNumber, array $employee): void
{
    $pdo = db();
    $deptId = (string) ($employee['department_id'] ?? '');
    $params = [
        'employee_name' => (string) ($employee['employee_name'] ?? ''),
        'position' => (string) ($employee['position'] ?? ''),
        'department_id' => $deptId !== '' ? $deptId : null,
        'department_name' => (string) ($employee['department_name'] ?? 'Unassigned'),
        'employee_number' => $employeeNumber,
    ];

    $pdo->prepare(
        'UPDATE attendance
         SET employee_name = :employee_name,
             position = :position,
             department_id = :department_id,
             department_name = :department_name,
             updated_at = updated_at
         WHERE employee_number = :employee_number'
    )->execute($params);
}

function attendance_for_employee(string $employeeNumber): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);

    if ($employeeNumber === '') {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT * FROM attendance WHERE employee_number = :employee_number ORDER BY attendance_date DESC'
    );
    $stmt->execute(['employee_number' => $employeeNumber]);

    return array_map('attendance_row_to_record', $stmt->fetchAll());
}

function attendance_for_employee_month(string $employeeNumber, string $month): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $month = trim($month);

    if ($employeeNumber === '' || !preg_match('/^\d{4}-\d{2}$/', $month)) {
        return [];
    }

    $monthStart = $month . '-01';
    $monthEnd = date('Y-m-t', strtotime($monthStart));

    $stmt = db()->prepare(
        'SELECT * FROM attendance
         WHERE employee_number = :employee_number
           AND attendance_date BETWEEN :start_date AND :end_date
         ORDER BY attendance_date ASC'
    );
    $stmt->execute([
        'employee_number' => $employeeNumber,
        'start_date' => $monthStart,
        'end_date' => $monthEnd,
    ]);

    return array_map('attendance_row_to_record', $stmt->fetchAll());
}

function delete_employee(string $employeeNumber): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $employees = read_employees();

    if (!isset($employees[$employeeNumber])) {
        return ['ok' => false, 'message' => 'Employee was not found.'];
    }

    unset($employees[$employeeNumber]);
    write_employees($employees);

    return ['ok' => true, 'message' => 'Employee deleted successfully.'];
}

function all_employees(): array
{
    $employees = array_values(read_employees());

    usort($employees, static function (array $a, array $b): int {
        $departmentCompare = strcmp($a['department_name'] ?? '', $b['department_name'] ?? '');
        return $departmentCompare !== 0 ? $departmentCompare : strcmp($a['employee_number'], $b['employee_number']);
    });

    return $employees;
}

function find_employee(string $employeeNumber): ?array
{
    $employees = read_employees();
    $employeeNumber = normalize_employee_number($employeeNumber);

    return $employees[$employeeNumber] ?? null;
}

function import_cell_value(mixed $value): string
{
    return trim((string) $value);
}

function import_header_key(string $header): string
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $header) ?? '');
}

function import_csv_rows(string $path): array
{
    $handle = fopen($path, 'r');

    if (!$handle) {
        throw new RuntimeException('Unable to read the uploaded file.');
    }

    $rows = [];

    while (($row = fgetcsv($handle)) !== false) {
        $rows[] = array_map('import_cell_value', $row);
    }

    fclose($handle);

    return $rows;
}

function import_html_table_rows(string $path): array
{
    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException('Unable to read the uploaded file.');
    }

    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $loaded = $document->loadHTML($contents);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        throw new RuntimeException('Unable to read the Excel table.');
    }

    $rows = [];

    foreach ($document->getElementsByTagName('tr') as $tr) {
        $row = [];

        foreach ($tr->childNodes as $cell) {
            if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                $row[] = import_cell_value($cell->textContent);
            }
        }

        if (count(array_filter($row, static fn (string $value): bool => $value !== '')) > 0) {
            $rows[] = $row;
        }
    }

    return $rows;
}

function import_xlsx_shared_strings(ZipArchive $zip): array
{
    $xml = $zip->getFromName('xl/sharedStrings.xml');

    if ($xml === false) {
        return [];
    }

    $strings = [];
    $reader = new XMLReader();
    $reader->XML($xml);

    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
            $node = new SimpleXMLElement($reader->readOuterXML());
            $textParts = $node->xpath('.//*[local-name()="t"]') ?: [];
            $value = '';

            foreach ($textParts as $part) {
                $value .= (string) $part;
            }

            $strings[] = $value;
        }
    }

    $reader->close();

    return $strings;
}

function import_xlsx_first_sheet_path(ZipArchive $zip): string
{
    $workbook = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');

    if ($workbook === false || $rels === false) {
        return 'xl/worksheets/sheet1.xml';
    }

    $workbookXml = new SimpleXMLElement($workbook);
    $relXml = new SimpleXMLElement($rels);
    $workbookXml->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $workbookXml->registerXPathNamespace('rel', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

    $sheets = $workbookXml->xpath('//main:sheet') ?: [];

    if (count($sheets) === 0) {
        return 'xl/worksheets/sheet1.xml';
    }

    $relationId = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];

    foreach ($relXml->Relationship as $relationship) {
        if ((string) $relationship['Id'] === $relationId) {
            $target = (string) $relationship['Target'];
            return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . ltrim($target, '/');
        }
    }

    return 'xl/worksheets/sheet1.xml';
}

function import_xlsx_rows(string $path): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('This server cannot read .xlsx files. Upload CSV or .xls instead.');
    }

    $zip = new ZipArchive();

    if ($zip->open($path) !== true) {
        throw new RuntimeException('Unable to open the Excel file.');
    }

    $sharedStrings = import_xlsx_shared_strings($zip);
    $sheetPath = import_xlsx_first_sheet_path($zip);
    $sheetXml = $zip->getFromName($sheetPath);
    $zip->close();

    if ($sheetXml === false) {
        throw new RuntimeException('Unable to find the first worksheet in the Excel file.');
    }

    $rows = [];
    $reader = new XMLReader();
    $reader->XML($sheetXml);

    while ($reader->read()) {
        if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
            continue;
        }

        $rowXml = new SimpleXMLElement($reader->readOuterXML());
        $row = [];

        foreach ($rowXml->children($rowXml->getNamespaces(true)[''] ?? null)->c as $cell) {
            $attributes = $cell->attributes();
            $reference = (string) ($attributes['r'] ?? '');
            $type = (string) ($attributes['t'] ?? '');
            $column = $reference !== '' ? (int) (array_reduce(str_split(preg_replace('/[^A-Z]/', '', strtoupper($reference)) ?: 'A'), static function (int $carry, string $letter): int {
                return ($carry * 26) + (ord($letter) - 64);
            }, 0) - 1) : count($row);
            $value = '';

            if ($type === 's') {
                $value = $sharedStrings[(int) $cell->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]') ?: []));
            } else {
                $value = (string) ($cell->v ?? '');
            }

            $row[$column] = import_cell_value($value);
        }

        if (count($row) > 0) {
            ksort($row);
            $rows[] = array_values($row);
        }
    }

    $reader->close();

    return $rows;
}

function import_spreadsheet_rows(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => 'Choose an Excel or CSV file to import.'];
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        return ['ok' => false, 'message' => 'The import file must be 5 MB or smaller.'];
    }

    $path = (string) ($file['tmp_name'] ?? '');
    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

    try {
        $rows = match ($extension) {
            'csv' => import_csv_rows($path),
            'xls' => import_html_table_rows($path),
            'xlsx' => import_xlsx_rows($path),
            default => throw new RuntimeException('Upload a .xlsx, .xls, or .csv file.'),
        };
    } catch (Throwable $exception) {
        return ['ok' => false, 'message' => $exception->getMessage()];
    }

    return ['ok' => true, 'rows' => $rows];
}

function import_excel_serial_date(float $serial): string
{
    $base = new DateTimeImmutable('1899-12-30');
    return $base->modify('+' . (int) floor($serial) . ' days')->format('Y-m-d');
}

function import_excel_serial_time(float $serial): string
{
    $seconds = (int) round(($serial - floor($serial)) * 86400);
    $seconds = max(0, min(86399, $seconds));

    return gmdate('H:i:s', $seconds);
}

function import_date_value(string $value): string
{
    $value = trim($value);

    if ($value === '' || $value === '-') {
        return '';
    }

    if (is_numeric($value) && (float) $value > 1000) {
        return import_excel_serial_date((float) $value);
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value;
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('Y-m-d', $timestamp) : '';
}

function import_time_value(string $value): string
{
    $value = trim($value);

    if ($value === '' || $value === '-') {
        return '';
    }

    if (is_numeric($value)) {
        return import_excel_serial_time((float) $value);
    }

    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $value, $matches)) {
        return sprintf('%02d:%02d:%02d', (int) $matches[1], (int) $matches[2], (int) ($matches[3] ?? 0));
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('H:i:s', $timestamp) : '';
}

function attendance_flags_for_times(string $date, string $clockIn, string $clockOut): array
{
    if ($clockIn === '' && $clockOut === '') {
        return [];
    }

    $flags = [];
    $start = strtotime($date . ' ' . SHIFT_START_TIME);
    $end = strtotime($date . ' ' . SHIFT_END_TIME);
    $in = $clockIn !== '' ? strtotime($date . ' ' . $clockIn) : false;
    $out = $clockOut !== '' ? strtotime($date . ' ' . $clockOut) : false;

    if ($in !== false && $start !== false) {
        $lateSeconds = max(0, $in - $start - (LATE_GRACE_MINUTES * 60));

        if ($lateSeconds > 0) {
            $flags['late'] = true;
            $flags['late_minutes'] = (int) floor($lateSeconds / 60);
        }
    }

    if ($out !== false && $end !== false) {
        $earlySeconds = max(0, $end - $out - (EARLY_OUT_GRACE_MINUTES * 60));

        if ($earlySeconds > 0) {
            $flags['early_out'] = true;
            $flags['early_out_minutes'] = (int) floor($earlySeconds / 60);
        }
    }

    return $flags;
}

function merge_attendance_flags(array $record): array
{
    $date = (string) ($record['date'] ?? '');
    $clockIn = (string) ($record['clock_in'] ?? '');
    $clockOut = (string) ($record['clock_out'] ?? '');

    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        unset($record['flags']);
        return $record;
    }

    $record['flags'] = attendance_flags_for_times($date, $clockIn, $clockOut);

    return $record;
}

function backup_snapshot_payload(): array
{
    return [
        'meta' => [
            'app' => APP_NAME,
            'generated_at' => date('c'),
            'format_version' => 1,
        ],
        'attendance' => read_attendance(),
        'employees' => read_employees(),
        'departments' => read_departments(),
        'geofence' => read_geofence_settings(),
    ];
}

function create_json_backup_snapshot(): array
{
    $payload = backup_snapshot_payload();
    $json = json_encode($payload, JSON_PRETTY_PRINT);

    if ($json === false) {
        return ['ok' => false, 'message' => 'Unable to generate backup snapshot.'];
    }

    return [
        'ok' => true,
        'json' => $json,
        'filename' => 'mys-attendance-backup-' . date('Ymd-His') . '.json',
    ];
}

function restore_from_backup_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => 'Choose a JSON backup file to restore.'];
    }

    if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
        return ['ok' => false, 'message' => 'Backup file must be 10 MB or smaller.'];
    }

    $path = (string) ($file['tmp_name'] ?? '');
    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

    if ($extension !== 'json') {
        return ['ok' => false, 'message' => 'Upload a valid .json backup file.'];
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        return ['ok' => false, 'message' => 'Unable to read uploaded backup file.'];
    }

    $payload = json_decode($contents, true);

    if (!is_array($payload)) {
        return ['ok' => false, 'message' => 'Backup file is not valid JSON.'];
    }

    $attendance = $payload['attendance'] ?? null;
    $employees = $payload['employees'] ?? null;
    $departments = $payload['departments'] ?? null;
    $geofence = $payload['geofence'] ?? default_geofence_settings();

    if (!is_array($attendance) || !is_array($employees) || !is_array($departments)) {
        return ['ok' => false, 'message' => 'Backup file is missing required data sections.'];
    }

    if (!is_array($geofence)) {
        $geofence = default_geofence_settings();
    }

    foreach ($attendance as $date => $dayRecords) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) || !is_array($dayRecords)) {
            return ['ok' => false, 'message' => 'Attendance section in backup is invalid.'];
        }

        foreach ($dayRecords as $employeeNumber => $record) {
            if (!is_array($record)) {
                return ['ok' => false, 'message' => 'Attendance record format is invalid in backup.'];
            }

            if (!isset($record['employee_number'], $record['date'])) {
                return ['ok' => false, 'message' => 'Attendance record missing required fields in backup.'];
            }

            $record['employee_number'] = normalize_employee_number((string) $record['employee_number']);
            $record['date'] = import_date_value((string) $record['date']);
            $record['clock_in'] = import_time_value((string) ($record['clock_in'] ?? ''));
            $record['clock_out'] = import_time_value((string) ($record['clock_out'] ?? ''));
            $record['status'] = $record['clock_in'] !== '' && $record['clock_out'] !== '' ? 'Complete' : 'Incomplete';
            $record['flags'] = attendance_flags_for_times($record['date'], $record['clock_in'], $record['clock_out']);

            if ($record['employee_number'] === '' || $record['date'] === '') {
                return ['ok' => false, 'message' => 'Attendance record contains invalid employee/date values.'];
            }

            $attendance[$date][$employeeNumber] = $record;
        }
    }

    foreach ($employees as $employeeNumber => $employee) {
        if (!is_array($employee) || !isset($employee['employee_number'], $employee['employee_name'])) {
            return ['ok' => false, 'message' => 'Employee section in backup is invalid.'];
        }

        $normalized = normalize_employee_number((string) $employee['employee_number']);

        if ($normalized === '') {
            return ['ok' => false, 'message' => 'Employee number in backup is invalid.'];
        }

        $employees[$employeeNumber]['employee_number'] = $normalized;
    }

    foreach ($departments as $departmentId => $department) {
        if (!is_array($department) || !isset($department['department_id'], $department['department_name'])) {
            return ['ok' => false, 'message' => 'Department section in backup is invalid.'];
        }

        $normalized = normalize_department_id((string) $department['department_id']);

        if ($normalized === '') {
            return ['ok' => false, 'message' => 'Department id in backup is invalid.'];
        }

        $departments[$departmentId]['department_id'] = $normalized;
    }

    // Write in FK dependency order: departments -> employees -> attendance.
    write_departments($departments);
    write_employees($employees);
    write_attendance($attendance);
    write_geofence_settings([
        'enabled' => (bool) ($geofence['enabled'] ?? false),
        'latitude' => isset($geofence['latitude']) && is_numeric($geofence['latitude']) ? (float) $geofence['latitude'] : null,
        'longitude' => isset($geofence['longitude']) && is_numeric($geofence['longitude']) ? (float) $geofence['longitude'] : null,
        'radius_meters' => isset($geofence['radius_meters']) && is_numeric($geofence['radius_meters'])
            ? max(20, min(5000, (int) round((float) $geofence['radius_meters'])))
            : 150,
        'updated_at' => date('Y-m-d H:i:s'),
    ]);

    return ['ok' => true, 'message' => 'Backup restored successfully.'];
}

function import_attendance_from_upload(array $file): array
{
    $spreadsheet = import_spreadsheet_rows($file);

    if (!$spreadsheet['ok']) {
        return $spreadsheet;
    }

    $rows = $spreadsheet['rows'];
    $headerIndex = null;
    $columns = [];

    foreach ($rows as $index => $row) {
        $keys = array_map(static fn (string $header): string => import_header_key($header), $row);

        foreach ($keys as $columnIndex => $key) {
            $columns[$key] = $columnIndex;
        }

        if (isset($columns['employeenumber'], $columns['date'])) {
            $headerIndex = $index;
            break;
        }

        $columns = [];
    }

    if ($headerIndex === null) {
        return ['ok' => false, 'message' => 'The sheet needs Employee Number and Date columns.'];
    }

    $records = read_attendance();
    $employees = read_employees();
    $imported = 0;
    $skipped = 0;

    foreach (array_slice($rows, $headerIndex + 1) as $row) {
        $employeeNumber = normalize_employee_number($row[$columns['employeenumber']] ?? '');
        $date = import_date_value($row[$columns['date']] ?? '');

        if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber) || $date === '') {
            $skipped++;
            continue;
        }

        $employee = $employees[$employeeNumber] ?? [];
        $employeeName = import_cell_value($row[$columns['employeename'] ?? -1] ?? ($employee['employee_name'] ?? ''));
        $position = import_cell_value($row[$columns['position'] ?? -1] ?? ($employee['position'] ?? ''));
        $departmentName = import_cell_value($row[$columns['department'] ?? -1] ?? ($employee['department_name'] ?? 'Unassigned'));
        $department = $departmentName !== '' && $departmentName !== 'Unassigned' ? ensure_department($departmentName) : null;
        $departmentId = $department['department_id'] ?? ($employee['department_id'] ?? '');
        $departmentName = $department['department_name'] ?? $departmentName;
        $clockIn = import_time_value($row[$columns['clockin'] ?? -1] ?? '');
        $clockOut = import_time_value($row[$columns['clockout'] ?? -1] ?? '');
        $existing = $records[$date][$employeeNumber] ?? [];

        if ($clockIn === '' && $clockOut !== '') {
            $skipped++;
            continue;
        }

        if (!isset($records[$date])) {
            $records[$date] = [];
        }

        $record = [
            'employee_number' => $employeeNumber,
            'employee_name' => $employeeName !== '' ? $employeeName : ($existing['employee_name'] ?? ''),
            'position' => $position !== '' ? $position : ($existing['position'] ?? ''),
            'department_id' => $departmentId,
            'department_name' => $departmentName !== '' ? $departmentName : ($existing['department_name'] ?? 'Unassigned'),
            'date' => $date,
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'clock_in_photo' => $existing['clock_in_photo'] ?? '',
            'status' => $clockIn !== '' && $clockOut !== '' ? 'Complete' : 'Incomplete',
        ];

        $records[$date][$employeeNumber] = merge_attendance_flags($record);

        $imported++;
    }

    if ($imported > 0) {
        ksort($records);
        write_attendance($records);
    }

    return [
        'ok' => $imported > 0,
        'message' => $imported . ' attendance record' . ($imported === 1 ? '' : 's') . ' imported. ' . $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' skipped.',
    ];
}

function import_employees_from_upload(array $file): array
{
    $spreadsheet = import_spreadsheet_rows($file);

    if (!$spreadsheet['ok']) {
        return $spreadsheet;
    }

    $rows = $spreadsheet['rows'];
    $headerIndex = null;
    $columns = [];

    foreach ($rows as $index => $row) {
        $keys = array_map(static fn (string $header): string => import_header_key($header), $row);

        foreach ($keys as $columnIndex => $key) {
            $columns[$key] = $columnIndex;
        }

        if (isset($columns['employeenumber'], $columns['employeename'])) {
            $headerIndex = $index;
            break;
        }

        $columns = [];
    }

    if ($headerIndex === null) {
        return ['ok' => false, 'message' => 'The sheet needs Employee Number and Employee Name columns.'];
    }

    $imported = 0;
    $skipped = 0;

    foreach (array_slice($rows, $headerIndex + 1) as $row) {
        $employeeNumber = normalize_employee_number($row[$columns['employeenumber']] ?? '');
        $employeeName = import_cell_value($row[$columns['employeename']] ?? '');
        $position = import_cell_value($row[$columns['position'] ?? -1] ?? '');
        $departmentName = import_cell_value($row[$columns['department'] ?? -1] ?? '');
        $departmentId = '';

        if ($departmentName !== '') {
            $department = ensure_department($departmentName);
            $departmentId = $department['department_id'] ?? '';
        }

        $result = register_employee($employeeNumber, $employeeName, $departmentId, $position);

        if ($result['ok']) {
            $imported++;
        } else {
            $skipped++;
        }
    }

    return [
        'ok' => $imported > 0,
        'message' => $imported . ' employee' . ($imported === 1 ? '' : 's') . ' imported. ' . $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' skipped.',
    ];
}

function find_attendance_record(string $date, string $employeeNumber): ?array
{
    $date = import_date_value($date);
    $employeeNumber = normalize_employee_number($employeeNumber);

    if ($date === '' || $employeeNumber === '') {
        return null;
    }

    $stmt = db()->prepare(
        'SELECT * FROM attendance WHERE attendance_date = :attendance_date AND employee_number = :employee_number LIMIT 1'
    );
    $stmt->execute([
        'attendance_date' => $date,
        'employee_number' => $employeeNumber,
    ]);
    $row = $stmt->fetch();

    return $row !== false ? attendance_row_to_record($row) : null;
}

function ensure_attendance_override_table(PDO $pdo): bool
{
    static $ensured = null;

    if ($ensured !== null) {
        return $ensured;
    }

    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS attendance_overrides (
                override_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                employee_number VARCHAR(50) NOT NULL,
                attendance_date DATE NOT NULL,
                action_type VARCHAR(30) NOT NULL DEFAULT \'override\',
                previous_clock_in TIME NULL,
                previous_clock_out TIME NULL,
                previous_status VARCHAR(20) NULL,
                new_clock_in TIME NULL,
                new_clock_out TIME NULL,
                new_status VARCHAR(20) NOT NULL DEFAULT \'Complete\',
                waived_flags TINYINT(1) NOT NULL DEFAULT 0,
                reason VARCHAR(255) NOT NULL DEFAULT \'\',
                overridden_by VARCHAR(60) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_overrides_emp_date (employee_number, attendance_date),
                KEY idx_overrides_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $ensured = true;
    } catch (Throwable) {
        $ensured = db_table_exists($pdo, 'attendance_overrides');
    }

    return $ensured;
}

function log_attendance_override(PDO $pdo, array $entry): void
{
    if (!ensure_attendance_override_table($pdo)) {
        return;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO attendance_overrides (
                employee_number, attendance_date, action_type,
                previous_clock_in, previous_clock_out, previous_status,
                new_clock_in, new_clock_out, new_status,
                waived_flags, reason, overridden_by
             ) VALUES (
                :employee_number, :attendance_date, :action_type,
                :previous_clock_in, :previous_clock_out, :previous_status,
                :new_clock_in, :new_clock_out, :new_status,
                :waived_flags, :reason, :overridden_by
             )'
        );
        $stmt->execute([
            'employee_number' => (string) ($entry['employee_number'] ?? ''),
            'attendance_date' => (string) ($entry['attendance_date'] ?? ''),
            'action_type' => (string) ($entry['action_type'] ?? 'override'),
            'previous_clock_in' => ($entry['previous_clock_in'] ?? '') !== '' ? $entry['previous_clock_in'] : null,
            'previous_clock_out' => ($entry['previous_clock_out'] ?? '') !== '' ? $entry['previous_clock_out'] : null,
            'previous_status' => ($entry['previous_status'] ?? '') !== '' ? $entry['previous_status'] : null,
            'new_clock_in' => ($entry['new_clock_in'] ?? '') !== '' ? $entry['new_clock_in'] : null,
            'new_clock_out' => ($entry['new_clock_out'] ?? '') !== '' ? $entry['new_clock_out'] : null,
            'new_status' => (string) ($entry['new_status'] ?? 'Incomplete'),
            'waived_flags' => !empty($entry['waived_flags']) ? 1 : 0,
            'reason' => substr(trim((string) ($entry['reason'] ?? '')), 0, 255),
            'overridden_by' => substr(trim((string) ($entry['overridden_by'] ?? '')), 0, 60),
        ]);
    } catch (Throwable) {
        // Non-fatal: audit logging should never block an attendance override.
    }
}

function recent_attendance_overrides(int $limit = 30, string $departmentId = ''): array
{
    $pdo = db();
    if (!db_table_exists($pdo, 'attendance_overrides')) {
        return [];
    }

    $departmentId = normalize_department_id($departmentId);
    $sql = 'SELECT o.*, e.employee_name, e.department_id, d.department_name
            FROM attendance_overrides o
            LEFT JOIN employees e ON e.employee_number = o.employee_number
            LEFT JOIN departments d ON d.department_id = e.department_id';
    $params = [];

    if ($departmentId !== '') {
        $sql .= ' WHERE e.department_id = :department_id';
        $params['department_id'] = $departmentId;
    }

    $sql .= ' ORDER BY o.created_at DESC, o.override_id DESC LIMIT :limit';

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();

    return array_map(static function (array $row): array {
        return [
            'override_id' => (int) $row['override_id'],
            'employee_number' => (string) $row['employee_number'],
            'employee_name' => (string) ($row['employee_name'] ?? $row['employee_number']),
            'department_name' => (string) ($row['department_name'] ?? 'Unassigned'),
            'attendance_date' => (string) $row['attendance_date'],
            'action_type' => (string) $row['action_type'],
            'previous_clock_in' => (string) ($row['previous_clock_in'] ?? ''),
            'previous_clock_out' => (string) ($row['previous_clock_out'] ?? ''),
            'previous_status' => (string) ($row['previous_status'] ?? ''),
            'new_clock_in' => (string) ($row['new_clock_in'] ?? ''),
            'new_clock_out' => (string) ($row['new_clock_out'] ?? ''),
            'new_status' => (string) ($row['new_status'] ?? ''),
            'waived_flags' => (bool) ($row['waived_flags'] ?? false),
            'reason' => (string) ($row['reason'] ?? ''),
            'overridden_by' => (string) ($row['overridden_by'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }, $stmt->fetchAll());
}

function incomplete_attendance_records(?string $date = null, string $departmentId = '', int $daysBack = 14): array
{
    $pdo = db();
    $departmentId = normalize_department_id($departmentId);
    $conditions = ["a.status = 'Incomplete'"];
    $params = [];

    if ($date !== null && $date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $conditions[] = 'a.attendance_date = :attendance_date';
        $params['attendance_date'] = $date;
    } else {
        $since = date('Y-m-d', strtotime('-' . max(1, $daysBack) . ' days'));
        $conditions[] = 'a.attendance_date >= :since_date';
        $params['since_date'] = $since;
    }

    if ($departmentId !== '') {
        $conditions[] = '(a.department_id = :department_id OR e.department_id = :department_id_emp)';
        $params['department_id'] = $departmentId;
        $params['department_id_emp'] = $departmentId;
    }

    $sql = 'SELECT a.*, COALESCE(NULLIF(a.employee_name, \'\'), e.employee_name) AS resolved_name,
                   COALESCE(NULLIF(a.position, \'\'), e.position) AS resolved_position,
                   COALESCE(a.department_id, e.department_id) AS resolved_dept_id,
                   COALESCE(NULLIF(a.department_name, \'\'), d.department_name, \'Unassigned\') AS resolved_dept_name
            FROM attendance a
            LEFT JOIN employees e ON e.employee_number = a.employee_number
            LEFT JOIN departments d ON d.department_id = COALESCE(a.department_id, e.department_id)
            WHERE ' . implode(' AND ', $conditions) . '
            ORDER BY a.attendance_date DESC, a.employee_number ASC
            LIMIT 250';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $records = [];
    foreach ($stmt->fetchAll() as $row) {
        $record = attendance_row_to_record($row);
        if ($record['employee_name'] === '') {
            $record['employee_name'] = (string) ($row['resolved_name'] ?? '');
        }
        if ($record['position'] === '') {
            $record['position'] = (string) ($row['resolved_position'] ?? '');
        }
        if ($record['department_id'] === '' && !empty($row['resolved_dept_id'])) {
            $record['department_id'] = (string) $row['resolved_dept_id'];
            $record['department_name'] = (string) ($row['resolved_dept_name'] ?? 'Unassigned');
        }
        $records[] = $record;
    }

    return $records;
}

function override_attendance_record(array $input, string $performedBy, ?string $scopedDepartmentId = null): array
{
    $mode = strtolower(trim((string) ($input['mode'] ?? 'override')));
    if (!in_array($mode, ['add', 'complete', 'override'], true)) {
        $mode = 'override';
    }

    $employeeNumber = normalize_employee_number((string) ($input['employee_number'] ?? ''));
    $date = import_date_value((string) ($input['date'] ?? ''));
    $clockIn = import_time_value((string) ($input['clock_in'] ?? ''));
    $clockOut = import_time_value((string) ($input['clock_out'] ?? ''));
    $statusOverride = trim((string) ($input['status_override'] ?? 'auto'));
    if (!in_array($statusOverride, ['auto', 'Complete', 'Incomplete'], true)) {
        $statusOverride = 'auto';
    }
    $waiveLate = !empty($input['waive_late']);
    $waiveEarlyOut = !empty($input['waive_early_out']);
    $allowReplace = !empty($input['allow_replace']);
    $reason = substr(trim((string) ($input['reason'] ?? '')), 0, 255);
    $performedBy = trim($performedBy);

    if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber)) {
        return ['ok' => false, 'message' => 'Select a valid registered employee.'];
    }

    $employee = find_employee($employeeNumber);
    if ($employee === null) {
        return ['ok' => false, 'message' => 'This employee number is not registered.'];
    }

    if ($scopedDepartmentId !== null) {
        $scopedDept = normalize_department_id($scopedDepartmentId);
        $empDept = normalize_department_id((string) ($employee['department_id'] ?? ''));
        if ($scopedDept === '' || $empDept !== $scopedDept) {
            return ['ok' => false, 'message' => 'You can only manage attendance for employees in your assigned department.'];
        }
    }

    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['ok' => false, 'message' => 'Enter a valid attendance date.'];
    }

    $pdo = db();
    // Ensure audit table exists outside the write transaction (DDL causes implicit commit in MySQL).
    ensure_attendance_override_table($pdo);

    $pdo->beginTransaction();

    try {
        $existingStmt = $pdo->prepare(
            'SELECT * FROM attendance WHERE employee_number = :employee_number AND attendance_date = :attendance_date FOR UPDATE'
        );
        $existingStmt->execute([
            'employee_number' => $employeeNumber,
            'attendance_date' => $date,
        ]);
        $existingRow = $existingStmt->fetch();
        $existing = $existingRow !== false ? attendance_row_to_record($existingRow) : null;

        if ($mode === 'add' && $existing !== null && !$allowReplace) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => 'An attendance record already exists for ' . $employee['employee_name'] . ' on ' . $date . '. Check "Replace existing record" or use Override instead.',
            ];
        }

        if ($mode === 'complete') {
            if ($clockIn === '' && $existing !== null) {
                $clockIn = (string) ($existing['clock_in'] ?? '');
            }
            if ($clockIn === '') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Enter a clock-in time before completing this attendance record.'];
            }
            if ($clockOut === '') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Enter a clock-out time to complete this attendance record.'];
            }
            $statusOverride = 'Complete';
        }

        if ($clockIn === '' && $clockOut !== '') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Clock in must be set before clock out.'];
        }

        if ($clockIn === '' && $clockOut === '' && $statusOverride === 'auto') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Enter a clock-in time (or choose an explicit status override).'];
        }

        if ($clockIn !== '' && $clockOut !== '' && strtotime($date . ' ' . $clockOut) < strtotime($date . ' ' . $clockIn)) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Clock out cannot be earlier than clock in.'];
        }

        $finalStatus = $statusOverride !== 'auto'
            ? $statusOverride
            : (($clockIn !== '' && $clockOut !== '') ? 'Complete' : 'Incomplete');

        $flags = attendance_flags_for_times($date, $clockIn, $clockOut);
        if ($waiveLate) {
            unset($flags['late'], $flags['late_minutes']);
        }
        if ($waiveEarlyOut) {
            unset($flags['early_out'], $flags['early_out_minutes']);
        }

        $record = [
            'employee_number' => $employeeNumber,
            'employee_name' => (string) ($employee['employee_name'] ?? ''),
            'position' => (string) ($employee['position'] ?? ''),
            'department_id' => (string) ($employee['department_id'] ?? ''),
            'department_name' => (string) ($employee['department_name'] ?? 'Unassigned'),
            'date' => $date,
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'clock_in_photo' => (string) ($existing['clock_in_photo'] ?? ''),
            'clock_in_latitude' => $existing['clock_in_latitude'] ?? null,
            'clock_in_longitude' => $existing['clock_in_longitude'] ?? null,
            'clock_in_accuracy_m' => $existing['clock_in_accuracy_m'] ?? null,
            'status' => $finalStatus,
            'flags' => $flags,
        ];

        write_attendance_record($pdo, $date, $employeeNumber, $record);

        $actionLabel = $mode;
        if ($mode === 'add' && $existing !== null) {
            $actionLabel = 'override';
        }

        log_attendance_override($pdo, [
            'employee_number' => $employeeNumber,
            'attendance_date' => $date,
            'action_type' => $actionLabel,
            'previous_clock_in' => $existing['clock_in'] ?? '',
            'previous_clock_out' => $existing['clock_out'] ?? '',
            'previous_status' => $existing['status'] ?? '',
            'new_clock_in' => $clockIn,
            'new_clock_out' => $clockOut,
            'new_status' => $finalStatus,
            'waived_flags' => $waiveLate || $waiveEarlyOut,
            'reason' => $reason,
            'overridden_by' => $performedBy,
        ]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    $verb = match ($mode) {
        'add' => $existing !== null ? 'overridden' : 'added',
        'complete' => 'completed',
        default => 'overridden',
    };

    return [
        'ok' => true,
        'message' => 'Attendance ' . $verb . ' for ' . $employee['employee_name'] . ' (' . $employeeNumber . ') on ' . $date . ' — Status: ' . $finalStatus . '.',
        'record' => $record,
    ];
}

function update_attendance_record(
    string $originalDate,
    string $originalEmployeeNumber,
    string $employeeNumber,
    string $employeeName,
    string $position,
    string $departmentId,
    string $date,
    string $clockIn,
    string $clockOut
): array {
    $originalDate = import_date_value($originalDate);
    $originalEmployeeNumber = normalize_employee_number($originalEmployeeNumber);
    $employeeNumber = normalize_employee_number($employeeNumber);
    $employeeName = normalize_person_name($employeeName);
    $position = normalize_position($position);
    $departmentId = normalize_department_id($departmentId);
    $date = import_date_value($date);
    $clockIn = import_time_value($clockIn);
    $clockOut = import_time_value($clockOut);

    if ($originalDate === '' || $originalEmployeeNumber === '') {
        return ['ok' => false, 'message' => 'Attendance record was not found.'];
    }

    if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber)) {
        return ['ok' => false, 'message' => 'Enter a valid employee number.'];
    }

    if ($employeeName === '' || !preg_match('/^[A-Za-z .\'-]{2,100}$/', $employeeName)) {
        return ['ok' => false, 'message' => 'Enter a valid employee name.'];
    }

    if ($position !== '' && !preg_match('/^[A-Za-z0-9 &.,\'\/()-]{2,100}$/', $position)) {
        return ['ok' => false, 'message' => 'Enter a valid position.'];
    }

    if ($date === '') {
        return ['ok' => false, 'message' => 'Enter a valid attendance date.'];
    }

    if ($clockIn === '' && $clockOut !== '') {
        return ['ok' => false, 'message' => 'Clock in must be set before clock out.'];
    }

    if ($clockIn !== '' && $clockOut !== '' && strtotime($date . ' ' . $clockOut) < strtotime($date . ' ' . $clockIn)) {
        return ['ok' => false, 'message' => 'Clock out cannot be earlier than clock in.'];
    }

    $department = $departmentId !== '' ? find_department($departmentId) : null;

    if ($departmentId !== '' && $department === null) {
        return ['ok' => false, 'message' => 'Select a registered department.'];
    }

    if ($employeeNumber !== $originalEmployeeNumber && find_employee($employeeNumber) === null) {
        return ['ok' => false, 'message' => 'Target employee number is not registered.'];
    }

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $existingStmt = $pdo->prepare(
            'SELECT * FROM attendance WHERE attendance_date = :attendance_date AND employee_number = :employee_number FOR UPDATE'
        );
        $existingStmt->execute([
            'attendance_date' => $originalDate,
            'employee_number' => $originalEmployeeNumber,
        ]);
        $existingRow = $existingStmt->fetch();

        if ($existingRow === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Attendance record was not found.'];
        }

        $existing = attendance_row_to_record($existingRow);
        $keyChanged = $date !== $originalDate || $employeeNumber !== $originalEmployeeNumber;

        if ($keyChanged) {
            $conflictStmt = $pdo->prepare(
                'SELECT 1 FROM attendance WHERE attendance_date = :attendance_date AND employee_number = :employee_number LIMIT 1'
            );
            $conflictStmt->execute([
                'attendance_date' => $date,
                'employee_number' => $employeeNumber,
            ]);
            if ($conflictStmt->fetchColumn() !== false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Another attendance record already exists for that employee on ' . $date . '.'];
            }
        }

        $record = merge_attendance_flags([
            'employee_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $department['department_id'] ?? '',
            'department_name' => $department['department_name'] ?? 'Unassigned',
            'date' => $date,
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'clock_in_photo' => $existing['clock_in_photo'] ?? '',
            'clock_in_latitude' => $existing['clock_in_latitude'] ?? null,
            'clock_in_longitude' => $existing['clock_in_longitude'] ?? null,
            'clock_in_accuracy_m' => $existing['clock_in_accuracy_m'] ?? null,
            'status' => $clockIn !== '' && $clockOut !== '' ? 'Complete' : 'Incomplete',
        ]);

        if ($keyChanged) {
            $pdo->prepare(
                'DELETE FROM attendance WHERE attendance_date = :attendance_date AND employee_number = :employee_number'
            )->execute([
                'attendance_date' => $originalDate,
                'employee_number' => $originalEmployeeNumber,
            ]);
        }

        write_attendance_record($pdo, $date, $employeeNumber, $record);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return ['ok' => true, 'message' => 'Attendance record updated successfully.'];
}

function delete_attendance_record(string $date, string $employeeNumber): array
{
    $date = import_date_value($date);
    $employeeNumber = normalize_employee_number($employeeNumber);

    if ($date === '' || $employeeNumber === '') {
        return ['ok' => false, 'message' => 'Attendance record was not found.'];
    }

    $stmt = db()->prepare(
        'DELETE FROM attendance WHERE attendance_date = :attendance_date AND employee_number = :employee_number'
    );
    $stmt->execute([
        'attendance_date' => $date,
        'employee_number' => $employeeNumber,
    ]);

    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'message' => 'Attendance record was not found.'];
    }

    return ['ok' => true, 'message' => 'Attendance record deleted successfully.'];
}

function save_clock_in_photo(string $photoData, string $employeeNumber, string $date, string $time = ''): string
{
    if (!preg_match('/^data:image\/(png|jpeg);base64,([A-Za-z0-9+\/=]+)$/', $photoData, $matches)) {
        throw new InvalidArgumentException('Please capture a clear photo before clocking in.');
    }

    $extension = $matches[1] === 'jpeg' ? 'jpg' : 'png';
    $binary = base64_decode($matches[2], true);

    if ($binary === false || strlen($binary) < 1000) {
        throw new InvalidArgumentException('Please capture a clear photo before clocking in.');
    }

    if (strlen($binary) > 3 * 1024 * 1024) {
        throw new InvalidArgumentException('The captured photo is too large. Please retake it.');
    }

    $safeEmployee = preg_replace('/[^A-Za-z0-9-]+/', '-', $employeeNumber) ?: 'employee';
    $safeTime = preg_replace('/[^0-9]+/', '', $time) ?: date('His');
    $filename = $date . '-' . $safeEmployee . '-' . $safeTime . '-' . bin2hex(random_bytes(3)) . '.' . $extension;
    $path = PHOTOS_DIR . '/' . $filename;

    if (file_put_contents($path, $binary) === false) {
        throw new RuntimeException('Unable to save the attendance photo.');
    }

    return 'storage/photos/' . $filename;
}

function delete_clock_in_photo_file(string $relativePath): void
{
    $relativePath = trim($relativePath);

    if ($relativePath === '' || !str_starts_with($relativePath, 'storage/photos/')) {
        return;
    }

    $absolutePath = __DIR__ . '/' . $relativePath;

    if (is_file($absolutePath)) {
        @unlink($absolutePath);
    }
}

function format_minutes_duration(int $minutes): string
{
    $minutes = max(0, $minutes);
    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    if ($hours === 0) {
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's');
    }

    if ($remainingMinutes === 0) {
        return $hours . ' hour' . ($hours === 1 ? '' : 's');
    }

    return $hours . ' hour' . ($hours === 1 ? '' : 's') . ' ' . $remainingMinutes . ' minute' . ($remainingMinutes === 1 ? '' : 's');
}

function record_attendance_action(string $employeeNumber, string $action, string $photoData = '', ?DateTimeInterface $recordedAt = null, ?array $clockInLocation = null, ?string $deviceId = null): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);

    if ($employeeNumber === '' || !preg_match('/^[A-Z0-9-]{2,30}$/', $employeeNumber)) {
        return ['ok' => false, 'message' => 'Enter a valid employee number.'];
    }

    if (!in_array($action, ['clock_in', 'clock_out'], true)) {
        return ['ok' => false, 'message' => 'Invalid attendance action.'];
    }

    $employee = find_employee($employeeNumber);

    if ($employee === null) {
        return ['ok' => false, 'message' => 'This employee number is not registered. Please contact admin.'];
    }

    $employeeName = $employee['employee_name'];
    $position = $employee['position'] ?? '';
    $departmentId = $employee['department_id'] ?? '';
    $departmentName = $employee['department_name'] ?? 'Unassigned';
    $recordedAt ??= new DateTimeImmutable('now');

    if ($action === 'clock_in') {
        $deviceValidation = validate_registered_device((string) ($deviceId ?? ''));
        if (!$deviceValidation['ok']) {
            return ['ok' => false, 'message' => (string) ($deviceValidation['message'] ?? 'This phone is not registered for attendance.')];
        }
    }
    $date = $recordedAt->format('Y-m-d');
    $time = $recordedAt->format('H:i:s');

    $savedClockInPhoto = '';
    $validLocation = null;

    if ($action === 'clock_in') {
        $geofenceValidation = validate_clock_in_geofence($clockInLocation);

        if (!$geofenceValidation['ok']) {
            return ['ok' => false, 'message' => (string) ($geofenceValidation['message'] ?? 'Unable to validate clock-in location.')];
        }

        $validLocation = $geofenceValidation['location'] ?? null;

        try {
            $savedClockInPhoto = save_clock_in_photo($photoData, $employeeNumber, $date, $time);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }
    }

    // Row-level transaction: locks/reads/writes only this employee's row for this date,
    // instead of the full attendance table (avoids O(n) rewrite per clock action).
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $existingStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_number = :employee_number AND attendance_date = :attendance_date FOR UPDATE');
        $existingStmt->execute(['employee_number' => $employeeNumber, 'attendance_date' => $date]);
        $existingRow = $existingStmt->fetch();

        $record = $existingRow !== false ? attendance_row_to_record($existingRow) : merge_attendance_flags([
            'employee_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $departmentId,
            'department_name' => $departmentName,
            'date' => $date,
            'clock_in' => '',
            'clock_out' => '',
            'clock_in_photo' => '',
            'status' => 'Incomplete',
        ]);

        $record['employee_name'] = $employeeName;
        $record['position'] = $position;
        $record['department_id'] = $departmentId;
        $record['department_name'] = $departmentName;

        if ($action === 'clock_in') {
            if ($record['clock_in'] !== '') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This employee has already clocked in today.'];
            }

            $record['clock_in_photo'] = $savedClockInPhoto;

            if (is_array($validLocation)) {
                $record['clock_in_latitude'] = $validLocation['latitude'] ?? null;
                $record['clock_in_longitude'] = $validLocation['longitude'] ?? null;
                $record['clock_in_accuracy_m'] = $validLocation['accuracy_meters'] ?? null;
            }

            $record['clock_in'] = $time;
            $clockInFlags = attendance_flags_for_times($date, $time, '');
            $lateMinutes = (int) ($clockInFlags['late_minutes'] ?? 0);
            $message = 'Clock in recorded for ' . $employeeName . ' at ' . $time . '.';
            $title = 'Welcome to work';
            $body = 'Welcome to work this morning. Your clock in has been recorded successfully.';

            if ($lateMinutes > 0) {
                $lateDuration = format_minutes_duration($lateMinutes);
                $title = 'Clock in recorded';
                $body = 'Clock in recorded. You are late by ' . $lateDuration . '.';
            }
        } else {
            if ($record['clock_in'] === '') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'You must clock in first before you can clock out.'];
            }

            if ($record['clock_out'] !== '') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This employee has already clocked out today.'];
            }

            $record['clock_out'] = $time;
            $message = 'Clock out recorded for ' . $employeeName . ' at ' . $time . '.';
            $title = 'Safe trip home';
            $body = 'Have a safe trip home. Goodbye, and it was nice having you at work today.';
        }

        $record['status'] = $record['clock_in'] !== '' && $record['clock_out'] !== '' ? 'Complete' : 'Incomplete';
        $record = merge_attendance_flags($record);

        write_attendance_record($pdo, $date, $employeeNumber, $record);
        $pdo->commit();

        $lateMinutesResult = 0;
        $lateDurationResult = '';

        if ($action === 'clock_in') {
            $lateMinutesResult = (int) ($record['flags']['late_minutes'] ?? 0);
            $lateDurationResult = $lateMinutesResult > 0 ? format_minutes_duration($lateMinutesResult) : '';
        }

        $result = [
            'ok' => true,
            'message' => $message,
            'title' => $title,
            'body' => $body,
            'employee_number' => $employeeNumber,
            'employee_name' => $employeeName,
            'position' => $position,
            'department_id' => $departmentId,
            'department_name' => $departmentName,
            'time' => $time,
            'action' => $action,
            'is_late' => $action === 'clock_in' && $lateMinutesResult > 0,
            'late_minutes' => $lateMinutesResult,
            'late_duration' => $lateDurationResult,
        ];
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    if (!$result['ok'] && $savedClockInPhoto !== '') {
        delete_clock_in_photo_file($savedClockInPhoto);
    }

    return $result;
}

function employee_attendance_action(string $employeeNumber, string $action, string $photoData = '', ?array $clockInLocation = null, ?string $deviceId = null): array
{
    return record_attendance_action($employeeNumber, $action, $photoData, null, $clockInLocation, $deviceId);
}

function sync_offline_attendance(array $items): array
{
    $prepared = [];
    $results = [];

    foreach ($items as $index => $item) {
        $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
        $recordedAtValue = is_array($item) ? (string) ($item['recorded_at'] ?? '') : '';
        $recordedAt = null;

        if ($recordedAtValue !== '') {
            try {
                $recordedAt = (new DateTimeImmutable($recordedAtValue))
                    ->setTimezone(new DateTimeZone(date_default_timezone_get()));
            } catch (Exception) {
                $recordedAt = null;
            }
        }

        if (!$recordedAt) {
            $results[] = [
                'id' => $id,
                'ok' => false,
                'message' => 'Offline record has an invalid time.',
            ];
            continue;
        }

        $prepared[] = [
            'id' => $id,
            'item' => $item,
            'recorded_at' => $recordedAt,
            'index' => $index,
        ];
    }

    usort($prepared, static function (array $a, array $b): int {
        /** @var DateTimeInterface $aTime */
        $aTime = $a['recorded_at'];
        /** @var DateTimeInterface $bTime */
        $bTime = $b['recorded_at'];

        $timeCompare = $aTime->getTimestamp() <=> $bTime->getTimestamp();

        if ($timeCompare !== 0) {
            return $timeCompare;
        }

        $aAction = (string) (($a['item']['action'] ?? ''));
        $bAction = (string) (($b['item']['action'] ?? ''));

        if ($aAction !== $bAction) {
            if ($aAction === 'clock_in') {
                return -1;
            }

            if ($bAction === 'clock_in') {
                return 1;
            }
        }

        return $a['index'] <=> $b['index'];
    });

    foreach ($prepared as $entry) {
        $item = $entry['item'];
        /** @var DateTimeInterface $recordedAt */
        $recordedAt = $entry['recorded_at'];
        $id = $entry['id'];

        $result = record_attendance_action(
            (string) ($item['employee_number'] ?? ''),
            (string) ($item['action'] ?? ''),
            (string) ($item['clock_in_photo'] ?? ''),
            $recordedAt,
            is_array($item['clock_in_location'] ?? null) ? $item['clock_in_location'] : null,
            (string) ($item['device_id'] ?? '')
        );

        $results[] = [
            'id' => $id,
            'ok' => $result['ok'],
            'message' => $result['message'],
        ];
    }

    return $results;
}

/**
 * Single-date attendance rows via the indexed attendance_date column,
 * instead of pulling the full history table (used by dashboard/live endpoints).
 */
function attendance_records_for_date(string $date): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return [];
    }

    $stmt = db()->prepare('SELECT * FROM attendance WHERE attendance_date = :attendance_date ORDER BY employee_number');
    $stmt->execute(['attendance_date' => $date]);

    $dayRecords = [];

    foreach ($stmt->fetchAll() as $row) {
        $dayRecords[(string) $row['employee_number']] = attendance_row_to_record($row);
    }

    return $dayRecords;
}

/**
 * Most recently changed attendance rows (by updated_at) for dashboard "recent
 * activity" feeds, avoiding a full-table read + in-PHP sort on every poll.
 */
function recent_attendance_activity(int $limit = 6): array
{
    $stmt = db()->prepare('SELECT * FROM attendance ORDER BY updated_at DESC LIMIT :limit');
    $stmt->bindValue('limit', max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();

    $activity = [];

    foreach ($stmt->fetchAll() as $row) {
        $record = attendance_row_to_record($row);
        $time = $record['clock_out'] !== '' ? $record['clock_out'] : $record['clock_in'];

        if ($time === '') {
            continue;
        }

        $activity[] = [
            'employee_name' => $record['employee_name'] !== '' ? $record['employee_name'] : $record['employee_number'],
            'department_name' => $record['department_name'] !== '' ? $record['department_name'] : 'Unassigned',
            'date' => $record['date'],
            'clock_in' => $record['clock_in'],
            'clock_out' => $record['clock_out'],
        ];
    }

    return $activity;
}

function attendance_for_date(string $date, string $departmentId = ''): array
{
    $dayRecords = attendance_records_for_date($date);
    $employees = read_employees();
    $departmentId = normalize_department_id($departmentId);

    foreach ($dayRecords as $index => $record) {
        $employeeNumber = $record['employee_number'] ?? '';

        if (isset($employees[$employeeNumber])) {
            if (($record['employee_name'] ?? '') === '') {
                $dayRecords[$index]['employee_name'] = $employees[$employeeNumber]['employee_name'];
            }

            if (($record['department_id'] ?? '') === '') {
                $dayRecords[$index]['department_id'] = $employees[$employeeNumber]['department_id'] ?? '';
                $dayRecords[$index]['department_name'] = $employees[$employeeNumber]['department_name'] ?? 'Unassigned';
            }

            if (($record['position'] ?? '') === '') {
                $dayRecords[$index]['position'] = $employees[$employeeNumber]['position'] ?? '';
            }
        }
    }

    if ($departmentId !== '') {
        $dayRecords = array_filter($dayRecords, static function (array $record) use ($departmentId): bool {
            return ($record['department_id'] ?? '') === $departmentId;
        });
    }

    usort($dayRecords, static function (array $a, array $b): int {
        $departmentCompare = strcmp($a['department_name'] ?? '', $b['department_name'] ?? '');
        return $departmentCompare !== 0 ? $departmentCompare : strcmp($a['employee_number'], $b['employee_number']);
    });

    return $dayRecords;
}

function attendance_for_month(string $month, string $departmentId = ''): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return [];
    }

    $records = read_attendance();
    $monthRecords = [];

    foreach ($records as $date => $_dayRecords) {
        if (!str_starts_with((string) $date, $month . '-')) {
            continue;
        }

        $dayRecords = attendance_for_date((string) $date, $departmentId);

        if (count($dayRecords) > 0) {
            $monthRecords[$date] = $dayRecords;
        } else {
            $monthRecords[$date] = [];
        }
    }

    ksort($monthRecords);

    return $monthRecords;
}

function all_attendance_dates(): array
{
    $records = read_attendance();
    $dates = array_keys($records);
    rsort($dates);

    return $dates;
}

function worked_hours(array $record): string
{
    if (($record['clock_in'] ?? '') === '' || ($record['clock_out'] ?? '') === '') {
        return '';
    }

    $start = strtotime($record['date'] . ' ' . $record['clock_in']);
    $end = strtotime($record['date'] . ' ' . $record['clock_out']);

    if (!$start || !$end || $end < $start) {
        return '';
    }

    $minutes = (int) floor(($end - $start) / 60);
    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    return sprintf('%02d:%02d', $hours, $remainingMinutes);
}

function employee_clock_in_status(string $employeeNumber, ?string $date = null): array
{
    $employeeNumber = normalize_employee_number($employeeNumber);
    $date ??= date('Y-m-d');

    if ($employeeNumber === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['clocked_in' => false, 'clocked_out' => false, 'date' => $date];
    }

    $stmt = db()->prepare('SELECT clock_in, clock_out FROM attendance WHERE employee_number = :employee_number AND attendance_date = :attendance_date');
    $stmt->execute(['employee_number' => $employeeNumber, 'attendance_date' => $date]);
    $row = $stmt->fetch();

    return [
        'clocked_in' => $row !== false && ($row['clock_in'] ?? '') !== '' && $row['clock_in'] !== null,
        'clocked_out' => $row !== false && ($row['clock_out'] ?? '') !== '' && $row['clock_out'] !== null,
        'date' => $date,
    ];
}

/**
 * Bulk status lookup for every employee on a given date in a single indexed
 * query, instead of one full-table read per employee (used by index.php).
 */
function attendance_status_map_for_date(string $date): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return [];
    }

    $stmt = db()->prepare('SELECT employee_number, clock_in, clock_out FROM attendance WHERE attendance_date = :attendance_date');
    $stmt->execute(['attendance_date' => $date]);

    $statusByEmployee = [];

    foreach ($stmt->fetchAll() as $row) {
        $statusByEmployee[(string) $row['employee_number']] = [
            'clocked_in' => ($row['clock_in'] ?? '') !== '' && $row['clock_in'] !== null,
            'clocked_out' => ($row['clock_out'] ?? '') !== '' && $row['clock_out'] !== null,
            'date' => $date,
        ];
    }

    return $statusByEmployee;
}
