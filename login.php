<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (current_user()) {
    header('Location: ' . APP_BASE_URL . 'index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    try {
        if ($username === '' || $password === '') {
            $error = 'Please enter your username and password.';
        } elseif (attempt_login($username, $password)) {
            header('Location: ' . APP_BASE_URL . 'index.php');
            exit;
        } else {
            $error = 'Invalid username or password, or the account is inactive.';
        }
    } catch (Throwable $e) {
        error_log('Login error: ' . $e->getMessage());
        $error = 'Login is temporarily unavailable. Please try again or contact IT.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in · <?= APP_NAME ?></title>
<link rel="stylesheet" href="<?= APP_BASE_URL ?>assets/css/style.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-card">
    <img class="logo-mark" src="<?= APP_BASE_URL ?>assets/img/logo-mark.svg" alt="Service IT+">
    <h2>Service IT+</h2>
    <p class="tag">IT Asset Inventory System</p>
    <?php if ($error): ?><div class="err-msg" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="post">
      <div class="form-row" style="text-align:left;">
        <label>Username</label>
        <input type="text" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required autofocus>
      </div>
      <div class="form-row" style="text-align:left;">
        <label>Password</label>
        <input type="password" name="password" required>
      </div>
      <button class="btn btn-primary" type="submit">Log In</button>
    </form>
  </div>
</div>
</body>
</html>
