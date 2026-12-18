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
   else if(field==='returnDate') success=set($('#returnDate'),value);
   else if(field==='mothersCount') success=set($('#mothersCount'),value);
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
 syncReturnDateNote($('#entryDate'),returnFieldsFilled($('#returnDate'),$('#mothersCount')),payload.reportedJoiningDate);
 return result;
}

// Matches selectors such as [name="entered_by"]. A doubled backslash here once
// turned the bracket into a character class, so batch operator/supervisor were dropped.
const NAME_SELECTOR=/^\[name=["']?([^"']+)["']?\]$/;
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
// The entry form's date column is headed "تاريخ الانضمام". For a returning sponsor that
// input holds the monthly entry date (defaulting to the return date), while the original
// joining date comes from sponsorship history on the server. Say so inside the cell.
function syncReturnDateNote(dateInput,isReturn,reportedJoiningDate=''){
 if(!dateInput)return;
 const cell=dateInput.closest('td')||dateInput.parentElement;if(!cell)return;
 let note=cell.querySelector('[data-return-date-note]');
 if(!isReturn){if(note)note.remove();dateInput.setAttribute('aria-label','تاريخ الانضمام');dateInput.title='';return;}
 if(!note){note=node('div',{class:'return-date-note','data-return-date-note':'1'});dateInput.after(note);}
 note.replaceChildren(node('span',{class:'return-date-badge'},'كفيل عائد · تاريخ الإدخال الشهري'));
 if(reportedJoiningDate)note.append(node('span',{class:'return-date-reported'},'الانضمام في الرسالة: '+reportedJoiningDate+' (للمراجعة فقط)'));
 note.title='هذا تاريخ الإدخال الشهري (افتراضياً تاريخ الرجوع). تاريخ الانضمام الأصلي يُستخرج من سجل الكفالة التاريخي عند الحفظ ولا يُستبدل.';
 dateInput.setAttribute('aria-label','تاريخ الإدخال الشهري للكفيل العائد');
 dateInput.title='تاريخ الإدخال الشهري للكفيل العائد';
}
function returnFieldsFilled(returnInput,countInput){return !!(String(returnInput?.value||'').trim()||String(countInput?.value||'').trim());}
function showBatchForm(show){
 const form=$('#entryForm'),editor=$('#whatsappBatchEditor');
 if(!form||!editor)return;
 const sharedReturnDetails=$('#returnDetails');
 if(show){
  if(editor.parentElement!==form)form.insertBefore(editor,$('#entryRegister').closest('.entry-register-wrap'));
  editor.hidden=false;
  if(sharedReturnDetails)sharedReturnDetails.hidden=true;
  const bottomSave=form.querySelector('.totals-save');if(bottomSave)bottomSave.textContent='حفظ جميع الكفلاء معاً';
  form.dataset.batchMode='1';
 }else{
  const wasBatch=form.dataset.batchMode==='1';
  editor.hidden=true;
  if(sharedReturnDetails)sharedReturnDetails.hidden=false;
  const bottomSave=form.querySelector('.totals-save');if(bottomSave)bottomSave.textContent='حفظ البيانات';
  form.dataset.batchMode='0';
  if(wasBatch){
   window.mdeResetSingleRegister?.();
   const expectedS=$('#expectedSponsorship'),expectedV=$('#expectedServices');
   if(expectedS){expectedS.value='';expectedS.dispatchEvent(new Event('input',{bubbles:true}));}
   if(expectedV){expectedV.value='';expectedV.dispatchEvent(new Event('input',{bubbles:true}));}
  }
  const payload=$('#whatsappBatchPayload');if(payload)payload.value='';
 }
}
function renderBatch(records){
 const form=$('#entryForm'),tbody=$('#families'),table=$('#entryRegister');
 const sponsorTemplate=$('#sponsorCellsTemplate'),motherTemplate=$('#motherCellTemplate'),orphanTemplate=$('#orphanRowTemplate'),donationTemplate=$('#donationTemplate');
 if(!form||!tbody||!table||!sponsorTemplate?.content?.querySelector('tr')||!motherTemplate?.content?.querySelector('td')||!orphanTemplate?.content?.querySelector('tr')||!donationTemplate?.content)throw new Error('قوالب سجل الإدخال غير مكتملة؛ لم يتم تغيير بيانات النموذج.');
 tbody.replaceChildren();
 const make=(template,selector)=>{const source=template.content.querySelector(selector);if(!source)throw new Error('قالب غير مكتمل: '+selector);return source.cloneNode(true);};
 const cleanIds=el=>{el.removeAttribute('id');el.querySelectorAll('[id]').forEach(x=>x.removeAttribute('id'));};
 records.forEach((record,si)=>{
  const p=Parser.buildEntryFormPayload(record),fields=p.fields||{},families=p.families||[];
  const groupId=String(si),groupRows=[];
  const sponsorSource=make(sponsorTemplate,'tr');
  // Walk the detached template row directly. This avoids selector-scope failures
  // when template content is cloned in browsers with differing template handling.
  const sponsorDescendants=[...sponsorSource.getElementsByTagName('*')];
  const sponsorCells=[...sponsorSource.children].filter(cell=>cell.classList.contains('sponsor-span-cell')).map(cell=>cell.cloneNode(true));
  const sponsorField=(selector)=>{
   if(selector.startsWith('#'))return sponsorDescendants.find(el=>el.id===selector.slice(1))||null;
   const named=selector.match(NAME_SELECTOR);
   return named?sponsorDescendants.find(el=>el.getAttribute('name')===named[1])||null:null;
  };
  const requiredSponsorFields=['#sponsorName','#fileNumber','#sponsorType','#entryDate','#entryNotes'];
  const missingSponsorFields=requiredSponsorFields.filter(selector=>!sponsorField(selector));
  if(sponsorCells.length!==6||missingSponsorFields.length)throw new Error('قالب الكفيل غير مطابق: الخلايا '+sponsorCells.length+'؛ الحقول الناقصة '+(missingSponsorFields.join('، ')||'لا يوجد')+'.');
  const assign=(cell,selector,key,value)=>{
   const descendants=[...cell.getElementsByTagName('*')];
   const el=selector.startsWith('#')?descendants.find(node=>node.id===selector.slice(1)):descendants.find(node=>node.getAttribute('name')===selector.match(NAME_SELECTOR)?.[1]);
   if(!el)return;
   el.dataset.field=key;
   if(el.matches('select,[data-person-dropdown-value]')){
    const wanted=normalizePersonnelName(value),opts=[...el.options].filter(o=>o.value),exact=opts.find(o=>o.value===value),similar=opts.filter(o=>normalizePersonnelName(o.value)===wanted),match=value?(exact||(similar.length===1?similar[0]:null)):null;
    if(match)el.value=match.value;
    const root=el.closest('[data-person-dropdown]');
    if(root){const option=[...root.querySelectorAll('[data-person-dropdown-option]')].find(o=>o.dataset.value===el.value);if(option){const toggle=root.querySelector('[data-person-dropdown-toggle]');if(toggle)toggle.textContent=option.textContent.trim();}}
   }else el.value=String(value??'');
  };
  assign(sponsorCells[1],'#sponsorName','sponsor',fields.sponsor);
  assign(sponsorCells[2],'#fileNumber','file',fields.file);
  assign(sponsorCells[2],'#sponsorType','type',fields.type);
  assign(sponsorCells[3],'#entryDate','date',fields.date);
  assign(sponsorCells[4],'[name="entered_by"]','entered',fields.entered);
  assign(sponsorCells[4],'[name="supervisor_name"]','supervisor',fields.supervisor);
  assign(sponsorCells[5],'#entryNotes','notes',fields.notes);
  sponsorCells.forEach(cleanIds);
  const noteCell=sponsorCells[5];
  // Collapsed for ordinary sponsors, open for returns; the inputs stay in the group either way.
  const returnDetails=node('details',{class:'group-return','data-return-details':'1'});
  returnDetails.append(node('summary',{class:'group-return-title'},'كفيل عائد؟'));
  if(fields.returnDate||fields.mothersCount)returnDetails.open=true;
  const returnDateField=node('input',{type:'date',class:'form-control form-control-sm mb-1','data-field':'returnDate',value:fields.returnDate||'','aria-label':'تاريخ الرجوع لهذا الكفيل'});
  const mothersCountField=node('input',{type:'number',min:'1',max:'65535',step:'1',class:'form-control form-control-sm','data-field':'mothersCount',value:fields.mothersCount||'','aria-label':'عدد الأمهات عند الرجوع لهذا الكفيل',placeholder:'عدد الأمهات'});
  const labelled=(text,input)=>{const wrap=node('label',{class:'group-return-field'});wrap.append(node('span',{},text),input);return wrap;};
  returnDetails.append(labelled('تاريخ الرجوع',returnDateField),labelled('عدد الأمهات',mothersCountField));
  const seq=sponsorCells[0].querySelector('.seq-badge');if(seq)seq.textContent=String(si+1);
  sponsorCells[1].append(returnDetails);
  const groupDateInput=[...sponsorCells[3].getElementsByTagName('input')].find(el=>el.dataset.field==='date');
  const refreshGroupReturnNote=()=>{const isReturn=returnFieldsFilled(returnDateField,mothersCountField);returnDetails.classList.toggle('is-return',isReturn);if(isReturn)returnDetails.open=true;syncReturnDateNote(groupDateInput,isReturn,p.reportedJoiningDate);};
  returnDateField.addEventListener('input',refreshGroupReturnNote);mothersCountField.addEventListener('input',refreshGroupReturnNote);
  refreshGroupReturnNote();
  // Keep each sponsor's source totals as internal validation data; the visible
  // expected-total inputs remain the single shared controls in the totals bar.
  noteCell.dataset.sponsorTotals=groupId;
  noteCell.dataset.expectedSponsorship=p.expectedSponsorship??'';
  noteCell.dataset.expectedServices=p.expectedServices??'';
  const summary=node('div',{class:'small fw-semibold mt-1','data-sponsor-check':'1'},'راجع إجماليات هذا الكفيل.');
  noteCell.append(summary);
  const addFamily=node('button',{type:'button',class:'btn btn-outline-success btn-sm mt-2','data-add-batch-family':'1'},'إضافة أم');
  noteCell.append(addFamily);
  let allocationIndex=0;
  const appendChild=(familyId,child,firstOfFamily)=>{
   const row=make(orphanTemplate,'tr');cleanIds(row);
   row.dataset.family=familyId;row.dataset.sponsorGroup=groupId;row.dataset.batchChild='1';
   const name=row.querySelector('.orphan-name'),amount=row.querySelector('.orphan-amount'),services=row.querySelector('.orphan-services');
   name.dataset.field='orphan';name.value=child?.name||'';
   amount.dataset.field='amount';amount.value=String(child?.amount??0);
   services.dataset.field='services';services.value=String(child?.services??0);
   (child?.donations||[]).forEach(d=>{const frag=donationTemplate.content.cloneNode(true);const type=frag.querySelector('.donation-type'),value=frag.querySelector('.donation-amount');if(type)type.value=d.type||'';if(value)value.value=d.amount||'';row.querySelector('.donations').append(frag);});
   if(firstOfFamily){const mother=make(motherTemplate,'td');cleanIds(mother);mother.dataset.family=familyId;mother.querySelector('.mother-name').value=firstOfFamily.mother||'';mother.rowSpan=Math.max(1,firstOfFamily.count);row.prepend(mother);}
   if(!groupRows.length)row.prepend(...sponsorCells.slice(0,4));
   if(!groupRows.length)row.append(...sponsorCells.slice(4));
   tbody.append(row);groupRows.push(row);
   return row;
  };
  families.forEach((family,fi)=>{
   const children=family.orphans||[],familyId=groupId+'-'+fi;
   const count=Math.max(1,children.length);
   if(children.length){
    children.forEach((child,ci)=>{appendChild(familyId,{name:child,amount:p.sponsorshipAllocation?.[allocationIndex]??0,services:p.servicesAllocation?.[allocationIndex]??0},ci===0?{mother:family.mother,count}:null);allocationIndex++;});
   }else appendChild(familyId,{name:'',amount:0,services:0},{mother:family.mother,count:1});
  });
  if(!groupRows.length)appendChild(groupId+'-0',{name:'',amount:0,services:0},{mother:'',count:1});
  sponsorCells.forEach(cell=>cell.rowSpan=groupRows.length);
 });
 showBatchForm(true);
 const expectedS=records.map(record=>Parser.buildEntryFormPayload(record).expectedSponsorship);
 const expectedV=records.map(record=>Parser.buildEntryFormPayload(record).expectedServices);
 const totalExpected=(values)=>values.length&&values.every(value=>value!==''&&value!==null&&value!==undefined)
  ?values.reduce((sum,value)=>sum+(Number(value)||0),0):'';
 const sharedS=$('#expectedSponsorship'),sharedV=$('#expectedServices');
 if(sharedS){sharedS.value=String(totalExpected(expectedS));sharedS.dispatchEvent(new Event('input',{bubbles:true}));}
 if(sharedV){sharedV.value=String(totalExpected(expectedV));sharedV.dispatchEvent(new Event('input',{bubbles:true}));}
 updateBatchTotals();
 window.dispatchEvent(new Event('mde:batch-rendered'));
}
function updateBatchTotals(){
 document.querySelectorAll('[data-sponsor-totals]').forEach(box=>{
  const id=box.dataset.sponsorTotals,rows=[...document.querySelectorAll('.orphan-row[data-sponsor-group="'+id+'"]')];
  const sum=sel=>rows.reduce((n,r)=>n+(Number(r.querySelector(sel)?.value)||0),0);
  const s=sum('.orphan-amount'),v=sum('.orphan-services');
  const expectedS=box.dataset.expectedSponsorship??'',expectedV=box.dataset.expectedServices??'';
  const errors=[];if(expectedS!==''&&Number(expectedS)!==s)errors.push('الكفالة الموزعة لا تطابق الوارد');if(expectedV!==''&&Number(expectedV)!==v)errors.push('الخدمات الموزعة لا تطابق الوارد');
  const status=box.querySelector('[data-sponsor-check]');if(status){status.textContent=errors.join('، ')||('الموزع: كفالة '+s.toLocaleString('en-US')+' · خدمات '+v.toLocaleString('en-US'));status.classList.toggle('text-danger',errors.length>0);}
 });
 let totalS=0,totalV=0;document.querySelectorAll('#families .orphan-row').forEach(r=>{totalS+=Number(r.querySelector('.orphan-amount')?.value)||0;totalV+=Number(r.querySelector('.orphan-services')?.value)||0;});
 $('#entryTotalSponsorship').textContent=totalS.toLocaleString('en-US');$('#entryTotalServices').textContent=totalV.toLocaleString('en-US');
}
function collectBatch(){
 const result=[];
 const groups=[...new Set([...document.querySelectorAll('#families .orphan-row')].map(r=>r.dataset.sponsorGroup))];
 groups.forEach(id=>{
  const rows=[...document.querySelectorAll('#families .orphan-row[data-sponsor-group="'+id+'"]')],first=rows[0];
  const sponsorCell=first?.querySelector('.sponsor-span-cell:nth-child(2)')||first?.querySelector('.sponsor-span-cell');
  const read=(key)=>first?.querySelector('[data-field="'+key+'"]')?.value?.trim()||'';
  const totalBox=first?.querySelector('[data-sponsor-totals="'+id+'"]');
  const families=[];
  rows.forEach(row=>{
   const mother=row.querySelector('.mother-span-cell');
   if(mother){const familyId=mother.dataset.family,related=rows.filter(r=>r.dataset.family===familyId);families.push({mother_name:mother.querySelector('.mother-name')?.value.trim()||'',orphans:related.map(r=>({name:r.querySelector('.orphan-name')?.value.trim()||'',amount:r.querySelector('.orphan-amount')?.value??'',services:r.querySelector('.orphan-services')?.value||'0',donations:[...r.querySelectorAll('.donation-row')].map(d=>({type:d.querySelector('.donation-type')?.value.trim()||'',amount:d.querySelector('.donation-amount')?.value||''}))}))});}
  });
  result.push({sponsor_name:read('sponsor'),file_number:read('file'),sponsor_type:read('type'),entry_date:read('date'),return_date:read('returnDate'),mothers_count:read('mothersCount'),entered_by:read('entered'),supervisor_name:read('supervisor'),notes:read('notes'),expected_sponsorship_total:totalBox?.querySelector('[data-field="expectedSponsorship"]')?.value||'',expected_services_total:totalBox?.querySelector('[data-field="expectedServices"]')?.value||'',families});
 });
 return result;
}
const panel=$('[data-whatsapp-import][data-profile="entry"]');
if(!panel)return;
const input=$('#whatsappMessage',panel),analyze=$('#whatsappAnalyze',panel),apply=$('#whatsappApply',panel),status=$('#whatsappStatus',panel),details=$('#whatsappDetails',panel);
let records=[],pendingIndex=null;
const storageKey='mdeWhatsappQueue:entry',pendingKey='mdeWhatsappPending:entry';
function hasRequiredFields(record){return !!record.sponsor&&Parser.hasMotherNames(record)&&record.orphans.length>0&&(!record.isReturn||(!!record.returnDate&&!!record.mothersCount));}
function render(){
 const valid=records.length>0&&records.every(hasRequiredFields);
 const missing=[];
 records.forEach((record,index)=>{
  if(!record.sponsor)missing.push('اسم الكفيل للسجل '+(index+1));
  if(!Parser.hasMotherNames(record))missing.push('اسم الأم للسجل '+(index+1));
  if(!record.orphans.length)missing.push('اسم يتيم للسجل '+(index+1));
 });
 const warnings=[...new Set(records.flatMap(record=>record.warnings||[]))];
 details.textContent=(records.length>1?'تم التعرف على '+records.length+' كفلاء. سيتم تحميلهم جميعاً في نموذج واحد. ':'تم التعرف على كفيل واحد. ')+
  (missing.length?'بيانات مطلوبة: '+missing.join('، '):'')+
  (warnings.length?' · تنبيهات: '+warnings.join('، '):'');
 apply.disabled=!valid;
 apply.textContent=records.length>1?'تحميل جميع الكفلاء في النموذج':'تحميل السجل في النموذج';
}
function restoreQueue(){
 try{
  const saved=JSON.parse(sessionStorage.getItem(storageKey)||'null');
  if(!saved)return;
  const wasSaved=new URLSearchParams(location.search).get('whatsapp_saved')==='1';
  const pendingRaw=sessionStorage.getItem(pendingKey),pending=pendingRaw===null?NaN:Number(pendingRaw);
  if(wasSaved&&Number.isInteger(pending)){saved.records.splice(pending,1);sessionStorage.removeItem(pendingKey);if(!saved.records.length){sessionStorage.removeItem(storageKey);return;}}
  records=saved.records||[];input.value=saved.raw||'';render();
  status.textContent=wasSaved?'تم حفظ السجل السابق.':'تم استعادة قائمة السجلات من هذه الجلسة.';
 }catch(error){sessionStorage.removeItem(storageKey);sessionStorage.removeItem(pendingKey);}
}
analyze.addEventListener('click',()=>{
 const raw=input.value.trim();
 if(!raw){status.textContent='الصق رسالة واتساب أولاً.';return;}
 pendingIndex=null;
 try{sessionStorage.removeItem(storageKey);sessionStorage.removeItem(pendingKey);}catch(error){}
 records=Parser.applyMessageLevelFields(Parser.split(raw).map((part,index)=>Parser.entry(part,index,$('#entryDate')?.value)),raw);
 render();
 showBatchForm(false);
 status.textContent=records.length?'اضغط تحميل السجل لتحميل جميع السجلات المستخرجة دون اختيار كفيل.':'لم يتم التعرف على سجلات قابلة للتحميل.';
});
apply.addEventListener('click',()=>{
 if(!records.length||!records.every(hasRequiredFields)){status.textContent='تعذر التحميل: راجع أسماء الكفلاء والأمهات والأيتام في الرسالة.';return;}
 if(records.length===1){
  if(!window.confirm('سيتم تحميل بيانات الكفيل في النموذج الحالي. لن يتم حفظ أي بيانات الآن. هل تريد المتابعة؟'))return;
  const allocation=applyEntry(records[0]);pendingIndex=0;
  const manual=[];if(allocation.sponsorshipManual)manual.push('الكفالة');if(allocation.servicesManual)manual.push('الخدمات');
  status.textContent=manual.length?'تعذر تقسيم إجمالي '+manual.join(' و')+' بالتساوي؛ راجع التوزيع يدوياً.':'';
  return;
 }
 if(!window.confirm('سيتم تحميل جميع الكفلاء ('+records.length+') في نموذج الإدخال نفسه. لن يتم حفظ أي بيانات الآن. هل تريد المتابعة؟'))return;
 try{
  renderBatch(records);
  status.textContent='تم تحميل جميع الكفلاء. راجع السجلات داخل النموذج ثم اضغط حفظ جميع الكفلاء معاً.';
 }catch(error){
  showBatchForm(false);
  console.error('WhatsApp multi-sponsor loading failed:',error);
  status.textContent='فشل تحميل السجلات: '+(error&&error.message?error.message:'خطأ JavaScript غير معروف')+'. لم يتم تغيير بيانات النموذج.';
 }
});
const registerBody=$('#families');
if(registerBody){
 registerBody.addEventListener('input',()=>{if($('#entryForm')?.dataset.batchMode==='1')updateBatchTotals();});
 registerBody.addEventListener('click',e=>{
  if($('#entryForm')?.dataset.batchMode!=='1')return;
  const button=e.target.closest('button');if(!button)return;
  const row=button.closest('.orphan-row');if(!row)return;
  const group=row.dataset.sponsorGroup;
  const rowsForFamily=()=>[...registerBody.querySelectorAll('.orphan-row[data-family="'+row.dataset.family+'"]')];
  const groupRows=()=>[...registerBody.querySelectorAll('.orphan-row[data-sponsor-group="'+group+'"]')];
  if(button.matches('[data-add-batch-family]')){
   const id=group+'-new-'+Date.now(),mother=makeBatchMother(id),next=makeBatchOrphan(id,group);
   groupRows().at(-1).after(next);next.prepend(mother);refreshBatchRowspans(group);
  }else if(button.matches('.add-orphan')){
   const related=rowsForFamily();const next=makeBatchOrphan(row.dataset.family,group);related.at(-1).after(next);const mother=related[0].querySelector('.mother-span-cell');if(mother)mother.rowSpan=related.length+1;refreshBatchRowspans(group);
  }else if(button.matches('.remove-orphan')){
   const related=rowsForFamily();if(related.length>1){
    const mother=row.querySelector('.mother-span-cell');if(mother&&related[1])related[1].prepend(mother);
    if(groupRows()[0]===row){const sponsor=[...row.querySelectorAll('.sponsor-span-cell')],next=groupRows()[1];if(next){next.prepend(...sponsor.slice(0,4));next.append(...sponsor.slice(4));}}
    row.remove();refreshBatchRowspans(group);
   }
  }else if(button.matches('.remove-family')){
   const related=rowsForFamily();if(groupRows().length>related.length){
    const all=groupRows(),wasFirst=all[0]===related[0],sponsor=wasFirst?[...related[0].querySelectorAll('.sponsor-span-cell')]:[];
    related.forEach(r=>r.remove());
    if(wasFirst){const next=groupRows()[0];if(next){next.prepend(...sponsor.slice(0,4));next.append(...sponsor.slice(4));}}
    refreshBatchRowspans(group);
   }
  }else if(button.matches('.add-donation')){
   row.querySelector('.donations').append($('#donationTemplate').content.cloneNode(true));
  }else if(button.matches('.remove-donation'))button.closest('.donation-row').remove();
  updateBatchTotals();
 });
}
function makeBatchMother(id){const cell=$('#motherCellTemplate').content.querySelector('td').cloneNode(true);cell.dataset.family=id;cell.querySelector('.mother-name').value='';return cell;}
function makeBatchOrphan(family,group){const row=$('#orphanRowTemplate').content.querySelector('tr').cloneNode(true);row.dataset.family=family;row.dataset.sponsorGroup=group;row.dataset.batchChild='1';return row;}
function refreshBatchRowspans(group){
 const rows=[...$('#families').querySelectorAll('.orphan-row[data-sponsor-group="'+group+'"]')],first=rows[0];if(!first)return;
 first.querySelectorAll('.sponsor-span-cell').forEach(c=>c.rowSpan=rows.length);
 const families=[...new Set(rows.map(r=>r.dataset.family))];
 families.forEach(id=>{const related=rows.filter(r=>r.dataset.family===id),mother=related[0].querySelector('.mother-span-cell');if(mother)mother.rowSpan=related.length;});
}
const targetForm=$('#entryForm');
if(targetForm)targetForm.addEventListener('submit',()=>{
 if(pendingIndex!==null&&records.length){try{sessionStorage.setItem(storageKey,JSON.stringify({records,raw:input.value}));sessionStorage.setItem(pendingKey,String(pendingIndex));}catch(error){status.textContent='تعذر الاحتفاظ ببقية السجلات في الجلسة؛ يمكنك إعادة لصق الرسالة بعد الحفظ.';}}
});

const batchForm=$('#entryForm');
if(batchForm)batchForm.addEventListener('submit',event=>{
 if(batchForm.dataset.batchMode!=='1')return;
 const payload=collectBatch(),problems=[];
 payload.forEach((r,i)=>{
  if(!r.sponsor_name)problems.push('اسم الكفيل '+(i+1));
  if(!r.entry_date&&!r.return_date)problems.push('تاريخ الانضمام أو الرجوع للكفيل '+(i+1));
  const hasReturn=!!r.return_date||!!r.mothers_count;
  if(hasReturn&&(!/^\d{4}-\d{2}-\d{2}$/.test(r.return_date)||!Number.isSafeInteger(Number(r.mothers_count))||Number(r.mothers_count)<1))problems.push('تاريخ الرجوع وعدد الأمهات للكفيل '+(i+1));
  if(!r.families.length||r.families.some(f=>!f.mother_name||!f.orphans.length||f.orphans.some(o=>!o.name||o.amount===''||!Number.isSafeInteger(Number(o.amount))||Number(o.amount)<0||!Number.isSafeInteger(Number(o.services))||Number(o.services)<0)))problems.push('بيانات الأسرة أو المبالغ للكفيل '+(i+1));
  const totalS=r.families.reduce((n,f)=>n+f.orphans.reduce((x,o)=>x+Number(o.amount||0),0),0);
  const totalV=r.families.reduce((n,f)=>n+f.orphans.reduce((x,o)=>x+Number(o.services||0),0),0);
  if(r.expected_sponsorship_total!==''&&Number(r.expected_sponsorship_total)!==totalS)problems.push('إجمالي الكفالة لا يطابق التوزيع للكفيل '+(i+1));
  if(r.expected_services_total!==''&&Number(r.expected_services_total)!==totalV)problems.push('إجمالي الخدمات لا يطابق التوزيع للكفيل '+(i+1));
 });
 if(problems.length){event.preventDefault();status.textContent='راجع: '+[...new Set(problems)].join('، ');status.scrollIntoView({block:'center'});return;}
 $('#whatsappBatchPayload').value=JSON.stringify(payload);
 if(!window.confirm('سيتم حفظ '+payload.length+' كفلاء في معاملة واحدة. إذا فشل أي سجل فلن يُحفظ أي سجل. هل تريد المتابعة؟')){event.preventDefault();$('#whatsappBatchPayload').value='';}
});
document.addEventListener('input',event=>{
 if(!event.target||!event.target.matches||!event.target.matches('#returnDate,#mothersCount'))return;
 syncReturnDateNote($('#entryDate'),returnFieldsFilled($('#returnDate'),$('#mothersCount')));
});
const batchCancel=$('#whatsappBatchCancel');
if(batchCancel)batchCancel.addEventListener('click',()=>showBatchForm(false));

restoreQueue();
})();
