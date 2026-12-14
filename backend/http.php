<?php
require_once __DIR__ . '/auth_config.php';

function campusops_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function campusops_redirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function campusops_csrf(): string
{
    return $_SESSION['management_csrf_token'] ??= bin2hex(random_bytes(32));
}

function campusops_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        campusops_json(['message' => 'Use a POST request.'], 405);
    }
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals(campusops_csrf(), $token)) {
        campusops_json(['message' => 'Your session changed. Reload and try again.'], 403);
    }
}
