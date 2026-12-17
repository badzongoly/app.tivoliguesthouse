<?php
declare(strict_types=1);

use Tivoli\Security\PermissionDenied;
use Tivoli\Service\OwnerBriefing;
use Tivoli\Service\OwnerBriefingCases;
use Tivoli\Service\OwnerExceptionService;

require_once dirname(__DIR__).'/src/Security/require_login.php';
header('Cache-Control: no-store, private');
header("Content-Security-Policy: default-src 'self'; connect-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'");
if (getenv('TIVOLI_AI_COO') === '0' || getenv('TIVOLI_OWNER_REPORTS') === '0') {
    http_response_code(404);
    exit('The briefing is disabled.');
}
$access = access_service();
$actor = (int)$user['id'];
try {
    $ownerAllowed = (new OwnerExceptionService($access))->owner($actor);
} catch (Throwable) {
    http_response_code(503);
    exit('The briefing is temporarily unavailable.');
}
if (!$ownerAllowed) {
    access_audit_read_denial($actor, 'coo.denied', 'report', 'ai-coo');
    http_response_code(403);
    exit('The briefing is available only to the designated owner.');
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('The briefing is read-only.');
}

$tabs = ['briefing'=>'Morning Briefing', 'ask'=>'Ask Tivoli', 'exceptions'=>'Exceptions'];
$view = $_GET['view'] ?? 'briefing';
$caseToken = $_GET['case'] ?? '';
$page = $_GET['page'] ?? '1';
$checking = isset($_GET['check']);
if (array_diff(array_keys($_GET), ['view','case','page','check','_return_to'])
    || !is_string($view) || !isset($tabs[$view])
    || !is_string($caseToken) || ($caseToken !== '' && ($view !== 'ask' || !preg_match('/^[a-f0-9]{20}$/D', $caseToken)))
    || !is_string($page) || !preg_match('/^[1-9]\d{0,6}$/D', $page) || ($page !== '1' && $view !== 'exceptions')
    || ($checking && $_GET['check'] !== '1')) {
    http_response_code(400);
    exit('Choose a briefing tab.');
}

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
try {
    // Bind the in-page refresh to this login. The value carries no authentication authority.
    $scope = $_SESSION['form_return_scope'] ??= bin2hex(random_bytes(16));
    if ($checking && !hash_equals($scope, $_SERVER['HTTP_X_TIVOLI_BRIEFING'] ?? '')) {
        throw new PermissionDenied();
    }
    if ($view === 'exceptions') {
        $figures = null;
        $cases = (new OwnerBriefingCases($access, $now->format('Y-m-d H:i:s'), access_config()))->read($actor);
    } else {
        ['figures'=>$figures, 'cases'=>$cases] = (new OwnerBriefing($access->repo))
            ->combined($access, $actor, access_config(), $now);
    }
    $user = access_current(false);
    if (!$user || (int)$user['id'] !== $actor || $user['must_change_password']) throw new PermissionDenied();
    $access->requirePrivilege($actor, 'reports.view');
    $access->audit($actor, $checking ? 'coo.checked' : 'coo.viewed', 'report', 'ai-coo', 'succeeded', [
        'view'=>$view, 'incomplete'=>$cases['unavailable'] || $cases['limited']
            || !empty($figures['yesterday']['warnings']) || !empty($figures['previous']['warnings']),
    ]);
} catch (PermissionDenied) {
    access_audit_read_denial($actor, 'coo.denied', 'report', 'ai-coo');
    http_response_code(403);
    exit('The briefing is available only to the designated owner.');
} catch (Throwable) {
    http_response_code(503);
    exit('The briefing could not be verified. Please try again or open the Dashboard.');
}

$layoutTitle = 'AI COO';
$layoutPage = 'ai-coo';
$page = (int)$page;
if (!$checking) {
    require dirname(__DIR__).'/templates/layouts/start.php';
    ?>
    <nav class="workspace-tab-strip" aria-label="AI COO">
        <?php foreach ($tabs as $tab => $label): ?>
            <a href="<?=access_h(access_url('ai-coo.php?view='.$tab))?>" <?=$tab === $view ? 'aria-current="page"' : ''?>><?=access_h($label)?></a>
        <?php endforeach ?>
    </nav>
    <div id="coo" data-scope="<?=access_h($scope)?>">
        <div id="coo-notice" role="status" tabindex="-1" hidden></div>
    <?php
}
require dirname(__DIR__).'/templates/ai-coo/content.php';
if (!$checking) {
    echo '</div>';
    require dirname(__DIR__).'/templates/layouts/end.php';
}
