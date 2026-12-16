'use strict';
const $ = id => document.getElementById(id);
const root = $('uploadCenter');
const actionRoot = document.querySelector('[data-action-endpoint]');
const config = {
  maxBytes: Number(root?.dataset.maxBytes || 100 * 1024 * 1024),
  upload: root?.dataset.uploadEndpoint || '/api/upload',
  action: root?.dataset.actionEndpoint || actionRoot?.dataset.actionEndpoint || '/',
  csrf: root?.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.content || '',
};
const queue = [];
const MAX = config.maxBytes;
const allowed = new Set('xlsx xls csv txt pdf docx doc zip png jpg jpeg webp json'.split(' '));
// Endpoint JSON lama (?action=..., api.php) dipetakan ke route Laravel.
const actionUrl = action => {
  const base = config.action.replace(/\/$/, '');
  return `${base}/api/${action}`;
};
const csrfHeaders = extra => ({ 'X-CSRF-TOKEN': config.csrf, 'Accept': 'application/json', ...extra });
let running = false, logBusy = false;
const statusLabels = {queued:'Antrean',uploading:'Uploading',saving:'Parsing / saving',success:'Berhasil',partial:'Parse sebagian',parsefailed:'Parse gagal',failed:'Upload gagal'};
const statusColors = {queued:'secondary',uploading:'primary',saving:'info',success:'success',partial:'warning',parsefailed:'danger',failed:'danger'};
const bytes = n => n < 1024 ? `${n} B` : n < 1048576 ? `${(n/1024).toFixed(1)} KB` : `${(n/1048576).toFixed(2)} MB`;
function makeId(){return Array.from(crypto.getRandomValues(new Uint8Array(16)), x=>x.toString(16).padStart(2,'0')).join('');}
function addFiles(files){
  for(const file of files){
    const ext=file.name.split('.').pop().toLowerCase();
    const invalid = file.size>MAX ? 'Ukuran melebihi 100 MB' : !file.name.includes('.') || !allowed.has(ext) ? 'Ekstensi tidak didukung' : '';
    const item={id:makeId(),file,progress:0,state:invalid?'failed':'queued',note:invalid||'Menunggu upload',invalid:!!invalid};
    queue.push(item); createRow(item);
    if(invalid) reportClientRejection(item);
  }
  updateSummary();
}
function createRow(item){
  if(queue.length===1) $('rows').replaceChildren();
  const tr=document.createElement('tr');
  const name=document.createElement('td');name.className='file-name fw-semibold';name.textContent=item.file.name;
  const size=document.createElement('td');size.textContent=bytes(item.file.size);
  const p=document.createElement('td');p.className='file-progress';
  const bar=document.createElement('div');bar.className='progress';bar.setAttribute('role','progressbar');bar.setAttribute('aria-label',item.file.name);bar.setAttribute('aria-valuemin','0');bar.setAttribute('aria-valuemax','100');
  const fill=document.createElement('div');fill.className='progress-bar';bar.append(fill);
  const pct=document.createElement('span');pct.className='small text-secondary';p.append(bar,pct);
  const s=document.createElement('td');const badge=document.createElement('span');s.append(badge);
  const note=document.createElement('td');note.className='note text-secondary';
  tr.append(name,size,p,s,note);$('rows').append(tr);item.ui={bar,fill,pct,badge,note}; updateRow(item);
}
function updateRow(item){const {bar,fill,pct,badge,note}=item.ui;fill.style.width=item.progress+'%';fill.className='progress-bar'+(item.state==='success'?' bg-success':item.state==='failed'?' bg-danger':'');bar.setAttribute('aria-valuenow',item.progress);pct.textContent=item.progress+'%';badge.className='badge text-bg-'+statusColors[item.state];badge.textContent=statusLabels[item.state];note.textContent=item.note;}
function updateSummary(){
 const good=queue.filter(x=>x.state==='success').length, bad=queue.filter(x=>['failed','parsefailed','partial'].includes(x.state)).length, pending=queue.filter(x=>x.state==='queued').length;
 $('total').textContent=queue.length;$('success').textContent=good;$('failed').textContent=bad;$('pending').textContent=pending;
 const eligible=queue.filter(x=>!x.invalid), weight=eligible.reduce((a,x)=>a+Math.max(1,x.file.size),0);
 const pct=weight?Math.round(eligible.reduce((a,x)=>a+Math.max(1,x.file.size)*x.progress,0)/weight):0;
 $('overall').style.width=pct+'%';$('overall').parentElement.setAttribute('aria-valuenow',pct);$('overallText').textContent=pct+'% transfer';
 const results=queue.map(x=>x.parse).filter(Boolean); for(const key of ['total','success','failed']) $('row'+key).textContent=results.reduce((n,x)=>n+x[key],0).toLocaleString('id-ID');
 $('status').textContent=running?'Upload berjalan. File diproses satu per satu.':queue.length?`${good} berhasil · ${bad} gagal · ${pending} menunggu`:'Belum ada file yang dipilih.';
 $('start').disabled=running||!pending;$('retry').disabled=running||!queue.some(x=>(x.state==='failed'||(x.state==='parsefailed'&&x.parse?.complete===false))&&!x.invalid);$('clear').disabled=running||!queue.length;
}
function setItem(item,state,progress,note){Object.assign(item,{state,progress,note});updateRow(item);updateSummary();}
async function reportClientRejection(item){try{const response=await fetch(actionUrl('reject'),{method:'POST',headers:csrfHeaders({'Content-Type':'application/json'}),body:JSON.stringify({id:item.id,name:item.file.name,size:item.file.size,reason:item.note})});if(!response.ok)throw Error();}catch{item.note+=' · gagal mencatat log penolakan';updateRow(item);}finally{refreshLog();}}
function paintParsing(item,stage){
 const p=item.parse||{}, n=p.total||0, expected=p.expected, known=Number.isFinite(expected), pct=known&&expected>0?Math.min(100,Math.round(n/expected*100)):stage==='done'&&p.complete?100:0;
 const bar=$('parseBar');bar.style.width=(stage==='reading'&&!known?100:pct)+'%';bar.className='progress-bar '+(stage==='reading'&&!known?'progress-bar-striped progress-bar-animated bg-primary':p.complete===false&&stage==='done'?'bg-danger':'bg-success');
 if(stage==='reading'&&!known) bar.parentElement.removeAttribute('aria-valuenow');else bar.parentElement.setAttribute('aria-valuenow',pct);
 $('parseText').textContent=stage==='reading'&&!known?'Menghitung row…':p.status==='SKIPPED'?'Dilewati':pct+'%';
 $('parseDetail').textContent=`${item.file.name} · ${n.toLocaleString('id-ID')}/${known?expected.toLocaleString('id-ID'):'?'} row · ${(p.success||0).toLocaleString('id-ID')} berhasil · ${(p.failed||0).toLocaleString('id-ID')} gagal${stage==='done'&&p.reason?' · '+p.reason:''}`;
 const stages=['upload','stored','reading','parsing','done']; const fatal=stage==='done'&&p.complete===false; const at=fatal?(item.lastStage??2):stages.indexOf(stage); if(stage!=='done') item.lastStage=at; for(const el of $('stages').children){const i=stages.indexOf(el.dataset.stage);el.classList.toggle('active',!fatal&&i===at);el.classList.toggle('done',i<at);el.classList.toggle('stage-error',fatal&&i===at);}
}
function upload(item){return new Promise(resolve=>{
 const xhr=new XMLHttpRequest();const form=new FormData();form.append('id',item.id);form.append('file',item.file,item.file.name);const period=$('uploadPeriod')?.value||'';const uploader=$('uploadUploader')?.value.trim()||'';const marketplace=$('uploadMarketplace')?.value||'';if(period)form.append('period',period);if(uploader)form.append('uploader',uploader);if(marketplace)form.append('marketplace',marketplace);
 let offset=0, pending='', final=null, stored=false, protocolError=false;
 item.parse=null;item.result=null;paintParsing(item,'upload');setItem(item,'uploading',0,'Mengirim file ke server');xhr.open('POST',config.upload);xhr.setRequestHeader('X-CSRF-TOKEN',config.csrf);xhr.setRequestHeader('Accept','application/x-ndjson');xhr.timeout=600000;
 function consume(last=false){
   const all=xhr.responseText;pending+=all.slice(offset);offset=all.length;const lines=pending.split('\n');pending=lines.pop();if(last&&pending.trim()){lines.push(pending);pending='';}
   for(const line of lines){if(!line.trim())continue;let e;try{e=JSON.parse(line);}catch{protocolError=true;continue;}
     if(e.type==='stored'){stored=true;setItem(item,'saving',100,'File tersimpan; memulai pembacaan');paintParsing(item,'stored');}
     else if(e.type==='progress'){item.parse=e;paintParsing(item,e.stage);setItem(item,'saving',100,`${e.total} row diproses · ${e.success} berhasil · ${e.failed} gagal`);}
     else if(e.type==='done'){final=e;}else if(e.ok===false){final=e;}
   }
 }
 xhr.upload.onprogress=e=>{if(e.lengthComputable){const p=Math.min(100,Math.round(e.loaded/e.total*100));setItem(item,p===100?'saving':'uploading',p,p===100?'File terkirim; menunggu server':'Mengirim file ke server');}};
 xhr.upload.onload=()=>setItem(item,'saving',100,'File terkirim; menunggu penyimpanan dan parsing');
 xhr.onprogress=()=>consume();
 xhr.onload=()=>{consume(true);if(!protocolError&&xhr.status>=200&&xhr.status<300&&final?.ok===true){item.parse=final.parse;item.result=final.parse?.attempt?final.parse:null;const p=item.parse;const state=p?.status==='PARTIAL'?'partial':['FAILED','EMPTY'].includes(p?.status)?'parsefailed':'success';paintParsing(item,'done');setItem(item,state,100,p?.status==='SKIPPED'?'File tersimpan · Parsing dilewati':p?`File tersimpan · ${p.status} · ${p.total} row · ${p.success} sukses · ${p.failed} gagal${p.reason?' · '+p.reason:''}`:final.message);}
 else{setItem(item,'failed',item.progress,final?.message||(stored?'File tersimpan; hasil parsing belum terkonfirmasi.':'HTTP '+xhr.status+': respons server tidak valid'));}resolve();};
 xhr.onerror=()=>{setItem(item,'failed',item.progress,'Koneksi terputus; status server belum pasti. Ulangi untuk konfirmasi.');resolve();};
 xhr.ontimeout=()=>{setItem(item,'failed',item.progress,'Timeout; status server belum pasti. Ulangi untuk konfirmasi.');resolve();};
 xhr.send(form);
});}
let resultKind='success', resultVersion=0, resultsAbort=null;const viewing=[];
function textNode(tag,value,className=''){const el=document.createElement(tag);el.textContent=value??'';if(className)el.className=className;return el;}
function syncResultFiles(){const select=$('resultFile'),old=select.value;select.replaceChildren(new Option('Semua file','all'));for(const item of [...queue,...viewing].filter(x=>x.result))select.add(new Option(item.file.name+(x.fromHistory?' (tersimpan)':''),item.id));if([...select.options].some(x=>x.value===old))select.value=old;}
function resultGroup(item,row,groups){
 const key=item.id+'\u0000'+row.sheet;let g=groups.get(key);if(g)return g;
 const section=document.createElement('section');section.className='result-group';section.append(textNode('h3',`${item.file.name} / ${row.sheet}`));
 const table=document.createElement('table');table.className='table result-table table-hover';const head=table.createTHead().insertRow();
 for(const v of ['Row','Status',...(resultKind==='failed'?['Alasan']:[]),...row.headers])head.append(textNode('th',String(v??'')));
 const body=table.createTBody();section.append(table);$('resultTables').append(section);g={head,body,width:row.headers.length};groups.set(key,g);return g;
}
function rowElement(row,g,kind){
 const width=Math.max(row.headers.length,row.values.length);while(g.width<width){g.width++;g.head.append(textNode('th',`Extra column ${g.width}`));}
 const tr=document.createElement('tr');tr.append(textNode('td',row.row));const status=textNode('td','');status.append(textNode('span',kind==='success'?'SUCCESS':'FAILED','badge text-bg-'+(kind==='success'?'success':'danger')));tr.append(status);if(kind==='failed')tr.append(textNode('td',row.reason,'reason text-danger'));
 for(let i=0;i<width;i++){const v=row.values[i];tr.append(textNode('td',v===null||v===undefined?'—':typeof v==='object'?JSON.stringify(v):String(v),v===null||v===undefined?'empty':''));}return tr;
}
async function loadResults(){
 const version=++resultVersion;if(resultsAbort)resultsAbort.abort();resultsAbort=new AbortController();const signal=resultsAbort.signal;
 const kind=resultKind, filter=$('resultFile').value;const items=[...queue,...viewing].filter(x=>x.result&&(filter==='all'||x.id===filter));
 for(const k of ['success','failed'])$('result'+k[0].toUpperCase()+k.slice(1)).textContent=items.reduce((n,x)=>n+x.result[k],0).toLocaleString('id-ID');
 const total=items.reduce((n,x)=>n+x.result[kind],0);$('resultTables').replaceChildren();let shown=0;const groups=new Map();
 if(!total){$('resultStatus').textContent=items.length?'0 row untuk tab ini.':'Belum ada hasil parsing.';$('resultTables').append(textNode('p','Tidak ada data untuk ditampilkan.','text-secondary text-center py-4 mb-0'));return;}
 try{for(const item of items){if(!item.result[kind])continue;let page=1,pages=1;do{
   $('resultStatus').textContent=`Memuat ${shown.toLocaleString('id-ID')} dari ${total.toLocaleString('id-ID')} row…`;
   const params=new URLSearchParams({id:item.id,attempt:item.result.attempt,kind,page:String(page)});
   const r=await fetch(actionUrl('results')+'?'+params,{signal,cache:'no-store',headers:{'Accept':'application/json'}});if(!r.ok)throw Error('HTTP '+r.status);const d=await r.json();if(!d.ok)throw Error(d.message||'Hasil tidak dapat dibaca');if(version!==resultVersion)return;
   const fragments=new Map();for(const row of d.rows){const g=resultGroup(item,row,groups);if(!fragments.has(g))fragments.set(g,document.createDocumentFragment());fragments.get(g).append(rowElement(row,g,kind));shown++;}for(const [g,fragment] of fragments)g.body.append(fragment);
   pages=d.pages;page++;await new Promise(resolve=>requestAnimationFrame(resolve));if(version!==resultVersion)return;
 }while(page<=pages);}
 if(version===resultVersion){if(shown!==total)throw Error('Jumlah hasil tidak cocok');$('resultStatus').textContent=`Menampilkan seluruh ${shown.toLocaleString('id-ID')} dari ${total.toLocaleString('id-ID')} row · Scroll untuk melihat data lainnya.`;}
 }catch(e){if(version===resultVersion&&!signal.aborted)$('resultStatus').textContent=`Gagal memuat seluruh hasil (${shown}/${total}): ${e.message}. Klik Refresh hasil.`;}
}
function selectResult(kind){resultKind=kind;for(const k of ['Success','Failed']){const active=k.toLowerCase()===kind;const el=$('tab'+k);el.classList.toggle('active',active);el.setAttribute('aria-selected',active);}$('resultBody').setAttribute('aria-labelledby',kind==='success'?'tabSuccess':'tabFailed');loadResults();}
if($('tabSuccess'))$('tabSuccess').onclick=()=>selectResult('success');if($('tabFailed'))$('tabFailed').onclick=()=>selectResult('failed');if($('resultFile'))$('resultFile').onchange=loadResults;if($('reloadResults'))$('reloadResults').onclick=loadResults;
async function start(){if(running)return;running=true;updateSummary();try{let item;while((item=queue.find(x=>x.state==='queued'))){await upload(item);syncResultFiles();loadResults();await refreshLog();}}finally{running=false;updateSummary();refreshLog();loadHistory();}}
async function refreshLog(){if(logBusy)return;logBusy=true;try{const res=await fetch(actionUrl('logs'),{cache:'no-store',headers:{'Accept':'application/json'}});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(!data.ok)throw Error(data.message);$('log').textContent=data.log||'Belum ada aktivitas upload.';$('log').scrollTop=$('log').scrollHeight;$('logStatus').textContent='Terakhir diperbarui: '+new Date().toLocaleTimeString('id-ID');}catch(e){$('logStatus').textContent='Log tidak dapat dimuat: '+e.message;}finally{logBusy=false;}}
const on=(id,handler)=>{const el=$(id);if(el)el.addEventListener('click',handler);};
on('choose',e=>{e.stopPropagation();$('files').click();});on('drop',e=>{if(e.target!==$('files'))$('files').click();});
const dropEl=$('drop');if(dropEl)dropEl.addEventListener('keydown',e=>{if(e.target===dropEl&&(e.key==='Enter'||e.key===' ')){e.preventDefault();$('files').click();}});
if($('files'))$('files').onchange=e=>{addFiles(e.target.files);e.target.value='';};
if(dropEl){for(const event of ['dragenter','dragover'])dropEl.addEventListener(event,e=>{e.preventDefault();dropEl.classList.add('drag');});for(const event of ['dragleave','drop'])dropEl.addEventListener(event,e=>{e.preventDefault();dropEl.classList.remove('drag');});dropEl.addEventListener('drop',e=>addFiles(e.dataTransfer.files));}
if($('start'))$('start').onclick=start;if($('retry'))$('retry').onclick=()=>{for(const item of queue)if((item.state==='failed'||(item.state==='parsefailed'&&item.parse?.complete===false))&&!item.invalid)setItem(item,'queued',0,'Menunggu retry');start();};
if($('clear'))$('clear').onclick=()=>{if(running)return;queue.length=0;syncResultFiles();loadResults();$('parseBar').style.width='0%';$('parseBar').className='progress-bar bg-success';$('parseBar').parentElement.setAttribute('aria-valuenow',0);$('parseText').textContent='0%';$('parseDetail').textContent='Menunggu upload file.';for(const e of $('stages').children)e.classList.remove('active','done','stage-error');$('rows').innerHTML='<tr><td colspan="5" class="text-center text-secondary py-4">Belum ada file.</td></tr>';updateSummary();};if($('refresh'))$('refresh').onclick=refreshLog;

const historyUrl = root?.dataset.uploadsEndpoint || '/api/uploads';
const statusNames = {SUCCESS:'Berhasil',PARTIAL:'Sebagian',FAILED:'Gagal',EMPTY:'Kosong',SKIPPED:'Dilewati',STORED:'Tersimpan',RUNNING:'Berjalan'};
const marketplaceLabels = {bertamed:'Bertamed',saimed:'Saimed'};
async function loadHistory(){
 const body=$('historyRows'); if(!body) return;
 try{
  const period=$('historyPeriod')?.value||''; const url=historyUrl+(period?'?period='+encodeURIComponent(period):'');
  const r=await fetch(url,{cache:'no-store',headers:{'Accept':'application/json'}}); if(!r.ok) throw Error('HTTP '+r.status);
  const d=await r.json(); if(!d.ok) throw Error(d.message||'Gagal memuat riwayat');
  const list=d.uploads||[]; body.replaceChildren();
  if(!list.length){body.innerHTML='<tr><td colspan="7" class="text-center text-secondary py-4">Belum ada upload tersimpan.</td></tr>';return;}
  for(const up of list){
   const tr=document.createElement('tr');
   tr.append(textNode('td',up.created_at?new Date(up.created_at.replace(' ','T')).toLocaleString('id-ID'):'—','small'));
   tr.append(textNode('td',up.period?up.period.label:'—','small'));
   const nameTd=textNode('td',up.name,'fw-semibold'); tr.append(nameTd);
   tr.append(textNode('td',[up.marketplace?(marketplaceLabels[up.marketplace]||up.marketplace):'',up.uploader||''].filter(Boolean).join(' · ')||'—','small'));
   const st=textNode('td',''); const cls=up.status==='SUCCESS'?'success':up.status==='PARTIAL'?'warning':['FAILED','EMPTY'].includes(up.status)?'danger':'secondary';
   st.append(textNode('span',statusNames[up.status]||up.status,'badge text-bg-'+cls)); tr.append(st);
   const rowsTd=textNode('td',`${(up.success||0).toLocaleString('id-ID')} / ${(up.total||0).toLocaleString('id-ID')}`,'text-end small'); tr.append(rowsTd);
   const act=textNode('td','');
   if(up.attempt&&(up.total||0)>0){
    const btn=document.createElement('button');btn.type='button';btn.className='btn btn-sm btn-outline-primary';btn.textContent='Lihat hasil';
    btn.onclick=()=>openStored(up); act.append(btn);
   }
   tr.append(act); body.append(tr);
  }
 }catch(e){body.innerHTML='<tr><td colspan="7" class="text-center text-danger py-4">Riwayat tidak dapat dimuat: '+String(e.message||e)+'</td></tr>';}
}
function registerStored(up){
 let item=viewing.find(x=>x.id===up.id);
 if(!item){
  item={id:up.id,fromHistory:true,file:{name:up.name,size:0},state:'success',progress:100,note:'Tersimpan',parse:null,marketplace:up.marketplace||'',result:up.attempt?{status:up.status,total:up.total,expected:up.total,success:up.success,failed:up.failed,complete:true,reason:'',attempt:up.attempt}:null};
  viewing.push(item);
 }
 return item;
}
function openStored(up){
 registerStored(up);
 syncResultFiles();
 const select=$('resultFile'); if(select&&[...select.options].some(x=>x.value===up.id)) select.value=up.id;
 loadResults();
 $('resultPanel')?.scrollIntoView({behavior:'smooth',block:'start'});
}
window.ucStored={registerStored,openStored,syncResultFiles,loadResults:()=>loadResults()};
$('reloadHistory')?.addEventListener('click',loadHistory);$('historyPeriod')?.addEventListener('change',loadHistory);

async function runRecap(){
 const body=$('recapRows'); if(!body) return;
 const column=$('recapColumn')?.value.trim()||''; const year=$('recapYear')?.value||'';
 if(!column){body.innerHTML='<tr><td colspan="3" class="text-center text-secondary py-3">Isi nama kolom dulu.</td></tr>';return;}
 body.innerHTML='<tr><td colspan="3" class="text-center text-secondary py-3">Menghitung…</td></tr>';
 try{
  const r=await fetch(actionUrl('summary')+'?'+new URLSearchParams({column,year}),{cache:'no-store',headers:{'Accept':'application/json'}});
  if(!r.ok) throw Error('HTTP '+r.status);
  const d=await r.json(); if(!d.ok) throw Error(d.message||'Rekap gagal');
  body.replaceChildren();
  if(!d.periods.length){body.innerHTML='<tr><td colspan="3" class="text-center text-secondary py-3">Tidak ada nilai angka untuk kolom itu pada tahun '+year+'.</td></tr>';return;}
  let total=0;
  for(const p of d.periods){
   total+=p.value;
   const tr=document.createElement('tr');
   tr.append(textNode('td',p.period,'small fw-semibold'));
   tr.append(textNode('td',p.value.toLocaleString('id-ID',{maximumFractionDigits:6}),'text-end'));
   tr.append(textNode('td',p.rows.toLocaleString('id-ID'),'text-end small text-secondary'));
   body.append(tr);
  }
  const tr=document.createElement('tr'); tr.className='table-light';
  tr.append(textNode('td','Total setahun','small fw-bold'));
  tr.append(textNode('td',total.toLocaleString('id-ID',{maximumFractionDigits:6}),'text-end fw-bold'));
  tr.append(textNode('td','','text-end')); body.append(tr);
 }catch(e){body.innerHTML='<tr><td colspan="3" class="text-center text-danger py-3">Rekap gagal: '+String(e.message||e)+'</td></tr>';}
}




if($('uploadCenter')){refreshLog();setInterval(refreshLog,5000);loadHistory();}

async function checkExcelHealth(){
 const el=$('excelHealth');
 const db=$('dbHealth');
 try { const r=await fetch(actionUrl('health'),{cache:'no-store',headers:{'Accept':'application/json'}}); if(!r.ok) throw Error(); const d=await r.json(); const e=d.excel; el.className='alert small py-2 '+(e.ready?'alert-success':'alert-warning'); el.textContent=(e.ready?'Excel siap · ':'Excel belum siap · ')+e.message+(e.ready?'':' CSV tetap dapat diproses.');
  if(db){const q=d.database;if(q){db.className='alert small py-2 '+(q.ready?'alert-success':'alert-danger');db.textContent=(q.ready?'Database siap · ':'Database belum siap · ')+q.message;}} }
 catch {el.className='alert alert-warning small py-2';el.textContent='Status PHP tidak dapat diperiksa. Pastikan aplikasi dijalankan melalui server PHP.';if(db){db.className='alert alert-warning small py-2';db.textContent='Status database tidak dapat diperiksa.';}}
}
if($('uploadCenter'))checkExcelHealth();
window.ucActionUrl=actionUrl;window.ucStatusNames=statusNames;window.ucMarketplaceLabels=marketplaceLabels;window.ucTextNode=textNode;
