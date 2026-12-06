<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/xlsx.php';

function employee_import_field_map(): array {
    return [
        'Employee Number'      => 'employee_number',
        'First Name'           => 'first_name',
        'Last Name'            => 'last_name',
        'Email'                => 'email',
        'Department'           => 'department',
        'Position'             => 'position',
        'Site / Location'      => 'site_location',
        'Status (active/inactive/resigned)' => 'status',
    ];
}

function employee_import_header_keywords(): array {
    return [
        'employee_number' => ['employee number', 'emp number', 'employee no', 'number'],
        'first_name'      => ['first name', 'firstname'],
        'last_name'       => ['last name', 'lastname', 'surname'],
        'email'           => ['email'],
        'department'      => ['department', 'dept'],
        'position'        => ['position', 'title', 'role'],
        'site_location'   => ['site', 'location'],
        'status'          => ['status'],
    ];
}

function employee_import_sample_row(): array {
    return ['EMP-1023', 'Juan', 'Dela Cruz', 'juan.delacruz@example.com', 'IT', 'Systems Administrator', 'Head Office - 5th Floor', 'active'];
}

function generate_employee_import_template(string $path): bool {
    $headers = array_keys(employee_import_field_map());
    return write_simple_xlsx($path, 'Employees', $headers, [employee_import_sample_row()]);
}

function map_employee_header_row(array $headerRow): array {
    $keywords = employee_import_header_keywords();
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

function import_employee_rows(array $allRows): array {
    if (count($allRows) < 2) {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => [
            ['row' => 0, 'status' => 'error', 'message' => 'File has no data rows below the header.']
        ]];
    }

    $positionToField = map_employee_header_row($allRows[0]);
    if (!$positionToField || !in_array('first_name', $positionToField, true)) {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => [
            ['row' => 1, 'status' => 'error', 'message' => 'Could not recognize the column headers (at minimum, a First Name column is required). Use the provided template.']
        ]];
    }

    $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rows' => []];

    for ($i = 1; $i < count($allRows); $i++) {
        $rowNum = $i + 1;
        $raw = $allRows[$i];
        if (!array_filter($raw, fn($v) => trim((string)$v) !== '')) continue;

        $data = [];
        foreach ($positionToField as $pos => $field) {
            $data[$field] = trim((string)($raw[$pos] ?? ''));
        }

        $result = ingest_employee_row($data);
        $result['row'] = $rowNum;
        $summary['rows'][] = $result;
        if ($result['status'] === 'created') $summary['created']++;
        elseif ($result['status'] === 'updated') $summary['updated']++;
        else $summary['skipped']++;
    }

    return $summary;
}

function ingest_employee_row(array $data): array {
    $pdo = db();
    $warnings = [];

    $empNumber = $data['employee_number'] ?? '';
    $email = $data['email'] ?? '';
    $firstName = $data['first_name'] ?? '';
    $lastName = $data['last_name'] ?? '';

    if ($firstName === '') {
        return ['status' => 'error', 'message' => 'Skipped: First Name is required.'];
    }
    if ($empNumber === '' && $email === '') {
        return ['status' => 'error', 'message' => 'Skipped: no Employee Number or Email given, so this row can\'t be safely matched on a future re-import.'];
    }

    $existing = null;
    if ($empNumber !== '') {
        $stmt = $pdo->prepare('SELECT * FROM employees WHERE employee_number = ?');
        $stmt->execute([$empNumber]);
        $existing = $stmt->fetch() ?: null;
    }
    if (!$existing && $email !== '') {
        $stmt = $pdo->prepare('SELECT * FROM employees WHERE email = ?');
        $stmt->execute([$email]);
        $existing = $stmt->fetch() ?: null;
    }

    $status = strtolower($data['status'] ?? '');
    $validStatuses = ['active', 'inactive', 'resigned'];
    if ($status !== '' && !in_array($status, $validStatuses, true)) {
        $warnings[] = "Unrecognized status \"{$data['status']}\" ignored (expected one of: " . implode(', ', $validStatuses) . ').';
        $status = '';
    }

    $fields = [
        'employee_number' => $empNumber ?: null,
        'first_name'      => $firstName ?: null,
        'last_name'       => $lastName ?: null,
        'email'           => $email ?: null,
        'department'      => $data['department'] ?: null,
        'position'        => $data['position'] ?: null,
        'site_location'   => $data['site_location'] ?: null,
        'status'          => $status ?: null,
    ];

    if ($existing) {
        $sets = [];
        $params = [];
        foreach ($fields as $field => $newValue) {
            if ($newValue === null) continue;
            $sets[] = "$field = ?";
            $params[] = $newValue;
        }
        if ($sets) {
            $params[] = $existing['id'];
            $pdo->prepare('UPDATE employees SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        }
        return ['status' => 'updated', 'employee_id' => $existing['id'], 'identity' => $firstName . ' ' . $lastName, 'warnings' => $warnings];
    }

    $insertFields = array_filter($fields, fn($v) => $v !== null);
    if (!isset($insertFields['status'])) $insertFields['status'] = 'active';
    $cols = implode(', ', array_keys($insertFields));
    $placeholders = implode(', ', array_fill(0, count($insertFields), '?'));
    $pdo->prepare("INSERT INTO employees ($cols) VALUES ($placeholders)")->execute(array_values($insertFields));
    $employeeId = (int)$pdo->lastInsertId();

    return ['status' => 'created', 'employee_id' => $employeeId, 'identity' => $firstName . ' ' . $lastName, 'warnings' => $warnings];
}
