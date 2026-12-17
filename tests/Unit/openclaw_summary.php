<?php
declare(strict_types=1);

use Tivoli\Service\DailySummary;
use Tivoli\Service\OpenClawAccess;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__,2).'/bootstrap/security.php';

function checkDaily(bool $value, string $test): void {
    if (!$value) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}
$today = new DateTimeImmutable('2026-11-23 09:00:00',new DateTimeZone('Africa/Accra'));
$filters = DailySummary::filters('', $today);
checkDaily($filters['end']==='2026-11-23' && $filters['until']==='2026-11-23 09:00:00','Accra today is clipped to report time');
foreach (['date=2026-11-24','date=2026-02-29','date=2026-11-01&date=2026-11-02','date[]=2026-01-01',
    'detail=momo','view=cash','token=invalid','date=2026-11-22&export=csv','date=1999-12-31','date='] as $bad) {
    try { DailySummary::filters($bad,$today); } catch (InvalidArgumentException $expected) { continue; }
    throw new RuntimeException('Invalid filter accepted');
}
checkDaily(true,'date-only contract, duplicate dates, unsupported views and future requests rejected');
$data=['rooms'=>[['name'=>'Private room','status'=>'occupied','active'=>1],['status'=>'ready','active'=>1]],
    'payment'=>['minor'=>'9007199254740993','count'=>3],'roomCharges'=>['minor'=>'-4','count'=>1],
    'stayCounts'=>['arrivals'=>'1','departures'=>'2'],'pending'=>2,'finance'=>true,'secret'=>'private'];
$expected=['date'=>'2026-11-23','timezone'=>'Africa/Accra','currency'=>'GHS','occupancy_basis'=>'current',
    'occupied_rooms'=>1,'total_rooms'=>2,'payments_recorded'=>'90071992547409.93','receipt_count'=>3,
    'receipt_scope'=>'all','room_charges_at_departure'=>'-0.04','departure_snapshots'=>1,'arrivals'=>1,
    'departures'=>2,'room_conflicts'=>1,'momo_differences'=>2,'review_items'=>3];
checkDaily(DailySummary::project($filters,$data)===$expected,'exact decimal strings, aggregate allowlist and conflicts');
$history=DailySummary::filters('date=2026-11-22',$today);
$data['rooms']=[]; $data['roomCharges']=$data['pending']=null; $data['finance']=false;
$x=DailySummary::project($history,$data);
checkDaily($x['occupied_rooms']===0 && $x['total_rooms']===null && $x['occupancy_basis']==='end_of_day'
    && $x['receipt_scope']==='guest_only' && $x['room_charges_at_departure']===null && $x['departure_snapshots']===null
    && $x['momo_differences']===null && $x['review_items']===0,'history, zero and unavailable are distinct');
checkDaily(DailySummary::project($filters,$data)['occupied_rooms']===null,'empty current room register unavailable');
$data['payment']['minor']='9223372036854775808';
try { DailySummary::project($history,$data); throw new LogicException('Silent overflow'); }
catch (UnexpectedValueException $expected) { checkDaily(true,'reject lossy amounts'); }
checkDaily(!OpenClawAccess::secure(['HTTP_X_FORWARDED_PROTO'=>'https','REMOTE_ADDR'=>'127.0.0.1'])
    && OpenClawAccess::secure(['HTTPS'=>'on']), 'only trusted TLS by default');
