<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$pdo = db();

$stmt = $pdo->prepare('SELECT * FROM machines WHERE id = ?');
$stmt->execute([$id]);
$machine = $stmt->fetch();
if (!$machine) { http_response_code(404); die('Machine not found.'); }

// ---- Handle form posts (assign employee / edit details) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $user = current_user();

    if ($action === 'assign') {
        $empId = $_POST['employee_id'] !== '' ? (int)$_POST['employee_id'] : null;
        assign_employee($id, $empId, (int)$user['id']);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Assignment updated.'];
    } elseif ($action === 'update_details') {
        $newStatus = $_POST['status'] ?? $machine['status'];
        $newTag    = trim($_POST['asset_tag'] ?? '') ?: null;
        $newType   = $_POST['machine_type'] ?? $machine['machine_type'];
        $newNotes  = trim($_POST['notes'] ?? '');

        if ($newStatus !== $machine['status']) {
            log_change($id, null, 'status', 'modified', 'status', $machine['status'], $newStatus, (int)$user['id']);
        }
        if ($newTag !== $machine['asset_tag']) {
            log_change($id, null, 'other', 'modified', 'asset_tag', $machine['asset_tag'], $newTag, (int)$user['id']);
        }
        $pdo->prepare('UPDATE machines SET status=?, asset_tag=?, machine_type=?, notes=? WHERE id=?')
            ->execute([$newStatus, $newTag, $newType, $newNotes, $id]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Machine details updated.'];
    }
    header('Location: machine_detail.php?id=' . $id . '#' . ($_POST['return_tab'] ?? 'overview'));
    exit;
}

$employees = $pdo->query("SELECT id, first_name, last_name FROM employees WHERE status='active' ORDER BY first_name")->fetchAll();

$software = $pdo->prepare('SELECT * FROM machine_software WHERE machine_id = ? ORDER BY is_active DESC, name');
$software->execute([$id]);
$software = $software->fetchAll();

$patches = $pdo->prepare('SELECT * FROM machine_patches WHERE machine_id = ? ORDER BY is_active DESC, installed_on DESC');
$patches->execute([$id]);
$patches = $patches->fetchAll();

$disks = $pdo->prepare('SELECT * FROM machine_disks WHERE machine_id = ?');
$disks->execute([$id]);
$disks = $disks->fetchAll();

$displays = $pdo->prepare('SELECT * FROM machine_displays WHERE machine_id = ?');
$displays->execute([$id]);
$displays = $displays->fetchAll();

$network = $pdo->prepare('SELECT * FROM machine_network WHERE machine_id = ?');
$network->execute([$id]);
$network = $network->fetchAll();

$battery = $pdo->prepare('SELECT * FROM machine_battery WHERE machine_id = ?');
$battery->execute([$id]);
$battery = $battery->fetch();

$physicalDisks = $pdo->prepare('SELECT * FROM machine_physical_disks WHERE machine_id = ? ORDER BY is_active DESC, friendly_name');
$physicalDisks->execute([$id]);
$physicalDisks = $physicalDisks->fetchAll();

$antivirus = $pdo->prepare('SELECT * FROM machine_antivirus WHERE machine_id = ?');
$antivirus->execute([$id]);
$antivirus = $antivirus->fetchAll();

$bitlocker = $pdo->prepare('SELECT * FROM machine_bitlocker WHERE machine_id = ?');
$bitlocker->execute([$id]);
$bitlocker = $bitlocker->fetchAll();

$firewall = $pdo->prepare('SELECT * FROM machine_firewall_profiles WHERE machine_id = ?');
$firewall->execute([$id]);
$firewall = $firewall->fetchAll();

$localAdmins = $pdo->prepare('SELECT * FROM machine_local_admins WHERE machine_id = ? ORDER BY is_active DESC, name');
$localAdmins->execute([$id]);
$localAdmins = $localAdmins->fetchAll();

$listeningPorts = $pdo->prepare('SELECT * FROM machine_listening_ports WHERE machine_id = ? ORDER BY local_port');
$listeningPorts->execute([$id]);
$listeningPorts = $listeningPorts->fetchAll();

$services = $pdo->prepare("SELECT * FROM machine_services WHERE machine_id = ? ORDER BY state = 'Running' DESC, display_name");
$services->execute([$id]);
$services = $services->fetchAll();

$history = $pdo->prepare('SELECT cl.*, u.full_name AS changed_by_name FROM change_log cl LEFT JOIN users u ON u.id = cl.changed_by WHERE machine_id = ? ORDER BY changed_at DESC LIMIT 200');
$history->execute([$id]);
$history = $history->fetchAll();

$scans = $pdo->prepare('SELECT id, uploaded_filename, match_method, uploaded_at FROM machine_scans WHERE machine_id = ? ORDER BY uploaded_at DESC LIMIT 20');
$scans->execute([$id]);
$scans = $scans->fetchAll();

$pageTitle = $machine['hostname'];
$pageSub = h($machine['manufacturer']) . ' ' . h($machine['model']) . ' · Asset Tag: ' . ($machine['asset_tag'] ?: '—');
$topbarRight = back_link('machines.php') . ' <a href="lifecycle_new.php?scope=machine&asset_id=' . $machine['id'] . '" class="btn btn-primary btn-sm">📄 Generate Document</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="tabs">
  <a href="#overview" class="tab-link active" data-tab="overview">Overview</a>
  <a href="#software" class="tab-link" data-tab="software">Software <span class="pill-count"><?= count($software) ?></span></a>
  <a href="#patches" class="tab-link" data-tab="patches">Patches <span class="pill-count"><?= count($patches) ?></span></a>
  <a href="#hardware" class="tab-link" data-tab="hardware">Hardware</a>
  <a href="#security" class="tab-link" data-tab="security">Security</a>
  <a href="#services" class="tab-link" data-tab="services">Services &amp; Ports</a>
  <a href="#history" class="tab-link" data-tab="history">Change History <span class="pill-count"><?= count($history) ?></span></a>
  <a href="#scans" class="tab-link" data-tab="scans">Scan Uploads <span class="pill-count"><?= count($scans) ?></span></a>
</div>

<div id="overview" class="tab-panel active">
  <div class="form-grid" style="grid-template-columns:1fr 1fr; gap:20px;">
    <div class="card">
      <h3>System Information</h3>
      <table class="grid">
        <tr><th>Hostname</th><td><?= h($machine['hostname']) ?></td></tr>
        <tr><th>Serial Number</th><td><?= h($machine['serial_number']) ?: '—' ?></td></tr>
        <tr><th>Manufacturer / Model</th><td><?= h($machine['manufacturer']) ?> <?= h($machine['model']) ?></td></tr>
        <tr><th>BIOS</th><td><?= h($machine['bios_version']) ?: '—' ?></td></tr>
        <tr><th>Operating System</th><td><?= h($machine['os_name']) ?> (<?= h($machine['os_version']) ?>, build <?= h($machine['os_build']) ?>)</td></tr>
        <tr><th>CPU</th><td><?= h($machine['cpu']) ?> <?= $machine['cpu_cores'] ? '(' . (int)$machine['cpu_cores'] . ' cores)' : '' ?></td></tr>
        <tr><th>RAM</th><td><?= format_ram($machine['ram_mb']) ?></td></tr>
        <tr><th>Domain</th><td><?= h($machine['domain']) ?: '—' ?></td></tr>
        <tr><th>Last Logged-in User</th><td><?= h($machine['last_logged_user']) ?: '—' ?></td></tr>
        <tr><th>Last Boot</th><td><?= $machine['last_boot_time'] ? h(date('M j, Y g:ia', strtotime($machine['last_boot_time']))) : '—' ?><?= $machine['uptime_days'] !== null ? ' (' . number_format($machine['uptime_days'], 1) . ' days uptime)' : '' ?></td></tr>
        <tr><th>Pending Reboot</th><td><?= $machine['pending_reboot'] ? '<span class="badge badge-repair">Yes</span>' : ($machine['pending_reboot'] === null ? '—' : '<span class="badge badge-active">No</span>') ?></td></tr>
        <tr><th>TPM / Secure Boot</th><td>
          TPM: <?= $machine['tpm_present'] === null ? '—' : ($machine['tpm_present'] ? '<span class="badge badge-active">Present</span>' : '<span class="badge badge-unassigned">Absent</span>') ?>
          &nbsp; Secure Boot: <?= $machine['secure_boot_enabled'] === null ? '—' : ($machine['secure_boot_enabled'] ? '<span class="badge badge-active">Enabled</span>' : '<span class="badge badge-unassigned">Disabled</span>') ?>
        </td></tr>
        <tr><th>Last Scan</th><td><?= $machine['last_scan_at'] ? h(date('M j, Y g:ia', strtotime($machine['last_scan_at']))) : 'Never' ?></td></tr>
      </table>
    </div>

    <div>
      <div class="card">
        <h3>Assignment</h3>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="assign">
          <input type="hidden" name="return_tab" value="overview">
          <div class="form-row">
            <label>Assigned Employee</label>
            <select name="employee_id">
              <option value="">— Unassigned —</option>
              <?php foreach ($employees as $e): ?>
                <option value="<?= $e['id'] ?>" <?= $machine['employee_id'] == $e['id'] ? 'selected' : '' ?>><?= h($e['first_name'] . ' ' . $e['last_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button class="btn btn-primary btn-sm" type="submit">Save Assignment</button>
        </form>
      </div>

      <div class="card">
        <h3>Details</h3>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="update_details">
          <input type="hidden" name="return_tab" value="overview">
          <div class="form-row">
            <label>Asset Tag</label>
            <input type="text" name="asset_tag" value="<?= h($machine['asset_tag']) ?>">
          </div>
          <div class="form-grid">
            <div class="form-row">
              <label>Type</label>
              <select name="machine_type">
                <?php foreach (['laptop','desktop','server','other'] as $t): ?>
                  <option value="<?= $t ?>" <?= $machine['machine_type'] === $t ? 'selected' : '' ?>><?= ucfirst($t) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-row">
              <label>Status</label>
              <select name="status">
                <?php foreach (['active','spare','repair','retired'] as $s): ?>
                  <option value="<?= $s ?>" <?= $machine['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="form-row">
            <label>Notes</label>
            <textarea name="notes" rows="3"><?= h($machine['notes']) ?></textarea>
          </div>
          <button class="btn btn-primary btn-sm" type="submit">Save Details</button>
        </form>
      </div>
    </div>
  </div>
</div>

<div id="software" class="tab-panel">
  <div class="card">
    <h3>Installed Software</h3>
    <table class="grid">
      <tr><th>Name</th><th>Version</th><th>Publisher</th><th>Install Date</th><th>Status</th></tr>
      <?php foreach ($software as $s): ?>
        <tr>
          <td><?= h($s['name']) ?></td>
          <td><?= h($s['version']) ?: '—' ?></td>
          <td class="muted"><?= h($s['publisher']) ?: '—' ?></td>
          <td class="muted"><?= h($s['install_date']) ?: '—' ?></td>
          <td><?= $s['is_active'] ? '<span class="badge badge-active">Installed</span>' : '<span class="badge badge-retired">Removed</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$software): ?><tr><td colspan="5" class="muted">No software recorded yet — upload a scan.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div id="patches" class="tab-panel">
  <div class="card">
    <h3>Installed Patches / Hotfixes</h3>
    <table class="grid">
      <tr><th>KB</th><th>Description</th><th>Installed On</th><th>Status</th></tr>
      <?php foreach ($patches as $p): ?>
        <tr>
          <td><?= h($p['hotfix_id']) ?></td>
          <td><?= h($p['description']) ?: '—' ?></td>
          <td class="muted"><?= h($p['installed_on']) ?: '—' ?></td>
          <td><?= $p['is_active'] ? '<span class="badge badge-active">Installed</span>' : '<span class="badge badge-retired">Removed</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$patches): ?><tr><td colspan="4" class="muted">No patch data recorded yet — upload a scan.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div id="hardware" class="tab-panel">
  <div class="form-grid" style="grid-template-columns:1fr 1fr; gap:20px;">
    <div class="card">
      <h3>Battery</h3>
      <?php if ($battery): ?>
        <table class="grid">
          <tr><th>Status</th><td><?= h($battery['status']) ?: '—' ?></td></tr>
          <tr><th>Charge</th><td><?= $battery['charge_percent'] !== null ? $battery['charge_percent'] . '%' : '—' ?></td></tr>
          <tr><th>Health</th><td><?= $battery['health_pct'] !== null ? number_format($battery['health_pct'], 1) . '%' : '—' ?> <span class="muted"><?= $battery['full_capacity_mwh'] && $battery['design_capacity_mwh'] ? '(' . number_format($battery['full_capacity_mwh']) . ' / ' . number_format($battery['design_capacity_mwh']) . ' mWh)' : '' ?></span></td></tr>
        </table>
      <?php else: ?>
        <p class="muted">No battery reported (likely a desktop) or not yet scanned.</p>
      <?php endif; ?>
    </div>
    <div class="card">
      <h3>Physical Disks</h3>
      <table class="grid">
        <tr><th>Disk</th><th>Bus / Media</th><th>Size</th><th>Health</th></tr>
        <?php foreach ($physicalDisks as $pd): ?>
          <tr>
            <td><?= h($pd['friendly_name']) ?><?= !$pd['is_active'] ? ' <span class="badge badge-retired">Removed</span>' : '' ?></td>
            <td class="muted"><?= h($pd['bus_type']) ?> <?= h($pd['media_type']) ?></td>
            <td><?= $pd['size_gb'] ? number_format($pd['size_gb'], 0) . ' GB' : '—' ?></td>
            <td><?= $pd['health_status'] === 'Healthy' ? '<span class="badge badge-active">Healthy</span>' : ($pd['health_status'] ? '<span class="badge badge-repair">' . h($pd['health_status']) . '</span>' : '—') ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$physicalDisks): ?><tr><td colspan="4" class="muted">No physical disk health data recorded yet.</td></tr><?php endif; ?>
      </table>
    </div>
  </div>

  <div class="card">
    <h3>Logical Disks (Volumes)</h3>
    <table class="grid">
      <tr><th>Drive</th><th>Label</th><th>Total</th><th>Free</th><th>Type</th></tr>
      <?php foreach ($disks as $d): ?>
        <tr>
          <td><?= h($d['drive_letter']) ?></td>
          <td><?= h($d['label']) ?: '—' ?></td>
          <td><?= $d['total_gb'] ? number_format($d['total_gb'],1).' GB' : '—' ?></td>
          <td><?= $d['free_gb'] ? number_format($d['free_gb'],1).' GB' : '—' ?></td>
          <td class="muted"><?= h($d['media_type']) ?: '—' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$disks): ?><tr><td colspan="5" class="muted">No disk data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>
  <div class="card">
    <h3>Display Adapters / Monitors</h3>
    <table class="grid">
      <tr><th>Adapter</th><th>Manufacturer</th><th>Memory</th><th>Driver</th><th>Monitor</th><th>Current Mode</th></tr>
      <?php foreach ($displays as $d): ?>
        <tr>
          <td><?= h($d['adapter_name']) ?: '—' ?></td>
          <td class="muted"><?= h($d['manufacturer']) ?: '—' ?></td>
          <td><?= $d['memory_mb'] ? number_format($d['memory_mb']) . ' MB' : '—' ?></td>
          <td class="muted"><?= h($d['driver_version']) ?: '—' ?></td>
          <td><?= h($d['monitor_name']) ?: '—' ?><?= $d['monitor_model'] ? ' (' . h($d['monitor_model']) . ')' : '' ?></td>
          <td class="muted"><?= h($d['current_mode']) ?: '—' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$displays): ?><tr><td colspan="6" class="muted">No display data recorded yet — upload a DxDiag.txt or agent scan.</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card">
    <h3>Network Adapters</h3>
    <table class="grid">
      <tr><th>Adapter</th><th>MAC</th><th>IP Address</th><th>Gateway</th><th>DNS</th><th>DHCP</th></tr>
      <?php foreach ($network as $n): ?>
        <tr>
          <td><?= h($n['adapter_name']) ?></td>
          <td class="muted"><?= h($n['mac_address']) ?: '—' ?></td>
          <td><?= h($n['ip_address']) ?: '—' ?></td>
          <td class="muted"><?= h($n['gateway']) ?: '—' ?></td>
          <td class="muted"><?= h($n['dns_servers']) ?: '—' ?></td>
          <td><?= $n['dhcp_enabled'] === null ? '—' : ($n['dhcp_enabled'] ? 'Yes' : 'No') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$network): ?><tr><td colspan="6" class="muted">No network data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div id="security" class="tab-panel">
  <div class="form-grid" style="grid-template-columns:1fr 1fr; gap:20px;">
    <div class="card">
      <h3>Antivirus</h3>
      <table class="grid">
        <tr><th>Product</th><th>State Code</th></tr>
        <?php foreach ($antivirus as $av): ?>
          <tr><td><?= h($av['name']) ?></td><td class="muted"><?= h($av['state_code']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$antivirus): ?><tr><td colspan="2" class="muted">No antivirus data recorded yet.</td></tr><?php endif; ?>
      </table>
    </div>
    <div class="card">
      <h3>Firewall Profiles</h3>
      <table class="grid">
        <tr><th>Profile</th><th>Status</th></tr>
        <?php foreach ($firewall as $fw): ?>
          <tr><td><?= h($fw['profile']) ?></td><td><?= $fw['enabled'] ? '<span class="badge badge-active">Enabled</span>' : '<span class="badge badge-unassigned">Disabled</span>' ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$firewall): ?><tr><td colspan="2" class="muted">No firewall data recorded yet.</td></tr><?php endif; ?>
      </table>
    </div>
  </div>

  <div class="card">
    <h3>BitLocker</h3>
    <table class="grid">
      <tr><th>Volume</th><th>Protection</th><th>Encryption %</th><th>Type</th></tr>
      <?php foreach ($bitlocker as $bl): ?>
        <tr>
          <td><?= h($bl['mount_point']) ?></td>
          <td><?= $bl['protection_status'] === 'On' ? '<span class="badge badge-active">On</span>' : '<span class="badge badge-unassigned">' . h($bl['protection_status']) . '</span>' ?></td>
          <td><?= $bl['encryption_percent'] !== null ? $bl['encryption_percent'] . '%' : '—' ?></td>
          <td class="muted"><?= h($bl['volume_type']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$bitlocker): ?><tr><td colspan="4" class="muted">No BitLocker data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card">
    <h3>Local Administrators</h3>
    <table class="grid">
      <tr><th>Name</th><th>Type</th><th>Source</th><th>Status</th></tr>
      <?php foreach ($localAdmins as $a): ?>
        <tr>
          <td><?= h($a['name']) ?></td>
          <td class="muted"><?= h($a['object_type']) ?></td>
          <td class="muted"><?= h($a['principal']) ?></td>
          <td><?= $a['is_active'] ? '<span class="badge badge-active">Member</span>' : '<span class="badge badge-retired">Removed</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$localAdmins): ?><tr><td colspan="4" class="muted">No local admin data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div id="services" class="tab-panel">
  <div class="card">
    <h3>Listening Ports</h3>
    <table class="grid">
      <tr><th>Protocol</th><th>Local Address</th><th>Port</th><th>Process</th><th>PID</th></tr>
      <?php foreach ($listeningPorts as $p): ?>
        <tr>
          <td><?= h($p['protocol']) ?></td>
          <td class="muted"><?= h($p['local_address']) ?></td>
          <td><strong><?= h($p['local_port']) ?></strong></td>
          <td><?= h($p['process_name']) ?></td>
          <td class="muted"><?= h($p['process_id']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$listeningPorts): ?><tr><td colspan="5" class="muted">No listening port data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>

  <div class="card">
    <h3>Services <span class="muted" style="font-weight:400; font-size:12px;">(<?= count($services) ?> total)</span></h3>
    <table class="grid">
      <tr><th>Display Name</th><th>Service Name</th><th>State</th><th>Start Mode</th><th>Account</th></tr>
      <?php foreach ($services as $s): ?>
        <tr>
          <td><?= h($s['display_name']) ?></td>
          <td class="muted"><?= h($s['name']) ?></td>
          <td><?= $s['state'] === 'Running' ? '<span class="badge badge-active">Running</span>' : '<span class="badge badge-retired">' . h($s['state']) . '</span>' ?></td>
          <td class="muted"><?= h($s['start_mode']) ?></td>
          <td class="muted"><?= h($s['account']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$services): ?><tr><td colspan="5" class="muted">No service data recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div id="history" class="tab-panel">
  <div class="card">
    <h3>Change History</h3>
    <ul class="timeline">
      <?php foreach ($history as $c): ?>
        <li>
          <div class="ts"><?= h(date('M j, Y g:ia', strtotime($c['changed_at']))) ?><?= $c['changed_by_name'] ? ' · by ' . h($c['changed_by_name']) : ' · automatic (scan)' ?></div>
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
      <?php if (!$history): ?><li class="muted">No changes recorded for this machine yet.</li><?php endif; ?>
    </ul>
  </div>
</div>

<div id="scans" class="tab-panel">
  <div class="card">
    <h3>Scan Upload History</h3>
    <table class="grid">
      <tr><th>Uploaded</th><th>Original Filename</th><th>Matched By</th></tr>
      <?php foreach ($scans as $s): ?>
        <tr>
          <td><?= h(date('M j, Y g:ia', strtotime($s['uploaded_at']))) ?></td>
          <td><?= h($s['uploaded_filename']) ?></td>
          <td class="muted"><?= h($s['match_method']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$scans): ?><tr><td colspan="3" class="muted">No scans uploaded for this machine yet.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
