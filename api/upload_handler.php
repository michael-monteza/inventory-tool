<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dxdiag_parser.php';
require_once __DIR__ . '/../includes/network_functions.php';

header('Content-Type: application/json');

if (!current_user()) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in.']);
    exit;
}
if (($_POST['csrf'] ?? '') !== ($_SESSION['csrf'] ?? '')) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid session token — please refresh the page and try again.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['file'])) {
    http_response_code(400);
    echo json_encode(['error' => 'No file received.']);
    exit;
}

$file = $_FILES['file'];
$originalName = $file['name'];

if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'Upload error (code ' . $file['error'] . ').', 'filename' => $originalName]);
    exit;
}
if ($file['size'] > MAX_UPLOAD_BYTES) {
    echo json_encode(['error' => 'File is larger than the ' . (MAX_UPLOAD_BYTES / 1024 / 1024) . 'MB limit.', 'filename' => $originalName]);
    exit;
}

$raw = file_get_contents($file['tmp_name']);

// Strip a UTF-8 BOM if present. PowerShell's `Out-File -Encoding UTF8`
// (Windows PowerShell 5.1) writes one by default, and PHP's json_decode()
// silently returns null on a BOM-prefixed string — that's the #1 cause of
// a JSON scan being reported as "not a recognized scan".
if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
    $raw = substr($raw, 3);
}

$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

// Two accepted formats: the PowerShell agent's JSON, or a raw DxDiag.txt
// export. Detect by extension first, then sniff content as a fallback
// (bulk-renamed files may not keep a reliable extension).
$jsonError = null;
if ($ext === 'json') {
    $data = json_decode($raw, true);
    $jsonError = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : null;
} elseif ($ext === 'txt' && looks_like_dxdiag($raw)) {
    $data = parse_dxdiag($raw);
} else {
    $data = json_decode($raw, true);
    $jsonError = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : null;
    if (!is_array($data) && looks_like_dxdiag($raw)) {
        $data = parse_dxdiag($raw);
        $jsonError = null; // it was actually a DxDiag file, not invalid JSON
    }
}

if (!is_array($data) || (empty($data['system']['hostname']) && !looks_like_network_scan($data))) {
    $msg = 'File is not a recognized scan — expected agent JSON, a DxDiag.txt export, or a network-discovery scan.';
    if ($jsonError) {
        $msg = 'Could not parse this .json file (' . $jsonError . '). Re-run the PowerShell script (it now writes clean UTF-8 without a BOM) and re-upload.';
    }
    error_log(sprintf(
        'Scan upload rejected: file=%s ext=%s json_error=%s first_bytes=%s',
        $originalName, $ext, $jsonError ?? 'none', bin2hex(substr($raw, 0, 8))
    ));
    echo json_encode(['error' => $msg, 'filename' => $originalName]);
    exit;
}

// A network-discovery scan (many OTHER devices, not this machine's own
// profile) is a different shape entirely — route it to its own pipeline
// before falling through to the per-machine ingest_scan() path.
if (looks_like_network_scan($data)) {
    try {
        $scanId = ingest_network_scan($data, $originalName, (int)current_user()['id']);

        if (!is_dir(SCAN_ARCHIVE_DIR)) {
            @mkdir(SCAN_ARCHIVE_DIR, 0750, true);
        }
        $archiveName = date('Ymd_His') . '_netscan' . $scanId . '_' . bin2hex(random_bytes(4)) . '.json';
        @file_put_contents(SCAN_ARCHIVE_DIR . '/' . $archiveName, $raw);

        echo json_encode([
            'success'      => true,
            'filename'     => $originalName,
            'scan_type'    => 'network',
            'scan_id'      => $scanId,
            'device_count' => count($data['devices']),
        ]);
    } catch (Throwable $e) {
        error_log('Network scan ingest failed: ' . $e->getMessage());
        echo json_encode(['error' => 'Failed to process this network scan file.', 'filename' => $originalName]);
    }
    exit;
}

try {
    $machineId = ingest_scan($data, $originalName, (int)current_user()['id']);

    // Archive the raw file outside the web root, named by content (not the
    // possibly-renamed upload name) so bulk uploads never collide.
    if (!is_dir(SCAN_ARCHIVE_DIR)) {
        @mkdir(SCAN_ARCHIVE_DIR, 0750, true);
    }
    $archiveName = date('Ymd_His') . '_' . $machineId . '_' . bin2hex(random_bytes(4)) . '.json';
    @file_put_contents(SCAN_ARCHIVE_DIR . '/' . $archiveName, $raw);

    $stmt = db()->prepare('SELECT hostname FROM machines WHERE id = ?');
    $stmt->execute([$machineId]);
    $hostname = $stmt->fetchColumn();

    echo json_encode([
        'success'    => true,
        'filename'   => $originalName,
        'machine_id' => $machineId,
        'hostname'   => $hostname,
    ]);
} catch (Throwable $e) {
    error_log('Scan ingest failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Failed to process this scan file. It may not match the expected format.', 'filename' => $originalName]);
}
