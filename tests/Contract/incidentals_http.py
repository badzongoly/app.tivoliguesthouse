"""Use only the guarded T01 synthetic instance and independently marked loopback HTTP service."""
import html
import http.cookiejar
import json
import os
import pathlib
import re
import secrets
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = "http://127.0.0.1:8099"
ROOT = pathlib.Path(__file__).resolve().parents[2]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def check(ok, label):
    if not ok:
        raise RuntimeError(label)
    print("PASS", label)


def fields(body, action):
    for form in re.findall(r"<form\b[^>]*>(.*?)</form>", body, re.S):
        hidden = {k: html.unescape(v) for k, v in
                  re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)}
        if hidden.get("action") == action:
            return hidden
    raise RuntimeError("Missing form " + str(action))


class Session:
    def __init__(self):
        self.client = urllib.request.build_opener(
            urllib.request.ProxyHandler({}), NoRedirect(),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def call(self, path, data=None, code=200):
        if path.startswith(BASE + "/"):
            path = path[len(BASE):]
        if not path.startswith("/") or path.startswith("//"):
            raise RuntimeError("Refusing non-local path")
        try:
            response = self.client.open(BASE + path.split("#")[0],
                                        None if data is None else urllib.parse.urlencode(data).encode(), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        if response.headers.get("X-Tivoli-Test-Mode") != "synthetic":
            raise RuntimeError("Missing synthetic HTTP marker")
        body = response.read().decode("utf-8", "replace")
        if response.code != code or re.search(r"Fatal error|Warning:|Parse error|SQLSTATE\[", body):
            raise RuntimeError(f"Unexpected HTTP result {response.code} for {path.split('?')[0]}, expected {code}")
        return response.headers.get("Location", "") if code == 302 else body

    def login(self, email, password):
        body = self.call("/auth/login.php")
        token = re.search(r'name="csrf" value="([^"]+)"', body)[1]
        self.call("/auth/login.php", {"csrf": token, "email": email, "password": password}, 302)


if os.environ.get("TIVOLI_TEST_MODE") != "1" or not os.environ.get("TIVOLI_TEST_ADMIN_PASSWORD"):
    raise RuntimeError("Marked test environment and temporary administrator password required")
clerk = Session()
owner = Session()
clerk.call("/occupancy.php", code=302)
password = secrets.token_hex(24)
fixture = json.loads(subprocess.check_output(
    ["php", "tests/Integration/incidentals.php", "--http"], cwd=ROOT,
    env={**os.environ, "TIVOLI_T01_FIXTURE_PASS": password}))
clerk.login(fixture["email"], password)
owner.login("admin@example.invalid", os.environ["TIVOLI_TEST_ADMIN_PASSWORD"])
path = f"/occupancy.php?form=checkin&room_id={fixture['room']}"
arrival = dict(fields(clerk.call(path), "checkin"), room_id=fixture["room"], guest_name="Synthetic T01",
               gender="Female", phone="0000", nationality="Ghana", stay_type="overnight", attest="1",
               payment_type="cash", amount="200.00", expected_rate="200.00")
location = clerk.call(path, arrival, 302)
booking = int(re.search(r"booking_id=(\d+)", location)[1])
folio = f"/occupancy.php?booking_id={booking}&tab=bill"
form = folio + "&form=incidental"
item = dict(fields(clerk.call(form), "incidental"), description="Synthetic T01 laundry", amount="30.00",
            reason="Synthetic service evidence")
clerk.call(form, item, 302)
checkout = folio + "&form=checkout"
page = clerk.call(checkout)
out = dict(fields(page, "checkout"), attest="1", reason="")
baseline = "--baseline" in sys.argv
if not baseline:
    check("pending incidental" in clerk.call(checkout, out, 400).lower(), "Undocumented exception rejected")
    out.update(incidental_ack="1", incidental_reason="Awaiting the second reviewer")
location = clerk.call(checkout, out, 302)
prompt = clerk.call(location)
check("Confirm Departure" in prompt, "Departure asks for confirmation")
clerk.call("/occupancy.php", fields(prompt, "confirm_action"), 302)
final = owner.call(folio)
check("Final Stay Bill" in final and "Synthetic T01 laundry" in final, "Pending item visible after physical departure")
if baseline:
    link = re.search(r'form=review_incidental&id=(\d+)', html.unescape(final))
    check(link and "Payments and purchases are closed" in owner.call(folio + "&form=review_incidental&id=" + link[1]),
          "Baseline reproduced the stranded incidental through occupancy")
    sys.exit(0)
check("Owner follow-up required" in final, "Checkout preserves owner follow-up")
review = fields(final, "incidental_followup")
review.update(disposition="reviewed", reason="Synthetic evidence checked, no change to the original bill.")
clerk.call(folio, dict(review, csrf=item["csrf"]), 403)
owner.call(folio, dict(review, csrf=""), 403)
owner.call(folio, review, 302)
owner.call(folio, review, 302)
done = owner.call(folio)
check("Owner review recorded" in done and "Owner follow-up required" not in done,
      "Owner annotation persisted, duplicate-safe, without a new charge")
