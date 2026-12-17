<?php
// Shared presentation context only. Endpoint guards remain authoritative.
function workspace_context(array $actor): array {
    $page=basename($_SERVER['SCRIPT_NAME']);
    $pages=[
        'occupancy.php'=>match($_GET['section'] ?? ''){'extras'=>'Extras & Stock','rooms','areas'=>'Property & Audits',default=>'Check-In & Occupancy'},
        'guest-id.php'=>'Guest identity',
        'handover.php'=>'Shift Handover',
        'staff-chat.php'=>'Staff Chat',
        'staff.php'=>'Staff & HR',
        'cleaning-settings.php'=>'Settings',
        'hr-settings.php'=>'Settings',
        'hr-document.php'=>'Staff documents',
        'dashboard.php'=>'Today',
        'bookings.php'=>'Bookings & stays',
        'checkin.php'=>'Check in',
        'checkout.php'=>'Check out',
        'rooms.php'=>'Rooms',
        'extras.php'=>'Extras catalogue',
        'extra_sales.php'=>'Extras & Stock',
        'stock.php'=>'Stock',
        'reminders.php'=>'Reminders & Delivery',
        'revenue-assurance.php'=>'Revenue Assurance',
        'ai-coo.php'=>'AI COO',
        'owner-exceptions.php'=>'Owner Exceptions',
        'weekly-audits.php'=>'Weekly Audits & Follow-Ups',
        'housekeeping.php'=>'Check-In & Occupancy',
        'stock-issues.php'=>'Stock Non-Sale Issues',
        'stock-counts.php'=>'Stock Counts & Variance Review',
        'purchases.php'=>'Purchase & Expense Requests',
        'payroll.php'=>'Payroll & Staff Payments',
        'financial-corrections.php'=>'Finance & Cash',
        'finance.php'=>'Finance & Cash Control',
        'payments.php'=>'Payments',
        'expenses.php'=>'Finance & Cash',
        'reports.php'=>'Reports',
        'owner_reports.php'=>'Dashboard',
        'users.php'=>'System Access',
        'audit.php'=>'Audit Trail',
        'admin_recovery.php'=>'Historical Recovery',
        'change-password.php'=>'Change password',
        'logout.php'=>'Sign out',
        'forgot-password.php'=>'Password recovery',
        'reset-password.php'=>'Reset password',
    ];
    $locked=!empty($actor['must_change_password']);
    $permissions=[];$roles=[];$pending=null;
    try {
        $repo=access_service()->repo;
        $roles=$repo->run('SELECT r.name FROM security_user_roles ur JOIN security_roles r ON r.id=ur.role_id WHERE ur.active=1 AND ur.user_id=? ORDER BY r.name',[(int)$actor['id']])->fetchAll(PDO::FETCH_COLUMN);
        if(!$locked) {
            $permissions=$repo->privileges((int)$actor['id']);
            if(array_intersect(['expenses.manage','expenses.submit','expenses.approve'],$permissions)) {
                $review=in_array('expenses.approve',$permissions,true) && $repo->isAdmin((int)$actor['id']);
                $pending=(int)$repo->run("SELECT COUNT(*) FROM expense_submissions WHERE status='pending'".($review?'':' AND submitted_by=?'),$review?[]:[(int)$actor['id']])->fetchColumn();
            }
        }
    } catch(Throwable $unavailable) { /* A badge outage must not break a usable page. */ }
    $chatUnread = null;
    if (!$locked && $permissions) {
        try {
            $chatMessages = new \Tivoli\Repository\StaffChatRepository($repo);
            if ($chatMessages->installed() && $chatMessages->staffName((int)$actor['id'], (int)($actor['session_version'] ?? 0)) !== null) {
                $chatUnread = $chatMessages->unread((int)$actor['id']);
            }
        } catch (Throwable $unavailable) { /* Chat may be installed independently of the workspace. */ }
    }
    return ['chatUnread'=>$chatUnread,'page'=>$page,'title'=>$pages[$page] ?? 'Workspace', 'permissions'=>$permissions,'roles'=>$roles,'pending'=>$pending,'locked'=>$locked];
}
function workspace_icon(string $name): string {
    $paths=[
      'coo'=>'M10 3c1.4 6 3 7 9 9-6 1.5-7.5 3-9 9-1.6-6-3-7.5-9-9 6-2 7.6-3 9-9ZM19 2v5m-2.5-2.5h5M4 17v4m-2-2h4',
      'chat'=>'M21 13a4 4 0 0 1-4 4H9l-6 4V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4ZM7 8h10M7 12h6',
      'today'=>'M3 10 12 3l9 7v11h-6v-7H9v7H3Z',
      'stays'=>'M3 21V5h18v16M7 9h3m4 0h3M7 13h3m4 0h3M10 21v-4h4v4',
      'rooms'=>'M3 21h18M6 21V3h12v18M14 12h1',
      'extras'=>'M3 8h18v13H3ZM2 3h20v5H2m10 0v13',
      'money'=>'M3 5h18v14H3ZM8 5c0 3-2 5-5 5m18 4c-3 0-5 2-5 5m-4-9v4',
      'report'=>'M4 3v18h17M8 17v-5m5 5V8m5 9V4',
      'users'=>'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-4M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0m4-4a4 4 0 0 1 0 8',
      'audit'=>'M6 3h12v18H6ZM9 7h6m-6 5h6m-6 5h4',
      'menu'=>'M4 6h16M4 12h16M4 18h16',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.($paths[$name] ?? $paths['audit']).'"/></svg>';
}

// Content versions prevent cached page scripts from retaining retired handlers.
function workspace_asset_url(string $path): string {
    if (!preg_match('~\Aassets/(?:js|css)/[a-z0-9-]+\.(?:js|css)\z~D', $path)) {
        throw new InvalidArgumentException('Unsupported workspace asset.');
    }
    $file=dirname(__DIR__,2).'/public/'.$path;
    if (!is_file($file)) throw new RuntimeException('Workspace asset is unavailable.');
    return access_url($path).'?v='.substr(hash_file('sha256',$file),0,16);
}
