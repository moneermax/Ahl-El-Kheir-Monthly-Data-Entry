(() => {
 'use strict';
 const form=document.getElementById('entryForm');
 const warning=document.getElementById('entryDuplicateWarning');
 if(!form||!warning)return;

 const csrf=form.querySelector('input[name="_csrf"]');
 let timer=null,requestNo=0;

 const normalize=value=>String(value||'')
  .replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))
  .replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))
  .replace(/[أإآ]/g,'ا').replace(/ى/g,'ي').replace(/ة/g,'ه')
  .replace(/\u0640/g,'').replace(/\s+/g,' ').trim().toLowerCase();

 async function deleteEntry(item,button){
  const details=[
   'الكفيل: '+item.sponsor_name,'الأم: '+item.mother_name,'اليتيم: '+item.orphan_name,
   'تاريخ الإدخال: '+item.entry_date,
   'الكفالة: '+Number(item.sponsorship_amount).toLocaleString('en-US'),
   'الخدمات: '+Number(item.services_amount).toLocaleString('en-US')
  ].join('\n');
  const message='هل تريد حذف هذا الإدخال الشهري السابق فقط؟\n\n'+details+
   '\n\nسيُحذف هذا الإدخال الشهري المحدد فقط. ستبقى علاقة الكفالة والتبرعات كما هي.';
  if(!window.confirm(message))return;
  button.disabled=true;
  const originalText=button.textContent;
  button.textContent='جارٍ الحذف…';
  try{
   const body=new URLSearchParams({
    _csrf:csrf?.value||'',entry_id:String(item.entry_id||''),
    sponsor_id:String(item.sponsor_id||''),entry_date:String(item.entry_date||'')
   });
   const response=await fetch('api/delete_entry_duplicate.php',{
    method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},
    body,credentials:'same-origin'
   });
   const result=await response.json();
   if(!response.ok||!result.success)throw new Error(result.error||'تعذر حذف الإدخال المحدد.');
   await check();
  }catch(error){
   button.disabled=false;button.textContent=originalText;
   const note=document.createElement('div');note.className='small fw-bold mt-2 text-danger';
   note.textContent=error.message||'تعذر حذف الإدخال. حدّث الصفحة وحاول مرة أخرى.';
   warning.append(note);
  }
 }

 function submittedPairs(){
  const pairs=new Set();
  const rows=[...form.querySelectorAll('.orphan-row')];
  rows.forEach(row=>{
   const familyId=row.dataset.family;
   const mother=form.querySelector('.mother-span-cell[data-family="'+familyId+'"] .mother-name');
   let sponsor='';
   if(form.dataset.batchMode==='1'){
    const group=row.dataset.sponsorGroup;
    const first=rows.find(candidate=>candidate.dataset.sponsorGroup===group);
    sponsor=first?.querySelector('[data-field="sponsor"]')?.value||'';
   }else sponsor=form.querySelector('#sponsorName')?.value||'';
   pairs.add(normalize(sponsor)+'|'+normalize(mother?.value)+'|'+normalize(row.querySelector('.orphan-name')?.value));
  });
  return pairs;
 }

 function render(entries){
  warning.replaceChildren();
  if(!entries.length){warning.hidden=true;return;}
  const heading=document.createElement('div');
  heading.className='fw-bold mb-2';
  heading.textContent='تنبيه: توجد إدخالات سابقة لهذا الكفيل في شهر التقرير نفسه. إذا كان تخصيص الأم/اليتيم ومبالغه مطابقاً، فسيتخطاه الحفظ ولن يكرر الإجمالي. إذا اختلفت مبالغ الكفالة أو الخدمات، فسيُوقف الحفظ للمراجعة ولن يستبدل أي مبلغ تلقائياً.';
  warning.append(heading);
  const tableWrap=document.createElement('div');tableWrap.className='table-responsive';
  const table=document.createElement('table');table.className='table table-sm table-bordered table-warning align-middle mb-0';
  const thead=document.createElement('thead'),headRow=document.createElement('tr');
  ['الكفيل','الأم / اليتيم','تاريخ الإدخال','الكفالة','الخدمات','المطابقة','إجراء'].forEach(label=>{
   const th=document.createElement('th');th.textContent=label;headRow.append(th);
  });
  thead.append(headRow);table.append(thead);
  const submitted=submittedPairs(),tbody=document.createElement('tbody');
  entries.forEach(item=>{
   const tr=document.createElement('tr');
   const exact=submitted.has(normalize(item.sponsor_name)+'|'+normalize(item.mother_name)+'|'+normalize(item.orphan_name));
   [
    item.sponsor_name,item.mother_name+' / '+item.orphan_name,item.entry_date,
    Number(item.sponsorship_amount).toLocaleString('en-US'),
    Number(item.services_amount).toLocaleString('en-US'),
    exact?'نفس الأم واليتيم موجودان':'إدخال سابق للكفيل'
   ].forEach((value,index)=>{
    const td=document.createElement('td');td.textContent=String(value??'');
    if(index===5&&exact)td.className='fw-bold text-danger';tr.append(td);
   });
   const actionCell=document.createElement('td');actionCell.className='text-nowrap';
   const button=document.createElement('button');button.type='button';
   button.className='btn btn-outline-danger btn-sm';button.textContent='حذف الإدخال';
   button.setAttribute('aria-label','حذف الإدخال السابق رقم '+item.entry_id);
   button.addEventListener('click',()=>deleteEntry(item,button));
   actionCell.append(button);tr.append(actionCell);tbody.append(tr);
  });
  table.append(tbody);tableWrap.append(table);warning.append(tableWrap);warning.hidden=false;
 }

 async function fetchEntries(sponsorId,sponsorName,date){
  if((!sponsorId&&!sponsorName)||!date)return [];
  const body=new URLSearchParams({
   _csrf:csrf?.value||'',sponsor_id:sponsorId||'',sponsor_name:sponsorName||'',entry_date:date
  });
  const response=await fetch('api/check_entry_duplicates.php',{
   method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},
   body,credentials:'same-origin'
  });
  if(!response.ok)throw new Error('Duplicate check failed');
  const data=await response.json();
  return Array.isArray(data.entries)?data.entries:[];
 }

 async function check(){
  const current=++requestNo;
  try{
   let entries=[];
   if(form.dataset.batchMode==='1'){
    const rows=[...form.querySelectorAll('.orphan-row[data-sponsor-group]')];
    const groupIds=[...new Set(rows.map(row=>row.dataset.sponsorGroup))];
    const checks=groupIds.map(group=>{
     const groupRows=rows.filter(row=>row.dataset.sponsorGroup===group),first=groupRows[0];
     return {
      name:first?.querySelector('[data-field="sponsor"]')?.value?.trim()||'',
      date:first?.querySelector('[data-field="date"]')?.value||''
     };
    });
    const results=await Promise.all(checks.map(item=>fetchEntries('',item.name,item.date)));
    entries=results.flat();
   }else{
    const sponsorSelect=form.querySelector('#existingSponsor');
    const sponsorName=form.querySelector('#sponsorName');
    const entryDate=form.querySelector('#entryDate');
    const id=sponsorSelect?.value||'';
    const name=id?'':(sponsorName?.value||'').trim();
    entries=await fetchEntries(id,name,entryDate?.value||'');
   }
   if(current!==requestNo)return;
   render(entries);
  }catch(error){
   if(current!==requestNo)return;
   warning.replaceChildren();
   const note=document.createElement('div');note.className='small';
   note.textContent='تعذر التحقق من الإدخالات السابقة حالياً. سيظل الحفظ متاحاً؛ راجع تقرير الشهر إذا كنت تشك في التكرار.';
   warning.append(note);warning.hidden=false;
  }
 }

 function schedule(){clearTimeout(timer);timer=setTimeout(check,250);}
 form.addEventListener('input',event=>{
  if(event.target.matches('#sponsorName,#entryDate,#existingSponsor,.mother-name,.orphan-name,[data-field="sponsor"],[data-field="date"]'))schedule();
 });
 form.addEventListener('change',event=>{
  if(event.target.matches('#entryDate,#existingSponsor,[data-field="date"]'))schedule();
 });
 form.addEventListener('submit',schedule);
 window.addEventListener('mde:batch-rendered',schedule);
 schedule();
})();