<?php
declare(strict_types=1);
// Render the two affected partials with synthetic data. No browser, application connection or real session.
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__,2).'/bootstrap/stays.php';
use Tivoli\Service\StayService;

$_SESSION=['csrf'=>str_repeat('0',64)];
$error='';
$count=0;
function assertView(bool $ok, string $test): void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    ++$count;
    echo "PASS $test\n";
}
function renderInc(string $file, array $params): string {
    extract($params, EXTR_SKIP);
    $link=static function(string $label,array $query): void { echo access_h($query['form']); };
    $url=static fn(array $query):string=>access_h('occupancy.php?'.http_build_query($query));
    ob_start();
    require dirname(__DIR__,2).'/templates/stays/'.$file.'.php';
    return ob_get_clean();
}
$item=['id'=>4,'booking_id'=>8,'amount_minor'=>3000,'status'=>'pending','reason'=>'Paper receipt <script>',
    'created_at'=>'2026-12-17 09:00:00','description'=>'Laundry <script>','submitted_by'=>11];
$state=['actor'=>12,'isAdmin'=>true,'bookingId'=>8,'guest'=>['status'=>'active'],
    'bill'=>['provisional'=>false,'legacy_unknown'=>false],'view'=>['incidentals'=>[$item]]];
$html=renderInc('pending-incidentals',$state);
assertView(str_contains($html,'review_incidental') && str_contains($html,'GHS 30.00'),'Active item has independent review action and exact proposed amount');
assertView(!str_contains($html,'<script>') && str_contains($html,'&lt;script&gt;'),'Submitted text is escaped');
assertView(!str_contains(renderInc('pending-incidentals',['actor'=>11]+$state),'review_incidental'),'Maker cannot review own request');
$state['guest']['status']='checked_out';
$state['bill']['provisional']=true;
assertView(str_contains(renderInc('pending-incidentals',$state),'review_incidental'),'A provisional departure keeps its original charge review action');
$state['bill']['provisional']=false;
$html=renderInc('pending-incidentals',$state);
assertView(!str_contains($html,'review_incidental') && !str_contains($html,'incidental_followup'),'Closed stay has no charge action or non-owner review form');
$state['view']['incidental_review']=['history'=>[],'checkout_reason'=>null,'checkout_items'=>[]];
$html=renderInc('pending-incidentals',$state);
assertView(str_contains($html,'No linked checkout exception') && str_contains($html,'id="incidental-4"'),'Historical request remains reachable with explicit missing evidence');
assertView(str_contains($html,'incidental_followup') && str_contains($html,StayService::incidentalToken([$item]))
    && str_contains($html,'name="csrf"') && str_contains($html,'name="operation_key"'),'Owner form binds evidence, CSRF and durable operation key');
$review=&$state['view']['incidental_review'];
$review['checkout_items']=[4];
$review['checkout_reason']='Awaiting evidence <script>';
$review['history'][4][]=['id'=>30,'actor_id'=>12,'at'=>'2026-12-17 12:00:00','reason'=>'Checking <script>','disposition'=>'follow_up'];
$html=renderInc('pending-incidentals',$state);
assertView(str_contains($html,'Owner follow-up required') && str_contains($html,'name="previous_review" value="30"')
    && !str_contains($html,'<script>'),'Interim evidence is escaped and keeps owner follow-up open');
$review['history'][4][]=['id'=>31,'actor_id'=>12,'at'=>'2026-12-18 10:00:00','reason'=>'Verified details','disposition'=>'reviewed'];
$html=renderInc('pending-incidentals',$state);
assertView(str_contains($html,'Owner review recorded') && str_contains($html,'Review #30') && str_contains($html,'Review #31')
    && !str_contains($html,'incidental_followup'),'Completed review preserves earlier notes and leaves the bill unchanged');
$register=['departureCases'=>[],'canAuthorizeDeparture'=>true,'pendingDepartures'=>[$item]];
assertView(str_contains(renderInc('departure-register',$register),'occupancy.php?booking_id=8&amp;tab=bill#incidental-4'),'Departure register links to the original item');
assertView(!str_contains(renderInc('departure-register',['canAuthorizeDeparture'=>false]+$register),'incidental-4'),'Owner queue not rendered for staff');
unset($register['pendingDepartures']);
assertView(str_contains(renderInc('departure-register',$register),'could not be loaded'),'Unavailable owner data never renders an empty queue');
echo "TOTAL $count rendered partial checks. No SQL, browser or HTTP executed.\n";
