/* ============================================================================
   Leśny Dziennik Aleksandra — logika panelu WWW (redesign)
   Konsumuje ten sam kontrakt API co poprzednio (bez zmian w backendzie).
   ============================================================================ */
'use strict';

const state = { data:null, page:'start', view:null, activeDay:null, detailLabel:null,
  milkMother:true, milkModified:false, bottleOpen:false, pumpMode:false, summaryExtra:0,
  statView:'summary', histPeriod:'week',
  editFeedLine:null, editMilkHad:false,
  // Osobne ilosci mleka (mieszane = oba rodzaje > 0 => dwa wiersze). milkMl (suwak)
  // uzywany gdy tylko JEDEN rodzaj; przy obu rodzajach uzywamy tych dwoch pol.
  milkMotherMl:60, milkModifiedMl:60, mlPopKind:null };
const $ = id => document.getElementById(id);
const MODALS = ['formModal','bathModal','memoryModal'];
const PAGES = ['start','diary','stats','weight','sleep'];
const PAGE_TITLES = {start:'Leśny Dziennik',diary:'Dziennik',stats:'Statystyki',weight:'Waga',sleep:'Sen'};

/* ---------- WHO / przyrost (jak w oryginale) ---------- */
/* 5.11.0: pasmo 3.–97. centyl liczone wprost z siatek WHO (chłopcy, metoda LMS, [L, M w kg, S] co miesiąc) — te same
   liczby co centyl wagi (Insights.php) i urządzenie. Dawniej tabela była przeskalowana wagą urodzeniową,
   przez co dolna granica wypadała o ok. 7% za nisko, a „w normie” mogło znaczyć 1. centyl. */
const WHO_LMS=[[0.3487,3.3464,0.14602],[0.2297,4.4709,0.13395],[0.197,5.5675,0.12385],[0.1738,6.3762,0.11727],[0.1553,7.0023,0.11316],[0.1395,7.5105,0.1108],[0.1257,7.934,0.10958],[0.1134,8.297,0.10902],[0.1021,8.6151,0.10882],[0.0917,8.9014,0.10881],[0.082,9.1649,0.10891],[0.073,9.4122,0.10906],[0.0644,9.6479,0.10925],[0.0563,9.8749,0.10949],[0.0487,10.0953,0.10976],[0.0413,10.3108,0.11007],[0.0343,10.5228,0.11041],[0.0275,10.7319,0.11079],[0.0211,10.9385,0.11119],[0.0148,11.143,0.11164],[0.0087,11.3462,0.11211],[0.0029,11.5486,0.11261],[-0.0028,11.7504,0.11314],[-0.0083,11.9514,0.11369],[-0.0137,12.1515,0.11426]];
const Z3=1.880794;
function whoKg(z,day){const m=Math.max(0,day/30.4375),i=Math.min(WHO_LMS.length-1,Math.floor(m)),a=WHO_LMS[i],b=WHO_LMS[Math.min(WHO_LMS.length-1,i+1)],f=i>=WHO_LMS.length-1?0:m-i;
  const L=a[0]+(b[0]-a[0])*f,M=a[1]+(b[1]-a[1])*f,S=a[2]+(b[2]-a[2])*f;return Math.abs(L)<1e-9?M*Math.exp(S*z):M*Math.pow(1+L*S*z,1/L)}
const DISCHARGE_DAY=2, DISCHARGE_G=2850;
const GAIN_P1_END=Math.round(3*30.4375), GAIN_P2_END=Math.round(6*30.4375);
function expectedWeightBand(day){return{min:Math.round(whoKg(-Z3,day)*1000),med:Math.round(whoKg(0,day)*1000),max:Math.round(whoKg(Z3,day)*1000)}}
function dischargeGainBand(day){if(day<DISCHARGE_DAY)return null;let lo=DISCHARGE_G,hi=DISCHARGE_G;for(let d=DISCHARGE_DAY;d<day;d++){if(d<GAIN_P1_END){lo+=25;hi+=30}else if(d<GAIN_P2_END){lo+=15;hi+=20}}return{lo,hi}}

/* ---------- Pomocnicze ---------- */
const NS='http://www.w3.org/2000/svg';
const svgEl=(n,a)=>{const e=document.createElementNS(NS,n);for(const k in a)e.setAttribute(k,a[k]);return e};
function setText(id,v){const el=$(id);if(el)el.textContent=v==null?'':v}
/* Subtelny count-up liczby (premium/minimal). Respektuje prefers-reduced-motion. */
const _cuState={};
function countUp(id,target){
  const el=$(id);if(!el)return;target=Number(target)||0;
  const reduce=window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const from=_cuState[id]||0;_cuState[id]=target;
  if(reduce||from===target){el.textContent=target;return}
  const dur=520,t0=performance.now();
  const step=now=>{const p=Math.min((now-t0)/dur,1);const e=1-Math.pow(1-p,3);el.textContent=Math.round(from+(target-from)*e);if(p<1)requestAnimationFrame(step)};
  requestAnimationFrame(step);
}
function pad(n){return String(n).padStart(2,'0')}
function dateLabel(iso){const p=(iso||'').split('-');return p.length===3?`${p[2]}.${p[1]}.${p[0]}`:iso}
function isoDaysAgo(n){const d=new Date();d.setDate(d.getDate()-n);return `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`}
function dateTimeInput(v){const d=v?new Date(v):new Date();if(Number.isNaN(d.getTime()))return'';return `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`}
function fmtGap(m){if(m==null||m<0)return'—';const h=Math.floor(m/60),mm=m%60;return h>0?`${h}h ${mm}min`:`${mm}min`}
function fmtDur(m){if(m==null||m<0)return'—';const h=Math.floor(m/60),mm=m%60;return h>0?`${h}h ${mm} min`:`${mm} min`}
function isoHM(iso){return(iso&&iso.length>=16)?iso.slice(11,16):''}

/* C4 (5.5.0): kazde zapytanie ma limit czasu 15 s — zawieszone polaczenie nie blokuje odswiezania */
let _entriesCache={};   // wpisy dni: {RRRR-MM-DD: {t, es}} (5.9.0: entriesForDates)
function dropCaches(){_entriesCache={};_csvCache=null;_sleepCache=null;_ins=null}
/* 5.11.0: numer rysowania widoku — gdy w czasie pobierania danych ktoś przełączy zakładkę, starsze rysowanie się wycofuje */
const _seq={};
function latest(name){const n=_seq[name]=(_seq[name]||0)+1;return()=>_seq[name]===n}
/* 5.11.0: identyfikator zapisu — serwer nie doda drugi raz wpisu z tym samym kluczem (podwójne dotknięcie, ponowienie) */
function saveKey(){return Date.now().toString(36)+'-'+Math.random().toString(36).slice(2,10)}
async function request(url,options){
  const ac=new AbortController(),tm=setTimeout(()=>ac.abort(),(options&&options.timeout)||15000);
  let r;
  try{r=await fetch(url,Object.assign({},options||{},{signal:ac.signal}))}
  catch(e){throw new Error(e&&e.name==='AbortError'?`Serwer nie odpowiada (limit ${Math.round(((options&&options.timeout)||15000)/1000)} s)`:'Błąd połączenia z serwerem')}
  finally{clearTimeout(tm)}
  let data={};
  try{data=await r.json()}catch(e){}
  if(!r.ok)throw new Error(data.message||'Błąd połączenia z serwerem');
  if(options&&options.method&&options.method!=='GET')dropCaches();   // po zapisie dane dni, historia i sen są nieaktualne
  return data;
}
/* D2 (5.5.0): tekst z danych wstawiany do HTML zawsze kodowany */
function esc(v){return String(v==null?'':v).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}

/* ---------- Toasty ---------- */
function toast(msg,kind='ok'){
  const w=$('toastWrap');const t=document.createElement('div');t.className=`toast ${kind}`;
  const ic=kind==='ok'
    ?'<path d="M5 13l4 4L19 7" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round" stroke-linejoin="round"/>'
    :'<path d="M12 8v5M12 16.5v.5" stroke="#fff" stroke-width="2.4" stroke-linecap="round"/>';
  t.innerHTML=`<span class="ti"><svg viewBox="0 0 24 24">${ic}</svg></span><span></span>`;t.lastChild.textContent=msg;
  w.appendChild(t);requestAnimationFrame(()=>t.classList.add('show'));
  setTimeout(()=>{t.classList.remove('show');setTimeout(()=>t.remove(),320)},3200);
}

/* ---------- Nawigacja podstron ---------- */
function navTo(page){
  if(!PAGES.includes(page))page='start';
  state.page=page;
  PAGES.forEach(p=>{const el=$('page-'+p);if(el){const on=(p===page);el.hidden=!on;el.classList.toggle('page-active',on)}});
  document.querySelectorAll('.dock .nav').forEach(b=>b.classList.toggle('active',b.dataset.nav===page));
  setText('pageTitle',PAGE_TITLES[page]||'Leśny Dziennik');
  // render zawartości przy wejściu (lazy)
  renderPage(page);
  window.scrollTo({top:0,behavior:'smooth'});
}
/* Renderuje zawartość podstrony korzystając z danych z ostatniego /api/status. */
function renderPage(page){
  if(page==='diary'){state.activeDay=null;const dd=$('diaryDetail');if(dd)dd.classList.add('hidden');if(state.data)renderCalendarPreview(state.data.calendar)}
  else if(page==='stats'){renderStatView(state.statView)}
  else if(page==='weight'){const d=state.data||{};$('weightG').value=(d.lastWeightG&&d.lastWeightG>0)?d.lastWeightG:3700;setText('weightNotice','');refreshWeightCharts(true)}
  else if(page==='sleep'){renderSleep();renderCamSleep(true)}
}
/* Przełącznik widoków w Statystykach: summary | charts | rhythm | history */
const STAT_VIEWS=['summary','charts','rhythm','history','reports'];
/* ---------- Raporty PDF (5.6.0): dzień / tydzień pn–nd / miesiąc / cały okres ---------- */
state.rep={range:'day',date:isoDaysAgo(0),mode:'one',from:isoDaysAgo(6),to:isoDaysAgo(0)};
let repSeq=0;
function isoOf(d){return `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`}
function dateOf(iso){const [y,m,d]=iso.split('-').map(Number);return new Date(y,m-1,d,12)}
function repContainsToday(){
  const {range,date}=state.rep,t=isoDaysAgo(0),d=dateOf(date);
  if(range==='all')return true;
  if(range==='day')return date>=t;
  if(range==='month')return date.slice(0,7)>=t.slice(0,7);
  const mon=new Date(d);mon.setDate(d.getDate()-((d.getDay()+6)%7));const sun=new Date(mon);sun.setDate(mon.getDate()+6);
  return isoOf(sun)>=t;
}
function repStep(dir){
  const {range}=state.rep;if(range==='all')return;
  if(dir>0&&repContainsToday())return;
  const d=dateOf(state.rep.date);
  if(range==='day')d.setDate(d.getDate()+dir);
  else if(range==='week')d.setDate(d.getDate()+7*dir);
  else{d.setDate(1);d.setMonth(d.getMonth()+dir)}
  let iso=isoOf(d);if(iso>isoDaysAgo(0))iso=isoDaysAgo(0);
  state.rep.date=iso;renderReports();
}
/* 5.6.1: tryb „Zakres dat” — jeden PDF z raportami kolejnych dni / tygodni / miesięcy od–do */
const REP_TAB_LABELS={one:{day:'Dzień',week:'Tydzień',month:'Miesiąc',all:'Cały okres'},series:{day:'Dni',week:'Tygodnie',month:'Miesiące',all:''}};
function repPlural(n,a,b,c){return n===1?a:(n%10>=2&&n%10<=4&&(n%100<12||n%100>14))?b:c}
async function renderReportsSeries(){
  const {range,from,to}=state.rep,t=isoDaysAgo(0);
  $('repFrom').max=t;$('repTo').max=t;$('repFrom').value=from;$('repTo').value=to;
  const hint=$('repHint');
  hint.textContent=range==='day'?'Każdy dzień zakresu jako osobny raport dzienny (najwyżej 200 dni).'
    :range==='week'?'Pełne tygodnie pn–nd, w których leżą daty od i do (najwyżej 60 tygodni).'
    :'Pełne miesiące, w których leżą daty od i do (najwyżej 36 miesięcy).';
  hint.classList.remove('hidden');
  const q=`range=${range}&from=${from}&to=${to}`;
  const a=$('repDownload');a.href='/api/report?'+q;a.classList.remove('off');
  const my=++repSeq;
  setText('repMeta','…');
  try{
    const i=await request('/api/report-info?'+q);
    if(my!==repSeq)return;
    setText('repTitle',i.subtitle);
    const kind={day:['raport dzienny','raporty dzienne','raportów dziennych'],week:['raport tygodniowy','raporty tygodniowe','raportów tygodniowych'],month:['raport miesięczny','raporty miesięczne','raportów miesięcznych']}[range];
    const parts=[`${i.count} ${repPlural(i.count,...kind)}`,`${i.entries} ${repPlural(i.entries,'wpis','wpisy','wpisów')}`];
    if(i.partial)parts.push('okres w toku');
    setText('repMeta',parts.join(' · '));
    a.setAttribute('download',i.file);
  }catch(e){if(my===repSeq){setText('repTitle','—');setText('repMeta',e.message);a.classList.add('off')}}
}
/* 5.7.0: wysyłka raportów e-mailem — stan z /api/report-mail (ustawienia tylko w pliku na hostingu) */
function renderMailStatus(m){
  const on=m.enabled&&m.configured&&m.plans.length;
  const st=$('rmState');st.classList.toggle('on',!!on);
  st.textContent=on?'włączona':(!m.configured?'brak adresów':m.enabled?'brak raportów do wysyłania':'wyłączona');
  setText('rmWho',m.recipients.length?'do: '+m.recipients.join(', '):'');
  const box=$('rmPlans');box.replaceChildren();
  m.plans.forEach(p=>{
    const d=document.createElement('div');d.className='rm-plan';
    let last='Jeszcze nic nie wysłano.';let bad=false;
    if(p.last){last=`Ostatnio ${p.last.at}: ${p.last.msg}`;bad=!p.last.ok}
    d.innerHTML=`<div class="t">${esc(p.name)}</div><div class="w">${esc(p.when)}${p.next?` · następny: ${esc(p.next)}`:''}</div><div class="l${bad?' bad':''}">${esc(last)}</div>`;
    box.append(d);
  });
  $('rmTest').classList.toggle('hidden',!m.configured);
}
async function loadMailStatus(){
  try{renderMailStatus(await request('/api/report-mail'))}
  catch(e){setText('rmState','—');setText('rmNote',e.message)}
}
$('rmTest').addEventListener('click',async()=>{
  const b=$('rmTest');b.disabled=true;setText('rmNote','Tworzę i wysyłam próbny list — przy pakiecie z całego okresu może to potrwać do minuty…');
  try{const r=await request('/api/report-mail-test',{method:'POST',timeout:180000});setText('rmNote',r.message);renderMailStatus(r)}
  catch(e){setText('rmNote',e.message)}
  finally{b.disabled=false}
});
async function renderReports(){
  loadMailStatus();
  const series=state.rep.mode==='series';
  if(series&&state.rep.range==='all')state.rep.range='day';
  const {range,date}=state.rep;
  document.querySelectorAll('#repMode button').forEach(b=>b.classList.toggle('on',b.dataset.repmode===state.rep.mode));
  document.querySelectorAll('#repTabs .tab').forEach(t=>{t.classList.toggle('active',t.dataset.rep===range);t.textContent=REP_TAB_LABELS[state.rep.mode][t.dataset.rep];t.classList.toggle('hidden',series&&t.dataset.rep==='all')});
  $('repRangeFields').classList.toggle('hidden',!series);
  $('repHint').classList.toggle('hidden',!series);
  if(series){
    $('repDateField').classList.add('hidden');
    document.querySelectorAll('.rep-step').forEach(b=>b.style.visibility='hidden');
    return renderReportsSeries();
  }
  $('repDownload').classList.remove('off');
  const all=range==='all';
  const fld=$('repDateField'),inp=$('repDate');
  fld.classList.toggle('hidden',all);
  setText('repDateLabel',range==='day'?'Dzień':range==='week'?'Dowolny dzień tygodnia':'Dowolny dzień miesiąca');
  inp.max=isoDaysAgo(0);inp.value=date;
  document.querySelectorAll('.rep-step').forEach(b=>b.style.visibility=all?'hidden':'visible');
  document.querySelector('[data-action="rep-next"]').disabled=repContainsToday();
  const q=`range=${range}${all?'':'&date='+date}`;
  const a=$('repDownload');a.href='/api/report?'+q;
  const my=++repSeq;
  setText('repMeta','…');
  try{
    const i=await request('/api/report-info?'+q);
    if(my!==repSeq)return;
    setText('repTitle',i.subtitle);
    const n=i.entries,w=n===1?'wpis':(n%10>=2&&n%10<=4&&(n%100<12||n%100>14))?'wpisy':'wpisów';
    const parts=[];
    if(range!=='day')parts.push(`${i.days} dni`);
    parts.push(`${n} ${w}`);
    if(i.partial)parts.push(range==='day'?'dzień w toku':'okres w toku');
    setText('repMeta',parts.join(' · '));
    a.setAttribute('download',i.file);
  }catch(e){if(my===repSeq){setText('repTitle','—');setText('repMeta',e.message)}}
}
document.querySelectorAll('#repMode button').forEach(b=>b.addEventListener('click',()=>{state.rep.mode=b.dataset.repmode;renderReports()}));
['repFrom','repTo'].forEach(id=>$(id).addEventListener('change',ev=>{const v=ev.target.value;if(!/^\d{4}-\d{2}-\d{2}$/.test(v))return;const t=isoDaysAgo(0);state.rep[id==='repFrom'?'from':'to']=v>t?t:v;if(state.rep.from>state.rep.to){const x=state.rep.from;state.rep.from=state.rep.to;state.rep.to=x}renderReports()}));
$('repDate').addEventListener('change',ev=>{const v=ev.target.value;if(/^\d{4}-\d{2}-\d{2}$/.test(v)){state.rep.date=v>isoDaysAgo(0)?isoDaysAgo(0):v;renderReports()}});
$('repDownload').addEventListener('click',()=>{const a=$('repDownload');a.classList.add('busy');setTimeout(()=>a.classList.remove('busy'),2500);toast('Tworzę raport PDF…')});

function renderStatView(view){
  if(!STAT_VIEWS.includes(view))view='summary';
  state.statView=view;
  STAT_VIEWS.forEach(v=>{const el=$('stat-'+v);if(el)el.classList.toggle('hidden',v!==view)});
  document.querySelectorAll('#statTabs .tab').forEach(t=>t.classList.toggle('active',t.dataset.stat===view));
  if(view==='summary'){state.summaryExtra=0;renderSummary();renderWeekChanges()}
  else if(view==='charts'){if(state.data&&state.data.calendar)renderChart(state.data.calendar);renderGaps();renderNightSleep();renderMilkKg()}
  else if(view==='rhythm'){renderAnalysis();renderBedWake()}
  else if(view==='history'){renderHistory(state.histPeriod)}
  else if(view==='reports'){renderReports()}
}

/* ---------- Modale (formularze) ---------- */
function show(view){
  state.view=view||null;
  MODALS.forEach(m=>{const el=$(m);if(!el)return;const on=(m===view);el.classList.toggle('open',on);el.setAttribute('aria-hidden',on?'false':'true')});
  document.body.classList.toggle('modal-open',MODALS.some(m=>{const el=$(m);return el&&el.classList.contains('open')}));
}
function openFormModal(){$('formModal').classList.add('open');$('formModal').setAttribute('aria-hidden','false');document.body.classList.add('modal-open')}
function closeFormModal(){const p=$('mlPop');if(p)p.classList.add('hidden');state.mlPopKind=null;$('formModal').classList.remove('open');$('formModal').setAttribute('aria-hidden','true');document.body.classList.remove('modal-open');state.pumpMode=false}
/* Zamyka otwarte modale-formularze (nie zmienia aktywnej podstrony). */
function clearPanels(){MODALS.forEach(m=>{const el=$(m);if(el){el.classList.remove('open');el.setAttribute('aria-hidden','true')}});document.body.classList.remove('modal-open')}

/* ---------- Motyw dzień/noc ---------- */
/* 5.11.0: zapamiętywany jest tylko wybór ręczny (wcześniej także automatyczny, więc po ponownym otwarciu motyw już się
   nie zmieniał). Klucz jest nowy, bo stary „lesny-theme” zawiera też zapisy automatyczne. */
function applyTheme(t,remember){document.documentElement.setAttribute('data-theme',t);if(remember)try{localStorage.setItem('lesny-motyw',t)}catch(e){}}
let themeManual=false;
(function initTheme(){let saved=null;try{localStorage.removeItem('lesny-theme');saved=localStorage.getItem('lesny-motyw')}catch(e){}if(saved){themeManual=true;applyTheme(saved)}})();
$('themeToggle').addEventListener('click',()=>{themeManual=true;const cur=document.documentElement.getAttribute('data-theme');applyTheme(cur==='night'?'day':'night',true)});

/* ---------- Ikony wpisów ---------- */
function entryIcon(type){
  if(type==='KARMIENIE')return['feed','<path d="M8 3h8l-1 5a4 4 0 0 1-6 0L8 3Z" fill="#fff"/><path d="M10.5 13h3l-.5 8h-2l-.5-8Z" fill="#fff"/>'];
  if((type||'').startsWith('MLEKO'))return['milk','<path d="M9 2h6v3l1 3v12a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2V8l1-3V2Z" fill="#fff"/>'];
  if(type==='PIELUCHA_MOKRA'||type==='PIELUCHA_BRUDNA')return['diaper','<path d="M4 6h16v5a8 8 0 0 1-16 0V6Z" fill="#fff"/>'];
  if(type==='SEN_START'||type==='SEN_STOP')return['sleep','<path d="M20 14A8 8 0 0 1 10 4a7 7 0 1 0 10 10Z" fill="#fff"/>'];
  if(type==='KAPIEL')return['bath','<path d="M4 12h16v1a6 6 0 0 1-6 6H10a6 6 0 0 1-6-6v-1Z" fill="#fff"/><path d="M6 12V6.5a2 2 0 0 1 2-2 2 2 0 0 1 2 2V7" stroke="#fff" stroke-width="1.6" stroke-linecap="round"/>'];
  return['other','<circle cx="12" cy="12" r="7" stroke="#fff" stroke-width="1.8" fill="none"/><path d="M12 8v4l3 2" stroke="#fff" stroke-width="1.8" fill="none" stroke-linecap="round"/>'];
}

/* ============================================================================
   RENDER — ekran główny
   ============================================================================ */
function render(data){
  state.data=data;
  setText('clock',data.now||'…');
  setText('ageChip',(data.age||'').split('\n')[1]||(data.age||'').split('\n')[0]||'…');
  setText('devTip',data.developmentTip||'Oczekiwanie na wskazówkę…');

  // licznik + pierścień (r=78)
  const ageMin=data.lastFeedingAgeMin;
  const ring=$('ringProg');const C=2*Math.PI*70;
  ring.setAttribute('stroke-dasharray',C.toFixed(1));
  if(ageMin>=0){
    const frac=Math.min(ageMin/240,1);
    ring.setAttribute('stroke-dashoffset',(C*(1-frac)).toFixed(1));
    const h=Math.floor(ageMin/60),m=ageMin%60;
    setText('counterBig',h>0?`${h}:${pad(m)}`:`${m}`);
    setText('counterLbl',h>0?'godz. temu':'min temu');
    setText('counterHeadline',data.lastFeedingAgo||'—');
  }else{ring.setAttribute('stroke-dashoffset',C.toFixed(1));setText('counterBig','—');setText('counterLbl','brak wpisu');setText('counterHeadline','Brak wpisu')}
  setText('nextTime',data.nextFeedingIso?('~'+data.nextFeedingIso.slice(11,16)):'—');
  setText('avgGap',fmtGap(data.avgFeedingGapMin));
  const dot=$('mDot');if(dot){dot.className='d';if(ageMin>=240)dot.classList.add('danger');else if(ageMin>=180)dot.classList.add('warn')}

  // oddychający pierścień gdy zbliża się / minął czas karmienia
  const rw=$('ringWrap');if(rw)rw.classList.toggle('breathe',ageMin>=180);

  // kafelki dnia (dziś = calendar[0]): liczba + krótka informacja pod spodem
  const t0=(data.calendar&&data.calendar[0])||{};
  countUp('dsFeeds',t0.feedingCount||0);
  countUp('dsMilk',t0.milkMl||0);
  countUp('dsSleep',data.napCount||0);
  const clockOf=txt=>{const m=/(\d{1,2}:\d{2})/.exec(String(txt||'').split('\n')[0]);return m?m[1]:''};
  const lf=clockOf(data.lastFeeding),lm=clockOf(data.lastMilk);
  setText('dsFeedsSub',lf?`ostatnie o ${lf}`:'brak wpisów');
  setText('dsMilkSub',lm?`butelka o ${lm}`:'brak butelek');
  const sleepTotal=(data.sleepDayMin||0)+(data.sleepNightMin||0);
  setText('dsSleepSub',data.sleepInProgress?(data.sleepSrc==='szacunek'?'śpi (szacunek)':'śpi teraz'):(sleepTotal>0?`razem ${Math.floor(sleepTotal/60)}h${sleepTotal%60?` ${sleepTotal%60}min`:''}`:'brak snu dziś'));
  // kąpiel: ostatnia + planowana następna (co bathIntervalDays dni)
  {
    const tile=$('dsBathTile');let big='brak',sub='zapisz pierwszą kąpiel',late=false;
    if(data.lastBath){
      const pb=data.lastBath.split('-');const then=new Date(+pb[0],+pb[1]-1,+pb[2]);
      const nowN=new Date();const nowD=new Date(nowN.getFullYear(),nowN.getMonth(),nowN.getDate());
      const days=Math.max(0,Math.round((nowD-then)/86400000));
      const iv=data.bathIntervalDays||3;const dn=iv-days;
      big=days===0?'dziś':days===1?'wczoraj':`${days} dni temu`;
      late=dn<0;
      sub=late?`zaległa o ${-dn} ${-dn===1?'dzień':'dni'}`:dn===0?'następna: dziś':dn===1?'następna: jutro':`następna za ${dn} dni`;
    }
    setText('dsBath',big);setText('dsBathSub',sub);if(tile)tile.classList.toggle('late',late);
  }

  // połączona karta posiłku (czas + opis osobno)
  // W hero: karmienie = sama godzina (bo "X temu" jest w wielkim nagłówku), butelka = godz + ml/rodzaj
  fillMini('feedTime','feedDesc',data.lastFeeding,null,false);
  fillMini('milkTime','milkDesc',data.lastMilk,null,true);

  renderCrib(data);
  // motyw wg pory (o ile użytkownik nie wybrał ręcznie)
  if(!themeManual)applyTheme(data.night?'night':'day');

  setText('dockSleep',data.sleepInProgress?'Śpi':'Sen');

  renderDayBand();
  renderDiag(data);
  // odśwież żywe fragmenty aktywnej podstrony (polling co 10 s)
  if(state.page==='diary'&&!state.activeDay)renderCalendarPreview(data.calendar);
  else if(state.page==='sleep'){renderSleep();renderCamSleep(false)}
  else if(state.page==='weight')refreshWeightCharts(false);
}
/* Rozdziela wpis "…  HH:MM \n szczegóły" na czas + opis dla mini-kart. */
function fillMini(timeId,descId,value,ago,bottle){
  if(!value||value.startsWith('Brak')){setText(timeId,'—');setText(descId,'Brak wpisu');return}
  const parts=value.split('\n');
  const time=(parts[0].split('  ').pop()||parts[0]);
  let desc;
  if(ago)desc=ago;
  else if(bottle){
    // parts[1] np. "MLEKO MODYFIKOWANE | 100 ml" -> "100 ml · modyfikowane"
    const raw=parts[1]||'';
    const mlMatch=raw.match(/(\d+)\s*ml/i);
    const ml=mlMatch?`${mlMatch[1]} ml`:'';
    let kind='';
    if(/MIESZANE/i.test(raw))kind='mieszane';
    else if(/MODYFIKOWANE/i.test(raw))kind='modyfikowane';
    else if(/MATKI/i.test(raw))kind='matki';
    desc=[ml,kind].filter(Boolean).join(' · ');
  }
  else desc='';  // karmienie w hero: sama godzina (bez powielania "temu")
  setText(timeId,time);setText(descId,desc);
}



/* ---------- Kalendarz ---------- */
function chip(svg,txt){return `<span class="chip"><svg viewBox="0 0 24 24" fill="none">${svg}</svg>${txt}</span>`}
function buildCalCard(day,onClick){
  const p=(day.date||'').split('-');
  const card=document.createElement('article');card.className='card cal-day';
  if(day.label&&day.label.startsWith('DZISIAJ'))card.classList.add('today');
  const months=['sty','lut','mar','kwi','maj','cze','lip','sie','wrz','paź','lis','gru'];
  const mIdx=Math.max(0,Math.min(11,(parseInt(p[1],10)||1)-1));
  const hasAny=dayHasActivity(day);
  const chipsHtml = hasAny
    ? (
        ((day.feedingCount||0)>0 ? chip('<path d="M8 3h8l-1 5a4 4 0 0 1-6 0L8 3Z" fill="currentColor"/>',`${day.feedingCount} karm.`) : '')+
        ((day.milkMl||0)>0 ? chip('<path d="M9 2h6v3l1 3v12a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2V8l1-3V2Z" fill="currentColor"/>',`${day.milkMl} ml`) : '')+
        (((day.diaperWet||0)+(day.diaperDirty||0))>0 ? chip('<path d="M4 6h16v5a8 8 0 0 1-16 0V6Z" fill="currentColor"/>',`${(day.diaperWet||0)+(day.diaperDirty||0)} piel.`) : '')+
        (day.vitaminD?chip('<circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.6"/>','Wit.D'):'')
      )
    : `<span class="chip chip-empty">Brak wpisów</span>`;
  if(!hasAny)card.classList.add('cal-empty');
  card.innerHTML=
    `<div class="cd-top">`+
      `<div class="dnum"><span class="d">${p[2]||''}</span><span class="m">${months[mIdx]}</span></div>`+
      `<div class="cbody"><div class="cn">${day.label||''}</div><div class="chips">`+
        chipsHtml+
      `</div></div>`+
      `<span class="carr"><svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M9 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>`+
    `</div>`;
  card.addEventListener('click',onClick);
  return card;
}
/* Czy dzien ma jakiekolwiek wpisy (do czystego stanu "Brak wpisow"). */
function dayHasActivity(d){
  return (d.feedingCount||0)>0 || (d.milkMl||0)>0 || (d.diaperWet||0)>0 || (d.diaperDirty||0)>0 || d.vitaminD;
}
/* Podgląd na stronie: dziś + wczoraj. Pełny modal: 5 dni (z mini-osią dnia). */
function renderCalendarPreview(days){
  if(!days)return;
  const list=$('calendarList');
  if(list){
    list.replaceChildren();
    const cards=days.map(day=>{const c=buildCalCard(day,()=>openDay(day.date,day.label));list.append(c);return c});
    addMiniBars(cards,days.map(d=>d.date));
  }
}
/* Cache wpisów per data (TTL 30s) — mini-bary i inne widoki nie odpytują przy każdym pollingu. */
function invalidateEntries(){dropCaches()}
/* 5.9.0: wpisy wielu dni jednym zapytaniem (/api/entries?dates=a,b,c) i wspólna pamięć dla całej strony.
   Pamięć czyści się po każdym zapisie (request z metodą innej niż GET) i po zmianie rewizji na hostingu. */
let _entriesRev=null;
async function entriesForDates(dates){
  if(_entriesRev!==lastRev){dropCaches();_entriesRev=lastRev}
  const now=Date.now(),miss=[...new Set(dates)].filter(d=>{const c=_entriesCache[d];return !c||now-c.t>=30000});
  if(miss.length){
    let got=null;
    try{const r=await request('/api/entries?dates='+encodeURIComponent(miss.join(',')));if(r&&r.days)got=r.days}catch(e){}
    if(!got){   // starszy silnik bez ?dates= — po jednym dniu jak dawniej
      got={};const rs=await Promise.all(miss.map(d=>request(`/api/entries?date=${encodeURIComponent(d)}`).catch(()=>({entries:[]}))));
      miss.forEach((d,i)=>{got[d]=rs[i].entries||[]});
    }
    miss.forEach(d=>{_entriesCache[d]={t:now,es:got[d]||[]}});
  }
  return dates.map(d=>(_entriesCache[d]?_entriesCache[d].es:[]).slice());
}
async function entriesFor(date){return (await entriesForDates([date]))[0]}
/* Mini osie doby w kafelkach dni — jedno zapytanie dla wszystkich dni, nie blokuje renderu. */
async function addMiniBars(cards,dates){
  let lists,ses;try{[lists,ses]=await Promise.all([entriesForDates(dates),loadSleep()])}catch(e){return}
  cards.forEach((card,i)=>{
    const es=lists[i],spans=sleepSpansForDate(ses,dates[i]);
    if(!es.length&&!spans.length)return;
    const bar=document.createElement('div');bar.className='cminibar';
    drawSleepSpans(bar,spans,'s');
    es.forEach(e=>{const mins=toMin(e.time);if(mins==null)return;let cls=e.type==='KARMIENIE'?'feed':(e.type||'').startsWith('MLEKO')?'milk':(e.type==='PIELUCHA_MOKRA'||e.type==='PIELUCHA_BRUDNA')?'diaper':null;if(!cls)return;const m=document.createElement('div');m.className='m '+cls;m.style.left=(mins/1440*100)+'%';bar.append(m)});
    card.append(bar);
  });
}
/* Paski snu na osi doby; szacunek (dopisany przy karmieniu) jaśniejszy, w paski. */
function drawSleepSpans(host,spans,cls){
  spans.forEach(x=>{const s=document.createElement('div');s.className=cls+(x.src==='s'?' est':'');s.style.left=(x.a/1440*100)+'%';s.style.width=(Math.max(x.b-x.a,4)/1440*100)+'%';s.title='Sen '+minHM(x.a)+'–'+minHM(x.b)+(x.src==='s'?' (szacunek)':x.src==='k'?' (kamera)':'');host.append(s)});
}
const minHM=m=>m>=1440?'24:00':`${pad(Math.floor(m/60))}:${pad(Math.round(m)%60)}`;

/* ---------- Dayband ---------- */
async function renderDayBand(){
  const band=$('dayband');if(!band)return;
  const ok=latest('band'),today=isoDaysAgo(0);
  let es=[],ses=[];try{[es,ses]=await Promise.all([entriesFor(today),loadSleep()])}catch(e){return}
  if(!ok())return;
  band.replaceChildren();
  const nowM=new Date().getHours()*60+new Date().getMinutes();
  drawSleepSpans(band,sleepSpansForDate(ses,today),'db-sleep');
  es.forEach(e=>{const mins=toMin(e.time);if(mins==null)return;let cls=null;if(e.type==='KARMIENIE')cls='feed';else if((e.type||'').startsWith('MLEKO'))cls='milk';else if(e.type==='PIELUCHA_MOKRA'||e.type==='PIELUCHA_BRUDNA')cls='diaper';if(!cls)return;const m=document.createElement('div');m.className='db-mark '+cls;m.style.left=(mins/1440*100)+'%';m.title=e.time+' '+(e.label||e.type);band.appendChild(m)});
  const nw=document.createElement('div');nw.className='db-now';nw.style.left=(nowM/1440*100)+'%';band.appendChild(nw);
}

/* ---------- Diagnostyka ---------- */
function renderDiag(data){
  const g=$('diagGrid');if(!g||$('diagCard').classList.contains('hidden'))return;
  const row=(k,v,cls)=>`<div class="dk">${k}</div><div class="dv ${cls||''}">${v}</div>`;
  const up=data.uptimeSec||0,d=Math.floor(up/86400),h=Math.floor((up%86400)/3600),m=Math.floor((up%3600)/60);
  let html='';
  html+=row('Serwer',data.storage?'aktywny':'—',data.storage?'ok':'bad');
  html+=row('Czas',data.timeValid?'OK':'—',data.timeValid?'ok':'bad');
  html+=row('Pamięć danych',data.storage?'OK':'błąd',data.storage?'ok':'bad');
  html+=row('Wiek (dni)',data.developmentDay!=null?data.developmentDay:'—');
  html+=row('Ostatnia waga',(data.lastWeightG||0)+' g');
  html+=row('Tryb',data.night?'nocny':'dzienny');
  html+=`<div class="dk">Powiadomienia snu (Telegram)</div><div class="dv"><label class="switch"><input type="checkbox" id="sleepTgChk" ${data.sleepTelegram?'checked':''}><span class="track2"></span></label></div>`;
  html+=row('Kopie danych na serwerze',`<span id="bkInfo">${esc(state.bkInfo||'…')}</span>`);
  g.innerHTML=html;
  const chk=$('sleepTgChk');
  if(chk)chk.addEventListener('change',async()=>{try{await request('/api/setting',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({key:'sleepTelegram',value:chk.checked?'1':'0'})});toast('Zapisano ustawienie')}catch(e){toast(e.message,'err')}});
}

/* 5.11.0: codzienne kopie pliku danych (panel-data/kopie) — ile ich jest i z kiedy ostatnia */
async function loadBackups(){
  try{const b=await request('/api/data-backups');state.bkInfo=b.count?`${b.count} (z ${b.keep}), ostatnia ${dateLabel(b.last)}`:'pierwsza powstanie przy najbliższym zapisie'}
  catch(e){state.bkInfo='—'}
  setText('bkInfo',state.bkInfo);
}

/* ---------- 5.10.0: aktualizacja strony z GitHuba (Diagnostyka) ---------- */
const updFmt=iso=>{if(!iso)return'';const d=new Date(iso.replace(' ','T'));return isNaN(d)?iso:d.toLocaleString('pl-PL',{day:'numeric',month:'numeric',hour:'2-digit',minute:'2-digit'})};
function renderUpdate(d,err){
  const st=$('updState'),ver=$('updVer'),fl=$('updFiles'),note=$('updNote'),run=$('updRun'),undo=$('updUndo');if(!st)return;
  fl.replaceChildren();run.classList.add('hidden');
  if(err||!d){st.className='rm-state bad';st.textContent='błąd';ver.textContent='';note.textContent=err||'Brak odpowiedzi.';undo.classList.add('hidden');return}
  const n=(d.files||[]).length;
  ver.innerHTML=`Na stronie: <b>${esc(d.version)}</b>`+(d.ok?` · GitHub (${esc(d.branch)}): <b>${esc(d.remoteVersion||'?')}</b>`+(d.commit?` <span style="color:var(--muted)">${esc(d.commit)}</span>`:'')+(d.date?`, ${esc(updFmt(d.date))}`:'')+(d.message?`<span class="upd-msg">${esc(d.message)}</span>`:''):'');
  if(!d.ok){st.className='rm-state bad';st.textContent=d.enabled===false?'wyłączona':'błąd';note.textContent=d.message||''}
  else if(!n){st.className='rm-state on';st.textContent='aktualna';note.textContent=`Wszystkie ${d.total-d.skipped} plików zgodne z GitHubem.`}
  else{
    st.className='rm-state warn';st.textContent=`${n} do pobrania`;
    const det=document.createElement('details');det.innerHTML=`<summary>Zmienione pliki (${n})</summary><ul>${d.files.map(f=>`<li>${esc(f.path)}${f.new?' <span class="nw">nowy</span>':''}</li>`).join('')}</ul>`;fl.append(det);
    if(d.notWritable&&d.notWritable.length){note.textContent='Serwer nie pozwala zapisać: '+d.notWritable.join(', ')+'. Te pliki trzeba wgrać ręcznie.'}
    else{note.textContent='';run.classList.remove('hidden');run.textContent=`Aktualizuj teraz (${n})`}
  }
  if(d.last&&!note.textContent)note.textContent=d.last.undo?`Ostatnio cofnięto aktualizację ${updFmt(d.last.at)}.`:`Ostatnia aktualizacja: ${updFmt(d.last.at)} (${d.last.from} → ${d.last.to}).`;
  if(d.undo){undo.classList.remove('hidden');undo.textContent=`Cofnij aktualizację z ${updFmt(d.undo.at)}`}else undo.classList.add('hidden');
}
async function loadUpdate(force){
  const st=$('updState');if(!st)return;st.className='rm-state';st.textContent='sprawdzam…';
  try{renderUpdate(await request('/api/update-check'+(force?'?force=1':''),{timeout:40000}))}catch(e){renderUpdate(null,e.message)}
}
async function updAction(kind){
  const run=kind==='run';
  if(!confirm(run?'Pobrać zmienione pliki z GitHuba i podmienić je na serwerze?\nPrzed podmianą zostanie zrobiona kopia.':'Przywrócić pliki sprzed ostatniej aktualizacji?'))return;
  const btns=[$('updRun'),$('updCheck'),$('updUndo')];btns.forEach(b=>b&&(b.disabled=true));
  const st=$('updState');st.className='rm-state';st.textContent=run?'aktualizuję…':'przywracam…';
  try{
    const r=await request(run?'/api/update-run':'/api/update-undo',{method:'POST',timeout:300000});
    toast(r.message||'Gotowe');
    if((r.updated||r.restored)>0){$('updNote').textContent=r.message+' Strona odświeży się za chwilę.';setTimeout(()=>location.reload(),1800);return}
    loadUpdate(true);
  }catch(e){toast(e.message,'err');$('updNote').textContent=e.message;st.className='rm-state bad';st.textContent='błąd'}
  finally{btns.forEach(b=>b&&(b.disabled=false))}
}
document.addEventListener('click',ev=>{
  const t=ev.target.closest('#updRun,#updUndo,#updCheck');if(!t)return;
  if(t.id==='updCheck')loadUpdate(true);else updAction(t.id==='updRun'?'run':'undo');
});

/* ============================================================================
   Dziennik dnia + wpisy
   ============================================================================ */
/* A4+A5 (5.5.0): usuwanie wpisu. Serwer usuwa wiersz tylko, gdy data, godzina i typ sie zgadzaja
   (inaczej 409 „lista zmieniła się”). Przy karmieniu pytamy, czy usunac tez mleko z tej samej godziny. */
async function deleteEntryFlow(en,list,desc){
  if(!confirm(`Usunąć wpis?\n${desc}`))return false;
  let withMilk=false;
  if(en.type==='KARMIENIE'){
    let all=list;
    if(!all&&en.date){try{all=await entriesFor(en.date)}catch(e){all=[]}}
    const milks=(all||[]).filter(x=>x.time===en.time&&(x.type||'').startsWith('MLEKO')&&(!en.date||!x.date||x.date===en.date));
    if(milks.length)withMilk=confirm(`Usunąć też mleko z tej samej godziny?\n${milks.map(m=>`${m.label||m.type} ${m.ml} ml`).join(', ')}\n\nOK = usuń karmienie i mleko, Anuluj = tylko karmienie`);
  }
  const body={line:String(en.lineIndex),time:en.time||'',type:en.type||''};
  if(en.date)body.date=en.date;
  if(withMilk)body.withMilk='1';
  try{
    await request('/api/delete-entry',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(body)});
    toast(withMilk?'Usunięto karmienie i mleko':'Usunięto wpis');return true;
  }catch(ex){
    toast(ex.message,'err');
    if(/zmieniła się/.test(ex.message)){invalidateEntries();refresh()}
    return false;
  }
}
const DOW=['niedziela','poniedziałek','wtorek','środa','czwartek','piątek','sobota'];
function toMin(t){const p=(t||'').split(':');return p.length<2?null:(+p[0])*60+(+p[1])}

/* ============================================================================
   WSPÓLNA OŚ CZASU (kreska + kropki) — główny sposób pokazywania wpisów.
   Karmienia = duże kropki (feed), butelki = mniejsze (milk), pieluchy/inne osobno,
   sen = pasmo. Pod karmieniem pokazujemy odstęp „po Xh Ymin". onChanged() po usunięciu.
   5.11.0: pasma snu pochodzą z gotowych sesji (loadSleep): noc przez północ jest w obu dniach,
   a przy paśmie widać źródło — kamera albo szacunek (bez podpisu = przyciski).
   ============================================================================ */
function sleepBand(x){
  const band=document.createElement('div');band.className='tl-sleepband'+(x.src==='s'?' est':'');
  const from=hm(new Date(x.s)),to=hm(new Date(x.e)),min=Math.round((x.e-x.s)/60000);
  const src=x.src==='k'?(x.est?'kamera, od 6:00 szacunek':'kamera'):x.src==='s'?'szacunek':'';
  band.innerHTML=`<svg viewBox="0 0 24 24" fill="none"><path d="M20 14A8 8 0 0 1 10 4a7 7 0 1 0 10 10Z" fill="currentColor"/></svg>`+
    (x.open?`Sen od ${from} · w toku`:`Sen ${from}–${to} · ${fmtGap(min)}`)+(x.before?' · od wczoraj':x.after&&!x.open?' · do rana':'')+(src?` <i class="tl-src">${src}</i>`:'');
  return band;
}
function buildTimeline(entries, onChanged, spans){
  const wrap=document.createElement('div');wrap.className='tline';
  spans=(spans||[]).slice();entries=entries||[];
  if(!entries.length&&!spans.length){const em=document.createElement('p');em.className='empty';em.textContent='Brak wpisów';return em}
  // wpisy po godzinie (API sortuje), a między nimi pasma snu w chwili zaśnięcia
  let prevFeed=null;
  const bandsUpTo=m=>{while(spans.length&&spans[0].a<=m)wrap.append(sleepBand(spans.shift().ses))};
  entries.forEach(e=>{
    if(e.type==='SEN_START'||e.type==='SEN_STOP')return;
    {const m=toMin(e.time);if(m!=null)bandsUpTo(m)}
    const [cls,icon]=entryIcon(e.type);
    const row=document.createElement('div');row.className='tl-row '+cls;
    // podtytuł + odstęp
    let sub='';
    if(e.type==='KARMIENIE'){
      const pm=(e.piersLeftMin||0)+(e.piersRightMin||0);
      sub=pm>0?`Pierś · L${e.piersLeftMin||0} / P${e.piersRightMin||0} min`:'Karmienie';
    }else if((e.type||'').startsWith('MLEKO')){
      sub=(e.label||'Butelka')+(e.ml?` · ${e.ml} ml`:'');
    }else if(e.type==='ODCIAGANIE'){sub='Odciąganie'+(e.ml?` · ${e.ml} ml`:'');}
    else if(e.type==='PIELUCHA_MOKRA'){sub='Pielucha mokra';}
    else if(e.type==='PIELUCHA_BRUDNA'){sub='Pielucha brudna';}
    else if(e.type==='WITAMINA_D'){sub='Witamina D';}
    else if(e.type==='WAGA'){sub='Waga'+(e.ml?` · ${e.ml} g`:'');}
    else if(e.type==='KAPIEL'){sub='Kąpiel dziecka';}
    else sub=e.label||e.type;
    // odstęp od poprzedniego karmienia (tylko dla karmień)
    let gapHtml='';
    if(e.type==='KARMIENIE'){const m=toMin(e.time);if(prevFeed!=null&&m!=null&&m>prevFeed)gapHtml=`<span class="tl-gap">po ${fmtGap(m-prevFeed)}</span>`;if(m!=null)prevFeed=m}
    const title=e.type==='KARMIENIE'?'Karmienie':((e.type||'').startsWith('MLEKO')?(e.label||'Butelka'):(e.type==='ODCIAGANIE'?'Odciąganie':(e.type==='PIELUCHA_MOKRA'?'Pielucha':(e.type==='PIELUCHA_BRUDNA'?'Pielucha':(e.type==='WITAMINA_D'?'Witamina D':(e.type==='WAGA'?'Waga':(e.type==='KAPIEL'?'Kąpiel':(e.label||e.type))))))));
    const editBtn=(e.type==='KARMIENIE')
      ? `<button class="tl-edit" title="Edytuj karmienie"><svg viewBox="0 0 24 24" fill="none"><path d="M4 20h4l10-10-4-4L4 16v4Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M13.5 6.5l4 4" stroke="currentColor" stroke-width="1.8"/></svg></button>`
      : '';
    row.innerHTML=
      `<span class="tl-time">${esc(e.time)}</span>`+
      `<span class="tl-rail"><span class="tl-node"></span></span>`+
      `<div class="tl-card"><span class="tl-ic ${cls}"><svg viewBox="0 0 24 24" fill="none">${icon}</svg></span>`+
        `<div class="tl-main"><div class="tl-t">${esc(title)}</div><div class="tl-s">${esc(sub)}</div></div>`+
        gapHtml+
        editBtn+
        `<button class="tl-del" title="Usuń wpis"><svg viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>`+
      `</div>`;
    if(e.type==='KARMIENIE'){
      const editEl=row.querySelector('.tl-edit');
      if(editEl)editEl.addEventListener('click',ev=>{
        ev.stopPropagation();
        // znajdz WSZYSTKIE sparowane wiersze mleka o TYM SAMYM czasie (matki+modyfikowane
        // = mleko mieszane, lub stary jednowierszowy MLEKO_MIESZANE)
        const milks=(entries||[]).filter(x=>x.time===e.time&&(x.type||'').startsWith('MLEKO'));
        openEditFeeding(e,milks);
      });
    }
    row.querySelector('.tl-del').addEventListener('click',async ev=>{
      ev.stopPropagation();
      if(await deleteEntryFlow(e,entries,`${title}, ${e.time}`)){invalidateEntries();await refresh();if(onChanged)onChanged()}
    });
    wrap.append(row);
  });
  bandsUpTo(1441);
  return wrap;
}

/* Graficzny widok dnia: nagłówek + bento podsumowanie + łuk doby + oś czasu 24h + wpisy. */
async function openDay(date,label){
  state.activeDay=date;state.detailLabel=label;
  const dd=$('diaryDetail');if(dd){dd.classList.remove('hidden');dd.scrollIntoView({behavior:'smooth',block:'start'})}
  const list=$('detailList');list.replaceChildren();
  const sk=document.createElement('div');sk.className='skeleton';sk.style.height='120px';list.append(sk);
  const ok=latest('day');
  let entries=[],ses=[];
  try{[entries,ses]=await Promise.all([entriesFor(date),loadSleep()])}
  catch(e){if(ok())setText('detailList',e.message);return}
  if(!ok())return;
  list.replaceChildren();

  // agregacja dnia
  let feeds=0,milkMl=0,mother=0,modif=0,wet=0,dirty=0,pump=0,vit=false,baths=0;
  const spans=sleepSpansForDate(ses,date),per=sleepPerDay(ses)[date]||{day:0,night:0,naps:0};
  entries.forEach(e=>{
    if(e.type==='KARMIENIE')feeds++;
    else if((e.type||'').startsWith('MLEKO')){milkMl+=e.ml||0;if(e.type==='MLEKO_MATKI')mother+=e.ml||0;else if(e.type==='MLEKO_MODYFIKOWANE')modif+=e.ml||0}
    else if(e.type==='PIELUCHA_MOKRA')wet++;
    else if(e.type==='PIELUCHA_BRUDNA')dirty++;
    else if(e.type==='ODCIAGANIE')pump+=e.ml||0;
    else if(e.type==='WITAMINA_D')vit=true;
    else if(e.type==='KAPIEL')baths++;
  });
  const p=(date||'').split('-');const dObj=new Date(+p[0],(+p[1]||1)-1,+p[2]||1);
  const dowName=Number.isNaN(dObj.getTime())?'':DOW[dObj.getDay()];

  // nagłówek dnia
  const hero=document.createElement('div');hero.className='day-hero';
  hero.innerHTML=`<div class="dd">${label&&label.split(' - ')[0]?label.split(' - ')[0]:dateLabel(date)}</div><div class="dw">${dowName} · ${dateLabel(date)}</div>`;
  list.append(hero);

  // bento podsumowanie
  const bento=document.createElement('div');bento.className='day-bento';
  const cell=(cls,v,k)=>`<div class="db-cell ${cls}"><div class="cv">${v}</div><div class="ck">${k}</div></div>`;
  bento.innerHTML=
    cell('feed',feeds,'karmień')+
    cell('milk',milkMl,'ml mleka')+
    cell('diaper',(wet+dirty),'pieluchy')+
    cell('sleep',per.naps,'drzemki')+
    (baths?cell('bath',baths,'kąpiel'):'');
  list.append(bento);

  // łuk doby (pasma snu + znaczniki)
  const arc=document.createElement('div');arc.className='day-arc';
  drawSleepSpans(arc,spans,'db-sleep');
  entries.forEach(e=>{const mins=toMin(e.time);if(mins==null)return;let cls=e.type==='KARMIENIE'?'feed':(e.type||'').startsWith('MLEKO')?'milk':(e.type==='PIELUCHA_MOKRA'||e.type==='PIELUCHA_BRUDNA')?'diaper':null;if(!cls)return;const m=document.createElement('div');m.className='db-mark '+cls;m.style.left=(mins/1440*100)+'%';arc.append(m)});
  list.append(arc);

  // OŚ CZASU — kreska + kropki (główny widok wpisów)
  const tlTitle=document.createElement('div');tlTitle.className='tl-title';tlTitle.textContent='Oś czasu dnia';list.append(tlTitle);
  list.append(buildTimeline(entries,()=>openDay(state.activeDay,state.detailLabel),spans));
}

/* ---------- Podsumowanie (2 dni + starsze) ---------- */
async function renderSummary(){
  const root=$('summaryList'),ok=latest('summary');root.replaceChildren();
  const sk=document.createElement('div');sk.className='skeleton';sk.style.height='80px';root.append(sk);
  const cal=state.data&&state.data.calendar?state.data.calendar:[];
  const days=[cal[0],cal[1]].filter(Boolean);
  const older=[];for(let k=2;k<2+(state.summaryExtra||0);k++)older.push(isoDaysAgo(k));
  let lists,ses,oldLists;
  try{const all=await Promise.all([entriesForDates(days.map(d=>d.date).concat(older)),loadSleep()]);ses=all[1];lists=all[0].slice(0,days.length).map(es=>({entries:es}));oldLists=all[0].slice(days.length)}
  catch(e){if(ok()){root.replaceChildren();setText('summaryList',e.message)}return}
  if(!ok())return;
  root.replaceChildren();
  const dayStatLine=es=>{let f=0,ml=0;es.forEach(e=>{if(e.type==='KARMIENIE')f++;else if((e.type||'').startsWith('MLEKO'))ml+=e.ml||0});return `${f} karmień · ${ml} ml`};
  days.forEach((d,i)=>{
    const es=(lists[i]&&lists[i].entries)||[];
    const block=document.createElement('div');block.className='day-block';
    const h=document.createElement('div');h.className='dbh';
    h.innerHTML=`<span class="t">${(i===0?'Dzisiaj':'Wczoraj')} · ${dateLabel(d.date).slice(0,5)}</span><span class="s">${dayStatLine(es)}</span>`;
    block.append(h);
    block.append(buildTimeline(es,()=>renderSummary(),sleepSpansForDate(ses,d.date)));
    root.append(block);
  });
  older.forEach((ds,i)=>{
    const es=oldLists[i]||[];
    const block=document.createElement('div');block.className='day-block';
    const h=document.createElement('div');h.className='dbh';
    h.innerHTML=`<span class="t">${dateLabel(ds).slice(0,5)}</span><span class="s">${dayStatLine(es)}</span>`;
    block.append(h);block.append(buildTimeline(es,()=>renderSummary(),sleepSpansForDate(ses,ds)));root.append(block);
  });
  const more=document.createElement('button');more.className='btn ghost';more.textContent='＋ Wczytaj starsze dni';more.style.marginTop='4px';
  more.addEventListener('click',()=>{state.summaryExtra=(state.summaryExtra||0)+7;renderSummary()});root.append(more);
}

/* ============================================================================
   Wykresy — 5 dni (mleko/karmienia), odstępy, rytm
   ============================================================================ */
function renderChart(cal){
  const MAX=Math.max(...cal.map(d=>d.milkMl),1);
  const host=$('milkChart');host.replaceChildren();
  cal.slice().reverse().forEach(d=>{
    const col=document.createElement('div');col.className='bar-col';
    const v=document.createElement('div');v.className='v';v.textContent=d.milkMl||'0';
    const stack=document.createElement('div');stack.className='bstack';stack.style.height=((d.milkMl/MAX)*150+4)+'px';
    if(d.motherMilkMl>0){const s=document.createElement('div');s.className='bseg mother';s.style.height=(d.motherMilkMl/Math.max(d.milkMl,1)*100)+'%';s.title=d.motherMilkMl+' ml matki';stack.append(s)}
    if((d.mixedMilkMl||0)>0){const s=document.createElement('div');s.className='bseg mixed';s.style.height=(d.mixedMilkMl/Math.max(d.milkMl,1)*100)+'%';s.title=d.mixedMilkMl+' ml mieszane';stack.append(s)}
    if(d.modifiedMilkMl>0){const s=document.createElement('div');s.className='bseg modified';s.style.height=(d.modifiedMilkMl/Math.max(d.milkMl,1)*100)+'%';s.title=d.modifiedMilkMl+' ml modyf.';stack.append(s)}
    const lab=document.createElement('div');lab.className='lab';lab.textContent=(d.label||'').split(' - ').pop().slice(0,5);
    const feeds=document.createElement('div');feeds.className='feeds';feeds.textContent='● '+d.feedingCount;
    col.append(v,stack,feeds,lab);host.append(col);
  });
  const anyMixed=cal.some(d=>(d.mixedMilkMl||0)>0);
  let html='<table class="dtable"><tr><th>Dzień</th><th>Karm.</th><th>Matki</th><th>Mod.</th>'+(anyMixed?'<th>Miesz.</th>':'')+'<th>Suma</th></tr>';
  cal.forEach(d=>{const label=(d.label||'').split(' - ')[0];html+=`<tr><td>${label}</td><td>${d.feedingCount}</td><td>${d.motherMilkMl} ml</td><td>${d.modifiedMilkMl} ml</td>`+(anyMixed?`<td>${d.mixedMilkMl||0} ml</td>`:'')+`<td class="ok">${d.milkMl||0} ml</td></tr>`});
  html+='</table>';$('extraTable').innerHTML=html;
  // --- Kąpiele: mini kalendarz (zamiast słupków z 5 dni) ---
  const extraEl=$('extraTable');
  const bathBox=document.createElement('div');bathBox.style.marginTop='14px';
  bathBox.append(bcalElem('div','bath5-title','Kąpiele'));
  bathBox.firstChild.style.cssText='font-size:.72rem;font-weight:800;letter-spacing:.05em;color:var(--muted);text-transform:uppercase;margin-bottom:8px';
  const bathHost=document.createElement('div');bathBox.append(bathHost);extraEl.append(bathBox);
  renderBathCalendar(bathHost);
}
/* Odstępy karmień dziś — renderowane w widoku "Wykresy". */
async function renderGaps(){
  const gapHost=$('gapChart'),ok=latest('gaps');if(!gapHost)return;
  let today=[];try{today=await entriesFor(isoDaysAgo(0))}catch(e){}
  if(!ok())return;gapHost.replaceChildren();
  const feeds=today.filter(e=>e.type==='KARMIENIE').map(e=>e.time).filter(Boolean).sort();
  if(feeds.length<2){const p=document.createElement('p');p.className='empty';p.textContent=feeds.length?'Tylko jedno karmienie dziś.':'Brak karmień dziś.';gapHost.append(p);setText('gapSummary','');return}
  let gaps=[],maxGap=0;for(let i=1;i<feeds.length;i++){const g=toMin(feeds[i])-toMin(feeds[i-1]);gaps.push({from:feeds[i-1],to:feeds[i],min:g});if(g>maxGap)maxGap=g}
  const avg=Math.round(gaps.reduce((a,b)=>a+b.min,0)/gaps.length);
  setText('gapSummary',`Karmień: ${feeds.length} · średni odstęp ${fmtGap(avg)}`);
  gaps.forEach(g=>{const row=document.createElement('div');row.className='gap-row';row.innerHTML=`<div class="gap-time">${g.from} → ${g.to}</div><div class="gap-track"><div class="gap-fill" style="width:${maxGap?Math.max(6,g.min/maxGap*100):6}%"></div></div><div class="gap-val">${fmtGap(g.min)}</div>`;gapHost.append(row)});
}

/* Rytm — 3 dni: wizualne porównanie + szczegółowa oś każdego dnia. */
async function renderAnalysis(){
  const ok=latest('rhythm'),rh=$('rhythm3');if(rh)rh.replaceChildren();
  const cmp=$('rhythmCompare');if(cmp)cmp.replaceChildren();
  const cal=(state.data&&state.data.calendar)||[];const days=cal.slice(0,3);
  if(!days.length){if(rh){const p=document.createElement('p');p.className='empty';p.textContent='Brak danych.';rh.append(p)}return}
  let lists=[];try{lists=await entriesForDates(days.map(d=>d.date))}catch(e){lists=days.map(()=>[])}
  if(!ok())return;

  // Metryki per dzień
  const dayLabels=['Dziś','Wczoraj','2 dni temu'];
  const stats=days.map((d,i)=>{
    const es=lists[i]||[];
    const feedTimes=es.filter(e=>e.type==='KARMIENIE').map(e=>toMin(e.time)).filter(v=>v!=null).sort((a,b)=>a-b);
    const gaps=[];for(let j=1;j<feedTimes.length;j++)gaps.push(feedTimes[j]-feedTimes[j-1]);
    const avgGap=gaps.length?Math.round(gaps.reduce((a,b)=>a+b,0)/gaps.length):0;
    let ml=0;es.forEach(e=>{if((e.type||'').startsWith('MLEKO'))ml+=e.ml||0});
    const diapers=es.filter(e=>e.type==='PIELUCHA_MOKRA'||e.type==='PIELUCHA_BRUDNA').length;
    return {label:dayLabels[i]||dateLabel(d.date).slice(0,5),date:d.date,feeds:feedTimes.length,ml,diapers,avgGap,feedTimes};
  });

  // --- WIZUALNE PORÓWNANIE (słupki obok siebie dla 4 metryk) ---
  if(cmp){
    const metrics=[
      {key:'feeds',name:'Karmienia',unit:'',cls:'feed'},
      {key:'ml',name:'Mleko',unit:' ml',cls:'milk'},
      {key:'diapers',name:'Pieluchy',unit:'',cls:'diaper'},
      {key:'avgGap',name:'Śr. przerwa',unit:'',fmt:fmtGap,cls:'acc'},
    ];
    let h='<div class="cmp-grid">';
    metrics.forEach(m=>{
      const vals=stats.map(s=>s[m.key]||0);const max=Math.max(1,...vals);
      h+=`<div class="cmp-card"><div class="cmp-name">${m.name}</div><div class="cmp-bars">`;
      stats.forEach((s,i)=>{
        const v=s[m.key]||0;const pct=Math.round(v/max*100);
        const disp=m.fmt?m.fmt(v):(v+m.unit);
        h+=`<div class="cmp-col"><div class="cmp-track"><div class="cmp-fill ${m.cls}" style="height:${Math.max(4,pct)}%"></div></div><div class="cmp-v">${disp}</div><div class="cmp-d">${s.label.replace('2 dni temu','2 dni')}</div></div>`;
      });
      h+='</div></div>';
    });
    h+='</div>';
    // trend: dziś vs wczoraj
    if(stats.length>=2){
      const d0=stats[0],d1=stats[1];
      const arrows={up:'<svg viewBox="0 0 24 24" fill="none"><path d="M12 5v14M6 11l6-6 6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>',down:'<svg viewBox="0 0 24 24" fill="none"><path d="M12 19V5M6 13l6 6 6-6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>',flat:'<svg viewBox="0 0 24 24" fill="none"><path d="M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>'};
      const trend=(a,b,unit,fmt)=>{const diff=a-b;const cls=diff>0?'up':diff<0?'down':'flat';const val=fmt?fmt(Math.abs(diff)):(Math.abs(diff)+unit);return `<span class="trend ${cls}">${arrows[cls]}${diff===0?'bez zmian':val}</span>`};
      h+=`<div class="cmp-trend"><div class="ct-row"><span>Karmienia vs wczoraj</span>${trend(d0.feeds,d1.feeds,'')}</div>`+
         `<div class="ct-row"><span>Mleko vs wczoraj</span>${trend(d0.ml,d1.ml,' ml')}</div>`+
         `<div class="ct-row"><span>Pieluchy vs wczoraj</span>${trend(d0.diapers,d1.diapers,'')}</div></div>`;
    }
    cmp.innerHTML=h;
  }

  // --- SZCZEGÓŁOWA OŚ KAŻDEGO DNIA ---
  if(!rh)return;
  days.forEach((d,i)=>{
    const all=(lists[i]||[]).map(e=>{const f=e.type==='KARMIENIE',mk=(e.type||'').startsWith('MLEKO');if(!f&&!mk)return null;const p=e.time.split(':');return{mins:(+p[0])*60+(+p[1]),milk:mk,time:e.time,label:e.label||e.type,ml:e.ml||0}}).filter(Boolean).sort((a,b)=>a.mins-b.mins);
    const feeds=all.filter(f=>!f.milk);const gaps=[];for(let j=1;j<feeds.length;j++)gaps.push(feeds[j].mins-feeds[j-1].mins);
    const avg=gaps.length?Math.round(gaps.reduce((a,b)=>a+b,0)/gaps.length):0;
    const wrap=document.createElement('div');wrap.className='rday';
    wrap.innerHTML=`<div class="rh"><span class="rn">${dayLabels[i]||''} · ${dateLabel(d.date).slice(0,5)}</span><span class="rs"><b>${feeds.length}</b> karmień${gaps.length?` · śr. ${fmtGap(avg)}`:''}</span></div>`;
    if(!all.length){const em=document.createElement('div');em.className='empty';em.textContent='Brak karmień';wrap.append(em);rh.append(wrap);return}
    let prev=null;
    all.forEach(f=>{const it=document.createElement('div');it.className='ritem'+(f.milk?' milk':'');
      const sub=f.milk?'butelka':(prev!=null?'po '+fmtGap(f.mins-prev):'pierwsze');if(!f.milk)prev=f.mins;
      it.innerHTML=`<div class="rt">${esc(f.time)}</div><div class="rn2"></div><div class="ri"><div class="t">${f.milk?esc(f.label+(f.ml?` · ${f.ml} ml`:'')):'Karmienie'}</div><div class="s">${sub}</div></div>`;
      wrap.append(it)});
    rh.append(wrap);
  });
}


/* ============================================================================
   SEN — od 5.11.0 gotowe sesje z serwera (/api/sleep-sessions, Domain::sleepSessions):
   noce z kamery przed przyciskami, przyciski przed szacunkiem z karmień. Te same liczby co status,
   raporty i mail. sleepSessions() niżej to zapas dla starszego silnika bez tego adresu: Wpisy sortujemy po czasie (CSV może mieć je poza
   kolejnością), STOP bez START ignorujemy, powtórzony START zastępuje poprzedni,
   a sesje dłuższe niż 14 h (zapomniany STOP) odrzucamy — dzięki temu doba nigdy
   nie ma więcej niż 24 h snu. Sesja nocna przechodzi przez północ i jest dzielona
   między dwie doby (część przed północą + część po).
   ============================================================================ */
const SLEEP_MAX_MIN=14*60;
const csvTs=(d,t)=>{const a=(d||'').split('-'),b=(t||'').split(':');if(a.length<3||b.length<2)return null;const v=new Date(+a[0],+a[1]-1,+a[2],+b[0],+b[1]).getTime();return Number.isNaN(v)?null:v};
const isoLocal=d=>`${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`;
function sleepSessions(rows,nowMs){
  const ev=[];
  (rows||[]).forEach((r,i)=>{if(r.type!=='SEN_START'&&r.type!=='SEN_STOP')return;const t=csvTs(r.date,r.time);if(t!=null)ev.push({t,type:r.type,i})});
  ev.sort((a,b)=>a.t-b.t||a.i-b.i);
  const out=[];let open=null;
  ev.forEach(e=>{
    if(e.type==='SEN_START'){open=e.t;return}
    if(open==null)return;
    const m=(e.t-open)/60000;
    if(m>=1&&m<=SLEEP_MAX_MIN)out.push({s:open,e:e.t});
    open=null;
  });
  if(open!=null&&nowMs!=null){const m=(nowMs-open)/60000;if(m>=1&&m<=SLEEP_MAX_MIN)out.push({s:open,e:nowMs,open:true})}
  return out;
}
let _sleepCache=null;   // {t, ses}
async function loadSleep(){
  if(_sleepCache&&Date.now()-_sleepCache.t<60000)return _sleepCache.p;
  const p=(async()=>{
    try{const r=await request('/api/sleep-sessions?days=400');
      if(r&&Array.isArray(r.sessions))return r.sessions.map(x=>({s:x[0]*1000,e:x[4]?Date.now():x[1]*1000,src:x[2],est:x[3]||0,open:!!x[4]}))}catch(e){}
    return sleepSessions(await loadCsvRows(),Date.now());
  })();
  _sleepCache={t:Date.now(),p};
  return p;
}
/* Minuty snu per doba kalendarzowa: {iso:{day,night,naps}} (dzień = 7–21, noc = 21–7). Noc z kamery to nie drzemka. */
function sleepPerDay(sessions){
  const ms={};
  sessions.forEach(x=>{
    let cur=x.s;
    while(cur<x.e){
      const d=new Date(cur);
      const next=new Date(d.getFullYear(),d.getMonth(),d.getDate(),d.getHours()+1,0,0,0).getTime();
      const end=Math.min(next,x.e),k=isoLocal(d),h=d.getHours();
      const o=ms[k]||(ms[k]={day:0,night:0,naps:0});
      if(h>=21||h<7)o.night+=end-cur;else o.day+=end-cur;
      cur=end;
    }
    const sh=new Date(x.s).getHours();
    if(!(sh>=21||sh<7)&&x.src!=='k'){const k=isoLocal(new Date(x.s));const o=ms[k]||(ms[k]={day:0,night:0,naps:0});o.naps++}
  });
  const out={};
  Object.keys(ms).forEach(k=>{out[k]={day:Math.round(ms[k].day/60000),night:Math.round(ms[k].night/60000),naps:ms[k].naps}});
  return out;
}
/* Fragmenty sesji przycięte do jednej doby: [{a,b,open,src,ses}] w minutach od północy; ses = cała sesja (do podpisu). */
function sleepSpansForDate(sessions,date){
  const p=(date||'').split('-');if(p.length<3)return [];
  const d0=new Date(+p[0],+p[1]-1,+p[2]).getTime(),d1=new Date(+p[0],+p[1]-1,+p[2]+1).getTime(),out=[];
  const put=(x,s,e,src)=>{const a=Math.round((Math.max(s,d0)-d0)/60000),b=Math.min(1440,Math.round((Math.min(e,d1)-d0)/60000));if(b>a)out.push({a,b,open:!!x.open,src,ses:Object.assign({},x,{before:x.s<d0,after:x.e>d1})})};
  sessions.filter(x=>x.e>d0&&x.s<d1).forEach(x=>put(x,x.s,x.e,x.src));
  return out;
}
/* SEN NOCNY wg karmień: dla każdej nocy najdłuższy odstęp między karmieniami, który zaczyna się
   ostatnim karmieniem wieczornym (17:00–19:59) i kończy pierwszym karmieniem w nocy/nad ranem
   (po północy, do 09:00). Piersi + butelka w odstępie ≤ 25 min liczymy jako jedno karmienie. */
const NIGHT_FEED_START_H=[17,20],NIGHT_FEED_END_MAX_H=9,NIGHT_MERGE_MIN=25;
/* Dziecko po początku karmienia jeszcze je, więc sen liczymy od początku karmienia + 90 min, a kończymy 10 min przed początkiem następnego karmienia. */
const NIGHT_SLEEP_LAG_MIN=90,NIGHT_WAKE_LEAD_MIN=10;
function nightSleepSeries(rows,lastNights){
  const ts=(rows||[]).filter(r=>r.type==='KARMIENIE'||(r.type||'').startsWith('MLEKO')).map(r=>csvTs(r.date,r.time)).filter(t=>t!=null).sort((a,b)=>a-b);
  const feeds=[];
  ts.forEach(t=>{const L=feeds[feeds.length-1];if(L&&t-L.last<=NIGHT_MERGE_MIN*60000)L.last=t;else feeds.push({first:t,last:t})});
  const byNight={};
  for(let i=0;i<feeds.length-1;i++){
    const a=feeds[i],b=feeds[i+1],da=new Date(a.first),h=da.getHours();
    if(h<NIGHT_FEED_START_H[0]||h>=NIGHT_FEED_START_H[1])continue;
    const mid=new Date(da.getFullYear(),da.getMonth(),da.getDate()+1,0,0,0).getTime();
    const lim=new Date(da.getFullYear(),da.getMonth(),da.getDate()+1,NIGHT_FEED_END_MAX_H,0,0).getTime();
    if(b.first<mid||b.first>lim)continue;
    const from=a.first+NIGHT_SLEEP_LAG_MIN*60000,to=b.first-NIGHT_WAKE_LEAD_MIN*60000,min=Math.round((to-from)/60000),k=isoLocal(da);
    if(min<=0)continue;
    if(!byNight[k]||min>byNight[k].min)byNight[k]={date:k,min,from:new Date(from),to:new Date(to)};
  }
  const res=[];const now=new Date();
  for(let n=lastNights;n>=1;n--){const d=new Date(now.getFullYear(),now.getMonth(),now.getDate()-n);const k=isoLocal(d);res.push(byNight[k]||{date:k,min:null})}
  // noc zaczęta dziś wieczorem — tylko jeśli już się zakończyła
  const kt=isoLocal(now);if(byNight[kt])res.push(byNight[kt]);
  return res;
}
const hm=d=>`${pad(d.getHours())}:${pad(d.getMinutes())}`;
const fmtHM=m=>{const h=Math.floor(m/60),mm=m%60;return h?`${h} h ${pad(mm)} min`:`${mm} min`};
async function renderNightSleep(){
  const host=$('nightSleepChart'),ok=latest('nights');if(!host)return;
  const note=$('nightSleepNote');
  const rows=await loadCsvRows();
  if(!ok())return;host.replaceChildren();if(note)note.replaceChildren();
  const ser=nightSleepSeries(rows,14);
  const vals=ser.filter(x=>x.min!=null);
  if(!vals.length){host.append(bcalElem('p','empty','Za mało danych: potrzebne ostatnie karmienie między 17 a 20 i pierwsze karmienie po północy.'));return}
  const maxH=Math.max(8,Math.ceil(Math.max(...vals.map(x=>x.min))/60)+1),W=440,H=250,padL=30,padR=8,padT=16,padB=34,pw=W-padL-padR,ph=H-padT-padB;
  const n=ser.length,slot=pw/n,bw=Math.min(24,slot*.64),y=h=>padT+ph-h/maxH*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg',role:'img','aria-label':'Długość snu nocnego liczona między karmieniami'});
  for(let g=0;g<=maxH;g+=2){const yy=y(g);svg.append(svgEl('line',{class:g===0?'wg-zero':'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:padL-5,y:yy+3,'text-anchor':'end'});t.textContent=g+'h';svg.append(t)}
  const avg=vals.reduce((a,x)=>a+x.min,0)/vals.length;
  ser.forEach((x,i)=>{
    const cx=padL+slot*(i+.5),d=x.date.split('-');
    if(x.min==null){const t=svgEl('text',{class:'wg-none',x:cx,y:y(0)-5,'text-anchor':'middle'});t.textContent='–';svg.append(t)}
    else{
      const hh=x.min/60,top=y(hh),bar=svgEl('rect',{class:'wg-bar ns-bar',x:cx-bw/2,y:top,width:bw,height:y(0)-top,rx:Math.min(7,bw/2.4)});
      const ti=svgEl('title',{});ti.textContent=`noc z ${d[2]}.${d[1]}: ${fmtHM(x.min)} (${hm(x.from)} → ${hm(x.to)})`;bar.append(ti);svg.append(bar);
      const lt=svgEl('text',{class:'wg-val',x:cx,y:top-5,'text-anchor':'middle'});lt.textContent=(hh).toFixed(1).replace('.',',');svg.append(lt);
    }
    const xl=svgEl('text',{class:'axis-txt',x:cx,y:H-16,'text-anchor':'middle'});xl.textContent=`${d[2]}.${d[1]}`;svg.append(xl);
  });
  svg.append(svgEl('line',{x1:padL,x2:W-padR,y1:y(avg/60),y2:y(avg/60),stroke:'var(--sleep)','stroke-width':'1.6','stroke-dasharray':'5 4'}));
  const cap=svgEl('text',{class:'axis-txt',x:padL,y:H-3});cap.textContent='noc rozpoczęta w dniu';svg.append(cap);
  host.append(svg);
  const best=vals.reduce((a,x)=>x.min>a.min?x:a,vals[0]),last=vals[vals.length-1];
  const tile=(k,v,sub)=>{const d=bcalElem('div','wg-stat');d.append(bcalElem('div','wg-k',k),bcalElem('div','wg-v',v),bcalElem('div','wg-s',sub));return d};
  const grid=bcalElem('div','wg-stats');
  grid.append(tile('Średnia noc',fmtHM(Math.round(avg)),`z ${vals.length} nocy`),tile('Najdłuższa',fmtHM(best.min),`${hm(best.from)} → ${hm(best.to)}`),tile('Ostatnia',fmtHM(last.min),`${hm(last.from)} → ${hm(last.to)}`));
  if(note)note.append(grid,bcalElem('p','chart-note wg-foot','Sen nocny liczony jako najdłuższy odstęp między karmieniem wieczornym (początek 17:00–19:59) a pierwszym karmieniem w nocy lub nad ranem. Początek snu to 90 min po rozpoczęciu karmienia, koniec to 10 min przed następnym karmieniem. Pierś i butelka w odstępie do 25 min to jedno karmienie.'));
}

/* ============================================================================
   HISTORIA — agregacja z /export.csv (tydzień / miesiąc / rok)
   ============================================================================ */
let _csvCache=null; // {t, p: obietnica [{date,time,type,ml,l,p}]}
async function loadCsvRows(){
  if(_csvCache&&(Date.now()-_csvCache.t)<60000)return _csvCache.p;
  const p=fetchCsvRows();_csvCache={t:Date.now(),p};
  p.then(r=>{if(!r.length)_csvCache=null});
  return p;
}
async function fetchCsvRows(){
  let text='';
  try{const r=await fetch('/export.csv');if(!r.ok)return [];text=await r.text()}catch(e){return []}
  const rows=[];
  text.split(/\r?\n/).forEach((line,idx)=>{
    if(!line.trim())return;
    const c=line.split(',');
    if(idx===0&&/data/i.test(c[0]))return; // nagłówek
    const [date,time,type,ml,l,p]=c;
    if(!date||!type)return;
    rows.push({date:(date||'').trim(),time:(time||'').trim(),type:(type||'').trim(),ml:parseInt(ml,10)||0,l:parseInt(l,10)||0,p:parseInt(p,10)||0});
  });
  return rows;
}
/* Agreguje wiersze CSV do mapy per-dzień z metrykami. */
function aggregateByDay(rows,ses){
  const days={};
  const get=d=>days[d]||(days[d]={feeds:0,milkMl:0,motherMl:0,modMl:0,mixMl:0,wet:0,dirty:0,pump:0,vitD:0,sleepMin:0,weightG:0,baths:0,_sleepStart:null});
  rows.forEach(r=>{
    const d=get(r.date);
    switch(r.type){
      case 'KARMIENIE':d.feeds++;break;
      case 'MLEKO_MATKI':d.milkMl+=r.ml;d.motherMl+=r.ml;break;
      case 'MLEKO_MODYFIKOWANE':d.milkMl+=r.ml;d.modMl+=r.ml;break;
      case 'MLEKO_MIESZANE':d.milkMl+=r.ml;d.mixMl+=r.ml;break;
      case 'MLEKO':d.milkMl+=r.ml;d.modMl+=r.ml;break;
      case 'PIELUCHA_MOKRA':d.wet++;break;
      case 'PIELUCHA_BRUDNA':d.dirty++;break;
      case 'ODCIAGANIE':d.pump+=r.ml;break;
      case 'WITAMINA_D':d.vitD++;break;
      case 'WAGA':if(r.time>=(d._wt||'')){d._wt=r.time;d.weightG=r.ml}break;
      case 'KAPIEL':d.baths++;break;
    }
  });
  const spd=sleepPerDay(ses);
  Object.keys(spd).forEach(k=>{get(k).sleepMin=spd[k].day+spd[k].night});
  return days;
}
const MONTHS_PL=['sty','lut','mar','kwi','maj','cze','lip','sie','wrz','paź','lis','gru'];

async function renderHistory(period){
  const host=$('historyBody'),ok=latest('history');if(!host)return;
  host.replaceChildren();
  const sk=document.createElement('div');sk.className='skeleton';sk.style.height='160px';host.append(sk);
  const [rows,ses]=await Promise.all([loadCsvRows(),loadSleep()]);
  if(!ok())return;
  const byDay=aggregateByDay(rows,ses);
  const allDates=Object.keys(byDay).sort();
  host.replaceChildren();
  if(!allDates.length){const p=document.createElement('p');p.className='empty';p.textContent='Brak danych w historii.';host.append(p);return}

  // Zbuduj kubełki wg okresu
  let buckets;
  if(period==='week'){
    buckets=[];for(let i=6;i>=0;i--){const d=isoDaysAgo(i);buckets.push({sub:d.split('-')[2],dates:[d]})}
  }else if(period==='month'){
    buckets=[];for(let w=4;w>=0;w--){const ds=[];for(let k=6;k>=0;k--)ds.push(isoDaysAgo(w*7+k));buckets.push({sub:(w===0?'ten':'−'+w),dates:ds})}
  }else{
    buckets=[];const now=new Date();
    for(let m=11;m>=0;m--){const dt=new Date(now.getFullYear(),now.getMonth()-m,1);const y=dt.getFullYear(),mo=dt.getMonth();const ds=[];const daysInMonth=new Date(y,mo+1,0).getDate();for(let day=1;day<=daysInMonth;day++)ds.push(`${y}-${pad(mo+1)}-${pad(day)}`);buckets.push({sub:MONTHS_PL[mo],dates:ds})}
  }

  // Agreguj metryki w każdym kubełku
  const B=buckets.map(b=>{
    let feeds=0,milkMl=0,motherMl=0,modMl=0,mixMl=0,wet=0,dirty=0,pump=0,vitD=0,sleepMin=0,baths=0,activeDays=0,lastWeight=0;
    b.dates.forEach(d=>{const x=byDay[d];if(!x)return;if(x.feeds||x.milkMl||x.wet||x.dirty)activeDays++;feeds+=x.feeds;milkMl+=x.milkMl;motherMl+=x.motherMl;modMl+=x.modMl;mixMl+=(x.mixMl||0);wet+=x.wet;dirty+=x.dirty;pump+=x.pump;vitD+=x.vitD;sleepMin+=x.sleepMin;baths+=(x.baths||0);if(x.weightG)lastWeight=x.weightG});
    return {sub:b.sub,feeds,milkMl,motherMl,modMl,mixMl,wet,dirty,pump,vitD,sleepMin,baths,activeDays,lastWeight};
  });

  // Sumy zbiorcze okresu
  const tot=B.reduce((a,b)=>({feeds:a.feeds+b.feeds,milkMl:a.milkMl+b.milkMl,motherMl:a.motherMl+b.motherMl,modMl:a.modMl+b.modMl,mixMl:a.mixMl+b.mixMl,wet:a.wet+b.wet,dirty:a.dirty+b.dirty,pump:a.pump+b.pump,vitD:a.vitD+b.vitD,sleepMin:a.sleepMin+b.sleepMin,baths:a.baths+b.baths,activeDays:a.activeDays+b.activeDays}),{feeds:0,milkMl:0,motherMl:0,modMl:0,mixMl:0,wet:0,dirty:0,pump:0,vitD:0,sleepMin:0,baths:0,activeDays:0});
  const dd=Math.max(1,tot.activeDays);

  // --- KAFELKI ZBIORCZE ---
  const kpi=document.createElement('div');kpi.className='hist-kpi';
  const kcell=(v,k,cls)=>`<div class="hk ${cls}"><div class="hk-v">${v}</div><div class="hk-k">${k}</div></div>`;
  kpi.innerHTML=
    kcell(tot.feeds,'karmień','feed')+
    kcell(tot.milkMl+' ml','mleka','milk')+
    kcell(tot.wet+tot.dirty,'pieluch','diaper')+
    kcell(fmtDurShort(tot.sleepMin),'snu','sleep')+
    kcell(tot.baths,'kąpieli','bath');
  host.append(kpi);
  const avgLine=document.createElement('p');avgLine.className='chart-note';avgLine.style.margin='0 2px 18px';
  avgLine.innerHTML=`Średnio na dzień (${tot.activeDays} dni z danymi): <b>${(tot.feeds/dd).toFixed(1)}</b> karmień · <b>${Math.round(tot.milkMl/dd)}</b> ml · <b>${((tot.wet+tot.dirty)/dd).toFixed(1)}</b> pieluch`;
  host.append(avgLine);

  // --- WYKRESY ---
  host.append(histBarChart('Karmienia w czasie',B,b=>b.feeds,'feed',''));
  host.append(histStackChart('Mleko: matki vs modyfikowane',B));
  host.append(histBarChart('Pieluchy w czasie',B,b=>b.wet+b.dirty,'diaper',''));
  if(B.some(b=>b.sleepMin>0))host.append(histBarChart('Sen (godziny) w czasie',B,b=>Math.round(b.sleepMin/60*10)/10,'sleep',' h'));
  if(B.some(b=>b.pump>0))host.append(histBarChart('Odciąganie (ml) w czasie',B,b=>b.pump,'milk',' ml'));
  host.append(bathCalendarCard());

  // --- WAGA w okresie ---
  try{
    const ws=await request('/api/weight-series');
    if(!ok())return;
    if(ws&&ws.points&&ws.points.length){
      const pts=ws.points.slice().sort((a,b)=>a.day-b.day);
      const card=document.createElement('section');card.className='card';card.style.marginTop='16px';
      card.innerHTML=`<div class="eyebrow" style="margin-bottom:8px">Waga — pomiary</div>`;
      card.append(miniLineChart(pts.map(p=>({x:p.day,y:p.g,lbl:p.g+'g'}))));
      host.append(card);
    }
  }catch(e){}
}
function fmtDurShort(m){if(!m)return'0h';const h=Math.floor(m/60);return h>0?`${h}h`:`${m}min`}

/* Wykres słupkowy dla kubełków historii. */
function histBarChart(title,buckets,valFn,cls,unit){
  const wrap=document.createElement('section');wrap.className='card hist-chart';wrap.style.marginTop='16px';
  const vals=buckets.map(valFn);const max=Math.max(1,...vals);
  let h=`<div class="eyebrow" style="margin-bottom:12px">${title}</div><div class="hbars">`;
  buckets.forEach((b,i)=>{
    const v=vals[i];const pct=Math.round(v/max*100);
    h+=`<div class="hbar-col"><div class="hbar-v">${v||''}${v&&unit?unit:''}</div><div class="hbar-track"><div class="hbar-fill ${cls}" style="height:${v?Math.max(3,pct):0}%"></div></div><div class="hbar-lab">${b.sub}</div></div>`;
  });
  h+='</div>';wrap.innerHTML=h;return wrap;
}
/* Wykres słupkowy ze stosem matki/mieszane/modyfikowane. */
function histStackChart(title,buckets){
  const wrap=document.createElement('section');wrap.className='card hist-chart';wrap.style.marginTop='16px';
  const max=Math.max(1,...buckets.map(b=>b.milkMl));
  const anyMix=buckets.some(b=>(b.mixMl||0)>0);
  let h=`<div class="eyebrow" style="margin-bottom:6px">${title}</div><div class="chart-legend" style="margin:0 0 12px"><span><span class="dt" style="background:var(--acc)"></span>Matki</span>`+(anyMix?`<span><span class="dt" style="background:linear-gradient(135deg,#12b877,#5f95ec)"></span>Mieszane</span>`:'')+`<span><span class="dt" style="background:var(--milk)"></span>Modyf.</span></div><div class="hbars">`;
  buckets.forEach(b=>{
    const totH=Math.round(b.milkMl/max*100);
    const tot=Math.max(b.milkMl,1);
    const motherPct=Math.round(b.motherMl/tot*100);
    const mixPct=Math.round((b.mixMl||0)/tot*100);
    const modPct=Math.max(0,100-motherPct-mixPct);
    h+=`<div class="hbar-col"><div class="hbar-v">${b.milkMl||''}</div><div class="hbar-track"><div class="hbar-stack" style="height:${b.milkMl?Math.max(3,totH):0}%"><div class="hs mother" style="height:${motherPct}%"></div><div class="hs mixed" style="height:${mixPct}%"></div><div class="hs modified" style="height:${modPct}%"></div></div></div><div class="hbar-lab">${b.sub}</div></div>`;
  });
  h+='</div>';wrap.innerHTML=h;return wrap;
}
/* Prosty wykres liniowy SVG (waga). */
function miniLineChart(points){
  const W=320,H=120,pd=14;
  const xs=points.map(p=>p.x),ys=points.map(p=>p.y);
  const minX=Math.min(...xs),maxX=Math.max(...xs),minY=Math.min(...ys),maxY=Math.max(...ys);
  const sx=x=>pd+(maxX===minX?0.5:(x-minX)/(maxX-minX))*(W-2*pd);
  const sy=y=>H-pd-(maxY===minY?0.5:(y-minY)/(maxY-minY))*(H-2*pd);
  const d=points.map((p,i)=>`${i?'L':'M'}${sx(p.x).toFixed(1)} ${sy(p.y).toFixed(1)}`).join(' ');
  const svgNS='http://www.w3.org/2000/svg';
  const el=document.createElementNS(svgNS,'svg');el.setAttribute('viewBox',`0 0 ${W} ${H}`);el.setAttribute('class','weight-svg');el.style.width='100%';el.style.height='auto';
  el.innerHTML=`<path d="${d}" fill="none" stroke="var(--acc-2)" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>`+
    points.map(p=>`<circle cx="${sx(p.x).toFixed(1)}" cy="${sy(p.y).toFixed(1)}" r="3" fill="var(--acc)"/>`).join('')+
    `<text x="4" y="${sy(points[0].y)-6}" class="axis-txt">${points[0].lbl}</text>`+
    `<text x="${W-42}" y="${sy(points[points.length-1].y)-6}" class="axis-txt">${points[points.length-1].lbl}</text>`;
  return el;
}

/* ============================================================================
   Sen
   ============================================================================ */
function renderSleep(){
  const d=state.data||{};
  const btn=$('sleepToggleBtn');
  btn.textContent=d.sleepInProgress?'Obudził się':'Zasnął';
  btn.className='btn '+(d.sleepInProgress?'acorn':'plum');
  const big=$('sleepBig'),bar=$('sleepBar'),bt=$('sleepBarText'),win=$('sleepWindow');
  bar.className='sleep-bar';
  const st=d.sleepState||'brak';
  if(st==='spi'){big.textContent='Śpi'+(d.sleepSinceMin>=0?` · ${fmtDur(d.sleepSinceMin)}`:'');bar.classList.add('ok');bt.textContent=d.sleepSrc==='szacunek'?'Szacunek: sen od godziny po ostatnim karmieniu':'Sen w toku';win.textContent=''}
  else if(st==='czuwa'||st==='okno'||st==='przekroczone'){
    big.textContent='Czuwa'+(d.wakeSinceMin>=0?` · ${fmtDur(d.wakeSinceMin)}`:'');
    const s=isoHM(d.nextNapStartIso),e=isoHM(d.nextNapEndIso);
    if(st==='czuwa'){bar.classList.add('ok');bt.textContent=`Za wcześnie — okno drzemki ~${s}–${e}`}
    else if(st==='okno'){bar.classList.add('warn');bt.textContent=`Okno drzemki teraz (do ~${e})`}
    else{bar.classList.add('bad');bt.textContent='Przekroczone okno (ryzyko przemęczenia)'}
    win.textContent=`Okno czuwania wg wieku: ${fmtDur(d.wakeWindowMinMin)} – ${fmtDur(d.wakeWindowMaxMin)}`;
  }else{big.textContent='Brak danych';bt.textContent='Gdy dziecko zaśnie — dotknij „Zasnął”';win.textContent=''}
  const dayOk=((d.sleepNeedDayMin||0)>0&&(d.sleepDayMin||0)>=d.sleepNeedDayMin)?'ok':'';
  const nightOk=((d.sleepNeedNightMin||0)>0&&(d.sleepNightMin||0)>=d.sleepNeedNightMin)?'ok':'';
  $('sleepBalGrid').innerHTML=
    `<div class="bk">Drzemki</div><div class="bv">${d.napCount||0} (cel ~${d.napTarget||0})</div>`+
    `<div class="bk">Sen dzień</div><div class="bv ${dayOk}">${fmtDur(d.sleepDayMin)} / ${fmtDur(d.sleepNeedDayMin)}</div>`+
    `<div class="bk">Sen noc</div><div class="bv ${nightOk}">${fmtDur(d.sleepNightMin)} / ${fmtDur(d.sleepNeedNightMin)}</div>`+
    `<div class="bk">Razem</div><div class="bv">${fmtDur((d.sleepDayMin||0)+(d.sleepNightMin||0))}</div>`+
    (d.sleepEstMin>0?`<div class="bk">W tym szacunek z karmień</div><div class="bv">${fmtDur(d.sleepEstMin)}</div>`:'');
}

/* ============================================================================
   Noc z kamery — analiza (docs/PROJEKT_ANALIZA_NOCY.md)
   Góra podstrony Sen: ostatnia noc w liczbach + tydzień do tygodnia (/api/sleep-stats).
   Sekcja "Jakość snu nocą": wybrana noc — zasypianie, pasek nocy (ruch, dźwięk, położenia,
   karmienia), kafelki, mapa ruchu w czasie ze strefami, rytm. Niżej: kobierzec nocy i wpływ dnia.
   ============================================================================ */
/* 5.12.0: ocena względem 14 poprzednich nocy (klucze bez zmian, bo czyta je też starsze urządzenie) */
const CAM_RATING={spokojna:{t:'spokojniejsza niż zwykle',c:'var(--acc)'},umiarkowana:{t:'typowa',c:'var(--sleep)'},niespokojna:{t:'mniej spokojna niż zwykle',c:'var(--feed)'},'brak-danych':{t:'mało danych z kamery',c:'var(--faint)'}};
const camState={t:0,nights:[],sel:null,detail:{},heatMode:'noc',heatHour:'all',stats:null,statsT:0};
const SETTLE_TXT={ok:'',aktywny:'sen aktywny — nie da się oszacować',niepewne:'nie da się ustalić (mało danych)',przerwane:'przerwane',brak:'brak położenia'};
function camNightLabel(iso){const d=new Date(iso+'T12:00:00'),n=new Date(d.getTime()+86400000);const mo=['sty','lut','mar','kwi','maj','cze','lip','sie','wrz','paź','lis','gru'];return d.getMonth()===n.getMonth()?`${d.getDate()}/${n.getDate()} ${mo[n.getMonth()]}`:`${d.getDate()} ${mo[d.getMonth()]} / ${n.getDate()} ${mo[n.getMonth()]}`}
const camHM=m=>{if(m==null)return '—';const h=Math.floor(m/60),mm=Math.round(m%60);return h?`${h} h ${pad(mm)} min`:`${mm} min`};
const camClock=ts=>ts?hm(new Date(ts*1000)):'—';
const camNum=(v,dec=0)=>v==null?'—':Number(v).toFixed(dec).replace('.',',');
/* B7: miejsce podpisu strefy = kratka najdalej od brzegu strefy (biegun niedostępności na siatce 16x9, BFS),
   przy remisie najbliżej środka strefy; podpisy nie nachodzą na siebie (następna najlepsza kratka); strefa
   mniejsza niż 3 kratki albo bez wolnego miejsca - podpis tylko w legendzie pod mapą. */
function zoneLabelCells(cells,zz){
  const inZ=i=>i>=0&&i<144&&cells[i]==zz,d=new Array(144).fill(-1),q=[],N=[[1,0],[-1,0],[0,1],[0,-1]];
  for(let i=0;i<144;i++)if(inZ(i)){const x=i%16,y=i/16|0;
    if(N.some(([a,b])=>{const X=x+a,Y=y+b;return X<0||Y<0||X>15||Y>8||!inZ(Y*16+X)})){d[i]=0;q.push(i)}}
  for(let h=0;h<q.length;h++){const i=q[h],x=i%16,y=i/16|0;
    for(const [a,b] of N){const X=x+a,Y=y+b,j=Y*16+X;if(X>=0&&Y>=0&&X<16&&Y<9&&inZ(j)&&d[j]<0){d[j]=d[i]+1;q.push(j)}}}
  const all=[...Array(144).keys()].filter(inZ);if(!all.length)return [];
  const cx=all.reduce((s,i)=>s+i%16,0)/all.length,cy=all.reduce((s,i)=>s+(i/16|0),0)/all.length;
  const dist=i=>(i%16-cx)**2+((i/16|0)-cy)**2;
  return all.sort((a,b)=>d[b]-d[a]||dist(a)-dist(b));
}
function zoneLabelSpots(cells,lab,names){
  const out=[],boxes=[],nm=zz=>(names||'ABCD')[zz-1]||'ABCD'[zz-1];
  const order=Object.keys(lab).sort((a,b)=>lab[a].length-lab[b].length);   // małe strefy najpierw (mniej miejsca)
  for(const zz of order){
    if(lab[zz].length<3)continue;
    const name=String(nm(+zz)),w=.55*.62*name.length+.2,h=.75;
    for(const i of zoneLabelCells(cells,+zz)){
      let x=i%16+.5,y=(i/16|0)+.5;x=Math.min(16-w/2,Math.max(w/2,x));
      const b=[x-w/2,y-h/2,x+w/2,y+h/2];
      if(boxes.some(c=>b[0]<c[2]&&c[0]<b[2]&&b[1]<c[3]&&c[1]<b[3]))continue;
      boxes.push(b);out.push({x,y,name});break;
    }
  }
  return out;
}
const camTile=(k,v,sub,cls)=>{const d=bcalElem('div','wg-stat'+(cls?' '+cls:''));d.append(bcalElem('div','wg-k',k),bcalElem('div','wg-v',v),bcalElem('div','wg-s',sub||''));return d};

/* ---------- góra podstrony: ostatnia noc + tydzień do tygodnia ---------- */
async function renderNightStats(force){
  const host=$('nightStats');if(!host)return;
  if(!force&&Date.now()-camState.statsT<300000&&host.childElementCount)return;
  let st=null;try{st=await request('/api/sleep-stats?days=120')}catch(e){}
  camState.statsT=Date.now();
  const sig=JSON.stringify(st);if(!force&&sig===camState.statsSig&&host.childElementCount)return;camState.statsSig=sig;camState.stats=st;
  drawNightFeeds();drawNightLie();
  if(!st||!st.last){host.replaceChildren(bcalElem('p','empty','Statystyki nocy pojawią się po pierwszej nocy z kamery (serwer domowy wysyła dane co rano).'));drawNightCarpet();drawInfluence();return}
  const L=st.last,r=CAM_RATING[L.rating]||CAM_RATING['brak-danych'];
  const wrap=bcalElem('div','ns');
  const head=bcalElem('div','ns-head');head.style.setProperty('--rc',r.c);
  head.append(bcalElem('div','ns-title','Noc '+camNightLabel(L.night)),bcalElem('span','cam-rate',r.t));
  wrap.append(head);const why=nightWhy(L);if(why)wrap.append(why);wrap.append(nightOnsetLine(L));
  const g=bcalElem('div','wg-stats ns-tiles');
  g.append(
    camTile('Sen w łóżeczku',camHM(L.sleepMin),`w tym spokojny ${camHM(L.quietMin)} (${camNum(L.quietPct)}%)`),
    camTile('Czuwanie',camHM(L.awakeMin),L.wakeCount?`${L.wakeCount}×, pierwsze ${camClock(L.firstWake)}`:'bez dłuższego'),
    camTile('Najdłuższy blok',camHM(L.longestBlock),`bez ruchu; 1. połowa ${camHM(L.blockHalf1)} · 2. ${camHM(L.blockHalf2)}`),
    camTile('Płacz',L.cryMin==null?'—':camNum(L.cryMin,1)+' min',L.cryMin==null?'brak dźwięku z kamery':`${L.cryCount} ${L.cryCount===1?'epizod':L.cryCount%10>=2&&L.cryCount%10<=4&&(L.cryCount<10||L.cryCount>20)?'epizody':'epizodów'}`),
    camTile('Uspokojenie',sootheShort(L.soothe),sootheSub(L.soothe)),
    camTile('Zmiany pozycji',L.positions==null?'—':String(L.positions),'między spokojnymi blokami'),
    camTile('Rytm',L.cycleMin?`co ${L.cycleMin} min`:'—',L.cycleMin?'typowy odstęp aktywności':'brak wyraźnego rytmu'));
  wrap.append(g);
  if(st.weeks&&st.weeks.length)wrap.append(bcalElem('div','eyebrow cam-sub','Tydzień do tygodnia'),nightWeeks(st));
  wrap.append(bcalElem('p','chart-note wg-foot','Na podstawie ruchu i dźwięku w łóżeczku — orientacyjnie, to nie jest pomiar faz snu. Poruszanie się przez sen liczy się jako sen, a czuwanie to co najmniej 5 minut prawie ciągłego ruchu. Tygodnie są porównywane w stałych godzinach 20:00–6:00. Strzałka pojawia się, gdy w obu tygodniach są co najmniej 4 noce.'));
  host.replaceChildren(wrap);
  drawNightCarpet();drawInfluence();
}
/* dlaczego taka ocena: wartości tej nocy i zwykłe (mediana 14 poprzednich nocy, godziny 20:00–6:00) */
function nightWhy(L){
  if(L.rating==='brak-danych')return null;
  if(!L.vsUsual)return bcalElem('p','ns-why','Ocena pojawi się po 5 nocach do porównania.');
  const b=L.vsUsual.by||{},p=[];
  if(b.awakeMin)p.push(`czuwanie ${Math.round(b.awakeMin.v)} min (zwykle ${Math.round(b.awakeMin.med)})`);
  if(b.calmPct)p.push(`spokojna część snu ${Math.round(b.calmPct.v)}% (zwykle ${Math.round(b.calmPct.med)}%)`);
  if(b.wakes)p.push(`wybudzenia ${b.wakes.v} (zwykle ${camNum(b.wakes.med,b.wakes.med%1?1:0)})`);
  return bcalElem('p','ns-why','W godzinach 20:00–6:00: '+p.join(', ')+'.');
}
/* uspokajanie (9): co skończyło czuwanie i płacz */
const sootheShort=q=>!q?'—':q.known?`${q.self}× sam`:(q.feed?`${q.feed}×`:'—');
function sootheSub(q){
  if(!q)return '';
  if(!q.known)return (q.feed?'karmieniem; ':'')+'reszta po aktualizacji serwera domowego';
  const p=[];if(q.selfMin!=null)p.push(`zwykle po ${q.selfMin} min`);if(q.parent)p.push(`rodzic ${q.parent}×`);if(q.feed)p.push(`karmienie ${q.feed}×`);
  if(q.reactMin!=null&&(q.parent||q.feed))p.push(`po ${q.reactMin} min`);
  return p.join(' · ')||'nic do uspokajania';
}
function nightOnsetLine(L){
  const box=bcalElem('div','ns-onset');
  if(L.settleStatus==null){box.append(bcalElem('span','ns-on-txt','Nie wykryto położenia do łóżeczka.'));return box}
  if(L.settleStatus!=='ok'){
    box.append(bcalElem('span','ns-on-txt',`Położony ${camClock(L.placedAt)} — `),bcalElem('b','ns-on-warn',SETTLE_TXT[L.settleStatus]||L.settleStatus));return box}
  const cls={szybko:'var(--acc)',normalnie:'var(--sleep)','długo':'var(--feed)'}[L.settleClass]||'var(--sleep)';
  box.style.setProperty('--oc',cls);
  const big=bcalElem('div','ns-on-big');big.append(document.createTextNode(String(L.settleMin)),bcalElem('small','',' min'));
  const t=bcalElem('div','ns-on-col');
  t.append(bcalElem('div','ns-on-k','zasypianie — '+(L.settleClass||'')),bcalElem('div','ns-on-t',`położony ${camClock(L.placedAt)} → spokojny od ${camClock(L.settledAt)}`));
  box.append(big,t);return box;
}
function nightWeeks(st){
  const weeks=st.weeks,cur=weeks[weeks.length-1],M=st.weekMetrics;
  const tbl=bcalElem('div','ns-weeks');
  const fmt=(k,v)=>{const m=M[k];if(v==null)return '—';if(m.unit==='clock'){const t=(1110+Math.round(v))%1440;return pad(Math.floor(t/60))+':'+pad(t%60)}if(m.unit==='min'&&k!=='cryMin')return camHM(v);return camNum(v,m.dec)+(m.unit&&m.unit!=='min'?(m.unit==='%'?'':' ')+m.unit:(m.unit==='min'?' min':''))};
  Object.keys(M).forEach(k=>{
    const vals=weeks.map(w=>w.mean[k]);if(vals.every(v=>v==null))return;
    const row=bcalElem('div','nw-row');
    row.append(bcalElem('div','nw-k',M[k].label),bcalElem('div','nw-v',fmt(k,cur.mean[k])));
    // mini wykres średnich tygodniowych
    const W=70,H=22,ok=vals.map((v,i)=>[i,v]).filter(x=>x[1]!=null),mn=Math.min(...ok.map(x=>x[1])),mx=Math.max(...ok.map(x=>x[1]));
    const sv=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'nw-spark','aria-hidden':'true'});
    if(ok.length>1){const X=i=>3+i/(vals.length-1)*(W-6),Y=v=>mx===mn?H/2:H-3-(v-mn)/(mx-mn)*(H-6);
      sv.append(svgEl('polyline',{points:ok.map(([i,v])=>X(i)+','+Y(v)).join(' ')}));const l=ok[ok.length-1];sv.append(svgEl('circle',{cx:X(l[0]),cy:Y(l[1]),r:2.4}))}
    row.append(sv);
    const d=cur.delta&&cur.delta[k];let chip;
    if(!d)chip=bcalElem('span','nw-chip','—');
    else if(d.dir==='malo')chip=bcalElem('span','nw-chip','mało nocy');
    else if(d.dir==='bez-zmian')chip=bcalElem('span','nw-chip','bez zmian');
    else{chip=bcalElem('span','nw-chip '+(d.good===true?'good':d.good===false?'bad':''),(d.dir==='w-gore'?'▲ ':'▼ ')+(d.good===true?'lepiej':d.good===false?'gorzej':'zmiana'))}
    chip.title=d&&d.d!=null?`różnica: ${camNum(d.d,M[k].dec)}`:'';
    row.append(chip);tbl.append(row);
  });
  const cap=bcalElem('div','nw-cap');cap.textContent=`ten tydzień (od ${cur.from.slice(8,10)}.${cur.from.slice(5,7)}, ${cur.n} ${cur.n===1?'noc':'nocy'}) · wykres: ostatnie ${weeks.length} tyg.`;tbl.append(cap);
  return tbl;
}

/* ---------- 5.12.0: nocne karmienia (7) i ułożenie w łóżeczku (10, 11) ---------- */
const clk=v=>{const t=((1110+Math.round(v))%1440+1440)%1440;return pad(Math.floor(t/60))+':'+pad(t%60)};
const med=a=>{const b=a.slice().sort((x,y)=>x-y),n=b.length;return n?(n%2?b[n>>1]:(b[n/2-1]+b[n/2])/2):null};
function drawNightFeeds(){
  const host=$('nightFeedsBox');if(!host)return;const all=(camState.stats&&camState.stats.feeds)||[];
  const f=all.slice(-90),pts=f.map((x,i)=>({i,x})).filter(p=>p.x.first!=null);
  if(pts.length<4){host.replaceChildren(bcalElem('p','empty','Wykres pojawi się po kilku nocach z wpisanymi karmieniami.'));return}
  const W=440,H=190,padL=42,padR=8,padT=14,padB=26,lo=210,hi=870,X=i=>padL+(f.length<2?0:i/(f.length-1))*(W-padL-padR),Y=v=>padT+(Math.min(hi,v)-lo)/(hi-lo)*(H-padT-padB);
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg',role:'img','aria-label':'Pora pierwszego nocnego karmienia noc po nocy'});
  for(let v=210;v<=870;v+=120){svg.append(svgEl('line',{class:'grid',x1:padL,x2:W-padR,y1:Y(v),y2:Y(v)}));const t=svgEl('text',{class:'axis-txt',x:padL-5,y:Y(v)+3,'text-anchor':'end'});t.textContent=clk(v);svg.append(t)}
  const line=[];pts.forEach((p,k)=>{const w=pts.slice(Math.max(0,k-3),k+4).map(q=>q.x.first);line.push(`${X(p.i)},${Y(med(w))}`);
    const c=svgEl('circle',{class:'nf-dot',cx:X(p.i),cy:Y(p.x.first),r:3});const t=svgEl('title',{});t.textContent=`noc ${camNightLabel(p.x.night)}: pierwsze karmienie ${clk(p.x.first)}, najdłuższa przerwa ${camNum(p.x.fastH,1)} h`;c.append(t);svg.append(c)});
  svg.append(svgEl('polyline',{class:'nf-med',points:line.join(' ')}));
  const step=Math.max(1,Math.ceil(f.length/6));f.forEach((x,i)=>{if((f.length-1-i)%step)return;const d=x.night.split('-');const t=svgEl('text',{class:'axis-txt',x:Math.min(W-padR-12,X(i)),y:H-8,'text-anchor':'middle'});t.textContent=`${d[2]}.${d[1]}`;svg.append(t)});
  const l=all[all.length-1],w7=all.slice(-7),m30=all.slice(-37,-30),g=bcalElem('div','wg-stats');
  const first=a=>{const v=a.map(x=>x.first).filter(v=>v!=null);return v.length?clk(med(v)):'—'},fast=a=>{const v=a.map(x=>x.fastH);return v.length?camNum(med(v),1)+' h':'—'};
  g.append(camTile('Ostatnia noc',l.first!=null?clk(l.first):'przespana',`najdłuższa przerwa ${camNum(l.fastH,1)} h`),
    camTile('Ostatnie 7 nocy',first(w7),`przerwa zwykle ${fast(w7)}`),
    camTile('Miesiąc temu',m30.length?first(m30):'—',m30.length?`przerwa zwykle ${fast(m30)}`:'brak wpisów'));
  host.replaceChildren(svg,g,bcalElem('p','chart-note wg-foot','Kropka to pierwsze karmienie po 22:00, linia — wartość środkowa z 7 nocy. Niżej na wykresie = później. Najdłuższa przerwa jest liczona między 17:00 a 11:00.'));
}
function drawNightLie(){
  const sec=$('nightLieSec'),host=$('nightLie');if(!sec||!host)return;const st=camState.stats,L=st&&st.last&&st.last.lie;
  const ser=((st&&st.series)||[]).filter(s=>s.side!=null).slice(-14);
  sec.hidden=!(L&&(L.L!=null||L.back!=null))&&!ser.length;if(sec.hidden)return;
  const out=[];
  if(L&&L.back!=null){const g=bcalElem('div','wg-stats');g.append(camTile('Na plecach',camHM(L.back),'ostatnia noc'),camTile('Na boku',camHM(L.flank),L.flank?'':'nie było'),camTile('Na brzuchu',camHM(L.belly),L.belly?'':'nie było'));out.push(g);
    if(L.lieAt&&L.lieAt.length)out.push(bcalElem('p','chart-note','Obrócenia: '+L.lieAt.map(e=>`${camClock(e.start_ts)} ${e.kind==='x'?'brzuch':'bok'} ${e.dur_min} min`).join(', ')+'.'))}
  if(L&&L.novel)out.push(bcalElem('p','chart-note',`Kamera widziała ${L.novel}× nietypowe ułożenie. Sprawdź zdjęcia na stronie kamer: Noce → Pozycja w łóżeczku → Oznacz zdjęcia.`));
  if(ser.length){
    out.push(bcalElem('div','eyebrow cam-sub','Strona głowy — ostatnie noce'));
    ser.slice().reverse().forEach(s=>{const r=bcalElem('div','lie-row');const d=s.night.split('-');r.append(bcalElem('span','',`${d[2]}.${d[1]}`));const b=bcalElem('div','lie-bar');
      [['lie-l',s.side],['lie-p',100-s.side]].forEach(([c,v])=>{const e=bcalElem('i',c,v>=15?v+'%':'');e.style.width=v+'%';b.append(e)});r.append(b);out.push(r)});
    const lg=bcalElem('div','cs-legend');[['lie-l','głowa na lewy policzek'],['lie-p','na prawy']].forEach(([c,t])=>{const q=bcalElem('span','');q.append(bcalElem('i',c),document.createTextNode(t));lg.append(q)});out.push(lg);
    const avg=ser.reduce((a,s)=>a+s.side,0)/ser.length;
    out.push(bcalElem('p','chart-note wg-foot',`Średnio ${Math.round(avg)}% na lewym i ${100-Math.round(avg)}% na prawym policzku.`+(Math.max(avg,100-avg)>=75?' Głowa jest wyraźnie częściej na jednej stronie — warto wspomnieć o tym na najbliższej wizycie u pediatry.':'')+(L&&L.acc!=null?` Trafność rozpoznawania w sprawdzianie: ${L.acc}%.`:'')))}
  host.replaceChildren(...out);
}

/* ---------- 5.12.0: łóżeczko teraz (8, 16, 17) i karmienia z kamery bez wpisu (6) — strona Start ---------- */
const CRIB_IC={moon:'<path class="f" d="M20 14.500A8 8 0 0 1 9.500 4a8 8 0 1 0 10.500 10.500Z"/>',eye:'<path d="M3 12s3.500-6 9-6 9 6 9 6-3.500 6-9 6-9-6-9-6Z"/><circle class="f" cx="12" cy="12" r="2.700"/>',warn:'<path class="f" d="M12 4 21 19.500H3Z"/><path d="M12 10v4.500M12 17v.4"/>',crib:'<path d="M4 6v13M20 6v13M4 16h16M4 9.500h16M8 9.500V16M12 9.500V16M16 9.500V16"/>'};
const daysAgoLabel=ts=>{const d=new Date(ts*1000),n=new Date();return d.toDateString()===n.toDateString()?'':`${pad(d.getDate())}.${pad(d.getMonth()+1)} `};
function cribView(v){
  const a=v.alarm;
  if(a)return{c:'var(--danger)',i:'warn',t:a.kind==='t620'?`Serwer domowy nie odpowiada od ${camClock(a.since)}`:`Kamera nie przesyła obrazu od ${camClock(a.since)}`,s:'Ta noc nie będzie w pełni zapisana. '+(a.kind==='t620'?'Sprawdź zasilanie i Wi-Fi serwera t620.':'Sprawdź zasilanie i Wi-Fi kamery.')};
  const us=v.usual&&v.usual*1000>Date.now()-3600000&&v.state!=='poza'?`Pierwsze nocne karmienie zwykle ok. ${camClock(v.usual)}.`:'',cry=v.cry?`Płacz od ${camClock(v.cry[0])}. `:'';
  if(v.state==='spi'&&v.soon)return{c:'var(--sun)',i:'eye',t:'Może się niedługo obudzić',s:`${cry}Rusza się więcej od ok. ${camClock(v.soon)}. ${us}`};
  if(v.state==='spi')return{c:'var(--sleep)',i:'moon',t:`Śpi od ${camClock(v.since)}`,s:`${cry}${v.calmMin>=3?`Spokojnie od ${camHM(v.calmMin)}.`:'Teraz się porusza.'} ${us}`};
  if(v.state==='czuwa')return{c:'var(--feed)',i:'eye',t:`Nie śpi od ${camClock(v.since)}`,s:cry+us};
  if(v.state==='zasypia')return{c:'var(--sun)',i:'moon',t:'Zasypia',s:`${cry}W łóżeczku od ${camClock(v.since)}.`};
  if(v.state==='poza')return{c:'var(--faint)',i:'crib',t:`Poza łóżeczkiem od ${camClock(v.since)}`,s:''};
  if(v.state==='przed')return{c:'var(--faint)',i:'crib',t:'Łóżeczko jest puste',s:''};
  return null;
}
let cribSig='';
function renderCrib(d){
  const el=$('cribNow');if(!el)return;const v=d.live?cribView(d.live):null,sig=JSON.stringify([v,d.camFeeds]);if(sig===cribSig)return;cribSig=sig;
  el.hidden=!v;
  if(v){el.style.setProperty('--cc',v.c);el.replaceChildren();const i=bcalElem('span','ci');i.innerHTML=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${CRIB_IC[v.i]}</svg>`;
    const t=bcalElem('div','');t.append(bcalElem('div','ct',v.t));if(v.s.trim())t.append(bcalElem('div','cs',v.s.trim()));el.append(i,t)}
  const host=$('camFeedAsk');host.replaceChildren();
  (d.camFeeds||[]).slice(-3).forEach(f=>{
    const c=bcalElem('section','card camask');c.append(bcalElem('div','ca-t',`Karmienie ${daysAgoLabel(f.from)}${camClock(f.from)}–${camClock(f.to)}?`),bcalElem('div','ca-s',`Kamera widziała, że dziecka nie było w łóżeczku przez ${f.min} min, a w dzienniku nie ma wpisu.`));
    const b=bcalElem('div','ca-b'),yes=bcalElem('button','yes','Dodaj karmienie'),no=bcalElem('button','','To nie karmienie');yes.type=no.type='button';
    yes.onclick=()=>{openForm();$('entryTime').value=dateTimeInput(new Date(f.from*1000));setText('formTitle','Karmienie z kamery')};
    no.onclick=()=>single('camfeed'+f.from,no,async()=>{try{await request('/api/cam-feed-dismiss',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({from:String(f.from)})});c.remove();toast('Zapamiętane')}catch(e){toast(e.message,'err')}});
    b.append(yes,no);c.append(b);host.append(c);
  });
}

/* ---------- sekcja wybranej nocy ---------- */
async function renderCamSleep(force){
  renderNightStats(force);
  const host=$('camSleep');if(!host)return;
  if(!force&&Date.now()-camState.t<300000&&host.childElementCount)return;
  let nights=[];try{nights=(await request('/api/sleep-nights?days=14')).nights||[]}catch(e){}
  camState.t=Date.now();
  const sig=JSON.stringify(nights);
  if(!force&&sig===camState.sig&&host.childElementCount)return;
  camState.sig=sig;camState.nights=nights;camState.detail={};
  if(!nights.length){host.replaceChildren(bcalElem('p','empty','Brak nocy z kamery. Serwer domowy wysyła dane co rano, kilka minut po końcu nocy.'));return}
  if(!camState.sel||!nights.some(n=>n.night===camState.sel))camState.sel=nights[nights.length-1].night;
  await drawCamSleep();
}
async function camSelect(night){camState.sel=night;camState.heatHour='all';await drawCamSleep()}
async function drawCamSleep(){
  const host=$('camSleep');if(!host)return;
  const nights=camState.nights,i=nights.findIndex(n=>n.night===camState.sel),m=nights[i];
  let det=camState.detail[m.night];
  if(!det){try{det=await request('/api/sleep-night?night='+encodeURIComponent(m.night));camState.detail[m.night]=det}catch(e){det=null}}
  const rows=await loadCsvRows();
  const A=det&&det.analysis;
  const wrap=bcalElem('div','cam');
  const head=bcalElem('div','cam-head');
  const prev=bcalElem('button','cam-nav','‹');prev.type='button';prev.setAttribute('aria-label','Poprzednia noc');prev.disabled=i<=0;prev.onclick=()=>camSelect(nights[i-1].night);
  const next=bcalElem('button','cam-nav','›');next.type='button';next.setAttribute('aria-label','Następna noc');next.disabled=i>=nights.length-1;next.onclick=()=>camSelect(nights[i+1].night);
  const ttl=bcalElem('div','cam-ttl');ttl.append(bcalElem('div','cam-night','Noc '+camNightLabel(m.night)),bcalElem('div','cam-hours',A&&A.v2?`obserwacja ${camClock(A.windowStart)}–${camClock(A.windowEnd)}`:`${m.start}–${m.end}`));
  head.append(prev,ttl,next);
  const r=CAM_RATING[m.rating]||CAM_RATING['brak-danych'];
  const score=bcalElem('div','cam-score');score.style.setProperty('--rc',r.c);
  const big=bcalElem('div','cam-big');big.append(document.createTextNode(m.quietPct==null?'—':String(Math.round(m.quietPct))),bcalElem('small','','%'));
  const cap=bcalElem('div','cam-cap');cap.append(bcalElem('span','',A?'snu spokojnie, bez ruchu':'minut nocy bez ruchu'),bcalElem('span','cam-rate',r.t));
  score.append(big,cap);
  wrap.append(head,score);
  if(A&&m.brief)wrap.append(nightOnsetLine(Object.assign({},m.brief)));
  // pasek nocy
  if(A&&A.v2&&A.cMin)wrap.append(camStripV2(A,rows));
  else if(det&&det.timeline&&det.timeline.length)wrap.append(camStrip(m,det.timeline,rows));
  // kafelki
  const grid=bcalElem('div','wg-stats cam-stats');
  if(A){
    const b=A.blocks||[];
    grid.append(
      camTile('Najdłuższy blok',camHM(A.longestBlock),b[0]?`od ${camClock(b[0].start)}`:'',''),
      camTile('Bloki spokoju',`${A.blocks60}× ≥1 h`,`${A.blocks30}× ≥30 min`),
      camTile('Czuwanie',A.awakeMin!=null?camHM(A.awakeMin):String(A.wakeCount),A.wakeCount?`${A.wakeCount}×, pierwsze ${camClock(A.firstWake)}`:'bez dłuższego'),
      camTile('Pierwszy / ostatni ruch',`${camClock(A.rhythm.firstMove)}–${camClock(A.rhythm.lastMove)}`,'w okresie snu'),
      camTile('Zmiany pozycji',A.v2?String(A.positions.count):'—',A.positions.empty&&A.positions.empty.length?`puste łóżeczko: ${A.positions.empty.length}×`:(A.v2?`${A.positions.blocks} spokojnych bloków`:'brak danych')),
      camTile('Kamera',`${Math.round(m.coveragePct)}%`,A.weather&&A.weather.night_min!=null?`noc min. ${camNum(A.weather.night_min,1)}°C`:'nocy pod obserwacją'));
  } else {
    grid.append(camTile('Najdłuższy spokój',camHM(m.longestQuietMin),'bez ruchu, ciągiem'),camTile('Epizody ruchu',String(m.episodes),m.longEpisodes?`w tym ${m.longEpisodes} dłuższe`:'tylko krótkie'),camTile('Kamera',`${Math.round(m.coveragePct)}%`,'nocy pod obserwacją'));
  }
  wrap.append(grid);
  if(A&&A.audio&&A.audio.present)wrap.append(camSound(A));
  // mapa ruchu
  if(det&&det.heat&&(det.heat.night80||det.heat.small)){wrap.append(bcalElem('div','eyebrow cam-sub','Mapa ruchu'),camHeat(det,A))}
  // rytm
  if(A&&A.rhythm&&A.rhythm.curve5&&A.rhythm.curve5.length)wrap.append(bcalElem('div','eyebrow cam-sub','Rytm nocy'),camRhythm(A));
  if(nights.length>1){wrap.append(bcalElem('div','eyebrow cam-sub','Ostatnie noce — sen w łóżeczku'),camNightsChart(nights,m.night))}
  wrap.append(bcalElem('p','chart-note wg-foot','To nie jest pomiar faz snu: kamera widzi ruch w łóżeczku, mikrofon kamery — dźwięki. Położenie to główny silny ruch wieczorem, a zaśnięcie — pierwsze 10 minut prawie bez ruchu. Wyjęcie z łóżeczka zostawia ślad: silny ruch, kilkanaście minut zupełnego spokoju i znowu silny ruch; karmienie z dziennika pomaga je potwierdzić. Poruszanie się przez sen to nadal sen, a czuwanie to co najmniej 5 minut prawie ciągłego ruchu.'));
  host.replaceChildren(wrap);
}
/* Pasek ruchu minuta po minucie dla nocy w starszym formacie (v1, bez analizy v2) — przywrócony w 5.9.0 */
function camStrip(m,tl,rows){
  const n=tl.length,W=440,H=92,padL=8,padR=8,top=26,bh=40,pw=W-padL-padR,x=i=>padL+i/n*pw;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg cam-strip',role:'img','aria-label':'Ruch w łóżeczku minuta po minucie'});
  svg.append(svgEl('rect',{class:'cs-bg',x:padL,y:top,width:pw,height:bh,rx:9}));
  const mx=Math.max(1,...tl);
  tl.forEach((v,i)=>{if(!v)return;const h=Math.max(4,Math.sqrt(v/mx)*bh);const r=svgEl('rect',{class:'cs-mv',x:x(i),y:top+bh-h,width:Math.max(1.4,pw/n),height:h});const t=svgEl('title',{});const tm=new Date((m.startTs+i*60)*1000);t.textContent=`${hm(tm)} — ruch (${v} kl.)`;r.append(t);svg.append(r)});
  // godziny
  const s0=m.startTs*1000;let h0=new Date(s0);h0.setMinutes(0,0,0);if(h0.getTime()<s0)h0=new Date(h0.getTime()+3600000);
  for(let t=h0.getTime();t<=m.endTs*1000;t+=3600000){const i=(t-s0)/60000,xx=x(i);svg.append(svgEl('line',{class:'cs-tick',x1:xx,x2:xx,y1:top+bh,y2:top+bh+4}));const d=new Date(t);if(d.getHours()%2===0){const lb=svgEl('text',{class:'axis-txt',x:xx,y:H-8,'text-anchor':'middle'});lb.textContent=pad(d.getHours());svg.append(lb)}}
  // karmienia z dziennika w oknie nocy
  rows.forEach(rw=>{if(rw.type!=='KARMIENIE'&&!rw.type.startsWith('MLEKO'))return;const p=rw.time.split(':');if(p.length<2)return;const d=rw.date.split('-');const t=new Date(+d[0],+d[1]-1,+d[2],+p[0],+p[1]).getTime();if(t<s0||t>m.endTs*1000)return;const xx=x((t-s0)/60000);
    const g=svgEl('g',{class:'cs-feed'});g.append(svgEl('line',{x1:xx,x2:xx,y1:14,y2:top+bh}),svgEl('circle',{cx:xx,cy:11,r:rw.type==='KARMIENIE'?5:3.6}));const ti=svgEl('title',{});ti.textContent=`${rw.time} ${rw.type==='KARMIENIE'?'karmienie':'butelka'+(rw.ml?' '+rw.ml+' ml':'')}`;g.append(ti);svg.append(g)});
  return svg;
}
function camStripV2(A,rows){
  const c=A.cMin,n=c.length,W=440,H=132,padL=8,padR=8,pw=W-padL-padR,x=i=>padL+i/n*pw;
  const mvT=34,mvH=40,sT=82,sH=16,s0=A.windowStart*1000,xt=ts=>x((ts*1000-s0)/60000);
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg cam-strip',role:'img','aria-label':'Noc minuta po minucie: ruch, dźwięk, położenia i karmienia'});
  svg.append(svgEl('rect',{class:'cs-bg',x:padL,y:mvT,width:pw,height:mvH,rx:8}));
  // okres snu
  if(A.sleepEnd>A.sleepStart)svg.append(svgEl('rect',{class:'cs-sleep',x:xt(A.sleepStart),y:mvT,width:Math.max(1,xt(A.sleepEnd)-xt(A.sleepStart)),height:mvH,rx:6}));
  (A.outOfCrib||[]).forEach(o=>{const r=svgEl('rect',{class:'cs-out',x:xt(o.from),y:mvT,width:Math.max(1.5,xt(o.to)-xt(o.from)),height:mvH});const t=svgEl('title',{});t.textContent=`poza łóżeczkiem ${camClock(o.from)}–${camClock(o.to)}`;r.append(t);svg.append(r)});
  (A.blocks||[]).slice(0,1).forEach(b=>{const r=svgEl('rect',{class:'cs-blk',x:xt(b.start),y:mvT+mvH+2,width:Math.max(2,b.min/n*pw),height:3,rx:1.5});const t=svgEl('title',{});t.textContent=`najdłuższy blok ${camClock(b.start)}, ${camHM(b.min)}`;r.append(t);svg.append(r)});
  // 5.12.0: stan każdej minuty (spokojny / niespokojny sen, czuwanie, poza łóżeczkiem) jako pasek nad ruchem
  const stN={s:'spokojny sen',n:'niespokojny sen',w:'czuwanie',z:'zasypianie',o:'poza łóżeczkiem'};
  if(A.state)for(let i=0;i<A.state.length;){let j=i;while(j<A.state.length&&A.state[j]===A.state[i])j++;
    if(stN[A.state[i]]){const r=svgEl('rect',{class:'st-'+A.state[i],x:x(i),y:mvT-7,width:Math.max(.8,x(j)-x(i)),height:6});const t=svgEl('title',{});t.textContent=`${stN[A.state[i]]} ${camClock(A.windowStart+i*60)}–${camClock(A.windowStart+j*60)}`;r.append(t);svg.append(r)}i=j}
  const mx=Math.max(1,...c);
  c.forEach((v,i)=>{if(v<=0)return;const h=Math.max(3,Math.sqrt(v/mx)*mvH);const r=svgEl('rect',{class:'cs-mv',x:x(i),y:mvT+mvH-h,width:Math.max(1.2,pw/n),height:h});const t=svgEl('title',{});t.textContent=`${camClock(A.windowStart+i*60)} — ruch (${v} kl.)`;r.append(t);svg.append(r)});
  // dźwięk
  const au=A.audio||{};
  if(au.present&&au.level){svg.append(svgEl('rect',{class:'cs-sbg',x:padL,y:sT,width:pw,height:sH,rx:4}));const lm=Math.max(10,...au.level);
    au.level.forEach((v,i)=>{if(v<=0)return;const k=au.cls[i];const h=Math.max(2,v/lm*sH);svg.append(svgEl('rect',{class:'cs-snd k'+k,x:x(i),y:sT+sH-h,width:Math.max(1.2,pw/n),height:h}))});
    (au.events||[]).filter(e=>e.kind==='placz').forEach(e=>{const g=svgEl('g',{class:'cs-cry'+(e.parent?' par':'')});const xx=xt(e.start);g.append(svgEl('path',{d:`M${xx-4},${sT-7} l4,5 l4,-5 z`}));const t=svgEl('title',{});t.textContent=`płacz ${camClock(e.start)}, ${Math.round(e.dur/6)/10} min${e.parent?' (rodzic przy łóżeczku)':''}`;g.append(t);svg.append(g)})}
  // położenia i karmienia
  (A.placements||[]).forEach(p=>{if(p.kind==='przerwane')return;const xx=xt(p.placedAt);const g=svgEl('g',{class:'cs-place'});g.append(svgEl('line',{x1:xx,x2:xx,y1:16,y2:mvT+mvH}),svgEl('path',{d:`M${xx-5},10 h10 l-5,7 z`}));
    if(p.settledAt){const xs=xt(p.settledAt);g.append(svgEl('line',{class:'cs-settle',x1:xx,x2:xs,y1:mvT-10,y2:mvT-10}))}
    const t=svgEl('title',{});t.textContent=`położony ${camClock(p.placedAt)}`+(p.status==='ok'?`, zasnął ${camClock(p.settledAt)} (${p.minutes} min)`:` — ${SETTLE_TXT[p.status]||p.status}`)+(p.kind==='po-karmieniu'?' · po karmieniu':'');g.append(t);svg.append(g)});
  (A.positions&&A.positions.changes||[]).forEach(pc=>{const xx=xt(pc.at);const d=svgEl('circle',{class:'cs-pos',cx:xx,cy:mvT+mvH+9,r:2.6});const t=svgEl('title',{});t.textContent=`zmiana pozycji ok. ${camClock(pc.at)}`;d.append(t);svg.append(d)});
  rows.forEach(rw=>{if(rw.type!=='KARMIENIE'&&!rw.type.startsWith('MLEKO'))return;const p=rw.time.split(':');const d=rw.date.split('-');const t=new Date(+d[0],+d[1]-1,+d[2],+p[0],+p[1]).getTime()/1000;if(t<A.windowStart||t>A.windowEnd)return;const xx=xt(t);
    const g=svgEl('g',{class:'cs-feed'});g.append(svgEl('line',{x1:xx,x2:xx,y1:22,y2:mvT}),svgEl('circle',{cx:xx,cy:22,r:rw.type==='KARMIENIE'?4.5:3.4}));const ti=svgEl('title',{});ti.textContent=`${rw.time} ${rw.type==='KARMIENIE'?'karmienie':'butelka'}`;g.append(ti);svg.append(g)});
  // godziny
  let h0=new Date(s0);h0.setMinutes(0,0,0);if(h0.getTime()<s0)h0=new Date(h0.getTime()+3600000);
  for(let t=h0.getTime();t<=A.windowEnd*1000;t+=3600000){const xx=x((t-s0)/60000);svg.append(svgEl('line',{class:'cs-tick',x1:xx,x2:xx,y1:sT+sH,y2:sT+sH+4}));const d=new Date(t);if(d.getHours()%2===0){const lb=svgEl('text',{class:'axis-txt',x:xx,y:H-10,'text-anchor':'middle'});lb.textContent=pad(d.getHours());svg.append(lb)}}
  const box=bcalElem('div','cam-stripbox');box.append(svg);
  const leg=bcalElem('div','cs-legend');
  [['lg-ss','spokojny sen'],['lg-sn','niespokojny sen'],['lg-sw','czuwanie'],['lg-out','poza łóżeczkiem'],['lg-place','położenie'],['lg-feed','karmienie'],['lg-mv','ruch'],['lg-pos','zmiana pozycji']].concat(au.present?[['lg-cry','płacz'],['lg-voice','głos']]:[]).forEach(([c,t])=>{const s=bcalElem('span','');s.append(bcalElem('i',c),document.createTextNode(t));leg.append(s)});
  box.append(leg);return box;
}
function camSound(A){
  const au=A.audio,box=bcalElem('div','cam-sound');
  const cry=(au.events||[]).filter(e=>e.kind==='placz'&&!e.parent&&e.in!==false),voice=(au.events||[]).filter(e=>e.kind==='glos'&&e.in!==false);
  const t=bcalElem('div','cs-sline');
  const ep=[];cry.forEach(e=>{const l=ep[ep.length-1];if(l&&e.start-l.end<=180)l.end=e.start+e.dur;else ep.push({start:e.start,end:e.start+e.dur})});
  t.append(bcalElem('b','',ep.length?`Płacz: ${ep.length}× (${camNum(au.cryMin,1)} min)`:'Bez płaczu'),document.createTextNode(ep.length?' · '+ep.map(e=>camClock(e.start)).join(', '):''));
  box.append(t);
  const q=A.soothe;if(q&&q.list.length){const how={samo:'uspokoił się sam',rodzic:'przyszedł rodzic',karmienie:'karmienie'};
    box.append(bcalElem('div','cs-sline',(q.known?'Uspokajanie: ':'Czuwanie i płacz: ')+q.list.map(e=>`${camClock(e.start)} ${e.kind==='placz'?'płacz':'czuwanie'} ${e.min} min`+(e.how?` → ${how[e.how]}${e.how!=='samo'&&e.react!=null?(e.react<1?' od razu':` po ${e.react} min`):''}`:'')).join(' · ')))}
  if(voice.length)box.append(bcalElem('div','cs-sline muted',`Cichy głos (kwilenie): ${voice.length}×`));
  if(au.samples)box.append(bcalElem('div','cs-sline muted',`Próbki do odsłuchu (${au.samples}) są na stronie kamer w domu: Noce → ta noc → Dźwięk.`));
  return box;
}
/* mapa ruchu: cała noc / godziny, ta noc / zwykle / różnica, strefy łóżeczka */
const HEAT_PAL=[[0,[0,0,0,0]],[.15,[123,88,212,.35]],[.45,[154,124,232,.7]],[.7,[224,165,46,.85]],[1,[224,72,60,.95]]];
function heatColor(v){v=Math.max(0,Math.min(1,v));for(let k=1;k<HEAT_PAL.length;k++){const[a,ca]=HEAT_PAL[k-1],[b,cb]=HEAT_PAL[k];if(v<=b){const f=(v-a)/(b-a);return ca.map((x,j)=>x+(cb[j]-x)*f)}}return HEAT_PAL[HEAT_PAL.length-1][1]}
function camHeat(det,A){
  const box=bcalElem('div','hm');
  const h=det.heat,z=det.zones,slices=h.slices&&h.slices.hours||{},hours=Object.keys(slices);
  const avg=det.avgHeat;
  // przełączniki
  const seg=bcalElem('div','hm-seg');
  [['noc','Ta noc'],['zwykle','Zwykle (7 nocy)'],['roznica','Różnica']].forEach(([k,t])=>{if(k!=='noc'&&!avg)return;const b=bcalElem('button',camState.heatMode===k?'on':'',t);b.type='button';b.onclick=()=>{camState.heatMode=k;if(k!=='noc')camState.heatHour='all';drawCamSleep()};seg.append(b)});
  box.append(seg);
  const cv=document.createElement('canvas');cv.width=480;cv.height=270;cv.className='hm-cv';cv.setAttribute('role','img');
  const stage=bcalElem('div','hm-stage');stage.append(cv);
  // strefy jako obrys
  if(z&&z.defined&&z.cells){const ov=svgEl('svg',{viewBox:'0 0 16 9',class:'hm-zones',preserveAspectRatio:'none'});
    z.cells.forEach((zz,i)=>{if(!zz)return;const cx=i%16,cy=Math.floor(i/16);ov.append(svgEl('rect',{x:cx,y:cy,width:1,height:1,class:'hz z'+zz}))});
    const lab={};z.cells.forEach((zz,i)=>{if(!zz)return;(lab[zz]=lab[zz]||[]).push(i)});
    zoneLabelSpots(z.cells,lab,z.names).forEach(({x,y,name})=>{const t=svgEl('text',{x,y,class:'hz-t','text-anchor':'middle','dominant-baseline':'middle'});t.textContent=name;ov.append(t)});
    stage.append(ov)}
  box.append(stage);
  const draw=()=>{
    const ctx=cv.getContext('2d');ctx.clearRect(0,0,480,270);
    let data,w,hh,diff=false;
    if(camState.heatMode==='zwykle'&&avg){data=avg.data;w=80;hh=45}
    else if(camState.heatMode==='roznica'&&avg&&h.night80){data=h.night80.data.map((v,i)=>v-avg.data[i]);w=80;hh=45;diff=true}
    else if(camState.heatHour!=='all'&&slices[camState.heatHour]){data=slices[camState.heatHour];w=h.slices.w;hh=h.slices.h}
    else if(h.night80){data=h.night80.data;w=80;hh=45}
    else {data=h.small.data;w=h.small.w;hh=h.small.h;const mxs=Math.max(1,...data);data=data.map(v=>Math.round(255*Math.log1p(v)/Math.log1p(mxs)))}
    const cw=480/w,ch=270/hh;
    for(let y=0;y<hh;y++)for(let x=0;x<w;x++){const v=data[y*w+x];if(!v)continue;
      if(diff){const a=Math.min(1,Math.abs(v)/160);ctx.fillStyle=v>0?`rgba(224,72,60,${a*.9})`:`rgba(47,140,220,${a*.9})`}
      else{const c=heatColor(v/255);ctx.fillStyle=`rgba(${c[0]},${c[1]},${c[2]},${c[3]})`}
      ctx.fillRect(x*cw,y*ch,Math.ceil(cw),Math.ceil(ch))}
    cv.setAttribute('aria-label',camState.heatMode==='roznica'?'Różnica: czerwone — więcej ruchu niż zwykle, niebieskie — mniej':'Mapa ruchu w łóżeczku');
  };
  draw();
  // godziny: suwak + odtwarzanie
  if(hours.length&&camState.heatMode==='noc'){
    const ctl=bcalElem('div','hm-ctl');
    const play=bcalElem('button','hm-play','▶');play.type='button';play.setAttribute('aria-label','Odtwórz noc godzina po godzinie');
    const rng=document.createElement('input');rng.type='range';rng.min='0';rng.max=String(hours.length);rng.step='1';rng.className='hm-rng';
    const lab=bcalElem('span','hm-lab');
    const set=k=>{camState.heatHour=k===0?'all':hours[k-1];rng.value=String(k);lab.textContent=k===0?'cała noc':`${hours[k-1]}:00–${pad((+hours[k-1]+1)%24)}:00`;draw()};
    rng.setAttribute('aria-label','Godzina nocy');
    rng.oninput=()=>{stop();set(+rng.value)};
    let timer=null;const stop=()=>{if(timer){clearInterval(timer);timer=null;play.textContent='▶'}};
    play.onclick=()=>{if(timer){stop();return}play.textContent='❚❚';let k=+rng.value>=hours.length?1:(+rng.value)+1;set(k);timer=setInterval(()=>{k++;if(k>hours.length){stop();set(0);return}set(k)},800)};
    ctl.append(play,rng,lab);box.append(ctl);
    set(camState.heatHour==='all'?0:Math.max(0,hours.indexOf(camState.heatHour)+1));
  }
  // udział stref
  if(A&&A.zones){const zb=bcalElem('div','hm-zbars');const names=A.zones.names||['A','B','C','D'];
    A.zones.pct.forEach((p,k)=>{const row=bcalElem('div','hz-row');row.append(bcalElem('span','hz-n z'+(k+1),names[k]||'ABCD'[k]));const bar=bcalElem('div','hz-bar');const f=bcalElem('i','z'+(k+1));f.style.width=Math.max(0,Math.min(100,p))+'%';bar.append(f);row.append(bar,bcalElem('span','hz-p',camNum(p,0)+'%'));zb.append(row)});
    box.append(zb)}
  else box.append(bcalElem('p','chart-note','Strefy łóżeczka (np. góra, dół) narysujesz na stronie kamer w domu: Ruch → Strefy i czułość → pędzle A–D.'));
  return box;
}
function camRhythm(A){
  const c5=A.rhythm.curve5,n=c5.length,W=440,H=120,padL=8,padR=8,top=10,ph=78,pw=W-padL-padR,x=i=>padL+(i+.5)/n*pw,mx=Math.max(10,...c5),y=v=>top+ph-v/mx*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg cam-rh',role:'img','aria-label':'Aktywność co 5 minut i szczyty rytmu'});
  const s0=A.windowStart,xt=ts=>padL+(ts-s0)/(n*300)*pw;
  svg.append(svgEl('rect',{class:'rh-sleep',x:xt(A.sleepStart),y:top,width:Math.max(0,xt(A.sleepEnd)-xt(A.sleepStart)),height:ph,rx:6}));
  const pts=c5.map((v,i)=>`${x(i)},${y(v)}`).join(' ');
  svg.append(svgEl('polygon',{class:'rh-area',points:`${x(0)},${y(0)} ${pts} ${x(n-1)},${y(0)}`}),svgEl('polyline',{class:'rh-line',points:pts}));
  (A.rhythm.peaks||[]).forEach(pk=>{const d=svgEl('circle',{class:'rh-pk',cx:x(pk),cy:y(c5[pk]),r:3});const t=svgEl('title',{});t.textContent=`szczyt aktywności ${camClock(s0+pk*300)}`;d.append(t);svg.append(d)});
  let h0=new Date(s0*1000);h0.setMinutes(0,0,0);if(h0.getTime()<s0*1000)h0=new Date(h0.getTime()+3600000);
  for(let t=h0.getTime()/1000;t<=A.windowEnd;t+=3600){const d=new Date(t*1000);if(d.getHours()%2)continue;const lb=svgEl('text',{class:'axis-txt',x:xt(t),y:H-6,'text-anchor':'middle'});lb.textContent=pad(d.getHours());svg.append(lb)}
  const box=bcalElem('div','rh');box.append(svg);
  const txt=A.rhythm.cycleMin?`Aktywność wraca mniej więcej co ${A.rhythm.cycleMin} min (szczyty: ${(A.rhythm.peaks||[]).length})`+(A.rhythm.r>=.25?`, rytm wyraźny (r = ${camNum(A.rhythm.r,2)}).`:'.'):'Tej nocy brak wyraźnego rytmu aktywności.';
  box.append(bcalElem('p','chart-note',txt+' U niemowląt cykl snu trwa zwykle 40–60 min.'));
  return box;
}

/* ---------- wiele nocy: kobierzec i wpływ dnia ---------- */
function drawNightCarpet(){
  const host=$('nightCarpet');if(!host)return;const st=camState.stats;
  const ser=st&&st.series?st.series.filter(s=>s.carpet&&s.carpet.some(v=>v>=0)).slice(-21):[];
  if(ser.length<2){host.replaceChildren(bcalElem('p','empty','Kobierzec pojawi się po kilku nocach z kamery.'));return}
  const cols=Math.max(23,...ser.map(s=>s.carpet.length)),W=440,rowH=Math.min(16,Math.max(9,Math.floor(300/ser.length))),padL=46,top=6,H=top+ser.length*rowH+24,cw=(W-padL-6)/cols;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg carpet',role:'img','aria-label':'Aktywność w kolejnych nocach co 30 minut'});
  ser.forEach((s,r)=>{const yy=top+r*rowH;const d=s.night.split('-');const lb=svgEl('text',{class:'axis-txt',x:padL-6,y:yy+rowH*.72,'text-anchor':'end'});lb.textContent=`${d[2]}.${d[1]}`;svg.append(lb);
    s.carpet.forEach((v,k)=>{const rc=svgEl('rect',{x:padL+k*cw+.5,y:yy+.5,width:cw-1,height:rowH-1,rx:2,class:v<0?'cp-na':'cp'});if(v>=0)rc.style.fillOpacity=String(.08+Math.min(1,v/18)*.92);const t=svgEl('title',{});const m0=1110+k*30;t.textContent=`${d[2]}.${d[1]} ${pad(Math.floor(m0/60)%24)}:${pad(m0%60)} — `+(v<0?'brak danych':`${v} min z ruchem`);rc.append(t);svg.append(rc)})});
  for(let k=0;k<=cols;k+=3){const m0=1110+k*30;const t=svgEl('text',{class:'axis-txt',x:k===cols?W-1:padL+k*cw,y:H-8,'text-anchor':k===cols?'end':'middle'});t.textContent=`${pad(Math.floor(m0/60)%24)}:${pad(m0%60)}`;svg.append(t)}
  host.replaceChildren(svg,bcalElem('p','chart-note','Każdy wiersz to noc (od 18:30 do 8:00, do 17.11 do 6:00), każda kratka — pół godziny. Ciemniej = więcej minut z ruchem. Szare: brak danych albo dziecko poza łóżeczkiem. Pionowe pasy pokazują stałe pory pobudek, przesuwające się — zmianę rytmu.'));
}
function drawInfluence(){
  const host=$('nightInfluence');if(!host)return;const st=camState.stats;
  if(!st||!st.influence){host.replaceChildren(bcalElem('p','empty','Brak danych.'));return}
  const wrap=bcalElem('div','inf');
  st.influence.forEach(f=>{
    const card=bcalElem('div','inf-card');card.append(bcalElem('div','inf-h',f.label));
    if(f.status==='za-malo'){card.append(bcalElem('div','inf-wait',`Za mało nocy: ${f.n} z ${f.need} potrzebnych${f.type==='bin'?' w mniejszej grupie':''}.`));wrap.append(card);return}
    if(f.status==='brak-zmiennosci'){card.append(bcalElem('div','inf-wait','Prawie każdej nocy ta sama wartość — nie ma czego porównać.'));wrap.append(card);return}
    if(f.status==='wstepne')card.append(bcalElem('span','inf-tag','wstępne'));
    f.outcomes.forEach(o=>{
      const row=bcalElem('div','inf-row');let txt,cls='';
      if(f.type==='bin'){if(o.diff==null)return;const unit=o.unit==='h'?' h':o.unit==='min'?' min':'';const q=o.unit==="h"?1:0,dv=Number(o.diff.toFixed(q))||0,val=(dv>0?"+":"")+camNum(dv,q)+unit;
        txt=`${o.label}: ${val} z kąpielą`;const good=o.diff*o.better>0;cls=o.p<.1?(good?'good':'bad'):'flat';row.title=`${o.n1} nocy z kąpielą, ${o.n0} bez · p = ${camNum(o.p,2)}`}
      else{if(o.rho==null)return;const a=Math.abs(o.rho);const sila=a<.2?'brak zależności':a<.4?'słaba zależność':a<.6?'umiarkowana zależność':'silna zależność';
        txt=`${o.label}: ${sila}`+(a>=.2?(o.rho>0?' (więcej → więcej)':' (więcej → mniej)'):'');const good=o.rho*o.better>0;cls=o.p<.1&&a>=.2?(good?'good':'bad'):'flat';row.title=`ρ = ${camNum(o.rho,2)}, p = ${camNum(o.p,2)}, ${o.n} nocy`}
      row.classList.add(cls);row.append(bcalElem('i',''),bcalElem('span','',txt));card.append(row)});
    wrap.append(card)});
  host.replaceChildren(wrap,bcalElem('p','chart-note','Porównanie nocy po odjęciu ogólnego trendu (dziecko z wiekiem śpi inaczej). Zielony/czerwony: różnica wyraźna (p < 0,1), szary: w granicach przypadku. To zależność, nie przyczyna. Pokazujemy od 10 nocy w mniejszej grupie, do 20 — jako wstępne.'));
}
function camNightsChart(nights,sel){
  /* 5.12.0: godziny snu w łóżeczku (ciemniej: spokojny) zamiast „najdłuższego spokoju”, w który wpadało też puste łóżeczko */
  const W=440,H=200,padL=30,padR=8,padT=22,padB=30,pw=W-padL-padR,ph=H-padT-padB,sl=n=>(n.brief&&n.rating!=='brak-danych'?n.brief.sleepMin:0)/60,qt=n=>(n.brief?n.brief.quietMin:0)/60;
  const maxH=Math.max(8,Math.ceil(Math.max(...nights.map(sl))));
  const n=nights.length,slot=pw/n,bw=Math.min(24,slot*.62),y=h=>padT+ph-h/maxH*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg cam-nights',role:'img','aria-label':'Sen w łóżeczku w kolejnych nocach'});
  for(let g=0;g<=maxH;g+=maxH>8?4:2){const yy=y(g);svg.append(svgEl('line',{class:g===0?'wg-zero':'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:padL-5,y:yy+3,'text-anchor':'end'});t.textContent=g+'h';svg.append(t)}
  const ok=nights.filter(x=>sl(x)>0);
  nights.forEach((x,i)=>{
    const cx=padL+slot*(i+.5),hh=sl(x),top=y(hh),r=CAM_RATING[x.rating]||CAM_RATING['brak-danych'];
    const g=svgEl('g',{class:'cn-bar'+(x.night===sel?' sel':''),tabindex:'0',role:'button','aria-label':`Noc ${camNightLabel(x.night)}`});
    g.append(svgEl('rect',{x:cx-slot/2,y:padT,width:slot,height:ph,fill:'transparent'}));
    const b=svgEl('rect',{class:'cn-fill'+(hh?'':' cn-nodata'),x:cx-bw/2,y:top,width:bw,height:Math.max(2,y(0)-top),rx:Math.min(7,bw/2.4)});b.style.fill=r.c;b.style.fillOpacity=hh?'.45':'';g.append(b);
    if(hh){const q=svgEl('rect',{class:'cn-fill',x:cx-bw/2,y:y(qt(x)),width:bw,height:Math.max(1,y(0)-y(qt(x))),rx:Math.min(4,bw/4)});q.style.fill=r.c;g.append(q)}
    const lt=svgEl('text',{class:'wg-val',x:cx,y:top-5,'text-anchor':'middle'});lt.textContent=hh?camNum(hh,1):'–';g.append(lt);
    const ti=svgEl('title',{});ti.textContent=hh?`noc ${camNightLabel(x.night)}: sen ${camHM(x.brief.sleepMin)}, spokojny ${camHM(x.brief.quietMin)}, czuwanie ${camHM(x.brief.awakeMin)} — ${r.t}`:`noc ${camNightLabel(x.night)}: ${r.t}`;g.append(ti);
    const d=x.night.split('-');const xl=svgEl('text',{class:'axis-txt',x:cx,y:H-14,'text-anchor':'middle'});xl.textContent=n>10&&i%2?'':`${d[2]}.${d[1]}`;g.append(xl);
    g.addEventListener('click',()=>camSelect(x.night));g.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();camSelect(x.night)}});
    svg.append(g);
  });
  if(ok.length>1){const avg=ok.reduce((a,x)=>a+sl(x),0)/ok.length;svg.append(svgEl('line',{class:'cn-avg',x1:padL,x2:W-padR,y1:y(avg),y2:y(avg)}));const t=svgEl('text',{class:'axis-txt cn-avg-t',x:padL+4,y:padT-10,'text-anchor':'start'});t.textContent='- - średnio '+camNum(avg,1)+' h';svg.append(t)}
  const cap=svgEl('text',{class:'axis-txt',x:padL,y:H-2});cap.textContent='noc rozpoczęta w dniu · ciemniej: spokojny sen · kolor: ocena';svg.append(cap);
  return svg;
}

/* ============================================================================
   Waga — wykres SVG (pasma WHO + przyrost + pomiary)
   ============================================================================ */
async function saveWeight(){
  const grams=Number($('weightG').value)||0;const n=$('weightNotice');n.className='notice';
  if(grams<2000||grams>15000){n.className='notice error';n.textContent='Podaj wagę 2000–15000 g.';return}
  n.textContent='Zapisywanie…';
  await single('waga',document.querySelector('[data-action="w-save"]'),async()=>{
  try{const r=await request('/api/event',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({type:'WAGA',ml:String(grams),key:saveKey()})});n.className='notice ok';n.textContent=r.message||'Zapisano.';toast('Zapisano wagę');await refresh();refreshWeightCharts(true)}
  catch(e){n.className='notice error';n.textContent=e.message}
  });
}
/* ---------- Kąpiele: mini kalendarz (ostatnia + planowana co N dni) ---------- */
const BCAL_MONTHS=['styczeń','luty','marzec','kwiecień','maj','czerwiec','lipiec','sierpień','wrzesień','październik','listopad','grudzień'];
const BCAL_DOW=['Pn','Wt','Śr','Cz','Pt','So','Nd'];
const BCAL_DOW_SHORT=['nd','pn','wt','śr','cz','pt','sb'];
const bcalState={info:null,y:null,m:null};
function bcalParse(iso){const p=String(iso).split('-');return new Date(+p[0],+p[1]-1,+p[2])}
function bcalIso(y,m,d){return `${y}-${String(m+1).padStart(2,'0')}-${String(d).padStart(2,'0')}`}
function bcalShort(iso){const d=bcalParse(iso);return `${BCAL_DOW_SHORT[d.getDay()]} ${String(d.getDate()).padStart(2,'0')}.${String(d.getMonth()+1).padStart(2,'0')}`}
function bcalAgo(n){return n<=0?'dzisiaj':n===1?'wczoraj':`${n} dni temu`}
function bcalIn(n){return n<=0?'dzisiaj':n===1?'jutro':`za ${n} dni`}
function bcalElem(tag,cls,text){const e=document.createElement(tag);if(cls)e.className=cls;if(text!=null)e.textContent=text;return e}
async function renderBathCalendar(host){
  if(!host)return;
  if(!bcalState.info)host.replaceChildren(bcalElem('p','empty','Wczytywanie…'));
  try{
    const info=await request('/api/bath-calendar');
    bcalState.info=info;
    if(bcalState.y==null){const t=bcalParse(info.today);bcalState.y=t.getFullYear();bcalState.m=t.getMonth()}
    drawBathCalendar(host);
  }catch(e){host.replaceChildren(bcalElem('p','empty','Nie udało się wczytać kalendarza kąpieli.'))}
}
function drawBathCalendar(host){
  const info=bcalState.info;if(!info)return;
  const baths=new Set(info.dates||[]);
  const late=info.next!=null&&info.daysToNext<0;
  const due=info.next?(late?info.today:info.next):null; // zaległa kąpiel = „dziś”
  const root=bcalElem('div','bcal');

  const sum=bcalElem('div','bcal-sum');
  const a=bcalElem('div','bcal-pill');
  a.append(bcalElem('span','bcal-k','OSTATNIA'),
           bcalElem('span','bcal-v',info.last?bcalShort(info.last):'brak'),
           bcalElem('span','bcal-s',info.last?bcalAgo(info.daysSinceLast):'nie zapisano jeszcze kąpieli'));
  const b=bcalElem('div','bcal-pill'+(late?' late':''));
  let nv='—',ns='po pierwszej kąpieli';
  if(info.next){
    if(late){const n=-info.daysToNext;nv='dziś';ns=`zaległa o ${n} ${n===1?'dzień':'dni'}`}
    else{nv=bcalShort(info.next);ns=bcalIn(info.daysToNext)}
  }
  b.append(bcalElem('span','bcal-k',`NASTĘPNA · CO ${info.intervalDays} DNI`),bcalElem('span','bcal-v',nv),bcalElem('span','bcal-s',ns));
  sum.append(a,b);

  const nav=bcalElem('div','bcal-nav');
  const prev=bcalElem('button','bcal-arrow','‹');prev.type='button';prev.setAttribute('aria-label','Poprzedni miesiąc');
  const next=bcalElem('button','bcal-arrow','›');next.type='button';next.setAttribute('aria-label','Następny miesiąc');
  const shift=n=>{let m=bcalState.m+n,y=bcalState.y;if(m<0){m=11;y--}else if(m>11){m=0;y++}bcalState.m=m;bcalState.y=y;drawBathCalendar(host)};
  prev.addEventListener('click',()=>shift(-1));next.addEventListener('click',()=>shift(1));
  nav.append(prev,bcalElem('div','bcal-title',`${BCAL_MONTHS[bcalState.m]} ${bcalState.y}`),next);

  const grid=bcalElem('div','bcal-grid');
  BCAL_DOW.forEach(n=>grid.append(bcalElem('div','bcal-h',n)));
  const first=new Date(bcalState.y,bcalState.m,1);
  const lead=(first.getDay()+6)%7; // poniedziałek = 0
  const days=new Date(bcalState.y,bcalState.m+1,0).getDate();
  for(let i=0;i<lead;i++)grid.append(bcalElem('div','bcal-d bcal-e'));
  for(let d=1;d<=days;d++){
    const iso=bcalIso(bcalState.y,bcalState.m,d);
    let cls='bcal-d';
    if(baths.has(iso))cls+=' bath';
    else if(iso===due)cls+=' due'+(late?' late':'');
    if(iso===info.today)cls+=' today';
    const c=bcalElem('div',cls,String(d));
    if(baths.has(iso))c.title='Kąpiel';else if(iso===due)c.title=late?'Kąpiel zaległa':'Planowana kąpiel';
    grid.append(c);
  }

  const legend=bcalElem('div','bcal-legend');
  const lg=(cls,t)=>{const s=bcalElem('span','');const i=bcalElem('i',cls);s.append(i,document.createTextNode(t));return s};
  legend.append(lg('l-bath','kąpiel'),lg('l-due','planowana'),lg('l-today','dziś'));
  root.append(sum,nav,grid,legend);
  host.replaceChildren(root);
}
function bathCalendarCard(){
  const wrap=document.createElement('section');wrap.className='card hist-chart';wrap.style.marginTop='16px';
  wrap.append(bcalElem('div','eyebrow','Kąpiele'));
  const host=bcalElem('div','');host.style.marginTop='12px';wrap.append(host);
  renderBathCalendar(host);
  return wrap;
}
/* ---------- Kąpiel (tylko data) ---------- */
function openBath(){const inp=$('bathDate');const d=new Date();inp.value=`${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;const n=$('bathNotice');if(n){n.className='notice';n.textContent=''}show('bathModal')}
async function saveBath(){
  const val=$('bathDate').value;const n=$('bathNotice');if(n){n.className='notice'}
  if(!val||!/^\d{4}-\d{2}-\d{2}$/.test(val)){if(n){n.className='notice error';n.textContent='Wybierz datę kąpieli.'}return}
  if(n)n.textContent='Zapisywanie…';
  await single('kapiel',document.querySelector('[data-action="bath-save"]'),async()=>{
  try{const r=await request('/api/event',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({type:'KAPIEL',when:val+'T12:00',key:saveKey()})});if(n){n.className='notice ok';n.textContent=r.message||'Zapisano kąpiel.'}toast('Zapisano kąpiel');await refresh();setTimeout(()=>clearPanels(),600)}
  catch(e){if(n){n.className='notice error';n.textContent=e.message}}
  });
}
async function renderWeightChart(data){if(data===undefined)data=await loadWeightSeries();
  const host=$('weightChart');host.replaceChildren();
  const birthG=(state.data&&state.data.birthWeightG)||3080;
  let pts=((data&&data.points)||[]).filter(p=>p&&p.g>0).sort((a,b)=>a.day-b.day);
  const today=(state.data&&state.data.developmentDay>=0)?state.data.developmentDay:(pts.length?pts[pts.length-1].day:60);
  const maxDay=Math.max(today,pts.length?pts[pts.length-1].day:0,30);
  const W=440,H=250,padL=44,padR=14,padT=14,padB=28,plotW=W-padL-padR,plotH=H-padT-padB,step=Math.max(1,Math.round(maxDay/60));
  const bandPts=[];for(let d=0;d<=maxDay;d+=step)bandPts.push(Object.assign({d},expectedWeightBand(d)));if(bandPts[bandPts.length-1].d!==maxDay)bandPts.push(Object.assign({d:maxDay},expectedWeightBand(maxDay)));
  const gainPts=[];{const gEnd=Math.min(maxDay,GAIN_P2_END);for(let d=DISCHARGE_DAY;d<=gEnd;d+=step){const b=dischargeGainBand(d);if(b)gainPts.push({d,lo:b.lo,hi:b.hi})}if(gainPts.length&&gainPts[gainPts.length-1].d!==gEnd){const b=dischargeGainBand(gEnd);if(b)gainPts.push({d:gEnd,lo:b.lo,hi:b.hi})}}
  let maxG=0,minBand=1e9;bandPts.forEach(b=>{if(b.max>maxG)maxG=b.max;if(b.min<minBand)minBand=b.min});pts.forEach(p=>{if(p.g>maxG)maxG=p.g;if(p.g<minBand)minBand=p.g});gainPts.forEach(b=>{if(b.hi>maxG)maxG=b.hi;if(b.lo<minBand)minBand=b.lo});
  maxG=Math.ceil((maxG+300)/500)*500;const minG=Math.max(0,Math.floor((minBand-300)/500)*500);
  const x=d=>padL+(maxDay<=0?0:d/maxDay*plotW),y=g=>padT+plotH-(g-minG)/(maxG-minG)*plotH;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg'});
  const defs=svgEl('defs',{});defs.innerHTML=`<linearGradient id="wGrad" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#5aa06e"/><stop offset="1" stop-color="#3f5e9b"/></linearGradient>`;svg.append(defs);
  for(let i=0;i<=4;i++){const gv=minG+(maxG-minG)*i/4,yy=y(gv);svg.append(svgEl('line',{class:'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:4,y:yy+3});t.textContent=(gv/1000).toFixed(1)+'kg';svg.append(t)}
  for(let i=0;i<=4;i++){const dv=Math.round(maxDay*i/4),xx=x(dv);const t=svgEl('text',{class:'axis-txt',x:xx-8,y:H-8});t.textContent='d'+dv;svg.append(t)}
  if(gainPts.length>1){let gB='';gainPts.forEach((b,i)=>{gB+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.hi).toFixed(1)+' '});for(let i=gainPts.length-1;i>=0;i--)gB+='L'+x(gainPts[i].d).toFixed(1)+' '+y(gainPts[i].lo).toFixed(1)+' ';gB+='Z';svg.append(svgEl('path',{class:'gain-band',d:gB.trim()}));let lo='',hi='';gainPts.forEach((b,i)=>{lo+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.lo).toFixed(1)+' ';hi+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.hi).toFixed(1)+' '});svg.append(svgEl('path',{class:'gain-edge',d:lo.trim()}));svg.append(svgEl('path',{class:'gain-edge',d:hi.trim()}))}
  let bp='';bandPts.forEach((b,i)=>{bp+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.max).toFixed(1)+' '});for(let i=bandPts.length-1;i>=0;i--)bp+='L'+x(bandPts[i].d).toFixed(1)+' '+y(bandPts[i].min).toFixed(1)+' ';bp+='Z';svg.append(svgEl('path',{class:'exp-band',d:bp.trim()}));
  let mnp='',mxp='';bandPts.forEach((b,i)=>{mnp+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.min).toFixed(1)+' ';mxp+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.max).toFixed(1)+' '});svg.append(svgEl('path',{class:'exp-edge',d:mnp.trim()}));svg.append(svgEl('path',{class:'exp-edge',d:mxp.trim()}));
  let med='';bandPts.forEach((b,i)=>{med+=(i?'L':'M')+x(b.d).toFixed(1)+' '+y(b.med).toFixed(1)+' '});svg.append(svgEl('path',{class:'exp-line',d:med.trim()}));
  if(pts.length){let ap='';pts.forEach((p,i)=>{ap+=(i?'L':'M')+x(p.day).toFixed(1)+' '+y(p.g).toFixed(1)+' '});const pl=svgEl('path',{class:'act-line',d:ap.trim()});svg.append(pl);
    // animacja rysowania
    try{const len=pl.getTotalLength?pl.getTotalLength():600;pl.style.strokeDasharray=len;pl.style.strokeDashoffset=len;pl.getBoundingClientRect();pl.style.transition='stroke-dashoffset 1s ease';pl.style.strokeDashoffset=0}catch(e){}
    pts.forEach(p=>{const c=svgEl('circle',{class:'act-dot',cx:x(p.day),cy:y(p.g),r:3.6});const ti=svgEl('title',{});ti.textContent=`dzień ${p.day}: ${p.g} g`;c.append(ti);svg.append(c)})}
  host.append(svg);
  if(pts.length){const last=pts[pts.length-1],b=expectedWeightBand(last.day),diff=last.g-b.med;const stan=last.g<b.min?'poniżej 3. centyla — warto omówić z pediatrą':last.g>b.max?'powyżej 97. centyla — warto omówić z pediatrą':'w tym zakresie';
    setText('weightNote',`Ostatni pomiar: ${last.g} g (dzień ${last.day}). Zakres WHO od 3. do 97. centyla: ${b.min}–${b.max} g (mediana ${b.med} g, ${diff>=0?'+':''}${diff} g). Waga jest ${stan}.`)}
  else setText('weightNote','Brak pomiarów. Dodaj pierwszy — pojawi się na tle oczekiwanego zakresu WHO.');
}

/* Referencyjne pasmo dziennego przyrostu (g/dzień): 25-30 przez 0-3 mies.,
   15-20 przez 3-6 mies., potem 10-15. Zwraca {lo, hi} dla danego dnia życia. */
function gainBandPerDay(day){
  if(day<DISCHARGE_DAY)return null;
  if(day<GAIN_P1_END)return{lo:25,hi:30};
  if(day<GAIN_P2_END)return{lo:15,hi:20};
  return{lo:10,hi:15};
}
/* Przyrost wagi: trend TYGODNIOWY (g/dzień) wyliczony regresją liniową z ważeń
   z okna ±7 dni wokół każdego tygodnia życia. Pojedyncze ważenia mają błąd rzędu
   ±100 g (pora dnia, ubranie, karmienie), więc różnica dwóch kolejnych pomiarów
   daje "losowe piki" — trend z kilku pomiarów jest stabilny i czytelny. */
function wgClass(val,band){
  if(val<=0)return 'neg';
  if(!band)return 'ok';
  return val<band.lo?'low':(val>band.hi?'high':'ok');
}
async function loadWeightSeries(){try{return await request('/api/weight-series')}catch(e){return null}}
/* Odswiezanie strony wagi: przy wejsciu, po zapisie i gdy na hostingu zmieni sie dziennik (5.11.0: bez pytania co 10 s) —
   wykresy rysowane od nowa tylko gdy zmienily sie pomiary albo dzien (nowy tydzien zycia). */
async function refreshWeightCharts(force){
  const at=`${lastRev}|${isoDaysAgo(0)}`;
  if(!force&&state.weightSig&&state.weightAt===at)return;
  const d=await loadWeightSeries();if(!d)return;
  const sig=JSON.stringify([d.points,d.weeks,d.today]);
  if(!force&&sig===state.weightSig){state.weightAt=at;return}
  /* sygnature zapamietujemy dopiero PO udanym rysowaniu — blad nie blokuje kolejnej proby */
  state.weightSig=null;
  try{await renderWeightChart(d);await renderGainChart(d);renderCentile(force);state.weightSig=sig;state.weightAt=at}
  catch(e){console.error('wykres wagi',e)}
}
/* ============================================================================
   SPOSTRZEŻENIA (5.8.0) — /api/insights: co się zmieniło w tygodniu, zasypianie
   i pobudka, centyl wagi WHO, mleko z butelki na kg wagi
   ============================================================================ */
let _ins=null;
async function loadInsights(force){
  if(!force&&_ins&&Date.now()-_ins.t<60000)return _ins.p;
  const p=request('/api/insights');const c=_ins={t:Date.now(),p};
  p.catch(()=>{if(_ins===c)_ins=null});
  return p;
}
const insDm=s=>s?`${s.slice(8,10)}.${s.slice(5,7)}`:'';
const clockBed=m=>{const t=((720+m)%1440+1440)%1440;return `${Math.floor(t/60)}:${pad(t%60)}`};
const clockMid=m=>{const t=((m%1440)+1440)%1440;return `${Math.floor(t/60)}:${pad(t%60)}`};
const pctLabel=p=>p<1?'poniżej 1.':p>99?'powyżej 99.':Math.round(p)+'.';
function insFmt(v,kind,dec){
  if(v==null)return '—';
  switch(kind){case 'min':return fmtHM(Math.round(v));case 'ml':return Math.round(v)+' ml';case 'mlkg':return Math.round(v)+' ml/kg';
    case 'clockBed':return clockBed(Math.round(v));case 'clockWake':return clockMid(Math.round(v));default:return v.toFixed(dec).replace('.',',')}
}
function insDelta(r){
  if(r.cur==null)return{t:'brak danych w tym tygodniu',cls:'same'};
  if(r.prev==null)return{t:'brak danych z poprzedniego tygodnia',cls:'same'};
  const d=r.cur-r.prev,a=Math.abs(d),clock=r.kind==='clockBed'||r.kind==='clockWake';let t,same;
  if(r.kind==='min'||clock){same=Math.round(a)<1;t=clock?fmtHM(Math.round(a))+(d>0?' później':' wcześniej'):(d>0?'+':'−')+fmtHM(Math.round(a))}
  else if(r.kind==='ml'||r.kind==='mlkg'){same=Math.round(a)<1;t=(d>0?'+':'−')+Math.round(a)+(r.kind==='ml'?' ml':' ml/kg')}
  else{same=Number(a.toFixed(r.dec))===0;t=(d>0?'+':'−')+a.toFixed(r.dec).replace('.',',')}
  if(same)return{t:'bez zmian',cls:'same'};
  const big=clock?a>=30:(r.prev?a/Math.abs(r.prev):1)>=0.15;
  return{t,cls:big?'big':''};
}
/* 4. Co się zmieniło: ostatnie 7 pełnych dni wobec 7 wcześniejszych (średnio na dzień z wpisami) */
async function renderWeekChanges(){
  const host=$('weekChanges'),ok=latest('week');if(!host)return;
  let d;try{d=await loadInsights()}catch(e){if(ok())host.replaceChildren(bcalElem('p','empty',e.message));return}
  if(!ok())return;
  const w=d.week;setText('wkRange',`7 dni do ${insDm(w.cur.to)} wobec 7 dni do ${insDm(w.prev.to)}`);
  host.replaceChildren();
  if(!w.rows.length||!w.cur.active){host.append(bcalElem('p','empty','Za mało wpisów z ostatnich dwóch tygodni.'));return}
  // najpierw wyraźne zmiany (≥15%, pora snu ≥30 min), potem reszta — w stałej kolejności
  const rows=w.rows.map((r,i)=>({r,i,dl:insDelta(r)})).sort((a,b)=>(b.dl.cls==='big')-(a.dl.cls==='big')||a.i-b.i);
  const n=state.wkAll?rows.length:Math.max(5,rows.filter(x=>x.dl.cls==='big').length);
  rows.slice(0,n).forEach(({r,dl})=>{
    const el=bcalElem('div','wk-row');el.append(bcalElem('div','wk-l',r.label),bcalElem('div','wk-v',insFmt(r.cur,r.kind,r.dec)));
    const dd=bcalElem('div','wk-d');dd.append(bcalElem('span','wk-chip '+dl.cls,dl.t));
    if(r.prev!=null&&r.cur!=null&&dl.cls!=='same')dd.append(document.createTextNode('tydzień wcześniej: '+insFmt(r.prev,r.kind,r.dec)));
    el.append(dd);host.append(el);
  });
  if(rows.length>n||state.wkAll){const b=bcalElem('button','wk-more',state.wkAll?'Pokaż mniej':`Pokaż wszystkie (${rows.length})`);b.type='button';b.addEventListener('click',()=>{state.wkAll=!state.wkAll;renderWeekChanges()});host.append(b)}
  host.append(bcalElem('p','chart-note wg-foot','Średnio na dzień z wpisami; dzisiejszy, niepełny dzień nie jest liczony. Na górze zmiany o co najmniej 15% (pora zasypiania i pobudki: o 30 min).'+(w.prev.active<4?` Uwaga: w poprzednim tygodniu tylko ${w.prev.active} dni z wpisami.`:'')));
}
function insTile(k,v,sub,cls){const d=bcalElem('div','wg-stat'+(cls?' wg-'+cls:''));d.append(bcalElem('div','wg-k',k),bcalElem('div','wg-v',v),bcalElem('div','wg-s',sub));return d}
const sdWord=sd=>sd==null?'za mało nocy':sd<=30?'stała pora':sd<=60?'dość stała':'zmienna';
/* 6. Stałość pory zasypiania na noc i porannej pobudki (28 nocy) */
async function renderBedWake(){
  const host=$('bedWakeChart'),note=$('bedWakeNote'),ok=latest('bedWakeChart');if(!host)return;
  let d;try{d=await loadInsights()}catch(e){if(ok())host.replaceChildren(bcalElem('p','empty',e.message));return}
  if(!ok())return;host.replaceChildren();if(note)note.replaceChildren();
  const R=d.rhythm,days=[];for(let k=28;k>=1;k--)days.push(isoDaysAgo(k));
  const map=Object.fromEntries(R.nights.map(n=>[n.night,n])),ns=days.map(x=>map[x]).filter(Boolean);
  if(ns.length<2){host.append(bcalElem('p','empty','Za mało nocy z zapisanym snem (kamera, przyciski albo karmienia wieczorem i rano).'));return}
  const vals=ns.flatMap(n=>[n.bedMin,n.wakeMin!=null?n.wakeMin+720:null]).filter(v=>v!=null);
  const y0=Math.max(360,Math.floor((Math.min(...vals)-30)/60)*60),y1=Math.min(1440,Math.ceil((Math.max(...vals)+30)/60)*60);
  const W=440,H=290,padL=40,padR=8,padT=12,padB=30,pw=W-padL-padR,ph=H-padT-padB,slot=pw/days.length,bw=Math.max(3,Math.min(9,slot*.46));
  const Y=m=>padT+(Math.min(y1,Math.max(y0,m))-y0)/(y1-y0)*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg',role:'img','aria-label':'Pora zasypiania na noc i porannej pobudki, ostatnie 4 tygodnie'});
  const step=(y1-y0)>600?120:60;
  for(let m=y0;m<=y1;m+=step){const yy=Y(m);svg.append(svgEl('line',{class:'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:padL-5,y:yy+3,'text-anchor':'end'});t.textContent=clockBed(m);svg.append(t)}
  const l7=R.last7;
  if(l7.bed){const yy=Y(l7.bed.avg);svg.append(svgEl('line',{class:'bw-avg-bed',x1:padL+slot*21,x2:W-padR,y1:yy,y2:yy}))}
  if(l7.wake){const yy=Y(l7.wake.avg+720);svg.append(svgEl('line',{class:'bw-avg-wake',x1:padL+slot*21,x2:W-padR,y1:yy,y2:yy}))}
  days.forEach((day,i)=>{
    const n=map[day],cx=padL+slot*(i+.5);
    if(i%7===0||i===days.length-1){const t=svgEl('text',{class:'axis-txt',x:cx,y:H-14,'text-anchor':'middle'});t.textContent=insDm(day);svg.append(t)}
    if(!n)return;
    const yb=Y(n.bedMin);
    if(n.wakeMin!=null){const yw=Y(n.wakeMin+720);const bar=svgEl('rect',{class:'bw-bar',x:cx-bw/2,y:yb,width:bw,height:Math.max(2,yw-yb),rx:bw/2});svg.append(bar);
      const c2=svgEl('circle',{class:'bw-wake',cx,cy:yw,r:3.6});const t2=svgEl('title',{});t2.textContent=`pobudka ${n.wake} (${insDm(day)}→)`;c2.append(t2);svg.append(c2)}
    const c1=svgEl('circle',{class:'bw-bed',cx,cy:yb,r:3.6});const t1=svgEl('title',{});t1.textContent=`noc z ${insDm(day)}: zasnął ${n.bed}`+(n.wake?`, pobudka ${n.wake}, ${fmtHM(n.nightMin)} nocy`:'');c1.append(t1);svg.append(c1);
  });
  const cap=svgEl('text',{class:'axis-txt',x:padL,y:H-2});cap.textContent='noc zaczęta wieczorem w dniu';svg.append(cap);
  host.append(svg);
  const lg=bcalElem('div','bw-legend');const it=(c,t)=>{const s=bcalElem('span','');const i=bcalElem('i','');i.style.background=c;s.append(i,document.createTextNode(t));return s};
  lg.append(it('var(--sleep)','zaśnięcie na noc'),it('var(--sun)','pobudka rano'),it('color-mix(in srgb,var(--sleep) 30%,transparent)','noc'));host.append(lg);
  const p7=R.prev7,diff=(a,b)=>a&&b?Math.round(a.avg-b.avg):null,db=diff(l7.bed,p7.bed),dw=diff(l7.wake,p7.wake);
  const chg=(x)=>x==null?'':Math.abs(x)<5?' · jak tydzień wcześniej':` · ${fmtHM(Math.abs(x))} ${x>0?'później':'wcześniej'} niż tydzień wcześniej`;
  const grid=bcalElem('div','wg-stats');
  grid.append(
    insTile('Zasypianie · 7 dni',l7.bed?clockBed(l7.bed.avg):'—',l7.bed?(l7.bed.sd!=null?`±${l7.bed.sd} min · ${sdWord(l7.bed.sd)}`:'1 noc')+chg(db):'brak nocy'),
    insTile('Pobudka · 7 dni',l7.wake?clockMid(l7.wake.avg):'—',l7.wake?(l7.wake.sd!=null?`±${l7.wake.sd} min · ${sdWord(l7.wake.sd)}`:'1 noc')+chg(dw):'brak nocy'),
    insTile('Noc · 7 dni',l7.night?fmtHM(l7.night.avg):'—','od zaśnięcia do pobudki'));
  if(note)note.append(grid,bcalElem('p','chart-note wg-foot','Zaśnięcie na noc: pierwszy sen między 18:00 a 3:00, po którym w ciągu 6 h dziecko śpi łącznie co najmniej 3 h (wieczorna drzemka się nie liczy). Pobudka: koniec ostatniego snu zaczętego przed 8:00. „±” to typowe odchylenie od średniej: do 30 min — stała pora, 30–60 — dość stała, ponad 60 — zmienna. Kreski: średnia z ostatnich 7 nocy. Godziny pochodzą z kamery, a w noce bez kamery z przycisków albo z szacunku (karmienie + 60 min, karmienie − 30 min).'));
}
/* 7. Dokładny centyl wagi wg siatek WHO (chłopcy, metoda LMS) */
async function renderCentile(force){
  const host=$('centileChart'),note=$('centileNote'),ok=latest('centileChart');if(!host)return;
  let d;try{d=await loadInsights(force)}catch(e){if(ok())host.replaceChildren(bcalElem('p','empty',e.message));return}
  if(!ok())return;host.replaceChildren();if(note)note.replaceChildren();
  const c=d.centile,pts=c.points;
  if(pts.length<2){host.append(bcalElem('p','empty','Dodaj pomiar wagi — pojawi się jego centyl na tle siatek WHO.'));return}
  const last=pts[pts.length-1],maxDay=Math.max(35,last.day+10);
  const W=440,H=260,padL=12,padR=30,padT=12,padB=30,pw=W-padL-padR,ph=H-padT-padB;
  const X=day=>padL+day/maxDay*pw,Y=z=>padT+(3-Math.max(-3,Math.min(3,z)))/6*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg',role:'img','aria-label':'Centyl wagi według siatek WHO'});
  const zl=Object.fromEntries(c.lines.map(l=>[l.pct,l.z]));
  svg.append(svgEl('rect',{class:'ct-band',x:padL,y:Y(zl[85]),width:pw,height:Y(zl[15])-Y(zl[85])}));
  c.lines.forEach(l=>{const yy=Y(l.z);svg.append(svgEl('line',{class:l.pct===50?'ct-mid':'ct-line',x1:padL,x2:padL+pw,y1:yy,y2:yy}));const t=svgEl('text',{class:'ct-lbl',x:padL+pw+4,y:yy+3});t.textContent=l.pct;svg.append(t)});
  for(let m=1;m*30.4375<=maxDay;m++){const xx=X(m*30.4375);svg.append(svgEl('line',{class:'grid',x1:xx,x2:xx,y1:padT,y2:padT+ph}));const t=svgEl('text',{class:'axis-txt',x:xx,y:H-14,'text-anchor':'middle'});t.textContent=m+' mies.';svg.append(t)}
  svg.append(svgEl('polyline',{class:'ct-path',points:pts.map(p=>`${X(p.day).toFixed(1)},${Y(p.z).toFixed(1)}`).join(' ')}));
  pts.forEach(p=>{const dot=svgEl('circle',{class:p.birth?'ct-birth':'ct-dot',cx:X(p.day),cy:Y(p.z),r:p.birth?4.2:3.6});const t=svgEl('title',{});t.textContent=`${p.birth?'urodzenie':insDm(p.date)}: ${p.g} g — ${pctLabel(p.pct)} centyl (z ${String(p.z).replace('.',',')})`;dot.append(t);svg.append(dot)});
  const cap=svgEl('text',{class:'axis-txt',x:padL,y:H-2});cap.textContent='wiek; linie: centyle 3, 15, 50, 85, 97';svg.append(cap);
  host.append(svg);
  const ref=c.ref4w,dp=ref?Math.round(last.pct-ref.pct):null,dd=ref?last.day-ref.day:null;
  const grid=bcalElem('div','wg-stats');
  grid.append(
    insTile('Teraz',pctLabel(last.pct)+' centyl',`${last.g} g · ${insDm(last.date)}`),
    insTile('Przy urodzeniu',pctLabel(c.birth.pct)+' centyl',`${c.birth.g} g`),
    insTile(`Zmiana · ${dd!=null?dd+' dni':'4 tyg.'}`,dp==null?'—':(dp>0?'+':dp<0?'−':'±')+Math.abs(dp)+' '+repPlural(Math.abs(dp),'centyl','centyle','centyli'),ref?`od ${pctLabel(ref.pct)} (${insDm(ref.date)})`:'za mało ważeń'));
  if(note)note.append(grid,bcalElem('p','chart-note wg-foot',`Centyl mówi, ile procent zdrowych chłopców w tym wieku waży mniej (siatki WHO 2006). Ważny jest kierunek: dzieci zwykle trzymają się swojego kanału między liniami. Wyraźne zejście w dół (np. przecięcie dwóch linii, z okolic 50. poniżej 15.) albo długi spadek to powód, by zapytać pediatrę. Pojedyncze ważenie na innej wadze lub w ubraniu może przesunąć punkt o kilka centyli.${c.beyond24m?' Po 2. roku życia tabela kończy się na 24 miesiącach.':''}`));
}
/* 10. Mleko z butelki na kg wagi na dobę (28 dni) */
async function renderMilkKg(){
  const host=$('milkKgChart'),note=$('milkKgNote'),ok=latest('milkKgChart');if(!host)return;
  let d;try{d=await loadInsights()}catch(e){if(ok())host.replaceChildren(bcalElem('p','empty',e.message));return}
  if(!ok())return;host.replaceChildren();if(note)note.replaceChildren();
  const m=d.milkKg,rows=m.days;
  if(!rows.some(r=>r.mlKg!=null)){host.append(bcalElem('p','empty','Brak butelek z ostatnich 4 tygodni.'));return}
  const top=Math.max(...rows.map(r=>Math.max(r.mlKg||0,r.ref||0)));const yMax=Math.ceil((top+15)/25)*25;
  const W=440,H=250,padL=32,padR=8,padT=14,padB=30,pw=W-padL-padR,ph=H-padT-padB,slot=pw/rows.length,bw=Math.max(3,Math.min(12,slot*.6));
  const Y=v=>padT+ph-v/yMax*ph;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg',role:'img','aria-label':'Mleko z butelki w ml na kg wagi na dobę'});
  const st=yMax>150?50:25;
  for(let v=0;v<=yMax;v+=st){const yy=Y(v);svg.append(svgEl('line',{class:v===0?'wg-zero':'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:padL-5,y:yy+3,'text-anchor':'end'});t.textContent=v;svg.append(t)}
  let path='';
  rows.forEach((r,i)=>{
    const cx=padL+slot*(i+.5);
    if(r.ref){const x0=padL+slot*i,x1=x0+slot,yy=Y(r.ref);path+=`${path?'L':'M'}${x0.toFixed(1)},${yy.toFixed(1)}L${x1.toFixed(1)},${yy.toFixed(1)}`}
    if(r.mlKg!=null){const yy=Y(r.mlKg);const b=svgEl('rect',{class:'mk-bar',x:cx-bw/2,y:yy,width:bw,height:Y(0)-yy,rx:Math.min(5,bw/2.4)});const t=svgEl('title',{});t.textContent=`${insDm(r.date)}: ${r.ml} ml z butelki (${r.bottles}×) przy ok. ${String(r.kg).replace('.',',')} kg = ${r.mlKg} ml/kg`+(r.breastMin?`; pierś ${r.breastMin} min (nie wliczona)`:'');b.append(t);svg.append(b)}
    if(r.breastMin>0)svg.append(svgEl('circle',{class:'mk-breast',cx,cy:Y(0)+6,r:2.4}));
    if(i%7===0||i===rows.length-1){const t=svgEl('text',{class:'axis-txt',x:cx,y:H-10,'text-anchor':'middle'});t.textContent=insDm(r.date);svg.append(t)}
  });
  if(path)svg.append(svgEl('path',{class:'mk-ref',d:path,fill:'none'}));
  host.append(svg);
  const lg=bcalElem('div','mk-legend');const it=(c,t)=>{const s=bcalElem('span','');const i=bcalElem('i','');i.style.background=c;s.append(i,document.createTextNode(t));return s};
  lg.append(it('var(--milk)','ml/kg z butelki'),it('var(--feed)','tego dnia była też pierś'),it('var(--acc)','orientacyjnie przy samej butelce'));host.append(lg);
  const grid=bcalElem('div','wg-stats');
  grid.append(
    insTile('Średnio · 7 dni',m.avg7!=null?m.avg7+' ml/kg':'—',m.avgMl7!=null?`${m.avgMl7} ml na dzień`:''),
    insTile('Orientacyjnie',m.ref?m.ref+' ml/kg':'—','przy karmieniu tylko butelką'),
    insTile('Waga do obliczeń',m.kgNow?String(m.kgNow).replace('.',',')+' kg':'—',m.breastDays7?`pierś w ${m.breastDays7} z 7 dni`:'bez piersi w 7 dniach'));
  if(note)note.append(grid,bcalElem('p','chart-note wg-foot','Liczone tylko z butelek (wszystkie rodzaje mleka). Ilości z piersi nie da się zmierzyć, więc w dni z piersią liczba jest niższa niż to, co dziecko naprawdę zjadło. Linia orientacyjna dotyczy karmienia wyłącznie mlekiem modyfikowanym: ok. 150 ml/kg do 3. miesiąca, 120 w 3.–6., 100 w 6.–12. Każde dziecko je inaczej — o tym, czy je dość, mówią przede wszystkim przyrost wagi i mokre pieluchy. Waga między ważeniami jest szacowana liniowo.'));
}

/* Przyrost wagi: SLUPEK NA KAZDY TYDZIEN zycia (bez dziur), liczony na serwerze
   (/api/weight-series -> weeks): trend z wazen w oknie +-7 dni, przy malej liczbie wazen okno
   jest poszerzane albo wartosc wynika z dwoch najblizszych wazen — taki tydzien to "szacunek". */
async function renderGainChart(data){
  if(data===undefined)data=await loadWeightSeries();
  const host=$('weightGainChart');if(!host)return;host.replaceChildren();
  const note=$('weightGainNote');if(note)note.replaceChildren();
  const birthG=(data&&data.birthWeightG)||(state.data&&state.data.birthWeightG)||3080;
  const ws=((data&&data.points)||[]).filter(p=>p&&p.g>0).sort((a,b)=>a.day-b.day);
  if(ws.length<1){host.append(bcalElem('p','empty','Dodaj pomiar wagi, aby zobaczyć tygodniowy przyrost.'));return}
  const pts=ws.slice();if(pts[0].day>0)pts.unshift({day:0,g:birthG,date:''});
  const lastDay=pts[pts.length-1].day;
  let weeks=((data&&data.weeks)||[]).map(w=>({k:w.k,val:w.gPerDay,band:w.band,partial:w.partial,est:w.estimated,from:w.dateFrom,to:w.dateTo,n:w.points}));
  weeks=weeks.slice(-14);
  if(!weeks.length){host.append(bcalElem('p','empty','Pierwszy słupek pojawi się po pierwszym pełnym tygodniu życia z ważeniem.'));return}
  if(!weeks.some(w=>w.val!=null)){host.append(bcalElem('p','empty','Za mało pomiarów w odstępie kilku dni, aby policzyć przyrost. Zważ dziecko ponownie za kilka dni.'));return}
  const vals=weeks.filter(w=>w.val!=null).map(w=>w.val);
  const bandHi=Math.max(...weeks.map(w=>w.band?w.band.hi:0));
  let yMax=Math.max(bandHi,...vals)+6;yMax=Math.ceil(yMax/10)*10;
  let yMin=Math.min(0,...vals);yMin=yMin<0?Math.floor((yMin-4)/10)*10:0;
  const W=440,H=262,padL=34,padR=10,padT=16,padB=34,plotW=W-padL-padR,plotH=H-padT-padB;
  const n=weeks.length,slot=plotW/n,bw=Math.min(30,slot*.62);
  const y=v=>padT+plotH-(v-yMin)/(yMax-yMin)*plotH;
  const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,class:'weight-svg wg-svg',role:'img','aria-label':'Tygodniowy przyrost wagi w gramach na dzień'});
  const stepG=(yMax-yMin)>60?20:10;
  for(let g=yMin;g<=yMax;g+=stepG){const yy=y(g);svg.append(svgEl('line',{class:g===0?'wg-zero':'grid',x1:padL,y1:yy,x2:W-padR,y2:yy}));const t=svgEl('text',{class:'axis-txt',x:padL-6,y:yy+3,'text-anchor':'end'});t.textContent=g;svg.append(t)}
  const dm=s=>s?s.slice(8,10)+'.'+s.slice(5,7):'';
  weeks.forEach((w,i)=>{
    const cx=padL+slot*(i+0.5);
    if(w.band){const r=svgEl('rect',{class:'wg-band',x:cx-slot/2+1,y:y(w.band.hi),width:slot-2,height:Math.max(2,y(w.band.lo)-y(w.band.hi)),rx:4});svg.append(r)}
    if(w.val==null){const t=svgEl('text',{class:'wg-none',x:cx,y:y(0)-5,'text-anchor':'middle'});t.textContent='–';svg.append(t)}
    else{
      const cls=wgClass(w.val,w.band),top=Math.min(y(w.val),y(0)),h=Math.max(2,Math.abs(y(w.val)-y(0)));
      const bar=svgEl('rect',{class:'wg-bar wg-'+cls+(w.partial?' wg-part':'')+(w.est?' wg-est':''),x:cx-bw/2,y:top,width:bw,height:h,rx:Math.min(7,bw/2.4)});
      const ti=svgEl('title',{});ti.textContent=`tydzień ${w.k} (${dm(w.from)}–${dm(w.to)}): ${w.val} g/dzień`+(w.band?` (norma ${w.band.lo}–${w.band.hi})`:'')+(w.est?' — szacunek, mało ważeń w tym tygodniu':'')+(w.partial?' — tydzień w toku':'');bar.append(ti);svg.append(bar);
      const lt=svgEl('text',{class:'wg-val',x:cx,y:w.val>=0?top-5:top+h+11,'text-anchor':'middle'});lt.textContent=w.val;svg.append(lt);
    }
    const xl=svgEl('text',{class:'axis-txt',x:cx,y:H-16,'text-anchor':'middle'});xl.textContent='t'+w.k;svg.append(xl);
  });
  const cap=svgEl('text',{class:'axis-txt',x:padL,y:H-3});cap.textContent='tydzień życia';svg.append(cap);
  host.append(svg);
  const lg=bcalElem('div','wg-legend');
  const it=(cls,t)=>{const s=bcalElem('span','');s.append(bcalElem('i',cls),document.createTextNode(t));return s};
  lg.append(it('l-ok','w normie'),it('l-low','poniżej normy'),it('l-high','powyżej normy'),it('l-band','zakres normy'));
  if(weeks.some(w=>w.est))lg.append(it('l-est','szacunek (mało ważeń)'));
  host.append(lg);

  // kafelki podsumowania
  const last=pts[pts.length-1],prev=pts.length>1?pts[pts.length-2]:null;
  const sinceBirth=lastDay>0?Math.round((last.g-birthG)/lastDay):null;
  const rc=data&&data.recent;const r14=rc?rc.gPerDay:null;
  const bandNow=rc&&rc.band?rc.band:gainBandPerDay(lastDay);
  const tile=(k,v,sub,cls)=>{const d=bcalElem('div','wg-stat'+(cls?' wg-'+cls:''));d.append(bcalElem('div','wg-k',k),bcalElem('div','wg-v',v),bcalElem('div','wg-s',sub));return d};
  const grid=bcalElem('div','wg-stats');
  grid.append(
    tile('Od urodzenia',sinceBirth==null?'—':`${sinceBirth} g/dzień`,`${last.g-birthG>=0?'+':''}${Math.round(last.g-birthG)} g w ${lastDay} dni`,''),
    tile('Ostatnie 2 tygodnie',r14==null?'—':`${r14} g/dzień`,(bandNow?`norma ${bandNow.lo}–${bandNow.hi} g`:'trend z ważeń')+(rc&&rc.estimated?' · szacunek':''),r14==null?'':wgClass(r14,bandNow)),
    tile('Ostatnie ważenie',`${Math.round(last.g)} g`,prev&&prev.day<last.day?`${last.g-prev.g>=0?'+':''}${Math.round(last.g-prev.g)} g po ${last.day-prev.day} ${last.day-prev.day===1?'dniu':'dniach'}`:'',''));
  if(note){note.append(grid,bcalElem('p','chart-note wg-foot','Słupek jest liczony dla każdego tygodnia życia jako trend z ważeń (pojedyncze ważenia różnią się nawet o 100 g). Gdy w tygodniu było mało ważeń, wartość jest szacowana z sąsiednich pomiarów — słupek jest wtedy jaśniejszy.'))}
}

/* ============================================================================
   Formularz karmienia / odciągania
   ============================================================================ */
/* Rodzaj mleka jako 2 niezalezne checkboxy: mozna zaznaczyc oba (=> Mieszane). */
function toggleMilkKind(which){
  if(which==='mother')state.milkMother=!state.milkMother;
  else state.milkModified=!state.milkModified;
  refreshMilkKindButtons();
}
function refreshMilkKindButtons(){
  const bm=$('milkMother'),bx=$('milkModified');
  if(bm){bm.classList.toggle('sel',!!state.milkMother);bm.setAttribute('aria-pressed',state.milkMother?'true':'false')}
  if(bx){bx.classList.toggle('sel',!!state.milkModified);bx.setAttribute('aria-pressed',state.milkModified?'true':'false')}
  refreshMilkAmountUi();
}
/* Przelacza tryb wyboru ilosci:
   - oba rodzaje zaznaczone (mieszane) => dwa male pola (matki/modyfikowane) + popover,
   - jeden rodzaj => pojedynczy suwak (#mlField),
   - brak rodzaju => oba pola ukryte. */
function refreshMilkAmountUi(){
  const both=state.milkMother&&state.milkModified;
  const one=(state.milkMother||state.milkModified)&&!both;
  const mlField=$('mlField'),dual=$('dualMlField');
  if(mlField)mlField.classList.toggle('hidden',!one);
  if(dual)dual.classList.toggle('hidden',!both);
  if(both)syncDualLabels();
}
/* Aktualizuje etykiety dwoch pol + sume dla trybu mieszanego. */
function syncDualLabels(){
  setText('mlMotherVal',`${state.milkMotherMl} ml`);
  setText('mlModifiedVal',`${state.milkModifiedMl} ml`);
  setText('dualMlSum',`Razem ${(+state.milkMotherMl||0)+(+state.milkModifiedMl||0)} ml`);
}
function updateBottle(){const o=state.bottleOpen;$('extraMilkOptions').classList.toggle('hidden',!o);$('bottleToggle').textContent=o?'− Ukryj butelkę':'＋ Dodaj butelkę';if(o)refreshMilkAmountUi()}
function openForm(date){
  state.saveKey=saveKey();
  state.pumpMode=false;state.editFeedLine=null;state.editMilkHad=false;
  $('milkRemoveBtn').classList.add('hidden');
  ['timeField','nudgeBox','quickNotice','bottleToggle','nursingBox'].forEach(id=>$(id).classList.remove('hidden'));
  setText('extraTitle','Rodzaj mleka (możesz zaznaczyć oba → Mieszane)');$('kindField').classList.remove('hidden');$('mlField').querySelector('label').innerHTML='Ilość mleka';
  setText('formTitle',date?`Karmienie · ${dateLabel(date)}`:'Nowe karmienie');
  $('entryTime').value=date?`${date}T12:00`:dateTimeInput(state.data&&state.data.nowIso);
  const d=state.data||{};const mn=d.milkMinMl||20,mx=d.milkMaxMl||300,st=d.milkStepMl||10,dv=d.milkDefaultMl||60;
  $('milkMl').min=mn;$('milkMl').max=mx;$('milkMl').step=st;$('milkMl').value=dv;
  $('piersL').value=0;$('piersR').value=0;state.bottleOpen=false;
  state.milkMother=true;state.milkModified=false;
  state.milkMotherMl=dv;state.milkModifiedMl=dv;
  refreshMilkKindButtons();updateBottle();
  setText('milkAmount',`${$('milkMl').value} ml`);setText('formNotice','');openFormModal();
}
/* Edycja istniejacego karmienia: prefill czasem i mlekiem sparowanym (ten sam czas).
   feed = wpis KARMIENIE (z lineIndex), milks = TABLICA sparowanych wierszy MLEKO_* (0..2).
   Mleko mieszane = dwa wiersze (MLEKO_MATKI + MLEKO_MODYFIKOWANE); stare MLEKO_MIESZANE
   (jeden wiersz) mapujemy na oba rodzaje z ta sama iloscia (podpowiedz do rozbicia). */
function openEditFeeding(feed, milks){
  milks=Array.isArray(milks)?milks:(milks?[milks]:[]);
  state.pumpMode=false;state.editFeedLine=feed.lineIndex;state.editMilkHad=milks.length>0;
  // Edytujemy mleko + godzine. Minuty piersi zostaja bez zmian — ukrywamy to pole.
  ['timeField','nudgeBox','bottleToggle'].forEach(id=>$(id).classList.remove('hidden'));
  $('nursingBox').classList.add('hidden');$('quickNotice').classList.add('hidden');
  setText('formTitle','Edytuj karmienie');
  setText('extraTitle','Rodzaj mleka (możesz zaznaczyć oba → Mieszane)');
  $('kindField').classList.remove('hidden');$('mlField').querySelector('label').innerHTML='Ilość mleka';
  // czas z wpisu
  const day=feed.date||state.activeDay||isoDaysAgo(0);   // 5.11.0: dzień z samego wpisu, a nie ostatnio oglądany
  $('entryTime').value=`${day}T${(feed.time||'12:00')}`;
  const d=state.data||{};const mn=d.milkMinMl||20,mx=d.milkMaxMl||300,st=d.milkStepMl||10,dv=d.milkDefaultMl||60;
  $('milkMl').min=mn;$('milkMl').max=mx;$('milkMl').step=st;
  // Rozbij wiersze mleka na dwie ilosci.
  let motherMl=0,modifiedMl=0,mixedMl=0;
  milks.forEach(m=>{const t=m.type;const v=+m.ml||0;
    if(t==='MLEKO_MATKI')motherMl+=v;else if(t==='MLEKO_MODYFIKOWANE')modifiedMl+=v;else if(t==='MLEKO_MIESZANE')mixedMl+=v;else motherMl+=v;});
  if(mixedMl>0){ // stary jednowierszowy zapis: pokaz jako oba rodzaje z ta sama iloscia
    if(motherMl===0)motherMl=mixedMl; if(modifiedMl===0)modifiedMl=mixedMl;
  }
  state.milkMother=motherMl>0;state.milkModified=modifiedMl>0;
  if(!milks.length){state.milkMother=true;state.milkModified=false}
  state.milkMotherMl=motherMl>0?motherMl:dv;
  state.milkModifiedMl=modifiedMl>0?modifiedMl:dv;
  // Suwak pojedynczego rodzaju pokazuje ilosc aktywnego rodzaju.
  $('milkMl').value=state.milkModified&&!state.milkMother?state.milkModifiedMl:state.milkMotherMl;
  // Butelka rozwinieta gdy mleko istnieje; przycisk "Usun mleko" tylko gdy mleko bylo
  state.bottleOpen=milks.length>0;refreshMilkKindButtons();updateBottle();
  $('milkRemoveBtn').classList.toggle('hidden',!milks.length);
  setText('milkAmount',`${$('milkMl').value} ml`);setText('formNotice','');openFormModal();
}
function nudge(min){const i=$('entryTime');const d=new Date(i.value);if(Number.isNaN(d.getTime()))return;d.setMinutes(d.getMinutes()+min);i.value=dateTimeInput(d)}

/* ============================================================================
   API akcje
   ============================================================================ */
let lastFull=0,lastRev=null,refreshing=null,refreshAgain=false;
/* C4 (5.5.0): jedno odswiezenie naraz. Prosba w trakcie trwajacego odswiezenia wykona sie raz
   zaraz po nim — starsza odpowiedz nigdy nie nadpisze nowszej. */
function refresh(){
  if(refreshing){refreshAgain=true;return refreshing}
  refreshing=(async()=>{
    do{
      refreshAgain=false;lastFull=Date.now();
      try{render(await request('/api/status'))}
      catch(e){toast(e.message,'err')}
    }while(refreshAgain);
    refreshing=null;
  })();
  return refreshing;
}
/* 5.11.0: drugi dotyk w trakcie zapisu jest pomijany (przycisk działa znów po odpowiedzi serwera) */
const _busy={};
async function single(name,btn,fn){
  if(_busy[name])return false;_busy[name]=true;if(btn)btn.disabled=true;
  try{return await fn()}finally{_busy[name]=false;if(btn)btn.disabled=false}
}
async function postEvent(type,ml=0){
  return single('event',null,async()=>{
    try{await request('/api/event',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({type,ml:String(ml),key:saveKey()})});await refresh();return true}
    catch(e){toast(e.message,'err');return false}
  });
}

/* ---------- Wspomnienia (v4): raport dnia + kalendarz ---------- */
const memFmtMin=m=>{if(!m&&m!==0)return '-';const h=Math.floor(m/60),mm=m%60;return h?`${h}h ${mm}min`:`${mm}min`};
function memAgg(es){
  const s={feedingCount:0,milkMl:0,motherMilkMl:0,modifiedMilkMl:0,mixedMilkMl:0,piersLeftMin:0,piersRightMin:0,vitaminD:false,weightG:0,bathCount:0,sleepDayMin:0,sleepNightMin:0,napCount:0};
  const spans=[];let wt='';
  (es||[]).forEach(e=>{const t=e.type||'';
    if(t==='KARMIENIE'){s.feedingCount++;s.piersLeftMin+=e.piersLeftMin||0;s.piersRightMin+=e.piersRightMin||0}
    else if(t.startsWith('MLEKO')){s.milkMl+=e.ml||0;if(t==='MLEKO_MATKI')s.motherMilkMl+=e.ml||0;else if(t==='MLEKO_MODYFIKOWANE')s.modifiedMilkMl+=e.ml||0;else if(t==='MLEKO_MIESZANE')s.mixedMilkMl+=e.ml||0}
    else if(t==='WITAMINA_D')s.vitaminD=true;
    else if(t==='WAGA'){if((e.time||'')>=wt){wt=e.time||'';s.weightG=e.ml||0}}
    else if(t==='KAPIEL')s.bathCount++;
  });
  return {summary:s,sleepSpans:spans,entries:(es||[]).slice().sort((a,b)=>(a.time||'').localeCompare(b.time||''))};
}
/* Sen dla pocztówki/wspomnień: z sesji obejmujących sąsiednie doby (noc przez północ), bez wartości > 24 h. */
async function memApplySleep(r,date){
  try{
    const ses=await loadSleep();
    const per=sleepPerDay(ses)[date]||{day:0,night:0,naps:0};
    const fm=m=>`${pad(Math.floor(m/60)%24)}:${pad(m%60)}`;
    r.summary.sleepDayMin=per.day;r.summary.sleepNightMin=per.night;r.summary.napCount=per.naps;
    r.sleepSpans=sleepSpansForDate(ses,date).map(x=>({from:fm(x.a),to:x.b>=1440?'24:00':fm(x.b),min:x.b-x.a}));
  }catch(e){}
  return r;
}
async function openMemory(){
  show('memoryModal');
  const datesHost=$('memoryDates'),rep=$('memoryReport');
  datesHost.replaceChildren();rep.replaceChildren();
  const cal=(state.data&&state.data.calendar)||[];
  const dates=cal.map(c=>c.date).filter(Boolean);
  dates.forEach(ds=>{
    const b=document.createElement('button');b.type='button';b.className='mem-chip';b.dataset.date=ds;b.textContent=dateLabel(ds);
    b.addEventListener('click',()=>renderMemoryReport(ds));
    datesHost.append(b);
  });
  const inp=document.createElement('input');inp.type='date';inp.className='mem-date-in';inp.setAttribute('aria-label','Wybierz dzień');
  inp.addEventListener('change',()=>{if(inp.value)renderMemoryReport(inp.value)});
  datesHost.append(inp);
  renderMemoryReport(dates.length?dates[0]:(state.data&&state.data.nowIso?state.data.nowIso.slice(0,10):''));
}

function memShowPreview(date,r){
  document.querySelectorAll('#memoryDates .mem-chip').forEach(c=>c.classList.toggle('on',c.dataset.date===date));
  const img=$('pcPreview'),sk=$('pcSkel');if(!img)return;
  try{img.src=memPostcard(date,r);img.hidden=false;if(sk)sk.hidden=true}catch(e){img.hidden=true;if(sk){sk.hidden=false;sk.textContent='Nie udało się wygenerować podglądu.'}}
}
async function renderMemoryReport(date){
  const rep=$('memoryReport');if(!rep)return;rep.replaceChildren();
  const wait=document.createElement('p');wait.className='hint';wait.textContent='Ładowanie...';rep.append(wait);
  let r;try{r=memAgg(await entriesFor(date).catch(()=>[]));const ti=(state.data&&state.data.nowIso||'').slice(0,10);r.dayOfLife=ti?((state.data&&state.data.developmentDay||0)-Math.round((new Date(ti)-new Date(date))/86400000)):null}catch(e){rep.replaceChildren();const p=document.createElement('p');p.className='hint';p.textContent=e.message;rep.append(p);return}
  await memApplySleep(r,date);
  rep.replaceChildren();
  const s=r.summary||{};
  state.memDate=date;state.memReport=r;memShowPreview(date,r);
  const head=document.createElement('div');head.style.cssText='display:flex;justify-content:space-between;align-items:baseline;margin:2px 0 14px';
  const hd=document.createElement('h2');hd.style.cssText='margin:0;font-size:1.35rem;letter-spacing:-.02em';hd.textContent=dateLabel(date);
  const hd2=document.createElement('span');hd2.style.cssText='font-size:.78rem;color:var(--muted);font-weight:800';hd2.textContent='dzień życia '+(r.dayOfLife!=null?r.dayOfLife:'-');
  head.append(hd,hd2);rep.append(head);
  const pill=(k,v,c)=>{const p=document.createElement('div');p.style.cssText='min-width:0;border-radius:16px;padding:10px 6px;text-align:center;box-shadow:var(--sh-1)';p.style.background='color-mix(in srgb,'+c+' 16%,transparent)';p.style.border='1px solid '+c;p.innerHTML='<div style="font-size:1.25rem;font-weight:800;line-height:1.1;color:'+c+'">'+v+'</div><div style="font-size:.62rem;color:var(--muted);font-weight:700;margin-top:3px">'+k+'</div>';return p};
  const wrap=document.createElement('div');wrap.style.cssText='display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-bottom:14px';
  wrap.append(pill('Karmienia',s.feedingCount||0,'var(--feed)'));
  wrap.append(pill('Mleko',(s.milkMl||0)+' ml','var(--milk)'));
  wrap.append(pill('Sen',memFmtMin((s.sleepDayMin||0)+(s.sleepNightMin||0)),'var(--sleep)'));
  wrap.append(pill('Drzemki',s.napCount||0,'var(--sleep)'));
  wrap.append(pill('Kąpiel',s.bathCount?'✓':'–','var(--bath)'));
  wrap.append(pill('Waga',s.weightG?s.weightG+' g':'–','var(--acc)'));
  rep.append(wrap);
  if((r.sleepSpans||[]).length){
    const toMin=t=>{const p=t.split(':');return (+p[0])*60+(+p[1])};
    const sl=document.createElement('div');sl.style.cssText='border-radius:18px;padding:12px 14px;background:var(--card);border:1px solid var(--brd);margin-bottom:14px';
    const slt=document.createElement('div');slt.className='eyebrow';slt.textContent='Sen';sl.append(slt);
    const bar=document.createElement('div');bar.style.cssText='position:relative;height:18px;border-radius:9px;background:var(--card-2);overflow:hidden;margin:8px 6px';
    (r.sleepSpans||[]).forEach(sp=>{const st=toMin(sp.from),en=toMin(sp.to);const seg=document.createElement('div');seg.style.cssText='position:absolute;top:0;bottom:0;background:var(--sleep);border-radius:5px;opacity:.85;left:'+(st/1440*100).toFixed(2)+'%;width:'+Math.max(1,(en-st)/1440*100).toFixed(2)+'%';seg.title=sp.from+'–'+sp.to+' ('+memFmtMin(sp.min)+')';bar.append(seg)});
    sl.append(bar);
    const hh=document.createElement('div');hh.style.cssText='display:flex;justify-content:space-between;font-size:.6rem;color:var(--muted);margin-top:2px;padding:0 6px';['0','6','12','18','24'].forEach(h=>{const s2=document.createElement('span');s2.textContent=h;hh.append(s2)});sl.append(hh);
    rep.append(sl);
  }
  const byTime={};
  (r.entries||[]).forEach(e=>{const t=e.type||'';if(t==='SEN_START'||t==='SEN_STOP')return;(byTime[e.time]=byTime[e.time]||[]).push(e)});
  const times=Object.keys(byTime).sort((a,b)=>a.localeCompare(b));
  if(times.length){
    const tl=document.createElement('div');tl.style.cssText='display:flex;flex-direction:column;gap:8px';
    times.forEach(t=>{
      const group=byTime[t];
      const feed=group.find(e=>e.type==='KARMIENIE');
      const milks=group.filter(e=>(e.type||'').startsWith('MLEKO'));
      const others=group.filter(e=>e.type!=='KARMIENIE'&&!(e.type||'').startsWith('MLEKO'));
      const row=document.createElement('div');row.style.cssText='display:flex;align-items:flex-start;gap:12px;padding:12px 12px;border-radius:16px;background:var(--card);border:1px solid var(--brd);box-shadow:var(--sh-1)';
      const node=document.createElement('div');node.style.cssText='width:12px;height:12px;border-radius:50%;flex-shrink:0;margin-top:'+(feed?'7px':'5px')+';background:'+(feed?'var(--feed)':'var(--muted)');
      const body=document.createElement('div');body.style.cssText='flex:1;min-width:0';
      const tm=document.createElement('div');tm.style.cssText='font-size:.74rem;color:var(--muted);font-weight:700';tm.textContent=t;body.append(tm);
      if(feed){const f=document.createElement('div');f.style.cssText='font-size:1.12rem;font-weight:800;color:var(--feed);letter-spacing:.01em';f.textContent='Karmienie';body.append(f)}
      milks.forEach(m=>{
        const mk=document.createElement('div');mk.style.cssText='display:flex;align-items:center;gap:8px;font-size:.84rem;color:var(--milk);font-weight:700;margin-top:4px';
        const branch=document.createElement('span');branch.style.cssText='width:10px;height:10px;border-radius:3px;background:var(--milk);flex-shrink:0';
        const label=(m.type==='MLEKO_MATKI')?'mleko matki':(m.type==='MLEKO_MODYFIKOWANE')?'mleko modyfikowane':(m.label||m.type);
        mk.append(branch);const tx=document.createElement('span');tx.textContent=label+' · '+(m.ml||0)+' ml';mk.append(tx);body.append(mk);
      });
      others.forEach(o=>{
        const ov=document.createElement('div');ov.style.cssText='font-size:.9rem;font-weight:700;color:var(--ink);margin-top:4px';
        ov.textContent=(o.label||o.type)+(o.ml?(' · '+(o.ml||0)+' ml'):'');body.append(ov);
      });
      row.append(node,body);tl.append(row);
    });
    rep.append(tl);
  } else {
    const em=document.createElement('p');em.className='hint';em.textContent='Brak wpisów w tym dniu.';rep.append(em);
  }
}


function memRoundRect(g,x,y,w,h,r){g.beginPath();g.moveTo(x+r,y);g.lineTo(x+w-r,y);g.arcTo(x+w,y,x+w,y+r,r);g.lineTo(x+w,y+h-r);g.arcTo(x+w,y+h,x+w-r,y+h,r);g.lineTo(x+r,y+h);g.arcTo(x,y+h,x,y+h-r,r);g.lineTo(x,y+r);g.arcTo(x,y,x+r,y,r);g.closePath();g.fill()}
/* Pocztówka 1080×1350: bajkowy leśny wieczór — księżyc, gwiazdy, wzgórza i sosny,
   papierowa karta z podsumowaniem dnia i znaczkiem pocztowym. */
function memPostcard(date,r){
  const W=1080,H=1400;
  const cv=document.createElement('canvas');cv.width=W;cv.height=H;
  const g=cv.getContext('2d');
  const SANS='"Nunito","Trebuchet MS","Segoe UI",Arial,sans-serif',SERIF='Georgia,"Times New Roman",serif';
  const s=r.summary||{};
  const fmtMin=m=>{if(!m&&m!==0)return '–';const h=Math.floor(m/60),mm=m%60;return h?h+' h '+mm+' min':mm+' min'};
  const sleepMin=(s.sleepDayMin||0)+(s.sleepNightMin||0);
  const toMin=t=>{const p=(t||'0:0').split(':');return(+p[0])*60+(+p[1])};
  const txt=(t,x,y,font,col,al)=>{g.font=font;g.fillStyle=col;g.textAlign=al||'center';g.textBaseline='middle';g.fillText(t,x,y)};
  // tło: niebo o zmierzchu
  const sky=g.createLinearGradient(0,0,0,H);sky.addColorStop(0,'#2d3f6b');sky.addColorStop(.38,'#6f7fb4');sky.addColorStop(.62,'#f3cfb8');sky.addColorStop(1,'#fbe9d0');
  g.fillStyle=sky;g.fillRect(0,0,W,H);
  // gwiazdy (deterministyczne)
  let seed=7;const rnd=()=>{seed=(seed*16807)%2147483647;return seed/2147483647};
  for(let i=0;i<46;i++){const x=rnd()*W,y=rnd()*430,rr=1.4+rnd()*3;g.fillStyle='rgba(255,247,220,'+(.35+rnd()*.5).toFixed(2)+')';g.beginPath();g.arc(x,y,rr,0,7);g.fill()}
  const star=(cx,cy,R,col)=>{g.fillStyle=col;g.beginPath();for(let i=0;i<10;i++){const a=-Math.PI/2+i*Math.PI/5,rr=i%2?R*.45:R;g.lineTo(cx+Math.cos(a)*rr,cy+Math.sin(a)*rr)}g.closePath();g.fill()};
  star(170,150,26,'#ffe9a8');star(905,250,20,'#ffe9a8');star(330,60,14,'#fff3cf');star(760,90,16,'#fff3cf');
  // księżyc z poświatą
  const halo=g.createRadialGradient(850,150,20,850,150,200);halo.addColorStop(0,'rgba(255,240,200,.55)');halo.addColorStop(1,'rgba(255,240,200,0)');g.fillStyle=halo;g.fillRect(600,0,480,360);
  g.save();g.beginPath();g.rect(700,0,300,300);g.arc(884,132,66,0,7);g.clip('evenodd');g.fillStyle='#fff1c9';g.beginPath();g.arc(850,150,74,0,7);g.fill();g.restore();
  // chmurki
  const cloud=(x,y,sc,a)=>{g.fillStyle='rgba(255,255,255,'+a+')';[[0,0,46],[52,-14,58],[112,0,44],[56,16,50]].forEach(c=>{g.beginPath();g.arc(x+c[0]*sc,y+c[1]*sc,c[2]*sc,0,7);g.fill()})};
  cloud(120,330,.8,.35);cloud(640,400,.6,.3);
  // wzgórza
  const hill=(y,amp,col,ph)=>{g.fillStyle=col;g.beginPath();g.moveTo(0,H);for(let x=0;x<=W;x+=20)g.lineTo(x,y+Math.sin(x/W*Math.PI*2+ph)*amp);g.lineTo(W,H);g.closePath();g.fill()};
  hill(560,26,'#8fa7a0',0);hill(600,30,'#6f9482',2);
  const pine=(x,y,h,col)=>{g.fillStyle=col;for(let i=0;i<3;i++){const t=y-h+i*h*.28,w=h*(.22+i*.1);g.beginPath();g.moveTo(x,t);g.lineTo(x-w,t+h*.38);g.lineTo(x+w,t+h*.38);g.closePath();g.fill()}g.fillRect(x-h*.04,y-h*.1,h*.08,h*.12)};
  [[70,640,150],[150,655,110],[950,640,160],[1020,660,115],[880,668,100]].forEach(p=>pine(p[0],p[1],p[2],'#2f5a45'));
  hill(660,24,'#4d7a5f',4);
  // papierowa karta
  const cx=70,cy=520,cw=W-140,ch=800;
  g.save();g.shadowColor='rgba(40,40,80,.28)';g.shadowBlur=40;g.shadowOffsetY=16;g.fillStyle='#fffaf0';memRoundRect(g,cx,cy,cw,ch,44);g.restore();
  g.strokeStyle='#e8c9a0';g.lineWidth=3;g.setLineDash([3,12]);g.lineCap='round';g.beginPath();g.moveTo(cx+30,cy+30);g.lineTo(cx+cw-30,cy+30);g.lineTo(cx+cw-30,cy+ch-30);g.lineTo(cx+30,cy+ch-30);g.closePath();g.stroke();g.setLineDash([]);
  // znaczek pocztowy
  g.save();g.translate(cx+cw-140,cy-30);g.rotate(.07);g.fillStyle='#fffdf6';g.shadowColor='rgba(0,0,0,.2)';g.shadowBlur=14;g.shadowOffsetY=6;memRoundRect(g,0,0,150,176,10);g.restore();
  g.save();g.translate(cx+cw-140,cy-30);g.rotate(.07);g.fillStyle='#bcd9c4';memRoundRect(g,14,14,122,148,6);g.fillStyle='#2f5a45';g.beginPath();g.moveTo(75,40);g.lineTo(38,110);g.lineTo(112,110);g.closePath();g.fill();g.fillStyle='#ffe9a8';g.beginPath();g.arc(105,50,14,0,7);g.fill();
  g.font='800 20px '+SANS;g.fillStyle='#2f5a45';g.textAlign='center';g.fillText('Aleks',75,138);g.restore();
  // stempel
  g.save();g.translate(cx+cw-250,cy+60);g.rotate(-.2);g.strokeStyle='rgba(180,90,70,.55)';g.lineWidth=4;g.beginPath();g.arc(0,0,48,0,7);g.stroke();g.beginPath();g.arc(0,0,38,0,7);g.stroke();g.font='800 17px '+SANS;g.fillStyle='rgba(180,90,70,.7)';g.textAlign='center';g.fillText(dateLabel(date).slice(0,5),0,6);g.restore();
  // nagłówek karty
  txt('Wspomnienie z dnia',cx+70,cy+92,'italic 700 34px '+SERIF,'#9a7b5a','left');
  txt(dateLabel(date),cx+70,cy+150,'900 76px '+SANS,'#2d3f6b','left');
  txt('Aleksander · dzień życia '+(r.dayOfLife!=null?r.dayOfLife:'–'),cx+70,cy+208,'700 32px '+SANS,'#6f7fb4','left');
  // kafelki z ikonami
  const tiles=[
    {k:'karmienia',v:String(s.feedingCount||0),c:'#e0742e',ic:'drop'},
    {k:'mleko',v:(s.milkMl||0)+' ml',c:'#3f77d6',ic:'bottle'},
    {k:'sen',v:fmtMin(sleepMin),c:'#7b58d4',ic:'moon'},
    {k:'kąpiel',v:s.bathCount?'tak':'–',c:'#14a89a',ic:'bubble'},
    {k:'waga',v:s.weightG?s.weightG+' g':'–',c:'#2f8a5f',ic:'heart'},
    {k:'drzemki',v:String(s.napCount||0),c:'#9a7ce8',ic:'cloud'}];
  const tw=(cw-140-2*22)/3,th=138,tx0=cx+70,ty0=cy+250;
  const icon=(t,x,y,col)=>{g.fillStyle=col;g.strokeStyle=col;g.lineWidth=4;
    if(t==='drop'){g.beginPath();g.moveTo(x,y-18);g.bezierCurveTo(x+22,y+4,x+18,y+20,x,y+20);g.bezierCurveTo(x-18,y+20,x-22,y+4,x,y-18);g.fill()}
    else if(t==='bottle'){memRoundRect(g,x-11,y-8,22,30,7);memRoundRect(g,x-6,y-18,12,12,3)}
    else if(t==='moon'){g.beginPath();g.arc(x,y,19,0,7);g.fill();g.fillStyle='#fffaf0';g.beginPath();g.arc(x+9,y-6,16,0,7);g.fill()}
    else if(t==='bubble'){g.beginPath();g.arc(x-6,y+4,13,0,7);g.stroke();g.beginPath();g.arc(x+12,y-10,8,0,7);g.stroke()}
    else if(t==='heart'){g.beginPath();g.moveTo(x,y+18);g.bezierCurveTo(x-30,y-2,x-14,y-24,x,y-8);g.bezierCurveTo(x+14,y-24,x+30,y-2,x,y+18);g.fill()}
    else{g.beginPath();g.arc(x-9,y+4,11,0,7);g.arc(x+4,y-4,14,0,7);g.arc(x+17,y+6,10,0,7);g.fill()}};
  tiles.forEach((t,i)=>{const x=tx0+(i%3)*(tw+22),y=ty0+Math.floor(i/3)*(th+20);
    g.fillStyle=t.c+'22';memRoundRect(g,x,y,tw,th,28);
    icon(t.ic,x+tw/2,y+36,t.c);
    txt(t.v,x+tw/2,y+84,'900 '+(t.v.length>7?'34':'42')+'px '+SANS,t.c);
    txt(t.k,x+tw/2,y+119,'700 24px '+SANS,'#8a7b68')});
  // oś dnia
  const ay=ty0+2*th+20+56;
  txt('przebieg dnia',cx+70,ay,'italic 700 28px '+SERIF,'#9a7b5a','left');
  const rx=cx+70,rw=cw-140,ry=ay+44;
  g.fillStyle='#efe3cf';memRoundRect(g,rx,ry-9,rw,18,9);
  (r.sleepSpans||[]).forEach(sp=>{const a=toMin(sp.from),b=toMin(sp.to);g.fillStyle='rgba(123,88,212,.45)';memRoundRect(g,rx+a/1440*rw,ry-9,Math.max(8,(b-a)/1440*rw),18,9)});
  const dot=(m,rr,col)=>{g.fillStyle='#fffaf0';g.beginPath();g.arc(rx+m/1440*rw,ry,rr+3,0,7);g.fill();g.fillStyle=col;g.beginPath();g.arc(rx+m/1440*rw,ry,rr,0,7);g.fill()};
  (r.entries||[]).forEach(e=>{const t=e.type||'';if(t==='KARMIENIE')dot(toMin(e.time),11,'#e0742e');else if(t.startsWith('MLEKO'))dot(toMin(e.time),8,'#3f77d6');else if(t==='KAPIEL')dot(toMin(e.time),9,'#14a89a');else if(t==='WAGA')dot(toMin(e.time),9,'#2f8a5f')});
  ['0','6','12','18','24'].forEach((h,i)=>txt(h,rx+i/4*rw,ry+34,'700 20px '+SANS,'#b3a48e'));
  // podpis
  let hit;
  {const c=[];const f=s.feedingCount||0,mk=s.milkMl||0;
   if(s.bathCount)c.push('Dzień pełen bąbelków','Kąpiel i czysta główka');
   if(s.weightG)c.push('Ważenie: '+s.weightG+' g','Dzień ważenia i mierzenia');
   if(sleepMin>=840)c.push('Śpioch nad śpiochy','Dzień pełen snów');else if(sleepMin>=600)c.push('Dużo snu, dużo wzrostu');else if(sleepMin>0&&sleepMin<300)c.push('Dziś bardziej na czuwaniu');
   if(f>=10)c.push('Mały głodomór, wielki apetyt');else if(f>=7)c.push('Dzielny, głodny maluch');else if(f>0&&f<=4)c.push('Spokojny, syty dzień');
   if(mk>=300)c.push('Butelka na medal');else if(mk>=150)c.push('Porządna porcja mleka');
   if((s.napCount||0)>=4)c.push('Drzemka za drzemką');
   if(!c.length)c.push('Kolejny dobry dzień');
   const hsh=String(date).split('').reduce((a,ch)=>(a*31+ch.charCodeAt(0))>>>0,7);hit=c[hsh%c.length]}
  txt(hit,W/2,cy+ch-70,'italic 700 38px '+SERIF,'#2f5a45');
  txt('Leśny Dziennik Aleksandra',W/2,H-42,'700 24px '+SANS,'rgba(255,248,230,.85)');
  return cv.toDataURL('image/png');
}

async function downloadPostcard(){
  const date=state.memDate;if(!date)return;
  let r=state.memReport;
  if(!r){try{r=memAgg(await entriesFor(date));const ti=(state.data&&state.data.nowIso||'').slice(0,10);r.dayOfLife=ti?((state.data&&state.data.developmentDay||0)-Math.round((new Date(ti)-new Date(date))/86400000)):null}catch(e){toast(e.message,'err');return}}
  await memApplySleep(r,date);
  try{
    const url=memPostcard(date,r);
    const a=document.createElement('a');a.href=url;a.download='wspomnienie-'+date+'.png';document.body.append(a);a.click();a.remove();
    toast('Pocztówka pobrana (PNG).');
  }catch(e){toast('Błąd generowania pocztówki: '+e.message,'err')}
}

/* ---------- Delegacja kliknięć ---------- */
document.addEventListener('click',async ev=>{
  // Nawigacja podstron (dolny pasek)
  const navEl=ev.target.closest('[data-nav]');
  if(navEl){navTo(navEl.dataset.nav);return}
  // Przełącznik widoków w Statystykach
  const statEl=ev.target.closest('[data-stat]');
  if(statEl){renderStatView(statEl.dataset.stat);return}
  // Rodzaj raportu PDF
  const repEl=ev.target.closest('[data-rep]');
  if(repEl){state.rep.range=repEl.dataset.rep;renderReports();return}
  // Przełącznik okresu w Historii
  const histEl=ev.target.closest('[data-hist]');
  if(histEl){state.histPeriod=histEl.dataset.hist;document.querySelectorAll('#histTabs .tab').forEach(t=>t.classList.toggle('active',t.dataset.hist===histEl.dataset.hist));renderHistory(state.histPeriod);return}
  const el=ev.target.closest('[data-action]');if(!el)return;
  const a=el.dataset.action;
  switch(a){
    case 'new-feed':openForm();break;
    case 'sleep-open':navTo('sleep');break;
    case 'sleep':{const t=(state.data&&state.data.sleepInProgress)?'SEN_STOP':'SEN_START';if(await postEvent(t)){toast(t==='SEN_START'?'Zaznaczono zaśnięcie':'Zaznaczono pobudkę');renderSleep()}break;}
    case 'weight':navTo('weight');break;
    case 'calendar':navTo('diary');break;
    case 'today-detail':{navTo('diary');const c=(state.data&&state.data.calendar&&state.data.calendar[0]);openDay(c?c.date:isoDaysAgo(0),c?c.label:null);break;}
    case 'chart':navTo('stats');break;
    case 'chart5':navTo('stats');break;
    case 'home':clearPanels();break;
    case 'back-calendar':{const dd=$('diaryDetail');if(dd)dd.classList.add('hidden');state.activeDay=null;break;}
    case 'day-feed':if(state.activeDay)openForm(state.activeDay);break;
    case 'milk-remove':{state.bottleOpen=false;state.milkMother=false;state.milkModified=false;closeMlPop();refreshMilkKindButtons();updateBottle();$('milkRemoveBtn').classList.add('hidden');setText('formNotice','Mleko zostanie usunięte po zapisaniu.');break;}
    case 'cancel-form':{const rd=state.activeDay;closeFormModal();rd?openDay(rd,state.detailLabel):clearPanels();break;}
    case 'minus5':nudge(-5);break;
    case 'plus5':nudge(5);break;
    case 'rep-prev':repStep(-1);break;
    case 'rep-next':repStep(1);break;
    case 'import':$('importFile').click();break;
    case 'upload-data':$('uploadDataFile').click();break;
    case 'toggle-diag':{const c=$('diagCard');c.classList.toggle('hidden');if(!c.classList.contains('hidden')){if(state.data)renderDiag(state.data);loadUpdate(false);loadBackups()}break;}
    case 'w-minus':{const w=$('weightG');w.value=Math.max(2000,(Number(w.value)||3700)-10);break;}
    case 'w-plus':{const w=$('weightG');w.value=Math.min(15000,(Number(w.value)||3700)+10);break;}
    case 'w-save':saveWeight();break;
    case 'bath':openBath();break;
    case 'memories':openMemory();break;
    case 'memory-postcard':await downloadPostcard();break;
    case 'bath-save':await saveBath();break;
  }
});

/* ---------- Formularz submit ---------- */
$('milkMl').addEventListener('input',()=>{
  const v=+$('milkMl').value||0;setText('milkAmount',`${v} ml`);
  // Suwak (tryb pojedynczego rodzaju / odciaganie) ustawia ilosc aktywnego rodzaju.
  if(!state.pumpMode){ if(state.milkMother&&!state.milkModified)state.milkMotherMl=v; else if(state.milkModified&&!state.milkMother)state.milkModifiedMl=v; }
});
$('bottleToggle').addEventListener('click',()=>{state.bottleOpen=!state.bottleOpen;updateBottle()});
$('milkMother').addEventListener('click',()=>toggleMilkKind('mother'));
$('milkModified').addEventListener('click',()=>toggleMilkKind('modified'));

/* ---------- Mleko mieszane: pola + popover wyboru ilosci ---------- */
function openMlPop(kind){
  state.mlPopKind=kind;
  const d=state.data||{};const mn=d.milkMinMl||20,mx=d.milkMaxMl||300,st=d.milkStepMl||10;
  const cur=kind==='mother'?state.milkMotherMl:state.milkModifiedMl;
  setText('mlPopTitle',kind==='mother'?'Ilość mleka matki':'Ilość mleka modyfikowanego');
  const r=$('mlPopRange');r.min=mn;r.max=mx;r.step=st;r.value=cur;
  setText('mlPopVal',`${cur} ml`);
  $('mlPop').classList.remove('hidden');
}
function closeMlPop(){$('mlPop').classList.add('hidden');state.mlPopKind=null}
function mlPopApply(){
  const v=+$('mlPopRange').value||0;
  if(state.mlPopKind==='mother')state.milkMotherMl=v; else if(state.mlPopKind==='modified')state.milkModifiedMl=v;
  syncDualLabels();
}
$('mlPickMother').addEventListener('click',()=>openMlPop('mother'));
$('mlPickModified').addEventListener('click',()=>openMlPop('modified'));
$('mlPopRange').addEventListener('input',()=>{setText('mlPopVal',`${$('mlPopRange').value} ml`);mlPopApply()});
$('mlPopMinus').addEventListener('click',()=>{const r=$('mlPopRange');r.value=Math.max(+r.min,(+r.value||0)-(+r.step||10));setText('mlPopVal',`${r.value} ml`);mlPopApply()});
$('mlPopPlus').addEventListener('click',()=>{const r=$('mlPopRange');r.value=Math.min(+r.max,(+r.value||0)+(+r.step||10));setText('mlPopVal',`${r.value} ml`);mlPopApply()});
$('mlPopOk').addEventListener('click',()=>{mlPopApply();closeMlPop()});
$('mlPopClose').addEventListener('click',closeMlPop);
$('entryForm').addEventListener('submit',async ev=>{
  ev.preventDefault();
  single('form',ev.submitter||ev.target.querySelector('[type=submit]'),async()=>{
  const n=$('formNotice');n.className='notice';n.textContent='Zapisywanie…';
  try{
    // Wylicz osobne ilosci mleka wg zaznaczonych rodzajow (mieszane = obie > 0).
    // Przy jednym rodzaju bierzemy jego pole; suwak juz zsynchronizowal to pole.
    const milkAmounts=()=>({
      mother: state.milkMother ? (+state.milkMotherMl||0) : 0,
      modified: state.milkModified ? (+state.milkModifiedMl||0) : 0,
    });
    let url='/api/entry', body;
    if(state.editFeedLine!=null){
      // EDYCJA istniejacego karmienia -> /api/update-feeding (in-place)
      const bottle=state.bottleOpen;
      if(bottle&&!state.milkMother&&!state.milkModified){n.className='notice error';n.textContent='Zaznacz rodzaj mleka albo zwiń butelkę (bez mleka).';return}
      url='/api/update-feeding';
      body=new URLSearchParams({feedLine:String(state.editFeedLine),when:$('entryTime').value});
      if(bottle){const a=milkAmounts();body.set('milkMotherMl',String(a.mother));body.set('milkModifiedMl',String(a.modified))}
      else{body.set('milkRemove','1')} // butelka zwinieta => brak mleka
    }
    else if(state.pumpMode){body=new URLSearchParams({type:'ODCIAGANIE',when:$('entryTime').value,ml:$('milkMl').value})}
    else{
      const extra=state.bottleOpen;
      if(extra&&!state.milkMother&&!state.milkModified){n.className='notice error';n.textContent='Zaznacz rodzaj mleka (matki i/lub modyfikowane).';return}
      body=new URLSearchParams({type:'KARMIENIE',when:$('entryTime').value,ml:'0',extraMilk:extra?'1':'0',lewaMin:Number($('piersL').value)||0,prawaMin:Number($('piersR').value)||0});
      if(extra){const a=milkAmounts();body.set('milkMotherMl',String(a.mother));body.set('milkModifiedMl',String(a.modified))}
    }
    if(state.editFeedLine==null){if(!state.saveKey)state.saveKey=saveKey();body.set('key',state.saveKey)}
    const r=await request(url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
    state.saveKey=null;
    n.className='notice ok';n.textContent=r.message||'Zapisano.';toast(state.editFeedLine!=null?'Zapisano zmiany':(state.pumpMode?'Zapisano odciąganie':'Zapisano karmienie'));
    const wasPump=state.pumpMode;state.editFeedLine=null;
    invalidateEntries();await refresh();
    await new Promise(r2=>setTimeout(r2,550));   // przycisk zostaje zablokowany do zamknięcia okna
    const rd=state.activeDay;closeFormModal();if(rd&&!wasPump)openDay(rd,state.detailLabel);else clearPanels();
  }catch(e){n.className='notice error';n.textContent=e.message}
  });
});

/* ---------- Import ---------- */
$('importFile').addEventListener('change',async ev=>{
  const f=ev.target.files&&ev.target.files[0];ev.target.value='';if(!f)return;
  if(!confirm('Import ZASTĄPI wszystkie dane zawartością pliku.\nObecne dane zostaną najpierw zapisane jako kopia.\nKontynuować?'))return;
  try{const text=await f.text();if(text.length>5*1024*1024){toast('Plik za duży (limit 5 MB)','err');return}
    const r=await request('/api/import',{method:'POST',headers:{'Content-Type':'text/csv'},body:text,timeout:120000});await refresh();toast(r.message||'Zaimportowano')}
  catch(e){toast(e.message,'err')}
});

/* ---------- Wgranie pliku CSV z danymi (test) — POST /api/upload-data ----------
   Uwaga: wysyłamy jako multipart/form-data (pole "file"), NIE surowy text/csv —
   firewall hostingu (WAF) potrafi blokować surowe body POST (błąd 403). Multipart
   (zwykły formularz z plikiem) przechodzi tak samo jak inne zapisy panelu. */
$('uploadDataFile').addEventListener('change',async ev=>{
  const f=ev.target.files&&ev.target.files[0];ev.target.value='';if(!f)return;
  if(!confirm('Wgranie ZASTĄPI wszystkie dane zawartością pliku.\nDotychczasowe dane zostaną najpierw zapisane jako kopia (.bakap).\nKontynuować?'))return;
  if(f.size>5*1024*1024){toast('Plik za duży (limit 5 MB)','err');return}
  try{
    const fd=new FormData();fd.append('file',f,f.name||'karmienia.csv');
    const r=await request('/api/upload-data',{method:'POST',body:fd,timeout:120000});
    invalidateEntries();await refresh();
    toast(r.message||'Przyjęto plik');
  }catch(e){toast(e.message,'err')}
});

/* ---------- ESC / klawiatura ---------- */
document.addEventListener('keydown',ev=>{
  if(ev.key!=='Escape')return;
  if($('formModal').classList.contains('open')){const rd=state.activeDay;closeFormModal();rd?openDay(rd,state.detailLabel):clearPanels()}
  else if(MODALS.some(m=>$(m).classList.contains('open')))clearPanels();
});

/* ---------- Start ---------- */
navTo('start');
refresh();
/* B2: co 10 s tylko mała rewizja dziennika; pełny /api/status po zmianie albo co 60 s; w ukrytej karcie nic */
async function tick(){
  if(document.hidden)return;
  if(tickBusy)return;tickBusy=true;
  try{await tickRun()}finally{tickBusy=false}
}
let tickBusy=false;
async function tickRun(){
  /* klucz zmian: licznik rewizji + znacznik pliku danych (czas i rozmiar) + noce/ustawienia */
  try{const r=await request('/api/revision');const k=r?`${r.rev}:${r.stamp!=null?r.stamp:r.count}:${r.nrev!=null?r.nrev:''}`:null;
    if(k!==null&&k!==lastRev){lastRev=k;return refresh()}}catch(e){}
  if(Date.now()-lastFull>=60000)refresh();
}
setInterval(tick,10000);
document.addEventListener('visibilitychange',()=>{if(!document.hidden){if(Date.now()-lastFull>10000)refresh()}});
