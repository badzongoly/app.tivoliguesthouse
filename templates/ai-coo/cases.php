<?php
$brief = $view === 'briefing';
$size = $brief ? 3 : 15;
$pages = max(1, (int)ceil(count($rows) / $size));
$current = min($page, $pages);
$visible = array_slice($rows, ($current - 1) * $size, $size);
?>
<div class="coo-bar">
    <h2><?=$brief ? 'Needs attention' : 'Open cases'?> <small><?=$cases['open']?></small></h2>
    <?php if ($brief): ?>
        <a href="<?=$link('ai-coo.php?view=exceptions')?>">All Exceptions →</a>
    <?php else: ?>
        <a href="<?=$link('owner-exceptions.php')?>">Owner Exceptions →</a>
    <?php endif ?>
</div>
<?php if (!$brief): ?>
    <p class="coo-sub"><?=$cases['critical']?> critical · <?=$cases['overdue']?> overdue · <?=$cases['decisions']?> awaiting a decision</p>
<?php endif ?>
<div class="coo-sheet">
    <?php if (!$visible): ?><p class="coo-empty"><?=access_h($empty)?></p><?php endif ?>
    <?php foreach ($visible as $item):
        $urgent = $item['critical'] || $item['overdue'] || $item['unavailable'];
        $id = $caseId($item);
    ?>
        <details data-case="<?=$id?>">
            <summary>
                <span class="coo-icon"><?=workspace_icon(match($item['type']){
                    'weekly','legacy_room','legacy_area','housekeeping','routine'=>'rooms',
                    'purchase','stock_issue','stock_count'=>'extras',default=>'money',
                })?></span>
                <span class="coo-item">
                    <strong><?=access_h($item['title'])?></strong>
                    <small><?=access_h($item['state'])?><?php if ($item['amount_minor'] !== null): ?> · <?=access_h($money($item['amount_minor']))?><?php endif ?></small>
                </span>
                <span class="coo-badge <?=$urgent ? 'urgent' : ''?>"><?=access_h($item['priority'])?></span>
            </summary>
            <div class="coo-detail">
                <p><?=access_h($item['why'])?></p>
                <dl>
                    <div><dt>Source</dt><dd><?=access_h($item['category'].' · '.$item['reference'])?></dd></div>
                    <div><dt>Responsible</dt><dd><?=access_h($item['responsible'])?></dd></div>
                    <div><dt>Due</dt><dd><?=access_h(display_date($item['due']) ?: 'No date set')?></dd></div>
                </dl>
                <h3>Recommended next step</h3>
                <p><?=access_h($item['recommendation'])?></p>
                <div class="coo-links">
                    <?php if ($item['path'] !== ''): ?>
                        <a class="coo-primary" href="<?=$link($item['path'])?>">Open <?=access_h(match ($item['type']) {
                            'cash','deposit'=>'Deposits', 'weekly','legacy_area','legacy_room','routine'=>'Weekly Audits',
                            'purchase','provider'=>'Purchases', 'expense'=>'Expenses', 'handover'=>'Shift Handover',
                            'stock_issue'=>'Stock Issues', 'stock_count'=>'Stock Counts', 'housekeeping'=>'Housekeeping',
                            'payroll'=>'Payroll', 'recovery'=>'Guest Stay', default=>'Source Record',
                        })?> →</a>
                    <?php endif ?>
                    <?php if ($item['register_path'] !== ''): ?>
                        <a href="<?=$link($item['register_path'])?>">View in Owner Exceptions</a>
                    <?php endif ?>
                    <a href="<?=$link('ai-coo.php?view=ask&case='.$id)?>"><?=workspace_icon('coo')?>Ask Tivoli</a>
                </div>
            </div>
        </details>
    <?php endforeach ?>
</div>
<?php if (!$brief): ?>
    <div class="coo-bar">
        <a href="<?=$link('owner-exceptions.php?view=resolved')?>">Resolved Exceptions →</a>
        <?php if ($pages > 1): ?>
            <div class="coo-links">
                <?php if ($current > 1): ?><a href="<?=$link('ai-coo.php?view=exceptions&page='.($current-1))?>">Previous</a><?php endif ?>
                <small>Page <?=$current?> of <?=$pages?></small>
                <?php if ($current < $pages): ?><a href="<?=$link('ai-coo.php?view=exceptions&page='.($current+1))?>">Next</a><?php endif ?>
            </div>
        <?php endif ?>
    </div>
<?php endif ?>
