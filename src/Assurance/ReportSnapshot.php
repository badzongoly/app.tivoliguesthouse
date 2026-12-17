<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceService;
use Tivoli\Service\OwnerExceptionService;

/** Read the complete sources on the same connection. No account names, notes or references in the result. */
final class ReportSnapshot
{
    private array $coverage = [];

    public function __construct(private readonly AccessService $access) {}

    private function source(string $name, callable $fetch): ?array
    {
        try {
            $value = $fetch();
            $this->coverage[$name] = 'available';
            return $value;
        } catch (PermissionDenied $denied) {
            throw $denied;
        } catch (Throwable) {
            if (!$this->access->repo->db->inTransaction()) throw new RuntimeException('Lost the report snapshot.');
            $this->coverage[$name] = 'unavailable';
            return null;
        }
    }

    /** Evidence digest excludes run-specific timestamps and optional wording. */
    public static function digest(array $report): string
    {
        return hash('sha256', json_encode(array_intersect_key($report, array_flip([
            'kind','start','end','rule_version','currency','summary','days','weekly','later',
            'metrics','findings','merchant','coverage','complete',
        ])), JSON_THROW_ON_ERROR));
    }

    public function read(int $actor, array $window, ?string $run = null): array
    {
        $service = new ReportService($this->access);
        $service->permit($actor);
        $start = $window['start'];
        $end = $window['end'];
        if (ReportService::period($window['kind'], $end) !== $window) throw new RuntimeException('Invalid window.');
        $db = $this->access->repo->db;
        if ($db->inTransaction()) throw new RuntimeException('Report generation requires its own transaction.');
        $this->coverage = [];
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $now = gmdate('Y-m-d H:i:s');
            $service->permit($actor);
            $finance = new FinanceService($this->access, $now);
            $ledger = new FinanceLedger($this->access, $actor);
            $raw = $this->source('finance', fn() => $finance->summary($start, $end, $ledger));
            $summary = $raw === null ? null : self::totals($raw);
            $cash = $this->source('cash', fn() => $finance->cash($ledger));
            $days = $this->source('daily_reviews', fn() => $this->days($start, $end));
            $weekly = null;
            if ($window['kind'] === 'weekly') {
                $weekly = $this->source('weekly_review', fn() => self::week($finance->assuranceWeek($start,$ledger,$raw,$cash)));
                if ($weekly && $weekly['locked'] && !$weekly['stored']) $this->coverage['weekly_snapshot'] = 'unknown';
            }
            unset($ledger);
            $later = $this->source('later_entries', fn() => $this->later($start, $end));
            $metrics = $activeBills = null;
            if ($raw !== null && $cash !== null) {
                $metrics = $this->source('metrics', function () use ($now,$actor,$start,$end,$raw,$cash,&$activeBills) {
                    return (new Metrics($this->access, $now))->read($actor,$start,$end,$raw,$cash,$activeBills);
                });
                foreach ($metrics['coverage'] ?? [] as $name=>$status) $this->coverage['metric_'.$name] = $status;
            } else {
                $this->coverage['metrics'] = 'unavailable';
            }
            unset($raw);
            $register = $this->source('register', fn() => OwnerExceptionService::assuranceSources($this->access, $actor, $now, $cash));
            foreach ($register['coverage'] ?? [] as $name=>$status) $this->coverage['register_'.$name] = $status;
            $findings = null;
            if ($register !== null && $days !== null && $cash !== null) {
                $findings = $this->source('investigations', fn() => (new Investigations($this->access, $now))
                    ->collect($actor, $start, $end, $register['rows'], $cash, $days, $activeBills));
                foreach ($findings ?? [] as $finding) {
                    if ($finding['rule'] === 'evidence_gap') $this->coverage['case_evidence'] = 'unknown';
                }
            } else {
                $this->coverage['investigations'] = 'unavailable';
            }
            unset($register, $cash, $activeBills);
            $merchant = $this->source('merchant_reader', fn() => (new MerchantService($this->access))->report($actor, $start, $end))
                ?? ['status'=>'unavailable','reason'=>'The independent evidence could not be checked.','totals'=>null];
            if (!$db->inTransaction()) throw new RuntimeException('Snapshot ended early.');
            $coverage = $this->coverage;
            $complete = !array_diff($coverage, ['available']);
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
        $service->permit($actor);
        $report = $window + ['run_id'=>$run ?? bin2hex(random_bytes(16)),'currency'=>'GHS',
            'rule_version'=>InvestigationRules::VERSION,'as_of'=>$now,'generated_at'=>gmdate('Y-m-d H:i:s'),
            'explanation'=>(new ExplanationService())->explain([])]
            + compact('summary','days','weekly','later','metrics','findings','merchant','coverage','complete');
        $report['digest'] = self::digest($report);
        return $report;
    }

    /** Historical snapshots can lack a field. Omission must never become a fabricated zero. */
    public static function totals(array $raw): array
    {
        $totals = [];
        foreach (['room','extras','incidentals','activity','activity_advances','cost','paid_costs','cash_costs',
            'momo_costs','expenses','providers','payroll','fees','profit','refunds','unknown_departures'] as $name) {
            if (is_int($raw[$name] ?? null)) $totals[$name] = $raw[$name];
        }
        foreach (['receipts','original_receipts'] as $name) {
            if (!is_array($raw[$name] ?? null)) continue;
            $totals[$name] = [];
            foreach ($raw[$name] as $method=>$value) {
                if (!is_int($value)) throw new RuntimeException('Invalid method amount.');
                $label = in_array($method, ['cash','momo','card','bank','other'], true) ? $method : 'unknown';
                $totals[$name][$label] = ($totals[$name][$label] ?? 0) + $value;
            }
            ksort($totals[$name]);
        }
        return $totals;
    }

    private function days(string $start, string $end): array
    {
        $days = [];
        $date = new DateTimeImmutable($start, new DateTimeZone('UTC'));
        while ($date->format('Y-m-d') <= $end) {
            $days[$date->format('Y-m-d')] = ['state'=>'missing'];
            $date = $date->modify('+1 day');
        }
        $events = $this->access->repo->run("SELECT id,target_id,kind,actor_id,created_at,payload FROM finance_events
            WHERE target_type='day' AND target_id BETWEEN ? AND ? AND kind IN ('day_closed','day_reopened')
            ORDER BY id", [$start,$end]);
        while ($event = $events->fetch()) {
            $date = $event['target_id'];
            if (!isset($days[$date])) throw new RuntimeException('Unknown day key.');
            $snapshot = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR)['snapshot'] ?? [];
            $cash = $snapshot['cash_at_review'] ?? [];
            $days[$date] = [
                'state'=>$event['kind'] === 'day_closed' ? 'closed' : 'reopened',
                'actor_id'=>(int)$event['actor_id'] ?: null, 'event_id'=>(int)$event['id'], 'at'=>$event['created_at'],
                'stored'=>self::totals($snapshot),
                'cash'=>array_filter(array_intersect_key($cash, array_flip([
                    'held','in_transit','wallet_confirmed','due_through_review_date',
                ])), 'is_int'),
            ];
        }
        foreach ($days as $row) {
            if ($row['state'] !== 'missing' && empty($row['stored'])) $this->coverage['day_snapshots'] = 'unknown';
        }
        return $days;
    }

    public static function week(array $review): array
    {
        $locked = (bool)$review['close'];
        $history = [];
        $stored = $locked ? $review['snapshot'] : [];
        foreach ($review['history'] as $event) {
            $history[] = ['id'=>(int)$event['id'], 'kind'=>$event['kind'], 'actor_id'=>(int)$event['actor_id'],
                'at'=>$event['created_at'],'outcome'=>in_array($event['data']['outcome'] ?? '', ['clean','carry','open'], true)
                    ? $event['data']['outcome'] : ''];
            if (!$stored && !$locked && !empty($event['data']['snapshot'])) $stored = $event['data']['snapshot'];
        }
        $carried = [];
        foreach ($review['pending'] as $case) {
            $follow = $review['followups'][$case['id']] ?? null;
            $closed = $locked && $follow && (int)$follow['data']['close_id'] === (int)$review['close']['id']
                && (int)$follow['data']['case_id'] === (int)$case['id'];
            $carried[] = ['id'=>(int)$case['id'],'amount_minor'=>(int)$case['amount_minor'],
                'owner_id'=>isset($case['owner_id']) ? (int)$case['owner_id'] : null,'due'=>$case['due'] ?? '',
                'resolved_by'=>$closed ? (int)$follow['id'] : null];
        }
        $basis = $review['snapshot']['weekly_cash'] ?? [];
        return compact('locked','history','carried') + ['close_id'=>$locked ? (int)$review['close']['id'] : null,
            'stored'=>self::totals($stored),
            'cash'=>array_filter(array_intersect_key($basis, ['outstanding'=>true,'confirmed'=>true]),'is_int'),
            'reported_differences'=>$locked ? null : count($review['momoDifferences']),
            'pending_requests'=>$locked ? null : (int)$review['pendingRequests']];
    }

    private function later(string $start, string $end): array
    {
        $events = $this->access->repo->run("SELECT id,kind,amount_minor,effective_date,target_type,target_id,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.request_id')) request_id,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.paid_delta')) paid_delta,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.cash_delta')) cash_delta,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.momo_delta')) momo_delta,
            JSON_UNQUOTE(JSON_EXTRACT(payload,CASE WHEN kind='payroll_adjustment' THEN '$.original_cost_date'
                ELSE '$.original_activity_date' END)) original_day
            FROM finance_events WHERE effective_date>? AND kind IN
            ('rc_posted','gc_posted','ec_posted','pc_posted','payroll_adjustment','late_posting','departed_receipt_authorized')
            HAVING original_day BETWEEN ? AND ? ORDER BY id",
            [$end,$start,$end]);
        $result = [];
        while ($row = $events->fetch()) {
            $link = in_array($row['kind'], ['late_posting','departed_receipt_authorized'], true);
            $area = ['rc_posted'=>'','gc_posted'=>'charges','ec_posted'=>'expenses','pc_posted'=>'purchases'][$row['kind']] ?? null;
            $path = $row['kind'] === 'payroll_adjustment' ? 'payroll.php?page=corrections'
                : 'finance.php?page=daily&date='.$row['effective_date'];
            if ($area !== null && (int)$row['request_id']>0) {
                $path = 'financial-corrections.php?'.($area ? 'area='.$area.'&' : '').'id='.(int)$row['request_id'];
            }
            $result[] = ['id'=>(int)$row['id'],'kind'=>$row['kind'],
                'path'=>$path,
                'amount_minor'=>$link ? null : (int)$row['amount_minor'],
                'paid_minor'=>is_numeric($row['paid_delta']) ? (int)$row['paid_delta'] : null,
                'cash_delta'=>is_numeric($row['cash_delta']) ? (int)$row['cash_delta'] : null,
                'momo_delta'=>is_numeric($row['momo_delta']) ? (int)$row['momo_delta'] : null,
                'target'=>$link && in_array($row['target_type'],['payment','income','booking','expense','refund','payout'],true)
                    ? $row['target_type'].' #'.(int)$row['target_id'] : '',
                'date'=>$row['effective_date'],'original'=>$row['original_day']];
        }
        return $result;
    }
}
