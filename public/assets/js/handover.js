(()=>{'use strict';const root=document.querySelector('.handover');if(!root)return;const motion=window.matchMedia('(prefers-reduced-motion: reduce)').matches;function focus(el){if(!el)return;el.scrollIntoView({block:'start',behavior:motion?'instant':'smooth'});const target=el.querySelector('input:not([type=hidden]),select,textarea,button,a,summary')||el;target.focus({preventScroll:true});}function focusHash(){focus(document.querySelector('.handover .error')||document.getElementById(location.hash.slice(1)));}window.addEventListener('pageshow',()=>setTimeout(focusHash,30));window.addEventListener('hashchange',focusHash);

root.querySelectorAll('[data-discrepancy]').forEach(toggle=>{const field=toggle.form.querySelector('[data-discrepancy-field]'),input=field.querySelector('textarea');const show=()=>{field.hidden=!toggle.checked;input.required=toggle.checked;if(toggle.checked)input.focus();};field.hidden=!toggle.checked;input.required=toggle.checked;toggle.addEventListener('change',show);});
const form=root.querySelector('[data-handover-wizard]');if(!form)return;let step=0;const panels=[...form.querySelectorAll('[data-step]')];const labels=[...form.querySelectorAll('[data-step-label]')];const review = panels[0].querySelectorAll('input[type="checkbox"][required]');
const counter = form.querySelector('[data-review-count]');
function updateCount() {
    if (!counter || !review.length) return;
    const done = [...review].filter(box => box.checked).length;
    counter.textContent = done + ' of ' + review.length + ' sections reviewed';
}
panels[0].addEventListener('change', updateCount);
window.addEventListener('pageshow', updateCount);
updateCount();

function focusStep() {
    const target = panels[step].querySelector('h2') || panels[step];
    target.tabIndex = -1;
    target.focus({preventScroll:true});
    panels[step].scrollIntoView({block:'start', behavior:motion?'instant':'smooth'});
}
function show(){if(step===2)form.dataset.confirm='Submit this handover with its original open items and notes?';else delete form.dataset.confirm;panels.forEach((p,i)=>{p.hidden=i!==step;p.querySelectorAll('input,textarea,select').forEach(field=>field.disabled=i!==step);});labels.forEach((label,i)=>{if(i===step)label.setAttribute('aria-current','step');else label.removeAttribute('aria-current');});}show();function valid(){const fields=[...panels[step].querySelectorAll('input,textarea,select')];return fields.every(field=>field.reportValidity());}form.addEventListener('click',ev=>{if(ev.target.closest('[data-next]')){if(!valid())return;step=Math.min(2,step+1);if(step===2){const area=form.querySelector('[data-submission-summary]');area.replaceChildren();['recipient_id','duty_start','duty_end','notes'].forEach(name=>{const field=form.elements[name],p=document.createElement('p');p.textContent=({recipient_id:'Incoming Staff',duty_start:'Duty Started (UTC)',duty_end:'Duty Ended (UTC)',notes:'Notes'}[name])+': '+(field.tagName==='SELECT'?field.selectedOptions[0].textContent:(name.startsWith('duty_')?field.value.replace(/^(\d{4})-(\d{2})-(\d{2})T/,'$3/$2/$1 '):field.value||'None'));area.append(p);});}show();focusStep();}if(ev.target.closest('[data-back]')){step=Math.max(0,step-1);show();focusStep();}});form.addEventListener('submit',ev=>{if(step!==2){ev.preventDefault();return;}panels.forEach(p=>p.querySelectorAll('input,textarea,select').forEach(f=>f.disabled=false));});})();
