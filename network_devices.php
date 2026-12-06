<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/network_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$pdo = db();

// ---- Bulk triage-status update ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_triage') {
    csrf_check();
    $ids = array_map('intval', $_POST['ids'] ?? []);
    $newStatus = $_POST['bulk_triage'] ?? '';
    $valid = ['new', 'reviewed', 'ignored'];
    if ($ids && in_array($newStatus, $valid, true)) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, triage_status FROM discovered_devices WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            if ($row['triage_status'] !== $newStatus) {
                log_network_change((int)$row['id'], null, 'status', 'modified', 'triage_status', $row['triage_status'], $newStatus);
            }
        }
        $pdo->prepare("UPDATE discovered_devices SET triage_status = ? WHERE id IN ($placeholders)")->execute(array_merge([$newStatus], $ids));
        $_SESSION['flash'] = ['type' => 'success', 'msg' => count($ids) . ' device(s) marked ' . ucfirst($newStatus) . '.'];
    } else {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No devices selected, or invalid status.'];
    }
    header('Location: network_devices.php?' . list_query_string());
    exit;
}

$q = trim($_GET['q'] ?? '');
$type = $_GET['type'] ?? '';
$triage = $_GET['triage'] ?? '';

[$sortCol, $sortDir] = get_sort_params(
    ['ip_address', 'hostname', 'vendor', 'device_type', 'open_ports', 'last_seen_at'],
    'last_seen_at', 'desc'
);
$page = get_page_param();
$perPage = get_per_page_param();

$whereSql = "WHERE 1=1";
$params = [];
if ($q !== '') {
    $whereSql .= " AND (d.ip_address LIKE ? OR d.mac_address LIKE ? OR d.hostname LIKE ? OR d.vendor LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like);
}
if ($type !== '') { $whereSql .= " AND d.device_type = ?"; $params[] = $type; }
if ($triage !== '') { $whereSql .= " AND d.triage_status = ?"; $params[] = $triage; }

$joinSql = "FROM discovered_devices d
            LEFT JOIN machines m ON m.id = d.linked_machine_id
            LEFT JOIN employees e ON e.id = d.employee_id";

$countStmt = $pdo->prepare("SELECT COUNT(*) $joinSql $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$sortMap = [
    'ip_address' => 'd.ip_address', 'hostname' => 'd.hostname', 'vendor' => 'd.vendor',
    'device_type' => 'd.device_type', 'open_ports' => 'open_port_count', 'last_seen_at' => 'd.last_seen_at',
];
$sql = "SELECT d.*, m.hostname AS linked_hostname, e.first_name, e.last_name,
        (SELECT COUNT(*) FROM discovered_device_ports p WHERE p.device_id = d.id AND p.is_active = 1) AS open_port_count
        $joinSql $whereSql
        ORDER BY {$sortMap[$sortCol]} $sortDir
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage);

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$devices = $stmt->fetchAll();

$types = $pdo->query("SELECT DISTINCT device_type FROM discovered_devices WHERE device_type IS NOT NULL ORDER BY device_type")->fetchAll(PDO::FETCH_COLUMN);
$lastScan = $pdo->query("SELECT * FROM network_scans ORDER BY uploaded_at DESC LIMIT 1")->fetch();

$pageTitle = 'Network Devices';
$pageSub = $totalRows . ' device(s) discovered via network scan';
require __DIR__ . '/includes/header.php';
?>

<?php if ($lastScan): ?>
<div class="card">
  <h3>Latest Scan</h3>
  <table class="grid">
    <tr><th>Scanner Host</th><td><?= h($lastScan['scanner_host']) ?: '—' ?></td></tr>
    <tr><th>Subnets</th><td><?= h($lastScan['target_subnets']) ?: '—' ?></td></tr>
    <tr><th>Hosts Found</th><td><?= (int)$lastScan['total_hosts_found'] ?></td></tr>
    <tr><th>Uploaded</th><td><?= h(date('M j, Y g:ia', strtotime($lastScan['uploaded_at']))) ?></td></tr>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <form class="search-bar" method="get">
    <input type="text" name="q" placeholder="Search IP, MAC, hostname, vendor…" value="<?= h($q) ?>" style="min-width:260px;">
    <select name="type">
      <option value="">All device types</option>
      <?php foreach ($types as $t): ?>
        <option value="<?= h($t) ?>" <?= $type === $t ? 'selected' : '' ?>><?= h($t) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="triage">
      <option value="">All triage statuses</option>
      <?php foreach (['new','reviewed','ignored'] as $t): ?>
        <option value="<?= $t ?>" <?= $triage === $t ? 'selected' : '' ?>><?= ucfirst($t) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="per_page" onchange="this.form.submit()">
      <?php foreach ([10,25,50,100] as $pp): ?>
        <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> / page</option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-outline" type="submit">Filter</button>
    <a class="btn btn-outline" href="network_devices.php">Reset</a>
  </form>

  <form method="post" id="bulk-form">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="bulk_triage">

    <div class="bulk-bar" id="bulk-bar">
      <span><span class="bulk-count">0</span> selected</span>
      <select name="bulk_triage">
        <option value="reviewed">Reviewed</option>
        <option value="ignored">Ignored</option>
        <option value="new">New</option>
      </select>
      <button class="btn btn-primary btn-sm" type="submit">Apply Triage Status</button>
    </div>

    <table class="grid">
      <tr>
        <th class="checkbox-col"><input type="checkbox" class="select-all"></th>
        <th><?= sort_link('IP Address', 'ip_address', $sortCol, $sortDir) ?></th>
        <th>MAC</th>
        <th><?= sort_link('Vendor', 'vendor', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Hostname', 'hostname', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Type', 'device_type', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Ports', 'open_ports', $sortCol, $sortDir) ?></th>
        <th>Linked Machine</th>
        <th>Assigned To</th>
        <th>Triage</th>
        <th><?= sort_link('Last Seen', 'last_seen_at', $sortCol, $sortDir) ?></th>
        <th></th>
      </tr>
      <?php foreach ($devices as $d): ?>
        <tr>
          <td class="checkbox-col"><input type="checkbox" class="row-check" name="ids[]" value="<?= $d['id'] ?>"></td>
          <td><strong><?= h($d['ip_address']) ?></strong></td>
          <td class="muted"><?= h($d['mac_address']) ?: '—' ?></td>
          <td><?= h($d['vendor']) ?: '—' ?></td>
          <td><?= h($d['hostname']) ?: '—' ?></td>
          <td><?= h($d['device_type']) ?: '—' ?></td>
          <td><?= (int)$d['open_port_count'] ?></td>
          <td><?php if ($d['linked_hostname']): ?><a href="<?= h(with_return('machine_detail.php?id=' . $d['linked_machine_id'])) ?>"><?= h($d['linked_hostname']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <td><?= $d['first_name'] ? h($d['first_name'] . ' ' . $d['last_name']) : '<span class="muted">—</span>' ?></td>
          <td><span class="badge badge-<?= $d['triage_status'] === 'ignored' ? 'retired' : ($d['triage_status'] === 'reviewed' ? 'active' : 'spare') ?>"><?= h(ucfirst($d['triage_status'])) ?></span></td>
          <td class="muted"><?= h(date('M j, g:ia', strtotime($d['last_seen_at']))) ?></td>
          <td><a href="<?= h(with_return('network_device_detail.php?id=' . $d['id'])) ?>" class="btn btn-outline btn-sm">View</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$devices): ?><tr><td colspan="12" class="muted">No network devices discovered yet — upload a network scan via the Upload Scans page.</td></tr><?php endif; ?>
    </table>
  </form>

  <div class="pagination-summary"><?= h(pagination_summary($totalRows, $page, $perPage)) ?></div>
  <?= render_pagination($totalRows, $page, $perPage) ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
