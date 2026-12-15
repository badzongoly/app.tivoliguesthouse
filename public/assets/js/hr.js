(()=>{'use strict';
const wizard=document.querySelector('[data-hr-wizard]');
if (wizard) {
    let step = 0;
    const panels = [...wizard.querySelectorAll('[data-hr-panel]')];
    const steps = [...wizard.querySelectorAll('[data-hr-step]')];
    const progress = wizard.querySelector('[data-hr-progress]');
    const back = wizard.querySelector('[data-hr-back]');
    const next = wizard.querySelector('[data-hr-next]');
    const review = wizard.querySelector('[data-hr-review]');

    function refreshReview() {
        review.replaceChildren();
        const add = (title, text) => {
            const label = document.createElement('dt'), value = document.createElement('dd');
            label.textContent = title;
            value.textContent = text || 'Not entered';
            review.append(label, value);
        };
        for (const [field, title] of [['name','Full name'], ['job','Job title'], ['department','Department']]) {
            add(title, wizard.elements.namedItem(field).value.trim());
        }
        const checklist = wizard.querySelectorAll('.hr-check input[type=checkbox]');
        const completed = [...checklist].filter(input => input.checked).length;
        add('Onboarding', completed + ' of ' + checklist.length + ' checked');
        review.hidden = false;
    }

    function show(index, focus = false) {
        step = index;
        const last = step === panels.length - 1;
        panels.forEach((panel, i) => { panel.hidden = i !== step; });
        steps.forEach((button, i) => {
            if (i === step) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        });
        progress.textContent = 'Step ' + (step + 1) + ' of ' + steps.length + steps[step].querySelector('span').textContent;
        progress.hidden = false;
        back.hidden = step === 0;
        next.hidden = last;
        if (last) refreshReview();
        if (focus) {
            const heading = panels[step].querySelector('h2');
            heading.tabIndex = -1;
            heading.focus({preventScroll:true});
            progress.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
        }
    }

    steps.forEach((button, i) => button.addEventListener('click', () => show(i, true)));
    back.addEventListener('click', () => show(Math.max(0, step - 1), true));
    next.addEventListener('click', () => {
        const invalid = panels[step].querySelector(':invalid');
        if (invalid) { invalid.reportValidity(); return; }
        show(Math.min(panels.length - 1, step + 1), true);
    });
    // The draft can still be saved from any step. When validating all panels,
    // reveal the first invalid field before the browser tries to focus it.
    wizard.addEventListener('invalid', event => {
        const first = wizard.querySelector(':invalid');
        const panel = first?.closest('[data-hr-panel]');
        if (panel && first === event.target) show(panels.indexOf(panel));
    }, true);
    show(0);
}
document.querySelectorAll('[data-hr-rich-form]').forEach(form=>{const editor=form.querySelector('[data-hr-editor]'),value=form.querySelector('[data-hr-rich-value]');form.querySelectorAll('[data-hr-format]').forEach(button=>{button.addEventListener('mousedown',event=>event.preventDefault());button.addEventListener('click',()=>{editor.focus();document.execCommand(button.dataset.hrFormat,false,null);});});editor.addEventListener('paste',event=>{event.preventDefault();document.execCommand('insertText',false,event.clipboardData.getData('text/plain'));});form.addEventListener('submit',event=>{if(!editor.innerText.trim()){event.preventDefault();editor.focus();return;}value.value=editor.innerHTML;});});
const salary=document.querySelector('[data-hr-salary]');if(salary){const preferred=salary.elements.preferred;const sync=()=>{for(const key of ['momo_id','momo_name','momo_number'])salary.elements[key].required=preferred.value==='momo';for(const key of ['bank_id','bank_holder','bank_number'])if(salary.elements[key])salary.elements[key].required=preferred.value==='bank';};preferred.addEventListener('change',()=>{salary.elements.confirmed.checked=false;sync();});sync();}
})();
