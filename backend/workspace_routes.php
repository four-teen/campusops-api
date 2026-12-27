<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/management_catalog_helper.php';

if ($path === '/api/attendance-pass') {
    campusops_post();
    require_once __DIR__ . '/account_access.php';
    $id = (int)($_SESSION['attendance_student_id'] ?? 0);
    $email = (string)($_SESSION['attendance_email'] ?? '');
    if (empty($_SESSION['google_subject']) || !campusops_attendance_allowed($conn, $id, $email)) {
        unset($_SESSION['attendance_student_id'], $_SESSION['attendance_email']);
        campusops_json(['message' => 'Your student attendance access is unavailable.'], 403);
    }
    require_once __DIR__ . '/management_attendance_helper.php';
    campusops_json(['qr_code' => synk_management_student_qr($conn, $id)]);
}

$scope = synk_management_require_scope($conn, true);
$permissions = synk_management_permissions($conn, $scope);
$period = synk_management_fetch_current_period($conn, $scope);
$links = [
    'student_directory' => ['Students', 'students.php', 'Find a student and open their account.'],
    'records' => ['Financial', 'financial.php', 'Find payments and receipts.'],
    'manage_permits' => ['Release / return permits', 'permit-handoffs.php', 'Record a release or return.'],
    'student_permits' => ['Print student permits', 'student-permits.php', 'Print permits by course and section.'],
    'events' => ['Events', 'events.php', 'Manage events and take QR attendance.'],
    'flag_raising' => ['Flag raising', 'flag-raising.php', 'Review ceremony attendance.'],
    'contributions' => ['Contributions', 'contributions.php', 'Manage contribution amounts and records.'],
    'exemptions' => ['Exemptions', 'exemptions.php', 'Manage lists and student exemptions.'],
    'reports' => ['Reports', 'reports.php', 'Review collections, fines, and attendance.'],
    'violations' => ['Violations', 'violations.php', 'Set violation types and standard amounts.'],
    'officers' => ['Student officers', 'officers.php', 'Delegate access to student officers.'],
    'payment_corrections' => ['Payment corrections', 'payment-corrections.php', 'Review and reverse payments.'],
];
$operations = [];
foreach ($links as $permission => [$label, $file, $description]) {
    if (synk_management_operation_allowed($permissions, $permission)) {
        $operations[] = ['id' => $permission, 'label' => $label, 'url' => '/management/' . $file, 'description' => $description];
    }
}
$analytics = $permissions['dashboard'] ? synk_management_analytics($conn, $scope, $period) : null;
$collections = null;
if (synk_management_operation_allowed($permissions, 'records')) {
    require_once __DIR__ . '/management_collection_helper.php';
    $totals = synk_management_collection_totals($conn, $scope, $period);
    $collections = array_intersect_key($totals, array_flip(['expected','collected','outstanding']));
}
campusops_json([
    'name' => $_SESSION['username'], 'scope' => $scope, 'period' => $period,
    'analytics' => $analytics, 'collections' => $collections, 'operations' => $operations,
]);
