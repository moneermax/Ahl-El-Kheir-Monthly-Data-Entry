<?php
declare(strict_types=1);

$reportType = $reportType ?? 'new';
if (!in_array($reportType, ['new', 'departures'], true)) $reportType = 'new';
$reportTitle = $reportType === 'new' ? 'تقرير الكفلاء الجدد' : 'تقرير الكفلاء المغادرين';

$monthInput = (string) ($_GET['month'] ?? date('Y-m'));
$monthDate = DateTimeImmutable::createFromFormat('!Y-m', $monthInput);
if (!$monthDate || $monthDate->format('Y-m') !== $monthInput) {
    $monthDate = new DateTimeImmutable('first day of this month');
    $monthInput = $monthDate->format('Y-m');
}
$monthStart = $monthDate->format('Y-m-01');
$monthEnd = $monthDate->modify('last day of this month')->format('Y-m-d');
$monthLabel = $monthDate->format('m/Y');

$newStmt = $pdo->prepare("
 SELECT sp.id AS sponsor_id, sp.sponsor_name, sp.file_number, sp.original_joining_date, sp.return_date, sp.mothers_count, ss.id AS sponsorship_id,
        me.entry_date AS entry_date, mo.id AS mother_id,
        mo.mother_name, o.orphan_name,
        COALESCE(me.sponsorship_amount, 0) AS sponsorship_amount,
        COALESCE(me.services_amount, 0) AS services_amount,
        COALESCE(me.entered_by, '') AS entered_by,
        COALESCE(me.supervisor_name, '') AS supervisor_name,
        COALESCE(me.notes, '') AS notes
 FROM mde_monthly_sponsorship_entries me
 JOIN mde_sponsorships ss ON ss.id = me.sponsorship_id
 JOIN mde_sponsors sp ON sp.id = ss.sponsor_id
 JOIN mde_orphans o ON o.id = ss.orphan_id
 JOIN mde_mothers mo ON mo.id = o.mother_id
 WHERE me.report_month = ?
 ORDER BY me.id ASC
");
$newStmt->execute([$monthStart]);
$newRows = $newStmt->fetchAll();

$donationStmt = $pdo->prepare("
 SELECT d.sponsor_id, d.sponsorship_id, d.donation_type, d.amount
 FROM mde_monthly_other_donations d
 WHERE d.report_month = ?
 ORDER BY d.id
");
$donationStmt->execute([$monthStart]);
$donationsBySponsorship = [];
$legacyDonationsBySponsor = [];
foreach ($donationStmt->fetchAll() as $donation) {
    $sid = (int) ($donation['sponsor_id'] ?? 0);
    $spid = (int) ($donation['sponsorship_id'] ?? 0);
    $label = trim((string) $donation['donation_type']) . ' - ' . number_format((int) $donation['amount']);
    if ($spid > 0) {
        $donationsBySponsorship[$spid][] = $label;
    } elseif ($sid > 0) {
        $legacyDonationsBySponsor[$sid][] = $label;
    }
}

$sponsors = [];
foreach ($newRows as $row) {
    $sponsorId = (int) $row['sponsor_id'];
    $groupKey = $sponsorId . '|' . $row['entry_date'];
    if (!isset($sponsors[$groupKey])) {
        $sponsors[$groupKey] = [
            'sponsor_id' => $sponsorId,
            'sponsor_name' => $row['sponsor_name'],
            'file_number' => $row['file_number'] ?? null,
            'entry_date' => $row['entry_date'],
            'original_joining_date' => $row['original_joining_date'] ?? null,
            'return_date' => $row['return_date'] ?? null,
            'mothers_count' => $row['mothers_count'] ?? null,
            'rows' => [],
        ];
    }
    $row['other_donations'] = implode('، ', $donationsBySponsorship[(int) $row['sponsorship_id']] ?? []);
    $sponsors[$groupKey]['rows'][] = $row;
}
$legacyDonationAttached = [];
foreach ($sponsors as &$sponsor) {
    $sponsorId = (int) $sponsor['sponsor_id'];
    $legacy = $legacyDonationsBySponsor[$sponsorId] ?? [];
    if (!empty($sponsor['rows']) && $legacy && !isset($legacyDonationAttached[$sponsorId])) {
        $sponsor['rows'][0]['other_donations'] = trim(
            $sponsor['rows'][0]['other_donations'] . ($sponsor['rows'][0]['other_donations'] !== '' ? '؛ ' : '') . implode('، ', $legacy)
        );
        $legacyDonationAttached[$sponsorId] = true;
    }
}
unset($sponsor);
$sponsors = array_values($sponsors);
$newSponsorshipTotal = 0;
$newServicesTotal = 0;
foreach ($sponsors as $sponsorGroup) {
    foreach ($sponsorGroup['rows'] as $sponsorRow) {
        $newSponsorshipTotal += (int) $sponsorRow['sponsorship_amount'];
        $newServicesTotal += (int) $sponsorRow['services_amount'];
    }
}

$departureStmt = $pdo->prepare("
 SELECT d.file_number_snapshot, d.sponsor_name_snapshot AS sponsor_name, d.departure_date,
        d.orphan_count_snapshot, d.sponsorship_amount_snapshot,
        d.services_amount_snapshot, d.last_paid_month, d.reason, d.notes
 FROM mde_sponsor_departures d
 WHERE d.departure_date BETWEEN ? AND ?
 ORDER BY d.id ASC
");
$departureStmt->execute([$monthStart, $monthEnd]);
$departures = $departureStmt->fetchAll();
$departureSponsorshipTotal = array_sum(array_map(static fn(array $row): int => (int) $row['sponsorship_amount_snapshot'], $departures));
$departureServicesTotal = array_sum(array_map(static fn(array $row): int => (int) $row['services_amount_snapshot'], $departures));

function mde_report_date(?string $value): string {
    if (!$value) return '';
    $date = DateTimeImmutable::createFromFormat('Y-m-d', substr($value, 0, 10));
    return $date ? $date->format('d/m/Y') : $value;
}
function mde_report_amount(mixed $value): string {
    return number_format((int) $value);
}
?>
<style>
.report-register { direction:rtl; }
.report-register .month-band { background:#f6df78; color:#172b4d; font-weight:700; text-align:center; padding:.65rem; margin-bottom:1rem; }
.report-register table { width:100%; border-collapse:collapse; }
.report-register th { background:#17365d; color:#fff; white-space:nowrap; }
.report-register th,.report-register td { border:1px solid #9aa8b7; padding:.48rem .4rem; vertical-align:middle; }
.report-register td.grouped { background:#eef2f7; font-weight:600; }
.report-register tbody tr:nth-child(even) td:not(.grouped) { background:#f7f9fb; }
.report-register .table-responsive { margin-bottom:2rem; }
@media print { .report-controls,.sidebar,.navbar { display:none!important; } .report-register { font-size:10px; } }
</style>
<header class="app-head report-controls">
 <div>
  <h1 class="app-title"><?= mde_h($reportTitle) ?></h1>
  <p class="app-subtitle"><?= $reportType === 'new' ? 'كل كفيل مسجل في الشهر المختار مع أمهاته وأيتامه ومبالغه.' : 'الكفلاء المغادرون في الشهر المختار كما سُجلوا وقت المغادرة.' ?></p>
 </div>
 <span class="app-chip">المبالغ بالجنيه السوداني</span>
</header>
<div class="report-toolbar report-controls">
 <form method="get">
  <input type="hidden" name="page" value="<?= $reportType === 'new' ? 'reports-new' : 'reports-departures' ?>">
  <label class="toolbar-label" for="reportMonth">الشهر</label>
  <input type="month" id="reportMonth" name="month" class="form-control" value="<?= mde_h($monthInput) ?>">
  <button class="btn btn-success" type="submit">عرض</button>
 </form>
 <div class="report-exports">
  <span class="toolbar-label">تنزيل:</span>
  <a class="btn btn-success" href="export.php?format=xlsx&amp;month=<?= mde_h($monthInput) ?>&amp;report=<?= mde_h($reportType) ?>">Excel</a>
  <a class="btn btn-outline-success" href="export.php?format=xlsx&amp;month=<?= mde_h($monthInput) ?>&amp;report=both">Excel موحّد (التقريرين)</a>
  <a class="btn btn-outline-secondary" href="export.php?format=csv&amp;month=<?= mde_h($monthInput) ?>&amp;report=<?= mde_h($reportType) ?>">CSV</a>
  <a class="btn btn-outline-danger" href="export.php?format=pdf&amp;month=<?= mde_h($monthInput) ?>&amp;report=<?= mde_h($reportType) ?>">PDF</a>
  <button class="btn btn-outline-secondary" type="button" onclick="window.print()">طباعة</button>
 </div>
</div>
<?php if ($reportType === 'new'): $orphanTotal = array_sum(array_map(static fn(array $s): int => count($s['rows']), $sponsors)); ?>
<div class="report-summary report-controls">
 <div class="report-stat"><span>عدد الكفلاء</span><strong><?= count($sponsors) ?></strong></div>
 <div class="report-stat"><span>عدد الأيتام</span><strong><?= $orphanTotal ?></strong></div>
 <div class="report-stat"><span>إجمالي الكفالة</span><strong><?= mde_report_amount($newSponsorshipTotal) ?></strong></div>
 <div class="report-stat"><span>إجمالي الخدمات</span><strong><?= mde_report_amount($newServicesTotal) ?></strong></div>
</div>
<?php else: ?>
<div class="report-summary report-controls">
 <div class="report-stat"><span>عدد المغادرين</span><strong><?= count($departures) ?></strong></div>
 <div class="report-stat"><span>إجمالي الكفالة</span><strong><?= mde_report_amount($departureSponsorshipTotal) ?></strong></div>
 <div class="report-stat"><span>إجمالي الخدمات</span><strong><?= mde_report_amount($departureServicesTotal) ?></strong></div>
</div>
<?php endif; ?>
<div class="report-register">
 <div class="month-band">تقرير شهر <?= mde_h($monthLabel) ?></div>
 <?php if ($reportType === 'new'): ?>
 <h2 class="h5 mb-2">كفلاء جدد <?= mde_h($monthDate->format('Y')) ?></h2>
 <div class="table-responsive">
  <table class="table table-sm align-middle">
   <thead><tr>
    <th>الرقم</th><th>إسم الكفيل</th><th>ملف</th><th>تاريخ الانضمام</th><th>تاريخ الرجوع</th><th>عدد الأمهات</th><th>إسم الأم</th><th>إسم اليتيم</th>
    <th>قيمة الكفالة</th><th>الخدمات</th><th>تبرعات أخرى (نوع التبرع والقيمة)</th><th>بواسطة</th><th>المشرف</th><th>ملاحظات</th>
   </tr></thead>
   <tbody>
   <?php $serial = 0; foreach ($sponsors as $sponsor): $serial++; $rowCount = count($sponsor['rows']); $motherRuns = []; foreach ($sponsor['rows'] as $i => $r) { $mid = (string) $r['mother_id']; $motherRuns[$mid][] = $i; } $printedMothers = []; $sponsorNotes = []; foreach ($sponsor['rows'] as $noteRow) { $candidateNote = trim((string) ($noteRow['notes'] ?? '')); if ($candidateNote !== '') $sponsorNotes[$candidateNote] = true; } $sponsorNote = implode("\n", array_keys($sponsorNotes)); ?>
    <?php foreach ($sponsor['rows'] as $i => $r): ?>
     <tr>
      <?php if ($i === 0): ?>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= $serial ?></td>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= mde_h($sponsor['sponsor_name']) ?></td>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= mde_h((string) ($sponsor['file_number'] ?? '')) ?></td>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= mde_h(mde_report_date($sponsor['return_date'] ? $sponsor['original_joining_date'] : ($sponsor['original_joining_date'] ?: $sponsor['entry_date']))) ?></td>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= mde_h(mde_report_date($sponsor['return_date'])) ?></td>
       <td class="grouped" rowspan="<?= $rowCount ?>"><?= $sponsor['mothers_count'] === null ? '' : (int) $sponsor['mothers_count'] ?></td>
      <?php endif; ?>
      <?php $mid = (string) $r['mother_id']; if (!isset($printedMothers[$mid])): $printedMothers[$mid] = true; ?>
       <td class="grouped" rowspan="<?= count($motherRuns[$mid]) ?>"><?= mde_h($r['mother_name']) ?></td>
      <?php endif; ?>
      <td><?= mde_h($r['orphan_name']) ?></td>
      <td><?= mde_report_amount($r['sponsorship_amount']) ?></td>
      <td><?= mde_report_amount($r['services_amount']) ?></td>
      <td><?= mde_h($r['other_donations']) ?></td>
      <td><?= mde_h($r['entered_by']) ?></td>
      <td><?= mde_h($r['supervisor_name']) ?></td>
      <?php if ($i === 0): ?><td class="grouped" rowspan="<?= $rowCount ?>"><?= mde_h($sponsorNote) ?></td><?php endif; ?>
     </tr>
    <?php endforeach; ?>
   <?php endforeach; ?>
   <?php if (!$sponsors): ?><tr><td colspan="14" class="text-center">لا توجد سجلات كفلاء جدد لهذا الشهر.</td></tr><?php endif; ?>
   </tbody>
   <tfoot><tr class="table-success fw-bold"><th colspan="8" class="text-end">الإجمالي</th><th><?= mde_report_amount($newSponsorshipTotal) ?></th><th><?= mde_report_amount($newServicesTotal) ?></th><th colspan="4"></th></tr></tfoot>
  </table>
 </div>

 <?php else: ?>
 <h2 class="h5 mb-2">كفلاء طلعوا <?= mde_h($monthDate->format('Y')) ?></h2>
 <div class="table-responsive">
  <table class="table table-sm align-middle">
   <thead><tr>
    <th>الرقم</th><th>ملف</th><th>إسم الكفيل</th><th>تاريخ المغادرة</th><th>عدد الأيتام</th>
    <th>قيمة الكفالة</th><th>خدمات</th><th>آخر سداد</th><th>سبب المغادرة</th><th>ملاحظات</th>
   </tr></thead>
   <tbody>
   <?php foreach ($departures as $i => $d): ?>
    <tr>
     <td><?= $i + 1 ?></td><td><?= mde_h($d['file_number_snapshot']) ?></td>
     <td><?= mde_h($d['sponsor_name']) ?></td><td><?= mde_h(mde_report_date($d['departure_date'])) ?></td>
     <td><?= $d['orphan_count_snapshot'] === null ? '' : (int) $d['orphan_count_snapshot'] ?></td>
     <td><?= mde_report_amount($d['sponsorship_amount_snapshot']) ?></td>
     <td><?= $d['services_amount_snapshot'] === null ? '' : mde_report_amount($d['services_amount_snapshot']) ?></td>
     <td><?= mde_h(mde_month_label($d['last_paid_month'])) ?></td><td><?= mde_h($d['reason']) ?></td><td><?= mde_h($d['notes']) ?></td>
    </tr>
   <?php endforeach; ?>
   <?php if (!$departures): ?><tr><td colspan="10" class="text-center">لا توجد مغادرات لهذا الشهر.</td></tr><?php endif; ?>
   </tbody>
   <tfoot><tr class="table-success fw-bold"><th colspan="5" class="text-end">الإجمالي</th><th><?= mde_report_amount($departureSponsorshipTotal) ?></th><th><?= mde_report_amount($departureServicesTotal) ?></th><th colspan="3"></th></tr></tfoot>
  </table>
 </div>
 <?php endif; ?>
</div>
