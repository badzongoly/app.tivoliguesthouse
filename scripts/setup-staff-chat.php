<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 3 || $argv[1] !== '--confirmed-local') {
    exit(1);
}
require dirname(__DIR__).'/bootstrap/security.php';
try {
    $test = getenv('TIVOLI_TEST_MODE') === '1';
    $name = $argv[2];
    $port = $test ? 3307 : 3306;
    $allowed = $test ? $name === 'tivoli_auth_test' : preg_match('/^tivoli(?:_fresh_[0-9]{14})?$/D', $name);
    if (!$allowed || access_config()['dsn'] !== "mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4") {
        throw new RuntimeException('Wrong database.');
    }
    $repo = access_service()->repo;
    $instance = $repo->run('SELECT DATABASE() AS db_name, @@port AS port, @@datadir AS dir, CURRENT_USER() AS account')->fetch();
    $expected = $test ? dirname(__DIR__).'/.local-setup/auth-test-mysql' : 'C:/xampp/mysql/data';
    if ($test && getenv('TIVOLI_CHAT_TEST_DIR')) {
        $expected = realpath(getenv('TIVOLI_CHAT_TEST_DIR'));
        if (!$expected || dirname($expected) !== realpath(sys_get_temp_dir())
            || !preg_match('/^tivoli-chat-synthetic-[a-z0-9_-]+$/D', basename($expected))) {
            throw new RuntimeException('Unexpected test directory.');
        }
    }
    if ($instance['db_name'] !== $name || (int)$instance['port'] !== $port
        || strcasecmp(rtrim(str_replace('\\','/',$instance['dir']),'/'),str_replace('\\','/',$expected)) !== 0
        || ($test && ($instance['account'] !== 'tivoli_auth_test@127.0.0.1'
            || $repo->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1'))) {
        throw new RuntimeException('Unverified instance.');
    }
    (require dirname(__DIR__).'/database/migrations/012_staff_chat.php')($repo);
    echo "Staff Chat tables and keys verified on the named local database.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Staff Chat setup stopped. Check the named local target, access schema and table definitions.\n");
    exit(1);
}
