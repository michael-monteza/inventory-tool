// Service IT+ Asset Inventory — front-end behavior (no framework, no build step)

document.addEventListener('DOMContentLoaded', function () {

  // ---------- Tabs (machine_detail.php) ----------
  var tabLinks = document.querySelectorAll('.tab-link');
  if (tabLinks.length) {
    function activateTab(name) {
      document.querySelectorAll('.tab-link').forEach(function (l) {
        l.classList.toggle('active', l.dataset.tab === name);
      });
      document.querySelectorAll('.tab-panel').forEach(function (p) {
        p.classList.toggle('active', p.id === name);
      });
    }
    tabLinks.forEach(function (link) {
      link.addEventListener('click', function (e) {
        e.preventDefault();
        activateTab(link.dataset.tab);
        history.replaceState(null, '', '#' + link.dataset.tab);
      });
    });
    var initial = (location.hash || '').replace('#', '');
    if (initial && document.getElementById(initial)) activateTab(initial);
  }

  // ---------- Bulk upload dropzone (upload.php) ----------
  var dropzone = document.getElementById('dropzone');
  var fileInput = document.getElementById('file-input');
  var resultsBox = document.getElementById('upload-results');
  var cfgEl = document.getElementById('upload-config');

  if (dropzone && fileInput && cfgEl) {
    var endpoint = cfgEl.dataset.endpoint;
    var csrf = cfgEl.dataset.csrf;

    dropzone.addEventListener('click', function () { fileInput.click(); });
    ['dragenter', 'dragover'].forEach(function (ev) {
      dropzone.addEventListener(ev, function (e) { e.preventDefault(); dropzone.classList.add('dragover'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      dropzone.addEventListener(ev, function (e) { e.preventDefault(); dropzone.classList.remove('dragover'); });
    });
    dropzone.addEventListener('drop', function (e) {
      handleFiles(e.dataTransfer.files);
    });
    fileInput.addEventListener('change', function () {
      handleFiles(fileInput.files);
      fileInput.value = '';
    });
  }

  function handleFiles(fileList) {
    var files = Array.prototype.filter.call(fileList, function (f) {
      return /\.(json|txt)$/i.test(f.name);
    });
    if (!files.length) {
      alert('Please select .json (agent) or .txt (DxDiag) scan files.');
      return;
    }
    files.forEach(uploadOne);
  }

  function uploadOne(file) {
    var row = document.createElement('div');
    row.className = 'upload-row';
    row.innerHTML = '<span>' + escapeHtml(file.name) + '</span><span class="status status-pending">Uploading…</span>';
    resultsBox.prepend(row);

    var statusEl = row.querySelector('.status');
    var fd = new FormData();
    fd.append('file', file);
    fd.append('csrf', csrf);

    fetch(endpoint, { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.success) {
          if (data.scan_type === 'network') {
            statusEl.textContent = '✔ Network scan: ' + data.device_count + ' device(s)';
          } else {
            statusEl.textContent = '✔ Matched: ' + data.hostname;
          }
          statusEl.className = 'status status-ok';
        } else {
          statusEl.textContent = '✘ ' + (data.error || 'Failed');
          statusEl.className = 'status status-err';
        }
      })
      .catch(function () {
        statusEl.textContent = '✘ Network/server error';
        statusEl.className = 'status status-err';
      });
  }

  function escapeHtml(s) {
    return s.replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // ---------- Bulk select (machines.php, network_devices.php, assets.php) ----------
  var selectAll = document.querySelector('.select-all');
  var bulkBar = document.getElementById('bulk-bar');
  if (selectAll && bulkBar) {
    var rowChecks = document.querySelectorAll('.row-check');
    var countEl = bulkBar.querySelector('.bulk-count');

    function updateBulkBar() {
      var checked = document.querySelectorAll('.row-check:checked').length;
      countEl.textContent = checked;
      bulkBar.classList.toggle('active', checked > 0);
    }
    selectAll.addEventListener('change', function () {
      rowChecks.forEach(function (cb) { cb.checked = selectAll.checked; });
      updateBulkBar();
    });
    rowChecks.forEach(function (cb) { cb.addEventListener('change', updateBulkBar); });
  }
});
