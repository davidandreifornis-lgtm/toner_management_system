<?php
/**
 * GET -> every defective unit with its serial numbers:
 *   { units: [ { id, batchRef, inkCode, serialNumber, status, replacementSerial, ... } ] }
 * Optional ?ref=TKT-1 limits to one ticket (its batches TKT-1, TKT-1-D2 ...).
 */
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/defective_units.php';
auth_require_api();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') fail('Method not allowed', 405);

try {
    $pdo = db();
    defunits_ensure($pdo);
    $rows = $pdo->query('SELECT * FROM dbo.toner_defective_units ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $units = array_map(fn($r) => defunits_to_json(array_change_key_case($r, CASE_LOWER)), $rows);

    $ref = strtoupper(trim((string)($_GET['ref'] ?? '')));
    if ($ref !== '') {
        $re = '/^' . preg_quote($ref, '/') . '(-D\d+)?$/';
        $units = array_values(array_filter($units, fn($u) => preg_match($re, strtoupper(trim($u['batchRef'])))));
    }
    ok(['units' => $units, 'count' => count($units)]);
} catch (Throwable $e) {
    fail('Server error: ' . $e->getMessage(), 500);
}
