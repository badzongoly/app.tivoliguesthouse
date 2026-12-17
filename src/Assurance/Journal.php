<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Infrastructure\ResetEnvelope;
use Tivoli\Service\AccessService;

/**
 * Append-only encrypted operational evidence. No finance table receives a report.
 * Writers serialize the read/claim/append sequence under AccessService::transaction.
 * The shared audit viewer excludes the entire assurance stream.
 */
final class Journal
{
    private string $secret;

    public function __construct(private readonly AccessService $access, ?string $secret = null)
    {
        $key = $secret ?? (\access_config()['audit_key'] ?? '');
        if (!is_string($key) || strlen($key) < 16) {
            throw new RuntimeException('Assurance evidence key unavailable.');
        }
        $this->secret = hash_hmac('sha256', 'tivoli:assurance:v1', $key);
        $this->checkKey();
    }

    /** A changed key must never make past claims or deliveries appear absent. */
    private function checkKey(): void
    {
        $first = $this->access->repo->run("SELECT JSON_UNQUOTE(JSON_EXTRACT(details,'$.key_tag')) AS key_tag
            FROM security_audit WHERE target_type='assurance' AND outcome='recorded' ORDER BY id LIMIT 1")->fetch();
        if ($first && !hash_equals($this->target('key', 'journal'), (string)($first['key_tag'] ?? ''))) {
            throw new RuntimeException('Assurance evidence key changed. Pause reporting and check the protected key.');
        }
    }

    private function action(string $stream): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $stream)) {
            throw new RuntimeException('Invalid assurance event type.');
        }
        return 'assurance.'.$stream;
    }

    private function target(string $stream, string $key): string
    {
        if ($key === '' || strlen($key) > 128) {
            throw new RuntimeException('Invalid assurance event key.');
        }
        return hash_hmac('sha256', $stream."\0".$key, $this->secret);
    }

    public function append(int $actor, string $stream, string $key, array $data): int
    {
        if ($actor < 1 || !$this->access->repo->db->inTransaction()) {
            throw new RuntimeException('Assurance evidence requires an authenticated transaction.');
        }
        if (!$this->access->repo->run('SELECT id FROM security_state WHERE id=1 FOR UPDATE')->fetchColumn()) {
            throw new RuntimeException('Assurance evidence requires the operational lock row.');
        }
        $action = $this->action($stream);
        $target = $this->target($stream, $key);
        $cipher = ResetEnvelope::encode(
            ['v'=>1,'action'=>$action,'target'=>$target,'actor'=>$actor,'data'=>$data], $this->secret
        );
        $this->checkKey();
        $this->access->audit($actor, $action, 'assurance', $target, 'recorded',
            ['sealed'=>$cipher, 'key_tag'=>$this->target('key', 'journal')]);
        $id = (int)$this->access->repo->db->lastInsertId();
        if ($id < 1) {
            throw new RuntimeException('An assurance event identifier was not assigned.');
        }
        return $id;
    }

    private function decode(array $row): array
    {
        $details = json_decode($row['details'], true, 512, JSON_THROW_ON_ERROR);
        $value = ResetEnvelope::decode($details['sealed'] ?? '', $this->secret);
        if (($value['v'] ?? null) !== 1 || $value['target'] !== $row['target_id']
            || $value['action'] !== $row['action'] || $value['actor'] !== (int)$row['actor_id']
            || !is_array($value['data'])) {
            throw new RuntimeException('Assurance evidence is inconsistent.');
        }
        return ['id'=>(int)$row['id'], 'actor_id'=>(int)$row['actor_id'],
            'created_at'=>substr($row['occurred_at'], 0, 19), 'data'=>$value['data']];
    }

    private function find(string $stream, ?string $key, bool $one): array
    {
        $sql = "SELECT id,actor_id,occurred_at,action,target_id,details FROM security_audit
                WHERE target_type='assurance' AND action=? AND outcome='recorded'";
        $args = [$this->action($stream)];
        if ($key !== null) {
            $sql .= ' AND target_id=?';
            $args[] = $this->target($stream, $key);
        }
        $sql .= $one ? ' ORDER BY id DESC LIMIT 1' : ' ORDER BY id';
        $statement = $this->access->repo->run($sql, $args);
        $result = [];
        while ($row = $statement->fetch()) {
            $result[] = $this->decode($row);
        }
        return $result;
    }

    public function latest(string $stream, string $key): ?array
    {
        return $this->find($stream, $key, true)[0] ?? null;
    }

    public function events(string $stream, ?string $key = null): array
    {
        return $this->find($stream, $key, false);
    }
}
