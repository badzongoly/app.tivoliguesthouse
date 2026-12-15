<?php
if(!defined('TIVOLI_PURCHASE_CORRECTIONS')){http_response_code(403);exit;}
require_once dirname(__DIR__).'/bootstrap/stays.php';
use Tivoli\Service\PurchaseCorrectionService;use Tivoli\Service\FinanceAttachment;use Tivoli\Domain\Stay\StayRules as R;
$s=new PurchaseCorrectionService(access_service());$actor=(int)$user['id'];$owner=$s->owner($actor);$id=max(0,filter_var($_GET['id']??0,FILTER_VALIDATE_INT)?:0);$sourceId=max(0,filter_var($_GET['source_id']??0,FILTER_VALIDATE_INT)?:0);$sourceType=is_string($_GET['source_type']??null)?$_GET['source_type']:'';$page=is_string($_GET['page']??null)?$_GET['page']:'sources';if(!in_array($page,['sources','requests','review','log','notice'],true))$page='sources';$form=is_string($_GET['form']??null)?$_GET['form']:'';$before=max(0,filter_var($_GET['before']??0,FILTER_VALIDATE_INT)?:0);
$values=$_SERVER['REQUEST_METHOD']==='POST'?array_filter($_POST,'is_string'):[];$operationKey=$_SERVER['REQUEST_METHOD']==='POST'?($values['operation_key']??''):bin2hex(random_bytes(16));$error='';$case=null;$source=null;$rows=[];$next=0;$files=[];
try{
 $s->permit($actor);
 if($_SERVER['REQUEST_METHOD']==='POST'){access_check_csrf();$input=$values;if(isset($_FILES['evidence_file'])&&($_FILES['evidence_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)$input['_evidence']=FinanceAttachment::uploaded($_FILES['evidence_file']);$action=$values['action']??'';if($action==='return'&&($values['owner_decision']??'')==='reject')$action='reject';$out=$s->execute($actor,$action,$input,$operationKey);$_SESSION['pc_notice']='Linked action recorded.';header('Location: '.pc_url($out['id']?['id'=>$out['id']]:['source_type'=>$out['source_type'],'source_id'=>$out['source_id']]).'#purchase-correction-action');exit;}
 $data=access_service()->transaction(function()use($s,$actor,$owner,$id,$sourceId,$sourceType,$page,$before,$form){
  if($id){$c=$s->detail($actor,$id);if($page==='notice'&&$c['status']!=='posted')throw new RuntimeException('Only posted corrections have adjustment notices.');if($form==='revise'&&($c['status']!=='returned'||(int)$c['root']['actor_id']!==$actor))throw new \Tivoli\Security\PermissionDenied('Only requester may revise a returned correction.');return ['case'=>$c,'source'=>$c['live']];}
  if($sourceId)return ['source'=>$s->source($actor,$sourceType,$sourceId)];
  if($page!=='sources')return $s->register($actor,$page,$before);
  $r=access_service()->repo;$where=$owner?'':' AND e.actor_id=?';$params=$owner?[]:[$actor];if($before){$where.=' AND e.id<?';$params[]=$before;}$rows=$r->run("SELECT e.id,e.kind,e.actor_id,e.created_at,u.name actor_name,e.payload FROM finance_events e JOIN users u ON u.id=e.actor_id WHERE ((e.kind IN ('purchase_requested','purchase_unapproved') AND EXISTS(SELECT 1 FROM finance_events p WHERE p.kind='purchase_posted' AND p.target_type='purchase' AND p.target_id=CAST(e.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)) OR (e.kind='provider_requested' AND EXISTS(SELECT 1 FROM finance_events p WHERE p.kind='request_approved' AND p.target_type='request' AND p.target_id=CAST(e.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)))".$where.' ORDER BY e.id DESC LIMIT 51',$params)->fetchAll();$more=count($rows)>50;if($more)array_pop($rows);return ['rows'=>$rows,'next'=>$more?(int)end($rows)['id']:0];
 });extract($data,EXTR_OVERWRITE);access_service()->audit($actor,'purchase_correction.viewed','purchase_correction',$id?(string)$id:null,'succeeded',['page'=>$page]);
}catch(Throwable $e){$error=access_error($e);http_response_code($e instanceof \Tivoli\Security\PermissionDenied||http_response_code()===403?403:($e instanceof PDOException?503:400));if(!in_array(http_response_code(),[403,503],true))try{if($id){$case=$s->detail($actor,$id);$source=$case['live'];}elseif($sourceId)$source=$s->source($actor,$sourceType,$sourceId);}catch(Throwable $ignored){}
}
if($case)foreach(array_merge([$case['root']],$case['history']) as $e)if(FinanceAttachment::available(access_service(),'purchasecorrection',(int)$e['id']))$files[(int)$e['id']]=true;
$notice=$_SESSION['pc_notice']??'';unset($_SESSION['pc_notice']);
function pc_url(array $q=[]):string{return access_url('financial-corrections.php?'.http_build_query(['area'=>'purchases']+$q));}
function pc_money(int $n):string{return ($n<0?'-':'').'GHS '.R::decimal(abs($n));}
function pc_fields(string $action):void{global $operationKey,$case,$source;foreach(['csrf'=>access_csrf(),'operation_key'=>$operationKey,'action'=>$action]+($case?['id'=>(string)$case['root']['id'],'version'=>$case['version']]:[])+($source?['source_type'=>$source['source_type'],'source_id'=>(string)$source['source_id'],'source_token'=>$source['token']]:[]) as $k=>$v)echo '<input type="hidden" name="'.access_h($k).'" value="'.access_h($v).'">';}
function pc_input(string $label,string $name,string $default='',string $type='text',bool $required=true):void{
    global $values;
    $inputMode=match($name){
        'amount','qty' => ' inputmode="decimal"',
        default => '',
    };
    $hint=$required?' *':($name==='reference'?' (Required For MoMo)':' (Optional)');
    echo '<label>'.access_h($label).$hint.'<input name="'.access_h($name).'" type="'.access_h($type).'" value="'.access_h($values[$name]??$default).'"'.($type==='datetime-local'?' step="1"':'').' maxlength="2000"'.($required?' required':'').$inputMode.'></label>';
}
function pc_reason(string $default=''):void{global $values;echo '<label>Reason / Verified Evidence *<textarea name="reason" required maxlength="2000" rows="3">'.access_h($values['reason']??$default).'</textarea></label>';}
function pc_check(string $name,string $label):void{echo '<label class="cc-check"><input type="checkbox" name="'.access_h($name).'" value="1" required><span>'.access_h($label).'</span></label>';}
function pc_file(int $id):void{global $files;if(isset($files[$id]))echo '<a href="'.access_h(access_url('finance-evidence.php?kind=purchasecorrection&id='.$id)).'">Download Private Evidence</a>';}
$layoutTitle='Purchase & Provider Corrections';require dirname(__DIR__).'/templates/finance/purchase-corrections.php';
