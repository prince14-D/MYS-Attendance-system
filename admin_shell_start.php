<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Admin Dashboard';

$sidebarGroups = [
    'Dashboard' => ['home'],
    'Attendance & Reports' => ['attendance_log', 'attendance_override', 'monthly_report', 'tally_sheet', 'payroll_attendance', 'department_monthly_print'],
    'People & HR' => ['register_employee', 'employees', 'employee_profiles', 'excuse_form', 'employee_letters', 'document_dispatch'],
    'System' => ['create_department', 'geofence', 'user_management', 'backup_restore'],
];

$sidebarIcons = [
    'home' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg>',
    'attendance_log' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 15"/></svg>',
    'attendance_override' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>',
    'monthly_report' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
    'tally_sheet' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>',
    'payroll_attendance' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>',
    'department_monthly_print' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>',
    'register_employee' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>',
    'employees' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
    'employee_profiles' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M15 8h2"/><path d="M15 12h2"/><path d="M7 16h10"/></svg>',
    'excuse_form' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>',
    'employee_letters' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
    'document_dispatch' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>',
    'create_department' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/><path d="M9 9v.01"/><path d="M9 13v.01"/><path d="M9 17v.01"/></svg>',
    'geofence' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>',
    'user_management' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
    'backup_restore' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>',
];
$defaultIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/></svg>';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pageTitle) ?> - <?= h(APP_NAME) ?></title>
    <?php if (isset($extraHeadHtml) && $extraHeadHtml !== ''): ?>
        <?= $extraHeadHtml ?>
    <?php endif; ?>
    <link rel="stylesheet" href="assets/styles.css?v=20261204-1">
</head>
<body data-admin-page="<?= h($activePage) ?>">
    <main class="page">
        <header class="topbar">
            <div class="brand-lockup">
                <button class="mobile-sidebar-toggle" type="button" id="mobileSidebarToggle" aria-label="Toggle workspace menu" aria-expanded="false">
                    <span aria-hidden="true">&#9776;</span>
                    <span>Menu</span>
                </button>
                <img class="brand-mark" src="assets/app-icon.svg" alt="" aria-hidden="true">
                <div>
                    <div class="brand-kicker">Ministry of Youth &amp; Sports</div>
                    <div class="brand"><?= h(APP_NAME) ?></div>
                </div>
            </div>
            <nav class="nav-links" aria-label="Main navigation">
                <span class="nav-role"><?= h(ucfirst(current_user_role())) ?>: <?= h(current_username()) ?></span>
                <a href="index.php">Clock Screen</a>
                <a href="logout.php">Logout</a>
            </nav>
        </header>

        <div class="admin-workspace" id="adminWorkspace">
            <div class="admin-sidebar-backdrop" id="adminSidebarBackdrop" hidden></div>
            <aside class="admin-sidebar modern-admin-sidebar" id="adminSidebar" aria-label="Admin pages">
                <div class="admin-sidebar-title">
                    <div>
                        <span class="sidebar-kicker">Navigation</span>
                        <h2>Workspace</h2>
                    </div>
                    <button class="mobile-sidebar-close" type="button" id="mobileSidebarClose" aria-label="Close menu">&times;</button>
                </div>

                <nav class="admin-sidebar-nav">
                    <?php
                    $renderedKeys = [];
                    foreach ($sidebarGroups as $groupLabel => $groupKeys):
                        $visibleItems = [];
                        foreach ($groupKeys as $key) {
                            if (isset($adminPageLinks[$key])) {
                                $visibleItems[$key] = $adminPageLinks[$key];
                                $renderedKeys[$key] = true;
                            }
                        }
                        if ($visibleItems === []) {
                            continue;
                        }
                    ?>
                        <div class="sidebar-group">
                            <div class="sidebar-group-label"><?= h($groupLabel) ?></div>
                            <div class="sidebar-group-links">
                                <?php foreach ($visibleItems as $pageKey => $pageLink): ?>
                                    <a class="sidebar-button <?= $activePage === $pageKey ? 'active' : '' ?>" href="<?= h($pageLink['href']) ?>">
                                        <span class="sidebar-icon" aria-hidden="true"><?= $sidebarIcons[$pageKey] ?? $defaultIcon ?></span>
                                        <span class="sidebar-label"><?= h($pageLink['label']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php
                    $extraLinks = array_diff_key($adminPageLinks, $renderedKeys);
                    if ($extraLinks !== []):
                    ?>
                        <div class="sidebar-group">
                            <div class="sidebar-group-label">Other</div>
                            <div class="sidebar-group-links">
                                <?php foreach ($extraLinks as $pageKey => $pageLink): ?>
                                    <a class="sidebar-button <?= $activePage === $pageKey ? 'active' : '' ?>" href="<?= h($pageLink['href']) ?>">
                                        <span class="sidebar-icon" aria-hidden="true"><?= $sidebarIcons[$pageKey] ?? $defaultIcon ?></span>
                                        <span class="sidebar-label"><?= h($pageLink['label']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </nav>

                <div class="sidebar-footer-card">
                    <div class="sidebar-user-avatar"><?= h(strtoupper(substr(current_username(), 0, 2))) ?></div>
                    <div class="sidebar-user-meta">
                        <strong><?= h(current_username()) ?></strong>
                        <span><?= h(ucfirst(current_user_role())) ?> Account</span>
                    </div>
                </div>
            </aside>

            <section class="content admin-dashboard">
