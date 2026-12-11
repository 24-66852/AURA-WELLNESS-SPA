
<?php
session_start();
require_once __DIR__ . "/config/database.php";
// Load the appointment email helper only if it has been created.
$emailHelperPath = __DIR__ . "/includes/send-appointment-email.php";
if (file_exists($emailHelperPath)) {
    require_once $emailHelperPath;
}


if (
    !isset($_SESSION['admin_id']) ||
    ($_SESSION['admin_role'] ?? '') !== 'admin'
) {
    header("Location: admin-login.php");
    exit;
}

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value) {
    return '₱' . number_format((float)$value, 2);
}

function bookingReference($id, $date) {
    return 'AURA-' . date('Ymd', strtotime($date)) . '-' .
        str_pad((string)$id, 3, '0', STR_PAD_LEFT);
}

function statusClass($status) {
    return match (strtolower((string)$status)) {
        'pending' => 'pending',
        'confirmed' => 'confirmed',
        'completed' => 'completed',
        'cancelled', 'rejected' => 'cancelled',
        default => 'other'
    };
}

function queryUrl($changes = []) {
    $query = array_merge($_GET, $changes);

    foreach ($query as $key => $value) {
        if ($value === '' || $value === null || $value === 0 || $value === '0') {
            unset($query[$key]);
        }
    }

    return 'admin-appointments.php' .
        (count($query) ? '?' . http_build_query($query) : '');
}


$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');

$dateFrom = $_GET['from'] ?? $monthStart;
$dateTo = $_GET['to'] ?? $monthEnd;
$search = trim($_GET['search'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');
$filterService = trim($_GET['service'] ?? '');
$filterRoom = trim($_GET['room'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 5;

$allowedStatuses = [
    'Pending',
    'Confirmed',
    'Completed',
    'Cancelled',
    'Rejected'
];

$appointments = [];
$services = [];
$rooms = [];
$selected = null;

$summary = [
    'total' => 0,
    'pending' => 0,
    'confirmed' => 0,
    'completed' => 0,
    'cancelled' => 0
];

$errorMessage = '';
$totalRows = 0;
$totalPages = 1;
$offset = 0;
$selectedId = 0;

try {


    if (
        $_SERVER['REQUEST_METHOD'] === 'POST' &&
        isset($_POST['appointment_id'], $_POST['action'])
    ) {
        $appointmentId = (int)$_POST['appointment_id'];
        $action = $_POST['action'];

        $statusMap = [
            'approve' => 'Confirmed',
            'reject' => 'Rejected',
            'cancel' => 'Cancelled',
            'complete' => 'Completed'
        ];

        if ($appointmentId <= 0 || !isset($statusMap[$action])) {
            throw new Exception("Invalid appointment action.");
        }

        $pdo->beginTransaction();

        $check = $pdo->prepare("
            SELECT appointment_id, status
            FROM appointments
            WHERE appointment_id = :id
            LIMIT 1
        ");

        $check->execute([':id' => $appointmentId]);
        $currentAppointment = $check->fetch(PDO::FETCH_ASSOC);

        if (!$currentAppointment) {
            throw new Exception("Appointment not found.");
        }

        $newStatus = $statusMap[$action];

        if (
            in_array($action, ['approve', 'reject'], true) &&
            $currentAppointment['status'] !== 'Pending'
        ) {
            throw new Exception("Only pending appointments can be approved or rejected.");
        }

        if (
            $action === 'cancel' &&
            in_array($currentAppointment['status'], ['Cancelled', 'Rejected', 'Completed'], true)
        ) {
            throw new Exception("This appointment can no longer be cancelled.");
        }

        $update = $pdo->prepare("
            UPDATE appointments
            SET status = :status
            WHERE appointment_id = :id
        ");

        $update->execute([
            ':status' => $newStatus,
            ':id' => $appointmentId
        ]);

        $pdo->commit();

        // Email the customer only when the admin approves the appointment.
        // The appointment status is committed first, so mail failure will not undo it.
        if ($action === 'approve' && $newStatus === 'Confirmed') {
            try {
                sendAppointmentStatusEmail($pdo, $appointmentId, $newStatus);
                error_log("AURA approval email sent for appointment #" . $appointmentId);
            } catch (Throwable $emailError) {
                error_log("AURA approval email failed for appointment #" . $appointmentId . ": " . $emailError->getMessage());
            }
        }

        $query = $_GET;
        $query['selected'] = $appointmentId;

        header("Location: admin-appointments.php?" . http_build_query($query));
        exit;
    }

    $services = $pdo->query("
        SELECT service_id, service_name
        FROM services
        WHERE active = 1
        ORDER BY service_name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rooms = $pdo->query("
        SELECT room_id, room_code, room_type
        FROM rooms
        WHERE active = 1
        ORDER BY room_code
    ")->fetchAll(PDO::FETCH_ASSOC);

   
    $where = [
        "a.appointment_date BETWEEN :date_from AND :date_to"
    ];

    $params = [
        ':date_from' => $dateFrom,
        ':date_to' => $dateTo
    ];

    if ($search !== '') {
        $where[] = "(
            c.full_name LIKE :search
            OR c.email LIKE :search
            OR s.service_name LIKE :search
            OR CAST(a.appointment_id AS CHAR) LIKE :search
        )";

        $params[':search'] = "%{$search}%";
    }

    if (
        $filterStatus !== '' &&
        in_array($filterStatus, $allowedStatuses, true)
    ) {
        $where[] = "a.status = :status";
        $params[':status'] = $filterStatus;
    }

    if ($filterService !== '') {
        $where[] = "a.service_id = :service";
        $params[':service'] = (int)$filterService;
    }

    if ($filterRoom !== '') {
        $where[] = "a.room_id = :room";
        $params[':room'] = (int)$filterRoom;
    }

    $whereSql = implode(' AND ', $where);

    $baseSql = "
        FROM appointments a
        LEFT JOIN customers c ON a.customer_id = c.id
        LEFT JOIN services s ON a.service_id = s.service_id
        LEFT JOIN rooms r ON a.room_id = r.room_id
    ";

    $summaryStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'Confirmed' THEN 1 ELSE 0 END) AS confirmed,
            SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN status IN ('Cancelled', 'Rejected') THEN 1 ELSE 0 END) AS cancelled
        FROM appointments
        WHERE appointment_date BETWEEN :date_from AND :date_to
    ");

    $summaryStmt->execute([
        ':date_from' => $dateFrom,
        ':date_to' => $dateTo
    ]);

    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: $summary;

  
    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        " . $baseSql . "
        WHERE " . $whereSql
    );

    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    
    $listStmt = $pdo->prepare("
        SELECT
            a.appointment_id,
            a.customer_id,
            a.service_id,
            a.room_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.guest_count,
            a.total_price,
            a.health_declaration,
            a.status,
            a.created_at,
            c.full_name,
            c.email,
            s.service_name,
            r.room_code,
            r.room_type
        " . $baseSql . "
        WHERE " . $whereSql . "
        ORDER BY
            a.appointment_date DESC,
            a.start_time DESC,
            a.appointment_id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ");

    $listStmt->execute($params);
    $appointments = $listStmt->fetchAll(PDO::FETCH_ASSOC);


    $selectedId = isset($_GET['selected'])
        ? (int)$_GET['selected']
        : 0;

    if ($selectedId > 0) {
        $detailStmt = $pdo->prepare("
            SELECT
                a.*,
                c.full_name,
                c.email,
                s.service_name,
                r.room_code,
                r.room_type
            " . $baseSql . "
            WHERE a.appointment_id = :id
            LIMIT 1
        ");

        $detailStmt->execute([':id' => $selectedId]);
        $selected = $detailStmt->fetch(PDO::FETCH_ASSOC);

    } else {
        $selected = $appointments[0] ?? null;
        $selectedId = $selected
            ? (int)$selected['appointment_id']
            : 0;
    }

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $errorMessage = $e->getMessage();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Appointment Management | AURA Wellness &amp; Spa</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

<style>
:root {
    --green: #00482b;
    --deep-green: #003720;
    --green-soft: #e9f1d5;
    --cream: #fffaf5;
    --border: #e9dfd5;
    --text: #18251d;
    --muted: #777d76;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--cream);
    color: var(--text);
    font-family: 'DM Sans', sans-serif;
}

.layout {
    display: flex;
    min-height: 100vh;
}

.sidebar {
    width: 253px;
    min-width: 253px;
    background: linear-gradient(180deg, #00482b, #00351f);
    color: white;
    display: flex;
    flex-direction: column;
    padding: 22px 10px 18px;
    box-shadow: 2px 0 8px rgba(0,0,0,.12);
}

.brand {
    text-align: center;
    padding: 7px 0 18px;
}

.brand-mark {
    font-size: 43px;
    line-height: 1;
    margin-bottom: 5px;
}

.brand h1 {
    font-family: 'Playfair Display', serif;
    font-size: 37px;
    letter-spacing: 3px;
    line-height: 1;
    margin: 0;
    font-weight: 600;
}

.brand p {
    margin: 5px 0 0;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 2px;
}

.portal {
    text-align: center;
    font-size: 17px;
    font-weight: 600;
    margin: 8px 0 27px;
}

.nav {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.nav a {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 12px 17px;
    border-radius: 11px;
    text-decoration: none;
    color: white;
    font-size: 15px;
    font-weight: 500;
    transition: .2s;
}

.nav a:hover,
.nav a.active {
    background: #548c39;
}

.nav-icon {
    width: 23px;
    text-align: center;
    font-size: 21px;
}

.logout {
    margin-top: auto;
    border: 1px solid rgba(255,255,255,.7);
    border-radius: 28px;
    text-align: center;
    padding: 12px;
    color: white;
    text-decoration: none;
    font-weight: 600;
}


.main {
    flex: 1;
    min-width: 0;
}

.topbar {
    height: 77px;
    padding: 0 35px;
    background: rgba(255,252,248,.96);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 28px;
}

.top-search {
    width: min(510px, 45%);
    margin-right: 25px;
    position: relative;
}

.top-search input {
    width: 100%;
    height: 45px;
    border: 1px solid #d8d4cf;
    border-radius: 18px;
    padding: 0 20px 0 48px;
    background: white;
    font-family: inherit;
    font-size: 14px;
}

.top-search span {
    position: absolute;
    left: 17px;
    top: 9px;
    font-size: 21px;
}

.notification {
    font-size: 24px;
}

.admin-user {
    display: flex;
    align-items: center;
    gap: 10px;
    font-weight: 700;
}

.avatar {
    width: 43px;
    height: 43px;
    border-radius: 50%;
    background: var(--deep-green);
    color: white;
    display: grid;
    place-items: center;
    font-size: 22px;
}

.content {
    padding: 0 28px 28px;
}

.hero {
    min-height: 123px;
    margin: 0 -28px 15px;
    padding: 14px 34px;
    display: flex;
    align-items: center;
    background:
        linear-gradient(90deg, rgba(255,250,245,.98) 0%, rgba(255,250,245,.93) 38%, rgba(255,250,245,.12) 100%),
        linear-gradient(120deg, #f6eee3, #e7ead7);
    background-size: cover;
}

.hero h1 {
    color: #073c25;
    font-family: 'Playfair Display', serif;
    font-size: 39px;
    margin: 0 0 3px;
}

.hero p {
    font-size: 17px;
    margin: 0;
}


.summary-row {
    display: grid;
    grid-template-columns: repeat(4, minmax(145px, 1fr)) 1.1fr;
    gap: 15px;
    margin: 18px 0 26px;
    align-items: center;
}

.summary-card {
    min-height: 99px;
    border: 1px solid rgba(0,0,0,.04);
    border-radius: 18px;
    padding: 15px 19px;
    display: flex;
    align-items: center;
    gap: 17px;
    box-shadow: 0 3px 6px rgba(0,0,0,.07);
}

.summary-card.pending {
    background: #fff2d9;
    color: #9a6900;
}

.summary-card.confirmed {
    background: #edf4e2;
    color: #17652d;
}

.summary-card.completed {
    background: #eeece8;
    color: #07502d;
}

.summary-card.cancelled {
    background: #fce8e4;
    color: #bd211d;
}

.summary-icon {
    font-size: 36px;
}

.summary-card strong {
    display: block;
    color: #17251d;
    font-size: 15px;
}

.summary-card b {
    display: block;
    font-size: 35px;
    line-height: 1.1;
    color: #153c25;
}

.create-btn {
    justify-self: end;
    border-radius: 28px;
    padding: 15px 25px;
    background: var(--green);
    color: white;
    font-size: 15px;
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
}


.workspace {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 390px;
    gap: 15px;
    align-items: stretch;
}

.left-panel {
    min-width: 0;
}


.tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 20px;
}

.tab {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    background: #f1f2df;
    border-radius: 25px;
    padding: 11px 17px;
    color: #203729;
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
    white-space: nowrap;
}

.tab.active {
    background: var(--green);
    color: white;
}


.filters {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 22px;
}

.filters input,
.filters select {
    height: 43px;
    border: 1px solid #c9c9c2;
    border-radius: 11px;
    padding: 0 12px;
    background: #fffefa;
    color: #222;
    font-family: inherit;
    font-size: 13px;
    min-width: 130px;
}

.filters input[type="date"] {
    width: 145px;
}

.filter-search {
    flex: 1;
    min-width: 190px;
}

.filter-btn {
    height: 43px;
    border: 1px solid #c9c9c2;
    border-radius: 11px;
    padding: 0 17px;
    background: #fffefa;
    font-family: inherit;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    color: #222;
}

.export-btn {
    margin-left: auto;
}


.table-card,
.details-card {
    background: rgba(255,255,255,.58);
    border: 1px solid var(--border);
    border-radius: 17px;
    overflow: hidden;
    box-shadow: 0 3px 9px rgba(50,35,20,.08);
}

table {
    width: 100%;
    border-collapse: collapse;
}

th {
    background: #faf8f3;
    font-size: 12px;
    text-align: left;
    padding: 15px 10px;
    white-space: nowrap;
}

td {
    padding: 13px 10px;
    border-top: 1px solid #ebe5dc;
    font-size: 12px;
    vertical-align: middle;
}

tbody tr {
    transition: .15s;
}

tbody tr:hover {
    background: #f4f5e7;
}

tbody tr.selected {
    background: #edf1d9;
}

.checkbox-cell {
    width: 38px;
    text-align: center;
}

.checkbox-cell input {
    width: 17px;
    height: 17px;
    accent-color: var(--green);
}

.ref {
    font-weight: 700;
    white-space: nowrap;
}

.customer {
    font-weight: 600;
    min-width: 105px;
}

.service {
    min-width: 95px;
}

.datetime {
    min-width: 120px;
    line-height: 1.45;
}

.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 7px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

.status-pill.pending {
    background: #ffedc2;
    color: #805000;
}

.status-pill.confirmed {
    background: #e4f0d5;
    color: #17612b;
}

.status-pill.completed {
    background: #e9e9e7;
    color: #475b54;
}

.status-pill.cancelled,
.status-pill.rejected {
    background: #ffe3df;
    color: #b42318;
}

.status-pill.other {
    background: #eee;
    color: #555;
}

.actions {
    display: flex;
    gap: 5px;
}

.icon-btn {
    width: 35px;
    height: 32px;
    display: inline-grid;
    place-items: center;
    border: 1px solid #9eaaa2;
    background: #fffefa;
    color: #073c25;
    border-radius: 9px;
    text-decoration: none;
    font-size: 16px;
}

.pagination {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 17px;
    border-top: 1px solid var(--border);
    font-size: 13px;
    color: #555;
}

.pages {
    display: flex;
    align-items: center;
    gap: 7px;
}

.pages a {
    color: #222;
    text-decoration: none;
    padding: 8px 11px;
    border-radius: 8px;
    font-weight: 700;
}

.pages a.current {
    background: var(--green);
    color: white;
}


.details-card {
    padding: 17px 15px;
    align-self: stretch;
}

.details-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 16px;
}

.details-heading h2 {
    margin: 0;
    color: #073c25;
    font-family: 'Playfair Display', serif;
    font-size: 21px;
}

.close-btn {
    color: #111;
    text-decoration: none;
    font-size: 24px;
}

.detail-badges {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 12px;
}

.reference-badge {
    background: #eaf1d7;
    border-radius: 10px;
    padding: 8px 10px;
    font-size: 13px;
    font-weight: 700;
    color: #173b25;
    overflow-wrap: anywhere;
}

.detail-line {
    display: grid;
    grid-template-columns: 24px 1fr 1fr;
    gap: 8px;
    align-items: start;
    padding: 7px 2px;
    border-bottom: 1px solid #e9e4dc;
    font-size: 12px;
}

.detail-line .ico {
    color: #07502d;
    font-size: 16px;
}

.detail-line strong {
    font-weight: 700;
}

.detail-line span:last-child {
    overflow-wrap: anywhere;
}

.detail-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 9px;
    margin-top: 17px;
}

.action-form {
    margin: 0;
}

.action-button {
    width: 100%;
    min-height: 40px;
    border-radius: 12px;
    border: 1px solid #789287;
    background: transparent;
    color: #063d25;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}

.action-button.approve {
    background: var(--green);
    border-color: var(--green);
    color: white;
}

.action-button.reject {
    color: #c3201b;
    border-color: #dc3430;
    background: #fff5f2;
}

.action-button:disabled {
    opacity: .45;
    cursor: not-allowed;
}

.empty {
    padding: 35px 15px;
    text-align: center;
    color: #777;
}

.error-message {
    padding: 12px 16px;
    margin: 12px 0;
    border: 1px solid #e7aaa3;
    background: #fff0ed;
    color: #a52218;
    border-radius: 10px;
    font-size: 13px;
}

@media(max-width: 1250px) {
    .workspace {
        grid-template-columns: minmax(0, 1fr) 340px;
    }

    .summary-row {
        grid-template-columns: repeat(4, minmax(130px, 1fr));
    }

    .create-btn {
        grid-column: 1 / -1;
    }
}

@media(max-width: 1000px) {
    .sidebar {
        width: 76px;
        min-width: 76px;
    }

    .brand h1 {
        font-size: 18px;
    }

    .brand-mark,
    .brand p,
    .portal,
    .nav a span:not(.nav-icon),
    .logout span {
        display: none;
    }

    .nav a {
        justify-content: center;
        padding: 13px 5px;
    }

    .workspace {
        grid-template-columns: 1fr;
    }

    .details-card {
        max-width: none;
    }
}

@media(max-width: 650px) {
    .content {
        padding: 0 12px 20px;
    }

    .hero {
        margin-left: -12px;
        margin-right: -12px;
        padding: 20px;
    }

    .hero h1 {
        font-size: 29px;
    }

    .summary-row {
        grid-template-columns: repeat(2, 1fr);
    }

    .topbar {
        padding: 0 12px;
    }

    .top-search {
        display: none;
    }

    .filters input,
    .filters select {
        flex: 1;
    }

    .pagination {
        flex-direction: column;
        gap: 10px;
    }
}


.page-navigation {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin: 20px 0;
}

.page-navigation a {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 18px;
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    text-decoration: none;
    color: #555;
    background: #fff;
    font-weight: 600;
    transition: 0.2s;
}

.page-navigation a:hover,
.page-navigation a.active {
    background: #eaf5f1;
    color: #24745b;
    border-color: #24745b;
}

.nav-page-icon {
    font-size: 18px;
}


</style>
</style>
</head>

<body>
<div class="layout">

    <aside class="sidebar">

        <div class="brand">
            <div class="brand-mark">♧</div>
            <h1>AURA</h1>
            <p>WELLNESS &amp; SPA</p>
        </div>

        <div class="portal">Admin Portal</div>

        <nav class="nav">
            <a href="admin-dashboard.php">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="admin-appointments.php" class="active">
                <span class="nav-icon">▦</span>
                <span>Appointments</span>
            </a>

            <a href="admin-calendar.php">
    <span class="nav-icon">▦</span>
    <span>Calendar</span>
</a>

            <a href="admin-customers.php">
                <span class="nav-icon">♧</span>
                <span>Customers</span>
            </a>

            <a href="admin-rooms.php">
                <span class="nav-icon">◇</span>
                <span>Rooms &amp; Services</span>
            </a>

            <a href="admin-therapists.php">
                <span class="nav-icon">♙</span>
                <span>Therapists</span>
            </a>

            <a href="admin-soundscapes.php">
                <span class="nav-icon">♫</span>
                <span>Spa Soundscapes</span>
            </a>

            <a href="admin-reports.php">
                <span class="nav-icon">▥</span>
                <span>Reports &amp; Analytics</span>
            </a>

            <a href="admin-settings.php">
                <span class="nav-icon">⚙</span>
                <span>System Settings</span>
            </a>
        </nav>

        <a class="logout" href="admin-logout.php">
            ⇥ &nbsp; Log Out
        </a>

    </aside>

    <main class="main">

        <header class="topbar">

            <form class="top-search" method="GET">
                <span>⌕</span>

                <input
                    type="text"
                    name="search"
                    placeholder="Search appointment (name, reference no., or service)..."
                    value="<?= h($search) ?>"
                >
            </form>

            <div class="notification">♧</div>

            <div class="admin-user">
                <div class="avatar">♟</div>
                Admin⌄
            </div>

        </header>

        <div class="content">

            <section class="hero">
                <div>
                    <h1>Appointment Management</h1>
                    <p>View, approve, manage, and update appointment requests.</p>
                </div>
            </section>
            <nav class="page-navigation">
    <a href="admin-calendar.php">
        <span class="nav-page-icon">▦</span>
        Calendar
    </a>

    <a href="admin-appointments.php" class="active">
        <span class="nav-page-icon">☷</span>
        Appointment Management
    </a>

    <?php if ($selected): ?>
        <a href="admin-appointment-details.php?id=<?= (int)$selected['appointment_id'] ?>">
            <span class="nav-page-icon">◉</span>
            Appointment Details
        </a>
    <?php endif; ?>
</nav>
            <?php if ($errorMessage !== ''): ?>
                <div class="error-message">
                    <?= h($errorMessage) ?>
                </div>
            <?php endif; ?>

            <section class="summary-row">

                <div class="summary-card pending">
                    <div class="summary-icon">◷</div>
                    <div>
                        <strong>Pending Requests</strong>
                        <b><?= (int)($summary['pending'] ?? 0) ?></b>
                    </div>
                </div>

                <div class="summary-card confirmed">
                    <div class="summary-icon">✓</div>
                    <div>
                        <strong>Confirmed</strong>
                        <b><?= (int)($summary['confirmed'] ?? 0) ?></b>
                    </div>
                </div>

                <div class="summary-card completed">
                    <div class="summary-icon">▦</div>
                    <div>
                        <strong>Completed</strong>
                        <b><?= (int)($summary['completed'] ?? 0) ?></b>
                    </div>
                </div>

                <div class="summary-card cancelled">
                    <div class="summary-icon">⊗</div>
                    <div>
                        <strong>Cancelled</strong>
                        <b><?= (int)($summary['cancelled'] ?? 0) ?></b>
                    </div>
                </div>

                <a class="create-btn" href="admin-create-appointment.php">
                    ＋ &nbsp; Create Appointment
                </a>

            </section>

            <section class="workspace">

                <div class="left-panel">

                    <!-- STATUS TABS -->
                    <div class="tabs">

                        <a
                            class="tab <?= $filterStatus === '' ? 'active' : '' ?>"
                            href="<?= h(queryUrl(['status' => '', 'page' => 1])) ?>"
                        >
                            ☷ All Appointments (<?= (int)($summary['total'] ?? 0) ?>)
                        </a>

                        <a
                            class="tab <?= $filterStatus === 'Pending' ? 'active' : '' ?>"
                            href="<?= h(queryUrl(['status' => 'Pending', 'page' => 1])) ?>"
                        >
                            ◷ Pending (<?= (int)($summary['pending'] ?? 0) ?>)
                        </a>

                        <a
                            class="tab <?= $filterStatus === 'Confirmed' ? 'active' : '' ?>"
                            href="<?= h(queryUrl(['status' => 'Confirmed', 'page' => 1])) ?>"
                        >
                            ✓ Confirmed (<?= (int)($summary['confirmed'] ?? 0) ?>)
                        </a>

                        <a
                            class="tab <?= $filterStatus === 'Completed' ? 'active' : '' ?>"
                            href="<?= h(queryUrl(['status' => 'Completed', 'page' => 1])) ?>"
                        >
                            ▦ Completed (<?= (int)($summary['completed'] ?? 0) ?>)
                        </a>

                        <a
                            class="tab <?= $filterStatus === 'Cancelled' ? 'active' : '' ?>"
                            href="<?= h(queryUrl(['status' => 'Cancelled', 'page' => 1])) ?>"
                        >
                            ⊗ Cancelled (<?= (int)($summary['cancelled'] ?? 0) ?>)
                        </a>

                    </div>

                    <!-- FILTERS -->
                    <form class="filters" method="GET">

                        <input
                            type="hidden"
                            name="search"
                            value="<?= h($search) ?>"
                        >

                        <input
                            type="date"
                            name="from"
                            value="<?= h($dateFrom) ?>"
                        >

                        <input
                            type="date"
                            name="to"
                            value="<?= h($dateTo) ?>"
                        >

                        <select name="service">
                            <option value="">All Services</option>

                            <?php foreach ($services as $service): ?>
                                <option
                                    value="<?= (int)$service['service_id'] ?>"
                                    <?= $filterService == $service['service_id'] ? 'selected' : '' ?>
                                >
                                    <?= h($service['service_name']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>

                        <select name="room">
                            <option value="">All Rooms</option>

                            <?php foreach ($rooms as $room): ?>
                                <option
                                    value="<?= (int)$room['room_id'] ?>"
                                    <?= $filterRoom == $room['room_id'] ? 'selected' : '' ?>
                                >
                                    <?= h($room['room_code']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>

                        <?php if ($filterStatus !== ''): ?>
                            <input
                                type="hidden"
                                name="status"
                                value="<?= h($filterStatus) ?>"
                            >
                        <?php endif; ?>

                        <button class="filter-btn" type="submit">
                            Apply
                        </button>

                        <a
                            class="filter-btn"
                            href="admin-appointments.php"
                        >
                            Reset
                        </a>

                        <button
                            class="filter-btn export-btn"
                            type="button"
                            onclick="exportTable()"
                        >
                            ↓ Export
                        </button>

                    </form>

                    <!-- APPOINTMENTS TABLE -->
                    <div class="table-card">

                        <div style="overflow-x:auto">

                            <table id="appointmentsTable">

                                <thead>
                                    <tr>
                                        <th class="checkbox-cell">
                                            <input
                                                type="checkbox"
                                                onclick="toggleAll(this)"
                                            >
                                        </th>
                                        <th>Reference No.</th>
                                        <th>Customer</th>
                                        <th>Service</th>
                                        <th>Room</th>
                                        <th>Date &amp; Time</th>
                                        <th>Guests</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>

                                <tbody>

                                <?php if (!empty($appointments)): ?>

                                    <?php foreach ($appointments as $item): ?>

                                        <?php
                                            $id = (int)$item['appointment_id'];

                                            $reference = bookingReference(
                                                $id,
                                                $item['appointment_date']
                                            );

                                            $isSelected = $selectedId === $id;
                                            $room = $item['room_code'] ?? '—';
                                        ?>

                                        <tr class="<?= $isSelected ? 'selected' : '' ?>">

                                            <td class="checkbox-cell">
                                                <input
                                                    type="checkbox"
                                                    class="row-check"
                                                >
                                            </td>

                                            <td class="ref">
                                                <?= h($reference) ?>
                                            </td>

                                            <td class="customer">
                                                <?= h($item['full_name'] ?? 'Unknown Customer') ?>
                                            </td>

                                            <td class="service">
                                                <?= h($item['service_name'] ?? '—') ?>
                                            </td>

                                            <td>
                                                <?= h($room) ?>
                                            </td>

                                            <td class="datetime">
                                                <?= h(date('M d, Y', strtotime($item['appointment_date']))) ?>
                                                <br>
                                                <?= h(date('g:i A', strtotime($item['start_time']))) ?>
                                                –
                                                <?= h(date('g:i A', strtotime($item['end_time']))) ?>
                                            </td>

                                            <td>
                                                <?= (int)$item['guest_count'] ?>
                                            </td>

                                            <td>
                                                <span class="status-pill <?= h(statusClass($item['status'])) ?>">
                                                    <?= h($item['status']) ?>
                                                </span>
                                            </td>

                                            <td>
                                                <div class="actions">

                                                    <a
                                                        class="icon-btn"
                                                        title="View appointment details"
                                                        href="<?= h(queryUrl(['selected' => $id])) ?>"
                                                    >
                                                        ◉
                                                    </a>

                                                    <a
                                                        class="icon-btn"
                                                        title="Open full details page"
                                                        href="admin-appointment-details.php?id=<?= $id ?>"
                                                    >
                                                        •••
                                                    </a>

                                                </div>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php else: ?>

                                    <tr>
                                        <td colspan="9" class="empty">
                                            No appointments found for the selected filters.
                                        </td>
                                    </tr>

                                <?php endif; ?>

                                </tbody>

                            </table>

                        </div>

                        <!-- PAGINATION -->
                        <div class="pagination">

                            <span>
                                Showing
                                <?= $totalRows > 0 ? $offset + 1 : 0 ?>
                                –
                                <?= min($offset + $perPage, $totalRows) ?>
                                of
                                <?= (int)$totalRows ?>
                                appointments
                            </span>

                            <div class="pages">

                                <?php if ($page > 1): ?>
                                    <a href="<?= h(queryUrl(['page' => $page - 1])) ?>">
                                        ‹
                                    </a>
                                <?php endif; ?>

                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                                    <a
                                        class="<?= $page === $i ? 'current' : '' ?>"
                                        href="<?= h(queryUrl(['page' => $i])) ?>"
                                    >
                                        <?= $i ?>
                                    </a>

                                <?php endfor; ?>

                                <?php if ($page < $totalPages): ?>
                                    <a href="<?= h(queryUrl(['page' => $page + 1])) ?>">
                                        ›
                                    </a>
                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                </div>

                <!-- RIGHT SIDE APPOINTMENT DETAILS -->
                <aside class="details-card">

                    <div class="details-heading">

                        <h2>▦ &nbsp; Appointment Details</h2>

                        <?php if ($selected): ?>
                            <a
                                class="close-btn"
                                href="<?= h(queryUrl(['selected' => 0])) ?>"
                            >
                                ×
                            </a>
                        <?php endif; ?>

                    </div>

                    <?php if ($selected): ?>

                        <div class="detail-badges">

                            <span class="reference-badge">
                                ◈
                                <?= h(bookingReference(
                                    $selected['appointment_id'],
                                    $selected['appointment_date']
                                )) ?>
                            </span>

                            <span class="status-pill <?= h(statusClass($selected['status'])) ?>">
                                ◷ <?= h($selected['status']) ?>
                            </span>

                        </div>

                        <div class="detail-line">
                            <span class="ico">♙</span>
                            <strong>Customer:</strong>
                            <span><?= h($selected['full_name'] ?? 'Unknown Customer') ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">♧</span>
                            <strong>Service:</strong>
                            <span><?= h($selected['service_name'] ?? '—') ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">♧</span>
                            <strong>Number of Guests:</strong>
                            <span><?= (int)$selected['guest_count'] ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▤</span>
                            <strong>Room:</strong>
                            <span><?= h($selected['room_code'] ?? '—') ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▦</span>
                            <strong>Appointment Date:</strong>
                            <span>
                                <?= h(date('M d, Y', strtotime($selected['appointment_date']))) ?>
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">◷</span>
                            <strong>Appointment Time:</strong>
                            <span>
                                <?= h(date('g:i A', strtotime($selected['start_time']))) ?>
                                –
                                <?= h(date('g:i A', strtotime($selected['end_time']))) ?>
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">♫</span>
                            <strong>Spa Soundscape:</strong>
                            <span>See booking preferences</span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">◖</span>
                            <strong>Volume:</strong>
                            <span>See booking preferences</span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▤</span>
                            <strong>Additional Requests:</strong>
                            <span>
                                <?= h($selected['health_declaration'] ?: 'None') ?>
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">₱</span>
                            <strong>Total Price:</strong>
                            <span>
                                <?= money($selected['total_price']) ?>
                            </span>
                        </div>

                        <!-- ACTION BUTTONS -->
                        <div class="detail-actions">

                            <!-- APPROVE -->
                            <form
                                class="action-form"
                                method="POST"
                                onsubmit="return confirm('Approve this booking?')"
                            >
                                <input
                                    type="hidden"
                                    name="appointment_id"
                                    value="<?= (int)$selected['appointment_id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="approve"
                                >

                                <button
                                    type="submit"
                                    class="action-button approve"
                                    <?= $selected['status'] !== 'Pending' ? 'disabled' : '' ?>
                                >
                                    ✓ &nbsp; Approve Booking
                                </button>
                            </form>

                            <!-- REJECT -->
                            <form
                                class="action-form"
                                method="POST"
                                onsubmit="return confirm('Reject this booking?')"
                            >
                                <input
                                    type="hidden"
                                    name="appointment_id"
                                    value="<?= (int)$selected['appointment_id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="reject"
                                >

                                <button
                                    type="submit"
                                    class="action-button reject"
                                    <?= $selected['status'] !== 'Pending' ? 'disabled' : '' ?>
                                >
                                    × &nbsp; Reject Request
                                </button>
                            </form>

                            <!-- RESCHEDULE -->
                            <a
                                class="action-button"
                                style="display:grid;place-items:center;text-decoration:none"
                                href="admin-appointment-details.php?id=<?= (int)$selected['appointment_id'] ?>"
                            >
                                ▦ &nbsp; Reschedule
                            </a>

                            <!-- CANCEL -->
                            <form
                                class="action-form"
                                method="POST"
                                onsubmit="return confirm('Cancel this booking?')"
                            >
                                <input
                                    type="hidden"
                                    name="appointment_id"
                                    value="<?= (int)$selected['appointment_id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="cancel"
                                >

                                <button
                                    type="submit"
                                    class="action-button"
                                    <?= in_array(
                                        $selected['status'],
                                        ['Cancelled', 'Rejected', 'Completed'],
                                        true
                                    ) ? 'disabled' : '' ?>
                                >
                                    ⊘ &nbsp; Cancel Booking
                                </button>
                            </form>

                        </div>

                        <p style="font-size:11px;color:#777;margin-top:13px">
                            Approving a pending booking changes its status to Confirmed.
                            The updated status will appear in the appointment table.
                        </p>

                    <?php else: ?>

                        <div class="empty">
                            Select an appointment from the table to view its details.
                        </div>

                    <?php endif; ?>

                </aside>

            </section>

        </div>

    </main>

</div>

<script>
function toggleAll(source) {
    document.querySelectorAll('.row-check').forEach(function(box) {
        box.checked = source.checked;
    });
}

function exportTable() {
    const table = document.getElementById('appointmentsTable');

    if (!table) {
        return;
    }

    const rows = Array.from(table.querySelectorAll('tr'));

    const csv = rows.map(row => {
        return Array.from(row.querySelectorAll('th, td'))
            .slice(1, 8)
            .map(cell =>
                '"' + cell.innerText
                    .replace(/"/g, '""')
                    .replace(/\n/g, ' ')
                    .trim() + '"'
            )
            .join(',');
    }).join('\n');

    const blob = new Blob(
        [csv],
        {type: 'text/csv;charset=utf-8;'}
    );

    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);

    link.href = url;
    link.download = 'aura-appointments.csv';
    link.click();

    URL.revokeObjectURL(url);
}
</script>

</body>
</html>
