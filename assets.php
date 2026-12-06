<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/asset_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $data = [
            'asset_tag'        => trim($_POST['asset_tag'] ?? ''),
            'serial_number'    => trim($_POST['serial_number'] ?? ''),
            'asset_type'       => trim($_POST['asset_type'] ?? ''),
            'manufacturer'     => trim($_POST['manufacturer'] ?? ''),
            'model'            => trim($_POST['model'] ?? ''),
            'description'      => trim($_POST['description'] ?? ''),
            'purchase_date'    => trim($_POST['purchase_date'] ?? ''),
            'warranty_expiry'  => trim($_POST['warranty_expiry'] ?? ''),
            'vendor'           => trim($_POST['vendor'] ?? ''),
            'cost'             => trim($_POST['cost'] ?? ''),
            'location'         => trim($_POST['location'] ?? ''),
            'status'           => trim($_POST['status'] ?? ''),
            'condition_rating' => trim($_POST['condition_rating'] ?? ''),
            'employee_number'  => '',
            'notes'            => trim($_POST['notes'] ?? ''),
        ];
        $result = ingest_asset_row($data, (int)current_user()['id']);
        if ($result['status'] === 'error') {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $result['message']];
        } else {
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Asset ' . $result['status'] . '.'];
        }
        header('Location: assets.php');
        exit;
    }

    if ($action === 'bulk_status') {
        $ids = array_map('intval', $_POST['ids'] ?? []);
        $newStatus = $_POST['bulk_status'] ?? '';
        $valid = ['active', 'spare', 'repair', 'retired', 'disposed'];
        if ($ids && in_array($newStatus, $valid, true)) {
            $user = current_user();
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT id, status FROM it_assets WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll() as $row) {
                if ($row['status'] !== $newStatus) {
                    log_asset_change((int)$row['id'], 'modified', 'status', $row['status'], $newStatus, 'manual', (int)$user['id']);
                }
            }
            $pdo->prepare("UPDATE it_assets SET status = ? WHERE id IN ($placeholders)")->execute(array_merge([$newStatus], $ids));
            $_SESSION['flash'] = ['type' => 'success', 'msg' => count($ids) . ' asset(s) set to ' . ucfirst($newStatus) . '.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No assets selected, or invalid status.'];
        }
        header('Location: assets.php?' . list_query_string());
        exit;
    }
}

$q = trim($_GET['q'] ?? '');
$type = $_GET['type'] ?? '';
$status = $_GET['status'] ?? '';

[$sortCol, $sortDir] = get_sort_params(
    ['asset_tag', 'asset_type', 'assigned', 'status', 'created_at'],
    'created_at', 'desc'
);
$page = get_page_param();
$perPage = get_per_page_param();

$whereSql = "WHERE 1=1";
$params = [];
if ($q !== '') {
    $whereSql .= " AND (a.asset_tag LIKE ? OR a.serial_number LIKE ? OR a.model LIKE ? OR a.manufacturer LIKE ? OR a.description LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($type !== '') { $whereSql .= " AND a.asset_type = ?"; $params[] = $type; }
if ($status !== '') { $whereSql .= " AND a.status = ?"; $params[] = $status; }

$joinSql = "FROM it_assets a LEFT JOIN employees e ON e.id = a.employee_id";

$countStmt = $pdo->prepare("SELECT COUNT(*) $joinSql $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$sortMap = [
    'asset_tag' => 'a.asset_tag', 'asset_type' => 'a.asset_type', 'assigned' => 'e.first_name',
    'status' => 'a.status', 'created_at' => 'a.created_at',
];
$sql = "SELECT a.*, e.first_name, e.last_name
        $joinSql $whereSql
        ORDER BY {$sortMap[$sortCol]} $sortDir
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage);

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll();

$types = $pdo->query("SELECT DISTINCT asset_type FROM it_assets WHERE asset_type IS NOT NULL ORDER BY asset_type")->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'IT Assets';
$pageSub = $totalRows . ' general IT asset(s) — monitors, peripherals, licenses, and anything else not scanned directly';
$topbarRight = '<a href="asset_import.php" class="btn btn-primary">📥 Import from Excel/CSV</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="form-grid" style="grid-template-columns: 2fr 1fr; gap:20px;">
  <div class="card">
    <form class="search-bar" method="get">
      <input type="text" name="q" placeholder="Search tag, serial, model, manufacturer…" value="<?= h($q) ?>" style="min-width:240px;">
      <select name="type">
        <option value="">All types</option>
        <?php foreach ($types as $t): ?>
          <option value="<?= h($t) ?>" <?= $type === $t ? 'selected' : '' ?>><?= h($t) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status">
        <option value="">All statuses</option>
        <?php foreach (['active','spare','repair','retired','disposed'] as $s): ?>
          <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="per_page" onchange="this.form.submit()">
        <?php foreach ([10,25,50,100] as $pp): ?>
          <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> / page</option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-outline" type="submit">Filter</button>
      <a class="btn btn-outline" href="assets.php">Reset</a>
    </form>

    <form method="post" id="bulk-form">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="bulk_status">

      <div class="bulk-bar" id="bulk-bar">
        <span><span class="bulk-count">0</span> selected</span>
        <select name="bulk_status">
          <?php foreach (['active','spare','repair','retired','disposed'] as $s): ?>
            <option value="<?= $s ?>"><?= ucfirst($s) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-primary btn-sm" type="submit" onclick="return confirm('Update status for the selected assets?')">Apply Status</button>
      </div>

      <table class="grid">
        <tr>
          <th class="checkbox-col"><input type="checkbox" class="select-all"></th>
          <th><?= sort_link('Asset Tag', 'asset_tag', $sortCol, $sortDir) ?></th>
          <th><?= sort_link('Type', 'asset_type', $sortCol, $sortDir) ?></th>
          <th>Manufacturer / Model</th>
          <th>Serial</th>
          <th><?= sort_link('Assigned To', 'assigned', $sortCol, $sortDir) ?></th>
          <th><?= sort_link('Status', 'status', $sortCol, $sortDir) ?></th>
          <th></th>
        </tr>
        <?php foreach ($assets as $a): ?>
          <tr>
            <td class="checkbox-col"><input type="checkbox" class="row-check" name="ids[]" value="<?= $a['id'] ?>"></td>
            <td><a href="<?= h(with_return('asset_detail.php?id=' . $a['id'])) ?>"><strong><?= h($a['asset_tag']) ?: '—' ?></strong></a></td>
            <td><?= h($a['asset_type']) ?: '—' ?></td>
            <td><?= h($a['manufacturer']) ?> <?= h($a['model']) ?></td>
            <td class="muted"><?= h($a['serial_number']) ?: '—' ?></td>
            <td><?= $a['first_name'] ? h($a['first_name'] . ' ' . $a['last_name']) : '<span class="badge badge-unassigned">Unassigned</span>' ?></td>
            <td><span class="badge badge-<?= $a['status'] === 'active' ? 'active' : ($a['status'] === 'retired' || $a['status'] === 'disposed' ? 'retired' : 'repair') ?>"><?= h(ucfirst($a['status'])) ?></span></td>
            <td><a href="<?= h(with_return('asset_detail.php?id=' . $a['id'])) ?>" class="btn btn-outline btn-sm">View</a></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$assets): ?><tr><td colspan="8" class="muted">No IT assets yet — add one manually or import a spreadsheet.</td></tr><?php endif; ?>
      </table>
    </form>

    <div class="pagination-summary"><?= h(pagination_summary($totalRows, $page, $perPage)) ?></div>
    <?= render_pagination($totalRows, $page, $perPage) ?>
  </div>

  <div class="card">
    <h3>Add Asset Manually</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="add">
      <div class="form-grid">
        <div class="form-row"><label>Asset Tag</label><input type="text" name="asset_tag"></div>
        <div class="form-row"><label>Serial Number</label><input type="text" name="serial_number"></div>
      </div>
      <div class="form-row"><label>Asset Type</label><input type="text" name="asset_type" placeholder="e.g. Monitor, UPS, Printer, License"></div>
      <div class="form-grid">
        <div class="form-row"><label>Manufacturer</label><input type="text" name="manufacturer"></div>
        <div class="form-row"><label>Model</label><input type="text" name="model"></div>
      </div>
      <div class="form-row"><label>Description</label><textarea name="description" rows="2"></textarea></div>
      <div class="form-grid">
        <div class="form-row"><label>Purchase Date</label><input type="date" name="purchase_date"></div>
        <div class="form-row"><label>Warranty Expiry</label><input type="date" name="warranty_expiry"></div>
      </div>
      <div class="form-grid">
        <div class="form-row"><label>Vendor</label><input type="text" name="vendor"></div>
        <div class="form-row"><label>Cost</label><input type="text" name="cost" placeholder="e.g. 8500.00"></div>
      </div>
      <div class="form-row"><label>Location</label><input type="text" name="location"></div>
      <div class="form-grid">
        <div class="form-row">
          <label>Status</label>
          <select name="status">
            <?php foreach (['active','spare','repair','retired','disposed'] as $s): ?>
              <option value="<?= $s ?>"><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row"><label>Condition</label><input type="text" name="condition_rating" placeholder="e.g. Good"></div>
      </div>
      <div class="form-row"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
      <button class="btn btn-primary" type="submit">Add Asset</button>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
