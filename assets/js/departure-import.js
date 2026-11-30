(() => {
 'use strict';
 const panel = document.querySelector('[data-whatsapp-import][data-profile="departure"]');
 if (!panel) return;
 const input = document.getElementById('whatsappMessage');
 const analyze = document.getElementById('whatsappAnalyze');
 const load = document.getElementById('whatsappLoadDepartures');
 const details = document.getElementById('whatsappDetails');
 const status = document.getElementById('whatsappStatus');
 let records = [];

 analyze.addEventListener('click', () => {
  const raw = String(input.value || '').trim();
  if (!raw) {
   records = [];
   load.disabled = true;
   details.textContent = '';
   status.textContent = 'الصق رسالة واتساب أولاً.';
   return;
  }
  const Parser = window.MDEWhatsAppParser;
  const contextDate = '';
  records = Parser.splitDepartures(raw, contextDate);
  load.disabled = records.length === 0;
  const warnings = records.reduce((total, record) => total + (record.warnings || []).length, 0);
  details.textContent = records.length
   ? 'تم اكتشاف ' + records.length + ' سجل مغادرة مستقل' + (warnings ? '، مع ' + warnings + ' تنبيهات للمراجعة.' : '.')
   : 'لم يتم التعرف على سجلات مغادرة. راجع تنسيق الرسالة.';
  status.textContent = records.length
   ? 'التحليل لا يحفظ أي بيانات. اضغط تحميل جميع السجلات لعرضها معاً ومراجعتها.'
   : '';
 });

 load.addEventListener('click', () => {
  if (!records.length || !window.MDEDepartureReview) return;
  window.MDEDepartureReview.replace(records);
  status.textContent = 'تم تحميل ' + records.length + ' سجلات في النموذج. راجع كل بطاقة وصحح أي تنبيه قبل الحفظ.';
  document.getElementById('departureBatchRows')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
 });
})();
