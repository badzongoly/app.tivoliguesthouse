<?php
namespace Tivoli\Service;

/** Authorized current facts from existing writers; no independent approval/settlement state. */
trait OwnerExceptionFeeds
{
    private function collect():void{
        $f = new FinanceService($this->access, $this->now());
        $this->feed('journal', 'Money', true, function () use ($f) {
            $this->financeEvents = \Tivoli\Repository\ReceiptReallocation::events(
                $this->batched() ? $this->snapshotJournal() : $f->events()
            );
            $this->eventIndex = $this->sourceIndex = $this->caseEvents = [];
            $actors=[];
            foreach ($this->financeEvents as $e) {
                if ($this->register && $e['actor_id']) $actors[(int)$e['actor_id']]=true;
                $this->eventIndex[$e['target_type']][(string)$e['target_id']][] = $e;
                // Only cash origins and original purchase/provider links are looked up by event ID.
                if ((!$this->assurance && !$this->register) || in_array($e['kind'], ['income_recorded','deposit_recorded','cash_transfer_sent',
                    'purchase_requested','purchase_unapproved','provider_requested'], true)) {
                    $this->sourceIndex[(int)$e['id']] = $e;
                }
                if (isset($e['data']['case_id']) && (str_starts_with($e['kind'], 'cd_')
                    || in_array($e['kind'], ['ra_wallet_in','ra_wallet_out'], true))) {
                    $this->caseEvents[(int)$e['data']['case_id']][(int)$e['id']] = $e;
                }
            }
            foreach (array_chunk(array_keys($actors),250) as $ids) {
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $users=$this->access->repo->run("SELECT id,name FROM users WHERE id IN ($marks)",$ids);
                while($user=$users->fetch())$this->names[$user['id']]=$user['name']?:'Original Account #'.$user['id'];
            }
            $this->resolutionIndex = \Tivoli\Domain\Finance\CashResolution::index($this->financeEvents);
        });
        $this->feed('receipt_positions', 'Money', true, function () {
            $extra = $this->briefing || $this->register ? ', room.id cash_room' : '';
            $joins = $this->briefing || $this->register ? ' LEFT JOIN bookings b ON b.id=p.booking_id LEFT JOIN rooms room ON room.id=b.room_id' : '';
            $sql = "SELECT p.id,p.amount,p.method,p.created_at,s.actor_id,s.reference_no$extra FROM payments p LEFT JOIN stay_receipts s
                ON s.payment_id=p.id$joins WHERE p.id>(SELECT payment_cursor FROM finance_schema WHERE id=1)";
            $repo = $this->access->repo;
            $this->receipts = [];
            foreach (\Tivoli\Repository\ReceiptAccounting::project($repo, $repo->run($sql)->fetchAll()) as $row) {
                $this->receipts[(int)$row['id']] = $row;
            }
        });
        $this->feed('cash', 'Money', true, function () use ($f) {
            $f->permit($this->actor);
            // Never reuse a partially assembled journal. Fall back to the independent cash reader.
            $reuse = ($this->briefing || $this->register) && $this->coverage['journal'] === 'available'
                && $this->coverage['receipt_positions'] === 'available';
            $this->cash = $this->reportCash ?? ($reuse
                ? $f->briefingCash($this->actor, $this->receipts, $this->financeEvents, $this->resolutionIndex)
                : $f->cash());
            $this->reportCash = null;
            $this->deadlineIndex = [];
            foreach ($this->cash['rows'] as $row) $this->deadlineIndex[(string)$row['id']] = $row['due'];
        });
        $this->feed('discrepancy','Money',true,fn()=>$this->discrepancyFeed());
        $this->feed('cash_sources','Money',$this->coverage['cash']==='available',fn()=>$this->cashFeed());
        if ($this->batched()) $this->receipts = $this->cash = [];
        if ($this->assurance || $this->register) {
            // Only the correction link checks and recovery projection scan the journal after this point.
            $this->financeEvents = array_filter($this->financeEvents, static fn($e) => in_array($e['target_type'],
                ['receipt_correction','expense_correction','guest_charge','booking','payment'], true));
            $this->caseEvents = [];
            unset($this->eventIndex['cash_discrepancy'], $this->eventIndex['deposit']);
        }
        $this->feed('weekly','Property',$this->has('bookings.manage','rooms.manage'),fn()=>$this->weeklyFeed());
        $this->operationalFeeds();
    }

    /** Page by immutable ID inside one snapshot. Never retain two complete copies of the event payloads. */
    private function snapshotJournal(): array
    {
        $events = [];
        // The full register has no lower bound. Imported IDs can be zero or negative.
        $last = $this->briefing ? 0 : null;
        $actor = $this->register ? ',u.name actor_name' : '';
        do {
            $where = $last === null ? '' : ' WHERE f.id>?';
            $batch = $this->access->repo->run(
                'SELECT f.id,f.kind,f.actor_id,f.target_type,f.target_id,f.effective_date,f.created_at,f.amount_minor,f.payload'.$actor.
                ' FROM finance_events f JOIN users u ON u.id=f.actor_id'.$where.' ORDER BY f.id LIMIT 512',
                $last === null ? [] : [$last]
            )->fetchAll();
            foreach ($batch as $event) {
                $last = (int)$event['id'];
                // Decode every record so corrupt input still makes the source unavailable.
                $data = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR);
                if (in_array($event['target_type'], ['inventory_cost','period','day'], true)
                    || str_starts_with($event['target_type'], 'n_')) continue;
                if ($this->register) {
                    // Private payroll history has its own authorized detail reader.
                    if ($event['target_type'] === 'payroll') continue;
                    $entry = self::snapshotEvent($event, $data);
                    $entry['actor_name'] = $event['actor_name'];
                    if ($event['kind'] === 'deposit_recorded') $entry['effective_date'] = $event['effective_date'];
                    if (is_array($data)) $entry['data'] += array_intersect_key($data, ['reason'=>1,'comment'=>1,'note'=>1]);
                    $events[] = $entry;
                    continue;
                }
                // Preserve timeline metadata for assurance. Private payroll positions and the original
                // housekeeping and handover roots come from their separately authorized readers.
                if ($event['target_type'] === 'payroll' || in_array($event['kind'], ['hk_started','handover_submitted'], true)) {
                    if (!$this->assurance) continue;
                    $data = [];
                    if ($event['target_type'] === 'payroll') $event['target_id'] = rtrim($event['target_id'], ' ');
                }
                if ($event['target_type'] === 'stock_count') $data = [];
                if ($this->assurance) {
                    $events[] = self::snapshotEvent($event, $data);
                    continue;
                }
                if ($event['kind'] !== 'cost_paid') unset($event['payload']);
                $event['data'] = $data;
                $event['amount_minor'] = (int)$event['amount_minor'];
                $events[] = $event;
            }
            $more = count($batch) === 512;
            unset($batch);
        } while ($more);
        return $events;
    }
    /** Keep every timeline entry. Roots are loaded independently, and only these transitions need data. */
    private static function snapshotEvent(array $event, mixed $data): array
    {
        $kind = $event['kind'];
        if (is_array($data) && !str_starts_with($kind,'cd_') && !str_starts_with($kind,'ra_')) {
            $data = match ($kind) {
                // Keep the original accounting inputs for allocations, settlement and purchase corrections.
                'deposit_recorded','cash_transfer_sent','income_recorded','purchase_received','purchase_paid',
                'purchase_posted','pc_posted','rc_posted','wa_source','wa_assigned','wa_fault_linked' => $data,
                'rc_requested','rc_revised','ec_requested','ec_revised','gc_requested','gc_revised','pc_revised'
                    => array_intersect_key($data, ['proposal'=>true]),
                'rc_snapshot','gc_snapshot' => array_intersect_key($data, ['cursor'=>true]),
                'departure_reported' => array_intersect_key($data, ['room_cleared'=>true]),
                'departure_confirmed','departure_followup' => array_intersect_key($data, ['owner_id'=>true,'due'=>true]),
                'handover_acknowledged' => array_intersect_key($data, ['discrepancy'=>true]),
                'si_corrected' => array_intersect_key($data, ['qty_after'=>true]),
                'hk_exception_requested' => array_intersect_key($data, ['owner_authorized'=>true]),
                'hk_inspected' => array_intersect_key($data, ['decision'=>true,'self'=>true]),
                'hk_followup' => array_intersect_key($data, ['inspection_id'=>true]),
                default => [],
            };
        }
        $entry = ['id'=>$event['id'], 'kind'=>$kind, 'actor_id'=>$event['actor_id'], 'target_type'=>$event['target_type'],
            'target_id'=>$event['target_id'], 'created_at'=>$event['created_at'],
            'amount_minor'=>(int)$event['amount_minor'], 'data'=>$data];
        // PurchaseAccounting checks the original payment payload against its mirror.
        if ($kind === 'cost_paid' && $event['target_type'] === 'expense') $entry['payload'] = $event['payload'];
        return $entry;
    }
    private function deadline(array $allocations):string{
        $dues=[];foreach($allocations as $source=>$amount)if(isset($this->deadlineIndex[(string)$source]))$dues[]=$this->deadlineIndex[(string)$source];return $dues?min($dues):'';
    }
    private function discrepancyFeed():void{
        $this->journal();(new CashDiscrepancyService($this->access,$this->now()))->permit($this->actor);
        $this->roots('discrepancy','Money','cash_discrepancy',['cd_reported'],function($id,$root){
            $d=json_decode($root['payload'],true,512,JSON_THROW_ON_ERROR);$type=$d['source_type'];$sourceId=(int)$d['source_id'];$this->discrepancies[$type.':'.$sourceId]=$id;
            $source=$this->sourceBalance($type,$sourceId);$history=$this->caseEvents[$id]??[];foreach($this->history('cash_discrepancy',$id) as $e)$history[(int)$e['id']]=$e;ksort($history);$history=array_values($history);$confirmed=false;$assignee=null;$due=$type==='deposit'||$type==='handover'?$this->deadline($source['allocations']):'';
            foreach($history as $e){if($e['kind']==='cd_reopened')$confirmed=false;if(in_array($e['kind'],['cd_credit','cd_reversed','cd_acknowledged','cd_cash_returned','cd_evidence_confirmed'],true))$confirmed=true;if(isset($e['data']['assignee_id']))$assignee=(int)$e['data']['assignee_id'];if(isset($e['data']['due']))$due=$e['data']['due'];}
            $status=!$confirmed?'review_required':($source['remaining']===0?'resolved':($source['verified']>0?'partial':'open'));
            $facts=['Original Source'=>ucfirst($type).' #'.$sourceId,'Effective Source Amount'=>$this->money($source['amount']),'Verified Amount'=>$this->money($source['verified']),'Cash Returned'=>$this->money($source['returned']),'Remaining Unexplained'=>$this->money($source['remaining'])];
            return $this->row('discrepancy:'.$id,'Money','Cash & MoMo Difference','Case #'.$id.' · '.ucfirst($type).' #'.$sourceId,$this->fallbackPath('discrepancy',$id),match($status){'review_required'=>'Owner Review Required','partial'=>'Partly Verified','resolved'=>'Resolved At Source',default=>'Unresolved'},$status==='resolved',true,$assignee,$due,$source['remaining'],$facts,[$root,...$history]);
        });
    }
    private function sourceBalance(string $type,int $id):array{
        $this->journal();$allocations=[];
        if($type==='payment'){$row=$this->receipts[$id]??throw new \RuntimeException('Original activated receipt unavailable.');$amount=$row['position']['method']==='momo'?(int)$row['position']['amount']:0;$origin=(int)($row['actor_id']??0);}
        else{$row=$this->sourceIndex[$id]??throw new \RuntimeException('Original cash source unavailable.');$origin=(int)$row['actor_id'];$amount=(int)$row['amount_minor'];
            if($type==='deposit'&&$row['kind']==='deposit_recorded'||$type==='handover'&&$row['kind']==='cash_transfer_sent')$allocations=$row['data']['allocations'];
            elseif($type!=='income'||$row['kind']!=='income_recorded'||($row['data']['method']??'')!=='momo')throw new \RuntimeException('Unsupported original source.');}
        if(!$origin)throw new \RuntimeException('Original source actor requires evidence.');
        return \Tivoli\Domain\Finance\CashResolution::position($type,$id,$amount,$this->resolutionIndex[$type][(string)$id]??[],$allocations)+compact('row','amount','origin','allocations');
    }
    private function cashFeed():void{
        foreach($this->cash['rows'] as $source){
            $id=(string)$source['id'];$free=(int)array_sum($source['available']);$settled=(int)$source['outstanding']===0;
            if($free<=0&&!$settled)continue;
            $custodians=array_keys(array_filter($source['available'],fn($n)=>$n>0));$actor=count($custodians)===1?(int)$custodians[0]:null;
            $facts=$this->assurance ? [] : ['Gross Cash Receipt'=>$this->money($source['minor']),'Still Due For Full Deposit'=>$this->money($source['outstanding']),'Free Cash Still Held'=>$this->money($free),'Cash Custody'=>implode(', ',array_map(fn($a)=>$this->name((int)$a),$custodians))?:'No Free Cash Held','Deposit Rule'=>'Cash receipts are deposited in full; cash costs use separate funding.'];
            $this->add($this->row('cash:'.str_replace(':','-',$id),'Money','Cash Awaiting Full Deposit','Cash Source #'.$id,$this->path('finance.php',['page'=>'deposits'],'finance-action'),$settled?'Full Cash Deposit Confirmed':'Free Cash Still Held',$settled,false,$actor,$source['due'],$free,$facts));
        }
        foreach($this->cash['deposits'] as $id=>$root){
            if(isset($this->discrepancies['deposit:'.$id]))continue;$p=$this->cash['deposit_positions'][$id];$history=$this->history('deposit',$id);
            $this->add($this->row('deposit:'.$id,'Money','Deposit Awaiting Wallet Confirmation','Deposit #'.$id,$this->path('finance.php',['page'=>'deposits','form'=>'deposit_confirm','id'=>$id],'finance-action'),$p['remaining']===0?'Deposit Control Resolved':'Wallet Evidence Required',$p['remaining']===0,true,$this->actor,$this->deadline($root['data']['allocations']),$p['remaining'],['Original Deposit'=>$this->money($root['amount_minor']),'Verified Credit'=>$this->money($p['verified']),'Cash Returned'=>$this->money($p['returned'])],[$root,...$history]));
        }
    }
    private function weeklyFeed():void{
        $s=new WeeklyAuditService($this->access,$this->now());$s->permit($this->actor);
        if(($this->coverage['journal']??'')!=='available')throw new \RuntimeException('Audit journal unavailable.');
        $faults=[];foreach($this->access->repo->run('SELECT id,room_id,priority,status FROM stay_faults')->fetchAll() as $f)$faults[(int)$f['id']]=$f;
        $this->roots('weekly','Property','weekly_audit',['wa_created'],function($id,$root)use($faults){
            $d=json_decode($root['payload'],true,512,JSON_THROW_ON_ERROR);$source=$d['source'];$history=$this->history('weekly_audit',$id);$status='unassigned';$assignee=null;$due='';$sources=[];$bindings=[];
            // Read the same explicit state events as WeeklyAuditService::detail; all writes stay there.
            foreach($history as $e){$p=$e['data'];switch($e['kind']){case 'wa_source':$sources[]=$p['source'];if($status==='review')$status=$assignee?'assigned':'unassigned';break;case 'wa_assigned':$assignee=(int)$p['assignee'];$due=$p['due_date'];$status='assigned';break;case 'wa_done':$status='review';break;case 'wa_returned':$status='assigned';break;case 'wa_closed':$status='closed';break;case 'wa_fault_linked':$bindings[$p['source_id']]=(int)$p['fault_id'];break;}}
            $critical=false;$links=[];
            foreach($sources as $a){$links[]=['label'=>'Original '.ucfirst($a['kind']).' Audit #'.$a['source_id'],'path'=>$this->path('weekly-audits.php',['page'=>$a['kind'],'source_id'=>$a['source_id']],'audit-action')];if($a['result']!=='unsafe')continue;if($a['kind']==='area'){$critical=true;continue;}$fid=$bindings[$a['source_id']]??(int)$a['fault_id'];$f=$faults[$fid]??null;if(!$f||(string)$f['room_id']!==$a['location_id']||$f['priority']!=='Critical'||$f['status']!=='closed')$critical=true;if($f&&$f['status']!=='closed'&&$this->has('rooms.manage'))$links[]=['label'=>'Record Repair · Fault #'.$fid,'path'=>$this->path('occupancy.php',['section'=>'rooms','form'=>'repair','id'=>$fid],'stay-action')];}
            $facts=['Location'=>$source['location'],'Original Finding'=>$source['comment']?:'No Comment Recorded','Safety'=>$critical?'Linked Unsafe Finding Requires Source Review':'No Open Linked Critical Fault','Room Release'=>'Follow-up closure never changes room readiness.'];
            return $this->row('weekly:'.$id,'Property','Audit Follow-Up · '.$source['location'],'Follow-Up #'.$id,$this->fallbackPath('weekly',$id),match($status){'unassigned'=>'Needs Assignment','assigned'=>'In Progress','review'=>'Awaiting Owner Verification','closed'=>'Verified & Closed'},$status==='closed',in_array($status,['unassigned','review'],true),$assignee,$due,null,$facts,[$root,...$history],$links,$critical);
        });
    }
}
