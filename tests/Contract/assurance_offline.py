"""Repeatable local evidence. No connection, operating data, server setup or external transport."""
from pathlib import Path
import ast
import hashlib
import os
import re
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which("php") or r"C:\xampp\php\php.exe"
PYTHON = [sys.executable, "-B", "-X", "utf8"]
ENV = {key: value for key, value in os.environ.items() if not key.startswith("TIVOLI_")}
ENV["TIVOLI_TEST_MODE"] = "1"


def run(args, expected=0, lines=1):
    proc = subprocess.run(args, cwd=ROOT, env=ENV, capture_output=True, timeout=100, encoding="utf-8")
    output = (proc.stdout + proc.stderr).strip()
    if proc.returncode != expected or re.search(r"\b(?:Warning|Fatal error|Notice|Deprecated|Parse error):", output):
        print(output[-1500:])
        raise RuntimeError(f"Failed {args[-1]}, exit code {proc.returncode}")
    if lines:
        print(Path(args[-1]).name, *output.splitlines()[-lines:], sep=" | ")


def sources():
    files = set()
    for pattern in [
        ".htaccess", "public/audit.php", "public/occupancy.php", "public/revenue-assurance.php",
        "public/assets/css/assurance.css", "public/assets/js/assurance.js", "src/Assurance/*.php",
        "src/Security/require_login.php", "src/Service/StayService.php", "src/Service/PendingIncidentals.php",
        "src/Service/FinanceService.php", "src/Service/FinanceWeeklyReview.php", "src/Service/StockCountService.php",
        "src/Service/OwnerExceptionService.php", "src/Service/OwnerExceptionFeeds.php", "src/Service/OwnerExceptionOperationalFeeds.php",
        "scripts/assurance-*.php", "templates/assurance/*.php", "templates/stays/pending-incidentals.php",
        "templates/stays/departure-register.php", "templates/stays/index.php", "templates/access/audit.php",
        "templates/layouts/context.php", "templates/partials/sidebar.php", "tests/Contract/apache_routes.py",
        "tests/Contract/assurance*.py", "tests/Contract/incidentals_http.py",
        "tests/Integration/assurance*.php", "tests/Integration/incidentals.php",
        "tests/Unit/assurance*.php", "tests/Unit/assurance*.py", "tests/Unit/incidentals*.php",
    ]:
        matches = list(ROOT.glob(pattern))
        if not matches:
            raise RuntimeError("Missing source " + pattern)
        files.update(matches)
    return sorted(files)


def fingerprint(files):
    digest = hashlib.sha256()
    for path in files:
        digest.update(path.relative_to(ROOT).as_posix().encode("utf-8") + b"\0")
        digest.update(hashlib.sha256(path.read_bytes()).digest())
    return digest.hexdigest()


def main():
    files = sources()
    start = fingerprint(files)
    counts = {}
    for path in files:
        src = path.read_text(encoding="utf-8")
        name = path.relative_to(ROOT).as_posix()
        if "\ufffd" in src or "\0" in src or re.search(r"[\u00c2\u00c3][\u0080-\u00bf]|\u00e2\u20ac", src):
            raise RuntimeError("Check encoding " + name)
        counts[path.suffix] = counts.get(path.suffix, 0) + 1
        if path.suffix == ".php":
            run([PHP, "-n", "-l", name], lines=0)
        elif path.suffix == ".py":
            ast.parse(src, name)
        elif path.suffix == ".js":
            run(["node", "--check", name], lines=0)
    print("Validated UTF-8 and syntax", counts)
    for name in [
        "Unit/inventory_pool", "Unit/owner_purchase_projection", "Unit/csv_export_text",
        "Contract/access_navigation_permissions", "Contract/correction_navigation_permissions",
        "Unit/incidentals", "Unit/incidentals_ui", "Unit/assurance_metrics", "Unit/assurance_rules",
        "Unit/assurance_rules_snapshot", "Unit/assurance_schedule", "Unit/assurance_notice_consent",
        "Unit/assurance_model", "Unit/assurance_merchant", "Unit/assurance_week", "Unit/assurance_storage",
        "Unit/assurance_register", "Unit/assurance_stock",
    ]:
        run([PHP, "tests/" + name + ".php"])
    run([PHP, "-n", "tests/Unit/assurance_model.php"])
    for name in ["Contract/apache_routes", "Unit/assurance_schedule_guard", "Unit/assurance_schedule_race"]:
        run(PYTHON + ["tests/" + name + ".py"])
    run(PYTHON + ["tests/Contract/assurance_layout.py", "--static"], lines=5)
    run([PHP, "-n", "scripts/assurance-worker.php"], expected=2)
    run([PHP, "-n", "scripts/assurance-merchant.php"], expected=2)
    if sources() != files or start != fingerprint(files):
        raise RuntimeError("Candidate changed during checks")
    print("PASS offline suite only", len(files), "files, SHA-256", start)


if __name__ == "__main__":
    main()
