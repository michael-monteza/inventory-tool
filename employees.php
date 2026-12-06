<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $fields = [
            trim($_POST['first_name'] ?? ''),
            trim($_POST['last_name'] ?? ''),
            trim($_POST['employee_number'] ?? '') ?: null,
            trim($_POST['email'] ?? '') ?: null,
            trim($_POST['department'] ?? '') ?: null,
            trim($_POST['position'] ?? '') ?: null,
            trim($_POST['site_location'] ?? '') ?: null,
            $_POST['status'] ?? 'active',
        ];
        if ($id > 0) {
            $pdo->prepare('UPDATE employees SET first_name=?, last_name=?, employee_number=?, email=?, department=?, position=?, site_location=?, status=? WHERE id=?')
                ->execute([...$fields, $id]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Employee updated.'];
        } else {
            $pdo->prepare('INSERT INTO employees (first_name, last_name, employee_number, email, department, position, site_location, status) VALUES (?,?,?,?,?,?,?,?)')
                ->execute($fields);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Employee added.'];
        }
    }
    header('Location: employees.php');
    exit;
}

$q = trim($_GET['q'] ?? '');

[$sortCol, $sortDir] = get_sort_params(
    ['first_name', 'last_name', 'employee_number', 'department', 'status'],
    'last_name'
);
$page = get_page_param();
$perPage = get_per_page_param();

$whereSql = "WHERE 1=1";
$params = [];
if ($q !== '') {
    $whereSql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_number LIKE ? OR e.department LIKE ?)";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like);
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM employees e $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$sortMap = [
    'first_name' => 'e.first_name', 'last_name' => 'e.last_name',
    'employee_number' => 'e.employee_number', 'department' => 'e.department', 'status' => 'e.status',
];
$sql = "SELECT e.*, (SELECT COUNT(*) FROM machines m WHERE m.employee_id = e.id) AS machine_count
        FROM employees e $whereSql
        ORDER BY {$sortMap[$sortCol]} $sortDir
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$employees = $stmt->fetchAll();

$editEmployee = null;
if (!empty($_GET['edit'])) {
    $s = $pdo->prepare('SELECT * FROM employees WHERE id = ?');
    $s->execute([(int)$_GET['edit']]);
    $editEmployee = $s->fetch();
}

$pageTitle = 'Employees';
$pageSub = $totalRows . ' employee(s)';
$topbarRight = '<a href="employee_import.php" class="btn btn-primary">📥 Import from Excel/CSV</a>';
require __DIR__ . '/includes/header.php';
?>

<div class="form-grid" style="grid-template-columns: 2fr 1fr; gap:20px;">
  <div class="card">
    <form class="search-bar" method="get">
      <input type="text" name="q" placeholder="Search name, employee number, department…" value="<?= h($q) ?>" style="min-width:260px;">
      <select name="per_page" onchange="this.form.submit()">
        <?php foreach ([10,25,50,100] as $pp): ?>
          <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> / page</option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-outline" type="submit">Search</button>
      <a class="btn btn-outline" href="employees.php">Reset</a>
    </form>
    <table class="grid">
      <tr>
        <th><?= sort_link('First Name', 'first_name', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Last Name', 'last_name', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Employee Number', 'employee_number', $sortCol, $sortDir) ?></th>
        <th><?= sort_link('Department', 'department', $sortCol, $sortDir) ?></th>
        <th>Position</th>
        <th><?= sort_link('Status', 'status', $sortCol, $sortDir) ?></th>
        <th>Machines</th>
        <th></th>
      </tr>
      <?php foreach ($employees as $e): ?>
        <tr>
          <td><?= h($e['first_name']) ?></td>
          <td><?= h($e['last_name']) ?></td>
          <td class="muted"><?= h($e['employee_number']) ?: '—' ?></td>
          <td><?= h($e['department']) ?: '—' ?></td>
          <td><?= h($e['position']) ?: '—' ?></td>
          <td><span class="badge badge-<?= $e['status'] === 'active' ? 'active' : 'retired' ?>"><?= h(ucfirst($e['status'])) ?></span></td>
          <td><?= (int)$e['machine_count'] ?></td>
          <td><a class="btn btn-outline btn-sm" href="<?= h(with_return('employees.php?edit=' . $e['id'])) ?>">Edit</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$employees): ?><tr><td colspan="8" class="muted">No employees found.</td></tr><?php endif; ?>
    </table>

    <div class="pagination-summary"><?= h(pagination_summary($totalRows, $page, $perPage)) ?></div>
    <?= render_pagination($totalRows, $page, $perPage) ?>
  </div>

  <div class="card">
    <h3><?= $editEmployee ? 'Edit Employee' : 'Add Employee' ?></h3>
    <?php if ($editEmployee): ?><div style="margin-bottom:12px; display:flex; gap:8px;"><?= back_link('employees.php') ?><a class="btn btn-outline btn-sm" href="lifecycle_new.php?type=turnover_offboarding&from_employee_id=<?= $editEmployee['id'] ?>">📄 Offboard This Employee</a></div><?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $editEmployee['id'] ?? '' ?>">
      <div class="form-grid">
        <div class="form-row"><label>First Name</label><input type="text" name="first_name" required value="<?= h($editEmployee['first_name'] ?? '') ?>"></div>
        <div class="form-row"><label>Last Name</label><input type="text" name="last_name" required value="<?= h($editEmployee['last_name'] ?? '') ?>"></div>
      </div>
      <div class="form-row"><label>Employee Number</label><input type="text" name="employee_number" placeholder="Manually assigned — not auto-generated" value="<?= h($editEmployee['employee_number'] ?? '') ?>"></div>
      <div class="form-row"><label>Email</label><input type="email" name="email" value="<?= h($editEmployee['email'] ?? '') ?>"></div>
      <div class="form-grid">
        <div class="form-row"><label>Department</label><input type="text" name="department" value="<?= h($editEmployee['department'] ?? '') ?>"></div>
        <div class="form-row"><label>Position</label><input type="text" name="position" value="<?= h($editEmployee['position'] ?? '') ?>"></div>
      </div>
      <div class="form-row"><label>Site / Location</label><input type="text" name="site_location" value="<?= h($editEmployee['site_location'] ?? '') ?>"></div>
      <div class="form-row">
        <label>Status</label>
        <select name="status">
          <?php foreach (['active','inactive','resigned'] as $s): ?>
            <option value="<?= $s ?>" <?= (($editEmployee['status'] ?? 'active') === $s) ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn-primary" type="submit"><?= $editEmployee ? 'Save Changes' : 'Add Employee' ?></button>
      <?php if ($editEmployee): ?><a class="btn btn-outline" href="employees.php">Cancel</a><?php endif; ?>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
