"""Synthetic-only parity of the rendered Dashboard, API and actual Node stdio connector."""
import datetime
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
BASE = 'http://127.0.0.1:8099'
API = '/api/v1/daily-summary.php'
SETTINGS = '/hr-settings.php?section=openclaw'
ENV = {**os.environ, 'TIVOLI_TEST_MODE': '1', 'TIVOLI_FINANCE_OWNER_USER_ID': '1',
       'NO_PROXY': '127.0.0.1', 'TIVOLI_OPENCLAW_DISABLED': '0', 'TIVOLI_OWNER_REPORTS': '1'}
PASSWORD = os.environ.get('TIVOLI_TEST_ADMIN_PASSWORD')
CLERK_EMAIL = os.environ.get('TIVOLI_TEST_CLERK_EMAIL', '')
CLERK_PASSWORD = os.environ.get('TIVOLI_TEST_CLERK_PASSWORD')


def fixture():
    return json.loads(subprocess.check_output(['php', 'tests/Integration/openclaw_fixture.php'], env=ENV, cwd=ROOT))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Browser:
    def __init__(self):
        self.http = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(),
                                                urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def get(self, path, fields=None, method=None, key=None, headers=None):
        data = urllib.parse.urlencode(fields).encode() if fields is not None else None
        headers = dict(headers or {})
        if key:
            headers['Authorization'] = 'Bearer ' + key
        request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
        try:
            response = self.http.open(request, timeout=100)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            if response.headers.get('X-Tivoli-Test-Mode') != 'synthetic':
                raise RuntimeError('Unmarked response')
            return response.status, response.headers, response.read().decode()

    def login(self, email, password):
        page = self.get('/auth/login.php')[2]
        csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', page)[1]
        assert self.get('/auth/login.php', dict(csrf=csrf, email=email, password=password))[0] == 302

    def form(self, action):
        code, headers, page = self.get(SETTINGS)
        assert code == 200 and 'no-store' in headers['Cache-Control']
        assert 'tiv_' not in page and 'OpenClaw' in page
        form = page.split('id="openclaw-key">')[1].split('</form>')[0]
        assert 'value="' + action + '"' in form
        return dict(re.findall(r'name="(csrf|operation_key)" value="([a-f0-9]+)"', form),
                    action=action, current_password=PASSWORD)


def read_dashboard(admin, day):
    code, _, page = admin.get('/owner_reports.php?view=daily&end=' + day)
    assert code == 200 and 'name="end" value="' + day + '"' in page
    cards = {k: (html.unescape(v), html.unescape(note))
             for k, v, note in re.findall(r'<dt>([^<]+)</dt><dd>([^<]+)</dd><small>([^<]+)</small>', page)}
    rooms, about = cards['Occupied Rooms']
    occ = rooms.split(' / ')
    payments, receipts = cards['Payments Recorded']
    charges, coverage = cards['Room Charges at Departure']
    review, reviews = cards['Review Items']
    stay = re.search(r'(\d+) recorded arrivals · (\d+) recorded departures', page)
    differences = reviews.split(' · ')[1].split()[0]
    return dict(date=day, timezone='Africa/Accra', currency='GHS',
                occupancy_basis='current' if 'Current' in about else 'end_of_day',
                occupied_rooms=None if rooms == 'Unavailable' else int(occ[0]),
                total_rooms=int(occ[1]) if len(occ) == 2 else None,
                payments_recorded=payments.removeprefix('GH₵'), receipt_count=int(receipts.split()[0]),
                receipt_scope='guest_only' if 'guest' in receipts else 'all',
                room_charges_at_departure=None if charges == 'Unavailable' else charges.removeprefix('GH₵'),
                departure_snapshots=None if charges == 'Unavailable' else int(coverage.split()[0]),
                arrivals=int(stay[1]), departures=int(stay[2]), review_items=int(review),
                room_conflicts=int(reviews.split()[0]),
                momo_differences=None if differences == 'unavailable' else int(differences))


def connector(key, date):
    with tempfile.TemporaryDirectory() as private:
        path = Path(private) / 'test.key'
        path.write_text(key, encoding='ascii')
        path.chmod(0o600)
        env = {**ENV, 'TIVOLI_API_URL': BASE + API, 'TIVOLI_API_KEY_FILE': str(path),
               'TIVOLI_API_ALLOW_LOCAL_HTTP': '1'}
        requests = [
            dict(id=1, method='initialize', params={'protocolVersion':'2025-11-25','capabilities':{},
                                                     'clientInfo':{'name':'synthetic','version':'1.0'}}),
            dict(method='notifications/initialized'),
            dict(id=2, method='tools/list'),
            dict(id=3, method='tools/call', params={'name':'daily_summary','arguments':{'date':date} if date else {}})]
        payload = ''.join(json.dumps(dict(jsonrpc='2.0', **msg))+'\n' for msg in requests)
        process = subprocess.run(['node', 'scripts/openclaw/server.mjs'], env=env, input=payload, cwd=ROOT,
                                 capture_output=True, check=True, timeout=55, text=True)
        assert key not in process.stdout + process.stderr
        replies = [json.loads(line)['result'] for line in process.stdout.splitlines()]
        assert [t['name'] for t in replies[1]['tools']] == ['daily_summary']
        return replies[2]


def issue(admin, form):
    code, headers, body = admin.get(SETTINGS, form)
    assert code == 200 and 'attachment' in headers['Content-Disposition'] and 'no-store' in headers['Cache-Control']
    assert re.fullmatch(r'tiv_[a-f0-9]{64}\n', body)
    return body.strip()

def run(before):
    admin, clerk, client = Browser(), Browser(), Browser()
    admin.login('admin@example.invalid',PASSWORD)
    clerk.login(CLERK_EMAIL, CLERK_PASSWORD)
    assert clerk.get(SETTINGS)[0] == 403
    assert client.get(SETTINGS)[0] == 302
    assert admin.get(API)[0] == 401
    form = admin.form('issue')
    assert admin.get(SETTINGS, {**form, 'csrf':'bad'})[0] == 403
    assert admin.get(SETTINGS, {**form, 'current_password':os.urandom(18).hex()})[0] == 400
    print('PASS admin-only settings, session alone denied, password and CSRF required')
    secret = issue(admin,form)
    try:
        assert admin.get(SETTINGS, form)[0] == 400
        assert client.get('/owner_reports.php',key=secret)[0] == 302
        assert client.get(API,key='tiv_'+'0'*64)[0] == 401
        for method in ('POST','PUT','PATCH','DELETE','HEAD','OPTIONS'):
            code, headers, _ = client.get(API,method=method,key=secret)
            assert code == 405 and headers['Allow']=='GET'
        for params in ('?date=2026-02-29','?date[]=2026-01-01','?date=2014-01-01&date=2014-01-01',
                       '?detail=arrivals','?export=csv','?view=cash','?date=2099-12-31','?key=invalid'):
            assert client.get(API+params,key=secret)[0] == 400
        print('PASS retry cannot generate a second key, invalid query, method and credential checks')
        for path in ('/occupancy.php?payment_status='+'0'*32,
                     '/occupancy.php?section=housekeeping&room_token=1&room_id=1','/staff-chat.php?feed=1'):
            assert admin.get(path,headers={'Sec-Fetch-Site':'cross-site'})[0] == 403
        assert client.get('/notification-status.php',method='POST',headers={'Content-Type':'application/json'})[0] in (400,403)
        print('PASS other JSON routes deny cross-site requests and unsigned delivery updates')
        today = datetime.datetime.now(datetime.timezone.utc).date().isoformat()
        for day in (before['day'], '2014-01-28', today):
            expected = read_dashboard(admin,day)
            if day == before['day']:
                assert expected['receipt_count'] and expected['departure_snapshots']
            query = '' if day == today else '?date='+day
            status, headers, payload = client.get(API+query,key=secret)
            assert status == 200 and 'no-store' in headers['Cache-Control'] and 'Set-Cookie' not in headers
            assert not headers.get('Access-Control-Allow-Origin') and secret not in payload
            assert json.loads(payload) == expected
            tool = connector(secret, None if day == today else day)
            assert tool.get('structuredContent') == expected and json.loads(tool['content'][0]['text']) == expected
            print('PASS Dashboard = API = MCP', day, 'GHS',expected['payments_recorded'],'receipts',expected['receipt_count'],
                  'departure charges',expected['room_charges_at_departure'],'occupied',expected['occupied_rooms'],
                  'arrivals',expected['arrivals'],'departures',expected['departures'],'review',expected['review_items'])
        replacement = issue(admin, admin.form('rotate'))
        assert replacement != secret and client.get(API,key=secret)[0] == 401
        secret = replacement
        assert client.get(API+'?date=2014-01-28',key=secret)[0] == 200
        print('PASS replacement key valid and previous key denied')
    finally:
        assert admin.get(SETTINGS,admin.form('revoke'))[0] == 303
    assert client.get(API,key=secret)[0] == 401 and connector(secret,None)['isError']
    after = fixture()
    assert after['hash'] == before['hash']
    for action, expected in [('issue.succeeded',1),('rotate.succeeded',1),('revoke.succeeded',1),
                             ('daily_summary.succeeded',7),('daily_summary.denied',15)]:
        k = 'openclaw.'+action
        delta = after['counts'].get(k,0) - before['counts'].get(k,0)
        assert delta == expected if 'succeeded' in action else delta >= expected
    print('PASS revocation across both clients, redacted request audit and nine protected tables unchanged')


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    if (os.environ.get('TIVOLI_TEST_MODE') != '1' or not PASSWORD or not CLERK_PASSWORD
            or not re.fullmatch(r'[a-z0-9-]+@example\.invalid', CLERK_EMAIL)):
        raise RuntimeError('Marked test environment and temporary synthetic sign-ins required')
    baseline = fixture()
    with socket.socket() as test:
        if test.connect_ex(('127.0.0.1',8099)) == 0:
            raise RuntimeError('The test port is already in use')
    server = subprocess.Popen(['php','-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8099','-t','public'],
                              cwd=ROOT,env=ENV,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        time.sleep(1)
        if server.poll() is not None:
            raise RuntimeError('Synthetic server did not start')
        run(baseline)
    finally:
        server.terminate()
        server.wait(timeout=10)
