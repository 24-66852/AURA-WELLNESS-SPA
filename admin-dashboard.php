
<?php
session_start();

require_once __DIR__ . "/config/database.php";

// Protect admin dashboard
if (
    !isset($_SESSION['admin_id']) ||
    ($_SESSION['admin_role'] ?? '') !== 'admin'
) {
    header("Location: admin-login.php");
    exit;
}

// Logout handler
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['logout'])) {
    session_unset();
    session_destroy();

    header("Location: admin-login.php");
    exit;
}

$adminName = $_SESSION['admin_name'] ?? 'Administrator';
$today = date('Y-m-d');

try {
    // Dashboard summary cards
    $totalAppointments = (int) $pdo->query("
        SELECT COUNT(*) FROM appointments
    ")->fetchColumn();

    $pendingAppointments = (int) $pdo->query("
        SELECT COUNT(*) FROM appointments
        WHERE status = 'Pending'
    ")->fetchColumn();

    $confirmedAppointments = (int) $pdo->query("
        SELECT COUNT(*) FROM appointments
        WHERE status = 'Confirmed'
    ")->fetchColumn();

    $totalCustomers = (int) $pdo->query("
        SELECT COUNT(*) FROM customers
    ")->fetchColumn();

    // Today's appointment status counts
    $statusStmt = $pdo->prepare("
        SELECT status, COUNT(*) AS total
        FROM appointments
        WHERE appointment_date = :today
        GROUP BY status
    ");
    $statusStmt->execute(['today' => $today]);

    $statusCounts = [
        'Confirmed' => 0,
        'Pending' => 0,
        'Completed' => 0,
        'Cancelled' => 0,
        'Rejected' => 0
    ];

    foreach ($statusStmt->fetchAll() as $row) {
        $status = ucfirst(strtolower($row['status']));

        if (isset($statusCounts[$status])) {
            $statusCounts[$status] = (int) $row['total'];
        }
    }

    $todayTotal = array_sum($statusCounts);

    // Today's appointments
    $todayStmt = $pdo->prepare("
        SELECT
            a.appointment_id,
            a.start_time,
            a.status,
            c.full_name,
            s.service_name,
            r.room_code
        FROM appointments a
        INNER JOIN customers c
            ON c.id = a.customer_id
        INNER JOIN services s
            ON s.service_id = a.service_id
        INNER JOIN rooms r
            ON r.room_id = a.room_id
        WHERE a.appointment_date = :today
        ORDER BY a.start_time ASC
    ");
    $todayStmt->execute(['today' => $today]);
    $todayAppointments = $todayStmt->fetchAll();

    // Monthly appointments: current month and previous five months
    $monthlyStmt = $pdo->query("
        SELECT
            DATE_FORMAT(appointment_date, '%Y-%m') AS month_key,
            COUNT(*) AS total
        FROM appointments
        WHERE appointment_date >= DATE_FORMAT(
            DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01'
        )
        AND appointment_date <= CURDATE()
        GROUP BY DATE_FORMAT(appointment_date, '%Y-%m')
        ORDER BY month_key ASC
    ");

    $monthlyResults = [];
    foreach ($monthlyStmt->fetchAll() as $row) {
        $monthlyResults[$row['month_key']] = (int) $row['total'];
    }

    $monthlyLabels = [];
    $monthlyValues = [];

    $monthCursor = new DateTime('first day of -5 months');
    $monthCursor->setDate(
        (int) date('Y', strtotime('-5 months')),
        (int) date('m', strtotime('-5 months')),
        1
    );

    for ($i = 0; $i < 6; $i++) {
        $key = $monthCursor->format('Y-m');

        $monthlyLabels[] = $monthCursor->format('M');
        $monthlyValues[] = $monthlyResults[$key] ?? 0;

        $monthCursor->modify('+1 month');
    }

} catch (PDOException $e) {
    error_log("AURA Dashboard Error: " . $e->getMessage());
    exit("Unable to load dashboard data. Please check the database connection and table structure.");
}

// Donut chart percentages
$chartTotal = max($todayTotal, 1);

$confirmedPercent = ($statusCounts['Confirmed'] / $chartTotal) * 100;
$pendingPercent = ($statusCounts['Pending'] / $chartTotal) * 100;
$completedPercent = ($statusCounts['Completed'] / $chartTotal) * 100;
$cancelledTotal = $statusCounts['Cancelled'] + $statusCounts['Rejected'];
$cancelledPercent = ($cancelledTotal / $chartTotal) * 100;

$confirmedEnd = $confirmedPercent;
$pendingEnd = $confirmedEnd + $pendingPercent;
$completedEnd = $pendingEnd + $completedPercent;
$cancelledEnd = $completedEnd + $cancelledPercent;

$donutStyle = "background: conic-gradient(
    #267a35 0% {$confirmedEnd}%,
    #ffd36b {$confirmedEnd}% {$pendingEnd}%,
    #a9ce83 {$pendingEnd}% {$completedEnd}%,
    #c9c9c9 {$completedEnd}% {$cancelledEnd}%,
    #e8e5dd {$cancelledEnd}% 100%
)";

$maxMonthly = max($monthlyValues);
$maxMonthly = max($maxMonthly, 1);

function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function statusClass($status) {
    $status = strtolower((string) $status);

    if ($status === 'confirmed') return 'confirmed';
    if ($status === 'pending') return 'pending';
    if ($status === 'completed') return 'completed';

    return 'cancelled';
}

function formatTime($time) {
    return date('g:i A', strtotime($time));
}

$displayDate = date('D, M j, Y');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Dashboard | AURA Wellness &amp; Spa</title>

    <link rel="stylesheet" href="assets/css/admin-dashboard.css">
</head>
<body>

<div class="admin-layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">

        <a href="admin-dashboard.php" class="sidebar-brand">
            <span class="brand-lotus">❀</span>
            <strong>AURA</strong>
            <small>WELLNESS &amp; SPA</small>
            <span class="portal-label">Admin Portal</span>
        </a>

        <nav class="sidebar-nav">
            <a href="admin-dashboard.php" class="nav-item active">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="admin-appointments.php" class="nav-item">
                <span class="nav-icon">▦</span>
                <span>Appointments</span>
            </a>

            <a href="admin-customers.php" class="nav-item">
                <span class="nav-icon">♧</span>
                <span>Customers</span>
            </a>

            <a href="admin-rooms.php" class="nav-item">
                <span class="nav-icon">◈</span>
                <span>Rooms &amp; Services</span>
            </a>

            <a href="admin-therapists.php" class="nav-item">
                <span class="nav-icon">♙</span>
                <span>Therapists</span>
            </a>

            <a href="admin-soundscapes.php" class="nav-item">
                <span class="nav-icon">♫</span>
                <span>Spa Soundscapes</span>
            </a>

            <a href="admin-reports.php" class="nav-item">
                <span class="nav-icon">▥</span>
                <span>Reports &amp; Analytics</span>
            </a>

            <a href="admin-settings.php" class="nav-item">
                <span class="nav-icon">⚙</span>
                <span>System Settings</span>
            </a>
        </nav>

        <form method="POST" class="logout-form">
            <button type="submit" name="logout" value="1" class="logout-button">
                <span>⇥</span> Log Out
            </button>
        </form>

    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <div class="mobile-brand">AURA <span>Admin</span></div>

            <div class="topbar-search">
                <span>⌕</span>
                <input
                    type="search"
                    id="dashboardSearch"
                    placeholder="Search appointment, customer, or reference no."
                >
            </div>

            <div class="topbar-actions">
                <a href="admin-appointments.php" class="notification-button" title="View appointments">
                    ♧
                    <?php if ($pendingAppointments > 0): ?>
                        <span class="notification-dot"></span>
                    <?php endif; ?>
                </a>

                <div class="admin-profile">
                    <span class="profile-avatar">♟</span>
                    <span><?= e($adminName) ?></span>
                    <span class="profile-arrow">⌄</span>
                </div>
            </div>

        </header>

        <!-- DASHBOARD CONTENT -->
        <div class="dashboard-content">

            <!-- PAGE HEADING -->
            <section class="dashboard-heading">
                <div>
                    <h1>Dashboard Overview</h1>
                    <p>Welcome back, <?= e($adminName) ?>! Here's an overview of the spa's operations today.</p>
                </div>

                <div class="date-display">
                    <span>▦</span>
                    <?= e($displayDate) ?>
                </div>
            </section>

            <!-- SUMMARY CARDS -->
            <section class="summary-grid">

                <article class="summary-card appointments-card">
                    <div class="summary-icon">▦</div>
                    <div class="summary-details">
                        <h3>Total Appointments</h3>
                        <strong><?= number_format($totalAppointments) ?></strong>
                        <p>All recorded appointments</p>
                    </div>
                    <span class="summary-watermark">▦</span>
                </article>

                <article class="summary-card pending-card">
                    <div class="summary-icon">◷</div>
                    <div class="summary-details">
                        <h3>Pending Requests</h3>
                        <strong><?= number_format($pendingAppointments) ?></strong>
                        <p>Awaiting confirmation</p>
                    </div>
                    <span class="summary-watermark">◷</span>
                </article>

                <article class="summary-card confirmed-card">
                    <div class="summary-icon">✓</div>
                    <div class="summary-details">
                        <h3>Confirmed</h3>
                        <strong><?= number_format($confirmedAppointments) ?></strong>
                        <p>Confirmed appointments</p>
                    </div>
                    <span class="summary-watermark">✓</span>
                </article>

                <article class="summary-card customers-card">
                    <div class="summary-icon">♧</div>
                    <div class="summary-details">
                        <h3>Total Customers</h3>
                        <strong><?= number_format($totalCustomers) ?></strong>
                        <p>Registered customers</p>
                    </div>
                    <span class="summary-watermark">♧</span>
                </article>

            </section>

            <!-- CHARTS AND TODAY'S APPOINTMENTS -->
            <section class="dashboard-middle">

                <!-- APPOINTMENT STATUS -->
                <article class="dashboard-panel status-panel">
                    <h2><span class="panel-icon">▦</span> Appointment Status Today</h2>

                    <div class="status-content">

                        <div class="donut-chart" style="<?= e($donutStyle) ?>">
                            <div class="donut-hole">
                                <strong><?= number_format($todayTotal) ?></strong>
                                <span>Appointments</span>
                            </div>
                        </div>

                        <div class="status-legend">

                            <div class="legend-item">
                                <span class="legend-color confirmed-color"></span>
                                <span>Confirmed</span>
                                <strong><?= $statusCounts['Confirmed'] ?> (<?= round($confirmedPercent) ?>%)</strong>
                            </div>

                            <div class="legend-item">
                                <span class="legend-color pending-color"></span>
                                <span>Pending</span>
                                <strong><?= $statusCounts['Pending'] ?> (<?= round($pendingPercent) ?>%)</strong>
                            </div>

                            <div class="legend-item">
                                <span class="legend-color completed-color"></span>
                                <span>Completed</span>
                                <strong><?= $statusCounts['Completed'] ?> (<?= round($completedPercent) ?>%)</strong>
                            </div>

                            <div class="legend-item">
                                <span class="legend-color cancelled-color"></span>
                                <span>Cancelled / Rejected</span>
                                <strong><?= $cancelledTotal ?> (<?= round($cancelledPercent) ?>%)</strong>
                            </div>

                        </div>
                    </div>
                </article>

                <!-- TODAY'S APPOINTMENTS -->
                <article class="dashboard-panel today-panel">
                    <div class="panel-heading">
                        <h2><span class="panel-icon">▦</span> Today's Appointments</h2>
                        <a href="admin-appointments.php">View All →</a>
                    </div>

                    <div class="table-wrapper">
                        <table class="appointments-table" id="todayAppointmentsTable">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Customer</th>
                                    <th>Service</th>
                                    <th>Room</th>
                                    <th>Status</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (count($todayAppointments) > 0): ?>
                                    <?php foreach ($todayAppointments as $appointment): ?>
                                        <tr>
                                            <td><?= e(formatTime($appointment['start_time'])) ?></td>
                                            <td><?= e($appointment['full_name']) ?></td>
                                            <td><?= e($appointment['service_name']) ?></td>
                                            <td><?= e($appointment['room_code']) ?></td>
                                            <td>
                                                <span class="status-badge <?= e(statusClass($appointment['status'])) ?>">
                                                    <?= e($appointment['status']) ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="empty-table">
                                            No appointments scheduled for today.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <p class="search-empty" id="searchEmpty" hidden>
                        No matching appointments found.
                    </p>
                </article>

            </section>

            <!-- MONTHLY APPOINTMENTS AND QUICK ACTIONS -->
            <section class="dashboard-bottom">

                <article class="dashboard-panel monthly-panel">
                    <h2><span class="panel-icon">▥</span> Monthly Appointments</h2>

                    <div class="bar-chart">
                        <div class="chart-y-labels">
                            <?php
                            $chartMax = max(5, (int) (ceil($maxMonthly / 5) * 5));
                            for ($tick = $chartMax; $tick >= 0; $tick -= max(1, (int) ($chartMax / 5))):
                            ?>
                                <span><?= $tick ?></span>
                            <?php endfor; ?>
                        </div>

                        <div class="chart-bars">
                            <?php foreach ($monthlyLabels as $index => $label): ?>
                                <?php
                                    $barHeight = ($monthlyValues[$index] / $chartMax) * 100;
                                    $isCurrentMonth = $index === 5;
                                ?>
                                <div class="bar-column">
                                    <div class="bar-value"><?= $monthlyValues[$index] ?></div>
                                    <div
                                        class="bar <?= $isCurrentMonth ? 'current-month' : '' ?>"
                                        style="height: <?= max(2, $barHeight) ?>%;"
                                        title="<?= e($label) ?>: <?= $monthlyValues[$index] ?> appointments"
                                    ></div>
                                    <span class="bar-label"><?= e($label) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </article>

                <article class="dashboard-panel quick-actions-panel">
                    <h2><span class="panel-icon">ϟ</span> Quick Actions</h2>

                    <div class="quick-actions-grid">

                        <a href="admin-appointments.php" class="quick-action">
                            <span>▦</span>
                            <strong>Create<br>Appointment</strong>
                        </a>

                        <a href="admin-rooms.php" class="quick-action">
                            <span>▱</span>
                            <strong>Manage<br>Rooms</strong>
                        </a>

                        <a href="admin-soundscapes.php" class="quick-action">
                            <span>♫</span>
                            <strong>Manage<br>Soundscapes</strong>
                        </a>

                        <a href="admin-reports.php" class="quick-action">
                            <span>▥</span>
                            <strong>View<br>Reports</strong>
                        </a>

                    </div>
                </article>

            </section>

        </div>
    </main>
</div>

<script>
const dashboardSearch = document.getElementById("dashboardSearch");
const appointmentRows = document.querySelectorAll(
    "#todayAppointmentsTable tbody tr"
);
const searchEmpty = document.getElementById("searchEmpty");

dashboardSearch.addEventListener("input", function () {
    const searchValue = this.value.toLowerCase().trim();
    let visibleRows = 0;

    appointmentRows.forEach(function (row) {
        if (row.querySelector(".empty-table")) {
            return;
        }

        const rowText = row.textContent.toLowerCase();
        const matches = rowText.includes(searchValue);

        row.style.display = matches ? "" : "none";

        if (matches) {
            visibleRows++;
        }
    });

    searchEmpty.hidden = searchValue === "" || visibleRows > 0;
});
</script>

</body>
</html>
