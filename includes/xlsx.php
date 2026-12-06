<?php
/**
 * Minimal, dependency-free .xlsx reader and writer.
 *
 * An .xlsx file is just a zip of XML parts. Rather than pulling in a full
 * library (PhpSpreadsheet) via Composer — which this project deliberately
 * avoids needing — this handles exactly the two things the asset import
 * feature needs: write a simple one-sheet template, and read back a simple
 * one-sheet workbook of plain text/number cells. It does not attempt to
 * handle formulas, styles, merged cells, multiple sheets, or rich text runs
 * beyond the basics — if someone hands it a wildly complex workbook, prefer
 * asking them to save a plain version rather than expanding this reader.
 */

function xlsx_col_letter(int $index0): string {
    $index = $index0 + 1;
    $letter = '';
    while ($index > 0) {
        $mod = ($index - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $index = intdiv($index - $mod, 26);
    }
    return $letter;
}

function xlsx_col_index(string $letters): int {
    $letters = strtoupper($letters);
    $index = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64);
    }
    return $index - 1;
}

/**
 * Writes a single-sheet .xlsx with a header row and optional sample rows.
 * All values are written as inline strings (no shared-string table, no
 * numeric typing) — simplest possible valid file, which is all a
 * fill-in-the-blanks template needs.
 */
function write_simple_xlsx(string $path, string $sheetName, array $headers, array $rows = []): bool {
    if (!class_exists('ZipArchive')) return false;

    $esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');

    $allRows = array_merge([$headers], $rows);
    $sheetXmlRows = '';
    foreach ($allRows as $rowIdx => $rowValues) {
        $rowNum = $rowIdx + 1;
        $cells = '';
        foreach (array_values($rowValues) as $colIdx => $value) {
            $ref = xlsx_col_letter($colIdx) . $rowNum;
            $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $esc($value) . '</t></is></c>';
        }
        $sheetXmlRows .= '<row r="' . $rowNum . '">' . $cells . '</row>';
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>';

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>' . $sheetXmlRows . '</sheetData>'
        . '</worksheet>';

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return false;
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $zip->close();
    return true;
}

/**
 * Reads the first worksheet of an .xlsx into a list of rows, each row a
 * 0-indexed array of string cell values, padded so every row has the same
 * length as the widest row encountered. Row/column order follows the
 * spreadsheet's own cell references, so sparse/blank cells come back as ''
 * rather than shifting later columns left.
 */
function read_xlsx_first_sheet(string $path): array {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is not available, so .xlsx files cannot be read. Save the file as .csv instead, or enable php_zip.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Could not open the uploaded file as a .xlsx (zip) archive.');
    }

    $sharedStrings = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $sx = @simplexml_load_string($sharedXml);
        if ($sx !== false) {
            foreach ($sx->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } else {
                    $text = '';
                    foreach ($si->r as $run) {
                        $text .= (string)$run->t;
                    }
                    $sharedStrings[] = $text;
                }
            }
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        // Fall back to whatever the first worksheet part is actually named.
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) {
                $sheetXml = $zip->getFromName($name);
                break;
            }
        }
    }
    $zip->close();

    if ($sheetXml === false) {
        throw new RuntimeException('Could not find a worksheet inside this .xlsx file.');
    }

    $xml = @simplexml_load_string($sheetXml);
    if ($xml === false || !isset($xml->sheetData)) {
        throw new RuntimeException('Could not parse the worksheet XML inside this .xlsx file.');
    }

    $rows = [];
    $maxCols = 0;
    foreach ($xml->sheetData->row as $row) {
        $rowValues = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            if (!preg_match('/^([A-Za-z]+)(\d+)$/', $ref, $m)) continue;
            $colIdx = xlsx_col_index($m[1]);
            $type = (string)$c['t'];

            if ($type === 's') {
                $i = (int)$c->v;
                $value = $sharedStrings[$i] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = isset($c->is->t) ? (string)$c->is->t : '';
            } elseif ($type === 'str' || $type === '') {
                $value = isset($c->v) ? (string)$c->v : '';
            } elseif ($type === 'b') {
                $value = ((string)$c->v === '1') ? 'TRUE' : 'FALSE';
            } else {
                $value = isset($c->v) ? (string)$c->v : '';
            }
            $rowValues[$colIdx] = $value;
        }
        if (!$rowValues) continue; // fully blank row
        $rowMax = max(array_keys($rowValues));
        $maxCols = max($maxCols, $rowMax + 1);
        $rows[] = $rowValues;
    }

    // Pad every row to the same width so callers can safely index by column.
    $out = [];
    foreach ($rows as $rowValues) {
        $padded = [];
        for ($i = 0; $i < $maxCols; $i++) {
            $padded[] = $rowValues[$i] ?? '';
        }
        $out[] = $padded;
    }
    return $out;
}

/** Simple CSV reader, offered as a zero-dependency fallback/alternative to .xlsx. */
function read_csv_rows(string $path): array {
    $rows = [];
    $fh = fopen($path, 'r');
    if ($fh === false) throw new RuntimeException('Could not open the uploaded CSV file.');
    // Strip a UTF-8 BOM if Excel added one when saving as CSV.
    $bom = fread($fh, 3);
    if ($bom !== "\xEF\xBB\xBF") rewind($fh);
    while (($row = fgetcsv($fh)) !== false) {
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}
