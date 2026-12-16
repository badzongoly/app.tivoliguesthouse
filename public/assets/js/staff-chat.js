(() => {
    'use strict';
    const chat = document.querySelector('[data-staff-chat]');
    const badge = document.querySelector('[data-chat-unread]');
    function updateBadge(unread) {
        if (!badge || !Number.isInteger(unread)) return;
        const countLabel = unread > 99 ? '99+' : String(unread);
        badge.hidden = !unread;
        badge.textContent = countLabel;
        badge.closest('a').setAttribute('aria-label', unread ? 'Staff Chat, ' + countLabel + ' unread' : 'Staff Chat');
        const menu = document.getElementById('app-menu');
        menu?.classList.toggle('has-unread-chat', unread > 0);
        if (unread) menu?.setAttribute('aria-description', 'Unread staff messages');
        else menu?.removeAttribute('aria-description');
    }
    if (badge) updateBadge(badge.textContent === '99+' ? 100 : Number(badge.textContent));
    if (!chat) {
        if (!badge) return;
        // The rest of the POS only receives a count. Never preload a conversation.
        const url = new URL(badge.closest('a').href);
        url.search = new URLSearchParams({feed: 'unread', actor: badge.dataset.chatUser});
        let checking = false, closed = false;
        async function checkCount() {
            if (document.hidden || checking || closed) return;
            checking = true;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 10000);
            try {
                const response = await fetch(url, {cache: 'no-store', mode: 'same-origin',
                    redirect: 'manual', signal: controller.signal});
                if (response.type === 'opaqueredirect' || [401,403].includes(response.status)) {
                    closed = true;
                    updateBadge(0);
                } else if (response.ok) {
                    updateBadge((await response.json()).unread);
                }
            } catch {
                // Leave the last count in place during a temporary outage.
            } finally {
                clearTimeout(timeout);
                checking = false;
            }
        }
        setInterval(checkCount, 30000);
        document.addEventListener('visibilitychange', checkCount);
        return;
    }

    const feed = chat.querySelector('#chat-feed');
    const log = chat.querySelector('#chat-messages');
    const empty = chat.querySelector('#chat-empty');
    const older = chat.querySelector('#chat-older');
    const latest = chat.querySelector('#chat-latest');
    const status = chat.querySelector('#chat-status');
    const retry = chat.querySelector('#chat-retry');
    const form = chat.querySelector('.chat-composer');
    const draft = chat.querySelector('#chat-draft');
    const count = chat.querySelector('#chat-count');
    const send = chat.querySelector('#chat-send');
    const endpoint = new URL(chat.dataset.endpoint, location.href);
    endpoint.searchParams.set('feed', '1');
    endpoint.searchParams.set('actor', chat.dataset.actor);

    let newest = 0, lastRead = 0, pending = null, timer;
    let stopped = false, loaded = false, polling = false, refreshQueued = false;
    let sending = false, reading = false, generation = 0;
    let feedError = '', sendError = '', needsEdit = false;

    function endAccess() {
        stopped = true;
        clearTimeout(timer);
        pending = null;
        draft.value = '';
        form.remove();
        log.replaceChildren();
        feed.parentElement.remove();
        updateBadge(0);
        retry.hidden = true;
        status.textContent = 'Your session or access has changed.';
        chat.querySelector('#chat-reopen').hidden = false;
    }

    async function request(query, fields) {
        const url = new URL(endpoint);
        for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(url, {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({csrf: chat.dataset.csrf, ...fields}) : undefined,
                credentials: 'same-origin', mode: 'same-origin', cache: 'no-store',
                redirect: 'manual', signal: controller.signal
            });
            if (!stopped && (response.type === 'opaqueredirect' || [401, 403].includes(response.status))) {
                endAccess();
            }
            if (stopped || !response.ok) {
                const error = new Error('Chat unavailable');
                error.status = response.status;
                throw error;
            }
            const data = await response.json();
            if (stopped) throw new Error('Chat closed');
            return data;
        } finally {
            clearTimeout(timeout);
        }
    }

    function notice() {
        if (stopped) return;
        const problem = feedError || sendError;
        const message = problem || (loaded ? '' : 'Loading messages…');
        if (status.textContent !== message) status.textContent = message;
        status.toggleAttribute('data-error', Boolean(problem));
        retry.hidden = !feedError;
    }

    // Treat names and message contents as plain text, including markup and links.
    function render(messages) {
        const fragment = document.createDocumentFragment();
        for (const message of messages) {
            const item = document.createElement('div');
            item.className = message.mine ? 'chat-message chat-mine' : 'chat-message';
            item.dataset.id = message.id;
            const meta = document.createElement('div');
            meta.className = 'chat-meta';
            const author = document.createElement('strong');
            author.className = 'chat-author';
            author.dir = 'auto';
            author.textContent = message.author + (message.mine ? ' (You)' : '');
            const time = document.createElement('span');
            time.className = 'chat-time';
            time.textContent = message.sent_at + ' UTC';
            meta.append(author, time);
            const body = document.createElement('p');
            body.className = 'chat-body';
            body.dir = 'auto';
            body.textContent = message.body;
            item.append(meta, body);
            fragment.append(item);
        }
        return fragment;
    }

    const atBottom = () => feed.scrollHeight - feed.clientHeight - feed.scrollTop <= 8;

    async function markRead() {
        if (stopped || document.hidden || !atBottom() || reading || newest <= lastRead ||
            chat.classList.contains('is-away') || chat.closest('[inert]')) return;
        const bottom = log.lastElementChild.getBoundingClientRect().bottom;
        const viewport = window.visualViewport;
        const top = viewport?.offsetTop || 0;
        if (bottom <= top || bottom > top + (viewport?.height || window.innerHeight)) return;
        const through = newest;
        reading = true;
        try {
            const result = await request({}, {action: 'read', through});
            lastRead = through;
            updateBadge(result.unread);
        } catch {
            // Keep the unread badge and try again after the next refresh.
        } finally {
            reading = false;
        }
    }

    function updatePosition() {
        latest.hidden = atBottom();
        if (latest.hidden) {
            latest.textContent = 'Jump to Latest ↓';
            markRead();
        }
    }

    function goToLatest() {
        feed.scrollTop = feed.scrollHeight;
        updatePosition();
    }

    async function refresh() {
        if (stopped || document.hidden) return;
        if (polling) { refreshQueued = true; return; }
        clearTimeout(timer);
        polling = true;
        const started = generation;
        try {
            const data = await request(newest ? {after: newest} : {});
            if (started !== generation || document.hidden) return;
            const pinned = !loaded || atBottom();
            if (!newest) older.hidden = !data.has_more;
            else if (data.has_more) refreshQueued = true;
            chat.classList.remove('is-away');
            if (data.messages.length) {
                log.append(render(data.messages));
                newest = data.messages[data.messages.length - 1].id;
                if (!pinned) latest.textContent = 'New Messages ↓';
            }
            if (Number.isInteger(data.unread)) updateBadge(data.unread);
            empty.hidden = Boolean(newest);
            feedError = '';
            loaded = true;
            draft.disabled = false;
            log.setAttribute('aria-live', 'polite');
            notice();
            if (pinned) goToLatest();
            else updatePosition();
        } catch {
            feedError = 'Could not refresh messages. Reconnecting…';
            notice();
        } finally {
            polling = false;
            if (!stopped && !document.hidden) timer = setTimeout(refresh, refreshQueued ? 0 : 5000);
            refreshQueued = false;
        }
    }

    older.addEventListener('click', async () => {
        older.disabled = true;
        try {
            const data = await request({before: log.firstElementChild.dataset.id});
            const previousHeight = feed.scrollHeight;
            log.setAttribute('aria-live', 'off');
            log.prepend(render(data.messages));
            older.hidden = !data.has_more;
            feed.focus({preventScroll: true});
            feed.scrollTop += feed.scrollHeight - previousHeight;
            updatePosition();
            older.textContent = 'Show Older Messages';
        } catch {
            older.textContent = 'Retry Older Messages';
        } finally {
            older.disabled = false;
            log.setAttribute('aria-live', 'polite');
        }
    });

    function updateDraft() {
        const length = Array.from(draft.value).length;
        const overLimit = length > 2000;
        count.textContent = overLimit ? (length - 2000) + ' over limit' : length.toLocaleString('en-US') + ' / 2,000';
        count.toggleAttribute('data-error', overLimit);
        draft.setAttribute('aria-invalid', String(overLimit || needsEdit));
        send.disabled = !loaded || sending || needsEdit || overLimit || !draft.value.trim();
        send.querySelector('span').textContent = sending ? 'Sending…' :
            pending && pending.body === draft.value ? 'Retry' : 'Send';
        const pinned = atBottom();
        draft.style.height = 'auto';
        draft.style.height = (draft.scrollHeight + 2) + 'px';
        if (pinned) goToLatest();
    }

    draft.addEventListener('input', () => {
        needsEdit = false;
        sendError = '';
        notice();
        updateDraft();
    });
    draft.addEventListener('keydown', event => {
        if (!event.isComposing && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            if (!send.disabled) form.requestSubmit();
        }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (stopped || sending || send.disabled) return;
        // An interrupted response may have reached the server. Reuse its key on retry.
        if (!pending || pending.body !== draft.value) {
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            const key = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
            pending = {action: 'send', body: draft.value, operation_key: key};
        }
        sending = draft.readOnly = true;
        sendError = '';
        notice();
        updateDraft();
        try {
            const result = await request({}, pending);
            if (!result.message?.id) throw new Error('Unconfirmed message');
            pending = null;
            draft.value = '';
            // Reload from our previous cursor to include simultaneous replies in order.
            goToLatest();
            refresh();
        } catch (error) {
            if (error.status === 429) {
                sendError = 'Please wait a minute before sending again.';
            } else if ([400, 409, 413, 422].includes(error.status)) {
                needsEdit = true;
                pending = null;
                sendError = 'Message not sent. Edit your text before sending again.';
            } else {
                sendError = 'Send could not be confirmed. Retry to send this message once.';
            }
        } finally {
            sending = draft.readOnly = false;
            if (!stopped) {
                notice();
                updateDraft();
                draft.focus({preventScroll: true});
            }
        }
    });

    feed.addEventListener('scroll', updatePosition, {passive: true});
    latest.addEventListener('click', () => { feed.focus({preventScroll: true}); goToLatest(); });
    retry.addEventListener('click', refresh);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            generation++;
            chat.classList.add('is-away');
            clearTimeout(timer);
        } else {
            // Do not reveal messages on a shared device until access is checked again.
            refresh();
        }
    });
    window.addEventListener('scroll', markRead, {passive: true});
    window.addEventListener('pagehide', () => { if (!stopped) endAccess(); });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    window.visualViewport?.addEventListener('resize', () => {
        if (window.visualViewport.scale !== 1) return;
        const pinned = atBottom();
        chat.style.setProperty('--chat-viewport', window.visualViewport.height + 'px');
        if (pinned) goToLatest();
        if (document.activeElement === draft) draft.scrollIntoView({block: 'nearest'});
    });
    notice();
    refresh();
})();
