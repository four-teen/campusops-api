<?php
require_once __DIR__ . '/auth_google.php';
require_once __DIR__ . '/account_access.php';

function campusops_auth_start(): never
{
    campusops_post();
    $settings = synk_auth_settings();
    if (!synk_google_auth_ready($settings)) campusops_redirect('/?auth_status=google_unavailable');
    $state = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['oauth'] = ['state' => $state, 'nonce' => $nonce, 'started' => time()];
    $settings['allowed_domain'] = '';
    campusops_redirect(synk_google_auth_url($settings, $state, $nonce));
}

function campusops_student_verified_account(mysqli $conn, string $email, string $subject): ?int
{
    $id = campusops_student_account($conn, $email);
    if ($id === null || campusops_attendance_suspended($conn, $id)) return null;
    $stmt = $conn->prepare('INSERT INTO student_google_identities (student_id,google_sub) VALUES (?,?)
        ON DUPLICATE KEY UPDATE student_id=student_id');
    $stmt->bind_param('is', $id, $subject);
    $stmt->execute();
    $binding = synk_management_query($conn, 'SELECT google_sub FROM student_google_identities WHERE student_id=?', 'i', [$id])[0] ?? [];
    if (!hash_equals((string)($binding['google_sub'] ?? ''), $subject)) throw new DomainException('google_identity_mismatch');
    return $id;
}

function campusops_verified_session(mysqli $conn, array $identity): array
{
    $email = synk_normalize_email((string)($identity['email'] ?? ''));
    $subject = $identity['sub'] ?? null;
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($subject)
        || !preg_match('/^[!-~]{1,255}$/D', $subject)
        || !filter_var($identity['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        throw new DomainException('google_token_failed');
    }
    if (!campusops_account_enabled($conn, $email)) throw new DomainException('account_inactive');
    $admin = campusops_platform_verified_identity($conn, $identity);
    $management = campusops_management_verified_account($conn, $identity);
    $student = campusops_student_verified_account($conn, $email, $subject);
    if (!$admin && !$management && !$student) throw new DomainException('account_access_denied');

    $session = ['auth_method'=>'google', 'google_subject'=>$subject];
    if ($admin) $session['platform_admin_id'] = (int)$admin['platform_admin_id'];
    if ($management) $session += ['role'=>'management','user_id'=>(int)$management['user_id']];
    if ($student) $session += ['attendance_student_id'=>$student,'attendance_email'=>$email];
    return $session;
}

function campusops_auth_callback(): never
{
    $flow = $_SESSION['oauth'] ?? [];
    $state = $_GET['state'] ?? null;
    if (!is_string($state) || empty($flow['state']) || !hash_equals($flow['state'], $state)) {
        campusops_redirect('/?auth_status=google_state_invalid');
    }
    unset($_SESSION['oauth']);
    if ($flow['started'] < time() - 900) campusops_redirect('/?auth_status=google_state_invalid');
    $code = $_GET['code'] ?? null;
    if (!is_string($code) || $code === '' || isset($_GET['error'])) campusops_redirect('/?auth_status=google_cancelled');

    $settings = synk_auth_settings();
    $result = synk_google_exchange_code($settings, $code);
    $idToken = $result['json']['id_token'] ?? null;
    if (!$result['ok'] || !is_string($idToken)) campusops_redirect('/?auth_status=google_token_failed');
    $identity = synk_google_decode_id_token($idToken);
    if (synk_google_validate_id_token_claims($settings, $idToken, $identity, $flow['nonce']) !== null
        || !filter_var($identity['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        campusops_redirect('/?auth_status=google_token_failed');
    }

    require __DIR__ . '/db.php';
    $conn->begin_transaction();
    try {
        $session = campusops_verified_session($conn, $identity);
        $conn->commit();
    } catch (DomainException $error) {
        $conn->rollback();
        campusops_redirect('/?auth_status=' . rawurlencode($error->getMessage()));
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    session_regenerate_id(true);
    $_SESSION = $session;
    campusops_redirect('/');
}
