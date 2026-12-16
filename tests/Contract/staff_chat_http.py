"""Shared Staff Chat HTTP contract. Run alone on the marked synthetic fixture server."""
import datetime
import http.cookiejar
import json
import os
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request


BASE = 'http://127.0.0.1:8099'
CHAT = '/staff-chat.php'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Browser:
    def __init__(self):
        self.http = urllib.request.build_opener(
            NoRedirect(), urllib.request.ProxyHandler({}),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, fields=None, expected=200):
        data = urllib.parse.urlencode(fields).encode() if fields is not None else None
        try:
            response = self.http.open(BASE + path, data, timeout=30)
        except urllib.error.HTTPError as failure:
            response = failure
        with response:
            if response.headers.get('X-Tivoli-Test-Mode') != 'synthetic':
                raise RuntimeError('Refusing an unverified HTTP test server')
            assert response.code == expected, f'Expected HTTP {expected}, received {response.code}'
            body = response.read().decode('utf-8')
            assert not re.search(r'Fatal error|Parse error|SQLSTATE\[|Warning:', body)
            if path.startswith(CHAT):
                assert 'no-store' in response.headers.get('Cache-Control', '')
            return response.headers, body

    def login(self, email, password):
        assert email.endswith('@example.invalid')
        page = self.request('/auth/login.php')[1]
        token = re.search(r'name="csrf" value="([a-f0-9]{64})"', page)[1]
        self.request('/auth/login.php', dict(csrf=token, email=email, password=password), 302)
        page = self.request(CHAT)[1]
        self.csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', page)[1]
        self.actor = re.search(r'data-return-actor="([1-9]\d*)"', page)[1]
        self.feed = f'{CHAT}?feed=1&actor={self.actor}'

    def api(self, fields=None, query='', expected=200):
        data = {'csrf': self.csrf, **fields} if fields is not None else None
        headers, body = self.request(self.feed + query, data, expected)
        if expected == 200:
            assert headers.get_content_type() == 'application/json'
            return json.loads(body)

    def read(self, through):
        return self.api(dict(action='read', through=through))['unread']


def main():
    if not __debug__:
        raise RuntimeError('Run without Python optimization so assertions are enabled')
    guest = Browser()
    headers, _ = guest.request(CHAT, expected=302)
    assert headers['Location'].endswith('auth/login.php')
    guest.request(CHAT + '?feed=1&actor=1', expected=401)

    clerk, admin = Browser(), Browser()
    for role, browser in [('CLERK', clerk), ('ADMIN', admin)]:
        prefix = 'TIVOLI_CHAT_TEST_' + role
        browser.login(os.environ[prefix + '_EMAIL'], os.environ[prefix + '_PASSWORD'])
    assert clerk.actor != admin.actor
    clerk.request(admin.feed, expected=403)
    send = dict(action='send', operation_key=secrets.token_hex(16),
                body='Shared update \U0001f600\n<em>Plain text</em> & supplies')
    clerk.request(admin.feed, dict(send, csrf=clerk.csrf), 403)
    clerk.api(dict(send, csrf=''), expected=403)
    clerk.api(dict(send, sender_id=admin.actor), expected=400)
    clerk.api(dict(send, body='\u200b\u200b'), expected=400)
    clerk.api(dict(send, operation_key='invalid'), expected=400)
    for invalid in [' \t\n ', 'x' * 2001]:
        clerk.api(dict(send, body=invalid), expected=400)
    for query in ['&before=-1', '&after=invalid', '&after=1&before=2']:
        clerk.api(query=query, expected=400)
    print('PASS signed-out, mismatched account, CSRF, body, key and cursor checks')

    first = clerk.api(send)['message']
    assert first['mine'] is True and first['body'] == send['body'] and first['author']
    datetime.datetime.strptime(first['sent_at'], '%d/%m/%Y %H:%M:%S')
    assert clerk.api(send)['message'] == first
    clerk.api(dict(send, body='Changed content'), expected=409)
    second = admin.api(dict(action='send', operation_key=secrets.token_hex(16),
                            body='\U0001f600' * 2000))['message']
    assert second['mine'] is True and len(second['body']) == 2000
    assert second['author'] != first['author'] and first['id'] < second['id']
    page = admin.api()
    assert len(page['messages']) <= 40 and isinstance(page['has_more'], bool)
    assert page['messages'][-2:] == [dict(first, mine=False), second]
    assert sum(m['id'] == first['id'] for m in page['messages']) == 1
    recent = clerk.api(query='&after=' + str(first['id']))
    assert recent['messages'] == [dict(second, mine=False)] and not recent['has_more']
    older = clerk.api(query='&before=' + str(second['id']))
    assert older['messages'][-1] == first
    assert not clerk.api(query='&after=' + str(second['id']))['messages']
    print('PASS shared Unicode messages, sender attribution, safe retries and paging')

    clerk.api(dict(action='read', through=second['id'], csrf=''), expected=403)
    clerk.api(dict(action='read', through=second['id'] + 1000), expected=400)
    assert clerk.read(first['id']) == 1
    counts = clerk.request(CHAT + '?feed=unread&actor=' + clerk.actor)[1]
    assert json.loads(counts) == {'unread': 1}
    assert admin.read(first['id']) == 0  # Own posts never count as unread.
    assert clerk.read(second['id']) == 0
    assert clerk.read(first['id']) == 0  # An older tab cannot move the cursor back.
    clerk.request('/auth/logout.php', dict(csrf=clerk.csrf), 302)
    clerk.api(expected=401)
    clerk.api(send, expected=401)
    print('PASS per-account unread counts, monotonic reads, future cursor denial and logout')


if __name__ == '__main__':
    main()
