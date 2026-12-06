<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();
require_role(['admin']);

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $username = trim($_POST['username'] ?? '');
        $fullName = trim($_POST['full_name'] ?? '');
        $role = $_POST['role'] ?? 'technician';
        $password = (string)($_POST['password'] ?? '');
        if ($username && $fullName && strlen($password) >= 8) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare('INSERT INTO users (username, password_hash, full_name, role) VALUES (?,?,?,?)')
                ->execute([$username, $hash, $fullName, $role]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User created.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Please fill all fields; password must be 8+ characters.'];
        }
    } elseif ($action === 'toggle') {
        $uid = (int)$_POST['user_id'];
        $pdo->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = ?')->execute([$uid]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User status toggled.'];
    } elseif ($action === 'reset_password') {
        $uid = (int)$_POST['user_id'];
        $newPassword = (string)($_POST['new_password'] ?? '');
        if (strlen($newPassword) >= 8) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $uid]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Password reset.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Password must be at least 8 characters.'];
        }
    }
    header('Location: users.php');
    exit;
}

$users = $pdo->query('SELECT * FROM users ORDER BY username')->fetchAll();

$pageTitle = 'Users';
$pageSub = 'Manage who can access the inventory system';
require __DIR__ . '/includes/header.php';
?>

<div class="form-grid" style="grid-template-columns: 1.6fr 1fr; gap:20px;">
  <div class="card">
    <table class="grid">
      <tr><th>Username</th><th>Full Name</th><th>Role</th><th>Last Login</th><th>Status</th><th></th></tr>
      <?php foreach ($users as $u): ?>
        <tr>
          <td><?= h($u['username']) ?></td>
          <td><?= h($u['full_name']) ?></td>
          <td><?= h(ucfirst($u['role'])) ?></td>
          <td class="muted"><?= $u['last_login_at'] ? h(date('M j, Y g:ia', strtotime($u['last_login_at']))) : 'Never' ?></td>
          <td><span class="badge badge-<?= $u['is_active'] ? 'active' : 'retired' ?>"><?= $u['is_active'] ? 'Active' : 'Disabled' ?></span></td>
          <td>
            <form method="post" style="display:inline">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
              <button class="btn btn-outline btn-sm" type="submit"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="card">
    <h3>Add User</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="create">
      <div class="form-row"><label>Username</label><input type="text" name="username" required></div>
      <div class="form-row"><label>Full Name</label><input type="text" name="full_name" required></div>
      <div class="form-row">
        <label>Role</label>
        <select name="role">
          <option value="admin">Admin</option>
          <option value="technician" selected>Technician</option>
          <option value="viewer">Viewer</option>
        </select>
      </div>
      <div class="form-row"><label>Temporary Password (8+ chars)</label><input type="password" name="password" required></div>
      <button class="btn btn-primary" type="submit">Create User</button>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
