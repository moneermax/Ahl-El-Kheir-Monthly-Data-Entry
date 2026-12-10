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
let singleLoadControlsFragment=null;
function setSingleLoadControlsVisible(visible){
 const controls=$('#whatsappSingleLoadControls');
 if(!controls)return;
 if(visible){
  if(singleLoadControlsFragment){controls.append(singleLoadControlsFragment);singleLoadControlsFragment=null;}
  controls.hidden=false;
  controls.style.removeProperty('display');
 }else{
  if(controls.firstChild){
   singleLoadControlsFragment=document.createDocumentFragment();
   while(controls.firstChild)singleLoadControlsFragment.append(controls.firstChild);
  }
  controls.hidden=true;
  controls.style.setProperty('display','none','important');
 }
}
function renderBatch(records){
 setSingleLoadControlsVisible(false);
 const editor=$('#whatsappBatchEditor'),cards=$('#whatsappBatchCards'),single=$('#entryForm');
 if(!editor||!cards)return;
 cards.replaceChildren();
 const sponsorTemplate=$('#sponsorCellsTemplate'),motherTemplate=$('#motherCellTemplate'),orphanTemplate=$('#orphanRowTemplate');
 records.forEach((record,index)=>{
  const p=Parser.buildEntryFormPayload(record);
  const card=node('article',{class:'whatsapp-register-card','data-batch-card':index});
  const heading=node('div',{class:'d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2'});
  heading.append(node('h3',{class:'h5 mb-0'},'سجل الكفيل '+(index+1)));
  heading.append(node('span',{class:'badge text-bg-light border'},'مراجعة مستقلة'));
  card.append(heading);
  const table=$('#entryRegister').cloneNode(true);
  table.removeAttribute('id');
  const oldModeBadge=[...table.querySelectorAll('.badge')].find(el=>el.textContent.includes('كفيل واحد لكل عملية إدخال'));
  if(oldModeBadge)oldModeBadge.textContent='سجل مستقل ضمن دفعة الإدخال';
  table.querySelector('tbody').replaceChildren();
  table.querySelector('tfoot')?.remove();
  const tbody=table.querySelector('tbody');
  const families=p.families||[];
  const rowCount=Math.max(1,families.reduce((sum,f)=>sum+Math.max(1,f.orphans.length),0));
  let firstRow=null,allocationIndex=0;
  const sponsorCells=[...sponsorTemplate.content.querySelector('tr').children].map(c=>c.cloneNode(true));
  const setField=(cell,selector,key,value)=>{
   const el=cell.querySelector(selector);
   if(!el)return;
   el.dataset.field=key;
   if(el.tagName==='SELECT'){
    const match=[...el.options].find(o=>o.value===value||o.textContent.trim()===value);
    if(match)el.value=match.value;
   }else el.value=String(value??'');
  };
  setField(sponsorCells[1],'#sponsorName','sponsor',p.fields.sponsor);
  setField(sponsorCells[2],'#fileNumber','file',p.fields.file);
  setField(sponsorCells[2],'#sponsorType','type',p.fields.type);
  setField(sponsorCells[3],'#entryDate','date',p.fields.date);
  setField(sponsorCells[4],'[name="entered_by"]','entered',p.fields.entered);
  setField(sponsorCells[4],'[name="supervisor_name"]','supervisor',p.fields.supervisor);
  setField(sponsorCells[5],'#entryNotes','notes',p.fields.notes);
  sponsorCells.forEach(c=>c.rowSpan=rowCount);
  const appendOrphan=(rowData,familyCell=null,familyId='batch-0')=>{
   const row=orphanTemplate.content.querySelector('tr').cloneNode(true);
   row.dataset.batchChild='1';
   row.dataset.family=familyId;
   const name=row.querySelector('.orphan-name');name.dataset.field='orphan';name.value=rowData?.name||'';
   const amount=row.querySelector('.orphan-amount');amount.dataset.field='amount';amount.value=String(rowData?.amount??0);
   const services=row.querySelector('.orphan-services');services.dataset.field='services';services.value=String(rowData?.services??0);
   const donations=row.querySelector('.donations');
   (rowData?.donations||[]).forEach(d=>{
    const item=$('#donationTemplate').content.cloneNode(true);
    item.querySelector('.donation-type').value=d.type||'';
    item.querySelector('.donation-amount').value=d.amount||'';
    donations.append(item);
   });
   if(firstRow===null){
    firstRow=row;
    row.prepend(...sponsorCells);
   }
   if(familyCell)row.prepend(familyCell);
   tbody.append(row);
   return row;
  };
  families.forEach((family,fi)=>{
   const children=family.orphans||[];
   const mother=motherTemplate.content.querySelector('td').cloneNode(true);
   mother.querySelector('.mother-name').dataset.mother='1';
   mother.querySelector('.mother-name').value=family.mother||'';
   const familyId='batch-'+fi;mother.dataset.family=familyId;
   mother.rowSpan=Math.max(1,children.length);
   children.forEach((child,ci)=>{
    const row=appendOrphan({
     name:child,
     amount:p.sponsorshipAllocation?.[allocationIndex]??0,
     services:p.servicesAllocation?.[allocationIndex]??0
    },ci===0?mother:null,familyId);
    allocationIndex++;
   });
   if(!children.length)appendOrphan({name:'',amount:0,services:0},mother,familyId);
  });
  if(!tbody.children.length)appendOrphan({name:'',amount:0,services:0},null,'batch-0');
  const familyActions=node('div',{class:'d-flex justify-content-between align-items-center flex-wrap gap-2 my-2'});
  const addFamilyButton=node('button',{type:'button',class:'btn btn-outline-success btn-sm','data-add-batch-family':'1'},'إضافة أم أخرى');
  familyActions.append(addFamilyButton);
  card.append(familyActions);
  const tableWrap=node('div',{class:'entry-register-wrap'});tableWrap.append(table);card.append(tableWrap);
  const totals=node('div',{class:'totals-bar mt-2'});
  const totalS=node('div',{class:'totals-field'});
  totalS.append(field('إجمالي الكفالة الوارد',p.expectedSponsorship,'number','expectedSponsorship'));
  const totalV=node('div',{class:'totals-field'});
  totalV.append(field('إجمالي الخدمات الوارد',p.expectedServices,'number','expectedServices'));
  const actual=node('div',{class:'totals-actual'});
  actual.innerHTML='<div class="small text-secondary">الموزع حالياً</div><div class="fw-bold">الكفالة: <span data-total-s>0</span> · الخدمات: <span data-total-v>0</span></div>';
  const status=node('div',{class:'totals-status','data-total-status':'1'},'الإجماليات متطابقة أو لم يتم إدخال إجمالي مرجعي.');
  totals.append(totalS,totalV,actual,status);
  card.append(totals);
  const warnings=[];
  if(p.sponsorshipManual)warnings.push('تعذر توزيع إجمالي الكفالة بالتساوي؛ راجع مبالغ الأيتام يدوياً.');
  if(p.servicesManual)warnings.push('تعذر توزيع إجمالي الخدمات بالتساوي؛ راجع مبالغ الخدمات يدوياً.');
  if(/مشرف/u.test(record.raw||'')&&!p.fields.supervisor)warnings.push('اسم المشرف غير محسوم؛ لا تعتمد أي اختيار تلقائي.');
  if(warnings.length)card.append(node('div',{class:'alert alert-warning py-2 small mt-2'},warnings.join(' ')));
  cards.append(card);
  updateCardTotals(card);
 });
 function updateCardTotals(card){
  const sum=key=>[...card.querySelectorAll('[data-batch-child] [data-field="'+key+'"]')].reduce((n,e)=>n+(Number(e.value)||0),0);
  const s=sum('amount'),v=sum('services');
  card.querySelector('[data-total-s]').textContent=s.toLocaleString('en-US');
  card.querySelector('[data-total-v]').textContent=v.toLocaleString('en-US');
  const expectedS=card.querySelector('[data-field="expectedSponsorship"]')?.value??'';
  const expectedV=card.querySelector('[data-field="expectedServices"]')?.value??'';
  const errors=[];
  if(expectedS!==''&&Number(expectedS)!==s)errors.push('إجمالي الكفالة الموزع لا يطابق الوارد');
  if(expectedV!==''&&Number(expectedV)!==v)errors.push('إجمالي الخدمات الموزع لا يطابق الوارد');
  const el=card.querySelector('[data-total-status]');
  el.textContent=errors.join('، ')||'الإجماليات متطابقة أو لم يتم إدخال إجمالي مرجعي.';
  el.classList.toggle('is-bad',errors.length>0);
 }
 cards.addEventListener('input',e=>{const card=e.target.closest('[data-batch-card]');if(card)updateCardTotals(card);});
 cards.addEventListener('click',e=>{
  const button=e.target.closest('button');if(!button)return;
  const card=button.closest('[data-batch-card]');if(!card)return;
  if(button.matches('[data-add-batch-family]')){
   const id='batch-'+Date.now()+'-'+Math.random().toString(36).slice(2,7);
   const mother=motherTemplate.content.querySelector('td').cloneNode(true);mother.dataset.family=id;mother.rowSpan=1;
   const row=orphanTemplate.content.querySelector('tr').cloneNode(true);row.dataset.family=id;row.dataset.batchChild='1';
   row.querySelector('.orphan-name').dataset.field='orphan';row.querySelector('.orphan-amount').dataset.field='amount';row.querySelector('.orphan-services').dataset.field='services';
   row.prepend(mother);tbodyFor(card).append(row);
   const first=card.querySelector('.orphan-row');first?.querySelectorAll('.sponsor-span-cell').forEach(cell=>cell.rowSpan=(Number(cell.rowSpan)||1)+1);
  }
  if(button.matches('.add-orphan')){
   const mother=button.closest('.mother-span-cell'),id=mother?.dataset.family;
   const rows=[...card.querySelectorAll('.orphan-row')].filter(r=>r.dataset.family===id);
   if(!rows.length)return;
   const clone=orphanTemplate.content.querySelector('tr').cloneNode(true);clone.dataset.batchChild='1';clone.dataset.family=id;
   clone.querySelector('.orphan-name').dataset.field='orphan';clone.querySelector('.orphan-amount').dataset.field='amount';clone.querySelector('.orphan-services').dataset.field='services';
   rows[rows.length-1].after(clone);mother.rowSpan++;
  }
  if(button.matches('.remove-orphan')){
   const row=button.closest('.orphan-row'),mother=card.querySelector('.mother-span-cell[data-family="'+row.dataset.family+'"]');
   const same=[...card.querySelectorAll('.orphan-row')].filter(r=>r.dataset.family===row.dataset.family);
   if(same.length>1){row.remove();if(mother)mother.rowSpan=Math.max(1,mother.rowSpan-1);}
  }
  if(button.matches('.remove-family')){
   const mother=button.closest('.mother-span-cell'),id=mother?.dataset.family;
   if(!id)return;
   card.querySelectorAll('.orphan-row[data-family="'+id+'"]').forEach(r=>r.remove());mother.remove();
   const remaining=card.querySelectorAll('.orphan-row').length;
   card.querySelectorAll('.orphan-row:first-child .sponsor-span-cell').forEach(cell=>cell.rowSpan=Math.max(1,remaining));
  }
  updateCardTotals(card);
 });
 editor.hidden=false;if(single)single.hidden=true;
 const select=$('#whatsappRecord',panel),apply=$('#whatsappApply',panel);
 if(select){select.hidden=true;select.style.display='none';}if(apply){apply.hidden=true;apply.style.display='none';}
}
function collectBatch(){
 const records=[];
 document.querySelectorAll('[data-batch-card]').forEach(card=>{
  const get=k=>card.querySelector('[data-field="'+k+'"]')?.value?.trim()||'';
  const families=[];
  const table=card.querySelector('.entry-register');
  table.querySelectorAll('.mother-span-cell').forEach(mother=>{
   const motherName=mother.querySelector('.mother-name')?.value.trim()||'';
   const id=mother.dataset.family;
   const rows=[...table.querySelectorAll('.orphan-row')].filter(row=>row.dataset.family===id);
   const orphans=rows.map(row=>({
    name:row.querySelector('.orphan-name')?.value.trim()||'',
    amount:row.querySelector('.orphan-amount')?.value??'',
    services:row.querySelector('.orphan-services')?.value||'0',
    donations:[...row.querySelectorAll('.donation-row')].map(d=>({type:d.querySelector('.donation-type')?.value.trim()||'',amount:d.querySelector('.donation-amount')?.value||''}))
   }));
   families.push({mother_name:motherName,orphans});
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
 else {const editor=$('#whatsappBatchEditor');if(editor)editor.hidden=true;const single=$('#entryForm');if(single)single.hidden=false;setSingleLoadControlsVisible(true);status.textContent='';}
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
if(batchCancel)batchCancel.addEventListener('click',()=>{const editor=$('#whatsappBatchEditor');if(editor)editor.hidden=true;const single=$('#entryForm');if(single)single.hidden=false;setSingleLoadControlsVisible(true);const select=$('#whatsappRecord',panel),apply=$('#whatsappApply',panel);if(select){select.hidden=false;select.style.display='';}if(apply){apply.hidden=false;apply.style.display='';}});

restoreQueue();
})();
