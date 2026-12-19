<?php
declare(strict_types=1);

$error = '';
require_once __DIR__ . '/../includes/reference_options.php';
require_once __DIR__ . '/../includes/save_entry_record.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        mde_verify_csrf();
        $batchRaw = trim((string) ($_POST['batch_records'] ?? ''));
        if ($batchRaw !== '') {
            $records = json_decode($batchRaw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($records) || count($records) < 2 || count($records) > 30) {
                throw new InvalidArgumentException('قائمة الكفلاء غير صالحة؛ يجب أن تحتوي على سجلين على الأقل.');
            }
        } else {
            $records = [$_POST];
        }
        $seenSponsorNames = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException('بيانات الكفيل رقم ' . ($index + 1) . ' غير صالحة.');
            }
            $name = preg_replace('/\\s+/u', ' ', trim((string) ($record['sponsor_name'] ?? '')));
            if ($name === '') {
                throw new InvalidArgumentException('اسم الكفيل رقم ' . ($index + 1) . ' مطلوب.');
            }
            if (isset($seenSponsorNames[$name])) {
                throw new InvalidArgumentException('اسم الكفيل «' . $name . '» مكرر داخل الدفعة. افصل السجلات المتشابهة وراجعها قبل الحفظ.');
            }
            $seenSponsorNames[$name] = true;
        }
        $pdo->beginTransaction();
        $inserted = 0;
        $skipped = 0;
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException('بيانات الكفيل رقم ' . ($index + 1) . ' غير صالحة.');
            }
            try {
                $result = mde_save_entry_record($pdo, $record);
            } catch (Throwable $recordError) {
                if ($recordError instanceof PDOException) {
                    throw $recordError;
                }
                throw new InvalidArgumentException('الكفيل رقم ' . ($index + 1) . ': ' . $recordError->getMessage(), 0, $recordError);
            }
            $inserted += $result['inserted'];
            $skipped += $result['skipped'];
        }
        $pdo->commit();
        // Track the last sponsor in the successfully processed submission.
        // A fully matching re-entry may insert no monthly rows, so relying only
        // on MAX(monthly_entry.id) would leave the visible "last saved" label stale.
        $lastSubmittedRecord = $records[array_key_last($records)] ?? [];
        $lastSubmittedSponsor = trim((string) ($lastSubmittedRecord['sponsor_name'] ?? ''));
        if ($lastSubmittedSponsor !== '') {
            $_SESSION['mde_last_saved_sponsor_name'] = $lastSubmittedSponsor;
        }
        if ($inserted === 0 && $skipped > 0) {
            mde_flash('info', 'لم تتم إضافة صفوف مالية جديدة: تم التعرف على ' . $skipped . ' تخصيصاً مطابقاً موجوداً بالفعل وتخطيه.');
        } elseif ($skipped > 0) {
            mde_flash('success', 'تم حفظ الدفعة: إضافة ' . $inserted . ' تخصيصات جديدة وتخطي ' . $skipped . ' تخصيصات مطابقة موجودة مسبقاً.');
        } else {
            mde_flash('success', 'تم حفظ ' . count($records) . ' كفلاء و' . $inserted . ' تخصيصات شهرية بنجاح في عملية واحدة.');
        }
        mde_redirect('entry', ['whatsapp_saved' => '1']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception instanceof PDOException ? 'تعذر حفظ البيانات. تحقق من عدم تكرار الإدخال وصحة قاعدة البيانات.' : $exception->getMessage();
    }
}
$lastSavedSponsorName = $pdo->query(
    'SELECT sponsor_name
     FROM mde_sponsors
     ORDER BY id DESC
     LIMIT 1'
)->fetchColumn();
?>

<link rel="stylesheet" href="assets/css/entry.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/entry.css') ?>">
<div class="entry-page">
<header class="entry-head">
 <div>
  <h1 class="entry-title">إدخال كفالة جديدة</h1>
  <p class="entry-subtitle">الصق رسالة واتساب أو أدخل الكفيل يدوياً، راجع البيانات، ثم احفظ.</p>
 </div>
 <div class="entry-head-meta">
  <?php if (is_string($lastSavedSponsorName) && trim($lastSavedSponsorName) !== ''): ?>
  <div class="last-sponsor-chip" role="status" aria-live="polite">
   <span class="last-sponsor-label">آخر كفيل جديد تم تسجيله</span>
   <span class="last-sponsor-name"><?= mde_h($lastSavedSponsorName) ?></span>
  </div>
  <?php endif; ?>
  <span class="currency-chip">المبالغ بالجنيه السوداني</span>
 </div>
</header>
<?php if ($error): ?><div class="alert alert-danger entry-error"><strong>لم يتم الحفظ:</strong> <?= mde_h($error) ?></div><?php endif; ?>
<?php $whatsappImportProfile = 'entry'; require __DIR__ . '/../includes/whatsapp_import.php'; ?>
<section class="batch-banner" id="whatsappBatchEditor" hidden>
 <div><strong>وضع الدفعة</strong> <span>راجع كل كفيل في صفه الخاص؛ يتم حفظ جميع الكفلاء معاً أو لا يُحفظ أي منهم.</span></div>
 <div class="d-flex gap-2"><button type="button" class="btn btn-outline-secondary btn-sm" id="whatsappBatchCancel">العودة للإدخال الفردي</button><button type="submit" class="btn btn-success btn-sm px-3" id="whatsappBatchSave">حفظ جميع الكفلاء معاً</button></div>
</section>
<form method="post" id="entryForm" class="entry-card">
<input type="hidden" name="_csrf" value="<?= mde_h(mde_csrf_token()) ?>">
<input type="hidden" name="batch_records" id="whatsappBatchPayload" value="">
<div id="entryDuplicateWarning" class="alert alert-warning border-warning border-2 py-2 mb-2" role="status" aria-live="polite" hidden></div>
<div class="register-head">
 <h2 class="register-title">سجل الكفالة <span>كفيل ← أم ← يتيم</span></h2>
 <button type="button" class="btn btn-outline-success btn-sm" id="addFamily">+ إضافة أم</button>
</div>

<div class="entry-register-wrap">
<table class="entry-register" id="entryRegister">
 <colgroup><col style="width:2.5%"><col style="width:12.5%"><col style="width:7%"><col style="width:8%"><col style="width:8%"><col style="width:10.5%"><col style="width:12%"><col style="width:6.5%"><col style="width:6.5%"><col style="width:9.5%"><col style="width:8.5%"><col style="width:8.5%"></colgroup>
 <thead>
  <tr>
   <th class="h-sponsor">#</th><th class="h-sponsor">الكفيل</th><th class="h-sponsor">الملف / النوع</th><th class="h-sponsor">تاريخ الانضمام</th><th class="h-sponsor h-return">تاريخ الرجوع / عدد الأمهات <small>للكفيل العائد فقط</small></th>
   <th class="h-mother">الأم</th>
   <th class="h-orphan">اليتيم</th><th class="h-orphan">الكفالة</th><th class="h-orphan">الخدمات</th><th class="h-orphan">تبرعات أخرى (لليتيم)</th>
   <th class="h-sponsor">بواسطة / المشرف</th><th class="h-sponsor">ملاحظات</th>
  </tr>
 </thead>
 <tbody id="families"></tbody>
 <tfoot><tr class="table-success fw-bold"><th colspan="7" class="text-end">الإجمالي</th><th class="text-center" id="entryTotalSponsorship">0</th><th class="text-center" id="entryTotalServices">0</th><th colspan="3"></th></tr></tfoot>
</table>
</div>

<div class="register-foot">
 <button type="button" class="btn btn-link btn-sm" id="addFamilyBottom">+ إضافة أم أخرى</button>
</div>

<div class="totals-bar" id="totalsBar">
 <div class="totals-field"><label class="form-label" for="expectedSponsorship">إجمالي الكفالة الوارد</label><input type="number" min="0" step="1" class="form-control form-control-sm" id="expectedSponsorship" name="expected_sponsorship_total" placeholder="اختياري"></div>
 <div class="totals-field"><label class="form-label" for="expectedServices">إجمالي الخدمات الوارد</label><input type="number" min="0" step="1" class="form-control form-control-sm" id="expectedServices" name="expected_services_total" placeholder="اختياري"></div>
 <div class="totals-actual"><div class="small text-secondary">الموزع حالياً</div><div class="fw-bold">الكفالة: <span id="actualSponsorship">0</span> · الخدمات: <span id="actualServices">0</span></div></div>
 <div class="totals-status" id="amountCheck" aria-live="polite">يمكنك ترك الإجماليين فارغين إذا لم يرد إجمالي مشترك في المصدر.</div>
 <button class="btn btn-success px-4 totals-save" type="submit">حفظ البيانات</button>
</div>
</form>
</div>

<template id="sponsorCellsTemplate">
 <table><tbody><tr>
 <td class="sponsor-span-cell seq-cell"><span class="seq-badge" title="يُحدَّد الرقم التسلسلي في التقرير الشهري">1</span></td>
 <td class="sponsor-span-cell">
  <input class="form-control form-control-sm" name="sponsor_name" id="sponsorName" maxlength="255" placeholder="اسم الكفيل" aria-label="اسم الكفيل" title="إذا كان الاسم مسجلاً لأكثر من كفيل، أدخل رقم الملف لتمييز السجل الصحيح." required>
 </td>
 <td class="sponsor-span-cell">
  <input class="form-control form-control-sm mb-1" name="file_number" id="fileNumber" maxlength="100" placeholder="رقم الملف" aria-label="رقم الملف (إن وجد)">
  <select class="form-select form-select-sm" name="sponsor_type" id="sponsorType" aria-label="نوع الكفيل"><option value="" title="تلقائي للكفيل المسجل">تلقائي</option><option value="individual">فردي</option><option value="tree">🌳 شجرة</option></select>
 </td>
 <td class="sponsor-span-cell"><input type="date" class="form-control form-control-sm date-input" name="entry_date" id="entryDate" aria-label="تاريخ الانضمام" required value="<?= date('Y-m-d') ?>"></td>
 <td class="sponsor-span-cell return-cell" title="اتركهما فارغين للكفيل الجديد. للكفيل العائد أدخل التاريخ والعدد معاً.">
  <label class="cell-field"><span>تاريخ الرجوع</span><input type="date" class="form-control form-control-sm date-input" name="return_date" id="returnDate" value="" aria-label="تاريخ الرجوع"></label>
  <label class="cell-field"><span>عدد الأمهات</span><input type="number" min="1" max="65535" step="1" class="form-control form-control-sm" name="mothers_count" id="mothersCount" value="" placeholder="—" aria-label="عدد الأمهات عند الرجوع"></label>
 </td>
 <td class="sponsor-span-cell">
  <div class="personnel-option-editor" data-personnel-role="operator">
   <?php mde_person_dropdown('enteredBy', 'entered_by', $mdeEnteredByOptions, 'بواسطة', '', true); ?>
   <details class="personnel-add"><summary>+ اسم جديد</summary><div class="input-group input-group-sm mt-1"><input type="text" class="form-control" maxlength="190" placeholder="إضافة اسم موظف" aria-label="اسم موظف جديد" data-personnel-new-input><button type="button" class="btn btn-outline-primary" data-personnel-add>إضافة</button></div></details>
   <div class="small text-muted" data-personnel-status aria-live="polite"></div>
  </div>
  <div class="personnel-option-editor mt-1" data-personnel-role="supervisor">
   <?php mde_person_dropdown('supervisorName', 'supervisor_name', $mdeSupervisorOptions, 'المشرف', '', true); ?>
   <details class="personnel-add"><summary>+ اسم جديد</summary><div class="input-group input-group-sm mt-1"><input type="text" class="form-control" maxlength="190" placeholder="إضافة اسم مشرف" aria-label="اسم مشرف جديد" data-personnel-new-input><button type="button" class="btn btn-outline-primary" data-personnel-add>إضافة</button></div></details>
   <div class="small text-muted" data-personnel-status aria-live="polite"></div>
  </div>
 </td>
 <td class="sponsor-span-cell"><textarea class="form-control form-control-sm notes-input" name="notes" id="entryNotes" rows="3" aria-label="ملاحظات"></textarea></td>
 </tr></tbody></table>
</template>
<template id="motherCellTemplate">
 <table><tbody><tr>
 <td class="mother-span-cell" data-family="">
  <span class="family-title visually-hidden">الأم 1</span>
  <input class="form-control form-control-sm mother-name mb-1" aria-label="اسم الأم" placeholder="اسم الأم" required>
  <div class="mother-actions"><button type="button" class="btn btn-outline-primary btn-sm add-orphan">+ يتيم</button><button type="button" class="btn btn-outline-danger btn-sm remove-family" title="حذف الأم وأيتامها" aria-label="حذف الأم">×</button></div>
 </td>
 </tr></tbody></table>
</template>
<template id="orphanRowTemplate">
 <table><tbody><tr class="orphan-row" data-family="">
  <td class="orphan-cell"><div class="d-flex gap-1"><input class="form-control form-control-sm orphan-name" aria-label="اسم اليتيم" placeholder="اسم اليتيم" required><button type="button" class="btn btn-outline-danger btn-sm remove-orphan" tabindex="-1" aria-label="إزالة اليتيم">×</button></div></td>
  <td><input type="number" min="0" step="1" class="form-control form-control-sm orphan-amount" aria-label="قيمة الكفالة" value="0" required></td>
  <td><input type="number" min="0" step="1" class="form-control form-control-sm orphan-services" aria-label="الخدمات" value="0"></td>
  <td class="orphan-donations-cell"><div class="donations"></div><button type="button" class="btn btn-outline-secondary btn-sm w-100 add-donation">+ تبرع</button></td>
 </tr></tbody></table>
</template>
<template id="donationTemplate">
 <div class="donation-row">
  <input class="form-control form-control-sm donation-type" placeholder="النوع" aria-label="نوع التبرع">
  <input type="number" min="0" step="1" class="form-control form-control-sm donation-amount" placeholder="القيمة" aria-label="قيمة التبرع">
  <button type="button" class="btn btn-outline-danger btn-sm remove-donation" aria-label="حذف التبرع">×</button>
 </div>
</template>
<script src="assets/js/entry-register.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/entry-register.js') ?>" defer></script>
<script src="assets/js/entry-duplicate-warning.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/entry-duplicate-warning.js') ?>" defer></script>
<script src="assets/js/personnel-options.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/personnel-options.js') ?>" defer></script>
