<?php
require_once __DIR__ . '/management_catalog_helper.php';

function campusops_platform_verified_identity(mysqli $conn, array $identity): ?array
{
    $email = synk_normalize_email((string)($identity['email'] ?? ''));
    if (!synk_table_exists($conn, 'campusops_platform_admins')) return null;
    $admin = synk_management_query($conn, "SELECT platform_admin_id, email, google_sub
        FROM campusops_platform_admins WHERE email=? AND status='ACTIVE'", 's', [$email])[0] ?? null;
    if (!$admin) return null;

    $subject = $identity['sub'] ?? '';
    if (!filter_var($identity['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)
        || !is_string($subject) || !preg_match('/^[!-~]{1,255}$/D', $subject)) {
        throw new DomainException('platform_access_denied');
    }
    if ($admin['google_sub'] !== null && !hash_equals($admin['google_sub'], $subject)) {
        throw new DomainException('google_identity_mismatch');
    }
    try {
        synk_management_execute($conn, "UPDATE campusops_platform_admins
            SET google_sub=?, last_login_at=NOW()
            WHERE platform_admin_id=? AND status='ACTIVE' AND (google_sub IS NULL OR google_sub=?)",
            'sis', [$subject, (int)$admin['platform_admin_id'], $subject]);
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1062) throw new DomainException('google_identity_mismatch');
        throw $error;
    }

    $admin = campusops_platform_active_admin($conn, (int)$admin['platform_admin_id'], $subject);
    if (!$admin) throw new DomainException('platform_access_denied');
    $admin['google_sub'] = $subject;
    return $admin;
}

function campusops_platform_active_admin(mysqli $conn, int $id, string $subject, bool $lock = false): ?array
{
    $admin = synk_management_query($conn, "SELECT platform_admin_id, email FROM campusops_platform_admins
        WHERE platform_admin_id=? AND google_sub=? AND status='ACTIVE'" . ($lock ? ' FOR UPDATE' : ''),
        'is', [$id, $subject])[0] ?? null;
    return $admin && campusops_account_enabled($conn, $admin['email']) ? $admin : null;
}

function campusops_platform_session_present(): bool
{
    return ($_SESSION['auth_method'] ?? '') === 'google'
        && !empty($_SESSION['platform_admin_id']) && !empty($_SESSION['google_subject']);
}
