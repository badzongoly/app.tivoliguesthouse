<?php
declare(strict_types=1);

use Tivoli\Service\OpenClawAccess;
use Tivoli\Security\PermissionDenied;

if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
require dirname(__DIR__,2).'/bootstrap/security.php';
try {
    $access = access_service();
    $r = $access->repo;
    $info = $r->run('SELECT DATABASE() db_name, @@port port, @@datadir dir, CURRENT_USER() account')->fetch();
    $expected = dirname(__DIR__,2).'/.local-setup/auth-test-mysql';
    if ($info['db_name'] !== 'tivoli_auth_test' || (int)$info['port'] !== 3307
        || $info['account'] !== 'tivoli_auth_test@127.0.0.1'
        || strcasecmp(rtrim(str_replace('\\','/',$info['dir']),'/'),str_replace('\\','/',$expected)) !== 0
        || realpath($info['dir']) !== realpath($expected)
        || $r->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1'
        || access_config()['base_url'] !== 'http://127.0.0.1:8099') throw new RuntimeException();
    if (($argv[1] ?? '') === 'stale') {
        $_SERVER['HTTPS']='on';
        try {
            (new OpenClawAccess($access))->change(1,-1,'issue',str_repeat('0',32),'');
        } catch (PermissionDenied $denied) { echo "PASS stale administrator session refused\n"; exit; }
        throw new RuntimeException();
    }
    $slot = $r->run('SELECT key_hash IS NULL AS unused FROM security_openclaw WHERE id=1')->fetch();
    if (!$slot || !$slot['unused']) throw new RuntimeException('Slot is already in use');
    $hash = hash_init('sha256');
    foreach (['payments','finance_events','bookings','stay_departures','expenses','rooms','booking_extras','stay_refunds','stock_movements'] as $table) {
        $rows = $r->run("SELECT * FROM $table ORDER BY 1");
        while ($row = $rows->fetch()) hash_update($hash, serialize($row));
    }
    $day = $r->run("SELECT DATE(p.created_at) FROM payments p
        WHERE p.created_at >= '2000-01-01' AND p.created_at < UTC_DATE()
        AND EXISTS(SELECT 1 FROM stay_departures d WHERE d.departed_at>=DATE(p.created_at)
        AND d.departed_at<DATE(p.created_at)+INTERVAL 1 DAY)
        GROUP BY DATE(p.created_at) ORDER BY COUNT(*) DESC, DATE(p.created_at) LIMIT 1")->fetchColumn();
    $audit = $r->run("SELECT action,outcome,COUNT(*) n FROM security_audit WHERE action LIKE 'openclaw.%'
        GROUP BY action,outcome")->fetchAll();
    $counts = [];
    foreach ($audit as $a) $counts[$a['action'].'.'.$a['outcome']] = (int)$a['n'];
    $bad = $r->run("SELECT COUNT(*) FROM security_audit WHERE action LIKE 'openclaw.%'
        AND (details REGEXP 'tiv_[0-9a-f]{64}' OR details LIKE '%Bearer %' OR details LIKE '%password%')")->fetchColumn();
    if (!$day || $bad) throw new RuntimeException();
    echo json_encode(['day'=>$day,'hash'=>hash_final($hash),'counts'=>(object)$counts],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR,"Daily Summary test requires the marked synthetic fixture, populated reports and an unused test key slot.\n");
    exit(1);
}
