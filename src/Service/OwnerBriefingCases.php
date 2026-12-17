<?php
declare(strict_types=1);

namespace Tivoli\Service;

use RuntimeException;
use Tivoli\Security\PermissionDenied;

/** A read-only view of open source records, including the existing weekly audit reminders. */
final class OwnerBriefingCases
{
    private const PRIORITIES = ['Critical', 'Source unavailable', 'Overdue', 'Owner decision', 'Due today', 'Follow-up'];

    public function __construct(
        private readonly AccessService $access,
        private readonly string $now,
        private readonly array $config,
    ) {}

    private function permit(int $actor, ReminderSources $sources): void
    {
        if ($actor < 1 || $actor !== $sources->owner() || !$sources->active($actor)) {
            throw new PermissionDenied('Only the active designated owner can read these cases.');
        }
    }

    /** Join the caller's read-only snapshot if present. Never start reminder generation or open the inbox. */
    public function read(int $actor): array
    {
        $db = $this->access->repo->db;
        $sources = new ReminderSources($this->access, $this->now, $this->config);
        $ownSnapshot = !$db->inTransaction();
        if ($ownSnapshot) {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        }
        try {
            $this->permit($actor, $sources);
            $privileges = $this->access->repo->privileges($actor);
            $snapshot = $sources->briefing($actor);
            if (($snapshot['coverage']['weekly'] ?? '') === 'available') {
                $names = [];
                foreach ($snapshot['rows'] as $key => $row) {
                    if ($row['resolved'] || !str_starts_with($row['key'], 'routine:')) continue;
                    $id = (int)($row['responsible_id'] ?? 0);
                    if ($id > 0) {
                        $names[$id] ??= $this->access->repo->run('SELECT name FROM users WHERE id=?', [$id])
                            ->fetchColumn() ?: 'Staff account #'.$id;
                        $snapshot['rows'][$key]['responsible'] = $names[$id];
                    }
                }
            }
            $result = self::project($snapshot, $this->now);
            if (!$db->inTransaction()) throw new RuntimeException('The owner snapshot ended early.');
        } finally {
            if ($ownSnapshot && $db->inTransaction() && !$db->rollBack()) {
                throw new RuntimeException('Could not close the owner snapshot.');
            }
        }
        if ($ownSnapshot) {
            $this->permit($actor, $sources);
            if (array_diff($privileges, $this->access->repo->privileges($actor))) {
                throw new PermissionDenied('Source permissions changed. Refresh the briefing.');
            }
        }
        return $result;
    }

    /** Pure projection of authorized source rows. Do not copy free-text notes, payment details or activity. */
    public static function project(array $snapshot, string $now): array
    {
        $today = substr($now, 0, 10);
        $coverage = $snapshot['coverage'];
        $unavailable = in_array('unavailable', $coverage, true);
        $limited = in_array('restricted', $coverage, true);
        $critical = $overdue = $decisions = 0;
        $rows = [];
        foreach ($snapshot['rows'] as $row) {
            if ($row['resolved']) continue;
            $key = $row['key'];
            $type = explode(':', $key, 2)[0];
            // Routine reminders are independent of the register. Apply the weekly workflow permission as well.
            if ($type === 'routine' && ($coverage['weekly'] ?? '') !== 'available') continue;
            $due = $row['due'];
            $late = $due !== '' && $due < $today;
            $priority = match (true) {
                $row['critical'] => 0,
                $row['unavailable'] => 1,
                $late => 2,
                $row['decision'] => 3,
                $due === $today => 4,
                default => 5,
            };
            $critical += (int)$row['critical'];
            $overdue += (int)$late;
            $decisions += (int)$row['decision'];
            $unavailable = $unavailable || $row['unavailable'];
            $responsible = $row['responsible'] ?? 'Not Assigned';
            if ($type === 'cash' && !empty($row['facts']['Cash Custody'])) {
                $responsible = $row['facts']['Cash Custody'];
            }
            [$why, $recommendation] = self::guidance($type, $row, $late);
            $register = $type !== 'routine' && preg_match('/^[a-z_]+:[a-z0-9:_-]{1,90}$/D', $key)
                ? 'owner-exceptions.php?key='.rawurlencode($key).'#exception-action' : '';
            $rows[] = [
                'key'=>$key, 'type'=>$type, 'category'=>$row['category'], 'title'=>$row['title'],
                'reference'=>$row['reference'] ?? 'Weekly audit reminder', 'state'=>$row['state'],
                'responsible'=>$responsible, 'due'=>$due, 'amount_minor'=>$row['amount_minor'] ?? null,
                'decision'=>$row['decision'], 'critical'=>$row['critical'], 'overdue'=>$late,
                'unavailable'=>$row['unavailable'], 'priority'=>self::PRIORITIES[$priority],
                'why'=>$why, 'recommendation'=>$recommendation,
                'path'=>$row['path'], 'register_path'=>$register,
            ];
        }
        $order = array_flip(self::PRIORITIES);
        usort($rows, static fn($a, $b) =>
            $order[$a['priority']] <=> $order[$b['priority']]
            ?: strcmp($a['due'] ?: '9999-12-31', $b['due'] ?: '9999-12-31')
            ?: $b['decision'] <=> $a['decision']
            ?: strnatcmp($a['key'], $b['key'])
        );
        return compact('rows', 'coverage', 'critical', 'overdue', 'decisions', 'unavailable', 'limited')
            + ['open'=>count($rows), 'as_of'=>$now];
    }

    private static function guidance(string $type, array $row, bool $late): array
    {
        if ($row['critical']) {
            return ['The property audit still flags an unsafe finding.',
                'Check the location immediately and verify repair evidence. Closing a follow-up cannot release a room.'];
        }
        if ($row['unavailable']) {
            return $type === 'routine'
                ? ['The original audit scope is uncertain.', 'Review the room and area registers before relying on audit coverage.']
                : ['The original record could not be checked.', 'Recheck the source before deciding. Its status remains unknown.'];
        }
        if ($row['state'] === 'Different Authorized Reviewer Required') {
            return ['Your own request is pending.', 'Ask another authorized reviewer to check the submission.'];
        }
        return match ($type) {
            'cash' => [
                $late ? 'Cash remains with staff past the next-day deposit deadline.' : 'The register still shows cash held for deposit.',
                'Check the current holders and arrange to deposit the remaining cash in full. Fund expenses separately.',
            ],
            'deposit' => [
                $late ? 'Cash was dispatched, but wallet confirmation is overdue.' : 'Cash was dispatched and still awaits wallet confirmation.',
                'Check independent wallet evidence against the expected credit after fees. Avoid a repeat deposit.',
            ],
            'discrepancy' => [
                $row['amount_minor'] === 0 ? 'The balance is zero but the case still needs review.' : 'A reported difference is still unexplained.',
                'Compare the original record with independent evidence before deciding whether any amount is missing.',
            ],
            'handover' => $row['amount_minor'] !== null
                ? ['Cash custody is still unsettled.', 'Check the recipient’s acknowledgement and amounts. The original deposit deadline still applies.']
                : ['The shift handover is still open.', 'Check the recipient’s acknowledgement and any reported differences.'],
            'recovery' => match ($row['state']) {
                'Guest Recovery Due' => ['A departed stay has a balance due.', 'Compare the frozen bill with later receipts and corrections before pursuing recovery.'],
                'Guest Credit / Refund Review' => ['The departed stay shows a credit.', 'Check the original bill and any prior refund before deciding.'],
                'Room Security Handover Required' => ['Room security remains unresolved.', 'Check the departure handover before relying on room readiness.'],
                default => ['The departure needs evidence or review.', 'Check the original stay and departure record before treating any balance as final.'],
            },
            'expense' => ['The expense submission awaits a decision.', 'Check the supporting evidence. Approval alone does not prove payment.'],
            'provider', 'purchase' => [
                $row['decision'] ? 'A spending or settlement decision remains open.' : 'The approved request still needs staff follow-up.',
                'Compare authorization, delivery and cost records. Verify any payment separately.',
            ],
            'receipt_correction', 'expense_correction', 'purchase_correction', 'guest_charge' => [
                $row['decision'] ? 'The proposed change needs a fresh source check.' : 'The requester still needs to clarify this correction.',
                'Recheck the original record and proposal. A correction alone does not move money.',
            ],
            'payroll' => ['A private payroll step remains open.', 'Review the payroll record privately. A note cannot authorize a deduction or prove recovery.'],
            'stock_count' => ['The stock count is still open.', 'Check physical quantities against recorded movements and review any variance.'],
            'stock_issue' => ['The stock issue is still open.', 'Check the quantity and evidence. Approval alone does not confirm disposal or supply.'],
            'housekeeping' => ['A cleaning or inspection exception remains open.', 'Check the latest inspection and any required owner follow-up in Housekeeping.'],
            'weekly' => $row['state'] === 'Awaiting Owner Verification'
                ? ['Staff reported completion and owner verification is pending.', 'Check the work and evidence against the original finding.']
                : ['An audit finding remains open.', 'Check the assignment, deadline and repair progress.'],
            'legacy_area', 'legacy_room' => ['An earlier finding has no linked follow-up.', 'Check the original audit before assigning further work.'],
            'routine' => ['The weekly audit is incomplete.', 'Check the authorized auditor and outstanding room and area inspections.'],
            default => ['The original workflow is still open.', 'Review the current source evidence before deciding.'],
        };
    }
}
