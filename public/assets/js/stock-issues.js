(()=>{const root=document.querySelector('.stock-issues');if(!root)return;

 const quantity=value=>{if(!/^(0|[1-9]\d{0,9})(\.\d{1,2})?$/.test(value))throw Error('Use a positive quantity with at most two decimal places.');const [a,b='']=value.split('.');return BigInt(a)*100n+BigInt(b.padEnd(2,'0'));};
 const decimal=n=>`${n<0?'-':''}${(n<0?-n:n)/100n}.${String((n<0?-n:n)%100n).padStart(2,'0')}`;
const correction=root.querySelector('#stockissue-release');if(correction){const f=correction.closest('form');const update=()=>{try{const original=BigInt(correction.dataset.original),qty=quantity(f.elements.qty.value);if(qty>=original)throw Error('Reduce only the verified mistaken excess.');const released=original-qty;correction.textContent='Safe Excess Released '+decimal(released)+' · Held From Sale '+decimal(BigInt(correction.dataset.held))+' → '+decimal(BigInt(correction.dataset.held)-released)+' · Recorded On Hand '+decimal(BigInt(correction.dataset.stock))+' Unchanged.';}catch(e){correction.textContent=e.message;}};f.addEventListener('input',update);update();}
const form=root.querySelector('#stockissue-report');
if(form){const f=form.elements,preview=root.querySelector('#stockissue-preview'),field=root.querySelector('#stockissue-count');
 function update(){const counted=f.position.value==='counted';
  form.dataset.confirm=counted?'Submit this report against the linked approved count? Its stock loss has already been deducted.':'Submit this report and hold the stated quantity from sale for admin review?';
  field.hidden=!counted;f.count_id.disabled=!counted;f.count_id.required=counted;
  delete preview.dataset.error;try{const qty=quantity(f.qty.value),available=BigInt(form.dataset.available),held=BigInt(form.dataset.held),stock=BigInt(form.dataset.stock);if(qty<=0n)throw Error('Choose a positive quantity.');if(f.kind.value==='missing'&&f.position.value==='held')throw Error('Missing stock cannot also be physically held.');if(counted){if(!f.count_id.value)throw Error('Choose the exact approved count loss.');preview.textContent='Disposition Only · No Second Deduction. Recorded On Hand '+decimal(stock)+' · Available '+decimal(available)+'.';}else{if(qty>available)throw Error('Quantity exceeds available stock after existing holds.');preview.textContent='After Submission: Recorded On Hand '+decimal(stock)+' · Held From Sale '+decimal(held+qty)+' · Available For Sale '+decimal(available-qty)+'. Admin review is required; no sale or payment is created.';}}
  catch(e){preview.dataset.error="true";preview.textContent=e.message;}
 }
 f.count_id.addEventListener('change',()=>{const option=f.count_id.selectedOptions[0];if(option?.dataset.qty){f.qty.value=option.dataset.qty;f.kind.value=option.dataset.kind;f.actual_at.value=option.dataset.time;}update();});form.addEventListener('input',update);form.addEventListener('change',update);update();
}
const focusAction=()=>{const target=root.querySelector('#stockissue-error')||root.querySelector('#stockissue-status')||root.querySelector('#stockissue-form')||root.querySelector('#stockissue-action');if(target){target.focus({preventScroll:true});if(location.hash||root.querySelector('#stockissue-form'))target.scrollIntoView({block:'start'});}};window.addEventListener('pageshow',()=>requestAnimationFrame(focusAction));window.addEventListener('hashchange',focusAction);requestAnimationFrame(focusAction);
})();
