<?php
declare(strict_types=1);

use Tivoli\Repository\OwnerReports;
use Tivoli\Service\DailySummary;
use Tivoli\Service\OpenClawAccess;

ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cross-Origin-Resource-Policy: same-origin');
if (getenv('TIVOLI_TEST_MODE') === '1') header('X-Tivoli-Test-Mode: synthetic');
require dirname(__DIR__,3).'/bootstrap/security.php';

try {
    $access = access_service();
    $grant = new OpenClawAccess($access);
    // Apache may retain Authorization in the request headers without exporting it to PHP's server variables.
    // Normalize it once for both the initial grant check and the final post-report verification.
    $server = $_SERVER;
    if (PHP_SAPI === 'apache2handler' && function_exists('getallheaders')) {
        $authorization = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') !== 0) continue;
            $authorization = $authorization === null || $authorization === $value ? $value : '';
        }
        $server['HTTP_AUTHORIZATION'] = $authorization ?? '';
    }
    $status = $grant->authorize($server);
    if ($status === 200) {
        try {
            $filters = DailySummary::filters($_SERVER['QUERY_STRING'] ?? '',
                new DateTimeImmutable('now',new DateTimeZone('Africa/Accra')));
        } catch (InvalidArgumentException $invalid) {
            $status = 400;
        }
    }
    if ($status === 200) {
        $report = (new OwnerReports($access->repo))->read($filters);
        $json = json_encode(DailySummary::project($filters,$report),JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if ($grant->release($server,$filters['end'])) {
            echo $json;
            exit;
        }
        $status = 401;
    } else {
        $grant->record($status);
    }
} catch (Throwable $error) {
    $status = 503;
    if (isset($grant)) {
        try { $grant->record(503); } catch (Throwable $ignored) { /* Fail closed. */ }
    }
}
http_response_code($status);
if ($status === 401) header('WWW-Authenticate: Bearer realm="Tivoli Daily Summary"');
if ($status === 405) header('Allow: GET');
if ($status === 429) header('Retry-After: 60');
echo json_encode(['error'=>match ($status) {
    400=>'invalid_request',401=>'unauthorized',403=>'forbidden',404=>'unavailable',
    405=>'method_not_allowed',429=>'too_many_requests',default=>'temporarily_unavailable'
}]);
