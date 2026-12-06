<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$pdo = db();
$stats = [
    'machines'   => $pdo->query('SELECT COUNT(*) FROM machines')->fetchColumn(),
    'employees'  => $pdo->query("SELECT COUNT(*) FROM employees WHERE status='active'")->fetchColumn(),
    'unassigned' => $pdo->query('SELECT COUNT(*) FROM machines WHERE employee_id IS NULL')->fetchColumn(),
    'scans_7d'   => $pdo->query('SELECT COUNT(*) FROM machine_scans WHERE uploaded_at >= NOW() - INTERVAL 7 DAY')->fetchColumn(),
    'pending_reboot' => $pdo->query('SELECT COUNT(*) FROM machines WHERE pending_reboot = 1')->fetchColumn(),
    'network_devices' => $pdo->query('SELECT COUNT(*) FROM discovered_devices')->fetchColumn(),
];

$recentChanges = $pdo->query(
    "SELECT cl.*, m.hostname
     FROM change_log cl JOIN machines m ON m.id = cl.machine_id
     ORDER BY cl.changed_at DESC LIMIT 15"
)->fetchAll();

$staleMachines = $pdo->query(
    "SELECT id, hostname, last_scan_at FROM machines
     WHERE last_scan_at IS NULL OR last_scan_at < NOW() - INTERVAL 30 DAY
     ORDER BY last_scan_at IS NULL DESC, last_scan_at ASC LIMIT 8"
)->fetchAll();

$pageTitle = 'Dashboard';
$pageSub = 'Overview of assets, assignments, and recent activity';
require __DIR__ . '/includes/header.php';
?>

<div class="stat-grid">
  <div class="stat-card"><div class="num"><?= (int)$stats['machines'] ?></div><div class="label">Total Machines</div></div>
  <div class="stat-card alt"><div class="num"><?= (int)$stats['employees'] ?></div><div class="label">Active Employees</div></div>
  <div class="stat-card"><div class="num"><?= (int)$stats['unassigned'] ?></div><div class="label">Unassigned Machines</div></div>
  <div class="stat-card alt"><div class="num"><?= (int)$stats['scans_7d'] ?></div><div class="label">Scans Uploaded (7 days)</div></div>
  <div class="stat-card"><div class="num"><?= (int)$stats['pending_reboot'] ?></div><div class="label">Machines Pending Reboot</div></div>
  <div class="stat-card alt"><div class="num"><?= (int)$stats['network_devices'] ?></div><div class="label">Network Devices Discovered</div></div>
</div>

<div class="form-grid" style="grid-template-columns: 1.4fr 1fr; gap:20px;">
  <div class="card">
    <h3>Recent Changes <a href="change_log.php" class="btn btn-outline btn-sm">View all</a></h3>
    <ul class="timeline">
      <?php if (!$recentChanges): ?>
        <li class="muted">No changes recorded yet — upload a scan to get started.</li>
      <?php endif; ?>
      <?php foreach ($recentChanges as $c): ?>
        <li>
          <div class="ts"><?= h(date('M j, Y g:ia', strtotime($c['changed_at']))) ?> · <a href="machine_detail.php?id=<?= $c['machine_id'] ?>"><?= h($c['hostname']) ?></a></div>
          <div class="desc">
            <span class="tag tag-<?= h($c['change_type']) ?>"><?= h($c['change_type']) ?></span>
            <b><?= h($c['field_name']) ?></b>
            <?php if ($c['change_type'] === 'modified'): ?>
              changed from <b><?= h($c['old_value'] ?: '—') ?></b> to <b><?= h($c['new_value'] ?: '—') ?></b>
            <?php elseif ($c['change_type'] === 'added'): ?>
              added<?= $c['new_value'] ? ' (' . h($c['new_value']) . ')' : '' ?>
            <?php else: ?>
              removed
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>

  <div class="card">
    <h3>Needs a Fresh Scan</h3>
    <table class="grid">
      <tr><th>Machine</th><th>Last Scan</th></tr>
      <?php foreach ($staleMachines as $m): ?>
        <tr>
          <td><a href="machine_detail.php?id=<?= $m['id'] ?>"><?= h($m['hostname']) ?></a></td>
          <td class="muted"><?= $m['last_scan_at'] ? h(date('M j, Y', strtotime($m['last_scan_at']))) : 'Never' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$staleMachines): ?><tr><td colspan="2" class="muted">All machines scanned recently. 🎉</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
