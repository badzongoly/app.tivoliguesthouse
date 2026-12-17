/* Geometry checks against rendered pages. Return selectors and sizes, never field values. */
() => {
    const issues = new Map(), shown = [], vw = document.documentElement.clientWidth;
    const mobile = innerWidth <= 600;
    const name = e => e.localName + (e.classList.length ? '.' + [...e.classList].slice(0, 2).join('.') : '') +
        (e.type && e.localName === 'input' ? ':' + e.type : '');
    function fail(kind, e, detail = '') {
        const description = kind + ' ' + name(e) + ' in ' + name(e.parentElement);
        if (!issues.has(description)) issues.set(description, detail);
    }
    const root = document.querySelector('dialog[open],.app-menu-open #app-sidebar') || document;
    if (document.documentElement.scrollWidth > vw + 1) fail('page-width', document.body, document.documentElement.scrollWidth - vw);
    function scrollingTable(e) {
        const box = e.closest('table') && e.closest('.app-table-viewport, .table-responsive, .scroll, .or-scroll, .finance-scroll');
        return box && box.scrollWidth > box.clientWidth + 1 && ['auto','scroll'].includes(getComputedStyle(box).overflowX);
    }
    for (const e of root.querySelectorAll('input:not([type=hidden]), select, textarea, button, .btn, a.button, .page-link, [role=button], .workspace-tab-links a')) {
        const r = e.getBoundingClientRect(), style = getComputedStyle(e);
        if (!r.width || !r.height || e.closest('[inert],[hidden],details:not([open]) > :not(summary)') || style.visibility !== 'visible' ||
            e.matches('[type=checkbox],[type=radio],[type=range]')) continue;
        const dims = [r.left, r.top, r.width, r.height].map(Math.round);
        const date = e.matches('input:is([type=date],[type=datetime-local],[type=time],[type=week],[type=month])');
        if (mobile && (r.height < 43.5 || r.width < 43.5)) fail('touch',e,dims);
        if (mobile && e.matches('input,select,textarea') && parseFloat(style.fontSize) < 16) fail('font',e,style.fontSize);
        const scrollable = scrollingTable(e);
        if (!scrollable && (r.left < -1 || r.right > vw + 1)) fail('offscreen',e,dims);
        let p = e.parentElement;
        while (p && ['inline','contents'].includes(getComputedStyle(p).display)) p = p.parentElement;
        if (p) {
            const frame = p.getBoundingClientRect();
            if ((frame.width && (r.left < frame.left - 1 || r.right > frame.right + 1)) && style.position !== 'fixed')
                fail('container',e,dims);
        }
        if (e.matches('button,a,.btn') && e.clientWidth &&
            (e.scrollWidth > e.clientWidth+2 || e.scrollHeight > e.clientHeight+2)) fail('label-clip',e,dims);
        if (e.matches('input:is([type=date],[type=datetime-local],[type=time],[type=month],[type=week],[type=number],[inputmode=decimal])') && e.value && e.scrollWidth > e.clientWidth+2) fail('value-clip',e,dims);
        if (date && r.width < (e.getAttribute('type') === 'datetime-local' ? 204 : 132)) fail('date-width', e, dims);
        if (scrollable) continue;
        const x = r.left + r.width/2, y = r.top + r.height/2;
        if (x >= 0 && x < vw && y >= 0 && y < innerHeight && !e.disabled && style.pointerEvents !== 'none') {
            const top = document.elementFromPoint(x,y);
            if (top && !e.contains(top) && !top.contains(e) && !top.closest('.app-topbar,.app-sidebar,dialog,.modal'))
                fail('covered',e,name(top));
        }
        shown.push({e,r});
    }
    for (const e of root.querySelectorAll('main :is(.or-cards dd,.expense-total strong,.stay-summary strong,.finance-value,.catalogue-price,.finance-payment-table td[data-label=Amount])')) {
        if(e.clientWidth>0 && e.scrollWidth > e.clientWidth+2 && !e.closest('details:not([open])'))
            fail('amount-clip',e,e.scrollWidth-e.clientWidth);
    }
    shown.sort((a,b)=>a.r.top-b.r.top);
    for (const [i,{e,r}] of shown.entries()) {
        for (let j=i+1; j<shown.length && shown[j].r.top < r.bottom - 1; ++j) {
            const {e:other,r:b}=shown[j];
            if (Math.min(r.right,b.right)-Math.max(r.left,b.left) <= 1 || e.contains(other) || other.contains(e)) continue;
            // Deliberate reveal buttons sit in a padded password input.
            if (e.closest('.auth-field,.auth-input,.input-group') && e.matches('input[type=password],input[autocomplete]') &&
                other.matches('button') && parseFloat(getComputedStyle(e).paddingRight)>=b.width) continue;
            fail('overlap',e,name(other));
        }
    }
    if (mobile) for (const form of root.querySelectorAll('form[method="get"]')) {
        const dates = [...form.querySelectorAll('input:is([type=date],[type=datetime-local],[type=time],[type=week],[type=month])')];
        if (!dates.length || !form.clientWidth || form.closest('details:not([open])')) continue;
        const s = getComputedStyle(form), f = form.getBoundingClientRect();
        const available = form.clientWidth - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight);
        const primary = form.querySelector('button:not([type=button])');
        for (const input of dates) {
            const box = input.getBoundingClientRect();
            if (!box.width) continue;
            if (box.width < available - 3) fail('date-fill',input,[Math.round(box.width),Math.round(available)]);
            if (primary && primary.clientWidth && primary.getBoundingClientRect().top < box.bottom+7)
                fail('date-actions',primary);
        }
        if (primary && primary.clientWidth && primary.getBoundingClientRect().width < available-3)
            fail('action-fill',primary);
    }
    const daily = document.querySelector('.or-filters:has(input[name=view][value=daily])');
    if (daily) {
        const date = daily.querySelector('input[type=date][name=end]'), submit = daily.querySelector('button[type=submit]');
        const style=getComputedStyle(daily), f=daily.getBoundingClientRect();
        const left=f.left+parseFloat(style.paddingLeft)+parseFloat(style.borderLeftWidth);
        const right=f.right-parseFloat(style.paddingRight)-parseFloat(style.borderRightWidth);
        const a=date.getBoundingClientRect(), b=submit.getBoundingClientRect(), gap=b.top-a.bottom;
        if (Math.min(a.width,b.width)<44 || Math.min(a.height,b.height)<43.5) fail('report-size',daily);
        for (const rect of [a,b]) {
            if(rect.left<left-1 || rect.right>right+1 || rect.top<f.top || rect.bottom>f.bottom) fail('report-boundary',daily);
            if (mobile && (Math.abs(rect.left-left)>1 || Math.abs(rect.right-right)>1)) fail('report-fill',daily);
        }
        if (mobile && (gap<9.9 || gap>12.1)) fail('report-stack',daily,Math.round(gap));
        if (innerWidth>=768 && (Math.abs(a.bottom-b.bottom)>1 || b.left<a.right+7)) fail('report-row',daily);
        if (a.right>b.left && a.bottom>b.top) fail('report-overlap',daily);
    }
    return Object.fromEntries(issues);
}
