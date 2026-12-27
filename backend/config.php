<?php

function campusops_read_env(string $path): array
{
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) throw new RuntimeException('Cannot read the CampusOps environment file.');

    // Keep values local to the API. Treat passwords and secrets literally, without interpolation.
    $settings = [];
    foreach ($lines as $index => $line) {
        if ($index === 0 && str_starts_with($line, "\xEF\xBB\xBF")) $line = substr($line, 3);
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $pair = explode('=', $line, 2);
        $key = trim($pair[0]);
        if (count($pair) !== 2 || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || isset($settings[$key])) {
            throw new RuntimeException('Invalid or duplicate .env setting on line ' . ($index + 1));
        }
        $value = trim($pair[1]);
        if (str_starts_with($value, '"') || str_starts_with($value, "'")) {
            if (strlen($value) < 2 || !str_ends_with($value, $value[0])) {
                throw new RuntimeException('Unclosed .env value on line ' . ($index + 1));
            }
            $value = substr($value, 1, -1);
        }
        $settings[$key] = $value;
    }
    return $settings;
}

function campusops_local_config(): array
{
    $path = getenv('CAMPUSOPS_CONFIG_FILE');
    if ($path === false || $path === '') {
        $profile = PHP_OS_FAMILY === 'Windows' ? getenv('LOCALAPPDATA') : false;
        $private = $profile ? $profile . '/CampusOps/' : null;
        $paths = [
            $private ? $private . '.env' : null,
            dirname(__DIR__) . '/.env',
            $private ? $private . 'config.php' : null,
            __DIR__ . '/config.local.php',
        ];
        foreach ($paths as $candidate) {
            if ($candidate && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }
        if (!$path) return [];
    }
    if (!is_file($path)) throw new RuntimeException('CampusOps configuration file not found.');
    if (!str_ends_with($path, '.php')) return campusops_read_env($path);

    // Existing installations can still use their original PHP configuration.
    $settings = require $path;
    if (!is_array($settings)) throw new RuntimeException('CampusOps configuration must return an array.');
    return $settings;
}

function campusops_config(string $key, string $default = ''): string
{
    static $local;
    $value = getenv($key);
    if ($value !== false) return $value;
    $local ??= campusops_local_config();
    return (string)($local[$key] ?? $default);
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
    // Older sessions could combine independently signed-in Google accounts.
    if (!isset($_SESSION['google_subject']) && (isset($_SESSION['user_id'])
        || isset($_SESSION['attendance_student_id']) || isset($_SESSION['platform_admin_id']))) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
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
