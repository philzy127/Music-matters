import {inquiryFields,bindUnknowns} from './inquiry-details.js?v=3';
import {additionalTimeControl,setAdditionalTimeAvailable,limitSchoolDancing} from './additional-time.js?v=205';
import {foamSticksControl} from './foam-sticks.js?v=205';
import {arrangeAddons} from './addon-layout.js?v=180';
import {schoolAddons,schoolPackages,quoteSchoolPackage} from './school-packages.js?v=221';
import {packageDetails,schoolPackageIntro,schoolPackageFeatures} from './package-ui.js?v=221';
import {calculateDeposit} from './pricing.js?v=180';
export function schoolIntake({body,key,api,esc,field,area,money,message,confirmRequest}){
  const promPackage=schoolPackages.find(pack=>pack.id==='prom');
  body.innerHTML=`<form><h2>Build your school event</h2><a class="button secondary school-faq-button" href="/faq/#school-bookings">Read the school dance FAQ</a><div data-school-choices hidden><p class="hint" data-recommendation></p><label data-duration>How long is the dance?<select name="duration"><option value="standard2">2 hours — $400</option><option value="standard3" selected>3 hours — $600</option><option value="standard4">4 hours — $800</option></select></label>${field('How many guests are expected?','guests','','number','required min="1" max="100000" step="1"')}<p class="input-guidance" data-school-duration-guide>Select the hours of DJ coverage you need, then add any à la carte upgrades.</p><details class="intake-package-comparison intake-addons" open><summary>Choose à la carte upgrades</summary><div class="grid package-options"><p class="input-guidance">Choose the coverage length that fits your event. Contact DJ Jesse B for events longer than four hours.</p>${additionalTimeControl()}<label>Lighting upgrade<select name="lighting"><option value="none">Included basic lighting</option><option value="uplighting">8 wireless uplights — $250</option><option value="advanced">Advanced dance-floor lighting — $500</option><option value="advancedUplighting">Advanced lighting + 8 wireless uplights — $750</option><option value="premium">Premium Lighting Package — $750</option></select><small data-lighting-description class="input-guidance"></small></label>${['glow'].map(k=>`<label class="check-row"><input type="checkbox" name="${k}"><span>${esc(schoolAddons[k].name)} — ${money(schoolAddons[k].price)}${schoolAddons[k].description?`<small>${esc(schoolAddons[k].description)}</small>`:''}</span>${k==='glow'?'<img data-addon-photo role="button" tabindex="0" aria-label="Enlarge Glow Party photo" title="Click to enlarge" class="glow-addon-preview" src="./glow-party-preview.webp?v=1" alt="Glow party example with fluorescent clothing under UV lighting; faces obscured" width="180" height="101" loading="lazy">':''}</label>`).join('')}${foamSticksControl()}</div></details><h2>Request your date</h2><div class="grid">${field('Contact name','name','','text','required maxlength="300"')}${field('School / organization','organization','','text','required maxlength="300"')}${field('Email address','email','','email','required')}${field('Phone (optional)','phone')}${field('Requested event date','date','','date','required')}${inquiryFields()}${area('Anything else we should know?','notes','')}</div><label>Is this event a prom?<select name="prom" required><option value="">Choose Yes or No</option><option>Yes</option><option>No</option></select></label><button type="button" class="secondary" data-view-prom hidden>View the prom package</button><dialog class="prom-package-dialog" aria-labelledby="prom-package-title"><h3 id="prom-package-title">${esc(promPackage.name)} · ${money(promPackage.price)}</h3>${schoolPackageIntro(promPackage,esc)}<ul class="package-features">${schoolPackageFeatures(promPackage,esc)}</ul><div class="actions"><button type="button" class="secondary" data-close-prom autofocus>Close</button><button type="button" data-choose-prom>Choose the Total Prom Experience</button></div></dialog><div data-quote aria-live="polite"></div><div class="prom-custom-quote" data-prom-details hidden><h3>Prom details for a custom quote</h3><p class="input-guidance">Share your timeline, spaces, and what you have in mind. If plans are still taking shape, write “TBD” and I’ll follow up.</p><label>Share details for your custom prom quote<textarea name="promDetails" rows="4" maxlength="3000" placeholder="For example: event schedule, venue spaces, a separate mocktail-hour sound setup, and any sound or lighting needs you’re considering."></textarea></label></div><p class="hint">Submitting a request does not reserve a date. DJ Jesse B will review availability and your selected services, then confirm the quote and retainer before preparing a contract.</p><label class="check-row"><input type="checkbox" name="demo" required><span>I confirm that the requested date and event details above are accurate.</span></label><button type="submit">Request this date</button></div></form>`;
  const form=body.querySelector('form'),el=form.elements;bindUnknowns(form);arrangeAddons(form);const summaryIntro=form.querySelector('.intake-summary-heading p');if(summaryIntro)summaryIntro.textContent='Review your selected coverage and upgrades below.';
  form.querySelector('[data-extra-time]').hidden=true;
  const promDialog=form.querySelector('.prom-package-dialog');
  const viewProm=form.querySelector('[data-view-prom]');
  const chooseProm=form.querySelector('[data-choose-prom]');
  let promPackageSelected=false;
  const usesPromPackage=()=>el.prom.value==='Yes'&&promPackageSelected;
  viewProm.onclick=()=>promDialog.showModal();
  form.querySelector('[data-close-prom]').onclick=()=>promDialog.close();
  chooseProm.onclick=()=>{
    promPackageSelected=!promPackageSelected;
    promDialog.close();
    render();
  };
  const selection=()=>({foamSticks:Number(el.foamSticks.value),id:usesPromPackage()?'prom':el.duration.value,guestCount:Number(el.guests.value),booth:'Premium',extraHalfHours:Number(el.extraHalfHours.value),lighting:el.lighting.value,bubbles:false,haze:false,glow:el.glow.checked,bubblesApproval:'Pending',hazeApproval:'Pending',additionalSound:false,extraTopPairs:0,extraSubwoofers:0,additionalCharge:0,chargeNote:''});
  function render(){
    const isProm=el.prom.value==='Yes';
    const usePromPackage=usesPromPackage();
    const revealProm=isProm&&viewProm.hidden;
    viewProm.hidden=!isProm;
    if(!isProm){
      promPackageSelected=false;
      if(promDialog.open)promDialog.close();
    }
    chooseProm.textContent=usePromPackage?'Use a standard school dance package':'Choose the Total Prom Experience';
    if(revealProm)promDialog.showModal();
    form.querySelector('[data-school-choices]').hidden=false;
    form.querySelector('[data-duration]').hidden=usePromPackage;
    el.duration.disabled=usePromPackage;
    form.querySelector('[data-school-duration-guide]').hidden=usePromPackage;
    form.querySelector('[data-prom-details]').hidden=!isProm;
    el.promDetails.required=isProm;
    limitSchoolDancing(el.extraHalfHours,usePromPackage?'prom':el.duration.value);
    form.querySelector('[data-recommendation]').textContent=usePromPackage?'The Total Prom Experience includes four hours of coverage. Choose any upgrades and share your event plans below.':'Choose 2, 3, or 4 hours of school dance coverage and any à la carte upgrades. For events longer than four hours, contact DJ Jesse B for a custom quote.';
    el.lighting.querySelector('[value=none]').textContent=usePromPackage?'Included advanced dance-floor lighting':'Included basic lighting';
    el.lighting.querySelector('[value=advanced]').textContent=usePromPackage?'Advanced dance-floor lighting — included':'Advanced dance-floor lighting — $500';
    el.lighting.querySelector('[value=advancedUplighting]').textContent=usePromPackage?'Included advanced lighting + 8 wireless uplights — $250':'Advanced lighting + 8 wireless uplights — $750';
    form.querySelector('[data-lighting-description]').textContent=el.lighting.value==='none'?(usePromPackage?'Advanced dance-floor lighting is included.':'Basic dance-floor lighting is included.'):el.lighting.value.split('+').map(k=>schoolAddons[k]?.description||'').filter(Boolean).join(' · ');
    try{
      const quote=quoteSchoolPackage(selection());
      const summary=packageDetails(quote,esc,money);
      form.querySelector('[data-quote]').innerHTML=usePromPackage?summary:summary.replace('Package selection total','Selected services total');
      const retainer=form.querySelector('[data-retainer]');if(retainer)retainer.textContent=money(calculateDeposit(quote.total));
    }catch(err){form.querySelector('[data-quote]').textContent=err.message;}
  }
  form.addEventListener('input',render);form.addEventListener('change',render);render();
  form.onsubmit=async event=>{
    event.preventDefault();
    const button=form.querySelector('[type=submit]');
    button.disabled=true;
    try{
      const data=Object.fromEntries(new FormData(form));
      const packageSelection=selection();
      const quote=quoteSchoolPackage(packageSelection);
      const prom=el.prom.value==='Yes';
      if(prom){
        data.notes=[data.notes,'Prom details for custom quote: '+data.promDetails].filter(Boolean).join('\n\n');
      }
      const result=await api('intake/requests','POST',{
        ...data,key,type:'School dance',prom,guests:Number(el.guests.value),demo:el.demo.checked,selection:packageSelection,quote
      });
      confirmRequest(result,data.email,'school event',prom?'Prom inquiries receive a custom quote before contract preparation.':'');
    }catch(err){
      message(err.message,true,form.elements.namedItem(err.field)||err.field);
      button.disabled=false;
    }
  };
 }
