<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/reference_options.php';
require_once __DIR__ . '/../includes/arabic_search.php';

$error = '';
$conflict = null;
$conflictIndex = null;
$duplicateAction = $_POST['duplicate_action'] ?? [];
$oldRows = $_POST['departures'] ?? [];
if (!is_array($oldRows) || !$oldRows) $oldRows = [[]];

$departureSearch = trim((string) ($_GET['departure_search'] ?? ''));
$editDepartureId = filter_var($_GET['edit_departure'] ?? null, FILTER_VALIDATE_INT);
$editDeparture = null;
$existingDepartures = [];
$departureColumns = "id, sponsor_name_snapshot, file_number_snapshot, departure_date,
                     last_paid_month, orphan_count_snapshot, sponsorship_amount_snapshot,
                     services_amount_snapshot, entered_by, supervisor_name, reason, notes";
if ($departureSearch !== '') {
    $normalizedNameSearch = mde_normalize_arabic_search($departureSearch);
    $nameLike = '%' . $normalizedNameSearch . '%';
    $fileLike = '%' . trim($departureSearch) . '%';
    $searchStmt = $pdo->prepare(
        "SELECT {$departureColumns} FROM (
             SELECT {$departureColumns}
             FROM mde_sponsor_departures
             WHERE REPLACE(REPLACE(REPLACE(REPLACE(sponsor_name_snapshot, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ٱ', 'ا') LIKE ?
                OR file_number_snapshot LIKE ?
             ORDER BY id DESC LIMIT 100
         ) recent_departures
         ORDER BY id ASC"
    );
    $searchStmt->execute([$nameLike, $fileLike]);
    $existingDepartures = $searchStmt->fetchAll();
} else {
    $recentStmt = $pdo->query(
        "SELECT {$departureColumns} FROM (
             SELECT {$departureColumns}
             FROM mde_sponsor_departures
             ORDER BY id DESC LIMIT 1
         ) recent_departures
         ORDER BY id ASC"
    );
    $existingDepartures = $recentStmt->fetchAll();
}
if ($editDepartureId !== false && $editDepartureId !== null && $editDepartureId > 0) {
    $editStmt = $pdo->prepare("SELECT {$departureColumns} FROM mde_sponsor_departures WHERE id = ? LIMIT 1");
    $editStmt->execute([$editDepartureId]);
    $editDeparture = $editStmt->fetch() ?: null;
}

function mde_departure_text_length(string $value): int
{
    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? PHP_INT_MAX : $length;
}

function mde_departure_render_card(int $index, array $row, array $enteredOptions, array $supervisorOptions): void
{
    $prefix = 'departures[' . $index . ']';
    $field = static fn(string $key): string => $prefix . '[' . $key . ']';
    $value = static fn(string $key, string $default = ''): string => mde_h($row[$key] ?? $default);
    $select = static function (string $key, array $options) use ($field, $row): void {
        $selected = (string) ($row[$key] ?? '');
        echo '<select class="form-select form-select-sm" name="' . mde_h($field($key)) . '"><option value="">—</option>';
        foreach ($options as $option) {
            $option = (string) $option;
            echo '<option value="' . mde_h($option) . '"' . ($selected === $option ? ' selected' : '') . '>' . mde_h($option) . '</option>';
        }
        echo '</select>';
    };
    ?>
    <tr class="departure-review-row" data-departure-card>
        <td class="departure-row-number"><span class="departure-card-number"><?= $index + 1 ?></span></td>
        <td class="departure-name-cell"><input class="form-control form-control-sm" name="<?= mde_h($field('sponsor_name')) ?>" maxlength="255" value="<?= $value('sponsor_name') ?>" aria-label="اسم الكفيل" placeholder="اسم الكفيل" required></td>
        <td class="departure-file-cell"><input class="form-control form-control-sm" name="<?= mde_h($field('file_number')) ?>" maxlength="100" value="<?= $value('file_number') ?>" aria-label="رقم الملف" placeholder="الملف"></td>
        <td><input type="date" class="form-control form-control-sm" name="<?= mde_h($field('departure_date')) ?>" value="<?= $value('departure_date') ?>" aria-label="تاريخ المغادرة" required></td>
        <td><input type="month" class="form-control form-control-sm" name="<?= mde_h($field('last_paid_month')) ?>" value="<?= $value('last_paid_month') ?>" aria-label="آخر سداد"></td>
        <td><input type="number" min="0" max="65535" step="1" class="form-control form-control-sm numeric-cell" name="<?= mde_h($field('orphan_count')) ?>" value="<?= $value('orphan_count') ?>" aria-label="عدد الأيتام" placeholder="—"></td>
        <td><input type="number" min="0" step="1" class="form-control form-control-sm numeric-cell" name="<?= mde_h($field('sponsorship_amount')) ?>" value="<?= $value('sponsorship_amount') ?>" aria-label="قيمة الكفالة" placeholder="المبلغ" required></td>
        <td><input type="number" min="0" step="1" class="form-control form-control-sm numeric-cell" name="<?= mde_h($field('services_amount')) ?>" value="<?= $value('services_amount') ?>" aria-label="الخدمات" placeholder="—"></td>
        <td><?php $select('entered_by', $enteredOptions); ?></td>
        <td><?php $select('supervisor_name', $supervisorOptions); ?></td>
        <td class="departure-text-cell"><input class="form-control form-control-sm" name="<?= mde_h($field('reason')) ?>" maxlength="500" value="<?= $value('reason') ?>" aria-label="سبب المغادرة" placeholder="سبب المغادرة"></td>
        <td class="departure-text-cell"><input class="form-control form-control-sm" name="<?= mde_h($field('notes')) ?>" value="<?= $value('notes') ?>" aria-label="ملاحظات" placeholder="ملاحظات"></td>
        <td class="departure-action-cell"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-departure aria-label="حذف السجل">×</button></td>
    </tr>
    <?php if (!empty($row['_warnings']) || !empty($row['_raw'])): ?>
        <tr class="departure-source-row" data-departure-source>
            <td colspan="13">
                <?php if (!empty($row['_warnings'])): ?><span class="small text-warning-emphasis"><?= mde_h((string) $row['_warnings']) ?></span><?php endif; ?>
                <?php if (!empty($row['_raw'])): ?><details class="d-inline-block ms-2"><summary class="small">النص الأصلي</summary><pre class="small mb-0"><?= mde_h((string) $row['_raw']) ?></pre></details><?php endif; ?>
            </td>
        </tr>
    <?php endif; ?>
    <?php
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_departure') {
    try {
        mde_verify_csrf();
        $id = filter_var($_POST['departure_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            throw new InvalidArgumentException('معرّف سجل المغادرة غير صحيح.');
        }

        $name = trim((string) ($_POST['sponsor_name'] ?? ''));
        $date = trim((string) ($_POST['departure_date'] ?? ''));
        $lastPaidRaw = trim((string) ($_POST['last_paid_month'] ?? ''));
        $countRaw = trim((string) ($_POST['orphan_count'] ?? ''));
        $amountRaw = $_POST['sponsorship_amount'] ?? null;
        $servicesRaw = trim((string) ($_POST['services_amount'] ?? ''));
        if ($name === '' || mde_departure_text_length($name) > 255) {
            throw new InvalidArgumentException('اسم الكفيل مطلوب وبحد أقصى 255 حرفاً.');
        }
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('أدخل تاريخ مغادرة صحيحاً.');
        }
        $lastPaid = null;
        if ($lastPaidRaw !== '') {
            if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $lastPaidRaw)) {
                throw new InvalidArgumentException('شهر آخر سداد غير صحيح.');
            }
            $lastPaid = $lastPaidRaw . '-01';
        }
        $count = null;
        if ($countRaw !== '') {
            $count = filter_var($countRaw, FILTER_VALIDATE_INT);
            if ($count === false || $count < 0 || $count > 65535) {
                throw new InvalidArgumentException('عدد الأيتام يجب أن يكون بين 0 و65535.');
            }
        }
        $amount = filter_var($amountRaw, FILTER_VALIDATE_INT);
        if ($amount === false || $amount === null || $amount < 0) {
            throw new InvalidArgumentException('مبلغ الكفالة مطلوب ويجب أن يكون غير سالب.');
        }
        $services = 0;
        if ($servicesRaw !== '') {
            $services = filter_var($servicesRaw, FILTER_VALIDATE_INT);
            if ($services === false || $services < 0) {
                throw new InvalidArgumentException('مبلغ الخدمات غير صحيح.');
            }
        }
        $file = trim((string) ($_POST['file_number'] ?? '')) ?: null;
        $entered = trim((string) ($_POST['entered_by'] ?? '')) ?: null;
        $supervisor = trim((string) ($_POST['supervisor_name'] ?? '')) ?: null;
        $reason = trim((string) ($_POST['reason'] ?? '')) ?: null;
        $notes = trim((string) ($_POST['notes'] ?? '')) ?: null;
        if ($reason !== null && mde_departure_text_length($reason) > 500) {
            throw new InvalidArgumentException('سبب المغادرة يتجاوز 500 حرف.');
        }

        $pdo->beginTransaction();
        $lock = $pdo->prepare("SELECT {$departureColumns} FROM mde_sponsor_departures WHERE id = ? FOR UPDATE");
        $lock->execute([$id]);
        $before = $lock->fetch();
        if (!$before) {
            throw new InvalidArgumentException('سجل المغادرة المطلوب غير موجود.');
        }
        $duplicateCheck = $pdo->prepare(
            'SELECT id FROM mde_sponsor_departures
             WHERE LOWER(TRIM(sponsor_name_snapshot)) = LOWER(TRIM(?))
               AND departure_date = ? AND id <> ?
             LIMIT 1 FOR UPDATE'
        );
        $duplicateCheck->execute([$name, $date, $id]);
        if ($duplicateCheck->fetchColumn()) {
            throw new InvalidArgumentException('يوجد سجل مغادرة آخر بالاسم وتاريخ المغادرة نفسيهما. عدّل الاسم أو التاريخ لتجنب التكرار.');
        }

        $after = [
            'sponsor_name_snapshot' => $name, 'file_number_snapshot' => $file,
            'departure_date' => $date, 'last_paid_month' => $lastPaid,
            'orphan_count_snapshot' => $count, 'sponsorship_amount_snapshot' => $amount,
            'services_amount_snapshot' => $services, 'entered_by' => $entered,
            'supervisor_name' => $supervisor, 'reason' => $reason, 'notes' => $notes,
        ];
        $update = $pdo->prepare(
            'UPDATE mde_sponsor_departures
             SET sponsor_name_snapshot=?, file_number_snapshot=?, departure_date=?, last_paid_month=?,
                 orphan_count_snapshot=?, sponsorship_amount_snapshot=?, services_amount_snapshot=?,
                 entered_by=?, supervisor_name=?, reason=?, notes=?
             WHERE id=?'
        );
        $update->execute([
            $name, $file, $date, $lastPaid, $count, $amount, $services,
            $entered, $supervisor, $reason, $notes, $id
        ]);
        $log = $pdo->prepare(
            "INSERT INTO mde_change_log (entity_type, entity_id, action, before_data, after_data)
             VALUES ('departure', ?, 'update', ?, ?)"
        );
        $log->execute([
            $id,
            json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
        mde_flash('success', 'تم تحديث سجل المغادرة رقم ' . $id . ' وتسجيل التعديل في سجل المراجعة.');
        mde_redirect('departures');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PDOException) {
            error_log('[MDE departures] Database edit failed: ' . $exception->getMessage());
            $error = 'تعذر تحديث سجل المغادرة بسبب خطأ في قاعدة البيانات. لم يتم حفظ التعديل.';
        } else {
            $error = $exception->getMessage() . ' لم يتم حفظ التعديل.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'edit_departure') {
    try {
        mde_verify_csrf();
        $rows = $_POST['departures'] ?? [];
        if (!is_array($rows) || count($rows) < 1 || count($rows) > 100) {
            throw new InvalidArgumentException('أضف سجلاً واحداً على الأقل، وبحد أقصى 100 سجل.');
        }

        $pdo->beginTransaction();
        $duplicate = $pdo->prepare(
            'SELECT id, sponsor_name_snapshot, file_number_snapshot, departure_date,
                    last_paid_month, orphan_count_snapshot, sponsorship_amount_snapshot,
                    services_amount_snapshot, entered_by, supervisor_name, reason, notes
             FROM mde_sponsor_departures
             WHERE LOWER(TRIM(sponsor_name_snapshot)) = LOWER(TRIM(?))
               AND departure_date = ?
             ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $replaceDeparture = $pdo->prepare(
            'UPDATE mde_sponsor_departures
             SET sponsor_name_snapshot=?, file_number_snapshot=?, departure_date=?, last_paid_month=?,
                 orphan_count_snapshot=?, sponsorship_amount_snapshot=?, services_amount_snapshot=?,
                 entered_by=?, supervisor_name=?, reason=?, notes=?
             WHERE id=?'
        );
        $insert = $pdo->prepare(
            'INSERT INTO mde_sponsor_departures
             (sponsor_name_snapshot, file_number_snapshot, departure_date, last_paid_month,
              orphan_count_snapshot, sponsorship_amount_snapshot, services_amount_snapshot,
              entered_by, supervisor_name, reason, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $savedCount = 0;
        foreach ($rows as $index => $row) {
            $rowNo = (int) $index + 1;
            if (!is_array($row)) throw new InvalidArgumentException("السجل رقم {$rowNo}: بيانات غير صالحة.");

            $name = trim((string) ($row['sponsor_name'] ?? ''));
            if ($name === '' || mde_departure_text_length($name) > 255) throw new InvalidArgumentException("السجل رقم {$rowNo}: اسم الكفيل مطلوب وبحد أقصى 255 حرفاً.");

            $date = trim((string) ($row['departure_date'] ?? ''));
            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) throw new InvalidArgumentException("السجل رقم {$rowNo}: أدخل تاريخ مغادرة صحيحاً.");

            $lastPaidRaw = trim((string) ($row['last_paid_month'] ?? ''));
            $lastPaid = null;
            if ($lastPaidRaw !== '') {
                if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $lastPaidRaw)) throw new InvalidArgumentException("السجل رقم {$rowNo}: شهر آخر سداد غير صحيح.");
                $lastPaid = $lastPaidRaw . '-01';
            }

            $countRaw = trim((string) ($row['orphan_count'] ?? ''));
            $count = null;
            if ($countRaw !== '') {
                $count = filter_var($countRaw, FILTER_VALIDATE_INT);
                if ($count === false || $count < 0 || $count > 65535) throw new InvalidArgumentException("السجل رقم {$rowNo}: عدد الأيتام يجب أن يكون بين 0 و65535.");
            }

            $amount = filter_var($row['sponsorship_amount'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount === null || $amount < 0) throw new InvalidArgumentException("السجل رقم {$rowNo}: مبلغ الكفالة مطلوب ويجب أن يكون غير سالب.");

            $servicesRaw = trim((string) ($row['services_amount'] ?? ''));
            $services = 0;
            if ($servicesRaw !== '') {
                $services = filter_var($servicesRaw, FILTER_VALIDATE_INT);
                if ($services === false || $services < 0) throw new InvalidArgumentException("السجل رقم {$rowNo}: مبلغ الخدمات غير صحيح.");
            }

            $file = trim((string) ($row['file_number'] ?? '')) ?: null;
            $entered = trim((string) ($row['entered_by'] ?? '')) ?: null;
            $supervisor = trim((string) ($row['supervisor_name'] ?? '')) ?: null;
            $reason = trim((string) ($row['reason'] ?? '')) ?: null;
            $notes = trim((string) ($row['notes'] ?? '')) ?: null;
            if ($reason !== null && mde_departure_text_length($reason) > 500) throw new InvalidArgumentException("السجل رقم {$rowNo}: سبب المغادرة يتجاوز 500 حرف.");

            $values = [$name, $file, $date, $lastPaid, $count, $amount, $services, $entered, $supervisor, $reason, $notes];
            $duplicate->execute([$name, $date]);
            $existing = $duplicate->fetch();
            if ($existing) {
                $action = is_array($duplicateAction) ? (string) ($duplicateAction[$index] ?? '') : '';
                if ($action === 'keep') {
                    continue;
                }
                if ($action !== 'replace') {
                    $conflict = $existing;
                    $conflictIndex = (int) $index;
                    throw new InvalidArgumentException("يوجد سجل مغادرة سابق لهذا الاسم في التاريخ نفسه. راجع السجل الموجود واختر الاحتفاظ به أو استبداله.");
                }

                $before = $existing;
                $after = [
                    'sponsor_name_snapshot' => $name, 'file_number_snapshot' => $file,
                    'departure_date' => $date, 'last_paid_month' => $lastPaid,
                    'orphan_count_snapshot' => $count, 'sponsorship_amount_snapshot' => $amount,
                    'services_amount_snapshot' => $services, 'entered_by' => $entered,
                    'supervisor_name' => $supervisor, 'reason' => $reason, 'notes' => $notes,
                ];
                $replaceDeparture->execute([...$values, (int) $existing['id']]);
                $log = $pdo->prepare(
                    "INSERT INTO mde_change_log (entity_type, entity_id, action, before_data, after_data)
                     VALUES ('departure', ?, 'update', ?, ?)"
                );
                $log->execute([
                    (int) $existing['id'],
                    json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);
                $savedCount++;
                continue;
            }

            $insert->execute($values);
            $savedCount++;
        }

        $pdo->commit();
        mde_flash('success', 'تم حفظ ' . $savedCount . ' سجلات مغادرة مستقلة.');
        mde_redirect('departures');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PDOException) {
            $driverError = $exception->errorInfo ?? [];
            error_log('[MDE departures] Database save failed; SQLSTATE=' . (string) $exception->getCode()
                . '; driver_code=' . (string) ($driverError[1] ?? '')
                . '; driver_message=' . (string) ($driverError[2] ?? $exception->getMessage()));
            $error = 'تعذر حفظ سجلات المغادرة بسبب خطأ في قاعدة البيانات. لم يتم حفظ أي سجل.';
        } else {
            $error = $exception->getMessage() . ' لم يتم حفظ أي سجل.';
        }
    }
}

?>
<header class="app-head">
    <div>
        <h1 class="app-title">تسجيل مغادرة كفيل</h1>
        <p class="app-subtitle">الصق قائمة المغادرين من واتساب أو أدخلهم يدوياً، راجع الصفوف، ثم احفظ. سجلات المغادرة مستقلة ولا تغيّر تسجيل الكفلاء.</p>
    </div>
    <span class="app-chip app-chip-depart">المبالغ بالجنيه السوداني</span>
</header>
<?php if ($error): ?><div class="alert alert-danger"><strong>لم يتم الحفظ:</strong> <?= mde_h($error) ?></div><?php endif; ?>


<?php if ($editDeparture !== null): ?>
<section class="card p-2 p-md-3 mb-3" id="editDeparturePanel">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h5 mb-0">تعديل سجل المغادرة رقم <?= (int) $editDeparture['id'] ?></h2>
        <a class="btn btn-sm btn-outline-secondary" href="index.php?page=departures<?= $departureSearch !== '' ? '&departure_search=' . rawurlencode($departureSearch) : '' ?>">إلغاء</a>
    </div>
    <form method="post" class="row g-2">
        <input type="hidden" name="_csrf" value="<?= mde_h(mde_csrf_token()) ?>">
        <input type="hidden" name="action" value="edit_departure">
        <input type="hidden" name="departure_id" value="<?= (int) $editDeparture['id'] ?>">
        <div class="col-12 col-md-4"><label class="form-label">اسم الكفيل</label><input class="form-control form-control-sm" name="sponsor_name" maxlength="255" required value="<?= mde_h($editDeparture['sponsor_name_snapshot']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">رقم الملف</label><input class="form-control form-control-sm" name="file_number" maxlength="100" value="<?= mde_h($editDeparture['file_number_snapshot']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">تاريخ المغادرة</label><input type="date" class="form-control form-control-sm" name="departure_date" required value="<?= mde_h($editDeparture['departure_date']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">آخر سداد</label><input type="month" class="form-control form-control-sm" name="last_paid_month" value="<?= mde_h($editDeparture['last_paid_month'] ? substr((string) $editDeparture['last_paid_month'], 0, 7) : '') ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">عدد الأيتام</label><input type="number" min="0" max="65535" step="1" class="form-control form-control-sm" name="orphan_count" value="<?= mde_h($editDeparture['orphan_count_snapshot']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">الكفالة</label><input type="number" min="0" step="1" class="form-control form-control-sm" name="sponsorship_amount" required value="<?= mde_h($editDeparture['sponsorship_amount_snapshot']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">الخدمات</label><input type="number" min="0" step="1" class="form-control form-control-sm" name="services_amount" value="<?= mde_h($editDeparture['services_amount_snapshot']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label">بواسطة</label><select class="form-select form-select-sm" name="entered_by"><option value="">—</option><?php foreach ($mdeEnteredByOptions as $option): ?><option value="<?= mde_h($option) ?>"<?= (string) $editDeparture['entered_by'] === (string) $option ? ' selected' : '' ?>><?= mde_h($option) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label">المشرف</label><select class="form-select form-select-sm" name="supervisor_name"><option value="">—</option><?php foreach ($mdeSupervisorOptions as $option): ?><option value="<?= mde_h($option) ?>"<?= (string) $editDeparture['supervisor_name'] === (string) $option ? ' selected' : '' ?>><?= mde_h($option) ?></option><?php endforeach; ?></select></div>
        <div class="col-12 col-md-6"><label class="form-label">سبب المغادرة</label><input class="form-control form-control-sm" name="reason" maxlength="500" value="<?= mde_h($editDeparture['reason']) ?>"></div>
        <div class="col-12 col-md-6"><label class="form-label">ملاحظات</label><input class="form-control form-control-sm" name="notes" value="<?= mde_h($editDeparture['notes']) ?>"></div>
        <div class="col-12"><button class="btn btn-danger btn-sm px-4" type="submit" onclick="return confirm('هل تريد حفظ التعديلات على سجل المغادرة؟')">حفظ التعديلات</button></div>
    </form>
</section>
<?php elseif ($editDepartureId !== false && $editDepartureId !== null): ?>
<div class="alert alert-warning">سجل المغادرة المطلوب غير موجود.</div>
<?php endif; ?>

<?php if ($conflict !== null && $conflictIndex !== null): ?>
<section class="alert alert-warning">
    <h2 class="h6">يوجد سجل سابق بالاسم وتاريخ المغادرة نفسيهما</h2>
    <p class="mb-2">السجل الموجود أدناه لا يُحذف. يمكنك الاحتفاظ به أو استبدال بياناته بالبيانات الموجودة في صف المراجعة رقم <?= $conflictIndex + 1 ?>.</p>
    <div class="table-responsive">
        <table class="table table-sm table-bordered bg-white mb-2">
            <thead><tr><th>التاريخ</th><th>الاسم</th><th>الملف</th><th>آخر سداد</th><th>الأيتام</th><th>الكفالة</th><th>الخدمات</th><th>السبب</th><th>ملاحظات</th></tr></thead>
            <tbody><tr>
                <td><?= mde_h($conflict['departure_date']) ?></td><td><?= mde_h($conflict['sponsor_name_snapshot']) ?></td>
                <td><?= mde_h($conflict['file_number_snapshot']) ?></td><td><?= mde_h(mde_month_label($conflict['last_paid_month'])) ?></td>
                <td><?= mde_h($conflict['orphan_count_snapshot']) ?></td><td><?= number_format((int) $conflict['sponsorship_amount_snapshot']) ?></td>
                <td><?= number_format((int) $conflict['services_amount_snapshot']) ?></td><td><?= mde_h($conflict['reason']) ?></td><td><?= mde_h($conflict['notes']) ?></td>
            </tr></tbody>
        </table>
    </div>
    <form method="post" id="departureConflictForm">
        <input type="hidden" name="_csrf" value="<?= mde_h(mde_csrf_token()) ?>">
        <?php foreach ($oldRows as $rowIndex => $row): foreach ((array) $row as $key => $value): ?>
            <?php if (is_scalar($value)): ?><input type="hidden" name="departures[<?= (int) $rowIndex ?>][<?= mde_h((string) $key) ?>]" value="<?= mde_h((string) $value) ?>"><?php endif; ?>
        <?php endforeach; endforeach; ?>
        <?php foreach ((array) $duplicateAction as $actionIndex => $actionValue): ?>
            <?php if ((int) $actionIndex !== $conflictIndex && in_array($actionValue, ['keep', 'replace'], true)): ?>
                <input type="hidden" name="duplicate_action[<?= (int) $actionIndex ?>]" value="<?= mde_h($actionValue) ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <button class="btn btn-outline-secondary btn-sm" type="submit" name="duplicate_action[<?= $conflictIndex ?>]" value="keep">الاحتفاظ بالسجل الموجود وتجاهل الصف الحالي</button>
        <button class="btn btn-danger btn-sm" type="submit" name="duplicate_action[<?= $conflictIndex ?>]" value="replace"
                onclick="return confirm('سيتم استبدال بيانات سجل المغادرة السابق بالبيانات الموجودة في صف المراجعة. سيتم تسجيل التعديل في سجل المراجعة. هل تريد المتابعة؟')">استبدال السجل الموجود ببيانات الصف الحالي</button>
    </form>
</section>
<?php endif; ?>

<?php $whatsappImportProfile = 'departure'; require __DIR__ . '/../includes/whatsapp_import.php'; ?>

<form method="post" class="card p-2 p-md-3 mb-3" id="departureForm">
    <input type="hidden" name="_csrf" value="<?= mde_h(mde_csrf_token()) ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h5 mb-0">سجلات المغادرة</h2>
        <span class="small text-secondary">كل سجل مستقل عن تسجيل الكفلاء</span>
    </div>
    <div class="departure-sheet-wrap" id="departureSheetWrap">
        <table class="departure-sheet">
            <thead><tr>
                <th class="col-number">#</th><th class="col-name">اسم الكفيل</th><th class="col-file">الملف</th>
                <th>تاريخ المغادرة</th><th>آخر سداد</th><th>الأيتام</th><th>الكفالة</th><th>الخدمات</th>
                <th>بواسطة</th><th>المشرف</th><th class="col-text">سبب المغادرة</th><th class="col-text">ملاحظات</th><th class="col-action">حذف</th>
            </tr></thead>
            <tbody id="departureBatchRows">
                <?php foreach ($oldRows as $index => $row) mde_departure_render_card((int) $index, is_array($row) ? $row : [], $mdeEnteredByOptions, $mdeSupervisorOptions); ?>
            </tbody>
        </table>
    </div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="departureAddBlank">إضافة سجل فارغ</button>
        <button type="submit" class="btn btn-danger px-5">حفظ سجلات المغادرة</button>
    </div>
</form>

<section class="app-card" id="savedDepartures">
    <div class="app-card-head">
        <h2 class="app-card-title"><?= $departureSearch !== '' ? 'نتائج البحث في سجلات المغادرة' : 'آخر سجل مغادرة محفوظ' ?></h2>
        <span class="small">للبحث في كل السجلات اكتب الاسم أو رقم الملف</span>
    </div>
    <form method="get" class="departure-search">
        <input type="hidden" name="page" value="departures">
        <div class="grow">
            <label class="form-label small mb-1" for="departureSearch">البحث في سجلات المغادرة السابقة</label>
            <input class="form-control" id="departureSearch" name="departure_search" type="search"
                   value="<?= mde_h($departureSearch) ?>" placeholder="اسم الكفيل أو رقم الملف..." autocomplete="off">
        </div>
        <button class="btn btn-outline-secondary" type="submit">بحث</button>
        <?php if ($departureSearch !== ''): ?><a class="btn btn-link" href="index.php?page=departures">مسح البحث</a><?php endif; ?>
    </form>
    <div class="app-table-wrap">
        <table class="app-table">
            <thead><tr><th>تاريخ المغادرة</th><th>اسم الكفيل</th><th>الملف</th><th>آخر سداد</th><th>الكفالة</th><th>الخدمات</th><th>السبب</th><th>ملاحظات</th><th></th></tr></thead>
            <tbody>
            <?php if (!$existingDepartures): ?><tr><td colspan="9" class="app-empty">لا توجد سجلات مغادرة محفوظة.</td></tr><?php endif; ?>
            <?php foreach ($existingDepartures as $existingRow): ?>
                <tr>
                    <td class="num"><?= mde_h(($d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $existingRow['departure_date'])) ? $d->format('d/m/Y') : $existingRow['departure_date']) ?></td>
                    <td><?= mde_h($existingRow['sponsor_name_snapshot']) ?></td>
                    <td class="num"><?= mde_h($existingRow['file_number_snapshot']) ?></td>
                    <td class="num"><?= mde_h(mde_month_label($existingRow['last_paid_month'])) ?></td>
                    <td class="num"><?= number_format((int) $existingRow['sponsorship_amount_snapshot']) ?></td>
                    <td class="num"><?= $existingRow['services_amount_snapshot'] === null ? '—' : number_format((int) $existingRow['services_amount_snapshot']) ?></td>
                    <td><?= mde_h($existingRow['reason']) ?></td>
                    <td><?= mde_h($existingRow['notes']) ?></td>
                    <td><a class="btn btn-outline-secondary btn-sm" href="index.php?page=departures<?= $departureSearch !== '' ? '&departure_search=' . rawurlencode($departureSearch) : '' ?>&edit_departure=<?= (int) $existingRow['id'] ?>#editDeparturePanel">تعديل</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
window.MDE_DEPARTURE_PERSONNEL = <?= json_encode([
    'entered' => array_values($mdeEnteredByOptions),
    'supervisor' => array_values($mdeSupervisorOptions),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="assets/js/departure-review.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/departure-review.js') ?>" defer></script>
