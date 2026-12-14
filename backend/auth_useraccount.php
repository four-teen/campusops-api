<?php

function synk_normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function synk_is_allowed_email_domain(string $email, string $domain): bool
{
    return $domain !== '' && str_ends_with(synk_normalize_email($email), '@' . strtolower($domain));
}

function synk_account_email_allowed(string $email, array $roles, string $domain): bool
{
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL)
        && (synk_is_allowed_email_domain($email, $domain)
            || ($roles === ['management'] && synk_is_allowed_email_domain($email, 'gmail.com')));
}

function synk_stmt_bind_params(mysqli_stmt $stmt, string $types, array $values): void
{
    $stmt->bind_param($types, ...$values);
}

function synk_find_useraccount_by_id(mysqli $conn, int $id): ?array
{
    return synk_management_query($conn, 'SELECT * FROM tbl_useraccount WHERE user_id=?', 'i', [$id])[0] ?? null;
}

function synk_find_useraccount_by_email(mysqli $conn, string $email): ?array
{
    return synk_management_query($conn, 'SELECT * FROM tbl_useraccount WHERE email=?', 's', [$email])[0] ?? null;
}

function synk_useraccount_has_active_role(mysqli $conn, array $account, string $role): bool
{
    if ($role === 'management') return ($account['role'] ?? '') === 'management';
    return $role === 'admin' && !empty($account['can_administer']);
}

function synk_management_account_has_access(mysqli $conn, array $account): bool
{
    if (($account['status'] ?? '') !== 'active' || !synk_useraccount_has_active_role($conn, $account, 'management')) {
        return false;
    }
    $scope = synk_management_query($conn, "SELECT o.organization_id FROM tbl_management_organizations o
        JOIN tbl_college c ON c.college_id=o.college_id JOIN tbl_campus cp ON cp.campus_id=c.campus_id
        WHERE o.college_id=? AND o.organization_id=? AND o.status='ACTIVE' AND c.status='active' AND cp.status='active'",
        'ii', [(int)$account['management_college_id'], (int)$account['management_organization_id']]);
    return $scope && synk_management_officer_account_allowed($conn, $account);
}

function synk_record_google_login(mysqli $conn, int $id, string $sub, bool $verified, string $name): void
{
    $stmt = $conn->prepare("UPDATE tbl_useraccount SET google_sub=?, google_email_verified=?, last_google_name=?,
        last_login_at=NOW() WHERE user_id=? AND (google_sub IS NULL OR google_sub=?)");
    $name = mb_substr($name, 0, 150);
    $verified = (int)$verified;
    $stmt->bind_param('sisis', $sub, $verified, $name, $id, $sub);
    $stmt->execute();
    $account = synk_find_useraccount_by_id($conn, $id);
    if (!$account || !hash_equals((string)$account['google_sub'], $sub)) {
        throw new DomainException('google_identity_mismatch');
    }
}

function synk_complete_user_login(array $account, mysqli $conn, string $role): void
{
    session_regenerate_id(true);
    synk_reset_authenticated_session_context();
    $_SESSION += ['user_id' => (int)$account['user_id'], 'role' => $role, 'auth_method' => 'google'];
}

function synk_reset_authenticated_session_context(): void
{
    $_SESSION = array_intersect_key($_SESSION, array_flip(['attendance_student_id', 'attendance_email']));
}

function synk_build_placeholder_password(): string
{
    return password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
}
