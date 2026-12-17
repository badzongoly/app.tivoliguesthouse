<?php
declare(strict_types=1);

use Tivoli\Assurance\Journal;
use Tivoli\Assurance\MerchantService;
use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\FinanceService;

if (PHP_SAPI!=='cli') exit(1);
putenv('TIVOLI_TEST_MODE=1');
require dirname(__DIR__,2).'/bootstrap/security.php';
$access = access_service();
SyntheticGuard::verify($access);
$repo = $access->repo;
$owner = (int)$repo->run("SELECT id FROM users WHERE email='admin@example.invalid'")->fetchColumn();
if (!$owner) throw new RuntimeException('Missing synthetic finance owner.');
putenv('TIVOLI_FINANCE_OWNER_USER_ID='.$owner);
$service = new MerchantService($access);
$journal = new Journal($access);
$checks = 0;
function checkMerchant(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    echo 'PASS '.$test."\n";
    ++$checks;
}
function deniedMerchant(callable $fn, string $class, string $test): void
{
    try { $fn(); } catch (Throwable $e) { checkMerchant($e instanceof $class,$test); return; }
    throw new RuntimeException('Missing refusal for '.$test);
}

// Pick an unused source day so repeated test runs never need resets or amendments.
$day = '2085-07-01';
$dates = array_column($journal->events('merchant_statement'),'data');
$finance = new FinanceService($access);
while ($repo->run("SELECT 1 FROM finance_events WHERE effective_date=? LIMIT 1",[$day])->fetchColumn()
    || $repo->run('SELECT 1 FROM payments WHERE DATE(created_at)=? LIMIT 1',[$day])->fetchColumn()
    || $finance->periodLocked($day) || $finance->dayClosed($day)
    || array_filter($dates,static fn($e)=>str_contains($e['statement'],'|'.$day.'|'))) {
    $day = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
}
$tag = strtoupper(bin2hex(random_bytes(6)));
$at = new FinanceService($access,$day.' 12:00:00');
$ids = [];
foreach (['A'=>'500.00','B'=>'75.00','C'=>'200.00','D'=>'25.00','E'=>'100.00'] as $label=>$amount) {
    $ids[$label] = $at->execute($owner,'income_record',[
        'payer'=>'Synthetic payer','activity'=>'Synthetic T11 activity','treatment'=>'earned','provided'=>'1',
        'method'=>'momo','amount'=>$amount,'reference'=>$tag.'-'.$label,
    ],bin2hex(random_bytes(16)))['id'];
}
$raw = "TIVOLI-SYNTH-1|SYNTH-MOMO|GHS|$day|COMPLETE|7|87200|0|2000|85200\n";
foreach ([
    ['A','CREDIT',50000],['A','REVERSAL',2000],['B','CREDIT',4500],['B','CREDIT',3000],
    ['C','CREDIT',18000],['E','CREDIT',10000],['F','CREDIT',1700],
] as $i=>[$ref,$kind,$n]) {
    $raw .= "SYN-$tag-$i|".$day."T12:01:0".$i."Z|$kind|$tag-$ref|$n|0\n";
}
$protected = static function () use ($repo): array {
    $hashes = [];
    foreach (['payments'=>'id','bookings'=>'id','stay_receipts'=>'payment_id','stay_refunds'=>'id',
        'stay_departures'=>'booking_id','booking_extras'=>'id','expenses'=>'id','stock_movements'=>'id',
        'finance_schema'=>'id','finance_events'=>'id','finance_claims'=>'scope,identity_hash',
        'finance_operations'=>'actor_id,operation_key'] as $table=>$order) {
        $hash = hash_init('sha256');
        $rows = $repo->run("SELECT * FROM $table ORDER BY $order");
        while ($row = $rows->fetch()) hash_update($hash,serialize($row));
        $hashes[$table] = hash_final($hash);
    }
    return $hashes;
};
$before = $protected();
$count = count($journal->events('merchant_statement'));
putenv('TIVOLI_ASSURANCE_MERCHANT_INTAKE');
deniedMerchant(fn()=>$service->import($owner,$raw),PermissionDenied::class,'Intake disabled without explicit CLI opt-in');
putenv('TIVOLI_ASSURANCE_MERCHANT_INTAKE=synthetic');
deniedMerchant(fn()=>$service->import($owner+10000000,$raw),PermissionDenied::class,'Unassigned actor refused');

// Start two isolated CLI workers before releasing identical statements through stdin.
$workers = [];
foreach ([1,2] as $i) {
    $process = proc_open([PHP_BINARY,dirname(__DIR__,2).'/scripts/assurance-merchant.php','--test','--import-synthetic'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,getenv(),['create_no_window'=>true]);
    if (!$process) throw new RuntimeException('Unable to start synthetic intake worker.');
    $workers[] = [$process,$pipes];
}
foreach ($workers as [$process,$pipes]) { fwrite($pipes[0],$raw); fclose($pipes[0]); }
$results = [];
foreach ($workers as [$process,$pipes]) {
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process)!==0 || $error!=='') throw new RuntimeException('Synthetic intake worker refused test input.');
    $results[] = json_decode($output,true,32,JSON_THROW_ON_ERROR);
}
checkMerchant($results[0]['id']===$results[1]['id'] && $results[0]['replayed']!==$results[1]['replayed'],
    'T11 competing workers retain one original');
$replay = $service->import($owner,$raw);
checkMerchant($replay['replayed'] && $replay['id']===$results[0]['id'],'Restart resolves to original event');
deniedMerchant(fn()=>$service->import($owner,str_replace('-F|','-G|',$raw)),UnexpectedValueException::class,
    'Reject different evidence for retained period');
$events = $journal->events('merchant_statement');
checkMerchant(count($events)===$count+1 && end($events)['data']['statement']===$raw,'Original bytes retained once');
$sealed = $repo->run('SELECT details FROM security_audit WHERE id=?',[$replay['id']])->fetchColumn();
checkMerchant(!str_contains($sealed,$tag) && !str_contains($sealed,'SYNTH-MOMO'),'Audit view conceals reference and account');

$repo->db->exec('SET TRANSACTION READ ONLY');
$repo->db->beginTransaction();
try {
    deniedMerchant(fn()=>$service->report($owner+10000000,$day,$day),PermissionDenied::class,'Report refuses non-owner');
    $result = $service->report($owner,$day,$day);
} finally {
    $repo->db->rollBack();
}
checkMerchant($result['status']==='synthetic' && $result['days_covered']===1,'Only synthetic coverage');
checkMerchant(!str_contains(json_encode($result,JSON_THROW_ON_ERROR),$tag),'No raw merchant identifiers in owner projection');
$totals = $result['totals'];
checkMerchant($totals['pos_minor']===90000 && $totals['credited_minor']===87200 && $totals['fees_minor']===0
    && $totals['reversed_minor']===2000 && $totals['net_minor']===85200,'T11 independently calculated gross and net totals');
$groups = array_column($result['findings'],null,'status');
checkMerchant($totals['exceptions']===5 && $totals['proposed']===1 && $groups['reversal']['net_minor']===48000
    && $groups['pos_only']['source_ids']===['income:'.$ids['D']] && $groups['merchant_only']['net_minor']===1700
    && $groups['partial_credit']['credited_minor']===18000 && count($groups['ambiguous_reference']['evidence_ids'])===2,
    'Missing, repeated, reversed, partial and unpaired credits separated');
checkMerchant($result['proposals'][0]['source_ids']===['income:'.$ids['E']]
    && $result['proposals'][0]['evidence_ids']===[hash('sha256',$raw).':6'],'Proposal binds to one original source and evidence row');
checkMerchant($before===$protected(),'T11 protected fields, IDs, financial operations, claims and closed snapshots unchanged');
echo "PASS $checks integration merchant checks\n";
