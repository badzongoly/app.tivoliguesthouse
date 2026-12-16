<?php
require_once dirname(__DIR__).'/src/Security/require_login.php';
require_once dirname(__DIR__).'/bootstrap/app.php';
require_once dirname(__DIR__).'/bootstrap/stay-reporting.php';

require_once dirname(__DIR__).'/bootstrap/stays.php';

$dashboardActor = (int)$user['id'];
$dashboardPermissions = access_service()->repo->privileges($dashboardActor);
$dashboardFinance = new \Tivoli\Service\FinanceService(access_service());
$roomCounts = null;
$continueCleaning = null;
$dashboardCanBook = in_array('bookings.manage', $dashboardPermissions, true);
if ($dashboardCanBook) {
    try {
        $dashboardRooms = stay_service()->roomBoard($dashboardActor);
        $roomCounts = ['ready'=>0, 'cleaning'=>0, 'inspection'=>0, 'blocked'=>0];
        foreach ($dashboardRooms as $room) {
            if (\Tivoli\Service\StayService::checkInReady($room)) $roomCounts['ready']++;
        }
        try {
            $dashboardPreparation = (new \Tivoli\Service\HousekeepingService(access_service()))->roomSummaries($dashboardActor,$dashboardRooms);
            foreach ($dashboardPreparation as $roomId=>$preparation) {
                $state = $preparation['state'];
                if ($state !== 'ready' && isset($roomCounts[$state])) $roomCounts[$state]++;
                if ($continueCleaning === null && $state === 'cleaning' && $preparation['form'] === 'clean') {
                    $continueCleaning = (int)$preparation['attempt_id'];
                }
            }
        } catch (RuntimeException $unavailable) {
            $roomCounts = ['ready'=>$roomCounts['ready']];
        }
    } catch (RuntimeException $unavailable) {
        $roomCounts = null;
    }
}
$dashboardCanPrepare = false;
if (!$dashboardCanBook && in_array('rooms.manage',$dashboardPermissions,true)) {
    try {
        (new \Tivoli\Service\HousekeepingService(access_service()))->permit($dashboardActor);
        $dashboardCanPrepare = true;
    } catch (RuntimeException $unavailable) {
        $dashboardCanPrepare = false;
    }
}
$dashboardCanRecordIncome = $dashboardFinance->installed()
    && (bool)array_intersect(['bookings.manage','expenses.submit','expenses.manage','expenses.approve','reports.view','payments.view'],$dashboardPermissions);

// Today's revenue
$receiptSource=\Tivoli\Repository\ReceiptAccounting::paymentsSql((new \Tivoli\Service\FinanceService(access_service()))->installed());
$receiptCorrections=\Tivoli\Repository\ReceiptAccounting::period(access_service()->repo,gmdate('Y-m-d'),gmdate('Y-m-d'));
$today_rev = (float)access_service()->repo->run("SELECT COALESCE(SUM(amount),0) s FROM ($receiptSource) p WHERE DATE(created_at)=UTC_DATE()")->fetchColumn();

// Limit non-admin chart payloads on the server, not just the visible range.
$chartAdmin=access_service()->repo->isAdmin((int)$user['id']);
$chartDays=$chartAdmin?30:7;
$chartToday=new DateTimeImmutable('today',new DateTimeZone('UTC'));
$chartStart=$chartToday->modify('-6 days');
$chartEnd=$chartToday->modify('+1 day');
$chartWhere=$chartAdmin?'':' WHERE created_at>=? AND created_at<?';
$st=access_service()->repo->run("SELECT DATE(created_at) d, SUM(amount) s FROM ($receiptSource) p".$chartWhere.' GROUP BY DATE(created_at) ORDER BY d ASC',$chartAdmin?[]:[$chartStart->format('Y-m-d H:i:s'),$chartEnd->format('Y-m-d H:i:s')]);
$labels=[];$rev_series=[];$dailyRevenue=[];
while($r=$st->fetch()){
  if($chartAdmin){$labels[]=$r['d'];$rev_series[]=(float)$r['s'];}
  else $dailyRevenue[$r['d']]=(float)$r['s'];
}
if(!$chartAdmin)for($day=$chartStart;$day<$chartEnd;$day=$day->modify('+1 day')){
  $date=$day->format('Y-m-d');$labels[]=$date;$rev_series[]=$dailyRevenue[$date]??0;
}

// Rooms for histogram (booked nights by room)
$rooms_list = $mysqli->query("SELECT id,name FROM rooms WHERE rooms.type <> 'Service' ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$room_labels = array_map(function($r){ return $r['name']; }, $rooms_list);

/**
 * Calculate booked room-nights for each room inside the requested rolling period.
 *
 * A night is based on calendar dates, not elapsed hours. Example:
 * check-in  2026-10-01 13:01
 * check-out 2026-10-05 11:01
 * = 4 nights (Oct 1, 2, 3 and 4).
 *
 * Bookings that overlap the reporting period are included and clipped to that
 * period. Cancelled bookings are ignored. If checkout_at is NULL, the booking
 * is treated as continuing through the end of the reporting period.
 */
function _countBookedNightsByRoom($mysqli, $rooms_list, $days){
  $period_end = new DateTimeImmutable(gmdate('Y-m-d'));
  $period_start = $period_end->modify('-'.($days - 1).' days');
  $period_end_exclusive = $period_end->modify('+1 day');

  $start_date = $period_start->format('Y-m-d');
  $end_date   = $period_end->format('Y-m-d');

  $map = [];
  foreach ($rooms_list as $r) {
    $map[(int)$r['id']] = 0;
  }

  // Select every non-cancelled booking that overlaps the reporting period.
  // Using overlap logic matters because a booking may start before the period
  // but still contribute nights inside it.
  $stayExclusion=stay_reporting_exclusion('b');
  $bookingSource=\Tivoli\Repository\DepartureFacts::source((new \Tivoli\Service\FinanceService(access_service()))->installed());
  $res=access_service()->repo->run("
    SELECT b.room_id,b.checkin_at,b.actual_checkout checkout_at
    FROM ($bookingSource) b
    WHERE b.operational_status <> 'cancelled' {$stayExclusion}
      AND DATE(b.checkin_at) <= ?
      AND (DATE(b.actual_checkout) > ? OR (b.actual_checkout IS NULL AND b.operational_status='active'))
  ",[$end_date,$start_date]);

  while ($row = $res->fetch()) {
    $room_id = (int)$row['room_id'];
    if (!array_key_exists($room_id, $map)) {
      continue; // Ignore Service/other rooms that are not in the chart.
    }

    // Work with dates only: the time of day does not change the number of nights.
    $booking_start = new DateTimeImmutable(substr($row['checkin_at'], 0, 10));
    $booking_end_exclusive = !empty($row['checkout_at'])
      ? new DateTimeImmutable(substr($row['checkout_at'], 0, 10))
      : $period_end_exclusive;

    // Clip the booking to the selected 7/14/30-day period.
    $clipped_start = ($booking_start > $period_start) ? $booking_start : $period_start;
    $clipped_end   = ($booking_end_exclusive < $period_end_exclusive)
      ? $booking_end_exclusive
      : $period_end_exclusive;

    if ($clipped_end > $clipped_start) {
      $nights = (int)$clipped_start->diff($clipped_end)->days;
      $map[$room_id] += $nights;
    }
  }

  $out = [];
  foreach ($rooms_list as $r) {
    $out[] = $map[(int)$r['id']];
  }
  return $out;
}

$room_nights7  = _countBookedNightsByRoom($mysqli, $rooms_list, 7);
$room_nights14 = $chartAdmin?_countBookedNightsByRoom($mysqli, $rooms_list, 14):[];
$room_nights30 = $chartAdmin?_countBookedNightsByRoom($mysqli, $rooms_list, 30):[];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Tivoli Guesthouse — Dashboard</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
  <style>
    :root{
      --bg-page:#f7f8fb;          /* soft light background */
      --bg-surface:#ffffff;       /* card/nav surfaces */
      --line:#e5e7eb;             /* gentle borders */
      --text:#0f172a;             /* slate-900 */
      --muted:#475569;            /* slate-600 */
      --sidebar-w:260px;
    }
    body { background:var(--bg-page); color:var(--text); }

    /* Sidebar */
    .sidebar { width:var(--sidebar-w); min-height:100vh; background:#f8fafc; position:fixed; left:0; top:0; padding:1rem; border-right:1px solid var(--line); color:var(--text); transition:transform .25s ease; will-change:transform; }
    .content { margin-left:var(--sidebar-w); transition:margin-left .25s ease; }

    /* Mobile / tablet off-canvas */
    @media (max-width: 991.98px){
      .sidebar { transform:translateX(-100%); box-shadow: 0 8px 28px rgba(0,0,0,.12); z-index:1040; }
      body.sidebar-open .sidebar { transform:translateX(0); }
      .content { margin-left:0; }
      body.sidebar-open::before { content:""; position:fixed; inset:0; background:rgba(15,23,42,.3); z-index:1030; }
    }

    /* Top nav */
    .navtop { background:#ffffff; border-bottom:1px solid var(--line); position:sticky; top:0; z-index:1000; }
    .navtop.navbar {
      --bs-navbar-color:#334155;                 /* link text */
      --bs-navbar-hover-color:#0f172a;           /* hover text */
      --bs-navbar-brand-color:#0f172a;           /* brand */
      --bs-navbar-brand-hover-color:#0f172a;     /* brand hover */
    }

    /* Cards */
    .card { background:var(--bg-surface); border:1px solid var(--line); border-radius:16px; color:var(--text); box-shadow: 0 1px 1px rgba(0,0,0,.02), 0 3px 6px rgba(0,0,0,.04); }
    a { text-decoration:none; }

    /* Sidebar links readable on light theme */
    .sidebar .list-group-item { background:transparent; color:var(--text) !important; border:0; }
    .sidebar .list-group-item:hover { background:#eef2f7; }

    /* Outline light buttons visible on light UI */
    .btn-outline-light { color:#334155; border-color:#cbd5e1; }
    .btn-outline-light:hover { background:#f1f5f9; border-color:#94a3b8; }

    /* Mobile hamburger */
    .sidebar-toggle{ position:fixed; left:12px; top:12px; z-index:1050; display:none; }
    @media (max-width: 991.98px){ .sidebar-toggle{ display:inline-flex; align-items:center; gap:.5rem; } }

    /* Give each chart its own measured area so labels and notes never overlay it. */
    .shift-chart { position: relative; min-width: 0; height: clamp(14rem, 30vw, 22rem); }
    .chart-box { min-width: 0; }
    .chart-box details { margin-top: .75rem; border-top: 1px solid var(--app-line); }
    .chart-box summary { color: var(--app-green); font-weight: 600; }
    .shift-series { max-height: 18rem; overflow: auto; margin: 0; font-variant-numeric: tabular-nums; }
    .shift-series div { display: flex; justify-content: space-between; gap: .75rem; padding: .5rem; border-bottom: 1px solid var(--app-line); }
    .shift-series dt { min-width: 0; font-weight: 500; }
    .shift-series dd { margin: 0; font-weight: 650; }
    .shift-zero:not([hidden]) { display: grid; align-items: center; min-height: 7rem; margin: auto 0; padding: 1.25rem; border-radius: .75rem; background: var(--app-paper); }
    .shift-ready span { text-wrap: balance; }
    .app-page #workspace-main .app-page-heading-row time { color: var(--app-muted); }
    .app-page #workspace-main .app-page-heading-row { margin-bottom: 1rem; }
    .app-page #workspace-main .chart-box { height: 100%; }
    .chart-box .text-secondary { font-size: .875rem; margin: .75rem 0 0; }
    .shift-ready a.card { display: flex; flex-direction: column; justify-content: space-between; gap: .25rem; }
    .shift-ready a.card:hover { border-color: var(--app-green); }
    .shift-ready strong, .shift-receipts strong { font-variant-numeric: tabular-nums; }
    .shift-receipts { background: linear-gradient(110deg, #fff, var(--sneat-tint)); }
    .app-page #workspace-main .shift-actions a { display: inline-flex; align-items: center; justify-content: center; line-height: 1.25; }
    .app-page #workspace-main .shift-actions .btn-outline-primary { border-color: var(--app-green); color: var(--app-green); background: white; }
    .app-page #workspace-main .shift-actions .btn-outline-primary:hover { background: var(--sneat-tint); }
    .app-page #workspace-main .shift-range button[aria-pressed=false] { background: white; color: var(--app-green); }
    @media (max-width: 680px) {
      .app-page #workspace-main .shift-actions { display: grid!important; grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .shift-actions > :last-child:nth-child(odd) { grid-column: 1 / -1; }
      .shift-actions > a { padding-inline: .5rem; }
      .app-page #workspace-main .shift-ready { --bs-gutter-x: .625rem; --bs-gutter-y: .625rem; }
      .app-page #workspace-main .shift-ready a.card { line-height: 1.3; padding: .875rem!important; }
      .shift-receipts { flex-direction: row; align-items: baseline; justify-content: space-between; gap: .5rem; flex-wrap: wrap; }
      .shift-receipts p { flex: 1 1 100%; }
    }
    /* Tighten headings on small screens */
    h5.m-0 { line-height:1.2; }
  </style>
<?php require dirname(__DIR__).'/templates/layouts/head.php'; ?>
</head>
<body class="app-page">
<?php require_once dirname(__DIR__).'/src/Security/require_login.php'; ?>
<?php require_once dirname(__DIR__).'/bootstrap/app.php'; ?>
<?php include dirname(__DIR__).'/templates/partials/sidebar.php'; ?>

<!-- Mobile toggle button -->


<div class="content">
  <?php include dirname(__DIR__).'/templates/partials/navtop.php'; ?>
  <main id="workspace-main" tabindex="-1" class="container py-4">
    <div class="app-page-heading-row"><div><h1>Today</h1><time class="d-xl-none" datetime="<?=gmdate('Y-m-d')?>"><?=gmdate('D, j M Y')?> UTC</time></div></div>
    <?php if($continueCleaning):?>
    <section class="card p-3 mb-3" aria-labelledby="continue-work">
      <h2 id="continue-work" class="h4">Continue My Work</h2>
      <div><a class="btn btn-primary py-2" href="<?=access_h(stay_url(['section'=>'housekeeping','id'=>$continueCleaning,'form'=>'clean']))?>#housekeeping-action">Resume Cleaning</a></div>
    </section>
    <?php endif?>
    <?php if($dashboardCanBook || $dashboardCanPrepare || $dashboardCanRecordIncome):?>
    <nav class="app-shift-actions shift-actions d-flex flex-wrap gap-2 mb-3" aria-label="Shift actions">
      <?php if($dashboardCanBook):?>
      <?php if($roomCounts !== null):?><a class="btn btn-primary py-2" href="<?=access_h(stay_url(['preparation'=>'ready']))?>#stay-workspace">Check In Guest</a><?php endif?>
      <a class="btn btn-outline-primary py-2" href="<?=access_h(stay_url(['section'=>'folios']))?>#stay-workspace">Find Guest</a>
      <?php elseif($dashboardCanPrepare):?>
      <a class="btn btn-primary py-2" href="<?=access_h(stay_url(['section'=>'housekeeping']))?>#housekeeping-action">Find a Room to Prepare</a>
      <?php endif?>
      <?php if($dashboardCanRecordIncome):?>
      <a class="btn btn-outline-primary py-2" href="<?=access_h(access_url('finance.php?page=income&form=income_record').'#finance-action')?>">Record Other Income</a>
      <?php endif?>
    </nav>
    <?php endif?>
    <?php if($roomCounts !== null):?>
    <section class="row g-3 shift-ready" aria-label="Room readiness">
      <?php foreach(['ready'=>'Ready for Check-In','cleaning'=>'Being Cleaned','inspection'=>'Awaiting Inspection','blocked'=>'Blocked'] as $state=>$label):if(!isset($roomCounts[$state]))continue;?>
      <div class="col-6 col-lg-3"><a class="card p-3 h-100" href="<?=access_h(stay_url(['preparation'=>$state]))?>#stay-workspace">
        <span><?=$label?></span><strong class="h2 mb-0"><?=$roomCounts[$state]?></strong>
      </a></div>
      <?php endforeach?>
    </section>
    <?php endif?>
    <section class="card p-3 mt-3 shift-receipts" aria-label="Today's receipts">
      <span>Today's Recorded Receipts</span>
      <strong class="h3 mb-0">₵<?=number_format($today_rev,2)?></strong>
      <?php if($receiptCorrections['count']):?><p>Today's recorded receipt totals include recording corrections. These move no money and do not change earned room revenue.</p><?php endif?>
    </section>

    <!-- Charts with 7/14/30 toggle; stack on mobile -->
    <div class="row g-3 mt-1">
      <?php if($chartAdmin):?>
      <div class="col-12 d-flex justify-content-end">
        <div class="btn-group flex-wrap shift-range" role="group" aria-label="Chart range">
          <button type="button" class="btn btn-outline-primary" id="range7">7 days</button>
          <button type="button" class="btn btn-outline-primary" id="range14">14 days</button>
          <button type="button" class="btn btn-outline-primary active" id="range30">30 days</button>
        </div>
      </div>
      <?php endif?>
      <div class="col-12 col-xl-6">
        <div class="card p-3 chart-box">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="m-0" id="revTitle">Daily Revenue (<?=$chartDays?> days)</h5>
          </div>
          <p class="shift-zero" hidden>All recorded daily totals are zero for this period.</p>
          <div class="shift-chart"><canvas id="revChart" aria-label="Daily revenue chart" role="img"></canvas></div>
          <details id="receipt-values"><summary>View Daily Amounts</summary>
            <dl class="shift-series" aria-label="Daily amounts" tabindex="0"></dl>
          </details>
        </div>
      </div>
      <div class="col-12 col-xl-6">
        <div class="card p-3 chart-box">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="m-0" id="occTitle">Booked Nights by Room (last <?=$chartDays?> days)</h5>
          </div>
          <div class="shift-chart"><canvas id="occChart" aria-label="Booked nights by room chart" role="img"></canvas></div>
          <details id="room-values"><summary>View Nights by Room</summary>
            <label for="room-series-query">Find a Room</label>
            <input id="room-series-query" class="form-control mb-2" type="search" autocomplete="off">
            <dl class="shift-series" aria-label="Nights by room" tabindex="0"></dl>
            <p role="status" hidden>No matching rooms.</p>
          </details>
          <p class="text-secondary">Reported departures with unknown times are excluded until owner review.</p>
        </div>
      </div>
    </div>

    
  </main>
  <?php include dirname(__DIR__).'/templates/partials/footer.php'; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.6.2/dist/chart.umd.js" integrity="sha384-6v90QmS9/d+iHiRNobeYCJN+p/WKobPtPwLJrBayxAjyYXYyzWmXX9/GQBoNDYki" crossorigin="anonymous"></script>
<script>
  (function(){
    // Charts: expect these globals to be echoed by your PHP controller
    const allLabels = window.allLabels || <?php echo json_encode(array_map('display_date',$labels ?? [])); ?>;
    const allRev    = window.allRev    || <?php echo json_encode($rev_series ?? [], JSON_NUMERIC_CHECK); ?>;
    const roomLabels= window.roomLabels|| <?php echo json_encode($room_labels ?? []); ?>;
    const nights7   = window.nights7   || <?php echo json_encode($room_nights7 ?? [], JSON_NUMERIC_CHECK); ?>;
    const nights14  = window.nights14  || <?php echo json_encode($room_nights14 ?? [], JSON_NUMERIC_CHECK); ?>;
    const nights30  = window.nights30  || <?php echo json_encode($room_nights30 ?? [], JSON_NUMERIC_CHECK); ?>;

    const allowedRanges = <?=json_encode($chartAdmin?[7,14,30]:[7])?>;
    let revChart, occChart;
    const sliceLast = (arr, n) => arr.slice(-n);

    function makeRevConfig(labels, data){
      return {
        type: 'bar',
        data: { labels, datasets: [{ label: 'Daily Revenue', data, backgroundColor: '#5948c3', borderRadius: 4, borderWidth: 0 }] },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          scales: { y: { beginAtZero: true, ticks: { callback: v => '₵' + Number(v).toLocaleString() } } },
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => '₵' + Number(ctx.parsed.y).toLocaleString() } } }
        }
      };
    }

    function makeOccConfig(labels, data){
      return {
        type: 'bar',
        data: { labels, datasets: [{ label: 'Booked Nights', data, backgroundColor: '#197064', borderRadius: 4, borderWidth: 0 }] },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          scales: {
            y: { beginAtZero: true, ticks: { precision:0 } },
            x: { ticks: { maxRotation: 35, callback(value) {
              const name = this.getLabelForValue(value);
              return name.length > 18 ? name.slice(0, 17) + '…' : name;
            } } }
          },
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `${ctx.parsed.y} night${ctx.parsed.y === 1 ? '' : 's'}` } } }
        }
      };
    }

    const dailyValues = document.getElementById('receipt-values');
    const roomValues = document.getElementById('room-values');
    const roomQuery = document.getElementById('room-series-query');
    const cedis = new Intl.NumberFormat('en-GH', {style:'currency',currency:'GHS'});
    let currentNights = [];
    function fillSeries(panel, names, values, showValue, filter = '') {
      const fragment = document.createDocumentFragment();
      names.forEach((name,index) => {
        if (filter && !String(name).toLocaleLowerCase().includes(filter)) return;
        const row = document.createElement('div');
        const key = document.createElement('dt'), value = document.createElement('dd');
        key.textContent = name;
        value.textContent = showValue(values[index]);
        row.append(key,value);
        fragment.append(row);
      });
      const list = panel.querySelector('dl');
      list.replaceChildren(fragment);
      list.scrollTop = 0;
    }
    function showRooms() {
      if (!roomValues.open) return;
      fillSeries(roomValues, roomLabels, currentNights, value => value + (value === 1 ? ' night' : ' nights'), roomQuery.value.trim().toLocaleLowerCase());
      roomValues.querySelector('[role=status]').hidden = !!roomValues.querySelector('dt');
    }
    roomQuery.addEventListener('input',showRooms);
    roomValues.addEventListener('toggle',showRooms);

    function render(n){
      if(!allowedRanges.includes(n))n=allowedRanges[0];
      const labels = sliceLast(allLabels, n);
      const rev = sliceLast(allRev, n);
      const occCounts = n===7 ? nights7 : (n===14 ? nights14 : nights30);

      fillSeries(dailyValues, labels, rev, value => cedis.format(value));
      const zeroTotals = rev.length > 0 && rev.every(amount => amount === 0);
      document.querySelector('.shift-zero').hidden = !zeroTotals;
      document.getElementById('revChart').parentElement.hidden = zeroTotals;
      currentNights = occCounts;
      showRooms();
      if (typeof Chart === 'undefined') {
        document.querySelectorAll('.shift-chart').forEach(box => box.hidden = true);
        dailyValues.open = roomValues.open = true;
      } else if (revChart) {
        revChart.data.labels = labels; revChart.data.datasets[0].data = rev; revChart.update();
        occChart.data.labels = roomLabels; occChart.data.datasets[0].data = occCounts; occChart.update();
      } else {
        const revCtx = document.getElementById('revChart').getContext('2d');
        revChart = new Chart(revCtx, makeRevConfig(labels, rev));
        const occCtx = document.getElementById('occChart').getContext('2d');
        occChart = new Chart(occCtx, makeOccConfig(roomLabels, occCounts));
      }

      const revenueTitle=document.getElementById('revTitle');if(revenueTitle)revenueTitle.textContent=`Daily Revenue (${n} days)`;
      const t = document.getElementById('occTitle'); if (t) t.textContent = `Booked Nights by Room (last ${n} days)`;
      for (const days of allowedRanges) {
        const button = document.getElementById('range'+days);
        if (!button) continue;
        button.classList.toggle('active', days===n);
        button.setAttribute('aria-pressed',String(days===n));
      }
    }

    document.getElementById('range7')?.addEventListener('click', ()=>render(7));
    document.getElementById('range14')?.addEventListener('click', ()=>render(14));
    document.getElementById('range30')?.addEventListener('click', ()=>render(30));

    render(<?=$chartDays?>);

    // Resize charts on orientation / layout changes
    let resizeTO; const onResize=()=>{ clearTimeout(resizeTO); resizeTO=setTimeout(()=>{ revChart?.resize(); occChart?.resize(); }, 120); };
    window.addEventListener('resize', onResize);
  })();
</script>
</body>
</html>
