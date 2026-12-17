<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use LogicException;
use Tivoli\Repository\DepartureFacts;
use Tivoli\Repository\ReceiptAccounting;
use Tivoli\Service\AccessService;
use Tivoli\Service\HandoverService;
use Tivoli\Service\StayService;

/** Reuse the full payment list already read by Metrics in this same owner snapshot. */
final class ActiveStayBills
{
    public static function read(AccessService $access, int $actor, string $now, array $payments): array
    {
        $repo = $access->repo;
        if (!$repo->db->inTransaction()) throw new LogicException('A report snapshot is required.');
        (new ReportService($access))->permit($actor);
        return self::balances($access,$now,$payments);
    }

    /** The handover preview shows the same active balances. Submission always rebuilds full bills. */
    public static function forHandover(AccessService $access, int $actor, string $now): array
    {
        $repo=$access->repo;
        if (!$repo->db->inTransaction()) throw new LogicException('A handover snapshot is required.');
        (new HandoverService($access,$now))->permit($actor);
        $payments=$repo->run("SELECT p.booking_id,p.amount FROM payments p
            JOIN bookings b ON b.id=p.booking_id JOIN rooms room ON room.id=b.room_id
            WHERE b.status='active' ORDER BY p.id")->fetchAll();
        return self::balances($access,$now,$payments,true)[0];
    }

    private static function balances(AccessService $access,string $now,array $payments,bool $handover=false): array
    {
        $repo=$access->repo;
        // Handover drafts cover only stays linked to a room. Assurance reviews every active stay.
        $rooms=$handover ? 'JOIN rooms room ON room.id=b.room_id' : '';

        // Aggregate each one-to-many source separately. Never join payment and sale lines together.
        // Checkout approvals affect authorization only. No approval is inferred or returned here.
        // Charge events target a booking. A receipt correction targets a payment, so use its booking payload.
        $extras = StayService::billExtrasSql();
        $adjustments = ReceiptAccounting::installed($repo);
        $reported = DepartureFacts::reported('b');
        $booking = 'CAST(b.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci';
        $rows = $repo->run("SELECT b.id,b.status,b.checkin_at,b.checkout_at,b.rate_per_night,s.stay_type,
                x.extra_total,i.incidental,r.refunds,c.receipt_delta,
                (d.booking_id IS NOT NULL OR h.target_id IS NOT NULL) AS full_bill
            FROM bookings b
            $rooms
            LEFT JOIN stay_details s ON s.booking_id=b.id
            LEFT JOIN stay_departures d ON d.booking_id=b.id
            LEFT JOIN (SELECT booking_id,$extras AS extra_total FROM booking_extras GROUP BY booking_id) x
                ON x.booking_id=b.id
            LEFT JOIN (SELECT booking_id,SUM(amount_minor) AS incidental FROM stay_incidentals
                WHERE status='approved' GROUP BY booking_id) i ON i.booking_id=b.id
            LEFT JOIN (SELECT booking_id,SUM(amount_minor) AS refunds FROM stay_refunds GROUP BY booking_id) r
                ON r.booking_id=b.id
            LEFT JOIN (SELECT DISTINCT target_id FROM finance_events WHERE target_type='booking'
                AND kind IN ('departure_reported','gc_posted')) h ON h.target_id=$booking
            LEFT JOIN (SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.booking_id')) AS booking_id,
                    SUM(amount_minor) AS receipt_delta
                FROM finance_events WHERE kind='rc_posted' AND target_type='payment' AND id>0
                GROUP BY booking_id) c ON c.booking_id=CAST(b.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin
            WHERE b.status='active' AND NOT ($reported) ORDER BY b.id")->fetchAll();

        $bookings = array_column($rows,null,'id');
        $byBooking = $bills = $unknown = [];
        foreach ($payments as $payment) {
            $id = (int)$payment['booking_id'];
            if (isset($bookings[$id])) $byBooking[$id][] = $payment;
        }
        $stays = new StayService($access,$now);
        foreach ($bookings as $id=>$row) {
            $missing = $row['rate_per_night']===null;
            if ($missing) $unknown[] = (int)$id;
            if ($row['full_bill']) {
                // Metrics never billed a missing rate. Leave exceptional unknowns to Investigations.
                if ($missing) continue;
                $bill = $stays->bill($row,$now);
            } else {
                try {
                    $bill = StayService::billBase($row,$row['checkout_at'] ?: $now,$row['stay_type'],
                        (string)($row['extra_total'] ?? '0'),(int)$row['incidental'],$byBooking[$id] ?? [],
                        $adjustments ? (int)$row['receipt_delta'] : 0,(int)$row['refunds']);
                } catch (\Throwable $failure) {
                    // A malformed unknown-rate stay must still be checked by the stand-alone bill reader.
                    if ($missing) continue;
                    throw $failure;
                }
            }
            $bills[(int)$id] = ['balance'=>$missing ? null : $bill['balance'],'legacy_unknown'=>$missing];
        }
        return [$bills,$unknown];
    }
}
