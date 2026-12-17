<?php
declare(strict_types=1);

use Tivoli\Assurance\NoticeConsent;
use Tivoli\Assurance\Notice;

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__,2).'/bootstrap/security.php';

$checks = 0;
function consentCheck(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    ++$checks;
}

$token = hash('sha256','synthetic contact token');
$approved = ['approved'=>true,'owner_id'=>87,'channel'=>'email','version'=>5,'contact_token'=>$token,'opted_out'=>false];
$prefs = ['email'=>true,'email_verified'=>true,'email_address'=>'owner@example.invalid','version'=>5,
    'whatsapp'=>true,'whatsapp_verified'=>true,'phone'=>'+12025550123','consent'=>true];
$check = static fn(array $override=[], array $preference=[], string $channel='email', bool $active=true) =>
    NoticeConsent::binding(87, $active, $channel, $override + $approved, $preference + $prefs, $token);
$original = $check();
consentCheck(is_string($original) && preg_match('/^[a-f0-9]{64}$/D', $original) === 1,
    'The approved email contact yields an opaque binding');
consentCheck($check([],[], 'email', false) === null, 'Inactive owner blocked');
foreach ([
    ['approved'=>false],['approved'=>'1'],['owner_id'=>88],['channel'=>'whatsapp'],['version'=>4],
    ['contact_token'=>hash('sha256','changed')],['opted_out'=>true],['opted_out'=>null],
] as $changed) consentCheck($check($changed) === null, 'Wrong owner, stale or absent approval blocked');
foreach ([['version'=>6],['email'=>false],['email_verified'=>false],['email_address'=>'not-an-address']] as $changed) {
    consentCheck($check([], $changed) === null, 'Unverified, changed or opted-out email blocked');
}
consentCheck($check(['channel'=>'chat'], [], 'chat') === null, 'Staff Chat excluded');
$wa = ['channel'=>'whatsapp'];
consentCheck($check($wa, [], 'whatsapp') !== null, 'Verified WhatsApp opt-in allowed');
foreach ([['whatsapp'=>false],['consent'=>false],['whatsapp_verified'=>false],['phone'=>'']] as $changed) {
    consentCheck($check($wa, $changed, 'whatsapp') === null, 'WhatsApp needs current verification and explicit consent');
}
$now = new DateTimeImmutable('2026-12-14T09:00:00Z');
$pending = Notice::queued('2026-12-14', $now);
foreach ([$check(['version'=>6], ['version'=>6]), $check($wa, [], 'whatsapp')] as $newBinding) {
    consentCheck($newBinding !== null && Notice::claim($pending, $now, hash_equals($original,$newBinding))['state'] === 'cancelled',
        'A new approval cannot redirect a previously queued invitation');
}
echo "PASS $checks offline owner invitation policy checks\n";
