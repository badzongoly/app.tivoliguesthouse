<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Domain\Stay\StayRules as Units;

/** Reuse the POS allocation projections. Never add overlapping balance views together. */
trait InvestigationMoney
{
    private array $reportedReceipts=[];

    private static function ghs(int $value): string
    {
        return 'GHS '.Units::decimal($value);
    }

    private static function historyStart(array $row): string
    {
        $events=$row['history'] ?? [];
        return $events ? $events[array_key_last($events)]['at'] : '';
    }

    private static function deadline(array $allocations,array $dueByReceipt): string
    {
        $earliest=null;
        foreach ($allocations as $source=>$value) {
            if ($value<=0) continue;
            if (!isset($dueByReceipt[$source])) return '';
            $date=$dueByReceipt[$source];
            if ($earliest===null || $date<$earliest) $earliest=$date;
        }
        return $earliest ?? '';
    }

    public function money(array $cash, array $rows, array $context=[]): void
    {
        $cases=[];
        $handovers=[];
        $dueByReceipt=[];
        foreach ($cash['rows'] ?? [] as $r) {
            if ($r['created_at']) $dueByReceipt[$r['id']]=$r['due'];
        }
        foreach ($rows as $row) {
            if ($row['resolved'] || !empty($row['unavailable'])) continue;
            if (preg_match('/^handover:(\d+)$/D',$row['key'],$match)) {
                $handovers[(int)$match[1]]=$row;
                continue;
            }
            if (!preg_match('/^discrepancy:(\d+)$/D',$row['key'],$match)) continue;
            $case=(int)$match[1];
            [$type,$id]=$context['sources'][$case]??['',0];
            if (!in_array($type,['deposit','handover','payment','income'],true) || $id<1
                || !is_int($row['amount_minor']??null) || $row['amount_minor']<0) {
                throw new RuntimeException('Unknown difference source. Review the register before using this report.');
            }
            if (isset($cases[$type][$id])) throw new RuntimeException('Multiple difference cases for one source.');
            $cases[$type][$id]=$case;
            if (in_array($type,['payment','income'],true)) $this->reportedReceipts[$type][$id]=true;
            $facts=[];
            $category=$context['categories'][$case]??'';
            if (in_array($category,['short','delayed','failed','reversed','disputed'],true)) {
                $facts['Reported issue']=ucfirst($category);
            }
            foreach (['Effective Source Amount','Verified Amount','Cash Returned'] as $label) {
                $value=$row['facts'][$label] ?? '';
                if (preg_match('/^GHS [0-9]+\.[0-9]{2}$/D',$value)) $facts[$label]=$value;
            }
            $amount=$row['amount_minor'];
            $rule=match($type){'handover'=>'handover','deposit'=>'cash_deposit',default=>'momo_difference'};
            $state='Reported difference, evidence pending';
            foreach ($row['history'] as $event) {
                $state=match($event['kind']) {
                    'cd_reopened'=>'Reopened for evidence review',
                    'cd_reversed'=>'Reversal recorded',
                    'cd_credit'=>'Partial credit recorded',
                    'cd_acknowledged'=>'Partly acknowledged',
                    'cd_cash_returned'=>'Cash partly returned',
                    default=>null
                };
                if ($state!==null) break;
            }
            $state ??= 'Reported difference, evidence pending';
            if ($amount===0) $state='Reopened at zero or awaiting evidence review';
            if ($type==='deposit' && isset($cash['deposits'][$id])) {
                $p=$cash['deposit_positions'][$id];
                if ($p['remaining']!==$amount) throw new RuntimeException('Deposit and case balances disagree.');
                $facts += self::depositFacts($cash['deposits'][$id],$p);
            }
            if ($type==='handover') $facts['Custody']='Unacknowledged allocations remain reserved';
            $due=$context['followup'][$case]??'';
            if ($due!=='' && !preg_match('/^\d{4}-\d\d-\d\d$/D',$due)) throw new RuntimeException('Invalid case date.');
            if ($due!=='') $facts['Case follow-up due']=$due;
            if ($type==='handover' || $type==='deposit') {
                $allocations=$type==='handover'?($context['transfers'][$id]??[]):($cash['deposit_positions'][$id]['available']??[]);
                $deadline=self::deadline($allocations,$dueByReceipt);
                if ($amount>0) $facts['Earliest outstanding deposit due']=$deadline?:'Unknown';
                if ($deadline!=='' && (!$due || $deadline<$due)) $due=$deadline;
            }
            $this->flag($rule,'case:'.$case,'high',match($rule) {
                    'handover'=>'Cash handover under review','cash_deposit'=>'Deposit difference',default=>'Reported MoMo difference'
                },"Case #$case · ".ucfirst($type)." #$id","finance.php?page=discrepancies&id=$case#discrepancy-action",
                $state,$amount,isset($row['responsible_id'])?'Assigned reviewer':'Owner',$due,self::historyStart($row),
                $type==='handover'?'Check transfer allocations and acknowledgement by the named recipient.':
                    'Compare the original record and credits with independent evidence. The unexplained amount is not a proven shortfall.',
                'The original case has no residual and its review is complete.',$facts);
        }

        foreach ($cash['rows'] ?? [] as $r) {
            $id=(string)$r['id'];
            if (!preg_match('/^(income:)?[0-9]+$/D',$id)) throw new RuntimeException('Unknown cash source.');
            $due=$r['created_at'] ? $r['due'] : '';
            $free=array_sum($r['available']);
            $pending=array_sum($r['transfer_reserved']);
            if ($free+$pending!==array_sum($r['custody'])) throw new RuntimeException('Cash reservations do not reconcile.');
            if ($free<=0) continue;
            $late=$due!=='' && $due<$this->today;
            $source=str_starts_with($id,'income:') ? 'Income #'.substr($id,7) : 'Receipt #'.$id;
            $origin=(int)($r['actor_id'] ?? 0);
            $holders=array_keys(array_filter($r['available'],static fn($n)=>$n>0));
            $custody= !$origin || in_array(0,$holders,true) ? 'Custody evidence incomplete'
                : (count($holders)>1 ? 'Shared after transfer'
                : ((int)$holders[0]===$origin ? 'Original recorder' : 'Recipient after transfer'));
            $this->flag('cash_deposit','receipt:'.$id,$late?'high':($due==='' || $due===$this->today?'medium':'low'),
                $late?'Cash deposit overdue':'Cash awaiting deposit',$source,'finance.php?page=deposits',
                $late?'Past the next-day deadline':($due===''?'Original date unknown':($due===$this->today?'Due today':'Due next calendar day')),
                $free,$origin?'Current custodian':'Owner',$due,$r['created_at']??'',
                'Check handover and deposit evidence. The amount is free cash still held in the POS.',
                'All free allocations are dispatched. Confirmation remains a separate check.',
                ['Current holder'=>$custody,'Effective receipt'=>self::ghs((int)$r['minor']),
                 'Reserved for handover'=>self::ghs($pending)]);
        }
        foreach ($cash['deposits'] ?? [] as $id=>$d) {
            $p=$cash['deposit_positions'][$id];
            if (isset($cases['deposit'][$id]) || !$p['remaining']) continue;
            $due=self::deadline($p['available'],$dueByReceipt);
            $late=$due!=='' && $due<$this->today;
            $this->flag('cash_deposit','deposit:'.$id,$late?'high':'medium','Deposit awaiting confirmation',
                "Deposit #$id","finance.php?page=deposits&form=deposit_confirm&id=$id#finance-action",
                $late?'Confirmation overdue':'In transit',(int)$p['remaining'],'Finance reviewer',$due,$d['created_at']??'',
                'Check independent wallet evidence against the expected credit after the fee.',
                'The deposit is accounted for by confirmation or a documented return.',self::depositFacts($d,$p));
        }
        foreach ($handovers as $id=>$row) {
            if (isset($cases['handover'][$id])) continue;
            $cashTransfer=$row['amount_minor']!==null;
            $due=$cashTransfer ? self::deadline($context['transfers'][$id]??[],$dueByReceipt) : '';
            $disputed=in_array($row['state'],['Disputed','Exception'],true);
            $late=$due!=='' && $due<$this->today;
            $this->flag('handover','handover:'.$id,$late||$disputed?'high':'medium',
                $cashTransfer?'Cash transfer outstanding':'Shift handover outstanding',"Handover #$id",
                "handover.php?id=$id".($cashTransfer?'#handover-owner-review':''),$disputed?'Disputed':($late?'Deposit deadline passed':'Awaiting acknowledgement'),
                $row['amount_minor'],$disputed?'Owner':'Named recipient',$due,self::historyStart($row),
                $cashTransfer?'Check the reserved amount and the recipient’s acknowledgement. The original deposit deadline still applies.'
                    :'Check acknowledgement and any documented discrepancy.',
                'The original handover is acknowledged or its difference is accounted for.');
        }
    }

    private static function depositFacts(array $d,array $p): array
    {
        $fee=(int)$d['data']['fee'];
        $gross=(int)$d['amount_minor'];
        $expected=$gross-$fee;
        $allocated=(int)$p['verified'];
        // A fee-bearing ordinary confirmation retires the gross obligation but credits only net.
        $credit=$allocated===$gross ? $expected : $allocated;
        return ['Gross deposit'=>self::ghs($gross),'Fee'=>self::ghs($fee),
            'Expected wallet credit'=>self::ghs($expected),'Recorded wallet credit'=>self::ghs($credit),
            'Confirmation basis'=>!$allocated?'No current credit evidence':(!empty($p['touched'])?'Discrepancy evidence':'Operator attestation'),
            'Returned cash'=>self::ghs((int)$p['returned'])];
    }

    /** Effective incoming references only. An optional blank is never itself a failed payment. */
    public function references(iterable $sources, string $start, string $end): void
    {
        $groups=[];
        $blanks=[];
        $sameSecond=[];
        foreach ($sources as $s) {
            $date=$s['date'];
            $inPeriod=$date>=$start && $date<=$end;
            $momo=($s['method']??'momo')==='momo';
            if (!$inPeriod && !$momo) continue;
            $key=($s['type']==='payment'?'Receipt':'Income').' #'.(int)$s['id'];
            if ($inPeriod) {
                $path=$s['type']==='payment' ? 'occupancy.php?booking_id='.(int)$s['booking_id'].'&tab=payments#stay-bill'
                    : 'finance.php?page=income';
            }
            $value=trim((string)$s['reference']);
            if ($inPeriod && $s['type']==='payment' && !empty($s['created_at']) && ($s['amount_minor']??0)>0) {
                $identity=implode(':',[(int)$s['booking_id'],$s['method'],$s['amount_minor'],$s['created_at']]);
                $sameSecond[$identity][$key]=['path'=>$path,'blank'=>$value==='','at'=>$s['created_at']];
            }
            if (!$momo) continue;
            if ($value==='') {
                if ($inPeriod && !isset($this->reportedReceipts[$s['type']][(int)$s['id']])) {
                    $blanks[$key]=[$path,$s['created_at'] ?? ''];
                }
                continue;
            }
            // A single historical reference only needs its source ID. Expand the group on a match.
            $hash=hash('sha256',mb_strtolower($value,'UTF-8'),true);
            if (!$inPeriod && !isset($groups[$hash])) {
                $groups[$hash]=$key;
                continue;
            }
            if (is_string($groups[$hash]??null)) $groups[$hash]=[$groups[$hash]=>null];
            $groups[$hash][$key]=$inPeriod ? [$path,$s['created_at']??''] : null;
        }
        foreach ($sameSecond as $group) {
            if (count($group)<2 || !in_array(true,array_column($group,'blank'),true)) continue;
            $ids=array_keys($group); sort($ids,SORT_STRING);
            foreach ($ids as $key) unset($blanks[$key]);
            $first=reset($group);
            $this->flag('duplicate_receipt',implode('|',$ids),'medium','Similar entries in the same second',
                implode(', ',$ids),$first['path'],'Same stay, amount and method with incomplete references',
                null,'Owner','',$first['at'],
                'Compare collection evidence and legitimate split payments. No entry is removed or combined.',
                'This period check clears if the effective entries no longer meet the matching criteria.');
        }
        foreach ($blanks as $key=>[$path,$at]) {
            $this->flag('reference_gap',$key,'low','Optional MoMo reference absent',$key,$path,
                'Recorded as successful',null,'Finance reviewer','',$at,
                'Use other evidence if a comparison is needed. A missing reference alone does not establish a failure.',
                'Period information only. No routine matching or new receipt is required.');
        }
        foreach ($groups as $group) {
            if (is_string($group) || count($group)<2) continue;
            $selected=array_filter($group);
            if (!$selected) continue;
            $ids=array_keys($group); sort($ids,SORT_STRING);
            [$path,$at]=reset($selected);
            $this->flag('duplicate_reference',implode('|',$ids),'medium','Repeated MoMo reference',
                implode(', ',$ids),$path,'Possible duplicate or shared reference',null,'Owner','',$at,
                'Compare each listed original with independent evidence. A repeated reference is a candidate only.',
                'This period check clears if the effective records no longer share a reference.');
        }
    }
}
