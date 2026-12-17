<?php
declare(strict_types=1);

use Tivoli\Assurance\Schedule;
use Tivoli\Assurance\Notice;

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2).'/bootstrap/security.php';

$checks = 0;
function verifySchedule(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
    echo "PASS $label\n";
}

$now = new DateTimeImmutable('2026-12-14T10:00:00+01:00');
$due = static fn($now, $first, $last = null) => Schedule::due($now, $first, '09:00', $last);
try {
    $due($now,'2000-01-03');
    throw new RuntimeException('Unsupported start accepted');
} catch (InvalidArgumentException) {
    verifySchedule(true,'Activation before the first supported whole week fails early');
}
verifySchedule($due($now,'2000-01-04')['days']['2000-01-10']['weekly']['end']==='2000-01-09',
    'First Monday run has a supported week');
verifySchedule($due($now->modify('-1 second'), '2026-12-14')['days'] === [], 'Clock uses Ghana time before first run');
$slots = $due($now, '2026-12-14')['days'];
verifySchedule(array_keys($slots) === ['2026-12-14'] && $slots['2026-12-14']['daily']['end'] === '2026-12-13'
    && $slots['2026-12-14']['weekly']['end'] === '2026-12-13', 'Monday covers Sunday and the completed week');
$daily = $slots['2026-12-14']['daily']['key'];
$weekly = $slots['2026-12-14']['weekly']['key'];
verifySchedule($weekly !== $daily && preg_match('/^[a-f0-9]{32}$/D', $weekly) === 1,
    'Daily and weekly runs have distinct operation keys');
$recovery = $due($now->modify('+1 day'), '2026-12-12', '2026-12-12')['days'];
verifySchedule(array_keys($recovery) === ['2026-12-13','2026-12-14','2026-12-15']
    && $recovery['2026-12-14'] === $slots['2026-12-14']
    && array_keys($recovery['2026-12-13']) === ['daily'], 'Missed Monday replays stable keys, Sunday has no weekly job');
verifySchedule($due($now, '2026-12-12', '2026-12-14')['days'] === [], 'Restart does not repeat completed slots');
$backlog = $due($now, '2026-11-29');
verifySchedule($backlog['more'] && count($backlog['days']) === 14
    && array_keys($due($now, '2026-11-29', array_key_last($backlog['days']))['days']) === ['2026-12-13','2026-12-14'],
    'Bounded recovery continues at the first missed slot');
foreach ([['2026-02-29','09:00'], ['2026-12-14','24:00'], ['14 December','12:00']] as [$start, $time]) {
    try { Schedule::due($now, $start, $time); throw new LogicException('Expected invalid schedule'); }
    catch (InvalidArgumentException $e) { verifySchedule(true, 'Invalid schedule rejected'); }
}

$pending = Notice::queued('2026-12-14', $now);
verifySchedule($pending['state'] === 'queued', 'Queued is distinct from sent');
$attempt = Notice::claim($pending, $now, true);
verifySchedule($attempt['state'] === 'sending' && $attempt['attempts'] === 1 && Notice::claim($attempt, $now, true) === null,
    'A second worker cannot take a recorded send intent');
verifySchedule(Notice::claim($pending, $now, false)['state'] === 'cancelled'
    && Notice::claim($pending, $now->modify('+1 day'), true)['state'] === 'cancelled', 'Revoked or stale work never sends');
$timeout = Notice::outcome($attempt, 'unknown', $attempt['attempt'], $now);
verifySchedule($timeout['state'] === 'unknown' && Notice::claim($timeout, $now->modify('+2 hours'), true) === null,
    'Timeout survives restart without another attempt');
$abandoned = Notice::claim($attempt, $now->modify('+5 minutes'), true);
verifySchedule($abandoned['state'] === 'unknown', 'An abandoned send intent is held');
$secret = random_bytes(32);
$token = $attempt['attempt'];
$sig = hash_hmac('sha256', '2026-12-14|'.$token.'|delivered', $secret);
verifySchedule(Notice::validReceipt('2026-12-14', $token, 'delivered', $sig, $secret), 'Signed synthetic receipt accepted');
verifySchedule(!Notice::validReceipt('2026-12-14', $token, 'delivered', 'forged', $secret)
    && !Notice::validReceipt('2026-12-14', $token, 'failed', $sig, $secret), 'Forged and altered statuses rejected');
verifySchedule(!Notice::validReceipt('2026-12-13', $token, 'delivered', $sig, $secret)
    && !Notice::validReceipt('2026-12-14', bin2hex(random_bytes(16)), 'delivered', $sig, $secret),
    'Receipt is bound to the exact day and attempt');
$delivered = Notice::outcome($timeout, 'delivered', $attempt['attempt'], $now);
verifySchedule($delivered['state'] === 'delivered' && Notice::outcome($delivered, 'delivered', $attempt['attempt'], $now) === null,
    'Delayed confirmed callback applies once');
verifySchedule(Notice::outcome($delivered, 'failed', $attempt['attempt'], $now) === null
    && Notice::outcome($delivered, 'read', $attempt['attempt'], $now)['state'] === 'read',
    'Late failure cannot downgrade delivery and read is separate');
$accepted = Notice::outcome($attempt, 'accepted', $attempt['attempt'], $now);
verifySchedule($accepted['state'] === 'accepted' && Notice::claim($accepted, $now->modify('+2 hours'), true) === null,
    'Acceptance proves neither delivery nor eligibility to retry');
$failed = Notice::outcome($attempt, 'failed', $attempt['attempt'], $now);
verifySchedule(Notice::claim($failed, $now->modify('+599 seconds'), true) === null, 'Definite failures wait ten minutes');
$retry = Notice::claim($failed, $now->modify('+10 minutes'), true);
verifySchedule($retry['attempts'] === 2 && $retry['attempt'] !== $attempt['attempt']
    && Notice::outcome($retry, 'failed', $attempt['attempt'], $now) === null, 'Old receipt cannot fail a newer retry');
$failedAgain = Notice::outcome($retry, 'failed', $retry['attempt'], $now->modify('+10 minutes'));
$final = Notice::claim($failedAgain, $now->modify('+20 minutes'), true);
$finalFailed = Notice::outcome($final, 'failed', $final['attempt'], $now->modify('+20 minutes'));
verifySchedule($finalFailed['attempts'] === 3 && Notice::claim($finalFailed, $now->modify('+30 minutes'), true) === null,
    'Definite failure attempts stop at three');
verifySchedule(Notice::message() === 'Sign in to Tivoli to review your report.', 'Invitation has no dynamic content');
echo "Assurance schedule: $checks checks passed.\n";
