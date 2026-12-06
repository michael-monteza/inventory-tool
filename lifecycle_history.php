<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/lifecycle_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$pdo = db();

$q = trim($_GET['q'] ?? '');
$type = $_GET['type'] ?? '';

[$sortCol, $sortDir] = get_sort_params(['document_number', 'event_type', 'event_date', 'created_at'], 'created_at', 'desc');
$page = get_page_param();
$perPage = get_per_page_param();

$whereSql = "WHERE 1=1";
$params = [];
if ($q !== '') {
    $whereSql .= " AND (le.document_number LIKE ? OR fe.first_name LIKE ? OR fe.last_name LIKE ? OR te.first_name LIKE ? OR te.last_name LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($type !== '') { $whereSql .= " AND le.event_type = ?"; $params[] = $type; }

$joinSql = "FROM asset_lifecycle_events le
            LEFT JOIN employees fe ON fe.id = le.from_employee_id
            LEFT JOIN employees te ON te.id = le.to_employee_id";

$countStmt = $pdo->prepare("SELECT COUNT(*) $joinSql $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$sortMap = ['document_number' => 'le.document_number', 'event_type' => 'le.event_type', 'event_date' => 'le.event_date', 'created_at' => 'le.created_at'];
$sql = "SELECT le.*, fe.first_name AS from_first, fe.last_name AS from_last, te.first_name AS to_first, te.last_name AS to_last
        $joinSql $whereSql
        ORDER BY {$sortMap[$sortCol]} $sortDir
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

$typeLabels = [
    'allocation' => 'Allocation', 'transfer' => 'Transfer', 'return' => 'Return',
    'turnover_offboarding' => 'Turnover (Offboarding)', 'turnover_single' => 'Turnover (Single Asset)',
    'pullout' => 'Pull-Out Permit', 'disposal' => 'Disposal',
];

$pageTitle = 'Lifecycle Documents';
$pageSub = $totalRows . ' document(s) generated';
$topbarRight = '<a href="lifecycle_new.php" class="btn btn-primary">📄 New Document</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <form class="search-bar" method="get">
    <input type="text" name="q" placeholder="Search document number, employee…" value="<?= h($q) ?>" style="min-width:260px;">
    <select name="type">
      <option value="">All document types</option>
      <?php foreach ($typeLabels as $val => $label): ?>
        <option value="<?= $val ?>" <?= $type === $val ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="per_page" onchange="this.form.submit()">
      <?php foreach ([10,25,50,100] as $pp): ?>
        <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> / page</option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-outline" type="submit">Filter</button>
    <a class="btn btn-outline" href="lifecycle_history.php">Reset</a>
  </form>

  <table class="grid">
    <tr>
      <th><?= sort_link('Document #', 'document_number', $sortCol, $sortDir) ?></th>
      <th><?= sort_link('Type', 'event_type', $sortCol, $sortDir) ?></th>
      <th><?= sort_link('Event Date', 'event_date', $sortCol, $sortDir) ?></th>
      <th>From</th>
      <th>To</th>
      <th><?= sort_link('Generated', 'created_at', $sortCol, $sortDir) ?></th>
      <th></th>
    </tr>
    <?php foreach ($events as $e): ?>
      <tr>
        <td><strong><?= h($e['document_number']) ?></strong></td>
        <td><?= h($typeLabels[$e['event_type']] ?? $e['event_type']) ?></td>
        <td class="muted"><?= h($e['event_date']) ?></td>
        <td><?= $e['from_first'] ? h($e['from_first'] . ' ' . $e['from_last']) : '—' ?></td>
        <td><?= $e['to_first'] ? h($e['to_first'] . ' ' . $e['to_last']) : '—' ?></td>
        <td class="muted"><?= h(date('M j, Y g:ia', strtotime($e['created_at']))) ?></td>
        <td><a href="lifecycle_download.php?id=<?= $e['id'] ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">Download PDF</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$events): ?><tr><td colspan="7" class="muted">No lifecycle documents generated yet.</td></tr><?php endif; ?>
  </table>

  <div class="pagination-summary"><?= h(pagination_summary($totalRows, $page, $perPage)) ?></div>
  <?= render_pagination($totalRows, $page, $perPage) ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
