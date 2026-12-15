(()=>{'use strict';const root=document.querySelector('.housekeeping');if(!root)return;const cleaning=root.querySelector('[data-cleaning-form]');
const inspection = root.querySelector('[data-inspection-form]');
function progress(form, reviewed, total, message) {
    const group = form.querySelector('.hk-progress');
    if (!group || !total) return;
    const bar = group.querySelector('progress');
    bar.max = total;
    bar.value = reviewed;
    group.hidden = false;
    group.querySelector('span').textContent = message;
}
function count() {
    if (cleaning) {
        const boxes = cleaning.querySelectorAll('[name="done[]"]');
        const done = cleaning.querySelectorAll('[name="done[]"]:checked').length;
        const step = cleaning.querySelector('[data-clean-step]:not([hidden])');
        const remaining = step?.querySelectorAll('[name="done[]"]:not(:checked)').length;
        const hint = remaining ? remaining + ' left in this step' : 'Step complete';
        progress(cleaning, done, boxes.length, done + ' of ' + boxes.length + ' checked · ' + hint);
    }
    if (!inspection) return;
    const total = inspection.querySelectorAll('[type=radio][value=pass]').length;
    const passed = inspection.querySelectorAll('[type=radio][value=pass]:checked').length;
    const failed = inspection.querySelectorAll('[type=radio][value=fail]:checked').length;
    const remaining = total - passed - failed;
    progress(inspection, passed + failed, total, passed + ' passed · ' + failed + ' need attention · ' + remaining + ' left');
    const hint = inspection.querySelector('[data-inspection-guidance]');
    if (!hint) return;
    hint.hidden = false;
    hint.dataset.result = remaining ? 'pending' : failed ? 'failed' : 'passed';
    hint.textContent = remaining ? 'Review every item before choosing an action.'
        : failed ? 'Some items need attention. Choose Return For Cleaning.'
        : 'All items passed. Confirm your inspection before releasing the room.';
}
root.addEventListener('click', event => {
    const clean = event.target.closest('[data-select-clean]');
    const inspect = event.target.closest('[data-select-inspect]');
    if (clean && cleaning) {
        for (const box of cleaning.querySelectorAll('[name="done[]"]')) box.checked = clean.dataset.selectClean === 'all';
    } else if (inspect && inspection) {
        for (const radio of inspection.querySelectorAll('[type=radio]')) {
            radio.checked = inspect.dataset.selectInspect === 'all' && radio.value === 'pass';
        }
    } else return;
    count();
});
root.addEventListener('change', count);
window.addEventListener('pageshow', count);
count();
root.addEventListener('submit',e=>{const f=e.target;if(f.dataset.pending){e.preventDefault();return;}f.dataset.pending='1';});
const target=root.querySelector('#housekeeping-error')||root.querySelector('#housekeeping-form')||root.querySelector('#housekeeping-status')||(location.hash?root.querySelector('#housekeeping-action'):null);if(target)requestAnimationFrame(()=>{target.focus({preventScroll:true});target.scrollIntoView({block:'start',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});});})();
