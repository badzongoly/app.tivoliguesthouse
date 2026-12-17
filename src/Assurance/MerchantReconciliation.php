<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

/** Compares evidence, never posts or verifies payments. All minor amounts are GHS pesewas. */
final class MerchantReconciliation
{
    private const ZERO = [
        'pos_minor'=>0, 'pos_fees_minor'=>0, 'pos_net_minor'=>0,
        'credited_minor'=>0, 'fees_minor'=>0, 'reversed_minor'=>0, 'net_minor'=>0,
    ];

    /** Only compare covered dates. A missing statement is not evidence that a credit is missing. */
    public static function compare(array $pos, array $history, string $start, string $end): array
    {
        MerchantStatement::checkDay($start);
        MerchantStatement::checkDay($end);
        $utc = new DateTimeZone('UTC');
        $count = (new DateTimeImmutable($start,$utc))->diff(new DateTimeImmutable($end,$utc))->days + 1;
        if ($start>$end || $count>366) throw new UnexpectedValueException('Invalid merchant comparison period.');
        $coverage = $groups = $seen = [];
        foreach ($history as $day=>$statement) {
            if ($day<$start || $day>$end) continue;
            $coverage[$day] = ['event_id'=>$statement['id'],'digest'=>$statement['digest'],'rows'=>count($statement['rows'])];
            foreach ($statement['rows'] as $line) {
                $groups[self::key($line['reference'],$line['evidence'])]['merchant'][] = $line;
            }
        }
        $covered = count($coverage);
        $base = ['days_expected'=>$count,'days_covered'=>$covered,'statements'=>$coverage];
        if (!$covered) return $base + ['status'=>'unavailable','reason'=>'No synthetic statement for this period.',
            'totals'=>null, 'proposals'=>[], 'findings'=>[]];

        foreach ($pos as $source) {
            if (!isset($coverage[$source['day']])) continue;
            $id = $source['id'];
            if (isset($seen[$id]) || !preg_match('/^(payment|deposit|income):[1-9]\d*$/D',$id)
                || !is_int($source['amount']) || $source['amount']<=0 || !is_int($source['fee'])
                || $source['fee']<0 || $source['fee']>=$source['amount']) {
                throw new UnexpectedValueException('Invalid or duplicate POS source.');
            }
            $seen[$id] = true;
            $groups[self::key($source['reference'],$id)]['pos'][] = $source;
        }
        $totals = self::ZERO;
        $proposals = $findings = [];
        foreach ($groups as $key=>$rows) {
            $result = self::group($rows['pos'] ?? [],$rows['merchant'] ?? [],str_starts_with($key,'missing:'));
            foreach (self::ZERO as $field=>$_) {
                $totals[$field] += $result[$field];
                if (!is_int($totals[$field])) throw new UnexpectedValueException('Unsupported merchant total.');
            }
            if ($result['status']==='proposed') $proposals[] = $result;
            else $findings[] = $result;
        }
        $totals += ['exceptions'=>count($findings),'proposed'=>count($proposals)];
        return $base + compact('totals','proposals','findings') + [
            'status'=>$covered===$count ? 'synthetic' : 'partial',
            'reason'=>'Synthetic inbound evidence only. Totals cover imported days. Review proposals separately from POS status.',
        ];
    }

    private static function key(string $ref,string $fallback): string
    {
        $ref = trim($ref);
        return $ref==='' ? 'missing:'.$fallback : 'reference:'.strtoupper($ref);
    }

    /** One reference group, one presentation of the amount. Never pick an arbitrary candidate. */
    private static function group(array $pos, array $merchant, bool $missing): array
    {
        $amounts = self::ZERO;
        $credits = 0;
        foreach ($pos as $row) {
            $amounts['pos_minor'] += $row['amount'];
            $amounts['pos_fees_minor'] += $row['fee'];
        }
        foreach ($merchant as $row) {
            if ($row['kind']==='CREDIT') {
                ++$credits;
                $amounts['credited_minor'] += $row['amount'];
                $amounts['fees_minor'] += $row['fee'];
            } else {
                $amounts['reversed_minor'] += $row['amount'];
            }
        }
        $amounts['pos_net_minor'] = $amounts['pos_minor'] - $amounts['pos_fees_minor'];
        $amounts['net_minor'] = $amounts['credited_minor'] - $amounts['fees_minor'] - $amounts['reversed_minor'];
        $issues = [];
        if ($missing) $issues[] = 'missing_reference';
        if (count($pos)>1 || $credits>1) $issues[] = 'ambiguous_reference';
        if ($amounts['reversed_minor']>0) $issues[] = 'reversal';
        if (!$pos) $issues[] = 'merchant_only';
        if (!$merchant) $issues[] = 'pos_only';
        if (count($pos)===1 && $credits===1 && !$amounts['reversed_minor']) {
            if ($pos[0]['day']!==$merchant[0]['day']) $issues[] = 'date_mismatch';
            if ($amounts['credited_minor']<$amounts['pos_minor']) $issues[] = 'partial_credit';
            if ($amounts['credited_minor']>$amounts['pos_minor']) $issues[] = 'excess_credit';
            if ($amounts['fees_minor']!==$amounts['pos_fees_minor']) $issues[] = 'fee_mismatch';
        }
        return $amounts + [
            'status'=>$issues[0] ?? 'proposed','issues'=>$issues,
            'source_ids'=>array_column($pos,'id'),'evidence_ids'=>array_column($merchant,'evidence'),
            'days'=>array_values(array_unique(array_column([...$pos,...$merchant],'day'))),
        ];
    }
}
