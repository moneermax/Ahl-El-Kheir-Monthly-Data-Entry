<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/reference_options.php';

$error = '';
$oldRows = $_POST['departures'] ?? [];
if (!is_array($oldRows) || !$oldRows) $oldRows = [[]];

function mde_departure_render_card(int $index, array $row, array $enteredOptions, array $supervisorOptions): void
{
    $prefix = 'departures[' . $index . ']';
    $field = static function (string $key) use ($prefix): string {
        return $prefix . '[' . $key . ']';
    };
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
    <article class="departure-review-card" data-departure-card>
        <div class="departure-card-heading">
            <strong class="departure-card-number">سجل <?= $index + 1 ?></strong>
            <button type="button" class="btn btn-outline-danger btn-sm" data-remove-departure>حذف السجل</button>
        </div>
        <div class="departure-card-grid">
            <div class="departure-field span-2">
                <label class="form-label required">اسم الكفيل</label>
                <input class="form-control form-control-sm" name="<?= mde_h($field('sponsor_name')) ?>" maxlength="255" value="<?= $value('sponsor_name') ?>" required>
            </div>
            <div class="departure-field">
                <label class="form-label">رقم الملف</label>
                <input class="form-control form-control-sm" name="<?= mde_h($field('file_number')) ?>" maxlength="100" value="<?= $value('file_number') ?>">
            </div>
            <div class="departure-field">
                <label class="form-label required">تاريخ المغادرة</label>
                <input type="date" class="form-control form-control-sm" name="<?= mde_h($field('departure_date')) ?>" value="<?= $value('departure_date') ?>" required>
            </div>
            <div class="departure-field">
                <label class="form-label">آخر سداد</label>
                <input type="month" class="form-control form-control-sm" name="<?= mde_h($field('last_paid_month')) ?>" value="<?= $value('last_paid_month') ?>">
            </div>
            <div class="departure-field">
                <label class="form-label">عدد الأيتام</label>
                <input type="number" min="0" max="65535" step="1" class="form-control form-control-sm" name="<?= mde_h($field('orphan_count')) ?>" value="<?= $value('orphan_count') ?>">
            </div>
            <div class="departure-field">
                <label class="form-label required">قيمة الكفالة (جنيه)</label>
                <input type="number" min="0" step="1" class="form-control form-control-sm" name="<?= mde_h($field('sponsorship_amount')) ?>" value="<?= $value('sponsorship_amount') ?>" required>
            </div>
            <div class="departure-field">
                <label class="form-label">الخدمات (جنيه)</label>
                <input type="number" min="0" step="1" class="form-control form-control-sm" name="<?= mde_h($field('services_amount')) ?>" value="<?= $value('services_amount') ?>">
            </div>
            <div class="departure-field">
                <label class="form-label">بواسطة</label>
                <?php $select('entered_by', $enteredOptions); ?>
            </div>
            <div class="departure-field">
                <label class="form-label">المشرف</label>
                <?php $select('supervisor_name', $supervisorOptions); ?>
            </div>
            <div class="departure-field span-2">
                <label class="form-label">سبب المغادرة</label>
                <textarea class="form-control form-control-sm" rows="2" maxlength="500" name="<?= mde_h($field('reason')) ?>"><?= $value('reason') ?></textarea>
            </div>
            <div class="departure-field span-2">
                <label class="form-label">ملاحظات</label>
                <textarea class="form-control form-control-sm" rows="2" name="<?= mde_h($field('notes')) ?>"><?= $value('notes') ?></textarea>
            </div>
        </div>
        <?php if (!empty($row['_warnings']) || !empty($row['_raw'])): ?>
            <div class="departure-source-review mt-2">
                <?php if (!empty($row['_warnings'])): ?><p class="small text-warning-emphasis mb-1"><?= mde_h((string) $row['_warnings']) ?></p><?php endif; ?>
                <?php if (!empty($row['_raw'])): ?><details><summary class="small">النص الأصلي</summary><pre class="small mb-0"><?= mde_h((string) $row['_raw']) ?></pre></details><?php endif; ?>
            </div>
        <?php endif; ?>
    </article>
    <?php
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        mde_verify_csrf();
        $rows = $_POST['departures'] ?? [];
        if (!is_array($rows) || count($rows) < 1 || count($rows) > 100) {
            throw new InvalidArgumentException('أضف سجلاً واحداً على الأقل، وبحد أقصى 100 سجل.');
        }

        $pdo->beginTransaction();
        $duplicate = $pdo->prepare(
            'SELECT id FROM mde_sponsor_departures
             WHERE LOWER(TRIM(sponsor_name_snapshot)) = LOWER(TRIM(?))
               AND departure_date = ?
               AND COALESCE(file_number_snapshot, \'\') = COALESCE(?, \'\')
               AND last_paid_month <=> ?
               AND orphan_count_snapshot <=> ?
               AND sponsorship_amount_snapshot = ?
               AND services_amount_snapshot <=> ?
               AND COALESCE(entered_by, \'\') = COALESCE(?, \'\')
               AND COALESCE(supervisor_name, \'\') = COALESCE(?, \'\')
               AND COALESCE(reason, \'\') = COALESCE(?, \'\')
               AND COALESCE(notes, \'\') = COALESCE(?, \'\')
             LIMIT 1 FOR UPDATE'
        );
        $insert = $pdo->prepare(
            'INSERT INTO mde_sponsor_departures
             (sponsor_name_snapshot, file_number_snapshot, departure_date, last_paid_month,
              orphan_count_snapshot, sponsorship_amount_snapshot, services_amount_snapshot,
              entered_by, supervisor_name, reason, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $prepared = [];
        foreach ($rows as $index => $row) {
            $rowNo = (int) $index + 1;
            if (!is_array($row)) throw new InvalidArgumentException("السجل رقم {$rowNo}: بيانات غير صالحة.");

            $name = trim((string) ($row['sponsor_name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) throw new InvalidArgumentException("السجل رقم {$rowNo}: اسم الكفيل مطلوب وبحد أقصى 255 حرفاً.");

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
            $services = null;
            if ($servicesRaw !== '') {
                $services = filter_var($servicesRaw, FILTER_VALIDATE_INT);
                if ($services === false || $services < 0) throw new InvalidArgumentException("السجل رقم {$rowNo}: مبلغ الخدمات غير صحيح.");
            }

            $file = trim((string) ($row['file_number'] ?? '')) ?: null;
            $entered = trim((string) ($row['entered_by'] ?? '')) ?: null;
            $supervisor = trim((string) ($row['supervisor_name'] ?? '')) ?: null;
            $reason = trim((string) ($row['reason'] ?? '')) ?: null;
            $notes = trim((string) ($row['notes'] ?? '')) ?: null;
            if ($reason !== null && mb_strlen($reason) > 500) throw new InvalidArgumentException("السجل رقم {$rowNo}: سبب المغادرة يتجاوز 500 حرف.");

            $values = [$name, $file, $date, $lastPaid, $count, $amount, $services, $entered, $supervisor, $reason, $notes];
            $duplicate->execute([$name, $date, $file, $lastPaid, $count, $amount, $services, $entered, $supervisor, $reason, $notes]);
            if ($duplicate->fetchColumn()) throw new InvalidArgumentException("السجل رقم {$rowNo}: يوجد سجل مطابق بالكامل بالاسم والتاريخ والبيانات نفسها.");

            foreach ($prepared as $previous) {
                if (array_map(static fn($v) => $v === null ? null : (string) $v, $previous) === array_map(static fn($v) => $v === null ? null : (string) $v, $values)) {
                    throw new InvalidArgumentException("السجل رقم {$rowNo}: يتكرر داخل الدفعة سجل مطابق بالكامل.");
                }
            }
            $prepared[] = $values;
        }

        foreach ($prepared as $values) $insert->execute($values);
        $pdo->commit();
        mde_flash('success', 'تم حفظ ' . count($prepared) . ' سجلات مغادرة مستقلة.');
        mde_redirect('departures');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception instanceof PDOException
            ? 'تعذر حفظ سجلات المغادرة بسبب خطأ في قاعدة البيانات. لم يتم حفظ أي سجل.'
            : $exception->getMessage() . ' لم يتم حفظ أي سجل.';
    }
}

?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <h1 class="h3 mb-0">تسجيل مغادرة كفيل</h1>
    <span class="badge text-bg-danger">المبالغ بالجنيه السوداني</span>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= mde_h($error) ?></div><?php endif; ?>

<?php $whatsappImportProfile = 'departure'; require __DIR__ . '/../includes/whatsapp_import.php'; ?>

<form method="post" class="card p-2 p-md-3" id="departureForm">
    <input type="hidden" name="_csrf" value="<?= mde_h(mde_csrf_token()) ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h5 mb-0">سجلات المغادرة</h2>
        <span class="small text-secondary">كل سجل مستقل عن تسجيل الكفلاء</span>
    </div>
    <div id="departureBatchRows" class="departure-review-list">
        <?php foreach ($oldRows as $index => $row) mde_departure_render_card((int) $index, is_array($row) ? $row : [], $mdeEnteredByOptions, $mdeSupervisorOptions); ?>
    </div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="departureAddBlank">إضافة سجل فارغ</button>
        <button type="submit" class="btn btn-danger px-5">حفظ سجلات المغادرة</button>
    </div>
</form>

<script>
window.MDE_DEPARTURE_PERSONNEL = <?= json_encode([
    'entered' => array_values($mdeEnteredByOptions),
    'supervisor' => array_values($mdeSupervisorOptions),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="assets/js/departure-review.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/departure-review.js') ?>" defer></script>
