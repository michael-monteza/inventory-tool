<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/lifecycle_functions.php';
require_once __DIR__ . '/includes/lifecycle_pdf.php';
require_login();

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data = $_POST;

    if (($data['event_type'] ?? '') !== 'turnover_offboarding' && !empty($data['asset_ref'])) {
        [$scope, $id] = explode(':', $data['asset_ref'], 2);
        $data['asset_scope'] = $scope;
        $data['asset_id'] = $id;
    }

    try {
        $result = create_lifecycle_event($data, (int)current_user()['id']);
        render_lifecycle_pdf($result['event_id']);
        header('Location: lifecycle_download.php?id=' . $result['event_id']);
        exit;
    } catch (Throwable $e) {
        error_log('Lifecycle event creation failed: ' . $e->getMessage());
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not create this document: ' . $e->getMessage()];
        header('Location: lifecycle_new.php');
        exit;
    }
}

// Build one combined asset picker: "machine:<id>" or "it_asset:<id>" as the option value.
$machines = $pdo->query("SELECT id, hostname, asset_tag, model FROM machines ORDER BY hostname")->fetchAll();
$itAssets = $pdo->query("SELECT id, asset_tag, serial_number, model FROM it_assets ORDER BY asset_tag")->fetchAll();
$employees = $pdo->query("SELECT id, first_name, last_name, employee_number FROM employees WHERE status = 'active' ORDER BY first_name")->fetchAll();

$presetScope = $_GET['scope'] ?? '';
$presetAssetId = $_GET['asset_id'] ?? '';
$presetType = $_GET['type'] ?? 'allocation';
$presetFromEmployee = $_GET['from_employee_id'] ?? '';

$pageTitle = 'New Lifecycle Document';
$pageSub = 'Generate a branded, downloadable PDF for an asset allocation, transfer, return, turnover, pull-out, or disposal';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <form method="post" id="lifecycle-form" target="_blank">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">

    <div class="form-row">
      <label>Document Type</label>
      <select name="event_type" id="event_type">
        <option value="allocation" <?= $presetType === 'allocation' ? 'selected' : '' ?>>Asset Allocation</option>
        <option value="transfer" <?= $presetType === 'transfer' ? 'selected' : '' ?>>Asset Transfer</option>
        <option value="return" <?= $presetType === 'return' ? 'selected' : '' ?>>Asset Return</option>
        <option value="turnover_single" <?= $presetType === 'turnover_single' ? 'selected' : '' ?>>Turnover Checklist — Single Asset</option>
        <option value="turnover_offboarding" <?= $presetType === 'turnover_offboarding' ? 'selected' : '' ?>>Turnover Checklist — Employee Offboarding</option>
        <option value="pullout" <?= $presetType === 'pullout' ? 'selected' : '' ?>>Asset Pull-Out Permit</option>
        <option value="disposal" <?= $presetType === 'disposal' ? 'selected' : '' ?>>Asset Disposal &amp; Retirement</option>
      </select>
    </div>

    <div class="form-row" data-show-for="allocation,transfer,return,turnover_single,pullout,disposal">
      <label>Asset</label>
      <select name="asset_ref">
        <option value="">— Select an asset —</option>
        <optgroup label="Machines">
          <?php foreach ($machines as $m): ?>
            <option value="machine:<?= $m['id'] ?>" <?= ($presetScope === 'machine' && (string)$presetAssetId === (string)$m['id']) ? 'selected' : '' ?>>
              <?= h($m['hostname']) ?><?= $m['asset_tag'] ? ' (' . h($m['asset_tag']) . ')' : '' ?> — <?= h($m['model']) ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
        <optgroup label="IT Assets">
          <?php foreach ($itAssets as $a): ?>
            <option value="it_asset:<?= $a['id'] ?>" <?= ($presetScope === 'it_asset' && (string)$presetAssetId === (string)$a['id']) ? 'selected' : '' ?>>
              <?= h($a['asset_tag'] ?: $a['serial_number']) ?> — <?= h($a['model']) ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
      </select>
    </div>

    <div class="form-grid">
      <div class="form-row" data-show-for="transfer,return,turnover_single,turnover_offboarding,pullout,disposal">
        <label>From Employee <span data-show-for="turnover_offboarding" style="display:inline;">(being offboarded)</span></label>
        <select name="from_employee_id">
          <option value="">— None —</option>
          <?php foreach ($employees as $e): ?>
            <option value="<?= $e['id'] ?>" <?= (string)$presetFromEmployee === (string)$e['id'] ? 'selected' : '' ?>><?= h($e['first_name'] . ' ' . $e['last_name']) ?><?= $e['employee_number'] ? ' (' . h($e['employee_number']) . ')' : '' ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-row" data-show-for="allocation,transfer">
        <label>To Employee</label>
        <select name="to_employee_id">
          <option value="">— None —</option>
          <?php foreach ($employees as $e): ?>
            <option value="<?= $e['id'] ?>"><?= h($e['first_name'] . ' ' . $e['last_name']) ?><?= $e['employee_number'] ? ' (' . h($e['employee_number']) . ')' : '' ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="form-grid" data-show-for="transfer,pullout">
      <div class="form-row"><label>From Location</label><input type="text" name="from_location"></div>
      <div class="form-row"><label>To Location / Destination</label><input type="text" name="to_location"></div>
    </div>

    <div class="form-grid">
      <div class="form-row"><label>Document / Event Date</label><input type="date" name="event_date" value="<?= date('Y-m-d') ?>"></div>
      <div class="form-row" data-show-for="allocation,transfer,return,turnover_single,turnover_offboarding,disposal"><label>Physical Condition</label><input type="text" name="condition_rating" placeholder="e.g. Good, Minor scratches"></div>
    </div>

    <div class="form-row" data-show-for="allocation,return">
      <label>Included Accessories</label>
      <textarea name="accessories" rows="2" placeholder="e.g. Power adapter, mouse, carrying case"></textarea>
    </div>

    <div class="form-grid" data-show-for="pullout">
      <div class="form-row"><label>Valid From</label><input type="date" name="pullout_valid_from"></div>
      <div class="form-row"><label>Valid Until</label><input type="date" name="pullout_valid_to"></div>
    </div>

    <div class="form-grid" data-show-for="disposal">
      <div class="form-row"><label>Reason for Disposal</label><input type="text" name="disposal_reason" placeholder="e.g. Beyond economical repair"></div>
      <div class="form-row"><label>Residual / Salvage Value</label><input type="text" name="salvage_value" placeholder="e.g. 500.00"></div>
    </div>

    <div class="form-row"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>

    <div class="form-grid">
      <div class="form-row"><label>IT Releasing / Receiving Officer</label><input type="text" name="releasing_officer" value="<?= h(current_user()['full_name']) ?>"></div>
      <div class="form-row"><label>HR / Audit Approval Officer</label><input type="text" name="approving_officer"></div>
    </div>
    <div class="form-row" data-show-for="pullout">
      <label>Security / Gate Clearance Officer</label>
      <input type="text" name="security_officer">
    </div>

    <button class="btn btn-primary" type="submit">Generate Document (PDF)</button>
  </form>
</div>

<script>
(function () {
  var select = document.getElementById('event_type');
  var groups = document.querySelectorAll('[data-show-for]');
  function apply() {
    var type = select.value;
    groups.forEach(function (el) {
      var types = el.dataset.showFor.split(',');
      var show = types.indexOf(type) !== -1;
      el.style.display = show ? '' : 'none';
      el.querySelectorAll('select, input, textarea').forEach(function (field) {
        field.disabled = !show;
      });
    });
  }
  select.addEventListener('change', apply);
  apply();
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
