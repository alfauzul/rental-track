'use strict';
/* The HR pages (update-64), taken over from the separate HR App. The server draws the frame (header, bottom bar)
   and this file fills #hr-main; data comes from HrApiController. PAGES = the screens, SUB = the HR Admin tabs (work and opts are
   sections of the Settings page), ACC = roles and access levels for admins,
   ACCOUNTS = Settings > Staff, for admins without HR Admin Edit: accounts and access only, no HR details,
   A = what the buttons do (data-act). */
(()=>{
const $=(s,r=document)=>r.querySelector(s),$$=(s,r=document)=>[...r.querySelectorAll(s)];
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const pad=n=>String(n).padStart(2,'0');
const iso=d=>`${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`;
const pd=s=>new Date(+s.slice(0,4),+s.slice(5,7)-1,+s.slice(8,10));
const addDays=(s,n)=>{const d=pd(s);d.setDate(d.getDate()+n);return iso(d)};
const todayIso=()=>iso(new Date());
const monday=s=>{const d=pd(s);d.setDate(d.getDate()-(d.getDay()+6)%7);return iso(d)};
const D=s=>pd(s).toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'});
const DS=s=>pd(s).toLocaleDateString('en-GB',{weekday:'short',day:'numeric',month:'short'});
const T=t=>{const[h,m]=String(t).slice(0,5).split(':').map(Number);return `${h%12||12}:${pad(m)} ${h<12?'AM':'PM'}`};
const DT=s=>`${D(s)}, ${T(s.slice(11))}`;
const n1=n=>+(+n).toFixed(2);
const hms=s=>`${Math.floor(s/3600)}:${pad(Math.floor(s%3600/60))}:${pad(Math.floor(s%60))}`;
const MN=['January','February','March','April','May','June','July','August','September','October','November','December'];
const TYPES={annual:'Annual leave',compassionate:'Compassionate leave',exam:'Exam leave',maternity:'Maternity leave',nonpay:'Non-pay leave',emergency:'Emergency leave',medical:'Medical leave',hospitalization:'Hospitalization leave',other:'Leave'};
const STAT={draft:'Draft',converted:'From time off',pending:'Pending',approved:'Approved',rejected:'Rejected',cancelled:'Cancelled'};
const tag=s=>`<span class="tag ${s}">${STAT[s]||s}</span>`;
const AVC=[['#e8edfc','#2147c7'],['#e3f4ea','#14783a'],['#fdf0d9','#9a5b00'],['#f3e8fd','#7a2fc4'],['#fbe6e4','#b3261e'],['#e0f3f5','#0b6f7c']];
const av=(name,photo,cls='')=>{if(photo)return `<img class="pav ${cls}" src="${esc(photo)}" alt="" loading="lazy">`;
  let h=0;for(const ch of String(name))h=(h*31+ch.charCodeAt(0))%AVC.length;const c=AVC[h];return `<span class="pav ${cls}" style="background:${c[0]};color:${c[1]}" aria-hidden="true">${esc(ini(name))}</span>`};
const pn=(name,photo,cls='')=>`<span class="pn">${av(name,photo,cls)}<b>${esc(name)}</b></span>`;
const ini=s=>String(s).split(/\s+/).map(w=>w[0]).slice(0,2).join('').toUpperCase();
const plural=(n,w)=>`${n} ${w}${n===1?'':'s'}`;
const PAGES={},AFTER={};
const root=$('#hr-main'),URLS=JSON.parse(root.dataset.urls),ACC=JSON.parse(root.dataset.access||'null'),page=root.dataset.page,ACCOUNTS=page==='staff';
let me;
const st={late:{},tok:0,timer:0,week:monday(todayIso()),tsd:/^\d{4}-\d{2}-\d{2}$/.test(new URLSearchParams(location.search).get('d')||'')?new URLSearchParams(location.search).get('d'):todayIso(),sf:{ts:'all',lv:'all',to:'all'},scf:monday(todayIso()),scw:4,scOnly:false,rf:'all',apf:'all',apAll:false,at:'staff',
  sy:+todayIso().slice(0,4),sm:+todayIso().slice(5,7),suid:0,users:[],rep:[],edit:null,q:''};

async function api(a,body){
  const [name,...rest]=a.split('&'),o={credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json'}};
  if(body){o.method='POST';o.headers['X-CSRF-TOKEN']=$('meta[name=csrf-token]').content;
    if(body instanceof FormData)o.body=body;else{o.headers['Content-Type']='application/json';o.body=JSON.stringify(body)}}
  let r;try{r=await fetch(`${root.dataset.api}/${name}${rest.length?'?'+rest.join('&'):''}`,o)}catch{throw new Error('Could not reach the server. Check your connection and try again.')}
  if(r.status===401||r.status===419){location.reload();throw new Error('Your sign-in has expired. Reloading the page.')}
  if(r.status===413)throw new Error('That file is too big for the server.');
  let d;try{d=await r.json()}catch{throw new Error('The server sent an unexpected reply. Please try again.')}
  if(!r.ok){const e=new Error(d.error||'Something went wrong. Please try again.');e.data=d;throw e}
  return d;
}
let tt;function toast(m){const t=$('#toast');t.textContent=m;t.classList.add('show');clearTimeout(tt);tt=setTimeout(()=>t.classList.remove('show'),4200)}
const fld=(l,name,type='text',extra='')=>`<label>${l}<input name="${name}" type="${type}" ${extra}></label>`;

function modal(title,body,submit,{label='Save',drawer=false,after,plain=false}={}){
  const o=document.createElement('div');o.className='hr ov'+(drawer?' dr':'');
  o.innerHTML=`<form class="md" novalidate role="dialog" aria-modal="true" aria-label="${esc(title)}"><div class="mh"><b>${esc(title)}</b><button type="button" class="x" aria-label="Close">&times;</button></div><div class="mb">${body}<p class="err" role="alert"></p></div><div class="mf">${plain?'':`<button class="btn pri" disabled>${label}</button>`}<button type="button" class="btn cx">${plain?'Close':'Cancel'}</button></div></form>`;
  document.body.appendChild(o);const f=$('form',o),sb=$('.pri',f);
  const close=()=>{document.removeEventListener('keydown',esc_);after&&after();o.remove()};
  const esc_=e=>{if(e.key==='Escape')close()};document.addEventListener('keydown',esc_);
  const chk=()=>{if(sb)sb.disabled=!f.checkValidity()};
  f.addEventListener('input',chk);f.addEventListener('change',chk);chk();
  $('.x',f).onclick=$('.cx',f).onclick=close;o.addEventListener('mousedown',e=>{if(e.target===o)close()});
  f.onsubmit=async e=>{e.preventDefault();if(!sb)return;sb.disabled=true;$('.err',f).textContent='';
    try{await submit(f,close)}catch(x){$('.err',f).textContent=x.message;chk()}};
  const first=$('input:not([type=hidden]):not(:disabled),select,textarea',f);first&&first.focus({preventScroll:true});
  return {f,close,o};
}

/* ---------- shell ---------- */
function paintMe(){const a=$('.hr-av');if(!a)return;a.innerHTML=me.photo?`<img src="${esc(me.photo)}" alt="">`:esc(ini(me.name))}
async function start(){
  if(ACCOUNTS){me=JSON.parse(root.dataset.me);return render()}
  try{me=await api('me')}catch(x){root.innerHTML=`<p class="err">${esc(x.message)}</p><button class="btn" data-act="restart">Try again</button>`;return}
  paintMe();badge();render();
}
function badge(){$$('[data-hr-waiting]').forEach(b=>{b.hidden=!me.approvals;b.textContent=me.approvals>99?'99+':me.approvals})}
async function render(){
  const v=root,tk=++st.tok;
  try{const h=await PAGES[page]();if(tk!==st.tok)return;v.innerHTML=h;AFTER[page]&&AFTER[page]()}
  catch(x){if(tk===st.tok&&x.message)v.innerHTML=`<p class="err">${esc(x.message)}</p><button class="btn" data-act="retry">Try again</button>`}
}
const hdr=(b='')=>b?`<div class="ph">${b}</div>`:'';
/* Lists use the same table as the Rental page (table.jobs in app.css, update-78).
   cols = [[heading, cell class]]: 'wide' cells are hidden on phones, where a narrow-only line shows the same thing. */
const jobs=(cols,rows,empty='Nothing here yet.')=>`<div class="table-wrap"><table class="jobs"><thead><tr>${cols.map(([h,c=''])=>`<th class="${c}">${h}</th>`).join('')}</tr></thead><tbody>${rows.map(r=>`<tr ${r.attr||''}>${r.cells.map((x,i)=>`<td class="${cols[i][1]||''}">${x}</td>`).join('')}</tr>`).join('')||`<tr><td colspan="${cols.length}" class="empty muted">${empty}</td></tr>`}</tbody></table></div>`;
const table=(cols,rows)=>jobs(cols,rows.map(cells=>({cells})));
const narrow=x=>x?`<small class="narrow-only">${x}</small>`:'';
/* Status, with the row's button under it on phones (the button has its own column on wider screens). */
const stCell=(s,btn)=>tag(s)+(btn?`<span class="narrow-only">${btn}</span>`:'');
const span=(a,b)=>a===b?D(a):`<span class="nowrap">${D(a)}</span> <span class="nowrap">– ${D(b)}</span>`;
const notes=r=>[r.remarks?esc(r.remarks):'',r.decision_note?`Note: ${esc(r.decision_note)}`:'',r.attachment?`<a href="${esc(r.attachment)}" target="_blank" rel="noopener">Attachment</a>`:''].filter(Boolean).join(' &middot; ');
const LV_COLS=[['Leave','c-a'],['Date','c-b'],['Days','wide num'],['Remarks','wide remarks'],['Status','status'],['','wide acts-cell']];
const lvRow=(r,btn='')=>({cells:[`<strong>${TYPES[r.type]}</strong>${narrow(notes(r))}`,span(r.start_date,r.end_date)+narrow(plural(+r.days,'day')),n1(r.days),notes(r)||'–',stCell(r.status,btn),btn]});
const TO_COLS=[['Date','c-a'],['Time','c-b'],['Hours','wide num'],['Remarks','wide remarks'],['Status','status'],['','wide acts-cell']];
const toRow=(r,btn='')=>({cells:[`<strong class="nowrap">${DS(r.off_date)}</strong>${narrow(notes(r))}`,`<span class="nowrap">${T(r.start_time)}</span> <span class="nowrap">– ${T(r.end_time)}</span>${narrow(n1(r.hours)+' h')}`,n1(r.hours),notes(r)||'–',stCell(r.status,btn),btn]});
/* The office attendance clock (update-152): rec = {in, out, min}, or null when it has nothing for the day. */
const NOREC='No attendance record',dur=m=>`${Math.floor(m/60)} h${m%60?` ${m%60} min`:""}`;
const recTimes=r=>r?`${r.in?T(r.in):'No clock in'} &ndash; ${r.out?T(r.out):'no clock out'}${r.min===null?'':` &middot; ${dur(r.min)}`}`:NOREC;
function recBox(r,claimed,date,upTo){
  const s=(l,v)=>`<div class="stat"><small>${l}</small><b>${v}</b></div>`,none='<span class="norec">No record</span>';
  return `<div class="rec-box"><h3>Attendance clock</h3>${r?`<div class="grid rec-stats">${s('Clock in',r.in?T(r.in):none)}${s('Clock out',r.out?T(r.out):none)}${s('Duration',r.min===null?'&ndash;':dur(r.min))}${s('Timesheet claim',n1(claimed)+' h')}</div><small>Duration is from clock in to clock out${r.brk?', minus 1 hour break':''}.</small>`
    :`<p class="norec">${NOREC}</p>${upTo&&date>upTo?`<small>Attendance is uploaded up to ${D(upTo)}.</small>`:''}`}</div>`;
}
const ymSel=()=>`<label>Year<select data-chg="sy">${[0,1,2].map(i=>{const y=+todayIso().slice(0,4)-i;return `<option ${y===st.sy?'selected':''}>${y}</option>`}).join('')}</select></label>
  <label>Month<select data-chg="sm">${MN.map((n,i)=>`<option value="${i+1}" ${i+1===st.sm?'selected':''}>${n}</option>`).join('')}</select></label>`;
const hrsOf=(s,e,b)=>{if(!s||!e)return 0;const[a1,a2]=s.split(':').map(Number),[b1,b2]=e.split(':').map(Number);return Math.max(0,((b1*60+b2)-(a1*60+a2)-(+b||0))/60)};

function tocCard(to){const c=Math.max(0,Math.min(8,+to.counter||0)),dy=+to.days||0;
  return `<section class="card toc" aria-label="Time off counter"><div class="toc-main"><small class="toc-l">Time Off Counter</small><div class="toc-num"><b>${n1(c)}</b><span>of 8 hours</span></div><div class="meter" role="img" aria-label="${n1(c)} of 8 hours"><i style="width:${c/8*100}%"></i></div></div>
  <dl class="toc-notes"><div><dt>Taken this year</dt><dd>${n1(to.hours)} hours</dd></div><div><dt>Converted into leave</dt><dd>${dy>0?`${n1(dy*8)} hours = ${plural(dy,'day')}`:'None yet'}</dd></div></dl></section>`}
/* ---------- Today ---------- */
PAGES.today=async()=>{
  const d=await api('today');
  me.approvals=d.approvals;badge();
  const todo=[];
  if(d.missing_days)todo.push(['ts',`${plural(d.missing_days,'work day')} this week ${d.missing_days===1?'has':'have'} not been submitted yet`,'Open timesheet',todayIso()]);
  if(d.review.n)todo.push(['ts',`${d.review.n} auto-added ${d.review.n==1?'activity':'activities'} to review and update`,'Review',d.review.d]);
  if(d.held.n)todo.push(['ts',`${d.held.n} ${d.held.n==1?'activity':'activities'} from service work not on your timesheet yet`,'Open day',d.held.d]);
  if(d.pending.rejected)todo.push(['ts',`${plural(d.pending.rejected,'timesheet day')} rejected. Fix and send again.`,'Fix now']);
  if(d.pending.leave)todo.push(['lv',`${plural(d.pending.leave,'leave request')} waiting for approval`,'View']);
  if(d.pending.off)todo.push(['to',`${plural(d.pending.off,'time off request')} waiting for approval`,'View']);
  if(d.approvals)todo.push(['ap',`${plural(d.approvals,'item')} waiting for your approval`,'Review']);
  const who=a=>a.length?`<div class="awayrow">${a.map(p=>`<div class="away" title="${p.status==='pending'?'Pending approval':'Approved'}"><span class="ring${p.status==='pending'?' wait':''}" role="img" aria-label="${p.status==='pending'?'Pending approval':'Approved'}">${av(p.name,p.photo,'xl')}</span><small class="atype">${esc(TYPES[p.type].replace(' leave','')+(p.type==='other'?'':' leave'))}</small><b>${esc(p.name)}</b></div>`).join('')}</div>`:'<p class="muted">Nobody.</p>';
  const qa=`<a class="btn" href="${esc(URLS.sch)}">Leave schedule</a>`+(me.role==='staff'?'':`<a class="btn" href="${esc(URLS.ap)}">Approvals<span class="cnt" data-hr-waiting ${d.approvals?'':'hidden'}>${d.approvals}</span></a>`)+(me.admin_tabs.length?`<a class="btn" href="${esc(URLS.adm)}">HR Admin</a>`:''),quick=`<div class="quick">${qa}</div>`;
  return `${quick}
  <div class="sumtop"><div class="kpis"><div class="card"><small class="eyebrow">Leave to be forfeited</small><b>${n1(d.lb.forfeit.all)} days</b><small>If unused by year end</small></div><div class="card"><small class="eyebrow">Balance leave</small><b>${n1(d.balance)} days</b><small>Current year</small></div></div>
    <div class="ytab"><h3>${new Date().getFullYear()}</h3><div><span>Entitled Leave</span><b>${n1(d.lb.E)} days</b></div><div><span>Accumulated Leave Balance</span><b>${n1(d.lb.A)} days</b></div><div><span>Previous Year Leave Balance</span><b>${n1(d.lb.P)} days</b></div><div class="tot"><span>Total Leave</span><b>${n1(d.lb.total)} days</b></div></div></div>
  <div class="grid g4 sec">${[['Annual Leave',d.taken,'Leave Taken'],['Annual Leave',d.upcoming,'Upcoming Leave'],['Medical Leave',d.medical,'Leave Taken'],['Other Leave',d.other_leave,'Leave Taken']].map(([l,v,s])=>`<div class="card stat"><small>${l}</small><b>${n1(v)} <span class="un">days</span></b><small>${s}</small></div>`).join('')}</div>
  ${tocCard(d.lb.to)}
  <div class="sec card"><h2 style="margin-bottom:4px">Needs your attention</h2>${todo.length?todo.map(t=>`<div class="todo"><i></i><span>${t[1]}</span><button class="btn sm" data-act="go" data-p="${t[0]}" ${t[3]?`data-d="${t[3]}"`:''}>${t[2]}</button></div>`).join(''):'<p class="muted" style="padding:10px 0">You are all caught up.</p>'}</div>
  <div class="grid g2 sec"><div><h2 style="margin-bottom:10px">Who's away today</h2>${who(d.today)}</div><div><h2 style="margin-bottom:10px">Who's away tomorrow</h2>${who(d.tomorrow)}</div></div>`;
};
/* ---------- Requests ---------- */
/* A day of leave made from 8 hours of time off, as a row of the Leave lists. */
const convLeave=r=>({type:r.type,start_date:r.date,end_date:r.date,days:1,status:'converted',remarks:'Converted from 8 hours of time off when the counter reached 8 hours'});
const isPast=r=>(r.end_date||r.off_date)<todayIso();
const reqPage=kind=>async()=>{
  const isLv=kind==='lv',l=await api('req_list');
  st.avail=l.avail;
  let items=isLv?[...l.lv.map(r=>({k:'lv',id:r.id,date:r.start_date,end:r.end_date,s:r.status,r})),...(l.conv||[]).map((r,i)=>({k:'cv',id:'c'+i,date:r.date,end:r.date,s:'converted',r}))]:[...l.to.map(r=>({k:'to',id:r.id,date:r.off_date,end:r.off_date,s:r.status,r})),...(l.conv||[]).map((r,i)=>({k:'cv',id:'c'+i,date:r.date,end:r.date,s:'converted',r}))];
  if(st.rf==='pending')items=items.filter(i=>i.s==='pending');
  else if(st.rf==='approved')items=items.filter(i=>i.s==='approved'||i.s==='converted');
  else if(st.rf==='past')items=items.filter(i=>i.end<todayIso());
  const up=items.filter(i=>i.end>=todayIso()).sort((a,b)=>a.date<b.date?-1:1),pa=items.filter(i=>i.end<todayIso()).sort((a,b)=>a.date<b.date?1:-1);
  const row=i=>{const r=i.r;
    if(i.k==='cv'){const day=`1 day of ${TYPES[r.type].toLowerCase()}`;
      return isLv?lvRow(convLeave(r))
        :{cells:[`<strong class="nowrap">${DS(r.date)}</strong>${narrow(`8 hours converted into ${day}. See it under Leave.`)}`,`–${narrow('8 h')}`,'8',`8 hours converted into ${day}. See it under Leave.`,stCell('converted'),'']}}
    const can=i.s==='pending'||(i.s==='approved'&&i.end>=todayIso()),x=can?`<button class="btn sm bad" data-act="cancel" data-k="${i.k}" data-id="${i.id}" data-m="${i.date<todayIso()?1:0}">Cancel</button>`:'';
    return i.k==='lv'?lvRow(r,x):toRow(r,x)};
  const list=(l,none)=>jobs(isLv?LV_COLS:TO_COLS,l.map(row),none);
  const tc=isLv?'':tocCard(l.tocv);
  return hdr(`<button class="btn pri" data-act="newreq" data-k="${kind}">${isLv?'New leave request':'New time off request'}</button>${isLv?`<a class="btn" href="${esc(URLS.sch)}">Leave schedule</a>`:''}`)+tc+
  `<div class="chips" role="group" aria-label="Filter">${[['all','All'],['pending','Pending'],['approved','Approved'],['past','Past']].map(([k,n])=>`<button class="chip ${st.rf===k?'on':''}" data-act="rf" data-k="${k}" aria-pressed="${st.rf===k}">${n}</button>`).join('')}</div>
  <div class="sec" style="margin-top:12px"><h2>Upcoming</h2>${list(up,isLv?'No upcoming leave.':'No upcoming time off.')}</div>
  ${pa.length?`<div class="sec"><h2>Past</h2>${list(pa)}</div>`:''}`;
};
PAGES.lv=reqPage('lv');PAGES.to=reqPage('to');

/* ---------- Leave schedule (update-113) ----------
   One row per person, one column per day, drawn with the machine Schedule's chart (.gantt in app.css). */
/* Short names for bars too narrow for the full one. 'off' = time off. */
const LVC={annual:'AL',emergency:'EL',nonpay:'NPL',medical:'ML',hospitalization:'HL',compassionate:'CL',maternity:'MAT',exam:'EX',other:'L',off:'TO'};
const lvName=t=>t==='off'?'Time off':TYPES[t];
/* Each person's bars: leave, then one per day with time off. s and e are day numbers in the window and can lie outside it. */
function schedBars(d){
  const by={},at=x=>Math.round((pd(x)-pd(d.from))/864e5),add=(p,b)=>(by[p]=by[p]||[]).push(b);
  d.lv.forEach(r=>add(r.pid,{t:r.type,st:r.status,s:at(r.start_date),e:at(r.end_date),from:r.start_date,to:r.end_date,days:+r.days}));
  d.off.forEach(r=>{const i=at(r.off_date),time=`${T(r.start_time)} to ${T(r.end_time)}${r.status==='pending'?' (pending)':''}`,same=(by[r.pid]||[]).find(b=>b.t==='off'&&b.s===i);
    if(same){same.times.push(time);if(r.status==='approved')same.st='approved';return}
    add(r.pid,{t:'off',st:r.status,s:i,e:i,from:r.off_date,to:r.off_date,times:[time],low:(by[r.pid]||[]).some(b=>b.s<=i&&b.e>=i)})});
  return by;
}
const barWhen=b=>(b.from===b.to?D(b.from):`${D(b.from)} to ${D(b.to)}`)+(b.times?`, ${b.times.join(', ')}`:` (${plural(b.days,'day')})`);
PAGES.sch=async()=>{
  const d=await api(`leave_sched&from=${st.scf}&weeks=${st.scw}`),n=d.weeks*7,by=schedBars(d),hol=new Map(d.hol.map(h=>[h.hdate,h.name])),L=i=>`calc(var(--w) * ${i})`;
  st.scd={by,people:d.people};
  const days=Array.from({length:n},(_,i)=>addDays(d.from,i)),months=[];
  days.forEach(x=>{const k=x.slice(0,7),l=months[months.length-1];l&&l.k===k?l.n++:months.push({k,n:1})});
  const shown=st.scOnly?d.people.filter(p=>by[p.id]):d.people,used=Object.keys(LVC).filter(t=>Object.values(by).some(l=>l.some(b=>b.t===t)));
  const bar=(p,b,i)=>{const s=Math.max(0,b.s),e=Math.min(n-1,b.e),w=e-s+1;
    return `<button type="button" class="g-bar lvb t-${b.t}${b.st==='pending'?' pend':''}${b.low?' low':''}${w>4?' long':''}${b.s<0?' cut-l':''}${b.e>n-1?' cut-r':''}" style="left:${L(s)};width:${L(w)}" data-act="scbar" data-p="${p.id}" data-i="${i}" title="${esc(`${p.name}: ${lvName(b.t)}, ${barWhen(b)}, ${STAT[b.st]}`)}" aria-label="${esc(`${p.name}: ${lvName(b.t)}, ${barWhen(b)}, ${STAT[b.st]}`)}">${w>4?lvName(b.t):LVC[b.t]}</button>`};
  const now=days.indexOf(todayIso());
  return `<div class="sc-tools"><div class="mbar"><button class="btn" data-act="scnav" data-d="-1">&lsaquo; Earlier</button><button class="btn" data-act="scnav" data-d="0">Today</button><button class="btn" data-act="scnav" data-d="1">Later &rsaquo;</button></div>
    <div class="seg" role="group" aria-label="People"><button class="${st.scOnly?'':'on'}" data-act="sconly" data-v="0" aria-pressed="${!st.scOnly}">Everyone</button><button class="${st.scOnly?'on':''}" data-act="sconly" data-v="1" aria-pressed="${st.scOnly}">On leave only</button></div>
    <select data-chg="scw" aria-label="Weeks to show">${[4,8,12].map(w=>`<option value="${w}" ${w===d.weeks?'selected':''}>${w} weeks</option>`).join('')}</select></div>
  <div class="g-legend">${used.map(t=>`<span><i class="g-key lvb t-${t}"></i>${LVC[t]} = ${lvName(t)}</span>`).join('')}<span><i class="g-key lvb pend"></i>Striped = waiting for approval</span><span><i class="g-key sc-hol"></i>Public holiday</span></div>
  <div class="panel g-wrap sc-wrap"><div class="gantt sc" style="--days:${n}">
    <div class="g-head"><div class="g-unit g-corner">Name</div><div class="g-cal"><div class="g-months">${months.map(m=>`<span style="width:${L(m.n)}">${m.n>2?`${MN[+m.k.slice(5)-1].slice(0,3)} ${m.k.slice(0,4)}`:''}</span>`).join('')}</div>
      <div class="g-days">${days.map((x,i)=>`<span class="${i%7>4?'we':''}${hol.has(x)?' hol':''}${i===now?' today':''}" ${hol.has(x)?`title="${esc(hol.get(x))}"`:''}><small>${'MTWTFSS'[i%7]}</small>${+x.slice(8)}</span>`).join('')}</div></div></div>
    ${shown.map(p=>`<div class="g-row"><div class="g-unit"><span class="sc-name">${av(p.name,p.photo,'sm')}<strong title="${esc(p.name)}">${esc(p.name)}</strong></span></div><div class="g-track">${(by[p.id]||[]).map((b,i)=>bar(p,b,i)).join('')}</div></div>`).join('')||'<p class="muted" style="padding:16px">Nobody is on leave in these weeks.</p>'}
    ${days.map((x,i)=>i%7>4||hol.has(x)?`<span class="sc-day${hol.has(x)?' hol':''}" style="left:calc(var(--unit) + var(--w) * ${i})"></span>`:'').join('')}
    ${now<0?'':`<span class="g-now" style="left:calc(var(--unit) + var(--w) * ${now} + var(--w) / 2)"></span>`}
  </div></div>
  ${d.hol.length?`<p class="muted sc-hols">Public holidays: ${d.hol.map(h=>`${DS(h.hdate)} ${esc(h.name)}`).join(' &middot; ')}</p>`:''}`;
};
function newReq(kind='lv'){
  const w=me.wt,hol=new Set(me.holidays.map(h=>h.hdate)),wd=w.workdays.split(',').map(Number);
  const m=modal(kind==='lv'?'New leave request':'New time off request',`<fieldset data-k="lv" ${kind==='lv'?'':'disabled hidden'}><div class="availbal"><small>Available balance</small><b>${n1(st.avail||0)} days</b><small>Annual leave left</small></div>${fld('From','start_date','date','required')}${fld('To','end_date','date','required')}
    <div class="clash free" id="clash" hidden aria-live="polite"></div>
    <div><b>Leave type</b><div class="chips pick" style="margin-top:6px">${Object.entries(TYPES).filter(t=>t[0]!=='other').map(([k,l])=>{const off=k==='annual'&&!(st.avail>0);return `<label class="${off?'off':''}"><input type="radio" name="type" value="${k}" required ${off?'disabled aria-describedby="noann"':''}><span>${l}</span></label>`}).join('')}</div>${st.avail>0?'':'<small id="noann" class="err" style="display:block;margin-top:6px">You have no annual leave balance left, so Annual leave cannot be chosen.</small>'}</div>
    ${fld('Number of days','days','number','required min="0.5" step="0.5"')}${fld('Remarks','remarks','text','maxlength="255"')}
    ${fld('Attachment (PDF, JPG or PNG, max 5 MB)','attachment','file','accept=".pdf,.jpg,.jpeg,.png"')}
    <label>Address during leave<textarea name="address" rows="2" maxlength="255"></textarea></label></fieldset>
  <fieldset data-k="to" ${kind==='to'?'':'disabled hidden'}>${fld('Date','off_date','date','required')}<div class="row2">${fld('From','start_time','time','required')}${fld('To','end_time','time','required')}</div>
    <small id="toh" aria-live="polite"></small><label>Remarks<textarea name="remarks" rows="2" maxlength="255"></textarea></label></fieldset>`,
  async(f,close)=>{const k=kind;
    if(k==='lv'){await api('leave_add',new FormData(f))}else{
      const body=Object.fromEntries(new FormData(f));
      try{await api('timeoff_add',body)}catch(x){
        if(!(x.data&&x.data.needs_confirm))throw x;
        const c=x.data,r1=v=>String(Math.round(v*10)/10),h=v=>r1(v)+' h',dy=v=>r1(v)+(v==1?' day':' days');
        const paid=c.days-c.unpaid;
        const lv=c.unpaid>0?(paid>0?`<li>${dy(paid)} comes from annual leave, and <b>${dy(c.unpaid)}</b> is recorded as <b>unpaid leave</b>.</li>`:`<li>You have no annual leave left, so <b>${dy(c.unpaid)}</b> is recorded as <b>unpaid leave</b>.</li>`)
          :`<li><b>${dy(c.days)}</b> is deducted from your annual leave (${r1(c.balance_before)} to ${r1(c.balance_after)} days).</li>`;
        let sent=false;await new Promise(ok=>{
          const cm=modal('Confirm time off',`<p class="cfsum"><b>${h(c.accumulated)}</b> so far + <b>${h(c.request)}</b> this request = <b>${h(c.accumulated+c.request)}</b></p><p>Every 8 h is 1 day of leave. Once approved:</p><ul class="cl">${lv}<li>Your counter restarts at <b>${h(c.new_counter)}</b>.</li></ul>`,
            async(g,cl)=>{await api('timeoff_add',{...body,confirm:1});sent=true;cl()},{label:'Accept',after:ok})});
        if(!sent)return;
      }
    }
    close();toast('Request sent to your supervisor.');render()},{label:'Send request'});
  const f=m.f;
  const cl=$('#clash',f);let ct=0;
  const fill=async()=>{const s=f.start_date.value,e=f.end_date.value;cl.hidden=true;
    if(!s||!e||e<s)return;let n=0;for(let d=s;d<=e;d=addDays(d,1))if(wd.includes(pd(d).getDay()||7)&&!hol.has(d))n++;f.days.value=n||'';f.dispatchEvent(new Event('input'));
    const t=++ct;try{const r=await api(`clash&start=${s}&end=${e}`);if(t!==ct)return;cl.hidden=false;
      cl.className='clash'+(r.length?'':' free');cl.textContent=r.length?'Also away on these dates: '+r.map(x=>`${x.name}${x.status==='pending'?' (pending)':''}`).join(', '):'Nobody else is away on these dates.'}catch{}};
  f.start_date.onchange=f.end_date.onchange=fill;
  const toh=()=>{const h=hrsOf(f.start_time.value,f.end_time.value,0);$('#toh',f).textContent=h?`${n1(h)} hours`:''};
  f.start_time.oninput=f.end_time.oninput=toh;
}

/* ---------- Timesheet (daily activities) ---------- */
const LOC={in_house:'In-House',on_site:'On Site'};
/* The page opens on the list of timesheet days. A link with ?d= (+ Add new, a row, alerts) opens that day's week. */
const DAY=new URLSearchParams(location.search).has('d');
PAGES.ts=()=>DAY?weekPage():listPage();
AFTER.ts=()=>{if(DAY)tsPaint()};
async function listPage(){
  const d=await api(`sheets&y=${st.sy}&m=${st.sm}`),acts=r=>esc([...new Set(r.items.map(i=>i.activity))].join(', '))||'No activities';
  const cols=[['Date'],['Activities','wide remarks'],['Clock in','wide nowrap'],['Clock out','wide nowrap'],['Duration','wide nowrap'],['Hours','wide num'],['Status','status']],
    rec=r=>r.rec?[r.rec.in?T(r.rec.in):'–',r.rec.out?T(r.rec.out):'–',r.rec.min===null?'–':dur(r.rec.min)]:[`<span class="norec">${NOREC}</span>`,'–','–'];
  return `${d.needed?'':'<p class="banner" role="note" style="margin-bottom:12px">You do not need to submit timesheets. Days you sent before are kept here to look at.</p>'}
  <div class="tl-top"><div class="hr-filters">${ymSel()}</div>${d.needed?`<button class="btn pri" data-act="go" data-p="ts" data-d="${todayIso()}">+ Add new</button>`:''}</div>
  ${jobs(cols,d.rows.map(r=>({attr:`class="ts-row" data-act="go" data-p="ts" data-d="${r.work_date}"`,cells:[`<button type="button" class="rowbtn">${DS(r.work_date)}</button>${narrow(`${n1(r.hours)} h, ${acts(r)}`)}${narrow(recTimes(r.rec))}`,acts(r),...rec(r),n1(r.hours),tag(r.status)]})),`No timesheets in ${MN[st.sm-1]} ${st.sy}.`)}`;
}
async function weekPage(){
  const w=await api('week&start='+monday(st.tsd));st.w=w;st.week=w.start;
  const cur=monday(todayIso())===w.start;
  return hdr(`<div class="mbar" style="gap:6px"><button class="btn" data-act="wk" data-d="-7" aria-label="Previous week">&lsaquo;</button><b class="num">${DS(w.start)} to ${DS(w.end)}</b><button class="btn" data-act="wk" data-d="7" aria-label="Next week">&rsaquo;</button>${cur?'':'<button class="btn sm" data-act="wk" data-d="0">This week</button>'}</div>`)+
  `${w.needed?'<p class="muted">Pick a day, add what you worked on, then send that day to your supervisor.</p>':'<p class="banner" role="note">You do not need to submit timesheets. Days you sent before are kept here to look at.</p>'}<div id="tsw" style="margin-top:12px"></div>`;
}
function tsPaint(){
  const w=st.w,box=$('#tsw');if(!box)return;
  const sel=w.days.find(d=>d.date===st.tsd)||w.days[0];st.tsd=sel.date;
  const wk=w.days.reduce((a,d)=>a+(d.calc?d.calc.hours:0),0),drafts=w.days.filter(d=>d.ts&&d.ts.status==='draft').length;
  const strip=w.days.map(d=>{const dt=pd(d.date),s=d.ts?d.ts.status:'';
    return `<button class="dchip ${d.date===sel.date?'on':''}" data-act="tsday" data-d="${d.date}" aria-pressed="${d.date===sel.date}" aria-label="${DS(d.date)}${d.calc&&d.calc.hours>0?', '+n1(d.calc.hours)+' hours'+(s?', '+(STAT[s]||s):''):''}">
      <span class="dw">${dt.toLocaleDateString('en-GB',{weekday:'short'})}</span><b>${dt.getDate()}</b><span class="dh num">${d.calc&&d.calc.hours>0?n1(d.calc.hours)+' h':'&nbsp;'}</span><i class="dot ${s}" aria-hidden="true"></i>${d.held.length||(d.ts&&d.ts.items.some(i=>i.review))?'<i class="mark" title="Activities to review"></i>':''}</button>`}).join('');
  box.innerHTML=`<div class="dstrip" role="group" aria-label="Days of the week">${strip}</div>
  <p class="muted" style="margin:10px 2px 14px">Week total <b class="num">${n1(wk)} h</b>${drafts?` &middot; ${plural(drafts,'day')} not sent yet`:''}</p>
  <p class="latenote ${w.late.year?'has':''}">Late creation timesheets: <b>${w.late.month}</b> this month &middot; <b>${w.late.year}</b> this year</p>${dayPanel(sel)}`;
}
const REVIEW='Auto-added activity, please review and update details';
function actCard(it,acts='',review=REVIEW){
  if(it.sys)return `<div class="act sysact"><div class="ah"><b>${esc(it.activity)}</b><span class="num ahrs">${n1(it.hours)} h</span></div><p class="ad">${esc(it.description)}</p></div>`;
  return `<div class="act ${it.review?'review':''}">${it.review?`<p class="rv">${review}</p>`:''}<div class="ah"><b>${esc(it.activity)}</b><span class="num ahrs">${n1(it.hours)} h</span></div>
    <div class="am">${[it.location?LOC[it.location]:'',it.site+(it.site_detail?': '+it.site_detail:''),it.owner,it.machine_id?'Machine '+it.machine_id:'',it.issue_no?'Issue '+it.issue_no:''].filter(Boolean).map(x=>`<span>${esc(x)}</span>`).join('')}</div>
    <p class="ad">${esc(it.description)}</p>${acts}</div>`;
}
/* Reject comments stay on the day until it is approved, for the staff member and for the supervisor. */
function rejBox(list,help){
  return list&&list.length?`<div class="rej-box" role="note"><h3>${list.length>1?'Reject comments':'Reject comment'}</h3><ul>${list.map(r=>`<li><p>${esc(r.note)}</p><small>${esc(r.by)}, ${D(r.at.slice(0,10))}, ${T(r.at.slice(11,16))}</small></li>`).join('')}</ul><p class="rh">${help}</p></div>`:'';
}
function dayPanel(d){
  const t=d.ts,s=t?t.status:'',lv=d.leave&&d.leave.status==='approved',real=t?t.items:[],offIt=d.off.map(o=>({id:0,sys:true,activity:'Time Off',hours:o.hours,description:`Time off ${T(o.start_time)} to ${T(o.end_time)}${o.status==='pending'?' (pending approval)':''}. Added automatically.`})),items=[...real,...offIt],c=d.calc||{hours:0,n:0,x15:0,x2:0};
  const late=!t&&((new Date(todayIso())-new Date(d.date))/864e5>3),lateOk=!late||!!st.late[d.date];
  const needed=st.w.needed,canEdit=needed&&!d.locked&&!d.future&&!d.leave&&(!t||s==='draft'||s==='rejected');
  const tags=[];
  if(d.holiday)tags.push(['info',d.holiday]);else if(!d.workday)tags.push(['plain','Day off']);
  if(d.leave)tags.push([lv?'approved':'pending',`${TYPES[d.leave.type]||'Leave'}${lv?'':' (pending)'}`]);
  d.off.forEach(o=>tags.push(['info',`Time off ${n1(o.hours)} h`]));
  if(d.clock)tags.push(['info',`App selfie clock ${T(d.clock.in)} to ${T(d.clock.out)}`]);
  if(t&&t.late)tags.push(['bad','Late creation']);
  if(d.locked)tags.push(['plain','Month locked']);if(d.future)tags.push(['plain','Not yet']);
  const stat=(l,v)=>`<div class="stat"><small>${l}</small><b>${n1(v)}</b></div>`;
  let note='';
  if(d.leave&&needed)note+=`<p class="banner warn" role="note">You have ${lv?'':'a pending '}${esc(TYPES[d.leave.type]||'leave')} applied for this date, so you do not need to fill in a timesheet for this day. ${lv&&d.date<=todayIso()?'If you worked on this date, ask your supervisor or HR to cancel the leave, because approved leave that has already started cannot be cancelled by you.':'If you worked on this date, cancel the leave first.'} <button type="button" class="linkbtn" data-act="go" data-p="lv">Open Leave</button></p>`;
  else if(canEdit&&late&&!lateOk)note+='<p class="banner warn" role="note">This day is more than 3 days ago. To create a timesheet for it, choose <b>Late creation</b>. It will be counted as a late timesheet.</p>';
  if(s==='draft')note+=`<p class="banner">Not sent yet.${needed?' Send this day when you have added everything.':''}</p>`;
  else if(s==='pending')note+='<p class="banner">Sent to your supervisor. Waiting for approval.</p>';
  else if(s==='rejected')note+=`<p class="banner bad">Rejected${t.decision_note&&!d.rejects.some(r=>r.note===t.decision_note)?': '+esc(t.decision_note):''}.${needed?' Fix it and send the day again.':''}</p>`;
  else if(s==='approved')note+='<p class="banner ok">Approved.</p>';
  if(s!=='approved')note+=rejBox(d.rejects,s==='pending'?'Your supervisor sees these comments when checking this day again.':'Please correct these before you send the day. The comments stay here until the day is approved.');
  if(d.held.length){
    const how=canEdit?(lateOk?'':'Choose Late creation first, then add them.'):d.future?'You can add them when the day comes.':d.locked?'This month is locked. Ask HR.':d.leave?'You have leave on this day.':s==='pending'?'This day was already sent. Choose Recall to edit and they are added.':'This day is already approved. Ask HR to change it.';
    note+=`<div class="banner warn" role="note">From your service work, not on this timesheet yet:<ul>${d.held.map(h=>`<li>${esc(h)}</li>`).join('')}</ul>${how}<div class="acts">${canEdit&&lateOk?'<button class="btn sm pri" data-act="heldadd">Add to this day</button>':''}<button class="btn sm" data-act="helddrop">Not needed</button></div></div>`;
  }
  const acts=[];
  if(canEdit&&!lateOk)acts.push(`<button class="btn pri" data-act="latecreate" data-d="${d.date}">Late creation</button>`);
  else if(canEdit)acts.push(`<button class="btn ${real.length?'':'pri'}" data-act="itemadd">+ Add activity</button>`);
  if(canEdit&&lateOk&&items.length)acts.push(`<button class="btn pri" data-act="tssubmit">Send day for approval</button>`);
  if(needed&&s==='pending'&&!d.locked)acts.push(`<button class="btn" data-act="tsrecall">Recall to edit</button>`);
  const card=it=>actCard(it,canEdit&&!it.sys?`<div class="acts"><button class="btn sm" data-act="itemedit" data-id="${it.id}">Edit</button><button class="btn sm bad" data-act="itemdel" data-id="${it.id}">Remove</button></div>`:'');
  return `<section class="card dpanel" aria-label="${DS(d.date)}"><div class="dph"><div><h2>${D(d.date)}</h2><small>${pd(d.date).toLocaleDateString('en-GB',{weekday:'long'})}</small></div>${t?tag(s):''}</div>
    ${tags.length?`<div class="tags" style="display:flex;gap:6px;flex-wrap:wrap;margin:8px 0">${tags.map(x=>`<span class="tag ${x[0]}">${esc(x[1])}</span>`).join('')}</div>`:''}
    <div class="grid g4 stats">${stat('Total hours',c.hours)}${stat('Normal',c.n)}${stat('1.5x',c.x15)}${stat('2.0x',c.x2)}</div>
    ${!d.future&&(needed||d.rec)?recBox(d.rec,c.hours,d.date,st.w.rec_to):''}
    ${note}${acts.length?`<div class="acts" style="margin:12px 0">${acts.join('')}</div>`:''}
    <div class="alist">${items.map(card).join('')||`<p class="empty">${canEdit?(lateOk?'No activities yet. Tap "Add activity" to start.':'No timesheet for this day yet.'):d.future?'This day has not happened yet.':'Nothing recorded for this day.'}</p>`}</div></section>`;
}
function itemFields(o,it={}){
  const chips=(name,list,val)=>`<div class="rch" role="radiogroup">${list.map(x=>`<label><input type="radio" name="${name}" value="${esc(x.value)}" ${name!=='location'?'required':''} ${x.value===val?'checked':''} ${x.ask?'data-ask="1"':''}><span>${esc(x.label)}</span></label>`).join('')}</div>`;
  const hasSite=it.site&&o.site.some(x=>x.label===it.site),askNow=hasSite&&o.site.find(x=>x.label===it.site).ask;
  return `<label>Activity<small class="req">Required</small><select name="activity" required><option value="">Choose something</option>${o.activity.map(a=>`<option ${a.label===it.activity?'selected':''}>${esc(a.label)}</option>`).join('')}</select></label>
  <div class="fg"><span class="fl">In-house or on site</span>${chips('location',[{value:'in_house',label:'In-House'},{value:'on_site',label:'On Site'}],it.location||'')}</div>
  <label>Issue no. for inspection or troubleshoot<input name="issue_no" maxlength="60" value="${esc(it.issue_no||'')}"></label>
  <div class="fg"><span class="fl">Site<small class="req">Required</small></span>${chips('site',o.site.map(x=>({value:x.label,label:x.label,ask:x.ask})),it.site||'')}</div>
  <label id="sdl" ${askNow?'':'hidden'}>Specify the site<small class="req">Required</small><input name="site_detail" maxlength="120" value="${esc(it.site_detail||'')}" ${askNow?'required':''}></label>
  <div class="fg"><span class="fl">Owner<small class="req">Required</small></span>${chips('owner',o.owner.map(x=>({value:x.label,label:x.label})),it.owner||'')}</div>
  <label>Machine ID<small class="req">Required</small><input name="machine_id" maxlength="80" required list="hr-units" autocomplete="off" value="${esc(it.machine_id||'')}"></label><datalist id="hr-units">${(st.w?st.w.units:[]).map(u=>`<option value="${esc(u)}">`).join('')}</datalist>
  <label>Hours spent (h)<small class="req">Required</small><input name="hours" type="number" inputmode="decimal" step="0.25" min="0.25" max="24" required value="${it.hours?n1(it.hours):''}"></label>
  <label>Description<small class="req">Required</small><textarea name="description" rows="3" maxlength="500" required>${esc(it.description||'')}</textarea></label>`;
}
function wireItem(f){
  const upd=()=>{const r=$('[name=site]:checked',f),on=!!(r&&r.dataset.ask),l=$('#sdl',f),i=$('input',l);l.hidden=!on;i.required=on;if(!on)i.value='';f.dispatchEvent(new Event('input'))};
  f.addEventListener('change',e=>{if(e.target.name==='site')upd()});upd();
}
function itemModal(it){
  const m=modal(it?'Edit activity':'Add activity',(it&&it.review?`<p class="banner warn" role="note">${REVIEW}. Saving removes this label.</p>`:'')+itemFields(st.w.opts,it||{}),
    async(f,close)=>{await api('ts_item_save',{...Object.fromEntries(new FormData(f)),date:st.tsd,id:it?it.id:0,late:st.late[st.tsd]?1:0});close();toast(it?'Activity saved.':'Activity added.');render()},{drawer:true,label:'Save activity'});
  wireItem(m.f);
}

/* ---------- Attendance ---------- */
PAGES.att=async()=>{
  const d=await api('att_status'),len=(a,b)=>hms(Math.max(0,(new Date(b.replace(' ','T'))-new Date(a.replace(' ','T')))/1000));
  const line=r=>`<div class="rec"><div class="rb"><span class="rt">${D(r.in_at)}</span><small>In ${T(r.in_at.slice(11))} &middot; ${r.out_at?`Out ${T(r.out_at.slice(11))} &middot; ${len(r.in_at,r.out_at)}`:'Still clocked in'}</small></div>
    <img src="${esc(r.in_photo)}" loading="lazy" alt="Clock-in selfie" width="36" height="36">${r.out_photo?`<img src="${esc(r.out_photo)}" loading="lazy" alt="Clock-out selfie" width="36" height="36">`:''}</div>`;
  const g={};d.team.forEach(r=>(g[r.name]??=[]).push(r));
  return `${URLS.clk?'<div class="ph" style="margin-bottom:12px"><button class="btn" data-act="go" data-p="clk">Upload attendance clock file</button></div>':''}<div class="card" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap"><div style="flex:1;min-width:200px"><b>${d.open?`Clocked in since ${T(d.open.in_at.slice(11))}`:'Not clocked in'}</b><br><small>${d.last?'Last clock-out '+DT(d.last):'No previous clock-out'}</small></div>
    <button class="btn pri" data-act="clock" data-dir="${d.open?'out':'in'}">${d.open?'Clock out':'Clock in'}</button></div>
  <div class="sec"><h2>This month</h2>${d.mine.map(line).join('')||'<p class="empty">No clock-ins this month.</p>'}</div>
  ${me.role!=='staff'?`<div class="sec"><h2>Your team this month</h2>${Object.keys(g).map(n=>`<details style="padding:10px 0;border-bottom:1px solid var(--ln)"><summary>${pn(n,g[n][0].photo,'sm')} <small>${plural(g[n].length,'record')}</small></summary>${g[n].map(line).join('')}</details>`).join('')||'<p class="empty">No team records this month.</p>'}</div>`:''}`;
};
function clockModal(dir){
  let stream;const m=modal(dir==='in'?'Clock in':'Clock out','<video autoplay playsinline muted></video><canvas hidden></canvas><p class="muted">Take a selfie to record your attendance.</p>',
    async(f,close)=>{const v=$('video',f),cv=$('canvas',f);const k=480/Math.max(v.videoWidth,v.videoHeight);cv.width=Math.round(v.videoWidth*k);cv.height=Math.round(v.videoHeight*k);cv.getContext('2d').drawImage(v,0,0,cv.width,cv.height);
      await api('clock',{dir,photo:cv.toDataURL('image/jpeg',.7)});close();toast(dir==='in'?'You are clocked in.':'You are clocked out.');render()},
    {label:dir==='in'?'Take selfie and clock in':'Take selfie and clock out',after:()=>stream&&stream.getTracks().forEach(t=>t.stop())});
  const sb=$('.pri',m.f);sb.disabled=true;
  m.f.addEventListener('input',()=>{if(!stream)sb.disabled=true});
  (navigator.mediaDevices?navigator.mediaDevices.getUserMedia({video:{facingMode:'user'}}):Promise.reject()).then(s=>{stream=s;if(!m.o.isConnected){s.getTracks().forEach(t=>t.stop());return}const v=$('video',m.f);v.onloadeddata=()=>{sb.disabled=false};v.srcObject=s})
    .catch(()=>{$('.err',m.f).textContent='The camera is blocked or unavailable. Allow camera access for this site in your browser settings and try again.'});
}

/* ---------- Approvals ---------- */
PAGES.ap=async()=>{
  const hrAdmin=me.role==='admin',d=await api(hrAdmin&&st.apAll?'pending&all=1':'pending');st.ap=d;me.approvals=d.mine;badge();
  const all=[...d.ts.map(r=>({type:'ts',r})),...d.lv.map(r=>({type:'lv',r})),...d.to.map(r=>({type:'to',r}))];
  st.apItems=all;
  const cnt=t=>all.filter(i=>t==='all'||i.type===t).length;
  const lv=r=>r.balance!==null&&r.days>r.balance;
  if(st.apd){const it=all.find(i=>i.type===st.apd.type&&i.r.id==st.apd.id);if(it)return apDetail(it);st.apd=null}
  const fdate=s=>pd(s).toLocaleDateString('en-US',{month:'long',day:'numeric',year:'numeric'});
  const row=i=>{const r=i.r;let dt,m,mark='',lab;
    if(i.type==='ts'){dt=fdate(r.work_date);m=`<span class="hl">Total Hour(s) : </span>${n1(r.hours)}`;lab=`${DS(r.work_date)}, ${n1(r.hours)} hours`;
      if(r.rejects.length){dt+='<small class="again">Rejected before</small>';lab+=', rejected before'}
      if(r.short)mark=`<i class="lowmark" role="img" aria-label="Fewer hours than the normal ${n1(r.normal)} h" title="Fewer hours than the normal ${n1(r.normal)} h">!</i>`}
    else if(i.type==='lv'){dt=r.end_date!==r.start_date?`${D(r.start_date)} to ${D(r.end_date)}`:D(r.start_date);m=`${TYPES[r.type].replace(' leave','')} : ${plural(+r.days,'day')}`;lab=`${dt}, ${plural(+r.days,'day')}`;
      if(lv(r))mark=`<i class="lowmark" role="img" aria-label="More than their balance" title="More than their balance">!</i>`}
    else{dt=fdate(r.off_date);m=`${T(r.start_time)} to ${T(r.end_time)} : ${n1(r.hours)} h`;lab=`${DS(r.off_date)}, ${n1(r.hours)} hours`}
    return `<button type="button" class="tsli" data-act="apopen" data-t="${i.type}" data-id="${r.id}" aria-label="Review ${esc(r.name)}, ${esc(lab)}"><span class="tl1">${pn(r.name,r.photo)}</span><span class="tl2">${dt}</span><span class="tl3 ${i.type}">${m}</span><span class="tl4">${mark}</span></button>`};
  const sec=(t,title,h3)=>{const l=all.filter(i=>i.type===t);return l.length&&(st.apf==='all'||st.apf===t)?`<section class="apsec"><h2>${title} <span class="muted">(${l.length})</span></h2><div class="lcard"><div class="tslh" aria-hidden="true"><span>NAME</span><span>DATE</span><span>${h3}</span><span></span></div>${l.map(row).join('')}</div></section>`:''};
  const body=sec('ts','Timesheet','TOTAL')+sec('lv','Leave','LEAVE')+sec('to','Timeoff','TIME');
  const who=hrAdmin?`<div class="seg" style="margin-top:12px" role="group" aria-label="Whose requests">${[[0,'My team'],[1,'Everyone']].map(([v,l])=>`<button type="button" class="${+st.apAll===v?'on':''}" aria-pressed="${+st.apAll===v}" data-act="apwho" data-v="${v}">${l}</button>`).join('')}</div>`:'';
  const intro=!hrAdmin?'Requests from the people who report to you.':st.apAll?'All waiting requests, including those for other supervisors to decide.':'Requests from the people who report to you, and from people without a supervisor.';
  return `<p class="muted">${intro} Open an item to review it, then approve or reject.</p>${who}
  <div class="chips" style="margin:12px 0" role="group" aria-label="Filter">${[['all','All'],['ts','Timesheets'],['lv','Leave'],['to','Timeoff']].map(([k,n])=>`<button class="chip ${st.apf===k?'on':''}" data-act="apf" data-k="${k}" aria-pressed="${st.apf===k}">${n} (${cnt(k)})</button>`).join('')}</div>
  ${body||'<p class="empty">Nothing is waiting for you.</p>'}`;
};
function apDetail(it){
  const r=it.r,stat=(l,v)=>`<div class="stat"><small>${l}</small><b>${n1(v)}</b></div>`;
  const kv=(l,v)=>`<div class="kv"><small>${l}</small><span>${v}</span></div>`;
  const acts=`<div class="acts"><button type="button" class="btn pri" data-act="decide1" data-dec="approved" data-k="${it.type}" data-id="${r.id}">Approve</button><button type="button" class="btn" data-act="decide1" data-dec="rejected" data-k="${it.type}" data-id="${r.id}">Reject</button></div>`;
  let h;
  if(it.type==='ts')h=`<h1>Timesheet</h1></div><div class="dcard"><div class="dtop">${pn(r.name,r.photo,'md')}<div><h2>${pd(r.work_date).toLocaleDateString('en-GB',{weekday:'long',day:'numeric',month:'long',year:'numeric'})}</h2>${r.holiday?`<small>${esc(r.holiday)}</small>`:''}</div></div>
    ${rejBox(r.rejects,'This day was rejected before and sent again. Check that it was corrected before you approve. The comments stay until you approve.')}
    ${r.short?`<p class="banner bad">Fewer hours than the normal ${n1(r.normal)} h for this day.</p>`:''}
    <div class="grid g4 stats">${stat('Total hours',r.hours)}${stat('Normal',r.n)}${stat('1.5x',r.x15)}${stat('2.0x',r.x2)}</div>${recBox(r.rec,r.hours,r.work_date,st.ap.rec_to)}<div class="alist">${r.items.map(x=>actCard(x,'','Auto-added from service work, not reviewed by the staff member yet')).join('')}</div>${acts}</div>`;
  else if(it.type==='lv'){const over=r.balance!==null&&r.days>r.balance;h=`<h1>Leave</h1></div><div class="dcard"><div class="dtop">${pn(r.name,r.photo,'md')}<div><h2>${TYPES[r.type]}</h2></div></div>
    ${kv('Dates',`${D(r.start_date)}${r.end_date!==r.start_date?' to '+D(r.end_date):''}`)}${kv('Days',`<b>${plural(+r.days,'day')}</b>`)}${r.remarks?kv('Remarks',esc(r.remarks)):''}
    ${r.balance!==null?kv('Balance now',`<span class="${over?'warn':''}">${n1(r.balance)} days${over?'. This is more than their balance.':''}</span>`):''}${r.away.length?kv('Teammates also away',esc(r.away.join(', '))):''}${r.attachment?kv('Attachment',`<a href="${esc(r.attachment)}" target="_blank" rel="noopener">View attachment</a>`):''}${acts}</div>`}
  else h=`<h1>Timeoff</h1></div><div class="dcard"><div class="dtop">${pn(r.name,r.photo,'md')}<div><h2>${DS(r.off_date)}</h2></div></div>
    ${kv('Time',`${T(r.start_time)} to ${T(r.end_time)}`)}${kv('Hours',`<b>${n1(r.hours)} h</b>`)}${r.remarks?kv('Remarks',esc(r.remarks)):''}${acts}</div>`;
  return `<div class="ph"><button type="button" class="btn sm" data-act="apback" aria-label="Back to the list">&larr; Back</button>${h}`;
}
function decide(kind,id,dec){
  const run=async note=>{await api('decide',{kind,id,decision:dec,note});toast(dec==='approved'?'Approved.':'Rejected.');st.apd=null;render()};
  if(dec==='approved')return run('').catch(x=>toast(x.message));
  modal('Reject',`<label>Reason (shown to the staff member)<textarea name="note" rows="3" maxlength="255" required></textarea></label>`,async(f,close)=>{await run(f.note.value.trim());close()},{label:'Reject'});
}

/* ---------- Admin ---------- */
const ADM=[['staff','Staff'],['hol','Gazetted holidays'],['sum','Monthly summary'],['rep','Report'],['end','Month-end'],['mail','Email'],['audit','Change log']];
/* The server says which tabs a person may open. With View access the tabs are drawn as usual, then readOnly takes out everything that changes something. */
PAGES.adm=async()=>{
  const tabs=ADM.filter(([k])=>me.admin_tabs.includes(k)),edit=me.role==='admin';
  if(!me.admin_tabs.includes(st.at))st.at=tabs[0][0];
  const body=edit?await SUB[st.at]():'<p class="banner" role="note" style="margin-bottom:12px">You can view HR Admin, but not change it.</p>'+readOnly(await SUB[st.at]());
  return `<div class="chips" role="tablist" style="margin-bottom:16px">${tabs.map(([k,n])=>`<button class="chip ${st.at===k?'on':''}" role="tab" aria-selected="${st.at===k}" data-act="at" data-k="${k}">${n}</button>`).join('')}</div>${body}`;
};
const VIEW_ACTS=['csv','sf'];
function readOnly(html){
  const t=document.createElement('template');t.innerHTML=html;const c=t.content;
  $$('[data-act]',c).forEach(b=>{if(!VIEW_ACTS.includes(b.dataset.act))b.matches('tr')?b.removeAttribute('data-act'):b.remove()});
  $$('#hf,[data-edit]',c).forEach(x=>x.remove());
    return t.innerHTML;
}
const SUB={};
/* The three lists of Monthly summary, each with its own All / Approved only switch. Leave made from time off comes from approved time off, so it counts as approved. */
const SUM_LISTS={
  ts:['Timesheet days',d=>jobs([['Date','nowrap'],['Activities'],['Attendance clock','wide'],['Hours','num'],['Normal','wide num'],['1.5x','wide num'],['2.0x','wide num'],['Status','status'],['','wide acts-cell']],picked('ts',d.rows).map(r=>{
    const bt=d.locked?'':`<button class="btn sm" data-act="admts" data-d="${r.work_date}">Edit</button>`;
    return {attr:d.locked?'':`data-act="admts" data-d="${r.work_date}"`,cells:[`<strong>${DS(r.work_date)}</strong>`,`${esc(r.items.map(i=>i.activity).join(', ')||'No activities')}${r.notes?`<small>${esc(r.notes)}</small>`:''}${narrow(recTimes(r.rec))}`,recTimes(r.rec),n1(r.hours),n1(r.n),n1(r.x15),n1(r.x2),stCell(r.status,bt),bt]}}),
    d.rows.length?'No approved timesheet days this month.':+(st.users.find(u=>u.id==st.suid)||{}).needs_timesheet?'No timesheet days this month.':'This person does not submit timesheets.')],
  lv:['Leave',d=>{const all=[...d.lv,...d.conv.map(convLeave)].sort((a,b)=>a.start_date<b.start_date?-1:a.start_date>b.start_date?1:0);
    return jobs(LV_COLS,picked('lv',all).map(r=>lvRow(r,r.status==='converted'?'':reqBtn('lv',r,d))),all.length?'No approved leave this month.':'No leave this month.')}],
  to:['Time off',d=>jobs(TO_COLS,picked('to',d.to).map(r=>toRow(r,reqBtn('to',r,d))),d.to.length?'No approved time off this month.':'No time off this month.')],
};
const picked=(k,rows)=>st.sf[k]==='all'?rows:rows.filter(r=>r.status==='approved'||r.status==='converted');
const reqBtn=(k,i,d)=>d.locked?'':`<button class="btn sm" data-act="admreq" data-k="${k}" data-id="${i.id}" data-s="${i.status}">Change status</button>`;
const sumList=k=>{const [title,draw]=SUM_LISTS[k];
  return `<div class="sec" id="sum-${k}"><div class="ph sum-h"><h2>${title}</h2><div class="seg" role="group" aria-label="Show ${title.toLowerCase()}">${[['all','All'],['approved','Approved only']].map(([v,l])=>`<button type="button" class="${st.sf[k]===v?'on':''}" aria-pressed="${st.sf[k]===v}" data-act="sf" data-k="${k}" data-v="${v}">${l}</button>`).join('')}</div></div>${draw(st.sumd)}</div>`};
SUB.staff=async()=>{
  st.users=await api(ACCOUNTS?'accounts_list':'users_list');
  const cols=ACCOUNTS?ACCOUNT_COLS:STAFF_COLS,row=ACCOUNTS?accountRow:staffRow;
  const inHr=st.users.filter(u=>+u.active),out=st.users.filter(u=>!+u.active);
  return `<div class="ph" style="margin-bottom:8px"><input type="search" id="q" placeholder="Search name or email" value="${esc(st.q)}" style="flex:1;min-width:180px" aria-label="Search staff">${ACC?'<button type="button" class="btn pri" data-act="useradd">+ Add staff</button>':''}</div>
  <p class="muted" data-edit>${ACCOUNTS?'Tap a person to change their account, access or password. Leave, work time and other HR details are in HR Admin.':ACC?'Tap a person to change their details, access, password and HR settings.':"Tap a person to change their supervisor, work time, join date and whether they submit timesheets. Admins add people and set access levels."}</p>
  <div class="staff-list">${jobs(cols,inHr.map(row),'No one here yet.')}<p class="empty" id="nostaff" hidden>No one found.</p></div>
  ${out.length?`<details class="sec"><summary>${ACCOUNTS?'Not active':'Not in HR or not active'} (${out.length})</summary><div class="staff-list">${jobs(cols,out.map(row))}</div></details>`:''}`;
};
const STAFF_COLS=[['Name'],['Role','wide'],['Work time','wide'],['Supervisor','wide'],['Timesheet','wide'],['Joined','wide nowrap'],...(ACC?[['Last active','wide nowrap']]:[]),['','acts-cell']];
/* Admins only: last use of the app, and the last sign-in with a password (a device stays signed in for 30 days). */
const ON='<span class="tag approved">Online</span>',seen=s=>s.slice(0,10)===todayIso()?`Today, ${T(s.slice(11))}`:D(s);
const signedIn=u=>u.last_login?`Signed in ${D(u.last_login)}`:'Never signed in';
const activeCell=u=>`${u.online?ON:u.last_active?seen(u.last_active):'–'}<small class="muted">${signedIn(u)}</small>`;
const activeNarrow=u=>narrow(`${u.online?ON:u.last_active?`Active: ${seen(u.last_active)}`:'No activity yet'} &middot; ${signedIn(u)}`);
/* The whole row opens Edit, like a rental job; the search looks at data-s. */
const staffRow=u=>{
  const flags=(+u.can_sign_in?'':'<span class="tag cancelled">Account inactive</span>')+(+u.in_hr?'':'<span class="tag plain">Not in HR</span>'),nojoin=+u.active&&!u.join_date?'<span class="tag pending">No join date</span>':'';
  const sub=[u.name!==u.full_name?esc(u.full_name):'',esc(u.email||''),esc(u.emp_no||'')].filter(Boolean).join(' &middot; ');
  return {attr:`class="staff-row" data-act="user" data-id="${u.id}" data-s="${esc([u.name,u.full_name,u.email,u.emp_no].filter(Boolean).join(' ').toLowerCase())}"`,cells:[
    `<div class="who">${av(u.name,u.photo,'sm')}<div><strong>${esc(u.name)}</strong> ${flags}<small>${sub}</small>${narrow(`${ROLE[u.role]}, ${esc(wlabel(u.work_type))}, supervisor: ${esc(u.supervisor||'none')}${+u.needs_timesheet?'':', no timesheets'}${u.join_date?', joined '+D(u.join_date):''}`)}${ACC?activeNarrow(u):''}${nojoin?`<span class="narrow-only">${nojoin}</span>`:''}</div></div>`,
    ROLE[u.role],esc(wlabel(u.work_type)),esc(u.supervisor||'–'),+u.needs_timesheet?'Yes':'<span class="tag plain">Not needed</span>',u.join_date?D(u.join_date):nojoin||'–',...(ACC?[activeCell(u)]:[]),
    `<div class="acts"><button class="btn sm" data-act="leave" data-id="${u.id}">Leave</button><button class="btn sm" data-act="user" data-id="${u.id}">Edit</button></div>`]};
};
const ACCOUNT_COLS=[['Name'],['Role','wide'],['Access','wide'],['Last active','wide nowrap'],['','acts-cell']];
const accountRow=u=>{const acc=(u.custom?'Customized':'Default')+(u.hr_admin!=='none'?`, HR Admin: ${ACC.levels[u.hr_admin]}`:'');
  return {attr:`class="staff-row" data-act="user" data-id="${u.id}" data-s="${esc(`${u.name} ${u.email||''}`.toLowerCase())}"`,cells:[
    `<div class="who">${av(u.name,'','sm')}<div><strong>${esc(u.name)}</strong><small>${esc(u.email||'')}</small>${narrow(`${ACC.roles[u.app_role]}, ${acc.toLowerCase().replace('hr admin','HR Admin')}`)}${activeNarrow(u)}</div></div>`,
    ACC.roles[u.app_role],acc,activeCell(u),`<button class="btn sm" data-act="user" data-id="${u.id}">Edit</button>`]}};
const ROLE={staff:'Staff',supervisor:'Supervisor',admin:'HR admin'};

/* Add or edit a person. Admins (ACC) also set the account and the access level; other HR admins only see the HR details. */
const seg=(name,opts,on,label)=>`<div class="seg" role="radiogroup" aria-label="${esc(label)}">${Object.entries(opts).map(([k,l])=>`<label><input type="radio" name="${name}" value="${k}" ${k===on?'checked':''}><span>${esc(l)}</span></label>`).join('')}</div>`;
function staffForm(u){
  const add=!u;u=u||{id:0,name:'',full_name:'',base_role:'staff',work_type:ACCOUNTS?'':me.types[0].code,in_hr:1,needs_timesheet:1,can_sign_in:1,hr_admin:'none',custom:false};
  const opt=(v,l,on)=>`<option value="${esc(v)}" ${on?'selected':''}>${esc(l)}</option>`;
  const account=ACC?`${fld('Full name','name','text',`required maxlength="255" autocomplete="off" value="${esc(u.full_name)}"`)}
    ${fld('Email','email','email',`required maxlength="190" autocomplete="off" value="${esc(u.email||'')}"`)}
    <small>They sign in with this email.${add?' They set their own password with "Forgot your password?" on the sign-in page.':''}</small>
    ${fld('Phone','phone','tel',`maxlength="50" autocomplete="off" value="${esc(u.phone||'')}"`)}
    <label class="chk"><input type="checkbox" name="active" ${+u.can_sign_in?'checked':''}>Active (can sign in)</label>
    <div class="acl">
      <label>Role<select name="app_role" required>${add?'<option value="">Choose a role</option>':''}${Object.entries(ACC.roles).map(([k,l])=>opt(k,l,k===u.app_role)).join('')}</select></label>
      <label class="chk"><input type="checkbox" name="custom" ${u.custom?'checked':''}>Customized Access</label>
      <small data-aclnote></small>
      <div data-acl hidden>${Object.entries({...ACC.modules,hr_admin:'HR Admin'}).map(([k,l])=>`<div class="acl-row"><span>${esc(l)}</span>${seg(`m[${k}]`,ACC.levels,k==='hr_admin'?u.hr_admin:(u.levels||{})[k]||'none',l)}</div>`).join('')}
      <small>HR Admin is not part of any role. View: summaries and reports. Edit: everything, and they approve everyone's requests. They must also be in HR.</small></div></div>
    ${ACCOUNTS?'':'<h3>HR details</h3>'}`:`<p class="muted">${esc(u.email||'')}. Only admins can change the name, email, phone, sign-in and access level.</p>`;
  const hr=ACCOUNTS?'':`
    <div class="row2">${fld('Short name','short_name','text',`required maxlength="30" value="${esc(u.name.slice(0,30))}"`)}${fld('Employee no','emp_no','text',`maxlength="30" value="${esc(u.emp_no||'')}"`)}</div>
    <div class="row2"><label>HR role<select name="role">${['staff','supervisor'].map(k=>opt(k,ROLE[k],k===(u.base_role==='staff'?'staff':'supervisor'))).join('')}</select></label><label>Work time<select name="work_type">${me.types.map(t=>opt(t.code,t.label,t.code===u.work_type)).join('')}</select></label></div>
    <small>Supervisors approve requests from their own team. With the Service role, they can also reopen completed service reports.</small>
    <label>Supervisor (approves their requests)<select name="supervisor_id"><option value="">None (HR admins approve)</option>${st.users.filter(x=>x.role!=='staff'&&x.id!=u.id&&(+x.active||x.id==u.supervisor_id)).map(x=>opt(x.id,x.name,x.id==u.supervisor_id)).join('')}</select></label>
    ${fld('Join date','join_date','date',`value="${esc(u.join_date||'')}"`)}<small>Sets entitled leave: 14 days under 5 years, 18 days from 5 to 10 years, 21 days over 10 years.</small>
    <label class="chk"><input type="checkbox" name="in_hr" ${+u.in_hr?'checked':''}>In HR (sees the HR menu, and is in the HR lists)</label>
    <label class="chk"><input type="checkbox" name="needs_timesheet" ${+u.needs_timesheet?'checked':''}>Submits timesheets</label>
    <small>Untick for people who do not fill in timesheets. They lose the Timesheet page and its reminders, are not listed as missing at month-end, and service work is not added for them. Timesheets already sent are kept.</small>`;
  const more=!ACC||add?'':u.id==me.id?'<p class="muted">To change your own password, open Profile, then Change password.</p>':`
    <div class="acl"><h3>Password</h3><p class="muted" id="pwnote">${!u.has_password?'No password yet. They can set one with "Forgot your password?" on the sign-in page.':u.temp_password?'Has a temporary password, not yet changed.':'Has set their own password.'} Last sign-in: ${u.last_login?DT(u.last_login):'never'}. Last active: ${u.online?'online now':u.last_active?DT(u.last_active):'not yet recorded'}.</p>
      <button type="button" class="btn" data-act="userpw" data-id="${u.id}">${u.has_password?'Reset to a temporary password':'Create temporary password'}</button></div>
    <div class="acl"><h3>Remove</h3><p class="muted">Deletes this person for good. Jobs and reports they recorded keep their name. To only stop them signing in, untick Active instead.</p>
      <button type="button" class="btn bad" data-act="userdel" data-id="${u.id}">Remove ${esc(u.full_name)}</button><p class="err" id="delerr" role="alert" hidden></p></div>`;
  const m=modal(add?'Add staff':u.full_name,account+hr+more,
    async(f,close)=>{const d={id:u.id};new FormData(f).forEach((v,k)=>{const x=k.match(/^m\[(\w+)\]$/);if(x)(d.m=d.m||{})[x[1]]=v;else d[k]=v});
      [...(ACCOUNTS?[]:['in_hr','needs_timesheet']),...(ACC?['active']:[])].forEach(k=>d[k]=f[k].checked?1:0);
      if(ACC){d.access=f.custom.checked?'custom':'default';delete d.custom}
      await api('user_save',d);close();toast(add?`${d.name} added. They set their password with "Forgot your password?" on the sign-in page.`:'Staff saved.');if(!ACCOUNTS&&u.id==me.id)me=await api('me');render()},{drawer:true,label:add?'Add staff':'Save'});
  if(!ACC)return;
  const f=m.f,paint=()=>{
    const role=f.app_role.value,own=f.custom.checked,box=$('[data-acl]',f);
    box.hidden=!own;$$('input',box).forEach(i=>i.disabled=!own);
    // Unticked: the role's levels, and HR Admin as it was saved (it is not sent, so it does not change).
    if(!own)Object.entries({...(role?ACC.defaults[role]:{}),hr_admin:u.hr_admin}).forEach(([k,v])=>{const i=$(`input[name="m[${k}]"][value="${v}"]`,box);if(i)i.checked=true});
    $('[data-aclnote]',f).textContent=own?'Own levels for this person. Changing the role\'s default in Settings does not change them.':(role?`Uses the ${ACC.roles[role]} access set in Settings.`:'Uses the access set for the role in Settings.')+(u.hr_admin!=='none'?` HR Admin: ${ACC.levels[u.hr_admin]}, set for this person. Tick Customized Access to change it.`:'');
  };
  f.app_role.addEventListener('change',paint);f.custom.addEventListener('change',paint);paint();
  if(add&&!ACCOUNTS){let typed=false;f.short_name.addEventListener('input',()=>typed=true);f.elements.name.addEventListener('input',()=>{if(!typed)f.short_name.value=f.elements.name.value.trim().split(/\s+/)[0].slice(0,30)})}
}
async function leaveModal(uid,y){
  const d=await api(`leave_get&user_id=${uid}&y=${y}`),cy=new Date().getFullYear(),yrs=[...new Set([cy-1,cy,cy+1,y])].sort();
  const inp=(n,l,key)=>`<label>${l}<input name="${n}" type="number" step="0.5" min="0" max="400" inputmode="decimal" placeholder="Automatic: ${n1(d.auto[key])}" value="${d.ov[key]?n1(d[key]):''}"><small>${d.ov[key]?`Adjusted. Automatic would be ${n1(d.auto[key])}.`:`Using the automatic figure, ${n1(d.auto[key])}.`}</small></label>`;
  const clr=[['P','Previous year balance'],['A','Accumulated balance (10 days)'],['E','Entitled leave (half)']].filter(r=>d.req[r[0]]>0).map(([k,l])=>`<div class="clr"><div><b>${l}</b><small>${n1(d.cleared[k])} of ${n1(d.req[k])} days used or booked</small></div>${d.forfeit[k]>0?`<span class="tag pending">${n1(d.forfeit[k])} not used</span>`:'<span class="tag approved">Done</span>'}</div>`).join('');
  const m=modal(`Leave for ${d.name}`,`<label>Year<select id="lyy">${yrs.map(v=>`<option ${v===y?'selected':''}>${v}</option>`).join('')}</select></label>
    <p class="muted">Total leave ${y}: <b class="num">${n1(d.total)} days</b> (${n1(d.E)} entitled + ${n1(d.A)} accumulated + ${n1(d.P)} previous year). Taken ${n1(d.taken)}, upcoming ${n1(d.upcoming)}, balance <b class="num">${n1(d.balance)}</b>.</p>
    ${d.nojoin?'<p class="warn">No join date is set, so 14 days is assumed for entitled leave. Add the join date in Edit.</p>':''}
    <p class="muted">Everything is worked out automatically. Only fill in a box if the number does not match the real record. Leave it empty to stay automatic.</p>
    ${inp('entitled','Entitled leave (days)','E')}${inp('accumulated','Accumulated balance (days)','A')}${inp('prev','Previous year balance (days)','P')}
    <label>Reason for the change<input name="note" maxlength="200" value="${esc(d.note||'')}" placeholder="Optional"></label>
    ${clr?`<div><b>Used or booked against the year-end rules</b>${clr}</div>`:''}<small>This change is saved in the change log.</small>`,
    async(f,close)=>{await api('leave_set',{user_id:uid,year:y,entitled:f.entitled.value,accumulated:f.accumulated.value,prev:f.prev.value,note:f.note.value});close();toast('Leave saved.');render()},{drawer:true});
  $('#lyy',m.f).onchange=e=>{m.close();leaveModal(uid,+e.target.value)};
}
const DAYN=['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],DAYFULL=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
const wlabel=c=>((me.types||[]).find(t=>t.code===c)||{}).label||c;
function wtCard(w){
  const nm=esc(w.label||'');
  return `<div class="card" data-wt="${esc(w.work_type||'')}"><div class="ph" style="margin-bottom:8px;gap:8px;flex-wrap:wrap"><label style="flex:1;min-width:160px"><span class="lb" style="display:block">Work time name</span><input type="text" name="wlabel" maxlength="60" required value="${nm}" placeholder="e.g. Office"></label>
    <button type="button" class="btn sm" data-act="wtcopy">Copy Monday to all working days</button><button type="button" class="btn sm bad" data-act="wtdel">Remove</button></div>
    <div class="wtd head" aria-hidden="true"><span>Day</span><span>Start</span><span>End</span><span>Break (min)</span><span>Normal hours</span></div>
    ${DAYFULL.map((n,i)=>{const x=w.days[i+1]||{work:0,start_time:'08:00',end_time:'17:00',break_min:0};
      return `<div class="wtd" data-dow="${i+1}"><label class="wtw"><input type="checkbox" name="work" ${x.work?'checked':''}><b>${n}</b></label>
      <label><span class="lb">Start</span><input type="time" name="start_time" value="${x.start_time}" aria-label="${n} start time"></label>
      <label><span class="lb">End</span><input type="time" name="end_time" value="${x.end_time}" aria-label="${n} end time"></label>
      <label><span class="lb">Break (min)</span><input type="number" name="break_min" min="0" max="480" step="5" value="${x.break_min}" aria-label="${n} break minutes"></label>
      <div class="wth"><span class="lb">Normal hours</span><b data-nh class="num">-</b></div></div>`}).join('')}
    <p class="muted" style="margin-top:12px">Normal hours per week: <b data-week class="num">0</b></p></div>`}
const WT_NEW={work_type:'',label:'',days:Object.fromEntries([1,2,3,4,5,6,7].map(n=>[n,{work:n<=5?1:0,start_time:'08:30',end_time:'17:30',break_min:60}]))};
SUB.work=async()=>{
  const d=await api('wt_get');
  return `<p class="muted">Set the normal working hours for each day. Tick a day to make it a working day. Hours beyond a day's normal hours count as 1.5x, hours on a day that is switched off count as 1.5x, and hours on a gazetted holiday count as 2.0x. Add a work time for any group of staff with different hours, then choose it for each person in HR Admin, under Staff.</p>
  <div class="grid" id="wtlist" style="margin:12px 0;gap:16px">${d.types.map(wtCard).join('')}</div>
  <button type="button" class="btn" data-act="wtadd">+ Add work time</button>
  <p class="err" id="e" role="alert"></p><button class="btn pri" data-act="wtsave">Save work time settings</button>`;
};
SUB.hol=async()=>`<p class="muted">Hours worked on a gazetted holiday count as 2.0x, and no timesheet is needed that day. Staff see the holidays in the leave calendar.</p>
  <form id="hf" class="hr-filters" style="align-items:end;margin-top:12px">${fld('Date','hdate','date','required')}${fld('Name','name','text','required maxlength="120"')}<button class="btn pri">Add holiday</button></form>
  ${jobs([['Date','nowrap'],['Holiday'],['','acts-cell']],me.holidays.map(h=>({cells:[`<strong>${D(h.hdate)}</strong>`,esc(h.name),`<button class="btn sm bad" data-act="holdel" data-d="${h.hdate}">Remove</button>`]})),'No holidays added yet.')}`;
/* Sections of the Settings page (update-82) */
PAGES.work=()=>SUB.work();AFTER.work=()=>$$('[data-wt]').forEach(wtCalc);
PAGES.opts=()=>SUB.opts();
PAGES.staff=()=>SUB.staff();AFTER.staff=()=>filterStaff();
function wtCalc(card){
  let tot=0;$$('.wtd[data-dow]',card).forEach(r=>{const on=$('[name=work]',r).checked,ins=$$('input[type=time],input[type=number]',r),nh=$('[data-nh]',r);
    ins.forEach(i=>i.disabled=!on);r.classList.toggle('off',!on);
    if(!on){nh.textContent='Day off';return}
    const h=hrsOf($('[name=start_time]',r).value,$('[name=end_time]',r).value,$('[name=break_min]',r).value);
    nh.textContent=h>0?n1(h)+' h':'Check times';nh.classList.toggle('bad',h<=0);tot+=h});
  $('[data-week]',card).textContent=n1(tot)+' h';
}
SUB.mail=async()=>`<div class="card" style="max-width:640px;padding:18px;display:grid;gap:12px"><h2 style="margin:0">Email notifications</h2>
  <p class="muted">HR emails go out when someone submits leave, time off or a timesheet, and when it is approved or rejected. An admin can switch each one on or off and choose who gets it in Settings &gt; Email notifications. The bell and phone alerts are separate.<span data-edit> Send yourself a test to check that email arrives.</span></p>
  <div data-edit><button type="button" class="btn pri" data-act="mailtest">Send test email to me</button></div><div id="mailres" role="status" aria-live="polite"></div>
  <hr data-edit style="border:0;border-top:1px solid var(--line,#e5e7eb);width:100%"><h3 data-edit style="margin:0">Check a supervisor notification</h3>
  <p class="muted" data-edit>Choose a staff member to see who approves their requests. A test email is sent to that person.</p>
  <div data-edit style="display:flex;gap:8px;flex-wrap:wrap"><select id="mailstaff" class="in">${(await api('users_list')).filter(u=>+u.active).map(u=>`<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select><button type="button" class="btn" data-act="mailsup">Send supervisor test</button></div><div id="mailsupres" role="status" aria-live="polite"></div></div>`;
SUB.opts=async()=>{
  const d=await api('opt_list');
  const sect=(kd,title,one)=>`<div class="sec"><h2>${title}</h2>
    <div class="card optlist">${d[kd].map((x,i)=>`<div class="orow" data-id="${x.id}"><input type="text" value="${esc(x.label)}" maxlength="80" aria-label="${one} name">${kd==='site'?`<label class="chk"><input type="checkbox" data-ask ${x.ask?'checked':''}> Ask to specify</label>`:''}
      <div class="acts"><button class="btn sm" data-act="optmv" data-id="${x.id}" data-dir="-1" ${i?'':'disabled'} aria-label="Move up">&uarr;</button><button class="btn sm" data-act="optmv" data-id="${x.id}" data-dir="1" ${i<d[kd].length-1?'':'disabled'} aria-label="Move down">&darr;</button><button class="btn sm pri" data-act="optsave" data-k="${kd}" data-id="${x.id}">Save</button><button class="btn sm bad" data-act="optdel" data-id="${x.id}">Remove</button></div></div>`).join('')}
      <div class="orow add" data-id="0"><input type="text" maxlength="80" placeholder="Add a new ${one.toLowerCase()}" aria-label="New ${one.toLowerCase()}">${kd==='site'?`<label class="chk"><input type="checkbox" data-ask> Ask to specify</label>`:''}<div class="acts"><button class="btn sm pri" data-act="optsave" data-k="${kd}" data-id="0">Add</button></div></div></div></div>`;
  return `<p class="muted">Staff choose from these lists when they add an activity to their timesheet. Renaming or removing an item does not change timesheets that are already saved. Use the arrows to change the order staff see.</p>
  ${sect('activity','Activity types','Activity type')}${sect('site','Sites','Site')}${sect('owner','Owners','Owner')}
  <p class="err" id="e" role="alert"></p>`;
};
SUB.sum=async()=>{
  st.users=(await api('users_list')).filter(u=>+u.active); // the Name list: active staff only (zul, 29 Dec 2026)
  if(!st.suid||!st.users.some(u=>u.id==st.suid))st.suid=me.id;
  const d=await api(`summary&user_id=${st.suid}&y=${st.sy}&m=${st.sm}`);st.sumd=d;
  const c=(l,v,u)=>`<div class="card stat"><small>${l}</small><b>${n1(v)}</b><small>${u}</small></div>`,fromOff=n=>n?`Days, ${n} from time off`:'Days';
  return `<div class="hr-filters"><label>Name<select data-chg="suid">${st.users.map(u=>`<option value="${u.id}" ${u.id==st.suid?'selected':''}>${esc(u.name)}</option>`).join('')}</select></label>${ymSel()}</div>
  ${d.locked?'<p class="warn" style="margin-bottom:10px">This month is locked. Unlock it in Month-end to make changes.</p>':''}
  <div class="ph" style="margin:4px 0 8px"><h2 style="flex:1">Annual leave ${st.sy}</h2><button class="btn sm" data-act="leave" data-id="${st.suid}" data-y="${st.sy}">Adjust leave</button></div>
  <div class="grid g4">${c('Entitled leave',d.lb.E,d.lb.ov.E?'Adjusted by HR':'By years of service')}${c('Accumulated balance',d.lb.A,d.lb.ov.A?'Adjusted by HR':'From earlier years')}${c('Previous year balance',d.lb.P,d.lb.ov.P?'Adjusted by HR':'Carried from last year')}${c('Total leave '+st.sy,d.total,'Entitled plus balances')}</div>
  <div class="ph" style="margin:18px 0 8px"><h2 style="flex:1">YTD summary</h2></div>
  <div class="grid g4" style="margin-top:12px">${c('Annual leave taken',d.taken,'Up to today')}${c('Upcoming annual leave',d.upcoming,'Approved, booked')}${c('To be forfeited',d.lb.forfeit.all,'If no more is taken')}${c('Balance',d.balance,'Days')}</div>
  <div class="grid g4" style="margin-top:12px">${c('Medical leave '+st.sy,d.medical_ytd,'Days taken up to today')}${c('Other leave '+st.sy,d.other_ytd,'Days taken up to today')}${c('Unpaid leave',d.lb.to.unpaid,'Days, no leave left')}</div>
  <div class="grid g4" style="margin-top:12px">${c('Time off counter',d.lb.to.counter,'Hours toward the next day')}${c('Days from time off',d.lb.to.days,'Deducted from leave')}</div>
  <div class="ph" style="margin:18px 0 8px"><h2 style="flex:1">Monthly summary</h2></div>
  <div class="grid g4">${c('Working hours',d.t.total,'Approved')}${c('Normal hours',d.t.n,'Hours')}${c('1.5x hours',d.t.x15,'Hours')}${c('2.0x hours',d.t.x2,'Hours')}</div>
  <div class="grid g4" style="margin-top:12px">${c('Leave in '+d.prev_label,d.prev_month+d.conv_prev,fromOff(d.conv_prev))}${c('Leave in '+MN[st.sm-1],d.this_month+d.conv.length,fromOff(d.conv.length))}${c('Medical leave in '+MN[st.sm-1],d.medical_month,'Days')}${c('Other leave in '+MN[st.sm-1],d.other_month,'Days')}</div>
  ${['ts','lv','to'].map(sumList).join('')}`;
};
SUB.rep=async()=>{
  st.rep=await api(`report&y=${st.sy}&m=${st.sm}`);
  return `<div class="ph" style="margin-bottom:8px"><div class="hr-filters" style="flex:1;margin:0">${ymSel()}</div><button class="btn" data-act="csv">Download CSV</button></div>
  ${table([['Staff'],['Emp no','wide'],['Work time','wide'],['Total','num'],['Normal','num'],['1.5x','num'],['2.0x','num']],st.rep.map(r=>[`<strong>${esc(r.name)}</strong>`,esc(r.emp_no),esc(wlabel(r.work_type)),n1(r.total),n1(r.n),n1(r.x15),n1(r.x2)]))}<p class="muted" style="margin-top:10px">Only approved timesheets are counted.</p>`;
};
SUB.end=async()=>{
  const [c,locks]=await Promise.all([api('checklist'+(st.endym?'&ym='+st.endym:'')),api('lock_list')]);st.endym=c.ym;
  const ck=(ok,t)=>`<div class="ck ${ok?'ok':'no'}"><b>${ok?'&#10003;':'!'}</b><span>${t}</span></div>`;
  return `<div class="hr-filters"><label>Month<input type="month" id="endym" value="${c.ym}"></label></div>
  <div class="card">${ck(!c.pending_ts,c.pending_ts?`${plural(c.pending_ts,'timesheet day')} still pending`:'All timesheets decided')}
  ${ck(!c.pending_lv&&!c.pending_to,c.pending_lv+c.pending_to?`${plural(c.pending_lv+c.pending_to,'leave or time-off request')} still pending`:'All leave and time off decided')}
  ${ck(!c.missing.length,c.missing.length?`No timesheet from: ${esc(c.missing.join(', '))}`:'Everyone who submits timesheets has sent one')}
  ${c.exempt.length?`<p class="muted" style="margin:8px 0 0">Not needed from: ${esc(c.exempt.join(', '))}</p>`:''}
  <p class="muted" style="margin:10px 0">Locking stops staff and supervisors from changing timesheets in ${MN[+c.ym.slice(5)-1]} ${c.ym.slice(0,4)}. Only an admin can unlock it.</p>
  <button class="btn ${c.locked?'':'pri'}" data-act="lock" data-ym="${c.ym}" data-v="${c.locked?0:1}">${c.locked?'Unlock this month':'Lock this month'}</button></div>
  <div class="sec"><h2>Locked months</h2>${jobs([['Month','nowrap'],['Locked'],['','acts-cell']],locks.map(l=>({cells:[`<strong>${MN[+l.ym.slice(5)-1]} ${l.ym.slice(0,4)}</strong>`,`${DT(l.locked_at)}<small>by ${esc(l.by_name||'unknown')}</small>`,`<button class="btn sm" data-act="lock" data-ym="${l.ym}" data-v="0">Unlock</button>`]})),'No months are locked.')}</div>`;
};
SUB.audit=async()=>{
  const a=await api('audit_list');
  return `<p class="muted" style="margin-bottom:10px">The last 150 changes made by admins.</p>${table([['When','when'],['Who','wide'],['What'],['Details','wide remarks']],a.map(r=>[DT(r.at)+narrow(esc(r.actor||'')),esc(r.actor||'–'),`<strong>${esc(r.action.replace(/_/g,' '))}</strong>${narrow(esc(r.detail))}`,esc(r.detail)]))}`;
};

const mailResult=r=>`<p class="banner ${r.sent_to.length?'ok':'bad'}">${r.sent_to.length?`Test email sent to ${esc(r.sent_to.join(', '))}. Check the inbox and the spam folder.`:'No email was sent.'}</p>${r.why?`<p class="muted">${esc(r.why)}</p>`:''}${r.error?`<p class="muted">${esc(r.error)}</p>`:''}`;

/* ---------- actions ---------- */
const A={
  go:b=>{location.href=URLS[b.p]+(b.d?'?d='+b.d:'')},retry:()=>render(),restart:()=>start(),
  account:()=>me&&modal('My HR profile',`<div class="acctop"><span id="apv">${av(me.name,me.photo,'lg')}</span><div><b>${esc(me.name)}</b><br><small>${esc(me.email)} &middot; ${ROLE[me.role]}${me.emp_no?' &middot; '+esc(me.emp_no):''}</small>
      <div class="acts" style="margin-top:8px"><button type="button" class="btn sm" data-act="photopick">${me.photo?'Change photo':'Upload photo'}</button>${me.photo?'<button type="button" class="btn sm bad" data-act="photodel">Remove</button>':''}<input type="file" id="pfile" accept="image/*" hidden></div><small id="pmsg" class="err" role="alert"></small></div></div>
    `,null,{plain:true}),
  clock:b=>clockModal(b.dir),newreq:b=>newReq(b.k),
  sf:b=>{st.sf[b.k]=b.v;const h=sumList(b.k);$('#sum-'+b.k).outerHTML=me.role==='admin'?h:readOnly(h);$(`#sum-${b.k} .seg .on`).focus()},
  rf:b=>{st.rf=b.k;render()},apf:b=>{st.apf=b.k;render()},apwho:b=>{st.apAll=b.v==='1';render()},at:b=>{st.at=b.k;st.q='';render()},
  scnav:b=>{st.scf=+b.d?addDays(st.scf,+b.d*7*(st.scw>4?4:2)):monday(todayIso());render()},sconly:b=>{st.scOnly=b.v==='1';render()},
  scbar:b=>{const p=st.scd.people.find(x=>x.id==b.p),x=st.scd.by[b.p][b.i];
    modal(lvName(x.t),`<div class="acctop">${av(p.name,p.photo,'md')}<div><b>${esc(p.name)}</b><br><span>${barWhen(x)}</span></div></div><div>${tag(x.st)}</div>`,null,{plain:true})},
  cancel:async b=>{if(!confirm(b.m==='1'?'This leave has already started. Cancelling will cancel the whole request, including the days already taken. Continue?':'Cancel this request?'))return;try{await api('cancel',{kind:b.k,id:b.id});toast('Request cancelled.');render()}catch(x){toast(x.message)}},
  wk:b=>{st.tsd=+b.d?addDays(st.tsd,+b.d):todayIso();render()},
  tsday:b=>{st.tsd=b.d;tsPaint()},
  mailtest:async()=>{const el=$('#mailres');el.innerHTML='<p class="muted">Sending...</p>';
    try{el.innerHTML=mailResult(await api('mail_test',{}))}catch(x){el.innerHTML=`<p class="banner bad">${esc(x.message)}</p>`}},
  mailsup:async()=>{const el=$('#mailsupres');el.innerHTML='<p class="muted">Sending...</p>';
    try{el.innerHTML=mailResult(await api('mail_test',{staff_id:$('#mailstaff').value}))}catch(x){el.innerHTML=`<p class="banner bad">${esc(x.message)}</p>`}},
  itemadd:()=>itemModal(null),
  latecreate:b=>modal('Late creation',`<p>This day is more than 3 days ago.</p><p>A timesheet created now will be recorded as a <b>late creation</b>. Late creations are counted and may be used for performance review.</p><p class="muted">Choose <b>Accept</b> to continue, or <b>Cancel</b> to go back.</p>`,async(f,close)=>{st.late[b.d]=true;close();tsPaint()},{label:'Accept'}),
  itemedit:b=>itemModal(st.w.days.find(d=>d.date===st.tsd).ts.items.find(i=>i.id==b.id)),
  itemdel:async b=>{if(!confirm('Remove this activity?'))return;try{await api('ts_item_del',{id:b.id});toast('Activity removed.');render()}catch(x){toast(x.message)}},
  heldadd:async()=>{try{await api('ts_held',{date:st.tsd,do:'add',late:st.late[st.tsd]?1:0});toast('Added. Please review them.');render()}catch(x){toast(x.message)}},
  helddrop:async()=>{if(!confirm('Leave these off your timesheet?'))return;try{await api('ts_held',{date:st.tsd,do:'drop'});toast('Left off.');render()}catch(x){toast(x.message)}},
  tssubmit:async()=>{
    const rv=(st.w.days.find(x=>x.date===st.tsd).ts||{items:[]}).items.filter(i=>i.review).length;
    if(rv&&!confirm(`${rv} auto-added ${rv===1?'activity has':'activities have'} not been reviewed yet. Send the day anyway?`))return;
    const send=async()=>{try{await api('ts_submit',{date:st.tsd,late:st.late[st.tsd]?1:0});toast('Sent to your supervisor.');render()}catch(x){toast(x.message)}};
    const d=st.w.days.find(x=>x.date===st.tsd),nh=d.holiday||!d.workday?0:+(d.sched&&d.sched.normal_hours)||0,tot=d.calc?d.calc.hours:0;
    if(nh>0&&tot<nh){const r1=v=>String(Math.round(v*100)/100);
      modal('Less than normal working hours',`<p>Your working hours for this day are <b>${r1(tot)} h</b>, which is less than the normal working hours of <b>${r1(nh)} h</b>.</p><p class="muted">Choose <b>Accept</b> to proceed with the submission, or <b>Cancel</b> to go back and add more activities.</p>`,async(f,close)=>{close();await send()},{label:'Accept'});return}
    await send()},
  tsrecall:async()=>{try{await api('ts_recall',{date:st.tsd});toast('Recalled. You can edit this day now.');render()}catch(x){toast(x.message)}},
  optsave:async(b,el)=>{const row=el.closest('.orow'),ask=$('[data-ask]',row);$('#e').textContent='';try{await api('opt_save',{kind:b.k,id:b.id,label:$('input[type=text]',row).value,ask:ask&&ask.checked?1:0});toast('Saved.');render()}catch(x){$('#e').textContent=x.message}},
  optdel:async b=>{if(!confirm('Remove this item? Timesheets already saved keep their wording.'))return;$('#e').textContent='';try{await api('opt_del',{id:b.id});render()}catch(x){$('#e').textContent=x.message}},
  optmv:async b=>{try{await api('opt_move',{id:b.id,dir:b.dir});render()}catch(x){$('#e').textContent=x.message}},
  photopick:()=>{const i=$('#pfile');i.value='';i.click()},
  photodel:async()=>{try{await api('photo_clear',{});me=await api('me');paintMe();document.querySelector('.ov .x')?.click();toast('Photo removed.')}catch(x){$('#pmsg').textContent=x.message}},
  apopen:b=>{st.apd={type:b.t,id:b.id};render();window.scrollTo(0,0)},
  apback:()=>{st.apd=null;render()},
  decide1:b=>decide(b.k,b.id,b.dec),
  leave:b=>leaveModal(+b.id,+(b.y||new Date().getFullYear())),
  user:b=>staffForm(st.users.find(x=>x.id==b.id)),
  useradd:()=>staffForm(null),
  userpw:async(b,el)=>{const u=st.users.find(x=>x.id==b.id),n=$('#pwnote');
    if(!confirm(u.has_password?`Reset the password of ${u.full_name}? Their current password stops working and they are signed out.`:`Create a temporary password for ${u.full_name}?`))return;
    el.disabled=true;try{const d=await api('user_password',{id:u.id});u.has_password=u.temp_password=true;el.textContent='Reset to a temporary password';
      n.innerHTML=`Temporary password: <strong class="tmp-pw">${esc(d.password)}</strong><br>Give it to ${esc(u.full_name)} in person or by WhatsApp. It is shown only now. They choose their own password when they sign in.`;n.className='banner ok'}catch(x){n.textContent=x.message;n.className='banner bad'}el.disabled=false},
  userdel:async(b,el)=>{const u=st.users.find(x=>x.id==b.id),e=$('#delerr');
    if(!confirm(`Remove ${u.full_name}? This cannot be undone. Unticking Active is usually better.`))return;
    el.disabled=true;try{await api('user_remove',{id:u.id});el.closest('.ov').querySelector('.x').click();toast(`${u.full_name} removed.`);render()}catch(x){e.hidden=false;e.textContent=x.message;el.disabled=false}},
  wtsave:async()=>{const types=[];
    $$('[data-wt]').forEach(c=>{const days={};$$('.wtd[data-dow]',c).forEach(r=>{days[r.dataset.dow]={work:$('[name=work]',r).checked,start_time:$('[name=start_time]',r).value,end_time:$('[name=end_time]',r).value,break_min:$('[name=break_min]',r).value}});types.push({code:c.dataset.wt,label:$('[name=wlabel]',c).value,days})});
    $('#e').textContent='';try{await api('wt_set',{types});me=await api('me');toast('Work time settings saved.');render()}catch(x){$('#e').textContent=x.message}},
  wtadd:()=>{const l=$('#wtlist');l.insertAdjacentHTML('beforeend',wtCard(WT_NEW));const c=l.lastElementChild;wtCalc(c);c.scrollIntoView({behavior:'smooth',block:'center'});$('[name=wlabel]',c).focus({preventScroll:true})},
  wtdel:(b,el)=>{const l=$('#wtlist'),c=el.closest('[data-wt]');if(l.children.length<2){toast('Keep at least one work time.');return}
    const n=$('[name=wlabel]',c).value||'this work time';if(confirm(`Remove "${n}"? This applies when you save. Staff using it must be moved to another work time first.`))c.remove()},
  wtcopy:(b,el)=>{const c=el.closest('[data-wt]'),m=$('.wtd[data-dow="1"]',c),v=n=>$(`[name=${n}]`,m).value;
    $$('.wtd[data-dow]',c).forEach(r=>{if(r===m||!$('[name=work]',r).checked)return;$('[name=start_time]',r).value=v('start_time');$('[name=end_time]',r).value=v('end_time');$('[name=break_min]',r).value=v('break_min')});wtCalc(c);toast('Copied Monday to the other working days. Save to keep it.')},
  holdel:async b=>{if(confirm('Remove this holiday?')){await api('hol_del',{hdate:b.d});me=await api('me');render()}},
  csv:()=>{const r=[['Name','Emp no','Work type','Total','Normal','1.5x','2.0x'],...st.rep.map(x=>[x.name,x.emp_no,wlabel(x.work_type),x.total,x.n,x.x15,x.x2])];
    const a=document.createElement('a');a.href=URL.createObjectURL(new Blob(['﻿'+r.map(l=>l.map(v=>`"${String(v).replace(/"/g,'""')}"`).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'}));a.download=`timesheet-report-${st.sy}-${pad(st.sm)}.csv`;a.click()},
  admts:b=>{
    const r=st.sumd.rows.find(x=>x.work_date===b.d);
    const stat=`<label>Status<select name="status">${['approved','pending','rejected'].map(s=>`<option value="${s}" ${r.status===s?'selected':''}>${STAT[s]}</option>`).join('')}</select></label>`;
    const list=`<div class="alist">${r.items.map(it=>`<div class="act ${it.review?'review':''}">${it.review?'<p class="rv">Auto-added, not reviewed yet</p>':''}<div class="ah"><b>${esc(it.activity)}</b><span class="num ahrs">${n1(it.hours)} h</span></div><div class="am">${[it.site+(it.site_detail?': '+it.site_detail:''),it.owner,it.machine_id?'Machine '+it.machine_id:''].filter(Boolean).map(x=>`<span>${esc(x)}</span>`).join('')}</div><p class="ad">${esc(it.description)}</p></div>`).join('')}</div><small>To change the activities, set the status to Rejected so the staff member can fix and resend, or delete the day.</small>`;
    const m=modal('Edit timesheet day',`${fld('Date','work_date','date',`required value="${b.d}" readonly`)}${list}${r.status==='approved'?'':rejBox(r.rejects,'These comments stay until the day is approved.')}${stat}
      <button type="button" class="btn bad" id="del">Delete this day</button><small>This change is saved in the change log.</small>`,
      async(f,close)=>{await api('admin_ts_set',{...Object.fromEntries(new FormData(f)),user_id:st.suid});close();toast('Saved.');render()});
    $('#del',m.f).onclick=async()=>{if(!confirm('Delete this timesheet day?'))return;try{await api('admin_ts_set',{user_id:st.suid,work_date:b.d,delete:1});m.close();toast('Deleted.');render()}catch(x){$('.err',m.f).textContent=x.message}};
  },
  admreq:b=>modal('Change status',`<label>Status<select name="status">${['pending','approved','rejected','cancelled'].map(s=>`<option value="${s}" ${b.s===s?'selected':''}>${STAT[s]}</option>`).join('')}</select></label><small>This change is saved in the change log.</small>`,
    async(f,close)=>{await api('admin_req_status',{kind:b.k,id:b.id,status:f.status.value});close();toast('Status changed.');render()}),
  lock:async b=>{const lock=b.v==='1';if(!confirm(lock?`Lock ${b.ym}? Nobody can change its timesheets until you unlock it.`:`Unlock ${b.ym}?`))return;
    try{await api('lock_set',{ym:b.ym,lock:lock?1:0});toast(lock?'Month locked.':'Month unlocked.');render()}catch(x){toast(x.message)}}
};
AFTER.adm=()=>{if($('#q'))filterStaff()};
function filterStaff(){
  const v=st.q.trim().toLowerCase();
  $$('.staff-list',root).forEach(l=>{let n=0;$$('.staff-row',l).forEach(r=>{r.hidden=!!v&&!r.dataset.s.includes(v);n+=!r.hidden});
    const d=l.closest('details'),none=$('#nostaff',l);if(d&&v)d.open=n>0;
    if(none){none.hidden=!v||n>0;$('.table-wrap',l).hidden=!none.hidden}});
}
async function uploadPhoto(file){
  const msg=$('#pmsg');if(!file)return;msg.textContent='';
  try{
    if(!/^image\//.test(file.type))throw new Error('Please choose an image file.');
    const bmp=await new Promise((ok,no)=>{const im=new Image(),u=URL.createObjectURL(file);im.onload=()=>{URL.revokeObjectURL(u);ok(im)};im.onerror=()=>no(new Error('That image could not be read. Try a JPG or PNG.'));im.src=u});
    const s=Math.min(bmp.naturalWidth,bmp.naturalHeight),c=document.createElement('canvas');c.width=c.height=320;
    c.getContext('2d').drawImage(bmp,(bmp.naturalWidth-s)/2,(bmp.naturalHeight-s)/2,s,s,0,0,320,320);
    await api('photo_set',{photo:c.toDataURL('image/jpeg',.85)});me=await api('me');paintMe();
    document.querySelector('.ov .x')?.click();toast('Photo saved.');
  }catch(x){msg.textContent=x.message}
}
document.addEventListener('change',e=>{if(e.target.id==='pfile')uploadPhoto(e.target.files[0])});
document.addEventListener('click',e=>{const b=e.target.closest('[data-act]');if(!b||!A[b.dataset.act])return;
  A[b.dataset.act](b.dataset,b)});
document.addEventListener('submit',async e=>{if(e.target.id==='hf'){e.preventDefault();try{await api('hol_add',Object.fromEntries(new FormData(e.target)));me=await api('me');render()}catch(x){toast(x.message)}}});
document.addEventListener('change',e=>{const t=e.target,k=t.dataset.chg,wc=t.closest&&t.closest('[data-wt]');if(wc)wtCalc(wc);
  if(k){st[k]=+t.value;render()}
  else if(t.id==='endym'){st.endym=t.value;render()}
});
document.addEventListener('input',e=>{if(e.target.id==='q'){st.q=e.target.value;filterStaff()}const wc=e.target.closest&&e.target.closest('[data-wt]');if(wc)wtCalc(wc)});
start();
})();
