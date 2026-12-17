<?php
declare(strict_types=1);
// Only use the pre-verified blank slot. Roll back the synthetic grant and rate buckets.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
require dirname(__DIR__,2).'/bootstrap/security.php';
use Tivoli\Service\OpenClawAccess;
use Tivoli\Security\PermissionDenied;
function expectApi(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}
try {
    $a=access_service();
    $r=$a->repo;
    $info=$r->run("SELECT DATABASE() db_name, @@port port, @@datadir dir, CURRENT_USER() account")->fetch();
    $path=dirname(__DIR__,2).'/.local-setup/auth-test-mysql';
    if ($info['db_name']!=='tivoli_auth_test' || (int)$info['port']!==3307
        || $info['account']!=='tivoli_auth_test@127.0.0.1'
        || strcasecmp(rtrim(str_replace('\\','/',$info['dir']),'/'),str_replace('\\','/',$path))!==0
        || realpath($info['dir']) !== realpath($path)
        || $r->run('SELECT marker FROM security_test_marker')->fetchColumn()!=='synthetic-auth-only-v1') exit(2);
    $svc=new OpenClawAccess($a);
    // A read-only session simulates unavailable audit writes without changing database privileges.
    $r->db->exec('START TRANSACTION READ ONLY');
    try {
        try {
            $svc->record(403);
            throw new RuntimeException('An unavailable audit store must stop the response.');
        } catch (PDOException $error) {
            expectApi((int)($error->errorInfo[1] ?? 0)===1792, 'audit write failure propagates to the API boundary');
        }
    } finally { $r->db->exec('ROLLBACK'); }
    $r->db->beginTransaction();
    try {
        $current=$r->run("SELECT key_hash FROM security_openclaw WHERE id=1 FOR UPDATE")->fetch();
        if (!$current || $current['key_hash'] !== null) throw new RuntimeException('Slot must be unused');
        $owner=$r->run("SELECT u.id,s.session_version FROM users u JOIN security_accounts s ON s.user_id=u.id WHERE u.email='admin@example.invalid'")->fetch();
        $secret='tiv_'.bin2hex(random_bytes(32));
        $r->run("UPDATE security_openclaw SET issued_by=?, account_version=?, key_hash=?,
            expires_at=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE id=1",[$owner['id'],$owner['session_version'],hash('sha256',$secret)]);
        $server=['REQUEST_METHOD'=>'GET','REMOTE_ADDR'=>'test-'.bin2hex(random_bytes(10)),'HTTPS'=>'on',
            'HTTP_AUTHORIZATION'=>'Bearer '.$secret];
        $grant=hash_hmac('sha256','openclaw.daily|grant',access_config()['audit_key']);
        $r->run("UPDATE security_throttle SET started_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE bucket=?",[$grant]);
        expectApi($svc->authorize($server)===200,'active key');
        foreach (['TIVOLI_OWNER_REPORTS=0','TIVOLI_OPENCLAW_DISABLED=1'] as $setting) {
            putenv($setting);
            expectApi($svc->authorize($server)===404,'administrative kill switch');
            putenv(explode('=',$setting)[0]);
        }
        $r->run("UPDATE security_openclaw SET expires_at=UTC_TIMESTAMP() WHERE id=1");
        expectApi($svc->authorize($server)===401,'expired key');
        $r->run("UPDATE security_openclaw SET account_version=account_version+1,expires_at=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE id=1");
        expectApi($svc->authorize($server)===401,'issuer session invalidated');
        $r->run("UPDATE security_openclaw SET account_version=account_version-1 WHERE id=1");
        $r->run('UPDATE security_throttle SET attempts=30,started_at=UTC_TIMESTAMP() WHERE bucket=?',[$grant]);
        expectApi($svc->authorize($server)===429,'rate limit shared across clients');
        unset($server['HTTP_AUTHORIZATION']);
        for ($i=0; $i<60; $i++) $response=$svc->authorize($server);
        expectApi($response===429,'unauthenticated client rate limit');
    } finally { $r->db->rollBack(); }
    expectApi((bool)$r->run('SELECT key_hash IS NULL FROM security_openclaw WHERE id=1')->fetchColumn(),'test grant rolled back');
} catch (Throwable $e) { fwrite(STDERR,"OpenClaw access boundary check failed.\n"); exit(1); }
