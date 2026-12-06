<?php
/**
 * Direct upload endpoint for PowerShell scripts (api/agent_upload.php).
 *
 * This exists so a script (Collect-MachineInventory.ps1 or a network
 * discovery scanner) can push a scan straight to the server without a
 * browser session — there's no user logged in when a script runs
 * unattended. Authentication here is a single shared API key
 * (AGENT_API_KEY in includes/config.php) sent as an X-API-Key header,
 * checked with hash_equals() to avoid timing attacks.
 *
 * Accepts BOTH payload shapes, auto-detected the same way the browser's
 * Upload Scans page does: a machine scan (has system.hostname) goes
 * through ingest_scan(); a network-discovery scan (has a top-level
 * devices array instead) goes through ingest_network_scan(). Either way,
 * this is the exact same pipeline the browser upload uses — machine/device
 * matching, the full diff/change-tracking engine, and the on-disk archive
 * all behave identically. The only thing that differs is how the caller
 * authenticates. Nothing about validation or safety is relaxed for agent uploads.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/network_functions.php';

header('Content-Type: application/json');

function reject(int $httpCode, string $message) {
    http_response_code($httpCode);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reject(405, 'This endpoint accepts POST only.');
}

if (!defined('AGENT_API_KEY') || AGENT_API_KEY === '' || AGENT_API_KEY === 'CHANGE_ME_TO_A_RANDOM_SECRET') {
    reject(503, 'Agent uploads are disabled until AGENT_API_KEY is set in includes/config.php.');
}

$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($providedKey === '' || !hash_equals(AGENT_API_KEY, $providedKey)) {
    // Log the attempt (IP only, never the submitted key) so a wave of bad
    // keys shows up in your server logs rather than vanishing silently.
    error_log('Agent upload rejected: bad or missing API key from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    reject(401, 'Invalid or missing API key.');
}

$raw = file_get_contents('php://input');
if ($raw === '' || $raw === false) {
    reject(400, 'Empty request body.');
}
if (strlen($raw) > MAX_UPLOAD_BYTES) {
    reject(413, 'Payload larger than the ' . (MAX_UPLOAD_BYTES / 1024 / 1024) . 'MB limit.');
}

// Same BOM defense as the browser upload path — see api/upload_handler.php.
if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
    $raw = substr($raw, 3);
}

$data = json_decode($raw, true);
$jsonError = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : null;

if (!is_array($data) || (empty($data['system']['hostname']) && !looks_like_network_scan($data))) {
    reject(400, $jsonError
        ? 'Could not parse JSON body: ' . $jsonError
        : 'Payload is missing system.hostname and is not a recognized network-discovery scan (no devices array).');
}

// Network-discovery scans (a subnet sweep reporting many OTHER devices)
// are a different shape than a machine's own self-report — route them to
// their own pipeline before falling through to the per-machine path.
if (looks_like_network_scan($data)) {
    try {
        $scanId = ingest_network_scan($data, 'agent-direct-network-scan.json', null);

        if (!is_dir(SCAN_ARCHIVE_DIR)) {
            @mkdir(SCAN_ARCHIVE_DIR, 0750, true);
        }
        $archiveName = date('Ymd_His') . '_netscan' . $scanId . '_' . bin2hex(random_bytes(4)) . '.json';
        @file_put_contents(SCAN_ARCHIVE_DIR . '/' . $archiveName, $raw);

        echo json_encode([
            'success'      => true,
            'scan_type'    => 'network',
            'scan_id'      => $scanId,
            'device_count' => count($data['devices']),
        ]);
    } catch (Throwable $e) {
        error_log('Agent network scan ingest failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Server failed to process the network scan. Check the server error log for details.']);
    }
    exit;
}

try {
    $machineId = ingest_scan($data, 'agent-direct-upload.json', null);

    // Same on-disk archive the browser upload path writes, for consistency.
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
        'machine_id' => $machineId,
        'hostname'   => $hostname,
    ]);
} catch (Throwable $e) {
    error_log('Agent upload ingest failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server failed to process the scan. Check the server error log for details.']);
}
