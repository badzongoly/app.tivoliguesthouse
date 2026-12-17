<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use RuntimeException;
use Tivoli\Service\AccessService;

/** Reject ordinary installations, including lookalike databases on another instance. */
final class SyntheticGuard
{
    public static function verify(AccessService $access): void
    {
        if (getenv('TIVOLI_TEST_MODE') !== '1') {
            throw new RuntimeException('Only a marked test installation is supported.');
        }
        $r = $access->repo;
        $server = $r->run('SELECT DATABASE() db_name, @@port port, @@datadir dir, CURRENT_USER() account')->fetch();
        $dir = realpath(dirname(__DIR__, 2).'/.local-setup/auth-test-mysql');
        $canonical = static fn(string $path): string => strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        if (!$server || !$dir || (int)$server['port'] !== 3307 || $server['db_name'] !== 'tivoli_auth_test'
            || $server['account'] !== 'tivoli_auth_test@127.0.0.1'
            || $canonical($server['dir']) !== $canonical($dir)
            || $canonical($dir) !== $canonical(dirname(__DIR__,2).'/.local-setup/auth-test-mysql')
            || $r->run('SELECT marker FROM security_test_marker')->fetchColumn() !== 'synthetic-auth-only-v1') {
            throw new RuntimeException('Unverified synthetic database. No action allowed.');
        }
    }
}
