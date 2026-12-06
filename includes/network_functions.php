<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

/**
 * Detects whether a decoded JSON payload is a network-discovery scan
 * (an nmap-style subnet sweep reporting many OTHER devices) rather than a
 * machine's own self-report. Checked by shape: a network scan has a
 * top-level "devices" array and no "system.hostname" (which only a
 * machine's own agent/DxDiag report would have).
 */
function looks_like_network_scan(array $data): bool {
    return isset($data['devices']) && is_array($data['devices']) && empty($data['system']['hostname']);
}

/**
 * A string only counts as a real MAC address if it matches the standard
 * XX:XX:XX:XX:XX:XX shape. Scanners report placeholders like
 * "N/A (Local Host)" or "Unknown" for the scanning machine itself — and
 * critically, that same placeholder can appear for several different IPs
 * in one scan, so it must never be treated as a matching key.
 */
function is_real_mac(?string $mac): bool {
    return $mac !== null && preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', trim($mac)) === 1;
}

/**
 * Ingests one network-discovery scan payload: records the scan run, then
 * for each reported device finds-or-creates a discovered_devices row,
 * diffs its identity fields and open ports, and logs anything that changed.
 * Returns the network_scans.id.
 */
function ingest_network_scan(array $data, string $uploadedFilename, ?int $uploadedByUserId): int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $scanTime = null;
        if (!empty($data['scan_time'])) {
            $ts = strtotime($data['scan_time']);
            if ($ts !== false) $scanTime = date('Y-m-d H:i:s', $ts);
        }

        $subnets = $data['target_subnets'] ?? ($data['target_subnet'] ?? null);
        $subnetsStr = is_array($subnets) ? implode(', ', $subnets) : $subnets;

        $stmt = $pdo->prepare(
            'INSERT INTO network_scans (scanner_host, target_subnets, total_hosts_found, scan_time, raw_json, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['scanner_host'] ?? null,
            $subnetsStr,
            $data['total_hosts_found'] ?? count($data['devices']),
            $scanTime,
            json_encode($data, JSON_UNESCAPED_SLASHES),
            $uploadedByUserId,
        ]);
        $scanId = (int)$pdo->lastInsertId();

        foreach ($data['devices'] as $device) {
            $ip = trim((string)($device['ip_address'] ?? ''));
            if ($ip === '') continue; // an IP is the minimum needed to say anything about a device

            $macRaw = $device['mac_address'] ?? null;
            $mac = is_real_mac($macRaw) ? strtoupper(trim($macRaw)) : null;

            [$deviceId, $existing] = find_or_create_device($mac, $ip);

            diff_device_identity($deviceId, $scanId, $existing, $device);
            diff_device_ports($deviceId, $scanId, $device['open_ports'] ?? []);

            $pdo->prepare('UPDATE discovered_devices SET last_scan_id = ?, last_seen_at = NOW() WHERE id = ?')
                ->execute([$scanId, $deviceId]);
        }

        $pdo->commit();
        return $scanId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Match order: real MAC address first, else IP address. Creates a new row if neither matches. */
function find_or_create_device(?string $mac, string $ip): array {
    $pdo = db();

    if ($mac !== null) {
        $stmt = $pdo->prepare('SELECT * FROM discovered_devices WHERE mac_address = ?');
        $stmt->execute([$mac]);
        if ($row = $stmt->fetch()) return [$row['id'], $row];
    } else {
        $stmt = $pdo->prepare('SELECT * FROM discovered_devices WHERE ip_address = ? AND mac_address IS NULL');
        $stmt->execute([$ip]);
        if ($row = $stmt->fetch()) return [$row['id'], $row];
    }

    $ins = $pdo->prepare('INSERT INTO discovered_devices (mac_address, ip_address) VALUES (?, ?)');
    $ins->execute([$mac, $ip]);
    return [(int)$pdo->lastInsertId(), null];
}

/** Diffs scalar identity fields (IP can drift on DHCP, vendor/hostname/type/status can change). */
function diff_device_identity(int $deviceId, int $scanId, ?array $existing, array $device): void {
    $map = [
        'ip_address'  => trim((string)($device['ip_address'] ?? '')) ?: null,
        'vendor'      => ($device['vendor'] ?? null) !== 'Unknown' ? ($device['vendor'] ?? null) : null,
        'hostname'    => ($device['hostname'] ?? null) !== 'Unknown' ? ($device['hostname'] ?? null) : null,
        'device_type' => $device['device_type'] ?? null,
        'status'      => $device['status'] ?? null,
    ];

    $sets = [];
    $params = [];

    if ($existing === null) {
        // Brand new device: one summary log line, not one per field — a
        // fresh discovery already speaks for itself without a field-by-field
        // breakdown of everything that came with it.
        foreach ($map as $field => $newValue) {
            if ($newValue === null) continue;
            $sets[] = "$field = ?";
            $params[] = $newValue;
        }
        log_network_change($deviceId, $scanId, 'discovery', 'added', 'device', null, $map['hostname'] ?: $map['ip_address']);
    } else {
        foreach ($map as $field => $newValue) {
            if ($newValue === null) continue;
            $oldValue = $existing[$field] ?? null;
            if ((string)$oldValue !== (string)$newValue) {
                $category = $field === 'status' ? 'status' : 'other';
                log_network_change($deviceId, $scanId, $category, $oldValue === null ? 'added' : 'modified', $field, $oldValue, $newValue);
            }
            $sets[] = "$field = ?";
            $params[] = $newValue;
        }
    }

    if ($sets) {
        $params[] = $deviceId;
        db()->prepare('UPDATE discovered_devices SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    }
}

/** Diffs open ports — added/removed ports are logged, mirroring the software/patch diff pattern. */
function diff_device_ports(int $deviceId, int $scanId, array $incoming): void {
    $pdo = db();
    $current = $pdo->prepare('SELECT id, port, protocol, is_active FROM discovered_device_ports WHERE device_id = ?');
    $current->execute([$deviceId]);
    $existingByKey = [];
    foreach ($current->fetchAll() as $row) {
        $existingByKey[$row['port'] . '/' . $row['protocol']] = $row;
    }

    $seen = [];
    foreach ($incoming as $p) {
        $port = $p['port'] ?? null;
        if ($port === null) continue;
        $protocol = $p['protocol'] ?? 'tcp';
        $key = $port . '/' . $protocol;
        $seen[$key] = true;

        if (isset($existingByKey[$key])) {
            if (!$existingByKey[$key]['is_active']) {
                $pdo->prepare('UPDATE discovered_device_ports SET is_active = 1, last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByKey[$key]['id']]);
                log_network_change($deviceId, $scanId, 'port', 'added', "$protocol/$port", null, $p['service'] ?? null);
            } else {
                $pdo->prepare('UPDATE discovered_device_ports SET service = ?, last_seen_at = NOW() WHERE id = ?')
                    ->execute([$p['service'] ?? null, $existingByKey[$key]['id']]);
            }
        } else {
            $pdo->prepare('INSERT INTO discovered_device_ports (device_id, port, protocol, service) VALUES (?, ?, ?, ?)')
                ->execute([$deviceId, $port, $protocol, $p['service'] ?? null]);
            log_network_change($deviceId, $scanId, 'port', 'added', "$protocol/$port", null, $p['service'] ?? null);
        }
    }

    foreach ($existingByKey as $key => $row) {
        if (!isset($seen[$key]) && $row['is_active']) {
            $pdo->prepare('UPDATE discovered_device_ports SET is_active = 0 WHERE id = ?')->execute([$row['id']]);
            log_network_change($deviceId, $scanId, 'port', 'removed', "$row[protocol]/$row[port]", 'open', null);
        }
    }
}

function log_network_change(int $deviceId, ?int $scanId, string $category, string $changeType, string $field, $old, $new): void {
    db()->prepare(
        'INSERT INTO network_change_log (device_id, scan_id, category, change_type, field_name, old_value, new_value)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$deviceId, $scanId, $category, $changeType, $field, $old, $new]);
}

/** Manual employee assignment for a discovered network device. */
function assign_employee_to_device(int $deviceId, ?int $employeeId, int $changedByUserId): void {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT employee_id FROM discovered_devices WHERE id = ?');
    $stmt->execute([$deviceId]);
    $old = $stmt->fetchColumn();
    if ((int)$old === (int)$employeeId) return;

    $pdo->prepare('UPDATE discovered_devices SET employee_id = ? WHERE id = ?')->execute([$employeeId, $deviceId]);

    $oldName = $old ? employee_name((int)$old) : null;
    $newName = $employeeId ? employee_name((int)$employeeId) : null;
    log_network_change($deviceId, null, 'discovery', 'modified', 'employee_id', $oldName, $newName);
}

/** Manual link from a discovered network device to an existing inventoried machine. */
function link_device_to_machine(int $deviceId, ?int $machineId): void {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT linked_machine_id FROM discovered_devices WHERE id = ?');
    $stmt->execute([$deviceId]);
    $old = $stmt->fetchColumn();
    if ((int)$old === (int)$machineId) return;

    $pdo->prepare('UPDATE discovered_devices SET linked_machine_id = ? WHERE id = ?')->execute([$machineId, $deviceId]);

    $oldName = $old ? machine_hostname((int)$old) : null;
    $newName = $machineId ? machine_hostname((int)$machineId) : null;
    log_network_change($deviceId, null, 'other', 'modified', 'linked_machine', $oldName, $newName);
}

function machine_hostname(int $machineId): ?string {
    $stmt = db()->prepare('SELECT hostname FROM machines WHERE id = ?');
    $stmt->execute([$machineId]);
    $v = $stmt->fetchColumn();
    return $v !== false ? $v : null;
}
