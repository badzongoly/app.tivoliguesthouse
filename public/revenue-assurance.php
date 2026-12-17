<?php
declare(strict_types=1);

use Tivoli\Assurance\ReportService;
use Tivoli\Security\PermissionDenied;

require_once dirname(__DIR__).'/src/Security/require_login.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

try {
    $actor = (int)$user['id'];
    $service = new ReportService(access_service());
    $service->permit($actor);
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['POST','GET','HEAD'], true)) {
        header('Allow: GET, HEAD, POST');
        http_response_code(405);
        exit('Unsupported report request.');
    }
    $post = $method === 'POST';
    if ($post) access_check_csrf();
    $input = $post ? $_POST : $_GET;
    $fields = $post ? ['csrf','action','kind','end','key','run','view'] : ['view','end','run','kind'];
    if (array_diff(array_keys($input), $fields) || array_filter($input, static fn($v)=>!is_string($v))) {
        throw new InvalidArgumentException();
    }
    $view = $input['view'] ?? ($input['kind'] ?? 'daily');
    if (!in_array($view, ['daily','weekly','queue'], true)) throw new InvalidArgumentException();
    $kind = $view === 'queue' ? ($input['kind'] ?? 'daily') : $view;
    $end = $input['end'] ?? '';
    $run = $input['run'] ?? '';
    if ($post) {
        if ($end === '' || ($input['kind'] ?? '') !== $kind) throw new InvalidArgumentException();
        switch ($input['action'] ?? '') {
            case 'generate':
                $run = $service->generate($actor, $kind, $end, $input['key'] ?? '')['run_id'];
                break;
            case 'acknowledge':
                $service->acknowledge($actor, $kind, $end, $run);
                break;
            default:
                throw new InvalidArgumentException();
        }
        header('Location: '.access_url('revenue-assurance.php?'.http_build_query(compact('view','kind','end','run'))), true, 303);
        exit;
    }
    $result = $service->view($actor, $kind, $end, $run);
} catch (Throwable $error) {
    $code = $error instanceof PermissionDenied || http_response_code() === 403 ? 403
        : ($error instanceof InvalidArgumentException ? 400 : 503);
    http_response_code($code);
    exit(match ($code) {
        403 => 'Owner access or a fresh sign-in is required.',
        400 => 'Choose a completed day or a Sunday ending a completed week. Check the report link.',
        default => 'The report or its audit record is unavailable. Use the existing Finance and Owner Exceptions pages.',
    });
}

$layoutTitle = 'Revenue Assurance';
require dirname(__DIR__).'/templates/layouts/start.php';
require dirname(__DIR__).'/templates/assurance/report.php';
require dirname(__DIR__).'/templates/layouts/end.php';
