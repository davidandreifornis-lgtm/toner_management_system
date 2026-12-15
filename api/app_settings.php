<?php
/**
 * System defaults (editable):
 *   GET  -> { settings: { defaultReorderLevel, maxIssueQuantity } }
 *   PUT  { defaultReorderLevel?, maxIssueQuantity? }
 */
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/activity_log.php';
require_once __DIR__ . '/../config/app_settings.php';
auth_require_api();

$pdo = db();
$map = ['defaultReorderLevel' => 'default_reorder_level', 'maxIssueQuantity' => 'max_issue_quantity'];

function settings_payload(PDO $pdo, array $map): array {
    $all = app_settings_all($pdo);
    $out = [];
    foreach ($map as $js => $key) $out[$js] = $all[$key];
    return $out;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        ok(['settings' => settings_payload($pdo, $map)]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'PUT' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        $in = json_input();
        $changed = [];
        foreach ($map as $js => $key) {
            if (!array_key_exists($js, $in)) continue;
            $err = app_setting_save($pdo, $key, $in[$js], auth_user());
            if ($err) fail($err);
            $changed[] = "{$js}={$in[$js]}";
        }
        if (!$changed) fail('Nothing to update.');
        activity_log('update_system_defaults', 'Updated system defaults', ['details' => implode(', ', $changed)]);
        app_settings_all($pdo, true); // drop the per-request cache
        ok(['message' => 'Defaults saved', 'settings' => settings_payload($pdo, $map)]);
    }
    fail('Method not allowed', 405);
} catch (Throwable $e) {
    fail('Server error: ' . $e->getMessage(), 500);
}
