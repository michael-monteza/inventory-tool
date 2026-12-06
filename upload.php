<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$pageTitle = 'Upload Scans';
$pageSub = 'Drop scan files — agent .json, DxDiag .txt exports, or network-discovery .json — file names do not matter';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <div id="dropzone" class="dropzone">
    <div class="icon">⬆️</div>
    <strong>Drag &amp; drop scan files here</strong>
    <p>or click to browse — accepts a mix of file types at once (bulk upload)</p>
    <input type="file" id="file-input" accept=".json,.txt,application/json,text/plain" multiple hidden>
  </div>
  <div id="upload-results"></div>
</div>

<div class="card">
  <h3>Three accepted formats</h3>
  <table class="grid">
    <tr><th>Format</th><th>Source</th><th>What it captures</th></tr>
    <tr>
      <td><strong>.json</strong></td>
      <td><code>agent/Collect-MachineInventory.ps1</code></td>
      <td>Full picture of one machine: system info, security posture (AV/BitLocker/firewall/TPM/Secure Boot), listening ports, running services, battery health, physical &amp; logical disks, local admins, network, installed software, installed patches.</td>
    </tr>
    <tr>
      <td><strong>.txt</strong></td>
      <td>Windows' built-in DxDiag ("Save All Information…")</td>
      <td>System info + display adapters/monitors only — no software, patches, disks, or network data.</td>
    </tr>
    <tr>
      <td><strong>.json</strong></td>
      <td>A network subnet scanner (nmap-style) reporting a <code>devices</code> array</td>
      <td>Every OTHER device found on the network: IP, MAC, vendor, hostname, device type, and open ports. Shows up under <a href="network_devices.php">Network Devices</a>, not the Machines list.</td>
    </tr>
  </table>
  <p class="muted" style="font-size:12.5px; margin-top:10px;">
    The uploader tells these apart automatically by the JSON's shape (a machine scan has <code>system.hostname</code>; a network scan has a top-level <code>devices</code> array instead) — you don't need to pick a type.
    Uploading one never erases data only another format reports for the same subject.
  </p>
</div>

<div class="card">
  <h3>How matching works</h3>
  <ol style="font-size:13.5px; line-height:1.9;">
    <li>Files can be collected centrally and renamed however you like (e.g. per technician, per batch, per PC) — matching does <strong>not</strong> rely on the filename.</li>
    <li><strong>JSON scans</strong> are matched using, in order: hardware GUID, then BIOS serial number, then hostname.</li>
    <li><strong>DxDiag.txt scans</strong> are matched by <strong>hostname only</strong> — DxDiag doesn't expose a BIOS serial number, and its own "Machine Id" is a different (software-level) identifier than the PowerShell agent's hardware GUID, so the two aren't safely interchangeable. Keep hostnames stable if you use both sources for the same fleet.</li>
    <li>A machine seen for the first time is created automatically. Every detected difference from a machine's last known state is written to its change history automatically.</li>
  </ol>
</div>

<script id="upload-config" data-csrf="<?= h(csrf_token()) ?>" data-endpoint="<?= APP_BASE_URL ?>api/upload_handler.php"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
