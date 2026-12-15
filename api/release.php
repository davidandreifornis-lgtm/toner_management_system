<?php
/**
 * Stock Issuance — deduct N units (default 1), log RELEASED with yield + issuer + location printer.
 */
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/app_settings.php';
require_once __DIR__ . '/../config/activity_log.php';
require_once __DIR__ . '/../config/mailer.php';
auth_require_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
}

$in = json_input();
$ref = normalize_ref($in['referenceNumber'] ?? $in['ref'] ?? '');
$inkCode = strtoupper(trim((string)($in['inkCode'] ?? $in['itemCode'] ?? $in['item_code'] ?? '')));
$dept = strtoupper(trim((string)($in['department'] ?? '')));
$location = trim((string)($in['location'] ?? ''));
$locationPrinter = trim((string)($in['locationPrinter'] ?? $in['printerName'] ?? ''));
$yield = isset($in['actualYield']) ? (int)$in['actualYield'] : (isset($in['yield']) ? (int)$in['yield'] : null);
$issuedBy = trim((string)($in['issuedBy'] ?? ''));
$notes = trim((string)($in['notes'] ?? $in['note'] ?? ''));
if (mb_strlen($notes) > 500) {
    $notes = mb_substr($notes, 0, 500);
}
$recordedBy = auth_user();
$date = date('Y-m-d');

// Quantity: allow more than 1 when department needs multiple units
$qty = isset($in['quantity']) ? (int)$in['quantity'] : (isset($in['qty']) ? (int)$in['qty'] : 1);
if ($qty < 1) {
    fail('Quantity must be at least 1.');
}

if ($ref === '') fail('Issuance reference is required.');
if ($inkCode === '') fail('Item code is required. Select an item from the list.');
if ($dept === '') fail('Department is required.');
if ($location === '') fail('Location is required.');
if ($issuedBy === '') $issuedBy = $recordedBy;

$pdo = db();

$maxQty = app_setting($pdo, 'max_issue_quantity');
if ($qty > $maxQty) {
    fail("Quantity is too large (max {$maxQty} per ticket).");
}

// Department + location must exist in the Locations master list (when one is configured).
try {
    $locTotal = (int)$pdo->query('SELECT COUNT(*) FROM dbo.toner_locations WHERE is_active = 1')->fetchColumn();
    if ($locTotal > 0) {
        $locChk = $pdo->prepare(
            'SELECT 1 FROM dbo.toner_locations
             WHERE is_active = 1 AND UPPER(LTRIM(RTRIM(department))) = ? AND UPPER(LTRIM(RTRIM(location))) = ?'
        );
        $locChk->execute([strtoupper($dept), strtoupper($location)]);
        if (!$locChk->fetch()) {
            fail("\"{$dept} / {$location}\" is not an active location. Pick one from the list or add it under Locations.", 422);
        }
    }
} catch (PDOException $e) { /* locations table not installed yet: skip validation */ }

/** Optional column helper */
function txn_has_column(PDO $pdo, string $col): bool {
    static $cache = [];
    if (array_key_exists($col, $cache)) return $cache[$col];
    try {
        $s = $pdo->prepare(
            "SELECT 1 AS x FROM sys.columns WHERE object_id = OBJECT_ID('dbo.toner_transactions') AND name = ?"
        );
        $s->execute([$col]);
        $cache[$col] = (bool)$s->fetch();
    } catch (Throwable $e) {
        $cache[$col] = false;
    }
    return $cache[$col];
}

try {
    $pdo->beginTransaction();

    $dup = $pdo->prepare('SELECT id FROM dbo.toner_transactions WITH (UPDLOCK, HOLDLOCK) WHERE reference_number = ?');
    $dup->execute([$ref]);
    if ($dup->fetch()) {
        $pdo->rollBack();
        fail('This reference was already recorded.', 409, [
            'duplicate' => true,
            'referenceNumber' => $ref,
        ]);
    }

    $inv = $pdo->prepare(
        'SELECT * FROM dbo.toner_inventory WITH (UPDLOCK, ROWLOCK) WHERE item_code = ?'
    );
    $inv->execute([$inkCode]);
    $row = $inv->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $pdo->rollBack();
        fail("Item {$inkCode} not found in toner_inventory. Receive it via MRR or Add Toner first.");
    }
    $row = array_change_key_case($row, CASE_LOWER);
    $onHand = (int)($row['quantity'] ?? 0);
    if ($onHand < $qty) {
        $pdo->rollBack();
        fail("Insufficient stock for {$inkCode} (need {$qty}, only {$onHand} on hand).");
    }

    $newQty = $onHand - $qty;
    $upd = $pdo->prepare(
        'UPDATE dbo.toner_inventory SET quantity = ?, updated_at = SYSUTCDATETIME() WHERE id = ?'
    );
    $upd->execute([$newQty, (int)$row['id']]);

    $txnCode = new_txn_code($pdo);

    // Build insert dynamically for optional columns
    $cols = ['txn_code', 'type', 'reference_number', 'ink_code', 'quantity', 'txn_date', 'department', 'location', 'purpose', 'status', 'created_at'];
    $vals = ['?', "'RELEASED'", '?', '?', '?', '?', '?', '?', '?', "'RECORDED'", 'SYSUTCDATETIME()'];
    $params = [$txnCode, $ref, $inkCode, $qty, $date, $dept, $location, 'Stock issuance'];

    if (txn_has_column($pdo, 'actual_yield')) {
        $cols[] = 'actual_yield';
        $vals[] = '?';
        $params[] = $yield;
    }
    if (txn_has_column($pdo, 'issued_by')) {
        $cols[] = 'issued_by';
        $vals[] = '?';
        $params[] = $issuedBy;
    }
    if (txn_has_column($pdo, 'recorded_by')) {
        $cols[] = 'recorded_by';
        $vals[] = '?';
        $params[] = $recordedBy;
    }
    if (txn_has_column($pdo, 'location_printer')) {
        $cols[] = 'location_printer';
        $vals[] = '?';
        $params[] = $locationPrinter !== '' ? $locationPrinter : null;
    }
    if (txn_has_column($pdo, 'notes')) {
        $cols[] = 'notes';
        $vals[] = '?';
        $params[] = $notes !== '' ? $notes : null;
    }

    $sql = 'INSERT INTO dbo.toner_transactions (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $pdo->prepare($sql)->execute($params);

    $pdo->commit();

    // If this toner is still low/out after issuance, email admins
    $mailResult = null;
    try {
        $reorder = (int)($row['reorder_level'] ?? app_setting($pdo, 'default_reorder_level'));
        if ($newQty <= $reorder) {
            // Respects the per-item cooldown: first crossing alerts, repeat issuances don't spam.
            $mailResult = notify_low_stock($pdo);
        }
    } catch (Throwable $e) {
        $mailResult = ['sent' => false, 'error' => $e->getMessage()];
    }

    activity_log('issue_toner', 'Issued toner', [
        'reference' => $ref,
        'itemCode' => $inkCode,
        'details' => 'Issued ' . $qty . ' × ' . $inkCode . ' to ' . $dept . ' / ' . $location . ($issuedBy ? ' (by ' . $issuedBy . ')' : '') . ($notes !== '' ? ' — note: ' . $notes : ''),
    ]);

    ok([
        'message' => 'Issuance recorded',
        'referenceNumber' => $ref,
        'inkCode' => $inkCode,
        'itemCode' => $inkCode,
        'quantity' => $qty,
        'lowStockAlert' => $mailResult,
        'newStock' => $newQty,
        'department' => $dept,
        'location' => $location,
        'locationPrinter' => $locationPrinter,
        'actualYield' => $yield,
        'issuedBy' => $issuedBy,
        'recordedBy' => $recordedBy,
        'notes' => $notes !== '' ? $notes : null,
        'txnCode' => $txnCode,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fail('Server error: ' . $e->getMessage(), 500);
}
