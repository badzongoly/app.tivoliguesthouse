<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use InvalidArgumentException;

/**
 * Vetted wording for each evidence class. Nothing in this vocabulary is copied
 * from a report, a staff comment, a provider response or an uploaded record.
 */
final class ExplanationLanguage
{
    private const OPTIONS = [
        'cash_deposit'=>[
            'Sales cash still needs deposit or confirmation review.',
            'A custody balance cannot establish a physical shortage.',
            'Compare each receipt allocation with the gross deposit, fee and wallet credit.',
            'Trace the handovers, dispatches, returns and confirmations against the original deadline.',
        ],
        'handover'=>[
            'A handover still needs attention.',
            'Recording a transfer request alone does not establish a change of custody.',
            'Compare the submitted handover with the recipient acknowledgement.',
            'Check the sequence of acknowledgements, disputes and any cash returns.',
        ],
        'momo_difference'=>[
            'A reported MoMo difference needs review.',
            'The full receipt value can exceed the remaining unexplained amount.',
            'Compare the linked receipt with independent merchant evidence.',
            'Trace partial credits, reversals and the latest review decision.',
        ],
        'reference_gap'=>[
            'A reference needed for comparison is missing.',
            'A blank optional reference cannot prove that a payment failed.',
            'Compare the original receipt time and amount with the merchant statement.',
            'Look for a linked reference correction or additional evidence.',
        ],
        'duplicate_reference'=>[
            'A reference occurs on more than one entry.',
            'A repeated reference alone does not establish duplicate collection.',
            'Compare the entries against the merchant transaction and its allocations.',
            'Check the original collection and any later reference or channel changes.',
        ],
        'duplicate_receipt'=>[
            'Multiple receipts on this stay share a recorded time, amount and method.',
            'Separate collections can have the same amount and timestamp.',
            'Compare each receipt with the evidence of collection for that stay.',
            'Trace the original payments and any linked corrections to identify separate collections.',
        ],
        'pending_incidental'=>[
            'An incidental is awaiting a decision.',
            'A proposed charge does not establish an amount owed by the guest.',
            'Compare the request and its evidence with the stay account.',
            'Check whether departure preceded the review and look for a later decision.',
        ],
        'active_balance'=>[
            'An active stay needs a balance or timing check.',
            'A stay deadline by itself cannot establish a debt.',
            'Check the current bill, stay type and applicable departure time.',
            'Compare the stay history with the latest charges, collections and adjustments.',
        ],
        'unpaid_departure'=>[
            'A departure or its outstanding balance needs review.',
            'The original departure figure can differ from the current balance.',
            'Compare the frozen bill or departure report with the supporting receipts.',
            'Trace later recoveries, refunds and linked corrections from the original departure.',
        ],
        'correction_review'=>[
            'A correction needs an evidence check.',
            'A recording correction alone does not establish that money moved.',
            'Compare the proposed or recorded effect with the original event.',
            'Trace the decision, posting date and any separate refund or recovery.',
        ],
        'approval_evidence'=>[
            'The approval evidence needs review.',
            'Incomplete evidence does not establish unauthorised spending.',
            'Check the source workflow, required authority and supporting evidence.',
            'Compare request, decision, commitment and payment dates where recorded.',
        ],
        'stock_variance'=>[
            'The stock comparison requires investigation.',
            'A quantity difference alone cannot establish its cause or financial value.',
            'Compare physical and expected quantities at the same cutoff.',
            'Trace receipts, sales, approved issues and adjustments around the count.',
        ],
        'daily_review'=>[
            'The daily reconciliation needs follow-up.',
            'A missing close cannot establish whether a manual review occurred.',
            'Check the review date, coverage and current close state.',
            'Compare the retained snapshot with any reopenings and later entries.',
        ],
        'weekly_carry'=>[
            'A prior weekly close still has a linked follow-up.',
            'An expense decision alone does not resolve its weekly follow-up.',
            'Compare the original close and submission IDs with the follow-up record.',
            'Trace the submission decision and look for a resolution against that exact close.',
        ],
        'source_review'=>[
            'An original workflow has a review item.',
            'This summary cannot establish the latest source decision.',
            'Inspect the original workflow and its supporting records.',
            'Compare the original event with its latest linked review.',
        ],
        'evidence_gap'=>[
            'Some evidence is missing or incomplete.',
            'A missing record cannot establish a zero balance or a loss.',
            'Identify the missing source and verify the covered dates.',
            'Check when coverage began and look for subsequent documented evidence.',
        ],
    ];

    public static function supported(string $rule): bool
    {
        return isset(self::OPTIONS[$rule]);
    }

    public static function options(string $rule, bool $zeroDifference): array
    {
        [$explanation,$limit,$original,$history] = self::OPTIONS[$rule] ?? throw new InvalidArgumentException();
        if ($rule==='momo_difference' && $zeroDifference) {
            $explanation = 'The MoMo case is open with a zero remaining balance.';
            $limit = 'A zero balance alone does not establish that the review is complete.';
        }
        return [
            'explanation'=>$explanation,
            'uncertainty'=>['scope'=>$limit,'cause'=>'The reason for this item cannot be inferred from its status alone.'],
            'check'=>['original'=>$original,'history'=>$history],
        ];
    }
}
