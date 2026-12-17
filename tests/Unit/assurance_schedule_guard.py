"""Rehearse CLI gates in a detached tree with a connection sentinel and no DB driver."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
php = shutil.which("php") or r"C:\xampp\php\php.exe"
stub = """<?php
require dirname(__DIR__).'/Schedule.php';
function access_config(): array {
    $failure=getenv('PROBE');
    $base=match($failure) {
        'excluded'=>'https://APP.tivoliguesthouse.com/',
        'insecure'=>'http://approved.example.invalid/',
        default=>'https://approved.example.invalid/'
    };
    return ['assurance'=>[
        'worker_enabled'=>$failure!=='disabled',
        'approved_base_url_hash'=>hash('sha256',$failure==='base'?'another':$base),
        'approved_dsn_hash'=>hash('sha256',$failure==='dsn'?'another':'mock'),
        'first_due_day'=>$failure==='date'?'2026-02-29':'2026-01-01',
        'ghana_time'=>$failure==='time'?'29:00':'09:00',
    ],'base_url'=>$base,'finance_owner_user_id'=>$failure==='owner'?91:90,'dsn'=>'mock'];
}
function access_service(): never { exit(77); } // Sentinel instead of any possible connection.
"""
cases = [
    ("ok", "0", "1", 77), ("disabled", "0", "1", 1), ("owner", "0", "1", 1),
    ("dsn", "0", "1", 1), ("base", "0", "1", 1), ("excluded", "0", "1", 1),
    ("insecure", "0", "1", 1), ("date", "0", "1", 1), ("time", "0", "1", 1),
    ("missing-mode", None, "1", 2), ("typo", "false", "1", 2),
    ("test", "1", "1", 2), ("no-opt-in", "0", "0", 2),
]
with tempfile.TemporaryDirectory(prefix="assurance-cli-") as work:
    tree = Path(work)
    (tree / "scripts").mkdir()
    (tree / "bootstrap").mkdir()
    script = tree / "scripts" / "assurance-worker.php"
    shutil.copyfile(root / "scripts" / script.name, script)
    shutil.copyfile(root / "src/Assurance/Schedule.php", tree / "Schedule.php")
    (tree / "bootstrap/security.php").write_text(stub, encoding="utf-8")
    for name, mode, enabled, expected in cases:
        env = dict(os.environ, PROBE=name, TIVOLI_FINANCE_OWNER_USER_ID="90", TIVOLI_ASSURANCE_WORKER=enabled)
        if mode is None:
            env.pop("TIVOLI_TEST_MODE", None)
        else:
            env["TIVOLI_TEST_MODE"] = mode
        outcome = subprocess.run([php, "-n", script, "--production"], cwd=tree, env=env, capture_output=True, timeout=10)
        if outcome.returncode != expected:
            raise AssertionError(f"{name} returned {outcome.returncode}, expected {expected}")
print(f"PASS {len(cases)} detached worker configuration checks, no database or provider")
