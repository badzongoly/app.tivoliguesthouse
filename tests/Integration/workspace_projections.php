<?php
declare(strict_types=1);

use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Service\FinanceJournal;
use Tivoli\Service\FinanceService;
use Tivoli\Service\HandoverService;
use Tivoli\Service\HousekeepingService;
use Tivoli\Service\InventoryCostingService;
use Tivoli\Service\OwnerExceptionService;
use Tivoli\Service\PurchaseService;
use Tivoli\Service\StayService;
use Tivoli\Service\WeeklyAuditService;

// CLI only. Compare full records and integrity tokens without printing their contents.
if (PHP_SAPI!=='cli' || getenv('TIVOLI_TEST_MODE')!=='1') exit(2);
require dirname(__DIR__,2).'/bootstrap/stays.php';
$access=access_service();
SyntheticGuard::verify($access);
$owner=(int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
$clock='2026-12-17 07:10:00';
$repo=$access->repo;
$db=$repo->db;
$finance=new FinanceService($access,$clock);
if (!$finance->canPostLate($owner) || $db->inTransaction()) exit(3);
function sameProjection(mixed $actual,mixed $original,string $name):void
{
    if ($actual!==$original) throw new RuntimeException("Mismatch in $name");
    echo "PASS $name\n";
}
$register=new OwnerExceptionService($access,$clock);
$display=$register->reminderSources($owner);
$db->beginTransaction();
try {
    $reference=(new OwnerExceptionService($access,$clock))->reminderSources($owner,true);
    sameProjection($display['coverage'],$reference['coverage'],'Register coverage');
    sameProjection(array_column($display['rows'],'key'),array_column($reference['rows'],'key'),'Ordered register keys');
    foreach ($reference['rows'] as $i=>$row) {
        if ($display['rows'][$i]!==$row) {
            $fields=array_keys(array_filter($row,static fn($value,$key)=>($display['rows'][$i][$key]??null)!==$value,ARRAY_FILTER_USE_BOTH));
            throw new RuntimeException('Register mismatch in '.strtok($row['key'],':').' fields '.implode(',',$fields));
        }
    }
    echo "PASS Complete register rows, responsibility, history, links and evidence\n";
    unset($reference,$display);

    $rows=$pager=[];
    $journal=FinanceJournal::forPage($access,$owner,'overview','',0,1,$rows,$pager);
    $expected=array_values(array_filter($finance->events(),static fn($e)=>FinanceJournal::affectsTotals($e['kind'])));
    sameProjection($journal->events($access),$expected,'Complete movement rows including originals and allocation revisions');
    unset($expected);
    sameProjection($finance->cash($journal),$finance->cash(),'Full custody, acknowledgements, returns, confirmations and current balances');
    sameProjection($finance->summary('2026-12-01','2026-12-16',$journal),$finance->summary('2026-12-01','2026-12-16'),'Period totals and adjustments');
    unset($journal);

    $costs=new InventoryCostingService($access,$clock);
    foreach ($costs->register($owner) as $entry) {
        if ($entry!==$costs->item($owner,(int)$entry['item']['id'])) throw new RuntimeException('Inventory valuation mismatch');
    }
    echo "PASS Inventory valuation, movement cursor, history and version\n";
    $purchases=new PurchaseService($access,$clock);
    $weekly=new WeeklyAuditService($access,$clock);
    $housekeeping=new HousekeepingService($access,$clock);
    $handovers=new HandoverService($access,$clock);
    foreach ([
        'Purchase register'=>[$purchases->register($owner),$purchases,'root'],
        'Open weekly audits'=>[$weekly->listing($owner),$weekly,'root'],
        'Closed weekly audits'=>[$weekly->listing($owner,true),$weekly,'root'],
        'Cleaning history'=>[$housekeeping->history($owner),$housekeeping,'root'],
        'Handovers'=>[$handovers->register($owner),$handovers,'event'],
    ] as $label=>[$page,$service,$key]) {
        foreach ($page['rows'] as $row) {
            if ($row!==$service->detail($owner,(int)$row[$key]['id'])) throw new RuntimeException("Mismatch in $label");
        }
        echo "PASS $label matches original details and versions\n";
    }
    $attention=$handovers->attention($owner);
    sameProjection($handovers->attentionCount($owner),$attention['pending']+$attention['exceptions']+$attention['cash'],'Handover attention count');
    $stays=new StayService($access,$clock);
    $full=$stays->departureCases($owner);
    sameProjection($stays->unresolvedDepartureCount($owner),count(array_filter($full,static fn($case)=>!$case['resolved'])),'Unresolved departure count');
    unset($full);
    $submit=new ReflectionMethod($handovers,'buildDraft');
    sameProjection($handovers->draft($owner),$submit->invoke($handovers,$owner,true),'Handover preview matches submission including review token');
    $eligible=new ReflectionMethod($handovers,'eligible');
    $candidates=$repo->run('SELECT u.id,u.name FROM users u JOIN security_accounts a ON a.user_id=u.id WHERE a.active=1 AND u.id<>? ORDER BY u.name,u.id',[$owner])->fetchAll();
    $expected=array_values(array_filter($candidates,static fn($u)=>$eligible->invoke($handovers,(int)$u['id'])));
    sameProjection($handovers->recipients($owner),$expected,'Handover recipient order and individual access and employment checks');
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
