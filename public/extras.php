<?php
require_once dirname(__DIR__).'/src/Security/require_login.php';
require_once dirname(__DIR__).'/bootstrap/app.php';

// Edit state

// Fetch list
$extras = $mysqli->query('SELECT * FROM extras ORDER BY active DESC, name ASC')->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>HotelPOS — Extras</title>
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

    /* Sidebar links readable on light theme */
    .sidebar .list-group-item { background:transparent; color:var(--text) !important; border:0; }
    .sidebar .list-group-item:hover { background:#eef2f7; }

    /* Outline light buttons: softer contrast */
    .btn-outline-light { color:#334155; border-color:#cbd5e1; }
    .btn-outline-light:hover { background:#f1f5f9; border-color:#94a3b8; }

    /* Mobile hamburger */
    .sidebar-toggle{ position:fixed; left:12px; top:12px; z-index:1051; display:none; }
    @media (max-width: 991.98px){ .sidebar-toggle{ display:inline-flex; } }

    /* Room cards layout responsiveness */
    .room-card .badge{ text-transform:capitalize; }
    .room-card .btn{ min-width:0; }

    /* Filter form: tighter spacing on small screens */
    .filter-form .form-label{ font-size:.9rem; }

    /* Table responsiveness: keep scroll, hide less critical columns on xs */
    @media (max-width: 575.98px){
      .tbl-mobile-hide{ display:none; }
      .table thead th{ white-space:nowrap; }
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
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
          <h3 class="m-0">Extras</h3>
          <div class="text-secondary">Manage catalog items for food, drinks, and services</div>
        </div>
        <a class="btn btn-outline-light" href="bookings.php">Back to Bookings</a>
      </div>

      <div class="row g-3">
        <div class="col-12">
          <div class="card p-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <h5 class="m-0">All Extras</h5>
            </div>
            <div class="table-responsive">
              <table class="table table-striped align-middle">
                <thead><tr><th>Name</th><th class="text-end">Price</th><th>Status</th></tr></thead>
                <tbody>
                  <?php foreach ($extras as $x): ?>
                    <tr>
                      <td><?php echo htmlspecialchars($x['name']); ?></td>
                      <td class="text-end">₵<?php echo number_format($x['price'],2); ?></td>
                      <td>
                        <span class="badge <?php echo $x['active']? 'text-bg-success' : 'text-bg-secondary'; ?>"><?php echo $x['active']? 'active' : 'inactive'; ?></span>
                      </td>

                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </main>
    <?php include dirname(__DIR__).'/templates/partials/footer.php'; ?>
  </div>
  <script>
    (function(){
      const btn = document.getElementById('btnSidebar');
      btn?.addEventListener('click', () => document.body.classList.toggle('sidebar-open'));
      document.addEventListener('click', (e) => {
        if (!document.body.classList.contains('sidebar-open')) return;
        const sidebar = document.querySelector('.sidebar');
        if (sidebar && !sidebar.contains(e.target) && btn && !btn.contains(e.target)) {
          document.body.classList.remove('sidebar-open');
        }
      });
    })();
  </script>
</body>
</html>