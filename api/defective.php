<?php
/**
 * Defective workflow:
 *  POST { action: "flag", referenceNumber, notes, units: [{ serial, noSerial }] }
 *       — mark units of an issuance defective. One entry in `units` per defective unit, each with the
 *         unit's serial number (or noSerial:true). Count must be <= issued qty - already flagged.
 *         First batch keeps the ticket ref; later batches are stored as <ref>-D2, <ref>-D3 ...
 *  POST { action: "send_to_supplier", referenceNumber }      — ship a defective batch to the supplier
 *  POST { action: "receive_replacement", referenceNumber, acceptedBy,
 *         units: [{ unitId, replacementSerial, noSerial }] }
 *       — supplier returned good units; one entry per unit received with the NEW unit's serial.
 *         stock += number of entries; each defective unit closes as REPLACED (linked to its replacement
 *         serial); the batch closes once every unit is replaced
 */
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/activity_log.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/defective_units.php';
auth_require_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
}

$in = json_input();
$action = strtolower(trim((string)($in['action'] ?? 'flag')));
$ref = normalize_ref($in['referenceNumber'] ?? $in['ref'] ?? '');
$notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 300);
$acceptedBy = trim((string)($in['acceptedBy'] ?? $in['issuedBy'] ?? ''));
$recordedBy = auth_user();

if ($ref === '') fail('Reference number is required.');

$pdo = db();
defunits_ensure($pdo);

function txn_col(PDO $pdo, string $col): bool {
    static $c = [];
    if (array_key_exists($col, $c)) return $c[$col];
    try {
        $s = $pdo->prepare("SELECT 1 AS x FROM sys.columns WHERE object_id = OBJECT_ID('dbo.toner_transactions') AND name = ?");
        $s->execute([$col]);
        $c[$col] = (bool)$s->fetch();
    } catch (Throwable $e) {
        $c[$col] = false;
    }
    return $c[$col];
}

function find_defective(PDO $pdo, string $ref): ?array {
    $ref = strtoupper(trim($ref));
    // Exact match first
    $st = $pdo->prepare(
        "SELECT * FROM dbo.toner_transactions WITH (UPDLOCK, ROWLOCK)
         WHERE UPPER(LTRIM(RTRIM(reference_number))) = ? AND type = 'DEFECTIVE'"
    );
    $st->execute([$ref]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) return array_change_key_case($row, CASE_LOWER);

    // No fuzzy fallback: acting on a similarly-numbered ticket would move stock for the wrong item.
    return null;
}

/** All DEFECTIVE batches of a ticket: exact ref, or ref-D<n>. No fuzzy matching. */
function defect_batches(PDO $pdo, string $ref): array {
    $ref = strtoupper(trim($ref));
    $like = str_replace(['!', '%', '_', '['], ['!!', '!%', '!_', '!['], $ref) . '-D%'; // '!' is the LIKE escape char
    $st = $pdo->prepare(
        "SELECT * FROM dbo.toner_transactions WITH (UPDLOCK, ROWLOCK)
         WHERE type = 'DEFECTIVE'
           AND (UPPER(LTRIM(RTRIM(reference_number))) = ? OR UPPER(LTRIM(RTRIM(reference_number))) LIKE ? ESCAPE '!')
         ORDER BY id"
    );
    $st->execute([$ref, $like]);
    $out = [];
    $re = '/^' . preg_quote($ref, '/') . '(-D\d+)?$/';
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = array_change_key_case($r, CASE_LOWER);
        if (preg_match($re, strtoupper(trim((string)$r['reference_number'])))) $out[] = $r;
    }
    return $out;
}

try {
    // ---------- FLAG (original return defective from issuance) ----------
    if ($action === 'flag' || $action === 'flag_defective') {
        // One entry per defective unit, each with its serial number (validated before touching the DB)
        $unitsIn = $in['units'] ?? null;
        if (!is_array($unitsIn) || count($unitsIn) < 1) {
            fail('Enter the serial number of each defective unit.');
        }
        $parsedUnits = [];
        $seenSerials = [];
        foreach (array_values($unitsIn) as $i => $entry) {
            [$serial, $hasSerial, $err] = defunits_parse_serial((array)$entry, 'unit ' . ($i + 1));
            if ($err) fail($err);
            if ($serial !== null) {
                if (isset($seenSerials[$serial])) fail("Serial number {$serial} is entered more than once.");
                $seenSerials[$serial] = true;
            }
            $parsedUnits[] = [$serial, $hasSerial];
        }

        $pdo->beginTransaction();
        $rel = $pdo->prepare(
            "SELECT * FROM dbo.toner_transactions WITH (UPDLOCK, ROWLOCK)
             WHERE reference_number = ? AND type = 'RELEASED'"
        );
        $rel->execute([$ref]);
        $release = $rel->fetch(PDO::FETCH_ASSOC);
        if (!$release) {
            $pdo->rollBack();
            fail('No completed issuance found for this ticket.');
        }
        $release = array_change_key_case($release, CASE_LOWER);

        $issuedQty = max(1, (int)($release['quantity'] ?? 1));
        $qty = count($parsedUnits);

        // Units already flagged on this ticket (every batch, whatever its status)
        $batches = defect_batches($pdo, $ref);
        $flagged = 0;
        foreach ($batches as $bRow) $flagged += (int)$bRow['quantity'];
        $remaining = $issuedQty - $flagged;
        if ($remaining <= 0) {
            $pdo->rollBack();
            fail("All {$issuedQty} unit(s) on this ticket are already flagged as defective.");
        }
        if ($qty > $remaining) {
            $pdo->rollBack();
            fail("Only {$remaining} of {$issuedQty} unit(s) can still be flagged on this ticket ({$flagged} already flagged).");
        }
        $batchRef = count($batches) === 0 ? $ref : ($ref . '-D' . (count($batches) + 1));

        foreach ($parsedUnits as [$serial, $hasSerial]) {
            if ($serial === null) continue;
            $dupUnit = defunits_find_serial($pdo, (string)$release['ink_code'], $serial);
            if ($dupUnit) {
                $pdo->rollBack();
                fail("Serial number {$serial} is already recorded as defective ({$dupUnit['reference_number']}, " . str_replace('_', ' ', strtolower($dupUnit['status'])) . ').');
            }
        }

        $flag = $pdo->prepare(
            'UPDATE dbo.toner_transactions
             SET defective = 1,
                 defective_at = COALESCE(defective_at, SYSUTCDATETIME()),
                 defective_notes = COALESCE(defective_notes, ?)
             WHERE id = ?'
        );
        $flag->execute([$notes !== '' ? $notes : null, (int)$release['id']]);

        $txnCode = new_txn_code($pdo);
        $cols = ['txn_code', 'type', 'reference_number', 'ink_code', 'quantity', 'txn_date', 'department', 'location', 'purpose', 'status', 'defective', 'created_at'];
        $vals = ['?', "'DEFECTIVE'", '?', '?', '?', 'CAST(GETDATE() AS DATE)', '?', '?', '?', "'DEFECTIVE'", '1', 'SYSUTCDATETIME()'];
        $params = [
            $txnCode,
            $batchRef,
            $release['ink_code'],
            $qty,
            $release['department'] ?? null,
            $release['location'] ?? null,
            $notes !== '' ? $notes : 'Defective return',
        ];
        if (txn_col($pdo, 'recorded_by')) {
            $cols[] = 'recorded_by';
            $vals[] = '?';
            $params[] = $recordedBy;
        }
        $sql = 'INSERT INTO dbo.toner_transactions (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $pdo->prepare($sql)->execute($params);

        $bid = $pdo->prepare('SELECT id FROM dbo.toner_transactions WHERE txn_code = ?');
        $bid->execute([$txnCode]);
        $batchId = (int)$bid->fetchColumn();
        $insUnit = $pdo->prepare(
            'INSERT INTO dbo.toner_defective_units (defective_txn_id, reference_number, ink_code, serial_number, has_serial, status, recorded_by)
             VALUES (?, ?, ?, ?, ?, \'DEFECTIVE\', ?)'
        );
        try {
            foreach ($parsedUnits as [$serial, $hasSerial]) {
                $insUnit->execute([$batchId, $batchRef, $release['ink_code'], $serial, $hasSerial ? 1 : 0, $recordedBy]);
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            fail('One of these serial numbers is already recorded as defective. Check the serials and try again.', 409);
        }
        $pdo->commit();
        $serialList = implode(', ', array_map(fn($u) => $u[0] ?? 'no serial', $parsedUnits));
        activity_log('flag_defective', 'Flagged defective return', [
            'reference' => $batchRef,
            'itemCode' => $release['ink_code'] ?? '',
            'details' => "Flagged {$qty} of {$issuedQty} issued unit(s) defective on ticket {$ref} [serial: {$serialList}]"
                . ($flagged > 0 ? " ({$flagged} flagged earlier)" : ''),
        ]);
        ok([
            'message' => "Flagged {$qty} of {$issuedQty} unit(s) as defective",
            'referenceNumber' => $batchRef,
            'ticket' => $ref,
            'inkCode' => $release['ink_code'],
            'txnCode' => $txnCode,
            'status' => 'DEFECTIVE',
            'quantity' => $qty,
            'issuedQty' => $issuedQty,
            'flaggedQty' => $flagged + $qty,
            'remainingQty' => $remaining - $qty,
            'units' => array_map('defunits_to_json', defunits_for_batch($pdo, $batchId)),
        ]);
    }

    // ---------- SEND TO SUPPLIER ----------
    if ($action === 'send_to_supplier' || $action === 'send_supplier') {
        $pdo->beginTransaction();
        $def = find_defective($pdo, $ref);
        if (!$def) {
            $pdo->rollBack();
            fail('Defective record not found for this reference.');
        }
        $st = strtoupper((string)($def['status'] ?? 'DEFECTIVE'));
        if ($st === 'SENT_TO_SUPPLIER') {
            $pdo->rollBack();
            fail('Already marked as sent to supplier.');
        }
        if ($st === 'REPLACED') {
            $pdo->rollBack();
            fail('Replacement already received for this defective item.');
        }
        $sentAt = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $sentAt = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable $e) {}
        $prevNotes = (string)($def['defective_notes'] ?? '');
        // Store structured timestamps in notes: keep human notes, append meta lines
        $prevNotes = preg_replace('/\n?\[SENT_AT\].*$/m', '', $prevNotes);
        $newNotes = trim($prevNotes);
        if ($newNotes !== '') $newNotes .= "\n";
        $newNotes .= '[SENT_AT] ' . $sentAt;
        try {
            $upd = $pdo->prepare(
                "UPDATE dbo.toner_transactions
                 SET status = 'SENT_TO_SUPPLIER',
                     purpose = CASE
                       WHEN purpose IS NULL OR purpose = '' THEN 'Sent to supplier for replacement'
                       ELSE purpose
                     END,
                     defective_notes = ?
                 WHERE id = ?"
            );
            $upd->execute([$newNotes, (int)$def['id']]);
        } catch (Throwable $eNotes) {
            // Fallback if notes column issue
            $upd = $pdo->prepare(
                "UPDATE dbo.toner_transactions
                 SET status = 'SENT_TO_SUPPLIER',
                     purpose = 'Sent to supplier for replacement'
                 WHERE id = ?"
            );
            $upd->execute([(int)$def['id']]);
        }
        defunits_materialize($pdo, $def, $recordedBy);
        $pdo->prepare(
            "UPDATE dbo.toner_defective_units SET status = 'SENT_TO_SUPPLIER', sent_at = SYSUTCDATETIME()
             WHERE defective_txn_id = ? AND status = 'DEFECTIVE'"
        )->execute([(int)$def['id']]);
        $pdo->commit();
        activity_log('send_to_supplier', 'Sent defective to supplier', [
            'reference' => $ref,
            'itemCode' => $def['ink_code'] ?? '',
            'details' => 'Defective batch (' . (int)($def['quantity'] ?? 1) . ' unit(s)) sent to supplier for replacement',
        ]);
        ok([
            'message' => 'Marked as sent to supplier',
            'referenceNumber' => $ref,
            'status' => 'SENT_TO_SUPPLIER',
            'inkCode' => $def['ink_code'] ?? '',
        ]);
    }

    // ---------- RECEIVE REPLACEMENT ----------
    if ($action === 'receive_replacement' || $action === 'receive') {
        if ($acceptedBy === '') fail('Select the admin who accepted the replacement.');

        $pdo->beginTransaction();
        $def = find_defective($pdo, $ref);
        if (!$def) {
            $pdo->rollBack();
            fail('Defective record not found for this reference.');
        }
        $st = strtoupper((string)($def['status'] ?? 'DEFECTIVE'));
        if ($st === 'REPLACED') {
            $pdo->rollBack();
            fail('Replacement already received for this item.');
        }
        if ($st !== 'SENT_TO_SUPPLIER') {
            $pdo->rollBack();
            fail('Send this item to the supplier first before receiving a replacement.');
        }
        $inkCode = strtoupper(trim((string)$def['ink_code']));

        $allUnits = defunits_materialize($pdo, $def, $recordedBy);
        $batchQty = count($allUnits);
        $sentUnits = [];
        $replacedBefore = 0;
        foreach ($allUnits as $u) {
            if ($u['status'] === 'SENT_TO_SUPPLIER') $sentUnits[(int)$u['id']] = $u;
            if ($u['status'] === 'REPLACED') $replacedBefore++;
        }
        $outstanding = count($sentUnits);
        if ($outstanding <= 0) {
            $pdo->rollBack();
            fail('All units of this defective batch were already replaced.');
        }

        // One entry per unit received, each with the NEW unit's serial number
        $entries = $in['units'] ?? null;
        if (!is_array($entries) || count($entries) < 1) {
            $pdo->rollBack();
            fail('Select the units received from the supplier and enter their new serial numbers.');
        }
        if (count($entries) > $outstanding) {
            $pdo->rollBack();
            fail("You entered " . count($entries) . " unit(s) but only {$outstanding} are still owed by the supplier.");
        }
        $assign = [];      // unitId => [replacementSerial|null, hasSerial]
        $seenRepl = [];
        foreach (array_values($entries) as $i => $entry) {
            $entry = (array)$entry;
            $unitId = isset($entry['unitId']) ? (int)$entry['unitId'] : 0;
            if ($unitId === 0) {
                foreach ($sentUnits as $sid => $_) { if (!isset($assign[$sid])) { $unitId = $sid; break; } }
            }
            if (!isset($sentUnits[$unitId]) || isset($assign[$unitId])) {
                $pdo->rollBack();
                fail('Unit ' . ($i + 1) . ' is not waiting for a replacement (already replaced, or not part of this batch).');
            }
            $unit = $sentUnits[$unitId];
            $label = 'the replacement for ' . ($unit['serial_number'] ?: ('unit #' . $unitId));
            [$rSerial, $rHas, $err] = defunits_parse_serial($entry, $label, 'replacementSerial');
            if ($err) { $pdo->rollBack(); fail($err); }
            if ($rSerial !== null) {
                if (isset($seenRepl[$rSerial])) { $pdo->rollBack(); fail("Replacement serial {$rSerial} is entered more than once."); }
                $seenRepl[$rSerial] = true;
                if ($unit['serial_number'] !== null && strtoupper($unit['serial_number']) === $rSerial) {
                    $pdo->rollBack();
                    fail("Replacement serial {$rSerial} is the same as the defective unit. A replacement must be a different unit.");
                }
                if (defunits_find_serial($pdo, (string)$def['ink_code'], $rSerial)) {
                    $pdo->rollBack();
                    fail("Serial {$rSerial} is recorded as a defective unit, so it cannot be the replacement.");
                }
                $usedBy = defunits_find_replacement_serial($pdo, (string)$def['ink_code'], $rSerial);
                if ($usedBy) {
                    $pdo->rollBack();
                    fail("Serial {$rSerial} was already received as a replacement (batch {$usedBy['reference_number']}).");
                }
            }
            $assign[$unitId] = [$rSerial, $rHas];
        }
        $recvQty = count($assign);
        $complete = ($recvQty === $outstanding);

        // Update defective row
        $recvAt = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $recvAt = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable $e) {}
        $prevNotes = (string)($def['defective_notes'] ?? '');
        $prevNotes = preg_replace('/\n?\[RECV_AT\].*$/m', '', $prevNotes);
        $prevNotes = preg_replace('/\n?\[ACCEPTED_BY\].*$/m', '', $prevNotes);
        $prevNotes = preg_replace('/\n?\[RECORDED_BY\].*$/m', '', $prevNotes);
        $newNotes = trim($prevNotes);
        if ($newNotes !== '') $newNotes .= "\n";
        $newNotes .= '[RECV_AT] ' . $recvAt . "\n[ACCEPTED_BY] " . $acceptedBy . "\n[RECORDED_BY] " . $recordedBy;

        // Partial replacement keeps the batch open (SENT_TO_SUPPLIER); only a full one closes it.
        $sets = $complete ? ["status = 'REPLACED'"] : ["status = 'SENT_TO_SUPPLIER'"];
        $params = [];
        if (txn_col($pdo, 'issued_by')) {
            $sets[] = 'issued_by = ?'; // accepted by
            $params[] = $acceptedBy;
        }
        if (txn_col($pdo, 'recorded_by')) {
            $sets[] = 'recorded_by = ?';
            $params[] = $recordedBy;
        }
        $sets[] = "purpose = ?";
        $params[] = $complete ? 'Replacement received from supplier' : 'Partially replaced by supplier';
        if ($complete && txn_col($pdo, 'defective_notes')) {
            $sets[] = 'defective_notes = ?';
            $params[] = $newNotes;
        }
        $params[] = (int)$def['id'];
        $pdo->prepare(
            'UPDATE dbo.toner_transactions SET ' . implode(', ', $sets) . ' WHERE id = ?'
        )->execute($params);

        // Stock +1
        $inv = $pdo->prepare(
            'SELECT * FROM dbo.toner_inventory WITH (UPDLOCK, ROWLOCK) WHERE item_code = ?'
        );
        $inv->execute([$inkCode]);
        $row = $inv->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            fail("Item {$inkCode} not found in inventory. Cannot add replacement stock.");
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $newQty = (int)$row['quantity'] + $recvQty;
        $pdo->prepare(
            'UPDATE dbo.toner_inventory SET quantity = ?, updated_at = SYSUTCDATETIME() WHERE id = ?'
        )->execute([$newQty, (int)$row['id']]);

        // Log RECEIVED movement
        $txnCode = new_txn_code($pdo);
        $rCols = ['txn_code', 'type', 'reference_number', 'ink_code', 'quantity', 'txn_date', 'purpose', 'status', 'created_at'];
        $rVals = ['?', "'RECEIVED'", '?', '?', '?', 'CAST(GETDATE() AS DATE)', '?', "'RECORDED'", 'SYSUTCDATETIME()'];
        $rParams = [
            $txnCode,
            'REPL-' . $ref,
            $inkCode,
            $recvQty,
            "Supplier replacement for defective {$ref} (" . ($replacedBefore + $recvQty) . " of {$batchQty} replaced)",
        ];
        if (txn_col($pdo, 'issued_by')) {
            $rCols[] = 'issued_by';
            $rVals[] = '?';
            $rParams[] = $acceptedBy;
        }
        if (txn_col($pdo, 'recorded_by')) {
            $rCols[] = 'recorded_by';
            $rVals[] = '?';
            $rParams[] = $recordedBy;
        }
        if (txn_col($pdo, 'supplier')) {
            // optional leave null
        }
        $pdo->prepare(
            'INSERT INTO dbo.toner_transactions (' . implode(', ', $rCols) . ') VALUES (' . implode(', ', $rVals) . ')'
        )->execute($rParams);

        $updUnit = $pdo->prepare(
            "UPDATE dbo.toner_defective_units
             SET status = 'REPLACED', replacement_serial = ?, replacement_has_serial = ?, replaced_at = SYSUTCDATETIME(),
                 accepted_by = ?, recorded_by = ?
             WHERE id = ?"
        );
        $pairs = [];
        foreach ($assign as $uid => [$rSerial, $rHas]) {
            $updUnit->execute([$rSerial, $rHas ? 1 : 0, $acceptedBy, $recordedBy, $uid]);
            $pairs[] = ($sentUnits[$uid]['serial_number'] ?: 'no serial') . ' -> ' . ($rSerial ?? 'no serial');
        }
        $pdo->commit();

        try { notify_low_stock($pdo); } catch (Throwable $e) { /* ignore */ }

        activity_log('receive_replacement', 'Received supplier replacement', [
            'reference' => $ref,
            'itemCode' => $inkCode,
            'details' => 'Replacement accepted by ' . $acceptedBy . "; stock +{$recvQty} (" . ($replacedBefore + $recvQty) . " of {$batchQty} replaced) [defective -> replacement: " . implode('; ', $pairs) . ']',
        ]);
        ok([
            'message' => $complete
                ? "Replacement received — stock increased by {$recvQty}"
                : "Partial replacement: stock +{$recvQty}. " . ($outstanding - $recvQty) . ' unit(s) still owed by the supplier.',
            'referenceNumber' => $ref,
            'replacementRef' => 'REPL-' . $ref,
            'inkCode' => $inkCode,
            'newStock' => $newQty,
            'acceptedBy' => $acceptedBy,
            'recordedBy' => $recordedBy,
            'status' => $complete ? 'REPLACED' : 'SENT_TO_SUPPLIER',
            'quantity' => $recvQty,
            'batchQty' => $batchQty,
            'replacedQty' => $replacedBefore + $recvQty,
            'outstandingQty' => $outstanding - $recvQty,
            'txnCode' => $txnCode,
            'units' => array_map('defunits_to_json', defunits_for_batch($pdo, (int)$def['id'])),
        ]);
    }

    fail('Unknown action. Use flag, send_to_supplier, or receive_replacement.', 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fail('Server error: ' . $e->getMessage(), 500);
}
