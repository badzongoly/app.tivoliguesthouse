<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Tivoli\Domain\Finance\CashCustody;
use Tivoli\Domain\Finance\CashResolution;
use Tivoli\Domain\Stay\StayRules;
use Tivoli\Repository\ReceiptReallocation;

/** Pure projections over a consistent read. All returned amounts are integer pesewas. */
final class MetricsLedger
{
    private static function method(?string $value): string
    {
        return in_array($value,['cash','momo','card','bank','other'],true) ? $value : 'unknown';
    }

    /** Restrict report evidence maps to original receipt/account identifiers and whole pesewas. */
    public static function evidenceMap(array $map, bool $receiptKeys=false): array
    {
        $pattern = $receiptKeys ? '/^(?:income:)?[1-9][0-9]*$/D' : '/^(?:0|[1-9][0-9]*)$/D';
        foreach ($map as $key=>$amount) {
            if (!preg_match($pattern,(string)$key) || !is_int($amount) || $amount<0) {
                throw new RuntimeException('An allocation needs source review.');
            }
        }
        return $map;
    }

    /** Original lines and signed corrections by posting date; keeper links are evaluated at review time. */
    public static function collections(array $payments, array $events, string $start, string $end): array
    {
        $byMethod = array_fill_keys(['cash','momo','card','bank','other','unknown'],0);
        $legs = $delta = $advances = $recoveries = 0;
        $paymentsInPeriod = $activity = $adjustments = $keepers = $collectorUnknown = $sourcePayments = [];
        $channels = ['cash'=>0,'momo'=>0];
        foreach ($payments as $p) {
            $sourcePayments[(int)$p['id']] = true;
            $day = substr((string)$p['created_at'],0,10);
            if ($day < $start || $day > $end) continue;
            $value = StayRules::minor((string)$p['amount']);
            $byMethod[self::method($p['method'])] += $value;
            $paymentsInPeriod[] = (int)$p['id'];
            if (empty($p['actor_id'])) $collectorUnknown[] = (int)$p['id'];
            if (!empty($p['recovery_event_id'])) $recoveries += $value;
        }
        foreach ($events as $e) {
            $d = $e['data'];
            if ($e['kind']==='rc_posted' && ($d['type']??'')==='duplicate') {
                $keepers[(int)$e['target_id']] = (int)($d['keeper_id']??0);
            }
            $day = $e['effective_date'];
            if ($day < $start || $day > $end) continue;
            if ($e['kind']==='income_recorded') {
                $byMethod[self::method($d['method']??null)] += (int)$e['amount_minor'];
                $activity[] = (int)$e['id'];
                if ($d['treatment']==='advance') $advances += (int)$e['amount_minor'];
            } elseif ($e['kind']==='rc_posted') {
                $adjustments[] = (int)$e['id'];
                if (($d['actual_money_moved']??0)!==0 || $d['cash_delta']+$d['momo_delta']!==(int)$e['amount_minor']) {
                    throw new RuntimeException('Receipt correction requires a source review.');
                }
                $legs += ($d['cash_delta'] && $d['momo_delta']) ? 2 : 1;
                $delta += (int)$e['amount_minor'];
                foreach ($channels as $method=>$_) $channels[$method] += (int)$d[$method.'_delta'];
            }
        }
        $retained = [];
        foreach ($paymentsInPeriod as $id) {
            $seen = [];
            while (isset($keepers[$id])) {
                if (isset($seen[$id]) || !isset($sourcePayments[$keepers[$id]])) throw new RuntimeException('Unresolved receipt chain.');
                $seen[$id] = true;
                $id = $keepers[$id];
            }
            $retained[$id] = true;
        }
        $net = $byMethod;
        foreach ($channels as $method=>$amount) $net[$method] += $amount;
        return compact('byMethod','net','legs','delta','advances','recoveries','channels') + [
            'gross'=>array_sum($byMethod),'originals'=>count($paymentsInPeriod)+count($activity),
            'corrections'=>count($adjustments),'collections'=>count($retained)+count($activity),
            'ids'=>['payments'=>$paymentsInPeriod,'activities'=>$activity,'receipt_adjustments'=>$adjustments,
                'retained_payments'=>array_keys($retained),'unknown_collectors'=>$collectorUnknown],
        ];
    }

    /** Compare like-for-like lines, rounding first by line and then once per booking. Never reprice a sale. */
    public static function extras(array $lines): array
    {
        $line = $folio = 0;
        $fractional = $byBooking = $differences = [];
        foreach ($lines as $item) {
            $qty = StayRules::quantity((string)$item['qty']);
            $price = StayRules::minor((string)$item['unit_price']);
            $rounded = StayRules::line($qty,$price);
            $product = $qty*$price; // StayRules::line checked range before multiplication.
            if ($product%100) $fractional[] = (int)$item['id'];
            $booking = (int)$item['booking_id'];
            $byBooking[$booking] ??= ['rounded'=>0,'raw'=>0];
            $byBooking[$booking]['rounded'] += $rounded;
            $byBooking[$booking]['raw'] += $product;
            $line += $rounded;
        }
        foreach ($byBooking as $id=>$row) {
            $rounded = intdiv($row['raw']+50,100);
            $folio += $rounded;
            if ($row['rounded']!==$rounded) $differences[$id] = $row['rounded']-$rounded;
        }
        return compact('line','folio','differences','fractional');
    }

    /** Replay only evidence recorded by the selected midnight. A later correction never restates this view. */
    public static function atClose(array $payments, array $events, int $cursor, string $end): array
    {
        $events = ReceiptReallocation::events(array_values(array_filter($events,
            static fn(array $e): bool=>substr($e['created_at'],0,10)<=$end)));
        $index = CashResolution::index($events);
        $positions = $rows = $deposits = $deposit_positions = $reserved = $credited = [];
        foreach ($events as $event) {
            $data = $event['data'];
            if ($event['kind']==='rc_posted') {
                $positions[(int)$event['target_id']] = $data['after'];
            } elseif ($event['kind']==='income_recorded' && $data['method']==='cash') {
                $rows['income:'.$event['id']] = ['id'=>'income:'.$event['id'],'actor_id'=>(int)$event['actor_id'],
                    'created_at'=>$event['created_at'],'minor'=>(int)$event['amount_minor']];
            } elseif ($event['kind']==='deposit_recorded') {
                $id = (int)$event['id'];
                $deposits[$id] = $event;
                $position = CashResolution::position('deposit',$id,(int)$event['amount_minor'],
                    $index['deposit'][(string)$id]??[],$data['allocations']);
                $deposit_positions[$id] = $position;
                if (array_sum($data['allocations'])!==(int)$event['amount_minor']
                    || array_sum($position['credits'])!==$position['verified']
                    || array_sum($position['returns'])!==$position['returned']) {
                    throw new RuntimeException('Deposit evidence does not balance.');
                }
                foreach ($data['allocations'] as $source=>$value) {
                    $reserved[$source] = ($reserved[$source]??0)+$value-($position['returns'][$source]??0);
                    $credited[$source] = ($credited[$source]??0)+($position['credits'][$source]??0);
                }
            }
        }
        foreach ($payments as $p) {
            $id = (int)$p['id'];
            if ($id<=$cursor) continue;
            $position = $positions[$id]??null;
            if (($position['method']??$p['method'])!=='cash') continue;
            if (!$p['created_at']) throw new RuntimeException('An undated cash receipt cannot be placed at cutoff.');
            if (substr($p['created_at'],0,10)>$end) continue;
            $amount = $position['amount']??StayRules::minor((string)$p['amount']);
            if ($amount>0) $rows[$id] = ['id'=>$id,'actor_id'=>(int)$p['actor_id'],'created_at'=>$p['created_at'],'minor'=>$amount];
        }
        $held = $transit = $converted = $due = $overdue = 0;
        foreach ($rows as $source=>&$row) {
            $row['due'] = (new DateTimeImmutable($row['created_at'],new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
            $row['confirmed'] = $credited[$source]??0;
            $row['held'] = $row['minor']-($reserved[$source]??0);
            $row['outstanding'] = $row['minor']-$row['confirmed'];
            if ($row['held']<0 || $row['outstanding']<$row['held']) throw new RuntimeException('Invalid cash allocation.');
            $held += $row['held'];
            $transit += $row['outstanding']-$row['held'];
            $converted += $row['confirmed'];
            if ($row['due']<=$end) $due += $row['outstanding'];
            if ($row['due']<$end) $overdue += $row['outstanding'];
        }
        unset($row);
        if (array_diff_key($reserved,$rows)) throw new RuntimeException('Receipt evidence missing at cutoff.');
        $rows=array_values($rows);
        return CashCustody::apply(compact('rows','held','transit','converted','due','overdue','deposits','deposit_positions'),$events);
    }

    /** A zero-value legacy confirmation can carry non-zero allocations. Never report that as reconciled. */
    public static function cashAgrees(array $cash): bool
    {
        $held = $transit = $credited = 0;
        foreach ($cash['deposits'] as $id=>$deposit) {
            $source = (int)$deposit['amount_minor'];
            $p = $cash['deposit_positions'][$id];
            if (array_sum($deposit['data']['allocations'])!==$source || array_sum($p['credits'])!==$p['verified']
                || array_sum($p['returns'])!==$p['returned'] || array_sum($p['available'])!==$p['remaining']
                || $p['verified']+$p['returned']+$p['remaining']!==$source) return false;
            $transit += $p['remaining'];
            $credited += $p['verified'];
        }
        foreach ($cash['rows'] as $row) {
            if ($row['minor']!==$row['confirmed']+$row['outstanding'] || $row['held']>$row['outstanding']
                || $row['held']!==array_sum($row['custody'])
                || $row['held']!==array_sum($row['available'])+array_sum($row['transfer_reserved'])) return false;
            $held += $row['held'];
        }
        return $cash['held']===$held && $cash['transit']===$transit && $cash['converted']===$credited;
    }

    /** Deposit cohort uses dispatch date. Confirmation and return states use the report's read snapshot. */
    public static function deposits(array $cash, array $events, string $start, string $end): array
    {
        $gross = $fees = $confirmed = $returned = $attested = $logged = 0;
        $ids = $allocations = $confirmations = $missing = $otherDates = [];
        foreach ($events as $event) {
            if ($event['kind']==='deposit_confirmed') $confirmations[(int)$event['target_id']]=$event;
        }
        foreach ($cash['deposits'] as $id=>$deposit) {
            $date = $deposit['effective_date'];
            $value = (int)$deposit['amount_minor'];
            $entry = substr($deposit['created_at'],0,10);
            $dispatched = $date>=$start && $date<=$end;
            $recorded = $entry>=$start && $entry<=$end;
            if ($recorded) $logged += $value;
            if ($dispatched!==$recorded) $otherDates[] = (int)$id;
            if (!$dispatched) continue;
            $fee = $deposit['data']['fee']??null;
            $p = $cash['deposit_positions'][$id];
            $ids[] = (int)$id;
            $gross += $value;
            $confirmed += $p['verified'];
            $returned += $p['returned'];
            $allocations[$id] = self::evidenceMap($deposit['data']['allocations'],true);
            if (array_sum($allocations[$id])!==$value || array_sum($p['credits'])!==$p['verified']
                || array_sum($p['returns'])!==$p['returned']) {
                $missing[]=(int)$id;
                continue;
            }
            if (!is_int($fee) || $fee<0 || $fee>=$value) { $missing[]=(int)$id; continue; }
            $fees += $fee;
            if (isset($confirmations[$id])) {
                $confirmation = $confirmations[$id];
                $d = $confirmation['data'];
                if ((int)$confirmation['amount_minor']!==$value || ($d['credit_minor']??null)!==$value-$fee
                    || ($d['confirmation']??null)!=='operator_attestation') {
                    $missing[]=(int)$id;
                } else {
                    $attested += $d['credit_minor'];
                }
            }
        }
        $net = $missing ? null : $gross-$fees;
        if ($missing) $attested = $fees = null;
        return compact('gross','fees','net','confirmed','returned','attested','ids','allocations','missing','logged','otherDates');
    }
}
