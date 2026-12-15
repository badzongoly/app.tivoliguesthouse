(() => {
  'use strict';
  const root = document.querySelector('.stock-counts');
  if (!root) return;
  const picker = root.querySelector('[data-count-picker]');
  if (picker) {
    const input = picker.querySelector('[data-count-search]');
    const list = picker.querySelector('#sc-items');
    const items = [...list.querySelectorAll('[data-count-item]')].map(row => ({
      row, box: row.querySelector('input'), name: row.textContent.toLocaleLowerCase()
    }));
    const summary = picker.querySelector('[data-count-summary]');
    const review = picker.querySelector('[data-count-review]');
    const start = picker.querySelector('[data-count-start]');
    const select = picker.querySelector('[data-count-select]');
    const clear = picker.querySelector('[data-count-clear]');
    const total = () => items.reduce((n, item) => n + Number(item.box.checked), 0);
    const max = 50;
    let selectedOnly = false;
    review.hidden = false;
    function update(message = '') {
      const n = total();
      if (!n) selectedOnly = false;
      const term = input.value.trim().toLocaleLowerCase();
      let shown = 0, checked = 0;
      for (const {row, box, name} of items) {
        const visible = selectedOnly ? box.checked : name.includes(term);
        if (row.hidden === visible) row.hidden = !visible;
        if (visible) { shown++; if (box.checked) checked++; }
      }
      review.textContent = selectedOnly ? 'All Items' : 'Show Selected';
      review.setAttribute('aria-pressed',String(selectedOnly));
      review.disabled = !n;
      select.disabled = n >= max || checked === shown;
      clear.disabled = !checked;
      summary.textContent = message || (n + ' of 50 items selected · ' + shown + ' shown');
      start.disabled = n < 1 || n > max;
      start.textContent = n ? 'Start Counting (' + n + ')' : 'Start Counting';
      picker.querySelector('[data-count-empty]').hidden = shown !== 0;
    }
    input.addEventListener('input', () => { selectedOnly = false; list.scrollTop = 0; update(); });
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter' && !event.isComposing) {
        event.preventDefault();
        items.find(item => !item.row.hidden)?.box.focus();
      }
    });
    review.addEventListener('click', () => {
      selectedOnly = !selectedOnly;
      input.value = '';
      list.scrollTop = 0;
      update();
    });
    list.addEventListener('change', event => {
      const box = event.target;
      if (total() > max && box.checked) {
        box.checked = false;
        update('Maximum 50 items. Clear an item before selecting another.');
        return;
      }
      const moved = selectedOnly && !box.checked;
      const index = items.findIndex(item => item.box === box);
      update();
      if (moved) (items.slice(index + 1).find(item => !item.row.hidden)?.box || input).focus();
    });
    select.addEventListener('click', () => {
      let n = total(), skipped = false;
      for (const {box, row} of items) {
        if (box.checked || row.hidden) continue;
        if (n >= max) { skipped = true; break; }
        box.checked = true;
        n++;
      }
      update(skipped ? '50 items selected. The remaining items are unchecked.' : '');
    });
    clear.addEventListener('click', () => {
      for (const {box, row} of items) if (!row.hidden) box.checked = false;
      update();
    });
    window.addEventListener('pageshow', () => update());
    update();
  }
  window.addEventListener('pageshow', () => {
    root.querySelectorAll('form[data-pending]').forEach(form => delete form.dataset.pending);
  });
  root.addEventListener('submit',e=>{const form=e.target;if(form.dataset.pending){e.preventDefault();return;}form.dataset.pending='1';});const target=root.querySelector('#stockcount-error')||root.querySelector('#stockcount-form')||(location.hash==='#stockcount-review'?root.querySelector('#stockcount-review'):null)||root.querySelector('#stockcount-step')||root.querySelector('#stockcount-status')||(location.hash?root.querySelector('#stockcount-action'):null);if(target){requestAnimationFrame(()=>{target.focus({preventScroll:true});target.scrollIntoView({block:'start',behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});});}})();
