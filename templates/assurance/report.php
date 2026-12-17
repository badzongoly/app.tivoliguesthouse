<?php
use Tivoli\Domain\Stay\StayRules;
$r = $result['report'];
$kind = $r['kind'];
$end = $r['end'];
$run = $result['archived'] ? $r['run_id'] : '';
$labels = ['daily'=>'Daily briefing','queue'=>'Investigation queue','weekly'=>'Monday review'];
$h = static fn($v)=>access_h((string)$v);
$money = static fn(?int $minor)=>$minor === null ? 'Unknown' : 'GHS '.StayRules::decimal($minor);
$link = static fn(array $q)=>access_url('revenue-assurance.php?'.http_build_query($q));
$periodPath = $kind === 'daily' ? 'finance.php?page=daily&date='.$end : 'finance.php?page=weekly&start='.$r['start'];
$source = static function(string $value) use ($periodPath): string {
    if (str_starts_with($value,'owner_reports.php') && getenv('TIVOLI_OWNER_REPORTS')==='0') return access_url($periodPath);
    if (!preg_match('/^(?:finance|financial-corrections|owner-exceptions|occupancy|expenses|stock-counts|stock-issues|owner_reports|handover|purchases|payroll|housekeeping|weekly-audits)\.php(?:[?#][a-zA-Z0-9.=&%_+:#~-]*)?$/D',$value)) {
        return access_url('owner-exceptions.php');
    }
    return access_url($value);
};
$metrics = $r['metrics'];
$findings = $r['findings'];
$week = $r['weekly'];
$summary = $r['summary'];
$asOf = strtotime($r['as_of'].' UTC');
$stale = $result['archived'] && ($result['superseded'] || time()-$asOf >= 60);
?>
<link rel="stylesheet" href="<?=$h(workspace_asset_url('assets/css/assurance.css'))?>">
<script defer src="<?=$h(workspace_asset_url('assets/js/assurance.js'))?>"></script>
<div class="assurance">
  <header class="ra-head">
    <div><p class="ra-tag">Tivoli · Owner only</p><h1><?=$labels[$view]?></h1>
      <p><?=$h($r['start'] === $end ? $end : $r['start'].' to '.$end)?> · Ghana calendar · GHS</p>
    </div>
    <button class="ra-print" type="button">Print report</button>
  </header>
  <nav aria-label="Revenue assurance">
    <?php foreach ($labels as $key=>$label):
      $q = $key === 'queue' || $key === $kind ? compact('kind','end','run') : []; ?>
      <a href="<?=$h($link(['view'=>$key]+$q))?>" <?=$key===$view?'aria-current="page"':''?>><?=$label?></a>
    <?php endforeach ?>
  </nav>
  <div class="ra-controls">
    <form method="get" action="<?=$h(access_url('revenue-assurance.php'))?>">
      <input type="hidden" name="view" value="<?=$view?>"><input type="hidden" name="kind" value="<?=$kind?>">
      <label><?=$kind === 'weekly' ? 'Week ending Sunday' : 'Completed day'?>
        <input type="date" name="end" value="<?=$h($end)?>" max="<?=$h(gmdate('Y-m-d',strtotime('yesterday UTC')))?>" required>
      </label>
      <button>Review current records</button>
    </form>
    <?php foreach ($run && !$result['seen'] ? ['generate','acknowledge'] : ['generate'] as $action): ?>
      <form method="post" action="<?=$h(access_url('revenue-assurance.php'))?>">
        <?php foreach (compact('action','view','kind','end')+['csrf'=>access_csrf(),'key'=>bin2hex(random_bytes(16)),'run'=>$run] as $name=>$value): ?>
          <input type="hidden" name="<?=$name?>" value="<?=$h($value)?>">
        <?php endforeach ?>
        <button <?=$action==='generate'?'class="ra-primary"':''?>><?=$action==='generate' ? ($result['history']?'Regenerate and save':'Generate and save') : 'Mark report as read'?></button>
      </form>
    <?php endforeach ?>
    <a href="#history">Saved runs (<?=count($result['history'])?>)</a>
  </div>
  <div class="ra-body">
    <p class="ra-meta"><strong><?=$run ? ($result['superseded']?'Superseded report':'Saved report') : 'Current preview'?></strong>
      · Read at <?=$h($r['as_of'])?> UTC · Explanations <?=$h($r['explanation']['status'])?>
      <?=$result['seen']?' · Marked read '.$h($result['seen']).' UTC':''?></p>
    <?php if ($run): ?><p class="ra-alert"><?=$stale?'This snapshot may be stale. ':''?>All current positions below reflect the saved cutoff. Refresh before deciding. Marking a report read keeps every case open at its source.</p><?php endif ?>
    <?php if (!$r['complete']): ?><p class="ra-alert" role="alert">Evidence is incomplete. Check <a href="#coverage">source coverage</a> before relying on these figures. Missing data can hide open cases.</p><?php endif ?>
    <?php if ($view !== 'queue'): ?>
      <div class="ra-cards">
        <?php foreach (['gross'=>'Original collections','cost'=>'Incurred costs','paid_costs'=>'Cost payments','outstanding'=>'Tracked cash outstanding now'] as $key=>$label): ?>
          <div><span><?=$label?></span><strong><?=$h($money($metrics['amounts'][$key] ?? null))?></strong></div>
        <?php endforeach ?>
      </div>
      <?php require __DIR__.'/review.php' ?>
    <?php endif ?>
    <section id="investigations">
      <div class="ra-head"><h2>Investigations at cutoff · <?=$findings === null ? 'unavailable' : count($findings)?></h2>
        <a href="<?=$h(access_url('owner-exceptions.php'))?>">Owner Exceptions</a></div>
      <p>Open work includes prior periods. Amounts have different meanings and cannot be added together. A custody balance alone cannot establish a physical shortage.</p>
      <?php if (!$findings): ?>
        <p><?=$r['complete']?'No cases met the rules in the sources checked.':'The available evidence cannot establish whether all cases are clear.'?></p>
      <?php endif ?>
      <?php foreach ($findings ?? [] as $issue):
        $since = $issue['since'] ? strtotime($issue['since'].' UTC') : false;
        $age = $since && $since <= $asOf ? intdiv($asOf-$since,86400).' days since source event' : 'Age unknown';
        $note = $r['explanation']['items'][$issue['key']] ?? null; ?>
        <article class="ra-issue" data-priority="<?=$h($issue['severity'])?>">
          <div class="ra-head">
            <div><span class="ra-tag"><?=$h($issue['severity'].' · '.str_replace('_',' ',$issue['rule']))?></span>
              <h3><?=$h($issue['title'])?></h3></div>
            <?php if ($issue['amount_minor'] !== null): ?><strong><?=$h($money($issue['amount_minor']))?></strong><?php endif ?>
          </div>
          <p><?=$h($issue['status'])?> · <?=$h($issue['responsible'])?> · <?=$h($age)?> · Due <?=$h($issue['due'] ?: 'date unspecified')?></p>
          <?php foreach ($issue['facts'] ?? [] as $name=>$value): ?><p><b><?=$h($name)?></b> <?=$h($value)?></p><?php endforeach ?>
          <p><b>Check</b> <?=$h($issue['check'])?></p><p><b>Clears when</b> <?=$h($issue['clear'])?></p>
          <?php if ($note && !$stale): ?><aside><b><?=$r['explanation']['meta']['adapter']==='synthetic'?'Synthetic explanation':'AI explanation'?> at saved cutoff</b> <?=$h($note['explanation'].' '.$note['uncertainty'].' '.$note['check'])?></aside><?php endif ?>
          <a href="<?=$h($source($issue['path']))?>">Review <?=$h($issue['source'])?> →</a>
        </article>
      <?php endforeach ?>
    </section>
    <?php require __DIR__.'/evidence.php' ?>
    <section id="coverage">
      <h2>Source coverage</h2>
      <p>Coverage describes the records the POS could check. Independent wallet evidence is shown separately.</p>
      <dl class="ra-coverage">
        <?php foreach ($r['coverage'] as $name=>$state): ?>
          <div><dt><?=$h(str_replace('_',' ',$name))?></dt><dd <?=$state!=='available'?'class="ra-gap"':''?>><?=$h($state)?></dd></div>
        <?php endforeach ?>
      </dl>
      <p class="ra-meta">Run <?=$h($r['run_id'])?> · Generated <?=$h($r['generated_at'])?> UTC · Rules <?=$h($r['rule_version'])?> · Digest <?=$h($r['digest'])?></p>
    </section>
    <section id="history"><h2>Saved runs for this period</h2>
      <?php if (!$result['history']): ?><p>No saved reports for this window. A preview is recorded in the access audit only.</p><?php endif ?>
      <?php foreach ($result['history'] as $i=>$past): ?>
        <p><a href="<?=$h($link(compact('view','kind','end')+['run'=>$past['run_id']]))?>"><?=$h($past['as_of'])?> UTC · <?=$h(substr($past['run_id'],0,8))?></a>
        · <?=$i?'Superseded':'Latest'?> · <?=$past['scheduled']?'Scheduled':'Manual'?> · <?=$past['complete']?'Sources checked':'Incomplete evidence'?></p>
      <?php endforeach ?>
    </section>
  </div>
</div>
