<?php
require_once __DIR__ . '/config/auth_lib.php';
auth_start();

// Already logged in → app
if (auth_is_logged_in()) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim($_POST['username'] ?? '');
    $pass = (string)($_POST['password'] ?? '');
    if ($user === '' || $pass === '') {
        $error = 'Username and password are required.';
    } elseif (auth_check_credentials($user, $pass)) {
        auth_login($user);
        try {
            require_once __DIR__ . '/config/db_connect.php';
            if (!function_exists('db')) {
                function db(): PDO { return toner_pdo(); }
            }
            require_once __DIR__ . '/config/activity_log.php';
            activity_log('login', 'Admin signed in', [
                'details' => 'Successful login',
            ], $user);
        } catch (Throwable $e) { /* never block login */ }
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid username or password.';
        // small delay against brute force
        usleep(400000);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sign in — Toner Inventory</title>
  <link rel="stylesheet" href="assets/css/tailwind.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/tailwind.css'); ?>">
  <link rel="stylesheet" href="assets/css/app.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/app.css'); ?>">
</head>
<body class="min-h-screen bg-slate-50 flex items-center justify-center p-4">
  <main class="w-full max-w-sm">
    <div class="flex items-center gap-3 mb-6 justify-center">
      <div class="w-10 h-10 rounded-xl bg-blue-600 text-white flex items-center justify-center">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
      </div>
      <h1 class="text-xl font-semibold text-slate-900">Toner Inventory</h1>
    </div>
    <div class="bg-white rounded-2xl border border-slate-200 p-6">
      <form method="post" action="login.php" class="space-y-4" autocomplete="on">
        <?php if ($error !== ''): ?>
          <div class="px-3.5 py-2.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-sm"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1" for="username">Email</label>
          <input id="username" name="username" type="email" required autofocus value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>"
            class="w-full px-3.5 py-2.5 text-sm rounded-lg border border-slate-200" />
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1" for="password">Password</label>
          <input id="password" name="password" type="password" required class="w-full px-3.5 py-2.5 text-sm rounded-lg border border-slate-200" />
        </div>
        <button type="submit" class="w-full py-2.5 text-sm font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-lg">Sign in</button>
      </form>
    </div>
  </main>
</body>
</html>
