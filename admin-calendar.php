
<?php
session_start();
require_once __DIR__ . "/config/database.php";

/* ADMIN ACCESS */
if (
    !isset($_SESSION['admin_id']) ||
    ($_SESSION['admin_role'] ?? '') !== 'admin'
) {
    header("Location: admin-login.php");
    exit;
}

/* HELPERS */
function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string {
    return '₱' . number_format((float)$value, 2);
}

function bookingReference($id, $date): string {
    return 'AURA-' . date('Ymd', strtotime($date)) . '-' .
        str_pad((string)$id, 3, '0', STR_PAD_LEFT);
}

function statusClass($status): string {
    return match (strtolower((string)$status)) {
        'pending' => 'pending',
        'confirmed' => 'confirmed',
        'completed' => 'completed',
        'cancelled', 'rejected' => 'cancelled',
        default => 'other'
    };
}

function hasColumn(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function optionalValue(array $row, array $possibleColumns, string $fallback = '—'): string {
    foreach ($possibleColumns as $column) {
        if (isset($row[$column]) && $row[$column] !== '') {
            return (string)$row[$column];
        }
    }
    return $fallback;
}

/* CALENDAR SETTINGS */
$today = date('Y-m-d');
$selectedDate = $_GET['date'] ?? $today;

$dateObject = DateTime::createFromFormat('Y-m-d', $selectedDate);
if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = $today;
    $dateObject = new DateTime($today);
}

$view = $_GET['view'] ?? 'day';
if (!in_array($view, ['day', 'week', 'month'], true)) {
    $view = 'day';
}

$selectedId = (int)($_GET['selected'] ?? 0);

$previousDate = clone $dateObject;
$nextDate = clone $dateObject;

if ($view === 'week') {
    $previousDate->modify('-7 days');
    $nextDate->modify('+7 days');
} elseif ($view === 'month') {
    $previousDate->modify('-1 month');
    $nextDate->modify('+1 month');
} else {
    $previousDate->modify('-1 day');
    $nextDate->modify('+1 day');
}

$previousUrl = 'admin-calendar.php?' . http_build_query([
    'view' => $view,
    'date' => $previousDate->format('Y-m-d')
]);

$nextUrl = 'admin-calendar.php?' . http_build_query([
    'view' => $view,
    'date' => $nextDate->format('Y-m-d')
]);

/* DATE RANGE */
if ($view === 'week') {
    $rangeStart = clone $dateObject;
    $rangeStart->modify('monday this week');
    $rangeEnd = clone $rangeStart;
    $rangeEnd->modify('+6 days');
} elseif ($view === 'month') {
    $rangeStart = new DateTime($dateObject->format('Y-m-01'));
    $rangeEnd = new DateTime($dateObject->format('Y-m-t'));
} else {
    $rangeStart = clone $dateObject;
    $rangeEnd = clone $dateObject;
}

$rangeStartString = $rangeStart->format('Y-m-d');
$rangeEndString = $rangeEnd->format('Y-m-d');

$errorMessage = '';
$rooms = [];
$appointments = [];
$selected = null;

try {
    /* APPOINTMENT ACTIONS */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $appointmentId = (int)($_POST['appointment_id'] ?? 0);
        $action = $_POST['action'] ?? '';

        $statusMap = [
            'approve' => 'Confirmed',
            'reject' => 'Rejected'
        ];

        if ($appointmentId > 0 && isset($statusMap[$action])) {
            $stmt = $pdo->prepare("
                UPDATE appointments
                SET status = :status
                WHERE appointment_id = :id
                  AND status = 'Pending'
            ");

            $stmt->execute([
                ':status' => $statusMap[$action],
                ':id' => $appointmentId
            ]);
        }

        $redirectDate = $_POST['calendar_date'] ?? $selectedDate;
        $redirectView = $_POST['calendar_view'] ?? $view;

        header('Location: admin-calendar.php?' . http_build_query([
            'date' => $redirectDate,
            'view' => $redirectView,
            'selected' => $appointmentId
        ]));
        exit;
    }

    /* GET ACTIVE ROOMS */
    $rooms = $pdo->query("
        SELECT room_id, room_code, room_type
        FROM rooms
        WHERE active = 1
        ORDER BY room_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    /* GET APPOINTMENTS */
    $stmt = $pdo->prepare("
        SELECT
            a.*,
            c.full_name,
            c.email,
            s.service_name,
            r.room_code,
            r.room_type
        FROM appointments a
        LEFT JOIN customers c ON a.customer_id = c.id
        LEFT JOIN services s ON a.service_id = s.service_id
        LEFT JOIN rooms r ON a.room_id = r.room_id
        WHERE a.appointment_date BETWEEN :start_date AND :end_date
        ORDER BY a.appointment_date, a.start_time
    ");

    $stmt->execute([
        ':start_date' => $rangeStartString,
        ':end_date' => $rangeEndString
    ]);

    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* SELECTED APPOINTMENT */
    if ($selectedId > 0) {
        $detailStmt = $pdo->prepare("
            SELECT
                a.*,
                c.full_name,
                c.email,
                s.service_name,
                r.room_code,
                r.room_type
            FROM appointments a
            LEFT JOIN customers c ON a.customer_id = c.id
            LEFT JOIN services s ON a.service_id = s.service_id
            LEFT JOIN rooms r ON a.room_id = r.room_id
            WHERE a.appointment_id = :id
            LIMIT 1
        ");

        $detailStmt->execute([':id' => $selectedId]);
        $selected = $detailStmt->fetch(PDO::FETCH_ASSOC);
    }

    /* DEFAULT SELECTED APPOINTMENT FOR DAY VIEW */
    if (!$selected && $view === 'day') {
        foreach ($appointments as $appointment) {
            if ($appointment['appointment_date'] === $selectedDate) {
                $selected = $appointment;
                break;
            }
        }
    }

} catch (PDOException $e) {
    $errorMessage = 'Unable to load calendar data. Please check your database tables and column names.';
}

/* TIME HELPERS */
function timeToMinutes($time): int {
    $parts = explode(':', (string)$time);
    return ((int)($parts[0] ?? 0) * 60) + (int)($parts[1] ?? 0);
}

function appointmentPosition($start, $end): array {
    $dayStart = 9 * 60;
    $dayEnd = 21 * 60;
    $totalMinutes = $dayEnd - $dayStart;

    $startMinutes = timeToMinutes($start);
    $endMinutes = timeToMinutes($end);

    $left = (($startMinutes - $dayStart) / $totalMinutes) * 100;
    $width = (($endMinutes - $startMinutes) / $totalMinutes) * 100;

    $left = max(0, min(100, $left));
    $width = max(1, min(100 - $left, $width));

    return [$left, $width];
}

function formatTime($time): string {
    return date('g:i A', strtotime($time));
}

function roomLabel($type): string {
    $type = strtolower((string)$type);

    if (str_contains($type, 'couple')) return 'Couples Suite';
    if (str_contains($type, 'family')) return 'Family Lounge';

    return 'Single Room';
}

function appointmentsForRoomAndDate(array $appointments, $roomId, $date): array {
    return array_values(array_filter($appointments, function ($item) use ($roomId, $date) {
        return (int)$item['room_id'] === (int)$roomId
            && $item['appointment_date'] === $date;
    }));
}

$hours = range(9, 20);

$dayAppointments = array_values(array_filter($appointments, function ($item) use ($selectedDate) {
    return $item['appointment_date'] === $selectedDate;
}));

$pendingCount = count(array_filter($appointments, fn($a) => $a['status'] === 'Pending'));
$confirmedCount = count(array_filter($appointments, fn($a) => $a['status'] === 'Confirmed'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Appointment Calendar | AURA Wellness & Spa</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

<style>
:root {
    --green: #00452a;
    --deep-green: #00351f;
    --light-green: #e9f2d9;
    --cream: #fffaf5;
    --border: #e7dfd5;
    --text: #17251d;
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

/* SIDEBAR */
.sidebar {
    width: 253px;
    min-width: 253px;
    background: linear-gradient(180deg, #00482b, #00351f);
    color: white;
    display: flex;
    flex-direction: column;
    padding: 20px 10px 18px;
}

.brand {
    text-align: center;
    padding: 5px 0 17px;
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
    margin: 0;
    line-height: 1;
}

.brand p {
    margin: 6px 0 0;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 2px;
}

.portal {
    text-align: center;
    font-size: 17px;
    font-weight: 600;
    margin: 10px 0 28px;
}

.nav {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.nav a {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 12px 15px;
    border-radius: 11px;
    text-decoration: none;
    color: white;
    font-size: 14px;
    font-weight: 600;
    transition: .2s;
}

.nav a:hover,
.nav a.active {
    background: #548c39;
}

.nav-icon {
    width: 25px;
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

/* MAIN */
.main {
    flex: 1;
    min-width: 0;
}

.topbar {
    height: 74px;
    padding: 0 30px;
    background: rgba(255,252,248,.97);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 25px;
}

.top-search {
    width: min(490px, 48%);
    position: relative;
}

.top-search input {
    width: 100%;
    height: 44px;
    border: 1px solid #d8d4cf;
    border-radius: 17px;
    padding: 0 18px 0 45px;
    background: white;
    font-family: inherit;
    font-size: 14px;
}

.top-search span {
    position: absolute;
    left: 15px;
    top: 8px;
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
    width: 42px;
    height: 42px;
    border-radius: 50%;
    background: var(--deep-green);
    color: white;
    display: grid;
    place-items: center;
    font-size: 20px;
}

/* HERO */
.content {
    padding: 0 22px 28px;
}

.hero {
    min-height: 125px;
    margin: 0 -22px 15px;
    padding: 18px 32px;
    display: flex;
    align-items: center;
    background:
        linear-gradient(90deg, rgba(255,250,245,.98) 0%, rgba(255,250,245,.88) 45%, rgba(255,250,245,.10) 100%),
        linear-gradient(120deg, #f6eee3, #e5ead7);
    background-size: cover;
}

.hero h1 {
    color: #073c25;
    font-family: 'Playfair Display', serif;
    font-size: 38px;
    margin: 0 0 4px;
}

.hero p {
    font-size: 16px;
    margin: 0;
}

/* TOOLBAR */
.calendar-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    flex-wrap: wrap;
    background: rgba(255,255,255,.55);
    border: 1px solid var(--border);
    border-radius: 18px;
    padding: 13px;
    margin-bottom: 17px;
}

.view-tabs {
    display: flex;
    border: 1px solid #c9d0c8;
    border-radius: 25px;
    overflow: hidden;
}

.view-tabs a {
    min-width: 95px;
    text-align: center;
    padding: 11px 20px;
    text-decoration: none;
    color: #1b2a20;
    font-weight: 700;
}

.view-tabs a.active {
    background: var(--green);
    color: white;
    border-radius: 25px;
}

.date-navigation {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
}

.date-navigation a {
    width: 44px;
    height: 44px;
    display: grid;
    place-items: center;
    text-decoration: none;
    color: var(--green);
    background: white;
    border: 1px solid #b9c5bd;
    border-radius: 12px;
    font-size: 24px;
}

.date-picker {
    height: 44px;
    border: 1px solid #b9c5bd;
    border-radius: 12px;
    padding: 0 12px;
    background: white;
    font-family: inherit;
    font-size: 14px;
    font-weight: 700;
    color: #1b2a20;
}

.create-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    padding: 13px 22px;
    border-radius: 28px;
    background: var(--green);
    color: white;
    text-decoration: none;
    font-weight: 700;
    white-space: nowrap;
}

.create-btn:hover {
    background: #00613a;
}

/* WORKSPACE */
.workspace {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 330px;
    gap: 12px;
    align-items: start;
}

.calendar-panel {
    min-width: 0;
    background: rgba(255,255,255,.48);
    border: 1px solid var(--border);
    border-radius: 17px;
    overflow: hidden;
}

.calendar-scroll {
    width: 100%;
    overflow-x: auto;
}

.schedule {
    min-width: 850px;
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}

.schedule th,
.schedule td {
    border-right: 1px solid #deded8;
    border-bottom: 1px solid #deded8;
}

.schedule thead th {
    height: 46px;
    background: #faf8f3;
    color: #18251d;
    font-size: 12px;
    font-weight: 800;
    text-align: center;
    white-space: nowrap;
}

.schedule thead th:first-child {
    width: 120px;
    text-align: left;
    padding-left: 12px;
}

.schedule tbody th {
    width: 120px;
    background: #edf1d9;
    text-align: left;
    padding: 10px;
    vertical-align: middle;
}

.room-code {
    display: block;
    font-size: 17px;
    font-weight: 800;
    color: #16291d;
}

.room-type {
    display: block;
    font-size: 11px;
    font-weight: 500;
    margin-top: 2px;
}

.schedule tbody td {
    height: 88px;
    position: relative;
    background-image: linear-gradient(to right, rgba(0,0,0,.025) 1px, transparent 1px);
    background-size: 100% 100%;
}

.appointment-block {
    position: absolute;
    top: 6px;
    bottom: 6px;
    min-width: 75px;
    padding: 7px 6px;
    border-radius: 10px;
    text-decoration: none;
    color: #17251d;
    font-size: 10px;
    line-height: 1.35;
    overflow: hidden;
    z-index: 2;
    border: 1px solid transparent;
}

.appointment-block.pending {
    background: #ffedc2;
    border-color: #ffd36d;
}

.appointment-block.confirmed {
    background: #e4f0d5;
    border-color: #c4dda3;
}

.appointment-block.completed {
    background: #e9e9e7;
    border-color: #d0d0ce;
}

.appointment-block.cancelled {
    background: #ffe3df;
    border-color: #f1b8b0;
}

.appointment-block:hover {
    filter: brightness(.97);
    box-shadow: 0 3px 8px rgba(0,0,0,.12);
    z-index: 5;
}

.block-name {
    display: block;
    font-weight: 800;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.block-service {
    display: block;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.block-time {
    display: block;
    font-weight: 600;
    white-space: nowrap;
}

.cleaning-block {
    position: absolute;
    top: 6px;
    bottom: 6px;
    background: #e7e7e7;
    border: 1px solid #d3d3d3;
    border-radius: 9px;
    padding: 8px 4px;
    text-align: center;
    font-size: 10px;
    line-height: 1.4;
    color: #424b46;
    overflow: hidden;
    z-index: 1;
}

.empty-room {
    text-align: center;
    color: #b0b3ac;
    font-size: 12px;
}

/* DETAILS */
.details-card {
    background: rgba(255,255,255,.75);
    border: 1px solid var(--border);
    border-radius: 17px;
    padding: 15px;
    box-shadow: 0 3px 9px rgba(50,35,20,.07);
}

.details-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 15px;
}

.details-heading h2 {
    margin: 0;
    color: #073c25;
    font-family: 'Playfair Display', serif;
    font-size: 20px;
}

.close-btn {
    text-decoration: none;
    color: #111;
    font-size: 24px;
}

.detail-badges {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 7px;
    margin-bottom: 12px;
}

.reference-badge {
    background: #eaf1d7;
    border-radius: 9px;
    padding: 8px;
    font-size: 11px;
    font-weight: 800;
    color: #173b25;
    overflow-wrap: anywhere;
}

.status-pill {
    display: inline-flex;
    padding: 7px 9px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 800;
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

.status-pill.cancelled {
    background: #ffe3df;
    color: #b42318;
}

.status-pill.other {
    background: #eee;
    color: #555;
}

.detail-line {
    display: grid;
    grid-template-columns: 22px 1fr 1fr;
    gap: 7px;
    align-items: start;
    padding: 7px 1px;
    border-bottom: 1px solid #e8e3dc;
    font-size: 11px;
}

.detail-line .ico {
    color: #07502d;
    font-size: 15px;
}

.detail-line strong {
    font-weight: 800;
}

.detail-line span:last-child {
    overflow-wrap: anywhere;
}

.detail-actions {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 9px;
    margin-top: 16px;
}

.action-form {
    margin: 0;
}

.action-button {
    width: 100%;
    min-height: 41px;
    border-radius: 11px;
    border: 1px solid #789287;
    background: transparent;
    color: #063d25;
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}

.action-button.approve {
    background: #087333;
    border-color: #087333;
    color: white;
}

.action-button.reject {
    color: #c3201b;
    border-color: #dc3430;
    background: #fff5f2;
}

.action-button:disabled {
    opacity: .4;
    cursor: not-allowed;
}

.no-selection {
    text-align: center;
    color: #777;
    padding: 30px 10px;
    font-size: 13px;
}

/* LEGEND */
.legend {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 20px;
    padding: 18px 10px;
    font-size: 12px;
    font-weight: 600;
}

.legend-item {
    display: flex;
    align-items: center;
    gap: 7px;
}

.legend-color {
    width: 22px;
    height: 22px;
    border-radius: 6px;
    border: 1px solid rgba(0,0,0,.1);
}

.legend-color.confirmed { background: #cfe6ad; }
.legend-color.pending { background: #ffdf9c; }
.legend-color.completed { background: #d9d9d9; }
.legend-color.cleaning { background: #e4e4e4; }
.legend-color.available { background: transparent; border: 1px solid #87968c; }

/* WEEK AND MONTH */
.overview-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(90px, 1fr));
    gap: 8px;
    padding: 12px;
}

.overview-day {
    min-height: 130px;
    background: #fffefa;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 9px;
    color: #17251d;
    text-decoration: none;
}

.overview-day.today {
    border: 2px solid #4c8b42;
    background: #f1f6e7;
}

.overview-day strong {
    display: block;
    font-size: 12px;
    margin-bottom: 9px;
}

.overview-count {
    display: block;
    font-size: 11px;
    color: #617064;
    margin-bottom: 6px;
}

.overview-appointment {
    display: block;
    margin-top: 5px;
    padding: 5px;
    border-radius: 6px;
    font-size: 10px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.overview-appointment.pending { background: #ffedc2; }
.overview-appointment.confirmed { background: #e4f0d5; }
.overview-appointment.completed { background: #e9e9e7; }
.overview-appointment.cancelled { background: #ffe3df; }

.error-message {
    background: #fff0ed;
    border: 1px solid #e7aaa1;
    color: #a22c24;
    padding: 13px 16px;
    border-radius: 10px;
    margin-bottom: 15px;
    font-size: 13px;
}

@media(max-width: 1200px) {
    .workspace {
        grid-template-columns: minmax(0, 1fr) 310px;
    }
}

@media(max-width: 950px) {
    .sidebar {
        width: 76px;
        min-width: 76px;
    }

    .brand h1 { font-size: 18px; }
    .brand-mark, .brand p, .portal,
    .nav a span:not(.nav-icon) {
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
    .content { padding: 0 12px 20px; }
    .hero {
        margin-left: -12px;
        margin-right: -12px;
        padding: 18px;
    }

    .hero h1 { font-size: 28px; }
    .topbar { padding: 0 12px; }
    .top-search { display: none; }

    .calendar-toolbar {
        justify-content: center;
    }

    .date-navigation {
        order: 2;
        width: 100%;
    }

    .create-btn {
        order: 3;
        width: 100%;
    }

    .overview-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>
</head>

<body>
<div class="layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">
        <div class="brand">
            <div class="brand-mark">♧</div>
            <h1>AURA</h1>
            <p>WELLNESS &amp; SPA</p>
        </div>

        <div class="portal">Admin Portal</div>

        <nav class="nav">
            <a href="admin-dashboard.php">
                <span class="nav-icon">⌂</span><span>Dashboard</span>
            </a>

            <a href="admin-appointments.php">
                <span class="nav-icon">▦</span><span>Appointments</span>
            </a>

            <a href="admin-customers.php">
                <span class="nav-icon">♧</span><span>Customers</span>
            </a>

            <a href="admin-rooms.php">
                <span class="nav-icon">◇</span><span>Rooms &amp; Services</span>
            </a>

            <a href="admin-therapists.php">
                <span class="nav-icon">♙</span><span>Therapists</span>
            </a>

            <a href="admin-soundscapes.php">
                <span class="nav-icon">♫</span><span>Spa Soundscapes</span>
            </a>

            <a href="admin-reports.php">
                <span class="nav-icon">▥</span><span>Reports &amp; Analytics</span>
            </a>

            <a href="admin-settings.php">
                <span class="nav-icon">⚙</span><span>System Settings</span>
            </a>
        </nav>

        <a class="logout" href="admin-logout.php">⇥ &nbsp; Log Out</a>
    </aside>

    <!-- MAIN -->
    <main class="main">

        <header class="topbar">
            <form class="top-search" method="GET" action="admin-appointments.php">
                <span>⌕</span>
                <input type="text" name="search"
                       placeholder="Search appointment, customer, or reference no...">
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
                    <h1>▦ &nbsp; Appointment Calendar</h1>
                    <p>View and manage room schedules, bookings, and room availability.</p>
                </div>
            </section>

            <?php if ($errorMessage): ?>
                <div class="error-message"><?= h($errorMessage) ?></div>
            <?php endif; ?>

            <!-- TOOLBAR -->
            <section class="calendar-toolbar">

                <div class="view-tabs">
                    <a class="<?= $view === 'day' ? 'active' : '' ?>"
                       href="admin-calendar.php?view=day&date=<?= h($selectedDate) ?>">Day</a>

                    <a class="<?= $view === 'week' ? 'active' : '' ?>"
                       href="admin-calendar.php?view=week&date=<?= h($selectedDate) ?>">Week</a>

                    <a class="<?= $view === 'month' ? 'active' : '' ?>"
                       href="admin-calendar.php?view=month&date=<?= h($selectedDate) ?>">Month</a>
                </div>

                <div class="date-navigation">
                    <a href="<?= h($previousUrl) ?>">‹</a>

                    <form method="GET" action="admin-calendar.php">
                        <input type="hidden" name="view" value="<?= h($view) ?>">
                        <input class="date-picker" type="date" name="date"
                               value="<?= h($selectedDate) ?>"
                               onchange="this.form.submit()">
                    </form>

                    <a href="<?= h($nextUrl) ?>">›</a>
                </div>

                <a href="admin-create-appointment.php" class="create-btn">
                    <span style="font-size:22px">＋</span>
                    Create Appointment
                </a>

            </section>

            <!-- CALENDAR AND DETAILS -->
            <section class="workspace">

                <div class="calendar-panel">

                    <?php if ($view === 'day'): ?>

                        <div class="calendar-scroll">
                            <table class="schedule">
                                <thead>
                                    <tr>
                                        <th>Room</th>
                                        <?php foreach ($hours as $hour): ?>
                                            <th>
                                                <?= date('g:00 A', strtotime(sprintf('%02d:00:00', $hour))) ?>
                                            </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>

                                <tbody>
                                <?php if ($rooms): ?>
                                    <?php foreach ($rooms as $room): ?>
                                        <tr>
                                            <th>
                                                <span class="room-code"><?= h($room['room_code']) ?></span>
                                                <span class="room-type"><?= h(roomLabel($room['room_type'])) ?></span>
                                            </th>

                                            <?php
                                            /*
                                             * The appointment timeline uses hourly cells.
                                             * Each appointment is placed in the cell where
                                             * its start time falls.
                                             */
                                            $roomAppointments = appointmentsForRoomAndDate(
                                                $dayAppointments,
                                                $room['room_id'],
                                                $selectedDate
                                            );
                                            ?>

                                            <?php foreach ($hours as $hour): ?>
                                                <td>
                                                    <?php foreach ($roomAppointments as $item): ?>
                                                        <?php
                                                        $startMinutes = timeToMinutes($item['start_time']);
                                                        $hourStart = $hour * 60;
                                                        $hourEnd = ($hour + 1) * 60;

                                                        if ($startMinutes >= $hourStart && $startMinutes < $hourEnd):
                                                            [$left, $width] = appointmentPosition(
                                                                $item['start_time'],
                                                                $item['end_time']
                                                            );

                                                            $duration = timeToMinutes($item['end_time']) - $startMinutes;
                                                            $blockWidth = max(100, ($duration / 60) * 100);
                                                            $blockWidth = min($blockWidth, 950);

                                                            $reference = bookingReference(
                                                                $item['appointment_id'],
                                                                $item['appointment_date']
                                                            );
                                                        ?>
                                                            <a class="appointment-block <?= h(statusClass($item['status'])) ?>"
                                                               href="admin-calendar.php?view=day&date=<?= h($selectedDate) ?>&selected=<?= (int)$item['appointment_id'] ?>"
                                                               style="left:<?= $left ?>%;width:<?= $blockWidth ?>%;">

                                                                <span class="block-name">
                                                                    <?= h($item['full_name'] ?? 'Customer') ?>
                                                                </span>

                                                                <span class="block-service">
                                                                    <?= h($item['service_name'] ?? 'Appointment') ?>
                                                                </span>

                                                                <span class="block-time">
                                                                    <?= h(formatTime($item['start_time'])) ?>
                                                                    – <?= h(formatTime($item['end_time'])) ?>
                                                                </span>
                                                            </a>

                                                            <?php
                                                            /*
                                                             * Cleaning period is displayed after
                                                             * the appointment as a visual schedule.
                                                             */
                                                            ?>
                                                            <div class="cleaning-block"
                                                                 style="left:<?= min(98, $left + $blockWidth) ?>%;width:8%;">
                                                                ♧<br>Cleaning<br>
                                                                <?= h(formatTime($item['end_time'])) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="13" class="empty-room">
                                            No active rooms found.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                    <?php else: ?>

                        <div class="overview-grid">
                            <?php
                            $daysToShow = [];

                            if ($view === 'week') {
                                $current = clone $rangeStart;
                                while ($current <= $rangeEnd) {
                                    $daysToShow[] = clone $current;
                                    $current->modify('+1 day');
                                }
                            } else {
                                $daysInMonth = (int)$dateObject->format('t');
                                for ($day = 1; $day <= $daysInMonth; $day++) {
                                    $daysToShow[] = new DateTime(
                                        $dateObject->format('Y-m-') . str_pad((string)$day, 2, '0', STR_PAD_LEFT)
                                    );
                                }
                            }

                            foreach ($daysToShow as $calendarDay):
                                $dayString = $calendarDay->format('Y-m-d');

                                $itemsForDay = array_values(array_filter($appointments, function ($item) use ($dayString) {
                                    return $item['appointment_date'] === $dayString;
                                }));

                                $isToday = $dayString === $today;
                            ?>
                                <a class="overview-day <?= $isToday ? 'today' : '' ?>"
                                   href="admin-calendar.php?view=day&date=<?= h($dayString) ?>">

                                    <strong>
                                        <?= h($calendarDay->format('D, M d')) ?>
                                    </strong>

                                    <span class="overview-count">
                                        <?= count($itemsForDay) ?> appointment(s)
                                    </span>

                                    <?php foreach (array_slice($itemsForDay, 0, 4) as $item): ?>
                                        <span class="overview-appointment <?= h(statusClass($item['status'])) ?>">
                                            <?= h(formatTime($item['start_time'])) ?>
                                            <?= h($item['full_name'] ?? 'Customer') ?>
                                        </span>
                                    <?php endforeach; ?>

                                    <?php if (count($itemsForDay) > 4): ?>
                                        <span class="overview-count">
                                            +<?= count($itemsForDay) - 4 ?> more
                                        </span>
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </div>

                    <?php endif; ?>

                </div>

                <!-- APPOINTMENT DETAILS -->
                <aside class="details-card">

                    <div class="details-heading">
                        <h2>▦ Appointment Details</h2>

                        <?php if ($selected): ?>
                            <a class="close-btn"
                               href="admin-calendar.php?view=<?= h($view) ?>&date=<?= h($selectedDate) ?>">×</a>
                        <?php endif; ?>
                    </div>

                    <?php if ($selected): ?>

                        <div class="detail-badges">
                            <span class="reference-badge">
                                ◈ <?= h(bookingReference(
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
                            <strong>Guests:</strong>
                            <span><?= (int)$selected['guest_count'] ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▤</span>
                            <strong>Room:</strong>
                            <span><?= h($selected['room_code'] ?? '—') ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▦</span>
                            <strong>Date:</strong>
                            <span><?= h(date('M d, Y', strtotime($selected['appointment_date']))) ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">◷</span>
                            <strong>Time:</strong>
                            <span>
                                <?= h(formatTime($selected['start_time'])) ?>
                                – <?= h(formatTime($selected['end_time'])) ?>
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">⌛</span>
                            <strong>Duration:</strong>
                            <span>
                                <?= max(0, timeToMinutes($selected['end_time']) - timeToMinutes($selected['start_time'])) ?>
                                minutes
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">♧</span>
                            <strong>Cleaning:</strong>
                            <span>
                                <?= h(formatTime($selected['end_time'])) ?>
                                – <?= h(date('g:i A', strtotime($selected['end_time'] . ' +30 minutes'))) ?>
                            </span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">♫</span>
                            <strong>Soundscape:</strong>
                            <span><?= h(optionalValue($selected, ['soundscape_name', 'soundscape', 'music_preference'], 'Not specified')) ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">◖</span>
                            <strong>Volume:</strong>
                            <span><?= h(optionalValue($selected, ['soundscape_volume', 'volume'], 'Not specified')) ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">▤</span>
                            <strong>Additional Requests:</strong>
                            <span><?= h(optionalValue($selected, ['additional_requests', 'special_requests'], 'None')) ?></span>
                        </div>

                        <div class="detail-line">
                            <span class="ico">₱</span>
                            <strong>Total Price:</strong>
                            <span><b><?= money($selected['total_price'] ?? 0) ?></b></span>
                        </div>

                        <div class="detail-actions">

                            <form class="action-form" method="POST"
                                  onsubmit="return confirm('Approve this appointment?')">

                                <input type="hidden" name="appointment_id"
                                       value="<?= (int)$selected['appointment_id'] ?>">
                                <input type="hidden" name="action" value="approve">
                                <input type="hidden" name="calendar_date" value="<?= h($selectedDate) ?>">
                                <input type="hidden" name="calendar_view" value="<?= h($view) ?>">

                                <button class="action-button approve"
                                    <?= $selected['status'] !== 'Pending' ? 'disabled' : '' ?>>
                                    ✓ &nbsp; Approve
                                </button>
                            </form>

                            <form class="action-form" method="POST"
                                  onsubmit="return confirm('Reject this appointment?')">

                                <input type="hidden" name="appointment_id"
                                       value="<?= (int)$selected['appointment_id'] ?>">
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="calendar_date" value="<?= h($selectedDate) ?>">
                                <input type="hidden" name="calendar_view" value="<?= h($view) ?>">

                                <button class="action-button reject"
                                    <?= $selected['status'] !== 'Pending' ? 'disabled' : '' ?>>
                                    × &nbsp; Reject
                                </button>
                            </form>

                        </div>

                        <p style="font-size:11px;color:#777;margin-top:13px">
                            <a href="admin-appointment-details.php?id=<?= (int)$selected['appointment_id'] ?>"
                               style="color:#07502d;font-weight:700;text-decoration:none">
                                View full appointment details →
                            </a>
                        </p>

                    <?php else: ?>

                        <div class="no-selection">
                            <div style="font-size:35px;color:#0b5632;margin-bottom:10px">▦</div>
                            <strong>No Appointment Selected</strong>
                            <p>Select an appointment from the calendar to view its details.</p>
                        </div>

                    <?php endif; ?>

                </aside>

            </section>

            <!-- LEGEND -->
            <section class="legend">
                <strong style="font-size:14px">Legend:</strong>

                <div class="legend-item">
                    <span class="legend-color confirmed"></span>
                    Confirmed (Reserved)
                </div>

                <div class="legend-item">
                    <span class="legend-color pending"></span>
                    Pending (For Approval)
                </div>

                <div class="legend-item">
                    <span class="legend-color completed"></span>
                    Completed
                </div>

                <div class="legend-item">
                    <span class="legend-color cleaning"></span>
                    Cleaning (30 mins)
                </div>

                <div class="legend-item">
                    <span class="legend-color available"></span>
                    Available
                </div>
            </section>

        </div>
    </main>
</div>
</body>
</html>
