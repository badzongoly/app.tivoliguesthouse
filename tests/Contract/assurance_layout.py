"""Offline synthetic reports. --static never counts as a browser or print run."""
import argparse
import html
from html.parser import HTMLParser
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
from urllib.parse import urlparse
from urllib.request import url2pathname

ROOT = Path(__file__).resolve().parents[2]
VIEWS = ("daily", "queue", "weekly")
WIDTHS = (320, 390, 768, 1440)


def require(ok, label):
    if not ok:
        raise AssertionError(label)


class Fixture(HTMLParser):
    def __init__(self):
        super().__init__()
        self.classes = []
        self.styles = []
        self.headings = 0
        self.viewport = False
        self.days = 0
        self.in_days = None
        self.active_links = 0
        self.articles = 0

    def handle_starttag(self, tag, raw):
        attrs = dict(raw)
        self.headings += tag == "h1"
        classes = (attrs.get("class") or "").split()
        self.classes.extend(classes)
        if "ra-days" in classes:
            self.in_days = tag
        if tag == "li" and self.in_days:
            self.days += 1
        self.active_links += tag == "a" and attrs.get("aria-current") == "page"
        self.articles += tag == "article" and "ra-issue" in classes
        if tag == "meta" and attrs.get("name") == "viewport":
            self.viewport = "width=device-width" in attrs.get("content", "")
        if tag == "link" and attrs.get("rel") == "stylesheet":
            url = urlparse(attrs["href"])
            require(url.scheme == "file" and not url.netloc, "CSS must be local")
            source = Path(url2pathname(url.path)).resolve()
            require(source.is_relative_to(ROOT / "public" / "assets") and source.suffix == ".css", "Unknown stylesheet")
            if source.name == "assurance.css":
                self.styles.append(source.read_text(encoding="utf-8"))
        for key in ("src", "srcset", "poster"):
            require(not re.search(r"(?:https?:)?//(?!/)", attrs.get(key) or "", re.I)
                    or (attrs.get(key) or "").startswith("file:///"), "External dependency")

    def handle_endtag(self, tag):
        if self.in_days == tag:
            self.in_days = None


def render(view):
    php = shutil.which("php") or r"C:\xampp\php\php.exe"
    output = subprocess.run([php, "tests/Unit/assurance_render.php", view], cwd=ROOT, timeout=30,
                            capture_output=True, check=True, encoding="utf-8")
    require(not output.stderr and not re.search(r"\b(?:Warning|Fatal error|Notice|Parse error):", output.stdout),
            view + " renderer emitted a PHP error")
    source = output.stdout
    fixture = Fixture()
    fixture.feed(source)
    require(fixture.headings >= 1 and fixture.viewport, view + " heading or viewport missing")
    require(fixture.active_links == 1, view + " expected one current report tab")
    require({"assurance", "ra-body", "ra-controls", "ra-print"} <= set(fixture.classes), view + " missing report structure")
    if view == "weekly":
        require(fixture.days == 7, "Weekly report missing seven-day review")
    if view == "queue":
        require(fixture.articles > 0, "Queue fixture must contain an investigation")
    css = "\n".join(fixture.styles)
    require(re.search(r"@media\s+(?:screen\s+and\s+)?\([^)]*(?:max-|min-)?width", css), "No width rules")
    require(re.search(r"@media\s+print\b.*\.ra-print\b[^{}]*\{[^}]*display\s*:\s*none", css, re.S),
            "Print stylesheet does not hide the print control")
    print(f"PASS {view} synthetic HTML, local styles, viewport and print rules")
    return source


def print_contract():
    # Test the actual script with event doubles. The browser check below separately verifies a PDF.
    program = """
    const vm = require('node:vm');
    const fs = require('node:fs');
    const assert = require('node:assert/strict');
    const source = fs.readFileSync('public/assets/js/assurance.js','utf8');
    for (const original of [false,true,null]) {
        const listeners = {};
        const evidence = original === null ? null : {open: original};
        const button = {addEventListener: (event,handler) => {listeners[event]=handler;}};
        const report = {querySelector: selector => ({'.ra-print':button,'.ra-evidence':evidence})[selector]};
        let calls = 0;
        const window = {addEventListener: button.addEventListener, print: () => {calls++;}};
        const document = {querySelector: selector => selector === '.assurance' && report};
        vm.runInNewContext(source,{window,document},{timeout:2000});
        listeners.click();
        assert.equal(calls,1);
        listeners.beforeprint();
        if (evidence) assert.equal(evidence.open,true);
        listeners.afterprint();
        if (evidence) assert.equal(evidence.open,original);
    }
    """
    subprocess.run(["node", "-e", program], cwd=ROOT, timeout=10, check=True)
    print("PASS print action, expansion and restoration with collapsed, open and absent evidence (event doubles)")


PROBE = """
<script>
window.addEventListener('load', () => {
    const result = Array.from(document.querySelectorAll('iframe'), frame => {
        const doc = frame.contentDocument;
        const root = doc.querySelector('.assurance');
        const width = doc.documentElement.clientWidth;
        const boxes = Array.from(root.querySelectorAll('h1,.ra-body,.ra-issue,.ra-controls,.ra-print,.ra-days li'));
        const visible = el => el && el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0;
        return {
            view: frame.dataset.view,
            width: frame.contentWindow.innerWidth,
            overflow: Math.max(doc.documentElement.scrollWidth, doc.body.scrollWidth) - width,
            bad: boxes.filter(el => {
                const box = el.getBoundingClientRect();
                return visible(el) && (box.left < -1 || box.right > width + 1);
            }).map(el => el.className || el.tagName),
            heading: root.querySelector('h1')?.innerText.trim(),
            body: visible(root.querySelector('.ra-body')),
            print: visible(root.querySelector('.ra-print')),
            days: root.querySelectorAll('.ra-days li').length,
            issues: root.querySelectorAll('article.ra-issue').length
        };
    });
    document.getElementById('ra-proof').textContent = JSON.stringify(result);
});
</script>
"""


def browser_check(executable, views, folder):
    # A new empty profile per browser. The probe uses local srcdoc frames, no port or installed session.
    runner = folder / "layout.html"
    frames = "".join(f'<iframe width="{width}" height="930" data-view="{view}" srcdoc="{html.escape(source)}"></iframe>'
                     for view, source in views.items() for width in WIDTHS)
    runner.write_text('<!doctype html><meta charset="utf-8"><pre id="ra-proof"></pre>' + frames + PROBE, encoding="utf-8")
    args = [executable, "--headless=new", "--disable-background-networking", "--disable-component-update",
            "--no-first-run", "--no-default-browser-check", "--disable-extensions", "--disable-sync",
            "--disable-gpu", "--host-resolver-rules=MAP * ~NOTFOUND", "--disable-default-apps", "--no-pings",
            "--user-data-dir=" + str(folder / "profile")]

    def launch(*options):
        return subprocess.run([*args, *options], timeout=35, capture_output=True,
                              creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))

    probe = launch("--dump-dom", runner.as_uri())
    if probe.returncode or not probe.stdout.strip():
        raise OSError(f"headless renderer returned {probe.returncode} without usable DOM")
    output = probe.stdout.decode("utf-8")
    match = re.search(r'<pre id="ra-proof">([^<]+)</pre>', output)
    require(match, "Browser did not return frame metrics")
    results = json.loads(html.unescape(match[1]))
    require([(r["view"], r["width"]) for r in results] == [(v, w) for v in views for w in WIDTHS], "Unexpected viewport")
    for row in results:
        require(row["overflow"] <= 1 and not row["bad"] and row["body"] and row["print"] and row["heading"], str(row))
        if row["view"] == "weekly":
            require(row["days"] == 7, "Missing weekly day")
        if row["view"] == "queue":
            require(row["issues"] > 0, "Empty investigation queue fixture")
        print(f"PASS {row['view']} at {row['width']} px")

    from pypdf import PdfReader
    for view, source in views.items():
        # Sentinels make print-only omissions and visible form controls detectable.
        sentinel = """<script>
        document.querySelector('.assurance .ra-print').textContent = 'TIVOLIPRINTBUTTON';
        const end = document.createElement('p');
        end.textContent = 'TIVOLIENDREPORT';
        document.querySelector('.assurance .ra-body').append(end);
        </script>"""
        page = folder / (view + ".html")
        pdf = page.with_suffix(".pdf")
        page.write_text(source + sentinel, encoding="utf-8")
        result = launch("--no-pdf-header-footer", "--print-to-pdf=" + str(pdf), page.as_uri())
        if result.returncode or not pdf.exists():
            raise OSError(f"{view} print failed ({result.returncode})")
        document = PdfReader(pdf)
        content = "".join("".join(p.extract_text().split()) for p in document.pages).casefold()
        title = next(r["heading"] for r in results if r["view"] == view)
        require("".join(title.split()).casefold() in content and "tivoliendreport" in content
                and "tivoliprintbutton" not in content, view + " print lost content or exposed controls")
        print(f"PASS {view} printed {len(document.pages)} page(s), title and final text retained, print button hidden")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--static", action="store_true", help="HTML/CSS checks only")
    args = parser.parse_args()
    views = {name: render(name) for name in VIEWS}
    print_contract()
    if args.static:
        print("Static checks only. Browser dimensions and PDF output were not tested.")
        return 0
    candidates = [r"C:\Program Files\Google\Chrome\Application\chrome.exe",
                  r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe", shutil.which("chromium")]
    for browser in candidates:
        if browser and Path(browser).is_file():
            with tempfile.TemporaryDirectory(prefix="tivoli-report-", ignore_cleanup_errors=True) as scratch:
                try:
                    browser_check(browser, views, Path(scratch))
                    return 0
                except (OSError, subprocess.TimeoutExpired) as error:
                    print(f"BLOCKED {Path(browser).name} {type(error).__name__} {str(error)[:110]}")
    print("BLOCKED no usable headless Chromium renderer")
    return 2


if __name__ == "__main__":
    sys.exit(main())
