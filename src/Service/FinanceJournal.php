<?php
declare(strict_types=1);

namespace Tivoli\Service;

use RuntimeException;
use Tivoli\Repository\AccessRepository;

/** Internal projections for a single finance view. Never store in the session or reuse for a command. */
final class FinanceJournal
{
    private function __construct(private readonly AccessService $access, private readonly array $movements) {}

    /** Includes every event consumed by cash custody, reallocations, reconciliation and period totals. */
    public static function affectsTotals(string $kind): bool
    {
        return str_starts_with($kind,'cd_') || str_starts_with($kind,'ra_') || in_array($kind,[
            'income_recorded','income_completed','request_approved','cost_paid',
            'deposit_recorded','deposit_confirmed','receipt_matched',
            'cash_transfer_sent','cash_transfer_acknowledged',
        ],true);
    }

    /** Decode even excluded rows. Corrupt evidence must fail before any partial results are returned. */
    private static function scan(AccessRepository $repo, bool $paged): \Generator
    {
        $last=null;
        do {
            $query=$repo->run('SELECT f.*,u.name actor_name FROM finance_events f JOIN users u ON u.id=f.actor_id'
                .($last===null?'':' WHERE f.id>?').' ORDER BY f.id'.($paged?' LIMIT 512':''),
                $last===null?[]:[$last]);
            $n=0;
            while ($row=$query->fetch()) {
                ++$n;
                $last=(int)$row['id'];
                $row['data']=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
                $row['amount_minor']=(int)$row['amount_minor'];
                yield $row;
            }
        } while ($paged && $n===512);
    }

    /** Outside a report snapshot preserve the original single-statement view, including actor and payload. */
    public static function movements(AccessRepository $repo): array
    {
        $rows=[];
        foreach (self::scan($repo,false) as $row) {
            if (self::affectsTotals($row['kind'])) $rows[]=$row;
        }
        return $rows;
    }

    /** Project only the rows this tab needs. Check payroll relationships before paging the activity list. */
    public static function forPage(AccessService $access, int $actor, string $page, string $form, int $selected,
        int $requested, array &$display, array &$pager): self
    {
        if (!$access->repo->db->inTransaction()) throw new RuntimeException('Finance snapshot required.');
        $finance=new FinanceService($access);
        $finance->permit($actor,in_array($page,['expenses','payroll','revenue','profit','activity'],true),$page==='payroll');
        $admin=$finance->isAdmin($actor);
        $owner=$finance->canPostLate($actor);
        $salary=$admin && in_array('hr.salary',$access->repo->privileges($actor),true);
        $kinds=match($page) {
            'deposits'=>['deposit_recorded'],
            'income'=>['income_recorded','income_completed'],
            'expenses'=>['cost_paid'],
            'providers','payroll'=>['provider_requested','payroll_requested','request_approved','request_rejected','cost_paid'],
            'daily'=>['day_closed','day_reopened'],
            'profit'=>['period_locked','period_reopened','review_action'],
            default=>[],
        };
        $movements=$rows=$privateRequests=$payouts=$owned=[];
        foreach (self::scan($access->repo,true) as $row) {
            $kind=$row['kind'];
            if (self::affectsTotals($kind)) $movements[]=$row;
            $type=$row['target_type'];
            if (str_starts_with($kind,'cd_') || str_starts_with($kind,'ra_') || str_starts_with($kind,'gc_')
                || str_starts_with($kind,'pc_') || $kind==='payroll_adjustment'
                || in_array($type,['payroll','receipt_correction','expense_correction'],true)) continue;
            if (!$owner && in_array($type,['inventory_cost','handover','purchase','stock_count','housekeeping'],true)) continue;
            if ($admin && !$owner && (($row['data']['workflow']??'')==='weekly_reconciliation'||$kind==='week_case_resolved')) continue;
            if (!$salary) {
                if ($kind==='payroll_requested') { $privateRequests[(string)$row['id']]=true; continue; }
                if ($kind==='cost_paid' && $type==='request') $payouts[(string)$row['id']]=$row['target_id'];
            }
            if (!$admin && (int)$row['actor_id']===$actor && in_array($kind,['deposit_recorded','provider_requested','income_recorded'],true)) {
                $owned[(string)$row['id']]=true;
            }
            if ($page!=='activity' && !in_array($kind,$kinds,true) && !($form!=='' && (int)$row['id']===$selected)) continue;
            // Keep the original encoded body only until the authorized window is known.
            unset($row['data']);
            $rows[]=$row;
        }
        if (!$salary || !$admin) {
            $rows=array_values(array_filter($rows,static function(array $row) use ($privateRequests,$payouts,$owned,$admin): bool {
                $type=$row['target_type'];
                $target=$row['target_id'];
                if (($type==='request' && isset($privateRequests[$target]))
                    || ($type==='payout' && isset($payouts[$target],$privateRequests[$payouts[$target]]))) return false;
                return $admin || isset($owned[(string)$row['id']]) || (isset($owned[$target])
                    && in_array($type,['deposit','request','income'],true)
                    && in_array($row['kind'],['deposit_confirmed','request_approved','request_rejected','cost_paid','income_completed','receipt_matched'],true));
            }));
        }
        $pager=[];
        if ($page==='activity') {
            $count=count($rows);
            $pages=max(1,intdiv($count+49,50));
            $current=max(1,min($pages,$requested));
            // An authorized form link must keep its source evidence even when newer events have arrived.
            if ($form!=='' && $selected>0) {
                foreach ($rows as $offset=>$row) {
                    if ((int)$row['id']===$selected) { $current=1+intdiv($count-1-$offset,50); break; }
                }
            }
            $end=$count-($current-1)*50;
            $rows=array_slice($rows,max(0,$end-50),min(50,$end));
            $pager=compact('count','pages','current');
        }
        foreach ($rows as &$event) {
            $event['data']=json_decode($event['payload'],true,512,JSON_THROW_ON_ERROR);
            unset($event['payload']);
            if ($owner) continue;
            unset($event['data']['snapshot']['stock_costing']);
            if ($event['kind']==='cost_paid' && (isset($event['data']['purchase_id']) || isset($event['data']['provider_source_id']))) {
                $event['data']=array_intersect_key($event['data'],array_flip(['purchase_id','provider_source_id','method','cash_funding']));
                $event['data']['private_details']='Purchase / provider evidence is restricted to the requester and designated owner.';
            }
        }
        unset($event);
        $display=$rows;
        return new self($access,$movements);
    }

    public function events(AccessService $access): array
    {
        if ($access!==$this->access || !$access->repo->db->inTransaction()) throw new RuntimeException('Finance snapshot ended.');
        return $this->movements;
    }
}
