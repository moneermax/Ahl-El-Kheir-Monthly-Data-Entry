<?php
declare(strict_types=1);

/*
 * End-to-end returning-sponsor tests against a real MariaDB and a running copy
 * of the application. It ERASES all mde_* data, so it refuses any database whose
 * name does not end in "_test".
 *
 *   mysql -e "CREATE DATABASE ahl_el_kheir_monthly_data_test CHARACTER SET utf8mb4"
 *   mysql ahl_el_kheir_monthly_data_test < database/schema.sql
 *   (point config/database.php at that database, then)
 *   php -S 127.0.0.1:8080 -t .
 *   MDE_TEST_BASE_URL=http://127.0.0.1:8080/ php tests/returning-sponsors.integration.php
 *
 * Optional: MDE_TEST_BATCH_PAYLOAD=/path/to/payload.json posts a batch collected
 * by the real browser importer (see tests/whatsapp-batch-dom.test.cjs).
 */

$config = require __DIR__ . '/../config/database.php';
if (!preg_match('/_test$/', (string) $config['database'])) {
    fwrite(STDERR, "Refusing to run: config/database.php must point at a database ending in _test.\n");
    exit(2);
}
$base = rtrim((string) (getenv('MDE_TEST_BASE_URL') ?: 'http://127.0.0.1:8080/'), '/') . '/';
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], (int) ($config['port'] ?? 3306), $config['database']),
    $config['username'], $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$passed = 0;
function check(bool $ok, string $label): void
{
    global $passed;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $passed++;
    echo "ok - $label\n";
}

$cookieJar = tempnam(sys_get_temp_dir(), 'mde');
function http(string $method, string $url, array $post = []): array
{
    global $cookieJar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $cookieJar, CURLOPT_COOKIEFILE => $cookieJar,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $body];
}
function csrf(): string
{
    global $base;
    [, $html] = http('GET', $base . 'index.php?page=entry');
    if (!preg_match('/name="_csrf" value="([0-9a-f]+)"/', $html, $m)) throw new RuntimeException('CSRF token not found');
    return $m[1];
}
function family(string $mother, string $orphan, int $amount, int $services): array
{
    return ['mother_name' => $mother, 'orphans' => [['name' => $orphan, 'amount' => (string) $amount, 'services' => (string) $services]]];
}
function record(string $name, string $file, string $entryDate, array $families, string $returnDate = '', string $mothersCount = ''): array
{
    return ['sponsor_name' => $name, 'file_number' => $file, 'sponsor_type' => '', 'entry_date' => $entryDate,
        'return_date' => $returnDate, 'mothers_count' => $mothersCount, 'entered_by' => 'موظف الاختبار',
        'supervisor_name' => 'مشرف الاختبار', 'notes' => '', 'families' => $families];
}
/** Single-sponsor submission: the normal form fields. */
function postSingle(array $record): string
{
    global $base;
    $post = $record + ['_csrf' => csrf(), 'batch_records' => ''];
    [, $html] = http('POST', $base . 'index.php?page=entry', $post);
    return $html;
}
/** Batch submission, exactly as the WhatsApp importer sends it. */
function postBatch(array $records): string
{
    global $base;
    [, $html] = http('POST', $base . 'index.php?page=entry', ['_csrf' => csrf(), 'batch_records' => json_encode($records, JSON_UNESCAPED_UNICODE)]);
    return $html;
}
function errorText(string $html): string
{
    return preg_match('/<div class="alert alert-danger[^"]*">(.*?)<\/div>/su', $html, $m) ? html_entity_decode(trim(strip_tags($m[1]))) : '';
}
function counts(PDO $pdo): array
{
    $out = [];
    foreach (['mde_sponsors', 'mde_mothers', 'mde_orphans', 'mde_sponsorships', 'mde_monthly_sponsorship_entries', 'mde_sponsor_return_archives', 'mde_sponsor_departures'] as $t) {
        $out[$t] = (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    }
    return $out;
}
function sponsorsNamed(PDO $pdo, string $name): array
{
    $st = $pdo->prepare('SELECT * FROM mde_sponsors WHERE sponsor_name = ? ORDER BY id');
    $st->execute([$name]);
    return $st->fetchAll();
}
function departureChecksum(PDO $pdo): string
{
    return md5(json_encode($pdo->query('SELECT * FROM mde_sponsor_departures ORDER BY id')->fetchAll(), JSON_UNESCAPED_UNICODE));
}

// ---- Reset and seed history --------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['mde_monthly_other_donations', 'mde_monthly_sponsorship_entries', 'mde_sponsorships', 'mde_orphans', 'mde_mothers', 'mde_sponsors', 'mde_sponsor_departures', 'mde_sponsor_return_archives', 'mde_change_log'] as $t) {
    $pdo->exec("TRUNCATE TABLE $t");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$seed = static function (PDO $pdo, string $name, ?string $file, array $episodes): int {
    $pdo->prepare('INSERT INTO mde_sponsors (sponsor_name, file_number, mothers_count) VALUES (?, ?, 1)')->execute([$name, $file]);
    $sid = (int) $pdo->lastInsertId();
    foreach ($episodes as [$mother, $orphan, $start, $end]) {
        $pdo->prepare('INSERT INTO mde_mothers (mother_name) VALUES (?)')->execute([$mother]);
        $mid = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO mde_orphans (mother_id, orphan_name) VALUES (?, ?)')->execute([$mid, $orphan]);
        $oid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO mde_sponsorships (sponsor_id, orphan_id, start_date, end_date, status) VALUES (?, ?, ?, ?, 'ended')")->execute([$sid, $oid, $start, $end]);
    }
    return $sid;
};
$departure = static function (PDO $pdo, string $name, ?string $file, string $date): void {
    $pdo->prepare('INSERT INTO mde_sponsor_departures (sponsor_name_snapshot, file_number_snapshot, departure_date, sponsorship_amount_snapshot) VALUES (?, ?, ?, 10000)')->execute([$name, $file, $date]);
};
// Matched departure with two historical episodes: the earliest start is the original joining date.
$oldAhmed = $seed($pdo, 'أحمد محمد أحمد الناير', '2024', [['أم تاريخية أولى', 'يتيم تاريخي أول', '2024-05-01', '2025-05-31'], ['أم تاريخية ثانية', 'يتيم تاريخي ثان', '2024-03-15', '2025-05-31']]);
$departure($pdo, 'أحمد محمد أحمد الناير', '2024', '2025-06-01');
// Single-sponsor return with history.
$oldSara = $seed($pdo, 'سارة علي حسن', '3001', [['أم سارة القديمة', 'يتيم سارة القديم', '2023-01-10', '2025-01-31']]);
$departure($pdo, 'سارة علي حسن', '3001', '2025-02-01');
// Ambiguous: one departure without file, two historical masters with different files.
$seed($pdo, 'خالد عمر يوسف', '10', [['أم خالد أ', 'يتيم خالد أ', '2022-01-01', '2024-01-01']]);
$seed($pdo, 'خالد عمر يوسف', '11', [['أم خالد ب', 'يتيم خالد ب', '2022-06-01', '2024-01-01']]);
$departure($pdo, 'خالد عمر يوسف', null, '2024-02-01');
// Departure snapshot with no sponsorship history in this system.
$departure($pdo, 'ليلى موسى آدم', '77', '2025-09-01');
// A departure inside the report month, to check the departures report and sheet.
$pdo->prepare('INSERT INTO mde_sponsor_departures (sponsor_name_snapshot, file_number_snapshot, departure_date, last_paid_month, orphan_count_snapshot, sponsorship_amount_snapshot, services_amount_snapshot, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['هالة عثمان بابكر', '1203', '2026-12-04', '2026-11-01', 2, 20000, 4000, 'تأخر السداد']);
$departureBefore = departureChecksum($pdo);
$oldAhmedBefore = $pdo->query("SELECT * FROM mde_sponsors WHERE id = $oldAhmed")->fetch();

// ---- 1. Ordinary new sponsor (single form) ------------------------------------
$html = postSingle(record('كفيل جديد عادي', '500', '2026-12-05', [family('أم عادية', 'يتيم عادي', 8000, 1000)]));
check(errorText($html) === '', '1. ordinary sponsor saves without error: ' . errorText($html));
$ordinary = sponsorsNamed($pdo, 'كفيل جديد عادي');
check(count($ordinary) === 1 && $ordinary[0]['return_date'] === null && $ordinary[0]['original_joining_date'] === null && (int) $ordinary[0]['mothers_count'] === 1, '1. ordinary sponsor has no return metadata');

// ---- 2. One returning sponsor (single form) ------------------------------------
$html = postSingle(record('سارة علي حسن', '3001', '2026-12-18', [family('أم سارة الجديدة', 'يتيم سارة الجديد', 12000, 2000), family('أم سارة الثانية', 'يتيم سارة الثاني', 12000, 2000)], '2026-12-18', '3'));
check(errorText($html) === '', '2. single returning sponsor saves: ' . errorText($html));
$sara = sponsorsNamed($pdo, 'سارة علي حسن');
check(count($sara) === 2 && (int) $sara[1]['id'] !== $oldSara, '2. return creates a new sponsor master, old master kept');
check($sara[1]['original_joining_date'] === '2023-01-10' && $sara[1]['return_date'] === '2026-12-18' && (int) $sara[1]['mothers_count'] === 3, '2. original joining date from history, return date and explicit mothers count stored separately');
check($sara[0]['return_date'] === null && $sara[0]['original_joining_date'] === null, '2. old sponsor master untouched');
$saraEntry = $pdo->query('SELECT report_month, entry_date FROM mde_monthly_sponsorship_entries WHERE sponsor_id = ' . (int) $sara[1]['id'] . ' LIMIT 1')->fetch();
check($saraEntry['entry_date'] === '2026-12-18' && $saraEntry['report_month'] === '2026-12-01', '2. monthly entry dated by the entry/return date, not the joining date');

// ---- 6b. Same return submitted again ---------------------------------------------
$before = counts($pdo);
$html = postSingle(record('سارة علي حسن', '3001', '2026-12-18', [family('أم سارة الجديدة', 'يتيم سارة الجديد', 12000, 2000)], '2026-12-18', '3'));
check(str_contains(errorText($html), 'مسجلة مسبقاً') && counts($pdo) === $before, '6. re-submitting the same return is refused, nothing saved');

// ---- 3/4/5/10/11. Batch: two returns + one ordinary ------------------------------
$batch = getenv('MDE_TEST_BATCH_PAYLOAD') ? json_decode((string) file_get_contents((string) getenv('MDE_TEST_BATCH_PAYLOAD')), true) : null;
if (!$batch) {
    $batch = [
        record('أحمد محمد أحمد الناير', '2024', '2026-12-18', [family('التومه ادم محمد', 'عبدالمنطلب', 10000, 2000)], '2026-12-18', '1'),
        record('محمد عبدالله احمد', '2025', '2026-12-15', [family('فاطمة محمد', 'عمر محمد', 15000, 3000)], '2026-12-15', '2'),
        record('كفيل عادي في الدفعة', '', '2026-12-10', [family('أم الدفعة', 'يتيم الدفعة', 5000, 0)]),
    ];
} else {
    echo "(batch payload collected by the browser importer)\n";
}
$archivesBefore = (int) $pdo->query('SELECT COUNT(*) FROM mde_sponsor_return_archives')->fetchColumn();
$html = postBatch($batch);
check(errorText($html) === '', '3. batch with two returns and one ordinary sponsor saves: ' . errorText($html));
$ahmed = sponsorsNamed($pdo, 'أحمد محمد أحمد الناير');
$mohamed = sponsorsNamed($pdo, 'محمد عبدالله احمد');
$plain = sponsorsNamed($pdo, 'كفيل عادي في الدفعة');
check(count($ahmed) === 2 && $ahmed[1]['return_date'] === '2026-12-18' && count($mohamed) === 1 && $mohamed[0]['return_date'] === $batch[1]['return_date'], '3. each returning sponsor keeps its own return date');
check((int) $ahmed[1]['mothers_count'] === 1 && (int) $mohamed[0]['mothers_count'] === (int) $batch[1]['mothers_count'], '4. each returning sponsor keeps its own mothers count');
check($plain[0]['return_date'] === null && $plain[0]['original_joining_date'] === null, '5. ordinary sponsor in the same batch gets no return metadata');
check($ahmed[1]['original_joining_date'] === '2024-03-15', '10. matching departure: original joining date is the earliest historical start (2024-03-15)');
$archives = $pdo->query('SELECT * FROM mde_sponsor_return_archives ORDER BY id')->fetchAll();
check(count($archives) === $archivesBefore + 1 && $archives[count($archives) - 1]['sponsor_name_snapshot'] === 'محمد عبدالله احمد' && $archives[count($archives) - 1]['original_joining_date'] === null, '11. no departure: one metadata-only archive row, joining date NULL');
check($mohamed[0]['original_joining_date'] === null, '11. unmatched return keeps original joining date NULL');
$mohamedEntry = $pdo->query('SELECT entry_date FROM mde_monthly_sponsorship_entries WHERE sponsor_id = ' . (int) $mohamed[0]['id'])->fetchColumn();
check($mohamedEntry === $batch[1]['entry_date'], '3. second sponsor\'s monthly entry uses its own date');
$batchOps = $pdo->query("SELECT DISTINCT entered_by, supervisor_name FROM mde_monthly_sponsorship_entries WHERE sponsor_id IN (" . (int) $ahmed[1]['id'] . ',' . (int) $mohamed[0]['id'] . ')')->fetchAll();
check(count($batchOps) >= 1 && $batchOps[0]['entered_by'] !== null && $batchOps[0]['supervisor_name'] !== null, '3. batch keeps operator and supervisor');

// ---- 6. Same sponsor pasted twice in one batch -------------------------------------
$before = counts($pdo);
$html = postBatch([
    record('ليلى موسى آدم', '77', '2026-12-20', [family('أم ليلى', 'يتيم ليلى', 9000, 0)], '2026-12-20', '1'),
    record('ليلى موسى آدم', '77', '2026-12-20', [family('أم ليلى', 'يتيم ليلى', 9000, 0)], '2026-12-20', '1'),
]);
check(str_contains(errorText($html), 'مكرر داخل الدفعة') && counts($pdo) === $before, '6. duplicate sponsor inside a batch is refused, nothing saved');

// ---- 7/8/9 + atomicity --------------------------------------------------------------
$valid = record('ليلى موسى آدم', '77', '2026-12-20', [family('أم ليلى', 'يتيم ليلى', 9000, 0)], '2026-12-20', '1');
$cases = [
    '7. missing return date' => [record('كفيل بلا تاريخ', '', '2026-12-20', [family('أم أ', 'يتيم أ', 1000, 0)], '', '2'), 'تاريخ رجوع'],
    '8. missing mothers count' => [record('كفيل بلا عدد', '', '2026-12-20', [family('أم ب', 'يتيم ب', 1000, 0)], '2026-12-20', ''), 'عدد الأمهات'],
    '9. invalid return date' => [record('كفيل بتاريخ خاطئ', '', '2026-12-20', [family('أم ج', 'يتيم ج', 1000, 0)], '2026-02-30', '1'), 'تاريخ رجوع'],
];
foreach ($cases as $label => [$bad, $needle]) {
    $before = counts($pdo);
    $html = postBatch([$valid, $bad]);
    check(str_contains(errorText($html), $needle) && counts($pdo) === $before, $label . ': validation error, whole batch rolled back (valid sponsor and its archive row not saved)');
}

// ---- 12. Ambiguous historical identity -------------------------------------------------
$before = counts($pdo);
$html = postSingle(record('خالد عمر يوسف', '', '2026-12-20', [family('أم خالد الجديدة', 'يتيم خالد الجديد', 7000, 0)], '2026-12-20', '1'));
check(str_contains(errorText($html), 'أكثر من سجل تاريخي') && counts($pdo) === $before, '12. ambiguous historical identity stops without saving');

// ---- Departure snapshot without history: saved with unknown joining date ----------------
$html = postSingle($valid);
$laila = sponsorsNamed($pdo, 'ليلى موسى آدم');
check(errorText($html) === '' && count($laila) === 1 && $laila[0]['original_joining_date'] === null && $laila[0]['return_date'] === '2026-12-20', 'departure without history: saved, joining date left NULL (not invented)');

// ---- Later month: ordinary entry goes to the newest return master ------------------------
$html = postSingle(record('سارة علي حسن', '3001', '2027-01-05', [family('أم سارة الجديدة', 'يتيم سارة الجديد', 12000, 2000)]));
$sara = sponsorsNamed($pdo, 'سارة علي حسن');
$janEntry = $pdo->query("SELECT sponsor_id FROM mde_monthly_sponsorship_entries WHERE report_month = '2027-01-01'")->fetchColumn();
check(errorText($html) === '' && count($sara) === 2 && (int) $janEntry === (int) $sara[1]['id'], 'next month: ordinary entry for a returned sponsor uses the return master, no new master');
check((int) $sara[1]['mothers_count'] === 3 && $sara[1]['return_date'] === '2026-12-18', 'next month: explicit mothers count is not recalculated from the form');

// ---- Departure snapshots and old masters never modified ----------------------------------
check(departureChecksum($pdo) === $departureBefore, 'departure snapshots unchanged after every return');
$oldAhmedAfter = $pdo->query("SELECT * FROM mde_sponsors WHERE id = $oldAhmed")->fetch();
check($oldAhmedAfter === $oldAhmedBefore, 'old sponsor master unchanged by the return');

// ---- 13/14. Reports and exports -----------------------------------------------------------
[$status, $report] = http('GET', $base . 'index.php?page=reports-new&month=2026-12');
check($status === 200 && str_contains($report, '<th>ملف</th><th>تاريخ الانضمام</th><th>تاريخ الرجوع</th>'), '13. on-screen report has file, joining date and return date columns');
$plainReport = preg_replace('/\s+/u', ' ', strip_tags(str_replace('</td>', '|</td>', $report)));
check(str_contains($plainReport, 'سارة علي حسن| 3001| 10/01/2023| 18/12/2026| 3|'), '13. on-screen: returning sponsor shows file, original joining date and return date separately');
check(str_contains($plainReport, 'أحمد محمد أحمد الناير| 2024| 15/03/2024| 18/12/2026| 1|'), '13. on-screen: batch return shows its own dates and count');
check(str_contains($plainReport, 'محمد عبدالله احمد| 2025| | ' . date('d/m/Y', strtotime($batch[1]['return_date'])) . '| ' . $batch[1]['mothers_count'] . '|'), '13. on-screen: unmatched return shows an empty joining date, never the return date');
check(str_contains($plainReport, 'كفيل جديد عادي| 500| 05/12/2026| | 1|'), '13. on-screen: ordinary sponsor joining date is its entry date');

[$status, $csv] = http('GET', $base . 'export.php?format=csv&month=2026-12&report=new');
$rows = array_map('str_getcsv', preg_split('/\R/u', trim(substr($csv, 3))));
$byName = [];
foreach ($rows as $row) if (isset($row[1]) && $row[1] !== '' && is_numeric($row[0])) $byName[$row[1]] = $row;
check($status === 200 && $rows[3][2] === 'ملف' && $rows[3][3] === 'تاريخ الانضمام' && $rows[3][4] === 'تاريخ الرجوع' && $rows[3][5] === 'عدد الأمهات', '14. CSV headers');
check(array_slice($byName['سارة علي حسن'], 2, 4) === ['3001', '10/01/2023', '18/12/2026', '3'], '14. CSV: returning sponsor values');
check(array_slice($byName['محمد عبدالله احمد'], 2, 4) === ['2025', '', date('d/m/Y', strtotime($batch[1]['return_date'])), (string) $batch[1]['mothers_count']], '14. CSV: unmatched return values');
check(array_slice($byName['كفيل جديد عادي'], 2, 4) === ['500', '05/12/2026', '', '1'], '14. CSV: ordinary sponsor values');
$totalRow = null;
foreach ($rows as $row) if (($row[7] ?? '') === 'الإجمالي') $totalRow = $row;
$expectedTotal = (int) $pdo->query("SELECT SUM(sponsorship_amount) FROM mde_monthly_sponsorship_entries WHERE report_month = '2026-12-01'")->fetchColumn();
check($totalRow !== null && (int) $totalRow[8] === $expectedTotal, '14. CSV: sponsorship total sits under the sponsorship column (' . $expectedTotal . ')');

[$status, $pdf] = http('GET', $base . 'export.php?format=pdf&month=2026-12&report=new');
check($status === 200 && str_starts_with($pdf, '%PDF'), '14. PDF export renders');

[$status, $xlsx] = http('GET', $base . 'export.php?format=xlsx&month=2026-12&report=new');
$xlsxPath = tempnam(sys_get_temp_dir(), 'mdex') . '.xlsx';
file_put_contents($xlsxPath, $xlsx);
$zip = new ZipArchive();
check($status === 200 && $zip->open($xlsxPath) === true, '14. XLSX export opens');
$sheet = new DOMDocument();
$sheet->loadXML((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
$cells = [];
foreach ($sheet->getElementsByTagName('c') as $c) {
    $cells[$c->getAttribute('r')] = trim($c->textContent);
}
$saraRow = null;
foreach ($cells as $ref => $value) if ($value === 'سارة علي حسن' && preg_match('/^B(\d+)$/', $ref, $m)) $saraRow = $m[1];
$serial = static fn(string $d): string => (string) ((new DateTimeImmutable($d))->diff(new DateTimeImmutable('1899-12-30'))->days);
check($saraRow !== null && ($cells['C' . $saraRow] ?? '') === $serial('2023-01-10') && ($cells['M' . $saraRow] ?? '') === $serial('2026-12-18') && ($cells['N' . $saraRow] ?? '') === '3' && ($cells['O' . $saraRow] ?? '') === '3001', '14. XLSX: joining date in C, return date in M, mothers count in N, file number in O');
check(($cells['M3'] ?? '') === 'تاريخ الرجوع' && ($cells['N3'] ?? '') === 'عدد الأمهات' && ($cells['O3'] ?? '') === 'رقم الملف', '14. XLSX: return headers present, template columns A–L kept');

check(($cells['C1'] ?? '') !== '' && in_array('C1:O1', array_map(static fn($m) => $m->getAttribute('ref'), iterator_to_array($sheet->getElementsByTagName('mergeCell'))), true), '14. XLSX: title band stretched over the return columns');
$departureSheet = new DOMDocument();
$departureSheet->loadXML((string) $zip->getFromName('xl/worksheets/sheet2.xml'));
$depCells = [];
foreach ($departureSheet->getElementsByTagName('c') as $c) $depCells[$c->getAttribute('r')] = trim($c->textContent);
check(($depCells['M3'] ?? '') === '' && ($depCells['M4'] ?? '') === '' && ($depCells['N4'] ?? '') === '' && ($depCells['O3'] ?? '') === '', '14. XLSX: departures sheet has no return-date or mothers-count headers');
check(($depCells['C5'] ?? '') === 'هالة عثمان بابكر' && ($depCells['H5'] ?? '') === '11/2026', '14. XLSX: last paid month shown as MM/YYYY');
[, $depCsv] = http('GET', $base . 'export.php?format=csv&month=2026-12&report=departures');
check(str_contains($depCsv, 'هالة عثمان بابكر') && str_contains($depCsv, ',11/2026,'), '14. CSV departures: last paid month shown as MM/YYYY');
[, $depReport] = http('GET', $base . 'index.php?page=reports-departures&month=2026-12');
check(str_contains($depReport, '<td>11/2026</td>'), '13. on-screen departures report: last paid month shown as MM/YYYY');
[$status, $depPdf] = http('GET', $base . 'export.php?format=pdf&month=2026-12&report=departures');
check($status === 200 && str_starts_with($depPdf, '%PDF'), '14. PDF departures export renders');
[$status, $manage] = http('GET', $base . 'index.php?page=manage&q=' . rawurlencode('سارة علي حسن'));
$spanOk = true;
foreach (explode('<table class="entry-register manage-register">', $manage) as $tableHtml) {
    $remaining = 0;
    foreach (array_slice(explode('<tr class="orphan-row">', $tableHtml), 1) as $rowHtml) {
        $hasMother = preg_match('/<td class="mother-span-cell" rowspan="(\d+)"/', $rowHtml, $span) === 1;
        if ($remaining > 0 && $hasMother) $spanOk = false;
        if ($remaining === 0 && !$hasMother) $spanOk = false;
        $remaining = $hasMother ? (int) $span[1] - 1 : $remaining - 1;
    }
}
check($status === 200 && $spanOk, 'manage: each mother cell spans exactly her own adjacent rows');

echo "\nAll $passed returning-sponsor integration checks passed.\n";
