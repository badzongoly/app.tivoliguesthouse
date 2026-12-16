<?php
declare(strict_types=1);

namespace Tivoli\Repository;

final class StaffChatRepository
{
    private const MESSAGE = 'id, sender_id, sender_name, body, sent_at';

    public function __construct(private readonly AccessRepository $repo) {}

    public function installed(): bool
    {
        try {
            return (bool)$this->repo->run('SELECT version FROM staff_chat_schema WHERE version=1')->fetchColumn();
        } catch (\PDOException $e) {
            if ($e->getCode() === '42S02') return false;
            throw $e;
        }
    }

    /** Access v3 removes revoked links. Newer installs retain them with active flags. */
    public function hasAssignmentFlags(): bool
    {
        $columns = (int)$this->repo->run("SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema=DATABASE() AND table_name IN ('security_user_roles','security_role_privileges')
            AND column_name='active'")->fetchColumn();
        if ($columns === 2) return true;
        if ($columns === 0 && (int)$this->repo->run('SELECT MAX(version) FROM security_schema')->fetchColumn() === 3) {
            return false;
        }
        throw new \RuntimeException('Staff Chat requires a complete access installation.');
    }

    /** Must still have a current staff session and an effective role grant. */
    public function staffName(int $actor, int $version): ?string
    {
        $flags = $this->hasAssignmentFlags() ? ' AND ur.active=1 AND rp.active=1' : '';
        $name = $this->repo->run('SELECT u.name FROM users u
            JOIN security_accounts a ON a.user_id=u.id
            WHERE u.id=? AND a.active=1 AND a.must_change_password=0 AND a.session_version=?
            AND EXISTS (SELECT 1 FROM security_user_roles ur
                JOIN security_role_privileges rp ON rp.role_id=ur.role_id
                WHERE ur.user_id=u.id'.$flags.')', [$actor, $version])->fetchColumn();
        return $name === false ? null : $name;
    }

    public function window(?int $before, ?int $after): array
    {
        $sql = 'SELECT '.self::MESSAGE.' FROM staff_chat_messages';
        if ($after !== null) {
            return $this->repo->run($sql.' WHERE id>? ORDER BY id ASC LIMIT 41', [$after])->fetchAll();
        }
        if ($before !== null) {
            return $this->repo->run($sql.' WHERE id<? ORDER BY id DESC LIMIT 41', [$before])->fetchAll();
        }
        return $this->repo->run($sql.' ORDER BY id DESC LIMIT 41')->fetchAll();
    }

    public function sent(int $actor, string $key): ?array
    {
        return $this->repo->run('SELECT '.self::MESSAGE.' FROM staff_chat_messages
            WHERE sender_id=? AND operation_key=?', [$actor, $key])->fetch() ?: null;
    }

    public function recentCount(int $actor): int
    {
        return (int)$this->repo->run('SELECT COUNT(*) FROM staff_chat_messages
            WHERE sender_id=? AND sent_at>UTC_TIMESTAMP()-INTERVAL 1 MINUTE', [$actor])->fetchColumn();
    }

    public function insert(int $actor, string $name, string $key, string $body): array
    {
        $this->repo->run('INSERT INTO staff_chat_messages(sender_id,sender_name,operation_key,body,sent_at)
            VALUES(?,?,?,?,UTC_TIMESTAMP())', [$actor, $name, $key, $body]);
        return $this->sent($actor, $key);
    }

    public function unread(int $actor): int
    {
        return (int)$this->repo->run('SELECT COUNT(*) FROM staff_chat_messages
            WHERE id > COALESCE((SELECT last_message_id FROM staff_chat_reads WHERE user_id=?),0)
            AND sender_id<>?', [$actor, $actor])->fetchColumn();
    }

    public function markRead(int $actor, int $through): void
    {
        if (!$this->repo->run('SELECT 1 FROM staff_chat_messages WHERE id=?', [$through])->fetchColumn()) {
            throw new \InvalidArgumentException('Unknown message.');
        }
        // A delayed response from another device must never move the cursor back.
        $this->repo->run('INSERT INTO staff_chat_reads(user_id,last_message_id) VALUES(?,?)
            ON DUPLICATE KEY UPDATE last_message_id=GREATEST(last_message_id,?)', [$actor, $through, $through]);
    }
}
