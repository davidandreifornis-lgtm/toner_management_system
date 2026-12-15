<?php
/**
 * Per-unit tracking for defective toner (serial numbers).
 *
 * dbo.toner_transactions (type DEFECTIVE) = the BATCH: ticket ref + quantity.
 * dbo.toner_defective_units              = one row per physical unit in that batch.
 *
 *   unit lifecycle:  DEFECTIVE -> SENT_TO_SUPPLIER -> REPLACED (replacement_serial recorded)
 */

function defunits_ensure(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec(
        "IF OBJECT_ID('dbo.toner_defective_units','U') IS NULL
         CREATE TABLE dbo.toner_defective_units (
           id                     INT IDENTITY(1,1) PRIMARY KEY,
           defective_txn_id       INT           NOT NULL,
           reference_number       NVARCHAR(100) NOT NULL,
           ink_code               NVARCHAR(50)  NOT NULL,
           serial_number          NVARCHAR(100) NULL,
           has_serial             BIT           NOT NULL DEFAULT 1,
           status                 NVARCHAR(30)  NOT NULL DEFAULT 'DEFECTIVE',
           sent_at                DATETIME2(6)  NULL,
           replacement_serial     NVARCHAR(100) NULL,
           replacement_has_serial BIT           NULL,
           replaced_at            DATETIME2(6)  NULL,
           accepted_by            NVARCHAR(150) NULL,
           recorded_by            NVARCHAR(150) NULL,
           created_at             DATETIME2(6)  NOT NULL DEFAULT SYSUTCDATETIME()
         )"
    );
    $pdo->exec(
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='UX_defunit_serial' AND object_id=OBJECT_ID('dbo.toner_defective_units'))
         CREATE UNIQUE INDEX UX_defunit_serial ON dbo.toner_defective_units (ink_code, serial_number) WHERE serial_number IS NOT NULL"
    );
    $pdo->exec(
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_defunit_batch' AND object_id=OBJECT_ID('dbo.toner_defective_units'))
         CREATE INDEX IX_defunit_batch ON dbo.toner_defective_units (defective_txn_id)"
    );
}

/** Canonical form for comparing serials: trimmed, single-spaced, upper-case, max 100 chars. */
function defunits_norm_serial($s): string {
    $s = preg_replace('/\s+/', ' ', trim((string)$s));
    return mb_substr(strtoupper($s), 0, 100);
}

/**
 * Validate one serial entry from the client.
 * Returns [serial|null, hasSerial(bool), errorMessage|null].
 */
function defunits_parse_serial(array $entry, string $label, string $key = 'serial'): array {
    $noSerial = !empty($entry['noSerial']);
    $serial = defunits_norm_serial($entry[$key] ?? '');
    if ($noSerial) return [null, false, null];
    if ($serial === '') return [null, false, "Enter the serial number for {$label}, or tick \"No serial number\"."];
    return [$serial, true, null];
}

function defunits_for_batch(PDO $pdo, int $batchId): array {
    $st = $pdo->prepare('SELECT * FROM dbo.toner_defective_units WHERE defective_txn_id = ? ORDER BY id');
    $st->execute([$batchId]);
    return array_map(fn($r) => array_change_key_case($r, CASE_LOWER), $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Batches flagged BEFORE serial tracking existed have no unit rows. Create them (without serials)
 * from what the batch row already says, so every later step works on units.
 * Idempotent: does nothing when the batch already has unit rows.
 */
function defunits_materialize(PDO $pdo, array $batch, string $recordedBy = ''): array {
    $units = defunits_for_batch($pdo, (int)$batch['id']);
    if ($units) return $units;

    $qty = max(1, (int)($batch['quantity'] ?? 1));
    $status = strtoupper((string)($batch['status'] ?? 'DEFECTIVE'));

    // legacy replacements were stored as RECEIVED rows named REPL-<batch ref>
    $replaced = 0;
    if ($status === 'REPLACED') {
        $replaced = $qty;
    } elseif ($status === 'SENT_TO_SUPPLIER') {
        $st = $pdo->prepare(
            "SELECT COALESCE(SUM(quantity), 0) FROM dbo.toner_transactions
             WHERE type = 'RECEIVED' AND UPPER(LTRIM(RTRIM(reference_number))) = ?"
        );
        $st->execute(['REPL-' . strtoupper(trim((string)$batch['reference_number']))]);
        $replaced = min($qty, (int)$st->fetchColumn());
    }

    $ins = $pdo->prepare(
        'INSERT INTO dbo.toner_defective_units
            (defective_txn_id, reference_number, ink_code, serial_number, has_serial, status, recorded_by)
         VALUES (?, ?, ?, NULL, 0, ?, ?)'
    );
    for ($i = 0; $i < $qty; $i++) {
        $unitStatus = $i < $replaced ? 'REPLACED' : ($status === 'DEFECTIVE' ? 'DEFECTIVE' : 'SENT_TO_SUPPLIER');
        $ins->execute([(int)$batch['id'], $batch['reference_number'], $batch['ink_code'], $unitStatus, $recordedBy !== '' ? $recordedBy : null]);
    }
    return defunits_for_batch($pdo, (int)$batch['id']);
}

/** Existing unit that already uses this defective serial for this item, or null. */
function defunits_find_serial(PDO $pdo, string $inkCode, string $serial): ?array {
    $st = $pdo->prepare('SELECT * FROM dbo.toner_defective_units WHERE UPPER(ink_code) = ? AND UPPER(serial_number) = ?');
    $st->execute([strtoupper(trim($inkCode)), $serial]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? array_change_key_case($r, CASE_LOWER) : null;
}

/** Existing unit that already received this serial as its replacement for this item, or null. */
function defunits_find_replacement_serial(PDO $pdo, string $inkCode, string $serial): ?array {
    $st = $pdo->prepare('SELECT * FROM dbo.toner_defective_units WHERE UPPER(ink_code) = ? AND UPPER(replacement_serial) = ?');
    $st->execute([strtoupper(trim($inkCode)), $serial]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? array_change_key_case($r, CASE_LOWER) : null;
}

function defunits_to_json(array $u): array {
    return [
        'id' => (int)$u['id'],
        'batchId' => (int)$u['defective_txn_id'],
        'batchRef' => $u['reference_number'],
        'inkCode' => $u['ink_code'],
        'serialNumber' => $u['serial_number'],
        'hasSerial' => (bool)$u['has_serial'],
        'status' => $u['status'],
        'sentAt' => $u['sent_at'],
        'replacementSerial' => $u['replacement_serial'],
        'replacementHasSerial' => $u['replacement_has_serial'] === null ? null : (bool)$u['replacement_has_serial'],
        'replacedAt' => $u['replaced_at'],
        'acceptedBy' => $u['accepted_by'],
        'recordedBy' => $u['recorded_by'],
        'createdAt' => $u['created_at'],
    ];
}
