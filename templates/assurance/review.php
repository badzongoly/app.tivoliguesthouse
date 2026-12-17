<section>
  <div class="ra-head"><h2><?=$kind === 'weekly' ? 'Seven daily reviews' : 'Daily review'?></h2>
    <a href="<?=$h($source($periodPath))?>">Open Finance review →</a></div>
  <?php if (!$r['days']): ?><p>Daily review records unavailable.</p><?php endif ?>
  <ol class="ra-days">
    <?php foreach ($r['days'] ?? [] as $date=>$day): ?>
      <li><a href="<?=$h($source('finance.php?page=daily&date='.$date))?>"><?=$h($date)?></a>
        <strong><?=$h(ucfirst($day['state']))?></strong>
        <?php if (isset($day['event_id'])): ?>
          <span>Event #<?=(int)$day['event_id']?> · <?=$day['actor_id']?'Account #'.(int)$day['actor_id']:'Reviewer unknown'?></span>
          <span><?=$h($day['at'])?> UTC</span>
          <span>Held at review <?=$h($money($day['cash']['held'] ?? null))?></span>
          <span>Due at review <?=$h($money($day['cash']['due_through_review_date'] ?? null))?></span>
        <?php endif ?>
      </li>
    <?php endforeach ?>
  </ol>
  <?php if ($kind === 'weekly'): ?>
    <h3>Financial close</h3>
    <p>Sunday property inspections stay in <a href="<?=$h(access_url('weekly-audits.php'))?>">Property &amp; Audits</a>.</p>
    <?php if (!$week): ?><p>Weekly evidence unavailable.</p>
    <?php else: ?>
      <p><strong><?=$week['locked']?'Locked by event #'.(int)$week['close_id']:'Week open'?></strong> ·
        <?=$week['locked']?'At close':'At report cutoff'?>,
        <?=$h($money($week['cash']['confirmed'] ?? null))?> confirmed and
        <?=$h($money($week['cash']['outstanding'] ?? null))?> outstanding for this week’s cash.</p>
      <?php if (!$week['locked']): ?>
        <p>Review blockers include outstanding cash, <?=(int)$week['reported_differences']?> reported MoMo differences
          and <?=(int)$week['pending_requests']?> pending cost requests. Review or explicitly carry the <?=count($week['carried'])?> pending expenses.</p>
      <?php endif ?>
      <?php foreach ($week['carried'] as $case): ?>
        <p>Expense submission #<?=(int)$case['id']?> · <?=$h($money($case['amount_minor']))?> ·
          <?=$case['resolved_by']?'Follow-up recorded in event #'.(int)$case['resolved_by']:($week['locked']?'Follow-up open':'Pending decision')?>
          <?=$case['owner_id']?' · Account #'.(int)$case['owner_id'].' · Due '.$h($case['due']):''?></p>
      <?php endforeach ?>
      <?php foreach ($week['history'] as $event): ?>
        <p class="ra-meta">#<?=(int)$event['id']?> · <?=$h(str_replace('_',' ',$event['kind']).' '.$event['outcome'])?>
          · Account #<?=(int)$event['actor_id']?> · <?=$h($event['at'])?> UTC</p>
      <?php endforeach ?>
    <?php endif ?>
  <?php endif ?>
</section>
<section>
  <h2>Collections and charges</h2>
  <?php $stored = $kind === 'weekly' ? ($week['stored'] ?? []) : ($r['days'][$end]['stored'] ?? []);
    $values = ['room'=>'Rooms','extras'=>'Extras','incidentals'=>'Approved incidentals','activity'=>'Earned activities',
        'activity_advances'=>'New advances','refunds'=>'Refunds','expenses'=>'Expenses','fees'=>'Deposit fees',
        'cost'=>'Costs incurred','paid_costs'=>'Cost payments','profit'=>'Estimated profit']; ?>
  <p>Compare the period as recorded now with the most recent saved review. Unknown means the snapshot or field is missing. Inventory timing can affect the profit estimate.</p>
  <div class="ra-compare">
    <div><b>Measure</b><b>At cutoff</b><b>Saved review</b></div>
    <?php foreach (array_unique(array_merge(array_keys($summary['receipts'] ?? []),array_keys($stored['receipts'] ?? []))) as $method): ?>
      <div><span><?=$h(ucfirst($method))?> after corrections</span>
        <span><?=$h($money(isset($summary['receipts']) ? ($summary['receipts'][$method] ?? 0) : null))?></span>
        <span><?=$h($money(isset($stored['receipts']) ? ($stored['receipts'][$method] ?? 0) : null))?></span></div>
    <?php endforeach ?>
    <?php foreach ($values as $key=>$name): ?>
      <div><span><?=$name?></span><span><?=$h($money($summary[$key] ?? null))?></span><span><?=$h($money($stored[$key] ?? null))?></span></div>
    <?php endforeach ?>
  </div>
  <h3>Later linked postings</h3>
  <?php if (!$r['later']): ?><p><?=$r['later']===null?'Source unavailable.':'No later postings with an explicit original date in this window.'?></p><?php endif ?>
  <?php foreach ($r['later'] ?? [] as $event): ?>
    <p><a href="<?=$h($source($event['path']))?>">Event #<?=(int)$event['id']?> · <?=$h($event['date'])?></a>
      · <?=$h(str_replace('_',' ',$event['kind']))?> · <?=$event['amount_minor']===null ? 'Link only '.$h($event['target']) : 'Posting adjustment '.$h($money($event['amount_minor']))?>
      <?=$event['paid_minor']===null ? '' : ' · Payment adjustment '.$h($money($event['paid_minor']))?>
      <?=$event['cash_delta']===null ? '' : ' · Cash change '.$h($money($event['cash_delta']))?>
      <?=$event['momo_delta']===null ? '' : ' · MoMo change '.$h($money($event['momo_delta']))?>
      · Original day <?=$h($event['original'])?>. The posting belongs to the later period.</p>
  <?php endforeach ?>
</section>
<section>
  <h2>Reconciliation by source</h2>
  <p>Charges, payments, corrections and custody describe different events. Each row links to the relevant workflow.</p>
  <?php if (!$metrics): ?><p>Metric detail unavailable. Check Finance before making a decision.</p><?php endif ?>
  <?php foreach ($metrics['rows'] ?? [] as $row): ?>
    <div class="ra-record"><a href="<?=$h($source($row['path']))?>"><?=$h($row['label'])?></a>
      <strong><?=$h($row['value'])?></strong><small><?=$h($row['source'])?></small></div>
  <?php endforeach ?>
</section>
