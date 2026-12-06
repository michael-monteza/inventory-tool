<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$category = $_GET['category'] ?? '';
$machineQ = trim($_GET['machine'] ?? '');

$sql = "SELECT cl.*, m.hostname, u.full_name AS changed_by_name
        FROM change_log cl
        JOIN machines m ON m.id = cl.machine_id
        LEFT JOIN users u ON u.id = cl.changed_by
        WHERE 1=1";
$params = [];
if ($category !== '') { $sql .= " AND cl.category = ?"; $params[] = $category; }
if ($machineQ !== '') { $sql .= " AND m.hostname LIKE ?"; $params[] = "%$machineQ%"; }
$sql .= " ORDER BY cl.changed_at DESC LIMIT 500";

$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$pageTitle = 'Change History';
$pageSub = 'Full audit trail across all machines (most recent 500 entries)';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <form class="search-bar" method="get">
    <input type="text" name="machine" placeholder="Filter by hostname…" value="<?= h($machineQ) ?>">
    <select name="category">
      <option value="">All categories</option>
      <?php foreach (['system','software','patch','hardware','network','assignment','status','security','other'] as $c): ?>
        <option value="<?= $c ?>" <?= $category === $c ? 'selected' : '' ?>><?= ucfirst($c) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-outline" type="submit">Filter</button>
    <a class="btn btn-outline" href="change_log.php">Reset</a>
  </form>

  <ul class="timeline">
    <?php foreach ($rows as $c): ?>
      <li>
        <div class="ts"><?= h(date('M j, Y g:ia', strtotime($c['changed_at']))) ?> · <a href="machine_detail.php?id=<?= $c['machine_id'] ?>"><?= h($c['hostname']) ?></a>
          <?= $c['changed_by_name'] ? ' · by ' . h($c['changed_by_name']) : ' · automatic (scan)' ?>
        </div>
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
    <?php if (!$rows): ?><li class="muted">No changes recorded yet.</li><?php endif; ?>
  </ul>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
