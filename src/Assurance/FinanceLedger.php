<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Service\AccessService;

/**
 * Short-lived inputs for a single authorized report transaction. Keep movements in original
 * order. A historical allocation or reversal can still affect today's cash position.
 */
final class FinanceLedger
{
    private ?array $rows = null;

    public function __construct(private readonly AccessService $access, private readonly int $actor) {}

    public function permit(AccessService $access): void
    {
        if ($access !== $this->access || !$access->repo->db->inTransaction()) {
            throw new RuntimeException('An active report snapshot is required.');
        }
        (new ReportService($access))->permit($this->actor);
    }

    public function events(AccessService $access): array
    {
        $this->permit($access);
        if ($this->rows !== null) return $this->rows;

        $rows = [];
        $last = null;
        do {
            $batch = $access->repo->run(
                'SELECT f.id,f.kind,f.actor_id,f.target_type,f.target_id,f.effective_date,f.created_at,f.amount_minor,f.payload
                 FROM finance_events f JOIN users u ON u.id=f.actor_id'
                 .($last === null ? '' : ' WHERE f.id>?').' ORDER BY f.id LIMIT 512',
                $last === null ? [] : [$last]
            );
            $count = 0;
            while ($event = $batch->fetch()) {
                ++$count;
                $last = (int)$event['id'];
                // Preserve the full reader's corruption check, including unrelated event kinds.
                $data = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR);
                $kind = $event['kind'];
                if (!\Tivoli\Service\FinanceJournal::affectsTotals($kind)) continue;
                unset($event['payload']);
                $event['amount_minor'] = (int)$event['amount_minor'];
                $event['data'] = $data;
                $rows[] = $event;
            }
        } while ($count === 512);

        // Never expose a partial page sequence after a failed read.
        return $this->rows = $rows;
    }
}
