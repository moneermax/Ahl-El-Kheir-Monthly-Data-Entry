# WhatsApp Parser Architecture and Regression Tests

## Purpose and safety contract

The WhatsApp import is a local, deterministic parser. It does not send message text to an AI service or any external endpoint. Parsing never saves records. The original pasted message is retained on every parsed record so the operator can review the source when extraction is incomplete.

The parser must prefer an explicit warning over inventing a sponsor, family relationship, amount, or date. A parsed record is not considered safe to load merely because the parser returned an object.

## Architecture

The implementation is split into two browser modules:

1. `assets/js/whatsapp-parser.js` contains pure parsing and form-payload logic. It has no DOM dependency and exposes `window.MDEWhatsAppParser`.
2. `assets/js/whatsapp-import.js` owns the page controls, review queue, DOM adapter, and save/next-record session handling. It calls the parser module and applies its prepared payload to the existing entry form.
3. `includes/whatsapp_import.php` loads the parser before the DOM integration script. Both scripts use file modification timestamps for cache busting.

The parser stages are:

- Normalize Arabic-Indic/Persian digits and common Arabic spelling variants for matching, without rewriting the stored source message.
- Split explicitly labelled sponsor records.
- Extract a labelled sponsor name, or a safe unlabelled first-line sponsor candidate when no family label has appeared.
- Detect mother boundaries and attach orphan names to the appropriate family. It supports both mother-first and the existing orphan-first layouts.
- Extract amounts, services, file number, date, operator, supervisor, and recognized supplementary notes independently.
- Retain unrecognized lines as warnings and keep the original raw message.
- Build a form payload containing scalar fields, family/orphan arrays, expected totals, and per-orphan allocation results.
- Pass that payload through a small adapter contract. The browser adapter writes the actual controls and rebuilds the dynamic family/orphan rows; tests exercise the same payload/population contract with a recording adapter.

## Supported input patterns

### Names and family structure

- Sponsor labels: `الكفيل`, `الكفيلة`, `الكافل`, `الكافلة`, and `اسم الكفيل/الكافلة` variants.
- Entry sponsor type is classified as a tree only from an explicit tree marker/token, a tree-file heading, or an explicit type label. A note that merely mentions a tree WhatsApp group does not change an individual sponsor's type.
- An unlabelled sponsor name on the first meaningful line is accepted only when it looks like a person/entity name and appears before family labels.
- Mother labels include `الأم`, `الام`, `اسم الأم`, `الوالدة`, and spelling variants.
- Orphan labels include `الأيتام`, `الايتام`, `اليتيم`, `الطفل`, `الأطفال`, and spelling variants.
- Orphans can be on the same line as the label, on subsequent lines, or numbered with slash, hyphen, dot, or underscore separators.
- Multiple mothers and multiple orphans per mother are supported. A mother may be followed by a numbered orphan continuation list even when the `الأيتام` label is not repeated; numbered single-word Arabic names are valid in that family context.
- A bare continuation line is treated as an orphan only when it resembles a multi-word Arabic name. A numbered continuation line (for example `2-ميعاد`, `3-محمد`, or `٥.عادل`) may be a single-word Arabic name and is accepted while an orphan list is open. Ambiguous unnumbered lines are not force-classified.
- Emoji and common punctuation around names are tolerated.

### Amounts and file numbers

- Western, Arabic-Indic, and Persian numerals are normalized.
- Commas, Arabic thousands separators, dots, and spaces are accepted as amount separators.
- Sponsorship and services are extracted separately, including the compact `10000خدمات` form.
- File labels include `رقم الملف`, `ملف`, and the phrase `رجعت لملفها 24`.
- A total is distributed only when it divides evenly across all extracted orphans. Otherwise its per-orphan values remain blank for manual allocation and the existing expected-total validation remains authoritative.

### Dates

- Supported explicit formats include `YYYY-MM-DD`, `DD/MM/YYYY`, and `DD-MM-YYYY`.
- Arabic month names such as `3نوفمبر` and `3 نوفمبر` are supported.
- If the year is absent, it is taken only from a valid selected entry date or a unique full/shared date in the departure message. The parser never uses the computer's current year as an implicit fallback.
- If no valid context year exists, the date remains unresolved, a warning is shown, and the record cannot be loaded into the form.
- Calendar-invalid dates are rejected.

### Operator and supervisor

- Operator labels include `عن طريق`, `بواسطة`, `إدخال بواسطة`, and spelling variants.
- Supervisor labels include `مشرف`, `مشرفه`, `مشرفة`, and `مشرفه ح` / `مشرفة ح`. The role marker `ح` is not included in the supervisor's name.
- Operator and supervisor are independent fields.
- In a multi-sponsor message, a field is applied as a shared message-level value only when exactly one occurrence exists in the complete message and that occurrence is in the trailing message footer. If multiple occurrences exist, the parser preserves each sponsor record's own value. A missing shared value never overwrites a record-level value.

## Departure-message parsing

Departure messages use a separate segmentation path; the entry parser remains independent.

- Headings such as ⛔كفلاء طلعو⛔, إلغاء كفالة, and لستة مغادرة نوفمبر are message context, never sponsor names. A standalone ⛔ is an explicit record boundary: it flushes the current sponsor before the next record.
- Numbered lines using Western, Arabic-Indic, or Persian digits, such as 1• اسم الكفيل, ١. اسم الكفيل, 1/ اسم الكفيل, 1／ اسم الكفيل, and attached-number names such as 1سجود سيف الدين, start records only when the text after the number/separator is a plausible Arabic sponsor name. The number is removed from the saved sponsor name. Amount pairs such as 100.000/20.000 and dates such as 31/10/2026 cannot start records. Repeated or skipped sequence numbers do not merge or discard records.
- A standalone cancellation message starts at the first unlabelled Arabic sponsor-name line after its title and file heading.
- Numeric file headings such as ملف 25, ملف 24, and ملف 2026 carry forward until the next file heading. A file number written inside a sponsor's block belongs to that sponsor. Descriptive headings such as ملف العين والغين رجال, ملف الهاء, ملف الألف نساء, and ملف حرف ص ض ط ظ ق ف ك ل نساء are group headings, not sponsor names or numeric file IDs. ملف 2024 is preserved literally when supplied; it is not silently changed to 24.
- `ملف الشجرة` establishes a tree section for the following tree record(s). A mention such as `داخل قروب الشجرة رجال` is explanatory text and does not reclassify an individual sponsor.
- A tree marker such as ملف الشجرة establishes a tree section and preserves the supplied standalone amount as sponsorship. Orphan count and services are optional for every departure record, not only tree records; absent values remain blank/NULL. A standalone tree amount (for example 2000) is sponsorship. A separately supplied service fee is extracted independently.
- A single unlabelled departure date at the end of a message is shared across records when it is the only date candidate. Spaces around date separators are accepted. Repeated identical record dates are also safe to share. Conflicting dates are never merged.
- Arabic month names use the selected departure-date year. When a message contains explicit `اخر سداد` labels, otherwise-unlabelled month-only lines in other records are interpreted as last-payment values. A range such as `سبتمبر/اكتوبر` is stored as the latest month in the single-month database field (October here), while the original wording is retained in notes. Without that message-level cue, an unlabelled month remains ambiguous.
- Amount labels may be directly adjacent to their values, for example `الكفالة62000` and `خدمات8000`. Unlabelled slash pairs such as `100.000/20.000`, `27.000/2000`, and `28000/2000` are interpreted as sponsorship/services.
- Departure lists may contain unnumbered sponsor blocks separated by blank lines. A new plausible sponsor name after a blank line starts a new record; standalone four-digit file identifiers are carried as file context, and a four-digit suffix on a sponsor-name line is treated as that record's file number.
- A compact departure line such as `كفاله 10000/خدمات 2000/يتيم` supplies sponsorship, services, and a singular orphan count of 1.
- Departure counts accept both `عدد الأيتام: 1` and `يتيم 1` / `الايتام 2`. Compact departure amounts written before the label, such as `20000كفاله` and `2000خدمات`, populate the corresponding amount fields. `آخر دفعيه أكتوبر` is accepted as a last-payment month; these recognized values are not repeated in notes.
- Unlabelled explanatory lines are retained in departure notes. Clearly marked reason phrases, including طلعت بعجز, طلعت بدون عجز, اعتذرت, اعتذر عن الكفالة, and تأخر السداد, are classified into the separate reason field. The original raw message remains attached to every parsed record.
- File headings are read only when they occupy their own line; a mention of another file inside a note must not silently change the record's file context.
- Standalone departure status phrases such as `غير متاح`, `ما داخل قروب`, and `ماداخل قروب` are retained as explanatory notes, not treated as sponsor names or unexplained parser residue.
- The complete six-sponsor message beginning `⛔كفلاء طلعو⛔` is a fixed regression case. It verifies file 25 for sponsors 1–3, file 24 for sponsors 4–5, the tree section for sponsor 6, the shared 31/10/2026 departure date, slash-pair amounts, month-only last-payment values, and blank tree count/services. Missing values remain blank.

The workbook and messages contain two source discrepancies that are deliberately not auto-corrected: one message says file `2024` where the October workbook row shows file `24`, and one tree-message name says `محمد عثمان جمعة` where the October workbook row shows `الطيب عثمان جمعه`. The parser preserves the text actually pasted. These require human reconciliation, not fuzzy name/file substitution.

## Review and failure behaviour

- Missing sponsor, mother, or orphan data prevents loading an entry record. If those names are present but the joining date is absent, the entry can still be loaded for review; the date is cleared, called out for manual entry, and remains mandatory before saving. Every parsed departure is loaded for review, including records with missing names or dates; the user corrects them before saving. Departure name, date, and sponsorship amount are required. Orphan count and services are optional for all departure records.
- Numbered orphan continuation lines accept Arabic-Indic or Western digits, optional punctuation (for example `٢. الاسم` or `٣ الاسم`), and indentation. These prefixes are removed from the stored orphan name.
- Missing or ambiguous values remain blank; the parser does not invent replacements. A blank tree service fee is distinct from an explicit zero and is saved as NULL.
- Recognized supplementary instructions such as `أي مبلغ إضافي` (including common spelling variants) are preserved in notes, not interpreted as money or names. Unrecognized non-empty lines are surfaced in the warning area. The original message remains in the textarea and in each parsed record for review.
- In the entry workflow, if an operator/supervisor name does not match exactly one available dropdown option, the dropdown is cleared and the value is copied into notes for manual review. In the departure workflow, an unmatched parsed personnel value is retained as a selectable review option. A stale previously selected person must never be silently retained.
- Departure reason and notes are separate fields in the review form, database, on-screen report, CSV, PDF, and Excel exports. For an inline line such as ما داخل قروب السبب عايز مهله, the reason is extracted while the preceding group-status text remains in notes. Historical combined notes are not automatically split because their boundaries cannot be inferred reliably.
- Departure import never searches or matches sponsor registration records. Sponsor name and file number are copied as snapshots into the independent departure table; duplicate checks use departure-owned values only.
- The departure import has two clear stages: analyze the pasted text, then use one load action to place all detected records into the same editable card list used for manual entry. Each card can be edited or removed; one Save action submits the complete batch atomically.
- Departure records do not have existing/new sponsor modes, sponsor IDs, sponsor creation, sponsor deactivation, or sponsorship-ending actions. Deleting a sponsor in the registration management page does not delete departure history.
- Departure duplicate protection compares the full departure-owned snapshot for the same normalized sponsor name and exact departure date, including nullable last-paid/count/services fields, amounts, personnel, reason, and notes. A repeated name alone is not a duplicate; different dates or differing details remain valid.
- The departure page retains the New Sponsors page's visual language with a muted burgundy accent. Manual and imported records share one card-based review list; cards are responsive and never require horizontal scrolling.
- The departure table is independent of sponsor registration and is not affected by sponsor deletion or later registration changes.
- A tested departure payload builder preserves reason and notes as separate values.

## Departure workflow data separation

The departure workflow owns the mde_sponsor_departures table. It stores sponsor name and file number as snapshots and has no sponsor_id column or foreign key to mde_sponsors. Departure save, reports, exports, and sponsor deletion must never query or mutate sponsor-registration tables; sponsor registration and monthly entry must never read departure records.

Existing installations apply database/migrations/014_separate_departure_workflow.sql once. It backfills any missing name/file snapshots from the old relationship, then drops the foreign key and legacy sponsor_id column. Back up the database first. The migration preserves every departure row.

The parser regression corpus includes the seven supplied November message patterns (15 expected records): Arabic-Indic numbering, unnumbered records separated by file changes, descriptive letter/group headings, explicit stop markers, shared dates, status-based reasons, and separate group notes. Run node tests/whatsapp-import.test.cjs from the repository root.

## Known limitations

- Multiple departure records are split using explicit numbered names, standalone ⛔ separators, and clear file-heading transitions. Multiple unnumbered names in the same file section without a separator or reliable boundary remain ambiguous and require manual correction.
- An unlabelled sponsor is accepted only at the beginning of a record, before family labels. A name appearing after an orphan/mother label is not guessed to be a sponsor.
- A bare orphan continuation is accepted only when it resembles a multi-word Arabic name. One-word or ambiguous continuation lines require a label or manual correction.
- Dates without a year require a valid selected entry date or an unambiguous full/shared departure date in the same message.
- Shared message-level fields are identified conservatively by unique occurrence and trailing position. If the source does not make shared-vs-record-specific intent clear, review the result before saving.
- Equal allocation is not inferred when a total has a remainder or the per-orphan amount conflicts with the stated combined total.

## Regression test corpus

Run from the repository root:

```bash
node tests/whatsapp-import.test.cjs
```

The suite covers the historical cases and the exact reported failure, including:

- Labelled and unlabelled sponsor names.
- Mother-first and orphan-first layouts, multiple mothers, multiple orphans, numbered orphans, same-line names, and unindented continuation names.
- Arabic and Western numerals, comma/dot/space thousands separators, combined sponsorship and services, and compact `10000خدمات`.
- Arabic label spelling variants, file-number phrases, explicit and month-name dates, and unresolved dates without context.
- Operator/supervisor variants, independent values, shared trailing values, and preservation of per-record values when no shared footer exists.
- Multiple sponsor segmentation and isolation of one sponsor's family/amount fields from the next.
- Missing optional values, unrecognized-line warnings, and preservation of raw text.
- Mixed-format previous-month departure messages, shared final departure dates, last-payment month ranges, and October workbook-derived tree rows with absent/present service fees and absent/explicit-zero orphan counts.
- The exact complete six-sponsor departure message supplied on 2026-11-11, including its file-heading transitions, shared date, separate sponsor amounts, last-paid month ranges, unavailable-contact status, and tree record with omitted count/services.
- Responsive departure layout contracts: no fixed 1280px/1180px minimum widths, viewport-fitting single and batch layouts, and labelled stacked cards at mobile widths.
- The form payload and the adapter calls used to populate sponsor, file, date, operator, supervisor, notes, families, orphan names, amount allocations, and totals.

JavaScript syntax checks:

```bash
node --check assets/js/whatsapp-parser.js
node --check assets/js/whatsapp-import.js
```

PHP syntax checks for the affected PHP templates:

```bash
php -l includes/whatsapp_import.php
php -l pages/entry.php
```

The automated form-adapter test is not a substitute for a live browser test. A browser verification must still confirm the generated dynamic rows and dropdown labels on the actual entry page before claiming end-to-end UI verification.


## Arabic empty child-list label and sponsor spelling regression — 2026-11-11

The New Sponsors parser regression reported on 2026-11-11 was fixed in commit d912bc68178a97c66f7b38f52f5afde21f3c0614 (PR #2). The parser now accepts the common sponsor-label spelling الكفيله as well as الكفيلة, including sponsor-record splitting. An empty child-list label such as الاطفال: no longer closes the orphan-list context; following numbered names, including single-word names, are extracted as children.

Regression input:

    الكفيله :ريان الحافظ عبدالرحمن
     الام :رحاب يحي موسي
     الاطفال:
    1-عبدالكريم
     2-مزن
     3-محسن
     الكفاله :30.000
    الخدمات :6000
    التاريخ :11/11/2026
    🤍
    عن طريق لمياء
    مشرفه ح ميساء

Expected extraction: sponsor ريان الحافظ عبدالرحمن; mother رحاب يحي موسي; children عبدالكريم, مزن, محسن; sponsorship 30000; services 6000; date 2026-11-11; operator لمياء; supervisor ميساء. Automated parser regression checks passed, and the user confirmed that the browser form populated correctly after pulling the merge and hard-refreshing.

Scope clarification: label normalization is shared, but empty child-list continuation is part of the entry/family extraction path. Departure records use their own segmentation and extraction workflow; this regression is not a blanket departure-parser fix.
