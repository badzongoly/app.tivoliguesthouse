<?php
require_once dirname(__DIR__, 2).'/bootstrap/security.php';

$cases = [
    ['Room 01', 'Room 01'],
    ['1,234.50', '1,234.50'],
    ['Guest "A", Room 1', 'Guest "A", Room 1'],
    ['=Label', "'=Label"],
    ["\tName", "'\tName"],
    [" \u{FEFF}@Name", "' \u{FEFF}@Name"],
    ["\u{FF1D}Name", "'\u{FF1D}Name"],
    ['  -Label', "'  -Label"],
    [null, ''],
];
foreach ($cases as [$input, $expected]) {
    $file = fopen('php://memory', 'w+');
    fputcsv($file, [access_csv_text($input), '-15.25'], ',', '"', '');
    rewind($file);
    $actual = fgetcsv($file, 0, ',', '"', '');
    fclose($file);
    if ($actual !== [$expected, '-15.25']) {
        throw new RuntimeException('CSV text or adjacent numeric column changed unexpectedly.');
    }
}
echo "PASS CSV literal text, Unicode prefixes, empty fields, delimiters and signed amounts.\n";
