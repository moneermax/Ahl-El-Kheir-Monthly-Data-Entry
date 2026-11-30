(() => {
 'use strict';
 const list = document.getElementById('departureBatchRows');
 if (!list) return;
 const base = list.querySelector('[data-departure-card]');
 if (!base) return;

 const reindex = () => {
  [...list.querySelectorAll('[data-departure-card]')].forEach((card, index) => {
   card.querySelector('.departure-card-number').textContent = String(index + 1);
   card.querySelectorAll('[name]').forEach(field => {
    field.name = field.name.replace(/^departures\[\d+\]/, 'departures[' + index + ']');
   });
   const remove = card.querySelector('[data-remove-departure]');
   if (remove) remove.disabled = list.querySelectorAll('[data-departure-card]').length === 1;
  });
 };

 const newCard = (index) => {
  const card = base.cloneNode(true);
  card.querySelectorAll('input,textarea').forEach(field => {
   if (field.type === 'checkbox' || field.type === 'radio') field.checked = false;
   else field.value = '';
  });
  card.querySelectorAll('select').forEach(select => { select.selectedIndex = 0; });
  card.querySelectorAll('[name]').forEach(field => {
   field.name = field.name.replace(/^departures\[\d+\]/, 'departures[' + index + ']');
  });
  card.querySelectorAll('details').forEach(details => details.remove());
  card.querySelectorAll('.departure-source-review').forEach(el => el.remove());
  return card;
 };

 const setField = (card, key, value) => {
  const field = card.querySelector('[name$="[' + key + ']"]');
  if (!field) return;
  const text = String(value ?? '');
  if (field.tagName === 'SELECT' && text && ![...field.options].some(option => option.value === text)) {
   const option = document.createElement('option');
   option.value = text;
   option.textContent = text + ' — راجع الاسم';
   field.append(option);
  }
  field.value = text;
 };

 const appendReview = (card, record) => {
  const payload = window.MDEWhatsAppParser.buildDepartureFormPayload(record);
  const fields = payload.fields;
  setField(card, 'sponsor_name', fields.sponsor);
  setField(card, 'file_number', fields.file);
  setField(card, 'departure_date', fields.date);
  setField(card, 'last_paid_month', fields.lastPaid);
  setField(card, 'orphan_count', fields.count);
  setField(card, 'sponsorship_amount', fields.sponsorship);
  setField(card, 'services_amount', fields.services);
  setField(card, 'entered_by', fields.entered);
  setField(card, 'supervisor_name', fields.supervisor);
  setField(card, 'reason', fields.reason);
  setField(card, 'notes', fields.notes);

  const warnings = [...new Set(record.warnings || [])];
  const review = document.createElement('tr');
  review.className = 'departure-source-row';
  review.dataset.departureSource = '';
  const reviewCell = document.createElement('td');
  reviewCell.colSpan = 13;
  if (warnings.length) {
   const warning = document.createElement('p');
   warning.className = 'small text-warning-emphasis mb-1';
   warning.textContent = warnings.join(' · ');
   reviewCell.append(warning);
  }
  const details = document.createElement('details');
  const summary = document.createElement('summary');
  summary.className = 'small';
  summary.textContent = 'النص الأصلي للسجل';
  const pre = document.createElement('pre');
  pre.className = 'small mb-0';
  pre.textContent = String(record.raw || '');
  details.append(summary, pre);
  reviewCell.append(details);
  review.append(reviewCell);
  card.after(review);
 };

 const replace = (records) => {
  list.replaceChildren();
  records.forEach((record, index) => {
   const card = newCard(index);
   list.append(card);
   appendReview(card, record);
  });
  if (!records.length) list.append(newCard(0));
  reindex();
 };

 list.addEventListener('click', event => {
  const button = event.target.closest('[data-remove-departure]');
  if (!button) return;
  const card = button.closest('[data-departure-card]');
  if (card) {
   if (card.nextElementSibling?.matches('[data-departure-source]')) card.nextElementSibling.remove();
   card.remove();
  }
  if (!list.querySelector('[data-departure-card]')) list.append(newCard(0));
  reindex();
 });

 const add = document.getElementById('departureAddBlank');
 if (add) add.addEventListener('click', () => {
  const card = newCard(list.querySelectorAll('[data-departure-card]').length);
  list.append(card);
  reindex();
  card.querySelector('input[name$="[sponsor_name]"]')?.focus();
 });

 reindex();
 window.MDEDepartureReview = { replace, addBlank: () => add?.click() };
})();
