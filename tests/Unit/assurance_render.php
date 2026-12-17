<?php
declare(strict_types=1);

use Tivoli\Assurance\ExplanationService;
use Tivoli\Assurance\InvestigationRules;
use Tivoli\Assurance\MerchantReconciliation;
use Tivoli\Assurance\MetricsLedger;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\ReportSnapshot;
use Tivoli\Domain\Stay\StayRules;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';

function access_h(string $text): string {return htmlspecialchars($text, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');}
function access_url(string $path): string {return '/synthetic/'.$path;}
function access_csrf(): string {return 'offline-only';}
function workspace_asset_url(string $path): string {
    return 'file:///'.ltrim(str_replace('\\','/',dirname(__DIR__,2).'/public/'.$path), '/');
}

/** Fixed manual ledger for 7–13 December. No configuration or database is loaded. */
function sampleReport(string $view, int $offset=6): array
{
    $clock = new DateTimeImmutable('2026-12-14 08:00:00 UTC');
    $now = $clock->format('Y-m-d H:i:s');
    $weekly = $view === 'weekly';
    $period = ReportService::period($weekly ? 'weekly' : 'daily',
        $weekly ? '' : $clock->modify('-'.(7-$offset).' days')->format('Y-m-d'), $clock);
    $days = $payments = [];
    foreach (['200.00','210.00','220.00','230.00','240.00','250.00','260.00'] as $i=>$amount) {
        $day = $clock->modify('-'.(7-$i).' days')->format('Y-m-d');
        $method = $i % 2 ? 'cash' : 'momo';
        $payments[] = ['id'=>31+$i,'amount'=>$amount,'actor_id'=>4,'booking_id'=>20+$i,
            'created_at'=>$day.' 09:00:00','method'=>$method];
        if ($day >= $period['start'] && $day <= $period['end']) {
            $value = StayRules::minor($amount);
            $days[$day] = ['event_id'=>101+$i,'actor_id'=>11,'at'=>$day.' 22:00:00','state'=>'closed',
                'cash'=>['held'=>0,'due_through_review_date'=>0],'stored'=>['receipts'=>[$method=>$value],'room'=>$value]];
        }
    }
    $late = ['id'=>271,'kind'=>'rc_posted','target_type'=>'payment','target_id'=>'37',
        'effective_date'=>'2026-12-14','created_at'=>$now,'amount_minor'=>0,
        'data'=>['type'=>'method','cash_delta'=>26000,'momo_delta'=>-26000,'original_activity_date'=>'2026-12-13',
            'after'=>['amount'=>26000,'method'=>'cash']]];
    $source = MetricsLedger::collections($payments,[$late],$period['start'],$period['end']);
    $gross = $source['gross'];
    $summary = ReportSnapshot::totals(['room'=>$gross,'cost'=>0,'paid_costs'=>0,'profit'=>$gross,'receipts'=>$source['net'],
        'extras'=>0,'incidentals'=>0,'activity'=>0,'activity_advances'=>0,'expenses'=>0,'fees'=>0,'refunds'=>0]);
    $case = ['id'=>72,'amount_minor'=>925,'owner_id'=>11,'owner_name'=>'OMIT_NAME','due'=>'2026-12-16'];
    $close = ['kind'=>'period_locked','target_id'=>'week:2026-12-07','id'=>260,'actor_id'=>11,'created_at'=>'2026-12-14 07:10:00',
        'data'=>['carried'=>[$case],'snapshot'=>$summary,'outcome'=>'carry','comment'=>'OMIT_TEXT']];
    $rules = new InvestigationRules($now);
    $rules->days($days);
    $rules->incidental(['id'=>14,'booking_id'=>26,'amount_minor'=>3000,'status'=>'checked_out','created_at'=>'2026-12-13 10:00:00']);
    $rules->carries([$close],[72=>'approved']);
    $report = $period + ['days'=>$days,'currency'=>'GHS','summary'=>$summary,
        'weekly'=>$weekly ? ReportSnapshot::week(['close'=>$close,'history'=>[$close],'followups'=>[],'pending'=>[$case],
            'snapshot'=>$summary+['weekly_cash'=>['confirmed'=>69000,'outstanding'=>0]]]) : null,
        'as_of'=>$now,'generated_at'=>$now,'run_id'=>str_repeat('a',32),'rule_version'=>InvestigationRules::VERSION,
        'coverage'=>['finance'=>'available','inventory_costs'=>'unknown'],'complete'=>false,
        'merchant'=>MerchantReconciliation::compare([],[],$period['start'],$period['end']),
        'metrics'=>['amounts'=>['gross'=>$gross,'cost'=>0,'paid_costs'=>0,'outstanding'=>26000],
            'rows'=>[['label'=>'Original collections','value'=>'GHS '.StayRules::decimal($gross),
                'source'=>'Checked against individual payments','path'=>'finance.php?page=payments']],
            'custody'=>['receipts'=>[37=>['recorder'=>4,'amount'=>26000,'holders'=>[4=>26000],'reserved'=>[],'due'=>'2026-12-14','confirmed'=>0]]],
            'source_ids'=>$source['ids']],
        'later'=>$period['end']==='2026-12-13' ? [['id'=>271,'path'=>'financial-corrections.php?id=269','date'=>'2026-12-14','original'=>'2026-12-13',
            'kind'=>'rc_posted','amount_minor'=>0,'paid_minor'=>null,'cash_delta'=>26000,'momo_delta'=>-26000,'target'=>'']] : [],
        'findings'=>$rules->all(),'explanation'=>(new ExplanationService())->explain($rules->all())];
    $report['digest'] = ReportSnapshot::digest($report);
    return $report;
}

function renderAssurance(array $report, string $view): string
{
    $result = ['report'=>$report,'archived'=>false,'superseded'=>false,'seen'=>null,'history'=>[]];
    ob_start();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Synthetic</title>';
    foreach (['access','app'] as $name) echo '<link rel="stylesheet" href="'.workspace_asset_url('assets/css/'.$name.'.css').'">';
    echo '</head><body class="app-page"><main class="app-workspace">';
    require dirname(__DIR__,2).'/templates/assurance/report.php';
    echo '</main></body></html>';
    return ob_get_clean();
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $choice = $argv[1] ?? 'weekly';
    if (!in_array($choice,['daily','weekly','queue'],true)) exit(2);
    echo renderAssurance(sampleReport($choice),$choice);
}
