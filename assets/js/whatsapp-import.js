(() => {
'use strict';
const $ = (selector, root=document) => root.querySelector(selector);
const Parser = window.MDEWhatsAppParser;
if (!Parser) throw new Error('WhatsApp parser module was not loaded.');

function set(el,value) {
 if (!el || value === undefined || value === null) return false;
 el.value=value;
 el.dispatchEvent(new Event('input',{bubbles:true}));
 el.dispatchEvent(new Event('change',{bubbles:true}));
 return true;
}
function clear(el) {
 if (!el) return;
 el.value='';
 el.dispatchEvent(new Event('input',{bubbles:true}));
 el.dispatchEvent(new Event('change',{bubbles:true}));
}
function clearPerson(select) { if(!select)return; select.value=''; const root=select.closest('[data-person-dropdown]'); if(root){const placeholder=root.querySelector('[data-person-dropdown-option][data-value=""]'); if(placeholder){root.querySelector('[data-person-dropdown-toggle]').textContent=placeholder.textContent.trim();root.querySelectorAll('[data-person-dropdown-option]').forEach(option=>{const active=option===placeholder;option.classList.toggle('active',active);option.setAttribute('aria-checked',active?'true':'false');});}} select.dispatchEvent(new Event('input',{bubbles:true}));select.dispatchEvent(new Event('change',{bubbles:true})); }
function normalizeName(value) {
 return String(value||'').replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[أإآ]/g,'ا').replace(/ى/g,'ي').replace(/ة/g,'ه').replace(/\u0640/g,'').replace(/\s+/g,' ').trim().toLowerCase();
}
function matchingSponsorOptions(select,name) {
 if(!select||!name)return [];
 const wanted=normalizeName(name);
 return [...select.options].filter(option=>option.value&&!option.disabled&&normalizeName(option.textContent.replace(/—.*$/,'').trim())===wanted);
}
window.MDEWhatsAppImportHelpers={matchingSponsorOptions,normalizePersonnelName};
function normalizePersonnelName(name) { const normalized=normalizeName(name); return normalized==='هناء خلف الله'?'هناء':normalized; }
function choose(select,name) {
 if (!select || !name) return false;
 const wanted=normalizePersonnelName(name);
 if (select.matches('[data-person-dropdown-value]')) {
  const root=select.closest('[data-person-dropdown]');
  if(!root){
   const matches=[...select.options].filter(option=>option.value&&normalizeName(option.value)===wanted);
   if(matches.length!==1)return false;
   select.value=matches[0].value;
   select.dispatchEvent(new Event('change',{bubbles:true}));
   return true;
  }
  const matches=[...root.querySelectorAll('[data-person-dropdown-option]')].filter(option=>option.dataset.value&&normalizeName(option.dataset.value)===wanted);
  if(matches.length!==1)return false;
  select.value=matches[0].dataset.value;
  root.querySelector('[data-person-dropdown-toggle]').textContent=matches[0].textContent.trim();
  root.querySelectorAll('[data-person-dropdown-option]').forEach(option=>{const active=option===matches[0];option.classList.toggle('active',active);option.setAttribute('aria-checked',active?'true':'false');});
  select.dispatchEvent(new Event('change',{bubbles:true}));
  return true;
 }
 const matches=matchingSponsorOptions(select,name);
 if(matches.length!==1)return false;
 select.value=matches[0].value;
 select.dispatchEvent(new Event('change',{bubbles:true}));
 return true;
}
function applyEntry(record) {
 const payload=Parser.buildEntryFormPayload(record);
 const successfulFields={};
 const result=Parser.populateEntryForm(payload,{
  setField(field,value) {
   let success=false;
   if(field==='sponsor') {
    success=set($('#sponsorName'),value);
   } else if(field==='file') {
    const fileInput=$('#entryForm').elements.file_number;
    if(value!=='')success=set(fileInput,value);
    else {clear(fileInput);success=true;}
   }
   else if(field==='type') success=value?set($('#sponsorType'),value):true;
   else if(field==='date') {success=set($('#entryDate'),value);if(!value)clear($('#entryDate'));}
   else if(field==='entered') {success=value?choose($('#enteredBy'),value):false;if(!success)clearPerson($('#enteredBy'));}
   else if(field==='supervisor') {success=value?choose($('#supervisorName'),value):false;if(!success)clearPerson($('#supervisorName'));}
   else if(field==='notes') success=set($('#entryNotes'),value);
   successfulFields[field]=success;
   return success;
  },
  fieldWasSet(field){return !!successfulFields[field];},
  setFamilies(families) {
   const container=$('#families');
   container.innerHTML='';
   const orphanRows=[];
   families.forEach((family,index)=>{
    $('#addFamily').click();
    const block=container.querySelectorAll('.family-block')[index];
    if(!block)return;
    set($('.mother-name',block),family.mother);
    const rows=container.querySelectorAll('.orphan-row[data-family="'+block.dataset.family+'"]');
    const first=rows[0];
    if(family.orphans.length)set($('.orphan-name',first),family.orphans[0]);
    orphanRows.push(first);
    for(let i=1;i<family.orphans.length;i++){
     $('.add-orphan',block).click();
     const current=container.querySelectorAll('.orphan-row[data-family="'+block.dataset.family+'"]');
     const row=current[current.length-1];
     set($('.orphan-name',row),family.orphans[i]);
     orphanRows.push(row);
    }
   });
   this.orphanRows=orphanRows;
  },
  setAmounts(data) {
   (this.orphanRows||[]).forEach((row,index)=>{
    row.querySelector('.orphan-amount').value=data.sponsorshipAllocation?data.sponsorshipAllocation[index]:(data.expectedSponsorship!==''?'':'');
    row.querySelector('.orphan-services').value=data.expectedServices!==''?(data.servicesAllocation?data.servicesAllocation[index]:''):'0';
   });
   set($('#expectedSponsorship'),data.expectedSponsorship);
   set($('#expectedServices'),data.expectedServices);
  },
  updateTotals(){window.mdeUpdateAmountTotals?.();}
 });
 return result;
}
const panel=$('[data-whatsapp-import][data-profile="entry"]');
if(!panel)return;
const input=$('#whatsappMessage',panel),analyze=$('#whatsappAnalyze',panel),select=$('#whatsappRecord',panel),apply=$('#whatsappApply',panel),status=$('#whatsappStatus',panel),details=$('#whatsappDetails',panel);
let records=[],pendingIndex=null;
const storageKey='mdeWhatsappQueue:entry',pendingKey='mdeWhatsappPending:entry';
function hasRequiredFields(record){return !!record.sponsor&&Parser.hasMotherNames(record)&&record.orphans.length>0;}
function render(){
 select.innerHTML='';
 records.forEach((record,index)=>{const option=document.createElement('option');option.value=String(index);option.textContent='سجل '+(index+1)+(record.sponsor?' — '+record.sponsor:' — اسم الكفيل غير واضح');select.append(option);});
 select.disabled=records.length<2;
 const record=records[Number(select.value)||0];
 if(!record){apply.disabled=true;details.textContent='';return;}
 const missing=['اسم الكفيل','اسم أم واحدة على الأقل','اسم يتيم واحد على الأقل','تاريخ الانضمام (أدخله يدوياً بعد التحميل)'].filter((label,index)=>![record.sponsor,Parser.hasMotherNames(record),record.orphans.length,record.date][index]);
 const warnings=[...(record.warnings||[])];
 details.textContent=[missing.length?'بيانات مطلوبة للمراجعة: '+missing.join('، '):'',warnings.length?'تنبيهات: '+[...new Set(warnings)].join('، '):''].filter(Boolean).join(' · ');
 apply.disabled=!hasRequiredFields(record);
}
function restoreQueue(){
 try{
  const saved=JSON.parse(sessionStorage.getItem(storageKey)||'null');
  if(!saved)return;
  const wasSaved=new URLSearchParams(location.search).get('whatsapp_saved')==='1';
  const pendingRaw=sessionStorage.getItem(pendingKey),pending=pendingRaw===null?NaN:Number(pendingRaw);
  if(wasSaved&&Number.isInteger(pending)){saved.records.splice(pending,1);sessionStorage.removeItem(pendingKey);if(!saved.records.length){sessionStorage.removeItem(storageKey);return;}}
  records=saved.records||[];input.value=saved.raw||'';render();
  status.textContent=wasSaved?'تم حفظ السجل السابق. اختر السجل التالي لتحميله ومراجعته.':'تم استعادة قائمة السجلات من هذه الجلسة.';
 }catch(error){sessionStorage.removeItem(storageKey);sessionStorage.removeItem(pendingKey);}
}
analyze.addEventListener('click',()=>{
 const raw=input.value.trim();
 if(!raw){status.textContent='الصق رسالة واتساب أولاً.';return;}
 pendingIndex=null;
 try{sessionStorage.removeItem(storageKey);sessionStorage.removeItem(pendingKey);}catch(error){}
 records=Parser.applyMessageLevelFields(Parser.split(raw).map((part,index)=>Parser.entry(part,index,$('#entryDate')?.value)),raw);
 render();
 status.textContent=records.length>1?'تم العثور على '+records.length+' سجلات منفصلة. اختر سجلاً لتحميله في النموذج.':'';
});
select.addEventListener('change',render);
apply.addEventListener('click',()=>{
 const record=records[Number(select.value)||0];
 if(!record)return;
 if(!hasRequiredFields(record)){status.textContent='تعذر تحميل السجل بأمان. راجع البيانات الناقصة في التنبيهات وأصلح الرسالة قبل إعادة التحليل.';return;}
 if(!window.confirm('سيتم تحميل البيانات المستخرجة في حقول النموذج. لن يتم حفظ أي بيانات. قد تُستبدل القيم الموجودة. هل تريد المتابعة؟'))return;
 const allocation=applyEntry(record);
 pendingIndex=Number(select.value)||0;
 const manual=[];if(allocation.sponsorshipManual)manual.push('الكفالة');if(allocation.servicesManual)manual.push('الخدمات');
 const parts=[];
 if(manual.length)parts.push('تعذر تقسيم إجمالي '+manual.join(' و')+' بالتساوي؛ أدخل التوزيع يدوياً وتأكد من مطابقة الإجمالي.');
 if(!record.date)parts.push('تاريخ الانضمام غير موجود في الرسالة؛ أدخله يدوياً قبل الحفظ.');
 status.textContent=parts.join(' · ');
});
const targetForm=$('#entryForm');
if(targetForm)targetForm.addEventListener('submit',()=>{
 if(pendingIndex!==null&&records.length){try{sessionStorage.setItem(storageKey,JSON.stringify({records,raw:input.value}));sessionStorage.setItem(pendingKey,String(pendingIndex));}catch(error){status.textContent='تعذر الاحتفاظ ببقية السجلات في الجلسة؛ يمكنك إعادة لصق الرسالة بعد الحفظ.';}}
});
restoreQueue();
})();
