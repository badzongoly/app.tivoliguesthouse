<?php
declare(strict_types=1);

use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\SyntheticGuard;

if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
require dirname(__DIR__,2).'/bootstrap/security.php';

// No default instance, no redirects and no login/session. Check both boundaries independently.
$passed = true;
try {
    $stream = @stream_socket_client('tcp://127.0.0.1:8099',$errno,$error,3);
    if (!$stream) throw new RuntimeException();
    stream_set_timeout($stream,3);
    fwrite($stream,"HEAD /notification-status.php HTTP/1.1\r\nHost: 127.0.0.1:8099\r\nConnection: close\r\n\r\n");
    $headers = stream_get_contents($stream,8192);
    fclose($stream);
    if (!is_string($headers) || !preg_match('~^HTTP/1\.[01] 405 ~',$headers)
        || !preg_match('/^X-Tivoli-Test-Mode: synthetic\r?$/mi',explode("\r\n\r\n",$headers,2)[0])) {
        throw new RuntimeException();
    }
    echo "PASS synthetic HTTP marker at loopback 8099\n";
} catch (Throwable) {
    $passed = false;
    echo "BLOCKED marked synthetic HTTP endpoint unavailable at loopback 8099\n";
}

$stage = 'test configuration or connection';
try {
    $config = access_config();
    if (($config['assurance_model']['mode'] ?? 'off') !== 'off'
        || ($config['assurance']['worker_enabled'] ?? false) !== false) throw new RuntimeException();
    $access = access_service();
    $stage = 'test identity or marker';
    SyntheticGuard::verify($access);
    $r = $access->repo;
    echo "PASS verified synthetic database, path, account, port and marker\n";
    $stage = 'database version, financial storage or guards';
    $version = $r->run("SELECT VERSION()")->fetchColumn();
    if (!preg_match('/^\d+\.\d+\.\d+/', $version, $match)) throw new RuntimeException();
    echo 'Server version '.$match[0]."\n";
    $protected = ['security_audit','security_state','finance_events','finance_schema','bookings','payments',
        'rooms','stay_departures','stay_incidentals','stay_operations','finance_operations','expenses','stock_movements'];
    $marks = implode(',',array_fill(0,count($protected),'?'));
    $engines = $r->run("SELECT TABLE_NAME FROM information_schema.tables
        WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN ($marks)",$protected)->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff($protected,$engines) || !$r->run('SELECT id FROM security_state WHERE id=1')->fetchColumn()) {
        throw new RuntimeException();
    }
    $guards = $r->run("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema=DATABASE()
        AND event_object_table='security_audit' AND action_timing='BEFORE' AND action_statement LIKE '%SIGNAL%'")->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['security_audit_no_update','security_audit_no_delete'],$guards)) throw new RuntimeException();
    $stage = 'owner binding, grants or activation';
    $owner = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
    if (!(new ReportService($access))->allowed($owner)
        || $r->run('SELECT payment_cursor FROM finance_schema WHERE id=1 AND payment_cursor IS NOT NULL')->fetchColumn()===false) {
        throw new RuntimeException();
    }
    echo "PASS required engines, lock row, audit guards, activation and effective owner access\n";
} catch (Throwable $e) {
    $passed = false;
    echo 'BLOCKED '.$stage.($e instanceof PDOException?' PDO '.(int)($e->errorInfo[1]??0):'')."\n";
}
exit($passed ? 0 : 3);
