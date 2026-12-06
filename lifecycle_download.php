<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/lifecycle_functions.php';
require_once __DIR__ . '/includes/lifecycle_pdf.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$event = get_lifecycle_event($id);
if (!$event) { http_response_code(404); die('Document not found.'); }

$path = $event['pdf_path'];
if (!$path || !file_exists($path)) {
    // Regenerate on the fly if the stored file is missing (e.g. moved/cleared) —
    // the event data itself is the source of truth, the file is a cache of it.
    $path = render_lifecycle_pdf($id);
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $event['document_number'] . '.pdf"');
header('Content-Length: ' . filesize($path));
readfile($path);
