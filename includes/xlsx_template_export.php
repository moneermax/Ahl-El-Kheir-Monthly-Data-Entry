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
            foreach ($wrapColumns as $wrapIndex => $wrapColumn) {
                $value = (string) ($values[$columnIndex($wrapColumn)] ?? '');
                if ($value === '') continue;
                $width = max(8.0, (float) ($effectiveColumnWidths[$wrapColumn] ?? 12));
                foreach (preg_split('/\R/u', $value) ?: [$value] as $line) {
                    $length = preg_match_all('/./us', $line, $unused);
                    if ($length === false) $length = strlen($line);
                    $estimatedLines = max($estimatedLines, (int) ceil(max(1, $length) / max(6, $width * 0.9)));
                }
            }
            $row->setAttribute('ht', (string) min(180, max(24, $estimatedLines * 18)));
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
        // Preserve the exact column widths from the supplied workbook template.
        // Only replace them when a caller explicitly provides a width map.
        $effectiveColumnWidths = $columnWidths;
        if ($effectiveColumnWidths === [] && $oldCols instanceof DOMElement) {
            foreach ($oldCols->childNodes as $originalCol) {
                if (!($originalCol instanceof DOMElement) || $originalCol->localName !== 'col') continue;
                $minCol = (int) $originalCol->getAttribute('min');
                $maxCol = (int) $originalCol->getAttribute('max');
                $originalWidth = (float) $originalCol->getAttribute('width');
                for ($columnNumber = $minCol; $columnNumber <= $maxCol; $columnNumber++) {
                    $effectiveColumnWidths[$columnName($columnNumber)] = $originalWidth;
                }
            }
        }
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
            foreach (['A','B','C'] as $col) if ($last>$first) $merges1[]=$col.$first.':'.$col.$last;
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
                    $i===0 ? $excelDate(is_string($sponsor['entry_date'] ?? null)?$sponsor['entry_date']:null) : null,
                    $row['mother_name'] ?? '',
                    $row['orphan_name'] ?? '',
                    (int)($row['sponsorship_amount'] ?? 0),
                    (int)($row['services_amount'] ?? 0),
                    implode("\n",$types),
                    $donationAmountCell,
                    $row['entered_by'] ?? '',
                    $row['supervisor_name'] ?? '',
                    $row['notes'] ?? '',
                ];
            }
            // Keep operator, supervisor and notes as independent editable cells on every record.
            // Do not merge or blank these row-level fields.
            foreach ($motherGroups as $indexes) {
                for ($j=1;$j<count($indexes);$j++) $rows1[$offset+$indexes[$j]][3]=null;
            }
            $excelRow+=$count;
        }

        $total1=[0=>'الإجمالي',5=>$sumSponsorship1,6=>$sumServices1,8=>$sumDonations1,'_styles'=>['A'=>114,'B'=>115,'C'=>115,'D'=>115,'E'=>116,'F'=>54,'G'=>54,'H'=>69,'I'=>41,'J'=>41,'K'=>41,'L'=>41]];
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
        // Keep the original template column widths on both register sheets.
        // Dynamic row heights and wrapping, not wider columns, accommodate long text.
        $buildWorksheet($workDir.'/xl/worksheets/sheet1.xml',12,$rows1,$merges1,$monthTitle,$total1,207,['B','D','E','H','I','J','K','L'],[],['C']);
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
        $buildDashboard = static function (string $path, array $stats, array $breakdown, string $monthInput): void {
            $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->formatOutput = false;
            $worksheet = $dom->createElementNS($ns, 'worksheet');
            $dom->appendChild($worksheet);
            $views = $dom->createElementNS($ns, 'sheetViews');
            $view = $dom->createElementNS($ns, 'sheetView');
            $view->setAttribute('workbookViewId', '0');
            $view->setAttribute('rightToLeft', '1');
            $views->appendChild($view);
            $worksheet->appendChild($views);
            $format = $dom->createElementNS($ns, 'sheetFormatPr');
            $format->setAttribute('defaultRowHeight', '24');
            $worksheet->appendChild($format);
            $cols = $dom->createElementNS($ns, 'cols');
            foreach ([['min'=>1,'max'=>1,'width'=>36],['min'=>2,'max'=>2,'width'=>20],['min'=>3,'max'=>3,'width'=>31],['min'=>4,'max'=>4,'width'=>3]] as $spec) {
                $col = $dom->createElementNS($ns, 'col');
                foreach ($spec as $key=>$value) $col->setAttribute($key, (string) $value);
                $col->setAttribute('customWidth', '1');
                $cols->appendChild($col);
            }
            $worksheet->appendChild($cols);
            $sheetData = $dom->createElementNS($ns, 'sheetData');
            $worksheet->appendChild($sheetData);

            // Add a restrained, professional dashboard palette to the workbook styles.
            $stylesPath = dirname($path) . '/../styles.xml';
            $stylesDom = new DOMDocument('1.0', 'UTF-8');
            $stylesDom->preserveWhiteSpace = false;
            if (!$stylesDom->load($stylesPath)) throw new RuntimeException('تعذر تحميل أنماط لوحة الإحصائيات.');
            $styleNs = $ns;
            $fonts = $stylesDom->getElementsByTagNameNS($styleNs, 'fonts')->item(0);
            $fills = $stylesDom->getElementsByTagNameNS($styleNs, 'fills')->item(0);
            $borders = $stylesDom->getElementsByTagNameNS($styleNs, 'borders')->item(0);
            $xfs = $stylesDom->getElementsByTagNameNS($styleNs, 'cellXfs')->item(0);
            if (!$fonts || !$fills || !$borders || !$xfs) throw new RuntimeException('بنية أنماط لوحة الإحصائيات غير مكتملة.');
            $addFont = static function (bool $bold, int $size, string $color) use ($stylesDom, $styleNs, $fonts): int {
                $font = $stylesDom->createElementNS($styleNs, 'font');
                if ($bold) $font->appendChild($stylesDom->createElementNS($styleNs, 'b'));
                $sz = $stylesDom->createElementNS($styleNs, 'sz'); $sz->setAttribute('val', (string)$size); $font->appendChild($sz);
                $clr = $stylesDom->createElementNS($styleNs, 'color'); $clr->setAttribute('rgb', 'FF'.$color); $font->appendChild($clr);
                $name = $stylesDom->createElementNS($styleNs, 'name'); $name->setAttribute('val', 'Aptos'); $font->appendChild($name);
                $fonts->appendChild($font);
                $fonts->setAttribute('count', (string)$fonts->childNodes->length);
                return $fonts->childNodes->length - 1;
            };
            $addFill = static function (string $color) use ($stylesDom, $styleNs, $fills): int {
                $fill = $stylesDom->createElementNS($styleNs, 'fill');
                $pattern = $stylesDom->createElementNS($styleNs, 'patternFill'); $pattern->setAttribute('patternType', 'solid');
                $fg = $stylesDom->createElementNS($styleNs, 'fgColor'); $fg->setAttribute('rgb', 'FF'.$color); $pattern->appendChild($fg);
                $bg = $stylesDom->createElementNS($styleNs, 'bgColor'); $bg->setAttribute('indexed', '64'); $pattern->appendChild($bg);
                $fill->appendChild($pattern); $fills->appendChild($fill);
                $fills->setAttribute('count', (string)$fills->childNodes->length);
                return $fills->childNodes->length - 1;
            };
            $fontTitle = $addFont(true, 18, 'FFFFFF');
            $fontSubtitle = $addFont(false, 10, '475569');
            $fontHeader = $addFont(true, 11, 'FFFFFF');
            $fontLabel = $addFont(true, 10, '1E293B');
            $fontValue = $addFont(true, 12, '0F3D5E');
            $fillNavy = $addFill('123B5D');
            $fillBlue = $addFill('176B87');
            $fillPale = $addFill('EAF2F7');
            $fillWhite = $addFill('FFFFFF');
            $fillAlt = $addFill('F4F7FA');
            $border = $stylesDom->createElementNS($styleNs, 'border');
            foreach (['left','right','top','bottom','diagonal'] as $edge) {
                $edgeNode = $stylesDom->createElementNS($styleNs, $edge);
                if ($edge === 'bottom') {
                    $edgeNode->setAttribute('style', 'thin');
                    $edgeColor = $stylesDom->createElementNS($styleNs, 'color'); $edgeColor->setAttribute('rgb', 'FFD7E1E8'); $edgeNode->appendChild($edgeColor);
                }
                $border->appendChild($edgeNode);
            }
            $borders->appendChild($border); $borders->setAttribute('count', (string)$borders->childNodes->length);
            $addXf = static function (int $font, int $fill, bool $center = false, bool $wrap = true) use ($stylesDom, $styleNs, $xfs): int {
                $xf = $stylesDom->createElementNS($styleNs, 'xf');
                $xf->setAttribute('numFmtId', '0'); $xf->setAttribute('fontId', (string)$font);
                $xf->setAttribute('fillId', (string)$fill); $xf->setAttribute('borderId', '1');
                $xf->setAttribute('applyFont', '1'); $xf->setAttribute('applyFill', '1');
                $xf->setAttribute('applyBorder', '1'); $xf->setAttribute('applyAlignment', '1');
                $alignment = $stylesDom->createElementNS($styleNs, 'alignment');
                $alignment->setAttribute('vertical', 'center');
                if ($center) $alignment->setAttribute('horizontal', 'center');
                if ($wrap) $alignment->setAttribute('wrapText', '1');
                $xf->appendChild($alignment); $xfs->appendChild($xf);
                $xfs->setAttribute('count', (string)$xfs->childNodes->length);
                return $xfs->childNodes->length - 1;
            };
            $styleTitle = $addXf($fontTitle, $fillNavy, true);
            $styleSubtitle = $addXf($fontSubtitle, $fillPale, false);
            $styleHeader = $addXf($fontHeader, $fillBlue, true);
            $styleLabel = $addXf($fontLabel, $fillPale, false);
            $styleValue = $addXf($fontValue, $fillWhite, true);
            $styleAlt = $addXf($fontLabel, $fillAlt, false);
            if ($stylesDom->save($stylesPath) === false) throw new RuntimeException('تعذر حفظ أنماط لوحة الإحصائيات.');

            $write = static function (int $rowNumber, array $values, float $height = 24) use ($dom, $ns, $sheetData, $styleTitle, $styleSubtitle, $styleHeader, $styleLabel, $styleValue, $styleAlt): void {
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
                    $cell->setAttribute('s', (string)(
                        $rowNumber === 1 ? $styleTitle :
                        ($rowNumber === 2 ? $styleSubtitle :
                        (($rowNumber === 4 || $rowNumber === 14) ? $styleHeader :
                        (($columnNumber === 2 && $rowNumber >= 5 && $rowNumber <= 12) ? $styleValue :
                        (($rowNumber >= 5 && $rowNumber <= 12) ? $styleLabel :
                        (($rowNumber >= 15 && $rowNumber % 2 === 0) ? $styleAlt : $styleLabel)))))
                    ));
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
            $write(1, [1=>'ملخص وإحصائيات كفلاء المنظمة'], 34);
            $write(2, [1=>'تقرير شهر ' . $monthInput . ' — الأرقام محسوبة مباشرة من سجلات التصدير'], 28);
            $write(4, [1=>'المؤشر',2=>'القيمة',3=>'الوحدة / التوضيح'], 28);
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
                $write($rowNumber++, [1=>$metric[0],2=>(int) $metric[1],3=>$metric[2]], 28);
            }
            $write($rowNumber + 1, [1=>'تفصيل التبرعات الأخرى حسب النوع',2=>'المبلغ (SDG)',3=>'عدد العمليات'], 29);
            $rowNumber += 2;
            uasort($breakdown, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
            $donationStartRow = $rowNumber;
            foreach ($breakdown as $type=>$item) {
                $write($rowNumber++, [$type, (int) $item['amount'], (int) $item['count']], 28);
            }
            $donationEndRow = max($donationStartRow, $rowNumber - 1);
            $write($rowNumber + 1, [1=>'ملاحظات منهجية',2=>'الأعداد والمبالغ مأخوذة من سجلات التقرير المحدد. مبالغ المغادرين لقطات تاريخية منفصلة ولا تضاف إلى إجماليات الكفلاء الجدد.'], 36);
            $dimension = $dom->createElementNS($ns, 'dimension');
            $dimension->setAttribute('ref', 'A1:D' . ($rowNumber + 1));
            $worksheet->insertBefore($dimension, $views);
            $merges = $dom->createElementNS($ns, 'mergeCells');
            foreach (['A1:D1','A2:D2','B'.($rowNumber + 1).':D'.($rowNumber + 1)] as $range) {
                $merge = $dom->createElementNS($ns, 'mergeCell');
                $merge->setAttribute('ref', $range);
                $merges->appendChild($merge);
            }
            $merges->setAttribute('count', '3');
            $worksheet->appendChild($merges);
            if ($dom->save($path) === false) throw new RuntimeException('تعذر إنشاء لوحة الإحصائيات.');

            // Native Excel charts (editable chart objects), not text-character bars.
            $sheetRelsDir = dirname($path) . '/_rels';
            if (!is_dir($sheetRelsDir) && !mkdir($sheetRelsDir, 0700, true)) throw new RuntimeException('تعذر إنشاء روابط لوحة الإحصائيات.');
            $sheetRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
                . '</Relationships>';
            file_put_contents($sheetRelsDir . '/sheet3.xml.rels', $sheetRels);

            $donationEndRow = max($donationStartRow, $rowNumber - 1);
            $barChart = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                . '<c:date1904 val="0"/><c:lang val="ar-SA"/><c:roundedCorners val="1"/><c:chart>'
                . '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1500" b="1"/></a:pPr><a:r><a:rPr lang="ar-SA" sz="1500" b="1"/><a:t>مقارنة المبالغ (جنيه سوداني)</a:t></a:r><a:endParaRPr lang="ar-SA"/></a:p></c:rich></c:tx><c:overlay val="0"/></c:title>'
                . '<c:autoTitleDeleted val="0"/><c:plotArea><c:layout/><c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>'
                . '<c:ser><c:idx val="0"/><c:order val="0"/><c:tx><c:v>القيمة (SDG)</c:v></c:tx>'
                . '<c:spPr><a:solidFill><a:schemeClr val="accent1"/></a:solidFill><a:ln><a:noFill/></a:ln></c:spPr>'
                . '<c:cat><c:strRef><c:f>'لوحة الإحصائيات'!$A$8:$A$10</c:f></c:strRef></c:cat>'
                . '<c:val><c:numRef><c:f>'لوحة الإحصائيات'!$B$8:$B$10</c:f><c:numFmt formatCode="#,##0" sourceLinked="0"/></c:numRef></c:val></c:ser>'
                . '<c:gapWidth val="65"/><c:overlap val="0"/><c:axId val="501001"/><c:axId val="501002"/></c:barChart>'
                . '<c:catAx><c:axId val="501001"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:tickLblPos val="nextTo"/><c:crossAx val="501002"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/></c:catAx>'
                . '<c:valAx><c:axId val="501002"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:majorGridlines/><c:numFmt formatCode="#,##0" sourceLinked="0"/><c:tickLblPos val="nextTo"/><c:crossAx val="501001"/><c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx>'
                . '</c:plotArea><c:legend><c:legendPos val="b"/><c:overlay val="0"/></c:legend><c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart><c:printSettings><c:headerFooter/><c:pageMargins b="0.5" l="0.5" r="0.5" t="0.5" header="0.2" footer="0.2"/><c:pageSetup/></c:printSettings></c:chartSpace>';
            $pieChart = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                . '<c:date1904 val="0"/><c:lang val="ar-SA"/><c:roundedCorners val="1"/><c:chart>'
                . '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1500" b="1"/></a:pPr><a:r><a:rPr lang="ar-SA" sz="1500" b="1"/><a:t>توزيع التبرعات الأخرى</a:t></a:r><a:endParaRPr lang="ar-SA"/></a:p></c:rich></c:tx><c:overlay val="0"/></c:title>'
                . '<c:plotArea><c:layout/><c:pieChart><c:varyColors val="1"/><c:ser><c:idx val="0"/><c:order val="0"/>'
                . '<c:cat><c:strRef><c:f>'لوحة الإحصائيات'!$A as the first worksheet while retaining both original registers.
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
                $isNewSheet = str_contains($sheet->getAttribute('name'), 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '1');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$L$' . (5 + count($rows1));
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
 . $donationStartRow . ':$A as the first worksheet while retaining both original registers.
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
                $isNewSheet = str_contains($sheet->getAttribute('name'), 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '1');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$L$' . (5 + count($rows1));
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
 . $donationEndRow . '</c:f></c:strRef></c:cat>'
                . '<c:val><c:numRef><c:f>'لوحة الإحصائيات'!$B as the first worksheet while retaining both original registers.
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
                $isNewSheet = str_contains($sheet->getAttribute('name'), 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '1');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$L$' . (5 + count($rows1));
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
 . $donationStartRow . ':$B as the first worksheet while retaining both original registers.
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
                $isNewSheet = str_contains($sheet->getAttribute('name'), 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '1');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$L$' . (5 + count($rows1));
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
 . $donationEndRow . '</c:f><c:numFmt formatCode="#,##0" sourceLinked="0"/></c:numRef></c:val>'
                . '<c:dLbls><c:showLegendKey val="0"/><c:showVal val="0"/><c:showCatName val="1"/><c:showSerName val="0"/><c:showPercent val="1"/><c:showLeaderLines val="1"/></c:dLbls>'
                . '</c:ser><c:firstSliceAng val="270"/></c:pieChart></c:plotArea><c:legend><c:legendPos val="r"/><c:overlay val="0"/></c:legend><c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart><c:printSettings><c:headerFooter/><c:pageMargins b="0.5" l="0.5" r="0.5" t="0.5" header="0.2" footer="0.2"/><c:pageSetup/></c:printSettings></c:chartSpace>';
            $chartsDir = dirname($path) . '/../charts';
            $drawingsDir = dirname($path) . '/../drawings';
            if (!is_dir($chartsDir) && !mkdir($chartsDir, 0700, true)) throw new RuntimeException('تعذر إنشاء ملفات الرسوم البيانية.');
            if (!is_dir($drawingsDir) && !mkdir($drawingsDir, 0700, true)) throw new RuntimeException('تعذر إنشاء لوحة الرسوم البيانية.');
            file_put_contents($chartsDir . '/chart1.xml', $barChart);
            file_put_contents($chartsDir . '/chart2.xml', $pieChart);
            $drawing = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<xdr:twoCellAnchor><xdr:from><xdr:col>4</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>14</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>18</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:graphicFrame macro=""><xdr:nvGraphicFramePr><xdr:cNvPr id="2" name="مقارنة المبالغ"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr><xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart r:id="rId1"/></a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>'
                . '<xdr:twoCellAnchor><xdr:from><xdr:col>4</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>19</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>14</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>36</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:graphicFrame macro=""><xdr:nvGraphicFramePr><xdr:cNvPr id="3" name="توزيع التبرعات"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr><xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart r:id="rId2"/></a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor></xdr:wsDr>';
            file_put_contents($drawingsDir . '/drawing1.xml', $drawing);
            file_put_contents($drawingsDir . '/_rels/drawing1.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="../charts/chart1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="../charts/chart2.xml"/></Relationships>');
            $sheetDom = new DOMDocument('1.0', 'UTF-8'); $sheetDom->preserveWhiteSpace = false;
            if (!$sheetDom->load($path)) throw new RuntimeException('تعذر ربط الرسوم بلوحة الإحصائيات.');
            $drawingNode = $sheetDom->createElementNS($ns, 'drawing');
            $drawingNode->setAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'r:id', 'rId1');
            $sheetDom->documentElement->appendChild($drawingNode);
            if ($sheetDom->save($path) === false) throw new RuntimeException('تعذر حفظ روابط الرسوم البيانية.');
        };
        $buildDashboard($workDir.'/xl/worksheets/sheet3.xml', $dashboardStats, $donationBreakdown, $monthInput);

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
                $isNewSheet = str_contains($sheet->getAttribute('name'), 'جدد');
                $sheet->setAttribute('state', ($reportType === 'new') === $isNewSheet ? 'visible' : 'hidden');
            }
            foreach ($workbookDom->getElementsByTagNameNS($mainNs, 'workbookView') as $view) {
                if ($view instanceof DOMElement) $view->setAttribute('activeTab', $reportType === 'new' ? '0' : '1');
            }
        }
        foreach ($workbookDom->getElementsByTagNameNS($mainNs,'definedName') as $definedName) {
            if (!($definedName instanceof DOMElement) || $definedName->getAttribute('name') !== '_xlnm.Print_Area') continue;
            if ($definedName->getAttribute('localSheetId') === '0') {
                $definedName->textContent = "'كفلاء جدد2026'!" . '$A$1:$L$' . (5 + count($rows1));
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
