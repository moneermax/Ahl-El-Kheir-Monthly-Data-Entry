# Ahl El Kheir — Monthly Data Entry

A standalone Arabic RTL application for recording sponsors, mothers, orphans, monthly sponsorships, other donations, sponsor departures, and monthly reports.

**This is a separate local-only project.** It has its own Git repository, directory, and MariaDB database (\`ahl_el_kheir_monthly_data\`). It does not load or modify the original Ahl El Kheir management system.

## Local setup (Linux Mint + XAMPP)

1. Clone this repository into its own web directory, for example \`/opt/lampp/htdocs/MonthlyDataEntry\`.
2. Ensure the dedicated database \`ahl_el_kheir_monthly_data\` exists in the XAMPP MariaDB server.
3. Import the schema once:
   \`\`\`bash
   /opt/lampp/bin/mysql -u root ahl_el_kheir_monthly_data < database/schema.sql
   \`\`\`
   If your MariaDB root account has a password, add \`-p\`.
4. Copy \`config/database.example.php\` to \`config/database.php\` and set the local connection details. For the default XAMPP setup, host is \`127.0.0.1\`, port \`3306\`, database \`ahl_el_kheir_monthly_data\`, user \`root\`, and password is empty.
5. Install the PDF dependency:
   \`\`\`bash
   composer install
   \`\`\`
6. Open \`http://localhost/MonthlyDataEntry/\`.

The application opens directly at its entry page. There is no login system, as requested for this local-only tool. Keep Apache bound to localhost and do not expose this directory to the public internet.

## Features

- Register a new sponsor or add sponsorships to an existing sponsor, with optional sponsor file number and sponsor type (individual or internal tree). The entry page displays the most recently created sponsor master record (highest sponsor ID) prominently in a red alert immediately before the entry register heading, so the operator can resume the source list without confusing it with the latest monthly row for an existing sponsor. The indicator is database-backed and does not depend on the browser session.
- Enter multiple mothers for one sponsor, with one or more orphans under each mother.
- Each orphan belongs to one mother; one mother can have multiple orphans.
- Each sponsor/orphan relationship is stored separately, so one sponsor can sponsor multiple orphans and one orphan can have more than one sponsor.
- Record monthly sponsorship and service amounts per sponsorship. When a source gives a combined family total, split it into per-orphan amounts and ensure the per-orphan values add back to the supplied total.
- Search by sponsor, mother, or orphan and edit master data or a specific monthly entry from the data-management page. Operator and supervisor are edited once per saved submission group and applied to all orphan rows in that group. Deletion is available separately for one monthly entry, one sponsor/orphan relationship, and an empty sponsor master record; dependent records are protected and deletion snapshots are audited.
- Record one or more other donations against the exact sponsor/orphan sponsorship. Older sponsor-level donation records remain readable and included in totals.
- The new-sponsorship entry form follows the October Excel register layout in a full-browser-width table on the entry page (management and report pages retain the standard 1200px content width): sponsor number/name, joining date, mother, orphan, sponsorship, services, other-donation type/value, operator, supervisor, and notes. Sponsor-level cells are visually merged across all orphan rows, and each mother's cell is merged across that mother's orphans. Orphans remain one row each so their amounts are individually editable. Sponsor type and optional file number sit inside the sponsor cell; optional other donations are entered in the matching Excel columns. The WhatsApp import panel, combined-total allocation/checks, existing-sponsor workflow, and original save/database structure are preserved.
- Record departures in a completely separate workflow and table. Each row owns its sponsor-name/file snapshots and departure facts; it does not look up, create, update, deactivate, or end a sponsor-registration record or sponsorship relationship. The sponsor-registration entry page never reads departure records, and deleting a sponsor registration cannot delete or alter departure history. The page uses the New Sponsors visual language with a muted burgundy accent and responsive review cards. Orphan count and services are optional source fields; blank values remain NULL.
- Paste WhatsApp messages into either workflow. Parsing is browser-local, does not send text externally, and never saves by itself. Entry imports retain their existing record-by-record flow. Departure imports have one load action that places every parsed record into a single editable review list; the user reviews/corrects all cards and saves the batch once. Departure matching never consults sponsor registration. Exact duplicates are checked against the full departure-owned snapshot fields and date; the same name on a different date or with different details remains valid.
- WhatsApp extraction is deterministic and conservative. The parser is separated from the DOM adapters and retains each record's original source text. Entry records can be loaded for review with missing joining dates, which remain mandatory before saving. Departure records can be reviewed even when fields are missing; sponsor name, departure date, and sponsorship amount must be completed before saving, while orphan count and services remain optional. Departure reason and supplementary notes are stored and reported separately. Supported formats and regression cases are documented in docs/WHATSAPP_PARSER.md.
- Monthly reports include a dedicated new-sponsor register. Each new sponsor receives one sequential number for the selected month, with mothers and orphans grouped under the sponsor, joining date, file number/type, sponsor-level sponsorship and service totals, operator, and supervisor. The register is included in the on-screen report and PDF, XLSX, and CSV exports.
- Monthly reports and PDF, XLSX, and CSV exports.

## Database

The SQL installation script is database/schema.sql. It creates the dedicated schema and tables using InnoDB, utf8mb4, foreign keys where workflows are related, integer SDG amounts, and restrictive deletes to preserve history. The departure table deliberately has no foreign key to sponsor registration. Application requests never execute DDL.

For an existing installation, apply each applicable migration in database/migrations exactly once, in version order, using the dedicated ahl_el_kheir_monthly_data database. Migration 003 adds the audit log used by data-management edits; migration 014 separates departure records from sponsor registration.

Main tables:
- \`mde_sponsors\`
- \`mde_mothers\`
- \`mde_orphans\`
- \`mde_sponsorships\`
- \`mde_monthly_sponsorship_entries\`
- \`mde_monthly_other_donations\`
- \`mde_sponsor_departures\`
- \`mde_change_log\`
- \`mde_schema_version\`

## CSV reference files

The two original CSV files are retained under \`reference-csv/\` without importing their rows. They are reference material only; the application database starts with its schema and new entries. The shared “بواسطة” and supervisor choices are maintained in `includes/reference_options.php` and reused across entry, departure, and data-management pages. The new-sponsor form uses native selects inside the horizontally scrollable register and lets the operator add a missing operator or supervisor; additions are persisted separately in `mde_personnel_options` and do not merge the two roles. Other pages retain the Bootstrap dropdown controls backed by hidden form values. The combined supervisor cell from the source CSV is not treated as an individual person.

## Requirements

- PHP 8.2+ with PDO MySQL and ZipArchive.
- MariaDB 10.4+ or compatible MySQL.
- Composer (installs TCPDF for PDF exports).

## Reporting rules

- A report month is stored as the first calendar day of that month.
- Sponsorship, service, and other-donation values belong to an explicit report month.
- A sponsor is classified as new only in the month containing that sponsor's earliest recorded sponsorship start date. The new-sponsor register includes all of that sponsor's family relationships, not only relationships that began on the exact earliest start date.
- Departures are reported by their actual departure date and are independent historical snapshots. They never change current or future sponsor registrations or sponsorship relationships.
- Historical monthly entries remain reportable after a sponsorship ends.
- Amounts are integer SDG units; no floating-point arithmetic is used.

For existing installations, apply migrations 004 through 011 in their documented order. Migrations 012 and 013 are historical follow-up migrations: apply both, in order, only on databases that previously applied migration 012; migration 013 restores strict monthly uniqueness. Do not apply migration 012 alone as the final schema state. Apply migration 014_separate_departure_workflow.sql after the other migrations applicable to the installation. Migration 014 backfills departure name/file snapshots, then drops the old sponsor foreign key and sponsor_id column without deleting, merging, or rewriting departure rows. Apply migration 015_returning_sponsors.sql once after migration 014. Migration 015 adds original joining date, return date, and mothers count to sponsor records and creates a metadata-only archive for return messages that do not match a departure snapshot. It does not add a relationship to the independent departure table. Before applying migration 010, run database/maintenance/audit_monthly_duplicate_entries.sql; it must return zero rows. Do not delete or merge returned rows automatically. Fresh installations receive the latest database/schema.sql.



**Returning sponsors:** A WhatsApp message with an explicit `تاريخ الرجوع` and `عدد الأمهات` creates a new sponsor master record rather than reusing or changing the old one. When its name/file matches a departure snapshot, the original joining date is copied from the earliest historical sponsorship start date. If no departure snapshot matches, only identity and return metadata are placed in `mde_sponsor_return_archives`; no mothers, orphans, payments, or sponsorship links are archived. Departure snapshots remain read-only. Existing installations must apply migration 015 once after migration 014.

Three dates stay separate for a returning sponsor: the **original joining date** (earliest historical `mde_sponsorships.start_date`, never typed or parsed), the **return date** (`تاريخ الرجوع`), and the **monthly entry date** (the entry form's date cell, defaulting to the return date). A `تاريخ الانضمام` line inside a return message is shown for review only and never becomes the entry date. Further rules:

- Each sponsor group in a multi-sponsor batch has its own return date and mothers count; the batch collector reads them from that group.
- A departure snapshot with no sponsorship history in this system is saved with an unknown (NULL) original joining date and a metadata-only archive row, instead of guessing.
- Several historical masters with the same name (and file, when given) stop the save. Masters created by an earlier return are later episodes of the same identity: their stored original joining date is reused.
- Submitting the same return again (same name, file and return date) is refused instead of creating a second master.
- Later ordinary monthly entries for a returned sponsor go to the newest return master of that name and file. Its explicit mothers count is not recalculated from the form.

Tests: `node tests/whatsapp-import.test.cjs` (parser), `tests/whatsapp-batch-dom.test.cjs` (real importer scripts in jsdom against a running copy), and `tests/returning-sponsors.integration.php` (MariaDB end to end: saving, rollback, reports, CSV, PDF, XLSX). The last two describe their setup in their headers; the integration test only runs against a database whose name ends in `_test` because it erases its data.

## Privacy and separation

This repository is private. The CSV reference folder is denied direct HTTP access by Apache. Database credentials are ignored by Git. The application does not read or write the original management system's database, sessions, permissions, or workflows.


**Departure workflow separation:** Existing installations must apply database/migrations/014_separate_departure_workflow.sql once after their other applicable migrations. Back up the database first. The migration backfills any missing name/file snapshots, then removes the live sponsor-registration relationship. It preserves every departure row and does not modify sponsor registrations or sponsorship relationships.


- Same-month duplicate detection on the new-sponsor page remains visible as a review warning, but saving is idempotent. An existing sponsor+orphan+report-month allocation with identical sponsorship and service amounts is skipped; it is not inserted again. If the amounts differ, the entire submission is rejected without changing any row, and the operator must review/correct the existing record explicitly from data management. Existing multiple rows for the same key also stop the submission for manual reconciliation. Identical other-donation lines are counted by sponsorship, report month, date, type, and amount so re-importing the same message does not add them again. Migration 010 enforces the unique sponsor+orphan+report-month key at database level. Each prior row also has a confirmed delete action that removes only that monthly entry and writes an audit snapshot. Sponsor, mother, orphan, and sponsorship relationship records are retained, and other donations are always preserved when deleting a monthly entry.
