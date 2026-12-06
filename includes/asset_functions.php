<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/xlsx.php';

/**
 * Single source of truth for the import template's column headers and the
 * internal field each maps to — used both to generate the downloadable
 * template and to interpret an uploaded file, so the two can never drift
 * out of sync with each other.
 */
function asset_import_field_map(): array {
    return [
        'Asset Tag'                                        => 'asset_tag',
        'Serial Number'                                     => 'serial_number',
        'Asset Type'                                        => 'asset_type',
        'Manufacturer'                                      => 'manufacturer',
        'Model'                                             => 'model',
        'Description'                                       => 'description',
        'Purchase Date (YYYY-MM-DD)'                        => 'purchase_date',
        'Warranty Expiry (YYYY-MM-DD)'                      => 'warranty_expiry',
        'Vendor'                                            => 'vendor',
        'Cost'                                              => 'cost',
        'Location'                                          => 'location',
        'Status (active/spare/repair/retired/disposed)'     => 'status',
        'Condition'                                         => 'condition_rating',
        'Assigned Employee Number'                            => 'employee_number',
        'Notes'                                             => 'notes',
    ];
}

/** Fuzzy keyword match so re-worded or reordered header text still maps correctly. */
function asset_import_header_keywords(): array {
    return [
        'asset_tag'       => ['asset tag', 'tag'],
        'serial_number'   => ['serial'],
        'asset_type'      => ['type'],
        'manufacturer'    => ['manufacturer', 'brand'],
        'model'           => ['model'],
        'description'     => ['description', 'desc'],
        'purchase_date'   => ['purchase'],
        'warranty_expiry' => ['warranty'],
        'vendor'          => ['vendor', 'supplier'],
        'cost'            => ['cost', 'price', 'value'],
        'location'        => ['location', 'site'],
        'status'          => ['status'],
        'condition_rating'=> ['condition'],
        'employee_number'   => ['employee'],
        'notes'           => ['notes', 'remarks'],
    ];
}

function asset_import_sample_row(): array {
    return [
        'LAP-0042', '5CD2190Y47', 'Monitor', 'Dell', 'P2419H',
        '24" IPS monitor, meeting room 3', '2024-03-15', '2027-03-15',
        'PC Express Inc.', '8500.00', 'Head Office - 5th Floor', 'active',
        'Good', 'EMP-1023', 'Assigned as second monitor',
    ];
}

/** Generates the downloadable .xlsx template. Returns true/false for success. */
function generate_asset_import_template(string $path): bool {
    $headers = array_keys(asset_import_field_map());
    return write_simple_xlsx($path, 'Assets', $headers, [asset_import_sample_row()]);
}

/**
 * Maps a raw header row (as read from the uploaded file) to field keys by
 * position, using fuzzy keyword matching. Returns [position => field_key].
 * Unrecognized columns are simply omitted — their data is ignored rather
 * than causing the whole import to fail.
 */
function map_asset_header_row(array $headerRow): array {
    $keywords = asset_import_header_keywords();
    $positionToField = [];
    $usedFields = [];

    foreach ($headerRow as $pos => $cell) {
        $cellLower = strtolower(trim((string)$cell));
        if ($cellLower === '') continue;

        foreach ($keywords as $field => $needles) {
            if (isset($usedFields[$field])) continue;
            foreach ($needles as $needle) {
                if (str_contains($cellLower, $needle)) {
                    $positionToField[$pos] = $field;
                    $usedFields[$field] = true;
                    continue 3;
                }
            }
        }
    }
    return $positionToField;
}

/**
 * Ingests all data rows from a parsed spreadsheet (row 0 = headers).
 * Returns a summary: ['created' => n, 'updated' => n, 'skipped' => n,
 * 'rows' => [ per-row detail with any warnings ]].
 */
function import_asset_rows(array $allRows, ?int $changedBy): array {
    if (count($allRows) < 2) {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => [
            ['row' => 0, 'status' => 'error', 'message' => 'File has no data rows below the header.']
        ]];
    }

    $headerRow = $allRows[0];
    $positionToField = map_asset_header_row($headerRow);
    if (!$positionToField) {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => [
            ['row' => 1, 'status' => 'error', 'message' => 'Could not recognize any column headers. Use the provided template, or keep similar column names (Serial Number, Asset Type, etc.).']
        ]];
    }

    $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => []];

    for ($i = 1; $i < count($allRows); $i++) {
        $rowNum = $i + 1; // 1-based, matching what the person sees in Excel
        $raw = $allRows[$i];
        if (!array_filter($raw, fn($v) => trim((string)$v) !== '')) continue; // fully blank row

        $data = [];
        foreach ($positionToField as $pos => $field) {
            $data[$field] = trim((string)($raw[$pos] ?? ''));
        }

        $result = ingest_asset_row($data, $changedBy);
        $result['row'] = $rowNum;
        $summary['rows'][] = $result;
        if ($result['status'] === 'created') $summary['created']++;
        elseif ($result['status'] === 'updated') $summary['updated']++;
        else $summary['skipped']++;
    }

    return $summary;
}

/** Ingests one row's worth of asset data: find-or-create, diff, log. */
function ingest_asset_row(array $data, ?int $changedBy): array {
    $pdo = db();
    $warnings = [];

    $assetTag = $data['asset_tag'] ?? '';
    $serial   = $data['serial_number'] ?? '';

    if ($assetTag === '' && $serial === '') {
        return ['status' => 'error', 'message' => 'Skipped: no Asset Tag or Serial Number given, so this row can\'t be safely matched or tracked on a re-import.'];
    }

    $existing = null;
    if ($serial !== '') {
        $stmt = $pdo->prepare('SELECT * FROM it_assets WHERE serial_number = ?');
        $stmt->execute([$serial]);
        $existing = $stmt->fetch() ?: null;
    }
    if (!$existing && $assetTag !== '') {
        $stmt = $pdo->prepare('SELECT * FROM it_assets WHERE asset_tag = ?');
        $stmt->execute([$assetTag]);
        $existing = $stmt->fetch() ?: null;
    }

    // ---- Normalize incoming values ----
    $status = strtolower($data['status'] ?? '');
    $validStatuses = ['active', 'spare', 'repair', 'retired', 'disposed'];
    if ($status !== '' && !in_array($status, $validStatuses, true)) {
        $warnings[] = "Unrecognized status \"{$data['status']}\" ignored (expected one of: " . implode(', ', $validStatuses) . ').';
        $status = '';
    }

    $cost = null;
    if (($data['cost'] ?? '') !== '') {
        $cleanCost = preg_replace('/[^0-9.\-]/', '', $data['cost']);
        if ($cleanCost !== '' && is_numeric($cleanCost)) {
            $cost = (float)$cleanCost;
        } else {
            $warnings[] = "Cost value \"{$data['cost']}\" was not a recognizable number and was ignored.";
        }
    }

    $purchaseDate = normalize_date_field($data['purchase_date'] ?? '', 'Purchase Date', $warnings);
    $warrantyExpiry = normalize_date_field($data['warranty_expiry'] ?? '', 'Warranty Expiry', $warnings);

    $employeeId = null;
    $empCode = $data['employee_number'] ?? '';
    if ($empCode !== '') {
        $stmt = $pdo->prepare('SELECT id FROM employees WHERE employee_number = ? OR email = ?');
        $stmt->execute([$empCode, $empCode]);
        $employeeId = $stmt->fetchColumn() ?: null;
        if (!$employeeId) {
            $warnings[] = "Employee code/email \"$empCode\" did not match any employee — left unassigned.";
        }
    }

    $fields = [
        'asset_tag'        => $assetTag ?: null,
        'serial_number'    => $serial ?: null,
        'asset_type'       => $data['asset_type'] ?: null,
        'manufacturer'     => $data['manufacturer'] ?: null,
        'model'            => $data['model'] ?: null,
        'description'      => $data['description'] ?: null,
        'purchase_date'    => $purchaseDate,
        'warranty_expiry'  => $warrantyExpiry,
        'vendor'           => $data['vendor'] ?: null,
        'cost'             => $cost,
        'location'         => $data['location'] ?: null,
        'status'           => $status ?: null,
        'condition_rating' => $data['condition_rating'] ?: null,
        'employee_id'      => $employeeId,
        'notes'            => $data['notes'] ?: null,
    ];

    if ($existing) {
        $sets = [];
        $params = [];
        foreach ($fields as $field => $newValue) {
            if ($newValue === null) continue; // blank cell in the sheet never clears an existing value
            $oldValue = $existing[$field] ?? null;
            if ((string)$oldValue !== (string)$newValue) {
                log_asset_change($existing['id'], 'modified', $field, $oldValue, $newValue, 'import', $changedBy);
            }
            $sets[] = "$field = ?";
            $params[] = $newValue;
        }
        if ($sets) {
            $params[] = $existing['id'];
            $pdo->prepare('UPDATE it_assets SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        }
        return ['status' => 'updated', 'asset_id' => $existing['id'], 'identity' => $assetTag ?: $serial, 'warnings' => $warnings];
    }

    $insertFields = array_filter($fields, fn($v) => $v !== null);
    if (!isset($insertFields['status'])) $insertFields['status'] = 'active';
    $cols = implode(', ', array_keys($insertFields));
    $placeholders = implode(', ', array_fill(0, count($insertFields), '?'));
    $pdo->prepare("INSERT INTO it_assets ($cols) VALUES ($placeholders)")->execute(array_values($insertFields));
    $assetId = (int)$pdo->lastInsertId();
    log_asset_change($assetId, 'added', 'asset', null, $assetTag ?: $serial, 'import', $changedBy);

    return ['status' => 'created', 'asset_id' => $assetId, 'identity' => $assetTag ?: $serial, 'warnings' => $warnings];
}

function normalize_date_field(string $value, string $label, array &$warnings): ?string {
    if ($value === '') return null;
    $ts = strtotime($value);
    if ($ts === false) {
        $warnings[] = "$label value \"$value\" was not a recognizable date and was ignored.";
        return null;
    }
    return date('Y-m-d', $ts);
}

function log_asset_change(int $assetId, string $changeType, string $field, $old, $new, string $source, ?int $changedBy): void {
    db()->prepare(
        'INSERT INTO asset_change_log (asset_id, change_type, field_name, old_value, new_value, source, changed_by)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$assetId, $changeType, $field, $old, $new, $source, $changedBy]);
}

/** Manual assignment from the asset detail page (not the import path). */
function assign_employee_to_asset(int $assetId, ?int $employeeId, int $changedByUserId): void {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT employee_id FROM it_assets WHERE id = ?');
    $stmt->execute([$assetId]);
    $old = $stmt->fetchColumn();
    if ((int)$old === (int)$employeeId) return;

    $pdo->prepare('UPDATE it_assets SET employee_id = ? WHERE id = ?')->execute([$employeeId, $assetId]);

    $oldName = $old ? employee_name((int)$old) : null;
    $newName = $employeeId ? employee_name((int)$employeeId) : null;
    log_asset_change($assetId, 'modified', 'employee_id', $oldName, $newName, 'manual', $changedByUserId);
}
