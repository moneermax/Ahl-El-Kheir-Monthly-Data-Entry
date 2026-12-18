<?php
declare(strict_types=1);

/** Fill the original two-sheet Excel register without changing its design. */
function mde_export_xlsx_from_template(string $monthInput, array $sponsors, array $departures, callable $dateText, string $reportType = 'both'): never
{
    $templatePath = dirname(__DIR__) . '/docs/Ahl_El_Kheir_Women_Organization.xlsx';
    if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class) || !is_file($templatePath)) {
        http_response_code(503);
        exit('قالب Excel أو امتدادات ZIP/XML غير متاحة.');
    }
    $month = DateTimeImmutable::createFromFormat('!Y-m', $monthInput);
    if (!$month || $month->format('Y-m') !== $monthInput) {
        http_response_code(400);
        exit('شهر التقرير غير صالح.');
    }
    $monthNames = [1=>'يناير',2=>'فبراير',3=>'مارس',4=>'أبريل',5=>'مايو',6=>'يونيو',7=>'يوليو',8=>'أغسطس',9=>'سبتمبر',10=>'أكتوبر',11=>'نوفمبر',12=>'ديسمبر'];
    $monthTitle = 'الشـــــــــــــــهـــــــر / ' . $monthNames[(int)$month->format('n')];
    $epoch = new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC'));
    $excelDate = static function (?string $value) use ($epoch): ?int {
        if (!$value) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), new DateTimeZone('UTC'));
        return $date ? intdiv($date->getTimestamp() - $epoch->getTimestamp(), 86400) : null;
    };
    $columnIndex = static function (string $column): int {
        $n = 0;
        for ($i=0; $i<strlen($column); $i++) $n = $n*26 + ord($column[$i])-64;
        return $n-1;
    };
    $columnName = static function (int $number): string {
        $name = '';
        while ($number > 0) { $r=($number-1)%26; $name=chr(65+$r).$name; $number=intdiv($number-1,26); }
        return $name;
    };

    $tmp = tempnam(sys_get_temp_dir(), 'mde_xlsx_');
    $workDir = sys_get_temp_dir() . '/mde_template_' . bin2hex(random_bytes(8));
    if ($tmp === false || !mkdir($workDir, 0700, true)) {
        if ($tmp !== false) @unlink($tmp);
        http_response_code(500);
        exit('تعذر إنشاء ملف Excel مؤقت.');
    }

    $buildWorksheet = static function (string $path, int $columnCount, array $rows, array $dynamicMerges, string $title, ?array $total = null, int $totalTemplateRow = 207, array $wrapColumns = [], array $columnWidths = [], array $dateColumns = [], array $numericColumns = []) use ($columnIndex, $columnName, $workDir): void {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        if (!$dom->load($path)) throw new RuntimeException('تعذر قراءة ورقة Excel.');
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
        if (!$sheetData) throw new RuntimeException('بيانات ورقة Excel غير موجودة.');
        $headers = [];
        $prototype = null;
        $totalPrototype = null;
        foreach ($sheetData->childNodes as $child) {
            if (!($child instanceof DOMElement) || $child->localName !== 'row') continue;
            $n = (int)$child->getAttribute('r');
            if ($n >= 1 && $n <= 4) $headers[] = $child->cloneNode(true);
            if ($n === 5) $prototype = $child->cloneNode(true);
            if ($n === $totalTemplateRow) $totalPrototype = $child->cloneNode(true);
        }
        if (!($prototype instanceof DOMElement)) throw new RuntimeException('صف تنسيق البيانات غير موجود.');
        if ($total !== null && !($totalPrototype instanceof DOMElement)) throw new RuntimeException('صف الإجمالي الأصلي غير موجود في القالب.');

        // Add wrapped text styles derived from each column's existing template style.
        $wrapStyleByColumn = [];
        if ($wrapColumns !== [] || $dateColumns !== [] || $numericColumns !== []) {
            $stylesPath = $workDir . '/xl/styles.xml';
            $stylesDom = new DOMDocument('1.0', 'UTF-8');
            $stylesDom->preserveWhiteSpace = false;
            if (!$stylesDom->load($stylesPath)) throw new RuntimeException('تعذر قراءة أنماط Excel.');
            $cellXfs = $stylesDom->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
            if (!$cellXfs) throw new RuntimeException('أنماط خلايا Excel غير موجودة.');
            foreach ($wrapColumns as $wrapColumn) {
                $baseStyle = 0;
                foreach ($prototype->childNodes as $prototypeCell) {
                    if (!($prototypeCell instanceof DOMElement) || $prototypeCell->localName !== 'c') continue;
                    if (preg_match('/^([A-Z]+)/', $prototypeCell->getAttribute('r'), $columnMatch) && $columnMatch[1] === $wrapColumn) {
                        $baseStyle = (int) ($prototypeCell->getAttribute('s') ?: 0);
                        break;
                    }
                }
                $baseXf = $cellXfs->childNodes->item($baseStyle);
                if (!$baseXf instanceof DOMElement) continue;
                $wrappedXf = $baseXf->cloneNode(true);
                foreach ($wrappedXf->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'alignment') $wrappedXf->removeChild($child);
                }
                $alignment = $stylesDom->createElementNS($ns, 'alignment');
                $alignment->setAttribute('wrapText', '1');
                $alignment->setAttribute('vertical', 'top');
                $wrappedXf->appendChild($alignment);
                $wrappedXf->setAttribute('applyAlignment', '1');
                $newStyleId = $cellXfs->childNodes->length;
                $cellXfs->appendChild($wrappedXf);
                $wrapStyleByColumn[$wrapColumn] = $newStyleId;
            }
            $dateStyleByColumn = [];
            $numericStyleByColumn = [];
            if ($dateColumns !== []) {
                $numFmts = $stylesDom->getElementsByTagNameNS($ns, 'numFmts')->item(0);
                if (!$numFmts) {
                    $numFmts = $stylesDom->createElementNS($ns, 'numFmts');
                    $fonts = $stylesDom->getElementsByTagNameNS($ns, 'fonts')->item(0);
                    $stylesDom->documentElement->insertBefore($numFmts, $fonts);
                }
                $nextNumFmtId = 164;
                foreach ($numFmts->childNodes as $numFmt) {
                    if ($numFmt instanceof DOMElement) $nextNumFmtId = max($nextNumFmtId, (int) $numFmt->getAttribute('numFmtId') + 1);
                }
                $dateNumFmt = $stylesDom->createElementNS($ns, 'numFmt');
                $dateNumFmt->setAttribute('numFmtId', (string) $nextNumFmtId);
                $dateNumFmt->setAttribute('formatCode', 'dd/mm/yyyy');
                $numFmts->appendChild($dateNumFmt);
                $numFmts->setAttribute('count', (string) $numFmts->childNodes->length);
                foreach ($dateColumns as $dateColumn) {
                    $baseStyle = 0;
                    foreach ($prototype->childNodes as $prototypeCell) {
                        if ($prototypeCell instanceof DOMElement && $prototypeCell->localName === 'c'
                            && preg_match('/^([A-Z]+)/', $prototypeCell->getAttribute('r'), $columnMatch)
                            && $columnMatch[1] === $dateColumn) {
                            $baseStyle = (int) ($prototypeCell->getAttribute('s') ?: 0);
                            break;
                        }
                    }
                    $baseXf = $cellXfs->childNodes->item($baseStyle);
                    if (!$baseXf instanceof DOMElement) continue;
                    $dateXf = $baseXf->cloneNode(true);
                    $dateXf->setAttribute('numFmtId', (string) $nextNumFmtId);
                    $dateXf->setAttribute('applyNumberFormat', '1');
                    $dateStyleByColumn[$dateColumn] = $cellXfs->childNodes->length;
                    $cellXfs->appendChild($dateXf);
                }
            }
            foreach ($numericColumns as $numericColumn) {
                $baseStyle = 0;
                foreach ($prototype->childNodes as $prototypeCell) {
                    if ($prototypeCell instanceof DOMElement && $prototypeCell->localName === 'c'
                        && preg_match('/^([A-Z]+)/', $prototypeCell->getAttribute('r'), $columnMatch)
                        && $columnMatch[1] === $numericColumn) {
                        $baseStyle = (int) ($prototypeCell->getAttribute('s') ?: 0);
                        break;
                    }
                }
                $baseXf = $cellXfs->childNodes->item($baseStyle);
                if (!$baseXf instanceof DOMElement) continue;
                $numericXf = $baseXf->cloneNode(true);
                $numericXf->setAttribute('numFmtId', '0');
                $numericXf->setAttribute('applyNumberFormat', '1');
                $protection = null;
                foreach ($numericXf->childNodes as $xfChild) {
                    if ($xfChild instanceof DOMElement && $xfChild->localName === 'protection') $protection = $xfChild;
                }
                if (!$protection) {
                    $protection = $stylesDom->createElementNS($ns, 'protection');
                    $numericXf->appendChild($protection);
                }
                $protection->setAttribute('locked', '0');
                $numericXf->setAttribute('applyProtection', '1');
                $numericStyleByColumn[$numericColumn] = $cellXfs->childNodes->length;
                $cellXfs->appendChild($numericXf);
            }
            $cellXfs->setAttribute('count', (string) $cellXfs->childNodes->length);
            if ($stylesDom->save($stylesPath) === false) throw new RuntimeException('تعذر حفظ أنماط Excel.');
        }
        while ($sheetData->firstChild) $sheetData->removeChild($sheetData->firstChild);
        foreach ($headers as $header) $sheetData->appendChild($header);

        $writeCell = static function (DOMElement $cell, mixed $value, string $kind) use ($dom, $ns): void {
            while ($cell->firstChild) $cell->removeChild($cell->firstChild);
            $cell->removeAttribute('t');
            if ($value === null || $value === '') return;
            if ($kind === 'number') {
                $v=$dom->createElementNS($ns,'v');
                $v->appendChild($dom->createTextNode((string)$value));
                $cell->appendChild($v);
            } else {
                $cell->setAttribute('t','inlineStr');
                $is=$dom->createElementNS($ns,'is');
                $t=$dom->createElementNS($ns,'t');
                $t->setAttributeNS('http://www.w3.org/XML/1998/namespace','xml:space','preserve');
                $t->appendChild($dom->createTextNode((string)$value));
                $is->appendChild($t);
                $cell->appendChild($is);
            }
        };

        $extendColumns = static function (?DOMElement $row, string $rowNumber) use ($dom, $ns): void {
            if (!$row) return;
            foreach (['M', 'N'] as $column) {
                $exists = false;
                foreach ($row->childNodes as $cell) {
                    if ($cell instanceof DOMElement && $cell->localName === 'c' && preg_match('/^([A-Z]+)/', $cell->getAttribute('r'), $match) && $match[1] === $column) {
                        $exists = true;
                        break;
                    }
                }
                if ($exists) continue;
                $sourceCell = null;
                foreach ($row->childNodes as $cell) {
                    if ($cell instanceof DOMElement && $cell->localName === 'c' && preg_match('/^([A-Z]+)/', $cell->getAttribute('r'), $match) && $match[1] === 'L') {
                        $sourceCell = $cell;
                        break;
                    }
                }
                $newCell = $sourceCell ? $sourceCell->cloneNode(true) : $dom->createElementNS($ns, 'c');
                $newCell->setAttribute('r', $column . $rowNumber);
                while ($newCell->firstChild) $newCell->removeChild($newCell->firstChild);
                $row->appendChild($newCell);
            }
        };
        $extendColumns($prototype, '5');
        if ($totalPrototype instanceof DOMElement) $extendColumns($totalPrototype, (string) $totalTemplateRow);
        foreach ([$prototype, $totalPrototype] as $extendedRow) {
            if (!($extendedRow instanceof DOMElement)) continue;
            foreach ($extendedRow->childNodes as $cell) {
                if (!($cell instanceof DOMElement) || $cell->localName !== 'c') continue;
                if ($cell->getAttribute('r') === 'M5' || preg_match('/^M\\d+$/', $cell->getAttribute('r'))) {
                    if (isset($dateStyleByColumn['C'])) $cell->setAttribute('s', (string)$dateStyleByColumn['C']);
                } elseif (preg_match('/^N\\d+$/', $cell->getAttribute('r'))) {
                    if (isset($numericStyleByColumn['F'])) $cell->setAttribute('s', (string)$numericStyleByColumn['F']);
                }
            }
        }
        foreach ($headers as $headerRow) {
            if (!($headerRow instanceof DOMElement) || (int)$headerRow->getAttribute('r') !== 4) continue;
            $extendColumns($headerRow, '4');
            foreach (['M'=>'تاريخ الرجوع','N'=>'عدد الأمهات'] as $column=>$label) {
                foreach ($headerRow->childNodes as $cell) {
                    if ($cell instanceof DOMElement && $cell->localName === 'c' && $cell->getAttribute('r') === $column . '4') {
                        $writeCell($cell, $label, 'text');
                        break;
                    }
                }
            }
        }

        // Resolve widths before row-height estimation; the former placement below
        // meant wrapped rows always used the fallback width instead of template widths.
        $effectiveColumnWidths = $columnWidths;
        if ($effectiveColumnWidths === [] && $oldCols instanceof DOMElement) {
            foreach ($oldCols->childNodes as $originalCol) {
                if (!($originalCol instanceof DOMElement) || $originalCol->localName !== 'col') continue;
                for ($n=(int)$originalCol->getAttribute('min'); $n<=(int)$originalCol->getAttribute('max'); $n++) {
                    $effectiveColumnWidths[$columnName($n)] = (float)$originalCol->getAttribute('width');
                }
            }
        }

        $rowNumber=5;
        foreach ($rows as $values) {
            $row=$prototype->cloneNode(true);
            $row->setAttribute('r',(string)$rowNumber);
            foreach ($row->childNodes as $cell) {
                if (!($cell instanceof DOMElement) || $cell->localName !== 'c') continue;
                if (!preg_match('/^([A-Z]+)/',$cell->getAttribute('r'),$m)) continue;
                $col=$m[1];
                $cell->setAttribute('r',$col.$rowNumber);
                $value=$values[$columnIndex($col)] ?? null;
                $writeCell($cell,$value,is_int($value)||is_float($value)?'number':'text');
                if (isset($wrapStyleByColumn[$col])) $cell->setAttribute('s', (string) $wrapStyleByColumn[$col]);
                if (isset($dateStyleByColumn[$col])) $cell->setAttribute('s', (string) $dateStyleByColumn[$col]);
                if (isset($numericStyleByColumn[$col])) $cell->setAttribute('s', (string) $numericStyleByColumn[$col]);
            }
            $estimatedLines = 1;
            foreach ($wrapColumns as $wrapColumn) {
                $value = (string) ($values[$columnIndex($wrapColumn)] ?? '');
                if ($value === '') continue;
                $width = max(8.0, (float) ($effectiveColumnWidths[$wrapColumn] ?? 12));
                foreach (preg_split('/\\R/u', $value) ?: [$value] as $line) {
                    $length = preg_match_all('/./us', $line, $unused);
                    if ($length === false) $length = strlen($line);
                    // Estimate closer to Excel's character capacity; avoid oversized rows.
                    $estimatedLines = max($estimatedLines, (int) ceil(max(1, $length) / max(8, $width * 1.12)));
                }
            }
            $rowHeight = min(60, max(20, ($estimatedLines * 14) + 4));
            $row->setAttribute('ht', (string) $rowHeight);
            $row->setAttribute('customHeight', '1');
            $sheetData->appendChild($row);
            $rowNumber++;
        }
        if ($total !== null) {
            $row=$totalPrototype->cloneNode(true);
            $row->setAttribute('r',(string)$rowNumber);
            foreach ($row->childNodes as $cell) {
                if (!($cell instanceof DOMElement) || $cell->localName !== 'c') continue;
                if (!preg_match('/^([A-Z]+)/',$cell->getAttribute('r'),$m)) continue;
                $col=$m[1];
                $cell->setAttribute('r',$col.$rowNumber);
                $value=$total[$columnIndex($col)] ?? null;
                $writeCell($cell,$value,is_int($value)||is_float($value)?'number':'text');
            }
            $sheetData->appendChild($row);
            $rowNumber++;
        }
        foreach ($sheetData->getElementsByTagNameNS($ns,'c') as $cell) {
            if ($cell instanceof DOMElement && $cell->getAttribute('r')==='C2') { $writeCell($cell,$title,'text'); break; }
        }
        $last=max(4,$rowNumber-1);
        $dimension=$dom->getElementsByTagNameNS($ns,'dimension')->item(0);
        if ($dimension) $dimension->setAttribute('ref','A1:'.$columnName($columnCount).$last);
        $oldCols = $dom->getElementsByTagNameNS($ns, 'cols')->item(0);
        if ($columnWidths !== []) {
            if ($oldCols) $oldCols->parentNode?->removeChild($oldCols);
            $colsNode = $dom->createElementNS($ns, 'cols');
            foreach ($columnWidths as $column => $width) {
                $columnNumber = $columnIndex($column) + 1;
                $colNode = $dom->createElementNS($ns, 'col');
                $colNode->setAttribute('min', (string) $columnNumber);
                $colNode->setAttribute('max', (string) $columnNumber);
                $colNode->setAttribute('width', (string) $width);
                $colNode->setAttribute('customWidth', '1');
                $colsNode->appendChild($colNode);
            }
            $sheetData->parentNode->insertBefore($colsNode, $sheetData);
        }
        $mergeNode=$dom->getElementsByTagNameNS($ns,'mergeCells')->item(0);
        if (!$mergeNode) {
            $mergeNode=$dom->createElementNS($ns,'mergeCells');
            $sheetData->parentNode->insertBefore($mergeNode,$sheetData->nextSibling);
        }
        for ($mergeIndex=$mergeNode->childNodes->length-1; $mergeIndex>=0; $mergeIndex--) {
            $existingMerge=$mergeNode->childNodes->item($mergeIndex);
            if ($existingMerge instanceof DOMElement && $existingMerge->localName==='mergeCell' && preg_match('/[A-Z]+([0-9]+)/',$existingMerge->getAttribute('ref'),$match) && (int)$match[1]>=5) {
                $mergeNode->removeChild($existingMerge);
            }
        }
        foreach (array_values(array_unique($dynamicMerges)) as $ref) {
            $merge=$dom->createElementNS($ns,'mergeCell');
            $merge->setAttribute('ref',$ref);
            $mergeNode->appendChild($merge);
        }
        $mergeNode->setAttribute('count',(string)$mergeNode->childNodes->length);
        // Exported registers must remain editable. A protected template sheet can
        // leave locked cells (notably departure file numbers and notes) impossible to edit.
        foreach ($dom->getElementsByTagNameNS($ns,'sheetProtection') as $protection) {
            $protection->parentNode?->removeChild($protection);
        }
        foreach ($dom->getElementsByTagNameNS($ns,'pane') as $pane) {
            $pane->setAttribute('ySplit','4');
            $pane->setAttribute('topLeftCell','A5');
            $pane->setAttribute('activePane','bottomLeft');
            $pane->setAttribute('state','frozen');
        }
        foreach ($dom->getElementsByTagNameNS($ns,'selection') as $selection) {
            $selection->setAttribute('activeCell','A5');
            $selection->setAttribute('sqref','A5');
        }
        if ($dom->save($path)===false) throw new RuntimeException('تعذر حفظ ورقة Excel.');
    };

    try {
        $source=new ZipArchive();
        if ($source->open($templatePath)!==true || !$source->extractTo($workDir)) throw new RuntimeException('تعذر استخراج قالب Excel.');
        $source->close();

        // Keep the template's original joining-date heading; values come from entry_date.

        $rows1=[];
        $merges1=[];
        $sumSponsorship1=0; $sumServices1=0; $sumDonations1=0;
        $donationBreakdown=[];
        $donationRecordCount=0;
        $entryCount=0;
        $uniqueSponsorIds=[];
        $excelRow=5;
        foreach ($sponsors as $sponsorIndex=>$sponsor) {
            $sponsorRows=$sponsor['rows'] ?? [];
            $count=count($sponsorRows);
            if ($count===0) continue;
            if (isset($sponsor['sponsor_id'])) $uniqueSponsorIds[(string) $sponsor['sponsor_id']] = true;
            $first=$excelRow;
            $last=$first+$count-1;
            foreach (['A','B','C','L','M','N'] as $col) if ($last>$first) $merges1[]=$col.$first.':'.$col.$last;
            // Notes are sponsor-level in the monthly report: retain one visible value
            // and merge its cell across every orphan row belonging to this sponsor.
            $sponsorNotes = [];
            foreach ($sponsorRows as $noteRow) {
                $candidateNote = trim((string) ($noteRow['notes'] ?? ''));
                if ($candidateNote !== '') $sponsorNotes[$candidateNote] = true;
            }
            $sponsorNote = implode("\n", array_keys($sponsorNotes));
            // Merge mother names only across consecutive children with the same non-empty mother ID.
            // Grouping all matching IDs globally could merge across unrelated rows.
            $motherGroups=[];
            $groupStart=0;
            while ($groupStart<$count) {
                $motherId=(string)($sponsorRows[$groupStart]['mother_id'] ?? '');
                $groupEnd=$groupStart;
                if ($motherId!=='') {
                    while ($groupEnd+1<$count
                        && (string)($sponsorRows[$groupEnd+1]['mother_id'] ?? '')===$motherId) {
                        $groupEnd++;
                    }
                }
                $indexes=range($groupStart,$groupEnd);
                $motherGroups[]=$indexes;
                if ($motherId!=='' && $groupEnd>$groupStart) {
                    $merges1[]='D'.($first+$groupStart).':D'.($first+$groupEnd);
                }
                $groupStart=$groupEnd+1;
            }
            $offset=count($rows1);
            foreach ($sponsorRows as $i=>$row) {
                $entryCount++;
                $sumSponsorship1+=(int)($row['sponsorship_amount'] ?? 0);
                $sumServices1+=(int)($row['services_amount'] ?? 0);
                $items=$row['other_donation_items'] ?? [];
                $types=[]; $amounts=[];
                foreach ($items as $item) {
                    $type = trim((string) ($item['type'] ?? '')) ?: 'غير مصنف';
                    $amount = (int) ($item['amount'] ?? 0);
                    $types[] = $type;
                    $amounts[] = $amount;
                    $sumDonations1 += $amount;
                    $donationRecordCount++;
                    if (!isset($donationBreakdown[$type])) $donationBreakdown[$type] = ['amount' => 0, 'count' => 0];
                    $donationBreakdown[$type]['amount'] += $amount;
                    $donationBreakdown[$type]['count']++;
                }
                $donationAmountCell = count($amounts) === 1
                    ? $amounts[0]
                    : implode("\n", array_map(static fn(int $amount): string => number_format($amount), $amounts));
                $rows1[]=[
                    $i===0 ? $sponsorIndex+1 : null,
                    $i===0 ? (string)($sponsor['sponsor_name'] ?? '') : null,
                    $i===0 ? $excelDate(is_string($sponsor['return_date'] ?? null) && $sponsor['return_date'] !== '' ? ($sponsor['original_joining_date'] ?? null) : (($sponsor['original_joining_date'] ?? null) ?: ($sponsor['entry_date'] ?? null))) : null,
                    $row['mother_name'] ?? '',
                    $row['orphan_name'] ?? '',
                    (int)($row['sponsorship_amount'] ?? 0),
                    (int)($row['services_amount'] ?? 0),
                    implode("\n",$types),
                    $donationAmountCell,
                    $row['entered_by'] ?? '',
                    $row['supervisor_name'] ?? '',
                    $i===0 ? $sponsorNote : null,
                    $i===0 ? $excelDate(is_string($sponsor['return_date'] ?? null)?$sponsor['return_date']:null) : null,
                    $i===0 && ($sponsor['mothers_count'] ?? null) !== null ? (int)$sponsor['mothers_count'] : null,
                ];
            }
            // Operator and supervisor remain independent row-level fields.
            // Sponsor notes are represented once in the merged L cell for this sponsor.
            foreach ($motherGroups as $indexes) {
                for ($j=1;$j<count($indexes);$j++) $rows1[$offset+$indexes[$j]][3]=null;
            }
            $excelRow+=$count;
        }

        $total1=[0=>'الإجمالي',5=>$sumSponsorship1,6=>$sumServices1,8=>$sumDonations1,'_styles'=>['A'=>114,'B'=>115,'C'=>115,'D'=>115,'E'=>116,'F'=>54,'G'=>54,'H'=>69,'I'=>41,'J'=>41,'K'=>41,'L'=>41,'M'=>41,'N'=>41]];
        $merges1[]='A'.$excelRow.':E'.$excelRow;

        $rows2=[];
        $sumSponsorship=0; $sumServices=0;
        foreach ($departures as $i=>$row) {
            $sumSponsorship+=(int)($row['sponsorship_amount_snapshot'] ?? 0);
            $sumServices+=(int)($row['services_amount_snapshot'] ?? 0);
            $rows2[]=[
                $i+1,
                is_numeric($row['file_number_snapshot'] ?? null) ? (int) $row['file_number_snapshot'] : ($row['file_number_snapshot'] ?? ''),
                $row['sponsor_name'] ?? '',
                $excelDate(is_string($row['departure_date'] ?? null)?$row['departure_date']:null),
                ($row['orphan_count_snapshot'] ?? null) === null ? null : (int)$row['orphan_count_snapshot'],
                (int)($row['sponsorship_amount_snapshot'] ?? 0),
                ($row['services_amount_snapshot'] ?? null) === null ? null : (int)$row['services_amount_snapshot'],
                $row['last_paid_month'] ?? '',
                implode("\n", array_filter([
                    trim((string)($row['reason'] ?? '')) !== '' ? 'سبب المغادرة: ' . trim((string)$row['reason']) : '',
                    trim((string)($row['notes'] ?? '')) !== '' ? 'ملاحظات: ' . trim((string)$row['notes']) : '',
                ], static fn(string $value): bool => $value !== '')),
            ];
        }
        $total=[0=>'المجموع',5=>$sumSponsorship,6=>$sumServices,'_styles'=>['A'=>114,'B'=>115,'C'=>115,'D'=>115,'E'=>116,'F'=>54,'G'=>54,'H'=>69,'I'=>41]];
        $merges2=['A'.(5+count($rows2)).':E'.(5+count($rows2))];
        $buildWorksheet($workDir.'/xl/worksheets/sheet1.xml',14,$rows1,$merges1,$monthTitle,$total1,207,['B','D','E','H','I','J','K','L','M'],[],['C','M'],['F','N']);
        $buildWorksheet($workDir.'/xl/worksheets/sheet2.xml',9,$rows2,$merges2,$monthTitle,$total,118,['C','H','I'],[],['D'],['B']);

        $dashboardStats = [
            'sponsors' => count($uniqueSponsorIds),
            'entries' => $entryCount,
            'departures' => count($rows2),
            'sponsorship' => $sumSponsorship1,
            'services' => $sumServices1,
            'donations' => $sumDonations1,
            'donation_count' => $donationRecordCount,
            'departure_sponsorship' => $sumSponsorship,
            'departure_services' => $sumServices,
        ];
        $buildDashboard = static function (string $path, array $stats, array $breakdown, string $monthInput): array {
            $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $dom = new DOMDocument('1.0', 'UTF-8');
            $worksheet = $dom->createElementNS($ns, 'worksheet');
            $dom->appendChild($worksheet);
            $views = $dom->createElementNS($ns, 'sheetViews');
            $view = $dom->createElementNS($ns, 'sheetView');
            $view->setAttribute('workbookViewId', '0');
            $view->setAttribute('rightToLeft', '1');
            $views->appendChild($view);
            $worksheet->appendChild($views);
            $format = $dom->createElementNS($ns, 'sheetFormatPr');
            $format->setAttribute('defaultRowHeight', '23');
            $worksheet->appendChild($format);

            $cols = $dom->createElementNS($ns, 'cols');
            foreach ([['min'=>1,'max'=>1,'width'=>36],['min'=>2,'max'=>2,'width'=>20],['min'=>3,'max'=>3,'width'=>34],['min'=>4,'max'=>4,'width'=>3],['min'=>5,'max'=>13,'width'=>12]] as $spec) {
                $col = $dom->createElementNS($ns, 'col');
                foreach ($spec as $key=>$value) $col->setAttribute($key, (string) $value);
                $col->setAttribute('customWidth', '1');
                $cols->appendChild($col);
            }
            $worksheet->appendChild($cols);
            $sheetData = $dom->createElementNS($ns, 'sheetData');
            $worksheet->appendChild($sheetData);

            $write = static function (int $rowNumber, array $values, float $height = 23) use ($dom, $ns, $sheetData): void {
                $row = $dom->createElementNS($ns, 'row');
                $row->setAttribute('r', (string) $rowNumber);
                $row->setAttribute('ht', (string) $height);
                $row->setAttribute('customHeight', '1');
                foreach ($values as $columnNumber=>$value) {
                    if ($value === null || $value === '') continue;
                    $letters = '';
                    $n = $columnNumber;
                    while ($n > 0) { $remainder = ($n - 1) % 26; $letters = chr(65 + $remainder) . $letters; $n = intdiv($n - 1, 26); }
                    $cell = $dom->createElementNS($ns, 'c');
                    $cell->setAttribute('r', $letters . $rowNumber);
                    if (is_int($value) || is_float($value)) {
                        $v = $dom->createElementNS($ns, 'v');
                        $v->appendChild($dom->createTextNode((string) $value));
                        $cell->appendChild($v);
                    } else {
                        $cell->setAttribute('t', 'inlineStr');
                        $is = $dom->createElementNS($ns, 'is');
                        $t = $dom->createElementNS($ns, 't');
                        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                        $t->appendChild($dom->createTextNode((string) $value));
                        $is->appendChild($t);
                        $cell->appendChild($is);
                    }
                    $row->appendChild($cell);
                }
                $sheetData->appendChild($row);
            };

            $write(1, [1=>'ملخص وإحصائيات كفلاء المنظمة'], 36);
            $write(2, [1=>'تقرير شهر ' . $monthInput . ' — لوحة متابعة مبنية على سجلات التقرير'], 28);
            $write(4, [1=>'المؤشر',2=>'القيمة',3=>'الوحدة / التوضيح'], 27);
            $metrics = [
                ['عدد الكفلاء', $stats['sponsors'], 'كفيل مميز'],
                ['عدد سجلات الكفالة الجديدة', $stats['entries'], 'يتيم / سجل'],
                ['عدد حالات المغادرة', $stats['departures'], 'حالة'],
                ['إجمالي مبالغ الكفالة الجديدة', $stats['sponsorship'], 'SDG'],
                ['إجمالي الخدمات للكفلاء الجدد', $stats['services'], 'SDG'],
                ['إجمالي التبرعات الأخرى', $stats['donations'], $stats['donation_count'] . ' عملية تبرع'],
                ['كفالات المغادرين (لقطة عند المغادرة)', $stats['departure_sponsorship'], 'SDG — لا تضاف لإجمالي الجدد'],
                ['خدمات المغادرين (لقطة عند المغادرة)', $stats['departure_services'], 'SDG — لا تضاف لإجمالي الجدد'],
            ];
            $rowNumber = 5;
            foreach ($metrics as $metric) {
                $write($rowNumber++, [1=>$metric[0],2=>(int)$metric[1],3=>$metric[2]], 25);
            }

            $donationHeaderRow = 15;
            $donationStartRow = 16;
            $write($donationHeaderRow, [1=>'تفصيل التبرعات الأخرى حسب النوع',2=>'المبلغ (SDG)',3=>'عدد العمليات'], 28);
            uasort($breakdown, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
            if ($breakdown === []) $breakdown = ['لا توجد تبرعات مسجلة'=>['amount'=>0,'count'=>0]];
            foreach ($breakdown as $type=>$item) {
                $write($rowNumber = $donationStartRow++, [1=>(string)$type,2=>(int)$item['amount'],3=>(int)$item['count']], 25);
            }
            $noteRow = max(38, $donationStartRow + 1);
            $write($noteRow, [1=>'ملاحظات منهجية',2=>'مبالغ المغادرين لقطات تاريخية منفصلة ولا تضاف إلى إجماليات الكفلاء الجدد.'], 36);

            $dimension = $dom->createElementNS($ns, 'dimension');
            $dimension->setAttribute('ref', 'A1:M' . $noteRow);
            $worksheet->insertBefore($dimension, $views);
            $merges = $dom->createElementNS($ns, 'mergeCells');
            foreach (['A1:M1','A2:M2','B'.$noteRow.':M'.$noteRow] as $range) {
                $merge = $dom->createElementNS($ns, 'mergeCell');
                $merge->setAttribute('ref', $range);
                $merges->appendChild($merge);
            }
            $merges->setAttribute('count', '3');
            $worksheet->appendChild($merges);
            if ($dom->save($path) === false) throw new RuntimeException('تعذر إنشاء لوحة الإحصائيات.');

            return [
                'bar_categories_start' => 8,
                'bar_categories_end' => 10,
                'pie_categories_start' => $donationStartRow === 16 ? 16 : 16,
                'pie_categories_end' => max(16, $donationStartRow - 1),
            ];
        };
        $dashboardChartRanges = $buildDashboard($workDir.'/xl/worksheets/sheet3.xml', $dashboardStats, $donationBreakdown, $monthInput);

        // Add genuine editable Excel charts (OOXML chart parts), not text-based bars.
        $chartNs = 'http://schemas.openxmlformats.org/drawingml/2006/chart';
        $drawingNs = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';
        $drawingRelNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $packageRelNs = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $chartDir = $workDir . '/xl/charts';
        $drawingDir = $workDir . '/xl/drawings';
        if (!is_dir($chartDir) && !mkdir($chartDir, 0700, true)) throw new RuntimeException('تعذر إنشاء مجلد الرسوم البيانية.');
        if (!is_dir($drawingDir) && !mkdir($drawingDir, 0700, true)) throw new RuntimeException('تعذر إنشاء مجلد لوحة الرسوم البيانية.');

        $sheetName = "'لوحة الإحصائيات'";
        $barCatFormula = $sheetName . '!$A$8:$A$10';
        $barValFormula = $sheetName . '!$B$8:$B$10';
        $pieCatFormula = $sheetName . '!$A$' . $dashboardChartRanges['pie_categories_start'] . ':$A$' . $dashboardChartRanges['pie_categories_end'];
        $pieValFormula = $sheetName . '!$B$' . $dashboardChartRanges['pie_categories_start'] . ':$B$' . $dashboardChartRanges['pie_categories_end'];

        $chartTitle = static function (string $title): string {
            $safe = htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            return '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr lang="ar-SA" sz="1500" b="1"><a:solidFill><a:srgbClr val="17365D"/></a:solidFill></a:defRPr></a:pPr><a:r><a:rPr lang="ar-SA" sz="1500" b="1"/><a:t>' . $safe . '</a:t></a:r><a:endParaRPr lang="ar-SA"/></a:p></c:rich></c:tx><c:overlay val="0"/></c:title>';
        };
        $barChartXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<c:chartSpace xmlns:c="' . $chartNs . '" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<c:lang val="ar-SA"/><c:style val="10"/><c:chart>' . $chartTitle('مقارنة المبالغ — SDG')
            . '<c:plotArea><c:layout/><c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>'
            . '<c:ser><c:idx val="0"/><c:order val="0"/><c:tx><c:v>المبالغ (SDG)</c:v></c:tx>'
            . '<c:spPr><a:solidFill><a:srgbClr val="168C8C"/></a:solidFill><a:ln><a:noFill/></a:ln></c:spPr>'
            . '<c:cat><c:strRef><c:f>' . htmlspecialchars($barCatFormula, ENT_XML1, 'UTF-8') . '</c:f></c:strRef></c:cat>'
            . '<c:val><c:numRef><c:f>' . htmlspecialchars($barValFormula, ENT_XML1, 'UTF-8') . '</c:f><c:numFmt formatCode="#,##0" sourceLinked="0"/></c:numRef></c:val>'
            . '<c:dLbls><c:showVal val="1"/><c:showLegendKey val="0"/><c:showCatName val="0"/></c:dLbls></c:ser>'
            . '<c:gapWidth val="65"/><c:axId val="910001"/><c:axId val="910002"/></c:barChart>'
            . '<c:catAx><c:axId val="910001"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:tickLblPos val="nextTo"/><c:crossAx val="910002"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/></c:catAx>'
            . '<c:valAx><c:axId val="910002"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:majorGridlines><c:spPr><a:ln w="6350"><a:solidFill><a:srgbClr val="D9E2F3"/></a:solidFill></a:ln></c:spPr></c:majorGridlines><c:numFmt formatCode="#,##0" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/><c:crossAx val="910001"/><c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx>'
            . '</c:plotArea><c:legend><c:legendPos val="b"/><c:layout/></c:legend><c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart><c:spPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:ln><a:solidFill><a:srgbClr val="D9E2F3"/></a:solidFill></a:ln></c:spPr></c:chartSpace>';

        $pieChartXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<c:chartSpace xmlns:c="' . $chartNs . '" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<c:lang val="ar-SA"/><c:style val="10"/><c:chart>' . $chartTitle('توزيع التبرعات الأخرى حسب النوع')
            . '<c:plotArea><c:layout/><c:pieChart><c:varyColors val="1"/><c:ser><c:idx val="0"/><c:order val="0"/>'
            . '<c:spPr><a:ln><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:prstDash val="solid"/></a:ln></c:spPr>'
            . '<c:cat><c:strRef><c:f>' . htmlspecialchars($pieCatFormula, ENT_XML1, 'UTF-8') . '</c:f></c:strRef></c:cat>'
            . '<c:val><c:numRef><c:f>' . htmlspecialchars($pieValFormula, ENT_XML1, 'UTF-8') . '</c:f><c:numFmt formatCode="#,##0" sourceLinked="0"/></c:numRef></c:val>'
            . '<c:dLbls><c:showPercent val="1"/><c:showLeaderLines val="1"/><c:showVal val="0"/><c:showCatName val="1"/></c:dLbls>'
            . '</c:ser><c:firstSliceAng val="270"/></c:pieChart></c:plotArea>'
            . '<c:legend><c:legendPos val="r"/><c:layout/></c:legend><c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart>'
            . '<c:spPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:ln><a:solidFill><a:srgbClr val="D9E2F3"/></a:solidFill></a:ln></c:spPr></c:chartSpace>';

        if (file_put_contents($chartDir . '/chart1.xml', $barChartXml) === false
            || file_put_contents($chartDir . '/chart2.xml', $pieChartXml) === false) {
            throw new RuntimeException('تعذر حفظ الرسوم البيانية.');
        }

        $drawingDom = new DOMDocument('1.0', 'UTF-8');
        $drawing = $drawingDom->createElementNS($drawingNs, 'xdr:wsDr');
        $drawing->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:r', $drawingRelNs);
        $drawingDom->appendChild($drawing);
        foreach ([[4,3,12,18,'rId1'],[4,19,12,35,'rId2']] as [$fromCol,$fromRow,$toCol,$toRow,$chartRid]) {
            $anchor = $drawingDom->createElementNS($drawingNs, 'xdr:twoCellAnchor');
            $from = $drawingDom->createElementNS($drawingNs, 'xdr:from');
            foreach (['col'=>$fromCol,'colOff'=>0,'row'=>$fromRow,'rowOff'=>0] as $tag=>$value) {
                $node = $drawingDom->createElementNS($drawingNs, 'xdr:' . $tag);
                $node->appendChild($drawingDom->createTextNode((string)$value));
                $from->appendChild($node);
            }
            $to = $drawingDom->createElementNS($drawingNs, 'xdr:to');
            foreach (['col'=>$toCol,'colOff'=>0,'row'=>$toRow,'rowOff'=>0] as $tag=>$value) {
                $node = $drawingDom->createElementNS($drawingNs, 'xdr:' . $tag);
                $node->appendChild($drawingDom->createTextNode((string)$value));
                $to->appendChild($node);
            }
            $anchor->appendChild($from);
            $anchor->appendChild($to);
            $frame = $drawingDom->createElementNS($drawingNs, 'xdr:graphicFrame');
            $frame->setAttribute('macro', '');
            $nv = $drawingDom->createElementNS($drawingNs, 'xdr:nvGraphicFramePr');
            $cNvPr = $drawingDom->createElementNS($drawingNs, 'xdr:cNvPr');
            $cNvPr->setAttribute('id', $chartRid === 'rId1' ? '2' : '3');
            $cNvPr->setAttribute('name', $chartRid === 'rId1' ? 'مقارنة المبالغ' : 'توزيع التبرعات');
            $nv->appendChild($cNvPr);
            $nv->appendChild($drawingDom->createElementNS($drawingNs, 'xdr:cNvGraphicFramePr'));
            $frame->appendChild($nv);
            // The drawing schema requires a complete CT_Transform2D here.
            // The twoCellAnchor supplies the visible chart geometry; the frame
            // transform uses DrawingML namespace children (not spreadsheetDrawing).
            $transform = $drawingDom->createElementNS($drawingNs, 'xdr:xfrm');
            $off = $drawingDom->createElementNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'a:off');
            $off->setAttribute('x', '0');
            $off->setAttribute('y', '0');
            $ext = $drawingDom->createElementNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'a:ext');
            $ext->setAttribute('cx', '0');
            $ext->setAttribute('cy', '0');
            $transform->appendChild($off);
            $transform->appendChild($ext);
            $frame->appendChild($transform);
            $graphic = $drawingDom->createElementNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'a:graphic');
            $graphicData = $drawingDom->createElementNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'a:graphicData');
            $graphicData->setAttribute('uri', $chartNs);
            $chart = $drawingDom->createElementNS($chartNs, 'c:chart');
            $chart->setAttributeNS($drawingRelNs, 'r:id', $chartRid);
            $graphicData->appendChild($chart);
            $graphic->appendChild($graphicData);
            $frame->appendChild($graphic);
            $anchor->appendChild($frame);
            $anchor->appendChild($drawingDom->createElementNS($drawingNs, 'xdr:clientData'));
            $drawing->appendChild($anchor);
        }
        if ($drawingDom->save($drawingDir . '/drawing3.xml') === false) throw new RuntimeException('تعذر حفظ مواضع الرسوم البيانية.');

        $drawingRels = new DOMDocument('1.0', 'UTF-8');
        $drawingRelsRoot = $drawingRels->createElementNS($packageRelNs, 'Relationships');
        $drawingRels->appendChild($drawingRelsRoot);
        foreach ([['rId1','../charts/chart1.xml'],['rId2','../charts/chart2.xml']] as [$id,$target]) {
            $rel = $drawingRels->createElementNS($packageRelNs, 'Relationship');
            $rel->setAttribute('Id', $id);
            $rel->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart');
            $rel->setAttribute('Target', $target);
            $drawingRelsRoot->appendChild($rel);
        }
        if (!is_dir($drawingDir . '/_rels')) mkdir($drawingDir . '/_rels', 0700, true);
        $drawingRels->save($drawingDir . '/_rels/drawing3.xml.rels');

        $sheetRelsDir = $workDir . '/xl/worksheets/_rels';
        if (!is_dir($sheetRelsDir)) mkdir($sheetRelsDir, 0700, true);
        $sheetRels = new DOMDocument('1.0', 'UTF-8');
        $sheetRelsRoot = $sheetRels->createElementNS($packageRelNs, 'Relationships');
        $sheetRels->appendChild($sheetRelsRoot);
        $sheetDrawingRel = $sheetRels->createElementNS($packageRelNs, 'Relationship');
        $sheetDrawingRel->setAttribute('Id', 'rId1');
        $sheetDrawingRel->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing');
        $sheetDrawingRel->setAttribute('Target', '../drawings/drawing3.xml');
        $sheetRelsRoot->appendChild($sheetDrawingRel);
        $sheetRels->save($sheetRelsDir . '/sheet3.xml.rels');

        $sheet3Path = $workDir . '/xl/worksheets/sheet3.xml';
        $sheet3Dom = new DOMDocument('1.0', 'UTF-8');
        $sheet3Dom->preserveWhiteSpace = false;
        if (!$sheet3Dom->load($sheet3Path)) throw new RuntimeException('تعذر إعادة قراءة لوحة الإحصائيات.');
        $sheet3Root = $sheet3Dom->documentElement;
        $drawingNode = $sheet3Dom->createElementNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'drawing');
        $drawingNode->setAttributeNS($drawingRelNs, 'r:id', 'rId1');
        $sheet3Root->appendChild($drawingNode);
        $sheet3Dom->save($sheet3Path);

        $typesPath = $workDir . '/[Content_Types].xml';
        $typesDom = new DOMDocument('1.0', 'UTF-8');
        $typesDom->preserveWhiteSpace = false;
        if (!$typesDom->load($typesPath)) throw new RuntimeException('تعذر تحديث أنواع مكونات الرسوم البيانية.');
        $typesNs = 'http://schemas.openxmlformats.org/package/2006/content-types';
        foreach ([
            ['/xl/drawings/drawing3.xml','application/vnd.openxmlformats-officedocument.drawing+xml'],
            ['/xl/charts/chart1.xml','application/vnd.openxmlformats-officedocument.drawingml.chart+xml'],
            ['/xl/charts/chart2.xml','application/vnd.openxmlformats-officedocument.drawingml.chart+xml'],
        ] as [$part,$contentType]) {
            $override = $typesDom->createElementNS($typesNs, 'Override');
            $override->setAttribute('PartName', $part);
            $override->setAttribute('ContentType', $contentType);
            $typesDom->documentElement->appendChild($override);
        }
        if ($typesDom->save($typesPath) === false) throw new RuntimeException('تعذر حفظ أنواع مكونات الرسوم البيانية.');

        // Register the dashboard as the first worksheet while retaining both original registers.
        $workbookPath=$workDir.'/xl/workbook.xml';
        // The source workbook has a fixed print area from its old data. Expand it to this report.
        $workbookPath=$workDir.'/xl/workbook.xml';
        $workbookDom=new DOMDocument('1.0','UTF-8');
        $workbookDom->preserveWhiteSpace=false;
        if (!$workbookDom->load($workbookPath)) throw new RuntimeException('تعذر تحديث إعدادات طباعة Excel.');
        $mainNs='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relsNs='http://schemas.openxmlformats.org/package/2006/relationships';
        $relationshipId = 'rId1';
        $relsPath = $workDir . '/xl/_rels/workbook.xml.rels';
        $relsDom = new DOMDocument('1.0', 'UTF-8');
        $relsDom->preserveWhiteSpace = false;
        if (!$relsDom->load($relsPath)) throw new RuntimeException('تعذر قراءة روابط أوراق Excel.');
        $maxRid = 0;
        foreach ($relsDom->getElementsByTagNameNS($relsNs, 'Relationship') as $relationship) {
            if (preg_match('/^rId(\d+)$/', $relationship->getAttribute('Id'), $ridMatch)) $maxRid = max($maxRid, (int) $ridMatch[1]);
        }
        $relationshipId = 'rId' . ($maxRid + 1);
        $dashboardRelationship = $relsDom->createElementNS($relsNs, 'Relationship');
        $dashboardRelationship->setAttribute('Id', $relationshipId);
        $dashboardRelationship->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet');
        $dashboardRelationship->setAttribute('Target', 'worksheets/sheet3.xml');
        $relsDom->documentElement->appendChild($dashboardRelationship);
        if ($relsDom->save($relsPath) === false) throw new RuntimeException('تعذر حفظ روابط أوراق Excel.');

        $typesPath = $workDir . '/[Content_Types].xml';
        $typesDom = new DOMDocument('1.0', 'UTF-8');
        $typesDom->preserveWhiteSpace = false;
        if (!$typesDom->load($typesPath)) throw new RuntimeException('تعذر قراءة أنواع مكونات Excel.');
        $typesNs = 'http://schemas.openxmlformats.org/package/2006/content-types';
        $dashboardOverride = $typesDom->createElementNS($typesNs, 'Override');
        $dashboardOverride->setAttribute('PartName', '/xl/worksheets/sheet3.xml');
        $dashboardOverride->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml');
        $typesDom->documentElement->appendChild($dashboardOverride);
        if ($typesDom->save($typesPath) === false) throw new RuntimeException('تعذر حفظ أنواع مكونات Excel.');

        $sheetsNode = $workbookDom->getElementsByTagNameNS($mainNs, 'sheets')->item(0);
        if (!$sheetsNode) throw new RuntimeException('قائمة أوراق Excel غير موجودة.');
        $maxSheetId = 0;
        foreach ($sheetsNode->getElementsByTagNameNS($mainNs, 'sheet') as $sheetNode) $maxSheetId = max($maxSheetId, (int) $sheetNode->getAttribute('sheetId'));
        $dashboardSheet = $workbookDom->createElementNS($mainNs, 'sheet');
        $dashboardSheet->setAttribute('name', 'لوحة الإحصائيات');
        $dashboardSheet->setAttribute('sheetId', (string) ($maxSheetId + 1));
        $dashboardSheet->setAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'r:id', $relationshipId);
        $sheetsNode->insertBefore($dashboardSheet, $sheetsNode->firstChild);
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
            if ($view instanceof DOMElement) $view->setAttribute('activeTab', '0');
        }
        if (in_array($reportType, ['new', 'departures'], true)) {
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'sheet') as $sheet) {
                if (!($sheet instanceof DOMElement)) continue;
                $sheetName = $sheet->getAttribute('name');
                if ($sheetName === 'لوحة الإحصائيات') {
                    $sheet->setAttribute('state', 'visible');
                    continue;
                }
                $isNewSheet = str_contains($sheetName, 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '2');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$N$' . (5 + count($rows1));
            } elseif ($definedName->getAttribute('localSheetId') === '1') {
                $definedName->textContent = "'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2));
            }
        }
        $hasDeparturePrintArea = false;
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement
                && $definedName->getAttribute('name') === '_xlnm.Print_Area'
                && $definedName->getAttribute('localSheetId') === '1') {
                $hasDeparturePrintArea = true;
                break;
            }
        }
        if (!$hasDeparturePrintArea) {
            $definedNames = $workbookDom->getElementsByTagNameNS($mainNs, 'definedNames')->item(0);
            if (!$definedNames) {
                $definedNames = $workbookDom->createElementNS($mainNs, 'definedNames');
                $calcPr = $workbookDom->getElementsByTagNameNS($mainNs, 'calcPr')->item(0);
                if ($calcPr) $workbookDom->documentElement->insertBefore($definedNames, $calcPr);
                else $workbookDom->documentElement->appendChild($definedNames);
            }
            $departurePrintArea = $workbookDom->createElementNS($mainNs, 'definedName');
            $departurePrintArea->setAttribute('name', '_xlnm.Print_Area');
            $departurePrintArea->setAttribute('localSheetId', '1');
            $departurePrintArea->appendChild($workbookDom->createTextNode("'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2))));
            $definedNames->appendChild($departurePrintArea);
        }
        // Inserting the dashboard at position zero shifts both register sheet indexes by one.
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement && $definedName->hasAttribute('localSheetId')) {
                $definedName->setAttribute('localSheetId', (string) ((int) $definedName->getAttribute('localSheetId') + 1));
            }
        }
        if ($workbookDom->save($workbookPath)===false) throw new RuntimeException('تعذر حفظ إعدادات طباعة Excel.');

        $output=new ZipArchive();
        if ($output->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('تعذر إنشاء ملف Excel النهائي.');
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative=substr($file->getPathname(),strlen($workDir)+1);
                if (!$output->addFile($file->getPathname(),str_replace(DIRECTORY_SEPARATOR,'/',$relative))) throw new RuntimeException('تعذر إضافة مكون إلى ملف Excel.');
            }
        }
        if (!$output->close()) throw new RuntimeException('تعذر إغلاق ملف Excel النهائي.');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="monthly-'.$reportType.'-'.$monthInput.'.xlsx"');
        header('Content-Length: '.filesize($tmp));
        readfile($tmp);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Monthly Data Entry XLSX export: '.$e->getMessage());
        echo 'تعذر إنشاء ملف Excel. راجع سجل أخطاء PHP.';
    } finally {
        @unlink($tmp);
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());
        @rmdir($workDir);
    }
    exit;
}
 . (5 + count($rows1));
            } elseif ($definedName->getAttribute('localSheetId') === '1') {
                $definedName->textContent = "'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2));
            }
        }
        $hasDeparturePrintArea = false;
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement
                && $definedName->getAttribute('name') === '_xlnm.Print_Area'
                && $definedName->getAttribute('localSheetId') === '1') {
                $hasDeparturePrintArea = true;
                break;
            }
        }
        if (!$hasDeparturePrintArea) {
            $definedNames = $workbookDom->getElementsByTagNameNS($mainNs, 'definedNames')->item(0);
            if (!$definedNames) {
                $definedNames = $workbookDom->createElementNS($mainNs, 'definedNames');
                $calcPr = $workbookDom->getElementsByTagNameNS($mainNs, 'calcPr')->item(0);
                if ($calcPr) $workbookDom->documentElement->insertBefore($definedNames, $calcPr);
                else $workbookDom->documentElement->appendChild($definedNames);
            }
            $departurePrintArea = $workbookDom->createElementNS($mainNs, 'definedName');
            $departurePrintArea->setAttribute('name', '_xlnm.Print_Area');
            $departurePrintArea->setAttribute('localSheetId', '1');
            $departurePrintArea->appendChild($workbookDom->createTextNode("'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2))));
            $definedNames->appendChild($departurePrintArea);
        }
        // Inserting the dashboard at position zero shifts both register sheet indexes by one.
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement && $definedName->hasAttribute('localSheetId')) {
                $definedName->setAttribute('localSheetId', (string) ((int) $definedName->getAttribute('localSheetId') + 1));
            }
        }
        if ($workbookDom->save($workbookPath)===false) throw new RuntimeException('تعذر حفظ إعدادات طباعة Excel.');

        $output=new ZipArchive();
        if ($output->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('تعذر إنشاء ملف Excel النهائي.');
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative=substr($file->getPathname(),strlen($workDir)+1);
                if (!$output->addFile($file->getPathname(),str_replace(DIRECTORY_SEPARATOR,'/',$relative))) throw new RuntimeException('تعذر إضافة مكون إلى ملف Excel.');
            }
        }
        if (!$output->close()) throw new RuntimeException('تعذر إغلاق ملف Excel النهائي.');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="monthly-'.$reportType.'-'.$monthInput.'.xlsx"');
        header('Content-Length: '.filesize($tmp));
        readfile($tmp);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Monthly Data Entry XLSX export: '.$e->getMessage());
        echo 'تعذر إنشاء ملف Excel. راجع سجل أخطاء PHP.';
    } finally {
        @unlink($tmp);
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());
        @rmdir($workDir);
    }
    exit;
}
 . (5 + count($rows1));
            } elseif ($definedName->getAttribute('localSheetId') === '1') {
                $definedName->textContent = "'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2));
            }
        }
        $hasDeparturePrintArea = false;
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement
                && $definedName->getAttribute('name') === '_xlnm.Print_Area'
                && $definedName->getAttribute('localSheetId') === '1') {
                $hasDeparturePrintArea = true;
                break;
            }
        }
        if (!$hasDeparturePrintArea) {
            $definedNames = $workbookDom->getElementsByTagNameNS($mainNs, 'definedNames')->item(0);
            if (!$definedNames) {
                $definedNames = $workbookDom->createElementNS($mainNs, 'definedNames');
                $calcPr = $workbookDom->getElementsByTagNameNS($mainNs, 'calcPr')->item(0);
                if ($calcPr) $workbookDom->documentElement->insertBefore($definedNames, $calcPr);
                else $workbookDom->documentElement->appendChild($definedNames);
            }
            $departurePrintArea = $workbookDom->createElementNS($mainNs, 'definedName');
            $departurePrintArea->setAttribute('name', '_xlnm.Print_Area');
            $departurePrintArea->setAttribute('localSheetId', '1');
            $departurePrintArea->appendChild($workbookDom->createTextNode("'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2))));
            $definedNames->appendChild($departurePrintArea);
        }
        // Inserting the dashboard at position zero shifts both register sheet indexes by one.
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement && $definedName->hasAttribute('localSheetId')) {
                $definedName->setAttribute('localSheetId', (string) ((int) $definedName->getAttribute('localSheetId') + 1));
            }
        }
        if ($workbookDom->save($workbookPath)===false) throw new RuntimeException('تعذر حفظ إعدادات طباعة Excel.');

        $output=new ZipArchive();
        if ($output->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('تعذر إنشاء ملف Excel النهائي.');
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative=substr($file->getPathname(),strlen($workDir)+1);
                if (!$output->addFile($file->getPathname(),str_replace(DIRECTORY_SEPARATOR,'/',$relative))) throw new RuntimeException('تعذر إضافة مكون إلى ملف Excel.');
            }
        }
        if (!$output->close()) throw new RuntimeException('تعذر إغلاق ملف Excel النهائي.');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="monthly-'.$reportType.'-'.$monthInput.'.xlsx"');
        header('Content-Length: '.filesize($tmp));
        readfile($tmp);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Monthly Data Entry XLSX export: '.$e->getMessage());
        echo 'تعذر إنشاء ملف Excel. راجع سجل أخطاء PHP.';
    } finally {
        @unlink($tmp);
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());
        @rmdir($workDir);
    }
    exit;
}
 . (5 + count($rows1));
            } elseif ($definedName->getAttribute('localSheetId') === '1') {
                $definedName->textContent = "'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2));
            }
        }
        $hasDeparturePrintArea = false;
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement
                && $definedName->getAttribute('name') === '_xlnm.Print_Area'
                && $definedName->getAttribute('localSheetId') === '1') {
                $hasDeparturePrintArea = true;
                break;
            }
        }
        if (!$hasDeparturePrintArea) {
            $definedNames = $workbookDom->getElementsByTagNameNS($mainNs, 'definedNames')->item(0);
            if (!$definedNames) {
                $definedNames = $workbookDom->createElementNS($mainNs, 'definedNames');
                $calcPr = $workbookDom->getElementsByTagNameNS($mainNs, 'calcPr')->item(0);
                if ($calcPr) $workbookDom->documentElement->insertBefore($definedNames, $calcPr);
                else $workbookDom->documentElement->appendChild($definedNames);
            }
            $departurePrintArea = $workbookDom->createElementNS($mainNs, 'definedName');
            $departurePrintArea->setAttribute('name', '_xlnm.Print_Area');
            $departurePrintArea->setAttribute('localSheetId', '1');
            $departurePrintArea->appendChild($workbookDom->createTextNode("'كفلاء طلعو2026'!" . '$A$1:$I$' . (5 + count($rows2))));
            $definedNames->appendChild($departurePrintArea);
        }
        // Inserting the dashboard at position zero shifts both register sheet indexes by one.
        foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'definedName') as $definedName) {
            if ($definedName instanceof DOMElement && $definedName->hasAttribute('localSheetId')) {
                $definedName->setAttribute('localSheetId', (string) ((int) $definedName->getAttribute('localSheetId') + 1));
            }
        }
        if ($workbookDom->save($workbookPath)===false) throw new RuntimeException('تعذر حفظ إعدادات طباعة Excel.');

        $output=new ZipArchive();
        if ($output->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('تعذر إنشاء ملف Excel النهائي.');
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative=substr($file->getPathname(),strlen($workDir)+1);
                if (!$output->addFile($file->getPathname(),str_replace(DIRECTORY_SEPARATOR,'/',$relative))) throw new RuntimeException('تعذر إضافة مكون إلى ملف Excel.');
            }
        }
        if (!$output->close()) throw new RuntimeException('تعذر إغلاق ملف Excel النهائي.');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="monthly-'.$reportType.'-'.$monthInput.'.xlsx"');
        header('Content-Length: '.filesize($tmp));
        readfile($tmp);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Monthly Data Entry XLSX export: '.$e->getMessage());
        echo 'تعذر إنشاء ملف Excel. راجع سجل أخطاء PHP.';
    } finally {
        @unlink($tmp);
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());
        @rmdir($workDir);
    }
    exit;
}
