<?php
declare(strict_types=1);

// The local installer never selects a database from the request or invokes any other migration.
if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[1] !== '--confirmed-local') exit(2);
require dirname(__DIR__).'/bootstrap/security.php';
try {
    $test = getenv('TIVOLI_TEST_MODE') === '1';
    $name = $argv[2];
    $port = $test ? 3307 : 3306;
    $allowed = $test ? $name === 'tivoli_auth_test' : preg_match('/^tivoli(?:_fresh_[0-9]{14})?$/D', $name);
    if (!$allowed || access_config()['dsn'] !== "mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4") {
        throw new RuntimeException();
    }
    $repo = access_service()->repo;
    $server = $repo->run('SELECT DATABASE() db_name, @@port port, @@datadir dir, CURRENT_USER() account')->fetch();
    $expected = $test ? dirname(__DIR__).'/.local-setup/auth-test-mysql' : 'C:/xampp/mysql/data';
    if ($server['db_name'] !== $name || (int)$server['port'] !== $port
        || strcasecmp(rtrim(str_replace('\\','/',$server['dir']),'/'),str_replace('\\','/',$expected)) !== 0
        || ($test && ($server['account'] !== 'tivoli_auth_test@127.0.0.1'
            || $repo->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1'))) {
        throw new RuntimeException();
    }
    (require dirname(__DIR__).'/database/migrations/013_openclaw.php')($repo);
    echo "Daily Summary key store verified. No API credentials issued.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"OpenClaw setup stopped. Verify the local target and access schema.\n");
    exit(1);
}
