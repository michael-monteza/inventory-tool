<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$q = trim($_GET['q'] ?? '');
$pdo = db();

$machines = $networkDevices = $assets = $employees = [];

if ($q !== '') {
    $like = "%$q%";

    $stmt = $pdo->prepare(
        "SELECT id, hostname, serial_number, asset_tag, model FROM machines
         WHERE hostname LIKE ? OR serial_number LIKE ? OR asset_tag LIKE ? OR model LIKE ?
         ORDER BY hostname LIMIT 25"
    );
    $stmt->execute([$like, $like, $like, $like]);
    $machines = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT id, ip_address, mac_address, hostname, vendor, device_type FROM discovered_devices
         WHERE ip_address LIKE ? OR mac_address LIKE ? OR hostname LIKE ? OR vendor LIKE ?
         ORDER BY last_seen_at DESC LIMIT 25"
    );
    $stmt->execute([$like, $like, $like, $like]);
    $networkDevices = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT id, asset_tag, serial_number, asset_type, manufacturer, model FROM it_assets
         WHERE asset_tag LIKE ? OR serial_number LIKE ? OR model LIKE ? OR manufacturer LIKE ? OR description LIKE ?
         ORDER BY created_at DESC LIMIT 25"
    );
    $stmt->execute([$like, $like, $like, $like, $like]);
    $assets = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT id, first_name, last_name, employee_number, email, department FROM employees
         WHERE first_name LIKE ? OR last_name LIKE ? OR employee_number LIKE ? OR email LIKE ? OR department LIKE ?
         ORDER BY last_name LIMIT 25"
    );
    $stmt->execute([$like, $like, $like, $like, $like]);
    $employees = $stmt->fetchAll();
}

$totalResults = count($machines) + count($networkDevices) + count($assets) + count($employees);

$pageTitle = 'Search Results';
$pageSub = $q !== '' ? 'Results for "' . $q . '" across machines, network devices, IT assets, and employees' : 'Enter a search term above';
require __DIR__ . '/includes/header.php';
?>

<?php if ($q === ''): ?>
  <div class="card"><p class="muted">Type in the search box above to search across everything at once.</p></div>
<?php elseif ($totalResults === 0): ?>
  <div class="card"><p class="muted">No matches for "<?= h($q) ?>" in machines, network devices, IT assets, or employees.</p></div>
<?php else: ?>

  <?php if ($machines): ?>
  <div class="card">
    <h3>💻 Machines <span class="pill-count"><?= count($machines) ?></span></h3>
    <table class="grid">
      <tr><th>Hostname</th><th>Serial</th><th>Asset Tag</th><th>Model</th><th></th></tr>
      <?php foreach ($machines as $m): ?>
        <tr>
          <td><strong><?= h($m['hostname']) ?></strong></td>
          <td class="muted"><?= h($m['serial_number']) ?: '—' ?></td>
          <td class="muted"><?= h($m['asset_tag']) ?: '—' ?></td>
          <td><?= h($m['model']) ?: '—' ?></td>
          <td><a class="btn btn-outline btn-sm" href="<?= h(with_return('machine_detail.php?id=' . $m['id'])) ?>">View</a></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($networkDevices): ?>
  <div class="card">
    <h3>🌐 Network Devices <span class="pill-count"><?= count($networkDevices) ?></span></h3>
    <table class="grid">
      <tr><th>IP</th><th>MAC</th><th>Hostname</th><th>Vendor</th><th></th></tr>
      <?php foreach ($networkDevices as $d): ?>
        <tr>
          <td><strong><?= h($d['ip_address']) ?></strong></td>
          <td class="muted"><?= h($d['mac_address']) ?: '—' ?></td>
          <td><?= h($d['hostname']) ?: '—' ?></td>
          <td><?= h($d['vendor']) ?: '—' ?></td>
          <td><a class="btn btn-outline btn-sm" href="<?= h(with_return('network_device_detail.php?id=' . $d['id'])) ?>">View</a></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($assets): ?>
  <div class="card">
    <h3>🗄️ IT Assets <span class="pill-count"><?= count($assets) ?></span></h3>
    <table class="grid">
      <tr><th>Asset Tag</th><th>Type</th><th>Manufacturer / Model</th><th>Serial</th><th></th></tr>
      <?php foreach ($assets as $a): ?>
        <tr>
          <td><strong><?= h($a['asset_tag']) ?: '—' ?></strong></td>
          <td><?= h($a['asset_type']) ?: '—' ?></td>
          <td><?= h($a['manufacturer']) ?> <?= h($a['model']) ?></td>
          <td class="muted"><?= h($a['serial_number']) ?: '—' ?></td>
          <td><a class="btn btn-outline btn-sm" href="<?= h(with_return('asset_detail.php?id=' . $a['id'])) ?>">View</a></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($employees): ?>
  <div class="card">
    <h3>🧑‍💼 Employees <span class="pill-count"><?= count($employees) ?></span></h3>
    <table class="grid">
      <tr><th>Name</th><th>Employee Number</th><th>Email</th><th>Department</th><th></th></tr>
      <?php foreach ($employees as $e): ?>
        <tr>
          <td><strong><?= h($e['first_name'] . ' ' . $e['last_name']) ?></strong></td>
          <td class="muted"><?= h($e['employee_number']) ?: '—' ?></td>
          <td><?= h($e['email']) ?: '—' ?></td>
          <td><?= h($e['department']) ?: '—' ?></td>
          <td><a class="btn btn-outline btn-sm" href="<?= h(with_return('employees.php?edit=' . $e['id'])) ?>">View</a></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
