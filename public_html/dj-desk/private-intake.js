import {inquiryFields,bindUnknowns} from './inquiry-details.js?v=3';
import {arrangeAddons} from './addon-layout.js?v=180';
import {serviceControls,readServices,syncTechnician} from './service-controls.js?v=214';
import {packageDetails} from './package-ui.js?v=221';
import {calculateDeposit} from './pricing.js?v=180';
export function privateIntake({body,key,api,esc,field,area,money,message,confirmRequest,type}){
  const corporate=type==='Corporate';body.innerHTML=`<form>${serviceControls({},corporate)}${field(corporate?'Expected number of attendees':'Expected number of guests','guests','','number','required min="1" max="100000" step="1"')}<div data-service-quote aria-live="polite"></div><h2>Request your date</h2><div class="grid">${field('Contact name','name','','text','required maxlength="300"')}${field(corporate?'Company / organization':'Organization (optional)','organization','','text',corporate?'required maxlength="300"':'')}${field('Email address','email','','email','required')}${field('Phone (optional)','phone')}${field('Requested event date','date','','date','required')}${inquiryFields()}${area(corporate?'Event details and special requests':'Tell us what we’re celebrating!','notes','')}</div><p class="hint">Availability and services require DJ approval. The <span data-retainer>calculated</span> retainer is non-refundable and used for administrative purposes. Planning access opens after the contract is signed and the retainer is paid. Effects require venue approval.</p><label class="check-row"><input type="checkbox" name="demo" required><span>I confirm that the event details and requested date above are accurate.</span></label><button type="submit">Request this date</button></form>`;
  const form=body.querySelector('form');bindUnknowns(form);if(!corporate){const notes=form.elements.notes,label=notes.closest('label');label.classList.add('private-celebration-details');notes.maxLength=2000;notes.rows=5;notes.placeholder='A milestone birthday? A Sweet Sixteen? A graduation party? An anniversary worth dancing about? Tell us who or what we’re celebrating, the age range of your guests, and the vibe you have in mind—from relaxed and feel-good to a full-on dance party. Any themes, surprises, or special moments? We’d love to hear!';const help=document.createElement('small');help.className='input-guidance';help.textContent='Make it yours—share a few details so Jesse can help bring your celebration to life. If you need more than 6 hours, mention that here too.';label.append(help);form.querySelector('.dj-service-panel').append(label);const guests=form.elements.guests.closest('label');guests.classList.add('private-guest-count');form.querySelector('.intake-package-comparison').before(guests);}arrangeAddons(form);const quote=()=>readServices(form,type,form.elements.guests.value);function render(){syncTechnician(form);try{form.querySelector('[data-service-quote]').innerHTML=packageDetails(quote(),esc,money);form.querySelector('[data-retainer]').textContent=money(calculateDeposit(quote().total));}catch(err){form.querySelector('[data-service-quote]').textContent=err.message;}}form.addEventListener('input',render);form.addEventListener('change',render);render();
  form.onsubmit=async event=>{
    event.preventDefault();
    const button=form.querySelector('[type=submit]');
    button.disabled=true;
    try{
      const data=Object.fromEntries(new FormData(form));
      const selectedQuote=quote();
      const retainer=money(calculateDeposit(selectedQuote.total));
      const result=await api('intake/requests','POST',{
        ...data,key,type,guests:Number(data.guests),demo:form.elements.demo.checked,quote:selectedQuote,selection:selectedQuote.selection
      });
      confirmRequest(result,data.email,corporate?'corporate event':'private event',`After date approval, you’ll receive a contract and a request for the ${retainer} retainer. Your planning app opens after you sign the contract and pay the retainer.`);
    }catch(err){
      message(err.message,true,form.elements.namedItem(err.field)||err.field);
      button.disabled=false;
    }
  };
}
