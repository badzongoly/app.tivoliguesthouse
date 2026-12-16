<?php
require_once dirname(__DIR__).'/src/Security/require_login.php';
require_once dirname(__DIR__).'/bootstrap/app.php';

function compute_nights_noon_cutoff(DateTimeInterface $checkin, DateTimeInterface $checkout): int
{
    // Guard: never less than 1 night
    if ($checkout <= $checkin) {
        return 1;
    }

    // Night 1 ends at *following day* 12:00 pm (noon), regardless of check-in time.
    // Important: always move to next day noon, not "same day if before noon".
    $firstNoon = (new DateTime($checkin->format('Y-m-d H:i:s'), $checkin->getTimezone()))
        ->setTime(12, 0, 0)
        ->modify('+1 day');

    // If the guest leaves on/before the first noon boundary → exactly 1 night
    if ($checkout <= $firstNoon) {
        return 1;
    }

    // Each noon boundary (24h from firstNoon) crossed adds a night.
    // Example: 12:00:00 exact returns ceil(0) = 0 → still 1 night (already handled above).
    $seconds = $checkout->getTimestamp() - $firstNoon->getTimestamp();
    $extraNights = (int)ceil($seconds / 86400); // 86400 sec = 24h
    return 1 + max(0, $extraNights);
}

$room_id = (int)($_GET['room_id'] ?? 0);
$room = $mysqli->query("SELECT * FROM rooms WHERE id={$room_id}")->fetch_assoc();
if (!$room) { http_response_code(404); echo 'Room not found'; exit; }

// Find active booking if any
$bk = $mysqli->query("SELECT * FROM bookings WHERE room_id={$room_id} AND status='active' ORDER BY id DESC LIMIT 1")->fetch_assoc();

$extras=[]; $paid_total=0.0; $nights=0; $room_total=0.0;
if ($bk) {
  $extras = $mysqli->query("SELECT * FROM booking_extras WHERE booking_id={$bk['id']} ORDER BY id DESC")->fetch_all(MYSQLI_ASSOC);
  $paid_total = (float)($mysqli->query("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE booking_id={$bk['id']}")->fetch_assoc()['s']);
  // Nights so far
  $start = new DateTime($bk['checkin_at']);
  $end = new DateTime();
  $nights = compute_nights_noon_cutoff($start,$end); //max(1, (int)$start->diff($end)->days);
  $room_total = $nights * (float)($bk['rate_per_night'] ?? $room['rate']);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Tivoli Guesthouse — Room Details</title>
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

    /* Sidebar: desktop vs. mobile off-canvas */
    .sidebar { width:var(--sidebar-w); min-height:100vh; background:#f8fafc; position:fixed; left:0; top:0; padding:1rem; border-right:1px solid var(--line); color:var(--text); transition:transform .25s ease; will-change:transform; z-index:1040; }
    .content { margin-left:var(--sidebar-w); transition:margin-left .25s ease; }
    @media (max-width: 991.98px){
      .sidebar { transform:translateX(-100%); box-shadow: 0 8px 30px rgba(0,0,0,.08); }
      body.sidebar-open .sidebar { transform:translateX(0); }
      .content { margin-left:0; }
      body.sidebar-open::before{ content:""; position:fixed; inset:0; background:rgba(15,23,42,.25); z-index:1030; }
    }

    .navtop { background:#ffffff; border-bottom:1px solid var(--line); position:sticky; top:0; z-index:1000; }
    .navtop.navbar {
      --bs-navbar-color:#334155;                 /* link text */
      --bs-navbar-hover-color:#0f172a;           /* hover text */
      --bs-navbar-brand-color:#0f172a;           /* brand */
      --bs-navbar-brand-hover-color:#0f172a;     /* brand hover */
    }
    .card { background:var(--bg-surface); border:1px solid var(--line); border-radius:16px; color:var(--text); box-shadow: 0 1px 1px rgba(0,0,0,.02), 0 3px 6px rgba(0,0,0,.04); }
    a { text-decoration:none; }

    /* Sidebar links on light UI */
    .sidebar .list-group-item { background:transparent; color:var(--text) !important; border:0; }
    .sidebar .list-group-item:hover { background:#eef2f7; }

    /* Outline light buttons: softer contrast on light theme */
    .btn-outline-light { color:#334155; border-color:#cbd5e1; }
    .btn-outline-light:hover { background:#f1f5f9; border-color:#94a3b8; }

    /* Mobile hamburger */
    .sidebar-toggle{ position:fixed; left:12px; top:12px; z-index:1051; display:none; }
    @media (max-width: 991.98px){ .sidebar-toggle{ display:inline-flex; } }

    /* Table responsiveness for extras log */
    @media (max-width: 575.98px){
      .tbl-hide-xs{ display:none; }
    }
  </style>
<?php require dirname(__DIR__).'/templates/layouts/head.php'; ?>
</head>
<body class="app-page">
  <?php include dirname(__DIR__).'/templates/partials/sidebar.php'; ?>

  <!-- Mobile sidebar toggle -->
  

  <div class="content">
    <?php include dirname(__DIR__).'/templates/partials/navtop.php'; ?>
    <main id="workspace-main" tabindex="-1" class="container py-4">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <h3 class="m-0">Room Details — <?php echo htmlspecialchars($room['name']); ?> <span class="text-secondary fw-normal" style="font-size:.95rem;">(₵<?php echo number_format($room['rate'],2); ?>/night)</span></h3>
        <a class="btn btn-outline-light" href="bookings.php">Back to Rooms</a>
      </div>


      <?php if (!$bk): ?><p>No active stay for this room.</p><?php else: ?>
        <!-- Occupied: summary + extras entry + log -->
        <div class="row g-3">
          <!-- Left: Booking Summary -->
          <div class="col-12">
            <div class="card p-3 h-100">
              <h5 class="mb-3">Booking Summary</h5>
              <div class="row g-2 small">
                <div class="col-6"><strong>Guest:</strong> <?php echo htmlspecialchars($bk['guest_name']); ?></div>
                <div class="col-6"><strong>Checked In:</strong> <?php echo htmlspecialchars(display_date($bk['checkin_at'])); ?></div>
                <div class="col-6"><strong>Nights:</strong> <?php echo (int)$nights; ?></div>
                <div class="col-6"><strong>Room Total:</strong> ₵<?php echo number_format($room_total,2); ?></div>
                <div class="col-6"><strong>Paid So Far:</strong> ₵<?php echo number_format($paid_total,2); ?></div>
              </div>
              <a class="btn btn-danger mt-3 w-100 w-sm-auto" href="checkout.php?booking_id=<?php echo (int)$bk['id']; ?>">View Bill Summary</a>
            </div>
          </div>

          <!-- Full-width: Transaction Log (Extras) -->
          <div class="col-12 col-lg-12">
            <div class="card p-3">
              <h5 class="mb-3">Transaction Log (Extras)</h5>
              <div class="table-responsive">
                <table class="table table-striped align-middle">
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Description</th>
                      <th class="text-end">Qty</th>
                      <th class="text-end tbl-hide-xs">Unit</th>
                      <th class="text-end">Total</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php $extras_total = 0; foreach ($extras as $x): $line = $x['qty'] * $x['unit_price']; $extras_total += $line; ?>
                      <tr>
                        <td><?php echo htmlspecialchars(display_date($x['created_at'])); ?></td>
                        <td><?php echo htmlspecialchars($x['description'] ?: 'Extra'); ?></td>
                        <td class="text-end"><?php echo rtrim(rtrim(number_format($x['qty'],2), '0'),'.'); ?></td>
                        <td class="text-end tbl-hide-xs">₵<?php echo number_format($x['unit_price'],2); ?></td>
                        <td class="text-end">₵<?php echo number_format($line,2); ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                  <tfoot>
                    <tr>
                      <th colspan="4" class="text-end">Extras Total</th>
                      <th class="text-end">₵<?php echo number_format($extras_total,2); ?></th>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </main>
    <?php include dirname(__DIR__).'/templates/partials/footer.php'; ?>
  </div>

  <script>
    (function(){
      // Sidebar toggle (mobile)
      const btn = document.getElementById('btnSidebar');
      btn?.addEventListener('click', ()=> document.body.classList.toggle('sidebar-open'));
      document.addEventListener('click', (e)=>{
        if (document.body.classList.contains('sidebar-open')){
          const s = document.querySelector('.sidebar');
          if (s && !s.contains(e.target) && !btn.contains(e.target)){
            document.body.classList.remove('sidebar-open');
          }
        }
      });
    })();
  </script>
</body>
</html>
