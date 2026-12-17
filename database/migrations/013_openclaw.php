<?php
declare(strict_types=1);

use Tivoli\Repository\AccessRepository;

// Single slot, off by default. Never replace a live slot on migration retries.
return static function (AccessRepository $repo): void {
    if ((int)$repo->run("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND engine='InnoDB'
        AND table_name IN ('security_accounts','security_state','security_audit','security_throttle')")->fetchColumn() !== 4
        || !$repo->run('SELECT id FROM security_state WHERE id=1')->fetchColumn()) {
        throw new RuntimeException('An installed transactional staff access system is required.');
    }
    $repo->db->exec("CREATE TABLE IF NOT EXISTS security_openclaw (
        id TINYINT UNSIGNED PRIMARY KEY,
        operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        issued_by INT NULL,
        account_version BIGINT NULL,
        expires_at DATETIME NULL
    ) ENGINE=InnoDB");
    if (!$repo->run("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name='security_openclaw' AND engine='InnoDB'")->fetchColumn()) {
        throw new RuntimeException('A transactional key store is required.');
    }
    $repo->run('INSERT INTO security_openclaw(id,operation_key) VALUES (1,?) ON DUPLICATE KEY UPDATE id=id',
        [bin2hex(random_bytes(16))]);
    $repo->run('SELECT operation_key,key_hash,issued_by,account_version,expires_at FROM security_openclaw WHERE id=1');
};
