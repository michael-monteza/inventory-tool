<?php
/**
 * Parses a raw DxDiag.txt export (the text file produced by Windows'
 * built-in "dxdiag /t output.txt" or the DxDiag GUI's "Save All
 * Information") into the payload shape ingest_scan() expects.
 *
 * IMPORTANT — what DxDiag.txt does NOT contain, on purpose left out here
 * rather than guessed at:
 *   - No installed-software list, no patch/hotfix list
 *   - No disk capacities, no network adapter/IP info
 *   - No BIOS serial number
 *   - DxDiag's own "Machine Id" line is a Windows *telemetry* ID
 *     (HKLM\SOFTWARE\Microsoft\SQMClient\MachineId), NOT the SMBIOS
 *     hardware UUID the PowerShell agent reports as machine_guid. The two
 *     are different namespaces, so this parser does not populate
 *     machine_guid or serial_number at all — mixing a DxDiag upload and a
 *     PowerShell-agent upload for the same PC will match on HOSTNAME only.
 *     Keep hostnames stable if you plan to use both sources for one fleet.
 *
 * Because of the above, the returned array only ever contains the
 * 'system' and 'displays' keys. ingest_scan() only diffs/replaces a
 * category when its key is present in the payload, so uploading a
 * DxDiag.txt file will never wipe out software/patch/disk/network data
 * that a previous PowerShell scan recorded for the same machine.
 */

function looks_like_dxdiag(string $raw): bool {
    return (bool)preg_match('/^\s*------------------\s*\R\s*System Information\s*\R\s*------------------/mi', $raw)
        || str_contains($raw, 'DxDiag Version');
}

function parse_dxdiag(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);

    $sysBlock = extract_section($raw, 'System Information');
    $sys = parse_key_value_block($sysBlock);

    $system = [
        'hostname'      => $sys['Machine name'] ?? null,
        'manufacturer'  => $sys['System Manufacturer'] ?? null,
        'model'         => $sys['System Model'] ?? null,
        'bios_version'  => $sys['BIOS'] ?? null,
    ];

    if (!empty($sys['Operating System'])) {
        $osStr = $sys['Operating System'];
        if (preg_match('/^(.*?)\s*\(([\d.]+),\s*Build\s*(\d+)\)/i', $osStr, $m)) {
            $system['os_name']    = trim($m[1]);
            $system['os_version'] = trim($m[2]);
            $system['os_build']   = trim($m[3]);
        } else {
            $system['os_name'] = trim($osStr);
        }
    }

    if (!empty($sys['Processor'])) {
        $cpuStr = $sys['Processor'];
        if (preg_match('/^(.*?)\s*\((\d+)\s*CPUs\)/i', $cpuStr, $m)) {
            $system['cpu']       = trim(preg_replace('/\s{2,}/', ' ', $m[1]));
            $system['cpu_cores'] = (int)$m[2]; // logical processors as reported by DxDiag, not physical cores
        } else {
            $system['cpu'] = trim($cpuStr);
        }
    }

    if (!empty($sys['Memory']) && preg_match('/(\d+)\s*MB/i', $sys['Memory'], $m)) {
        $system['ram_mb'] = (int)$m[1];
    }

    if (!empty($sys['Time of this report'])) {
        $ts = strtotime($sys['Time of this report']);
        if ($ts) $system['scan_time'] = date('c', $ts);
    }

    // Laptop/desktop guess from the model string — best-effort only, never
    // overwrites machine_type when we can't tell (null is skipped by the diff layer).
    $modelStr = ($sys['System Model'] ?? '') . ' ' . ($sys['System Manufacturer'] ?? '');
    if (preg_match('/laptop|notebook|ultrabook/i', $modelStr)) {
        $system['machine_type'] = 'laptop';
    } elseif (preg_match('/desktop|tower|sff/i', $modelStr)) {
        $system['machine_type'] = 'desktop';
    }

    // Drop null entries so diff_system_fields() correctly treats missing
    // fields as "not reported" rather than "clear this field".
    $system = array_filter($system, fn($v) => $v !== null && $v !== '');

    // ---- Display Devices ---------------------------------------------
    $displayBlock = extract_section($raw, 'Display Devices');
    $displays = [];
    if ($displayBlock !== '') {
        // Individual adapter/monitor entries are separated by a blank line.
        $chunks = preg_split('/\n\s*\n/', trim($displayBlock));
        foreach ($chunks as $chunk) {
            if (!preg_match('/Card name:\s*(.*)/i', $chunk, $m)) continue;
            $kv = parse_key_value_block($chunk);
            $memMb = null;
            if (!empty($kv['Display Memory']) && preg_match('/(\d+)\s*MB/i', $kv['Display Memory'], $mm)) {
                $memMb = (int)$mm[1];
            }
            $displays[] = [
                'adapter_name'   => $kv['Card name'] ?? null,
                'manufacturer'   => $kv['Manufacturer'] ?? null,
                'driver_version' => $kv['Driver Version'] ?? null,
                'memory_mb'      => $memMb,
                'monitor_name'   => $kv['Monitor Name'] ?? null,
                'monitor_model'  => $kv['Monitor Model'] ?? null,
                'current_mode'   => $kv['Current Mode'] ?? null,
            ];
        }
    }

    $payload = ['system' => $system];
    if ($displays) $payload['displays'] = $displays;

    return $payload;
}

/** Grab the text between a "----\n<title>\n----" header and the next such header. */
function extract_section(string $raw, string $title): string {
    $pattern = '/-{5,}\s*\R\s*' . preg_quote($title, '/') . '\s*\R\s*-{5,}\s*\R(.*?)(?=\R-{5,}\s*\R.*?\R-{5,}|\z)/is';
    if (preg_match($pattern, $raw, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Turn a block of "Key: Value" lines into an associative array.
 * FIRST match per key wins — a Display Devices chunk nests "Extension
 * Drivers:" / "Component Drivers:" sub-blocks that reuse key names like
 * "Driver Version", so keeping the first occurrence keeps the primary
 * adapter's own fields instead of a nested sub-driver's placeholder values.
 */
function parse_key_value_block(string $block): array {
    $out = [];
    foreach (explode("\n", $block) as $line) {
        if (preg_match('/^\s*([A-Za-z][A-Za-z0-9 \/\'\.\-]{1,40}?):\s(.*)$/', $line, $m)) {
            $key = trim($m[1]);
            $val = trim($m[2]);
            if ($val !== '' && !isset($out[$key])) $out[$key] = $val;
        }
    }
    return $out;
}
