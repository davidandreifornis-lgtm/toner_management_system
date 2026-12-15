/* ==========================================================================
   Toner Inventory - upgrade script
   Adds:  1) dbo.toner_app_settings      (system defaults, replaces hard-coded values)
          2) dbo.toner_defective_units   (serial number of each defective unit + its replacement)

   - Safe to run more than once (every step checks first).
   - Does NOT change or delete any existing table or data.
   - BEFORE YOU RUN: take a backup, and select the correct database below.
   ========================================================================== */

-- >>> Change this to your PRODUCTION database name (your config currently says toner_inventory_test) <<<
-- USE [toner_inventory];
-- GO

SET NOCOUNT ON;
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ---------- 1) System defaults ---------- */
IF OBJECT_ID('dbo.toner_app_settings', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.toner_app_settings (
        setting_key   NVARCHAR(60)  NOT NULL PRIMARY KEY,
        setting_value NVARCHAR(200) NOT NULL,
        updated_at    DATETIME2(6)  NOT NULL CONSTRAINT DF_appset_upd DEFAULT SYSUTCDATETIME(),
        updated_by    NVARCHAR(150) NULL
    );
    PRINT 'Created dbo.toner_app_settings';
END
ELSE PRINT 'dbo.toner_app_settings already exists - skipped';
GO

-- Starting values = what the old code hard-coded. Edit later in the app (Locations & Suppliers > System defaults).
IF NOT EXISTS (SELECT 1 FROM dbo.toner_app_settings WHERE setting_key = 'default_reorder_level')
    INSERT INTO dbo.toner_app_settings (setting_key, setting_value, updated_by) VALUES ('default_reorder_level', '3', 'upgrade script');
IF NOT EXISTS (SELECT 1 FROM dbo.toner_app_settings WHERE setting_key = 'max_issue_quantity')
    INSERT INTO dbo.toner_app_settings (setting_key, setting_value, updated_by) VALUES ('max_issue_quantity', '999', 'upgrade script');
GO

/* ---------- 2) Defective units (serial numbers) ----------
   toner_transactions (type DEFECTIVE) stays the "batch": ticket ref + quantity.
   This table holds one row per physical unit in that batch.
   Lifecycle: DEFECTIVE -> SENT_TO_SUPPLIER -> REPLACED                          */
IF OBJECT_ID('dbo.toner_defective_units', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.toner_defective_units (
        id                     INT IDENTITY(1,1) PRIMARY KEY,
        defective_txn_id       INT           NOT NULL,   -- toner_transactions.id of the DEFECTIVE batch
        reference_number       NVARCHAR(100) NOT NULL,   -- batch ref: TKT-1, TKT-1-D2 ...
        ink_code               NVARCHAR(50)  NOT NULL,
        serial_number          NVARCHAR(100) NULL,       -- serial of the defective unit (NULL = unit has none)
        has_serial             BIT           NOT NULL CONSTRAINT DF_defunit_hs DEFAULT 1,
        status                 NVARCHAR(30)  NOT NULL CONSTRAINT DF_defunit_st DEFAULT 'DEFECTIVE',
        sent_at                DATETIME2(6)  NULL,
        replacement_serial     NVARCHAR(100) NULL,       -- serial of the good unit that replaced it
        replacement_has_serial BIT           NULL,
        replaced_at            DATETIME2(6)  NULL,
        accepted_by            NVARCHAR(150) NULL,
        recorded_by            NVARCHAR(150) NULL,
        created_at             DATETIME2(6)  NOT NULL CONSTRAINT DF_defunit_cr DEFAULT SYSUTCDATETIME()
    );
    PRINT 'Created dbo.toner_defective_units';
END
ELSE PRINT 'dbo.toner_defective_units already exists - skipped';
GO

-- The same serial can never be flagged defective twice for the same toner (enforced by the database itself)
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_defunit_serial' AND object_id = OBJECT_ID('dbo.toner_defective_units'))
    CREATE UNIQUE INDEX UX_defunit_serial ON dbo.toner_defective_units (ink_code, serial_number) WHERE serial_number IS NOT NULL;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_defunit_batch' AND object_id = OBJECT_ID('dbo.toner_defective_units'))
    CREATE INDEX IX_defunit_batch ON dbo.toner_defective_units (defective_txn_id);
GO

/* ---------- Verify ---------- */
SELECT 'toner_app_settings'    AS [table], COUNT(*) AS [rows] FROM dbo.toner_app_settings
UNION ALL
SELECT 'toner_defective_units' AS [table], COUNT(*)           FROM dbo.toner_defective_units;

SELECT setting_key, setting_value FROM dbo.toner_app_settings ORDER BY setting_key;
PRINT 'Upgrade complete.';
