<?php
if (PHP_SAPI!=='cli' || ($argv[1] ?? '')!=='--confirmed-local') { exit("Use CLI with --confirmed-local after verifying the local database.\n"); }
require dirname(__DIR__).'/bootstrap/security.php';
$config=access_config();
$testing = getenv('TIVOLI_TEST_MODE') === '1';
$port = $testing ? 3307 : 3306;
$name = $testing ? 'tivoli_auth_test' : 'tivoli';
if ($config['dsn'] !== "mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4") {
    throw new RuntimeException('Unapproved setup target.');
}
$service=access_service(); $repo=$service->repo;
if ($testing) {
    $instance = $repo->run('SELECT DATABASE() AS db_name, @@port AS port, @@datadir AS dir, CURRENT_USER() AS account')->fetch();
    $expectedDir = dirname(__DIR__).'/.local-setup/auth-test-mysql';
    if ($instance['db_name'] !== $name || (int)$instance['port'] !== $port
        || $instance['account'] !== 'tivoli_auth_test@127.0.0.1'
        || strcasecmp(rtrim(str_replace('\\', '/', $instance['dir']), '/'), str_replace('\\', '/', $expectedDir)) !== 0
        || $repo->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1') {
        throw new RuntimeException('Unverified synthetic database.');
    }
}
// Verify an existing installation before making any additive changes.
$hasSchema = (bool)$repo->run("SELECT 1 FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='security_schema'")->fetchColumn();
$version = $hasSchema ? (int)$repo->run('SELECT MAX(version) FROM security_schema')->fetchColumn() : 0;
if ($version > 4) {
    throw new RuntimeException('Use an installer matching the installed access version.');
}
if ($version === 4 && (int)$repo->run("SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name IN ('security_user_roles','security_role_privileges')
    AND column_name='active'")->fetchColumn() !== 2) {
    throw new RuntimeException('Incomplete access schema. Check the original assignments before continuing.');
}
foreach(array_merge(require dirname(__DIR__).'/database/migrations/001_access_control.php',require dirname(__DIR__).'/database/migrations/002_reset_delivery_queue.php') as $sql) { $repo->db->exec($sql); }
(require dirname(__DIR__).'/database/migrations/003_queue_claim_ownership.php')($repo->db);
$repo->db->exec('CREATE TABLE IF NOT EXISTS security_schema (version INT PRIMARY KEY) ENGINE=InnoDB');
(require dirname(__DIR__).'/database/migrations/011_assignment_active.php')($repo->db);
if ($version === 4) {
    exit("Access assignment flags verified. Existing assignments preserved.\n");
}
if ($version > 0) {
    $service->transaction(function () use ($service, $repo, $version) {
        for ($next = $version + 1; $next <= 4; $next++) {
            $repo->run('INSERT INTO security_schema(version) VALUES(?)', [$next]);
        }
        $service->audit(null, 'system.access_upgraded', 'schema', '4', 'succeeded');
    });
    exit("Access-control schema upgraded to version 4. Existing assignments preserved.\n");
}
$service->transaction(function() use($service,$repo) {
    $privileges=[
        'dashboard.view'=>'View dashboard','bookings.manage'=>'Manage stays and guest extras',
        'rooms.manage'=>'Manage rooms','extras.manage'=>'Manage extra catalogue','stock.manage'=>'Manage stock',
        'sales.view'=>'View extra sales','reports.view'=>'View property reports','payments.view'=>'View payment history',
        'expenses.manage'=>'Manage expenses','recovery.manage'=>'Historical recovery',
        'users.manage'=>'Manage staff accounts','roles.manage'=>'Manage roles and role privileges',
        'roles.assign'=>'Assign staff roles','privileges.manage'=>'Create custom privilege definitions','audit.view'=>'View audit trail'
    ];
    foreach($privileges as $code=>$description){$repo->run('INSERT IGNORE INTO security_privileges(code,description) VALUES(?,?)',[$code,$description]);}
    foreach(['admin'=>'Administrator','clerk'=>'Reception clerk'] as $name=>$description){$repo->run('INSERT IGNORE INTO security_roles(name,description,system_role) VALUES(?,?,1)',[$name,$description]);}
    $repo->run("INSERT IGNORE INTO security_role_privileges(role_id,privilege_id) SELECT r.id,p.id FROM security_roles r CROSS JOIN security_privileges p WHERE r.name='admin'");
    foreach(['dashboard.view','bookings.manage','rooms.manage','extras.manage','stock.manage','sales.view'] as $code){$repo->run("INSERT IGNORE INTO security_role_privileges(role_id,privilege_id) SELECT r.id,p.id FROM security_roles r CROSS JOIN security_privileges p WHERE r.name='clerk' AND p.code=?",[$code]);}
    $repo->run('INSERT IGNORE INTO security_accounts(user_id) SELECT id FROM users');
    $repo->run('INSERT IGNORE INTO security_user_roles(user_id,role_id) SELECT u.id,r.id FROM users u JOIN security_roles r ON r.name=u.role');
    $service->audit(null,'system.access_installed','schema','4','succeeded',['legacy_ids_preserved'=>true]);
    $repo->run('INSERT INTO security_schema(version) VALUES(1),(2),(3),(4)');
});
echo "Access-control schema installed. Existing users and financial records preserved.\n";