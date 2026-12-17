<?php
declare(strict_types=1);

use Tivoli\Assurance\Journal;
use Tivoli\Assurance\NoticeConsent;
use Tivoli\Assurance\NoticeService;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\ScheduleService;
use Tivoli\Assurance\SyntheticGuard;

if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
require dirname(__DIR__, 2).'/bootstrap/security.php';
$access = access_service();
SyntheticGuard::verify($access);
if ((access_config()['assurance_model']['mode'] ?? 'off') !== 'off') {
    throw new RuntimeException('Run the scheduler rehearsal with model calls disabled.');
}
$actor = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
$reports = new ReportService($access);
$reports->permit($actor);
$journal = new Journal($access);
$schedule = new ScheduleService($access);
$tz = new DateTimeZone('Africa/Accra');
$checks = 0;
$consent = true;
$allowed = static function (int $actor) use (&$consent): ?string {
    $token = hash('sha256', 'synthetic-only');
    return NoticeConsent::binding($actor, true, 'email', [
        'approved'=>true, 'opted_out'=>!$consent, 'owner_id'=>$actor, 'channel'=>'email',
        'version'=>1, 'contact_token'=>$token,
    ], ['version'=>1, 'email'=>true, 'email_verified'=>true, 'email_address'=>'owner@example.invalid'], $token);
};
function verifyDelivery(bool $value, string $test): void
{
    global $checks;
    if (!$value) throw new RuntimeException('FAIL '.$test);
    ++$checks;
    echo "PASS $test\n";
}

if (($argv[1] ?? '') === '--contender') {
    $clock = new DateTimeImmutable($argv[2].' 09:00:00', $tz);
    $send = static function (string $attempt, string $body) use ($access) {
        if ($access->repo->db->inTransaction() || $body !== 'Sign in to Tivoli to review your report.'
            || func_num_args() !== 2) {
            echo "unsafe\n";
        }
        echo "attempt $attempt\n";
        throw new RuntimeException('Simulated provider timeout');
    };
    $service = new NoticeService($access, $send, $allowed, random_bytes(32));
    echo "ready\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'go') exit(1);
    $outcome = $schedule->tick($actor, $clock, $argv[3], '09:00', $service);
    echo 'runs '.$outcome['generated']."\n";
    exit(0);
}

$before = static function () use ($access): string {
    $hash = hash_init('sha256');
    foreach (['payments','bookings','booking_extras','expenses','stock_movements','finance_events',
        'stay_departures','stay_receipts','stay_refunds'] as $table) {
        $rows = $access->repo->run("SELECT * FROM $table ORDER BY 1");
        while ($row = $rows->fetch()) hash_update($hash, serialize($row));
    }
    return hash_final($hash);
};
$baseline = $before();
$unapproved = NoticeConsent::fromReminders($access, 'email', static fn()=>[]);
verifyDelivery($unapproved($actor) === null, 'Existing reminder preferences cannot grant assurance approval');
$prior = $journal->latest('schedule', hash('sha256','assurance:schedule:'.$actor))['data'] ?? null;
$first = $prior['first'] ?? '2026-03-02';
$clock = new DateTimeImmutable(($prior['slot'] ?? $first).' 09:00:00', $tz);
if ($prior) $clock = $clock->modify('+1 day');
$slot = $clock->format('Y-m-d');
$expected = $clock->format('N') === '1' ? 2 : 1;
$children = [];
for ($i=0; $i<2; $i++) {
    $io = [];
    $child = proc_open([PHP_BINARY,__FILE__,'--contender',$slot,$first],
        [['pipe','r'],['pipe','w'],['pipe','w']], $io, dirname(__DIR__,2));
    if (!is_resource($child)) throw new RuntimeException('Could not start synthetic worker.');
    $children[] = [$child,$io];
}
foreach ($children as [$child,$io]) {
    if (trim((string)fgets($io[1])) !== 'ready') throw new RuntimeException('Synthetic worker refused its target.');
}
foreach ($children as [$child,$io]) {
    fwrite($io[0], "go\n");
    fclose($io[0]);
}
$attempts = [];
$runs = 0;
foreach ($children as [$child,$io]) {
    $out = stream_get_contents($io[1]);
    $err = stream_get_contents($io[2]);
    fclose($io[1]);
    fclose($io[2]);
    if (proc_close($child) !== 0 || $err !== '' || str_contains($out, 'unsafe')) {
        throw new RuntimeException('Synthetic worker failed its generation or transport contract.');
    }
    preg_match_all('/^attempt ([a-f0-9]{32})$/m', str_replace("\r",'',$out), $matches);
    array_push($attempts, ...$matches[1]);
    if (!preg_match('/runs ([0-9]+)/', $out, $match)) throw new RuntimeException('Missing synthetic run result.');
    $runs += (int)$match[1];
}
verifyDelivery(count($attempts) === 1 && $runs === $expected, 'T12 two concurrent ticks, one checkpoint and one generic attempt');
$attempt = $attempts[0];
$history = static fn()=>array_column(array_column($journal->events('notice', hash('sha256','assurance:invitation:'.$actor.':'.$slot)), 'data'), 'state');
verifyDelivery($history() === ['queued','sending','unknown'], 'Timeout recorded and held in encrypted history');
$sent = 0;
$send = static function () use (&$sent) { ++$sent; return 'failed'; };
$secret = random_bytes(32);
$notices = new NoticeService($access, $send, $allowed, $secret);
$later = $clock->modify('+1 hour');
// Simulate revocation by removing only this test process's owner binding. No account is altered.
putenv('TIVOLI_FINANCE_OWNER_USER_ID=0');
try {
    $notices->dispatch($actor, $later);
    throw new LogicException('Revoked owner was accepted');
} catch (\Tivoli\Security\PermissionDenied $denied) {
    verifyDelivery($sent === 0 && $history() === ['queued','sending','unknown'], 'Revoked owner cannot resume dispatch');
} finally {
    putenv('TIVOLI_FINANCE_OWNER_USER_ID='.$actor);
}
$result = $schedule->tick($actor, $later, $first, '09:00', $notices);
verifyDelivery($result['generated'] === 0 && $result['delivery'] === 'unknown' && $sent === 0,
    'Restart holds the uncertain attempt and reuses the saved slot');
try {
    $notices->callback($actor, $slot, $attempt, 'delivered', 'invalid', $later);
    throw new LogicException('Unsigned receipt accepted');
} catch (RuntimeException $error) {
    verifyDelivery($history() === ['queued','sending','unknown'], 'Unsigned receipt denied');
}
$callback = static function (string $state) use ($notices, $actor, $slot, $attempt, $secret, $later) {
    $signature = hash_hmac('sha256', "$slot|$attempt|$state", $secret);
    return $notices->callback($actor, $slot, $attempt, $state, $signature, $later);
};
$callback('delivered');
$callback('delivered');
$callback('read');
verifyDelivery($history() === ['queued','sending','unknown','delivered','read'] && $sent === 0,
    'T12 duplicate signed receipt applies once, read remains distinct');
$tomorrow = $clock->modify('+1 day');
$schedule->tick($actor, $tomorrow, $first, '09:00', $notices);
$consent = false;
verifyDelivery($notices->dispatch($actor, $tomorrow->modify('+10 minutes')) === 'cancelled' && $sent === 1,
    'Consent withdrawn before retry cancels the unsent work');
$consent = true;
$next = $tomorrow->modify('+1 day');
$schedule->tick($actor, $next, $first, '09:00', $notices);
$reports->generate($actor, 'daily', $tomorrow->format('Y-m-d'), bin2hex(random_bytes(16)), false);
verifyDelivery($notices->dispatch($actor, $next->modify('+10 minutes')) === 'cancelled' && $sent === 2,
    'A manual replacement makes an older invitation ineligible');
verifyDelivery($baseline === $before(), 'Source rows, financial history and close events remain byte-identical');
echo "Assurance delivery: $checks checks passed.\n";
