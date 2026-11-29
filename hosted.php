<?php
declare(strict_types=1);
const REASONS = ['Appointment', 'Meeting', 'Delivery', 'Service or maintenance', 'Interview', 'Other'];

function identity($raw): array {
    if (!is_string($raw) || strlen($raw) > 16000) throw new InvalidArgumentException('Invalid scan size.');
    $fields = [];
    foreach (preg_split('/[\r\n\x1c-\x1e]+/', $raw) as $line) {
        if (preg_match('/^(?:(?:ANSI .*?)?(?:DL|ID))?(DCS|DAB|DAC|DCT|DAQ)(.+)$/', trim($line), $m)) {
            $fields[$m[1]] = trim($m[2]);
        }
    }
    $first = $fields['DAC'] ?? $fields['DCT'] ?? '';
    $last = $fields['DCS'] ?? $fields['DAB'] ?? '';
    $number = $fields['DAQ'] ?? '';
    if ($first === '' || $last === '' || $number === '') throw new InvalidArgumentException('Name or ID missing. Clear the input and scan again.');
    return ["$first $last", $number];
}

function excel_row(array $cells): string {
    $xml = '<row>';
    foreach ($cells as $text) {
        if (preg_match('/[^\x{9}\x{a}\x{d}\x{20}-\x{d7ff}\x{e000}-\x{fffd}\x{10000}-\x{10ffff}]/u', $text)) throw new InvalidArgumentException('Invalid characters in visit details.');
        // Inline text preserves leading zeros and prevents formulas from running.
        $xml .= '<c t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
    }
    return $xml . '</row>';
}

function init_book(ZipArchive $zip): string {
    $ss = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rels = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $parts = [
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels' => "<Relationships xmlns=\"$pkg\"><Relationship Id=\"rId1\" Type=\"$rels/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
        'xl/workbook.xml' => "<workbook xmlns=\"$ss\" xmlns:r=\"$rels\"><sheets><sheet name=\"Visitors\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>",
        'xl/_rels/workbook.xml.rels' => "<Relationships xmlns=\"$pkg\"><Relationship Id=\"rId1\" Type=\"$rels/worksheet\" Target=\"worksheets/sheet1.xml\"/></Relationships>",
    ];
    foreach ($parts as $path => $xml) if (!$zip->addFromString($path, $xml)) throw new RuntimeException();
    return "<worksheet xmlns=\"$ss\"><cols><col min=\"1\" max=\"5\" width=\"25\" customWidth=\"1\"/><col min=\"6\" max=\"6\" width=\"64\" customWidth=\"1\"/></cols><sheetData>" . excel_row(['Visitor name', 'ID number', 'Scan date', 'Scan time', 'Reason for visit', 'Raw scan (JSON string)']) . '</sheetData></worksheet>';
}

function save_visit(string $dir, string $name, string $number, array $data): void {
    $reason = $data['reason'] ?? '';
    if (!in_array($reason, REASONS, true)) throw new InvalidArgumentException('Select a reason.');
    if ($reason === 'Other') {
        $other = $data['other'] ?? null;
        if (!is_string($other) || !preg_match('/^.{1,200}$/uD', trim($other))) throw new InvalidArgumentException('Enter a reason of up to 200 characters.');
        $reason .= ': ' . trim($other);
    }
    $stamp = $data['scannedAt'] ?? null;
    if (!is_string($stamp) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $stamp)) throw new InvalidArgumentException('Invalid scan time. Rescan the ID.');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $stamp, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d\TH:i:s.v\Z') !== $stamp) throw new InvalidArgumentException('Invalid scan time.');
    $date = $date->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $dump = json_encode($data['raw'], JSON_THROW_ON_ERROR);
    if (strlen($dump) > 32767) throw new InvalidArgumentException('Scan too long for Excel.');
    $row = excel_row([$name, $number, $date->format('Y-m-d'), $date->format('H:i:s'), $reason, $dump]);
    prepare_log($dir, $row);
}

function prepare_log(string $dir, string $row = ''): void {
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException();
    $lock = fopen("$dir/visitors.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
    $tmp = null;
    try {
        $path = "$dir/visitors.xlsx";
        $keyFile = "$dir/staff-key.txt";
        if (!is_file($keyFile)) {
            $tmp = tempnam($dir, 'key-');
            if (!$tmp || dirname($tmp) !== $dir || file_put_contents($tmp, bin2hex(random_bytes(32)) . "\n") !== 65 || !rename($tmp, $keyFile)) throw new RuntimeException();
            $tmp = null;
        }
        if ($row === '' && is_file($path)) return;
        $tmp = tempnam($dir, 'book-');
        if (!$tmp || dirname($tmp) !== $dir) throw new RuntimeException();
        $exists = is_file($path);
        if ($exists && !copy($path, $tmp)) throw new RuntimeException();
        $zip = new ZipArchive();
        if ($zip->open($tmp, $exists ? 0 : ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException();
        $sheet = 'xl/worksheets/sheet1.xml';
        $xml = $exists ? $zip->getFromName($sheet) : init_book($zip);
        $end = '</sheetData></worksheet>';
        if (!$xml || !str_ends_with($xml, $end)) throw new RuntimeException();
        if (!$zip->addFromString($sheet, substr($xml, 0, -strlen($end)) . $row . $end) || !$zip->close() || !rename($tmp, $path)) throw new RuntimeException();
    } finally {
        if ($tmp && file_exists($tmp)) unlink($tmp);
        fclose($lock);
    }
}
