<?php
use Tivoli\Domain\Stay\StayRules;
use Tivoli\Repository\OwnerReports;

require_once dirname(__DIR__).'/layouts/context.php';
$money = static function (?int $minor): string {
    if ($minor === null || $minor === PHP_INT_MIN) return 'Unavailable';
    return 'GH₵'.preg_replace('/\B(?=(\d{3})+\.)/', ',', StayRules::decimal($minor));
};
$link = static fn(string $path): string => access_h(access_url($path));
$caseId = static fn(array $item): string => substr(hash('sha256', $item['key']), 0, 20);
$rows = $cases['rows'];
$first = $rows[0] ?? null;
$partial = $cases['unavailable'] || $cases['limited'];
$empty = $partial ? 'No open cases in the available sources. Coverage is incomplete.' : 'No open cases found in the checked workflows.';
$summary = !$first ? $empty : match ($first['type']) {
    'cash' => $money($first['amount_minor']).' '.($first['overdue'] ? 'is overdue for deposit' : 'is awaiting deposit').'. Check with '.$first['responsible'].'.',
    'deposit' => 'Check the wallet for the '.$money($first['amount_minor']).' deposit. Avoid a repeat deposit.',
    default => $first['title'].' · '.$first['state'],
};
$checkPath = 'ai-coo.php?view='.$view.($caseToken ? '&case='.$caseToken : '').($page > 1 ? '&page='.$page : '');
$revision = hash('sha256', serialize([$figures, $rows, $cases['coverage'], $now->format('Y-m-d')]));
if ($figures) {
    $day = $figures['yesterday'];
    $date = $day['date'];
    $previous = $figures['previous'];
    $delta = $figures['change']['payments_minor'];
    $comparison = match ($delta) {
        null => 'Comparison unavailable',
        0 => 'Same as '.display_date($previous['date']),
        default => $money(abs($delta)).($delta > 0 ? ' more' : ' less').' than '.display_date($previous['date']),
    };
    $dailyPath = 'owner_reports.php?view=daily&end='.$date;
    $cashPath = 'owner_reports.php?view=cash&start='.$date.'&end='.$date;
    $expensePath = 'owner_reports.php?view=monthly&month='.substr($date,0,7).'&detail=expenses';
    $channels = [];
    foreach ($day['channels'] ?? [] as $method=>$amount) {
        if ($amount !== 0 || in_array($method, ['cash','momo'], true)) $channels[] = OwnerReports::METHODS[$method].' '.$money($amount);
    }
    $split = $channels ? implode(' · ', $channels) : 'Payment split unavailable';
    $stays = ($day['arrivals'] ?? 'Unknown').' arrivals · '.($day['departures'] ?? 'Unknown').' departures';
}
?>
<div id="coo-content" data-revision="<?=$revision?>" data-view="<?=$view?>" data-open="<?=$cases['open']?>" data-partial="<?=(int)$partial?>"
     data-next="<?=1800 - $now->getTimestamp() % 1800?>">
<?php if ($view === 'briefing'):
    $hour = (int)$now->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $name = preg_split('/\s+/u', trim($user['name']))[0] ?? '';
?>
    <section class="coo-hero">
        <img src="<?=$link('assets/images/ai-coo-guesthouse.svg')?>" alt="">
        <div>
            <span><?=$now->format('D, j M Y')?> · Accra</span>
            <h1><?=access_h($greeting.($name !== '' ? ', '.$name : ''))?>.</h1>
            <p><?=access_h($first ? 'Check first · '.$summary : $empty)?></p>
        </div>
    </section>
    <div class="coo-bar">
        <h2>Yesterday <small><?=display_date($date)?></small></h2>
        <a href="<?=$link($dailyPath)?>">Daily Overview →</a>
    </div>
    <div class="coo-metrics">
        <?php foreach ([
            ['money','Recorded payments',$money($day['payments_minor']),$comparison,$cashPath],
            ['report','Posted expenses',$money($day['expenses_minor']),'View monthly expense details',$expensePath],
            ['stays','Rooms occupied at close',$day['occupied_rooms'] ?? 'Unavailable',$stays,$dailyPath],
        ] as [$icon,$label,$value,$caption,$path]): ?>
            <a href="<?=$link($path)?>">
                <span><?=workspace_icon($icon)?><?=access_h($label)?></span>
                <strong><?=access_h($value)?></strong>
                <small><?=access_h($caption)?></small>
            </a>
        <?php endforeach ?>
    </div>
    <div class="coo-bar coo-split">
        <span><?=access_h($split)?></span>
        <a href="<?=$link('ai-coo.php?view=ask')?>"><?=workspace_icon('coo')?>Ask Tivoli</a>
    </div>
<?php elseif ($view === 'exceptions'): ?>
    <div class="coo-bar">
        <h1>Exceptions</h1>
        <a href="<?=$link('reminders.php')?>">Reminders →</a>
    </div>
    <p class="coo-sub">Open cases and weekly audit reminders, in priority order. Make decisions in the original workflow.</p>
<?php else: ?>
    <h1>Ask Tivoli</h1>
    <p class="coo-sub">Ask about yesterday’s figures or current exceptions. Answers use fixed rules on this device. Your question stays in this tab.</p>
<?php endif ?>
<?php if (!empty($day['warnings'])): ?>
    <p class="coo-warning"><?=access_h(implode(' ', $day['warnings']))?></p>
<?php endif ?>
<?php if ($partial): ?>
    <p class="coo-warning">Partial results. <?= $cases['unavailable'] ? 'Some sources could not be checked. ' : '' ?><?= $cases['limited'] ? 'Some workflows are outside your access.' : '' ?></p>
<?php endif ?>
<?php if ($view === 'ask'): ?>
    <?php require __DIR__.'/ask.php' ?>
<?php else: ?>
    <?php require __DIR__.'/cases.php' ?>
<?php endif ?>
    <div class="coo-monitor">
        <div><strong>Checked <?=display_date($cases['as_of'])?> UTC</strong>
            <span data-monitor>Read-only · Refresh to check again</span>
        </div>
        <a class="coo-secondary" data-check href="<?=$link($checkPath)?>">Check Now</a>
    </div>
</div>
