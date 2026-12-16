<?php
declare(strict_types=1);

use Tivoli\Repository\AccessRepository;

// Additive only. Re-running after an interrupted install preserves all messages.
return static function (AccessRepository $repo): void {
    if ((int)$repo->run("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND engine='InnoDB'
        AND table_name IN ('users','security_accounts','security_state','security_audit')")->fetchColumn() !== 4
        || !$repo->run('SELECT id FROM security_state WHERE id=1')->fetchColumn()) {
        throw new RuntimeException('An installed transactional staff access system is required.');
    }
    // Only the access preflight differs between supported installations. Chat DDL is identical.
    (new \Tivoli\Repository\StaffChatRepository($repo))->hasAssignmentFlags();
    $repo->run('SELECT ur.user_id, rp.privilege_id FROM security_user_roles ur
        JOIN security_role_privileges rp ON rp.role_id=ur.role_id LIMIT 0');

    $repo->db->exec("CREATE TABLE IF NOT EXISTS staff_chat_messages (
        id BIGINT PRIMARY KEY AUTO_INCREMENT,
        sender_id INT NOT NULL,
        sender_name VARCHAR(255) NOT NULL,
        body TEXT NOT NULL,
        operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        sent_at DATETIME NOT NULL,
        UNIQUE KEY chat_once (sender_id, operation_key),
        KEY chat_rate (sender_id, sent_at),
        CONSTRAINT chat_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $repo->db->exec("CREATE TABLE IF NOT EXISTS staff_chat_reads (
        user_id INT PRIMARY KEY,
        last_message_id BIGINT NOT NULL,
        CONSTRAINT chat_reader FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
        CONSTRAINT chat_cursor FOREIGN KEY (last_message_id) REFERENCES staff_chat_messages(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $repo->run('SELECT m.id,m.sender_id,m.sender_name,m.body,m.operation_key,m.sent_at,r.user_id,r.last_message_id
        FROM staff_chat_messages m LEFT JOIN staff_chat_reads r ON r.last_message_id=m.id LIMIT 0');
    $once = $repo->run("SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE()
        AND table_name='staff_chat_messages' AND index_name='chat_once' AND non_unique=0
        ORDER BY seq_in_index")->fetchAll(PDO::FETCH_COLUMN);
    $links = $repo->run("SELECT CONCAT(table_name,'.',column_name,'=',referenced_table_name,'.',referenced_column_name)
        FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND referenced_table_schema=DATABASE()
        AND table_name IN ('staff_chat_messages','staff_chat_reads') ORDER BY table_name,column_name")->fetchAll(PDO::FETCH_COLUMN);
    $primary = $repo->run("SELECT CONCAT(table_name,'.',column_name) FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND table_name IN ('staff_chat_messages','staff_chat_reads')
        AND index_name='PRIMARY' ORDER BY table_name,seq_in_index")->fetchAll(PDO::FETCH_COLUMN);
    if ($primary !== ['staff_chat_messages.id','staff_chat_reads.user_id']
        || $once !== ['sender_id','operation_key']
        || $links !== ['staff_chat_messages.sender_id=users.id','staff_chat_reads.last_message_id=staff_chat_messages.id','staff_chat_reads.user_id=users.id']
        || (int)$repo->run("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('staff_chat_messages','staff_chat_reads') AND engine='InnoDB'
            AND table_collation='utf8mb4_unicode_ci'")->fetchColumn() !== 2) {
        throw new RuntimeException('Chat schema differs from the expected definition. Review it before enabling chat.');
    }
    // Publish readiness last. A partial installation must never enable a direct send.
    $repo->db->exec('CREATE TABLE IF NOT EXISTS staff_chat_schema (version INT PRIMARY KEY) ENGINE=InnoDB');
    if (!$repo->run('SELECT version FROM staff_chat_schema WHERE version=1')->fetchColumn()) {
        $repo->run('INSERT INTO staff_chat_schema(version) VALUES(1)');
    }
};
