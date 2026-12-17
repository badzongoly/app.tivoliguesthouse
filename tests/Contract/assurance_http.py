"""Guarded synthetic HTTP checks only. No user/role changes, financial mutations or delivery.

Run after independent CLI and HTTP target checks with model and delivery adapters off.
Use TIVOLI_TEST_MODE=1, TIVOLI_TEST_ADMIN_PASSWORD for the synthetic owner,
TIVOLI_TEST_CLERK_EMAIL and TIVOLI_TEST_OTHER_ADMIN_EMAIL for two separate test
accounts, and TIVOLI_TEST_STAFF_PASSWORD for those two temporary accounts.
"""

import copy
from datetime import datetime, timedelta, timezone
import html
import http.cookiejar
import os
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request


BASE = "http://127.0.0.1:8099"
PAGE = "/revenue-assurance.php"
LOGIN = "/auth/login.php"
LOGOUT = "/auth/logout.php"
AUDIT = "/audit.php?action=assurance.report"
checks = 0


def check(ok, label):
    global checks
    if not ok:
        raise RuntimeError("FAIL " + label)
    checks += 1
    print("PASS", label, flush=True)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Browser:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), NoRedirect(), urllib.request.HTTPCookieProcessor(self.jar)
        )

    def request(self, path, data=None, method=None):
        if urllib.parse.urlsplit(path).path not in (PAGE, LOGIN, LOGOUT) and path != AUDIT:
            raise RuntimeError("Unexpected path")
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        req = urllib.request.Request(BASE + path, data=body, method=method)
        try:
            response = self.opener.open(req, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            if response.headers.get("X-Tivoli-Test-Mode") != "synthetic":
                raise RuntimeError("Unverified HTTP service")
            text = response.read().decode("utf-8")
            if re.search(r"Fatal error|Warning:|Parse error|SQLSTATE\[|Stack trace:|Notice: Undefined", text):
                raise RuntimeError("Unexpected server error")
            return response.code, response.headers, text

    def csrf(self, path):
        code, _, body = self.request(path)
        token = re.search(r'name="csrf"\s+value="([a-f0-9]{64})"', body)
        if code != 200 or not token:
            raise RuntimeError("No current synthetic CSRF token")
        return token[1]

    def login(self, email, password):
        if not re.fullmatch(r"[a-z0-9-]+@example\.invalid", email):
            raise RuntimeError("Synthetic identity required")
        form = dict(csrf=self.csrf(LOGIN), email=email, password=password)
        code, headers, _ = self.request(LOGIN, form)
        if code != 302 or "change-password" in headers.get("Location", ""):
            raise RuntimeError("Synthetic login failed")


def saved_path(headers):
    dest = urllib.parse.urlsplit(urllib.parse.urljoin(BASE + PAGE, headers["Location"]))
    if dest.scheme != "http" or dest.netloc != "127.0.0.1:8099" or dest.path != PAGE:
        raise RuntimeError("Unexpected report redirect")
    query = urllib.parse.parse_qs(dest.query)
    run = query.get("run", [""])[0]
    if not re.fullmatch(r"[a-f0-9]{32}", run):
        raise RuntimeError("Missing saved run ID")
    return PAGE + "?" + dest.query, run


def has_report(body):
    return re.search(r'class="[^"]*\bassurance\b', body) is not None


def main():
    if os.environ.get("TIVOLI_TEST_MODE") != "1":
        raise RuntimeError("Synthetic test environment required")
    if not os.environ.get("TIVOLI_TEST_ADMIN_PASSWORD") or not os.environ.get("TIVOLI_TEST_STAFF_PASSWORD"):
        raise RuntimeError("Temporary synthetic passwords required")
    people = {"staff": os.environ["TIVOLI_TEST_CLERK_EMAIL"],
              "admin": os.environ["TIVOLI_TEST_OTHER_ADMIN_EMAIL"]}
    if len({people["staff"], people["admin"], "admin@example.invalid"}) != 3:
        raise RuntimeError("Distinct synthetic roles required")
    guest = Browser()
    code, headers, body = guest.request(PAGE)
    check(code == 302 and "auth/login.php" in headers["Location"] and not has_report(body), "anonymous access denied")
    owner = Browser()
    owner.login("admin@example.invalid", os.environ["TIVOLI_TEST_ADMIN_PASSWORD"])
    today = datetime.now(timezone.utc).date()
    yesterday = str(today - timedelta(days=1))
    sunday = str(today - timedelta(days=today.weekday() + 1))
    urls = {
        "Daily briefing": PAGE + "?view=daily&end=" + yesterday,
        "Monday review": PAGE + "?view=weekly&end=" + sunday,
        "Investigation queue": PAGE + "?view=queue&end=" + yesterday,
    }
    for heading, url in urls.items():
        code, headers, body = owner.request(url)
        text = html.unescape(re.sub(r"<[^>]*>", " ", body))
        check(code == 200 and has_report(body) and heading.lower() in text.lower(), "owner opens " + heading)
        check("no-store" in headers.get("Cache-Control", ""), "no cache for " + heading)
    for query in ("?view=unknown", "?view[]=daily", "?view=daily&end=2026-02-30", "?run=arbitrary", "?run[]=bad"):
        code, _, body = owner.request(PAGE + query)
        check(code == 400 and not has_report(body), "invalid report parameters rejected " + query)
    code, headers, _ = owner.request(PAGE + "?export=csv")
    check(code == 400 and not headers.get("Content-Disposition")
          and "csv" not in headers.get("Content-Type", "").lower(), "no unapproved CSV export")
    check(owner.request(PAGE, method="PUT")[0] == 405, "unsupported method rejected")
    form = dict(action="generate", kind="daily", end=yesterday, key=secrets.token_hex(16))
    check(owner.request(PAGE, form)[0] == 403, "generation requires CSRF")
    form["csrf"] = owner.csrf(LOGOUT)
    check(owner.request(PAGE, {**form, "action": "approve"})[0] in (400, 405), "financial action unavailable")
    check(owner.request(PAGE, {**form, "key": "bad"})[0] == 400, "malformed operation key rejected")
    code, headers, _ = owner.request(PAGE, form)
    check(code == 303, "manual generation redirects")
    path, run = saved_path(headers)
    code, headers, _ = owner.request(PAGE, form)
    check(code == 303 and saved_path(headers)[1] == run, "exact retry reuses saved report")
    code, _, body = owner.request(path)
    check(code == 200 and has_report(body), "owner reads the saved report")
    code, _, body = owner.request(AUDIT)
    check(code == 200 and "No matching events." in body and "sealed" not in body and run not in body
          and "revenue-assurance.php#history" in body, "only private history link shown in owner audit trail")
    check(owner.request(PAGE, {**form, "end": str(today - timedelta(days=2))})[0] == 400,
          "same retry key cannot generate a different period")
    check(owner.request(PAGE, dict(action="acknowledge", csrf=form["csrf"], kind="daily", end=yesterday, run=run))[0] == 303,
          "owner acknowledges saved report separately")
    for role in ("staff", "admin"):
        browser = Browser()
        browser.login(people[role], os.environ["TIVOLI_TEST_STAFF_PASSWORD"])
        code, _, body = browser.request(AUDIT)
        check((code == 200 and "No matching events." in body or code == 403 and role == "staff")
              and "sealed" not in body and run not in body and "revenue-assurance.php#history" not in body,
              role + " sees neither shared assurance rows nor private history link")
        for title, url in list(urls.items()) + [("stored result", path), ("export", path + "&export=csv")]:
            code, headers, body = browser.request(url)
            check(code == 403 and not has_report(body) and run not in body and not headers.get("Content-Disposition"),
                  role + " denied " + title)
        denied = {**form, "csrf": browser.csrf(LOGOUT), "key": secrets.token_hex(16)}
        check(browser.request(PAGE, denied)[0] == 403, role + " denied generation with valid CSRF")
        check(browser.request(PAGE, {**denied, "action":"acknowledge", "run":run})[0] == 403,
              role + " denied saved report acknowledgement")
    stale = Browser()
    for cookie in owner.jar:
        stale.jar.set_cookie(copy.copy(cookie))
    check(any(True for _ in stale.jar), "test captured the existing synthetic session")
    check(owner.request(LOGOUT, {"csrf": owner.csrf(LOGOUT)})[0] == 302, "owner logged out")
    code, headers, text = stale.request(path)
    check(code == 302 and "auth/login.php" in headers["Location"] and not has_report(text),
          "logged-out session cannot read saved report")
    print(f"{checks} assurance HTTP checks passed")


if __name__ == "__main__":
    main()
