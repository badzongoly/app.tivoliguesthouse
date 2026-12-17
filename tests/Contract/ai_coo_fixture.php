<?php
declare(strict_types=1);
// Fixed examples only. Do not initialize a session, configuration, database or API.
if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[1], ['briefing','ask','exceptions'],true)) exit(2);
$root = dirname(__DIR__,2);
require $root.'/src/Domain/Stay/StayRules.php';
require $root.'/src/Repository/OwnerReports.php';
require $root.'/src/Service/OwnerBriefingCases.php';
function access_url($path=''){return 'http://fixture.invalid/'.$path;}
function access_h($v){return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function display_date($v){return $v?(new DateTimeImmutable($v))->format(strlen($v)>10?'d/m/Y H:i:s':'d/m/Y'):'';}
function fixture(string $root, string $view, string $variant): void {
    $now = new DateTimeImmutable('2026-12-17 07:10:00',new DateTimeZone('UTC'));
    $user=['name'=>'Demo Owner'];
    $page=1;
    $day=['date'=>'2026-12-16','payments_minor'=>360000,'expenses_minor'=>43000,'channels'=>['cash'=>120000,'momo'=>240000],'occupied_rooms'=>8,'arrivals'=>4,'departures'=>3,'warnings'=>[]];
    $figures=['yesterday'=>$day,'previous'=>['date'=>'2026-12-09','payments_minor'=>288000],'change'=>['payments_minor'=>72000]];
    $source=fn(string $key,string $title,string $category,string $state,string $path,?int $amount,bool $decision=false)=>[
        'key'=>$key,'title'=>$title,'category'=>$category,'state'=>$state,'path'=>$path,'reference'=>'Ref #100','responsible'=>'Demo staff','amount_minor'=>$amount,'decision'=>$decision,'critical'=>false,'unavailable'=>false,'due'=>'2026-12-17','resolved'=>false];
    $r1=$source('cash:34','Cash Awaiting Full Deposit','Money','Free Cash Still Held','finance.php?page=deposits',120000);
    $r1['due']='2026-12-16';
    $r2=$source('purchase:75','Purchase / Provider Request #75','Approvals','Awaiting Owner Approval','purchases.php?id=75',42000,true);
    $r3=$source('weekly:17','Audit Follow-Up · Room 04','Property','In Progress','weekly-audits.php?id=17',null);
    if($variant==='unsafe') $r3['title']='<img src="_" onerror="alert(1)"> & name';
    $r4=$source('deposit:87','Deposit Awaiting Wallet Confirmation','Money','Wallet confirmation due','finance.php?page=deposits&form=deposit_confirm&id=87',120000,true);
    $rows=match($variant){'changed'=>[$r4,$r2,$r3],'partial'=>[],'empty'=>[],default=>[$r1,$r2,$r3]};
    $cases=\Tivoli\Service\OwnerBriefingCases::project(['rows'=>$rows,'coverage'=>['money'=>$variant==='partial'?'unavailable':'available']],$now->format('Y-m-d H:i:s'));
    $caseToken = $variant==='linked'?substr(hash('sha256','cash:34'),0,20):'';
    $layoutPage='ai-coo';
    $tabs=['briefing'=>'Morning Briefing','ask'=>'Ask Tivoli','exceptions'=>'Exceptions'];
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="stylesheet" href="/assets/css/access.css"><?php require $root.'/templates/layouts/head.php';?></head>
    <body class="app-page"><aside class="app-sidebar" id="app-sidebar"><button id="app-drawer-close">Close</button></aside><button id="app-backdrop"></button><button id="app-menu" hidden></button><div class="content"><main id="workspace-main" class="app-workspace">
    <nav class="workspace-tab-strip" aria-label="AI COO"><?php foreach($tabs as $tab=>$label): ?><a href="/ai-coo.php?view=<?=$tab?>" <?=$view===$tab?'aria-current="page"':''?>><?=$label?></a><?php endforeach ?></nav>
    <div id="coo" data-scope="demo"><div id="coo-notice" role="status" hidden tabindex="-1"></div>
    <?php require $root.'/templates/ai-coo/content.php';?>
    </div></main></div></body></html>
    <?php
}
fixture($root,$argv[1],$argv[2]);
