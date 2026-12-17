<?php
// Pre-render permitted answers. A question is never a URL, form field, model request or audit detail.
$focus = null;
if ($caseToken !== '') {
    foreach ($rows as $item) {
        if ($caseId($item) === $caseToken) { $focus = $item; break; }
    }
}
$answers = [];
$when = display_date($date);
$exceptions = 'ai-coo.php?view=exceptions';
$answers['overview'] = ['How did we do yesterday?',
    $when.' · Recorded payments '.$money($day['payments_minor']).'. Posted expenses '.$money($day['expenses_minor']).'. '.$stays.'.',
    $dailyPath, 'Daily Overview'];
$answers['payments'] = ['How much came in by cash and MoMo?',
    $when.' · '.$split.'. Recorded payments total '.$money($day['payments_minor']).'. This includes posted receipt corrections when available.',
    $cashPath, 'Cash & MoMo'];
$answers['compare'] = ['How do payments compare with last week?',
    $when.' · '.$money($day['payments_minor']).'. '.$comparison.'. Last week’s same weekday total was '.$money($previous['payments_minor']).'.',
    $dailyPath, 'Daily Overview'];
$answers['expenses'] = ['What were yesterday’s expenses?',
    $when.' · Posted expenses total '.$money($day['expenses_minor']).' by expense date. Pending requests are excluded. This figure alone cannot establish what was paid out.',
    $expensePath, 'Monthly Expense Details'];
$answers['stays'] = ['How many rooms were occupied?',
    $when.' · Rooms occupied at close · '.($day['occupied_rooms'] ?? 'Unavailable').'. '.$stays.'.',
    $dailyPath, 'Daily Overview'];
$answers['profit'] = ['What about revenue or profit?',
    'Payments and earned revenue can fall on different dates. Subtracting posted expenses from receipts would omit other costs. Check the Monthly Review for the full picture.',
    'owner_reports.php?view=monthly&month='.substr($date,0,7), 'Monthly Review'];
$answers['due'] = ['When is a deposit due?',
    'Deposit cash receipts in full by the next day. Track expenses separately. For money already dispatched, check the wallet before taking any further step.',
    $exceptions, 'Exceptions'];

$explain = static function (array $item) use ($money): string {
    $parts = [$item['title'], $item['state']];
    if ($item['amount_minor'] !== null) $parts[] = $money($item['amount_minor']);
    $parts[] = $item['responsible'];
    if ($item['due'] !== '') $parts[] = 'Due '.display_date($item['due']);
    return implode(' · ', $parts).'. '.$item['why'].' '.$item['recommendation'];
};
$groups = [
    'priority'=>['What needs my attention first?', $rows],
    'approval'=>['What needs my decision?', array_filter($rows, static fn($r)=>$r['decision'])],
    'deposit'=>['Which deposits need checking?', array_filter($rows, static fn($r)=>in_array($r['type'], ['cash','deposit'], true))],
    'property'=>['Which property issues are open?', array_filter($rows, static fn($r)=>in_array($r['type'], ['weekly','routine','legacy_area','legacy_room','housekeeping'], true))],
    'overdue'=>['What is overdue?', array_filter($rows, static fn($r)=>$r['overdue'])],
];
foreach ($groups as $key=>[$question,$matches]) {
    $top = reset($matches);
    $answer = $top ? count($matches).' matching '.(count($matches) === 1 ? 'case' : 'cases').'. First up · '.$explain($top)
        : ($partial ? 'No matches in the available sources. Some workflows could not be checked.' : 'No matching open cases in the checked workflows.');
    $answers[$key] = [$question, $answer, ($top['path'] ?? '') ?: $exceptions, !empty($top['path']) ? 'Open Source Record' : 'Exceptions'];
}
if ($caseToken !== '') {
    $answers['case'] = ['What should I check on this case?', $focus ? $explain($focus) :
        'This case is no longer in the available open list. Check the register for its latest status.',
        ($focus['path'] ?? '') ?: 'owner-exceptions.php', $focus && $focus['path'] ? 'Open Source Record' : 'Owner Exceptions'];
}
$answers['readonly'] = ['Can you perform that action?',
    'I can explain a case. Use the original workflow for approvals, payments, reminders or changes.', $exceptions, 'Exceptions'];
$answers['other'] = ['What can I ask?',
    'I can show yesterday’s payments, the same weekday last week, expenses, occupied rooms or current exceptions. Choose a question below or use the Dashboard for other dates.',
    'owner_reports.php', 'Dashboard'];
$initial = $caseToken !== '' ? 'case' : 'priority';
?>
<div class="coo-sheet coo-ask">
    <div id="coo-answer" role="status" tabindex="-1" data-answer="<?=$initial?>">
        <?php foreach ($answers as $topic=>[$question,$answer,$path,$label]): ?>
            <div data-topic="<?=$topic?>" <?=$topic === $initial ? '' : 'hidden'?>>
                <h2><?=access_h($question)?></h2>
                <p><?=access_h($answer)?></p>
                <div class="coo-links">
                    <a href="<?=$link($path)?>"><?=access_h($label)?> →</a>
                    <?php if ($topic === 'compare'): ?><a href="<?=$link('owner_reports.php?view=daily&end='.$previous['date'])?>">Previous Week →</a><?php endif ?>
                    <?php if (isset($groups[$topic]) && $path !== $exceptions): ?><a href="<?=$link($exceptions)?>">All Exceptions →</a><?php endif ?>
                </div>
            </div>
        <?php endforeach ?>
    </div>
    <div class="coo-options" hidden>
        <?php foreach (array_merge($caseToken ? ['case'] : [], ['priority','overview','approval','payments','deposit','compare','expenses','stays','property','overdue']) as $topic): ?>
            <button type="button" data-ask="<?=$topic?>"><?=access_h($answers[$topic][0])?></button>
        <?php endforeach ?>
    </div>
    <div class="coo-input" role="group" aria-label="Ask Tivoli" hidden>
        <input type="text" id="coo-question" aria-label="Ask about yesterday or open exceptions" autocomplete="off" spellcheck="false" maxlength="180" placeholder="Ask a question…">
        <button type="button" class="coo-primary" data-send>Ask</button>
    </div>
    <noscript>Enable JavaScript for questions, or open the linked workflow directly.</noscript>
</div>
