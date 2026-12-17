<?php
declare(strict_types=1);

use Tivoli\Assurance\FinanceLedger;
use Tivoli\Assurance\Metrics;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Repository\OwnerGuestBalances;
use Tivoli\Repository\OwnerReports;
use Tivoli\Service\FinancePaymentLog;
use Tivoli\Service\FinanceService;
use Tivoli\Service\StayService;

if (PHP_SAPI!=='cli' || getenv('TIVOLI_TEST_MODE')!=='1') exit(2);
require dirname(__DIR__,2).'/bootstrap/stays.php';
require dirname(__DIR__,2).'/bootstrap/stay-export.php';
$a = access_service();
SyntheticGuard::verify($a);
$r = $a->repo;
$owner = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
(new ReportService($a))->permit($owner);

// The real CSV writer calls exit after streaming the response. Run it in a second guarded CLI.
if (($argv[1]??'')==='--export') {
    $_GET=['start'=>$argv[2],'end'=>$argv[2],'status'=>'checked_out'];
    stay_export_csv($owner);
    exit(3);
}

$tests = [];
function verifyMetric(bool $ok, string $test): void
{
    global $tests;
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    $tests[] = $test;
}

// None of these dates may contain existing receipts, departures, charges or finance postings.
$date = new DateTimeImmutable('2034-01-01',new DateTimeZone('UTC'));
do {
    $day = $date->format('Y-m-d');
    if ($day>'2037-01-01') throw new RuntimeException('No clean synthetic day.');
    $date = $date->modify('+7 days');
    $used = $r->run("SELECT EXISTS(SELECT 1 FROM payments WHERE DATE(created_at)=?)
        OR EXISTS(SELECT 1 FROM bookings WHERE DATE(checkout_at)=?)
        OR EXISTS(SELECT 1 FROM booking_extras WHERE DATE(created_at)=?)
        OR EXISTS(SELECT 1 FROM stay_departures WHERE DATE(departed_at)=?)
        OR EXISTS(SELECT 1 FROM finance_events WHERE effective_date=? OR DATE(created_at)=?)",
        array_fill(0,6,$day))->fetchColumn();
} while ($used);

$tag = bin2hex(random_bytes(5));
$now = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d').' 08:00:00';
$finance = new FinanceService($a,$now);
$stay = new StayService($a,$now);
$room = function(string $type, string $status='vacant') use ($r,$tag) {
    $r->run('INSERT INTO rooms(name,type,rate,status) VALUES(?,?,200,?)',[$tag.'-'.bin2hex(random_bytes(3)),$type,$status]);
    return (int)$r->db->lastInsertId();
};
$create = function(int $roomId, ?string $rate, string $state) use ($r,$day,$tag) {
    $r->run('INSERT INTO bookings(room_id,rate_per_night,guest_name,checkin_at,checkout_at,status) VALUES(?,?,?,?,?,?)',
        [$roomId,$rate,'Private-'.$tag,$day.' 07:00:00',$state==='active'?null:$day.' 10:00:00',$state]);
    return (int)$r->db->lastInsertId();
};
$r->db->beginTransaction();
try {
    $active = $create($room('Standard','occupied'),'200.00','active');
    $r->run("INSERT INTO payments(booking_id,method,amount,note,created_at) VALUES(?,'cash','200.00','Synthetic receipt',?)",[$active,$day.' 08:00:00']);
    $payment = (int)$r->db->lastInsertId();
    $r->run("INSERT INTO stay_receipts(payment_id,actor_id,reference_no,recorded_at) VALUES(?,?,'',?)",[$payment,$owner,$day.' 08:00:00']);
    $before = ['method'=>'cash','amount'=>20000,'reference'=>''];
    $changes = [];
    foreach (['method','reference'] as $type) {
        $after = ['method'=>'momo','amount'=>20000,'reference'=>'Private-'.$tag.'-'.$type];
        $data = ['payment_id'=>$payment,'booking_id'=>$active,'before'=>$before,'after'=>$after,'type'=>$type,
            'cash_delta'=>$type==='method'?-20000:0,'momo_delta'=>$type==='method'?20000:0,
            'delta'=>0,'original_activity_date'=>$day,'posting_date'=>$day,'actual_money_moved'=>0,'keeper_id'=>null];
        $r->run("INSERT INTO finance_events(kind,target_type,target_id,amount_minor,effective_date,actor_id,payload,created_at)
            VALUES('rc_posted','payment',?,0,?,?,?,?)",[(string)$payment,$day,$owner,json_encode($data,JSON_THROW_ON_ERROR),$day.' 09:00:00']);
        $changes[] = (int)$r->db->lastInsertId();
        $before = $after;
    }
    $lineIds = [];
    for ($i=0;$i<501;$i++) {
        $r->run("INSERT INTO booking_extras(booking_id,extra_id,description,qty,unit_price,created_at) VALUES(?,NULL,'Synthetic line',?,'0.10',?)",
            [$active,$i<2?'0.15':'1.00',$day.' 08:15:00']);
        $lineIds[] = (int)$r->db->lastInsertId();
    }
    $missing = $create($room('Standard'),null,'checked_out');
    $unknownRate = $create($room('Standard','occupied'),null,'active');
    $r->run("INSERT INTO payments(booking_id,method,amount,note,created_at) VALUES(?,'card','0.25','Synthetic legacy undated payment',NULL)",[$unknownRate]);
    $undated = (int)$r->db->lastInsertId();
    $departures = [];
    foreach (['Standard'=>90000,'Service'=>99000] as $type=>$minor) {
        $id = $create($room($type),$type==='Service'?'990.00':'900.00','checked_out');
        $departures[$type]=$id;
        $r->run("INSERT INTO stay_departures(booking_id,room_minor,extras_minor,incidental_minor,paid_minor,balance_minor,actor_id,departed_at,note)
            VALUES(?,?,0,0,0,?,?,?,'Synthetic final charge')",[$id,$minor,$minor,$owner,$day.' 10:00:00']);
    }
    $r->db->commit();
} catch (Throwable $e) {
    if ($r->db->inTransaction()) $r->db->rollBack();
    throw $e;
}
$hash = static function () use ($r): string {
    $context = hash_init('sha256');
    foreach (['bookings','payments','stay_receipts','stay_refunds','stay_departures','booking_extras','finance_events',
        'stock_movements','expenses','stay_incidentals'] as $table) {
        $q = $r->run("SELECT * FROM $table ORDER BY 1");
        while ($row=$q->fetch()) hash_update($context,serialize($row));
    }
    return hash_final($context);
};
$baseline = $hash();
$r->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$r->db->exec('START TRANSACTION READ ONLY');
try {
    $summary=$finance->summary($day,$day);
    $ledger = new FinanceLedger($a,$owner);
    verifyMetric($summary===$finance->summary($day,$day,$ledger), 'Every summary field matches the ordinary Finance calculation');
    $cash=$finance->cash();
    $projection=$finance->cash($ledger);
    // The compact reader discards display names and the duplicate JSON string on deposit events.
    $cashEvidence=static function (array $source): array {
        foreach ($source['deposits'] as &$deposit) {
            $deposit=array_intersect_key($deposit,array_flip(['id','kind','target_type','target_id','amount_minor',
                'effective_date','actor_id','created_at','data']));
            ksort($deposit);
        }
        unset($deposit);
        return $source;
    };
    verifyMetric($cashEvidence($cash)===$cashEvidence($projection), 'Cash rows, custody, outstanding deposits and confirmed credits match Finance');
    verifyMetric($finance->openMoMoDiscrepancies($day,$day)===$finance->openMoMoDiscrepancies($day,$day,$ledger),
        'MoMo exceptions match the ordinary finance reader');
    unset($projection,$ledger);
    $activeBills = null;
    $m=(new Metrics($a,$now))->read($owner,$day,$day,$summary,$cash,$activeBills);
    unset($cash);
    $departed=array_column(OwnerGuestBalances::read($r,$finance->events()),'balance','id');
} finally {
    $r->db->rollBack();
}
$amounts=$m['amounts'];
$ids=$m['source_ids'];
$counts=$m['counts'];
verifyMetric($counts['originals']===1 && $counts['collections']===1 && $ids['payments']===[$payment], 'T02 original receipt identity and one collection');
verifyMetric($amounts['gross']===20000 && $amounts['net_momo']===20000 && $amounts['net_cash']===0, 'T02 corrected channel and original gross');
verifyMetric($amounts['receipt_delta']===0 && $counts['legs']===3 && $counts['corrections']===2 && $ids['receipt_adjustments']===$changes, 'T02 reclassification and reference change retained');
verifyMetric($amounts['room']===189000 && $amounts['owner_rooms']===90000 && $amounts['service_rooms']===99000
    && $ids['service']===[$departures['Service']] && $ids['standard']===[$departures['Standard']], 'T08 Service room scope reconciled by booking');
verifyMetric($departed[$departures['Standard']]===90000 && $departed[$departures['Service']]===99000
    && !array_diff($departures,$ids['departed_debt']), 'T08 recovery balances include both frozen booking IDs');
verifyMetric($ids['extras']===$lineIds && $amounts['extras']===4994 && $amounts['extras_grouped']===4993
    && $amounts['rounding_difference']===1, 'T08 501 original lines, two half-pesewa remainders');
verifyMetric(in_array($unknownRate,$ids['unknown_rates'],true) && in_array($missing,$ids['unknown_departures'],true)
    && $m['coverage']['departure_snapshots']==='unknown', 'T08 unknown active rate and missing snapshot');
verifyMetric(in_array($undated,$ids['undated_payments'],true) && $m['coverage']['undated_payments']==='unknown'
    && $amounts['original_card']===0, 'T08 undated receipts retained outside dated totals');
verifyMetric(!str_contains(json_encode($m,JSON_THROW_ON_ERROR),'Private-'.$tag), 'No synthetic guest or raw reference returned');
$filters=static fn(string $view)=>OwnerReports::filters(['view'=>$view,'start'=>$day,'end'=>$day],new DateTimeImmutable($now,new DateTimeZone('UTC')));
$reports=new OwnerReports($r);
$daily=$reports->read($filters('daily'));
verifyMetric((int)$daily['payment']['minor']===20000 && (int)$daily['payment']['count']===4, 'T02 Owner Reports four rows, one collection');
verifyMetric((int)$daily['roomCharges']['minor']===90000 && $summary['room']===189000,'T08 Finance includes Service while Owner Reports excludes it');
$extras=$reports->read($filters('extras'));
verifyMetric((int)$extras['total']===4994 && $extras['page']['count']===501 && count($extras['lines'])===50, 'T08 totals unaffected by display page');
$allSales=[];
for ($page=1;$page<=11;$page++) {
    $slice=$page===1?$extras:$reports->read(array_replace($filters('extras'),['page'=>$page]));
    array_push($allSales,...array_map('intval',array_column($slice['lines'],'id')));
}
verifyMetric($allSales===array_reverse($lineIds), 'T08 all 501 IDs across eleven Owner Reports pages');
$log=FinancePaymentLog::read($a,$owner,['start'=>$day,'end'=>$day]);
verifyMetric((int)$log['totals']['incoming']===20000 && (int)$log['totals']['adjustments']===0 && (int)$log['totals']['count']===4,
    'T02 Payment Log original and signed rows reconcile');
verifyMetric(array_map('intval',array_column($log['rows'],'id'))===[$changes[1],$changes[0],$changes[0],$payment],
    'T02 Payment Log preserves both sides of one correction plus the reference annotation');
$bill=$stay->bill($r->run('SELECT * FROM bookings WHERE id=?',[$active])->fetch(),$now);
verifyMetric($bill['extras']===4993 && $bill['paid']===20000 && $bill['balance']===4993,'T08 live bill uses once-per-booking rounding');
verifyMetric($activeBills[$active]===['balance'=>$bill['balance'],'legacy_unknown'=>$bill['legacy_unknown']]
    && $activeBills[$unknownRate]===['balance'=>null,'legacy_unknown'=>true]
    && !array_intersect_key($activeBills,array_flip($departures))
    && array_keys($m)===['rows','coverage','amounts','counts','source_ids','custody'],
    'Shared balances match live active bills without extra report fields or unknown-rate estimates');
$child=proc_open([PHP_BINARY,__FILE__,'--export',$day],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if (!is_resource($child)) throw new RuntimeException('Unable to launch guarded CSV check.');
fclose($pipes[0]);
$csv=stream_get_contents($pipes[1]);
$err=stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($child)!==0 || $err!=='' || !$csv) throw new RuntimeException('Guarded CSV check failed.');
$export=array_map(static fn(string $row)=>str_getcsv($row,',','"',''),explode("\n",trim($csv)));
$header=array_shift($export);
$guestColumn=array_search('Guest',$header,true);
$balanceColumn=array_search('Balance / evidence',$header,true);
verifyMetric($guestColumn!==false && $balanceColumn!==false,'T08 export identifies guest and balance columns by header');
$own=array_filter($export,static fn(array $row)=>($row[$guestColumn]??null)==='Private-'.$tag);
$balances=array_column($own,$balanceColumn);
sort($balances,SORT_STRING);
verifyMetric($balances===['900.00','990.00','unknown historical rate'],'T08 actual booking export retains Service, unknown history and frozen balances');
verifyMetric($baseline===$hash(),'Financial sources preserved across reads and export');
foreach ($tests as $test) echo "PASS $test\n";
echo 'TOTAL '.count($tests)." metric integration assertions\n";
