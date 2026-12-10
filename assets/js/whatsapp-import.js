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
function matchingOptions(select,name) {
 if(!select||!name)return [];
 const wanted=normalizeName(name);
 return [...select.options].filter(option=>option.value&&!option.disabled&&normalizeName(option.textContent.replace(/—.*$/,'').trim())===wanted);
}
window.MDEWhatsAppImportHelpers={normalizePersonnelName};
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
 const matches=matchingOptions(select,name);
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

function node(tag,attrs={},text=''){
 const el=document.createElement(tag);
 Object.entries(attrs).forEach(([key,value])=>{if(key==='class')el.className=value;else if(key==='value')el.value=value;else if(key==='required')el.required=!!value;else el.setAttribute(key,String(value));});
 if(text!=='')el.textContent=text;
 return el;
}
function field(labelText,value,kind='text',key='',required=false){
 const wrap=node('label',{class:'d-block small fw-semibold mb-2'},labelText);
 const input=node(kind==='textarea'?'textarea':'input',{class:'form-control form-control-sm mt-1','data-field':key,required});
 if(kind!=='textarea')input.type=kind;
 input.value=String(value??'');
 if(kind==='textarea'){input.rows=3;input.textContent=input.value;}
 wrap.append(input);return wrap;
}
function renderBatch(records){
 const editor=$('#whatsappBatchEditor'),cards=$('#whatsappBatchCards'),single=$('#entryForm');
 if(!editor||!cards)return;
 cards.replaceChildren();
 records.forEach((record,index)=>{
  const p=Parser.buildEntryFormPayload(record);
  const card=node('article',{class:'border rounded p-3','data-batch-card':index});
  const heading=node('h3',{class:'h6 mb-3'},'الكفيل '+(index+1)+' — '+(p.fields.sponsor||'اسم غير محدد'));card.append(heading);
  const grid=node('div',{class:'row g-2'});
  const add=(col,label,value,type,key,required=false)=>{const cell=node('div',{class:'col-12 col-md-6'});cell.append(field(label,value,type,key,required));grid.append(cell);};
  add(grid,'اسم الكفيل',p.fields.sponsor,'text','sponsor',true);
  add(grid,'رقم الملف',p.fields.file,'text','file');
  const typeCell=node('div',{class:'col-12 col-md-6'});
  const typeLabel=node('label',{class:'d-block small fw-semibold mb-2'},'نوع الكفيل');
  const typeSelect=node('select',{class:'form-select form-select-sm mt-1','data-field':'type'});
  [['','تلقائي'],['individual','فردي'],['tree','شجرة']].forEach(([v,t])=>typeSelect.append(node('option',{value:v},t)));
  typeSelect.value=p.fields.type||'';typeLabel.append(typeSelect);typeCell.append(typeLabel);grid.append(typeCell);
  add(grid,'تاريخ الانضمام',p.fields.date,'date','date',true);
  add(grid,'بواسطة',p.fields.entered,'text','entered');
  add(grid,'المشرف (راجع الاسم يدوياً)',p.fields.supervisor,'text','supervisor');
  const notesCell=node('div',{class:'col-12'});notesCell.append(field('ملاحظات مشتركة للكفيل',p.fields.notes,'textarea','notes'));grid.append(notesCell);
  card.append(grid);
  const reviewWarnings=[];
  if(p.sponsorshipManual)reviewWarnings.push('تعذر توزيع إجمالي الكفالة بالتساوي؛ راجع مبالغ الأيتام يدوياً.');
  if(p.servicesManual)reviewWarnings.push('تعذر توزيع إجمالي الخدمات بالتساوي؛ راجع مبالغ الخدمات يدوياً.');
  if(/مشرف/u.test(record.raw||'')&&!p.fields.supervisor)reviewWarnings.push('اسم المشرف لم يُعتمد تلقائياً؛ راجع النص وأدخل اسماً واحداً واضحاً.');
  if(reviewWarnings.length){const warning=node('div',{class:'alert alert-warning py-2 small mt-2'},reviewWarnings.join(' '));card.append(warning);}
  const totals=node('div',{class:'row g-2 mt-1'});
  const s=node('div',{class:'col-6'});s.append(field('إجمالي الكفالة الوارد',p.expectedSponsorship,'number','expectedSponsorship'));totals.append(s);
  const v=node('div',{class:'col-6'});v.append(field('إجمالي الخدمات الوارد',p.expectedServices,'number','expectedServices'));totals.append(v);card.append(totals);
  const familyWrap=node('div',{class:'mt-3'});
  const familyTitle=node('div',{class:'d-flex justify-content-between align-items-center mb-2'});
  familyTitle.append(node('strong',{},'الأسر والأيتام'));
  const addFamily=node('button',{type:'button',class:'btn btn-outline-success btn-sm'},'إضافة أم');addFamily.addEventListener('click',()=>familyWrap.append(makeFamily('',[])));
  familyTitle.append(addFamily);familyWrap.append(familyTitle);
  let allocationIndex=0;
  (p.families||[]).forEach(f=>{
   const children=f.orphans.map(name=>{const child={name,amount:p.sponsorshipAllocation?.[allocationIndex]??'0',services:p.servicesAllocation?.[allocationIndex]??'0'};allocationIndex++;return child;});
   familyWrap.append(makeFamily(f.mother,children));
  });
  card.append(familyWrap);
  cards.append(card);
 });
 function makeFamily(mother,orphans){
  const box=node('div',{class:'border rounded p-2 mb-2','data-family-row':'1'});
  const top=node('div',{class:'d-flex gap-2 align-items-center mb-2'});
  const motherInput=node('input',{class:'form-control form-control-sm','data-mother':'1',placeholder:'اسم الأم',required:true,value:mother||''});
  const remove=node('button',{type:'button',class:'btn btn-outline-danger btn-sm'},'حذف الأم');remove.addEventListener('click',()=>box.remove());
  top.append(motherInput,remove);box.append(top);
  const children=node('div',{class:'d-grid gap-2','data-children':'1'});box.append(children);
  const addChild=node('button',{type:'button',class:'btn btn-outline-secondary btn-sm mt-2'},'+ يتيم');
  addChild.addEventListener('click',()=>children.append(makeChild({name:'',amount:'0',services:'0'})));
  box.append(addChild);(orphans||[]).forEach(o=>children.append(makeChild(typeof o==='string'?{name:o,amount:'0',services:'0'}:o)));
  if(!orphans?.length)children.append(makeChild({name:'',amount:'0',services:'0'}));
  return box;
 }
 function makeChild(orphan){
  const row=node('div',{class:'row g-2 align-items-end','data-child-row':'1'});
  const name=node('div',{class:'col-12 col-md-6'});name.append(field('اسم اليتيم',orphan.name,'text','orphan',true));
  const amount=node('div',{class:'col-5 col-md-2'});amount.append(field('الكفالة',orphan.amount,'number','amount',true));
  const services=node('div',{class:'col-5 col-md-2'});services.append(field('الخدمات',orphan.services,'number','services'));
  const remove=node('div',{class:'col-2 col-md-2'});const b=node('button',{type:'button',class:'btn btn-outline-danger btn-sm w-100'},'×');b.addEventListener('click',()=>row.remove());remove.append(b);
  row.append(name,amount,services,remove);return row;
 }
 editor.hidden=false;if(single)single.hidden=true;
 const select=$('#whatsappRecord',panel),apply=$('#whatsappApply',panel);if(select)select.hidden=true;if(apply)apply.hidden=true;
}
function collectBatch(){
 const records=[];
 document.querySelectorAll('[data-batch-card]').forEach(card=>{
  const get=k=>card.querySelector('[data-field="'+k+'"]')?.value?.trim()||'';
  const families=[];
  card.querySelectorAll('[data-family-row]').forEach(f=>{
   const mother=f.querySelector('[data-mother]').value.trim(),orphans=[];
   f.querySelectorAll('[data-child-row]').forEach(o=>orphans.push({name:o.querySelector('[data-field="orphan"]').value.trim(),amount:o.querySelector('[data-field="amount"]').value,services:o.querySelector('[data-field="services"]').value||'0'}));
   families.push({mother_name:mother,orphans});
  });
  records.push({sponsor_name:get('sponsor'),file_number:get('file'),sponsor_type:get('type'),entry_date:get('date'),entered_by:get('entered'),supervisor_name:get('supervisor'),notes:get('notes'),expected_sponsorship_total:get('expectedSponsorship'),expected_services_total:get('expectedServices'),families});
 });
 return records;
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
 if(records.length>1){renderBatch(records);status.textContent='تم العثور على '+records.length+' كفلاء. راجع كل سجل ثم احفظهم معاً.';}
 else {const editor=$('#whatsappBatchEditor');if(editor)editor.hidden=true;const single=$('#entryForm');if(single)single.hidden=false;select.hidden=false;apply.hidden=false;status.textContent='';}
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

const batchForm=$('#whatsappBatchForm');
if(batchForm)batchForm.addEventListener('submit',event=>{
 const payload=collectBatch(),problems=[];
 payload.forEach((r,i)=>{
  if(!r.sponsor_name)problems.push('اسم الكفيل '+(i+1));
  if(!r.entry_date)problems.push('تاريخ الانضمام للكفيل '+(i+1));
  if(!r.families.length||r.families.some(f=>!f.mother_name||!f.orphans.length||f.orphans.some(o=>!o.name||o.amount===''||!Number.isSafeInteger(Number(o.amount))||Number(o.amount)<0||!Number.isSafeInteger(Number(o.services))||Number(o.services)<0)))problems.push('بيانات الأسرة أو المبالغ للكفيل '+(i+1));
  const totalS=r.families.reduce((n,f)=>n+f.orphans.reduce((x,o)=>x+Number(o.amount||0),0),0);
  const totalV=r.families.reduce((n,f)=>n+f.orphans.reduce((x,o)=>x+Number(o.services||0),0),0);
  if(r.expected_sponsorship_total!==''&&Number(r.expected_sponsorship_total)!==totalS)problems.push('إجمالي الكفالة لا يطابق التوزيع للكفيل '+(i+1));
  if(r.expected_services_total!==''&&Number(r.expected_services_total)!==totalV)problems.push('إجمالي الخدمات لا يطابق التوزيع للكفيل '+(i+1));
 });
 if(problems.length){event.preventDefault();status.textContent='راجع: '+[...new Set(problems)].join('، ');status.scrollIntoView({block:'center'});return;}
 $('#whatsappBatchPayload').value=JSON.stringify(payload);
 if(!window.confirm('سيتم حفظ '+payload.length+' كفلاء في معاملة واحدة. إذا فشل أي سجل فلن يُحفظ أي سجل. هل تريد المتابعة؟'))event.preventDefault();
});
const batchCancel=$('#whatsappBatchCancel');
if(batchCancel)batchCancel.addEventListener('click',()=>{const editor=$('#whatsappBatchEditor');if(editor)editor.hidden=true;const single=$('#entryForm');if(single)single.hidden=false;const select=$('#whatsappRecord',panel),apply=$('#whatsappApply',panel);if(select)select.hidden=false;if(apply)apply.hidden=false;});

restoreQueue();
})();
