<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/config/database.php';

/*
 * AURA Wellness & Spa — Therapist Management
 * Save as: admin-therapists.php in the existing project root.
 *
 * Existing schema used:
 *   therapists(therapist_id, full_name, contact_number, active)
 *   appointment_therapists(appointment_id, therapist_id)
 *   appointments(appointment_id, appointment_date, start_time, end_time, status)
 *
 * The supplied SQL dump does not include a therapist schedule table. This page
 * creates the small supporting table below when first opened; it does not
 * replace or modify existing therapist/appointment records.
 */

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not found. Check config/database.php.');
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

if (empty($_SESSION['admin_id']) || strtolower((string)($_SESSION['admin_role'] ?? '')) !== 'admin') {
    header('Location: admin-login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function redirectTherapists(array $params = []): never {
    $url = 'admin-therapists.php';
    if ($params) $url .= '?' . http_build_query($params);
    header('Location: ' . $url);
    exit;
}
function verifyTherapistCsrf(): void {
    $token = (string)($_POST['csrf_token'] ?? '');
    if ($token === '' || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        throw new RuntimeException('Your session token is invalid. Refresh the page and try again.');
    }
}
function therapistLog(PDO $pdo, string $action, int $id): void {
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_activity_logs (admin_user_id, action, record_type, record_id)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([(int)$_SESSION['admin_id'], $action, 'therapist', $id]);
    } catch (Throwable $ex) {
        error_log('AURA therapist activity log: ' . $ex->getMessage());
    }
}
function therapistStatus(array $row): string {
    if (!(int)$row['active']) return 'Off Duty';
    return !empty($row['currently_assigned']) ? 'On Assignment' : 'Available';
}
function formatTime12(?string $time): string {
    if (!$time) return '';
    return date('g:i A', strtotime($time));
}

/* Add the schedule table required by the Schedule View. */
$pdo->exec("
    CREATE TABLE IF NOT EXISTS therapist_schedules (
        schedule_id INT AUTO_INCREMENT PRIMARY KEY,
        therapist_id INT NOT NULL,
        day_of_week VARCHAR(12) NOT NULL,
        start_time TIME DEFAULT NULL,
        end_time TIME DEFAULT NULL,
        is_day_off TINYINT(1) NOT NULL DEFAULT 0,
        UNIQUE KEY uq_therapist_day (therapist_id, day_of_week),
        CONSTRAINT fk_therapist_schedule
            FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$notice = (string)($_SESSION['therapist_notice'] ?? '');
unset($_SESSION['therapist_notice']);
$error = '';
$view = ($_GET['view'] ?? 'list') === 'schedule' ? 'schedule' : 'list';
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'Available', 'On Assignment', 'Off Duty'], true)) $statusFilter = 'all';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 8;
$selectedId = max(0, (int)($_GET['therapist'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verifyTherapistCsrf();
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save_therapist') {
            $id = (int)($_POST['therapist_id'] ?? 0);
            $name = trim((string)($_POST['full_name'] ?? ''));
            $phone = trim((string)($_POST['contact_number'] ?? ''));
            if ($name === '') throw new RuntimeException('Therapist name is required.');
            if (mb_strlen($name) > 100) throw new RuntimeException('Therapist name is too long.');
            if (mb_strlen($phone) > 20) throw new RuntimeException('Contact number must be 20 characters or fewer.');

            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE therapists SET full_name = ?, contact_number = ? WHERE therapist_id = ?');
                $stmt->execute([$name, $phone !== '' ? $phone : null, $id]);
                therapistLog($pdo, 'Updated therapist profile', $id);
                $_SESSION['therapist_notice'] = 'Therapist profile updated successfully.';
            } else {
                $stmt = $pdo->prepare('INSERT INTO therapists (full_name, contact_number, active) VALUES (?, ?, 1)');
                $stmt->execute([$name, $phone !== '' ? $phone : null]);
                $id = (int)$pdo->lastInsertId();
                therapistLog($pdo, 'Added therapist', $id);
                $_SESSION['therapist_notice'] = 'Therapist added successfully.';
            }
            redirectTherapists(['therapist' => $id, 'view' => $view]);
        }

        if ($action === 'toggle_therapist') {
            $id = (int)($_POST['therapist_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT active FROM therapists WHERE therapist_id = ?');
            $stmt->execute([$id]);
            $therapist = $stmt->fetch();
            if (!$therapist) throw new RuntimeException('Therapist not found.');

            if ((int)$therapist['active'] === 1) {
                $check = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM appointment_therapists at
                    INNER JOIN appointments a ON a.appointment_id = at.appointment_id
                    WHERE at.therapist_id = ?
                      AND a.appointment_date >= CURDATE()
                      AND a.status IN ('Pending','Confirmed')
                ");
                $check->execute([$id]);
                if ((int)$check->fetchColumn() > 0) {
                    throw new RuntimeException('This therapist has upcoming pending or confirmed appointments. Reassign or resolve them before deactivation.');
                }
                $newActive = 0;
            } else {
                $newActive = 1;
            }
            $pdo->prepare('UPDATE therapists SET active = ? WHERE therapist_id = ?')->execute([$newActive, $id]);
            therapistLog($pdo, $newActive ? 'Activated therapist' : 'Deactivated therapist', $id);
            $_SESSION['therapist_notice'] = $newActive ? 'Therapist activated.' : 'Therapist deactivated.';
            redirectTherapists(['therapist' => $id, 'view' => $view]);
        }

       
if ($action === 'save_schedule') {
    $id = (int)($_POST['therapist_id'] ?? 0);
    $dayOff = (string)($_POST['day_off'] ?? '');

    $exists = $pdo->prepare(
        'SELECT COUNT(*) FROM therapists WHERE therapist_id = ?'
    );
    $exists->execute([$id]);

    if (!(int)$exists->fetchColumn()) {
        throw new RuntimeException('Therapist not found.');
    }

    if (!in_array($dayOff, $days, true)) {
        throw new RuntimeException('Please select exactly one day off.');
    }

    $pdo->beginTransaction();

    try {
        // Remove the previous schedule before saving the new one.
        $delete = $pdo->prepare(
            'DELETE FROM therapist_schedules WHERE therapist_id = ?'
        );
        $delete->execute([$id]);

        $save = $pdo->prepare("
            INSERT INTO therapist_schedules
                (therapist_id, day_of_week, start_time, end_time, is_day_off)
            VALUES (?, ?, ?, ?, ?)
        ");

        foreach ($days as $day) {
            $off = ($day === $dayOff) ? 1 : 0;

            $start = trim((string)($_POST['start_time'][$day] ?? '13:00'));
            $end = trim((string)($_POST['end_time'][$day] ?? '21:00'));

            if (!$off) {
                if (
                    !preg_match('/^\d{2}:\d{2}$/', $start) ||
                    !preg_match('/^\d{2}:\d{2}$/', $end) ||
                    $start >= $end
                ) {
                    throw new RuntimeException(
                        'Check the start and end times for ' . $day . '.'
                    );
                }
            }

            $save->execute([
                $id,
                $day,
                $off ? null : $start . ':00',
                $off ? null : $end . ':00',
                $off
            ]);
        }

        $pdo->commit();

    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }

    therapistLog($pdo, 'Updated therapist work schedule', $id);

    $_SESSION['therapist_notice'] =
        'Work schedule saved successfully.';

    redirectTherapists([
        'therapist' => $id,
        'view' => 'schedule'
    ]);
}


        throw new RuntimeException('Unknown action.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof PDOException
            ? 'The requested change could not be saved. Please check the database and try again.'
            : $ex->getMessage();
    }
}

/* Summary and therapist status are derived from actual appointments. */
$summarySql = "
    SELECT t.*,
        EXISTS(
            SELECT 1 FROM appointment_therapists at
            INNER JOIN appointments a ON a.appointment_id = at.appointment_id
            WHERE at.therapist_id = t.therapist_id
              AND a.appointment_date = CURDATE()
              AND CURTIME() >= a.start_time AND CURTIME() < a.end_time
              AND a.status IN ('Pending','Confirmed')
        ) AS currently_assigned
    FROM therapists t
";
$allTherapists = $pdo->query($summarySql . ' ORDER BY t.therapist_id ASC')->fetchAll();
foreach ($allTherapists as &$t) $t['display_status'] = therapistStatus($t);
unset($t);

$totalTherapists = count($allTherapists);
$availableCount = count(array_filter($allTherapists, fn($t) => $t['display_status'] === 'Available'));
$assignmentCount = count(array_filter($allTherapists, fn($t) => $t['display_status'] === 'On Assignment'));
$offDutyCount = count(array_filter($allTherapists, fn($t) => $t['display_status'] === 'Off Duty'));

$filtered = array_values(array_filter($allTherapists, function ($t) use ($search, $statusFilter) {
    $matchesSearch = $search === '' ||
        stripos($t['full_name'], $search) !== false ||
        stripos((string)$t['contact_number'], $search) !== false ||
        stripos('TH-' . str_pad((string)$t['therapist_id'], 3, '0', STR_PAD_LEFT), $search) !== false;
    $matchesStatus = $statusFilter === 'all' || $t['display_status'] === $statusFilter;
    return $matchesSearch && $matchesStatus;
}));
$totalFiltered = count($filtered);
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$therapists = array_slice($filtered, ($page - 1) * $perPage, $perPage);

$selected = null;
foreach ($allTherapists as $t) if ((int)$t['therapist_id'] === $selectedId) $selected = $t;
if (!$selected && $allTherapists) {
    $selected = $allTherapists[0];
    $selectedId = (int)$selected['therapist_id'];
}
$selectedSchedule = [];
$selectedAppointments = [];
if ($selected) {
    $stmt = $pdo->prepare('SELECT day_of_week, start_time, end_time, is_day_off FROM therapist_schedules WHERE therapist_id = ?');
    $stmt->execute([$selectedId]);
    foreach ($stmt->fetchAll() as $s) $selectedSchedule[$s['day_of_week']] = $s;

    $stmt = $pdo->prepare("
        SELECT a.appointment_date, a.start_time, a.end_time, a.status,
               c.full_name AS customer_name, s.service_name
        FROM appointment_therapists at
        INNER JOIN appointments a ON a.appointment_id = at.appointment_id
        LEFT JOIN customers c ON c.id = a.customer_id
        LEFT JOIN services s ON s.service_id = a.service_id
        WHERE at.therapist_id = ?
        ORDER BY a.appointment_date DESC, a.start_time DESC
        LIMIT 5
    ");
    $stmt->execute([$selectedId]);
    $selectedAppointments = $stmt->fetchAll();
}

function therapistPageLink(int $p, string $view, string $q, string $status, int $id): string {
    return 'admin-therapists.php?' . http_build_query([
        'page' => $p, 'view' => $view, 'q' => $q, 'status' => $status, 'therapist' => $id
    ]);
}
$adminName = (string)($_SESSION['admin_name'] ?? 'Admin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Therapist Management | AURA Wellness &amp; Spa</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">
<style>
:root{--green:#004b2c;--green2:#00652f;--deep:#003c25;--leaf:#dff0bd;--pale:#f0f4d9;--cream:#fbf7f1;--line:#e7dfd4;--text:#101a15;--muted:#647067;--red:#e32626;--gold:#f8e9bd}
*{box-sizing:border-box}body{margin:0;background:var(--cream);color:var(--text);font-family:'DM Sans',Arial,sans-serif;font-size:15px}.app{min-height:100vh}.sidebar{position:fixed;inset:0 auto 0 0;width:254px;background:linear-gradient(160deg,#00462b,#00351f 75%,#00482b);color:#fff;padding:22px 12px;display:flex;flex-direction:column;z-index:5;overflow-y:auto}.brand{text-align:center;padding:3px 8px 30px}.brand-mark{font-size:40px;line-height:1}.brand-name{font-family:'Playfair Display',serif;font-size:38px;letter-spacing:2px;line-height:1.1}.brand-sub{font-size:12px;letter-spacing:2px;font-weight:700}.portal{font-size:18px;font-weight:700;margin-top:22px}.nav{display:grid;gap:7px}.nav a{color:#fff;text-decoration:none;padding:13px 16px;border-radius:13px;display:flex;align-items:center;gap:14px;font-size:17px}.nav a span{font-size:23px;width:24px;text-align:center}.nav a.active{background:linear-gradient(90deg,#397f23,#4d982d);box-shadow:0 5px 16px #001e1740}.logout{margin:auto 12px 8px;border:1px solid #d6e1ce;border-radius:30px;padding:12px;text-align:center;color:white;text-decoration:none;font-weight:700}.main{margin-left:254px;min-height:100vh}.topbar{height:75px;background:#fffaf5ed;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:flex-end;padding:0 35px;gap:35px;position:sticky;top:0;z-index:4}.global-search{width:min(500px,48vw);border:1px solid #d4d9d5;border-radius:14px;padding:12px 17px;background:white;color:#6b726e}.top-user{font-weight:800;font-size:17px}.content{padding:16px 18px 34px}.hero{min-height:105px;padding:0 15px 12px;display:flex;align-items:center;justify-content:space-between;background:radial-gradient(ellipse at 78% 20%,#dce9ce 0,transparent 38%)}.hero h1{font:800 40px 'Playfair Display',serif;color:#082f20;margin:0 0 2px}.hero p{margin:0;font-size:17px}.hero-icon{font-size:38px;margin-right:12px;color:var(--green)}.hero-title{display:flex;align-items:center}.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin:4px 0 25px}.stat{border:1px solid #eee6db;border-radius:20px;padding:17px 20px;min-height:102px;display:flex;align-items:center;gap:17px;box-shadow:0 2px 6px #473c2410;background:linear-gradient(120deg,#f3f6df,#fffaf4)}.stat:nth-child(2){background:linear-gradient(120deg,#eff6e6,#fffaf4)}.stat:nth-child(3){background:linear-gradient(120deg,#fff0c9,#fffaf4)}.stat:nth-child(4){background:linear-gradient(120deg,#eff0ef,#fffaf4)}.stat-icon{width:60px;height:60px;border-radius:15px;background:#e6efc7;color:var(--green);display:grid;place-items:center;font-size:32px}.stat-label{font-weight:700;font-size:16px}.stat-number{font:700 34px 'Playfair Display',serif;color:#092c1c}.toolbar{display:flex;align-items:center;gap:14px;margin-bottom:20px;flex-wrap:wrap}.tabs{display:flex;border:1px solid #b9c9c0;border-radius:30px;overflow:hidden;background:#fffaf5;min-width:385px}.tabs a{padding:12px 23px;text-align:center;flex:1;text-decoration:none;color:#17231d;font-weight:700}.tabs a.active{background:var(--green);color:white;border-radius:30px}.filters{margin-left:auto;display:flex;gap:12px;align-items:center}.filters select,.filters input{height:44px;border:1px solid #bdcbc4;border-radius:13px;padding:0 14px;background:#fffdfa;font:inherit;min-width:170px}.filters input{min-width:245px}.btn{border:0;border-radius:14px;padding:12px 19px;background:var(--green);color:#fff;font:700 15px 'DM Sans';cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:9px}.btn:hover{background:#00623a}.btn-outline{background:white;color:var(--green);border:1px solid #8cae9a}.btn-danger{background:#fff5f3;color:#d71920;border:1px solid #ef3434}.btn-small{padding:8px 12px;border-radius:10px}.layout{display:grid;grid-template-columns:minmax(0,1fr) 440px;gap:16px;align-items:stretch}.list-card,.detail-card{background:#fffaf6;border:1px solid #eee4da;border-radius:20px;box-shadow:0 3px 9px #463b2810;overflow:hidden}.list-card{min-height:460px;padding:14px 12px}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;white-space:nowrap}th{text-align:left;background:#f0f3dc;padding:14px 12px;font-size:14px}td{padding:12px;border-bottom:1px solid #eae4dc}tbody tr{cursor:pointer}tbody tr:hover,tbody tr.selected{background:#edf4d1}.therapist-name{font-weight:800}.code{font-weight:800}.status{display:inline-flex;align-items:center;gap:7px;border-radius:20px;padding:7px 12px;font-weight:700;font-size:13px}.status.Available{background:#d9f2b3;color:#123c16}.status.On-Assignment{background:#fff0c5;color:#8a4b00}.status.Off-Duty{background:#e6e7e7;color:#404746}.action{width:38px;height:36px;border:1px solid #9ab7a4;border-radius:9px;background:#fff;color:var(--green);font-size:19px;cursor:pointer}.pagination{display:flex;align-items:center;justify-content:space-between;padding:14px 8px;gap:10px;flex-wrap:wrap}.pages{display:flex;gap:7px;align-items:center}.pages a{border:1px solid #dedbd4;border-radius:9px;padding:8px 12px;text-decoration:none;color:#18221c}.pages a.current{background:var(--green);color:white}.pages a.disabled{opacity:.4;pointer-events:none}.detail-card{padding:0 15px 15px}.detail-head{display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e6e1d6;padding:14px 0}.detail-head h2,.section-title{font:700 23px 'Playfair Display',serif;color:#0b3925;margin:0}.detail-head button{border:0;background:none;font-size:28px;cursor:pointer}.detail-body{padding:15px 2px}.detail-grid{display:grid;grid-template-columns:135px 1fr;gap:8px 12px;line-height:1.45}.detail-grid strong{font-weight:700}.detail-grid .value{font-weight:500}.detail-divider{height:1px;background:#e5e0d8;margin:16px 0}.section-title{font-size:20px;margin-bottom:10px}.schedule-table th{background:#f0f0ef;padding:7px 10px}.schedule-table td{padding:6px 10px}.schedule-table tr:last-child td{border-bottom:0}.off-pill{background:#ededed;border-radius:10px;padding:4px 16px}.appointment-row{padding:10px 0;border-bottom:1px solid #eee8df;display:flex;justify-content:space-between;gap:10px}.appointment-row:last-child{border:0}.appointment-row small{display:block;color:#68736b;margin-top:3px}.detail-actions{display:flex;gap:9px;margin-top:18px;flex-wrap:wrap}.detail-actions form{flex:1}.detail-actions .btn{width:100%;font-size:13px;padding:11px 8px}.notice{padding:12px 16px;border-radius:12px;background:#e9f5df;color:#174b25;margin:10px 0}.error{background:#fff0ed;color:#a51e1e}.empty{text-align:center;color:#69756d;padding:35px}.schedule-editor{padding:20px}.schedule-editor h2{font:700 25px 'Playfair Display';color:var(--green);margin:0 0 15px}.schedule-edit-row{display:grid;grid-template-columns:130px 1fr 1fr 90px;gap:12px;align-items:center;padding:10px 0;border-bottom:1px solid #eee}.schedule-edit-row input[type=time]{width:100%;padding:9px;border:1px solid #cbd5ce;border-radius:9px}.modal{display:none;position:fixed;inset:0;background:#001d16a6;z-index:20;align-items:center;justify-content:center;padding:18px}.modal.open{display:flex}.modal-card{width:min(520px,100%);background:#fffaf6;border-radius:20px;box-shadow:0 20px 60px #0004;overflow:hidden}.modal-head{display:flex;align-items:center;justify-content:space-between;padding:17px 22px;background:#eff3dc}.modal-head h2{font:700 24px 'Playfair Display';margin:0;color:var(--green)}.modal-head button{font-size:26px;border:0;background:none;cursor:pointer}.modal-body{padding:20px 22px;display:grid;grid-template-columns:1fr 1fr;gap:14px}.field{display:flex;flex-direction:column;gap:6px}.field.full{grid-column:1/-1}.field label{font-weight:700}.field input{border:1px solid #cbd5ce;border-radius:10px;padding:11px;font:inherit}.modal-actions{display:flex;justify-content:flex-end;gap:10px;padding:0 22px 20px}.mobile-menu{display:none}
@media(max-width:1200px){.layout{grid-template-columns:1fr}.detail-card{max-width:none}.stats{grid-template-columns:repeat(2,1fr)}.filters{margin-left:0}.hero h1{font-size:34px}}
@media(max-width:760px){.sidebar{width:72px;padding:12px 7px}.brand-name,.brand-sub,.portal,.nav a:not(.active){display:none}.brand{padding:8px 0 22px}.brand-mark{font-size:30px}.nav a{justify-content:center;padding:13px 4px;font-size:0}.nav a span{font-size:22px}.logout{font-size:0;margin: auto 0 5px}.main{margin-left:72px}.topbar{height:60px;padding:0 12px;gap:10px}.global-search{width:70%;font-size:12px}.top-user{font-size:13px}.content{padding:12px 9px}.hero h1{font-size:27px}.hero p{font-size:13px}.stats{gap:8px}.stat{padding:10px;min-height:78px;gap:8px}.stat-icon{width:42px;height:42px;font-size:22px}.stat-label{font-size:12px}.stat-number{font-size:25px}.tabs{min-width:100%;}.filters{width:100%;display:grid;grid-template-columns:1fr 1fr}.filters input{min-width:0;grid-column:1/-1}.filters select{min-width:0;width:100%}.layout{gap:12px}.detail-grid{grid-template-columns:110px 1fr}.schedule-edit-row{grid-template-columns:1fr 1fr}.schedule-edit-row strong,.schedule-edit-row label{grid-column:1/-1}}
</style>
</head>
<body>
<div class="app">
<aside class="sidebar">
    <div class="brand"><div class="brand-mark">♧</div><div class="brand-name">AURA</div><div class="brand-sub">— WELLNESS &amp; SPA —</div><div class="portal">Admin Portal</div></div>
    <nav class="nav">
        <a href="admin-dashboard.php"><span>⌂</span>Dashboard</a>
        <a href="admin-appointments.php"><span>▦</span>Appointments</a>
        <a href="admin-customers.php"><span>♧</span>Customers</a>
        <a href="admin-rooms.php"><span>▱</span>Rooms &amp; Services</a>
        <a class="active" href="admin-therapists.php"><span>♧</span>Therapists</a>
        <a href="admin-soundscapes.php"><span>♫</span>Spa Soundscapes</a>
        <a href="admin-reports.php"><span>▥</span>Reports &amp; Analytics</a>
        <a href="admin-settings.php"><span>⚙</span>System Settings</a>
    </nav>
    <a class="logout" href="admin-logout.php">⇥ &nbsp; Log Out</a>
</aside>

<main class="main">
<header class="topbar">
    <input class="global-search" id="globalSearch" type="search" placeholder="⌕  Search therapist, schedule, or assignment...">
    <span style="font-size:23px">♧</span><span class="top-user">● &nbsp;<?= e($adminName) ?>⌄</span>
</header>

<div class="content">
    <section class="hero">
        <div><div class="hero-title"><span class="hero-icon">♧</span><h1>Therapist Management</h1></div><p>Manage therapist profiles, availability, and appointment assignments.</p></div>
        <button class="btn" type="button" onclick="openTherapistModal()">＋ &nbsp; Add Therapist</button>
    </section>

    <?php if ($notice): ?><div class="notice"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>

    <section class="stats">
        <div class="stat"><div class="stat-icon">♧</div><div><div class="stat-label">Total Therapists</div><div class="stat-number"><?= $totalTherapists ?></div></div></div>
        <div class="stat"><div class="stat-icon">✓</div><div><div class="stat-label">Available</div><div class="stat-number"><?= $availableCount ?></div></div></div>
        <div class="stat"><div class="stat-icon">▦</div><div><div class="stat-label">On Assignment</div><div class="stat-number"><?= $assignmentCount ?></div></div></div>
        <div class="stat"><div class="stat-icon">◷</div><div><div class="stat-label">Off Duty</div><div class="stat-number"><?= $offDutyCount ?></div></div></div>
    </section>

    <section class="toolbar">
        <div class="tabs">
            <a class="<?= $view === 'list' ? 'active' : '' ?>" href="<?= e(therapistPageLink(1,'list',$search,$statusFilter,$selectedId)) ?>">☷ &nbsp; Therapist List</a>
            <a class="<?= $view === 'schedule' ? 'active' : '' ?>" href="<?= e(therapistPageLink(1,'schedule',$search,$statusFilter,$selectedId)) ?>">▦ &nbsp; Schedule View</a>
        </div>
        <form class="filters" method="get">
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <input type="hidden" name="therapist" value="<?= $selectedId ?>">
            <select name="status" aria-label="Filter by status">
                <option value="all" <?= $statusFilter==='all'?'selected':'' ?>>All Status</option>
                <option value="Available" <?= $statusFilter==='Available'?'selected':'' ?>>Available</option>
                <option value="On Assignment" <?= $statusFilter==='On Assignment'?'selected':'' ?>>On Assignment</option>
                <option value="Off Duty" <?= $statusFilter==='Off Duty'?'selected':'' ?>>Off Duty</option>
            </select>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="⌕  Search therapist...">
        </form>
    </section>

    <section class="layout">
        <div class="list-card">
        <?php if ($view === 'list'): ?>
            <div class="table-wrap">
            <table>
                <thead><tr><th>Therapist ID</th><th>Name</th><th>Role / License</th><th>Contact Number</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($therapists as $t): $statusClass = str_replace(' ','-',$t['display_status']); ?>
                    <tr class="<?= (int)$t['therapist_id']===$selectedId?'selected':'' ?>" onclick="window.location.href='<?= e(therapistPageLink($page,'list',$search,$statusFilter,(int)$t['therapist_id'])) ?>'">
                        <td class="code">TH-<?= str_pad((string)$t['therapist_id'],3,'0',STR_PAD_LEFT) ?></td>
                        <td class="therapist-name"><?= e($t['full_name']) ?></td>
                        <td>Licensed Spa Therapist</td>
                        <td><?= e($t['contact_number'] ?: '—') ?></td>
                        <td><span class="status <?= e($statusClass) ?>"><?= $t['display_status']==='Available'?'✓ ':'' ?><?= e($t['display_status']) ?></span></td>
                        <td onclick="event.stopPropagation()">
                            <button class="action" title="Edit profile" type="button" onclick='editTherapist(<?= json_encode(["therapist_id"=>(int)$t["therapist_id"],"full_name"=>$t["full_name"],"contact_number"=>$t["contact_number"]],JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>)'>✎</button>
                            <a class="action" title="View details" href="<?= e(therapistPageLink($page,'list',$search,$statusFilter,(int)$t['therapist_id'])) ?>" style="display:inline-grid;place-items:center;text-decoration:none">•••</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$therapists): ?><tr><td colspan="6" class="empty">No therapists found.</td></tr><?php endif; ?>
                </tbody>
            </table>
            </div>
            <div class="pagination">
                <span>Showing <?= $totalFiltered ? (($page-1)*$perPage+1) : 0 ?>–<?= min($page*$perPage,$totalFiltered) ?> of <?= $totalFiltered ?> therapists</span>
                <div class="pages">
                    <a class="<?= $page<=1?'disabled':'' ?>" href="<?= e(therapistPageLink(max(1,$page-1),'list',$search,$statusFilter,$selectedId)) ?>">‹ Previous</a>
                    <?php for($i=1;$i<=$totalPages;$i++): ?><a class="<?= $i===$page?'current':'' ?>" href="<?= e(therapistPageLink($i,'list',$search,$statusFilter,$selectedId)) ?>"><?= $i ?></a><?php endfor; ?>
                    <a class="<?= $page>=$totalPages?'disabled':'' ?>" href="<?= e(therapistPageLink(min($totalPages,$page+1),'list',$search,$statusFilter,$selectedId)) ?>">Next ›</a>
                </div>
            </div>
        <?php else: ?>
            <div class="schedule-editor">
                <h2>Work Schedule — <?= $selected ? e($selected['full_name']) : 'Select a therapist' ?></h2>
                <?php if ($selected): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="save_schedule">
                    <input type="hidden" name="therapist_id" value="<?= $selectedId ?>">
                    <div class="schedule-edit-row" style="font-weight:800;background:#f0f3dc;padding:12px;border-radius:8px"><strong>Day</strong><strong>Start</strong><strong>End</strong><strong>Day Off</strong></div>
                    
<?php
$dayOffSelected = 'Sunday';

foreach ($days as $day) {
    if (
        isset($selectedSchedule[$day]) &&
        (int)$selectedSchedule[$day]['is_day_off'] === 1
    ) {
        $dayOffSelected = $day;
        break;
    }
}
?>

<?php foreach ($days as $day):
    $s = $selectedSchedule[$day] ?? null;
    $off = ($day === $dayOffSelected);
?>
<div class="schedule-edit-row">
    <strong><?= e($day) ?></strong>

    <input
        type="time"
        name="start_time[<?= e($day) ?>]"
        value="<?= e($s['start_time'] ?? '13:00') ?>"
        <?= $off ? 'disabled' : '' ?>
    >

    <input
        type="time"
        name="end_time[<?= e($day) ?>]"
        value="<?= e($s['end_time'] ?? '21:00') ?>"
        <?= $off ? 'disabled' : '' ?>
    >

    <label>
        <input
            type="radio"
            name="day_off"
            value="<?= e($day) ?>"
            <?= $off ? 'checked' : '' ?>
            required
            onchange="toggleDayInputs(this)"
        >
        Off
    </label>
</div>
<?php endforeach; ?>

                    <div style="text-align:right;margin-top:18px"><button class="btn" type="submit">▣ &nbsp; Save Schedule</button></div>
                </form>
                <?php else: ?><div class="empty">No therapist selected.</div><?php endif; ?>
            </div>
        <?php endif; ?>
        </div>

        <aside class="detail-card">
            <div class="detail-head"><h2>♙ &nbsp; Therapist Details</h2><a href="admin-therapists.php?view=<?= e($view) ?>" title="Close details" style="font-size:25px;text-decoration:none;color:#111">×</a></div>
            <?php if ($selected): ?>
            <div class="detail-body">
                <div class="detail-grid">
                    <strong>Name</strong><span class="value">: &nbsp;<?= e($selected['full_name']) ?></span>
                    <strong>Therapist ID</strong><span class="value">: &nbsp;TH-<?= str_pad((string)$selectedId,3,'0',STR_PAD_LEFT) ?></span>
                    <strong>Role / License</strong><span class="value">: &nbsp;Licensed Spa Therapist</span>
                    <strong>Contact Number</strong><span class="value">: &nbsp;<?= e($selected['contact_number'] ?: 'Not provided') ?></span>
                    <strong>Status</strong><span class="value">: &nbsp;<span class="status <?= e(str_replace(' ','-',$selected['display_status'])) ?>"><?= e($selected['display_status']) ?></span></span>
                </div>
                <div class="detail-divider"></div>
                <h3 class="section-title">▦ &nbsp; Work Schedule</h3>
                <table class="schedule-table">
                    <thead><tr><th>Day</th><th>Schedule</th></tr></thead>
                    <tbody>
                    <?php foreach($days as $day): $s=$selectedSchedule[$day]??null; $off=$s ? (int)$s['is_day_off']===1 : $day==='Sunday'; ?>
                    <tr><td><?= e($day) ?></td><td><?= $off ? '<span class="off-pill">Off</span>' : e($s ? formatTime12($s['start_time']).' – '.formatTime12($s['end_time']) : '1:00 PM – 9:00 PM') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="detail-divider"></div>
                <h3 class="section-title">▣ &nbsp; Recent Assignments</h3>
                <?php foreach($selectedAppointments as $a): ?>
                    <div class="appointment-row"><div><strong><?= e($a['service_name'] ?: 'Spa Appointment') ?></strong><small><?= e($a['customer_name'] ?: 'Customer') ?> · <?= date('M d, Y',strtotime($a['appointment_date'])) ?> · <?= e(formatTime12($a['start_time'])) ?></small></div><span class="status <?= $a['status']==='Completed'?'Available':($a['status']==='Confirmed'?'Available':'On-Assignment') ?>"><?= e($a['status']) ?></span></div>
                <?php endforeach; ?>
                <?php if (!$selectedAppointments): ?><div style="color:#68736b;padding:8px 0">No appointment assignments yet.</div><?php endif; ?>
                <div class="detail-actions">
                    <button class="btn" type="button" onclick='editTherapist(<?= json_encode(["therapist_id"=>(int)$selected["therapist_id"],"full_name"=>$selected["full_name"],"contact_number"=>$selected["contact_number"]],JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>)'>✎ Edit Profile</button>
                    <a class="btn btn-outline" href="<?= e(therapistPageLink(1,'schedule',$search,$statusFilter,$selectedId)) ?>">▦ Edit Schedule</a>
                    <form method="post" onsubmit="return confirm('<?= (int)$selected['active']?'Deactivate':'Activate' ?> this therapist?')">
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="toggle_therapist">
                        <input type="hidden" name="therapist_id" value="<?= $selectedId ?>">
                        <button class="btn btn-danger" type="submit"><?= (int)$selected['active']?'⊘ Deactivate':'✓ Activate' ?></button>
                    </form>
                </div>
            </div>
            <?php else: ?><div class="empty">No therapist records found.</div><?php endif; ?>
        </aside>
    </section>
</div>
</main>
</div>

<div class="modal" id="therapistModal" role="dialog" aria-modal="true" aria-labelledby="therapistModalTitle">
    <div class="modal-card">
        <div class="modal-head"><h2 id="therapistModalTitle">Add Therapist</h2><button type="button" onclick="closeTherapistModal()">×</button></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_therapist">
            <input type="hidden" name="therapist_id" id="therapist_id" value="0">
            <div class="modal-body">
                <div class="field full"><label for="full_name">Therapist Name *</label><input id="full_name" name="full_name" maxlength="100" required placeholder="Enter full name"></div>
                <div class="field full"><label for="contact_number">Contact Number</label><input id="contact_number" name="contact_number" maxlength="20" placeholder="+63 9XX XXX XXXX"></div>
            </div>
            <div class="modal-actions"><button class="btn btn-outline" type="button" onclick="closeTherapistModal()">Cancel</button><button class="btn" type="submit">Save Therapist</button></div>
        </form>
    </div>
</div>

<script>
function openTherapistModal(){
    document.getElementById('therapistModalTitle').textContent='Add Therapist';
    document.getElementById('therapist_id').value='0';
    document.getElementById('full_name').value='';
    document.getElementById('contact_number').value='';
    document.getElementById('therapistModal').classList.add('open');
}
function editTherapist(data){
    document.getElementById('therapistModalTitle').textContent='Edit Therapist';
    document.getElementById('therapist_id').value=data.therapist_id;
    document.getElementById('full_name').value=data.full_name||'';
    document.getElementById('contact_number').value=data.contact_number||'';
    document.getElementById('therapistModal').classList.add('open');
}
function closeTherapistModal(){document.getElementById('therapistModal').classList.remove('open');}

function toggleDayInputs(selectedRadio) {
    document.querySelectorAll('.schedule-edit-row').forEach(row => {
        const radio = row.querySelector('input[type="radio"][name="day_off"]');
        const timeInputs = row.querySelectorAll('input[type="time"]');

        if (!radio) return;

        const isDayOff = radio.checked;

        timeInputs.forEach(input => {
            input.disabled = isDayOff;
        });
    });
}

</script>
</body>
</html>
