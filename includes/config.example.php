<?php
/**
 * Service IT+ | IT Asset Inventory System
 * Central configuration. Edit the DB_* constants for your environment.
 */

// ---- Database ---------------------------------------------------------
define('DB_HOST', 'localhost');
define('DB_NAME', 'serviceit_inventory');
define('DB_USER', 'root');   // create this MySQL user with least privilege
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');
define('AGENT_API_KEY', 'CHANGE_ME_TO_A_RANDOM_SECRET');
define('APP_BASE_URL', '/2026/inventory/');
// ---- App ---------------------------------------------------------------
define('APP_NAME', 'Service IT+ Asset Inventory');

// Directory where uploaded scan JSON files are archived after processing.
// Must be writable by the web server user and NOT publicly accessible.
define('SCAN_ARCHIVE_DIR', __DIR__ . '/../storage/scans');

// Max upload size per file accepted by the bulk uploader (bytes)
define('MAX_UPLOAD_BYTES', 5 * 1024 * 1024); // 5 MB per scan file

// ---- Agent direct-upload API --------------------------------------------
// Shared secret the PowerShell agent sends as an X-API-Key header when
// posting a scan directly (api/agent_upload.php) instead of you dragging
// the file into the browser's Upload Scans page. Generate a random value
// and put it here AND in the agent script's -ApiKey parameter.
//
// Treat this as a modest deterrent, not strong security: it's one shared
// secret baked into a script that runs on every PC you scan, so anyone who
// can read the script can read the key. Real protection should come from
// network controls (only your IT subnet/VPN can reach this URL) and HTTPS
// in production — not from this key alone. Leaving it at the placeholder
// value disables the endpoint entirely.

// ---- Session -------------------------------------------------------------
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
// If serving over HTTPS in production, also uncomment:
// ini_set('session.cookie_secure', 1);

date_default_timezone_set('Asia/Manila');
error_reporting(E_ALL);
ini_set('display_errors', '0'); // set to '1' only while debugging locally
