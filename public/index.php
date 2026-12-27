<?php
require_once __DIR__ . '/../backend/http.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$mount = '/campusops-api';

if ($path === $mount) {
    $path = '/';
} elseif (is_string($path) && str_starts_with($path, $mount . '/')) {
    $path = substr($path, strlen($mount));
}

$method = $_SERVER['REQUEST_METHOD'];
$root = dirname(__DIR__);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

try {
    if ($path === '/api/health' && $method === 'GET') campusops_json(['status' => 'ok']);
    $pages = [
        'index.php', 'students.php', 'student-avatar.php', 'financial.php', 'payment-corrections.php',
        'payment-receipt.php', 'contributions.php', 'events.php', 'flag-raising.php', 'violations.php',
        'exemptions.php', 'officers.php', 'reports.php', 'student-permits.php', 'permit-handoffs.php',
    ];
    if ($path === '/management' || $path === '/management/') campusops_redirect('/management/index.php');
    if ($path === '/management/login.php') campusops_redirect('/');
    $page = is_string($path) && str_starts_with($path, '/management/') ? substr($path, 12) : '';
    if (in_array($page, $pages, true)) {
        campusops_session();
        require $root . '/management/' . $page;
        return;
    }
    switch ($path) {
        case '/api/session':
            if ($method !== 'GET') break;
            campusops_session();
            $roles = [];
            if (!empty($_SESSION['google_subject'])) {
                require_once $root . '/backend/account_access.php';
                $roles = campusops_session_roles(campusops_database());
            }
            campusops_json([
                'csrf_token' => campusops_csrf(),
                'google_ready' => synk_google_auth_ready(synk_auth_settings()),
                'roles' => $roles,
                'management_signed_in' => in_array('organization', $roles, true) || in_array('officer', $roles, true),
                'platform_signed_in' => in_array('platform', $roles, true),
                'attendance_signed_in' => in_array('student', $roles, true),
            ]);
        case '/api/auth/start':
        case '/api/auth/callback':
            campusops_session();
            require $root . '/backend/auth_routes.php';
            if ($path === '/api/auth/start') campusops_auth_start();
            if ($method === 'GET') campusops_auth_callback();
            break;
        case '/api/auth/logout':
            campusops_session();
            campusops_post();
            $_SESSION = [];
            session_regenerate_id(true);
            campusops_redirect('/');
        case '/api/workspace':
            if ($method !== 'GET') break;
            // Fall through for the two workspace data endpoints.
        case '/api/attendance-pass':
            campusops_session();
            require $root . '/backend/workspace_routes.php';
            return;
        case '/api/management':
            campusops_session();
            require $root . '/backend/query_management.php';
            return;
        case '/api/platform':
            campusops_session();
            require $root . '/backend/platform_routes.php';
            return;
    }
    campusops_json(['message' => 'Page not found.'], 404);
} catch (Throwable $error) {
    error_log('CampusOps request failed: ' . get_class($error) . ' ' . $error->getMessage());
    campusops_json(['message' => 'CampusOps is temporarily unavailable.'], 503);
}
