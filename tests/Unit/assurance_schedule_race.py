"""Exercise the notice state machine across two CLI processes, without a POS bootstrap.

The temporary file simulates a serialized journal. It does not establish MySQL locking.
"""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
php = shutil.which("php") or r"C:\xampp\php\php.exe"
worker = r"""<?php
use Tivoli\Assurance\Notice;
require 'Schedule.php';
require 'Notice.php';
$now = new DateTimeImmutable('2026-12-14T09:00:00Z');
$file = fopen('fake-journal', 'a+');
function change(callable $fn): ?array {
    global $file;
    if (!flock($file, LOCK_EX)) throw new RuntimeException('No test lock');
    rewind($file);
    $current = null;
    while (($line = fgets($file)) !== false) $current=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    $next = $fn($current);
    if ($next) {
        fseek($file, 0, SEEK_END);
        fwrite($file,json_encode($next, JSON_THROW_ON_ERROR)."\n");
        fflush($file);
    }
    flock($file,LOCK_UN);
    return $next;
}
switch ($argv[1]) {
    case 'queue':
        change(fn()=>Notice::queued('2026-12-14',$now));
        break;
    case 'worker':
        echo "ready\n";
        fflush(STDOUT);
        if (trim(fgets(STDIN)) !== 'go') exit(1);
        $intent=change(fn($row)=>Notice::claim($row,$now,true));
        if (($intent['state']??'')==='sending') {
            echo Notice::message()."\n";
            change(fn($row)=>Notice::outcome($row,'unknown',$intent['attempt'],$now));
        }
        break;
    case 'restart':
        change(fn($row)=>Notice::claim($row,$now->modify('+1 hour'),true));
        break;
    case 'delivered':
        change(fn($row)=>Notice::outcome($row,'delivered',$argv[2],$now->modify('+2 hours')));
        break;
}
fclose($file);
"""

with tempfile.TemporaryDirectory(prefix="tivoli-delivery-") as work:
    tree = Path(work)
    for source in ("Schedule.php", "Notice.php"):
        shutil.copyfile(root / "src/Assurance" / source, tree / source)
    (tree / "worker.php").write_text(worker, encoding="utf-8")
    command = [php, "-n", "worker.php"]

    def run(*options):
        subprocess.run([*command, *options], cwd=tree, timeout=10, check=True)

    def events():
        return [json.loads(row) for row in (tree / "fake-journal").read_text(encoding="utf-8").splitlines()]

    run("queue")
    children = [subprocess.Popen([*command, "worker"], cwd=tree, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                 stderr=subprocess.PIPE, text=True, encoding="utf-8") for _ in range(2)]
    try:
        for child in children:
            if child.stdout.readline().strip() != "ready":
                raise RuntimeError("The contender did not reach the barrier")
        for child in children:
            child.stdin.write("go\n")
            child.stdin.flush()
        messages = []
        for child in children:
            out, errors = child.communicate(timeout=10)
            if child.returncode or errors:
                raise RuntimeError("Contender failed")
            messages.extend(out.splitlines())
    finally:
        for child in children:
            if child.poll() is None:
                child.kill()
                child.wait()
    if messages != ["Sign in to Tivoli to review your report."]:
        raise AssertionError("Expected one fixed invitation")
    run("restart")
    history = events()
    if [r["state"] for r in history] != ["queued", "sending", "unknown"]:
        raise AssertionError("A timeout must remain held through restart")
    for _ in range(2):
        run("delivered", history[-1]["attempt"])
    if [r["state"] for r in events()] != ["queued", "sending", "unknown", "delivered"]:
        raise AssertionError("Expected a single delivery result")
    print("PASS offline notice race, one generic attempt, restart held, duplicate outcome recorded once")
