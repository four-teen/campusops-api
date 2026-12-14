<?php
require_once __DIR__ . '/auth_google.php';

function campusops_auth_start(): never
{
    campusops_post();
    $student = ($_POST['purpose'] ?? '') === 'attendance';
    $return = $student ? '/attendance-pass' : '/';
    $settings = synk_auth_settings();
    if (!synk_google_auth_ready($settings)) campusops_redirect($return . '?auth_status=google_unavailable');
    $state = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['oauth'] = ['state' => $state, 'nonce' => $nonce, 'student' => $student, 'started' => time()];
    $settings['allowed_domain'] = $student ? $settings['allowed_domain'] : '';
    campusops_redirect(synk_google_auth_url($settings, $state, $nonce));
}

function campusops_student_signin(mysqli $conn, array $identity): void
{
    $email = synk_normalize_email((string)($identity['email'] ?? ''));
    $sub = (string)($identity['sub'] ?? '');
    if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain'])) {
        throw new DomainException('attendance_access_denied');
    }
    $rows = synk_management_query($conn, "SELECT s.student_id FROM tbl_student_management s
        WHERE LOWER(TRIM(s.email_address))=? LIMIT 2", 's', [$email]);
    if (count($rows) !== 1) throw new DomainException('attendance_access_denied');
    $id = (int)$rows[0]['student_id'];
    $stmt = $conn->prepare('INSERT INTO student_google_identities (student_id,google_sub) VALUES (?,?)
        ON DUPLICATE KEY UPDATE student_id=student_id');
    $stmt->bind_param('is', $id, $sub);
    $stmt->execute();
    $binding = synk_management_query($conn, 'SELECT google_sub FROM student_google_identities WHERE student_id=?', 'i', [$id])[0] ?? [];
    if (!hash_equals((string)($binding['google_sub'] ?? ''), $sub)) throw new DomainException('attendance_access_denied');
    session_regenerate_id(true);
    $_SESSION['attendance_student_id'] = $id;
    $_SESSION['attendance_email'] = $email;
    unset($_SESSION['management_csrf_token']);
}

function campusops_auth_callback(): never
{
    $flow = $_SESSION['oauth'] ?? [];
    $student = !empty($flow['student']);
    $return = $student ? '/attendance-pass' : '/';
    $state = $_GET['state'] ?? null;
    if (!is_string($state) || empty($flow['state']) || !hash_equals($flow['state'], $state)) {
        campusops_redirect($return . '?auth_status=google_state_invalid');
    }
    unset($_SESSION['oauth']);
    if ($flow['started'] < time() - 900) campusops_redirect($return . '?auth_status=google_state_invalid');
    $code = $_GET['code'] ?? null;
    if (!is_string($code) || $code === '' || isset($_GET['error'])) campusops_redirect($return . '?auth_status=google_cancelled');

    $settings = synk_auth_settings();
    $result = synk_google_exchange_code($settings, $code);
    $idToken = $result['json']['id_token'] ?? null;
    if (!$result['ok'] || !is_string($idToken)) campusops_redirect($return . '?auth_status=google_token_failed');
    $identity = synk_google_decode_id_token($idToken);
    if (synk_google_validate_id_token_claims($settings, $idToken, $identity, $flow['nonce']) !== null
        || !filter_var($identity['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        campusops_redirect($return . '?auth_status=google_token_failed');
    }

    require __DIR__ . '/db.php';
    require_once __DIR__ . '/management_portal_helper.php';
    try {
        if ($student) {
            campusops_student_signin($conn, $identity);
        } else {
            synk_management_complete_verified_login($conn, $identity);
        }
    } catch (DomainException $error) {
        campusops_redirect($return . '?auth_status=' . rawurlencode($error->getMessage()));
    }
    campusops_redirect($return);
}
