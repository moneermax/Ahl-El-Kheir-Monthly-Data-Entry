// Drives the real entry page and importer scripts in a DOM (jsdom): paste a
// two-sponsor return message, Analyze, Load, edit one group, and collect the
// batch exactly as the Save button would. Nothing is saved by this test.
//
//   (one-off) mkdir -p /tmp/jsd && cd /tmp/jsd && npm i jsdom@24
//   NODE_PATH=/tmp/jsd/node_modules MDE_TEST_BASE_URL=http://127.0.0.1:8080/ \
//     node tests/whatsapp-batch-dom.test.cjs [payload-output.json]
//
// The optional output file can be passed to tests/returning-sponsors.integration.php
// as MDE_TEST_BATCH_PAYLOAD to save the browser-collected batch end to end.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const base = (process.env.MDE_TEST_BASE_URL || 'http://127.0.0.1:8080/').replace(/\/?$/, '/');
const root = path.join(__dirname, '..');
const scripts = ['assets/js/person-dropdown.js', 'assets/js/whatsapp-parser.js', 'assets/js/whatsapp-import.js', 'assets/js/entry-register.js'];

const message = `الكفيل: أحمد محمد أحمد الناير
الأم: التومه ادم محمد
اليتيم: عبدالمنطلب
المبلغ: 10000
خدمات: 2000
تاريخ الرجوع: 18/12/2026
عدد الأمهات: 1
ملف: 2024
بواسطة: ساره
المشرف: مها

الكفيل: محمد عبدالله احمد
الأم: فاطمة محمد
اليتيم: عمر محمد
المبلغ: 15000
خدمات: 3000
تاريخ الرجوع: 15/12/2026
عدد الأمهات: 2
ملف: 2025
تاريخ الانضمام: 15/03/2024
بواسطة: ساره
المشرف: مها

الكفيل: كفيل عادي في الدفعة
الأم: أم الدفعة
اليتيم: يتيم الدفعة
المبلغ: 5000
التاريخ: 10/12/2026
بواسطة: ساره
المشرف: مها`;

async function loadPage() {
  const html = await (await fetch(base + 'index.php?page=entry')).text();
  const dom = new JSDOM(html, { url: base + 'index.php?page=entry', runScripts: 'outside-only' });
  const { window } = dom;
  window.confirm = () => true;
  window.fetch = async () => ({ ok: true, json: async () => ({ duplicates: [] }) });
  window.HTMLElement.prototype.scrollIntoView = () => {};
  for (const file of scripts) window.eval(fs.readFileSync(path.join(root, file), 'utf8'));
  window.document.dispatchEvent(new window.Event('DOMContentLoaded'));
  return window;
}
const typeInto = (window, el, value) => { el.value = value; el.dispatchEvent(new window.Event('input', { bubbles: true })); };

(async () => {
  // ---- Batch: three sponsors, two of them returning --------------------------------
  const window = await loadPage();
  const $ = (s) => window.document.querySelector(s);
  const $$ = (s) => [...window.document.querySelectorAll(s)];
  $('#whatsappMessage').value = message;
  $('#whatsappAnalyze').click();
  assert.equal($('#whatsappApply').disabled, false, 'Analyze enables loading for three valid sponsors');
  assert.equal(window.document.querySelectorAll('#families .orphan-row').length, 1, 'Analyze alone does not change the form (nothing loaded or saved)');
  $('#whatsappApply').click();
  assert.equal($('#entryForm').dataset.batchMode, '1', 'three sponsors load in batch mode');

  const groups = [...new Set($$('#families .orphan-row').map((r) => r.dataset.sponsorGroup))];
  assert.equal(groups.length, 3, 'one sponsor group per sponsor');
  const groupField = (g, key) => $$(`#families .orphan-row[data-sponsor-group="${g}"]`)[0].querySelector(`[data-field="${key}"]`);
  assert.deepEqual(groups.map((g) => groupField(g, 'returnDate').value), ['2026-12-18', '2026-12-15', ''], 'each group shows its own return date');
  groups.forEach((g) => { const cell = groupField(g, 'returnDate').closest('td'); assert.ok(cell.classList.contains('return-cell') && cell.contains(groupField(g, 'mothersCount')), 'return date and mothers count share the return column of their own group'); assert.equal(cell.previousElementSibling, groupField(g, 'date').closest('td'), 'return column sits right after the joining-date column'); });
  assert.equal($$('#returnDate').length + $$('#mothersCount').length, 0, 'batch groups carry no shared return-field ids');
  assert.deepEqual(groups.map((g) => groupField(g, 'mothersCount').value), ['1', '2', ''], 'each group shows its own mothers count');
  assert.deepEqual(groups.map((g) => groupField(g, 'date').value), ['2026-12-18', '2026-12-15', '2026-12-10'], 'entry date: return date for returns, message date for the ordinary sponsor; the joining date in the message is not used');
  const note = (g) => groupField(g, 'date').closest('td').querySelector('[data-return-date-note]');
  assert.ok(note(groups[0]) && note(groups[1]) && !note(groups[2]), 'returning groups explain that the date cell is the monthly entry date; ordinary group has no note');
  assert.match(note(groups[1]).textContent, /2024-03-15/, 'the joining date written in the message is shown for review only');
  assert.deepEqual(groups.map((g) => groupField(g, 'entered').value), ['ساره', 'ساره', 'ساره'], 'operator is selected in every group');
  assert.deepEqual(groups.map((g) => groupField(g, 'supervisor').value), ['مها', 'مها', 'مها'], 'supervisor is selected in every group');

  // Editing one group must not touch another.
  typeInto(window, groupField(groups[1], 'returnDate'), '2026-12-16');
  typeInto(window, groupField(groups[1], 'mothersCount'), '4');
  assert.equal(groupField(groups[0], 'returnDate').value, '2026-12-18', 'editing sponsor B does not change sponsor A');
  assert.equal(groupField(groups[0], 'mothersCount').value, '1', 'editing sponsor B count does not change sponsor A');
  // Clearing both return fields on a group removes the note; restoring brings it back.
  typeInto(window, groupField(groups[1], 'returnDate'), ''); typeInto(window, groupField(groups[1], 'mothersCount'), '');
  assert.equal(note(groups[1]), null, 'note disappears when a group is no longer a return');
  typeInto(window, groupField(groups[1], 'returnDate'), '2026-12-16'); typeInto(window, groupField(groups[1], 'mothersCount'), '4');
  assert.ok(note(groups[1]), 'note returns with the return fields');

  // Removing the first orphan row of a one-orphan group is refused; add one then remove the first to move the sponsor cells.
  const firstRow = $$(`#families .orphan-row[data-sponsor-group="${groups[0]}"]`)[0];
  firstRow.querySelector('.add-orphan').click();
  const rowsA = $$(`#families .orphan-row[data-sponsor-group="${groups[0]}"]`);
  rowsA[1].querySelector('.orphan-name').value = 'يتيم إضافي';
  rowsA[1].querySelector('.orphan-amount').value = '0';
  rowsA[0].querySelector('.remove-orphan').click();
  assert.equal(groupField(groups[0], 'returnDate').value, '2026-12-18', 'return fields move with the sponsor cells when the first row is removed');
  $$(`#families .orphan-row[data-sponsor-group="${groups[0]}"]`)[0].querySelector('.orphan-name').value = 'عبدالمنطلب';
  $$(`#families .orphan-row[data-sponsor-group="${groups[0]}"]`)[0].querySelector('.orphan-amount').value = '10000';
  $$(`#families .orphan-row[data-sponsor-group="${groups[0]}"]`)[0].querySelector('.orphan-services').value = '2000';

  const submit = new window.Event('submit', { bubbles: true, cancelable: true });
  $('#entryForm').dispatchEvent(submit);
  assert.equal(submit.defaultPrevented, false, 'batch passes client-side checks: ' + $('#whatsappStatus').textContent);
  const payload = JSON.parse($('#whatsappBatchPayload').value);
  assert.equal(payload.length, 3);
  assert.deepEqual(payload.map((r) => [r.sponsor_name, r.file_number, r.entry_date, r.return_date, r.mothers_count]), [
    ['أحمد محمد أحمد الناير', '2024', '2026-12-18', '2026-12-18', '1'],
    ['محمد عبدالله احمد', '2025', '2026-12-15', '2026-12-16', '4'],
    ['كفيل عادي في الدفعة', '', '2026-12-10', '', ''],
  ], 'batch collector reads each sponsor\'s metadata from its own group');
  assert.deepEqual(payload.map((r) => [r.entered_by, r.supervisor_name]), [['ساره', 'مها'], ['ساره', 'مها'], ['ساره', 'مها']], 'operator and supervisor are collected for every sponsor');
  assert.deepEqual(payload[0].families, [{ mother_name: 'التومه ادم محمد', orphans: [{ name: 'عبدالمنطلب', amount: '10000', services: '2000', donations: [] }] }]);
  if (process.argv[2]) fs.writeFileSync(process.argv[2], JSON.stringify(payload));

  // Client-side check: a return date without a mothers count is blocked before posting.
  typeInto(window, groupField(groups[1], 'mothersCount'), '');
  const blocked = new window.Event('submit', { bubbles: true, cancelable: true });
  $('#entryForm').dispatchEvent(blocked);
  assert.equal(blocked.defaultPrevented, true, 'missing mothers count blocks the batch in the browser');

  // ---- Single sponsor return --------------------------------------------------------
  const single = await loadPage();
  const s$ = (s) => single.document.querySelector(s);
  s$('#whatsappMessage').value = message.split('\n\n')[1];
  s$('#whatsappAnalyze').click();
  s$('#whatsappApply').click();
  assert.notEqual(s$('#entryForm').dataset.batchMode, '1', 'one sponsor uses the single form');
  assert.equal(s$('#returnDate').value, '2026-12-15');
  assert.equal(s$('#mothersCount').value, '2');
  assert.equal(s$('#entryDate').value, '2026-12-15', 'single return: entry date is the return date, not the joining date written in the message');
  assert.ok(s$('#entryDate').closest('td').querySelector('[data-return-date-note]'), 'single return: date cell explains it is the monthly entry date');
  typeInto(single, s$('#returnDate'), ''); typeInto(single, s$('#mothersCount'), '');
  assert.equal(s$('#entryDate').closest('td').querySelector('[data-return-date-note]'), null, 'single: clearing return fields removes the note');

  // ---- Single ordinary sponsor: unchanged workflow --------------------------------------
  const plain = await loadPage();
  const p$ = (s) => plain.document.querySelector(s);
  p$('#whatsappMessage').value = message.split('\n\n')[2];
  p$('#whatsappAnalyze').click();
  p$('#whatsappApply').click();
  assert.equal(p$('#returnDate').value, '');
  assert.equal(p$('#mothersCount').value, '');
  assert.equal(p$('#entryDate').value, '2026-12-10');
  assert.equal(p$('#entryDate').closest('td').querySelector('[data-return-date-note]'), null, 'ordinary sponsor: no return note');
  assert.equal(p$('#enteredBy').value, 'ساره');

  console.log('WhatsApp batch DOM tests passed.');
})().catch((error) => { console.error(error); process.exit(1); });
