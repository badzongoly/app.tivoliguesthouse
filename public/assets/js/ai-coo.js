(() => {
    'use strict';
    const root = document.getElementById('coo');
    let body = document.getElementById('coo-content');
    if (!root || !body) return;
    const notice = document.getElementById('coo-notice');
    let timer, due, checking = false, stopped = false;
    let lastCheck = 'This is the first check in this tab. Choose Check Now to compare the next result.';

    // Select a pre-rendered answer. No question is submitted, persisted or interpolated as markup.
    function topicFor(text) {
        const q = text.toLowerCase().trim().replace(/[’']/g, '');
        if (/^(please |can you |could you |i want (you )?to )*(pay|collect|refund|approve|reject|record|deposit|delete|change|update|mark|close|post|create|send|release|assign|transfer)\b/.test(q)) return 'readonly';
        if (/\b(what (has )?changed|last check|latest update)\b/.test(q)) return 'changes';
        if (/\b(todays?|tomorrows?|this month|this week|last month|year|forecast|predict|password|credentials?|salary|guest names?|handovers?)\b|\d/.test(q)) return 'other';
        if (/\b(this (case|issue|one)|next step|responsible|assigned to)\b/.test(q) && body.querySelector('[data-topic="case"]')) return 'case';
        if (/\b(profit|margin|revenue|earned|sales)\b/.test(q)) return 'profit';
        if (/\b(deposit|deposits|cash)\b/.test(q) && /\b(when|deadline|due date)\b/.test(q)) return 'due';
        if (/\b(deposits?|wallet|cash held|cash due)\b/.test(q)) return 'deposit';
        if (/\b(approvals?|approve|decisions?|authori[sz]e|spending requests?)\b/.test(q)) return 'approval';
        if (/\b(overdue|late|past due)\b/.test(q)) return 'overdue';
        if (/\b(blocked|repairs?|maintenance|property|audits?|cleaning|faults?)\b/.test(q)) return 'property';
        if (/\b(priorit(y|ies)|attention|urgent|first|open cases|exceptions?|pending)\b/.test(q)) return 'priority';
        if (/\b(compare|comparison|last week|last (mon|tues|wednes|thurs|fri|satur|sun)day|difference)\b/.test(q)) {
            return /\b(payments?|receipts?|collected)\b/.test(q) ? 'compare' : 'other';
        }
        if (/\b(expenses?|spend|spent|costs?)\b/.test(q)) return 'expenses';
        if (/\b(rooms?|occupied|occupancy|stays?|arrivals?|departures?|check[ -]?(in|out)s?)\b/.test(q)) return 'stays';
        if (/\b(cash|momo|mobile money|payments?|receipts?|collected|came in)\b/.test(q)) return 'payments';
        if (/\b(overview|briefing|summary|how did we do|how was yesterday)\b/.test(q)) return 'overview';
        return 'other';
    }
    function answer(topic, focus = true) {
        const panel = body.querySelector('#coo-answer');
        if (!panel) return;
        if (topic === 'changes') {
            let change = panel.querySelector('[data-topic=changes]');
            if (!change) {
                change = document.createElement('div');
                change.dataset.topic = 'changes';
                const heading = document.createElement('h2');
                heading.textContent = 'What changed at the last check?';
                change.append(heading, document.createElement('p'));
                panel.append(change);
            }
            change.querySelector('p').textContent = lastCheck;
        }
        panel.dataset.answer = topic;
        panel.querySelectorAll('[data-topic]').forEach(part => { part.hidden = part.dataset.topic !== topic; });
        body.querySelectorAll('[data-ask]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.ask === topic)));
        if (focus) panel.focus();
    }
    function ask() {
        const field = body.querySelector('#coo-question');
        if (!field.value.trim()) return field.focus();
        const topic = topicFor(field.value);
        field.value = '';
        answer(topic);
    }
    root.addEventListener('keydown', event => {
        if (event.target.id === 'coo-question' && event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            ask();
        }
    });
    root.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (button?.hasAttribute('data-send')) ask();
        if (button?.dataset.ask) answer(button.dataset.ask);
        const link = event.target.closest('[data-check]');
        if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            refresh(true);
        }
    });

    function announce(text) {
        notice.hidden = !text;
        notice.textContent = text;
    }
    function start() {
        const panel = body.querySelector('#coo-answer');
        if (panel) {
            body.querySelector('.coo-options').hidden = false;
            body.querySelector('.coo-input').hidden = false;
            answer(panel.dataset.answer, false);
        }
        body.querySelector('[data-monitor]').textContent = 'Read-only · Checks on the hour and half-hour while this tab is visible.';
        schedule(Number(body.dataset.next));
    }
    function schedule(seconds) {
        clearTimeout(timer);
        due = Date.now() + seconds * 1000;
        timer = setTimeout(() => { if (!document.hidden) refresh(false); }, seconds * 1000);
    }
    function lock() {
        stopped = true;
        clearTimeout(timer);
        body.remove();
        announce('Access has changed or your session has ended. ');
        const link = document.createElement('a');
        link.href = location.pathname;
        link.textContent = 'Reopen AI COO';
        notice.append(link);
    }
    async function refresh(manual) {
        if (checking || stopped) return;
        checking = true;
        const link = body.querySelector('[data-check]');
        link.textContent = 'Checking…';
        body.setAttribute('aria-busy', 'true');
        try {
            const url = new URL(link.href);
            if (url.origin !== location.origin) throw new Error();
            url.searchParams.set('check', '1');
            const res = await fetch(url, {
                cache: 'no-store', credentials: 'same-origin', redirect: 'manual',
                headers: {'X-Tivoli-Briefing': root.dataset.scope}
            });
            if ([401,403,404].includes(res.status) || res.type === 'opaqueredirect') return lock();
            if (!res.ok) throw new Error();
            const fragment = document.createElement('template');
            fragment.innerHTML = await res.text();
            const fresh = fragment.content.querySelector('#coo-content');
            if (!fresh || fresh.dataset.view !== body.dataset.view || !fresh.dataset.revision) throw new Error();
            const changed = fresh.dataset.revision !== body.dataset.revision;
            if (changed) {
                const field = body.querySelector('#coo-question');
                const typing = field && field === document.activeElement;
                if (field) fresh.querySelector('#coo-question').value = field.value;
                const current = body.querySelector('#coo-answer')?.dataset.answer;
                for (const detail of fresh.querySelectorAll('details')) {
                    detail.open = !!body.querySelector('details[open][data-case="' + detail.dataset.case + '"]');
                }
                const partial = fresh.dataset.partial === '1' || body.dataset.partial === '1';
                const counts = body.dataset.open === fresh.dataset.open
                    ? fresh.dataset.open + ' cases remain open.'
                    : 'Open cases changed from ' + body.dataset.open + ' to ' + fresh.dataset.open + '.';
                const first = fresh.querySelector('.coo-item strong')?.textContent;
                lastCheck = partial ? 'Updated. Some workflows could not be compared. Review coverage below.' :
                    'The briefing changed. ' + counts + (first ? ' First on this page · ' + first : ' Review the latest records below.');
                body.replaceWith(fresh);
                body = fresh;
                start();
                if (current) answer(current, false);
                if (typing) body.querySelector('#coo-question').focus({preventScroll:true});
                announce(lastCheck);
            } else {
                body.querySelector('.coo-monitor strong').replaceWith(fresh.querySelector('.coo-monitor strong'));
                body.dataset.next = fresh.dataset.next;
                lastCheck = 'Checked again. No change in the available records.';
                start();
                announce(manual ? lastCheck : '');
            }
            if (manual) notice.focus();
        } catch {
            lastCheck = 'Check failed. These figures may be out of date. Use Check Now to retry.';
            if (body.querySelector('#coo-answer')?.dataset.answer === 'changes') answer('changes', false);
            announce(lastCheck);
            body.querySelector('[data-monitor]').textContent = 'Last successful check · Retrying in five minutes while visible.';
            schedule(300);
            if (manual) notice.focus();
        } finally {
            link.textContent = 'Check Now';
            body.removeAttribute('aria-busy');
            checking = false;
        }
    }
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() >= due) refresh(false);
    });
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(false); });
    start();
})();
