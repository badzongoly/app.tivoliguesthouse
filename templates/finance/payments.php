<section class="card"><h2>Payment Log</h2><form method="get" class="finance-inline"><input type="hidden" name="page" value="payments"><?php fi('Start Date','start',$paymentLog['start'],'date');fi('End Date','end',$paymentLog['end'],'date');?><label>Direction<select name="direction"><?php foreach(['all'=>'All Payments & Transfers','incoming'=>'Money Received','outgoing'=>'Money Paid Out','transfer'=>'Internal Transfers','adjustment'=>'Recording Adjustments'] as $k=>$label):?><option value="<?=$k?>" <?=$k===$paymentLog['direction']?'selected':''?>><?=access_h($label)?></option><?php endforeach?></select></label><button>Apply Filters</button></form>
<dl class="payment-totals" aria-label="Payment totals for all matching records">
    <div>
        <dt>Recorded Incoming Net</dt>
        <dd><?=access_h(fm((int)$paymentLog['totals']['incoming']+(int)$paymentLog['totals']['adjustments']))?></dd>
        <dd>Original Entries <strong><?=access_h(fm($paymentLog['totals']['incoming']))?></strong></dd>
        <dd>Recording Adjustments <strong><?=access_h(fm($paymentLog['totals']['adjustments']))?></strong></dd>
    </div>
    <div>
        <dt>Recorded Outgoing Net</dt>
        <dd><?=access_h(fm((int)$paymentLog['totals']['outgoing']+(int)$paymentLog['totals']['expense_adjustments']+(int)$paymentLog['totals']['payroll_adjustments']))?></dd>
        <dd>Original Payouts <strong><?=access_h(fm($paymentLog['totals']['outgoing']))?></strong></dd>
        <dd>Expense / Purchase Recording Adjustments <strong><?=access_h(fm($paymentLog['totals']['expense_adjustments']))?></strong></dd>
        <dd>Authorized Payroll Recording Adjustments <strong><?=access_h(fm($paymentLog['totals']['payroll_adjustments']))?></strong></dd>
    </div>
    <div>
        <dt>Internal Transfers</dt>
        <dd><?=access_h(fm($paymentLog['totals']['transfers']))?></dd>
        <dd>Separate from sales and payouts.</dd>
    </div>
</dl>
<p>Totals cover every matching record. Recording adjustments do not move money.</p>
<details class="payment-guide">
    <summary>How totals and adjustments work</summary>
    <p>Expense and purchase adjustments are shown separately from original payouts and contribute by posting date. Original receipt rows remain visible; net receipt totals include the separately dated corrections. Historical unknown recording actors or refund methods remain unknown. Payroll payouts require salary permission. Historical expenses without an explicit payout record remain available in Expenses; their settlement is not guessed.</p>
</details>
<div class="finance-scroll"><table class="finance-payment-table" id="payment-rows" tabindex="-1" aria-label="Matching payments"><thead><tr><th>Payment / Time</th><th>Direction / Method</th><th>Payer / Payee / Activity</th><th>Amount</th><th>Reference / Status</th><th>Recorded By</th></tr></thead><tbody><?php foreach($paymentLog['rows'] as $payment):?><tr><td data-label="Payment / Time"><?=access_h(ucwords(str_replace('_',' ',$payment['source'])).' #'.$payment['id'])?><br><?=access_h(display_date($payment['recorded_at']))?></td><td data-label="Direction / Method"><?=access_h(ucfirst($payment['direction']).' / '.strtoupper($payment['method']))?></td><td data-label="Payer / Payee / Activity"><?=access_h($payment['payer'])?><br><?=access_h($payment['description'])?><?php if($payment['booking_id']):?><br><a href="<?=access_h(access_url('occupancy.php?booking_id='.(int)$payment['booking_id']))?>">Show Guest Stay Account</a><?php if($payment['can_correct']):?><br><a href="<?=access_h(access_url('financial-corrections.php?payment_id='.(int)$payment['id']))?>#correction-action">Request Correction / View Effective Receipt</a><?php endif;endif?></td><td data-label="Amount"><strong><?=access_h(fm($payment['amount_minor']))?></strong><?php if(isset($payment['effective'])&&$payment['effective']['last_id']):?><br><small>Current Effective <?=access_h(fm($payment['effective']['amount']).' / '.strtoupper($payment['effective']['method']))?></small><?php endif?></td><td data-label="Reference / Status"><?=access_h($payment['reference'])?><br><?=access_h($payment['status'])?><?php if(isset($payment['difference_query'])):?><br><a href="<?=access_h(finance_url($payment['difference_query']))?>#discrepancy-action"><?=isset($payment['difference_query']['id'])?'Review Reported Difference':'Report Payment Difference'?></a><?php endif?></td><td data-label="Recorded By"><?=access_h($payment['actor_name'])?></td></tr><?php endforeach?><?php if(!$paymentLog['rows']):?><tr><td colspan="6">No payments match this date range.</td></tr><?php endif?></tbody></table></div><p>Page <?=(int)$paymentLog['page']?> of <?=(int)$paymentLog['pages']?> · <?=(int)$paymentLog['totals']['count']?> records</p><div class="finance-buttons"><?php foreach([-1=>'Previous Page',1=>'Next Page'] as $offset=>$label):$next=$paymentLog['page']+$offset;if($next<1||$next>$paymentLog['pages'])continue;?><a href="<?=access_h(finance_url(['page'=>'payments','start'=>$paymentLog['start'],'end'=>$paymentLog['end'],'direction'=>$paymentLog['direction'],'log_page'=>$next]))?>#payment-rows"><?=access_h($label)?></a><?php endforeach?></div></section>
