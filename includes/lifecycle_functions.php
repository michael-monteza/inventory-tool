<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/asset_functions.php';

/** Short prefix used in generated document numbers, per event type. */
function lifecycle_doc_prefix(string $eventType): string {
    return [
        'allocation'           => 'ALC',
        'transfer'             => 'TRF',
        'return'               => 'RET',
        'turnover_offboarding' => 'TVO',
        'turnover_single'      => 'TVS',
        'pullout'              => 'PLO',
        'disposal'             => 'DIS',
    ][$eventType] ?? 'DOC';
}

/** e.g. ALC-2026-0001 — sequential per type per calendar year. */
function next_document_number(string $eventType): string {
    $prefix = lifecycle_doc_prefix($eventType);
    $year = date('Y');
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM asset_lifecycle_events WHERE event_type = ? AND YEAR(created_at) = ?"
    );
    $stmt->execute([$eventType, $year]);
    $seq = (int)$stmt->fetchColumn() + 1;
    return sprintf('%s-%s-%04d', $prefix, $year, $seq);
}

/** Fetches an asset by scope, normalized to a common set of display fields. Returns null for a missing/invalid scope or id (defensive — see create_lifecycle_event() for where this is normally prevented upstream). */
function get_lifecycle_asset(?string $scope, ?int $id): ?array {
    if (!$scope || !$id) return null;
    $pdo = db();
    if ($scope === 'machine') {
        $stmt = $pdo->prepare('SELECT * FROM machines WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) return null;
        return [
            'scope' => 'machine', 'id' => $row['id'],
            'name' => $row['hostname'], 'asset_tag' => $row['asset_tag'],
            'serial_number' => $row['serial_number'], 'category' => ucfirst($row['machine_type'] ?: 'Machine'),
            'manufacturer' => $row['manufacturer'], 'model' => $row['model'],
            'cpu' => $row['cpu'], 'ram_mb' => $row['ram_mb'], 'os_name' => $row['os_name'],
            'employee_id' => $row['employee_id'], 'status' => $row['status'],
            'lifecycle_status' => $row['lifecycle_status'],
        ];
    }
    $stmt = $pdo->prepare('SELECT * FROM it_assets WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return null;
    return [
        'scope' => 'it_asset', 'id' => $row['id'],
        'name' => $row['asset_tag'] ?: $row['serial_number'] ?: ('Asset #' . $row['id']),
        'asset_tag' => $row['asset_tag'], 'serial_number' => $row['serial_number'],
        'category' => $row['asset_type'], 'manufacturer' => $row['manufacturer'], 'model' => $row['model'],
        'cpu' => null, 'ram_mb' => null, 'os_name' => null,
        'employee_id' => $row['employee_id'], 'status' => $row['status'],
        'lifecycle_status' => $row['lifecycle_status'],
    ];
}

/** All machines + IT assets currently assigned to one employee — used by turnover_offboarding. */
function get_employee_assets(int $employeeId): array {
    $pdo = db();
    $out = [];
    $stmt = $pdo->prepare("SELECT id FROM machines WHERE employee_id = ?");
    $stmt->execute([$employeeId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $out[] = get_lifecycle_asset('machine', (int)$id);
    }
    $stmt = $pdo->prepare("SELECT id FROM it_assets WHERE employee_id = ?");
    $stmt->execute([$employeeId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $out[] = get_lifecycle_asset('it_asset', (int)$id);
    }
    return $out;
}

function set_asset_lifecycle_status(string $scope, int $id, string $status): void {
    $table = $scope === 'machine' ? 'machines' : 'it_assets';
    db()->prepare("UPDATE $table SET lifecycle_status = ? WHERE id = ?")->execute([$status, $id]);
}

function set_asset_employee(string $scope, int $id, ?int $employeeId): void {
    $table = $scope === 'machine' ? 'machines' : 'it_assets';
    db()->prepare("UPDATE $table SET employee_id = ? WHERE id = ?")->execute([$employeeId, $id]);
}

/** Writes to the existing per-asset change log (change_log for machines, asset_change_log for it_assets). */
function log_lifecycle_change(string $scope, int $id, string $field, $old, $new, int $changedBy): void {
    if ($scope === 'machine') {
        log_change($id, null, 'assignment', 'modified', $field, $old, $new, $changedBy);
    } else {
        log_asset_change($id, 'modified', $field, $old, $new, 'manual', $changedBy);
    }
}

/**
 * Creates one lifecycle event of any type, applies the resulting asset
 * status/assignment side effects, and returns the event's id and document
 * number (the caller renders and stores the PDF separately — see
 * includes/lifecycle_pdf.php — since PDF rendering doesn't need the DB
 * connection this function uses).
 */
function create_lifecycle_event(array $data, int $userId): array {
    $eventType = $data['event_type'] ?? '';
    $validTypes = ['allocation', 'transfer', 'return', 'turnover_offboarding', 'turnover_single', 'pullout', 'disposal'];
    if (!in_array($eventType, $validTypes, true)) {
        throw new InvalidArgumentException('Please choose a valid document type.');
    }

    $scope = $data['asset_scope'] ?? null;
    $assetId = isset($data['asset_id']) && $data['asset_id'] !== '' ? (int)$data['asset_id'] : null;

    // Validate BEFORE opening a transaction, so a bad submission never
    // writes a half-formed event row (this is what let a NULL-asset
    // allocation slip through and then crash PDF rendering afterward).
    $needsAsset = $eventType !== 'turnover_offboarding';
    if ($needsAsset && (!$scope || !$assetId)) {
        throw new InvalidArgumentException('Please select an asset for this document type.');
    }
    if ($needsAsset && !get_lifecycle_asset($scope, $assetId)) {
        throw new InvalidArgumentException('The selected asset could not be found — it may have been removed.');
    }
    if ($eventType === 'allocation' && empty($data['to_employee_id'])) {
        throw new InvalidArgumentException('Please select the employee this asset is being assigned to.');
    }
    if (in_array($eventType, ['transfer', 'return', 'turnover_single', 'turnover_offboarding', 'pullout'], true) && empty($data['from_employee_id'])) {
        throw new InvalidArgumentException('Please select the employee this document concerns.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $docNumber = next_document_number($eventType);

        $stmt = $pdo->prepare(
            'INSERT INTO asset_lifecycle_events
             (document_number, event_type, asset_scope, asset_id, from_employee_id, to_employee_id,
              from_location, to_location, event_date, condition_rating, accessories, notes,
              pullout_valid_from, pullout_valid_to, disposal_reason, salvage_value,
              releasing_officer, approving_officer, security_officer, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $docNumber, $eventType, $scope, $assetId,
            ($data['from_employee_id'] ?? '') ?: null, ($data['to_employee_id'] ?? '') ?: null,
            ($data['from_location'] ?? '') ?: null, ($data['to_location'] ?? '') ?: null,
            ($data['event_date'] ?? '') ?: date('Y-m-d'),
            ($data['condition_rating'] ?? '') ?: null, ($data['accessories'] ?? '') ?: null, ($data['notes'] ?? '') ?: null,
            ($data['pullout_valid_from'] ?? '') ?: null, ($data['pullout_valid_to'] ?? '') ?: null,
            ($data['disposal_reason'] ?? '') ?: null, (($data['salvage_value'] ?? '') !== '') ? $data['salvage_value'] : null,
            ($data['releasing_officer'] ?? '') ?: null, ($data['approving_officer'] ?? '') ?: null, ($data['security_officer'] ?? '') ?: null,
            $userId,
        ]);
        $eventId = (int)$pdo->lastInsertId();

        // ---- Side effects per document type ----
        if ($eventType === 'allocation' && $scope && $assetId) {
            $asset = get_lifecycle_asset($scope, $assetId);
            set_asset_lifecycle_status($scope, $assetId, 'ASSIGNED');
            set_asset_employee($scope, $assetId, (int)($data['to_employee_id'] ?? 0));
            log_lifecycle_change($scope, $assetId, 'employee_id', $asset['employee_id'] ? employee_name((int)$asset['employee_id']) : null, employee_name((int)($data['to_employee_id'] ?? 0)), $userId);
        } elseif ($eventType === 'transfer' && $scope && $assetId) {
            $asset = get_lifecycle_asset($scope, $assetId);
            set_asset_lifecycle_status($scope, $assetId, 'TRANSFERRED');
            set_asset_employee($scope, $assetId, !empty($data['to_employee_id']) ? (int)$data['to_employee_id'] : null);
            log_lifecycle_change($scope, $assetId, 'employee_id', $asset['employee_id'] ? employee_name((int)$asset['employee_id']) : null, !empty($data['to_employee_id']) ? employee_name((int)$data['to_employee_id']) : null, $userId);
        } elseif ($eventType === 'return' && $scope && $assetId) {
            set_asset_lifecycle_status($scope, $assetId, 'RETURNED');
            set_asset_employee($scope, $assetId, null);
        } elseif ($eventType === 'pullout' && $scope && $assetId) {
            set_asset_lifecycle_status($scope, $assetId, 'PULLOUT_APPROVED');
        } elseif ($eventType === 'disposal' && $scope && $assetId) {
            set_asset_lifecycle_status($scope, $assetId, 'DISPOSED');
            if ($scope === 'it_asset') {
                $pdo->prepare("UPDATE it_assets SET status = 'disposed' WHERE id = ?")->execute([$assetId]);
            } else {
                $pdo->prepare("UPDATE machines SET status = 'retired' WHERE id = ?")->execute([$assetId]);
            }
        } elseif ($eventType === 'turnover_single' && $scope && $assetId) {
            set_asset_lifecycle_status($scope, $assetId, 'RETURNED');
        } elseif ($eventType === 'turnover_offboarding') {
            $employeeId = (int)($data['from_employee_id'] ?? 0);
            $assets = get_employee_assets($employeeId);
            $itemStmt = $pdo->prepare(
                'INSERT INTO asset_lifecycle_event_items (event_id, asset_scope, asset_id, item_condition) VALUES (?, ?, ?, ?)'
            );
            foreach ($assets as $asset) {
                $itemStmt->execute([$eventId, $asset['scope'], $asset['id'], ($data['condition_rating'] ?? '') ?: null]);
                set_asset_lifecycle_status($asset['scope'], $asset['id'], 'RETURNED');
                set_asset_employee($asset['scope'], $asset['id'], null);
            }
        }

        $pdo->commit();
        return ['event_id' => $eventId, 'document_number' => $docNumber];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function get_lifecycle_event(int $id): ?array {
    $stmt = db()->prepare('SELECT * FROM asset_lifecycle_events WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function get_lifecycle_event_items(int $eventId): array {
    $stmt = db()->prepare('SELECT * FROM asset_lifecycle_event_items WHERE event_id = ?');
    $stmt->execute([$eventId]);
    return $stmt->fetchAll();
}

function save_lifecycle_pdf_path(int $eventId, string $path): void {
    db()->prepare('UPDATE asset_lifecycle_events SET pdf_path = ? WHERE id = ?')->execute([$path, $eventId]);
}
