<?php
/**
 * Toner Management System - scheduled low-stock checker (CLI)
 *
 * Run by Windows Task Scheduler so alerts go out even when nobody is using the app.
 * It reuses the app's own notify_low_stock(), so it automatically uses:
 *   - the SMTP + recipient + cooldown settings saved in "Email Configuration"
 *   - the same cooldown file as the web app (storage/low_stock_alerts.json),
 *     so you will NOT get duplicate emails from the app and the scheduler.
 *
 * Usage:
 *   php inventory_checker.php            normal run (respects cooldown)
 *   php inventory_checker.php --force    ignore cooldown (for testing)
 *
 * Exit code: 0 = OK (sent, or nothing to send), 1 = error (shows as failed in Task Scheduler).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This checker must be run from the command line.\n");
}

date_default_timezone_set('Asia/Manila');

$projectRoot = dirname(__DIR__);
$logFile     = __DIR__ . DIRECTORY_SEPARATOR . 'inventory_checker.log';
$lockFile    = __DIR__ . DIRECTORY_SEPARATOR . 'inventory_checker.lock';
$force       = in_array('--force', $argv ?? [], true);

function logMessage(string $message): void
{
    global $logFile;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    echo $line;
    // Keep the log from growing forever (rotate at ~1 MB).
    if (is_file($logFile) && filesize($logFile) > 1048576) {
        @rename($logFile, $logFile . '.old');
    }
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

// Prevent two runs overlapping (e.g. a slow SMTP server).
$lock = @fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    logMessage('SKIPPED: another checker run is still in progress.');
    exit(0);
}

try {
    // Preflight: the CLI PHP needs the same extensions as Apache's PHP.
    foreach (['pdo_sqlsrv', 'openssl'] as $ext) {
        if (!extension_loaded($ext)) {
            throw new RuntimeException(
                "PHP extension '{$ext}' is not loaded in the CLI PHP (" . PHP_BINARY . "). "
                . 'Enable it in ' . (php_ini_loaded_file() ?: 'php.ini') . '.'
            );
        }
    }

    require_once $projectRoot . '/config/db_connect.php';
    require_once $projectRoot . '/config/mailer.php';

    // mailer.php expects db() to exist (normally defined by config/bootstrap.php,
    // which can't be used here because it starts sessions and sends HTTP headers).
    if (!function_exists('db')) {
        function db(): PDO
        {
            return toner_pdo();
        }
    }

    // The scheduled run can fire before the network/SQL Server is ready (seen in the logs as
    // "Named Pipes ... could not open a connection"). Retry a few times instead of skipping the day.
    $pdo = null;
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        try {
            $pdo = toner_pdo();
            $pdo->query('SELECT 1');
            break;
        } catch (Throwable $e) {
            logMessage("DB connect attempt {$attempt}/4 failed: " . $e->getMessage());
            if ($attempt === 4) { throw $e; }
            sleep(30);
        }
    }

    $result = notify_low_stock($pdo, $force ? ['force' => true] : []);

    $low = (int)($result['low_count'] ?? 0);
    $out = (int)($result['out_count'] ?? 0);
    $summary = "low={$low} out={$out}";

    if (!empty($result['sent'])) {
        logMessage("ALERT SENT to " . implode(', ', $result['to'] ?? []) . " ({$summary}, items emailed: " . (int)($result['alerted'] ?? 0) . ').');
        exit(0);
    }

    $reason = $result['reason'] ?? '';
    if ($reason === 'none_to_alert') {
        logMessage('OK: ' . ($result['message'] ?? 'Nothing to alert.') . " ({$summary})");
        exit(0);
    }

    // Not sent and not a normal "nothing to do" -> real problem.
    $err = $result['error'] ?? ($reason !== '' ? $reason : 'unknown error');
    throw new RuntimeException("Alert NOT sent ({$summary}): {$err}");
} catch (Throwable $e) {
    logMessage('ERROR: ' . $e->getMessage());
    exit(1);
} finally {
    if (isset($lock) && is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
