<?php
require_once __DIR__ . '/pdf_writer.php';
require_once __DIR__ . '/lifecycle_functions.php';

/** The exact palette from the branding spec, converted to 0–1 RGB fractions. */
function lifecycle_colors(): array {
    return [
        'navy'      => [30/255, 41/255, 59/255],   // #1E293B
        'navy_dark' => [15/255, 23/255, 42/255],   // #0F172A
        'blue'      => [37/255, 99/255, 235/255],  // #2563EB
        'gray'      => [248/255, 250/255, 252/255],// #F8FAFC
        'slate'     => [226/255, 232/255, 240/255],// #E2E8F0
        'white'     => [1, 1, 1],
        'black'     => [0, 0, 0],
    ];
}

/** Draws the standard header bar: company name, title, doc control number, revision code. Returns the Y to start content at. */
function draw_lifecycle_header(Pdf $pdf, string $title, string $docNumber, string $revisionCode = 'Rev. 1.0'): float {
    $c = lifecycle_colors();
    $w = $pdf->pageWidth();
    $h = $pdf->pageHeight();

    $pdf->rect(0, $h - 85, $w, 85, $c['navy']);
    $pdf->text(40, $h - 38, 'Service IT+ Inc.', 18, true, $c['white']);
    $pdf->text(40, $h - 58, strtoupper($title), 12, false, [0.75, 0.82, 0.95]);

    $rightX = $w - 210;
    $pdf->text($rightX, $h - 30, 'Document Control No.', 8, false, [0.7, 0.77, 0.92]);
    $pdf->text($rightX, $h - 42, $docNumber, 11, true, $c['white']);
    $pdf->text($rightX, $h - 58, $revisionCode . '  ·  ' . date('M j, Y'), 8, false, [0.7, 0.77, 0.92]);

    return $h - 115;
}

function draw_lifecycle_footer(Pdf $pdf, string $docNumber): void {
    $c = lifecycle_colors();
    $w = $pdf->pageWidth();
    $pdf->line(40, 40, $w - 40, 40, $c['slate'], 0.75);
    $pdf->text(40, 26, 'Service IT+ Inc. — ' . $docNumber . ' — Generated ' . date('Y-m-d H:i'), 7, false, [0.5, 0.5, 0.5]);
}

/** Field/Value info panel using the branding's table styling. Returns Y after the table. */
function draw_info_table(Pdf $pdf, float $x, float $y, float $width, array $pairs, string $heading = ''): float {
    $c = lifecycle_colors();
    if ($heading !== '') {
        $pdf->text($x, $y, strtoupper($heading), 10, true, $c['navy']);
        $y -= 18;
    }
    $rows = [];
    foreach ($pairs as $label => $value) {
        $rows[] = [$label, $value !== null && $value !== '' ? (string)$value : '—'];
    }
    return $pdf->table($x, $y, $width, ['Field' => 0.32, 'Value' => 0.68], $rows, $c['navy'], $c['white'], $c['gray'], 6, 9);
}

/**
 * Draws the signature matrix. $labels is an ordered list of role names,
 * e.g. ['Employee / Custodian', 'IT Releasing Officer', 'HR / Audit Approval Officer'].
 * Two signature blocks per row. Returns the Y after the matrix.
 */
function draw_signature_block(Pdf $pdf, float $y, array $labels): float {
    $c = lifecycle_colors();
    $w = $pdf->pageWidth();
    $marginX = 40;
    $colWidth = ($w - $marginX * 2 - 30) / 2;

    $pdf->text($marginX, $y, 'SIGNATURES', 10, true, $c['navy']);
    $y -= 30;

    $pairs = array_chunk($labels, 2);
    foreach ($pairs as $pair) {
        $lineY = $y;
        $pdf->line($marginX, $lineY, $marginX + $colWidth, $lineY, $c['black'], 0.75);
        $pdf->text($marginX, $lineY - 13, $pair[0], 8, false, $c['black']);
        $pdf->text($marginX, $lineY - 25, 'Date: ______________________', 8, false, [0.4, 0.4, 0.4]);

        if (isset($pair[1])) {
            $x2 = $marginX + $colWidth + 30;
            $pdf->line($x2, $lineY, $x2 + $colWidth, $lineY, $c['black'], 0.75);
            $pdf->text($x2, $lineY - 13, $pair[1], 8, false, $c['black']);
            $pdf->text($x2, $lineY - 25, 'Date: ______________________', 8, false, [0.4, 0.4, 0.4]);
        }
        $y -= 60;
    }
    return $y;
}

/** Renders "Full Name (Employee Number) · Department · Position" or an em-dash if no employee. */
function employee_summary_line(?int $employeeId): string {
    if (!$employeeId) return '—';
    $stmt = db()->prepare('SELECT * FROM employees WHERE id = ?');
    $stmt->execute([$employeeId]);
    $e = $stmt->fetch();
    if (!$e) return '—';
    $parts = [$e['first_name'] . ' ' . $e['last_name']];
    if ($e['employee_number']) $parts[] = $e['employee_number'];
    if ($e['department']) $parts[] = $e['department'];
    return implode(' · ', $parts);
}

function asset_spec_pairs(?array $asset): array {
    if (!$asset) {
        return ['Asset' => 'Asset data unavailable — it may have been removed from inventory since this document was created.'];
    }
    $pairs = [
        'Asset Tag'      => $asset['asset_tag'],
        'Serial Number'  => $asset['serial_number'],
        'Category / Type'=> $asset['category'],
        'Brand'          => $asset['manufacturer'],
        'Model'          => $asset['model'],
    ];
    if ($asset['scope'] === 'machine') {
        $pairs['Processor (CPU)'] = $asset['cpu'];
        $pairs['Memory (RAM)'] = $asset['ram_mb'] ? format_ram($asset['ram_mb']) : null;
        $pairs['Operating System'] = $asset['os_name'];
    }
    return $pairs;
}

/**
 * Main entry point: renders the PDF for an existing lifecycle event, saves
 * it under storage/lifecycle_pdfs/, records the path, and returns it.
 */
function render_lifecycle_pdf(int $eventId): string {
    $event = get_lifecycle_event($eventId);
    if (!$event) throw new RuntimeException('Lifecycle event not found.');

    $pdf = new Pdf('A4');

    switch ($event['event_type']) {
        case 'allocation':      build_allocation_pdf($pdf, $event); break;
        case 'transfer':        build_transfer_pdf($pdf, $event); break;
        case 'return':          build_return_pdf($pdf, $event); break;
        case 'turnover_single': build_turnover_single_pdf($pdf, $event); break;
        case 'turnover_offboarding': build_turnover_offboarding_pdf($pdf, $event); break;
        case 'pullout':          build_pullout_pdf($pdf, $event); break;
        case 'disposal':         build_disposal_pdf($pdf, $event); break;
        default: throw new RuntimeException('Unknown lifecycle event type.');
    }

    $dir = __DIR__ . '/../storage/lifecycle_pdfs';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $path = $dir . '/' . $event['document_number'] . '.pdf';
    $pdf->output($path);
    save_lifecycle_pdf_path($eventId, $path);
    return $path;
}

function build_allocation_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Asset Allocation Form', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $pdf->text(40, $y, 'This document certifies that the asset described below is being ASSIGNED TO the', 9, false, $c['black']);
    $y -= 12;
    $pdf->text(40, $y, 'employee named below, who acknowledges accountability for its care and condition.', 9, false, $c['black']);
    $y -= 22;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Assigned To'   => employee_summary_line((int)$event['to_employee_id']),
        'Movement Date' => $event['event_date'],
        'Location'      => $event['to_location'],
    ], 'Custodian');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset) + ['Physical Condition' => $event['condition_rating']], 'Asset Specification');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, [
        'Included Accessories' => $event['accessories'],
        'Notes'                 => $event['notes'],
    ], 'Accessories & Notes');
    $y -= 20;

    draw_signature_block($pdf, $y, ['Employee / Custodian', 'IT Releasing Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_transfer_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Asset Transfer Form', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $pdf->text(40, $y, 'This document records the reassignment of the asset described below between', 9, false, $c['black']);
    $y -= 12;
    $pdf->text(40, $y, 'employees, departments, and/or physical branch locations.', 9, false, $c['black']);
    $y -= 22;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Transferred From' => employee_summary_line((int)$event['from_employee_id']),
        'From Location'    => $event['from_location'],
        'Transferred To'   => employee_summary_line((int)$event['to_employee_id']),
        'To Location'      => $event['to_location'],
        'Movement Date'    => $event['event_date'],
    ], 'Transfer Details');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset) + ['Physical Condition' => $event['condition_rating']], 'Asset Specification');
    $y -= 20;
    if ($event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, ['Notes' => $event['notes']]);
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['Receiving Employee / Custodian', 'IT Releasing Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_return_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Asset Return Form', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $pdf->text(40, $y, 'This document certifies that the asset described below has been surrendered back to', 9, false, $c['black']);
    $y -= 12;
    $pdf->text(40, $y, 'IT / Inventory control.', 9, false, $c['black']);
    $y -= 22;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Returned By'   => employee_summary_line((int)$event['from_employee_id']),
        'Return Date'   => $event['event_date'],
    ], 'Custodian');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset) + ['Physical Condition' => $event['condition_rating']], 'Asset Specification');
    $y -= 20;
    if ($event['accessories'] || $event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, array_filter([
            'Accessories Returned' => $event['accessories'],
            'Notes' => $event['notes'],
        ]));
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['Employee / Custodian', 'IT Receiving Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_turnover_single_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Turnover Checklist — Single Asset', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Returned By' => employee_summary_line((int)$event['from_employee_id']),
        'Turnover Date' => $event['event_date'],
    ], 'Custodian');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset), 'Asset Specification');
    $y -= 24;

    $pdf->text(40, $y, 'COMPONENT VERIFICATION CHECKLIST', 10, true, $c['navy']);
    $y -= 18;
    $components = ['Main Unit / Chassis', 'Power Adapter / Charger', 'Battery', 'Keyboard', 'Mouse', 'Carrying Case / Bag', 'Dongles / Adapters', 'Cables', 'Other Accessories'];
    $rows = array_map(fn($comp) => [$comp, '[ ] Present    [ ] Missing', $event['condition_rating'] ?: ''], $components);
    $y = $pdf->table($x = 40, $y, $width, ['Component' => 0.4, 'Verification' => 0.35, 'Condition / Remarks' => 0.25], $rows, $c['navy'], $c['white'], $c['gray'], 6, 9);
    $y -= 20;

    if ($event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, ['Inspector Notes' => $event['notes']]);
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['Employee / Custodian', 'IT Inspecting Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_turnover_offboarding_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $items = get_lifecycle_event_items($event['id']);
    $y = draw_lifecycle_header($pdf, 'Turnover Checklist — Employee Offboarding', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Employee'      => employee_summary_line((int)$event['from_employee_id']),
        'Turnover Date' => $event['event_date'],
    ], 'Offboarding Employee');
    $y -= 24;

    $pdf->text(40, $y, 'ASSETS BEING SURRENDERED (' . count($items) . ')', 10, true, $c['navy']);
    $y -= 18;

    $rows = [];
    foreach ($items as $item) {
        $asset = get_lifecycle_asset($item['asset_scope'], (int)$item['asset_id']);
        if (!$asset) continue;
        $rows[] = [
            $asset['asset_tag'] ?: $asset['name'],
            $asset['category'] . ' — ' . $asset['manufacturer'] . ' ' . $asset['model'],
            $asset['serial_number'] ?: '—',
            $item['item_condition'] ?: '—',
        ];
    }
    if (!$rows) $rows[] = ['—', 'No active assets were found assigned to this employee at the time of turnover.', '', ''];
    $y = $pdf->table(40, $y, $width, ['Asset Tag' => 0.15, 'Description' => 0.45, 'Serial No.' => 0.2, 'Condition' => 0.2], $rows, $c['navy'], $c['white'], $c['gray'], 6, 9);
    $y -= 20;

    if ($event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, ['Notes' => $event['notes']]);
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['Employee / Custodian', 'IT Inspecting Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_pullout_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Asset Pull-Out Permit', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $pdf->text(40, $y, 'This permit authorizes the temporary movement of the asset described below off-site', 9, false, $c['black']);
    $y -= 12;
    $pdf->text(40, $y, 'for the validity period stated. Security personnel should verify this permit at the gate.', 9, false, $c['black']);
    $y -= 22;

    $y = draw_info_table($pdf, 40, $y, $width, [
        'Requested By'    => employee_summary_line((int)$event['from_employee_id']),
        'Destination'     => $event['to_location'],
        'Valid From'      => $event['pullout_valid_from'],
        'Valid Until'     => $event['pullout_valid_to'],
    ], 'Pull-Out Details');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset), 'Asset Specification');
    $y -= 20;
    if ($event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, ['Purpose / Notes' => $event['notes']]);
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['Employee / Requestor', 'IT Releasing Officer', 'Security / Gate Clearance Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}

function build_disposal_pdf(Pdf $pdf, array $event): void {
    $c = lifecycle_colors();
    $asset = get_lifecycle_asset($event['asset_scope'], (int)$event['asset_id']);
    $y = draw_lifecycle_header($pdf, 'Asset Disposal & Retirement Form', $event['document_number']);
    $width = $pdf->pageWidth() - 80;

    $pdf->text(40, $y, 'This document authorizes the decommissioning of the asset described below as', 9, false, $c['black']);
    $y -= 12;
    $pdf->text(40, $y, 'damaged, obsolete, or scrap inventory.', 9, false, $c['black']);
    $y -= 22;

    $y = draw_info_table($pdf, 40, $y, $width, asset_spec_pairs($asset) + ['Physical Condition' => $event['condition_rating']], 'Asset Specification');
    $y -= 20;
    $y = draw_info_table($pdf, 40, $y, $width, [
        'Disposal / Retirement Date' => $event['event_date'],
        'Reason for Disposal'         => $event['disposal_reason'],
        'Residual / Salvage Value'    => $event['salvage_value'] !== null ? 'PHP ' . number_format((float)$event['salvage_value'], 2) : null,
        'Last Assigned To'            => employee_summary_line((int)$event['from_employee_id']),
    ], 'Disposal Details');
    $y -= 20;
    if ($event['notes']) {
        $y = draw_info_table($pdf, 40, $y, $width, ['Notes' => $event['notes']]);
        $y -= 20;
    }

    draw_signature_block($pdf, $y, ['IT Releasing Officer', 'HR / Audit Approval Officer']);
    draw_lifecycle_footer($pdf, $event['document_number']);
}
