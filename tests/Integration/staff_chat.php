<?php
declare(strict_types=1);

use Tivoli\Security\PermissionDenied;
use Tivoli\Service\StaffChatService;

// Run alone after setup-staff-chat.php on the marked synthetic instance.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(1);
require dirname(__DIR__, 2).'/bootstrap/security.php';

function check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo "PASS $label\n";
}

function blocked(StaffChatService $chat, int $through, string $label): void
{
    foreach ([
        fn() => $chat->history(null, null),
        fn() => $chat->read($through),
        fn() => $chat->send(bin2hex(random_bytes(16)), 'Should be denied'),
    ] as $attempt) {
        try {
            $attempt();
        } catch (PermissionDenied $denied) {
            continue;
        }
        throw new RuntimeException('FAIL '.$label);
    }
    echo "PASS $label blocks history, read positions and sends\n";
}

$stage = 'checking the synthetic server';
try {
    // access_config also pins the test DSN and username before connecting.
    $access = access_service();
    $r = $access->repo;
    $instance = $r->run('SELECT DATABASE() AS db_name, @@port AS port, @@datadir AS dir, CURRENT_USER() AS account')->fetch();
    $expected = dirname(__DIR__, 2).'/.local-setup/auth-test-mysql';
    if (getenv('TIVOLI_CHAT_TEST_DIR')) {
        $expected = realpath(getenv('TIVOLI_CHAT_TEST_DIR'));
        if (!$expected || dirname($expected) !== realpath(sys_get_temp_dir())
            || !preg_match('/^tivoli-chat-synthetic-[a-z0-9_-]+$/D', basename($expected))) {
            throw new RuntimeException('Unexpected test directory.');
        }
    }
    if ($instance['db_name'] !== 'tivoli_auth_test' || (int)$instance['port'] !== 3307
        || strcasecmp(rtrim(str_replace('\\', '/', $instance['dir']), '/'), str_replace('\\', '/', $expected)) !== 0
        || $instance['account'] !== 'tivoli_auth_test@127.0.0.1'
        || $r->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1'
        || !$r->run('SELECT version FROM staff_chat_schema WHERE version=1')->fetchColumn()) {
        throw new RuntimeException('Unverified chat test target.');
    }

    $stage = 'creating two synthetic accounts with a custom role';
    $role = 'chat-'.bin2hex(random_bytes(8));
    $r->run('INSERT INTO security_roles(name,description) VALUES(?,?)', [$role, 'Synthetic chat test']);
    $roleId = (int)$r->db->lastInsertId();
    $r->run("INSERT INTO security_role_privileges(role_id,privilege_id)
        SELECT ?,id FROM security_privileges WHERE code='dashboard.view'", [$roleId]);
    $create = function (string $name) use ($r, $role, $roleId): int {
        $r->run("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'clerk')",
            ['Synthetic '.$name, $role.'-'.$name.'@example.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT)]);
        $id = (int)$r->db->lastInsertId();
        $r->run('INSERT INTO security_accounts(user_id) VALUES(?)', [$id]);
        $r->run('INSERT INTO security_user_roles(user_id,role_id) VALUES(?,?)', [$id, $roleId]);
        return $id;
    };
    $a = $create('First');
    $b = $create('Second');
    $stage = 'checking the idle clock on background updates';
    access_session();
    $_SESSION['user'] = $access->publicUser($r->user($a));
    $_SESSION['authenticated_at'] = time() - 2000;
    $before = $_SESSION['last_seen'] = time() - 300;
    $passive = access_current(false) && $_SESSION['last_seen'] === $before;
    $active = access_current() && $_SESSION['last_seen'] > $before;
    $_SESSION['last_seen'] = time() - 1801;
    $expired = access_current(false) === null;
    access_destroy_session();
    check($passive && $active && $expired, 'Chat polling preserves idle time and enforces expiry');

    $first = new StaffChatService($access, $access->publicUser($r->user($a)));
    $second = new StaffChatService($access, $access->publicUser($r->user($b)));

    $stage = 'checking actor-scoped retries and audit metadata';
    $key = bin2hex(random_bytes(16));
    $start = $first->send($key, 'Synthetic handover');
    $reply = $second->send($key, 'Synthetic reply');
    check($first->send($key, 'Synthetic handover') === $start && $start['id'] < $reply['id']
        && $start['author'] === 'Synthetic First' && $reply['author'] === 'Synthetic Second',
        'Custom role works and retry keys are unique per sender');
    $events = $r->run("SELECT target_id,details FROM security_audit WHERE actor_id=? AND action='chat.sent'
        AND target_type='chat_message' AND outcome='succeeded'", [$a])->fetchAll();
    check(count($events) === 1 && (int)$events[0]['target_id'] === $start['id']
        && json_decode($events[0]['details'], true, 512, JSON_THROW_ON_ERROR) === ['actor_roles'=>[$role]],
        'One audit record for a retried send, with role metadata only');

    $stage = 'checking history across the 40-message boundary';
    $ids = [$start['id'], $reply['id']];
    for ($i = 2; $i < 44; ++$i) {
        $sender = ($i % 2 === 0) ? $first : $second;
        $ids[] = $sender->send(bin2hex(random_bytes(16)), 'Synthetic update '.$i)['id'];
    }
    $latest = $first->history(null, null);
    $prior = $first->history($ids[4], null);
    check($latest['has_more'] && array_column($latest['messages'], 'id') === array_slice($ids, 4)
        && array_slice(array_column($prior['messages'], 'id'), -4) === array_slice($ids, 0, 4),
        'Latest and older pages are chronological and exclusive');
    $next = $second->history(null, $ids[0]);
    $tail = $second->history(null, $ids[40]);
    check($next['has_more'] && !$tail['has_more']
        && array_column($next['messages'], 'id') === array_slice($ids, 1, 40)
        && array_column($tail['messages'], 'id') === array_slice($ids, 41),
        'Polling catches up without gaps or repeated messages');

    $stage = 'checking account and role revocation';
    $r->run('UPDATE security_accounts SET active=0 WHERE user_id=?', [$a]);
    blocked($first, $ids[0], 'Disabled account');
    $r->run('UPDATE security_accounts SET active=1,must_change_password=1 WHERE user_id=?', [$a]);
    blocked($first, $ids[0], 'Password change required');
    $r->run('UPDATE security_accounts SET must_change_password=0 WHERE user_id=?', [$a]);
    if ((new \Tivoli\Repository\StaffChatRepository($r))->hasAssignmentFlags()) {
        $r->run('UPDATE security_user_roles SET active=0 WHERE user_id=?', [$a]);
        blocked($first, $ids[0], 'Revoked assignment');
        $r->run('UPDATE security_user_roles SET active=1 WHERE user_id=?', [$a]);
        $r->run('UPDATE security_role_privileges SET active=0 WHERE role_id=?', [$roleId]);
        blocked($first, $ids[0], 'Revoked privilege');
        $r->run('UPDATE security_role_privileges SET active=1 WHERE role_id=?', [$roleId]);
    } else {
        // Only move the grants created by this run. No other user has either synthetic role.
        $r->run("INSERT INTO security_roles(name,description) VALUES(?,?)", [$role.'-empty', 'Synthetic empty role']);
        $empty = (int)$r->db->lastInsertId();
        $r->run('UPDATE security_user_roles SET role_id=? WHERE user_id=? AND role_id=?', [$empty, $a, $roleId]);
        blocked($first, $ids[0], 'Unassigned effective role');
        $r->run('UPDATE security_user_roles SET role_id=? WHERE user_id=? AND role_id=?', [$roleId, $a, $empty]);
        $r->run('UPDATE security_role_privileges SET role_id=? WHERE role_id=?', [$empty, $roleId]);
        blocked($first, $ids[0], 'Role without a grant');
        $r->run('UPDATE security_role_privileges SET role_id=? WHERE role_id=?', [$roleId, $empty]);
    }
    $r->run('UPDATE security_accounts SET session_version=session_version+1 WHERE user_id=?', [$a]);
    blocked($first, $ids[0], 'Stale session');
    check(!$r->run('SELECT 1 FROM staff_chat_reads WHERE user_id=?', [$a])->fetchColumn()
        && (int)$r->run('SELECT COUNT(*) FROM staff_chat_messages WHERE sender_id=?', [$a])->fetchColumn() === 22,
        'Denied actions leave message and read history unchanged');

    $stage = 'checking audit failure rollback';
    // Shadow the audit table only for this connection. The real table and other sessions
    // are untouched, and even a killed test cannot leave a blocking trigger behind.
    $r->db->exec('CREATE TEMPORARY TABLE security_audit (unavailable INT) ENGINE=InnoDB');
    $failed = false;
    $faultKey = bin2hex(random_bytes(16));
    try {
        $second->send($faultKey, 'Synthetic audit failure');
    } catch (PDOException $failure) {
        $failed = $failure->getCode() === '42S22';
    }
    check($failed && !$r->db->inTransaction()
        && !$r->run('SELECT 1 FROM staff_chat_messages WHERE sender_id=? AND operation_key=?', [$b, $faultKey])->fetchColumn(),
        'Audit failure rolls back the message');
    // The failed send left no row. The original sender can retry after access is restored.
    $r->db->exec('DROP TEMPORARY TABLE security_audit');
    $stage = 'checking the send limit and safe retries';
    $retry = $second->send($faultKey, 'Synthetic audit failure');
    for ($i = 23; $i < 30; ++$i) $second->send(bin2hex(random_bytes(16)), 'Rate check');
    $limited = false;
    try {
        $second->send(bin2hex(random_bytes(16)), 'Too many');
    } catch (OverflowException $e) {
        $limited = true;
    }
    check($limited && $second->send($faultKey, 'Synthetic audit failure') === $retry,
        'Failed send can be retried once and the rate limit allows exact retries');
    $r->run('UPDATE security_accounts SET active=0 WHERE user_id IN (?,?)', [$a, $b]);
} catch (Throwable $failure) {
    fwrite(STDERR, "Staff Chat integration failed while $stage.\n");
    exit(1);
}
