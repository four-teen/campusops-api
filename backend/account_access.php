<?php
require_once __DIR__ . '/platform_auth.php';

function campusops_student_account(mysqli $conn, string $email): ?int
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)
        || !synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain'])) {
        return null;
    }
    $matches = synk_student_login_directory_for_officer($conn, $email);
    return count($matches) === 1 ? (int)$matches[0]['student_id'] : null;
}

function campusops_attendance_suspended(mysqli $conn, int $studentId): bool
{
    return (bool)synk_management_query($conn,
        'SELECT student_id FROM campusops_attendance_suspensions WHERE student_id=?', 'i', [$studentId]);
}

function campusops_attendance_allowed(mysqli $conn, int $studentId, string $email): bool
{
    return $studentId > 0 && campusops_student_account($conn, $email) === $studentId
        && !campusops_attendance_suspended($conn, $studentId) && campusops_account_enabled($conn, $email);
}

function campusops_log_account_access(mysqli $conn, int $adminId, string $email, string $role, bool $enabled): void
{
    synk_management_execute($conn, 'INSERT INTO campusops_account_audit (platform_admin_id,account_email,account_role,access_enabled)
        VALUES (?,?,?,?)', 'issi', [$adminId,$email,$role,(int)$enabled]);
}

function campusops_session_roles(mysqli $conn): array
{
    $roles = [];
    $subject = (string)($_SESSION['google_subject'] ?? '');
    if ($subject === '' || ($_SESSION['auth_method'] ?? '') !== 'google') return $roles;

    if (campusops_platform_session_present()) {
        if (campusops_platform_active_admin($conn, (int)$_SESSION['platform_admin_id'], $subject)) {
            $roles[] = 'platform';
        } else {
            unset($_SESSION['platform_admin_id']);
        }
    }
    if (($_SESSION['role'] ?? '') === 'management' && !empty($_SESSION['user_id'])) {
        $account = synk_find_useraccount_by_id($conn, (int)$_SESSION['user_id']);
        if ($account && hash_equals((string)$account['google_sub'], $subject)
            && synk_management_account_has_access($conn, $account)) {
            $roles[] = synk_management_officer_record($conn, (int)$account['user_id']) ? 'officer' : 'organization';
        } else {
            campusops_clear_management_session();
        }
    }
    if (isset($_SESSION['attendance_student_id'])) {
        if (campusops_attendance_allowed($conn, (int)$_SESSION['attendance_student_id'], (string)$_SESSION['attendance_email'])) {
            $roles[] = 'student';
        } else {
            unset($_SESSION['attendance_student_id'], $_SESSION['attendance_email']);
        }
    }
    return $roles;
}
