<?php
namespace Tivoli\Service;
use RuntimeException;
use Tivoli\Security\PermissionDenied;

trait ReminderReceipts
{
    public static function verifyReceiptSignature(string $body, string $signature, array $config): void
    {
        $secret = $config['notifications']['whatsapp']['app_secret'] ?? null;
        if ($body === '' || strlen($body) > 100000 || !is_string($secret) || trim($secret) === ''
            || !hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature)) {
            throw new PermissionDenied('Invalid delivery receipt.');
        }
    }

    /** Validate the entire signed batch before applying any status. Ignore unrelated provider events. */
    public static function verifiedStatuses(string $body, string $signature, array $config): array
    {
        self::verifyReceiptSignature($body, $signature, $config);
        $sender = $config['notifications']['whatsapp']['sender_id'] ?? null;
        if (!is_string($sender) || !preg_match('/^[0-9]+$/D', $sender)) {
            throw new PermissionDenied('Missing notification sender.');
        }
        $data = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data->entry ?? null) || !$data->entry) {
            throw new \InvalidArgumentException('Invalid receipt batch.');
        }
        $statuses = [];
        foreach ($data->entry as $entry) {
            if (!is_array($entry->changes ?? null) || !$entry->changes) {
                throw new \InvalidArgumentException('Invalid receipt entry.');
            }
            foreach ($entry->changes as $change) {
                $value = $change->value ?? null;
                if (!is_object($value)) throw new \InvalidArgumentException('Invalid receipt change.');
                if (!property_exists($value, 'statuses')) continue;
                if (($value->metadata->phone_number_id ?? null) !== $sender) {
                    throw new PermissionDenied('Unexpected notification sender.');
                }
                if (!is_array($value->statuses) || !$value->statuses) {
                    throw new \InvalidArgumentException('Invalid receipt statuses.');
                }
                foreach ($value->statuses as $status) {
                    if (!is_string($status->id ?? null) || trim($status->id) === '' || strlen($status->id) > 512
                        || !is_string($status->status ?? null) || $status->status === ''
                        || !is_string($status->timestamp ?? null) || !preg_match('/^[0-9]{1,12}$/D', $status->timestamp)
                        || (property_exists($status, 'biz_opaque_callback_data')
                            && (!is_string($status->biz_opaque_callback_data) || strlen($status->biz_opaque_callback_data) > 512))) {
                        throw new \InvalidArgumentException('Invalid delivery status.');
                    }
                    if (in_array($status->status, ['sent','delivered','read','failed'], true)) {
                        $statuses[] = (array)$status;
                    }
                }
            }
        }
        return $statuses;
    }

    public function receiveStatus(string $body,string $signature):array{
        $statuses = self::verifiedStatuses($body, $signature, $this->config);
        if (!$statuses) return ['processed'=>0];
        $owner=$this->sources->owner();if(!$owner)throw new RuntimeException('Notification owner setup is unavailable.');$processed=0;
        foreach($statuses as $status){
            $provider=$status['id'];$kind=$status['status'];$time=$status['timestamp'];
            $age=strtotime($this->now().' UTC')-(int)$time;if($age>86400||$age< -300)continue;
            $processed+=$this->access->transaction(function()use($owner,$provider,$kind,$status){
                $matched=null;$attempt='';$candidate=$status['biz_opaque_callback_data']??'';
                foreach([...$this->journal->events('n_delivery_state'),...$this->journal->events('n_delivery_receipt')] as $e){$d=$e['data'];if(($d['provider_id']??'')===$provider||($candidate!==''&&($d['attempt']??'')===$candidate&&$e['kind']==='nt_send_intent')){$root=$this->journal->find((int)$e['target_id']);if($root['kind']==='nt_delivery'&&$root['data']['channel']==='whatsapp'){$matched=(int)$root['id'];$attempt=$d['attempt']??$attempt;}}}
                if(!$matched)return 0;$last=$this->journal->latest('n_delivery_state',(string)$matched);$currentAttempt='';foreach($this->journal->events('n_delivery_state',(string)$matched) as $state)if($state['kind']==='nt_send_intent')$currentAttempt=$state['data']['attempt'];$stale=$attempt!==''&&$currentAttempt!==''&&!hash_equals($currentAttempt,$attempt);if($attempt==='')$attempt=$last['data']['attempt']??'';
                $claim=$this->journal->unique('n_callback',[$provider,$kind],function($hash)use($owner,$matched,$provider,$kind,$attempt,$last,$stale){$state=$kind==='sent'?'accepted':($kind==='failed'?'failed':'delivered');if(($last['data']['state']??'')==='delivered')$state='delivered';$apply=!$stale||in_array($kind,['delivered','read'],true);$d=['state'=>$state,'provider_id'=>$provider,'provider_status'=>$kind,'attempt'=>$attempt,'applied'=>$apply];if($state==='failed')$d['next_at']=(new \DateTimeImmutable($this->now(),new \DateTimeZone('UTC')))->modify('+10 minutes')->format('Y-m-d H:i:s');$id=$this->journal->event($owner,'nt_callback',$apply?'n_delivery_state':'n_delivery_receipt',(string)$matched,$d);$this->access->audit($owner,'reminders.provider_receipt','notification_delivery',(string)$matched,'recorded',['state'=>$state]);return $id;});return (int)$claim['created'];
            });
        }
        return ['processed'=>$processed];
    }
}
