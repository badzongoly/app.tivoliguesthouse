<?php
require_once dirname(__DIR__).'/src/Security/require_login.php';
require_once dirname(__DIR__).'/bootstrap/app.php';

if (($user['role'] ?? '') !== 'admin') {
  http_response_code(403);
  echo 'Access denied';
  exit;
}

function recovery_h($value): string
{
  return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function recovery_booking(mysqli $mysqli, int $booking_id): ?array
{
  $stmt = $mysqli->prepare('SELECT b.*, r.name AS room_name FROM bookings b JOIN rooms r ON r.id=b.room_id WHERE b.id=?');
  $stmt->bind_param('i', $booking_id);
  $stmt->execute();
  return $stmt->get_result()->fetch_assoc() ?: null;
}

$selected_id = max(0, (int)($_GET['booking_id'] ?? 0));
$bookings = $mysqli->query("SELECT b.id,b.guest_name,b.checkin_at,b.checkout_at,b.status,r.name AS room_name FROM bookings b JOIN rooms r ON r.id=b.room_id ORDER BY COALESCE(b.checkout_at,b.checkin_at) DESC, b.id DESC LIMIT 200")->fetch_all(MYSQLI_ASSOC);
$booking = $selected_id > 0 ? recovery_booking($mysqli, $selected_id) : null;
$payment_total = 0.0;
$extras_total = 0.0;
if ($booking) {
  $payment_stmt = $mysqli->prepare('SELECT COALESCE(SUM(amount),0) AS total FROM payments WHERE booking_id=?');
  $payment_stmt->bind_param('i', $selected_id);
  $payment_stmt->execute();
  $payment_total = (float)$payment_stmt->get_result()->fetch_assoc()['total'];
  $extra_stmt = $mysqli->prepare('SELECT COALESCE(SUM(qty*unit_price),0) AS total FROM booking_extras WHERE booking_id=?');
  $extra_stmt->bind_param('i', $selected_id);
  $extra_stmt->execute();
  $extras_total = (float)$extra_stmt->get_result()->fetch_assoc()['total'];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>HotelPOS — Historical Recovery</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
  <style>
    :root{--bg-page:#f7f8fb;--bg-surface:#fff;--line:#e5e7eb;--text:#0f172a;--sidebar-w:260px}
    body{background:var(--bg-page);color:var(--text)}
    .sidebar{width:var(--sidebar-w);min-height:100vh;background:#f8fafc;position:fixed;left:0;top:0;padding:1rem;border-right:1px solid var(--line);z-index:1040}
    .content{margin-left:var(--sidebar-w)}
    .navtop{background:#fff;border-bottom:1px solid var(--line);position:sticky;top:0;z-index:1000}
    .card{background:var(--bg-surface);border:1px solid var(--line);border-radius:16px;box-shadow:0 1px 1px rgba(0,0,0,.02),0 3px 6px rgba(0,0,0,.04)}
    .sidebar .list-group-item{background:transparent;color:var(--text)!important;border:0}.sidebar .list-group-item:hover{background:#eef2f7}
    .btn-outline-light{color:#334155;border-color:#cbd5e1}.btn-outline-light:hover{background:#f1f5f9;border-color:#94a3b8}
    .sidebar-toggle{position:fixed;left:12px;top:12px;z-index:1051;display:none}
    @media(max-width:991.98px){.sidebar{transform:translateX(-100%);transition:transform .25s ease}.sidebar-open .sidebar{transform:translateX(0)}.content{margin-left:0}.sidebar-toggle{display:inline-flex}}
  </style>
<?php require dirname(__DIR__).'/templates/layouts/head.php'; ?>
</head>
<body class="app-page">
  <?php include dirname(__DIR__).'/templates/partials/sidebar.php'; ?>
  
  <div class="content">
    <?php include dirname(__DIR__).'/templates/partials/navtop.php'; ?>
    <main id="workspace-main" tabindex="-1" class="container py-4">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div><h3 class="m-0">Historical Recovery</h3><div class="text-secondary">Historical booking, payment and extra records</div></div>
        <a class="btn btn-outline-light" href="bookings.php">Back to Bookings</a>
      </div>
      <p class="alert alert-info">Historical recovery is read-only. Select a booking to review its records.</p>
      <div class="card p-3 mb-3">
        <label class="form-label fw-semibold" for="booking_id">Select an existing booking</label>
        <select class="form-select" id="booking_id" onchange="if(this.value) window.location='admin_recovery.php?booking_id='+this.value;">
          <option value="">Choose a booking</option>
          <?php foreach ($bookings as $item): ?><option value="<?php echo (int)$item['id']; ?>" <?php echo $selected_id === (int)$item['id'] ? 'selected' : ''; ?>>#<?php echo (int)$item['id']; ?> — <?php echo recovery_h($item['guest_name']); ?> — <?php echo recovery_h($item['room_name']); ?> — <?php echo recovery_h(display_date($item['checkin_at'])); ?> (<?php echo recovery_h($item['status']); ?>)</option><?php endforeach; ?>
        </select>
      </div>

      <?php if ($booking): ?>
      <div class="card p-3 mb-3">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-3"><div><h5 class="mb-1">Booking #<?php echo (int)$booking['id']; ?> — <?php echo recovery_h($booking['guest_name']); ?></h5><div class="text-secondary"><?php echo recovery_h($booking['room_name']); ?> · Rate snapshot ₵<?php echo number_format((float)$booking['rate_per_night'],2); ?>/night</div></div><span class="badge text-bg-secondary"><?php echo recovery_h($booking['status']); ?></span></div>
        <p>Check-In: <?=recovery_h(display_date($booking['checkin_at']))?> &middot; Check-Out: <?=recovery_h(display_date($booking['checkout_at']) ?: 'Pending')?></p>
      </div>
      <div class="card p-3 mt-3"><div class="d-flex justify-content-between"><span>Recorded payments</span><strong>₵<?php echo number_format($payment_total,2); ?></strong><span>Recorded extras</span><strong>₵<?php echo number_format($extras_total,2); ?></strong></div></div>
      <?php endif; ?>
    </main>
    <?php include dirname(__DIR__).'/templates/partials/footer.php'; ?>
  </div>
  <script>
    document.getElementById('btnSidebar')?.addEventListener('click', function(){ document.body.classList.toggle('sidebar-open'); });
  </script>
</body>
</html>
