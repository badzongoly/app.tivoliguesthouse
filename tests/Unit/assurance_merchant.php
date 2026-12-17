<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2).'/bootstrap/security.php';

use Tivoli\Assurance\MerchantStatement;
use Tivoli\Assurance\MerchantReconciliation;

$checks = 0;
function assertMerchant(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}
function rejectMerchant(callable $attempt, string $message): void
{
    try { $attempt(); } catch (UnexpectedValueException $e) { assertMerchant(true, $message); return; }
    throw new RuntimeException($message);
}

$day = '2026-12-13';
$statement = <<<TXT
TIVOLI-SYNTH-1|SYNTH-MOMO|GHS|2026-12-13|COMPLETE|6|85500|200|2000|83300
SYN-001|2026-12-13T00:00:00Z|CREDIT|W-ONE|50000|0
SYN-002|2026-12-13T12:00:00Z|REVERSAL|W-ONE|2000|0
SYN-003|2026-12-13T12:01:00Z|CREDIT|W-TWO|500|0
SYN-004|2026-12-13T12:02:00Z|CREDIT|W-TWO|7000|0
SYN-005|2026-12-13T12:03:00Z|CREDIT|W-THREE|18000|0
SYN-006|2026-12-13T23:59:59Z|CREDIT|W-FOUR|10000|200
TXT;
// Keep the fixture stable on both LF and CRLF checkouts before testing each wire format.
$statement = str_replace("\r\n", "\n", $statement);
$first = MerchantStatement::parse($statement);
$history = [77=>['id'=>77, 'data'=>['statement'=>$statement]]];
$saved = MerchantStatement::history($history);
assertMerchant($saved[$day]['id'] === 77 && $first['digest'] === hash('sha256',$statement), 'Bind evidence to original bytes');
assertMerchant(MerchantStatement::replay($saved, $first) === 77, 'T11 replay resolves to original event');
assertMerchant(MerchantStatement::replay([], $first) === null, 'First import');
rejectMerchant(fn()=>MerchantStatement::replay($saved, MerchantStatement::parse(str_replace('W-ONE','OTHER',$statement))), 'Reject conflicting period');
rejectMerchant(fn()=>MerchantStatement::replay($saved, MerchantStatement::parse(str_replace($day,'2026-12-14',$statement))), 'Reject reused merchant row ID');
foreach ([
    ['SYNTH-MOMO','WRONG'], ['GHS','USD'], ['COMPLETE','PARTIAL'], ['|6|','|5|'], ['85500','85501'],
    ['|200|2000|','|199|2000|'], ['|2000|83300','|1000|83300'], ['83300','83301'], ['SYN-002','SYN-001'],
    ['T23:59:59Z','T24:00:00Z'], ['13T00:00','12T23:59'], ['2026-12-13','2026-02-29'],
    ['|500|','|5.00|'], ['|500|','|-500|'], ['W-ONE','=CMD()'], ['W-ONE','A|B'], ['|CREDIT|','|DEBIT|'],
    ['|2000|0','|2000|100'], ['W-FOUR|10000|200','W-FOUR|10000|10000'],
] as [$from,$to]) {
    rejectMerchant(fn()=>MerchantStatement::parse(str_replace($from,$to,$statement)), 'Invalid field '.$from);
}
rejectMerchant(fn()=>MerchantStatement::parse($statement."\n\n"), 'Blank trailing row');
rejectMerchant(fn()=>MerchantStatement::parse(str_repeat('A',MerchantStatement::MAX_BYTES+1)), 'Overlong statement');
assertMerchant(MerchantStatement::parse(str_replace("\n","\r\n",$statement)."\r\n")['day'] === $day, 'Windows record terminators');

function merchantFixture(string $id, string $ref, int $amount, int $fee = 0, string $day = '2026-12-13'): array
{
    return ['id'=>$id,'reference'=>$ref,'amount'=>$amount,'fee'=>$fee,'day'=>$day];
}
$pos = [
    merchantFixture('payment:11',' w-one ',50000), merchantFixture('payment:12','W-TWO',7500),
    merchantFixture('deposit:13','W-THREE',20000), merchantFixture('deposit:14','W-FOUR',10000,200),
    merchantFixture('income:15','W-MISSING',5000), merchantFixture('income:16','',200),
];
$expected = serialize([$pos,$saved]);
$report = MerchantReconciliation::compare($pos,$saved,$day,$day);
assertMerchant($expected === serialize([$pos,$saved]), 'Read-only inputs');
assertMerchant($report['status']==='synthetic' && $report['days_covered']===1 && $report['days_expected']===1, 'Full synthetic coverage');
$totals = $report['totals'];
assertMerchant($totals['pos_minor']===92700 && $totals['pos_fees_minor']===200 && $totals['pos_net_minor']===92500, 'Independent POS total');
assertMerchant($totals['credited_minor']===85500 && $totals['fees_minor']===200 && $totals['reversed_minor']===2000 && $totals['net_minor']===83300, 'Independent merchant total');
assertMerchant($totals['exceptions']===5 && $totals['proposed']===1,'Only an exact unambiguous credit proposed');
$cases = array_column($report['findings'],null,'status');
assertMerchant($cases['reversal']['net_minor']===48000 && $cases['reversal']['source_ids']===['payment:11'], 'T11 reversal');
assertMerchant($cases['ambiguous_reference']['credited_minor']===7500 && count($cases['ambiguous_reference']['evidence_ids'])===2,'T11 repeated reference');
assertMerchant($cases['partial_credit']['pos_minor']===20000 && $cases['partial_credit']['net_minor']===18000,'Short credit');
assertMerchant($cases['pos_only']['source_ids']===['income:15'] && $cases['missing_reference']['source_ids']===['income:16'],'Missing credit distinct from missing reference');
assertMerchant($report['proposals'][0]['evidence_ids']===[$first['digest'].':6'] && $report['proposals'][0]['net_minor']===9800,'Row-level proposal link and fee');
assertMerchant(!preg_match('/W-|SYN-00|SYNTH-MOMO/i',json_encode($report,JSON_THROW_ON_ERROR)), 'No raw references, row IDs or account data');
$week = MerchantReconciliation::compare([...$pos,merchantFixture('payment:20','UNKNOWN',450,0,'2026-12-07')],$saved,'2026-12-07',$day);
assertMerchant($week['status']==='partial' && $week['days_expected']===7 && $week['totals']===$totals, 'No false gaps for unimported days');
$empty = MerchantReconciliation::compare($pos,[],$day,$day);
assertMerchant($empty['status']==='unavailable' && $empty['totals']===null && !$empty['findings'],'No fabricated zero coverage');
$other = MerchantReconciliation::compare([], $saved, $day,$day);
assertMerchant(in_array('merchant_only',array_column($other['findings'],'status'),true),'Merchant-only credit');
$duplicate = MerchantReconciliation::compare([...$pos, merchantFixture('payment:17','w-four', 10000)],$saved,$day,$day);
assertMerchant(!$duplicate['proposals'],'Repeated POS reference ambiguous even when one amount fits');
$fee = MerchantReconciliation::compare([merchantFixture('deposit:14','W-FOUR',10000,0)],$saved,$day,$day);
assertMerchant(in_array('fee_mismatch',array_column($fee['findings'],'status'),true),'Fee differences prevent match');
$missing = MerchantStatement::history([['id'=>78,'data'=>['statement'=>str_replace('W-FOUR','',$statement)]]]);
assertMerchant(MerchantReconciliation::compare($pos,$missing,$day,$day)['totals']['proposed']===0, 'No amount-only match');
$monday = '2026-12-14';
$later = MerchantStatement::history([['id'=>79,'data'=>['statement'=>"TIVOLI-SYNTH-1|SYNTH-MOMO|GHS|2026-12-14|COMPLETE|0|0|0|0|0"]]]);
$shifted = MerchantReconciliation::compare([merchantFixture('deposit:14','W-FOUR',10000,200,$monday)],$saved+$later,$day,$monday);
assertMerchant(in_array('date_mismatch',array_column($shifted['findings'],'status'),true),'Date boundaries require review');
$negative = "TIVOLI-SYNTH-1|SYNTH-MOMO|GHS|2024-02-29|COMPLETE|1|0|0|2400|-2400\n"
    ."SYN-REV|2024-02-29T01:00:00Z|REVERSAL|OLDER|2400|0";
$priorDay = MerchantStatement::history([['id'=>90,'data'=>['statement'=>$negative]]]);
$reversed = MerchantReconciliation::compare([],$priorDay,'2024-02-29','2024-02-29');
assertMerchant($reversed['totals']['net_minor']===-2400 && !$reversed['proposals']
    && $reversed['findings'][0]['issues']===['reversal','merchant_only'],'Earlier credit reversal stays visible with negative daily net');
rejectMerchant(fn()=>MerchantStatement::history([...$history,...$history]),'Duplicate retained evidence does not double totals');
rejectMerchant(fn()=>MerchantReconciliation::compare([...$pos,$pos[0]],$saved,$day,$day),'Repeated POS identity cannot inflate exposure');
rejectMerchant(fn()=>MerchantReconciliation::compare($pos,$saved,$monday,$day),'Invalid reporting period order');
$excess = MerchantReconciliation::compare([merchantFixture('deposit:20','W-THREE',17000)],$saved,$day,$day);
assertMerchant(in_array('excess_credit',array_column($excess['findings'],'status'),true),'Excess amount requires human review');
$emptyDay = MerchantReconciliation::compare([merchantFixture('income:77','CREDIT',7500,0,$monday)],$later,$monday,$monday);
assertMerchant($emptyDay['status']==='synthetic' && $emptyDay['findings'][0]['status']==='pos_only'
    && $emptyDay['totals']['net_minor']===0,'An explicit empty day can identify an unpaired receipt');
echo "PASS $checks offline merchant assertions\n";
