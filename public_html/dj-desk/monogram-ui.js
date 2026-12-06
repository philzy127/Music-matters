export const monogramImage=value=>typeof value==='string'&&/^data:image\/(?:png|jpeg);base64,[A-Za-z0-9+/]+={0,2}$/.test(value)?value:'';

export const monogramFields=`<div class="wide"><h3>Monogram</h3>
   <label>Upload a monogram (optional)<input type="file" data-monogram-input accept="image/png,image/jpeg"></label>
   <p class="hint">PNG or JPG, up to 2 MB. Save your draft to keep the image.</p>
   <img data-monogram-preview alt="Event monogram preview" width="160" style="max-width:100%;max-height:160px;object-fit:contain" hidden>
   <button type="button" class="secondary" data-remove-monogram hidden>Remove monogram</button>
   <p role="status" data-monogram-status></p></div>`;

export function bindMonogram(form,value,changed){
 let monogram=monogramImage(value);
 const monogramInput=form.querySelector('[data-monogram-input]');
 const monogramPreview=form.querySelector('[data-monogram-preview]');
 const monogramStatus=form.querySelector('[data-monogram-status]');
 const removeMonogram=form.querySelector('[data-remove-monogram]');
 function showMonogram(){
  monogramPreview.hidden=removeMonogram.hidden=!monogram;
  if(monogram)monogramPreview.src=monogram;
  else monogramPreview.removeAttribute('src');
 }
 monogramInput.addEventListener('change',()=>{
  const file=monogramInput.files[0];
  monogramInput.setCustomValidity('');
  if(!file)return;
  const reject=message=>{
   monogramInput.value='';
   monogramInput.setCustomValidity('');
   monogramStatus.textContent=message;
  };
  if(!['image/png','image/jpeg'].includes(file.type)||file.size>2097152){
   reject('Choose a PNG or JPG up to 2 MB.');
   return;
  }
  monogramInput.setCustomValidity('Wait for the monogram preview before saving.');
  monogramStatus.textContent='Preparing preview…';
  const reader=new FileReader();
  reader.onerror=()=>{
   if(monogramInput.files[0]===file)reject('This image could not be read. Choose another file.');
  };
  reader.onload=async()=>{
   const image=new Image();
   image.src=reader.result;
   try{await image.decode();}catch{
    if(monogramInput.files[0]===file)reject('This image could not be opened. Choose another file.');
    return;
   }
   if(monogramInput.files[0]!==file)return;
   if(image.naturalWidth>4096||image.naturalHeight>4096){
    reject('Choose a monogram up to 4096 pixels per side.');
    return;
   }
   monogram=reader.result;
   monogramInput.setCustomValidity('');
   showMonogram();
   monogramStatus.textContent='Monogram ready. Save your draft to keep it.';
   changed();
  };
  reader.readAsDataURL(file);
 });
 removeMonogram.onclick=()=>{
  monogram='';
  monogramInput.value='';
  monogramInput.setCustomValidity('');
  showMonogram();
  monogramStatus.textContent='Monogram removed. Save your draft to keep this change.';
  changed();
 };
 showMonogram();
 return ()=>monogram;
}
