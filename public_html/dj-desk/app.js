import {composeEmail} from './email-compose.js?v=1';
import {mountStripePayments} from './stripe-ui.js?v=183';
import {mountFollowups} from './followup-ui.js?v=184';
import {paymentGuide} from './payment-guide.js?v=221';
import './lighting-addon.js?v=212';
import './addon-photo-preview.js?v=206';
import {musicUI} from './music-ui.js?v=192';
import {bookingUI} from './intake-ui.js?v=241';
import {standardDeposit,depositPolicy,calculateDeposit} from './pricing.js?v=180';
import {mountPackageEditor} from './package-ui.js?v=221';
import {formMessage,installFormValidation} from './form-feedback.js?v=182';
import {timeField,bindTimeFields} from './time-input.js?v=180';
import {portalUI} from './portal-ui.js?v=259';
import {bindPlaybookButton} from './playbook.js?v=3';
import {mountSchoolInvoices} from './school-invoice-ui.js?v=236';
import {mountEventPayments} from './event-payments-ui.js?v=3';
import {setupUI} from './setup-ui.js?v=208';
import {insuranceUI} from './insurance-ui.js?v=2';
import {socialMediaUI} from './social-media-ui.js?v=2';
import {financeUI} from './finance-ui.js?v=1';
const app=document.querySelector('#app'),notice=document.querySelector('#notice');
let auth={user:null};
let events=[],requests=[],options={},dirty=false,tab='overview';
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const money=v=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(v);
const date=v=>new Date(v+'T12:00:00').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'});
const today=()=>{const d=new Date();return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;};
const active=e=>!['Completed','Canceled','Archived'].includes(e.status);
const balance=e=>e.amount-e.paid;
function message(text,error=false,field){formMessage(text,error,field);}installFormValidation();
const getScriptDir=()=>{const p=window.location.pathname;return p.substring(0,p.lastIndexOf('/')+1)+'api/';};
const apiBase=window.djDeskConfig?.apiBase||getScriptDir();
async function api(path,method='GET',data,extraHeaders={}){const headers={...extraHeaders,...(data?{'Content-Type':'application/json'}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...(window.djDeskConfig?.nonce?{'X-WP-Nonce':window.djDeskConfig.nonce}:{})};let r;try{r=await fetch(apiBase+path,{method,headers,credentials:'same-origin',cache:'no-store',body:data?JSON.stringify(data):undefined});}catch(e){throw new TypeError('Network request failed: '+e.message);}const text=await r.text();let j;try{j=text?JSON.parse(text):{};}catch(e){const clean=text.replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim();throw Error(clean.length>0&&clean.length<300?clean:`Server returned ${r.status} ${r.statusText||'empty response'}`);}if(!r.ok){if(r.status===401&&!path.startsWith('auth/')){music.stop();auth={user:null};dirty=false;shell();portal.login();}throw Object.assign(Error(j.error||`Request failed (${r.status})`),{field:j.field,status:r.status});}return j;}
function head(k,title,description,action=''){return `<div class="eyebrow">${k}</div><div class="heading"><div><h1>${title}</h1><p>${description}</p></div>${action}</div>`;}
const badge=e=>`<span class="badge ${e.status==='Inquiry'||e.status==='Tentative'?'purple':''}">${esc(e.status)}</span>`;
const social=socialMediaUI({app,api,head,esc,message});
const finances=financeUI({app,api,head,esc,money,message,getEvents:()=>events});
function row(e){return `<div class="event"><div><span class="date">${date(e.date)}</span><h3><a href="#event/${e.id}">${esc(e.name)}</a></h3><small>${esc(e.venue||'Venue to be decided')} · ${esc(e.client.name)}</small></div><div class="dashboard-event-status">${badge(e)}<span class="badge ${e.contractStatus==='Signed'?'contract-signed':'purple'}">${e.contractStatus==='Signed'?'✓ Contract signed':e.contractStatus==='Sent'?'Contract awaiting signature':'Contract not sent'}</span></div></div>`;}
function dashboard(){const pendingRequests=requests.filter(r=>['Pending','Ready for review'].includes(r.state)).length;const live=events.filter(active),up=live.filter(e=>e.date>=today()),attention=live.filter(e=>e.contractStatus!=='Signed'||e.plannerStatus!=='Ready'||(e.balanceDue&&e.balanceDue<today()&&balance(e)>0));
 app.innerHTML=head('YOUR BUSINESS, IN RHYTHM','Ready for the next great night.','Your bookings, planning, and next steps in one place.','<a class="button" href="#new">＋ New booking</a>')+`<section class="card intake-alert"><div><h2>${pendingRequests} date requests awaiting review</h2><p>Approve availability, prepare contracts, and follow client onboarding.</p></div><a class="button${pendingRequests>0?' pending-requests-pulse':''}" href="#requests">Review date requests →</a></section><div class="stats">${[['upcoming','Upcoming events',up.length,'Active events from today'],['inquiries','New inquiries',live.filter(e=>e.status==='Inquiry').length,'Dates are not reserved'],['attention','Needs attention',attention.length,'Contracts, planners, or overdue balances'],['outstanding','Outstanding',money(live.reduce((s,e)=>s+Math.max(0,balance(e)),0)),'Active bookings · manually tracked']].map(([id,t,n,s])=>`<a class="stat stat-link" href="#insights/${id}" aria-label="View ${t.toLowerCase()} details">${t}<strong>${n}</strong><small>${s}</small><span class="stat-action">View details ↗</span></a>`).join('')}</div><div class="columns"><section class="card"><div class="heading"><h2>Coming up next</h2><a class="button secondary" href="#events">All events →</a></div>${up.slice(0,5).map(row).join('')||'<p>No upcoming events. Create a booking to get started.</p>'}</section><section class="card"><span class="badge purple">NEXT STEPS</span><h2>Keep things moving</h2>${attention.slice(0,5).map(e=>`<div class="event"><div><a href="#event/${e.id}">${esc(e.name)}</a><small>${[e.contractStatus!=='Signed'?'Contract '+e.contractStatus.toLowerCase():'✓ Contract signed',e.plannerStatus!=='Ready'?'Planner '+e.plannerStatus.toLowerCase():'',e.balanceDue&&e.balanceDue<today()&&balance(e)>0?'Balance overdue':''].filter(Boolean).join(' · ')}${e.plannerLastSavedAt?'<br>Last saved '+esc(new Date(e.plannerLastSavedAt).toLocaleString()):''}</small></div><span>↗</span></div>`).join('')||'<p>Everything is ready.</p>'}</section></div>`;
 const insuranceLink=document.createElement('section');insuranceLink.className='card';insuranceLink.innerHTML='<div class="heading"><div><h2>Insurance Center</h2><p>Create official COIs with NEXT and track certificates by booking.</p></div><a class="button secondary" href="#insurance">Manage certificates</a></div>';app.append(insuranceLink);
 const followupAlert=document.createElement('section');followupAlert.className='card followup-alert-card';app.append(followupAlert);api('admin/followups').then(drafts=>{if(!followupAlert.isConnected)return;followupAlert.innerHTML='<h2>Follow-ups awaiting review · '+drafts.length+'</h2>'+(drafts.length?drafts.map(d=>`<p><a href="#event/${d.eventId}">${esc(d.eventName)} →</a> · ${esc(d.kind==='deposit'?'retainer':d.kind)}</p>`).join(''):'<p>No reminder drafts waiting. Configure follow-ups in Event HQ.</p>');}).catch(error=>{if(followupAlert.isConnected)followupAlert.textContent=error.message;});
}
const insurance=insuranceUI({api,app,head,message,getEvents:()=>events});
function insights(kind){
 const live=events.filter(active),todayDate=today();
 const attentionReasons=e=>[
  e.contractStatus!=='Signed'?'Contract '+String(e.contractStatus||'not signed').toLowerCase():null,
  e.plannerStatus!=='Ready'?'Planner '+String(e.plannerStatus||'not started').toLowerCase():null,
  e.balanceDue&&e.balanceDue<todayDate&&balance(e)>0?'Balance overdue':null
 ].filter(Boolean);
 const definitions={
  upcoming:['UPCOMING EVENTS','Your upcoming calendar','Active events scheduled from today onward.'],
  inquiries:['NEW INQUIRIES','Inquiries needing a decision','Website date requests and bookings still marked Inquiry.'],
  attention:['NEEDS ATTENTION','Your action center','Contracts, planning progress, and overdue balances that need follow-up.'],
  outstanding:['OUTSTANDING BALANCES','Payments still to collect','Open balances on active bookings. Amounts are based on recorded payments.']
 };
 if(!Object.hasOwn(definitions,kind)){dashboard();return;}
 const ordered=items=>items.sort((a,b)=>String(a.date||'9999').localeCompare(String(b.date||'9999')));
 const found=kind==='upcoming'?ordered(live.filter(e=>e.date>=todayDate)):
  kind==='inquiries'?ordered(live.filter(e=>e.status==='Inquiry')):
  kind==='attention'?ordered(live.filter(e=>attentionReasons(e).length)):
  ordered(live.filter(e=>balance(e)>0));
 const items=found.map(e=>`<tr><td><a href="#event/${encodeURIComponent(e.id)}">${esc(e.name)}</a><small class="insight-sub">${esc(e.client?.name||'No contact')} · ${esc(e.type)}</small></td><td>${e.date?date(e.date):'Not set'}<small class="insight-sub">${esc(e.venue||'Venue to be decided')}</small></td><td>${kind==='attention'?esc(attentionReasons(e).join(' · ')):kind==='outstanding'?money(Math.max(0,balance(e))):esc(e.status)}</td><td>${kind==='outstanding'?(e.balanceDue?date(e.balanceDue):'Not set'):esc(e.contractStatus||'Not sent')}</td></tr>`).join('');
 const pending=requests.filter(r=>r.state==='Pending');
 const summary=kind==='outstanding'?`${money(found.reduce((sum,e)=>sum+Math.max(0,balance(e)),0))} across ${found.length} booking(s)`:
  kind==='inquiries'?`${pending.length} website request(s) and ${found.length} inquiry booking(s)`:`${found.length} event(s)`;
 app.innerHTML=head(definitions[kind][0],definitions[kind][1],definitions[kind][2],'<a class="button secondary" href="#dashboard">← Dashboard</a>')+
  `<section class="card insight-summary"><strong>${summary}</strong>${kind==='inquiries'?`<p>Website requests are reviewed separately from event bookings.</p><a class="button" href="#requests">Review ${pending.length} pending date request(s)</a>`:''}${kind==='outstanding'?'<p>Payment amounts are tracked against each booking. Review individual records before sending payment reminders.</p>':''}</section>`+
  `<section class="card"><div class="heading"><h2>${kind==='attention'?'Items requiring action':'Related bookings'}</h2><a href="#events" class="button secondary">All events</a></div><div class="table-wrap"><table><thead><tr><th>EVENT / CLIENT</th><th>DATE / VENUE</th><th>${kind==='attention'?'ACTION NEEDED':kind==='outstanding'?'AMOUNT DUE':'STATUS'}</th><th>${kind==='outstanding'?'DUE DATE':'CONTRACT'}</th></tr></thead><tbody>${items||'<tr><td colspan="4">Nothing to show here right now.</td></tr>'}</tbody></table></div></section>`;
}
function list(){app.innerHTML=head('BOOKING PIPELINE','Every event. One place.','Search by event, client, organization, or venue.','<a class="button" href="#new">＋ New booking</a>')+`<div class="toolbar"><input id="search" aria-label="Search events" placeholder="Search your events…"><select id="status" aria-label="Booking state"><option value="">Canceled hidden</option>${options.status.map(s=>`<option>${s}</option>`).join('')}</select><select id="type" aria-label="Event type"><option value="">All event types</option>${options.type.map(s=>`<option>${s}</option>`).join('')}</select><select id="period" aria-label="Event period"><option value="">All dates</option><option value="upcoming">Upcoming</option><option value="past">Past</option></select></div><section class="card"><p id="count"></p><div class="table-wrap"><table><thead><tr><th>EVENT / CLIENT</th><th>DATE / VENUE</th><th>BOOKING</th><th>BALANCE</th><th>PLANNER</th></tr></thead><tbody id="rows"></tbody></table></div></section>`;
 const update=()=>{const q=document.querySelector('#search').value.toLowerCase(),s=document.querySelector('#status').value,t=document.querySelector('#type').value,p=document.querySelector('#period').value;const found=events.filter(e=>(s?e.status===s:e.status!=='Canceled')&&(!t||e.type===t)&&(!p||(p==='upcoming'?e.date>=today():e.date<today()))&&[e.name,e.client.name,e.client.email,e.client.organization,e.venue].join(' ').toLowerCase().includes(q));document.querySelector('#count').textContent=`${found.length} event${found.length===1?'':'s'}`;document.querySelector('#rows').innerHTML=found.map(e=>`<tr><td><a href="#event/${e.id}">${esc(e.name)}</a><br><small>${esc(e.client.name)} · ${esc(e.type)}</small></td><td>${date(e.date)}<br><small>${esc(e.venue||'To be decided')}</small></td><td>${badge(e)}</td><td>${money(balance(e))}</td><td>${esc(e.plannerStatus)}</td></tr>`).join('')||'<tr><td colspan="5">No events match these filters.</td></tr>';};document.querySelectorAll('.toolbar input,.toolbar select').forEach(e=>e.addEventListener('input',update));update();}
function field(label,key,value='',type='text',extra=''){if(type==='time')return timeField(label,key,value,extra.includes('required'),{allowTbd:key==='loadOutTime'});return `<label>${label}<input name="${key}" type="${type}" value="${esc(value)}" ${extra}></label>`;}
function select(label,key,value,values){return `<label>${label}<select name="${key}">${values.map(v=>`<option ${v===value?'selected':''}>${esc(v)}</option>`).join('')}</select></label>`;}
function area(label,key,value,placeholder){return `<label class="wide">${label}<textarea name="${key}"${placeholder?` placeholder="${esc(placeholder)}"`: ''}>${esc(value)}</textarea></label>`;}
const section=(name,body,id)=>`<section class="card" data-section="${id}"><fieldset><legend>${name}</legend><div class="grid">${body}</div></fieldset></section>`;
const eventTabs = [
 ['overview', 'Overview'], ['finance', 'Financials'], ['documents', 'Documents'],
 ['planning', 'Planner'], ['activity', 'Activity']
];
const eventsLink = '<a class="button secondary" href="#events">← Events</a>';
const eventLink = (route, e, label) => `<a class="button secondary" href="#${route}/${esc(e.id)}">${label}</a>`;
function eventHeader(e) {
 return `<div class="event-hq-header">
  <div class="event-hq-title"><div><p class="eyebrow">Event HQ</p><h1>${esc(e.name)}</h1></div><div class="actions"><button type="button" class="secondary" data-open-playbook>Print Day-of Playbook</button>${eventsLink}</div></div>
  <dl class="event-hq-facts">
   <div><dt>Client</dt><dd>${esc(e.client.name || 'To be decided')}</dd></div>
   <div><dt>Event date</dt><dd>${e.date ? date(e.date) : 'To be decided'}</dd></div>
   <div><dt>Venue</dt><dd>${esc(e.venue || 'To be decided')}</dd></div>
   <div><dt>Status</dt><dd>${badge(e)}</dd></div>
   <div><dt>Balance</dt><dd id="eventHqBalance">${money(balance(e))}</dd></div>
  </dl>
  <div class="tabs event-hq-tabs" role="group" aria-label="Event workspace">${eventTabs.map(([id,label])=>
   `<button type="button" data-tab="${id}">${label}</button>`).join('')}</div>
 </div>`;
}
function eventNextActions(e) {
 const actions = [];
 if (active(e)) {
  if (e.contractStatus !== 'Signed') actions.push(['documents', e.contractStatus === 'Sent' ? 'Check contract signature' : 'Prepare the contract']);
  if (Number(e.depositRequired) > Number(e.depositReceived)) actions.push(['finance', 'Review the outstanding retainer']);
  else if (balance(e) > 0) actions.push(['finance', 'Review the remaining balance']);
  if (e.plannerStatus !== 'Ready') actions.push(['planning', 'Review the event planner']);
  else if (e.musicStatus !== 'Ready') actions.push(['planning', 'Review music selections']);
 }
 return `<section class="card event-hq-next" data-section="overview"><h2>Next actions</h2>${
  actions.length ? `<ul>${actions.map(([id,label])=>`<li><button type="button" class="secondary" data-open-event-tab="${id}">${label} →</button></li>`).join('')}</ul>`
   : '<p>No next actions for this booking.</p>'}</section>`;
}
function eventDisclosure(name, body) {
 return `<details class="event-hq-disclosure"><summary>${name}</summary>${body}</details>`;
}
function editor(e, initialTab='overview', closeoutNote){
 const isNew=!e;
 e=e||{name:'',type:'Wedding',status:'Inquiry',client:{},amount:0,paid:0,depositRequired:0,depositReceived:0,plannerStatus:'Not started',musicStatus:'Not started',contractStatus:'Not sent'};
 tab=initialTab;
 const newTabs = [['overview','Overview'],['finance','Contract & payments'],['planning','Planner & music']];
 const docTab = isNew ? 'finance' : 'documents';
 const plannerLinks = isNew ? '' : `<div class="wide event-hq-links">${eventLink('client-plan',e,'Client planner & access →')}${eventLink('music-admin',e,'Song requests, QR & history →')}</div>`;
 const contractControls = select('Contract status','contractStatus',e.contractStatus,options.contractStatus);
 const retainerControls = field('Required retainer ($)','depositRequired',e.depositRequired??standardDeposit,'number','min="0" step="0.01" required readonly')+
  `<label class="wide check-row"><input type="checkbox" name="depositOverride" value="1" ${e.depositOverride?'checked':''}><span>Set a custom retainer amount (enter $0 to waive the retainer)</span></label><p class="wide hint" id="depositHelp">${esc(depositPolicy)}</p>`;
 const discounts = `<p class="wide hint">Cash-payment discounts are optional and admin-controlled. Record any agreed reduction in your quote or contract.</p>`+
  field('Discount ($) — admin only','discount',e.discount??(e.weddingPackage?Math.max(0,Math.round((e.weddingPackage.total-e.amount)*100)/100):0),'number','min="0" step="0.01" required');
 const actions = `<div class="actions"><button type="submit" id="saveBooking">${isNew?'Create booking':'Save changes'}</button><a href="#events" class="button secondary">Cancel</a><small id="saveState">${isNew?'Required: event name, date, client name, email.':'Save to update this booking.'}</small></div>`;
 app.innerHTML=(isNew ? head('START SOMETHING GREAT','New booking','Start with the essentials. Build out the details as plans take shape.',eventsLink)+
  `<div class="tabs" role="group" aria-label="Event workspace">${newTabs.map(([id,label])=>`<button type="button" data-tab="${id}">${label}</button>`).join('')}</div>`
  : eventHeader(e))+`<form id="booking"${isNew?'':' class="event-hq-form"'}>`+
 section('Event essentials',field('Event name *','name',e.name,'text','required maxlength="200"')+select('Event type','type',e.type,options.type)+field('Event date *','date',e.date,'date','required')+select('Booking state','status',e.status,options.status)+field('Venue','venue',e.venue)+field('Venue address','address',e.address)+field('Guest count','guests',e.guests||0,'number','min="0" max="100000" step="1"')+field('Package','package',e.package)+field('Event / reception start','startTime',e.startTime,'time')+field('Event end','endTime',e.endTime,'time')+field('Setup arrival','setupTime',e.setupTime,'time')+field('Load-out','loadOutTime',e.loadOutTime,'time')+area('Equipment requirements','equipment',e.equipment),'overview')+
 section('Client details',field('Primary contact *','clientName',e.client.name,'text','required maxlength="300"')+field('Email *','email',e.client.email,'email','required maxlength="300"')+field('Phone','phone',e.client.phone)+field('Organization / school','organization',e.client.organization)+field('Secondary contact details','secondaryContact',e.secondaryContact)+select('Communication preference','communication',e.communication||'Email',['Email','Phone','Text'])+(isNew ? area('Internal admin notes','notes',e.notes) : `<div class="wide">${eventDisclosure('Internal admin notes',area('Notes','notes',e.notes))}</div>`),'overview')+
 section('Event planner',plannerLinks+`<div class="wide hint" id="plannerGuide"></div>`+select('Planner status','plannerStatus',e.plannerStatus,options.plannerStatus)+select('Music status','musicStatus',e.musicStatus,options.musicStatus)+area('Planner answers & timeline','planner',e.planner)+area('Must-play, do-not-play, and special songs','music',e.music),'planning')+
 section('Contract',
  `<div class="wide event-hq-links"><button type="button" data-prepare-contract>Prepare & send contract →</button>${isNew?'':`<a class="button secondary" href="#client-plan/${esc(e.id)}?contract">Open contract workspace →</a>`}</div>
  <p class="wide input-guidance">Preparing a contract saves this booking first.${isNew?'':' Open the contract workspace to view, print or download an existing agreement.'}</p>`+
  (isNew ? contractControls : `<div class="wide"><p>Contract status: <strong>${esc(e.contractStatus)}</strong></p>${eventDisclosure('Manual contract status',contractControls)}</div>`),docTab)+
 section('Payments & invoices',
  `<p class="wide">Stripe payments update after confirmation. Enter cash, checks and money orders manually. Total paid includes the retainer.</p>${!isNew&&e.type==='School dance'?`<div class="wide">${eventLink('school-invoices',e,'School invoices & check payments →')}</div>`:''}<div class="wide" id="financePackageSummary"></div>`+
  field('Package / services subtotal ($)','subtotal',e.weddingPackage?.total??e.subtotal??e.amount,'number','min="0" step="0.01" required')+
  field('Contract amount after discount ($)','amount',e.amount,'number','min="0" step="0.01" required readonly')+
  (isNew ? discounts+retainerControls : `<div class="wide">${eventDisclosure('Retainer & discounts',`<div class="grid">${retainerControls}${discounts}</div>`)}</div>`)+
  field('Retainer received ($)','depositReceived',e.depositReceived,'number','min="0" step="0.01" required')+
  field('Total paid including retainer ($)','paid',e.paid,'number','min="0" step="0.01" required')+
  `<p class="wide hint">Use the manual payment records below for new cash, check, or money order payments. This total remains editable for older payments that predate payment records; avoid entering the same payment twice.</p>`+
  field('Retainer due','depositDue',e.depositDue,'date')+field('Balance due','balanceDue',e.balanceDue,'date')+
  `<div class="wide">${paymentGuide(e,esc,money)}</div><div class="wide"><small>Remaining balance</small><div class="amount" id="balance"></div></div>`,'finance')+
  actions+'</form>';
 const form=app.querySelector('#booking');
 if(!isNew)bindPlaybookButton(app.querySelector('[data-open-playbook]'),{id:e.id,api,message});
 const saveButton=form.querySelector('#saveBooking');
 const contractButton=form.querySelector('[data-prepare-contract]');
 if (!isNew) {
  const buttons=document.createElement('div');
  buttons.className='wide event-hq-links';
  buttons.innerHTML='<button type="button" data-email-client>Email client</button> <button type="button" class="secondary" data-booking-email>Review booking confirmation</button>';
  buttons.querySelector('[data-email-client]').onclick=()=>composeEmail(api,{to:e.client.email,subject:'',body:''});
  buttons.querySelector('[data-booking-email]').onclick=()=>composeEmail(api,{
   to:e.client.email,
   subject:'Booking confirmation for '+e.name,
   body:'Hi '+e.client.name+',\n\nI’m writing to confirm your booking for '+e.name+' on '+e.date+'.\n\nThanks,\nDJ Jesse B.'
  });
  form.querySelector('[name=email]').closest('label').after(buttons);
 }

 let preparingContract=false;
 contractButton.onclick=()=>{
  preparingContract=true;
  form.requestSubmit(saveButton);
  preparingContract=false;
 };
 if(!isNew)mountStripePayments({root:form.querySelector('[data-section=finance]'),event:e,api,admin:true,esc,money,message});
 if(!isNew&&e.type!=='School dance')mountEventPayments({
  root:app,event:e,api,esc,money,message,
  onUpdated:async()=>{
   e=await api('events/'+e.id);
   form.elements.depositReceived.value=e.depositReceived;
   form.elements.paid.value=e.paid;
   calc();
   events=await api('events');
  }
 });
 bindTimeFields(form);
 const packageEditor=mountPackageEditor({form,event:e,esc,money,changed:()=>dirty=true});
 if(!isNew){
  const bookingSections=[...form.querySelectorAll(':scope > [data-section=overview]')];
  const bookingDetails=document.createElement('details');
  bookingDetails.className='event-hq-disclosure';
  bookingDetails.dataset.section='overview';
  bookingDetails.innerHTML='<summary>Booking details & package</summary>';
  bookingSections[0].before(bookingDetails);
  bookingDetails.append(...bookingSections);
  form.insertAdjacentHTML('afterbegin',eventNextActions(e));
  const documentControls=document.createElement('section');
  documentControls.dataset.section='documents';
  documentControls.innerHTML=eventDisclosure('Insurance / COI','<div data-insurance-panel></div>');
  app.append(documentControls);
  insurance.renderEvent(e,documentControls.querySelector('[data-insurance-panel]'));
  const activity=document.createElement('section');
  activity.className='card';
  activity.dataset.section='activity';
  activity.innerHTML=`<h2>Planner activity</h2><p>${e.plannerLastSavedAt?`Last saved ${esc(new Date(e.plannerLastSavedAt).toLocaleString())}`:'No planner save recorded.'}</p>`;
  app.append(activity);
  mountFollowups({app,event:e,api,esc,message,workspace:'activity',isBookingDirty:()=>dirty,closeoutNote,onClosed:(saved,note)=>{dirty=false;editor(saved,tab,note);}}).catch(error=>message(error.message,true));
 }
 const tabs=()=>{
  app.querySelectorAll('[data-section]').forEach(el=>{
   el.hidden=el.dataset.section!==tab||!!el.dataset.eventTypes&&!el.dataset.eventTypes.split('|').includes(form.elements.type.value);
  });
  app.querySelectorAll('[data-tab]').forEach(button=>{
   const selected=button.dataset.tab===tab;
   button.classList.toggle('active',selected);
   button.setAttribute('aria-pressed',String(selected));
  });
  form.querySelector('.actions').hidden=tab==='activity';
 };
 const openTab=(id,focus=false)=>{
  tab=id;
  tabs();
  const header=app.querySelector('.event-hq-header');
  if(header && header.getBoundingClientRect().top<=0)app.scrollIntoView();
  if(focus)app.querySelector(`[data-tab="${id}"]`)?.focus({preventScroll:true});
 };
 app.querySelectorAll('[data-tab]').forEach(button=>button.onclick=()=>openTab(button.dataset.tab));
 app.querySelectorAll('[data-open-event-tab]').forEach(button=>button.onclick=()=>openTab(button.dataset.openEventTab,true));
 tabs();
 function guide(){const type=form.elements.type.value;document.querySelector('#plannerGuide').textContent=type==='Wedding'?'Wedding structure: couple & wedding party • ceremony and processional • introductions • first dance & parent dances • toasts • dinner • special traditions • final song • timeline and pronunciation notes.':type==='School dance'?'School dance structure: advisor & school contacts • theme and schedule • clean-music policy • student requests / playlist links • do-not-play rules • announcements • supervision and safety • setup and power • request deadline.':'General structure: key contacts • schedule • announcements • music preferences • venue logistics.';}
 const calc=()=>{packageEditor.updateFinance();if(form.elements.depositRequired){const custom=form.elements.depositOverride.checked;form.elements.depositRequired.readOnly=!custom;if(!custom){const total=Number(form.elements.amount.value||0);form.elements.depositRequired.value=calculateDeposit(total);}document.querySelector('#depositHelp').textContent=custom?(Number(form.elements.depositRequired.value)===0?'Retainer waived for this booking. The agreed event balance remains payable under the contract.':'Custom retainer for this booking. This amount will be saved and included in the contract.'):depositPolicy;}const remaining=money(Number(form.elements.amount.value)-Number(form.elements.paid.value));form.querySelector('#balance').textContent=remaining;const headerBalance=app.querySelector('#eventHqBalance');if(headerBalance)headerBalance.textContent=remaining;};guide();calc();
 form.addEventListener('input',()=>{dirty=true;document.querySelector('#saveState').textContent='Unsaved changes';calc();guide();if(event.target===form.elements.type)tabs();});
 form.addEventListener('invalid',event=>{const parent=event.target.closest('[data-section]');if(parent){tab=parent.dataset.section;tabs();}},true);
 form.onsubmit=async event=>{event.preventDefault();const prepareContract=preparingContract;let weddingPackage,schoolPackage,privatePackage;try{weddingPackage=packageEditor.read();schoolPackage=packageEditor.readSchool();privatePackage=packageEditor.readPrivate();}catch(err){message(err.message,true);return;}const data=Object.fromEntries(new FormData(form));const payload={...data,weddingPackage,schoolPackage,privatePackage,version:e.version,client:{name:data.clientName,email:data.email,phone:data.phone,organization:data.organization}};for(const k of ['amount','subtotal','discount','depositRequired','depositReceived','paid','guests'])payload[k]=Number(data[k]);saveButton.disabled=true;contractButton.disabled=true;
 try{const saved=await api('events'+(isNew?'':'/'+e.id),isNew?'POST':'PUT',payload);const selectedPackage=payload.weddingPackage||payload.schoolPackage||payload.privatePackage;const savedPackage=payload.weddingPackage?saved.weddingPackage:payload.schoolPackage?saved.schoolPackage:payload.privatePackage?saved.privatePackage:null;if(selectedPackage&&(!savedPackage||Object.keys(selectedPackage.selection||{}).some(key=>JSON.stringify(selectedPackage.selection[key])!==JSON.stringify(savedPackage.selection?.[key])))){dirty=true;throw Error('Booking was submitted, but the selected package or lighting upgrades could not be verified. Reopen the booking before making further changes.');}if(Boolean(saved.depositOverride)!==Boolean(payload.depositOverride)||Math.abs(Number(saved.depositRequired)-Number(payload.depositRequired))>0.009){dirty=true;throw Error('Booking was submitted, but the retainer amount was not saved as selected. Reopen the booking and verify the amount.');}dirty=false;events=await api('events');if(prepareContract)location.hash=`#client-plan/${saved.id}?contract`;else if(location.hash===`#event/${saved.id}`)editor(saved,tab);else location.hash=`#event/${saved.id}`;const calendarSync=saved._calendarSync||{};const calendarWarning=calendarSync.status==='error'?` Calendar sync failed: ${calendarSync.error}`:'';const conflictWarning=calendarSync.conflicts?.length?` ${calendarSync.conflicts.length} scheduling conflict(s) detected.`:'';message('Booking saved successfully.'+calendarWarning+conflictWarning,Boolean(calendarWarning||conflictWarning));}catch(err){message(err.message,true,err.field);saveButton.disabled=false;contractButton.disabled=false;}};
}
const music=musicUI({api,app,head,esc,date,message});
const booking=bookingUI({api,app,head,esc,field,area,money,message});
const portal=portalUI({api,app,head,esc,field,area,money,date,message,onDirty:value=>dirty=value,onLogin:async result=>{auth=result;dirty=false;shell();if(result.user.role==='admin')options=await api('options');const target=result.user.role==='admin'?(/^#(?:event\/[^/?]+|music-admin(?:\/[^/?]+)?)$/.test(location.hash)?location.hash:'#dashboard'):(result.eventId?'#portal/'+encodeURIComponent(result.eventId):/^#portal\/[a-f0-9-]+$/.test(location.hash)?location.hash:'#portal');if(location.hash===target||result.eventId){history.replaceState(null,'',target);await route();}else location.hash=target;}});
const setup=setupUI({api,app,head,esc,money,message,onComplete:async session=>{auth=session;dirty=false;shell();if(session.user?.role==='admin')options=await api('options');location.hash='#dashboard';await route();}});
function shell(){document.querySelector('.header-song-requests').hidden=auth.user?.role!=='admin';const nav=document.querySelector('nav');nav.innerHTML=(auth.user?(auth.user.role==='admin'?'<a href="#dashboard"><span class="nav-icon" aria-hidden="true">◈</span><span>Dashboard</span></a><a href="#events"><span class="nav-icon" aria-hidden="true">▦</span><span>Events</span></a><a href="#new"><span class="nav-icon" aria-hidden="true">＋</span><span>New booking</span></a><a href="#requests"><span class="nav-icon" aria-hidden="true">◇</span><span>Date requests</span></a><a href="#music-admin"><span class="nav-icon" aria-hidden="true">♫</span><span>Song requests</span></a>' + (location.hostname === 'staging.music-matters.me' ? '<a href="./mix-lounge.php"><span class="nav-icon" aria-hidden="true">♫</span><span>Mix Lounge</span></a>' : '') + '<a href="#finance"><span class="nav-icon" aria-hidden="true">＄</span><span>Financial Center</span></a><a href="#social-media"><span class="nav-icon" aria-hidden="true">▤</span><span>Social Media</span></a><a href="#insurance"><span class="nav-icon" aria-hidden="true">▣</span><span>Insurance</span></a><a href="#settings"><span class="nav-icon" aria-hidden="true">⚙</span><span>Settings</span></a>':'<a href="#portal"><span class="nav-icon" aria-hidden="true">◈</span><span>My events</span></a>')+'<button type="button" class="secondary" id="logout">Sign out</button>':'');document.querySelector('header').firstElementChild.textContent=auth.user?(auth.user.role==='admin'?'ADMIN WORKSPACE':'CLIENT PORTAL'):(window.djDeskConfig?.brandName?(window.djDeskConfig.brandName.toUpperCase()+' · LIVE DESK'):'LIVE EVENT WORKSPACE');if(auth.user)document.querySelector('#logout').onclick=async()=>{if(dirty&&!confirm('Discard unsaved changes and sign out?'))return;try{await api('auth/logout','POST',{});auth={user:null};dirty=false;history.replaceState(null,'',location.pathname+'#dashboard');shell();portal.login();}catch(error){message('Sign-out failed: '+error.message,true);}};}
let previous=location.hash||'#dashboard',ignoring=false;
async function route(){if(ignoring){ignoring=false;return;}if(dirty&&!confirm('Leave this event and discard unsaved changes?')){ignoring=true;location.hash=previous;return;}dirty=false;previous=location.hash||'#dashboard';message('');const hash=location.hash||'#dashboard';music.stop();document.body.classList.toggle('guest-music-page',hash.startsWith('#music/'));if(hash.startsWith('#music/')){await music.guest(hash.slice(7));return;}if(hash.startsWith('#invite/')){portal.login(hash.slice(8));return;}if(hash==='#inquire'||hash.startsWith('#inquire/')){await booking.intake(hash.split('/')[1]||'');return;}if(hash.startsWith('#inquiry-update/')){await booking.updateDetails(...hash.slice(16).split('/'));return;}if(!auth.user){portal.login();return;}document.querySelectorAll('nav a').forEach(a=>a.classList.toggle('active',a.hash===hash));try{if(auth.user.role==='client'){if(hash.startsWith('#portal/'))await portal.plan(hash.slice(8));else await portal.home();return;}if(hash==='#social-media'){social.center();return;}if(hash==='#finance'){events=await api('events');await finances.center();return;}if(hash==='#insurance'){events=await api('events');insurance.center();return;}if(hash==='#requests'){await booking.requests();return;}if(hash==='#settings'){await setup.settings();return;}if(hash.startsWith('#client-plan/')){await portal.plan(hash.slice(13).split('?')[0],true);return;}if(hash.startsWith('#school-invoices/')){const id=hash.slice(17).split('?')[0],e=await api('events/'+id);app.innerHTML=head('SCHOOL BILLING','Invoices & check payments',esc(e.name)+' · '+date(e.date),'<a class="button secondary" href="#event/'+id+'">← Back to Event HQ</a>');await mountSchoolInvoices({api,app,event:e,esc,money,message});return;}if(hash==='#music-admin'){await music.events();return;}if(hash.startsWith('#music-admin/')){await music.queue(hash.slice(13));return;}events=await api('events');requests=await api('admin/requests');if(hash.startsWith('#insights/'))insights(hash.slice(10));else if(hash==='#new')editor();else if(hash==='#events')list();else if(hash.startsWith('#event/')){const e=await api('events/'+hash.slice(7));editor(e);}else dashboard();}catch(err){if(auth.user)app.innerHTML='<div class="empty"><h1>Unable to open this workspace</h1><p>Refresh or choose another event.</p></div>';message(err.message,true,err.field);}}
window.addEventListener('hashchange',route);window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue='';}});
try{const status=await api('setup/status');if(!status.configured){setup.wizard(status);}else if(!status.dbConnected){setup.dbRecovery(status);}else{auth=await api('auth/me');shell();if(auth.user?.role==='admin')options=await api('options');await route();}}catch(err){message(err.message,true,err.field);}

