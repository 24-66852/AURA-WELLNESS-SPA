<?php
session_start();
require_once __DIR__ . '/config/database.php';

if (!isset($_SESSION['admin_id']) || ($_SESSION['admin_role'] ?? '') !== 'admin') {
    header('Location: admin-login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function redirectCustomers(array $params = []): void {
    $url = 'admin-customers.php';
    if ($params) $url .= '?' . http_build_query($params);
    header('Location: ' . $url);
    exit;
}
function customerInitials(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    $initials = '';
    foreach (array_slice($parts, 0, 2) as $part) $initials .= strtoupper(substr($part, 0, 1));
    return $initials ?: 'C';
}

$adminName = $_SESSION['admin_name'] ?? 'Admin';
$notice = '';
$error = '';

// Keep the existing admin logout behavior available from this page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit('Invalid request token.');
    }
    session_unset();
    session_destroy();
    header('Location: admin-login.php');
    exit;
}

// POST actions: add, edit, and safely deactivate a customer.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = 'Your session token has expired. Please refresh and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_customer') {
                $customerId = (int)($_POST['customer_id'] ?? 0);
                $fullName = trim($_POST['full_name'] ?? '');
                $email = strtolower(trim($_POST['email'] ?? ''));
                $phone = trim($_POST['contact_number'] ?? '');

                if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Please provide a customer name and a valid email address.');
                }
                if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $phone)) {
                    throw new RuntimeException('Please enter a valid contact number.');
                }

                $duplicate = $pdo->prepare('SELECT id FROM customers WHERE email = :email AND id <> :id LIMIT 1');
                $duplicate->execute(['email' => $email, 'id' => $customerId]);
                if ($duplicate->fetch()) throw new RuntimeException('That email address is already assigned to another customer.');

                if ($customerId > 0) {
                    $stmt = $pdo->prepare('UPDATE customers SET full_name = :name, email = :email WHERE id = :id');
                    $stmt->execute(['name' => $fullName, 'email' => $email, 'id' => $customerId]);
                    // customer_profiles.user_id references users.user_id; map only through the matching customer email.
                    $profile = $pdo->prepare('UPDATE customer_profiles cp INNER JOIN users u ON u.user_id = cp.user_id SET cp.contact_number = :phone WHERE u.email = :email AND u.role = \'customer\'');
                    $profile->execute(['phone' => $phone !== '' ? $phone : null, 'email' => $email]);
                    $notice = 'Customer information updated successfully.';
                } else {
                    $temporaryPassword = bin2hex(random_bytes(16));
                    $stmt = $pdo->prepare("INSERT INTO customers (customer_code, full_name, email, password_hash, account_status) VALUES (:code, :name, :email, :password, 'active')");
                    $code = 'AURA' . strtoupper(bin2hex(random_bytes(4)));
                    $stmt->execute([
                        'code' => $code,
                        'name' => $fullName,
                        'email' => $email,
                        'password' => password_hash($temporaryPassword, PASSWORD_DEFAULT)
                    ]);
                    $notice = 'Customer added successfully. No login credentials were sent or displayed.';
                }
                $_SESSION['customer_flash'] = $notice;
                redirectCustomers(['customer' => $customerId ?: (int)$pdo->lastInsertId()]);
            }

            if ($action === 'deactivate_customer' || $action === 'activate_customer') {
                $customerId = (int)($_POST['customer_id'] ?? 0);
                if ($customerId < 1) throw new RuntimeException('Invalid customer selected.');
                $newStatus = $action === 'deactivate_customer' ? 'inactive' : 'active';
                $stmt = $pdo->prepare('UPDATE customers SET account_status = :status WHERE id = :id');
                $stmt->execute(['status' => $newStatus, 'id' => $customerId]);
                $_SESSION['customer_flash'] = $newStatus === 'inactive' ? 'Customer account deactivated.' : 'Customer account reactivated.';
                redirectCustomers(['customer' => $customerId]);
            }
        } catch (RuntimeException $ex) {
            $error = $ex->getMessage();
        } catch (PDOException $ex) {
            error_log('AURA Customer Page Error: ' . $ex->getMessage());
            $error = 'Unable to save the customer. Please check the information and try again.';
        }
    }
}

if (!empty($_SESSION['customer_flash'])) {
    $notice = $_SESSION['customer_flash'];
    unset($_SESSION['customer_flash']);
}

$search = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? 'all';
$sort = $_GET['sort'] ?? 'recent';
$tab = $_GET['tab'] ?? 'customers';
$selectedId = (int)($_GET['customer'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 4;

$sortOptions = [
    'recent' => 'c.created_at DESC',
    'oldest' => 'c.created_at ASC',
    'name_asc' => 'c.full_name ASC',
    'name_desc' => 'c.full_name DESC',
    'bookings' => 'booking_count DESC, c.full_name ASC'
];
$orderBy = $sortOptions[$sort] ?? $sortOptions['recent'];
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(c.full_name LIKE :search OR c.email LIKE :search OR c.customer_code LIKE :search OR cp.contact_number LIKE :search)';
    $params['search'] = '%' . $search . '%';
}
if (in_array($statusFilter, ['active', 'inactive'], true)) {
    $where[] = 'c.account_status = :status';
    $params['status'] = $statusFilter;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

try {
    $stats = $pdo->query("SELECT
        COUNT(DISTINCT c.id) AS total_customers,
        COUNT(DISTINCT CASE WHEN c.account_status = 'active' THEN c.id END) AS active_customers,
        COUNT(DISTINCT CASE WHEN c.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN c.id END) AS new_this_month,
        (SELECT COUNT(*) FROM appointments) AS total_bookings
        FROM customers c")->fetch();

    // customer_profiles is related to users by user_id in this schema. Match the customer account to its user by email.
    $baseFrom = "FROM customers c
        LEFT JOIN users u ON u.email = c.email AND u.role = 'customer'
        LEFT JOIN customer_profiles cp ON cp.user_id = u.user_id
        LEFT JOIN (SELECT customer_id, COUNT(*) AS booking_count, MAX(appointment_date) AS last_appointment FROM appointments GROUP BY customer_id) b ON b.customer_id = c.id";

    $countStmt = $pdo->prepare("SELECT COUNT(DISTINCT c.id) " . $baseFrom . " $whereSql");
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listSql = "SELECT c.id, c.customer_code, c.full_name, c.email, c.account_status, c.created_at,
            COALESCE(cp.contact_number, '') AS contact_number,
            COALESCE(b.booking_count, 0) AS booking_count,
            b.last_appointment
        $baseFrom $whereSql
        ORDER BY $orderBy
        LIMIT :limit OFFSET :offset";
    $listStmt = $pdo->prepare($listSql);
    foreach ($params as $key => $value) $listStmt->bindValue(':' . $key, $value);
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $customers = $listStmt->fetchAll();

    if (!$selectedId && $customers) $selectedId = (int)$customers[0]['id'];
    $selectedStmt = $pdo->prepare("SELECT c.id, c.customer_code, c.full_name, c.email, c.account_status, c.created_at,
            COALESCE(cp.contact_number, '') AS contact_number,
            COALESCE(b.booking_count, 0) AS booking_count
        $baseFrom WHERE c.id = :id LIMIT 1");
    $selectedStmt->execute(['id' => $selectedId]);
    $selectedCustomer = $selectedStmt->fetch();

    $bookingStmt = $pdo->prepare("SELECT a.appointment_id, a.appointment_date, a.start_time, a.end_time, a.status, a.guest_count, a.total_price,
            s.service_name, r.room_code
        FROM appointments a
        INNER JOIN services s ON s.service_id = a.service_id
        INNER JOIN rooms r ON r.room_id = a.room_id
        WHERE a.customer_id = :customer_id
        ORDER BY a.appointment_date DESC, a.start_time DESC");
    $bookingStmt->execute(['customer_id' => $selectedId]);
    $selectedBookings = $bookingStmt->fetchAll();

    $completedCount = 0;
    $upcomingCount = 0;
    foreach ($selectedBookings as $booking) {
        if (strcasecmp($booking['status'], 'Completed') === 0) $completedCount++;
        if (in_array($booking['status'], ['Pending', 'Confirmed'], true) && $booking['appointment_date'] >= date('Y-m-d')) $upcomingCount++;
    }
} catch (PDOException $ex) {
    error_log('AURA Customer Query Error: ' . $ex->getMessage());
    http_response_code(500);
    exit('Unable to load customer information. Please verify the AURA database structure.');
}

function pageUrl(int $pageNumber): string {
    $query = $_GET;
    $query['page'] = $pageNumber;
    return 'admin-customers.php?' . http_build_query($query);
}
function bookingStatusClass(string $status): string {
    $status = strtolower($status);
    if ($status === 'completed') return 'completed';
    if ($status === 'confirmed') return 'confirmed';
    if ($status === 'pending') return 'pending';
    return 'muted';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customers | AURA Wellness &amp; Spa</title>
<link rel="stylesheet" href="assets/css/admin-dashboard.css">
<style>
/* Customer page styles are scoped to avoid changing existing admin pages. */
.customer-page{padding:24px 22px 34px;background:#fbf6ef;min-height:calc(100vh - 76px);color:#10291d}
.customer-hero{position:relative;display:flex;align-items:center;gap:20px;min-height:92px;margin:-24px -22px 18px;padding:18px 30px;background:linear-gradient(90deg,rgba(250,246,239,.98) 0%,rgba(250,246,239,.88) 47%,rgba(250,246,239,.12) 100%),url('assets/images/Serene%20Spa%20Towels%20and%20Frangipani-1.png') center/cover no-repeat;border-radius:0 0 16px 16px}
.customer-hero-icon{font-size:48px;color:#07552d;line-height:1}.customer-hero h1{font-family:Georgia,serif;font-size:40px;line-height:1.05;margin:0 0 5px;color:#092719}.customer-hero p{margin:0;font-size:16px;color:#17251d}
.customer-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:20px}
.customer-stat{display:flex;align-items:center;gap:14px;padding:18px 15px;background:#fffaf4;border:1px solid #eee4d9;border-radius:18px;box-shadow:0 3px 8px rgba(55,39,20,.09);min-height:100px}
.customer-stat-icon{width:72px;height:68px;display:grid;place-items:center;flex-shrink:0;border-radius:16px;background:#e9efcf;color:#397b2b;font-size:34px}.customer-stat small{display:block;font-size:14px;font-weight:700;color:#18251c}.customer-stat strong{display:block;font-family:Georgia,serif;font-size:40px;line-height:1.05;margin-top:5px;color:#082b1b}
.customer-workspace{display:grid;grid-template-columns:minmax(0,1fr) 390px;gap:12px;align-items:stretch}
.customer-main-card,.customer-detail-card{background:#fffaf5;border:1px solid #eee2d7;border-radius:19px;box-shadow:0 3px 8px rgba(55,39,20,.10);overflow:hidden}
.customer-tabs{display:flex;align-items:center;gap:0;padding:0 10px 10px}.customer-tab{border:1px solid #c8d0c9;background:transparent;color:#15251c;padding:12px 28px;font-weight:700;font-size:16px;min-width:210px;cursor:pointer}.customer-tab:first-child{border-radius:28px 0 0 28px}.customer-tab:last-child{border-radius:0 28px 28px 0}.customer-tab.active{background:#00532e;color:#fff;border-color:#00532e}
.customer-toolbar{display:flex;align-items:center;gap:12px;padding:10px 12px 16px;flex-wrap:wrap}.customer-search{display:flex;align-items:center;gap:10px;flex:1 1 300px;border:1px solid #cbd2ce;background:#fff;border-radius:13px;padding:0 14px;height:45px}.customer-search span{font-size:24px}.customer-search input{border:0;outline:0;width:100%;font:inherit;background:transparent}.customer-filter{display:flex;align-items:center;gap:8px;font-weight:600;white-space:nowrap}.customer-filter select{height:44px;border:1px solid #cbd2ce;border-radius:12px;background:#fff;padding:0 12px;font:inherit;min-width:140px}.customer-add{margin-left:auto;background:#00532e;color:#fff;border:0;border-radius:14px;padding:12px 20px;font-weight:700;font-size:15px;cursor:pointer;white-space:nowrap}.customer-table-wrap{overflow-x:auto;padding:0 10px}.customer-table{width:100%;border-collapse:collapse;min-width:850px}.customer-table th{background:#eff1d9;text-align:left;padding:14px 12px;font-size:14px;white-space:nowrap}.customer-table th:first-child{border-radius:13px 0 0 0}.customer-table th:last-child{border-radius:0 13px 0 0}.customer-table td{padding:11px 12px;border-bottom:1px solid #eee8df;font-size:14px;white-space:nowrap}.customer-table tbody tr{cursor:pointer}.customer-table tbody tr:hover{background:#f5f6e7}.customer-table tbody tr.selected{background:#edf4cf}.customer-name-cell{display:flex;align-items:center;gap:10px;font-weight:700}.customer-mini-avatar{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;background:#e9e7ce;color:#263d25;font-size:16px}.customer-status{display:inline-block;border-radius:20px;padding:6px 14px;font-weight:700;background:#d9f3a9;color:#172b16}.customer-status.inactive{background:#dedede;color:#333}.customer-view{border:1px solid #a9b9ad;border-radius:20px;background:#fff;color:#102d1c;width:58px;height:34px;font-size:20px;cursor:pointer}.customer-pagination{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 20px;font-size:14px}.pagination-links{display:flex;gap:7px;align-items:center}.pagination-links a,.pagination-links span{display:inline-grid;place-items:center;min-width:42px;height:38px;padding:0 10px;border:1px solid #e3ddd5;border-radius:10px;color:#16251c;text-decoration:none;background:#fff}.pagination-links .current{background:#00602e;color:#fff;border-color:#00602e}.pagination-links .disabled{opacity:.45}
.customer-detail-head{display:flex;align-items:center;justify-content:space-between;background:#eff1d9;padding:14px 17px;font-family:Georgia,serif;font-size:22px;font-weight:700}.customer-detail-head button{border:0;background:none;font-size:26px;cursor:pointer;color:#17251c}.customer-detail-body{padding:16px 14px}.customer-profile{display:flex;align-items:center;gap:16px;margin-bottom:17px}.customer-big-avatar{width:88px;height:88px;border-radius:50%;background:linear-gradient(145deg,#80a85b,#397d38);color:#fff;display:grid;place-items:center;font-size:43px;flex-shrink:0}.customer-profile h2{font-family:Georgia,serif;font-size:25px;margin:0 0 7px;color:#092719}.customer-profile p{margin:5px 0;font-size:14px;overflow-wrap:anywhere}.customer-info-icon{color:#07552d;margin-right:8px}.booking-summary{border:1px solid #d6dfb7;background:#f7f7e9;border-radius:13px;padding:13px 16px;margin:15px 0}.booking-summary h3,.recent-head h3{margin:0 0 9px;font-size:17px}.summary-line{display:flex;justify-content:space-between;padding:3px 0 3px 34px;font-size:14px}.recent-head{display:flex;justify-content:space-between;align-items:center;margin:17px 0 10px}.recent-head a{color:#00602e;text-decoration:none;font-weight:700;font-size:14px}.recent-booking{display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid #eee8df}.recent-service-icon{width:48px;height:48px;display:grid;place-items:center;background:#edf1d7;border-radius:13px;color:#07552d;font-size:24px;flex-shrink:0}.recent-booking-info{min-width:0;flex:1}.recent-booking-info strong{display:block;font-size:13px}.recent-booking-info small{display:block;color:#5d625d;margin-top:4px;font-size:12px}.booking-pill{border-radius:16px;padding:6px 9px;font-size:11px;font-weight:700;background:#d9f3a9;white-space:nowrap}.booking-pill.pending{background:#ffedc6}.booking-pill.muted{background:#e5e5e5}.detail-actions{display:flex;gap:10px;margin-top:18px}.detail-actions button{flex:1;border-radius:12px;padding:12px 8px;font-weight:700;cursor:pointer;font-size:14px}.btn-edit{background:#00602e;color:#fff;border:1px solid #00602e}.btn-deactivate{background:#fff;color:#d71920;border:1px solid #e21d28}.btn-activate{background:#e8f2d3;color:#205b20;border:1px solid #a8c58d}
.booking-history-panel{padding:12px}.history-table{width:100%;border-collapse:collapse}.history-table th,.history-table td{text-align:left;padding:12px 10px;border-bottom:1px solid #eee8df;font-size:14px}.history-table th{background:#eff1d9}.empty-state{text-align:center;padding:35px 15px;color:#68736b}.flash{margin:0 0 12px;padding:11px 14px;border-radius:10px;font-size:14px}.flash.success{background:#e6f4dc;color:#205b20}.flash.error{background:#fde8e8;color:#9b1c1c}
.customer-modal{position:fixed;inset:0;background:rgba(5,24,15,.52);display:none;align-items:center;justify-content:center;padding:20px;z-index:1000}.customer-modal.open{display:flex}.customer-modal-card{width:min(480px,100%);background:#fffaf5;border-radius:18px;padding:24px;box-shadow:0 15px 50px rgba(0,0,0,.25)}.customer-modal-card h2{font-family:Georgia,serif;margin:0 0 18px}.customer-form-row{margin-bottom:13px}.customer-form-row label{display:block;font-weight:700;font-size:13px;margin-bottom:6px}.customer-form-row input{width:100%;height:43px;border:1px solid #cbd2ce;border-radius:10px;padding:0 12px;font:inherit}.modal-actions{display:flex;justify-content:flex-end;gap:9px;margin-top:20px}.modal-actions button{border:0;border-radius:10px;padding:11px 17px;cursor:pointer;font-weight:700}.modal-cancel{background:#ece9e2}.modal-save{background:#00532e;color:#fff}
@media(max-width:1250px){.customer-workspace{grid-template-columns:minmax(0,1fr) 340px}.customer-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:900px){.customer-workspace{grid-template-columns:1fr}.customer-detail-card{order:2}.customer-hero h1{font-size:32px}}
@media(max-width:600px){.customer-page{padding:16px 10px}.customer-hero{margin:-16px -10px 14px;padding:16px 14px}.customer-hero-icon{font-size:36px}.customer-hero h1{font-size:28px}.customer-stats{gap:8px}.customer-stat{padding:10px;gap:8px;min-height:82px}.customer-stat-icon{width:48px;height:48px;font-size:24px}.customer-stat strong{font-size:29px}.customer-stat small{font-size:11px}.customer-toolbar{align-items:stretch}.customer-filter{justify-content:space-between}.customer-filter select{flex:1}.customer-add{width:100%}.customer-tabs .customer-tab{min-width:0;flex:1;padding:11px 8px}.customer-pagination{align-items:flex-start;flex-direction:column}.detail-actions{flex-direction:column}}
</style>
</head>
<body>
<div class="admin-layout">
    <aside class="sidebar">
        <a href="admin-dashboard.php" class="sidebar-brand"><span class="brand-lotus">❀</span><strong>AURA</strong><small>WELLNESS &amp; SPA</small><span class="portal-label">Admin Portal</span></a>
        <nav class="sidebar-nav">
            <a href="admin-dashboard.php" class="nav-item"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
            <a href="admin-appointments.php" class="nav-item"><span class="nav-icon">▦</span><span>Appointments</span></a>
            <a href="admin-customers.php" class="nav-item active"><span class="nav-icon">♧</span><span>Customers</span></a>
            <a href="admin-rooms.php" class="nav-item"><span class="nav-icon">◈</span><span>Rooms &amp; Services</span></a>
            <a href="admin-therapists.php" class="nav-item"><span class="nav-icon">♙</span><span>Therapists</span></a>
            <a href="admin-soundscapes.php" class="nav-item"><span class="nav-icon">♫</span><span>Spa Soundscapes</span></a>
            <a href="admin-reports.php" class="nav-item"><span class="nav-icon">▥</span><span>Reports &amp; Analytics</span></a>
            <a href="admin-settings.php" class="nav-item"><span class="nav-icon">⚙</span><span>System Settings</span></a>
        </nav>
        <form method="POST" class="logout-form"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><button type="submit" name="logout" value="1" class="logout-button"><span>⇥</span> Log Out</button></form>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="mobile-brand">AURA <span>Admin</span></div>
            <div class="topbar-search"><span>⌕</span><input type="search" id="globalSearch" placeholder="Search appointment, customer, or reference no."></div>
            <div class="topbar-actions"><a href="admin-appointments.php" class="notification-button" title="View appointments">♧</a><div class="admin-profile"><span class="profile-avatar">♟</span><span><?= e($adminName) ?></span><span class="profile-arrow">⌄</span></div></div>
        </header>

        <div class="customer-page">
            <section class="customer-hero"><div class="customer-hero-icon">♧</div><div><h1>Customers <span style="color:#a6c77a;font-size:28px">〰</span></h1><p>View and manage customer information and booking history.</p></div></section>

            <?php if ($notice): ?><div class="flash success"><?= e($notice) ?></div><?php endif; ?>
            <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>

            <section class="customer-stats">
                <article class="customer-stat"><div class="customer-stat-icon">♧</div><div><small>Total Customers</small><strong><?= number_format((int)$stats['total_customers']) ?></strong></div></article>
                <article class="customer-stat"><div class="customer-stat-icon">♙✓</div><div><small>Active Customers</small><strong><?= number_format((int)$stats['active_customers']) ?></strong></div></article>
                <article class="customer-stat"><div class="customer-stat-icon">♙＋</div><div><small>New This Month</small><strong><?= number_format((int)$stats['new_this_month']) ?></strong></div></article>
                <article class="customer-stat"><div class="customer-stat-icon">▣</div><div><small>Total Bookings</small><strong><?= number_format((int)$stats['total_bookings']) ?></strong></div></article>
            </section>

            <div class="customer-workspace">
                <section class="customer-main-card">
                    <div class="customer-tabs">
                        <a class="customer-tab <?= $tab === 'customers' ? 'active' : '' ?>" href="<?= e('admin-customers.php?' . http_build_query(array_merge($_GET, ['tab'=>'customers','page'=>1]))) ?>" style="text-decoration:none;text-align:center">Customer List</a>
                        <a class="customer-tab <?= $tab === 'history' ? 'active' : '' ?>" href="<?= e('admin-customers.php?' . http_build_query(array_merge($_GET, ['tab'=>'history','page'=>1]))) ?>" style="text-decoration:none;text-align:center">Booking History</a>
                    </div>
                    <?php if ($tab === 'customers'): ?>
                    <form class="customer-toolbar" method="GET" action="admin-customers.php">
                        <input type="hidden" name="tab" value="customers"><input type="hidden" name="customer" value="<?= (int)$selectedId ?>">
                        <label class="customer-search"><span>⌕</span><input type="search" name="q" value="<?= e($search) ?>" placeholder="Search by customer name, email, or phone..."></label>
                        <label class="customer-filter">Status: <select name="status" onchange="this.form.submit()"><option value="all">All Customers</option><option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option><option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option></select></label>
                        <label class="customer-filter">Sort By: <select name="sort" onchange="this.form.submit()"><option value="recent" <?= $sort==='recent'?'selected':'' ?>>Recently Added</option><option value="oldest" <?= $sort==='oldest'?'selected':'' ?>>Oldest First</option><option value="name_asc" <?= $sort==='name_asc'?'selected':'' ?>>Name A–Z</option><option value="name_desc" <?= $sort==='name_desc'?'selected':'' ?>>Name Z–A</option><option value="bookings" <?= $sort==='bookings'?'selected':'' ?>>Most Bookings</option></select></label>
                        <button type="button" class="customer-add" onclick="openCustomerModal()">＋ Add Customer</button>
                    </form>
                    <div class="customer-table-wrap"><table class="customer-table"><thead><tr><th>Customer</th><th>Email</th><th>Phone</th><th>Total Bookings</th><th>Last Appointment</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    <?php if (!$customers): ?><tr><td colspan="7" class="empty-state">No customer records match your search.</td></tr><?php endif; ?>
                    <?php foreach ($customers as $customer): ?>
                        <tr class="<?= (int)$customer['id']===$selectedId?'selected':'' ?>" onclick="window.location='admin-customers.php?<?= e(http_build_query(array_merge($_GET,['customer'=>(int)$customer['id']])) ) ?>'">
                            <td><div class="customer-name-cell"><span class="customer-mini-avatar">♙</span><?= e($customer['full_name']) ?></div></td>
                            <td><?= e($customer['email']) ?></td><td><?= e($customer['contact_number'] ?: '—') ?></td>
                            <td style="text-align:center"><?= (int)$customer['booking_count'] ?></td>
                            <td><?= $customer['last_appointment'] ? e(date('M d, Y', strtotime($customer['last_appointment']))) : '—' ?></td>
                            <td><span class="customer-status <?= $customer['account_status']==='inactive'?'inactive':'' ?>"><?= e(ucfirst($customer['account_status'])) ?></span></td>
                            <td><button class="customer-view" type="button" title="View customer" onclick="event.stopPropagation();window.location='admin-customers.php?<?= e(http_build_query(array_merge($_GET,['customer'=>(int)$customer['id']])) ) ?>'">◎</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                    <div class="customer-pagination"><span>Showing <?= $totalRows ? $offset+1 : 0 ?>–<?= min($offset+$perPage,$totalRows) ?> of <?= number_format($totalRows) ?> customers</span><div class="pagination-links">
                        <?php if ($page>1): ?><a href="<?= e(pageUrl($page-1)) ?>">‹ Previous</a><?php else: ?><span class="disabled">‹ Previous</span><?php endif; ?>
                        <?php for ($p=max(1,$page-1);$p<=min($totalPages,$page+2);$p++): ?><a class="<?= $p===$page?'current':'' ?>" href="<?= e(pageUrl($p)) ?>"><?= $p ?></a><?php endfor; ?>
                        <?php if ($page<$totalPages): ?><a href="<?= e(pageUrl($page+1)) ?>">Next ›</a><?php else: ?><span class="disabled">Next ›</span><?php endif; ?>
                    </div></div>
                    <?php else: ?>
                    <div class="booking-history-panel"><h3 style="margin:0 0 12px">Booking History — <?= e($selectedCustomer['full_name'] ?? 'Select a customer') ?></h3>
                        <?php if ($selectedBookings): ?><div style="overflow-x:auto"><table class="history-table"><thead><tr><th>Appointment</th><th>Service</th><th>Room</th><th>Date &amp; Time</th><th>Guests</th><th>Price</th><th>Status</th></tr></thead><tbody>
                        <?php foreach ($selectedBookings as $booking): ?><tr><td>#<?= (int)$booking['appointment_id'] ?></td><td><?= e($booking['service_name']) ?></td><td><?= e($booking['room_code']) ?></td><td><?= e(date('M d, Y',strtotime($booking['appointment_date']))) ?><br><small><?= e(date('g:i A',strtotime($booking['start_time']))) ?></small></td><td><?= (int)$booking['guest_count'] ?></td><td>₱<?= number_format((float)$booking['total_price'],2) ?></td><td><span class="booking-pill <?= e(bookingStatusClass($booking['status'])) ?>"><?= e($booking['status']) ?></span></td></tr><?php endforeach; ?>
                        </tbody></table></div><?php else: ?><div class="empty-state">No booking history found for this customer.</div><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </section>

                <aside class="customer-detail-card">
                    <div class="customer-detail-head"><span>▣ &nbsp;Customer Details</span><button type="button" title="Close details" onclick="window.location='admin-customers.php'">×</button></div>
                    <?php if ($selectedCustomer): ?>
                    <div class="customer-detail-body">
                        <div class="customer-profile"><div class="customer-big-avatar">●</div><div><h2><?= e($selectedCustomer['full_name']) ?></h2><p><span class="customer-info-icon">✉</span><?= e($selectedCustomer['email']) ?></p><p><span class="customer-info-icon">♧</span><?= e($selectedCustomer['contact_number'] ?: 'No contact number') ?></p><p><span class="customer-info-icon">▦</span>Customer Since: <?= e(date('M d, Y',strtotime($selectedCustomer['created_at']))) ?></p></div></div>
                        <div class="booking-summary"><h3>▣ &nbsp;Booking Summary</h3><div class="summary-line"><span>Total Bookings:</span><strong><?= (int)$selectedCustomer['booking_count'] ?></strong></div><div class="summary-line"><span>Completed:</span><strong><?= $completedCount ?></strong></div><div class="summary-line"><span>Upcoming:</span><strong><?= $upcomingCount ?></strong></div></div>
                        <div class="recent-head"><h3>◷ &nbsp;Recent Appointments</h3><a href="admin-customers.php?<?= e(http_build_query(array_merge($_GET,['tab'=>'history']))) ?>">View All ›</a></div>
                        <?php if ($selectedBookings): foreach (array_slice($selectedBookings,0,3) as $booking): ?><div class="recent-booking"><div class="recent-service-icon">❀</div><div class="recent-booking-info"><strong><?= e($booking['service_name']) ?></strong><small><?= e(date('M d, Y',strtotime($booking['appointment_date']))) ?> • <?= e(date('g:i A',strtotime($booking['start_time']))) ?></small></div><span class="booking-pill <?= e(bookingStatusClass($booking['status'])) ?>"><?= e($booking['status']) ?></span></div><?php endforeach; else: ?><div class="empty-state">No appointments yet.</div><?php endif; ?>
                        <div class="detail-actions"><button type="button" class="btn-edit" onclick='openCustomerModal(<?= json_encode(['id'=>(int)$selectedCustomer['id'],'name'=>$selectedCustomer['full_name'],'email'=>$selectedCustomer['email'],'phone'=>$selectedCustomer['contact_number']], JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>)'>✎ &nbsp;Edit Customer</button>
                        <form method="POST" onsubmit="return confirm('Are you sure you want to <?= $selectedCustomer['account_status']==='active'?'deactivate':'reactivate' ?> this customer account?')"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="customer_id" value="<?= (int)$selectedCustomer['id'] ?>"><input type="hidden" name="action" value="<?= $selectedCustomer['account_status']==='active'?'deactivate_customer':'activate_customer' ?>"><button class="<?= $selectedCustomer['account_status']==='active'?'btn-deactivate':'btn-activate' ?>" type="submit"><?= $selectedCustomer['account_status']==='active'?'⊘ &nbsp;Deactivate':'✓ &nbsp;Reactivate' ?></button></form></div>
                    </div>
                    <?php else: ?><div class="empty-state">Select a customer to view their details.</div><?php endif; ?>
                </aside>
            </div>
        </div>
    </main>
</div>

<div class="customer-modal" id="customerModal" aria-hidden="true"><div class="customer-modal-card" role="dialog" aria-modal="true" aria-labelledby="customerModalTitle"><h2 id="customerModalTitle">Add Customer</h2><form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_customer"><input type="hidden" name="customer_id" id="modalCustomerId" value="0"><div class="customer-form-row"><label for="modalFullName">Full Name</label><input id="modalFullName" name="full_name" maxlength="150" required></div><div class="customer-form-row"><label for="modalEmail">Email Address</label><input id="modalEmail" name="email" type="email" maxlength="150" required></div><div class="customer-form-row"><label for="modalPhone">Contact Number</label><input id="modalPhone" name="contact_number" maxlength="20" placeholder="e.g. 0917 123 4567"></div><div class="modal-actions"><button type="button" class="modal-cancel" onclick="closeCustomerModal()">Cancel</button><button type="submit" class="modal-save">Save Customer</button></div></form></div></div>
<script>
function openCustomerModal(customer=null){
 const modal=document.getElementById('customerModal');
 document.getElementById('customerModalTitle').textContent=customer?'Edit Customer':'Add Customer';
 document.getElementById('modalCustomerId').value=customer?customer.id:0;
 document.getElementById('modalFullName').value=customer?customer.name:'';
 document.getElementById('modalEmail').value=customer?customer.email:'';
 document.getElementById('modalPhone').value=customer?customer.phone:'';
 modal.classList.add('open');modal.setAttribute('aria-hidden','false');
}
function closeCustomerModal(){const modal=document.getElementById('customerModal');modal.classList.remove('open');modal.setAttribute('aria-hidden','true');}
document.getElementById('customerModal').addEventListener('click',e=>{if(e.target.id==='customerModal')closeCustomerModal();});
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeCustomerModal();});
document.getElementById('globalSearch').addEventListener('keydown',e=>{if(e.key==='Enter'){const q=e.target.value.trim();window.location='admin-customers.php?q='+encodeURIComponent(q);}});
</script>
</body>
</html>
