<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$pdo = db();

// ---- Bulk status update ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_status') {
    csrf_check();
    $ids = array_map('intval', $_POST['ids'] ?? []);
    $newStatus = $_POST['bulk_status'] ?? '';
    $validStatuses = ['active', 'spare', 'repair', 'retired'];
    if ($ids && in_array($newStatus, $validStatuses, true)) {
        $user = current_user();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, status FROM machines WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            if ($row['status'] !== $newStatus) {
                log_change((int)$row['id'], null, 'status', 'modified', 'status', $row['status'], $newStatus, (int)$user['id']);
            }
        }
        $pdo->prepare("UPDATE machines SET status = ? WHERE id IN ($placeholders)")->execute(array_merge([$newStatus], $ids));
        $_SESSION['flash'] = ['type' => 'success', 'msg' => count($ids) . ' machine(s) set to ' . ucfirst($newStatus) . '.'];
    } else {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No machines selected, or invalid status.'];
    }
    header('Location: machines.php?' . list_query_string());
    exit;
}

$q = trim($_GET['q'] ?? '');
$status = $_GET['status'] ?? '';
$assign = $_GET['assign'] ?? '';

[$sortCol, $sortDir] = get_sort_params(
    ['hostname', 'model', 'serial_number', 'assigned', 'status', 'last_scan_at'],
    'hostname'
);
$page = get_page_param();
$perPage = get_per_page_param();

$whereSql = "WHERE 1=1";
$params = [];
if ($q !== '') {
    $whereSql .= " AND (m.hostname LIKE ? OR m.serial_number LIKE ? OR m.asset_tag LIKE ? OR m.model LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if ($status !== '') { $whereSql .= " AND m.status = ?"; $params[] = $status; }
if ($assign === 'unassigned') { $whereSql .= " AND m.employee_id IS NULL"; }
elseif ($assign === 'assigned') { $whereSql .= " AND m.employee_id IS NOT NULL"; }

$joinSql = "FROM machines m LEFT JOIN employees e ON e.id = m.employee_id";

$countStmt = $pdo->prepare("SELECT COUNT(*) $joinSql $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$sortMap = [
    'hostname' => 'm.hostname', 'model' => 'm.model', 'serial_number' => 'm.serial_number',
    'assigned' => 'e.first_name', 'status' => 'm.status', 'last_scan_at' => 'm.last_scan_at',
];
$sql = "SELECT m.*, e.first_name, e.last_name
        $joinSql $whereSql
        ORDER BY {$sortMap[$sortCol]} $sortDir
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage);

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$machines = $stmt->fetchAll();

$pageTitle = 'Machines';
$pageSub = $totalRows . ' machine(s) in inventory';
$topbarRight = '<a href="upload.php" class="btn btn-primary">⬆️ Upload Scan</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <form class="search-bar" method="get">
    <input type="text" name="q" placeholder="Search hostname, serial, asset tag, model, employee…" value="<?= h($q) ?>" style="min-width:260px;">
    <select name="status">
      <option value="">All statuses</option>
      <?php foreach (['active','spare','repair','retired'] as $s): ?>
        <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="assign">
      <option value="">Assigned or not</option>
      <option value="assigned" <?= $assign === 'assigned' ? 'selected' : '' ?>>Assigned</option>
      <option value="unassigned" <?= $assign === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
    </select>
    <select name="per_page" onchange="this.form.submit()">
      <?php foreach ([10,25,50,100] as $pp): ?>
        <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> / page</option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-outline" type="submit">Filter</button>
    <a class="btn btn-outline" href="machines.php">Reset</a>
  </form>

  <form method="post" id="bulk-form">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="bulk_status">

    <div class="bulk-bar" id="bulk-bar">
      <span><span class="bulk-count">0</span> selected</span>
      <select name="bulk_status">
        <?php foreach (['active','spare','repair','retired'] as $s): ?>
          <option value="<?= $s ?>"><?= ucfirst($s) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-primary btn-sm" type="submit" onclick="return confirm('Update status for the selected machines?')">Apply Status</button>
    </div>

    <table class="grid">
      <tr>
        <th class="checkbox-col"><input type="checkbox" class="select-all"></th>
        <th><?= sort_link('Hostname', 'hostname', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Model', 'model', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Serial', 'serial_number', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Assigned To', 'assigned', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Status', 'status', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Last Scan', 'last_scan_at', $sortCol, $sortDir) ?></th>
        <th></th>
      </tr>
      <?php foreach ($machines as $m): ?>
        <tr>
          <td class="checkbox-col"><input type="checkbox" class="row-check" name="ids[]" value="<?= $m['id'] ?>"></td>
          <td><a href="<?= h(with_return('machine_detail.php?id=' . $m['id'])) ?>"><strong><?= h($m['hostname']) ?></strong></a></td>
          <td><?= h($m['manufacturer']) ?> <?= h($m['model']) ?></td>
          <td class="muted"><?= h($m['serial_number']) ?: '—' ?></td>
          <td><?php if ($m['employee_id']): ?><?= h($m['first_name'] . ' ' . $m['last_name']) ?><?php else: ?><span class="badge badge-unassigned">Unassigned</span><?php endif; ?></td>
          <td><span class="badge badge-<?= h($m['status']) ?>"><?= h(ucfirst($m['status'])) ?></span></td>
          <td class="muted"><?= $m['last_scan_at'] ? h(date('M j, Y', strtotime($m['last_scan_at']))) : 'Never' ?></td>
          <td><a href="<?= h(with_return('machine_detail.php?id=' . $m['id'])) ?>" class="btn btn-outline btn-sm">View</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$machines): ?><tr><td colspan="8" class="muted">No machines match your filters.</td></tr><?php endif; ?>
    </table>
  </form>

  <div class="pagination-summary"><?= h(pagination_summary($totalRows, $page, $perPage)) ?></div>
  <?= render_pagination($totalRows, $page, $perPage) ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
