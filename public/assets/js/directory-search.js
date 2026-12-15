// Search only the entries already rendered for this person. Leave form fields
// enabled and untouched, even when their rows are temporarily out of view.
(() => {
    'use strict';
    const normalize = value => value.trim().toLowerCase().replace(/\s+/g, ' ');
    for (const box of document.querySelectorAll('[data-directory-search]')) {
        const scope = box.parentElement;
        const rows = [...scope.querySelectorAll('[data-directory-item]')];
        if (rows.length < 4) continue;

        const entries = rows.map(row => {
            const display = row.querySelector('summary') || row;
            const text = row.cells ? [...row.cells].map(cell => cell.textContent).join(' ') : display.textContent;
            return { row, text: normalize(text) };
        });
        const label = document.createElement('label');
        label.textContent = box.dataset.directorySearch;
        const input = document.createElement('input');
        input.type = 'search';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.enterKeyHint = 'search';
        label.append(input);
        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'secondary';
        clear.textContent = 'Clear';
        clear.setAttribute('aria-label', 'Clear search');
        const count = document.createElement('span');
        count.setAttribute('aria-live', 'polite');
        count.setAttribute('aria-atomic', 'true');
        box.append(label, clear, count);
        box.hidden = false;

        function update() {
            const query = normalize(input.value);
            let visible = 0;
            for (const { row, text } of entries) {
                const matches = query === 'active' ? /\bactive\b/.test(text) : text.includes(query);
                row.hidden = !matches;
                if (matches) visible++;
            }
            clear.hidden = !input.value;
            count.textContent = !query ? '' : visible ? visible + ' of ' + entries.length + ' shown' : 'No matches. Try a different search.';
        }
        function reset() {
            input.value = '';
            update();
        }
        input.addEventListener('input', update);
        clear.addEventListener('click', () => { reset(); input.focus(); });
        // Cancelling an edit should leave the directory filtered. Only the
        // privilege picker belongs to the form being reset.
        if (scope.matches('details')) scope.addEventListener('reset', reset);
        window.addEventListener('pageshow', update);
        update();
    }
})();
