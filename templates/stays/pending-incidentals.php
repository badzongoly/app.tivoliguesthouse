<?php
use Tivoli\Service\StayService;
foreach (StayService::pendingIncidentals($view['incidentals']) as $iid=>$item):
    $departed = $guest['status']==='checked_out' && !$bill['provisional'];
    $review = $view['incidental_review'] ?? [];
    $history = $review['history'][$iid] ?? [];
    $last = $history ? end($history) : null;
    $complete = ($last['disposition'] ?? '')==='reviewed';
?>
<article class="stay-event" id="incidental-<?=$iid?>" tabindex="-1">
    <strong>Incidental #<?=$iid?> &middot; <?=access_h($item['description'])?> &middot; GHS <?=StayService::money((int)$item['amount_minor'])?></strong>
    <p>Pending approval. Excluded from the bill.</p>
    <?php if (!$departed): ?>
        <?php if ($isAdmin && (int)$item['submitted_by']!==$actor && !$bill['legacy_unknown']): ?>
            <?php $link('Review',['booking_id'=>$bookingId,'form'=>'review_incidental','id'=>$iid]); ?>
        <?php else: ?>
            <p>A different administrator must review this request.</p>
        <?php endif; ?>
    <?php elseif (!$review): ?>
        <p>Owner follow-up is tracked separately from this closed bill.</p>
    <?php else: ?>
        <p><strong><?=$complete?'Owner review recorded':'Owner follow-up required'?></strong></p>
        <p>Submitted <?=access_h(display_date($item['created_at']))?> UTC by staff #<?=(int)$item['submitted_by']?>.
           <?=access_h($item['reason'])?></p>
        <p><?=in_array($iid,$review['checkout_items'],true)
            ? 'Checkout exception &middot; '.access_h($review['checkout_reason'])
            : 'No linked checkout exception was recorded for this item.'?></p>
        <?php foreach ($history as $entry): ?>
            <p>Review #<?=$entry['id']?> &middot; <?=access_h(display_date($entry['at']))?> UTC &middot; Staff #<?=$entry['actor_id']?>
            &middot; <?=$entry['disposition']==='reviewed'?'Review complete':'More evidence needed'?>.
            <?=access_h($entry['reason'])?></p>
        <?php endforeach; ?>
        <?php if (!$complete): ?>
            <form method="post" class="stay-form">
                <?php stay_fields('incidental_followup',$bookingId,[
                    'incidental_id'=>$iid,'previous_review'=>$last['id'] ?? 0,
                    'incidental_token'=>StayService::incidentalToken([$item]),
                ]); ?>
                <p>Record the evidence you checked. This leaves the original request, guest debt and closed bill unchanged.
                    Handle any financial correction separately.</p>
                <label class="stay-field">Review outcome
                    <select name="disposition" required>
                        <option value="">Choose an outcome</option>
                        <option value="follow_up">More evidence needed &ndash; keep open</option>
                        <option value="reviewed">Evidence checked &ndash; finish owner review</option>
                    </select>
                </label>
                <label class="stay-field stay-wide">Evidence and reason for this outcome
                    <textarea name="reason" required rows="3" maxlength="500"></textarea>
                </label>
                <button class="button" type="submit">Record Owner Follow-Up</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</article>
<?php endforeach; ?>
