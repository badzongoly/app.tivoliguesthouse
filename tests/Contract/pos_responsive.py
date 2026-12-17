"""Offline responsive checks for Tivoli. No web server, credentials or application database."""
from pathlib import Path
import argparse, json, re, subprocess, sys
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
WIDTHS = (320,360,375,390,402,430,440,768,1024,1366,1440,1920)
ORIGIN = "http://127.0.0.1:8099"
PROBE = Path(__file__).with_name('pos_geometry.js').read_text(encoding="utf-8")
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--fixtures", type=Path, help="Local sanitized synthetic captures with index.json")
parser.add_argument("--cache", type=Path, help="Local copies of pinned Bootstrap and Chart.js assets")
parser.add_argument("--assets", type=Path, default=ROOT/'public/assets')
parser.add_argument("--browser", choices=('chromium','webkit','firefox'), default='chromium')
parser.add_argument("--widths", type=int, nargs='+', default=WIDTHS)
parser.add_argument("--only", nargs='+')
parser.add_argument("--out", type=Path)
parser.add_argument("--shots", type=Path)
parser.add_argument("--stress", action='store_true')
args=parser.parse_args()
if args.shots: args.shots.mkdir(exist_ok=True,parents=True)
if args.fixtures:
    records=json.loads((args.fixtures/'index.json').read_text(encoding='utf-8'))
    assert all(re.fullmatch(r'[\w-]+\.html',row['file']) for row in records)
else:
    records=[dict(role='owner',uri='/owner_reports.php?view='+view,file='sample-'+view+'.html',status=200)
             for view in ('daily','cash','monthly')]
cases={Path(r['file']).stem:r for r in records if r['status']==200}
if args.only: cases={name:cases[name] for name in args.only}
assert cases
assets={}
for folder in ('css','js'):
    for path in (args.assets/folder).glob('*.'+folder):
        assets['/assets/'+folder+'/'+path.name]=path.read_bytes()

def local_response(route):
    # No fall-through, including redirects, fetches, badge polling and optional remote scripts.
    req=route.request
    url=urlsplit(req.url)
    if req.method!='GET': return route.abort()
    if url.netloc=='127.0.0.1:8099':
        if req.resource_type=='document' and url.path==urlsplit(row['uri']).path:
            return route.fulfill(content_type="text/html; charset=utf-8",body=html)
        if url.path in assets:
            mime='text/css' if url.path.endswith('.css') else 'application/javascript'
            return route.fulfill(content_type=mime+'; charset=utf-8',body=assets[url.path])
    if args.cache and url.netloc=='cdn.jsdelivr.net':
        filename=Path(url.path).name
        if filename in ('bootstrap.min.css','bootstrap.bundle.min.js','chart.umd.js'):
            return route.fulfill(path=args.cache/filename)
    return route.abort()

def shot(name):
    if args.shots: page.screenshot(path=args.shots/(name+'.png'),animations="disabled")

def measure(label):
    result=page.evaluate(PROBE)
    results.append(dict(case=case,path=urlsplit(row['uri']).path,role=row['role'],width=w,state=label,issues=result))
    if args.shots and label=='normal': shot(f'{case}-{w}')
    return result

def size(w):
    return dict(width=w,height=390 if w==844 else (768 if w==1024 else (874 if w<=600 else 960)))

def settle():
    page.evaluate("() => new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve(true))))")

results=[]
with sync_playwright() as pw:
    browser=getattr(pw,args.browser).launch()
    context=browser.new_context(viewport=size(402),locale="en-GB",service_workers="block",reduced_motion="reduce")
    context.route("**/*", local_response)
    page=context.new_page()
    page.set_default_timeout(30000)
    print(args.browser,browser.version,len(cases),'pages',flush=True)
    for i,(case,row) in enumerate(cases.items()):
        if args.fixtures:
            html=(args.fixtures/row['file']).read_text(encoding='utf-8-sig')
        else:
            html=subprocess.check_output(['php','tests/Fixtures/responsive_reports.php',case[7:]],cwd=ROOT).decode('utf-8')
        assert row['uri'].startswith('/') and '<body' in html.lower()
        if 'bootstrap.min.css' in html: assert args.cache, 'Provide the local cache for Bootstrap pages'
        page.set_viewport_size(size(args.widths[0]))
        page.goto(ORIGIN+row['uri'])
        assert page.locator('body').count()==1
        if case in ('sample-daily','owner-daily'):
            daily=page.locator('form.or-filters[method=get]:has(input[type=hidden][name=view][value=daily])')
            assert daily.count()==1 and daily.locator('input[type=date][name=end]:visible').count()==1
            assert daily.locator('button[type=submit]:visible').count()==1
        for w in args.widths:
            page.set_viewport_size(size(w))
            settle()
            measure("normal")
            if case in ('owner-expense-report', 'clerk-expense-report'):
                # Check the displayed choice itself. A native select can clip text
                # internally even when its bounding box fits in the form.
                choice = page.locator('select[name=type]')
                assert choice.input_value() == 'expense'
                assert choice.evaluate("""e => {
                    const s=getComputedStyle(e), probe=document.createElement('span');
                    probe.style.cssText='position:fixed;left:0;visibility:hidden;white-space:nowrap';
                    probe.style.font=s.font;
                    probe.style.letterSpacing=s.letterSpacing;
                    probe.textContent=e.selectedOptions[0].textContent;
                    document.body.append(probe);
                    const width=probe.getBoundingClientRect().width;
                    probe.remove();
                    const room=e.clientWidth-parseFloat(s.paddingLeft)-Math.max(28,parseFloat(s.paddingRight));
                    return width<=room;
                }"""), (case, w, 'Request Type text clipped')
        if args.stress or not args.fixtures:
            # Exercise states after the ordinary size sweep; no form with side effects is submitted.
            w=402
            page.set_viewport_size(size(w))
            settle()
            date_form=page.locator('.or-filters')
            if date_form.count():
                date_input=date_form.locator('input:not([type=hidden])').last
                date_input.fill("")
                measure("empty")
                assert not date_input.evaluate("e=>e.checkValidity()")
                date_input.fill('2026-09' if date_input.get_attribute('type')=='month' else '2026-09-28')
                start=date_form.locator('[name=start]')
                if start.count(): start.fill('2026-09-01')
                assert date_input.evaluate("e=>e.checkValidity()")
                measure("selected")
                if case in ('sample-daily','sample-monthly','sample-cash','owner-daily','owner-report-monthly','owner-report-cash','owner-report-room','owner-report-extras'):
                    if date_form.locator('select').count():
                        date_form.locator('select').first.evaluate('e=>e.selectedIndex=Math.min(1,e.options.length-1)')
                    expected=date_form.evaluate("f=>Object.fromEntries(new FormData(f))")
                    if expected['view']=='daily':
                        assert expected=={'view':'daily','end':'2026-09-28'}
                    with page.expect_navigation() as submitted:
                        date_form.locator('button[type=submit]').click()
                    url=urlsplit(submitted.value.url)
                    assert url.path=='/owner_reports.php'
                    assert parse_qs(url.query,keep_blank_values=True)=={k:[v] for k,v in expected.items()}
                    if expected['view']=='daily':
                        rendered=subprocess.check_output(['php','tests/Fixtures/responsive_reports.php','daily',url.query],cwd=ROOT).decode('utf-8')
                        assert 'name="end" value="2026-09-28"' in rendered
                    measure("get")
                    print("PASS Report GET",case,flush=True)
            if case in ('owner-daily','sample-daily','clerk-board','owner-finance','owner-stock-counts'):
                more=page.locator('.workspace-tab-more:visible').first
                if more.count():
                    more.click()
                    assert more.get_attribute("aria-expanded")=='true'
                    measure('more')
                    more.click()
                menu=page.locator('#app-menu')
                menu.click()
                page.locator('#app-sidebar:not([inert])').wait_for()
                page.evaluate("()=>Promise.all(document.getAnimations().filter(a=>a.transitionProperty).map(a=>a.finished.catch(()=>{})))")
                assert page.locator('.content').evaluate('e=>e.inert')
                measure('drawer')
                page.keyboard.press('Escape')
                assert menu.get_attribute("aria-expanded")=='false'
                settle()
            if case in ('owner-daily','sample-daily','clerk-checkout','clerk-checkout-settled','clerk-clear-balance'):
                # Use the shared confirmation script with a disposable trigger and cancel it.
                page.evaluate("""() => {
                    const a=document.createElement('a');
                    a.href='#synthetic';a.dataset.confirm='Confirm the total of GH₵999,999,999.99 for ' + 'LongGuestName'.repeat(7);
                    a.textContent='Confirm Departure';document.body.append(a);a.click();a.remove();
                }""")
                assert page.locator('dialog[open]').count()==1
                for w in (320,440,844):
                    page.set_viewport_size(size(w))
                    settle()
                    measure("confirmation")
                    if args.shots and w==320: shot(case+'-modal')
                page.keyboard.press("Escape")
                assert not page.locator('dialog[open]').count()
            if case in (
                'owner-daily','sample-daily','owner-payments','owner-folios','owner-extras',
                'owner-assurance','owner-expenses','owner-guest-payment','clerk-checkin',
                'owner-finance-daily','owner-staff-register','owner-stock-count-new','owner-report-cash',
                'owner-audit','owner-users','guest-login','owner-chat','owner-payroll','owner-handover',
                'owner-stock-issue-new','owner-reports','owner-sales','owner-weekly-detail',
                'owner-checkin-ready','clerk-checkin-ready','clerk-checkout-paid',
                'clerk-checkout-settled','clerk-clear-balance',
                'clerk-expense-report','owner-expense-report'
            ):
                w=320
                page.set_viewport_size(dict(width=w,height=430))
                page.evaluate("""() => {
                    document.documentElement.style.fontSize='125%';
                    const form=document.querySelector('main form');
                    if(form) {
                        const error=document.createElement('p');error.role='alert';
                        error.textContent='Review the selected date and check the amount before continuing.';
                        form.before(error);
                    }
                    const name='SyntheticLongGuestName'.repeat(5);
                    for (const e of document.querySelectorAll('main select')) {
                        e.add(new Option(name,'synthetic',true,true));
                    }
                    for(const e of document.querySelectorAll('input[name=guest_name], input[type=search]'))e.value=name;
                    for(const e of document.querySelectorAll('.or-cards dd, .stay-summary strong, .finance-value, .expense-total strong, .finance-payment-table td[data-label=Amount] strong, .catalogue-price strong'))e.textContent='GH₵999,999,999.99';
                    for (const e of document.querySelectorAll('input[inputmode=decimal]')) e.value='99999999.99';
                    const details=document.querySelector('main details:not([open])');
                    if(details) details.open=true;
                }""")
                settle()
                measure('text125')
                if args.shots: shot(case+'-text125')
                page.evaluate("()=>document.documentElement.style.fontSize=''")
                # Reflow equivalent of 1366px at 200% page zoom, plus actual Chromium visual zoom.
                w=683
                page.set_viewport_size(dict(width=w,height=384))
                settle()
                measure('zoom-reflow')
                if args.browser=='chromium':
                    zoom=context.new_cdp_session(page)
                    zoom.send('Emulation.setPageScaleFactor',{'pageScaleFactor':2})
                    assert page.evaluate('visualViewport.scale')>1.9
                    measure('pinch200')
                    zoom.send('Emulation.setPageScaleFactor',{'pageScaleFactor':1})
                    zoom.detach()

        if (i+1)%20==0:print('checked',i+1,flush=True)
    result={'engine':args.browser,'version':browser.version,'results':results}
    browser.close()
if args.out: args.out.write_text(json.dumps(result,indent=1),encoding='utf-8')
bad=[r for r in results if r['issues']]
print('Checked',len(results),'failed',len(bad))
for r in bad[:5]: print(r['case'],r['width'],r['state'],str(r['issues'])[:240])
sys.exit(1 if bad else 0)
