<?php
declare(strict_types=1);

/**
 * Save one sponsor record using the caller's transaction.
 * Never commits, rolls back, flashes, or redirects.
 */
function mde_save_entry_record(PDO $pdo, array $post): array
{
$sponsorName = trim((string) ($post['sponsor_name'] ?? ''));
        $fileNumber = trim((string) ($post['file_number'] ?? ''));
        $sponsorTypeInput = trim((string) ($post['sponsor_type'] ?? ''));
        if (!in_array($sponsorTypeInput, ['', 'individual', 'tree'], true)) {
            throw new InvalidArgumentException('اختر نوع الكفيل بصورة صحيحة.');
        }
        $sponsorType = $sponsorTypeInput !== '' ? $sponsorTypeInput : 'individual';
        $entryDate = (string) ($post['entry_date'] ?? '');
        $enteredBy = trim((string) ($post['entered_by'] ?? ''));
        $supervisor = trim((string) ($post['supervisor_name'] ?? ''));
        $notes = trim((string) ($post['notes'] ?? ''));
        $families = $post['families'] ?? [];
        if (!is_array($families)) {
            throw new InvalidArgumentException('بيانات الأسر غير صالحة.');
        }

        $expectedSponsorship = trim((string) ($post['expected_sponsorship_total'] ?? ''));
        $expectedServices = trim((string) ($post['expected_services_total'] ?? ''));
        $actualSponsorship = 0;
        $actualServices = 0;
        foreach ($families as $family) {
            foreach (($family['orphans'] ?? []) as $orphan) {
                $amountCheck = filter_var($orphan['amount'] ?? null, FILTER_VALIDATE_INT);
                $servicesCheck = filter_var($orphan['services'] ?? 0, FILTER_VALIDATE_INT);
                if ($amountCheck === false || $amountCheck < 0 || $servicesCheck === false || $servicesCheck < 0) {
                    throw new InvalidArgumentException('راجع مبالغ الأيتام؛ يجب أن تكون أعداداً صحيحة غير سالبة.');
                }
                $actualSponsorship += $amountCheck;
                $actualServices += $servicesCheck;
            }
        }
        foreach (['إجمالي الكفالة' => $expectedSponsorship, 'إجمالي الخدمات' => $expectedServices] as $label => $expected) {
            if ($expected !== '' && (filter_var($expected, FILTER_VALIDATE_INT) === false || (int) $expected < 0)) {
                throw new InvalidArgumentException($label . ' الوارد يجب أن يكون عدداً صحيحاً غير سالب.');
            }
        }
        if ($expectedSponsorship !== '' && $actualSponsorship !== (int) $expectedSponsorship) {
            throw new InvalidArgumentException('مجموع الكفالات الموزعة على الأيتام لا يطابق إجمالي الكفالة الوارد.');
        }
        if ($expectedServices !== '' && $actualServices !== (int) $expectedServices) {
            throw new InvalidArgumentException('مجموع الخدمات الموزعة على الأيتام لا يطابق إجمالي الخدمات الوارد.');
        }

        if ($sponsorName === '' || count($families) < 1) {
            throw new InvalidArgumentException('أدخل اسم الكفيل وأضف بيانات أسرة واحدة على الأقل.');
        }
        $returnDate = trim((string) ($post['return_date'] ?? ''));
        $mothersCountRaw = trim((string) ($post['mothers_count'] ?? ''));
        $isReturn = $returnDate !== '' || $mothersCountRaw !== '';
        $originalJoiningDate = null;
        if ($isReturn) {
            $returnDateObject = $returnDate !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $returnDate) : false;
            if ($returnDate === '' || !$returnDateObject || $returnDateObject->format('Y-m-d') !== $returnDate) {
                throw new InvalidArgumentException('رسالة العودة تحتاج تاريخ رجوع صحيحاً بصيغة يوم/شهر/سنة.');
            }
            if ($mothersCountRaw === '' || filter_var($mothersCountRaw, FILTER_VALIDATE_INT) === false
                || (int) $mothersCountRaw < 1 || (int) $mothersCountRaw > 65535) {
                throw new InvalidArgumentException('رسالة العودة تحتاج عدداً صحيحاً موجباً في حقل عدد الأمهات.');
            }
            // Monthly entry date defaults to the return date; it never feeds the joining date.
            if ($entryDate === '') $entryDate = $returnDate;
            $normalizeArabic = static function (string $value): string {
                $value = strtr(trim($value), [
                    '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                    '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                ]);
                $value = preg_replace('/\\s+/u', ' ', $value) ?? $value;
                return strtolower($value);
            };
            $departureLookup = $pdo->prepare(
                'SELECT sponsor_name_snapshot, file_number_snapshot
                 FROM mde_sponsor_departures
                 WHERE LOWER(TRIM(sponsor_name_snapshot)) = LOWER(TRIM(?))
                 FOR UPDATE'
            );
            $departureLookup->execute([$sponsorName]);
            $departureRows = $departureLookup->fetchAll();
            if ($fileNumber !== '') {
                $departureRows = array_values(array_filter($departureRows, static fn(array $row): bool =>
                    $normalizeArabic((string) ($row['file_number_snapshot'] ?? '')) === $normalizeArabic($fileNumber)
                ));
            } else {
                $distinctFiles = array_unique(array_map(static fn(array $row): string =>
                    $normalizeArabic((string) ($row['file_number_snapshot'] ?? '')), $departureRows
                ));
                if (count($distinctFiles) > 1) {
                    throw new InvalidArgumentException('يوجد أكثر من ملف مغادرة بهذا الاسم. أدخل رقم الملف لتحديد الكفيل العائد دون تخمين.');
                }
                if ($departureRows && $fileNumber === '') {
                    $snapshotFile = trim((string) ($departureRows[0]['file_number_snapshot'] ?? ''));
                    if ($snapshotFile !== '') $fileNumber = $snapshotFile;
                }
            }
            // A return that was already registered (same name, same file when known, same
            // return date) must not create a second sponsor master on a repeated paste.
            $priorReturnLookup = $pdo->prepare(
                'SELECT id, file_number FROM mde_sponsors
                 WHERE LOWER(TRIM(sponsor_name)) = LOWER(TRIM(?)) AND return_date = ?
                 FOR UPDATE'
            );
            $priorReturnLookup->execute([$sponsorName, $returnDate]);
            foreach ($priorReturnLookup->fetchAll() as $priorReturn) {
                if ($fileNumber === '' || $normalizeArabic((string) ($priorReturn['file_number'] ?? '')) === $normalizeArabic($fileNumber)) {
                    throw new InvalidArgumentException('عودة هذا الكفيل بتاريخ الرجوع نفسه مسجلة مسبقاً (سجل الكفيل رقم ' . (int) $priorReturn['id'] . '). لم يتم إنشاء سجل مكرر؛ أدخل الأشهر التالية كإدخال عادي دون بيانات الرجوع.');
                }
            }
            $archiveReturn = true;
            if ($departureRows) {
                // One row per historical sponsor master with its earliest sponsorship start.
                $historyLookup = $pdo->prepare(
                    'SELECT sp.id, sp.file_number, sp.original_joining_date, sp.return_date,
                            MIN(rel.start_date) AS first_start_date
                     FROM mde_sponsors sp
                     LEFT JOIN mde_sponsorships rel ON rel.sponsor_id = sp.id
                     WHERE LOWER(TRIM(sp.sponsor_name)) = LOWER(TRIM(?))
                     GROUP BY sp.id, sp.file_number, sp.original_joining_date, sp.return_date
                     ORDER BY sp.id'
                );
                $historyLookup->execute([$sponsorName]);
                $historyRows = $historyLookup->fetchAll();
                if ($fileNumber !== '') {
                    $historyRows = array_values(array_filter($historyRows, static fn(array $row): bool =>
                        $normalizeArabic((string) ($row['file_number'] ?? '')) === $normalizeArabic($fileNumber)
                    ));
                }
                // Masters created by an earlier return carry the original joining date of the
                // first registration; they are later episodes of the same identity, not rivals.
                $originalMasters = array_values(array_filter($historyRows, static fn(array $row): bool => empty($row['return_date'])));
                $returnMasters = array_values(array_filter($historyRows, static fn(array $row): bool => !empty($row['return_date'])));
                if (count($originalMasters) > 1) {
                    throw new InvalidArgumentException('وجدنا أكثر من سجل تاريخي مطابق للكفيل العائد. أوقفنا الحفظ لتحديد تاريخ الانضمام الصحيح يدوياً؛ أدخل رقم الملف الصحيح أو راجع السجلات.');
                }
                if (count($originalMasters) === 1) {
                    if (!empty($originalMasters[0]['first_start_date'])) {
                        $originalJoiningDate = (string) $originalMasters[0]['first_start_date'];
                        $archiveReturn = false;
                    }
                } elseif ($returnMasters) {
                    $earlierOriginalDates = array_values(array_unique(array_filter(array_map(
                        static fn(array $row): string => (string) ($row['original_joining_date'] ?? ''),
                        $returnMasters
                    ))));
                    if (count($earlierOriginalDates) > 1) {
                        throw new InvalidArgumentException('سجلات العودة السابقة لهذا الكفيل تحمل تواريخ انضمام مختلفة. أوقفنا الحفظ حتى تتم مراجعتها يدوياً.');
                    }
                    if (count($earlierOriginalDates) === 1) {
                        $originalJoiningDate = $earlierOriginalDates[0];
                        $archiveReturn = false;
                    }
                }
            }
            if ($archiveReturn) {
                // No departure snapshot, or a snapshot without sponsorship history in this
                // system: keep metadata only and leave the original joining date unknown.
                $archive = $pdo->prepare(
                    'INSERT INTO mde_sponsor_return_archives
                     (sponsor_name_snapshot, file_number_snapshot, original_joining_date, return_date, mothers_count)
                     VALUES (?, ?, NULL, ?, ?)'
                );
                $archive->execute([$sponsorName, $fileNumber !== '' ? $fileNumber : null, $returnDate, (int) $mothersCountRaw]);
            }
        }
        $mothersCount = $isReturn ? (int) $mothersCountRaw : count($families);
        $month = mde_month_start($entryDate);
// The sponsor name stays editable. Resolve an existing master record by
        // exact name; when that name is shared, require a file number that selects
        // exactly one record instead of forcing a dropdown or guessing.
        if ($isReturn) {
            $newSponsor = $pdo->prepare(
                'INSERT INTO mde_sponsors
                 (sponsor_name, sponsor_type, file_number, original_joining_date, return_date, mothers_count)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $newSponsor->execute([
                $sponsorName, $sponsorType, $fileNumber ?: null,
                $originalJoiningDate, $returnDate, (int) $mothersCountRaw
            ]);
            $sponsorId = (int) $pdo->lastInsertId();
        } else {
            $findSponsorStmt = $pdo->prepare(
                'SELECT id, sponsor_type, file_number, return_date
                 FROM mde_sponsors
                 WHERE LOWER(TRIM(sponsor_name)) = LOWER(TRIM(?))
                 ORDER BY id
                 FOR UPDATE'
            );
            $findSponsorStmt->execute([$sponsorName]);
            $sponsorMatches = $findSponsorStmt->fetchAll();
            $existingSponsor = null;
    
            if (count($sponsorMatches) === 1) {
                $existingSponsor = $sponsorMatches[0];
            } elseif (count($sponsorMatches) > 1) {
                $normalizeFileNumber = static function (string $value): string {
                    $value = strtr(trim($value), [
                        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                    ]);
                    return preg_replace('/\s+/u', '', $value) ?? $value;
                };
                $wantedFileNumber = $normalizeFileNumber($fileNumber);
                $fileMatches = $wantedFileNumber === '' ? [] : array_values(array_filter(
                    $sponsorMatches,
                    static fn (array $row): bool =>
                        $normalizeFileNumber((string) ($row['file_number'] ?? '')) === $wantedFileNumber
                ));
                if (count($fileMatches) > 1) {
                    // A return creates a new master with the same name and file. Later monthly
                    // entries belong to the newest return master, but only when it is the
                    // newest record of that name and file; anything else still stops.
                    $newestMatch = $fileMatches[count($fileMatches) - 1];
                    if (!empty($newestMatch['return_date'])) {
                        $fileMatches = [$newestMatch];
                    }
                }
                if (count($fileMatches) !== 1) {
                    throw new InvalidArgumentException(
                        'هذا الاسم مسجل لأكثر من كفيل. أدخل رقم الملف المطابق للسجل الصحيح؛ لم يتم اختيار أي سجل تلقائياً ولم يتم إنشاء كفيل جديد.'
                    );
                }
                $existingSponsor = $fileMatches[0];
            }
    
            if ($existingSponsor !== null) {
                $sponsorId = (int) $existingSponsor['id'];
                $updates = [];
                $updateValues = [];
                if ($sponsorTypeInput !== '') {
                    $updates[] = 'sponsor_type = ?';
                    $updateValues[] = $sponsorTypeInput;
                }
                if ($fileNumber !== '') {
                    $updates[] = 'file_number = ?';
                    $updateValues[] = $fileNumber;
                }
                // A returning sponsor's mothers count was given explicitly at return;
                // ordinary monthly entries must not recalculate it from the form.
                if (empty($existingSponsor['return_date'])) {
                    $updates[] = 'mothers_count = ?';
                    $updateValues[] = $mothersCount;
                }
                if ($updates) {
                    $updateValues[] = $sponsorId;
                    $pdo->prepare('UPDATE mde_sponsors SET ' . implode(', ', $updates) . ' WHERE id = ?')
                        ->execute($updateValues);
                }
            } else {
                $stmt = $pdo->prepare('INSERT INTO mde_sponsors (sponsor_name, sponsor_type, file_number, mothers_count) VALUES (?, ?, ?, ?)');
                $stmt->execute([$sponsorName, $sponsorType, $fileNumber ?: null, $mothersCount]);
                $sponsorId = (int) $pdo->lastInsertId();
            }
    
    
        }

        // Serialize monthly imports for this sponsor so concurrent requests cannot
        // race while checking the sponsor/orphan/report-month business key.
        $lockSponsorStmt = $pdo->prepare('SELECT id FROM mde_sponsors WHERE id = ? FOR UPDATE');
        $lockSponsorStmt->execute([$sponsorId]);
        if (!$lockSponsorStmt->fetchColumn()) {
            throw new RuntimeException('تعذر قفل سجل الكفيل قبل الحفظ. أعد المحاولة.');
        }

        // Reuse person identities and active sponsor/orphan relationships.
        // Names are only used for exact lookup; ambiguous matches stop the whole transaction.
        $findMotherStmt = $pdo->prepare('SELECT id FROM mde_mothers WHERE mother_name = ? ORDER BY id LIMIT 2 FOR UPDATE');
        $insertMotherStmt = $pdo->prepare('INSERT INTO mde_mothers (mother_name) VALUES (?)');
        $findOrphanStmt = $pdo->prepare('SELECT id FROM mde_orphans WHERE mother_id = ? AND orphan_name = ? ORDER BY id LIMIT 2 FOR UPDATE');
        $insertOrphanStmt = $pdo->prepare('INSERT INTO mde_orphans (mother_id, orphan_name) VALUES (?, ?)');
        $findLinksStmt = $pdo->prepare("SELECT rel.id, rel.status, rel.start_date, rel.end_date
            FROM mde_sponsorships AS rel
            WHERE rel.sponsor_id = ? AND rel.orphan_id = ? ORDER BY rel.id FOR UPDATE");
        $insertSponsorshipStmt = $pdo->prepare("INSERT INTO mde_sponsorships (sponsor_id, orphan_id, start_date, status) VALUES (?, ?, ?, 'active')");
        $monthlyStmt = $pdo->prepare('INSERT INTO mde_monthly_sponsorship_entries (sponsorship_id, sponsor_id, orphan_id, report_month, entry_date, sponsorship_amount, services_amount, entered_by, supervisor_name, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $existingMonthlyStmt = $pdo->prepare('SELECT me.id, me.sponsorship_id, me.entry_date, me.sponsorship_amount, me.services_amount FROM mde_monthly_sponsorship_entries me WHERE me.sponsor_id = ? AND me.orphan_id = ? AND me.report_month = ? ORDER BY me.id FOR UPDATE');
        $donationStmt = $pdo->prepare('INSERT INTO mde_monthly_other_donations (sponsor_id, sponsorship_id, report_month, donation_date, donation_type, amount, entered_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $existingDonationCountStmt = $pdo->prepare('SELECT COUNT(*) FROM mde_monthly_other_donations WHERE sponsor_id = ? AND sponsorship_id = ? AND report_month = ? AND donation_date = ? AND donation_type = ? AND amount = ?');

        $insertedOrphans = 0;
        $skippedOrphans = 0;
        $donationOccurrences = [];
        $submittedPairs = [];
        foreach ($families as $family) {
            $motherName = trim((string) ($family['mother_name'] ?? ''));
            $orphans = $family['orphans'] ?? [];
            if ($motherName === '' || !is_array($orphans) || count($orphans) < 1) {
                throw new InvalidArgumentException('كل أسرة تحتاج اسم الأم وطفلاً واحداً على الأقل.');
            }

            $findMotherStmt->execute([$motherName]);
            $motherMatches = $findMotherStmt->fetchAll();
            if (count($motherMatches) > 1) {
                throw new InvalidArgumentException('يوجد أكثر من سجل للأم بالاسم نفسه. أوقفنا الحفظ لتجنب دمج أسرتين مختلفتين؛ راجع السجلات أولاً.');
            }
            if ($motherMatches) {
                $motherId = (int) $motherMatches[0]['id'];
            } else {
                $insertMotherStmt->execute([$motherName]);
                $motherId = (int) $pdo->lastInsertId();
            }

            foreach ($orphans as $orphan) {
                $orphanName = trim((string) ($orphan['name'] ?? ''));
                $amount = filter_var($orphan['amount'] ?? null, FILTER_VALIDATE_INT);
                $services = filter_var($orphan['services'] ?? 0, FILTER_VALIDATE_INT);
                if ($orphanName === '' || $amount === false || $amount < 0 || $services === false || $services < 0) {
                    throw new InvalidArgumentException('راجع أسماء الأيتام والمبالغ؛ يجب أن تكون المبالغ أرقاماً صحيحة غير سالبة.');
                }

                $pairKey = $motherId . "\\0" . strtolower($orphanName);
                if (isset($submittedPairs[$pairKey])) {
                    throw new InvalidArgumentException('اليتيم نفسه مكرر في نموذج الإدخال. راجع أسماء الأسر والأيتام قبل الحفظ.');
                }
                $submittedPairs[$pairKey] = true;

                $findOrphanStmt->execute([$motherId, $orphanName]);
                $orphanMatches = $findOrphanStmt->fetchAll();
                if (count($orphanMatches) > 1) {
                    throw new InvalidArgumentException('يوجد أكثر من سجل لليتيم بالاسم نفسه تحت الأم المحددة. أوقفنا الحفظ لتجنب ربط سجل خاطئ.');
                }
                if ($orphanMatches) {
                    $orphanId = (int) $orphanMatches[0]['id'];
                } else {
                    $insertOrphanStmt->execute([$motherId, $orphanName]);
                    $orphanId = (int) $pdo->lastInsertId();
                }

                // The business key is sponsor + orphan + reporting month, not a
                // particular historical sponsorship episode. Reuse an existing
                // monthly allocation before considering a new relationship episode.
                $existingMonthlyStmt->execute([$sponsorId, $orphanId, $month]);
                $existingMonthlyRows = $existingMonthlyStmt->fetchAll();
                if (count($existingMonthlyRows) > 1) {
                    $existingIds = implode(', ', array_map(static fn(array $row): string => (string) $row['id'], $existingMonthlyRows));
                    throw new InvalidArgumentException('توجد بالفعل عدة إدخالات شهرية لهذا الكفيل واليتيم في شهر التقرير نفسه (السجلات: ' . $existingIds . '). أوقفنا العملية كاملة حتى تتم مراجعة التكرارات الموجودة؛ لم تتم إضافة أي مبلغ.');
                }
                $skipMonthlyInsert = false;
                if ($existingMonthlyRows) {
                    $existingMonthly = $existingMonthlyRows[0];
                    if ((int) $existingMonthly['sponsorship_amount'] !== $amount
                        || (int) $existingMonthly['services_amount'] !== $services) {
                        throw new InvalidArgumentException('هذا اليتيم مسجل بالفعل في شهر التقرير نفسه، لكن مبالغ الكفالة أو الخدمات مختلفة عن السجل المحفوظ. لم نضف سجلاً ولم نستبدل المبالغ. راجع السجل من صفحة إدارة البيانات وصححه صراحةً بعد المقارنة.');
                    }
                    $sponsorshipId = (int) $existingMonthly['sponsorship_id'];
                    $skipMonthlyInsert = true;
                    $skippedOrphans++;
                }

                if (!$skipMonthlyInsert) {
                    $findLinksStmt->execute([$sponsorId, $orphanId]);
                    $links = $findLinksStmt->fetchAll();
                    $eligibleLinks = array_values(array_filter($links, static function (array $link) use ($entryDate): bool {
                        if ($link['start_date'] > $entryDate) return false;
                        if ($link['status'] === 'ended' && $link['end_date'] === null) return false;
                        return $link['end_date'] === null || $link['end_date'] >= $entryDate;
                    }));
                if (count($eligibleLinks) > 1) {
                    throw new InvalidArgumentException('توجد أكثر من فترة كفالة تغطي تاريخ الإدخال لهذا الكفيل واليتيم. أوقفنا الحفظ حتى تتم مراجعة الفترات التاريخية.');
                }

                    if ($eligibleLinks && $eligibleLinks[0]['status'] === 'paused') {
                        throw new InvalidArgumentException('توجد كفالة معلّقة تغطي تاريخ الإدخال لهذا الكفيل واليتيم. راجع حالتها قبل إدخال الشهر.');
                    }

                    $futureLinks = array_filter($links, static fn(array $link): bool => $link['start_date'] > $entryDate);
                    if ($eligibleLinks) {
                        $sponsorshipId = (int) $eligibleLinks[0]['id'];
                    } else {
                        if ($futureLinks) {
                            throw new InvalidArgumentException('تاريخ الإدخال أسبق من بداية الكفالة الحالية، ولا يوجد سجل تاريخي يغطي هذا التاريخ. راجع تاريخ الانضمام والمغادرة قبل الحفظ.');
                        }
                        // Create a distinct episode only when no recorded relationship covers this date.
                        $insertSponsorshipStmt->execute([$sponsorId, $orphanId, $entryDate]);
                        $sponsorshipId = (int) $pdo->lastInsertId();
                    }

                    $monthlyStmt->execute([$sponsorshipId, $sponsorId, $orphanId, $month, $entryDate, $amount, $services, $enteredBy ?: null, $supervisor ?: null, $notes ?: null]);
                    $insertedOrphans++;
                }

                $orphanDonations = $orphan['donations'] ?? [];
                if (!is_array($orphanDonations)) {
                    throw new InvalidArgumentException('تفاصيل التبرعات الأخرى لليتيم غير صالحة.');
                }
                foreach ($orphanDonations as $donation) {
                    if (!is_array($donation)) {
                        throw new InvalidArgumentException('تفاصيل التبرعات الأخرى لليتيم غير صالحة.');
                    }
                    $type = trim((string) ($donation['type'] ?? ''));
                    $rawAmount = trim((string) ($donation['amount'] ?? ''));
                    if ($type === '' && $rawAmount === '') {
                        continue;
                    }
                    $donationAmount = filter_var($rawAmount, FILTER_VALIDATE_INT);
                    if ($type === '' || $donationAmount === false || $donationAmount < 0) {
                        throw new InvalidArgumentException('راجع نوع وقيمة التبرع الآخر لكل يتيم.');
                    }
                    // Treat a re-imported identical donation line as the same source item.
                    // Count occurrences so genuinely repeated lines in one source message are retained.
                    $donationKey = hash('sha256', implode("\\0", [$sponsorshipId, $month, $entryDate, $type, (string) $donationAmount]));
                    $donationOccurrences[$donationKey] = ($donationOccurrences[$donationKey] ?? 0) + 1;
                    $existingDonationCountStmt->execute([$sponsorId, $sponsorshipId, $month, $entryDate, $type, $donationAmount]);
                    $existingDonationCount = (int) $existingDonationCountStmt->fetchColumn();
                    if ($donationOccurrences[$donationKey] > $existingDonationCount) {
                        $donationStmt->execute([$sponsorId, $sponsorshipId, $month, $entryDate, $type, $donationAmount, $enteredBy ?: null]);
                    }
                }
            }
        }

        $syncSponsorStatus = $pdo->prepare(
            "UPDATE mde_sponsors AS sponsor
             SET is_active = CASE WHEN EXISTS (
                SELECT 1 FROM mde_sponsorships AS rel
                WHERE rel.sponsor_id = sponsor.id AND rel.status = 'active'
             ) THEN 1 ELSE 0 END
             WHERE sponsor.id = ?"
        );
        $syncSponsorStatus->execute([$sponsorId]);

        return ['inserted' => $insertedOrphans, 'skipped' => $skippedOrphans];
}
