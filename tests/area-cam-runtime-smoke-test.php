<?php
declare(strict_types=1);

/**
 * Smoke test for AreaCam Docker / prototype runtime layout.
 * Run: docker compose exec web php /var/www/html/tests/area-cam-runtime-smoke-test.php
 */

$failures = 0;

function assert_true(bool $ok, string $message): void
{
    global $failures;
    if ($ok) {
        echo "OK  {$message}\n";
        return;
    }
    $failures++;
    echo "NG  {$message}\n";
}

assert_true(extension_loaded('pdo_pgsql'), 'pdo_pgsql extension is loaded');
assert_true(is_dir('/var/www/html/web/area-cameras'), 'prototype directory exists');
assert_true(is_file('/var/www/html/web/area-cameras/index.php'), 'prototype index exists');
assert_true(is_file('/var/www/html/web/area-cameras/snapshot.inc.php'), 'snapshot.inc.php exists');

require_once '/var/www/html/web/area-cameras/snapshot.inc.php';
$paths = area_cam_snapshot_paths();
assert_true(str_ends_with($paths['dir'], '/web/area-cameras/runtime'), 'runtime path resolves under prototype/runtime');
assert_true(is_dir($paths['dir']), 'runtime directory is writable path');
assert_true(is_writable($paths['dir']), 'runtime directory is writable by PHP');

$dsn = getenv('CROWD_DB_DSN') ?: '';
$user = getenv('CROWD_DB_USER') ?: '';
$password = getenv('CROWD_DB_PASSWORD');
$hasDb = $dsn !== '' && $user !== '' && $password !== false && $password !== '';
assert_true($hasDb, 'CROWD_DB_* environment variables are present');

if ($hasDb && strpos($dsn, 'UPSTREAM_POSTGRES_HOST') === false && strpos($dsn, 'CHANGE_ME') === false) {
    try {
        $pdo = new PDO($dsn, $user, (string) $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->query('SELECT 1');
        echo "OK  upstream PostgreSQL accepts a SELECT 1\n";
    } catch (Throwable $e) {
        $msg = preg_replace('/user "[^"]+"/', 'user "REDACTED"', $e->getMessage()) ?? $e->getMessage();
        echo "WARN upstream PostgreSQL connection failed (may be expected off allowlist): " . $msg . "\n";
    }
} else {
    echo "WARN CROWD_DB_* still looks like a placeholder; skip live DB check\n";
}

exit($failures === 0 ? 0 : 1);
