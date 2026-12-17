<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Domain\Stay\StayRules as Units;

/** No database calls or text from users. A finding always leads back to an existing POS workflow. */
final class InvestigationRules
{
    use InvestigationMoney;

    public const VERSION = '2026-12-17.1';
    private array $findings = [];
    private array $carried = [];
    private readonly string $today;

    public function __construct(private readonly string $now)
    {
        $this->today = substr($now,0,10);
    }

    private function flag(
        string $rule, string $identity, string $severity, string $title, string $source, string $path,
        string $status, ?int $amount, string $responsible, string $due, string $since,
        string $check, string $clear, array $facts = []
    ): void {
        $key = hash('sha256', $rule.'|'.$identity);
        if (isset($this->findings[$key])) {
            throw new RuntimeException('An investigation source appears twice. Check the original records.');
        }
        if ($due !== '' && !preg_match('/^\d{4}-\d\d-\d\d$/D',$due)) {
            throw new RuntimeException('Invalid investigation due date.');
        }
        if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$since)) $since = '';
        $this->findings[$key] = compact('key','rule','severity','title','source','path','status',
            'responsible','due','since','check','clear','facts') + ['amount_minor'=>$amount];
    }

    public function all(): array
    {
        $rows = array_values($this->findings);
        $order = ['high'=>0,'medium'=>1,'low'=>2];
        usort($rows,static fn($a,$b) => $order[$a['severity']] <=> $order[$b['severity']]
            ?: strcmp($a['due'] ?: '9999-12-31', $b['due'] ?: '9999-12-31')
            ?: strcmp($a['since'],$b['since']) ?: strcmp($a['key'],$b['key']));
        return $rows;
    }

    public function days(array $days): void
    {
        foreach ($days as $date=>$day) {
            $state = is_array($day) ? $day['state'] : $day;
            if ($state === 'closed') continue;
            $this->flag('daily_review',$date,'medium','Daily reconciliation open','Day '.$date,
                'finance.php?page=daily&date='.$date, $state === 'reopened' ? 'Reopened' : 'No recorded close',
                null,'Finance reviewer','', is_array($day)?($day['at']??''):'',
                'Check the day’s receipts, costs and reported differences.','A reviewer records a daily close in Finance.');
        }
    }

    /** Source approval and a dated follow-up decision are separate events. */
    public function carries(array $events, array $expenseStates): void
    {
        $closed = $resolved = [];
        foreach ($events as $e) {
            $period = $e['target_id'];
            if (!preg_match('/^week:(\d{4}-\d\d-\d\d)$/D',$period,$match)) continue;
            $week = $match[1];
            if ($e['kind'] === 'period_locked') $closed[$week] = $e;
            if ($e['kind'] === 'period_reopened') unset($closed[$week]);
            if ($e['kind'] === 'week_case_resolved') {
                $resolved[$week][(int)$e['data']['close_id']][(int)$e['data']['case_id']] = true;
            }
        }
        foreach ($closed as $week=>$e) {
            $close = (int)$e['id'];
            foreach ($e['data']['carried'] ?? [] as $case) {
                $id = (int)$case['id'];
                if (isset($resolved[$week][$close][$id])) continue;
                $this->carried[$id] = true;
                $state = match($expenseStates[$id] ?? null) {
                    'approved'=>'Approved at source', 'rejected'=>'Rejected at source',
                    'pending'=>'Source decision pending', default=>'Source status unavailable'
                };
                $due = $case['due'] ?? '';
                $this->flag('weekly_carry',"$close:$id",$due !== '' && $due < $this->today ? 'high':'medium',
                    'Expense follow-up still open',"Weekly close #$close · Submission #$id",
                    'finance.php?page=weekly&start='.$week.'#weekly-exceptions',$state,
                    isset($case['amount_minor'])?(int)$case['amount_minor']:null,'Assigned reviewer',$due,$e['created_at'],
                    'Check the expense decision and the original weekly assignment.',
                    'The owner records follow-up against this close and this submission.',
                    ['Week starting'=>$week,'Amount basis'=>'Submitted value only']);
            }
        }
    }

    public function incidental(array $i): void
    {
        $id=(int)$i['id'];
        $stay=(int)$i['booking_id'];
        $departed = $i['status'] !== 'active';
        $this->flag('pending_incidental',(string)$id,$departed?'high':'medium',
            'Incidental awaits a decision',"Stay #$stay · Incidental #$id",
            "occupancy.php?booking_id=$stay&tab=bill#incidental-$id",
            $departed?'Departure recorded, review outstanding':'Pending on an active stay',
            (int)$i['amount_minor'],'Owner','',$i['created_at'],
            'Check supporting evidence. The proposed amount is excluded from charges and debt.',
            'A permitted decision or a completed owner review is recorded on the original stay.');
    }

    public function active(array $stay, array $bill): void
    {
        $id=(int)$stay['id'];
        $path="occupancy.php?booking_id=$id&tab=bill";
        $short=($stay['stay_type'] ?? '')==='short';
        $due=$short ? ($stay['due_at'] ?? '') : '';
        $late=$due!=='' && $due < $this->now;
        $amount=$bill['legacy_unknown'] ? null : (int)$bill['balance'];
        if ($amount === null || ($short && !$due)) {
            $this->flag('evidence_gap',"active:$id",'medium','Stay evidence incomplete',"Stay #$id",$path,
                $amount===null?'Original room rate unknown':'Short stay deadline unknown',
                null,'Owner','',$stay['checkin_at'],'Check the original terms and stay record.',
                'Original evidence supports a complete stay calculation.');
        }
        if (!$late && ($amount===null || $amount<=0)) return;
        $this->flag('active_balance',(string)$id,$late?'high':'medium',
            $late?'Short stay past its stated deadline':'Open stay balance',"Stay #$id",$path,
            $late?'Verify current occupancy':'Charges outstanding, including any room extras',
            $amount===null?null:max($amount,0),'Reception',substr($due,0,10),$late?$due:($stay['checkin_at']??''),
            'Check the folio, allowed room charges and actual departure. A balance can be expected during a stay.',
            'The stay is settled and within its deadline, or departure is recorded.',
            $due ? ['Short stay due (UTC)'=>$due] : []);
    }

    /** Only compare submitted count windows. A stock quantity has no monetary interpretation here. */
    public function stock(int $id,array $count): void
    {
        if ($count['blind'] || !in_array($count['status'],['submitted','disputed','recount'],true)) return;
        foreach ($count['lines'] as $extra=>$line) {
            $extra=(int)$extra;
            $uncertain=!$line['available'] || !$line['integrity'] || $line['stale'];
            if (!$line['difference'] && !$uncertain) continue;
            $this->flag($uncertain?'evidence_gap':'stock_variance',"count:$id:$extra",'medium',
                $uncertain?'Stock evidence needs review':'Count differs from expected stock',
                "Count #$id · Item #$extra","stock-counts.php?id=$id#stockcount-action",
                $uncertain?'Current comparison unavailable or stale':'Recorded quantity difference',
                null,'Stock reviewer','',$count['root']['created_at'],
                'Compare the count window, subsequent movements and any count challenge.',
                'The source count is approved, superseded or cancelled.',
                ['Expected units'=>Units::decimal((int)$line['expected']),'Counted units'=>Units::decimal((int)$line['qty']),
                 'Difference in units'=>Units::decimal((int)$line['difference']),
                 'Movement cursor'=>(string)(int)$line['window']['cursor']]);
        }
    }

    public function directExpense(array $e): void
    {
        $id=(int)$e['id'];
        $date=$e['expense_date'];
        $this->flag('approval_evidence',"direct:$id",'low','Separate expense approval absent',"Expense #$id",
            "expenses.php?start=$date&end=$date",'Permitted direct entry without a linked submission or purchase',
            (int)$e['amount_minor'],'Owner','',$e['created_at'],
            'Check any separate authorisation and actual payment evidence. Direct posting is permitted.',
            'This is a period evidence check. Retain the source and verify the approval separately.');
    }

    public function repeated(array $group): void
    {
        if (count($group)<2) return;
        $last=end($group);
        $area=match($last['kind']){
            'rc_posted'=>'', 'gc_posted'=>'charges','ec_posted'=>'expenses','pc_posted'=>'purchases'
        };
        $path='financial-corrections.php?'.($area ? 'area='.$area.'&':'').'id='.(int)$last['request_id'];
        $ids=array_map('intval',array_column($group,'id'));
        $this->flag('correction_review','posted:'.implode('-', $ids),'medium','Repeated adjustments on one source',
            'Posting #'.(int)$last['id'],$path,'Multiple corrections posted in this period',
            null,'Owner','',$group[0]['created_at'],
            'Verify the original, every linked adjustment and any separate refund. Corrections can be legitimate.',
            'This period check remains with the history. Confirm the sequence using the source evidence.',
            ['Posting IDs'=>implode(', ',$ids),'Movement of money'=>'None implied by these adjustments']);
    }

    /** Map open register keys only. Never copy user-entered titles, paths, comments or names. */
    public function register(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['resolved'] || in_array($row['category'],['Payroll','Property'],true)) continue;
            $key=$row['key'];
            if (!preg_match('/^([a-z_]+):([0-9]+)$/D',$key,$match)) continue;
            $type=$match[1]; $id=(int)$match[2];
            if (in_array($type,['cash','deposit','handover','discrepancy','stock_count'],true)) continue;
            if ($type==='expense' && isset($this->carried[$id])) continue;
            $path='owner-exceptions.php?key='.rawurlencode($key);
            $due=$row['due'] ?? '';
            $history=$row['history'] ?? [];
            $since=$history ? end($history)['at'] : '';
            $role=($row['decision']??false)?'Owner':'Source reviewer';
            if ($type==='recovery') {
                $unknown=!empty($row['unavailable']) || in_array($row['state'],['Original Bill Requires Evidence','Departure Snapshot Requires Evidence'],true);
                $amount=$unknown?null:$row['amount_minor'];
                $this->flag($unknown?'evidence_gap':'unpaid_departure',$key,'high',
                    $unknown?'Departure evidence incomplete':($amount>0?'Departure with a balance due':'Departure follow-up'),
                    "Stay #$id","occupancy.php?booking_id=$id&tab=bill",
                    $unknown?'Balance not established':($amount<0?'Guest credit for review':($amount>0?'Receivable outstanding':'Owner review pending')),
                    $amount,$role,$due,$since,'Check the departure record, any later receipts and the current balance.',
                    'The original departure workflow confirms resolution.');
                continue;
            }
            [$rule,$label]=match($type){
                'receipt_correction'=>['correction_review','Receipt correction'],
                'expense_correction'=>['correction_review','Expense correction'],
                'purchase_correction'=>['correction_review','Purchase correction'],
                'guest_charge'=>['correction_review','Charge correction'],
                'expense'=>['approval_evidence','Expense submission'],
                'purchase'=>['source_review','Purchase'],
                'provider'=>['source_review','Provider request'],
                'stock_issue'=>['source_review','Stock issue'],
                default=>[null,null]
            };
            if (!$rule) continue;
            $purchaseGap=$type==='purchase' && in_array('purchase_unapproved',array_column($history,'kind'),true)
                && !in_array('purchase_posted',array_column($history,'kind'),true);
            if ($purchaseGap) $rule='approval_evidence';
            $this->flag($rule,$key,'medium',"$label needs review","$label #$id",$path,
                $purchaseGap?'No prior approval linked':($role==='Owner'?'Decision or evidence pending':'Awaiting source follow-up'),
                $type==='expense'?$row['amount_minor']:null,$role,$due,$since,
                'Open the original workflow and check current evidence before deciding.',
                'The original workflow records the decision or completes the outstanding action.');
        }
    }
}
