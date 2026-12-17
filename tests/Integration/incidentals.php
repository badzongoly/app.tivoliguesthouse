<?php
declare(strict_types=1);
use Tivoli\Service\StayService;

if (PHP_SAPI !== 'cli') exit(1);
putenv('TIVOLI_TEST_MODE=1');
$root = dirname(__DIR__, 2);
require $root.'/bootstrap/stays.php';
$a = access_service();
$r = $a->repo;
\Tivoli\Assurance\SyntheticGuard::verify($a);
function checkInc(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    echo "PASS $test\n";
}
function deniedInc(callable $fn, string $fragment): void {
    try { $fn(); } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), $fragment)) throw $error;
        checkInc(true, 'Rejected as expected: '.$fragment);
        return;
    }
    throw new RuntimeException('Expected rejection for '.$fragment);
}
function incKey(): string { return bin2hex(random_bytes(16)); }
function incRoom(): int {
    global $r;
    $r->run("INSERT INTO rooms(name,type,rate,status) VALUES(?,'Standard','200.00','vacant')",['T01 '.bin2hex(random_bytes(6))]);
    $room = (int)$r->db->lastInsertId();
    $r->run("INSERT INTO stay_room_settings(room_id,short_rate,short_enabled,ready_state) VALUES(?,'40.00',1,'ready')",[$room]);
    return $room;
}
$owner = (int)$r->run("SELECT id FROM users WHERE email='admin@example.invalid'")->fetchColumn();
if (!$owner) throw new RuntimeException('Synthetic administrator required.');
putenv('TIVOLI_FINANCE_OWNER_USER_ID='.$owner);
$at = '2036-04-06 09:00:00';
$s = new StayService($a,$at);
$mode = $argv[1] ?? '';
if ($mode === '--race-worker') {
    [$actor,$action,$payload] = json_decode(fgets(STDIN),true,512,JSON_THROW_ON_ERROR);
    if (!in_array($action, ['checkout','review_incidental'],true)) throw new RuntimeException('Unexpected race action.');
    echo "ready\n";
    fflush(STDOUT);
    if (trim(fgets(STDIN)) !== 'go') exit(2);
    try {
        $s->execute($actor,$action,$payload,incKey());
        echo 'success';
    } catch (RuntimeException $error) {
        $expected = $action==='checkout' ? 'balance changed' : 'after checkout';
        if (!str_contains($error->getMessage(), $expected)) throw $error;
        echo 'stale';
    }
    exit;
}
$email = 'incidentals-'.bin2hex(random_bytes(6)).'@example.invalid';
$password = getenv('TIVOLI_T01_FIXTURE_PASS') ?: incKey();
$r->run("INSERT INTO users(name,email,password_hash,role) VALUES('Synthetic T01 cashier',?,?,'clerk')",[$email,password_hash($password,PASSWORD_BCRYPT)]);
$clerk = (int)$r->db->lastInsertId();
$r->run('INSERT INTO security_accounts(user_id) VALUES(?)',[$clerk]);
$r->run("INSERT INTO security_user_roles(user_id,role_id) SELECT ?,id FROM security_roles WHERE name='clerk'",[$clerk]);
if ($mode === '--http') {
    echo json_encode(['room'=>incRoom(),'email'=>$email],JSON_THROW_ON_ERROR);
    exit;
}
function incStay(): array {
    global $s, $r, $clerk;
    $room = incRoom();
    $booking = $s->execute($clerk,'checkin',[
        'room_id'=>(string)$room,'guest_name'=>'Synthetic T01','phone'=>'0000','gender'=>'Female','nationality'=>'Ghana',
        'stay_type'=>'overnight','payment_type'=>'cash','amount'=>'200.00','expected_rate'=>'200.00',
        'identity_verified'=>'1','room_checked'=>'1','payment_attested'=>'1',
    ],incKey())['booking_id'];
    $s->execute($clerk,'incidental',['booking_id'=>(string)$booking,'amount'=>'30.00','description'=>'Laundry','reason'=>'Synthetic evidence'],incKey());
    $id = (int)$r->run('SELECT id FROM stay_incidentals WHERE booking_id=?',[$booking])->fetchColumn();
    $view = $s->snapshot($clerk,$booking);
    checkInc($view['bill']['room'] === 20000 && $view['bill']['paid'] === 20000
        && $view['bill']['balance'] === 0 && $view['bill']['incidental'] === 0
        && $view['incidentals'][0]['status'] === 'pending' && (int)$view['incidentals'][0]['amount_minor']===3000,
        'Paid GHS 200 room, pending GHS 30 item excluded and visible');
    return [$booking,$room,$id];
}
function incCheckout(int $booking): array {
    return ['booking_id'=>(string)$booking,'expected_balance'=>'0','extras_checked'=>'1','keys_returned'=>'1'];
}
function incDecision(int $booking,int $id,string $decision): array {
    return ['booking_id'=>(string)$booking,'incidental_id'=>(string)$id,'decision'=>$decision,'reason'=>'Synthetic evidence reviewed'];
}
[$booking,$room,$id] = incStay();
$checkout = incCheckout($booking);
if ($mode === '--baseline') {
    $s->execute($clerk,'checkout',$checkout,incKey());
    deniedInc(fn()=>$s->execute($owner,'review_incidental',incDecision($booking,$id,'approved'),incKey()),'after checkout');
    $view = $s->snapshot($owner,$booking);
    checkInc($view['bill']['checkout_balance']===0 && $view['incidentals'][0]['status']==='pending','Reproduced stranded pending item');
    exit;
}
deniedInc(fn()=>$s->execute($clerk,'checkout',$checkout,incKey()),'pending incidental');
function incException(int $booking): array {
    global $s, $clerk;
    return incCheckout($booking)+['incidental_ack'=>'1','incidental_reason'=>'Awaiting the second reviewer',
        'incidental_token'=>StayService::incidentalToken($s->snapshot($clerk,$booking)['incidentals'])];
}
function incRows(int $booking): array {
    global $r;
    return [
        $r->run('SELECT * FROM bookings WHERE id=?',[$booking])->fetch(),
        $r->run('SELECT * FROM stay_departures WHERE booking_id=?',[$booking])->fetchAll(),
        $r->run('SELECT * FROM stay_incidentals WHERE booking_id=? ORDER BY id',[$booking])->fetchAll(),
        $r->run('SELECT * FROM payments WHERE booking_id=? ORDER BY id',[$booking])->fetchAll(),
        $r->run('SELECT * FROM finance_events ORDER BY id')->fetchAll(),
    ];
}
function incFinal(int $booking,int $room,int $balance,int $charge): void {
    global $r;
    $departures = $r->run('SELECT * FROM stay_departures WHERE booking_id=?',[$booking])->fetchAll();
    $state = $r->run('SELECT r.status,s.ready_state FROM rooms r JOIN stay_room_settings s ON s.room_id=r.id WHERE r.id=?',[$room])->fetch();
    checkInc(count($departures)===1 && (int)$departures[0]['balance_minor']===$balance
        && (int)$departures[0]['incidental_minor']===$charge && (int)$departures[0]['room_minor']===20000
        && (int)$departures[0]['paid_minor']===20000 && $state['status']==='dirty' && $state['ready_state']==='cleaning',
        'One exact final snapshot and dirty room awaiting cleaning');
}
function isReviewedInc(int $id): bool {
    global $r;
    return (bool)$r->run("SELECT ".StayService::incidentalReviewedSql()." FROM stay_incidentals q WHERE q.id=?",[$id])->fetchColumn();
}
$documented = incException($booking);
deniedInc(fn()=>$s->execute($clerk,'checkout',['incidental_ack'=>'0']+$documented,incKey()),'Document the pending');
$before = incRows($booking);
$key = incKey();
$r->run("CREATE TRIGGER t01_incidental_audit_fault BEFORE INSERT ON security_audit FOR EACH ROW
    BEGIN IF NEW.action='stay.checkout' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='T01 checkout audit fault'; END IF; END");
try {
    deniedInc(fn()=>$s->execute($clerk,'checkout',$documented,$key),'T01 checkout audit fault');
} finally {
    $r->run('DROP TRIGGER t01_incidental_audit_fault');
}
checkInc($before===incRows($booking) && $r->run('SELECT status FROM rooms WHERE id=?',[$room])->fetchColumn()==='occupied',
    'Required audit failure preserves stay, receipt, journal and room state');
$s->execute($clerk,'checkout',$documented,$key);
$s->execute($clerk,'checkout',$documented,$key);
incFinal($booking,$room,0,0);
deniedInc(fn()=>$s->execute($owner,'review_incidental',incDecision($booking,$id,'approved'),incKey()),'after checkout');
$history = $s->snapshot($owner,$booking)['incidental_review'];
checkInc($history['checkout_items']===[$id] && $history['checkout_reason']===$documented['incidental_reason']
    && !$history['history'] && !isReviewedInc($id),'Exact undecided item and reason reach owner review');
deniedInc(fn()=>$s->pendingDepartureIncidentals($clerk),'designated finance owner');
checkInc(in_array($id,array_map('intval',array_column($s->pendingDepartureIncidentals($owner),'id')),true),'Owner can find closed-stay incidentals without the agent');
$follow = ['booking_id'=>(string)$booking,'incidental_id'=>(string)$id,'reason'=>'Awaiting original evidence',
    'previous_review'=>'0','disposition'=>'follow_up','incidental_token'=>$documented['incidental_token']];
$before = incRows($booking);
deniedInc(fn()=>$s->execute($clerk,'incidental_followup',$follow,incKey()),'designated finance owner');
$key = incKey();
$s->execute($owner,'incidental_followup',$follow,$key);
$s->execute($owner,'incidental_followup',$follow,$key);
$notes = $s->snapshot($owner,$booking)['incidental_review']['history'][$id];
checkInc(count($notes)===1 && !isReviewedInc($id),'Interim evidence does not clear follow-up');
deniedInc(fn()=>$s->execute($owner,'incidental_followup',$follow,incKey()),'follow-up changed');
$s->execute($owner,'incidental_followup',['previous_review'=>(string)$notes[0]['id'],'disposition'=>'reviewed',
    'reason'=>'Evidence checked and review finished']+$follow,incKey());
checkInc(isReviewedInc($id) && $before===incRows($booking),'Completed owner review leaves all original rows, receipts and financial events unchanged');
checkInc(!in_array($id,array_map('intval',array_column($s->pendingDepartureIncidentals($owner),'id')),true),'Only the finished follow-up leaves the outstanding review list');

[$booking,$room,$id] = incStay();
$stale = incException($booking);
$s->execute($owner,'review_incidental',incDecision($booking,$id,'rejected'),incKey());
deniedInc(fn()=>$s->execute($clerk,'checkout',$stale,incKey()),'pending incidentals changed');
$s->execute($clerk,'checkout',incCheckout($booking),incKey());
incFinal($booking,$room,0,0);
[$booking,$room,$id] = incStay();
$s->execute($owner,'review_incidental',incDecision($booking,$id,'approved'),incKey());
$debt = ['expected_balance'=>'3000']+incCheckout($booking);
checkInc($s->snapshot($owner,$booking)['bill']['balance']===3000,'Approved GHS 30 exactly due');
deniedInc(fn()=>$s->execute($clerk,'checkout',$debt,incKey()),'Clear all outstanding');
$s->execute($owner,'allow_checkout',['booking_id'=>(string)$booking,'expected_balance'=>'3000','reason'=>'Synthetic confirmed debt'],incKey());
$s->execute($clerk,'checkout',$debt,incKey());
incFinal($booking,$room,3000,3000);

[$booking,$room,$id] = incStay();
$late = new StayService($a,'2036-04-06 11:00:00');
$actual = '2036-04-06 10:00:00';
$late->execute($clerk,'report_departure',['booking_id'=>(string)$booking,'actual_departed_at'=>$actual,'discovered_at'=>'2036-04-06 10:30:00',
    'reason'=>'Synthetic departure before approval','vacant'=>'1','secured'=>'1'],incKey());
$preview = $late->departurePreview($owner,$booking,$actual);
$confirm = ['booking_id'=>(string)$booking,'actual_departed_at'=>$actual,'decision'=>'confirm','review_token'=>$preview['token'],
    'owner_id'=>(string)$owner,'due'=>'2036-04-07','reason'=>'Reviewed incident'];
deniedInc(fn()=>$late->execute($owner,'review_departure',$confirm,incKey()),'Review pending incidentals');
$late->execute($owner,'review_incidental',incDecision($booking,$id,'approved'),incKey());
$confirm['review_token'] = $late->departurePreview($owner,$booking,$actual)['token'];
$late->execute($owner,'review_departure',$confirm,incKey());
incFinal($booking,$room,3000,3000);

[$booking,$room,$id] = incStay();
$jobs = [[$clerk,'checkout',incException($booking)],[$owner,'review_incidental',incDecision($booking,$id,'approved')]];
$workers = [];
foreach ($jobs as $job) {
    $process = proc_open([PHP_BINARY,__FILE__,'--race-worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch guarded race worker.');
    fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR)."\n");
    if (trim(fgets($pipes[1]))!=='ready') throw new RuntimeException('Race worker failed its guard.');
    $workers[] = [$process,$pipes];
}
foreach ($workers as [$process,$pipes]) { fwrite($pipes[0],"go\n");fclose($pipes[0]); }
$outcomes = [];
foreach ($workers as [$process,$pipes]) {
    $outcomes[] = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    if (proc_close($process)!==0 || $error!=='') throw new RuntimeException('Race worker failed.');
}
checkInc($outcomes===['success','stale'] || $outcomes===['stale','success'],'Exactly one of approval or checkout wins');
if ($outcomes[0]==='success') {
    checkInc(!isReviewedInc($id) && $s->snapshot($owner,$booking)['incidentals'][0]['status']==='pending','Race leaves pending exception for owner');
    incFinal($booking,$room,0,0);
} else {
    checkInc($s->snapshot($owner,$booking)['bill']['balance']===3000 && !incRows($booking)[1]
        && $r->run('SELECT status FROM rooms WHERE id=?',[$room])->fetchColumn()==='occupied','Race retains GHS 30 due without releasing room');
}
