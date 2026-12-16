<?php
if (PHP_SAPI !== 'cli') exit(1);
putenv('TIVOLI_TEST_MODE=1');
require dirname(__DIR__,2).'/bootstrap/security.php';
$r = access_service()->repo;
if ((int)$r->run('SELECT @@port')->fetchColumn() !== 3307
    || $r->run('SELECT DATABASE()')->fetchColumn() !== 'tivoli_auth_test'
    || $r->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1') exit(2);

$scope = $argv[2] ?? 'all';
if (!in_array($scope, ['all','hr'], true)) exit(3);
$name = $scope === 'hr' ? 'security_test_hr_audit_failure' : 'security_test_audit_failure';
switch ($argv[1] ?? '') {
    case 'enable':
        $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic audit failure'";
        $body = $scope === 'hr' ? "BEGIN IF NEW.action LIKE 'hr.%' THEN $signal; END IF; END" : $signal;
        $r->db->exec("CREATE TRIGGER $name BEFORE INSERT ON security_audit FOR EACH ROW $body");
        break;
    case 'disable':
        $r->db->exec("DROP TRIGGER IF EXISTS $name");
        break;
    default:
        exit(3);
}
