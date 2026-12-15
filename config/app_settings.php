<?php
/**
 * Admin-editable system defaults, stored in dbo.toner_app_settings (key/value).
 * Single source of truth for values that used to be hard-coded in PHP and JS
 * (default reorder level, max units per issuance).
 *
 * The table is created on first use if it does not exist (same effect as running sql/schema.sql).
 */

const APP_SETTING_DEFAULTS = [
    // key => [seed value, min, max]
    'default_reorder_level' => [3, 0, 1000],
    'max_issue_quantity'    => [999, 1, 100000],
];

function app_settings_ensure(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec(
        "IF OBJECT_ID('dbo.toner_app_settings','U') IS NULL
         CREATE TABLE dbo.toner_app_settings (
           setting_key   NVARCHAR(60)  NOT NULL PRIMARY KEY,
           setting_value NVARCHAR(200) NOT NULL,
           updated_at    DATETIME2(6)  NOT NULL DEFAULT SYSUTCDATETIME(),
           updated_by    NVARCHAR(150) NULL
         )"
    );
}

/** All settings as [key => int], falling back to the seed value for any key not yet saved. */
function app_settings_all(PDO $pdo, bool $refresh = false): array {
    static $cache = null;
    if ($cache !== null && !$refresh) return $cache;
    app_settings_ensure($pdo);
    $out = [];
    foreach (APP_SETTING_DEFAULTS as $k => $def) $out[$k] = $def[0];
    foreach ($pdo->query('SELECT setting_key, setting_value FROM dbo.toner_app_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = array_change_key_case($r, CASE_LOWER);
        if (isset(APP_SETTING_DEFAULTS[$r['setting_key']]) && is_numeric($r['setting_value'])) {
            $out[$r['setting_key']] = (int)$r['setting_value'];
        }
    }
    return $cache = $out;
}

function app_setting(PDO $pdo, string $key): int {
    $all = app_settings_all($pdo);
    return $all[$key] ?? (APP_SETTING_DEFAULTS[$key][0] ?? 0);
}

/** Validates and saves one setting. Returns an error string, or null on success. */
function app_setting_save(PDO $pdo, string $key, $value, string $by): ?string {
    if (!isset(APP_SETTING_DEFAULTS[$key])) return "Unknown setting: {$key}";
    [, $min, $max] = APP_SETTING_DEFAULTS[$key];
    if (!is_numeric($value) || (int)$value != $value) return "{$key} must be a whole number.";
    $v = (int)$value;
    if ($v < $min || $v > $max) return "{$key} must be between {$min} and {$max}.";
    app_settings_ensure($pdo);
    $upd = $pdo->prepare('UPDATE dbo.toner_app_settings SET setting_value = ?, updated_at = SYSUTCDATETIME(), updated_by = ? WHERE setting_key = ?');
    $upd->execute([(string)$v, $by, $key]);
    if ($upd->rowCount() === 0) {
        $pdo->prepare('INSERT INTO dbo.toner_app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)')
            ->execute([$key, (string)$v, $by]);
    }
    return null;
}
