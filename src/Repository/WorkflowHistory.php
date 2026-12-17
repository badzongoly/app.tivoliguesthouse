<?php
declare(strict_types=1);

namespace Tivoli\Repository;

use InvalidArgumentException;
use RuntimeException;

/** Load a bounded page in caller order. Access checks and business decisions belong to each service. */
final class WorkflowHistory
{
    public static function pages(AccessRepository $repo, string $type, array $ids): \Generator
    {
        [$root,$history]=match ($type) {
            'purchase'=>[
                "SELECT e.*,u.name actor_name FROM finance_events e JOIN users u ON u.id=e.actor_id
                 WHERE e.target_type='purchase' AND e.kind IN ('purchase_requested','purchase_unapproved')",
                "SELECT e.*,u.name actor_name FROM finance_events e JOIN users u ON u.id=e.actor_id WHERE e.target_type='purchase'",
            ],
            'weekly_audit'=>[
                "SELECT e.* FROM finance_events e WHERE e.target_type='weekly_audit' AND e.kind='wa_created'",
                "SELECT e.*,u.name actor_name FROM finance_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.target_type='weekly_audit'",
            ],
            default=>throw new InvalidArgumentException('Unknown history type.'),
        };
        foreach (array_chunk($ids,50) as $page) {
            $marks=implode(',',array_fill(0,count($page),'?'));
            $roots=array_column($repo->run($root." AND e.id IN ($marks)",$page)->fetchAll(),null,'id');
            $rows=$repo->run($history." AND e.target_id IN ($marks) ORDER BY e.id",array_map('strval',$page));
            $byTarget=[];
            while ($row=$rows->fetch()) $byTarget[rtrim($row['target_id'],' ')][]=$row;
            foreach ($page as $id) {
                if (!isset($roots[$id])) throw new RuntimeException('An original workflow record is unavailable.');
                yield (int)$id=>[$roots[$id],$byTarget[$id]??[]];
            }
        }
    }
}
