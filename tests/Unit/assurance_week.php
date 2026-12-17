<?php
declare(strict_types=1);

use Tivoli\Assurance\MetricsLedger;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\ReportSnapshot;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/assurance_render.php';
set_error_handler(static function ($n,$text) {throw new RuntimeException($text);});
$checks = 0;
function weeklyCheck(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
}

// Independent expectations in pesewas. Monday's reclassification changes neither gross nor week history.
$expected = [
    ['2026-12-07',31,'momo',20000], ['2026-12-08',32,'cash',21000],
    ['2026-12-09',33,'momo',22000], ['2026-12-10',34,'cash',23000],
    ['2026-12-11',35,'momo',24000], ['2026-12-12',36,'cash',25000], ['2026-12-13',37,'momo',26000],
];
$wanted = ['pending_incidental'=>[3000,'occupancy.php?booking_id=26&tab=bill#incidental-14'],
    'weekly_carry'=>[925,'finance.php?page=weekly&start=2026-12-07#weekly-exceptions']];
foreach ($expected as $i=>[$date,$id,$method,$value]) {
    $day = sampleReport('daily',$i);
    weeklyCheck($day['start'] === $date && $day['end'] === $date && array_keys($day['days']) === [$date],'day window');
    weeklyCheck($day['metrics']['source_ids']['payments'] === [$id] && $day['metrics']['amounts']['gross'] === $value,'originals');
    weeklyCheck($day['summary']['receipts'][$method] === $value && array_sum($day['summary']['receipts']) === $value,'channels');
    weeklyCheck($day['days'][$date]['stored']['receipts'] === [$method=>$value] && $day['days'][$date]['state'] === 'closed','review');
    weeklyCheck(count($day['later']) === (int)($id===37),'linked postings');
    weeklyCheck(str_contains(renderAssurance($day,'daily'),'Daily briefing'),'daily render');
}
$week = sampleReport('weekly');
$weekHtml = renderAssurance($week,'weekly');
weeklyCheck(str_contains($weekHtml,'Cash change GHS 260.00') && str_contains($weekHtml,'MoMo change GHS -260.00'),'both reclassification legs');
weeklyCheck(array_keys($week['days']) === array_column($expected,0),'Monday review seven days');
weeklyCheck($week['metrics']['source_ids']['payments'] === [31,32,33,34,35,36,37],'all ids');
weeklyCheck($week['metrics']['amounts']['gross'] === 161000 && $week['summary']['receipts']['cash'] === 69000
    && $week['summary']['receipts']['momo'] === 92000 && $week['summary']['incidentals']===0,'period totals');
weeklyCheck($week['weekly']['stored'] === $week['summary'] && $week['weekly']['close_id']===260
    && $week['weekly']['carried'][0]['resolved_by']===null,'stored close and unresolved case');
weeklyCheck($week['later'][0]['id']===271 && $week['metrics']['source_ids']['receipt_adjustments']===[],'later correction separate');
$before = serialize($week['weekly']);
$change = ['id'=>271,'kind'=>'rc_posted','target_id'=>'37','amount_minor'=>0,'effective_date'=>'2026-12-14',
    'data'=>['type'=>'method','cash_delta'=>26000,'momo_delta'=>-26000,'actual_money_moved'=>0]];
$next = MetricsLedger::collections([['id'=>37,'actor_id'=>4,'created_at'=>'2026-12-13 09:00:00','method'=>'momo',
    'amount'=>'260.00']],[$change],'2026-12-14','2026-12-14');
weeklyCheck($next['gross']===0 && $next['legs']===2 && $next['net']['cash']===26000 && $next['net']['momo']===-26000
    && $next['ids']['receipt_adjustments']===[271] && serialize($week['weekly'])===$before,'Monday legs and immutable week');
weeklyCheck(count($week['findings'])===2 && count(array_unique(array_column($week['findings'],'key')))===2,'two unique cases');
foreach ($week['findings'] as $item) {
    weeklyCheck(($wanted[$item['rule']]??[])===[$item['amount_minor'],$item['path']],'amount and source link');
    unset($wanted[$item['rule']]);
}
weeklyCheck(!$wanted && !str_contains(json_encode($week),'OMIT_'),'all required cases and no names or comments');
foreach (['weekly','daily','queue'] as $choice) {
    $data = sampleReport($choice);
    $output = renderAssurance($data,$choice);
    weeklyCheck(str_contains($output,'Explanations disabled') && str_contains($output,'Evidence is incomplete.')
        && str_contains($output,'GHS 30.00') && str_contains($output,'GHS 9.25'),'AI-off fallback and current cases');
    weeklyCheck(!str_contains($output,'OMIT_') && substr_count($output,'class="ra-issue"')===2,'private data and unique issues');
    $data['findings'][0]['title'] = '<script>alert(1)</script>';
    $data['findings'][0]['path'] = 'https://example.invalid/';
    $output = renderAssurance($data,$choice);
    weeklyCheck(!str_contains($output,'<script>alert') && !str_contains($output,'example.invalid'),'untrusted content');
    $data['metrics']=$data['weekly']=$data['days']=$data['later']=$data['findings']=$data['summary']=null;
    weeklyCheck(str_contains(renderAssurance($data,$choice),'cannot establish whether all cases are clear'),'failed sources');
}
$altered = $week;
$altered['summary']['room']++;
weeklyCheck(ReportSnapshot::digest($altered)!==$week['digest'],'changed evidence invalidates digest');
$clock = new DateTimeImmutable('2026-12-14 00:01:00 UTC');
foreach ([['weekly','2026-12-14'],['daily','2026-02-29'],['weekly','2026-12-12'],['daily','1999-12-31'],['yearly','2026-12-13']] as [$kind,$end]) {
    try { ReportService::period($kind,$end,$clock); throw new RuntimeException('Invalid window accepted'); }
    catch (InvalidArgumentException) { weeklyCheck(true,'invalid window refused'); }
}
weeklyCheck(ReportService::period('weekly','',$clock->modify('-2 minutes'))['end']==='2026-12-06','incomplete Sunday excluded');
echo "PASS $checks offline week, late posting, template and negative checks\n";
