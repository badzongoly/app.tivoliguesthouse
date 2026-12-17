<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Domain\Finance\CashResolution;
use Tivoli\Repository\DepartureFacts;
use Tivoli\Repository\ReceiptAccounting;
use Tivoli\Repository\ReceiptReallocation;
use Tivoli\Service\AccessService;
use Tivoli\Service\ExpenseService;
use Tivoli\Service\PurchaseService;
use Tivoli\Service\StayService;
use Tivoli\Service\StockCountService;

/** Internal only. The caller owns a consistent report transaction and the owner register snapshot. */
final class Investigations
{
    public function __construct(private readonly AccessService $access, private readonly string $now) {}

    /** @param array<int,array{legacy_unknown:bool,balance:?int}>|null $activeBills Bills already read by Metrics in this transaction. */
    public function collect(int $actor, string $start, string $end, array $rows, array $cash, array $days, ?array $activeBills=null): array
    {
        if (!$this->access->repo->db->inTransaction()) {
            throw new RuntimeException('An active assurance snapshot is required.');
        }
        (new ReportService($this->access))->permit($actor);
        $rules = new InvestigationRules($this->now);
        $rules->days($days);
        $rules->money($cash,$rows,$this->movements($rows));
        $this->weekly($rules,$rows);
        $rules->register($rows);
        $this->stays($rules,$activeBills);
        $rules->references($this->incomingSources(),$start,$end);
        $this->administration($rules,$actor,$start,$end);
        $counts=[];
        foreach ($rows as $row) {
            if (!$row['resolved'] && !$row['unavailable'] && preg_match('/^stock_count:(\d+)$/D',$row['key'],$m)) {
                $counts[]=(int)$m[1];
            }
        }
        if ($counts) (new StockCountService($this->access,$this->now))->assuranceFindings($actor,$counts,$rules);
        return $rules->all();
    }

    /** Rebuild outstanding handover allocations, excluding credited, returned and superseded legs. */
    private function movements(array $rows): array
    {
        $needed=false;
        foreach ($rows as $row) {
            if (!$row['resolved'] && preg_match('/^(discrepancy|handover):[0-9]+$/D',$row['key'])) {
                $needed=true;
                break;
            }
        }
        if (!$needed) return [];
        $events=$this->access->repo->run("SELECT id,kind,target_type,target_id,amount_minor,payload
            FROM finance_events WHERE (target_type='handover' AND kind IN
            ('cash_transfer_sent','cash_transfer_acknowledged','cd_acknowledged','cd_cash_returned'))
            OR (target_type='cash_discrepancy' AND kind IN ('cd_reported','cd_reopened','cd_followup'))
            OR (target_type='cash_event' AND kind='ra_cash_view') ORDER BY id")->fetchAll();
        $context=[];
        foreach ($events as &$event) {
            $d=json_decode($event['payload'],true,512,JSON_THROW_ON_ERROR);
            unset($event['payload']);
            if ($event['kind']==='cd_reported') {
                $context['categories'][(int)$event['id']]=$d['category']??'';
                $context['sources'][(int)$event['id']]=[$d['source_type']??'',(int)($d['source_id']??0)];
            }
            if ($event['target_type']==='cash_discrepancy' && isset($d['due'])) {
                $context['followup'][(int)$event['target_id']]=$d['due'];
            }
            $event['data']=$d;
        }
        unset($event);
        $events=ReceiptReallocation::events($events);
        $index=CashResolution::index($events);
        foreach ($events as $e) {
            if ($e['kind']!=='cash_transfer_sent') continue;
            $id=(int)$e['id'];
            $position=CashResolution::position('handover',$id,(int)$e['amount_minor'],
                $index['handover'][$id]??[],$e['data']['allocations']);
            $context['transfers'][$id]=$position['available'];
        }
        return $context;
    }

    private function weekly(InvestigationRules $rules, array $rows): void
    {
        $states=[];
        foreach ($rows as $row) {
            if (!preg_match('/^expense:(\d+)$/D',$row['key'],$m) || $row['unavailable']) continue;
            $events=array_column($row['history'],'kind');
            $states[(int)$m[1]]=in_array('expense_approved',$events,true)?'approved':
                (in_array('expense_rejected',$events,true)?'rejected':'pending');
        }
        // Select only the relationships required. Leave source comments and weekly totals on the close.
        $events=$this->access->repo->run("SELECT id,kind,target_id,created_at,
            JSON_EXTRACT(payload,'$.carried') AS carried,
            JSON_EXTRACT(payload,'$.case_id') AS case_id,
            JSON_EXTRACT(payload,'$.close_id') AS close_id
            FROM finance_events WHERE target_type='period' AND target_id LIKE 'week:%'
            AND kind IN ('period_locked','period_reopened','week_case_resolved') ORDER BY id")->fetchAll();
        foreach ($events as &$e) {
            $e['data']=[
                'carried'=>json_decode($e['carried'] ?? '[]',true,512,JSON_THROW_ON_ERROR),
                'case_id'=>(int)$e['case_id'],'close_id'=>(int)$e['close_id']
            ];
        }
        unset($e);
        $rules->carries($events,$states);
    }

    private function stays(InvestigationRules $rules, ?array $activeBills): void
    {
        $repo=$this->access->repo;
        $stays=new StayService($this->access,$this->now);
        $source=DepartureFacts::source(true);
        foreach ($repo->run("SELECT b.id,b.rate_per_night,b.checkin_at,b.checkout_at,d.stay_type,d.due_at
            FROM ($source) b LEFT JOIN stay_details d ON d.booking_id=b.id
            WHERE b.operational_status='active' AND b.status='active' ORDER BY b.id")->fetchAll() as $b) {
            // Keep the original bill checks for missing rates or an unavailable metrics source.
            $rules->active($b,$activeBills[(int)$b['id']] ?? $stays->bill($b));
        }
        $reviewed=StayService::incidentalReviewedSql();
        foreach ($repo->run("SELECT q.id,q.booking_id,q.amount_minor,q.created_at,b.operational_status AS status
            FROM stay_incidentals q JOIN ($source) b ON b.id=q.booking_id
            WHERE q.status='pending' AND NOT ($reviewed) ORDER BY q.id")->fetchAll() as $i) {
            $rules->incidental($i);
        }
    }

    /** Yield original receipt order without retaining a second list of effective positions. */
    private function incomingSources(): \Generator
    {
        $repo=$this->access->repo;
        $sql='SELECT p.id,p.booking_id,p.amount,p.created_at,p.method,s.reference_no
            FROM payments p LEFT JOIN stay_receipts s ON p.id=s.payment_id
            WHERE p.id>(SELECT payment_cursor FROM finance_schema WHERE id=1) ORDER BY p.id';
        foreach (ReceiptAccounting::project($repo,$repo->run($sql)->fetchAll()) as $p) {
            $position=$p['position'];
            if (!in_array($position['method'],['cash','momo'],true) || $position['amount']<=0) continue;
            yield ['type'=>'payment','id'=>$p['id'],'booking_id'=>$p['booking_id'],
                'method'=>$position['method'],'amount_minor'=>$position['amount'],
                'date'=>substr((string)$p['created_at'],0,10),'created_at'=>$p['created_at'],'reference'=>$position['reference']??''];
        }
        $income=$repo->run("SELECT id,effective_date,created_at,JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reference')) AS reference_no
            FROM finance_events WHERE kind='income_recorded' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.method'))='momo'
            ORDER BY id");
        while ($i=$income->fetch()) {
            yield ['type'=>'income','id'=>$i['id'],'method'=>'momo','date'=>$i['effective_date'],'created_at'=>$i['created_at'],
                'reference'=>$i['reference_no']??''];
        }
    }

    private function administration(InvestigationRules $rules,int $actor,string $start,string $end): void
    {
        $repo=$this->access->repo;
        if (!(new ExpenseService($this->access))->canManage($actor)) {
            throw new \Tivoli\Security\PermissionDenied('Expense source access is required.');
        }
        (new PurchaseService($this->access,$this->now))->permit($actor);
        // Direct entry is permitted. An audit records the actor, not separate prior owner approval.
        $expenses=$repo->run("SELECT e.id,e.expense_date,e.created_at,CAST(e.amount*100 AS SIGNED) AS amount_minor
            FROM expenses e
            WHERE e.id>(SELECT expense_cursor FROM finance_schema WHERE id=1)
            AND e.expense_date BETWEEN ? AND ? AND (e.user_id IS NULL OR e.user_id<>?)
            AND NOT EXISTS (SELECT 1 FROM expense_submissions s WHERE s.expense_id=e.id AND s.status='approved')
            AND NOT EXISTS (SELECT 1 FROM finance_events f WHERE f.kind='purchase_posted' AND f.target_type='purchase'
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(f.payload,'$.expense_id')) AS UNSIGNED)=e.id)
            ORDER BY e.id",[$start,$end,$actor])->fetchAll();
        foreach ($expenses as $expense) $rules->directExpense($expense);

        $events=$repo->run("SELECT id,kind,target_type,target_id,created_at,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.request_id')) AS request_id,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.charge_type')) AS charge_type,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.source_id')) AS source_id
            FROM finance_events WHERE kind IN ('rc_posted','ec_posted','pc_posted','gc_posted')
            AND effective_date BETWEEN ? AND ? ORDER BY id",[$start,$end])->fetchAll();
        $groups=[];
        foreach ($events as $e) {
            $key=implode(':',[$e['kind'],$e['target_type'],$e['target_id']]);
            if ($e['kind']==='gc_posted') $key.=':'.$e['charge_type'].':'.$e['source_id'];
            $groups[$key][]=$e;
        }
        foreach ($groups as $group) $rules->repeated($group);
    }
}
