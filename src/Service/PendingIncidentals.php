<?php
namespace Tivoli\Service;

use RuntimeException;
use Tivoli\Domain\Stay\StayRules;
use Tivoli\Infrastructure\ResetEnvelope;

/** Pending requests stay outside the bill. Departed folios receive annotations only. */
trait PendingIncidentals
{
    // The audit viewer is broader than owner review. Keep notes confidential and bound to their source.
    private static function incidentalKey(int $booking, int $actor, string $context): string
    {
        $key = \access_config()['audit_key'] ?? null;
        if (!is_string($key) || $key==='') throw new RuntimeException('Private incidental evidence storage is unavailable.');
        return hash_hmac('sha256', "incidental-v1|$booking|$actor|$context", $key);
    }

    public static function pendingIncidentals(array $rows): array
    {
        $pending = [];
        foreach ($rows as $item) {
            if ($item['status'] === 'pending') $pending[(int)$item['id']] = $item;
        }
        ksort($pending, SORT_NUMERIC);
        return $pending;
    }

    // Include item identity and evidence. Equal totals need not mean the same requests.
    public static function incidentalToken(array $rows): string
    {
        $facts = [];
        foreach (self::pendingIncidentals($rows) as $id=>$item) {
            $facts[] = [$id, (int)$item['booking_id'], (int)$item['amount_minor'], $item['description'],
                $item['reason'], (int)$item['submitted_by'], $item['created_at']];
        }
        return $facts ? hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)) : '';
    }

    /** Recheck at confirmation and again after locking the booking and its requests. */
    public static function incidentalException(array $rows, array $input): array
    {
        $token = self::incidentalToken($rows);
        $expected = $input['incidental_token'] ?? '';
        if (!is_string($expected) || !hash_equals($token, $expected)) {
            throw new RuntimeException('The pending incidentals changed. Review the guest bill and confirm again.');
        }
        if ($token === '') return [];
        $reason = StayRules::text($input['incidental_reason'] ?? '', 500);
        if (($input['incidental_ack'] ?? '') !== '1' || $reason === '') {
            throw new RuntimeException('Document the pending incidental exception and confirm owner follow-up.');
        }
        return [
            'pending_incidental_ids'=>array_keys(self::pendingIncidentals($rows)),
            'pending_incidental_token'=>$token, 'incidental_reason'=>$reason,
            'owner_followup_required'=>true,
        ];
    }

    /** The outer query aliases stay_incidentals as q. An interim note never closes a review. */
    public static function incidentalReviewedSql(): string
    {
        return "EXISTS (SELECT 1 FROM security_audit ir
            WHERE ir.target_type='booking'
            AND ir.target_id=CAST(q.booking_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci
            AND ir.action='stay.incidental_followup' AND ir.outcome='succeeded' AND ir.actor_id IS NOT NULL
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(ir.details,'$.incidental_id')) AS UNSIGNED)=q.id
            AND JSON_UNQUOTE(JSON_EXTRACT(ir.details,'$.disposition'))='reviewed'
            AND LENGTH(JSON_UNQUOTE(JSON_EXTRACT(ir.details,'$.reason_cipher')))>0)";
    }

    /** This list remains available on the original workflow even if assurance reporting is off. */
    public function pendingDepartureIncidentals(int $actor): array
    {
        $this->access->requirePrivilege($actor, 'bookings.manage');
        if (!(new FinanceService($this->access))->canPostLate($actor)) {
            throw new \Tivoli\Security\PermissionDenied('Only the designated finance owner may view this review list.');
        }
        $rows = $this->repo->run("SELECT q.id,q.booking_id,q.amount_minor,q.created_at,b.checkout_at
            FROM stay_incidentals q JOIN bookings b ON b.id=q.booking_id
            WHERE b.status='checked_out' AND q.status='pending' AND NOT (".self::incidentalReviewedSql().")
            ORDER BY q.created_at,q.id")->fetchAll();
        $this->access->audit($actor,'stay.incidental_list_viewed','booking',null,'succeeded',['count'=>count($rows)]);
        return $rows;
    }

    private function incidentalHistory(int $booking): array
    {
        $history = [];
        $events = $this->repo->run("SELECT id,actor_id,occurred_at,details FROM security_audit
            WHERE target_type='booking' AND target_id=? AND action='stay.incidental_followup'
            AND outcome='succeeded' AND actor_id IS NOT NULL ORDER BY id", [(string)$booking])->fetchAll();
        foreach ($events as $event) {
            $data = json_decode($event['details'], true, 512, JSON_THROW_ON_ERROR);
            $context = 'review|'.$data['incidental_id'].'|'.$data['disposition'];
            $reason = ResetEnvelope::decode($data['reason_cipher'],self::incidentalKey($booking,(int)$event['actor_id'],$context));
            $history[(int)$data['incidental_id']][] = [
                'id'=>(int)$event['id'], 'actor_id'=>(int)$event['actor_id'], 'at'=>$event['occurred_at'],
                'disposition'=>$data['disposition'], 'reason'=>$reason['text'],
            ];
        }
        return $history;
    }

    private function incidentalFollowup(int $actor, int $booking, array $input): array
    {
        $b = $this->row('bookings', $booking);
        if ($b['status'] !== 'checked_out') {
            throw new RuntimeException('Only a completed departure can receive this follow-up. Review active or provisional charges separately.');
        }
        $id = filter_var($input['incidental_id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id) throw new RuntimeException('Choose an incidental on this stay.');
        $item = $this->row('stay_incidentals', $id);
        if ((int)$item['booking_id'] !== $booking || $item['status'] !== 'pending') {
            throw new RuntimeException('Choose a pending incidental on this stay.');
        }
        $history = $this->incidentalHistory($booking)[$id] ?? [];
        $last = $history ? end($history) : null;
        if (($last['disposition'] ?? '') === 'reviewed') throw new RuntimeException('The owner already reviewed this item.');
        if (($input['previous_review'] ?? '') !== (string)($last['id'] ?? 0)
            || !is_string($input['incidental_token'] ?? null)
            || !hash_equals(self::incidentalToken([$item]), $input['incidental_token'])) {
            throw new RuntimeException('The follow-up changed. Reload the guest bill before recording another review.');
        }
        if (!in_array($input['disposition'] ?? '', ['follow_up','reviewed'], true)) {
            throw new RuntimeException('Choose whether further evidence is needed.');
        }
        $reason = StayRules::text($input['reason'] ?? '', 500, true);
        $key = self::incidentalKey($booking, $actor, 'review|'.$id.'|'.$input['disposition']);
        // The enclosing stay operation commits only this append-only audit and its replay result.
        return ['booking_id'=>$booking, 'audit'=>[
            'incidental_id'=>$id, 'previous_review'=>$last['id'] ?? null, 'disposition'=>$input['disposition'],
            'reason_cipher'=>ResetEnvelope::encode(['text'=>$reason], $key), 'financial_effect_minor'=>0,
        ]];
    }

    private function incidentalReviewDetails(int $actor, int $booking, array $rows): array
    {
        if (!self::pendingIncidentals($rows) || !(new FinanceService($this->access))->canPostLate($actor)) return [];
        $checkout = $this->repo->run("SELECT actor_id,details FROM security_audit
            WHERE target_type='booking' AND target_id=? AND action='stay.checkout'
            AND outcome='succeeded' ORDER BY id DESC LIMIT 1", [(string)$booking])->fetch();
        $data = $checkout ? json_decode($checkout['details'], true, 512, JSON_THROW_ON_ERROR) : [];
        $reason = null;
        if (isset($data['incidental_reason_cipher'])) {
            $key = self::incidentalKey($booking, (int)$checkout['actor_id'], 'checkout|'.$data['pending_incidental_token']);
            $reason = ResetEnvelope::decode($data['incidental_reason_cipher'], $key)['text'];
        }
        return [
            'checkout_reason'=>$reason,
            'checkout_items'=>$data['pending_incidental_ids'] ?? [],
            'history'=>$this->incidentalHistory($booking),
        ];
    }
}
