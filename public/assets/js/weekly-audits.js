(() => {
    const workspace = document.getElementById('audit-action');
    const error = document.querySelector('.weekly-audits .wa-error');
    const target = error || (location.hash === '#audit-action' && workspace);
    if (target) {
        target.tabIndex = -1;
        target.focus({preventScroll: true});
        target.scrollIntoView({block: 'start'});
    }
    const locationField = document.getElementById('audit-location');
    const result = document.getElementById('audit-result');
    const select = document.getElementById('audit-followup');
    const version = document.getElementById('audit-followup-version');
    const box = document.getElementById('audit-link');
    const outcome = document.getElementById('audit-outcome');
    if (!select) return;
    function update() {
        for (const option of select.options) {
            if (!option.value) continue;
            option.hidden = option.dataset.location !== locationField.value;
            option.disabled = option.hidden;
        }
        if (select.selectedOptions[0]?.disabled || result.value === 'pass') select.value = '';
        box.hidden = result.value === 'pass';
        version.value = select.selectedOptions[0]?.dataset.version || '';
        if (!outcome) return;
        outcome.hidden = false;
        outcome.dataset.result = result.value;
        outcome.textContent = box.hidden ? 'Pass records this audit without opening a follow-up.'
            : select.value ? 'This finding will be linked to follow-up #' + select.value + '.'
            : 'This finding will open a new follow-up. Eugene assigns the staff member and deadline.';
    }
    for (const field of [locationField, result, select]) field.addEventListener('change', update);
    window.addEventListener('pageshow', update);
    update();
})();
