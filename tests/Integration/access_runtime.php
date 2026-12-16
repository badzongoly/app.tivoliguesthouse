<?php
// Run with the approved synthetic service on 127.0.0.1:3307.
// Build a fresh pre-migration fixture. Exercise AccessService only as the restricted account.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
putenv('TIVOLI_TEST_MODE=1');
require dirname(__DIR__, 2).'/bootstrap/security.php';

use Tivoli\Repository\AccessRepository;
use Tivoli\Service\AccessService;

function expectAccess(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectDenial(callable $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        if ($error instanceof PDOException || $error->getMessage() !== $message) {
            throw $error;
        }
        return;
    }
    throw new RuntimeException('Expected denial: '.$message);
}

function checkService(AccessRepository $repo, string $adminPassword, string $password): void
{
    $key = random_bytes(32);
    $ip = '192.0.2.12';
    $service = new AccessService($repo, bin2hex(random_bytes(16)), $ip, $key);
    $email = 'clerk@example.invalid';
    $login = fn() => $service->login($email, $password);
    $requireAudit = fn() => $service->requirePrivilege(2, 'audit.view');
    $denial = 'You do not have permission to perform this action.';
    $change = function (string $action, int $target, array $ids, ?string $snapshot = null) use ($service, $adminPassword): void {
        $service->manage(1, $adminPassword, $action, [
            'id' => $target, 'ids' => $ids, 'reason' => 'Synthetic assignment regression'
        ], $snapshot);
    };
    $session = $login();
    expectAccess((int)($session['id'] ?? 0) === 2, 'Legacy staff login failed');
    $requireAudit(); // Both assignments were inserted before migration 011.

    foreach ([
        ['assign_privileges', 2, 3, 'SELECT active FROM security_role_privileges WHERE role_id=2 AND privilege_id=3'],
        ['assign_roles', 2, 2, 'SELECT active FROM security_user_roles WHERE user_id=2 AND role_id=2'],
    ] as [$action, $target, $grant, $assignment]) {
        $original = $service->assignmentSnapshot(1, $action, $target, [$grant]);
        $change($action, $target, [], $original);
        $version = $repo->user(2)['session_version'];
        $conflict = 'The assignment form is out of date. Review the current selections before saving again.';
        foreach ([$original, '', $service->assignmentSnapshot(1, $action, 99, [])] as $invalid) {
            expectDenial(fn() => $change($action, $target, [$grant], $invalid), $conflict);
        }
        expectAccess($repo->user(2)['session_version'] === $version, 'Rejected assignment revoked sessions');
        expectDenial($requireAudit, $denial);
        expectAccess((int)$repo->user(2)['session_version'] > (int)$session['session_version'], 'Prior session still valid');
        expectAccess(array_map('intval', $repo->run($assignment)->fetchAll(PDO::FETCH_COLUMN)) === [0], 'Old assignment must remain inactive');
        $change($action, $target, [$grant], $service->assignmentSnapshot(1, $action, $target, []));
        expectAccess(array_map('intval', $repo->run($assignment)->fetchAll(PDO::FETCH_COLUMN)) === [1], 'Expected one reactivated assignment');
        $requireAudit();
        $session = $login();
        expectAccess((int)($session['id'] ?? 0) === 2, 'Staff login after regrant failed');
    }
    // The retained admin link must also stop conferring administrator-only treatment.
    $change('assign_roles', 2, [1]);
    expectAccess($repo->isAdmin(2) && $repo->user(2)['role'] === 'admin', 'Administrator grant missing');
    $change('assign_roles', 2, [2]);
    expectAccess(!$repo->isAdmin(2) && $repo->user(2)['role'] === 'clerk', 'Revoked admin still effective');
    expectDenial(fn() => $service->requirePrivilege(2, 'roles.manage'), $denial);
    $snapshot = $repo->run("SELECT details FROM security_audit WHERE actor_id=2 AND action='access.denied' ORDER BY id DESC LIMIT 1")->fetchColumn();
    expectAccess(json_decode($snapshot, true)['actor_roles'] === ['reader'], 'Revoked role leaked into audit snapshot');
    echo "PASS pre-migration grants, immediate revocation, retained rows, session version and regrant\n";

    foreach (['login', 'reauth'] as $purpose) {
        $attempt = function (string $candidate) use ($purpose, $service, $email): bool {
            if ($purpose === 'login') {
                return $service->login($email, $candidate) !== null;
            }
            try {
                $service->reauthenticate(2, $candidate);
                return true;
            } catch (RuntimeException $error) {
                if ($error instanceof PDOException || $error->getMessage() !== 'Password confirmation failed or is temporarily limited.') {
                    throw $error;
                }
                return false;
            }
        };
        $bucket = hash_hmac('sha256', $purpose.'.account|'.($purpose === 'login' ? $email : '2'), $key);
        $ipBucket = hash_hmac('sha256', $purpose.'.ip|'.$ip, $key);
        $attempts = fn($id) => $repo->run('SELECT attempts FROM security_throttle WHERE bucket=?', [$id])->fetchColumn();
        expectAccess(!$attempt($password.'!'), "$purpose accepted wrong password");
        $priorIpFailures = $attempts($ipBucket);
        expectAccess($attempt($password), "$purpose denied valid password below threshold");
        expectAccess((string)$attempts($bucket) === '0', "$purpose failed to clear account counter in place");
        expectAccess((int)$priorIpFailures > 0 && $priorIpFailures === $attempts($ipBucket), "$purpose lost prior IP failures");
        for ($i = 1; $i <= 8; $i++) {
            expectAccess(!$attempt($password.'!') && (int)$attempts($bucket) === $i, "$purpose failure counter mismatch at $i");
        }
        expectAccess(!$attempt($password), "$purpose accepted valid password while throttled");
        $action = $purpose === 'login' ? 'auth.login' : 'auth.reauthentication';
        $audit = $repo->run('SELECT outcome,details FROM security_audit WHERE action=? ORDER BY id DESC LIMIT 1', [$action])->fetch();
        expectAccess($audit['outcome'] === 'denied' && json_decode($audit['details'], true)['reason'] === 'throttled', "$purpose throttle denial missing from audit");
        $repo->run('UPDATE security_throttle SET started_at=UTC_TIMESTAMP()-INTERVAL 16 MINUTE WHERE bucket=?', [$bucket]);
        expectAccess($attempt($password), "$purpose remained locked after expiry");
        echo "PASS $purpose success, failure accounting, lockout and expiry\n";
    }
}

$root = dirname(__DIR__, 2);
// access_service() enforces the repository test DSN and test account before connecting.
$probe = access_service()->repo;
$expected = realpath($root.'/.local-setup/auth-test-mysql');
$actual = realpath($probe->run('SELECT @@datadir')->fetchColumn());
expectAccess($expected !== false && $expected === $actual
    && $probe->run('SELECT DATABASE()')->fetchColumn() === 'tivoli_auth_test'
    && $probe->run('SELECT CURRENT_USER()')->fetchColumn() === 'tivoli_auth_test@127.0.0.1'
    && $probe->run('SELECT marker FROM security_test_marker')->fetchColumn() === 'synthetic-auth-only-v1', 'Unverified synthetic instance');

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$dsn = 'mysql:host=127.0.0.1;port=3307;charset=utf8mb4';
$setup = new PDO($dsn, 'root', '', $options);
expectAccess(realpath($setup->query('SELECT @@datadir')->fetchColumn()) === $expected
    && $setup->query('SELECT marker FROM tivoli_auth_test.security_test_marker')->fetchColumn() === 'synthetic-auth-only-v1', 'Fixture connection changed target');
$name = 'accesstest'.bin2hex(random_bytes(6));
$account = "'$name'@'127.0.0.1'";
$secret = bin2hex(random_bytes(24));
$setup->exec("CREATE DATABASE `$name`");
try {
    $setup->exec("USE `$name`");
    $setup->exec("CREATE TABLE users(id INT PRIMARY KEY, name VARCHAR(120), email VARCHAR(190), role ENUM('admin','clerk'), password_hash VARCHAR(255)) ENGINE=InnoDB");
    foreach (require $root.'/database/migrations/001_access_control.php' as $sql) {
        $setup->exec($sql);
    }
    $insert = $setup->prepare('INSERT INTO users VALUES(?,?,?,?,?)');
    $passwords = ['admin' => bin2hex(random_bytes(24)), 'clerk' => bin2hex(random_bytes(24))];
    foreach ($passwords as $role => $password) {
        $insert->execute([$role === 'admin' ? 1 : 2, $role, $role.'@example.invalid', $role, password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])]);
    }
    $setup->exec("INSERT INTO security_accounts(user_id) VALUES(1),(2)");
    $setup->exec("INSERT INTO security_roles(id,name,description) VALUES(1,'admin','Admin'),(2,'reader','Reader')");
    $setup->exec("INSERT INTO security_privileges(id,code,description) VALUES(1,'roles.assign','Assign'),(2,'roles.manage','Manage'),(3,'audit.view','Read')");
    $setup->exec('INSERT INTO security_user_roles(user_id,role_id) VALUES(1,1),(2,2)');
    $setup->exec('INSERT INTO security_role_privileges(role_id,privilege_id) VALUES(1,1),(1,2),(1,3),(2,3)');
    (require $root.'/database/migrations/011_assignment_active.php')($setup);

    $setup->exec("CREATE USER $account IDENTIFIED BY ".$setup->quote($secret));
    try {
        $setup->exec("GRANT SELECT, INSERT, UPDATE ON `$name`.* TO $account");
        $db = new PDO($dsn.';dbname='.$name, $name, $secret, $options);
        expectAccess($db->query('SELECT CURRENT_USER()')->fetchColumn() === $name.'@127.0.0.1', 'Unexpected service account');
        $db->exec("SET time_zone = '+00:00'");
        try {
            $db->exec('DELETE FROM security_throttle WHERE 1=0');
            throw new RuntimeException('Runtime unexpectedly has DELETE');
        } catch (PDOException $error) {
            if ((int)$error->errorInfo[1] !== 1142) {
                throw $error;
            }
        }
        checkService(new AccessRepository($db), $passwords['admin'], $passwords['clerk']);
    } finally {
        $setup->exec("DROP USER $account");
    }
} finally {
    $setup->exec("DROP DATABASE `$name`");
}
