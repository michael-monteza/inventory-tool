<?php
require_once __DIR__ . '/db.php';

/**
 * =======================================================================
 * SCAN INGESTION
 * Accepts one decoded PowerShell scan payload (see agent/Collect-
 * MachineInventory.ps1 for the exact shape) and:
 *   1. Finds or creates the matching machine record
 *      (match order: machine_guid -> serial_number -> hostname)
 *   2. Diffs system fields, software, patches, disks, network
 *   3. Writes every detected difference to change_log
 *   4. Stores the raw payload in machine_scans for audit
 * Returns the machine_id it wrote to.
 * =======================================================================
 */
function ingest_scan(array $data, string $uploadedFilename, ?int $uploadedByUserId): int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $sys = $data['system'] ?? [];
        $guid   = trim((string)($sys['machine_guid'] ?? ''));
        $serial = trim((string)($sys['serial_number'] ?? ''));
        $hostname = trim((string)($sys['hostname'] ?? 'UNKNOWN-HOST'));

        // The "security" block (TPM/Secure Boot are scalar machine-level
        // facts) folds into $sys so diff_system_fields() handles them
        // alongside the rest of the system snapshot.
        if (array_key_exists('security', $data) && is_array($data['security'])) {
            $sec = $data['security'];
            if (array_key_exists('tpm_present', $sec))         $sys['tpm_present'] = $sec['tpm_present'];
            if (array_key_exists('secure_boot_enabled', $sec)) $sys['secure_boot_enabled'] = $sec['secure_boot_enabled'];
        }

        [$machineId, $matchMethod, $existing] = find_or_create_machine($guid, $serial, $hostname);

        // Normalize scan_time / last_boot_time to MySQL's DATETIME format
        // regardless of what shape the source gave us — the PowerShell agent
        // emits a bare ISO timestamp, DxDiag's parser emits one with a
        // timezone offset, and MySQL's strict mode rejects both of those
        // verbatim ('T' separator and/or a trailing +HH:MM throws a real
        // exception, not a warning).
        $scanTakenAt = null;
        if (!empty($sys['scan_time'])) {
            $ts = strtotime($sys['scan_time']);
            if ($ts !== false) $scanTakenAt = date('Y-m-d H:i:s', $ts);
        }
        if (!empty($sys['last_boot_time'])) {
            $ts = strtotime($sys['last_boot_time']);
            $sys['last_boot_time'] = $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
        }

        // Insert the scan record now so we have a scan_id to attach changes to.
        $scanStmt = $pdo->prepare(
            'INSERT INTO machine_scans (machine_id, uploaded_filename, match_method, scan_taken_at, raw_json, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $scanStmt->execute([
            $machineId,
            $uploadedFilename,
            $matchMethod,
            $scanTakenAt,
            json_encode($data, JSON_UNESCAPED_SLASHES),
            $uploadedByUserId,
        ]);
        $scanId = (int)$pdo->lastInsertId();

        diff_system_fields($machineId, $scanId, $existing, $sys);

        // Only touch a category when the uploaded payload actually reports
        // it. DxDiag.txt uploads, for example, carry no software/patch/disk/
        // network data at all — treating an absent key as "diff against an
        // empty list" would wrongly mark everything as removed.
        if (array_key_exists('software', $data)) diff_software($machineId, $scanId, $data['software']);
        if (array_key_exists('patches', $data))  diff_patches($machineId, $scanId, $data['patches']);

        // The newer agent renamed 'disks' to 'logical_disks'; accept either
        // so old scan files (and the DxDiag parser, which never sets this
        // key at all) keep working unchanged.
        if (array_key_exists('logical_disks', $data)) {
            replace_disks($machineId, $data['logical_disks']);
        } elseif (array_key_exists('disks', $data)) {
            replace_disks($machineId, $data['disks']);
        }

        if (array_key_exists('network', $data))        replace_network($machineId, $data['network']);
        if (array_key_exists('displays', $data))       replace_displays($machineId, $data['displays']);
        if (array_key_exists('battery', $data))         replace_battery($machineId, $data['battery']);
        if (array_key_exists('physical_disks', $data))  diff_physical_disks($machineId, $scanId, $data['physical_disks']);
        if (array_key_exists('local_admins', $data))    diff_local_admins($machineId, $scanId, $data['local_admins']);
        if (array_key_exists('listening_ports', $data)) replace_listening_ports($machineId, $data['listening_ports']);
        if (array_key_exists('services', $data))        replace_services($machineId, $data['services']);

        if (array_key_exists('security', $data) && is_array($data['security'])) {
            $sec = $data['security'];
            if (array_key_exists('antivirus', $sec)) replace_antivirus($machineId, $sec['antivirus']);
            if (array_key_exists('bitlocker', $sec)) replace_bitlocker($machineId, $sec['bitlocker']);
            if (array_key_exists('firewall', $sec))  replace_firewall_profiles($machineId, $sec['firewall']);
        }

        $pdo->prepare('UPDATE machines SET last_scan_at = NOW() WHERE id = ?')->execute([$machineId]);

        $pdo->commit();
        return $machineId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function find_or_create_machine(string $guid, string $serial, string $hostname): array {
    $pdo = db();

    if ($guid !== '') {
        $stmt = $pdo->prepare('SELECT * FROM machines WHERE machine_guid = ?');
        $stmt->execute([$guid]);
        if ($row = $stmt->fetch()) return [$row['id'], 'machine_guid', $row];
    }
    if ($serial !== '') {
        $stmt = $pdo->prepare('SELECT * FROM machines WHERE serial_number = ?');
        $stmt->execute([$serial]);
        if ($row = $stmt->fetch()) return [$row['id'], 'serial_number', $row];
    }
    $stmt = $pdo->prepare('SELECT * FROM machines WHERE hostname = ?');
    $stmt->execute([$hostname]);
    if ($row = $stmt->fetch()) return [$row['id'], 'hostname', $row];

    // No match anywhere -> brand new machine record.
    $ins = $pdo->prepare('INSERT INTO machines (machine_guid, serial_number, hostname) VALUES (?, ?, ?)');
    $ins->execute([$guid ?: null, $serial ?: null, $hostname]);
    return [(int)$pdo->lastInsertId(), 'new', null];
}

/** Compare scalar system fields against the stored machine row and log diffs. */
function diff_system_fields(int $machineId, int $scanId, ?array $existing, array $sys): void {
    $map = [
        'hostname'        => $sys['hostname'] ?? null,
        'serial_number'   => $sys['serial_number'] ?? null,
        'manufacturer'    => $sys['manufacturer'] ?? null,
        'model'           => $sys['model'] ?? null,
        'bios_version'    => $sys['bios_version'] ?? null,
        'os_name'         => $sys['os_name'] ?? null,
        'os_version'      => $sys['os_version'] ?? null,
        'os_build'        => $sys['os_build'] ?? null,
        'cpu'             => $sys['cpu'] ?? null,
        'cpu_cores'       => $sys['cpu_cores'] ?? null,
        'ram_mb'          => $sys['ram_mb'] ?? null,
        'domain'          => $sys['domain'] ?? null,
        'last_logged_user'=> $sys['last_logged_user'] ?? null,
        'machine_type'    => $sys['machine_type'] ?? null,
        'last_boot_time'  => $sys['last_boot_time'] ?? null,
        'uptime_days'     => $sys['uptime_days'] ?? null,
        'pending_reboot'  => array_key_exists('pending_reboot', $sys) ? (int)(bool)$sys['pending_reboot'] : null,
        'tpm_present'         => array_key_exists('tpm_present', $sys) ? (int)(bool)$sys['tpm_present'] : null,
        'secure_boot_enabled' => array_key_exists('secure_boot_enabled', $sys) && $sys['secure_boot_enabled'] !== null ? (int)(bool)$sys['secure_boot_enabled'] : null,
    ];

    // These fields are security posture, not general system facts — file
    // their change_log entries under 'security' so they're easy to filter.
    $securityFields = ['pending_reboot', 'tpm_present', 'secure_boot_enabled'];

    $sets = [];
    $params = [];
    foreach ($map as $field => $newValue) {
        if ($newValue === null) continue; // agent didn't report this field; don't overwrite
        $oldValue = $existing[$field] ?? null;
        if ((string)$oldValue !== (string)$newValue) {
            $category = in_array($field, $securityFields, true) ? 'security' : 'system';
            log_change($machineId, $scanId, $category, $existing ? 'modified' : 'added', $field, $oldValue, $newValue, null);
        }
        $sets[] = "$field = ?";
        $params[] = $newValue;
    }
    if ($sets) {
        $params[] = $machineId;
        db()->prepare('UPDATE machines SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    }
}

/** Diff installed software list; soft-marks removed entries inactive. */
function diff_software(int $machineId, int $scanId, array $incoming): void {
    $pdo = db();
    $current = $pdo->prepare('SELECT id, name, version, is_active FROM machine_software WHERE machine_id = ?');
    $current->execute([$machineId]);
    $existingByKey = [];
    foreach ($current->fetchAll() as $row) {
        $existingByKey[$row['name'] . '|' . $row['version']] = $row;
    }

    $seenKeys = [];
    foreach ($incoming as $item) {
        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') continue;
        $version = trim((string)($item['version'] ?? ''));
        $key = $name . '|' . $version;
        $seenKeys[$key] = true;

        if (isset($existingByKey[$key])) {
            if (!$existingByKey[$key]['is_active']) {
                $pdo->prepare('UPDATE machine_software SET is_active = 1, last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByKey[$key]['id']]);
                log_change($machineId, $scanId, 'software', 'added', $name, null, $version, null);
            } else {
                $pdo->prepare('UPDATE machine_software SET last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByKey[$key]['id']]);
            }
        } else {
            $pdo->prepare(
                'INSERT INTO machine_software (machine_id, name, version, publisher, install_date) VALUES (?, ?, ?, ?, ?)'
            )->execute([$machineId, $name, $version ?: null, $item['publisher'] ?? null, $item['install_date'] ?? null]);
            log_change($machineId, $scanId, 'software', 'added', $name, null, $version, null);
        }
    }

    foreach ($existingByKey as $key => $row) {
        if (!isset($seenKeys[$key]) && $row['is_active']) {
            $pdo->prepare('UPDATE machine_software SET is_active = 0 WHERE id = ?')->execute([$row['id']]);
            log_change($machineId, $scanId, 'software', 'removed', $row['name'], $row['version'], null, null);
        }
    }
}

/** Diff installed patches/hotfixes the same way as software. */
function diff_patches(int $machineId, int $scanId, array $incoming): void {
    $pdo = db();
    $current = $pdo->prepare('SELECT id, hotfix_id, is_active FROM machine_patches WHERE machine_id = ?');
    $current->execute([$machineId]);
    $existingByKb = [];
    foreach ($current->fetchAll() as $row) {
        $existingByKb[$row['hotfix_id']] = $row;
    }

    $seen = [];
    foreach ($incoming as $item) {
        $kb = trim((string)($item['hotfix_id'] ?? ''));
        if ($kb === '') continue;
        $seen[$kb] = true;

        if (isset($existingByKb[$kb])) {
            if (!$existingByKb[$kb]['is_active']) {
                $pdo->prepare('UPDATE machine_patches SET is_active = 1, last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByKb[$kb]['id']]);
                log_change($machineId, $scanId, 'patch', 'added', $kb, null, $item['description'] ?? null, null);
            } else {
                $pdo->prepare('UPDATE machine_patches SET last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByKb[$kb]['id']]);
            }
        } else {
            $pdo->prepare(
                'INSERT INTO machine_patches (machine_id, hotfix_id, description, installed_on) VALUES (?, ?, ?, ?)'
            )->execute([$machineId, $kb, $item['description'] ?? null, $item['installed_on'] ?? null]);
            log_change($machineId, $scanId, 'patch', 'added', $kb, null, $item['description'] ?? null, null);
        }
    }

    foreach ($existingByKb as $kb => $row) {
        if (!isset($seen[$kb]) && $row['is_active']) {
            $pdo->prepare('UPDATE machine_patches SET is_active = 0 WHERE id = ?')->execute([$row['id']]);
            log_change($machineId, $scanId, 'patch', 'removed', $kb, 'installed', null, null);
        }
    }
}

/** Disks/network are point-in-time snapshots: replace wholesale, no per-row diff noise. */
function replace_disks(int $machineId, array $disks): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_disks WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_disks (machine_id, drive_letter, label, total_gb, free_gb, media_type) VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($disks as $d) {
        $ins->execute([$machineId, $d['drive_letter'] ?? null, $d['label'] ?? null, $d['total_gb'] ?? null, $d['free_gb'] ?? null, $d['media_type'] ?? null]);
    }
}

function replace_network(int $machineId, array $adapters): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_network WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_network (machine_id, adapter_name, mac_address, ip_address, dhcp_enabled) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($adapters as $n) {
        $ins->execute([$machineId, $n['adapter_name'] ?? null, $n['mac_address'] ?? null, $n['ip_address'] ?? null, isset($n['dhcp_enabled']) ? (int)$n['dhcp_enabled'] : null]);
    }
}

function replace_displays(int $machineId, array $displays): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_displays WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_displays (machine_id, adapter_name, manufacturer, driver_version, memory_mb, monitor_name, monitor_model, current_mode)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($displays as $d) {
        $ins->execute([
            $machineId,
            $d['adapter_name'] ?? null,
            $d['manufacturer'] ?? null,
            $d['driver_version'] ?? null,
            $d['memory_mb'] ?? null,
            $d['monitor_name'] ?? null,
            $d['monitor_model'] ?? null,
            $d['current_mode'] ?? null,
        ]);
    }
}

/** Single current battery snapshot per machine — delete+insert; absent for desktops. */
function replace_battery(int $machineId, $battery): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_battery WHERE machine_id = ?')->execute([$machineId]);
    if (!is_array($battery) || !$battery) return; // no battery reported (e.g. desktop) — leave cleared
    $pdo->prepare(
        'INSERT INTO machine_battery (machine_id, status, charge_percent, health_pct, design_capacity_mwh, full_capacity_mwh)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $machineId,
        $battery['status'] ?? null,
        $battery['charge_percent'] ?? null,
        $battery['battery_health_pct'] ?? null,
        $battery['design_capacity_mwh'] ?? null,
        $battery['full_capacity_mwh'] ?? null,
    ]);
}

function replace_antivirus(int $machineId, array $products): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_antivirus WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare('INSERT INTO machine_antivirus (machine_id, name, state_code) VALUES (?, ?, ?)');
    foreach ($products as $av) {
        $ins->execute([$machineId, $av['name'] ?? null, $av['state_code'] ?? null]);
    }
}

function replace_bitlocker(int $machineId, array $volumes): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_bitlocker WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_bitlocker (machine_id, mount_point, protection_status, encryption_percent, volume_type) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($volumes as $v) {
        $ins->execute([$machineId, $v['mount_point'] ?? null, $v['protection_status'] ?? null, $v['encryption_percent'] ?? null, $v['volume_type'] ?? null]);
    }
}

function replace_firewall_profiles(int $machineId, array $profiles): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_firewall_profiles WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare('INSERT INTO machine_firewall_profiles (machine_id, profile, enabled) VALUES (?, ?, ?)');
    foreach ($profiles as $p) {
        $ins->execute([$machineId, $p['profile'] ?? null, isset($p['enabled']) ? (int)(bool)$p['enabled'] : null]);
    }
}

function replace_listening_ports(int $machineId, array $ports): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_listening_ports WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_listening_ports (machine_id, protocol, local_address, local_port, process_id, process_name) VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($ports as $p) {
        $ins->execute([$machineId, $p['protocol'] ?? null, $p['local_address'] ?? null, $p['local_port'] ?? null, $p['process_id'] ?? null, $p['process_name'] ?? null]);
    }
}

function replace_services(int $machineId, array $services): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM machine_services WHERE machine_id = ?')->execute([$machineId]);
    $ins = $pdo->prepare(
        'INSERT INTO machine_services (machine_id, name, display_name, state, start_mode, account) VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($services as $s) {
        $ins->execute([$machineId, $s['name'] ?? null, $s['display_name'] ?? null, $s['state'] ?? null, $s['start_mode'] ?? null, $s['account'] ?? null]);
    }
}

/** Diff Local Administrators group membership — a security-relevant event. */
function diff_local_admins(int $machineId, int $scanId, array $incoming): void {
    $pdo = db();
    $current = $pdo->prepare('SELECT id, name, is_active FROM machine_local_admins WHERE machine_id = ?');
    $current->execute([$machineId]);
    $existingByName = [];
    foreach ($current->fetchAll() as $row) {
        $existingByName[$row['name']] = $row;
    }

    $seen = [];
    foreach ($incoming as $item) {
        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') continue;
        $seen[$name] = true;

        if (isset($existingByName[$name])) {
            if (!$existingByName[$name]['is_active']) {
                $pdo->prepare('UPDATE machine_local_admins SET is_active = 1, last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByName[$name]['id']]);
                log_change($machineId, $scanId, 'security', 'added', 'local_admin', null, $name, null);
            } else {
                $pdo->prepare('UPDATE machine_local_admins SET last_seen_at = NOW() WHERE id = ?')
                    ->execute([$existingByName[$name]['id']]);
            }
        } else {
            $pdo->prepare(
                'INSERT INTO machine_local_admins (machine_id, name, object_type, principal) VALUES (?, ?, ?, ?)'
            )->execute([$machineId, $name, $item['object_type'] ?? null, $item['principal'] ?? null]);
            log_change($machineId, $scanId, 'security', 'added', 'local_admin', null, $name, null);
        }
    }

    foreach ($existingByName as $name => $row) {
        if (!isset($seen[$name]) && $row['is_active']) {
            $pdo->prepare('UPDATE machine_local_admins SET is_active = 0 WHERE id = ?')->execute([$row['id']]);
            log_change($machineId, $scanId, 'security', 'removed', 'local_admin', $name, null, null);
        }
    }
}

/** Diff physical disks — logs added/removed disks and health_status changes. */
function diff_physical_disks(int $machineId, int $scanId, array $incoming): void {
    $pdo = db();
    $current = $pdo->prepare('SELECT id, friendly_name, bus_type, health_status, is_active FROM machine_physical_disks WHERE machine_id = ?');
    $current->execute([$machineId]);
    $existingByKey = [];
    foreach ($current->fetchAll() as $row) {
        $existingByKey[$row['friendly_name'] . '|' . $row['bus_type']] = $row;
    }

    $seen = [];
    foreach ($incoming as $item) {
        $name = trim((string)($item['friendly_name'] ?? ''));
        if ($name === '') continue;
        $bus = $item['bus_type'] ?? null;
        $key = $name . '|' . $bus;
        $seen[$key] = true;
        $health = $item['health_status'] ?? null;

        if (isset($existingByKey[$key])) {
            $row = $existingByKey[$key];
            if (!$row['is_active']) {
                log_change($machineId, $scanId, 'security', 'added', 'physical_disk', null, $name, null);
            } elseif ((string)$row['health_status'] !== (string)$health) {
                log_change($machineId, $scanId, 'security', 'modified', $name . ' health', $row['health_status'], $health, null);
            }
            $pdo->prepare(
                'UPDATE machine_physical_disks SET media_type=?, size_gb=?, health_status=?, is_active=1, last_seen_at=NOW() WHERE id=?'
            )->execute([$item['media_type'] ?? null, $item['size_gb'] ?? null, $health, $row['id']]);
        } else {
            $pdo->prepare(
                'INSERT INTO machine_physical_disks (machine_id, friendly_name, media_type, bus_type, size_gb, health_status) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$machineId, $name, $item['media_type'] ?? null, $bus, $item['size_gb'] ?? null, $health]);
            log_change($machineId, $scanId, 'security', 'added', 'physical_disk', null, $name, null);
        }
    }

    foreach ($existingByKey as $key => $row) {
        if (!isset($seen[$key]) && $row['is_active']) {
            $pdo->prepare('UPDATE machine_physical_disks SET is_active = 0 WHERE id = ?')->execute([$row['id']]);
            log_change($machineId, $scanId, 'security', 'removed', 'physical_disk', $row['friendly_name'], null, null);
        }
    }
}

/** Central writer for the change_log / audit trail. */
function log_change(int $machineId, ?int $scanId, string $category, string $changeType, string $field, $old, $new, ?int $changedBy): void {
    db()->prepare(
        'INSERT INTO change_log (machine_id, scan_id, category, change_type, field_name, old_value, new_value, changed_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$machineId, $scanId, $category, $changeType, $field, $old, $new, $changedBy]);
}

/** Manual employee (re)assignment, called from the UI, not from a scan. */
function assign_employee(int $machineId, ?int $employeeId, int $changedByUserId): void {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT employee_id FROM machines WHERE id = ?');
    $stmt->execute([$machineId]);
    $old = $stmt->fetchColumn();
    if ((int)$old === (int)$employeeId) return;

    $pdo->prepare('UPDATE machines SET employee_id = ? WHERE id = ?')->execute([$employeeId, $machineId]);

    $oldName = $old ? employee_name((int)$old) : null;
    $newName = $employeeId ? employee_name((int)$employeeId) : null;
    log_change($machineId, null, 'assignment', 'modified', 'employee_id', $oldName, $newName, $changedByUserId);
}

function employee_name(int $employeeId): ?string {
    $stmt = db()->prepare('SELECT first_name, last_name FROM employees WHERE id = ?');
    $stmt->execute([$employeeId]);
    if ($row = $stmt->fetch()) return $row['first_name'] . ' ' . $row['last_name'];
    return null;
}

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function format_ram(?int $mb): string {
    if (!$mb) return '—';
    return round($mb / 1024, 1) . ' GB';
}
