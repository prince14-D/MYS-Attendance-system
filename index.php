<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$result = null;
$employeeDirectory = all_employees();
$geofencePublicSettings = geofence_public_settings();
$today = date('Y-m-d');
$attendanceStatusToday = attendance_status_map_for_date($today);
$employeeClockStatusDirectory = [];

foreach ($employeeDirectory as $employee) {
    $employeeNumber = (string) ($employee['employee_number'] ?? '');

    if ($employeeNumber === '') {
        continue;
    }

    $employeeClockStatusDirectory[$employeeNumber] = $attendanceStatusToday[$employeeNumber]
        ?? ['clocked_in' => false, 'clocked_out' => false, 'date' => $today];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $clockInLocation = null;

    if (isset($_POST['clock_in_location']) && is_array($_POST['clock_in_location'])) {
        $clockInLocation = $_POST['clock_in_location'];
    } elseif (
        isset($_POST['clock_in_latitude']) || isset($_POST['clock_in_longitude']) || isset($_POST['clock_in_accuracy_m'])
    ) {
        $clockInLocation = [
            'latitude' => $_POST['clock_in_latitude'] ?? null,
            'longitude' => $_POST['clock_in_longitude'] ?? null,
            'accuracy_meters' => $_POST['clock_in_accuracy_m'] ?? null,
        ];
    }

    $result = employee_attendance_action(
        $_POST['employee_number'] ?? '',
        $_POST['action'] ?? '',
        $_POST['clock_in_photo'] ?? '',
        is_array($clockInLocation) ? $clockInLocation : null,
        (string) ($_POST['device_id'] ?? '')
    );
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#123f7a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="MYS Attendance">
    <title><?= h(APP_NAME) ?></title>
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="icon" href="assets/app-icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="assets/app-icon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/styles.css?v=20261126-1">
    <script src="assets/offline-sync.js?v=20261126-1"></script>
</head>
<body>
    <main class="page">
        <header class="topbar">
            <div class="brand-lockup">
                <img class="brand-mark" src="assets/app-icon.svg" alt="" aria-hidden="true">
                <div>
                    <div class="brand-kicker">Ministry of Youth &amp; Sports</div>
                    <div class="brand"><?= h(APP_NAME) ?></div>
                </div>
            </div>
            <nav class="nav-links" aria-label="Main navigation">
                <a href="submit_excuse.php">Submit Excuse</a>
                <a href="admin.php">Admin Login</a>
            </nav>
        </header>

        <section class="hero">
            <div class="clock-panel bootstrap-home-clock-panel">
                <div class="time-area bootstrap-home-time-area">
                    <div class="clock-kicker-badge"><span class="clock-kicker-dot" aria-hidden="true"></span>Official Attendance Terminal</div>
                    <div class="clock-time-center">
                        <div class="date-label" id="currentDate"><?= h(date('l, F j, Y')) ?></div>
                        <div class="live-time" id="currentTime"><?= h(date('H:i:s')) ?></div>
                    </div>
                    <div class="clock-meta-chips">
                        <span class="clock-meta-chip">Shift: 09:00 AM &ndash; 05:00 PM</span>
                        <span class="clock-meta-chip">Offline Auto-Sync Ready</span>
                    </div>
                </div>

                <div class="form-area bootstrap-home-form-area">
                    <div class="offline-status-bar" id="offlineStatus">
                        <div class="offline-status-main">
                            <span class="status-dot" id="statusDot"></span>
                            <div class="offline-status-copy">
                                <span id="statusText">Checking connection...</span>
                                <strong id="queueCount"></strong>
                            </div>
                        </div>
                        <div class="offline-status-actions">
                            <button class="sync-now-button" type="button" id="syncNowButton" hidden>Sync Now</button>
                            <button class="sync-queue-toggle" type="button" id="toggleQueueButton" hidden>View Queue</button>
                        </div>
                    </div>

                    <div class="sync-queue-drawer" id="syncQueueDrawer" hidden>
                        <div class="sync-queue-header">
                            <strong>Pending Offline Records</strong>
                            <small>Auto-syncs as soon as internet returns</small>
                        </div>
                        <ul class="sync-queue-list" id="syncQueueList"></ul>
                    </div>

                    <p class="sync-notice-banner" id="syncNotice" role="status" aria-live="polite" hidden></p>

                    <div class="install-app-card" id="installAppCard" hidden>
                        <span>Install this attendance app on this phone for faster offline access.</span>
                        <button class="button secondary" type="button" id="installAppButton">Install App</button>
                    </div>

                    <div id="confirmationView" <?= ($result !== null && $result['ok']) ? '' : 'hidden' ?>>
                        <?php if ($result !== null && $result['ok']): ?>
                            <div class="confirmation-screen">
                                <div class="confirmation-label"><?= h($result['action'] === 'clock_in' ? 'Clock In' : 'Clock Out') ?></div>
                                <h1><?= h($result['title']) ?></h1>
                                <p><?= h($result['body']) ?></p>
                                <?php if (($result['action'] ?? '') === 'clock_in' && ($result['is_late'] ?? false)): ?>
                                    <div class="alert warning">
                                        Late arrival: <?= h((string) ($result['late_duration'] ?? '')) ?> late today.
                                    </div>
                                <?php endif; ?>
                                <dl>
                                    <div>
                                        <dt>Employee</dt>
                                        <dd><?= h($result['employee_name']) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Number</dt>
                                        <dd><?= h($result['employee_number']) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Time</dt>
                                        <dd><?= h($result['time']) ?></dd>
                                    </div>
                                </dl>
                                <button class="button primary full-button" type="button" data-reset-clock>Done / Next Employee</button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div id="clockFormView" <?= ($result !== null && $result['ok']) ? 'hidden' : '' ?>>
                        <div class="clock-form-header">
                            <h1>Clock In / Out</h1>
                            <p class="muted">Enter your registered employee number. Clock in requires a quick photo before submitting.</p>
                        </div>

                        <?php if ($result !== null && !$result['ok']): ?>
                            <div class="alert error">
                                <?= h($result['message']) ?>
                            </div>
                        <?php endif; ?>

                        <form method="post" autocomplete="off" id="attendanceForm">
                            <label for="employee_number">Employee Register Number</label>
                            <input class="form-control employee-number-input" id="employee_number" name="employee_number" type="text" inputmode="text" placeholder="Example: 70124 or EMP001" required autofocus>

                            <div class="employee-preview-card" id="employeePreviewCard" hidden>
                                <div class="employee-preview-avatar" id="employeePreviewAvatar">EM</div>
                                <div class="employee-preview-meta">
                                    <strong id="employeePreviewName">-</strong>
                                    <span id="employeePreviewDetails">-</span>
                                </div>
                                <span class="employee-preview-badge" id="employeePreviewBadge">Ready</span>
                            </div>

                            <p class="action-hint-text" id="actionHint">Enter your employee number to continue.</p>

                            <input id="clockInPhoto" name="clock_in_photo" type="hidden">
                            <input id="deviceIdField" name="device_id" type="hidden">
                            <input id="deviceNameField" name="device_name" type="hidden">
                            <input id="clockInLatitude" name="clock_in_location[latitude]" type="hidden">
                            <input id="clockInLongitude" name="clock_in_location[longitude]" type="hidden">
                            <input id="clockInAccuracy" name="clock_in_location[accuracy_meters]" type="hidden">

                            <div class="location-card mb-3" id="locationCard" hidden>
                                <div class="camera-header">
                                    <div>
                                        <strong>Location check</strong>
                                        <span>We need your current GPS position before clocking in.</span>
                                    </div>
                                </div>
                                <button class="button secondary full-button" type="button" id="useCurrentLocationButton">Use My Location</button>
                                <p class="camera-message" id="locationMessage" role="status"></p>
                            </div>

                            <div class="camera-card" id="cameraCard" hidden>
                                <div class="camera-header">
                                    <div>
                                        <strong>Clock-in photo</strong>
                                        <span>Take your photo before signing in.</span>
                                    </div>
                                    <button class="link-button small-button" type="button" id="retakePhoto" hidden>Retake</button>
                                </div>
                                <div class="camera-frame">
                                    <video id="cameraStream" autoplay playsinline muted></video>
                                    <canvas id="photoCanvas" hidden></canvas>
                                    <img id="photoPreview" alt="Captured clock-in photo" hidden>
                                </div>
                                <button class="button secondary full-button" type="button" id="capturePhoto">Take Photo</button>
                                <p class="camera-message" id="cameraMessage" role="status"></p>
                            </div>

                            <p class="camera-message form-inline-feedback" id="formFeedback" role="alert"></p>

                            <div class="actions">
                                <button class="button primary" type="submit" name="action" value="clock_in" id="clockInButton">Clock In</button>
                                <button class="button secondary" type="submit" name="action" value="clock_out" id="clockOutButton">Clock Out</button>
                            </div>
                        </form>

                        <details class="device-id-details" id="deviceIdDetails">
                            <summary>This phone's Device ID (for admin registration)</summary>
                            <p class="muted">If this phone shows "not registered" when clocking in, copy this ID and send it to your admin to register at Setup Geofence &rarr; Register Phone / Device.</p>
                            <div class="device-id-readout">
                                <code id="deviceIdDisplay"></code>
                                <button class="button secondary small-button" type="button" id="copyDeviceIdButton">Copy</button>
                            </div>
                        </details>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <script>
        const dateNode = document.getElementById('currentDate');
        const timeNode = document.getElementById('currentTime');
        const clockFormView = document.getElementById('clockFormView');
        const confirmationView = document.getElementById('confirmationView');
        const attendanceForm = document.getElementById('attendanceForm');
        const employeeInput = document.getElementById('employee_number');
        const employeePreviewCard = document.getElementById('employeePreviewCard');
        const employeePreviewAvatar = document.getElementById('employeePreviewAvatar');
        const employeePreviewName = document.getElementById('employeePreviewName');
        const employeePreviewDetails = document.getElementById('employeePreviewDetails');
        const employeePreviewBadge = document.getElementById('employeePreviewBadge');
        const cameraCard = document.getElementById('cameraCard');
        const cameraStream = document.getElementById('cameraStream');
        const photoCanvas = document.getElementById('photoCanvas');
        const photoPreview = document.getElementById('photoPreview');
        const photoInput = document.getElementById('clockInPhoto');
        const deviceIdField = document.getElementById('deviceIdField');
        const deviceNameField = document.getElementById('deviceNameField');
        const clockInLatitudeInput = document.getElementById('clockInLatitude');
        const clockInLongitudeInput = document.getElementById('clockInLongitude');
        const clockInAccuracyInput = document.getElementById('clockInAccuracy');
        const locationCard = document.getElementById('locationCard');
        const useCurrentLocationButton = document.getElementById('useCurrentLocationButton');
        const locationMessage = document.getElementById('locationMessage');
        const capturePhoto = document.getElementById('capturePhoto');
        const retakePhoto = document.getElementById('retakePhoto');
        const cameraMessage = document.getElementById('cameraMessage');
        const formFeedback = document.getElementById('formFeedback');
        const actionHint = document.getElementById('actionHint');
        const clockInButton = document.getElementById('clockInButton');
        const clockOutButton = document.getElementById('clockOutButton');
        const offlineStatus = document.getElementById('offlineStatus');
        const statusDot = document.getElementById('statusDot');
        const statusText = document.getElementById('statusText');
        const queueCount = document.getElementById('queueCount');
        const syncNowButton = document.getElementById('syncNowButton');
        const toggleQueueButton = document.getElementById('toggleQueueButton');
        const syncQueueDrawer = document.getElementById('syncQueueDrawer');
        const syncQueueList = document.getElementById('syncQueueList');
        const syncNotice = document.getElementById('syncNotice');
        const installAppCard = document.getElementById('installAppCard');
        const installAppButton = document.getElementById('installAppButton');

        const initialEmployees = <?= json_encode($employeeDirectory, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const employeesByNumber = initialEmployees.reduce((map, employee) => {
            map[String(employee.employee_number).toUpperCase()] = employee;
            return map;
        }, {});
        const geofenceSettings = <?= json_encode($geofencePublicSettings, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const employeeClockStatusByNumber = <?= json_encode($employeeClockStatusDirectory, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        let activeStatusDate = <?= json_encode($today) ?>;
        let lastKnownLocalDate = '';

        const offlineSync = window.MYSOfflineSync;
        const deviceIdKey = 'mys_attendance_device_id';
        const deviceNameKey = 'mys_attendance_device_name';
        const onlineRequestTimeoutMs = 12000;
        const employeeDirectoryRefreshMs = 60000;
        const employeeLookupRetryMs = 15000;
        const offlineSyncRetryMs = 20000;
        const lastLookupAttemptByNumber = {};

        let cachedQueue = [];
        let stream = null;
        let pendingInstallPrompt = null;
        let syncNoticeTimer = null;
        let syncInProgress = false;

        function escapeHtml(value) {
            return String(value)
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        function setFeedback(message) {
            if (formFeedback) {
                formFeedback.textContent = message || '';
            }
            if (cameraMessage && cameraCard && !cameraCard.hidden) {
                cameraMessage.textContent = message || '';
            }
        }

        function initialsFor(name) {
            const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
            if (parts.length === 0) return 'EM';
            if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
            return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
        }

        function localTodayKey() {
            const now = new Date();
            const y = now.getFullYear();
            const m = String(now.getMonth() + 1).padStart(2, '0');
            const d = String(now.getDate()).padStart(2, '0');
            return `${y}-${m}-${d}`;
        }

        function localDateKeyFromIso(isoValue) {
            if (!isoValue) return localTodayKey();
            const parsed = new Date(isoValue);
            if (Number.isNaN(parsed.getTime())) {
                return String(isoValue).slice(0, 10);
            }
            const y = parsed.getFullYear();
            const m = String(parsed.getMonth() + 1).padStart(2, '0');
            const d = String(parsed.getDate()).padStart(2, '0');
            return `${y}-${m}-${d}`;
        }

        function pruneStaleClockStatuses(todayKey = localTodayKey()) {
            Object.keys(employeeClockStatusByNumber).forEach((key) => {
                const entry = employeeClockStatusByNumber[key];
                if (!entry || entry.date !== todayKey) {
                    delete employeeClockStatusByNumber[key];
                }
            });
            activeStatusDate = todayKey;
        }

        function replaceClockStatuses(statusMap, statusDate) {
            const todayKey = localTodayKey();
            const resolvedDate = statusDate || todayKey;
            Object.keys(employeeClockStatusByNumber).forEach((key) => {
                delete employeeClockStatusByNumber[key];
            });

            if (resolvedDate === todayKey && statusMap && typeof statusMap === 'object') {
                Object.entries(statusMap).forEach(([num, st]) => {
                    const key = String(num).toUpperCase();
                    if (!key) return;
                    employeeClockStatusByNumber[key] = {
                        clocked_in: Boolean(st?.clocked_in),
                        clocked_out: Boolean(st?.clocked_out),
                        date: resolvedDate
                    };
                });
            }

            activeStatusDate = todayKey;
        }

        // Immediately discard any stale statuses if this HTML came from a previous day's cache.
        lastKnownLocalDate = localTodayKey();
        pruneStaleClockStatuses(lastKnownLocalDate);

        function mergeEmployeeIntoDirectory(employee) {
            const employeeNumber = String(employee?.employee_number || '').toUpperCase();
            if (employeeNumber === '') return;
            employeesByNumber[employeeNumber] = employee;
        }

        async function persistDirectoryCache() {
            if (!offlineSync) return;
            const todayKey = localTodayKey();
            pruneStaleClockStatuses(todayKey);
            await offlineSync.saveMeta('directory_snapshot', {
                date: todayKey,
                employees: Object.values(employeesByNumber),
                status: employeeClockStatusByNumber
            });
        }

        async function hydrateDirectoryFromCache() {
            if (!offlineSync) return;
            const snapshot = await offlineSync.loadMeta('directory_snapshot');
            if (!snapshot) return;

            if (Array.isArray(snapshot.employees)) {
                snapshot.employees.forEach((emp) => {
                    const num = String(emp?.employee_number || '').toUpperCase();
                    if (num && !employeesByNumber[num]) {
                        employeesByNumber[num] = emp;
                    }
                });
            }

            const todayKey = localTodayKey();
            // Merge cached statuses ONLY if both snapshot and individual entry match today.
            if (snapshot.date === todayKey && snapshot.status && typeof snapshot.status === 'object') {
                Object.entries(snapshot.status).forEach(([num, st]) => {
                    if (!st || (st.date && st.date !== todayKey)) {
                        return;
                    }
                    const key = String(num).toUpperCase();
                    const existing = employeeClockStatusByNumber[key] || { clocked_in: false, clocked_out: false, date: todayKey };
                    employeeClockStatusByNumber[key] = {
                        clocked_in: Boolean((existing.date === todayKey && existing.clocked_in) || st.clocked_in),
                        clocked_out: Boolean((existing.date === todayKey && existing.clocked_out) || st.clocked_out),
                        date: todayKey
                    };
                });
            }
        }

        async function refreshEmployeeDirectory() {
            if (!navigator.onLine) {
                return;
            }

            try {
                const response = await fetch('employee_directory_feed.php', { cache: 'no-store' });
                if (!response.ok) return;

                const data = await response.json();
                (data.employees || []).forEach(mergeEmployeeIntoDirectory);
                replaceClockStatuses(data.status || {}, data.date || localTodayKey());
                await persistDirectoryCache();
                syncActionState();
            } catch (_) {
                // Offline or transient error; cached directory remains active.
            }
        }

        async function lookupEmployeeIfMissing(employeeNumber) {
            if (employeeNumber === '' || employeesByNumber[employeeNumber] || !navigator.onLine) {
                return;
            }

            const lastAttempt = lastLookupAttemptByNumber[employeeNumber] || 0;
            if (Date.now() - lastAttempt < employeeLookupRetryMs) {
                return;
            }

            lastLookupAttemptByNumber[employeeNumber] = Date.now();

            try {
                const response = await fetch(`employee_lookup.php?employee_number=${encodeURIComponent(employeeNumber)}`, { cache: 'no-store' });
                if (!response.ok) return;

                const data = await response.json();
                if (!data.found) return;

                mergeEmployeeIntoDirectory({
                    employee_number: employeeNumber,
                    employee_name: data.name || '',
                    department_name: data.department || 'Unassigned',
                    position: data.position || ''
                });
                await persistDirectoryCache();
                syncActionState();
            } catch (_) {}
        }

        async function requestBackgroundSync() {
            if (!('serviceWorker' in navigator) || !('SyncManager' in window)) {
                return;
            }

            try {
                const registration = await navigator.serviceWorker.ready;
                await registration.sync.register('attendance-sync');
            } catch (_) {}
        }

        async function refreshQueueState() {
            if (!offlineSync) {
                cachedQueue = [];
                updateOfflineStatus();
                return [];
            }

            try {
                cachedQueue = await offlineSync.getQueue();
            } catch (_) {
                cachedQueue = [];
            }

            updateOfflineStatus();
            renderQueueDrawer();
            syncActionState();
            return cachedQueue;
        }

        function renderQueueDrawer() {
            if (!syncQueueList || !toggleQueueButton || !syncQueueDrawer) {
                return;
            }

            if (cachedQueue.length === 0) {
                toggleQueueButton.hidden = true;
                syncQueueDrawer.hidden = true;
                syncQueueList.innerHTML = '';
                return;
            }

            toggleQueueButton.hidden = false;
            syncQueueList.innerHTML = cachedQueue.map((item) => {
                const timeStr = item.recorded_at
                    ? new Date(item.recorded_at).toLocaleTimeString(undefined, { hour12: false })
                    : '-';
                const label = item.action === 'clock_in' ? 'Clock In' : 'Clock Out';
                const errHtml = item.last_error
                    ? `<small class="queue-item-error">${escapeHtml(item.last_error)}</small>`
                    : '';
                return `
                    <li>
                        <div>
                            <strong>${escapeHtml(item.employee_name || item.employee_number)}</strong>
                            <span>${escapeHtml(item.employee_number)} &middot; ${escapeHtml(label)} at ${escapeHtml(timeStr)}</span>
                            ${errHtml}
                        </div>
                        <span class="queue-pill">Pending</span>
                    </li>
                `;
            }).join('');
        }

        function setActionState(options) {
            if (clockInButton) {
                clockInButton.disabled = Boolean(options.disableClockIn);
            }
            if (clockOutButton) {
                clockOutButton.disabled = Boolean(options.disableClockOut);
            }
            if (actionHint) {
                actionHint.textContent = options.hint || '';
            }
        }

        function getLocalClockStatus(employeeNumber) {
            const todayKey = localTodayKey();
            const baseStatus = employeeClockStatusByNumber[employeeNumber];
            const isSameDay = Boolean(baseStatus && baseStatus.date === todayKey);
            const status = {
                clocked_in: isSameDay && Boolean(baseStatus.clocked_in),
                clocked_out: isSameDay && Boolean(baseStatus.clocked_out)
            };

            cachedQueue.forEach((queued) => {
                if (String(queued.employee_number || '').toUpperCase() !== employeeNumber) {
                    return;
                }
                if (localDateKeyFromIso(queued.recorded_at) !== todayKey) {
                    return;
                }
                if (queued.action === 'clock_in') status.clocked_in = true;
                if (queued.action === 'clock_out') status.clocked_out = true;
            });

            return status;
        }

        function getPendingActions(employeeNumber) {
            const todayKey = localTodayKey();
            return new Set(cachedQueue
                .filter((queued) =>
                    String(queued.employee_number || '').toUpperCase() === employeeNumber
                    && localDateKeyFromIso(queued.recorded_at) === todayKey
                )
                .map((queued) => queued.action));
        }

        function isActionAllowed(employeeNumber, action) {
            const status = getLocalClockStatus(employeeNumber);
            if (action === 'clock_in') return !status.clocked_in;
            if (action === 'clock_out') return status.clocked_in && !status.clocked_out;
            return false;
        }

        function updateEmployeePreview(employee, status, pendingActions) {
            if (!employeePreviewCard) return;

            if (!employee) {
                employeePreviewCard.hidden = true;
                return;
            }

            employeePreviewCard.hidden = false;
            employeePreviewAvatar.textContent = initialsFor(employee.employee_name || employee.employee_number);
            employeePreviewName.textContent = employee.employee_name || employee.employee_number;
            const detailParts = [employee.position, employee.department_name || 'Unassigned'].filter(Boolean);
            employeePreviewDetails.textContent = detailParts.join(' · ');

            let badgeText = 'Ready to Clock In';
            let badgeClass = 'ready';

            if (pendingActions.size > 0) {
                badgeText = 'Queued Offline';
                badgeClass = 'queued';
            } else if (status.clocked_out) {
                badgeText = 'Shift Complete';
                badgeClass = 'complete';
            } else if (status.clocked_in) {
                badgeText = 'Clocked In';
                badgeClass = 'active';
            }

            employeePreviewBadge.textContent = badgeText;
            employeePreviewBadge.className = `employee-preview-badge ${badgeClass}`;
        }

        function syncActionState() {
            const employeeNumber = employeeInput?.value.trim().toUpperCase() || '';

            if (employeeNumber === '') {
                updateEmployeePreview(null, null, new Set());
                setActionState({
                    disableClockIn: false,
                    disableClockOut: false,
                    hint: 'Enter your employee number to continue.'
                });
                return;
            }

            const employee = employeesByNumber[employeeNumber];

            if (!employee) {
                updateEmployeePreview(null, null, new Set());
                setActionState({
                    disableClockIn: true,
                    disableClockOut: true,
                    hint: navigator.onLine
                        ? 'This employee number is not registered.'
                        : 'Employee number not found in offline cache.'
                });
                lookupEmployeeIfMissing(employeeNumber);
                return;
            }

            const status = getLocalClockStatus(employeeNumber);
            const pendingActions = getPendingActions(employeeNumber);
            updateEmployeePreview(employee, status, pendingActions);

            if (pendingActions.size > 0) {
                const pendingClockIn = pendingActions.has('clock_in');
                const pendingClockOut = pendingActions.has('clock_out');
                const hint = pendingClockIn && pendingClockOut
                    ? 'Clock in and clock out are saved on this device and will sync automatically when internet returns.'
                    : pendingClockIn
                        ? `Clock in saved offline.${status.clocked_in && !status.clocked_out ? ' You can clock out when your shift ends.' : ''}`
                        : 'Clock out saved on this device and waiting to sync.';

                setActionState({
                    disableClockIn: status.clocked_in || status.clocked_out,
                    disableClockOut: !status.clocked_in || status.clocked_out,
                    hint
                });
                return;
            }

            if (status.clocked_out) {
                setActionState({
                    disableClockIn: true,
                    disableClockOut: true,
                    hint: 'You have already clocked in and clocked out for today.'
                });
                return;
            }

            if (status.clocked_in) {
                setActionState({
                    disableClockIn: true,
                    disableClockOut: false,
                    hint: 'Clock in recorded. You can now clock out.'
                });
                return;
            }

            setActionState({
                disableClockIn: false,
                disableClockOut: true,
                hint: 'Ready to clock in. Clock out unlocks after clock in.'
            });
        }

        function refreshClock() {
            const now = new Date();
            dateNode.textContent = now.toLocaleDateString(undefined, {
                weekday: 'long',
                year: 'numeric',
                month: 'long',
                day: 'numeric'
            });
            timeNode.textContent = now.toLocaleTimeString(undefined, { hour12: false });

            const todayKey = localTodayKey();
            if (lastKnownLocalDate !== '' && todayKey !== lastKnownLocalDate) {
                lastKnownLocalDate = todayKey;
                pruneStaleClockStatuses(todayKey);
                syncActionState();
                refreshEmployeeDirectory();
            }
        }

        refreshClock();
        setInterval(refreshClock, 1000);
        setInterval(refreshEmployeeDirectory, employeeDirectoryRefreshMs);

        function getOrCreateDeviceId() {
            const params = new URLSearchParams(window.location.search);
            const presetId = (params.get('device_id') || '').toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 64);

            if (presetId && /^[-a-z0-9]{6,64}$/.test(presetId)) {
                localStorage.setItem(deviceIdKey, presetId);
                params.delete('device_id');
                const cleanedQuery = params.toString();
                const cleanedUrl = window.location.pathname + (cleanedQuery ? `?${cleanedQuery}` : '');
                window.history.replaceState({}, document.title, cleanedUrl);
                return presetId;
            }

            const existing = localStorage.getItem(deviceIdKey) || '';
            if (existing && /^[-a-z0-9]{6,64}$/.test(existing)) {
                return existing;
            }

            const rawId = (crypto && crypto.randomUUID ? crypto.randomUUID() : `phone-${Date.now()}-${Math.random().toString(16).slice(2, 10)}`)
                .toLowerCase()
                .replace(/[^a-z0-9-]+/g, '-');
            const id = String(rawId).replace(/^-+|-+$/g, '').slice(0, 64);
            localStorage.setItem(deviceIdKey, id);
            return id;
        }

        function getDeviceName() {
            const existing = localStorage.getItem(deviceNameKey) || '';
            if (existing) return existing;

            const deviceName = `Phone ${getOrCreateDeviceId().slice(0, 8).toUpperCase()}`;
            localStorage.setItem(deviceNameKey, deviceName);
            return deviceName;
        }

        const deviceId = getOrCreateDeviceId();
        if (deviceIdField) deviceIdField.value = deviceId;
        if (deviceNameField) deviceNameField.value = getDeviceName();

        const deviceIdDisplay = document.getElementById('deviceIdDisplay');
        const copyDeviceIdButton = document.getElementById('copyDeviceIdButton');
        if (deviceIdDisplay) deviceIdDisplay.textContent = deviceId;

        copyDeviceIdButton?.addEventListener('click', () => {
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(deviceId).then(() => {
                    copyDeviceIdButton.textContent = 'Copied!';
                    setTimeout(() => { copyDeviceIdButton.textContent = 'Copy'; }, 1800);
                }).catch(() => {});
            }
        });

        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('sw.js').then((registration) => {
                if (registration.waiting) {
                    registration.waiting.postMessage({ type: 'SKIP_WAITING' });
                }

                registration.addEventListener('updatefound', () => {
                    const worker = registration.installing;
                    if (!worker) return;
                    worker.addEventListener('statechange', () => {
                        if (worker.state === 'installed' && navigator.serviceWorker.controller) {
                            worker.postMessage({ type: 'SKIP_WAITING' });
                        }
                    });
                });
            }).catch(() => {});

            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data?.type === 'SYNC_QUEUE') {
                    syncOfflineQueue();
                } else if (event.data?.type === 'SYNC_COMPLETED') {
                    refreshQueueState();
                    if (event.data.synced > 0) {
                        showSyncNotice(`Synced ${event.data.synced} offline attendance record${event.data.synced === 1 ? '' : 's'} automatically.`);
                        refreshEmployeeDirectory();
                    }
                }
            });

            let hasRefreshed = false;
            navigator.serviceWorker.addEventListener('controllerchange', () => {
                if (hasRefreshed) return;
                hasRefreshed = true;
                window.location.reload();
            });
        }

        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            pendingInstallPrompt = event;
            if (installAppCard && !window.matchMedia('(display-mode: standalone)').matches) {
                installAppCard.hidden = false;
            }
        });

        installAppButton?.addEventListener('click', async () => {
            if (!pendingInstallPrompt) return;
            pendingInstallPrompt.prompt();
            await pendingInstallPrompt.userChoice;
            pendingInstallPrompt = null;
            installAppCard.hidden = true;
        });

        function applyRecordToLocalStatus(record) {
            const employeeNumber = String(record?.employee_number || '').toUpperCase();
            if (employeeNumber === '') return;

            const todayKey = localTodayKey();
            const recordDate = record?.recorded_at ? localDateKeyFromIso(record.recorded_at) : todayKey;
            if (recordDate !== todayKey) {
                return;
            }

            if (!employeeClockStatusByNumber[employeeNumber] || employeeClockStatusByNumber[employeeNumber].date !== todayKey) {
                employeeClockStatusByNumber[employeeNumber] = { clocked_in: false, clocked_out: false, date: todayKey };
            }
            if (record.action === 'clock_in') {
                employeeClockStatusByNumber[employeeNumber].clocked_in = true;
            }
            if (record.action === 'clock_out') {
                employeeClockStatusByNumber[employeeNumber].clocked_out = true;
            }
            persistDirectoryCache();
        }

        function updateOfflineStatus() {
            if (!offlineStatus) return;
            const count = cachedQueue.length;
            const online = navigator.onLine;

            offlineStatus.classList.toggle('offline', !online);
            offlineStatus.classList.toggle('has-queue', count > 0);
            offlineStatus.classList.toggle('syncing', syncInProgress);
            statusDot.setAttribute('aria-label', online ? 'Online' : 'Offline');

            if (syncInProgress) {
                statusText.textContent = 'Syncing offline records...';
            } else {
                statusText.textContent = online ? 'Online mode' : 'Offline mode — saving to device';
            }

            queueCount.textContent = count > 0 ? `${count} pending` : '';

            if (syncNowButton) {
                syncNowButton.hidden = !(count > 0 && online);
                syncNowButton.disabled = syncInProgress;
                syncNowButton.textContent = syncInProgress ? 'Syncing...' : 'Sync Now';
            }
        }

        function showSyncNotice(message, isError = false) {
            if (!syncNotice) return;

            syncNotice.textContent = message;
            syncNotice.classList.toggle('is-error', Boolean(isError));
            syncNotice.hidden = message === '';

            if (syncNoticeTimer) {
                clearTimeout(syncNoticeTimer);
                syncNoticeTimer = null;
            }

            if (message !== '') {
                syncNoticeTimer = setTimeout(() => {
                    syncNotice.textContent = '';
                    syncNotice.hidden = true;
                    syncNoticeTimer = null;
                }, 9000);
            }
        }

        function stopCameraStream() {
            if (stream) {
                stream.getTracks().forEach((track) => track.stop());
                stream = null;
            }
            if (cameraStream) {
                cameraStream.srcObject = null;
            }
        }

        function resetToClockForm() {
            stopCameraStream();
            if (attendanceForm) attendanceForm.reset();
            if (photoInput) photoInput.value = '';
            if (photoPreview) {
                photoPreview.hidden = true;
                photoPreview.removeAttribute('src');
            }
            if (cameraStream) cameraStream.hidden = false;
            if (capturePhoto) capturePhoto.hidden = false;
            if (retakePhoto) retakePhoto.hidden = true;
            if (cameraCard) cameraCard.hidden = true;
            if (locationCard) locationCard.hidden = true;
            if (locationMessage) locationMessage.textContent = '';
            if (cameraMessage) cameraMessage.textContent = '';
            if (formFeedback) formFeedback.textContent = '';
            if (confirmationView) {
                confirmationView.hidden = true;
                confirmationView.innerHTML = '';
            }
            if (clockFormView) {
                clockFormView.hidden = false;
            }
            setSubmittingState(false);
            syncActionState();
            employeeInput?.focus();
        }

        function showConfirmationScreen(html) {
            stopCameraStream();
            if (clockFormView) clockFormView.hidden = true;
            if (confirmationView) {
                confirmationView.innerHTML = html;
                confirmationView.hidden = false;
                confirmationView.querySelector('[data-reset-clock]')?.addEventListener('click', resetToClockForm);
            }
        }

        confirmationView?.querySelector('[data-reset-clock]')?.addEventListener('click', resetToClockForm);

        function showLocalConfirmation(record, employee) {
            const actionLabelText = record.action === 'clock_in' ? 'Clock In' : 'Clock Out';
            const body = record.action === 'clock_in'
                ? 'Your clock in was saved safely on this device and will sync automatically when internet returns.'
                : 'Your clock out was saved safely on this device and will sync automatically when internet returns.';
            const time = new Date(record.recorded_at).toLocaleTimeString(undefined, { hour12: false });

            showConfirmationScreen(`
                <div class="confirmation-screen is-offline-saved">
                    <div class="confirmation-label">${actionLabelText} &middot; Saved Offline</div>
                    <h1>Saved on Device</h1>
                    <p>${body}</p>
                    <dl>
                        <div>
                            <dt>Employee</dt>
                            <dd>${escapeHtml(employee.employee_name)}</dd>
                        </div>
                        <div>
                            <dt>Number</dt>
                            <dd>${escapeHtml(record.employee_number)}</dd>
                        </div>
                        <div>
                            <dt>Time</dt>
                            <dd>${escapeHtml(time)}</dd>
                        </div>
                    </dl>
                    <button class="button primary full-button" type="button" data-reset-clock>Done / Next Employee</button>
                </div>
            `);
        }

        function showServerConfirmation(result) {
            const actionLabelText = result.action === 'clock_in' ? 'Clock In' : 'Clock Out';
            const lateNotice = result.action === 'clock_in' && Boolean(result.is_late)
                ? `<div class="alert warning">Late arrival: ${escapeHtml(result.late_duration || '')} late today.</div>`
                : '';

            showConfirmationScreen(`
                <div class="confirmation-screen">
                    <div class="confirmation-label">${actionLabelText}</div>
                    <h1>${escapeHtml(result.title || '')}</h1>
                    <p>${escapeHtml(result.body || '')}</p>
                    ${lateNotice}
                    <dl>
                        <div>
                            <dt>Employee</dt>
                            <dd>${escapeHtml(result.employee_name || '')}</dd>
                        </div>
                        <div>
                            <dt>Number</dt>
                            <dd>${escapeHtml(result.employee_number || '')}</dd>
                        </div>
                        <div>
                            <dt>Time</dt>
                            <dd>${escapeHtml(result.time || '')}</dd>
                        </div>
                    </dl>
                    <button class="button primary full-button" type="button" data-reset-clock>Done / Next Employee</button>
                </div>
            `);
        }

        function actionLabel(action) {
            return action === 'clock_in' ? 'clock in' : 'clock out';
        }

        function geofenceEnabled() {
            if (!Boolean(geofenceSettings?.enabled)) return false;
            const locations = Array.isArray(geofenceSettings?.locations) && geofenceSettings.locations.length > 0
                ? geofenceSettings.locations
                : [{ latitude: geofenceSettings?.latitude, longitude: geofenceSettings?.longitude, radius_meters: geofenceSettings?.radius_meters || 150 }];
            return locations.some((location) => Number.isFinite(Number(location?.latitude)) && Number.isFinite(Number(location?.longitude)));
        }

        function geoDistanceMeters(fromLat, fromLon, toLat, toLon) {
            const earthRadius = 6371000;
            const toRad = (degrees) => degrees * (Math.PI / 180);
            const deltaLat = toRad(toLat - fromLat);
            const deltaLon = toRad(toLon - fromLon);
            const fromLatRad = toRad(fromLat);
            const toLatRad = toRad(toLat);
            const a = (Math.sin(deltaLat / 2) ** 2)
                + Math.cos(fromLatRad) * Math.cos(toLatRad) * (Math.sin(deltaLon / 2) ** 2);
            return earthRadius * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
        }

        function validateClockInGeofenceClient(clockInLocation) {
            if (!geofenceEnabled()) return { ok: true };

            const sourceLatitude = Number(clockInLocation?.latitude);
            const sourceLongitude = Number(clockInLocation?.longitude);

            if (!Number.isFinite(sourceLatitude) || !Number.isFinite(sourceLongitude)) {
                return { ok: false, message: 'Location is required before clocking in.' };
            }

            const locations = Array.isArray(geofenceSettings?.locations) && geofenceSettings.locations.length > 0
                ? geofenceSettings.locations
                : [{ latitude: geofenceSettings?.latitude, longitude: geofenceSettings?.longitude, radius_meters: geofenceSettings?.radius_meters || 150 }];

            let closestDistance = Number.POSITIVE_INFINITY;
            let matchedLocation = null;

            for (const location of locations) {
                const targetLatitude = Number(location?.latitude);
                const targetLongitude = Number(location?.longitude);
                const radiusMeters = Math.max(20, Number(location?.radius_meters || 150));

                if (!Number.isFinite(targetLatitude) || !Number.isFinite(targetLongitude)) continue;

                const distanceMeters = geoDistanceMeters(sourceLatitude, sourceLongitude, targetLatitude, targetLongitude);
                closestDistance = Math.min(closestDistance, distanceMeters);

                if (distanceMeters <= radiusMeters) {
                    matchedLocation = { name: location?.name || 'Approved location', distanceMeters, radiusMeters };
                    break;
                }
            }

            if (matchedLocation) return { ok: true, location: matchedLocation };

            return {
                ok: false,
                message: `You are outside the allowed clock-in area (${Math.round(closestDistance)}m away).`
            };
        }

        function requestCurrentLocation() {
            return new Promise((resolve, reject) => {
                if (!('geolocation' in navigator)) {
                    reject(new Error('Geolocation is not supported on this device.'));
                    return;
                }

                navigator.geolocation.getCurrentPosition(
                    (position) => {
                        const location = {
                            latitude: position.coords.latitude,
                            longitude: position.coords.longitude,
                            accuracy_meters: position.coords.accuracy,
                            captured_at: new Date().toISOString()
                        };

                        if (clockInLatitudeInput) clockInLatitudeInput.value = String(location.latitude);
                        if (clockInLongitudeInput) clockInLongitudeInput.value = String(location.longitude);
                        if (clockInAccuracyInput) clockInAccuracyInput.value = String(location.accuracy_meters ?? '');
                        if (locationMessage) {
                            locationMessage.textContent = `Location captured: ${location.latitude.toFixed(5)}, ${location.longitude.toFixed(5)}.`;
                        }

                        resolve(location);
                    },
                    () => {
                        reject(new Error('Unable to get your current location. Please allow location access.'));
                    },
                    { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                );
            });
        }

        function setSubmittingState(isSubmitting) {
            if (clockInButton) clockInButton.disabled = isSubmitting;
            if (clockOutButton) clockOutButton.disabled = isSubmitting;
            if (employeeInput) employeeInput.disabled = isSubmitting;
        }

        async function saveOfflineRecord(action, clockInLocation = null) {
            const employeeNumber = employeeInput.value.trim().toUpperCase();
            const employee = employeesByNumber[employeeNumber];

            if (!employee) {
                setFeedback('This employee number is not registered on this device.');
                return false;
            }

            if (!isActionAllowed(employeeNumber, action)) {
                setFeedback(action === 'clock_in'
                    ? 'Clock in has already been recorded for today.'
                    : 'You can clock out only once after a valid clock in.');
                return false;
            }

            if (action === 'clock_in' && photoInput.value === '') {
                cameraCard.hidden = false;
                setFeedback('Please take your photo before clocking in.');
                openCamera();
                return false;
            }

            if (action === 'clock_in') {
                const geofenceCheck = validateClockInGeofenceClient(clockInLocation);
                if (!geofenceCheck.ok) {
                    setFeedback(geofenceCheck.message);
                    return false;
                }
            }

            const record = {
                id: `${Date.now()}-${Math.random().toString(16).slice(2)}`,
                employee_number: employeeNumber,
                employee_name: employee.employee_name,
                action,
                device_id: getOrCreateDeviceId(),
                device_name: getDeviceName(),
                clock_in_photo: action === 'clock_in' ? photoInput.value : '',
                clock_in_location: action === 'clock_in' ? clockInLocation : null,
                recorded_at: new Date().toISOString()
            };

            try {
                await offlineSync.addRecord(record);
            } catch (error) {
                setFeedback('Could not save attendance to device storage. Please free up storage space and try again.');
                return false;
            }

            await refreshQueueState();
            applyRecordToLocalStatus(record);
            requestBackgroundSync();
            showLocalConfirmation(record, employee);
            return true;
        }

        async function submitOnlineRecord(action, employeeNumber, clockInLocation = null) {
            const abortController = new AbortController();
            const timeoutId = setTimeout(() => abortController.abort(), onlineRequestTimeoutMs);

            try {
                const response = await fetch('attendance_action.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        employee_number: employeeNumber,
                        action,
                        device_id: getOrCreateDeviceId(),
                        device_name: getDeviceName(),
                        clock_in_photo: action === 'clock_in' ? photoInput.value : '',
                        clock_in_location: action === 'clock_in' ? clockInLocation : null
                    }),
                    signal: abortController.signal
                });

                clearTimeout(timeoutId);

                // Server gateway/network outages (502/503/504) should fall back to offline queue.
                if (response.status >= 502 && response.status <= 504) {
                    throw new TypeError(`Server temporarily unavailable (HTTP ${response.status}).`);
                }

                if (!response.ok) {
                    throw new Error(`Request failed (HTTP ${response.status}).`);
                }

                const payload = await response.json();

                if (!payload.ok) {
                    setFeedback(payload.message || 'Unable to record attendance right now.');
                    syncActionState();
                    return;
                }

                applyRecordToLocalStatus({
                    employee_number: payload.employee_number,
                    action: payload.action
                });
                showServerConfirmation(payload);
            } catch (error) {
                // Any offline state, timeout, or fetch network failure automatically saves offline!
                const isNetworkFailure = !navigator.onLine
                    || error.name === 'AbortError'
                    || error instanceof TypeError;

                if (isNetworkFailure) {
                    const saved = await saveOfflineRecord(action, clockInLocation);
                    if (saved) {
                        showSyncNotice('No internet connection detected. Attendance saved on this device and will sync automatically when internet returns.');
                    }
                    return;
                }

                setFeedback(error.message || 'Could not reach the server. Please try again.');
                syncActionState();
            } finally {
                clearTimeout(timeoutId);
                setSubmittingState(false);
            }
        }

        async function syncOfflineQueue(manualTrigger = false) {
            if (!offlineSync || syncInProgress) {
                updateOfflineStatus();
                return;
            }

            await refreshQueueState();

            if (cachedQueue.length === 0) {
                if (manualTrigger) {
                    showSyncNotice('All attendance records are already synced.');
                }
                return;
            }

            if (!navigator.onLine) {
                if (manualTrigger) {
                    showSyncNotice('Still offline. Records will sync automatically when internet returns.', true);
                }
                updateOfflineStatus();
                return;
            }

            syncInProgress = true;
            updateOfflineStatus();

            try {
                const summary = await offlineSync.syncBatches({
                    syncUrl: 'sync.php',
                    batchSize: 5,
                    onBatchProgress: ({ remainingCount }) => {
                        if (queueCount) {
                            queueCount.textContent = remainingCount > 0 ? `${remainingCount} pending` : '';
                        }
                    }
                });

                summary.syncedRecords.forEach(applyRecordToLocalStatus);
                summary.alreadyRecorded.forEach(applyRecordToLocalStatus);

                await refreshQueueState();

                if (summary.networkError) {
                    showSyncNotice(`Waiting for stable internet: ${summary.networkError} ${summary.remainingCount} record${summary.remainingCount === 1 ? '' : 's'} kept safely on device.`, true);
                } else if (summary.failedResults.length > 0) {
                    const firstFailure = summary.failedResults[0];
                    const syncedCount = summary.syncedRecords.length;
                    const syncedNote = syncedCount > 0 ? ` ${syncedCount} other record${syncedCount === 1 ? '' : 's'} synced.` : '';
                    showSyncNotice(`Sync needs attention: ${firstFailure.message || 'Record rejected.'}${syncedNote}`, true);
                } else if (summary.syncedRecords.length === 1) {
                    const rec = summary.syncedRecords[0];
                    showSyncNotice(`Synced offline ${actionLabel(rec.action)} for ${rec.employee_number}.`);
                    refreshEmployeeDirectory();
                } else if (summary.syncedRecords.length > 1) {
                    showSyncNotice(`Successfully synced ${summary.syncedRecords.length} offline attendance records.`);
                    refreshEmployeeDirectory();
                } else if (summary.alreadyRecorded.length > 0) {
                    showSyncNotice('Offline records were already recorded on the server and have been cleared.');
                    refreshEmployeeDirectory();
                }
            } catch (error) {
                showSyncNotice(`Could not sync right now: ${error.message || 'Network error.'} Records remain saved on this device.`, true);
            } finally {
                syncInProgress = false;
                updateOfflineStatus();
            }
        }

        async function openCamera() {
            if (!cameraCard || stream || employeeInput.value.trim().length < 2) {
                return;
            }

            cameraCard.hidden = false;
            cameraMessage.textContent = 'Opening camera...';

            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'user' },
                    audio: false
                });
                cameraStream.srcObject = stream;
                cameraMessage.textContent = 'Camera ready. Tap Take Photo.';
            } catch (_) {
                cameraMessage.textContent = 'Camera access is needed before clocking in.';
            }
        }

        function showCameraStream() {
            photoInput.value = '';
            photoPreview.hidden = true;
            cameraStream.hidden = false;
            capturePhoto.hidden = false;
            retakePhoto.hidden = true;
            cameraMessage.textContent = stream ? 'Camera ready.' : 'Opening camera...';
            openCamera();
        }

        function compressPhotoToTargetSize(canvas, targetBytes, startQuality, minQuality) {
            let quality = startQuality;
            let dataUrl = canvas.toDataURL('image/jpeg', quality);

            while (dataUrl.length * 0.75 > targetBytes && quality > minQuality) {
                quality = Math.max(minQuality, quality - 0.1);
                dataUrl = canvas.toDataURL('image/jpeg', quality);
            }

            return dataUrl;
        }

        employeeInput?.addEventListener('input', () => {
            setFeedback('');
            syncActionState();
        });
        employeeInput?.addEventListener('blur', syncActionState);

        syncNowButton?.addEventListener('click', () => syncOfflineQueue(true));
        toggleQueueButton?.addEventListener('click', () => {
            if (!syncQueueDrawer) return;
            syncQueueDrawer.hidden = !syncQueueDrawer.hidden;
            toggleQueueButton.textContent = syncQueueDrawer.hidden ? 'View Queue' : 'Hide Queue';
        });

        capturePhoto?.addEventListener('click', () => {
            if (!stream || cameraStream.videoWidth === 0) {
                cameraMessage.textContent = 'Camera is not ready yet.';
                openCamera();
                return;
            }

            const size = Math.min(cameraStream.videoWidth, cameraStream.videoHeight);
            const sx = (cameraStream.videoWidth - size) / 2;
            const sy = (cameraStream.videoHeight - size) / 2;
            const dimension = 480;
            photoCanvas.width = dimension;
            photoCanvas.height = dimension;
            photoCanvas.getContext('2d').drawImage(cameraStream, sx, sy, size, size, 0, 0, dimension, dimension);

            const photoData = compressPhotoToTargetSize(photoCanvas, 55 * 1024, 0.75, 0.4);
            photoInput.value = photoData;
            photoPreview.src = photoData;
            photoPreview.hidden = false;
            cameraStream.hidden = true;
            capturePhoto.hidden = true;
            retakePhoto.hidden = false;
            cameraMessage.textContent = 'Photo captured.';
            setFeedback('');
        });

        retakePhoto?.addEventListener('click', showCameraStream);

        useCurrentLocationButton?.addEventListener('click', async () => {
            if (!geofenceEnabled()) {
                locationMessage.textContent = 'Geofence is not enabled yet.';
                return;
            }

            try {
                locationCard.hidden = false;
                locationMessage.textContent = 'Getting your current location...';
                await requestCurrentLocation();
            } catch (error) {
                locationMessage.textContent = error.message || 'Unable to access location. Please allow GPS access.';
            }
        });

        attendanceForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            setFeedback('');
            const action = event.submitter?.value;
            const employeeNumber = employeeInput?.value.trim().toUpperCase() || '';

            if (!action || !['clock_in', 'clock_out'].includes(action)) {
                setFeedback('Invalid attendance action.');
                return;
            }

            if (!employeesByNumber[employeeNumber]) {
                setFeedback('This employee number is not registered on this device.');
                return;
            }

            if (!isActionAllowed(employeeNumber, action)) {
                setFeedback(action === 'clock_in'
                    ? 'Clock in has already been recorded for today.'
                    : 'You can clock out only once after a valid clock in.');
                syncActionState();
                return;
            }

            if (action === 'clock_in' && photoInput.value === '') {
                cameraCard.hidden = false;
                cameraMessage.textContent = 'Please take your photo before clocking in.';
                openCamera();
                return;
            }

            let clockInLocation = null;

            if (action === 'clock_in' && geofenceEnabled()) {
                setFeedback('Getting your current location...');
                try {
                    clockInLocation = await requestCurrentLocation();
                } catch (error) {
                    setFeedback(error.message || 'Unable to get your current location.');
                    return;
                }

                const geofenceCheck = validateClockInGeofenceClient(clockInLocation);
                if (!geofenceCheck.ok) {
                    setFeedback(geofenceCheck.message);
                    return;
                }
            }

            if (!navigator.onLine) {
                await saveOfflineRecord(action, clockInLocation);
                return;
            }

            setSubmittingState(true);
            setFeedback('Submitting attendance...');
            await submitOnlineRecord(action, employeeNumber, clockInLocation);
        });

        window.addEventListener('online', () => {
            updateOfflineStatus();
            requestBackgroundSync();
            syncOfflineQueue();
            refreshEmployeeDirectory();
        });
        window.addEventListener('offline', () => {
            updateOfflineStatus();
            showSyncNotice('You are now offline. Attendance will be saved on this device and synced when internet returns.');
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                pruneStaleClockStatuses(localTodayKey());
                syncActionState();
                refreshEmployeeDirectory();
                syncOfflineQueue();
            }
        });

        setInterval(() => {
            if (cachedQueue.length > 0 && navigator.onLine) {
                syncOfflineQueue();
            }
        }, offlineSyncRetryMs);

        (async () => {
            if (offlineSync) {
                try {
                    await offlineSync.migrateFromLocalStorage();
                } catch (_) {}
                await hydrateDirectoryFromCache();
                await persistDirectoryCache();
                await refreshQueueState();
            }
            pruneStaleClockStatuses(localTodayKey());
            updateOfflineStatus();
            syncActionState();
            refreshEmployeeDirectory();
            syncOfflineQueue();
        })();
    </script>
</body>
</html>
