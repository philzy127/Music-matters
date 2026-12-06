export function weddingVenueFields() {
 return `<fieldset class="inquiry-venue-details wedding-venue-details"><legend>Venue and event hours</legend>
  <label class="check-row"><input type="checkbox" data-venue-undecided> Venue not decided yet</label>
  <div class="grid">
   <label>Venue name<input name="venue" maxlength="250"></label>
   <label>Venue address<input name="address" maxlength="500" placeholder="Street address, city and state"></label>
   <div><label>Event start time<input name="startTime" type="time"></label>
    <label class="check-row"><input type="checkbox" data-unknown="startTime"> Event start time unknown</label></div>
   <div><label>Event end time<input name="endTime" type="time"></label>
    <label class="check-row"><input type="checkbox" data-unknown="endTime"> Event end time unknown</label></div>
  </div>
 </fieldset>`;
}

export const weddingReview = `<section class="wedding-request-review" aria-labelledby="wedding-request-review-title">
 <h3 id="wedding-request-review-title">Review your request</h3>
 <dl data-wedding-review></dl>
 <p class="hint">Sending this request does not reserve your date. DJ Jesse B will review availability and follow up about the contract and non-refundable retainer. Planning access opens after the contract is signed and the retainer is paid.</p>
</section>`;

const requiredMessages = {
 ceremony: 'Choose Yes or No for ceremony coverage.',
 cocktail: 'Choose Yes or No for cocktail-hour coverage.',
 packageId: 'Choose a wedding package.',
 guests: 'Enter the expected number of guests.',
 name: 'Enter your name.',
 email: 'Enter your email address.',
 date: 'Choose your wedding date.',
 demo: 'Confirm that the details are accurate before requesting your date.'
};

export function bindWeddingReview(form, esc, money) {
 const fields = form.elements;
 const venueUndecided = form.querySelector('[data-venue-undecided]');
 const review = form.querySelector('[data-wedding-review]');
 const value = name => fields[name].value.trim();
 venueUndecided.addEventListener('change', () => {
  fields.venue.disabled = fields.address.disabled = venueUndecided.checked;
 });

 const errors = new Map();
 for (const field of form.querySelectorAll('[required]')) {
  const error = document.createElement('small');
  error.className = 'wedding-field-error';
  error.id = 'wedding-error-' + field.name;
  error.hidden = true;
  const label = field.closest('label');
  const group = document.createElement('div');
  label.before(group);
  group.append(label, error);
  errors.set(field, error);
 }
 function showError(field) {
  const error = errors.get(field);
  if (!error) return;
  const validity = field.validity;
  let text = field.validationMessage;
  if (validity.valueMissing) text = requiredMessages[field.name];
  if (validity.typeMismatch && field.name === 'email') text = 'Enter an email address like name@example.com.';
  if (field.name === 'guests' && (validity.rangeUnderflow || validity.rangeOverflow || validity.stepMismatch)) {
   text = 'Enter a whole number from 1 to 100,000.';
  }
  error.textContent = text;
  error.hidden = validity.valid;
  field.setAttribute('aria-invalid', String(!validity.valid));
  if (validity.valid) field.removeAttribute('aria-describedby');
  else field.setAttribute('aria-describedby', error.id);
 }
 let firstInvalid;
 form.addEventListener('invalid', event => {
  event.preventDefault();
  showError(event.target);
  if (firstInvalid) return;
  firstInvalid = event.target;
  setTimeout(() => {
   firstInvalid.focus();
   firstInvalid = null;
  }, 0);
 }, true);
 form.addEventListener('focusout', event => {
  const field = event.target;
  if (errors.has(field) && field.name !== 'demo' && (field.value || !errors.get(field).hidden)) showError(field);
 });
 for (const eventName of ['input', 'change']) {
  form.addEventListener(eventName, event => {
   if (errors.get(event.target)?.hidden === false) showError(event.target);
  });
 }

 const dateFormat = new Intl.DateTimeFormat('en-US', {dateStyle:'long',timeZone:'UTC'});
 const timeFormat = new Intl.DateTimeFormat('en-US', {timeStyle:'short',timeZone:'UTC'});
 const time = name => value(name) ? timeFormat.format(new Date('2000-01-01T' + value(name) + 'Z')) : 'Undecided';
 return (total, retainer) => {
  for (const [field, error] of errors) {
   if (!error.hidden && field.validity.valid) showError(field);
  }
  const rows = [
   ['Wedding date', value('date') ? dateFormat.format(fields.date.valueAsDate) : 'Choose a date'],
   ['Contact', [value('name'),value('email'),value('phone')].filter(Boolean).join(' · ') || 'Enter your contact details'],
   ['Venue', venueUndecided.checked ? 'Not decided yet' : [value('venue'),value('address')].filter(Boolean).join(' · ') || 'Not provided'],
   ['Event hours', time('startTime') + ' to ' + time('endTime')],
   ['Package total', total === undefined ? 'Choose your coverage' : money(total)],
   ['Retainer', retainer === undefined ? 'Calculated after package selection' : money(retainer)]
  ];
  review.innerHTML = rows.map(([label, text]) => `<div><dt>${label}</dt><dd>${esc(text)}</dd></div>`).join('');
 };
}
