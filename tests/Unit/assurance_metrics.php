<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2).'/bootstrap/security.php';

use Tivoli\Assurance\MetricsLedger as L;

$count = 0;
function insist(bool $ok, string $test): void
{
    global $count;
    if (!$ok) throw new RuntimeException("Failed $test");
    ++$count;
    echo "PASS $test\n";
}
function journal(int $id, string $kind, string $type, string $target, int $amount, array $data, string $time='2026-12-13 12:30:00'): array
{
    return ['id'=>$id,'kind'=>$kind,'target_type'=>$type,'target_id'=>$target,'amount_minor'=>$amount,
        'data'=>$data,'actor_id'=>4,'effective_date'=>substr($time,0,10),'created_at'=>$time];
}
$cash = ['id'=>20,'actor_id'=>4,'amount'=>'200.00','method'=>'cash','created_at'=>'2026-12-13 12:00:00','booking_id'=>7];
$change = journal(1,'rc_posted','payment','20',0,['cash_delta'=>-20000,'momo_delta'=>20000,'type'=>'method',
    'after'=>['method'=>'momo','amount'=>20000,'reference'=>'Excluded']]);
$ref = journal(2,'rc_posted','payment','20',0,['cash_delta'=>0,'momo_delta'=>0,'type'=>'reference',
    'after'=>['method'=>'momo','amount'=>20000,'reference'=>'Private']]);
$book = L::collections([$cash],[$change,$ref],'2026-12-13','2026-12-13');
insist($book['gross']===20000 && $book['originals']===1 && $book['collections']===1, 'T02 one source receipt and collection');
insist($book['corrections']===2 && $book['legs']===3 && $book['delta']===0, 'T02 count correction events separately from legs');
insist($book['net']['cash']===0 && $book['net']['momo']===20000, 'T02 reclassification makes no new money');
insist(!str_contains(json_encode($book),'Private'), 'reference strings stay private');
$card=array_replace($cash,['id'=>21,'method'=>'card','amount'=>'10.50']);
$unknown=array_replace($cash,['id'=>22,'method'=>'','amount'=>'1.05']);
$advance=journal(3,'income_recorded','income','activity',600,['method'=>'cash','treatment'=>'advance']);
$book=L::collections([$card,$unknown],[$advance],'2026-12-13','2026-12-13');
insist($book['gross']===1755 && $book['net']['card']===1050 && $book['net']['unknown']===105 && $book['advances']===600,'T08 card, unknown and advance');
$dup=journal(4,'rc_posted','payment','21',-1050,['cash_delta'=>-1050,'momo_delta'=>0,'keeper_id'=>20,'type'=>'duplicate','after'=>['amount'=>0,'method'=>'cash']]);
$book=L::collections([$cash,array_replace($card,['method'=>'cash'])],[$dup],'2026-12-13','2026-12-13');
insist($book['collections']===1 && $book['originals']===2 && $book['gross']===21050 && $book['delta']===-1050,'T02 source-linked duplicate retains both originals');
$source=['id'=>1,'booking_id'=>7,'qty'=>'0.15','unit_price'=>'0.10'];
$lines=[$source,array_replace($source,['id'=>2])];
$extras=L::extras($lines);
insist($extras['line']===4 && $extras['folio']===3 && $extras['fractional']===[1,2], 'T08 two 1.5 pesewa lines preserve the rounding difference');
$lines[1]['booking_id']=8;
insist(L::extras($lines)['folio']===4, 'T08 folio rounding groups only within a booking');
for($i=3;$i<=501;$i++) $lines[]=['id'=>$i,'booking_id'=>8,'qty'=>'1.00','unit_price'=>'0.10'];
insist(L::extras($lines)['line']===4994, 'T08 all 501 sale rows included');

$sunday='2026-12-13';
$monday='2026-12-14';
$sent=journal(10,'cash_transfer_sent','handover','0',20000,['allocations'=>[20=>20000],'recipient_id'=>6]);
$ack=journal(11,'cash_transfer_acknowledged','handover','10',20000,[],'2026-12-14 08:00:00');
$pending=L::atClose([$cash],[$sent,$ack],19,$sunday);
insist($pending['held']===20000 && $pending['custodians'][4]['reserved']===20000 && $pending['due']===0,'T03/T06 pending handover at Sunday cutoff');
$held=L::atClose([$cash],[$sent,$ack],19,$monday);
insist($held['custodians'][4]['held']===0 && $held['custodians'][6]['held']===20000 && $held['rows'][0]['actor_id']===4,'T03 collector and holder remain distinct');
insist($held['due']===20000 && $held['overdue']===0 && L::atClose([$cash],[$sent,$ack],19,'2026-12-15')['overdue']===20000,'T06 original deadline survives handover');
insist(L::atClose([$cash],[],20,$sunday)['held']===0,'T03 no guessed pre-cursor cash');
insist(L::atClose([$cash],[$change,$ref],19,$sunday)['held']===0,'T02 reclassified cash not counted in custody');
$deposit=journal(12,'deposit_recorded','wallet','business',20000,['fee'=>0,'allocations'=>[20=>20000],'custody_allocations'=>[20=>[4=>20000]]]);
$credit=journal(13,'cd_credit','deposit','12',18000,['allocations'=>[20=>18000]]);
$partial=L::atClose([$cash],[$deposit,$credit],19,$monday);
insist($partial['held']===0 && $partial['transit']===2000 && $partial['due']===2000 && $partial['converted']===18000,'T04 same balance due and in transit');
$return=journal(14,'cd_cash_returned','deposit','12',2000,['allocations'=>[20=>2000],'custody_parts'=>[20=>[4=>2000]]]);
$partial=L::atClose([$cash],[$deposit,$credit,$return],19,$monday);
insist($partial['held']===2000 && $partial['transit']===0 && $partial['due']===2000,'T04 returned deposit portion restores custody');
$fee=journal(15,'deposit_recorded','wallet','business',10000,['fee'=>200,'allocations'=>[20=>10000],'custody_allocations'=>[20=>[4=>10000]]]);
$confirmed=journal(16,'deposit_confirmed','deposit','15',10000,['confirmation'=>'operator_attestation','fee'=>200,'credit_minor'=>9800]);
$cashView=L::atClose([$cash],[$fee,$confirmed],19,$sunday);
$detail=L::deposits($cashView,[$fee,$confirmed],$sunday,$sunday);
insist($detail['gross']===10000 && $detail['fees']===200 && $detail['net']===9800 && $detail['attested']===9800 && $detail['confirmed']===10000,'T04 gross obligation separate from attested net after fee');
insist(L::cashAgrees($cashView),'T04 source and allocation obligations reconcile');
$cashView['deposits'][15]['created_at']=$monday.' 00:01:00';
$detail=L::deposits($cashView,[$fee,$confirmed],$sunday,$sunday);
insist($detail['gross']===10000 && $detail['logged']===0 && $detail['otherDates']===[15],'T06 Sunday dispatch entered Monday excluded from Sunday Payment Log');
$detail=L::deposits($cashView,[$fee,$confirmed],$monday,$monday);
insist($detail['gross']===0 && $detail['logged']===10000 && $detail['otherDates']===[15],'T06 Monday Payment Log transfer is not a second dispatch');
$cashView['deposit_positions'][15]['verified']=0;
insist(!L::cashAgrees($cashView),'T04 unsupported previous-period allocations cannot validate current totals');
$confirmed['amount_minor']=0;
try { L::atClose([$cash],[$fee,$confirmed],19,$sunday); throw new LogicException('Expected incoherent confirmation to be refused'); }
catch (RuntimeException) { insist(true,'T04 unsupported confirmation cannot become a trusted balance'); }
try { L::atClose([array_replace($cash,['created_at'=>null])],[],19,$sunday); throw new LogicException('Expected unknown date'); }
catch (RuntimeException) { insist(true,'T08 undated cash cannot be assigned a deadline or placed in a historical balance'); }
try { L::evidenceMap(['private'=>100]); throw new LogicException('Expected invalid recipient'); }
catch (RuntimeException) { insist(true,'T08 untrusted identifiers stay out of local evidence'); }
echo "TOTAL $count metric assertions\n";
