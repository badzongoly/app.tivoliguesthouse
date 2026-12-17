<?php
/** Pure synthetic cases. No application bootstrap, database, HTTP or model. */
require dirname(__DIR__,2).'/vendor/autoload.php';

use Tivoli\Assurance\InvestigationRules;

$checks = 0;
function expectRule(bool $condition, string $test): void
{
    global $checks;
    if (!$condition) throw new RuntimeException("Failed $test");
    ++$checks;
}
function findings(InvestigationRules $rules, string $rule): array
{
    return array_values(array_filter($rules->all(), static fn($f) => $f['rule'] === $rule));
}
$now = '2026-12-14 08:00:00';
$rules = new InvestigationRules($now);
$rules->days(['2026-12-11'=>'closed','2026-12-12'=>['state'=>'missing'],'2026-12-13'=>'reopened']);
expectRule(count(findings($rules,'daily_review')) === 2,'reopened and missing days only');

$close = ['kind'=>'period_locked','id'=>517,'target_id'=>'week:2026-11-30','created_at'=>'2026-12-07 08:00:00',
    'data'=>['carried'=>[['id'=>72,'amount_minor'=>925,'due'=>'2026-12-13','owner_name'=>'PRIVATE']]]];
$resolved = ['kind'=>'week_case_resolved','target_id'=>'week:2026-11-30','data'=>['close_id'=>516,'case_id'=>72]];
$rules->carries([$close,$resolved], [72=>'approved']);
$carry = findings($rules,'weekly_carry');
expectRule(count($carry) === 1 && $carry[0]['severity'] === 'high' && $carry[0]['amount_minor']===925,'source approval or another close cannot resolve');
$resolved['data']['close_id'] = 517;
$clean = new InvestigationRules($now);
$clean->carries([$close,$resolved], [72=>'approved']);
expectRule(!$clean->all(),'linked resolution clears weekly carry');

$cashRow=['id'=>15,'actor_id'=>4,'custody'=>[4=>0,5=>20000],'available'=>[4=>0,5=>20000],
    'transfer_reserved'=>[], 'minor'=>20000,'created_at'=>'2026-12-13 12:00:00','due'=>'2026-12-14'];
$today=new InvestigationRules($now);
$today->money(['rows'=>[$cashRow]], []);
$held=findings($today,'cash_deposit');
expectRule(count($held)===1 && $held[0]['severity']!=='high' && $held[0]['amount_minor']===20000,'due but not late after handover');
expectRule(str_contains(implode(' ',$held[0]['facts']),'transfer'),'collector distinguished from holder');
$late=new InvestigationRules('2026-12-15 00:00:00');
$late->money(['rows'=>[$cashRow]],[]);
expectRule($late->all()[0]['severity']==='high','overdue begins Tuesday');
$cashRow['available']=[5=>0];
$cashRow['transfer_reserved']=[5=>20000];
$pending=['key'=>'handover:111','category'=>'Money','amount_minor'=>20000,'state'=>'Pending','due'=>'2026-12-14','resolved'=>false,'history'=>[]];
$hand=new InvestigationRules($now);
$hand->money(['rows'=>[$cashRow]],[$pending]);
expectRule(count($hand->all())===1 && $hand->all()[0]['rule']==='handover','reserved amount appears once');
$deposit=['id'=>222,'created_at'=>'2026-12-13 14:40:00','amount_minor'=>20000,'data'=>['fee'=>0,'allocations'=>[15=>20000]]];
$cashRow['transfer_reserved']=[];
$cashRow['custody']=[5=>0];
$cash=['rows'=>[$cashRow],'deposits'=>[222=>$deposit],
    'deposit_positions'=>[222=>['verified'=>18000,'returned'=>0,'remaining'=>2000,'available'=>[15=>2000],'touched'=>true]]];
$case=['key'=>'discrepancy:12','category'=>'Money','state'=>'Partly Verified','amount_minor'=>2000,
    'history'=>[['kind'=>'cd_credit','at'=>$now,'comment'=>'PRIVATE']],'resolved'=>false,'due'=>'',
    'facts'=>['Original Source'=>'Deposit #222','Effective Source Amount'=>'GHS 200.00','Verified Amount'=>'GHS 180.00','Cash Returned'=>'GHS 0.00']];
$rules->money($cash,[$case,['key'=>'deposit:222','amount_minor'=>2000,'resolved'=>false]],['sources'=>[12=>['deposit',222]]]);
$depositIssues=findings($rules,'cash_deposit');
expectRule(count($depositIssues)===1 && $depositIssues[0]['amount_minor']===2000 && str_contains($depositIssues[0]['path'],'12'),'partial deposit linked once to open case');
$case['facts']['Original Source']='Payment #123';
$case['facts']['Effective Source Amount']='GHS 500.00';
$case['facts']['Verified Amount']='GHS 480.00';
$case['history'][0]['kind']='cd_reversed';
$momo=new InvestigationRules($now);
$linked=['sources'=>[12=>['payment',123]]];
$momo->money([],[$case],$linked);
expectRule(count($momo->all())===1 && $momo->all()[0]['amount_minor']===2000 && str_contains(strtolower($momo->all()[0]['status']),'revers'),'reversal residual only');
$case['history'][0]['kind']='cd_reopened';
$case['amount_minor']=0;
$case['facts']['Verified Amount']='GHS 500.00';
$reopen=new InvestigationRules($now);
$reopen->money([],[$case],$linked);
expectRule(count($reopen->all())===1 && $reopen->all()[0]['amount_minor']===0,'reopened at zero retained');
$case['resolved']=true;
$clean->money([],[$case]);
expectRule(!$clean->all(),'resolved difference cleared');
$refs=[
    ['type'=>'payment','id'=>4,'booking_id'=>20,'date'=>'2026-12-12','reference'=>' private-ref '],
    ['type'=>'income','id'=>6,'date'=>'2026-12-13','reference'=>'PRIVATE-REF'],
    ['type'=>'income','id'=>7,'date'=>'2026-12-13','reference'=>''],
    ['type'=>'payment','id'=>8,'booking_id'=>20,'date'=>'2026-12-13','reference'=>'Other']
];
$rules->references($refs,'2026-12-13','2026-12-13');
expectRule(count(findings($rules,'duplicate_reference'))===1 && count(findings($rules,'reference_gap'))===1,'one duplicate group and one optional reference gap');
expectRule(!findings($rules,'momo_difference'),'reference gaps never treated as payment failure');
$stream = new InvestigationRules($now);
$outside = ['type'=>'payment','booking_id'=>20,'date'=>'2026-12-10','reference'=>' test-match '];
$window = ['type'=>'income','id'=>12,'date'=>'2026-12-13','reference'=>'TEST-MATCH','created_at'=>'2026-12-13 12:00:00'];
$sources = [
    ['id'=>9]+$outside, ['id'=>10]+$outside, $window, ['id'=>11]+$outside,
    ['id'=>13,'reference'=>'unrelated']+$outside, ['id'=>14,'reference'=>'unrelated']+$outside,
    ['id'=>15,'reference'=>'  ']+$outside
];
$stream->references((static function () use ($sources) { yield from $sources; })(),'2026-12-13','2026-12-13');
$matches=$stream->all();
expectRule(count($matches)===1 && $matches[0]['rule']==='duplicate_reference'
    && $matches[0]['source']==='Income #12, Receipt #10, Receipt #11, Receipt #9'
    && $matches[0]['path']==='finance.php?page=income' && $matches[0]['since']===$window['created_at']
    && !str_contains(strtolower(serialize($matches)),'test-match'),
    'All cross-period IDs retained in lexical order with the first in-period source and no raw reference');
$rules->active(['id'=>10,'stay_type'=>'short','due_at'=>$now,'checkin_at'=>'2026-12-14 06:00:00'],['legacy_unknown'=>false,'balance'=>0]);
expectRule(!findings($rules,'active_balance'),'short stay at exact due time');
$rules->active(['id'=>11,'stay_type'=>'short','due_at'=>'2026-12-14 07:59:59','checkin_at'=>'2026-12-14 06:00:00'],['legacy_unknown'=>false,'balance'=>0]);
expectRule(findings($rules,'active_balance')[0]['amount_minor']===0,'short stay past due with zero balance');
$rules->active(['id'=>12,'stay_type'=>'overnight','checkin_at'=>'2026-12-14 06:00:00'],['legacy_unknown'=>true,'balance'=>-1000]);
expectRule(findings($rules,'evidence_gap')[0]['amount_minor']===null,'unknown rate never changed to inferred balance');
$rules->incidental(['id'=>11,'booking_id'=>11,'amount_minor'=>3000,'status'=>'checked_out','created_at'=>$now]);
expectRule(findings($rules,'pending_incidental')[0]['amount_minor']===3000,'pending face value separate from debt');
$rules->stock(111,['status'=>'submitted','blind'=>false,'root'=>['created_at'=>$now],'lines'=>[
    4=>['complete'=>true,'qty'=>250,'expected'=>300,'difference'=>-50,'stale'=>false,'integrity'=>true,'available'=>true,'window'=>['cursor'=>720]],
    5=>['complete'=>true,'qty'=>200,'expected'=>200,'difference'=>0,'stale'=>false,'integrity'=>true,'available'=>true,'window'=>['cursor'=>721]]
]]);
expectRule(count(findings($rules,'stock_variance'))===1 && findings($rules,'stock_variance')[0]['amount_minor']===null,'stock units never appear as losses');
$rules->stock(333,['status'=>'counting','blind'=>true]);
expectRule(count(findings($rules,'stock_variance'))===1,'blind stock window not revealed');
$counter = new InvestigationRules($now);
$case['resolved']=false;
$counter->money([],[$case],['categories'=>[12=>'failed']]+$linked);
$counter->references([['type'=>'payment','id'=>123,'booking_id'=>20,'date'=>'2026-12-13','reference'=>'']],
    '2026-12-13','2026-12-13');
expectRule(count($counter->all())===1 && $counter->all()[0]['facts']['Reported issue']==='Failed',
    'reported payment cannot also receive generic successful blank reference message');
$transfers=new InvestigationRules($now);
$case['facts']['Original Source']='Handover #111';
$case['amount_minor']=1000;
$case['due']='2026-12-01';
$cashRow['available']=[5=>0]; $cashRow['transfer_reserved']=[5=>1000]; $cashRow['custody']=[5=>1000];
$transfers->money(['rows'=>[$cashRow]],[$case,$pending],[
    'sources'=>[12=>['handover',111]],'followup'=>[12=>'2026-12-16'],'transfers'=>[111=>[13=>0,15=>1000]]]);
expectRule(count($transfers->all())===1 && $transfers->all()[0]['due']==='2026-12-14'
    && $transfers->all()[0]['facts']['Case follow-up due']==='2026-12-16','only outstanding allocations set the earlier deposit deadline');
$unknown=new InvestigationRules($now);
$cashRow['created_at']=null;
$unknown->money(['rows'=>[$cashRow]],[$pending],['transfers'=>[111=>[15=>1000]]]);
expectRule($unknown->all()[0]['due']==='','no deadline inferred from missing receipt timestamp');
$split=new InvestigationRules($now);
$original=['type'=>'payment','booking_id'=>3,'amount_minor'=>450,'method'=>'momo',
    'date'=>'2026-12-13','created_at'=>'2026-12-13 12:00:00'];
$split->references([['id'=>90,'reference'=>'A']+$original,['id'=>91,'reference'=>'B']+$original],
    '2026-12-13','2026-12-13');
expectRule(!$split->all(),'distinct explicit references within a second are not automatic duplicates');
$split->references([['id'=>90,'reference'=>'A']+$original,['id'=>91,'reference'=>'']+$original],
    '2026-12-13','2026-12-13');
expectRule(count($split->all())===1 && $split->all()[0]['rule']==='duplicate_receipt','single repeat candidate without second reference warning');
$gap=new InvestigationRules($now);
$gap->stock(401,['status'=>'disputed','blind'=>false,'root'=>['created_at'=>$now],'lines'=>[
    21=>['qty'=>300,'expected'=>500,'difference'=>-200,'stale'=>true,'integrity'=>false,'available'=>false,'window'=>['cursor'=>731]]
]]);
expectRule($gap->all()[0]['rule']==='evidence_gap','unavailable comparison does not imply a measured loss');
$fee=new InvestigationRules($now);
$deposit['data']['fee']=200; $deposit['amount_minor']=10000;
$fee->money(['deposits'=>[222=>$deposit],
    'deposit_positions'=>[222=>['verified'=>0,'returned'=>0,'remaining'=>10000,'available'=>[15=>10000]]]],[]);
expectRule($fee->all()[0]['amount_minor']===10000 && $fee->all()[0]['facts']['Expected wallet credit']==='GHS 98.00',
    'gross unresolved and expected net are distinct');
$ordinary=new InvestigationRules($now);
$ordinary->money(['deposits'=>[222=>$deposit],
    'deposit_positions'=>[222=>['verified'=>10000,'returned'=>0,'remaining'=>0,'available'=>[15=>0]]]],[]);
expectRule(!$ordinary->all(),'attested fee-bearing deposit leaves no residual');
$hanging=new InvestigationRules($now);
$hanging->register([['key'=>'recovery:421','category'=>'Money','resolved'=>false,'state'=>'Original Bill Requires Evidence',
    'amount_minor'=>15999,'history'=>[]]]);
expectRule($hanging->all()[0]['amount_minor']===null && $hanging->all()[0]['rule']==='evidence_gap','unknown departed rate does not infer a debt');
expectRule(!str_contains(strtolower(json_encode([$rules->all(),$momo->all()],JSON_THROW_ON_ERROR)),'private'),'no personal data, references or free text in findings');
echo "$checks assurance rule checks passed\n";
