<?php

function campusops_config(string $key, string $default = ''): string
{
    static $local;
    if ($local === null) {
        $path = getenv('CAMPUSOPS_CONFIG_FILE');
        if ($path === false || $path === '') {
            $profile = PHP_OS_FAMILY === 'Windows' ? getenv('LOCALAPPDATA') : false;
            $windowsConfig = $profile ? $profile . '/CampusOps/config.php' : '';
            $path = is_file($windowsConfig) ? $windowsConfig : __DIR__ . '/config.local.php';
        }
        $local = is_file($path) ? require $path : [];
        if (!is_array($local)) throw new RuntimeException('CampusOps configuration must return an array.');
    }
    $value = getenv($key);
    return $value === false ? (string)($local[$key] ?? $default) : $value;
}

function campusops_web_origin(): string
{
    $origin = rtrim(campusops_config('CAMPUSOPS_WEB_ORIGIN', 'http://localhost:5173'), '/');
    if (!preg_match('~\A(?:https://[a-z0-9.-]+(?::[0-9]+)?|http://(?:localhost|127\.0\.0\.1)(?::[0-9]+)?)\z~i', $origin)) {
        throw new RuntimeException('Configure a valid CampusOps web origin.');
    }
    return $origin;
}

function campusops_session(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('CampusOpsSession');
    session_set_cookie_params([
        'path' => '/',
        'secure' => str_starts_with(campusops_web_origin(), 'https://'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function campusops_database(string $prefix = 'CAMPUSOPS_DB_'): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $database = campusops_config($prefix . 'NAME', $prefix === 'CAMPUSOPS_DB_' ? 'campusops_db' : '');
    $user = campusops_config($prefix . 'USER');
    if ($database === '' || $user === '') {
        throw new RuntimeException('Database credentials are required.');
    }
    if ($prefix === 'CAMPUSOPS_DB_' && !in_array($database, ['campusops_db', 'campusops'], true)) {
        throw new RuntimeException('The CampusOps database must be named campusops_db or campusops.');
    }
    $conn = mysqli_init();
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    $ca = campusops_config($prefix . 'SSL_CA');
    if ($ca !== '') {
        $conn->ssl_set(null, null, $ca, null, null);
        $conn->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);
    }
    $conn->real_connect(
        campusops_config($prefix . 'HOST', '127.0.0.1'), $user, campusops_config($prefix . 'PASSWORD'),
        $database, (int)campusops_config($prefix . 'PORT', '3306'), null, $ca === '' ? 0 : MYSQLI_CLIENT_SSL
    );
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+08:00'");
    return $conn;
}
