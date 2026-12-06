<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/asset_functions.php';
require_once __DIR__ . '/includes/listing_helper.php';
require_login();

// Serve the generated template on demand rather than storing a static file,
// so it always matches asset_import_field_map() exactly.
if (($_GET['template'] ?? '') === '1') {
    $tmpBase = tempnam(sys_get_temp_dir(), 'assettpl');
    @unlink($tmpBase); // tempnam() just reserved a unique name; write the real file with a proper extension
    $finalPath = $tmpBase . '.xlsx';
    if (!generate_asset_import_template($finalPath)) {
        http_response_code(500);
        die('Could not generate the template (the PHP zip extension may be unavailable). Ask your host to enable php_zip.');
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="IT_Asset_Import_Template.xlsx"');
    header('Content-Length: ' . filesize($finalPath));
    readfile($finalPath);
    @unlink($finalPath);
    exit;
}

$summary = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No file received, or the upload failed.'];
        header('Location: asset_import.php');
        exit;
    }
    $tmpName = $_FILES['file']['tmp_name'];
    $origName = $_FILES['file']['name'];
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    try {
        if ($ext === 'csv') {
            $rows = read_csv_rows($tmpName);
        } else {
            $rows = read_xlsx_first_sheet($tmpName);
        }
        $summary = import_asset_rows($rows, (int)current_user()['id']);
    } catch (Throwable $e) {
        error_log('Asset import failed: ' . $e->getMessage());
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not read this file: ' . $e->getMessage()];
        header('Location: asset_import.php');
        exit;
    }
}

$pageTitle = 'Import IT Assets';
$pageSub = 'Bulk-add or update general IT assets from an Excel (.xlsx) or CSV file';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <h3>1. Download the template</h3>
  <p style="font-size:13.5px;">Fill in one row per asset. Leave columns blank if you don't have that information — blank cells never erase existing data on a re-import, they're just skipped.</p>
  <a class="btn btn-primary" href="asset_import.php?template=1">⬇️ Download Template (.xlsx)</a>
</div>

<div class="card">
  <h3>2. Upload your filled-in file</h3>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <div class="form-row">
      <input type="file" name="file" accept=".xlsx,.csv" required>
    </div>
    <button class="btn btn-primary" type="submit">Import</button>
  </form>
  <p class="muted" style="font-size:12px; margin-top:10px;">
    Accepts .xlsx or .csv. Matching for updates uses Serial Number first, then Asset Tag — a row with
    neither is skipped, since it can't be safely matched on a future re-import. Assigning an employee
    uses the Employee Code (or email) column against your existing employee list.
  </p>
</div>

<?php if ($summary): ?>
<div class="card">
  <h3>Import Results</h3>
  <div class="stat-grid" style="margin-bottom:16px;">
    <div class="stat-card"><div class="num"><?= $summary['created'] ?></div><div class="label">Created</div></div>
    <div class="stat-card alt"><div class="num"><?= $summary['updated'] ?></div><div class="label">Updated</div></div>
    <div class="stat-card"><div class="num"><?= $summary['skipped'] ?></div><div class="label">Skipped / Errors</div></div>
  </div>
  <table class="grid">
    <tr><th>Row</th><th>Result</th><th>Asset</th><th>Notes</th></tr>
    <?php foreach ($summary['rows'] as $r): ?>
      <tr>
        <td><?= (int)$r['row'] ?></td>
        <td>
          <?php if ($r['status'] === 'created'): ?><span class="badge badge-active">Created</span>
          <?php elseif ($r['status'] === 'updated'): ?><span class="badge badge-spare">Updated</span>
          <?php else: ?><span class="badge badge-unassigned">Skipped</span><?php endif; ?>
        </td>
        <td><?php if (!empty($r['asset_id'])): ?><a href="asset_detail.php?id=<?= $r['asset_id'] ?>"><?= h($r['identity'] ?? ('#' . $r['asset_id'])) ?></a><?php else: ?>—<?php endif; ?></td>
        <td class="muted" style="font-size:12px;">
          <?= h($r['message'] ?? '') ?>
          <?php if (!empty($r['warnings'])): ?>
            <?php foreach ($r['warnings'] as $w): ?><div>⚠ <?= h($w) ?></div><?php endforeach; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
