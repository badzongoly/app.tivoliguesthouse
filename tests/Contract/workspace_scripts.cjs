// Offline shell checks. Every request, timer, observer and DOM node is a local double.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const app = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/app.js'), 'utf8');

function element(props = {}) {
    const attrs = new Map(), events = new Map();
    return {
        events, attrs, hidden: false,
        classList: {contains: () => false, toggle() {}},
        addEventListener(name, fn) { events.set(name, fn); },
        removeEventListener(name) { events.delete(name); },
        hasAttribute: name => attrs.has(name),
        setAttribute(name, val) { attrs.set(name, val); },
        removeAttribute(name) { attrs.delete(name); },
        closest: () => null, matches: () => false,
        before() {}, append() {},
        ...props
    };
}
function shell({chat = false, unread = true, tables = []} = {}) {
    const state = {requests: [], observers: [], nodes: []};
    const link = element({href: 'https://test.invalid/app/staff-chat.php'});
    const badge = element({textContent: '7', closest: () => link, dataset: {chatUser: '4'}});
    const main = element({querySelectorAll: () => tables});
    const document = element({
        body: element(), querySelectorAll: () => [],
        createElement() { const n = element(); state.nodes.push(n); return n; },
        querySelector: s => s === '[data-chat-unread]' ? (unread ? badge : null) : (chat ? element() : null),
        getElementById: id => id === 'workspace-main' ? main : null
    });
    class ResizeObserver {
        constructor(fn) { this.notify = fn; state.observers.push(this); }
        observe() {}
    }
    const timer = {setInterval(fn, ms) { assert.equal(ms, 30000); state.poll = fn; return 1; },
        clearInterval() { state.poll = null; }, setTimeout() {}, clearTimeout() {}};
    vm.runInNewContext(app, {document, window: {ResizeObserver}, ResizeObserver, ...timer,
        getComputedStyle: () => ({overflowX: 'auto'}), URL, URLSearchParams, AbortController,
        async fetch(url, opts) { state.requests.push([String(url),opts]); return state.response; }
    });
    return Object.assign(state, {badge, link, document});
}
(async () => {
    const normal = shell();
    assert.equal(normal.requests.length, 0);
    normal.document.hidden = true;
    await normal.poll();
    assert.equal(normal.requests.length, 0);
    normal.document.hidden = false;
    normal.response = {ok: true, json: async () => ({unread: 110})};
    await normal.document.events.get('visibilitychange')();
    const [url, options] = normal.requests[0];
    assert.equal(url, 'https://test.invalid/app/staff-chat.php?feed=unread&actor=4');
    assert.equal(options.mode, 'same-origin');
    assert.equal(options.cache, 'no-store');
    assert.equal(options.redirect, 'manual');
    assert.equal(normal.badge.textContent, '99+');
    normal.response = {status: 503};
    await normal.poll();
    assert.equal(normal.badge.textContent, '99+');
    normal.response = {status: 403};
    await normal.poll();
    assert.equal(normal.badge.hidden, true);
    assert.equal(normal.poll, null);
    assert.equal(normal.document.events.has('visibilitychange'), false);
    assert.equal(shell({unread: false}).poll, undefined);
    const chat = shell({chat: true});
    assert.equal(chat.poll, undefined);
    chat.badge.events.get('chat:unread')({detail: 15});
    assert.equal(chat.link.attrs.get('aria-label'), 'Staff Chat, 15 unread');
    chat.badge.events.get('chat:unread')({detail: 0});
    assert.equal(chat.badge.hidden, true);
    console.log('PASS Unread count, chat updates, visibility, outage and denial');

    const a = element({clientWidth: 200, scrollWidth: 400});
    const b = element({clientWidth: 300, scrollWidth: 350});
    b.setAttribute('aria-label', 'Existing label');
    b.setAttribute('tabindex', '0');
    const tables = [element({parentElement: a, caption: {textContent: 'Accounts'}}), element({parentElement: b})];
    const page = shell({unread: false, tables});
    assert.equal(page.observers.length, 1);
    const resize = () => page.observers[0].notify([...tables,a,b].map(target => ({target})));
    resize();
    const hints = page.nodes.filter(n => n.className === 'app-table-hint');
    assert.equal(hints.length, 2);
    assert(hints.every(n => !n.hidden));
    assert.equal(a.tabIndex, 0);
    assert.match(a.attrs.get('aria-label'), /^Accounts\./);
    a.clientWidth = b.clientWidth = 500;
    resize();
    assert(hints.every(n => n.hidden));
    assert.equal(a.attrs.has('aria-label'), false);
    assert.equal(b.attrs.get('aria-label'), 'Existing label');
    assert.equal(b.attrs.get('tabindex'), '0');
    console.log('PASS One observer for both ledgers and original accessibility labels retained');
})().catch(error => { console.error(error); process.exitCode = 1; });
