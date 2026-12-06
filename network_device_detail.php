<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/network_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$pdo = db();

$stmt = $pdo->prepare('SELECT * FROM discovered_devices WHERE id = ?');
$stmt->execute([$id]);
$device = $stmt->fetch();
if (!$device) { http_response_code(404); die('Device not found.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $user = current_user();
    if ($action === 'link') {
        $machineId = $_POST['machine_id'] !== '' ? (int)$_POST['machine_id'] : null;
        link_device_to_machine($id, $machineId);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Link updated.'];
    } elseif ($action === 'assign_employee') {
        $employeeId = $_POST['employee_id'] !== '' ? (int)$_POST['employee_id'] : null;
        assign_employee_to_device($id, $employeeId, (int)$user['id']);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Assignment updated.'];
    } elseif ($action === 'notes') {
        $pdo->prepare('UPDATE discovered_devices SET notes = ? WHERE id = ?')->execute([trim($_POST['notes'] ?? ''), $id]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Notes saved.'];
    }
    header('Location: network_device_detail.php?id=' . $id);
    exit;
}

$employees = $pdo->query("SELECT id, first_name, last_name FROM employees WHERE status='active' ORDER BY first_name")->fetchAll();
$machines = $pdo->query('SELECT id, hostname FROM machines ORDER BY hostname')->fetchAll();

$ports = $pdo->prepare('SELECT * FROM discovered_device_ports WHERE device_id = ? ORDER BY is_active DESC, port');
$ports->execute([$id]);
$ports = $ports->fetchAll();

$history = $pdo->prepare('SELECT * FROM network_change_log WHERE device_id = ? ORDER BY changed_at DESC LIMIT 200');
$history->execute([$id]);
$history = $history->fetchAll();

$pageTitle = $device['ip_address'];
$pageSub = ($device['hostname'] ?: 'Unknown hostname') . ' · ' . ($device['device_type'] ?: 'Unclassified device');
$topbarRight = back_link('network_devices.php');
require __DIR__ . '/includes/header.php';
?>

<div class="form-grid" style="grid-template-columns:1fr 1fr; gap:20px;">
  <div class="card">
    <h3>Device Information</h3>
    <table class="grid">
      <tr><th>IP Address</th><td><?= h($device['ip_address']) ?></td></tr>
      <tr><th>MAC Address</th><td><?= h($device['mac_address']) ?: '—' ?></td></tr>
      <tr><th>Vendor</th><td><?= h($device['vendor']) ?: '—' ?></td></tr>
      <tr><th>Hostname</th><td><?= h($device['hostname']) ?: '—' ?></td></tr>
      <tr><th>Device Type</th><td><?= h($device['device_type']) ?: '—' ?></td></tr>
      <tr><th>Status</th><td><?= $device['status'] === 'Online' ? '<span class="badge badge-active">Online</span>' : (h($device['status']) ?: '—') ?></td></tr>
      <tr><th>First Seen</th><td><?= h(date('M j, Y g:ia', strtotime($device['first_seen_at']))) ?></td></tr>
      <tr><th>Last Seen</th><td><?= h(date('M j, Y g:ia', strtotime($device['last_seen_at']))) ?></td></tr>
    </table>
  </div>

  <div>
    <div class="card">
      <h3>Assigned Employee</h3>
      <p class="muted" style="font-size:12.5px;">For devices tied to a specific person's desk — an IP phone, a personal printer, etc.</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="assign_employee">
        <div class="form-row">
          <select name="employee_id">
            <option value="">— Unassigned —</option>
            <?php foreach ($employees as $e): ?>
              <option value="<?= $e['id'] ?>" <?= $device['employee_id'] == $e['id'] ? 'selected' : '' ?>><?= h($e['first_name'] . ' ' . $e['last_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn-primary btn-sm" type="submit">Save Assignment</button>
      </form>
    </div>

    <div class="card">
      <h3>Link to Inventoried Machine</h3>
      <p class="muted" style="font-size:12.5px;">If this device is one of your already-inventoried PCs, link it here to connect network discovery with the asset record.</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="link">
        <div class="form-row">
          <select name="machine_id">
            <option value="">— Not linked —</option>
            <?php foreach ($machines as $m): ?>
              <option value="<?= $m['id'] ?>" <?= $device['linked_machine_id'] == $m['id'] ? 'selected' : '' ?>><?= h($m['hostname']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn-primary btn-sm" type="submit">Save Link</button>
      </form>
    </div>

    <div class="card">
      <h3>Notes</h3>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="notes">
        <div class="form-row"><textarea name="notes" rows="3"><?= h($device['notes']) ?></textarea></div>
        <button class="btn btn-primary btn-sm" type="submit">Save Notes</button>
      </form>
    </div>
  </div>
</div>

<div class="card">
  <h3>Open Ports</h3>
  <table class="grid">
    <tr><th>Port</th><th>Protocol</th><th>Service</th><th>Status</th></tr>
    <?php foreach ($ports as $p): ?>
      <tr>
        <td><strong><?= h($p['port']) ?></strong></td>
        <td class="muted"><?= h($p['protocol']) ?></td>
        <td><?= h($p['service']) ?: '—' ?></td>
        <td><?= $p['is_active'] ? '<span class="badge badge-active">Open</span>' : '<span class="badge badge-retired">Closed</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$ports): ?><tr><td colspan="4" class="muted">No open ports reported for this device.</td></tr><?php endif; ?>
  </table>
</div>

<div class="card">
  <h3>Change History</h3>
  <ul class="timeline">
    <?php foreach ($history as $c): ?>
      <li>
        <div class="ts"><?= h(date('M j, Y g:ia', strtotime($c['changed_at']))) ?></div>
        <div class="desc">
          <span class="tag tag-<?= h($c['change_type']) ?>"><?= h($c['change_type']) ?></span>
          <span class="muted">[<?= h($c['category']) ?>]</span>
          <b><?= h($c['field_name']) ?></b>
          <?php if ($c['change_type'] === 'modified'): ?>
            : <b><?= h($c['old_value'] ?: '—') ?></b> → <b><?= h($c['new_value'] ?: '—') ?></b>
          <?php elseif ($c['change_type'] === 'added'): ?>
            added<?= $c['new_value'] ? ' — ' . h($c['new_value']) : '' ?>
          <?php else: ?>
            removed
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
    <?php if (!$history): ?><li class="muted">No changes recorded for this device yet.</li><?php endif; ?>
  </ul>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
