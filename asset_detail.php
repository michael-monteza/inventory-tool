<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/asset_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$pdo = db();

$stmt = $pdo->prepare('SELECT * FROM it_assets WHERE id = ?');
$stmt->execute([$id]);
$asset = $stmt->fetch();
if (!$asset) { http_response_code(404); die('Asset not found.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $user = current_user();

    if ($action === 'assign') {
        $employeeId = $_POST['employee_id'] !== '' ? (int)$_POST['employee_id'] : null;
        assign_employee_to_asset($id, $employeeId, (int)$user['id']);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Assignment updated.'];
    } elseif ($action === 'update') {
        $newFields = [
            'asset_tag'        => trim($_POST['asset_tag'] ?? '') ?: null,
            'serial_number'    => trim($_POST['serial_number'] ?? '') ?: null,
            'asset_type'       => trim($_POST['asset_type'] ?? '') ?: null,
            'manufacturer'     => trim($_POST['manufacturer'] ?? '') ?: null,
            'model'            => trim($_POST['model'] ?? '') ?: null,
            'description'      => trim($_POST['description'] ?? '') ?: null,
            'purchase_date'    => trim($_POST['purchase_date'] ?? '') ?: null,
            'warranty_expiry'  => trim($_POST['warranty_expiry'] ?? '') ?: null,
            'vendor'           => trim($_POST['vendor'] ?? '') ?: null,
            'cost'             => trim($_POST['cost'] ?? '') !== '' ? (float)$_POST['cost'] : null,
            'location'         => trim($_POST['location'] ?? '') ?: null,
            'status'           => $_POST['status'] ?? $asset['status'],
            'condition_rating' => trim($_POST['condition_rating'] ?? '') ?: null,
            'notes'            => trim($_POST['notes'] ?? '') ?: null,
        ];
        foreach ($newFields as $field => $newValue) {
            $oldValue = $asset[$field] ?? null;
            if ((string)$oldValue !== (string)$newValue) {
                log_asset_change($id, 'modified', $field, $oldValue, $newValue, 'manual', (int)$user['id']);
            }
        }
        $sets = implode(', ', array_map(fn($f) => "$f = ?", array_keys($newFields)));
        $pdo->prepare("UPDATE it_assets SET $sets WHERE id = ?")->execute([...array_values($newFields), $id]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Asset updated.'];
    }
    header('Location: asset_detail.php?id=' . $id);
    exit;
}

$employees = $pdo->query("SELECT id, first_name, last_name FROM employees WHERE status='active' ORDER BY first_name")->fetchAll();

$history = $pdo->prepare('SELECT acl.*, u.full_name AS changed_by_name FROM asset_change_log acl LEFT JOIN users u ON u.id = acl.changed_by WHERE asset_id = ? ORDER BY changed_at DESC LIMIT 200');
$history->execute([$id]);
$history = $history->fetchAll();

$pageTitle = $asset['asset_tag'] ?: ($asset['serial_number'] ?: 'Asset #' . $asset['id']);
$pageSub = ($asset['asset_type'] ?: 'Uncategorized') . ' · ' . h($asset['manufacturer']) . ' ' . h($asset['model']);
$topbarRight = back_link('assets.php') . ' <a href="lifecycle_new.php?scope=it_asset&asset_id=' . $asset['id'] . '" class="btn btn-primary btn-sm">📄 Generate Document</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="form-grid" style="grid-template-columns:1fr 1fr; gap:20px;">
  <div class="card">
    <h3>Edit Asset</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="update">
      <div class="form-grid">
        <div class="form-row"><label>Asset Tag</label><input type="text" name="asset_tag" value="<?= h($asset['asset_tag']) ?>"></div>
        <div class="form-row"><label>Serial Number</label><input type="text" name="serial_number" value="<?= h($asset['serial_number']) ?>"></div>
      </div>
      <div class="form-row"><label>Asset Type</label><input type="text" name="asset_type" value="<?= h($asset['asset_type']) ?>"></div>
      <div class="form-grid">
        <div class="form-row"><label>Manufacturer</label><input type="text" name="manufacturer" value="<?= h($asset['manufacturer']) ?>"></div>
        <div class="form-row"><label>Model</label><input type="text" name="model" value="<?= h($asset['model']) ?>"></div>
      </div>
      <div class="form-row"><label>Description</label><textarea name="description" rows="2"><?= h($asset['description']) ?></textarea></div>
      <div class="form-grid">
        <div class="form-row"><label>Purchase Date</label><input type="date" name="purchase_date" value="<?= h($asset['purchase_date']) ?>"></div>
        <div class="form-row"><label>Warranty Expiry</label><input type="date" name="warranty_expiry" value="<?= h($asset['warranty_expiry']) ?>"></div>
      </div>
      <div class="form-grid">
        <div class="form-row"><label>Vendor</label><input type="text" name="vendor" value="<?= h($asset['vendor']) ?>"></div>
        <div class="form-row"><label>Cost</label><input type="text" name="cost" value="<?= h($asset['cost']) ?>"></div>
      </div>
      <div class="form-row"><label>Location</label><input type="text" name="location" value="<?= h($asset['location']) ?>"></div>
      <div class="form-grid">
        <div class="form-row">
          <label>Status</label>
          <select name="status">
            <?php foreach (['active','spare','repair','retired','disposed'] as $s): ?>
              <option value="<?= $s ?>" <?= $asset['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row"><label>Condition</label><input type="text" name="condition_rating" value="<?= h($asset['condition_rating']) ?>"></div>
      </div>
      <div class="form-row"><label>Notes</label><textarea name="notes" rows="2"><?= h($asset['notes']) ?></textarea></div>
      <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
    </form>
  </div>

  <div>
    <div class="card">
      <h3>Assigned Employee</h3>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="assign">
        <div class="form-row">
          <select name="employee_id">
            <option value="">— Unassigned —</option>
            <?php foreach ($employees as $e): ?>
              <option value="<?= $e['id'] ?>" <?= $asset['employee_id'] == $e['id'] ? 'selected' : '' ?>><?= h($e['first_name'] . ' ' . $e['last_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn-primary btn-sm" type="submit">Save Assignment</button>
      </form>
    </div>

    <div class="card">
      <h3>Change History</h3>
      <ul class="timeline">
        <?php foreach ($history as $c): ?>
          <li>
            <div class="ts"><?= h(date('M j, Y g:ia', strtotime($c['changed_at']))) ?> · <?= h(ucfirst($c['source'])) ?><?= $c['changed_by_name'] ? ' by ' . h($c['changed_by_name']) : '' ?></div>
            <div class="desc">
              <span class="tag tag-<?= h($c['change_type']) ?>"><?= h($c['change_type']) ?></span>
              <b><?= h($c['field_name']) ?></b>
              <?php if ($c['change_type'] === 'modified'): ?>
                : <b><?= h($c['old_value'] ?: '—') ?></b> → <b><?= h($c['new_value'] ?: '—') ?></b>
              <?php else: ?>
                <?= h($c['new_value']) ?>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
        <?php if (!$history): ?><li class="muted">No changes recorded yet.</li><?php endif; ?>
      </ul>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
