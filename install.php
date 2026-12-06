<?php
/**
 * Run this once in the browser after importing sql/schema.sql, then DELETE
 * this file (or move it out of the web root). It creates the default admin
 * account with a properly generated password hash.
 */
require_once __DIR__ . '/includes/db.php';

$pdo = db();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM users');
$stmt->execute();
$userCount = (int)$stmt->fetchColumn();

$done = false;
$newPassword = null;
if ($userCount === 0 && ($_SERVER['REQUEST_METHOD'] === 'POST')) {
    $newPassword = bin2hex(random_bytes(6));
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)')
        ->execute(['admin', $hash, 'System Administrator', 'admin']);
    $done = true;
}
?>
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><title>Install · Service IT+ Inventory</title>
<style>body{font-family:Arial,sans-serif;max-width:560px;margin:60px auto;color:#23243a;}
code{background:#f1f1f1;padding:2px 6px;border-radius:4px;} .box{border:1px solid #ddd;border-radius:10px;padding:20px;}
button{background:#F16A21;color:#fff;border:none;padding:10px 18px;border-radius:7px;font-weight:bold;cursor:pointer;}</style>
</head><body>
<h2>Service IT+ Asset Inventory — Setup</h2>
<div class="box">
<?php if ($userCount > 0): ?>
  <p>A user account already exists (<?= $userCount ?> found). Setup has already run.</p>
  <p><strong>For security, please delete <code>install.php</code> now.</strong></p>
<?php elseif ($done): ?>
  <p>Admin account created:</p>
  <p>Username: <code>admin</code><br>Password: <code><?= htmlspecialchars($newPassword) ?></code></p>
  <p>Save this password now — it will not be shown again. Log in and change it (via the Users page), then <strong>delete install.php</strong>.</p>
  <p><a href="login.php">Go to login →</a></p>
<?php else: ?>
  <p>No users found yet. Click below to create the default <code>admin</code> account.</p>
  <form method="post"><button type="submit">Create Admin Account</button></form>
<?php endif; ?>
</div>
</body></html>
