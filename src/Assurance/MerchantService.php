<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Repository\ReceiptAccounting;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceService;

/** Synthetic evidence only. No path here posts a financial event or changes a POS decision. */
final class MerchantService
{
    private const STREAM = 'merchant_statement';

    public function __construct(private readonly AccessService $access) {}

    private function permit(int $actor): void
    {
        if (!(new FinanceService($this->access))->canPostLate($actor)
            || !in_array('payments.view',$this->access->repo->privileges($actor),true)
            || !(new \Tivoli\Service\ReminderSources($this->access,gmdate('Y-m-d H:i:s'),[]))->active($actor)) {
            throw new PermissionDenied('The designated finance owner must have current payment access.');
        }
    }

    /** Intake is a dedicated opt-in CLI job. Keep the unmodified statement inside the encrypted journal. */
    public function import(int $actor, string $statement): array
    {
        if (PHP_SAPI!=='cli' || getenv('TIVOLI_TEST_MODE')!=='1'
            || getenv('TIVOLI_ASSURANCE_MERCHANT_INTAKE')!=='synthetic') {
            throw new PermissionDenied('Synthetic statement intake is disabled.');
        }
        SyntheticGuard::verify($this->access);
        $new = MerchantStatement::parse($statement);
        return $this->access->transaction(function () use ($actor,$statement,$new) {
            $this->permit($actor);
            $journal = new Journal($this->access);
            $history = MerchantStatement::history($journal->events(self::STREAM));
            $prior = MerchantStatement::replay($history,$new);
            $id = $prior ?? $journal->append($actor,self::STREAM,hash('sha256','synthetic:'.$new['day']),[
                'statement'=>$statement,
            ]);
            return ['id'=>$id,'day'=>$new['day'],'rows'=>count($new['rows']),'replayed'=>$prior!==null];
        });
    }

    /** Reads within the caller's consistent snapshot. Evidence and POS coverage are different measures. */
    public function report(int $actor, string $start, string $end): array
    {
        $unavailable = MerchantReconciliation::compare([],[],$start,$end);
        if (getenv('TIVOLI_TEST_MODE')!=='1') {
            return ['reason'=>'No approved merchant source. POS differences reflect reports only.'] + $unavailable;
        }
        if (!$this->access->repo->db->inTransaction()) throw new RuntimeException('An owner report snapshot is required.');
        SyntheticGuard::verify($this->access);
        $this->permit($actor);
        $history = MerchantStatement::history((new Journal($this->access))->events(self::STREAM));
        $days = array_filter(array_keys($history),static fn($day)=>$day>=$start && $day<=$end);
        if (!$days) return $unavailable;
        $result = MerchantReconciliation::compare($this->sources($days),$history,$start,$end);
        return ['basis'=>'Current post-activation MoMo receipts and gross cash deposits by activity date. Transfers are not sales.'] + $result;
    }

    /** Never export names, notes, account identifiers or references. Corrections change the proposed candidate only. */
    private function sources(array $days): array
    {
        $repo = $this->access->repo;
        $late = $recovery = $sources = [];
        $cursor = $repo->run('SELECT payment_cursor FROM finance_schema WHERE id=1')->fetchColumn();
        if ($cursor === false || $cursor === null) throw new RuntimeException('Finance activation unavailable.');

        $dates = $repo->run("SELECT id,kind,target_type,target_id,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.original_activity_date')) original_day
            FROM finance_events WHERE (kind='late_posting' AND target_type IN ('payment','income'))
            OR kind='departed_receipt_authorized' ORDER BY id");
        while ($event = $dates->fetch()) {
            $day = (string)$event['original_day'];
            MerchantStatement::checkDay($day);
            if ($event['kind']==='departed_receipt_authorized') $recovery[$event['id']] = $day;
            else $late[$event['target_type'].':'.$event['target_id']] = $day;
        }
        $rows = $repo->run('SELECT p.id,p.method,p.amount,p.created_at,p.recovery_event_id,s.reference_no
            FROM payments p LEFT JOIN stay_receipts s ON s.payment_id=p.id WHERE p.id>? ORDER BY p.id',[(int)$cursor])->fetchAll();
        foreach (ReceiptAccounting::project($repo,$rows) as $row) {
            $position = $row['position'];
            if ($position['method']!=='momo' || $position['amount']===0) continue;
            $id = 'payment:'.$row['id'];
            $day = $row['recovery_event_id']!==null
                ? ($recovery[$row['recovery_event_id']] ?? throw new RuntimeException('Recovery evidence unavailable.'))
                : ($late[$id] ?? substr((string)$row['created_at'],0,10));
            MerchantStatement::checkDay($day);
            if (!in_array($day,$days,true)) continue;
            $sources[] = compact('id','day') + ['reference'=>$position['reference'],'amount'=>$position['amount'],'fee'=>0];
        }
        $events = $repo->run("SELECT id,kind,effective_date,amount_minor,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reference')) reference_no,
            JSON_UNQUOTE(JSON_EXTRACT(payload,'$.fee')) fee
            FROM finance_events WHERE kind='deposit_recorded' OR
            (kind='income_recorded' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.method'))='momo') ORDER BY id");
        while ($row = $events->fetch()) {
            $deposit = $row['kind']==='deposit_recorded';
            $id = ($deposit?'deposit:':'income:').$row['id'];
            $day = $late[$id] ?? $row['effective_date'];
            MerchantStatement::checkDay($day);
            if (!in_array($day,$days,true)) continue;
            if ($deposit && !preg_match('/^\d{1,12}$/D',(string)$row['fee'])) {
                throw new RuntimeException('Deposit fee evidence unavailable.');
            }
            $sources[] = compact('id','day') + ['reference'=>$row['reference_no'] ?? '',
                'amount'=>(int)$row['amount_minor'],'fee'=>$deposit?(int)$row['fee']:0];
        }
        return $sources;
    }
}
