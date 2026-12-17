<?php
declare(strict_types=1);

namespace Tivoli\Service;

use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Tivoli\Security\PermissionDenied;

/** A single daily-summary grant. Staff sessions never authenticate an API call. */
final class OpenClawAccess
{
    public function __construct(private readonly AccessService $access) {}

    public static function secure(array $server): bool
    {
        if (in_array(strtolower($server['HTTPS'] ?? ''), ['1','on'], true)) return true;
        // A per-installation switch keeps XAMPP's exception out of shared web server settings.
        $path = dirname(__DIR__,2).'/config/openclaw.local.php';
        $local = is_file($path) && (require $path) === true
            && in_array($server['SERVER_ADDR'] ?? '', ['127.0.0.1','::1'], true)
            && !isset($server['HTTP_FORWARDED']) && !isset($server['HTTP_X_FORWARDED_FOR']);
        return ($local || getenv('TIVOLI_TEST_MODE') === '1' || getenv('TIVOLI_API_ALLOW_LOCAL_HTTP') === '1')
            && in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
            && preg_match('/\A(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?\z/i', $server['HTTP_HOST'] ?? '') === 1;
    }

    private function slot(bool $lock = false): ?array
    {
        $repo = $this->access->repo;
        if (!$repo->run("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name='security_openclaw' AND engine='InnoDB'")->fetchColumn()) return null;
        return $repo->run('SELECT operation_key,key_hash,issued_by,account_version,expires_at,
            expires_at > UTC_TIMESTAMP() AS current_key FROM security_openclaw WHERE id=1'.
            ($lock ? ' FOR UPDATE' : ''))->fetch() ?: null;
    }

    /** Read employment status only. The interactive login helper may process exits. */
    private function eligible(int $actor): ?int
    {
        $repo = $this->access->repo;
        $version = $repo->run('SELECT session_version FROM security_accounts
            WHERE user_id=? AND active=1 AND must_change_password=0',[$actor])->fetchColumn();
        if ($version === false || !$repo->isAdmin($actor)
            || array_diff(['hr.settings','reports.view'], $repo->privileges($actor))) return null;
        if ($repo->run("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_schema'")->fetchColumn()
            && $repo->run("SELECT 1 FROM hr_staff WHERE user_id=? AND (status IN ('suspended','exited')
                OR (status='exit_scheduled' AND exit_at<=UTC_DATE())) LIMIT 1",[$actor])->fetchColumn()) return null;
        return (int)$version;
    }

    private function manager(int $actor): int
    {
        $version = $this->eligible($actor);
        if ($version === null || !self::secure($_SERVER)) {
            $this->access->audit($actor,'openclaw.settings','integration','daily_summary','denied');
            throw new PermissionDenied('Use a secure connection and an administrator account with report and settings access.');
        }
        return $version;
    }

    private function enabled(): bool
    {
        return getenv('TIVOLI_OPENCLAW_DISABLED') !== '1' && getenv('TIVOLI_OWNER_REPORTS') !== '0';
    }

    private function current(?array $slot): bool
    {
        return $slot && $this->enabled() && $slot['key_hash'] !== null && $slot['current_key']
            && $this->eligible((int)$slot['issued_by']) === (int)$slot['account_version'];
    }

    public function status(int $actor): array
    {
        $this->manager($actor);
        $slot = $this->slot();
        return ['installed'=>$slot !== null, 'active'=>$this->current($slot),
            'enabled'=>$this->enabled(), 'has_key'=>isset($slot['key_hash']), 'expires_at'=>$slot['expires_at'] ?? null,
            'operation_key'=>$slot['operation_key'] ?? ''];
    }

    public function change(int $actor, int $sessionVersion, string $action, string $operationKey, string $password): ?string
    {
        if ($this->manager($actor) !== $sessionVersion) throw new PermissionDenied('Sign in again.');
        try {
            $this->access->reauthenticate($actor,$password);
        } catch (PDOException $error) {
            throw $error;
        } catch (RuntimeException $error) {
            throw new InvalidArgumentException('Password confirmation failed or is temporarily limited.');
        }
        return $this->access->transaction(function () use ($actor,$sessionVersion,$action,$operationKey): ?string {
            $version = $this->manager($actor);
            if ($version !== $sessionVersion) throw new PermissionDenied('Sign in again.');
            $slot = $this->slot(true);
            // The one-use operation key changes atomically with the grant. Retries cannot issue another key.
            $allowed = isset($slot['key_hash']) ? ['rotate','revoke'] : ['issue'];
            if (!$slot || !hash_equals($slot['operation_key'],$operationKey) || !in_array($action,$allowed,true)) {
                throw new InvalidArgumentException('This request is no longer current. Reload OpenClaw settings.');
            }
            $revoke = $action === 'revoke';
            if (!$revoke && !$this->enabled()) throw new InvalidArgumentException('Daily Summary access is disabled on this server.');
            $secret = $revoke ? null : 'tiv_'.bin2hex(random_bytes(32));
            $this->access->repo->run('UPDATE security_openclaw SET operation_key=?,key_hash=?,issued_by=?,
                account_version=?,expires_at=IF(?=1,NULL,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 90 DAY)) WHERE id=1',
                [bin2hex(random_bytes(16)), $revoke ? null : hash('sha256',$secret), $revoke ? null : $actor,
                    $revoke ? null : $version, (int)$revoke]);
            $this->access->audit($actor,'openclaw.'.$action,'integration','daily_summary','succeeded',
                ['previous_issuer'=>$slot['issued_by']]);
            return $secret;
        });
    }

    private function credential(string $authorization, ?array $slot): bool
    {
        return preg_match('/\ABearer (tiv_[0-9a-f]{64})\z/', $authorization, $match) === 1
            && isset($slot['key_hash']) && hash_equals($slot['key_hash'], hash('sha256',$match[1]))
            && $this->current($slot);
    }

    private function quota(string $identity, int $limit): bool
    {
        $repo = $this->access->repo;
        $bucket = hash_hmac('sha256','openclaw.daily|'.$identity,access_config()['audit_key']);
        // The atomic increment also works across PHP workers. Keep bounded counters during a burst.
        $repo->run("INSERT INTO security_throttle(bucket,attempts,started_at) VALUES(?,1,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE attempts=IF(started_at<=UTC_TIMESTAMP()-INTERVAL 1 MINUTE,1,LEAST(attempts+1,1000)),
            started_at=IF(attempts=1,UTC_TIMESTAMP(),started_at)",[$bucket]);
        return (int)$repo->run('SELECT attempts FROM security_throttle WHERE bucket=?',[$bucket])->fetchColumn() <= $limit;
    }

    /** No business record writes. Authentication and audit metadata use the existing security tables. */
    public function authorize(array $server): int
    {
        if (!self::secure($server)) return 403;
        if (!$this->enabled()) return 404;
        if (!$this->quota('ip|'.($server['REMOTE_ADDR'] ?? 'unknown'),60)) return 429;
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET') return 405;
        if (!empty($server['PATH_INFO']) || !empty($server['HTTP_TRANSFER_ENCODING'])
            || ($server['CONTENT_LENGTH'] ?? '0') !== '0') return 400;
        $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!$this->credential($header,$this->slot())) return 401;
        return $this->quota('grant',30) ? 200 : 429;
    }

    public function record(int $status, ?string $date = null): void
    {
        $this->access->audit(null,'openclaw.daily_summary','integration','daily_summary',
            $status===200 ? 'succeeded' : ($status===503 ? 'failed' : 'denied'),
            ['client'=>'openclaw','status'=>$status,'date'=>$date]);
    }

    public function release(array $server, string $date): bool
    {
        // The reporting snapshot has ended. Serialize this final check and audit against key rotation.
        return $this->access->transaction(function () use ($server,$date) {
            $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            $slot = $this->slot(true);
            if (!$this->credential($header,$slot)) {
                $this->record(401);
                return false;
            }
            $this->access->audit(null,'openclaw.daily_summary','integration','daily_summary','succeeded',
                ['client'=>'openclaw','status'=>200,'date'=>$date,'issuer_id'=>(int)$slot['issued_by']]);
            return true;
        });
    }
}
