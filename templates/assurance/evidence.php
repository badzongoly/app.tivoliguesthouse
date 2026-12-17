<?php $merchant = $r['merchant']; ?>
<section>
  <h2>Independent wallet evidence · <?=$h($merchant['status'])?></h2>
  <p><?=$h($merchant['reason'])?> Ordinary recorded MoMo receipts keep their POS status.</p>
  <?php if ($merchant['totals'] !== null): $t=$merchant['totals']; ?>
    <p><?=(int)$merchant['days_covered']?> of <?=(int)$merchant['days_expected']?> days covered. <?=$h($merchant['basis'] ?? '')?></p>
    <?php foreach ($merchant['statements'] as $date=>$statement): ?>
      <p><?=$h($date)?> · Import #<?=(int)$statement['event_id']?> · <?=(int)$statement['rows']?> rows · <?=$h($statement['digest'])?></p>
    <?php endforeach ?>
    <p>POS gross <?=$h($money($t['pos_minor']))?> · POS net <?=$h($money($t['pos_net_minor']))?> · Credited <?=$h($money($t['credited_minor']))?>
      · Fees <?=$h($money($t['fees_minor']))?> · Reversed <?=$h($money($t['reversed_minor']))?> · Statement net <?=$h($money($t['net_minor']))?></p>
    <?php foreach (array_merge($merchant['findings'],$merchant['proposals']) as $group): ?>
      <article class="ra-record">
        <b><?=$h(str_replace('_',' ',implode(', ',$group['issues']) ?: $group['status']))?></b>
        <span>POS <?=$h($money($group['pos_net_minor']))?> · Statement <?=$h($money($group['net_minor']))?></span>
        <small>Sources <?=$group['source_ids']?'':'none'?>
          <?php foreach ($group['source_ids'] as $identifier):
            [$type,$id] = explode(':',$identifier,2);
            $path = match ($type) {
                'payment'=>'financial-corrections.php?payment_id='.(int)$id,
                'deposit'=>'finance.php?page=deposits',
                default=>'finance.php?page=income',
            }; ?>
            <a href="<?=$h($source($path))?>"><?=$h($identifier)?></a>
          <?php endforeach ?>
          · Statement rows <?=$h(implode(', ',$group['evidence_ids']) ?: 'none')?></small>
      </article>
    <?php endforeach ?>
  <?php endif ?>
</section>
<?php if ($metrics):
  $map = static function(array $entries,string $type) use ($money):string {
      $parts = [];
      foreach ($entries as $id=>$v) $parts[] = ($id ? $type.' #'.$id : 'Unknown account').' '.$money($v);
      return implode(', ',$parts) ?: 'none';
  }; ?>
  <details class="ra-evidence"><summary>Receipt custody, allocations and source IDs</summary>
    <p><a href="<?=$h(access_url('finance.php?page=deposits'))?>">Check deposits in Finance</a>. A reservation is part of the holder’s balance.</p>
    <?php foreach ($metrics['custody']['receipts'] ?? [] as $id=>$receipt): ?>
      <div class="ra-record"><b>Receipt <?=$h($id)?> · <?=$h($money($receipt['amount']))?></b>
        <span>Due <?=$h($receipt['due'] ?: 'unknown')?></span>
        <small>Recorder <?=$receipt['recorder']?'#'.(int)$receipt['recorder']:'unknown'?> · Holders <?=$h($map($receipt['holders'],'account'))?>
          · Reserved <?=$h($map($receipt['reserved'],'account'))?> · Confirmed <?=$h($money($receipt['confirmed']))?></small></div>
    <?php endforeach ?>
    <?php foreach ($metrics['custody']['allocations'] ?? [] as $id=>$amounts): ?>
      <p>Deposit #<?=$h($id)?> · <?=$h($map($amounts,'receipt'))?></p>
    <?php endforeach ?>
    <?php foreach ($metrics['source_ids'] as $name=>$ids): if (!$ids) continue; ?>
      <p><b><?=$h(str_replace('_',' ',$name))?></b> <?=$h(implode(', ',$ids))?></p>
    <?php endforeach ?>
  </details>
<?php endif ?>
