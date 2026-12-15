<?php
require_once __DIR__ . '/config/auth_lib.php';
auth_require_login();

/**
 * Toner Inventory — thin shell (layout + includes only)
 */
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
$scriptDir = rtrim($scriptDir, '/');
$apiBase = ($scriptDir === '' || $scriptDir === '.') ? '/api' : ($scriptDir . '/api');
$assetBase = ($scriptDir === '' || $scriptDir === '.') ? '' : $scriptDir;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
?><!doctype html>
<html lang="en">
<head>
  <script>window.TONER_API_BASE=<?php echo json_encode($apiBase); ?>;console.info('[Toner] API base =', window.TONER_API_BASE);</script>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Toner Inventory</title>
  <meta name="description" content="Printer toner and ink inventory: MRR deliveries, stock issuance, defective returns and low-stock alerts." />
  <link rel="stylesheet" href="<?php echo htmlspecialchars($assetBase); ?>/assets/css/tailwind.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/tailwind.css'); ?>">
  <link rel="stylesheet" href="<?php echo htmlspecialchars($assetBase); ?>/assets/css/app.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/app.css'); ?>">
  <script src="<?php echo htmlspecialchars($assetBase); ?>/assets/vendor/chart.umd.js"></script>
</head>
<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col">

  <?php require __DIR__ . '/partials/layout/header.php'; ?>

  <div class="h-14 shrink-0" aria-hidden="true"></div>

  <div class="flex-1 flex w-full lg:pl-64">
    <?php require __DIR__ . '/partials/layout/sidebar.php'; ?>
    <?php require __DIR__ . '/partials/layout/sidebar-backdrop.php'; ?>

    <main id="main-area" class="flex-1 min-w-0 p-4 sm:p-6 lg:p-8 overflow-y-auto">
      <div id="global-alerts-container" class="mb-6 space-y-2 hidden"></div>

      <?php require __DIR__ . '/partials/views/dashboard.php'; ?>
      <?php require __DIR__ . '/partials/views/inventory.php'; ?>
      <?php require __DIR__ . '/partials/views/transactions.php'; ?>
      <?php require __DIR__ . '/partials/views/locations.php'; ?>
      <?php require __DIR__ . '/partials/views/logs.php'; ?>
      <?php require __DIR__ . '/partials/views/email-config.php'; ?>
      <?php require __DIR__ . '/partials/views/users.php'; ?>
    </main>
  </div>

  <?php require __DIR__ . '/partials/modals/_backdrop-shell.php'; ?>
  <?php require __DIR__ . '/partials/modals/edit-location.php'; ?>
  <?php require __DIR__ . '/partials/modals/defective-replace.php'; ?>
  <?php require __DIR__ . '/partials/modals/duplicate.php'; ?>
  <?php require __DIR__ . '/partials/modals/lifespan-detail.php'; ?>
  <?php require __DIR__ . '/partials/modals/kpi-detail.php'; ?>
  <?php require __DIR__ . '/partials/modals/mail-log.php'; ?>
  <?php require __DIR__ . '/partials/modals/user-saved.php'; ?>
  <?php require __DIR__ . '/partials/modals/defective-detail.php'; ?>
  <?php require __DIR__ . '/partials/modals/app-confirm.php'; ?>
  <?php require __DIR__ . '/partials/modals/release-detail.php'; ?>

  <?php require __DIR__ . '/partials/layout/toast.php'; ?>
  <?php require __DIR__ . '/partials/layout/global-loading.php'; ?>

  <script type="module" src="<?php echo htmlspecialchars($assetBase); ?>/assets/js/main.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/main.js'); ?>"></script>
</body>
</html>
.