<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use RuntimeException;
use Tivoli\Domain\Stay\StayRules;
use Tivoli\Repository\DepartureFacts;
use Tivoli\Repository\DepartureRevenue;
use Tivoli\Repository\OwnerGuestBalances;
use Tivoli\Service\AccessService;
use Tivoli\Service\InventoryCostingService;
use Tivoli\Service\StayService;

/** Owner-local report projection. Never send these rows, source ids or custody maps to the model. */
final class Metrics
{
    private array $rows = [], $coverage = [], $amounts = [], $counts = [], $ids = [], $custody = [];
    private string $review, $log, $start, $end, $from, $until;

    public function __construct(private readonly AccessService $access, private readonly string $now) {}

    /** Caller owns the repeatable-read transaction for summary, cash, source checks and all other feeds. */
    public function read(int $actor, string $start, string $end, array $summary, array $cash): array
    {
        $repo = $this->access->repo;
        if (!$repo->db->inTransaction()) throw new LogicException('A report snapshot is required.');
        (new ReportService($this->access))->permit($actor);
        $zone = new DateTimeZone('UTC');
        foreach ([$start,$end] as $day) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d',$day,$zone);
            if (!$date || $date->format('Y-m-d')!==$day) throw new LogicException('Invalid reporting date.');
        }
        if ($start>$end || $end>=substr($this->now,0,10) || $summary['start']!==$start || $summary['end']!==$end) {
            throw new LogicException('A matching completed reporting window is required.');
        }
        $this->rows = $this->coverage = $this->amounts = $this->counts = $this->ids = $this->custody = [];
        $this->start = $start;
        $this->end = $end;
        $this->from = $start.' 00:00:00';
        $this->until = $date->modify('+1 day')->format('Y-m-d H:i:s');
        $this->review = $start===$end ? 'finance.php?page=daily&date='.$end : 'finance.php?page=weekly&start='.$start;
        $this->log = 'finance.php?page=payments&start='.$start.'&end='.$end;
        $payments = $repo->run('SELECT p.id,p.booking_id,p.amount,p.created_at,p.method,p.recovery_event_id,s.actor_id
            FROM payments p LEFT JOIN stay_receipts s ON s.payment_id=p.id ORDER BY p.id')->fetchAll();
        $events = $repo->run("SELECT id,kind,target_type,target_id,amount_minor,effective_date,actor_id,payload,created_at
            FROM finance_events WHERE kind IN ('income_recorded','income_completed','rc_posted','rc_snapshot','gc_posted',
            'gc_snapshot','departure_reported','departure_retracted','incident_room_revenue','deposit_recorded','deposit_confirmed','ra_cash_view',
            'cash_transfer_sent','cash_transfer_acknowledged','cd_credit','cd_acknowledged','cd_reversed','cd_cash_returned',
            'ra_wallet_in','ra_wallet_out','cost_paid','ec_posted','pc_posted','payroll_adjustment') ORDER BY id")->fetchAll();
        foreach ($events as &$event) {
            $event['data'] = json_decode($event['payload'],true,512,JSON_THROW_ON_ERROR);
            unset($event['payload']);
        }
        unset($event);
        $this->collections($summary,$payments,$events);
        $this->charges($summary);
        $this->costs($actor,$summary,$events);
        $this->balances($events);
        $this->positions($cash,$payments,$events);
        return ['rows'=>$this->rows,'coverage'=>$this->coverage,'amounts'=>$this->amounts,'counts'=>$this->counts,
            'source_ids'=>$this->ids,'custody'=>$this->custody];
    }

    private function add(string $label, string $value, string $source, ?string $path=null): void
    {
        $path ??= $this->review;
        $this->rows[] = compact('label','value','source','path');
    }

    private static function money(?int $minor): string
    {
        return $minor===null ? 'Unknown' : 'GHS '.StayRules::decimal($minor);
    }

    private function amount(string $key, string $label, ?int $value, string $source, ?string $path=null): void
    {
        $this->amounts[$key] = $value;
        $this->add($label,self::money($value),$source,$path);
    }

    private static function refs(string $subject, array $ids): string
    {
        if (!$ids) return $subject.' (none)';
        return $subject.' #'.implode(', #',array_slice($ids,0,4)).(count($ids)>4?' and '.(count($ids)-4).' more':'');
    }

    private function check(string $key, bool $match, string $label): void
    {
        $this->coverage[$key] = $match ? 'available' : 'unavailable';
        if (!$match) $this->add($label,'Review required','The sources disagree. Do not rely on this total.');
    }

    private function collections(array $s, array $payments, array $events): void
    {
        $book = MetricsLedger::collections($payments,$events,$this->start,$this->end);
        $this->ids = $book['ids'];
        $this->counts = array_intersect_key($book,array_flip(['originals','collections','corrections','legs']));
        $this->ids['undated_payments'] = [];
        foreach ($payments as $p) if (!$p['created_at']) $this->ids['undated_payments'][] = (int)$p['id'];
        $this->counts['undated'] = count($this->ids['undated_payments']);
        $this->counts['unknown_collectors'] = count($book['ids']['unknown_collectors']);
        $this->amount('gross','Original collections',$book['gross'],$book['originals'].' original entries, including advances',$this->log);
        $this->add('Distinct linked collections',(string)$book['collections'],'Current keeper links for these entries. Independent settlement is unverified.',$this->log);
        $this->amount('receipt_delta','Receipt corrections',$book['delta'],
            $book['corrections'].' changes, '.$book['legs'].' accounting rows. No money moved.',$this->log.'&direction=adjustment');
        $this->amount('receipts','Recorded after corrections',array_sum($book['net']),'Before refunds, including advances',$this->log);
        $expected = array_fill_keys(array_keys($book['net']),0);
        $original = $expected;
        foreach ($s['original_receipts'] as $method=>$value) $original[isset($original[$method])?$method:'unknown'] += $value;
        foreach ($s['receipts'] as $method=>$value) $expected[isset($expected[$method])?$method:'unknown'] += $value;
        $this->check('receipt_totals',$expected===$book['net'] && $original===$book['byMethod']
            && $book['corrections']===$s['receipt_adjustments']['count']
            && $book['advances']===$s['activity_advances'] && $s['receipt_adjustments']['delta']===$book['delta'],'Receipt reconciliation');
        foreach ($book['net'] as $method=>$value) {
            $this->amounts['original_'.$method] = $book['byMethod'][$method];
            $this->amounts['net_'.$method] = $value;
            if (!$value && !$book['byMethod'][$method] && !in_array($method,['cash','momo'],true)) continue;
            $label = $method==='momo' ? 'MoMo' : ucfirst($method);
            $this->add($label.' after corrections',self::money($value),
                'Originally '.self::money($book['byMethod'][$method]).($method==='momo'?'. Recorded success is not independent merchant evidence.':''),
                'owner_reports.php?view=cash&start='.$this->start.'&end='.$this->end.'&method='.$method);
        }
        $this->amount('recoveries','Later receipts on departed stays',$book['recoveries'],'Already in collections',$this->log);
        $this->amount('advances','New activity advances',$book['advances'],'Already in collections. Earned on completion.','finance.php?page=income');
        $this->amount('refunds','Recorded refunds',$s['refunds'],'Actual returns recorded separately from credits',$this->log.'&direction=outgoing');
        $refunds = ['cash'=>0,'momo'=>0,'unknown'=>0];
        foreach ($s['refund_methods'] as $key=>$value) $refunds[isset($refunds[$key])?$key:'unknown'] += $value;
        foreach ($refunds as $key=>$value) {
            $this->amounts['refund_'.$key] = $value;
            if ($value) $this->add($key==='unknown'?'Refund method unknown':'Refund via '.($key==='momo'?'MoMo':$key),self::money($value),
                $key==='unknown'?'Historical payment method unavailable':'Included in recorded refunds',$this->log.'&direction=outgoing');
        }
        $this->check('refund_totals',array_sum($refunds)===$s['refunds'],'Refund reconciliation');
        $this->coverage['payment_methods'] = $refunds['unknown'] || $book['byMethod']['unknown'] ? 'unknown' : 'available';
        foreach (['undated_payments'=>'Undated receipts outside all periods','unknown_collectors'=>'Receipts without a known collector'] as $key=>$label) {
            $this->coverage[$key] = $this->ids[$key] ? 'unknown' : 'available';
            if ($this->ids[$key]) $this->add($label,(string)count($this->ids[$key]),self::refs('Payment',$this->ids[$key]),$this->log);
        }
    }

    private function charges(array $s): void
    {
        $repo = $this->access->repo;
        $range = [$this->from,$this->until];
        $roomSource = DepartureRevenue::sql(true);
        $rooms = $repo->run("SELECT d.booking_id,d.room_minor,d.is_adjustment,
            CASE WHEN r.id IS NULL THEN 'unlinked' WHEN LOWER(TRIM(r.name))='service' OR LOWER(TRIM(r.type))='service'
            THEN 'service' ELSE 'standard' END classification
            FROM ($roomSource) d LEFT JOIN bookings b ON b.id=d.booking_id LEFT JOIN rooms r ON r.id=b.room_id
            WHERE d.posting_at>=? AND d.posting_at<? ORDER BY d.booking_id,d.is_adjustment,d.posting_at",$range)->fetchAll();
        $totals = ['standard'=>0,'service'=>0,'unlinked'=>0];
        $this->ids['service'] = $this->ids['standard'] = $this->ids['unlinked'] = [];
        foreach ($rooms as $entry) {
            $totals[$entry['classification']] += (int)$entry['room_minor'];
            $this->ids[$entry['classification']][] = (int)$entry['booking_id'];
        }
        $this->check('room_totals',array_sum($totals)===$s['room'] && !$this->ids['unlinked'],'Departure detail');
        $this->amount('room','Room charges, Finance scope',$s['room'],'Departure postings, reviewed incidents and adjustments');
        $roomPath = $this->start===$this->end?'owner_reports.php?view=daily&detail=room-charges&end='.$this->end:$this->review;
        $this->amount('owner_rooms','Room charges excluding Service',$totals['standard'],'Owner Reports scope',$roomPath);
        if ($this->ids['service']) {
            $this->amount('service_rooms','Service included only in Finance',$totals['service'],self::refs('Stay',$this->ids['service']),
                'occupancy.php?booking_id='.$this->ids['service'][0].'&tab=bill');
        } else $this->amounts['service_rooms'] = 0;
        $lines = $repo->run('SELECT id,booking_id,qty,unit_price FROM booking_extras WHERE created_at>=? AND created_at<? ORDER BY id',$range)->fetchAll();
        $extras = MetricsLedger::extras($lines);
        $this->ids['extras'] = array_map('intval',array_column($lines,'id'));
        $this->ids['fractional_extras'] = $extras['fractional'];
        $this->counts['extra_lines'] = count($lines);
        $this->coverage['fractional_extras'] = $extras['fractional'] ? 'unknown' : 'available';
        $extraPath = 'owner_reports.php?view=extras&start='.$this->start.'&end='.$this->end;
        $this->amount('extras','Extras after corrections',$s['extras'],count($lines).' sales, rounded per line, plus posted adjustments',$extraPath);
        $this->check('extras_totals',$extras['line']+$s['charge_adjustments']['extras']===$s['extras'],'Extras detail');
        $this->amounts['extras_original'] = $extras['line'];
        $this->amounts['extras_grouped'] = $extras['folio'];
        $this->amounts['rounding_difference'] = $extras['line']-$extras['folio'];
        foreach ($extras['differences'] as $booking=>$delta) {
            $this->add('Line less booking rounding',self::money($delta),'Stay #'.$booking.' (same period lines only)','occupancy.php?booking_id='.$booking.'&tab=bill');
        }
        if ($extras['fractional']) $this->add('Fractional pesewa lines',(string)count($extras['fractional']),self::refs('Sale',$extras['fractional']).'. Original prices retained.',$extraPath);
        if (count($lines)>500) $this->add('Legacy sales export','Limited to 500','Full total above includes every sale.',$extraPath);
        $this->amount('incidentals','Approved incidentals',$s['incidentals'],'Approval date plus posted adjustments');
        $this->amount('activity','Earned activities',$s['activity'],'Completed services including prior advances','finance.php?page=income');
        $this->amount('charge_delta','Charge corrections included',$s['charge_adjustments']['total'],
            $s['charge_adjustments']['count'].' adjustments, separate from refunds','financial-corrections.php?area=charges');
        $this->ids['unknown_departures'] = array_map('intval',$repo->run("SELECT b.id FROM bookings b WHERE b.status='checked_out'
            AND b.checkout_at>=? AND b.checkout_at<? AND NOT EXISTS(SELECT 1 FROM stay_departures d WHERE d.booking_id=b.id)
            AND NOT EXISTS(SELECT 1 FROM finance_events f WHERE f.kind='departure_reported' AND f.target_type='booking'
            AND f.target_id=CAST(b.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci) ORDER BY b.id",$range)->fetchAll(\PDO::FETCH_COLUMN));
        $this->counts['unknown_departures'] = count($this->ids['unknown_departures']);
        $this->coverage['departure_snapshots'] = $this->ids['unknown_departures'] ? 'unknown' : 'available';
        $this->check('departure_count',$this->counts['unknown_departures']===$s['unknown_departures'],'Departure coverage');
        if ($this->ids['unknown_departures']) $this->add('Departures without saved charges',(string)$this->counts['unknown_departures'],
            self::refs('Stay',$this->ids['unknown_departures']).'. Amount unknown.','occupancy.php?booking_id='.$this->ids['unknown_departures'][0].'&tab=bill');
        $this->ids['incidentals'] = array_map('intval',$repo->run("SELECT id FROM stay_incidentals WHERE status='approved'
            AND reviewed_at>=? AND reviewed_at<? ORDER BY id",$range)->fetchAll(\PDO::FETCH_COLUMN));
        $this->ids['refunds'] = array_map('intval',$repo->run('SELECT id FROM stay_refunds WHERE created_at>=? AND created_at<? ORDER BY id',$range)->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function costs(int $actor, array $s, array $events): void
    {
        $paid = $costDelta = $payoutDelta = 0;
        foreach ($events as $e) {
            if ($e['effective_date']<$this->start || $e['effective_date']>$this->end) continue;
            if ($e['kind']==='cost_paid') $paid += (int)$e['amount_minor'];
            if (in_array($e['kind'],['ec_posted','pc_posted','payroll_adjustment'],true)) {
                $payoutDelta += (int)$e['data']['paid_delta'];
                $costDelta += $e['kind']==='payroll_adjustment' ? (int)$e['amount_minor'] : (int)$e['data']['cost_delta'];
            }
            if (in_array($e['kind'],['gc_posted','income_completed','incident_room_revenue','ec_posted','pc_posted'],true)) {
                $this->ids[$e['kind']][] = (int)$e['id'];
            }
        }
        $this->ids['expenses'] = array_map('intval',$this->access->repo->run('SELECT id FROM expenses WHERE expense_date BETWEEN ? AND ? ORDER BY id',
            [$this->start,$this->end])->fetchAll(\PDO::FETCH_COLUMN));
        $this->amount('expenses','Posted expense register',$s['expenses'],'Incurred date with signed amendments','finance.php?page=expenses');
        $this->amount('fees','Recognised deposit fees',$s['fees'],'Confirmed fees on the deposit business date','finance.php?page=deposits');
        $this->amount('cost','All costs incurred',$s['cost'],'Expenses, service providers, staff costs and fees');
        $this->amount('cost_delta','Cost corrections included',$costDelta,'Changes in reported cost, without a new payment');
        $this->amount('original_payouts','Original recorded cost payments',$paid,'Excludes refunds and deposits',$this->log.'&direction=outgoing');
        $this->amount('payout_delta','Payout recording changes',$payoutDelta,'Correction entries only',$this->log.'&direction=adjustment');
        $this->amount('paid_costs','Cost payments after corrections',$s['paid_costs'],'Separate from costs incurred',$this->log);
        $this->check('payouts',$paid+$payoutDelta===$s['paid_costs'],'Cost payment reconciliation');
        $this->amount('profit','Management profit estimate',$s['profit'],'Posted charges and earned activities less incurred costs. Inventory purchases may precede sales.');
        $costing = (new InventoryCostingService($this->access,$this->now))->period($actor,$this->start,$this->end,$s['profit']);
        $this->coverage['inventory_costs'] = $costing['complete'] ? 'available' : 'unknown';
        $this->amount('stock_profit','Inventory-adjusted estimate',$costing['complete'] ? $costing['profit'] : null,
            ($costing['complete']?'Cost coverage complete.':'Incomplete inventory costs. Missing costs are not zero.')
            .' Link opens the weekly profit view.','finance.php?page=profit&start='.$this->start);
    }

    private function balances(array $events): void
    {
        $repo = $this->access->repo;
        $stay = new StayService($this->access,$this->now);
        $active = $departed = $activeCredit = $departedCredit = 0;
        $this->ids['active_debt'] = $this->ids['departed_debt'] = $this->ids['unknown_rates'] = $this->ids['provisional'] = [];
        $bookings = $repo->run("SELECT b.id,b.status,b.checkin_at,b.checkout_at,b.rate_per_night
            FROM bookings b WHERE b.status='active' AND NOT (".DepartureFacts::reported('b').") ORDER BY b.id")->fetchAll();
        foreach ($bookings as $b) {
            if ($b['rate_per_night']===null) { $this->ids['unknown_rates'][] = (int)$b['id']; continue; }
            $bill = $stay->bill($b,$this->now);
            if ($bill['balance']>0) $this->ids['active_debt'][] = (int)$b['id'];
            $active += max(0,$bill['balance']);
            $activeCredit += max(0,-$bill['balance']);
        }
        $retracted = [];
        foreach ($events as $e) if ($e['kind']==='departure_retracted') $retracted[(int)$e['target_id']] = true;
        foreach (OwnerGuestBalances::read($repo,$events) as $b) {
            if (isset($b['report']['id'],$retracted[(int)$b['report']['id']]) && !$b['frozen']) continue;
            if (!empty($b['unavailable']) || !$b['frozen']) {
                $this->ids['provisional'][] = (int)$b['id'];
                continue;
            }
            if ($b['rate_per_night']===null) { $this->ids['unknown_rates'][]=(int)$b['id']; continue; }
            if ($b['balance']>0) $this->ids['departed_debt'][]=(int)$b['id'];
            $departed += max(0,$b['balance']);
            $departedCredit += max(0,-$b['balance']);
        }
        $this->coverage['guest_balances'] = $this->ids['provisional'] || $this->ids['unknown_rates'] ? 'unknown' : 'available';
        $this->amount('active_debt','Known active balances now',$active,self::refs('Stay',$this->ids['active_debt']),'occupancy.php');
        $this->amount('departed_debt','Known departed debt now',$departed,self::refs('Stay',$this->ids['departed_debt']),'occupancy.php?section=departures');
        $this->amount('guest_credits','Guest credits now',$activeCredit+$departedCredit,'Kept separate from debt','occupancy.php');
        foreach (['provisional'=>'Unresolved departure evidence','unknown_rates'=>'Missing rate evidence'] as $key=>$name) {
            if ($this->ids[$key]) $this->add($name,(string)count($this->ids[$key]),self::refs('Stay',$this->ids[$key]).'. Excluded from known amounts.','occupancy.php?booking_id='.$this->ids[$key][0].'&tab=bill');
        }
    }

    private function positions(array $cash, array $payments, array $events): void
    {
        $path = 'finance.php?page=deposits';
        $cursor = $this->access->repo->run('SELECT payment_cursor FROM finance_schema WHERE id=1')->fetchColumn();
        if ($cursor===false) throw new RuntimeException('Cash control is not active.');
        $this->counts['payment_cursor'] = (int)$cursor;
        $this->ids['pre_cursor_cash'] = [];
        foreach ($payments as $p) {
            if ($p['id']<=$cursor && $p['method']==='cash' && $p['created_at']>=$this->from && $p['created_at']<$this->until) {
                $this->ids['pre_cursor_cash'][] = (int)$p['id'];
            }
        }
        $this->coverage['custody_history'] = $this->ids['pre_cursor_cash'] ? 'unknown' : 'available';
        if ($this->ids['pre_cursor_cash']) $this->add('Cash before tracking',(string)count($this->ids['pre_cursor_cash']),
            self::refs('Payment',$this->ids['pre_cursor_cash']).'. Custody unknown.',$path);
        try {
            $past = MetricsLedger::atClose($payments,$events,(int)$cursor,$this->end);
            $this->coverage['cutoff_cash'] = 'available';
        } catch (RuntimeException) {
            $past = null;
            $this->coverage['cutoff_cash'] = 'unavailable';
        }
        $this->amount('cutoff_due','Due through '.$this->end,$past['due']??null,'End of selected period, using only records posted by then',$path);
        $this->amount('cutoff_held','Held at period end',$past['held']??null,'Tracked cash only, before subsequent transfers',$path);
        $this->amount('cutoff_transit','In transit at period end',$past['transit']??null,'Dispatched and awaiting credit at cutoff',$path);
        $agrees = MetricsLedger::cashAgrees($cash);
        $this->check('cash_reconciliation',$agrees,'Cash allocations');
        $this->amount('held','Sales cash held now',$cash['held'],'All tracked periods. Expenses are funded separately. No physical count inferred.',$path);
        $this->amount('reserved','Of held, reserved now',array_sum(array_column($cash['custodians'],'reserved')),'Awaiting handover acknowledgement',$path);
        $this->amount('transit','In transit now',$agrees ? $cash['transit'] : null,'All periods. Also included in outstanding cash.',$path);
        $dated = $agrees;
        foreach ($cash['rows'] as $r) if (!$r['created_at'] && $r['outstanding']) $dated = false;
        $this->amount('due_today','Due today',$dated ? $cash['due']-$cash['overdue'] : null,'Following calendar day, including dispatched amounts',$path);
        $this->amount('overdue','Overdue now',$dated ? $cash['overdue'] : null,'Part of tracked outstanding cash, not an additional loss',$path);
        $this->amount('outstanding','Total outstanding now',$agrees ? $cash['transit']+$cash['held'] : null,'All tracked cash held or in transit, counted once',$path);
        $this->coverage['custodians'] = 'available';
        foreach ($cash['rows'] as $r) {
            if (!$r['created_at'] || empty($r['actor_id'])) $this->coverage['custodians'] = 'unknown';
            if (!$r['outstanding'] && ($r['created_at']<$this->from || $r['created_at']>=$this->until)) continue;
            $this->custody['receipts'][(string)$r['id']] = ['recorder'=>(int)$r['actor_id']?:null,'due'=>$r['created_at']?$r['due']:null,
                'amount'=>$r['minor'],'holders'=>MetricsLedger::evidenceMap($r['custody']),
                'reserved'=>MetricsLedger::evidenceMap($r['transfer_reserved']),'confirmed'=>$agrees ? $r['confirmed'] : null];
        }
        foreach ($cash['custodians'] as $id=>$p) {
            if (!$p['held']) continue;
            $this->add('Current holder '.($id?'#'.(int)$id:'unknown'),self::money($p['held']),
                self::money($p['reserved']).' reserved for handover. Original recorder retained.',$path);
        }
        $dep = MetricsLedger::deposits($cash,$events,$this->start,$this->end);
        $this->ids['deposits'] = $dep['ids'];
        $this->ids['uncertain_deposits'] = $dep['missing'];
        $this->ids['deposit_date_differences'] = $dep['otherDates'];
        $this->custody['allocations'] = $dep['allocations'];
        $this->coverage['deposit_evidence'] = $dep['missing'] ? 'unknown' : 'available';
        $this->amount('gross_deposits','Gross deposits dispatched',$dep['gross'],self::refs('Deposit',$dep['ids']).'. Internal transfers by deposit date.',$path);
        $this->amounts['logged_deposits'] = $dep['logged'];
        if ($dep['otherDates']) $this->add('Payment Log transfers by entry date',self::money($dep['logged']),
            self::refs('Deposit',$dep['otherDates']).'. Entry and deposit fall in different periods.',$this->log.'&direction=transfer');
        $this->amount('dispatch_fees','Fees stated at dispatch',$dep['fees'],'Recognised separately on confirmation',$path);
        $this->amount('expected_credit','Expected net wallet credit',$dep['net'],'Gross less stated fees',$path);
        $this->amount('attested_credit','Operator-attested net credit',$dep['attested'],'Attestation at confirmation, without independent merchant verification',$path);
        if ($dep['missing']) $this->add('Deposits needing evidence',(string)count($dep['missing']),self::refs('Deposit',$dep['missing']),$path);
        $this->amount('confirmed_deposits','Confirmed gross obligation',$dep['missing'] ? null : $dep['confirmed'],'Current credited gross amount for the selected deposits',$path);
        $this->amount('returned','Cash returned to custody',$dep['returned'],'Already reflected in current holdings',$path);
    }
}
