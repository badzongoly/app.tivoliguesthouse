<?php
declare(strict_types=1);

use Tivoli\Assurance\Journal;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\ReportSnapshot;
use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;

if (PHP_SAPI!=='cli' || getenv('TIVOLI_TEST_MODE')!=='1') exit(2);
require dirname(__DIR__,2).'/bootstrap/stays.php';
$access = access_service();
SyntheticGuard::verify($access);
if ((access_config()['assurance_model']['mode'] ?? 'off')!=='off') {
    throw new RuntimeException('Run this report test with model calls disabled.');
}
$repo = $access->repo;
$owner = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
$reports = new ReportService($access);
$reports->permit($owner);
$journal = new Journal($access);
$checks = 0;
function verifyAssurance(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    ++$checks;
    echo 'PASS '.$test."\n";
}
function rejectAssurance(callable $fn, string $class, string $test): void
{
    try { $fn(); } catch (Throwable $e) { verifyAssurance($e instanceof $class, $test); return; }
    throw new RuntimeException('Expected refusal for '.$test);
}

// No seeding. Include every original field and link, plus all financial decisions and snapshots.
// The append-only report and read-audit metadata are deliberately outside these tables.
$protected = static function () use ($repo): array {
    $out = [];
    foreach ([
        'rooms'=>'id', 'bookings'=>'id', 'payments'=>'id', 'booking_extras'=>'id',
        'expenses'=>'id', 'extras'=>'id', 'stock_movements'=>'id', 'stay_receipts'=>'payment_id',
        'stay_departures'=>'booking_id', 'stay_incidentals'=>'id', 'stay_checkout_approvals'=>'id',
        'stay_refunds'=>'id', 'stay_operations'=>'actor_id,operation_key', 'finance_schema'=>'id',
        'finance_events'=>'id', 'finance_operations'=>'actor_id,operation_key', 'finance_claims'=>'scope,identity_hash',
        'security_accounts'=>'user_id', 'security_user_roles'=>'user_id,role_id',
        'security_role_privileges'=>'role_id,privilege_id',
    ] as $table=>$order) {
        $hash = hash_init('sha256');
        $rows = $repo->run("SELECT * FROM $table ORDER BY $order");
        $count = 0;
        while ($row = $rows->fetch()) { hash_update($hash,serialize($row)); ++$count; }
        $out[$table] = [$count,hash_final($hash)];
    }
    return $out;
};
$before = $protected();
$clerk = (int)$repo->run("SELECT a.user_id FROM security_accounts a
    JOIN security_user_roles ur ON ur.user_id=a.user_id AND ur.active=1
    JOIN security_roles r ON r.id=ur.role_id AND r.name='clerk'
    WHERE a.active=1 AND a.user_id<>? AND NOT EXISTS (
        SELECT 1 FROM security_user_roles au JOIN security_roles ar ON ar.id=au.role_id
        WHERE ar.name='admin' AND au.active=1 AND au.user_id=a.user_id)
    ORDER BY a.user_id LIMIT 1",[$owner])->fetchColumn();
if (!$clerk) throw new RuntimeException('An existing active synthetic clerk is required.');
$tz = new DateTimeZone('Africa/Accra');
$today = new DateTimeImmutable('today',$tz);
$lastSunday = $today->modify('monday this week')->modify('-1 day');
$recent = $repo->run("SELECT MAX(DATE(created_at)) FROM payments
    WHERE created_at>=? AND created_at<?",['2000-01-01 00:00:00',$lastSunday->modify('+1 day')->format('Y-m-d H:i:s')])->fetchColumn();
$day = $recent ? new DateTimeImmutable($recent,$tz) : $lastSunday;
$sunday = $day->modify('+'.(7-(int)$day->format('N')).' days');
$end = $sunday->format('Y-m-d');
$nextMonday = $sunday->modify('+1 day')->setTime(8,0);
$start = $sunday->modify('-6 days')->format('Y-m-d');
verifyAssurance(ReportService::period('weekly','',$nextMonday)===['kind'=>'weekly','start'=>$start,'end'=>$end],
    'Monday selects the prior Monday through Sunday');
verifyAssurance(ReportService::period('daily','',$nextMonday)===['kind'=>'daily','start'=>$end,'end'=>$end],
    'Monday daily briefing selects Sunday');
rejectAssurance(fn()=>$reports->view($owner,'daily',$today->format('Y-m-d')),InvalidArgumentException::class,'Unfinished day refused');
rejectAssurance(fn()=>$reports->view($owner,'weekly',$start),InvalidArgumentException::class,'Week ending on Monday refused');

$windows = [];
for ($i=6; $i>=0; --$i) $windows[] = ['daily',$sunday->modify("-$i days")->format('Y-m-d')];
$windows[] = ['weekly',$end];
$dailyGross = 0;
$dailyDelta = 0;
foreach ($windows as [$kind,$through]) {
    $from = $kind==='daily' ? $through : $start;
    $until = (new DateTimeImmutable($through,$tz))->modify('+1 day')->format('Y-m-d H:i:s');
    // Independent source checks before generating or opening the report.
    $payments = $repo->run('SELECT id,CAST(amount*100 AS SIGNED) amount_minor
        FROM payments WHERE created_at>=? AND created_at<? ORDER BY id',[$from.' 00:00:00',$until])->fetchAll();
    $activities = $repo->run("SELECT id,amount_minor FROM finance_events WHERE kind='income_recorded'
        AND effective_date BETWEEN ? AND ? ORDER BY id",[$from,$through])->fetchAll();
    $corrections = $repo->run("SELECT id,amount_minor FROM finance_events WHERE kind='rc_posted'
        AND effective_date BETWEEN ? AND ? ORDER BY id",[$from,$through])->fetchAll();
    $gross = array_sum(array_map('intval',array_column([...$payments,...$activities],'amount_minor')));
    $delta = array_sum(array_map('intval',array_column($corrections,'amount_minor')));
    if ($kind==='daily') {
        $dailyGross += $gross;
        $dailyDelta += $delta;
    } else {
        verifyAssurance($dailyGross===$gross && $dailyDelta===$delta,'Seven independent daily totals match the week');
    }
    $days = [];
    for ($cursor=new DateTimeImmutable($from,$tz); $cursor->format('Y-m-d')<=$through; $cursor=$cursor->modify('+1 day')) {
        $days[] = $cursor->format('Y-m-d');
    }
    $index = $owner.':'.$kind.':'.$through;
    $initial = count($journal->events('report_index',$index));
    $preview = $reports->view($owner,$kind,$through);
    $p = $preview['report'];
    verifyAssurance(!$preview['archived'] && count($preview['history'])===$initial
        && !$journal->latest('report',$p['run_id']) && count($journal->events('view',$p['run_id']))===1,
        "$kind preview audited without saving a run");
    verifyAssurance($p['kind']===$kind && $p['start']===$from && $p['end']===$through
        && array_keys($p['days'])===$days && count(array_column($p['days'],'state'))===count($days),
        "$kind complete date and review-state coverage");
    verifyAssurance($p['metrics']['amounts']['gross']===$gross
        && $p['metrics']['amounts']['receipt_delta']===$delta
        && $p['metrics']['amounts']['receipts']===$gross+$delta,
        "$kind original and adjusted collections reconcile in pesewas");
    foreach (['payments'=>$payments,'activities'=>$activities,'receipt_adjustments'=>$corrections] as $key=>$rows) {
        verifyAssurance($p['metrics']['source_ids'][$key]===array_map('intval',array_column($rows,'id')),
            "$kind $key exact ordered source identities");
    }
    $request = bin2hex(random_bytes(16));
    $saved = $reports->generate($owner,$kind,$through,$request);
    $run = $saved['run_id'];
    verifyAssurance($run!==$p['run_id'] && $saved['summary']===$p['summary'] && $saved['days']===$p['days']
        && $saved['metrics']['source_ids']===$p['metrics']['source_ids'] && $saved['metrics']['amounts']===$p['metrics']['amounts'],
        "$kind preview and saved figures agree");
    verifyAssurance($saved['digest']===ReportSnapshot::digest($saved)
        && !$journal->latest('model_start',$run) && !$saved['explanation']['items'],
        "$kind preserved report digest without AI");
    $again = (new ReportService($access))->generate($owner,$kind,$through,$request);
    verifyAssurance($again['run_id']===$run && $again['digest']===$saved['digest']
        && count($journal->events('report',$run))===1 && count($journal->events('report_index',$index))===$initial+1,
        "$kind duplicate request survives service restart with one saved run");
    $wrongDay = (new DateTimeImmutable($through,$tz))->modify('-7 days')->format('Y-m-d');
    rejectAssurance(fn()=>$reports->generate($owner,$kind,$wrongDay,$request),InvalidArgumentException::class,
        "$kind duplicate key cannot be reused for a different period");
    rejectAssurance(fn()=>$reports->view($owner,$kind,$wrongDay,$run),RuntimeException::class,
        "$kind archive cannot be shown under a different period");
    $archive = $reports->view($owner,$kind,$through,$run);
    verifyAssurance($archive['archived'] && !$archive['superseded'] && $archive['seen']===null
        && $archive['report']['digest']===$saved['digest'] && $archive['history'][0]['run_id']===$run,
        "$kind history read does not acknowledge the report");
    $reports->acknowledge($owner,$kind,$through,$run);
    $reports->acknowledge($owner,$kind,$through,$run);
    verifyAssurance(count($journal->events('seen',$owner.':'.$run))===1
        && $reports->view($owner,$kind,$through,$run)['seen']!==null,
        "$kind acknowledgement is distinct from a financial decision and duplicate safe");
    $new = $reports->generate($owner,$kind,$through,bin2hex(random_bytes(16)));
    $old = $reports->view($owner,$kind,$through,$run);
    verifyAssurance($new['run_id']!==$run && $old['superseded'] && $old['report']['digest']===$saved['digest']
        && $reports->latest($owner,$kind,$through)['run_id']===$new['run_id']
        && count($journal->events('report_index',$index))===$initial+2,
        "$kind regeneration preserves and labels prior evidence");
    rejectAssurance(fn()=>$reports->view($clerk,$kind,$through,$run),PermissionDenied::class,"$kind clerk archive denied");
    rejectAssurance(fn()=>$reports->generate($clerk,$kind,$through,$request),PermissionDenied::class,"$kind clerk replay denied");
    rejectAssurance(fn()=>$reports->acknowledge($clerk,$kind,$through,$run),PermissionDenied::class,"$kind clerk acknowledgement denied");
}

// Remove only this process's owner binding. The same active admin now lacks owner authority.
putenv('TIVOLI_FINANCE_OWNER_USER_ID=0');
try {
    verifyAssurance($repo->isAdmin($owner) && !$reports->allowed($owner),'An administrator role alone cannot read reports');
    rejectAssurance(fn()=>$reports->view($owner,'weekly',$end,$run),PermissionDenied::class,'Withdrawn owner binding refuses saved report');
    rejectAssurance(fn()=>$reports->latest($owner,'weekly',$end),PermissionDenied::class,'Withdrawn owner binding refuses latest lookup');
    rejectAssurance(fn()=>$reports->acknowledge($owner,'weekly',$end,$run),PermissionDenied::class,'Withdrawn owner binding refuses acknowledgement');
} finally {
    putenv('TIVOLI_FINANCE_OWNER_USER_ID='.$owner);
}

// Project one missing effective grant on top of the verified connection. No account or role writes.
$projection = new class($repo->db) extends PDO {
    public function __construct(private readonly PDO $verified) {}
    public function inTransaction(): bool { return $this->verified->inTransaction(); }
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if (str_starts_with($query,'SELECT DISTINCT p.code FROM security_user_roles')) {
            $query .= " AND p.code<>'payments.view'";
        }
        return $this->verified->prepare($query,$options);
    }
};
$restricted = new AccessService(new AccessRepository($projection),bin2hex(random_bytes(16)),'cli',access_config()['audit_key']);
$redacted = new ReportService($restricted);
verifyAssurance($reports->allowed($owner) && !$redacted->allowed($owner),'Projected withdrawal of payments.view invalidates owner access');
rejectAssurance(fn()=>$redacted->view($owner,'weekly',$end,$run),PermissionDenied::class,'Projected missing source grant denies archived run');
verifyAssurance(!$repo->db->inTransaction() && $before===$protected(),'All twenty protected table hashes and counts preserved, including closed snapshots and roles');
echo "PASS $checks owner report integration checks\n";
