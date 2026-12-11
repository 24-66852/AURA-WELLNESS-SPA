<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/config/database.php';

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

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function peso($value): string {
    return '₱' . number_format((float)$value, 2);
}
function validDate(string $value, string $fallback): string {
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : $fallback;
}

$defaultEnd = date('Y-m-d');
$defaultStart = date('Y-m-01');
$startDate = validDate((string)($_GET['start'] ?? $defaultStart), $defaultStart);
$endDate = validDate((string)($_GET['end'] ?? $defaultEnd), $defaultEnd);
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$requestedTrend = (string)($_GET['trend'] ?? 'daily');

$trendMode = in_array(
    $requestedTrend,
    ['daily', 'weekly', 'monthly'],
    true
) ? $requestedTrend : 'daily';
$reportType = (string)($_GET['report'] ?? '');
$export = (string)($_GET['export'] ?? '');
$rangeDays = max(1, (int)((strtotime($endDate) - strtotime($startDate)) / 86400) + 1);

$where = "a.appointment_date BETWEEN :start_date AND :end_date";
$params = ['start_date' => $startDate, 'end_date' => $endDate];

try {
    // Summary metrics from actual appointment records.
    $summaryStmt = $pdo->prepare("
        SELECT COUNT(*) AS total,
               SUM(a.status = 'Completed') AS completed,
               SUM(a.status = 'Pending') AS pending,
               SUM(a.status IN ('Cancelled','Rejected')) AS cancelled,
               COALESCE(SUM(CASE WHEN a.status = 'Completed' THEN a.total_price ELSE 0 END),0) AS revenue
        FROM appointments a WHERE $where
    ");
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch() ?: [];

    // Service popularity: count bookings by the service currently attached to each appointment.
    $serviceStmt = $pdo->prepare("
        SELECT s.service_name, COUNT(a.appointment_id) AS bookings
        FROM appointments a
        INNER JOIN services s ON s.service_id = a.service_id
        WHERE $where AND a.status NOT IN ('Cancelled','Rejected')
        GROUP BY s.service_id, s.service_name
        ORDER BY bookings DESC, s.service_name ASC
    ");
    $serviceStmt->execute($params);
    $serviceRows = $serviceStmt->fetchAll();

    // Room utilization based on occupied appointment minutes divided by 8 operating hours/day.
    $roomStmt = $pdo->prepare("
        SELECT r.room_code,
               COALESCE(SUM(TIME_TO_SEC(TIMEDIFF(a.end_time,a.start_time))/60),0) AS used_minutes
        FROM rooms r
        LEFT JOIN appointments a ON a.room_id = r.room_id
             AND a.appointment_date BETWEEN :start_date AND :end_date
             AND a.status IN ('Confirmed','Completed')
        WHERE r.active = 1
        GROUP BY r.room_id, r.room_code
        ORDER BY r.room_code
    ");
    $roomStmt->execute($params);
    $roomRows = $roomStmt->fetchAll();

    $trendSql = $trendMode === 'monthly'
        ? "DATE_FORMAT(a.appointment_date,'%Y-%m-01')"
        : ($trendMode === 'weekly' ? "DATE_SUB(a.appointment_date, INTERVAL WEEKDAY(a.appointment_date) DAY)" : "a.appointment_date");
    $trendStmt = $pdo->prepare("
        SELECT $trendSql AS period, COUNT(*) AS total
        FROM appointments a
        WHERE $where
        GROUP BY period ORDER BY period
    ");
    $trendStmt->execute($params);
    $trendRows = $trendStmt->fetchAll();

    $recentStmt = $pdo->prepare("
        SELECT a.appointment_id, a.appointment_date, a.start_time, a.status, a.total_price,
               c.full_name AS customer_name, s.service_name, r.room_code
        FROM appointments a
        INNER JOIN customers c ON c.id = a.customer_id
        INNER JOIN services s ON s.service_id = a.service_id
        INNER JOIN rooms r ON r.room_id = a.room_id
        WHERE $where
        ORDER BY a.appointment_date DESC, a.start_time DESC, a.appointment_id DESC
        LIMIT 5
    ");
    $recentStmt->execute($params);
    $recentRows = $recentStmt->fetchAll();

    // CSV export uses the selected report type and the same date filters.
    if ($export === 'csv') {
        $exportSql = "
            SELECT a.appointment_id, a.appointment_date, a.start_time, a.end_time,
                   c.full_name AS customer, c.email, s.service_name, r.room_code,
                   a.guest_count, a.status, a.total_price
            FROM appointments a
            INNER JOIN customers c ON c.id=a.customer_id
            INNER JOIN services s ON s.service_id=a.service_id
            INNER JOIN rooms r ON r.room_id=a.room_id
            WHERE $where ORDER BY a.appointment_date, a.start_time
        ";
        $exportStmt = $pdo->prepare($exportSql);
        $exportStmt->execute($params);
        $filename = 'aura-' . ($reportType !== '' ? preg_replace('/[^a-z0-9-]/i','-', $reportType) : 'analytics') . '-' . $startDate . '-to-' . $endDate . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Reference No.','Date','Start Time','End Time','Customer','Email','Service','Room','Guests','Status','Total Price']);
        while ($row = $exportStmt->fetch()) {
            fputcsv($out, [
                'AURA-' . date('Ymd', strtotime($row['appointment_date'])) . '-' . str_pad((string)$row['appointment_id'],3,'0',STR_PAD_LEFT),
                $row['appointment_date'], $row['start_time'], $row['end_time'], $row['customer'],
                $row['email'], $row['service_name'], $row['room_code'], $row['guest_count'],
                $row['status'], $row['total_price']
            ]);
        }
        fclose($out);
        exit;
    }
} catch (PDOException $e) {
    error_log('AURA reports dashboard: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to generate reports. Please verify the existing AURA database schema.');
}

$totalAppointments = (int)($summary['total'] ?? 0);
$completed = (int)($summary['completed'] ?? 0);
$pending = (int)($summary['pending'] ?? 0);
$cancelled = (int)($summary['cancelled'] ?? 0);
$revenue = (float)($summary['revenue'] ?? 0);
$serviceTotal = array_sum(array_map(static fn($r) => (int)$r['bookings'], $serviceRows));
$palette = ['#07552c','#3c963e','#cce8a5','#ffe28b','#d8dadd'];
$serviceColors = [];
foreach ($serviceRows as $i => $row) {
    $serviceColors[] = $palette[$i % count($palette)];
}
$trendMax = 5;
foreach ($trendRows as $row) $trendMax = max($trendMax, (int)$row['total']);
$trendPoints = [];
$chartW = 420; $chartH = 170; $left = 32; $top = 12;
$countTrend = max(1, count($trendRows));
foreach ($trendRows as $i => $row) {
    $x = $left + ($countTrend === 1 ? $chartW/2 : $i * ($chartW / ($countTrend - 1)));
    $y = $top + $chartH - ((int)$row['total'] / $trendMax) * $chartH;
    $trendPoints[] = round($x,1) . ',' . round($y,1);
}
$linePoints = implode(' ', $trendPoints);
$areaPoints = $linePoints !== '' ? $left . ',' . ($top+$chartH) . ' ' . $linePoints . ' ' . ($left+$chartW) . ',' . ($top+$chartH) : '';
$peak = null;
foreach ($trendRows as $row) if ($peak === null || (int)$row['total'] > (int)$peak['total']) $peak = $row;
$previousStart = date('Y-m-d', strtotime($startDate . ' -' . $rangeDays . ' days'));
$previousEnd = date('Y-m-d', strtotime($startDate . ' -1 day'));
$previousStmt = $pdo->prepare("SELECT COUNT(*) AS total FROM appointments WHERE appointment_date BETWEEN ? AND ? AND status NOT IN ('Cancelled','Rejected')");
$previousStmt->execute([$previousStart, $previousEnd]);
$previousCount = (int)$previousStmt->fetchColumn();
$currentCount = $totalAppointments - $cancelled;
$growth = $previousCount > 0 ? (($currentCount - $previousCount) / $previousCount) * 100 : null;
$adminName = $_SESSION['admin_name'] ?? 'Admin';
$exportUrl = 'admin-reports.php?' . http_build_query(['start'=>$startDate,'end'=>$endDate,'report'=>$reportType,'export'=>'csv']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports &amp; Analytics | AURA Wellness &amp; Spa</title>
<style>
:root{--green:#004b29;--green2:#08612e;--lime:#eaf3d4;--cream:#fbf6ef;--line:#e8dfd5;--ink:#10271b;--muted:#66736a;--shadow:0 3px 12px rgba(48,39,26,.08)}
*{box-sizing:border-box}body{margin:0;background:#faf5ee;color:#101914;font-family:Arial,Helvetica,sans-serif;font-size:14px}.admin-layout{min-height:100vh;display:flex}.sidebar{width:255px;flex:0 0 255px;background:linear-gradient(180deg,#003d25,#00462a 75%,#00351f);color:#fff;min-height:100vh;padding:22px 11px 18px;display:flex;flex-direction:column;position:fixed;inset:0 auto 0 0;z-index:5}.brand{text-align:center;height:126px;color:#fff}.brand-mark{font-size:37px;line-height:35px}.brand h1{font-family:Georgia,serif;font-weight:500;letter-spacing:3px;font-size:39px;margin:2px 0 0}.brand p{font-size:12px;letter-spacing:1.5px;margin:0}.portal{text-align:center;font-size:18px;font-weight:600;margin:7px 0 31px}.nav{display:flex;flex-direction:column;gap:7px}.nav a{color:#f7fff9;text-decoration:none;display:flex;align-items:center;gap:14px;padding:12px 16px;border-radius:11px;font-size:17px;white-space:nowrap}.nav a:hover,.nav a.active{background:linear-gradient(90deg,#367e26,#4e902c)}.nav-icon{width:24px;text-align:center;font-size:23px}.logout{margin:auto 13px 0;border:1px solid #d5d9c4;border-radius:28px;text-align:center;padding:12px;color:white;text-decoration:none;font-size:17px}.main{margin-left:255px;width:calc(100% - 255px);min-width:0}.topbar{height:73px;background:rgba(255,252,247,.94);border-bottom:1px solid #eee6dc;display:flex;align-items:center;justify-content:flex-end;gap:34px;padding:0 34px;position:sticky;top:0;z-index:4}.top-search{width:min(500px,48vw);height:44px;border:1px solid #cbd3cf;border-radius:15px;background:white;display:flex;align-items:center;padding:0 15px;gap:12px}.top-search span{font-size:25px}.top-search input{border:0;outline:0;width:100%;font-size:15px}.notification{font-size:25px;position:relative}.notification:after{content:"";position:absolute;width:10px;height:10px;background:#ed1b24;border-radius:50%;right:-2px;top:0}.admin-user{display:flex;align-items:center;gap:12px;font-size:17px;font-weight:700}.avatar{width:45px;height:45px;background:#003e27;color:#fff;border-radius:50%;display:grid;place-items:center;font-size:25px}.content{padding:14px 16px 30px}.hero{min-height:86px;display:flex;align-items:center;justify-content:space-between;gap:20px;padding:0 4px 10px;background:radial-gradient(ellipse at 85% 0%,rgba(101,132,48,.18),transparent 35%)}.hero h1{font-family:Georgia,serif;font-size:36px;color:#062e1c;margin:0 0 5px;font-weight:700}.hero p{font-size:17px;margin:0}.hero-actions{display:flex;align-items:center;gap:12px}.date-form{display:flex;align-items:center;gap:8px}.date-form input{height:42px;border:1px solid #b9c9c1;border-radius:12px;padding:0 10px;background:#fff;font:14px Arial;color:#17251c}.btn{border:0;border-radius:13px;padding:12px 19px;background:#004b29;color:white;font-weight:700;font-size:15px;text-decoration:none;display:inline-flex;align-items:center;gap:9px;cursor:pointer}.btn:hover{background:#08612e}.btn-outline{background:#fff;color:#16452b;border:1px solid #9bb9a9}.kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:14px;margin:8px 0 16px}.kpi{min-height:92px;border-radius:18px;padding:15px 18px;display:flex;align-items:center;gap:15px;background:linear-gradient(110deg,#f1f6df,#f8f6e9);box-shadow:var(--shadow);border:1px solid #f0eadd}.kpi.pending{background:linear-gradient(110deg,#fff3d9,#fff8ec)}.kpi.cancelled{background:linear-gradient(110deg,#ffe8e5,#fff1ed)}.kpi-icon{width:52px;height:52px;display:grid;place-items:center;color:#07582e;font-size:35px;flex:0 0 52px}.kpi.pending .kpi-icon{color:#99600a}.kpi.cancelled .kpi-icon{color:#b51f1f}.kpi-label{font-weight:700;font-size:15px;white-space:nowrap}.kpi-value{font-family:Georgia,serif;font-weight:700;font-size:34px;color:#092e1c;margin-top:2px;white-space:nowrap}.kpi.revenue .kpi-value{font-family:Arial,sans-serif;font-size:27px}.dashboard-grid{display:grid;grid-template-columns:1.12fr 1.08fr .88fr;gap:14px;margin-bottom:14px}.panel{background:rgba(255,252,247,.9);border:1px solid #eee4d9;border-radius:19px;box-shadow:var(--shadow);padding:15px;min-width:0}.panel-title{display:flex;align-items:center;gap:10px;font-family:Georgia,serif;font-size:21px;color:#062f1d;font-weight:700;margin:0 0 13px}.panel-title .ico{font-family:Arial,sans-serif;color:#07582e;font-size:25px}.trend-head{display:flex;justify-content:space-between;align-items:center}.trend-head select{border:1px solid #c5d1cc;border-radius:10px;padding:8px 12px;background:white;font-size:14px}.trend-svg{width:100%;height:230px;display:block}.chart-label{font:13px Arial;fill:#111}.service-layout{display:flex;align-items:center;gap:15px;min-height:220px}.donut{width:180px;height:180px;border-radius:50%;flex:0 0 180px;position:relative;background:conic-gradient(#07552c 0 37%,#3c963e 37% 61%,#cce8a5 61% 78%,#ffe28b 78% 90%,#d8dadd 90% 100%)}.donut:after{content:"";position:absolute;inset:44px;background:#fffdf8;border-radius:50%}.donut-center{position:absolute;inset:0;display:grid;place-content:center;text-align:center;z-index:1;font-weight:700;font-size:14px}.donut-center strong{font-size:25px}.legend{flex:1;min-width:0}.legend-row{display:flex;align-items:center;gap:8px;border-bottom:1px solid #eee8df;padding:9px 0;font-size:14px;white-space:normal}.swatch{width:14px;height:14px;border-radius:4px;flex:0 0 14px}.room-row{display:grid;grid-template-columns:48px 1fr 40px;gap:9px;align-items:center;margin:12px 0;font-weight:700;font-size:15px}.bar{height:18px;background:#eee8e1;border-radius:20px;overflow:hidden}.bar span{height:100%;display:block;border-radius:20px;background:linear-gradient(90deg,#07552c,#167e36)}.lower-grid{display:grid;grid-template-columns:.88fr 1.55fr .65fr;gap:14px}.insight{background:linear-gradient(100deg,#eef5d9,#f6f6e8);border-radius:14px;padding:12px 13px;margin:9px -2px;display:flex;align-items:center;gap:13px;min-height:64px}.insight-icon{font-size:25px;color:#087039}.insight strong{font-size:20px;white-space:nowrap}.insight p{font-size:13px;line-height:1.35;margin:0}.recent-head{display:flex;justify-content:space-between;align-items:center}.recent-head a{color:#07552c;font-weight:700}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;font-size:13px;white-space:nowrap}th{text-align:left;padding:10px 7px;border-bottom:1px solid #e9e2d9;font-weight:700}td{padding:9px 7px;border-bottom:1px solid #eee8e0}.status{display:inline-flex;align-items:center;gap:5px;border-radius:20px;padding:5px 10px;background:#e5f2d0;font-weight:700}.status.pending{background:#ffedbf}.status.cancelled,.status.rejected{background:#f8dedd}.report-buttons{display:flex;flex-direction:column;gap:9px}.report-buttons a{display:flex;align-items:center;gap:10px;padding:11px 12px;border:1px solid #9eb9ac;border-radius:12px;color:#101914;text-decoration:none;font-size:14px;background:#fffdf8}.report-buttons a:hover{background:#edf5e1}.report-buttons span{font-size:22px;color:#07552c}.empty{color:#6c756f;text-align:center;padding:25px}.footer-note{color:#79817b;font-size:12px;margin:12px 3px}.export-form{display:inline}.mobile-menu{display:none}
@media(max-width:1300px){.sidebar{width:220px;flex-basis:220px}.main{margin-left:220px;width:calc(100% - 220px)}.kpis{grid-template-columns:repeat(3,minmax(0,1fr))}.dashboard-grid{grid-template-columns:1fr 1fr}.dashboard-grid .panel:last-child{grid-column:1/-1}.lower-grid{grid-template-columns:1fr 1.4fr}.lower-grid .panel:last-child{grid-column:1/-1}.room-row{margin:8px 0}}
@media(max-width:900px){.sidebar{width:74px;padding:15px 7px}.brand h1,.brand p,.portal,.nav a span:not(.nav-icon),.logout{display:none}.brand{height:70px}.brand-mark{font-size:30px}.nav a{justify-content:center;padding:13px 5px}.nav-icon{font-size:23px}.main{margin-left:74px;width:calc(100% - 74px)}.topbar{padding:0 15px;gap:16px}.content{padding:12px}.hero{align-items:flex-start;flex-direction:column}.hero h1{font-size:30px}.hero-actions{width:100%;flex-wrap:wrap}.kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.dashboard-grid,.lower-grid{grid-template-columns:1fr}.dashboard-grid .panel:last-child,.lower-grid .panel:last-child{grid-column:auto}.service-layout{justify-content:center}.top-search{width:55vw}}
@media(max-width:560px){.top-search{display:none}.topbar{height:58px}.content{padding:10px}.hero h1{font-size:25px}.hero p{font-size:14px}.date-form{flex-wrap:wrap}.date-form input{width:calc(50% - 5px)}.kpis{grid-template-columns:1fr 1fr;gap:8px}.kpi{padding:10px;gap:7px;min-height:78px}.kpi-icon{width:35px;flex-basis:35px;font-size:25px}.kpi-label{font-size:12px}.kpi-value{font-size:25px}.kpi.revenue .kpi-value{font-size:18px}.service-layout{flex-direction:column}.donut{width:155px;height:155px;flex-basis:155px}.donut:after{inset:38px}.legend{width:100%}.panel{padding:12px}.panel-title{font-size:18px}}
</style>
</head>
<body>
<div class="admin-layout">
<aside class="sidebar">
  <div class="brand"><div class="brand-mark">♧</div><h1>AURA</h1><p>WELLNESS &amp; SPA</p></div>
  <div class="portal">Admin Portal</div>
  <nav class="nav">
    <a href="admin-dashboard.php"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
    <a href="admin-appointments.php"><span class="nav-icon">▦</span><span>Appointments</span></a>
    <a href="admin-customers.php"><span class="nav-icon">♧</span><span>Customers</span></a>
    <a href="admin-rooms.php"><span class="nav-icon">◇</span><span>Rooms &amp; Services</span></a>
    <a href="admin-therapists.php"><span class="nav-icon">♙</span><span>Therapists</span></a>
    <a href="admin-soundscapes.php"><span class="nav-icon">♫</span><span>Spa Soundscapes</span></a>
    <a href="admin-reports.php" class="active"><span class="nav-icon">▥</span><span>Reports &amp; Analytics</span></a>
    <a href="admin-settings.php"><span class="nav-icon">⚙</span><span>System Settings</span></a>
  </nav>
  <a class="logout" href="admin-logout.php">⇥ &nbsp; Log Out</a>
</aside>

<main class="main">
<header class="topbar">
  <form class="top-search" method="get" action="admin-appointments.php"><span>⌕</span><input type="text" name="search" placeholder="Search reports, bookings, or customers..."></form>
  <div class="notification">♧</div>
  <div class="admin-user"><div class="avatar">♟</div><?=h($adminName)?>⌄</div>
</header>

<div class="content">
<section class="hero">
  <div><h1>▥ &nbsp;Reports &amp; Analytics</h1><p>View appointment reports, service performance, room utilization, and revenue analytics.</p></div>
  <div class="hero-actions">
    <form class="date-form" method="get" action="admin-reports.php">
      <input type="date" name="start" value="<?=h($startDate)?>" aria-label="Start date">
      <span>–</span>
      <input type="date" name="end" value="<?=h($endDate)?>" aria-label="End date">
      <input type="hidden" name="trend" value="<?=h($trendMode)?>">
      <button class="btn btn-outline" type="submit">↻ Apply</button>
    </form>
    <a class="btn" href="<?=h($exportUrl)?>">⇩ &nbsp;Export Report</a>
  </div>
</section>

<section class="kpis">
  <article class="kpi"><div class="kpi-icon">▦</div><div><div class="kpi-label">Total Appointments</div><div class="kpi-value"><?=number_format($totalAppointments)?></div></div></article>
  <article class="kpi"><div class="kpi-icon">✓</div><div><div class="kpi-label">Completed</div><div class="kpi-value"><?=number_format($completed)?></div></div></article>
  <article class="kpi pending"><div class="kpi-icon">◷</div><div><div class="kpi-label">Pending</div><div class="kpi-value"><?=number_format($pending)?></div></div></article>
  <article class="kpi cancelled"><div class="kpi-icon">ⓧ</div><div><div class="kpi-label">Cancelled</div><div class="kpi-value"><?=number_format($cancelled)?></div></div></article>
  <article class="kpi revenue"><div class="kpi-icon">▤</div><div><div class="kpi-label">Total Revenue</div><div class="kpi-value"><?=peso($revenue)?></div></div></article>
</section>

<section class="dashboard-grid">
  <article class="panel">
    <div class="trend-head"><h2 class="panel-title"><span class="ico">▦</span>Appointment Trend</h2>
      <form method="get"><input type="hidden" name="start" value="<?=h($startDate)?>"><input type="hidden" name="end" value="<?=h($endDate)?>"><select name="trend" onchange="this.form.submit()"><option value="daily" <?=$trendMode==='daily'?'selected':''?>>Daily</option><option value="weekly" <?=$trendMode==='weekly'?'selected':''?>>Weekly</option><option value="monthly" <?=$trendMode==='monthly'?'selected':''?>>Monthly</option></select></form>
    </div>
    <?php if ($trendRows): ?>
    <svg class="trend-svg" viewBox="0 0 500 225" role="img" aria-label="Appointment trend chart">
      <?php for($i=0;$i<=4;$i++): $y=18+$i*42; $tick=(int)round($trendMax*(4-$i)/4); ?>
        <line x1="38" y1="<?=$y?>" x2="485" y2="<?=$y?>" stroke="#e9e7df" stroke-width="1"/>
        <text x="25" y="<?=$y+4?>" text-anchor="end" class="chart-label"><?=$tick?></text>
      <?php endfor; ?>
      <polygon points="<?=h($areaPoints)?>" fill="#dcebc7" opacity=".9"/>
      <polyline points="<?=h($linePoints)?>" fill="none" stroke="#07552c" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
      <?php foreach($trendRows as $i=>$row): $x=$left+($countTrend===1?$chartW/2:$i*($chartW/($countTrend-1))); $y=$top+$chartH-((int)$row['total']/$trendMax)*$chartH; ?>
        <circle cx="<?=$x?>" cy="<?=$y?>" r="4" fill="#fff" stroke="#07552c" stroke-width="3"/>
        <?php if($countTrend<=9 || $i%max(1,(int)ceil($countTrend/7))===0 || $i===$countTrend-1): ?>
          <text x="<?=$x?>" y="215" text-anchor="middle" class="chart-label"><?=h(date($trendMode==='monthly'?'M y':($trendMode==='weekly'?'M j':'M j'),strtotime($row['period'])))?></text>
        <?php endif; ?>
      <?php endforeach; ?>
    </svg>
    <?php else: ?><div class="empty">No appointment records for this date range.</div><?php endif; ?>
  </article>

  <article class="panel">
    <h2 class="panel-title"><span class="ico">♧</span>Service Popularity</h2>
    <div class="service-layout">
      <?php if($serviceTotal>0): ?>
      <div class="donut" style="background:conic-gradient(<?php $offset=0; $parts=[]; foreach($serviceRows as $i=>$sr){$pct=(int)round(((int)$sr['bookings']/$serviceTotal)*100);$parts[]=$serviceColors[$i].' '.$offset.'% '.($offset+$pct).'%';$offset+=$pct;} echo h(implode(',',$parts)); ?>)">
        <div class="donut-center"><strong><?=number_format($serviceTotal)?></strong>Total<br>Bookings</div>
      </div>
      <div class="legend">
        <?php foreach($serviceRows as $i=>$sr): $pct=(int)round(((int)$sr['bookings']/$serviceTotal)*100); ?>
        <div class="legend-row"><span class="swatch" style="background:<?=h($serviceColors[$i])?>"></span><span><?=h($sr['service_name'])?> – <?= $pct ?>%</span></div>
        <?php endforeach; ?>
      </div>
      <?php else: ?><div class="empty">No service bookings in this date range.</div><?php endif; ?>
    </div>
  </article>

  <article class="panel">
    <h2 class="panel-title"><span class="ico">▱</span>Room Utilization</h2>
    <?php foreach($roomRows as $room): $availableMinutes=$rangeDays*8*60; $util=$availableMinutes>0?min(100,(int)round(((float)$room['used_minutes']/$availableMinutes)*100)):0; ?>
      <div class="room-row"><span><?=h($room['room_code'])?></span><div class="bar"><span style="width:<?=$util?>%"></span></div><span><?=$util?>%</span></div>
    <?php endforeach; ?>
    <?php if(!$roomRows): ?><div class="empty">No active rooms found.</div><?php endif; ?>
  </article>
</section>

<section class="lower-grid">
  <article class="panel">
    <h2 class="panel-title"><span class="ico">♧</span>Key Insights</h2>
    <div class="insight"><span class="insight-icon">↗</span><strong><?= $growth===null?'—':(($growth>=0?'+':'').number_format($growth,0).'%') ?></strong><p><?= $growth===null?'Not enough previous-period data to compare.':'Change in non-cancelled bookings compared with the previous period.' ?></p></div>
    <div class="insight"><span class="insight-icon">♙</span><strong style="font-size:15px">Top Service</strong><p><?php if($serviceRows): ?><?=h($serviceRows[0]['service_name'])?> is the most booked service (<?= (int)round(((int)$serviceRows[0]['bookings']/max(1,$serviceTotal))*100) ?>%).<?php else: ?>No service data available for this period.<?php endif; ?></p></div>
    <div class="insight"><span class="insight-icon">▦</span><strong style="font-size:15px">Peak Day</strong><p><?php if($peak): ?>Highest number of appointments on <?=h(date('M j',strtotime($peak['period'])))?> (<?= (int)$peak['total'] ?> appointments).<?php else: ?>No peak day available yet.<?php endif; ?></p></div>
  </article>

  <article class="panel">
    <div class="recent-head"><h2 class="panel-title"><span class="ico">▦</span>Recent Appointments</h2><a href="admin-appointments.php">View All ↗</a></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Reference No.</th><th>Customer</th><th>Service</th><th>Room</th><th>Date &amp; Time</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach($recentRows as $row): $statusClass=strtolower((string)$row['status']); ?>
        <tr>
          <td>AURA-<?=h(date('Ymd',strtotime($row['appointment_date'])))?>-<?=h(str_pad((string)$row['appointment_id'],3,'0',STR_PAD_LEFT))?></td>
          <td><?=h($row['customer_name'])?></td><td><?=h($row['service_name'])?></td><td><?=h($row['room_code'])?></td>
          <td><?=h(date('M j',strtotime($row['appointment_date'])))?>, <?=h(date('g:i A',strtotime($row['start_time'])))?></td>
          <td><span class="status <?=h($statusClass)?>"><?=h($row['status'])?></span></td>
        </tr>
      <?php endforeach; ?>
      <?php if(!$recentRows): ?><tr><td colspan="6" class="empty">No appointments found for the selected dates.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </article>

  <article class="panel">
    <h2 class="panel-title"><span class="ico">▤</span>Generate Reports</h2>
    <div class="report-buttons">
      <a href="admin-reports.php?<?=h(http_build_query(['start'=>$startDate,'end'=>$endDate,'report'=>'appointment','export'=>'csv']))?>"><span>▦</span>Appointment Report</a>
      <a href="admin-reports.php?<?=h(http_build_query(['start'=>$startDate,'end'=>$endDate,'report'=>'revenue','export'=>'csv']))?>"><span>▤</span>Revenue Report</a>
      <a href="admin-reports.php?<?=h(http_build_query(['start'=>$startDate,'end'=>$endDate,'report'=>'room-utilization','export'=>'csv']))?>"><span>▱</span>Room Utilization Report</a>
      <a href="admin-reports.php?<?=h(http_build_query(['start'=>$startDate,'end'=>$endDate,'report'=>'service-popularity','export'=>'csv']))?>"><span>▥</span>Service Popularity Report</a>
    </div>
  </article>
</section>
<p class="footer-note">All figures are calculated from the current AURA Wellness &amp; Spa database and the selected appointment date range. Revenue includes completed appointments only.</p>
</div>
</main>
</div>
</body>
</html>
