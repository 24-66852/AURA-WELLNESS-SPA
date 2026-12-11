
<?php
session_start();
date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/config/database.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit('Database connection is not available. Check config/database.php.');
}

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function peso(mixed $amount): string {
    return '₱' . number_format((float)$amount, 0);
}

function timeLabel(mixed $time): string {
    return date('g:i A', strtotime($time));
}

function dateLabel(mixed $date): string {
    return date('M j, Y', strtotime($date));
}

if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

$customerId = (int)$_SESSION['customer_id'];

$customerStmt = $pdo->prepare(
    "SELECT id, full_name, email
     FROM customers
     WHERE id = ?
     LIMIT 1"
);
$customerStmt->execute([$customerId]);
$customer = $customerStmt->fetch();

if (!$customer) {
    session_destroy();
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['my_bookings_csrf'])) {
    $_SESSION['my_bookings_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['my_bookings_csrf'];

$serviceImages = [
    'Single Room Massage' => 'assets/images/single-room-massage.jpg',
    'Couples Suite' => 'assets/images/couples-suite.jpg',
    'Barkada / Family Spa Lounge' => 'assets/images/family-spa-lounge.jpg'
];

$timeOptions = [
    '09:00' => '9:00 AM – 10:00 AM',
    '10:00' => '10:00 AM – 11:00 AM',
    '11:00' => '11:00 AM – 12:00 PM',
    '13:00' => '1:00 PM – 2:00 PM',
    '14:00' => '2:00 PM – 3:00 PM',
    '15:00' => '3:00 PM – 4:00 PM',
    '16:00' => '4:00 PM – 5:00 PM',
    '17:00' => '5:00 PM – 6:00 PM'
];

$notice = '';
$error = '';

/*
|--------------------------------------------------------------------------
| Load appointment details for the logged-in customer
|--------------------------------------------------------------------------
*/
function loadCustomerBookings(PDO $pdo, int $customerId): array {
    $stmt = $pdo->prepare(
        "SELECT
            a.appointment_id,
            a.customer_id,
            a.service_id,
            a.room_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.cleaning_until,
            a.guest_count,
            a.total_price,
            a.status,
            s.service_name,
            s.duration_minutes,
            r.room_code,
            r.room_type,
            r.capacity,
            sp.soundscape_type,
            sp.volume_level,
            sp.notes,
            therapist_assignments.assigned_therapists
         FROM appointments a
         INNER JOIN services s
            ON s.service_id = a.service_id
         LEFT JOIN rooms r
            ON r.room_id = a.room_id
         LEFT JOIN soundscape_preferences sp
            ON sp.appointment_id = a.appointment_id
         LEFT JOIN (
            SELECT
                atx.appointment_id,
                GROUP_CONCAT(t.full_name ORDER BY t.full_name SEPARATOR ', ') AS assigned_therapists
            FROM appointment_therapists atx
            INNER JOIN therapists t
                ON t.therapist_id = atx.therapist_id
            GROUP BY atx.appointment_id
         ) therapist_assignments
            ON therapist_assignments.appointment_id = a.appointment_id
         WHERE a.customer_id = ?
         ORDER BY a.appointment_date DESC, a.start_time DESC, a.appointment_id DESC"
    );

    $stmt->execute([$customerId]);
    return $stmt->fetchAll();
}

/*
|--------------------------------------------------------------------------
| Handle cancel and edit actions
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Your session has expired. Please refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $appointmentId = (int)($_POST['appointment_id'] ?? 0);

        $findStmt = $pdo->prepare(
            "SELECT a.*, s.service_name, s.duration_minutes
             FROM appointments a
             INNER JOIN services s ON s.service_id = a.service_id
             WHERE a.appointment_id = ?
               AND a.customer_id = ?
             LIMIT 1"
        );
        $findStmt->execute([$appointmentId, $customerId]);
        $target = $findStmt->fetch();

        if (!$target) {
            $error = 'The selected booking could not be found.';
        } elseif ($action === 'cancel') {
            if (!in_array($target['status'], ['Pending', 'Confirmed'], true)) {
                $error = 'This booking can no longer be cancelled.';
            } else {
                $cancelStmt = $pdo->prepare(
                    "UPDATE appointments
                     SET status = 'Cancelled'
                     WHERE appointment_id = ?
                       AND customer_id = ?
                       AND status IN ('Pending', 'Confirmed')"
                );
                $cancelStmt->execute([$appointmentId, $customerId]);

                if ($cancelStmt->rowCount() > 0) {
                    $notice = 'Your booking has been cancelled successfully.';
                } else {
                    $error = 'The booking status has changed. Please refresh and try again.';
                }
            }
        } elseif ($action === 'edit') {
            if ($target['status'] !== 'Pending') {
                $error = 'Only pending bookings can be edited.';
            } else {
                $newDate = trim($_POST['appointment_date'] ?? '');
                $newTime = trim($_POST['start_time'] ?? '');
                $newRoomId = (int)($_POST['room_id'] ?? 0);

                $dateObject = DateTime::createFromFormat('Y-m-d', $newDate);
                $validDate = $dateObject
                    && $dateObject->format('Y-m-d') === $newDate
                    && $newDate >= date('Y-m-d');

                if (!$validDate) {
                    $error = 'Please choose a valid appointment date.';
                } elseif (!array_key_exists($newTime, $timeOptions)) {
                    $error = 'Please choose a valid appointment time.';
                } else {
                    $roomStmt = $pdo->prepare(
                        "SELECT room_id, room_code, room_type, capacity, room_status
                         FROM rooms
                         WHERE room_id = ?
                           AND active = 1
                         LIMIT 1"
                    );
                    $roomStmt->execute([$newRoomId]);
                    $newRoom = $roomStmt->fetch();

                    if (!$newRoom) {
                        $error = 'The selected room is not available.';
                    } elseif ($newRoom['room_type'] !== $target['service_name']) {
                        $error = 'The selected room does not match this service.';
                    } elseif ($newRoom['room_status'] !== 'Available') {
                        $error = 'The selected room is currently unavailable.';
                    } elseif ((int)$newRoom['capacity'] < (int)$target['guest_count']) {
                        $error = 'The selected room does not have enough capacity.';
                    } else {
                        $startDateTime = new DateTime($newDate . ' ' . $newTime . ':00');

                        $endDateTime = clone $startDateTime;
                        $endDateTime->modify('+' . (int)$target['duration_minutes'] . ' minutes');

                        $cleaningDateTime = clone $endDateTime;
                        $cleaningDateTime->modify('+30 minutes');

                        if ($newDate === date('Y-m-d') && $startDateTime <= new DateTime()) {
                            $error = 'Please choose a time later than the current time.';
                        } else {
                            try {
                                $pdo->beginTransaction();

                                $lockStmt = $pdo->prepare(
                                    "SELECT room_id
                                     FROM rooms
                                     WHERE room_id = ?
                                     FOR UPDATE"
                                );
                                $lockStmt->execute([$newRoomId]);

                                $availabilityStmt = $pdo->prepare(
                                    "SELECT COUNT(*)
                                     FROM appointments
                                     WHERE room_id = ?
                                       AND appointment_date = ?
                                       AND status IN ('Pending', 'Confirmed')
                                       AND appointment_id <> ?
                                       AND start_time < ?
                                       AND cleaning_until > ?"
                                );
                                $availabilityStmt->execute([
                                    $newRoomId,
                                    $newDate,
                                    $appointmentId,
                                    $cleaningDateTime->format('H:i:s'),
                                    $startDateTime->format('H:i:s')
                                ]);

                                if ((int)$availabilityStmt->fetchColumn() > 0) {
                                    throw new RuntimeException(
                                        'That room and time are already booked. Please choose another schedule.'
                                    );
                                }

                                $updateStmt = $pdo->prepare(
                                    "UPDATE appointments
                                     SET room_id = ?,
                                         appointment_date = ?,
                                         start_time = ?,
                                         end_time = ?,
                                         cleaning_until = ?
                                     WHERE appointment_id = ?
                                       AND customer_id = ?
                                       AND status = 'Pending'"
                                );

                                $updateStmt->execute([
                                    $newRoomId,
                                    $newDate,
                                    $startDateTime->format('H:i:s'),
                                    $endDateTime->format('H:i:s'),
                                    $cleaningDateTime->format('H:i:s'),
                                    $appointmentId,
                                    $customerId
                                ]);

                                $pdo->commit();
                                $notice = 'Your booking details have been updated.';
                            } catch (Throwable $ex) {
                                if ($pdo->inTransaction()) {
                                    $pdo->rollBack();
                                }

                                $error = $ex instanceof RuntimeException
                                    ? $ex->getMessage()
                                    : 'The booking could not be updated. Please try again.';
                            }
                        }
                    }
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Fetch bookings and status counts
|--------------------------------------------------------------------------
*/
$bookings = loadCustomerBookings($pdo, $customerId);

$filter = $_GET['status'] ?? 'All';
$validFilters = ['All', 'Pending', 'Confirmed', 'Completed', 'Cancelled'];

if (!in_array($filter, $validFilters, true)) {
    $filter = 'All';
}

$counts = [
    'All' => count($bookings),
    'Pending' => 0,
    'Confirmed' => 0,
    'Completed' => 0,
    'Cancelled' => 0
];

foreach ($bookings as $booking) {
    $status = $booking['status'];

    if (isset($counts[$status])) {
        $counts[$status]++;
    }
}

$filteredBookings = array_values(array_filter(
    $bookings,
    fn($booking) => $filter === 'All' || $booking['status'] === $filter
));

$selectedId = (int)($_GET['id'] ?? 0);
$selectedBooking = null;

foreach ($filteredBookings as $booking) {
    if ((int)$booking['appointment_id'] === $selectedId) {
        $selectedBooking = $booking;
        break;
    }
}

if (!$selectedBooking && !empty($filteredBookings)) {
    $selectedBooking = $filteredBookings[0];
}

$availableRooms = [];

if ($selectedBooking) {
    $roomsStmt = $pdo->prepare(
        "SELECT room_id, room_code, room_type, capacity, room_status
         FROM rooms
         WHERE active = 1
           AND room_type = ?
           AND capacity >= ?
         ORDER BY room_code"
    );
    $roomsStmt->execute([
        $selectedBooking['service_name'],
        (int)$selectedBooking['guest_count']
    ]);
    $availableRooms = $roomsStmt->fetchAll();
}

$volumeLabels = [
    25 => 'Low',
    50 => 'Medium',
    75 => 'High',
    100 => 'Maximum'
];

$selectedVolume = $selectedBooking
    ? ($volumeLabels[(int)$selectedBooking['volume_level']] ?? 'Medium')
    : 'Not specified';

$referenceNumber = '';

if ($selectedBooking) {
    $referenceNumber = 'AURA-' .
        date('Ymd', strtotime($selectedBooking['appointment_date'])) .
        '-' .
        str_pad((string)$selectedBooking['appointment_id'], 3, '0', STR_PAD_LEFT);
}

$canEdit = $selectedBooking && $selectedBooking['status'] === 'Pending';
$canCancel = $selectedBooking && in_array(
    $selectedBooking['status'],
    ['Pending', 'Confirmed'],
    true
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Bookings | AURA Wellness &amp; Spa</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="assets/css/my-bookings.css">
</head>
<body>

<header class="site-header">
    <a class="brand" href="home.php">
        <span class="brand-mark">♧</span>
        <span class="brand-name">
            AURA
            <small>— WELLNESS &amp; SPA —</small>
        </span>
    </a>

    <button class="mobile-menu" id="mobileMenu" type="button" aria-label="Toggle navigation">☰</button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
        <a href="my_bookings.php" class="active" aria-current="page">My Bookings</a>
    </nav>

    <div class="header-actions">
        <a class="account-link" href="my_bookings.php">◉ My Account</a>
        <a class="book-button" href="booking.php">▦ Book Appointment</a>
    </div>
</header>

<section class="my-bookings-hero">
    <div class="my-bookings-hero-content">
        <h1>My Bookings</h1>
        <div class="hero-decoration"><span></span> ❧</div>
        <p>View and manage your spa appointments, check their status, and see your booking history.</p>
    </div>
</section>

<main class="my-bookings-container">

    <?php if ($notice !== ''): ?>
        <div class="dashboard-alert alert-success"><?= e($notice) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="dashboard-alert alert-error"><?= e($error) ?></div>
    <?php endif; ?>

    <nav class="booking-filters" aria-label="Filter bookings">
        <?php
        $filterIcons = [
            'All' => '☷',
            'Pending' => '◷',
            'Confirmed' => '✓',
            'Completed' => '✓',
            'Cancelled' => '×'
        ];

        foreach ($validFilters as $filterName):
            $filterUrl = 'my_bookings.php?status=' . urlencode($filterName);
        ?>
            <a
                class="filter-pill <?= $filter === $filterName ? 'active' : '' ?>"
                href="<?= e($filterUrl) ?>"
            >
                <span class="filter-icon"><?= e($filterIcons[$filterName]) ?></span>
                <?= e($filterName === 'All' ? 'All Bookings' : $filterName) ?>
                (<?= (int)$counts[$filterName] ?>)
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="dashboard-layout">

        <section class="booking-list-panel">
            <?php if (empty($filteredBookings)): ?>
                <div class="empty-bookings">
                    <span class="empty-icon">▦</span>
                    <h2>No <?= $filter === 'All' ? '' : e(strtolower($filter)) . ' ' ?>bookings found</h2>
                    <p>Your appointments will appear here after you submit a booking.</p>
                    <a href="booking.php" class="primary-action">Book an Appointment</a>
                </div>
            <?php else: ?>

                <?php foreach ($filteredBookings as $booking): ?>
                    <?php
                    $bookingId = (int)$booking['appointment_id'];
                    $isSelected = $selectedBooking
                        && $bookingId === (int)$selectedBooking['appointment_id'];

                    $serviceImage = $serviceImages[$booking['service_name']]
                        ?? 'assets/images/spa-ambience.jpg';

                    $reference = 'AURA-' .
                        date('Ymd', strtotime($booking['appointment_date'])) .
                        '-' .
                        str_pad((string)$bookingId, 3, '0', STR_PAD_LEFT);

                    $statusClass = strtolower($booking['status']);
                    ?>
                    <a
                        class="booking-card <?= $isSelected ? 'selected' : '' ?>"
                        href="my_bookings.php?status=<?= urlencode($filter) ?>&id=<?= $bookingId ?>"
                    >
                        <img
                            class="booking-card-image"
                            src="<?= e($serviceImage) ?>"
                            alt="<?= e($booking['service_name']) ?>"
                        >

                        <div class="booking-card-content">
                            <h2><?= e($reference) ?></h2>
                            <h3><?= e($booking['service_name']) ?></h3>

                            <div class="booking-card-meta">
                                <span>▦ <?= e(dateLabel($booking['appointment_date'])) ?></span>
                                <span>◷ <?= e(timeLabel($booking['start_time'])) ?> – <?= e(timeLabel($booking['end_time'])) ?></span>
                                <span>♟ <?= (int)$booking['guest_count'] ?> <?= (int)$booking['guest_count'] === 1 ? 'Person' : 'Persons' ?></span>
                            </div>
                        </div>

                        <span class="status-badge status-<?= e($statusClass) ?>">
                            <?php if ($booking['status'] === 'Pending'): ?>⌛<?php
                            elseif ($booking['status'] === 'Confirmed'): ?>●<?php
                            elseif ($booking['status'] === 'Completed'): ?>✓<?php
                            else: ?>×<?php endif; ?>
                            <?= e($booking['status'] === 'Pending' ? 'Pending Confirmation' : $booking['status']) ?>
                        </span>

                        <span class="card-arrow">›</span>
                    </a>
                <?php endforeach; ?>

            <?php endif; ?>
        </section>

        <aside class="booking-details-panel">
            <?php if ($selectedBooking): ?>
                <div class="details-heading">
                    <span class="details-heading-icon">▦</span>
                    <h2>Booking Details</h2>
                    <span class="reference-tag"><?= e($referenceNumber) ?></span>
                </div>

                <div class="details-table">
                    <div class="detail-row">
                        <span class="detail-label"><b>♧</b> Service</span>
                        <strong><?= e($selectedBooking['service_name']) ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>♟</b> Number of Guests</span>
                        <strong>
                            <?= (int)$selectedBooking['guest_count'] ?>
                            <?= (int)$selectedBooking['guest_count'] === 1 ? 'Person' : 'Persons' ?>
                        </strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>▤</b> Room</span>
                        <strong><?= e($selectedBooking['room_code'] ?? 'Not assigned') ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>♙</b> Assigned Therapist</span>
                        <strong><?= e($selectedBooking['assigned_therapists'] ?: 'Not yet assigned') ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>▦</b> Appointment Date</span>
                        <strong><?= e(dateLabel($selectedBooking['appointment_date'])) ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>◷</b> Appointment Time</span>
                        <strong>
                            <?= e(timeLabel($selectedBooking['start_time'])) ?>
                            – <?= e(timeLabel($selectedBooking['end_time'])) ?>
                        </strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>♫</b> Spa Soundscape</span>
                        <strong><?= e($selectedBooking['soundscape_type'] ?? 'Not specified') ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>◖</b> Volume</span>
                        <strong><?= e($selectedVolume) ?></strong>
                    </div>

                    <div class="detail-row">
                        <span class="detail-label"><b>▤</b> Additional Requests</span>
                        <strong><?= e($selectedBooking['notes'] ?: 'None') ?></strong>
                    </div>
                </div>

                <div class="details-total">
                    <span>◇ &nbsp; Total Price</span>
                    <strong><?= e(peso($selectedBooking['total_price'])) ?></strong>
                </div>

                <div class="details-actions">
                    <?php if ($canEdit): ?>
                        <button class="outline-action" type="button" id="openEditModal">
                            ✎ &nbsp; Edit Booking
                        </button>
                    <?php else: ?>
                        <button class="outline-action" type="button" disabled>
                            ✎ &nbsp; Edit Booking
                        </button>
                    <?php endif; ?>

                    <?php if ($canCancel): ?>
                        <form method="POST" class="cancel-form" onsubmit="return confirm('Are you sure you want to cancel this booking?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" value="cancel">
                            <input type="hidden" name="appointment_id" value="<?= (int)$selectedBooking['appointment_id'] ?>">
                            <button class="cancel-action" type="submit">× &nbsp; Cancel Booking</button>
                        </form>
                    <?php else: ?>
                        <button class="cancel-action" type="button" disabled>× &nbsp; Cancel Booking</button>
                    <?php endif; ?>

                    <a href="booking.php" class="book-again-action">
                        ▦ &nbsp; Book Another Appointment
                    </a>
                </div>

                <?php if ($canEdit): ?>
                    <div class="edit-modal" id="editModal" aria-hidden="true">
                        <div class="edit-modal-backdrop" id="closeEditBackdrop"></div>

                        <div class="edit-modal-content" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
                            <button class="modal-close" type="button" id="closeEditModal" aria-label="Close">×</button>
                            <h2 id="editModalTitle">Edit Booking</h2>
                            <p>Update your appointment schedule and preferred room.</p>

                            <form method="POST" class="edit-booking-form">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="edit">
                                <input type="hidden" name="appointment_id" value="<?= (int)$selectedBooking['appointment_id'] ?>">

                                <label for="editDate">Appointment Date</label>
                                <input
                                    type="date"
                                    id="editDate"
                                    name="appointment_date"
                                    min="<?= e(date('Y-m-d')) ?>"
                                    value="<?= e($selectedBooking['appointment_date']) ?>"
                                    required
                                >

                                <label for="editTime">Appointment Time</label>
                                <select id="editTime" name="start_time" required>
                                    <?php foreach ($timeOptions as $timeValue => $timeText): ?>
                                        <option
                                            value="<?= e($timeValue) ?>"
                                            <?= substr($selectedBooking['start_time'], 0, 5) === $timeValue ? 'selected' : '' ?>
                                        >
                                            <?= e($timeText) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                                <label for="editRoom">Preferred Room</label>
                                <select id="editRoom" name="room_id" required>
                                    <?php foreach ($availableRooms as $roomOption): ?>
                                        <option
                                            value="<?= (int)$roomOption['room_id'] ?>"
                                            <?= (int)$selectedBooking['room_id'] === (int)$roomOption['room_id'] ? 'selected' : '' ?>
                                            <?= $roomOption['room_status'] !== 'Available' ? 'disabled' : '' ?>
                                        >
                                            <?= e($roomOption['room_code']) ?>
                                            <?= $roomOption['room_status'] !== 'Available' ? ' — Unavailable' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                                <p class="edit-note">
                                    The system will check room availability before saving your changes.
                                </p>

                                <button class="save-edit-action" type="submit">Save Changes</button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <div class="empty-details">
                    <span>▦</span>
                    <h2>Booking Details</h2>
                    <p>Select a booking to view its details.</p>
                    <a href="booking.php" class="primary-action">Book an Appointment</a>
                </div>
            <?php endif; ?>
        </aside>

    </div>
</main>

<footer class="site-footer">
    <div class="footer-brand">
        <span>♧</span>
        <div>AURA<small>— WELLNESS &amp; SPA —</small></div>
    </div>

    <div class="footer-item">📍 &nbsp; 123 Wellness Ave.,<br>Quezon City, Philippines</div>
    <div class="footer-item">☎ &nbsp; (02) 8123-4567</div>
    <div class="footer-item">✉ &nbsp; inquiry@aurawellnessspa.com</div>
    <div class="footer-socials">f &nbsp; ◎ &nbsp; ♪</div>
</footer>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const menuButton = document.getElementById('mobileMenu');
    const nav = document.getElementById('mainNav');

    if (menuButton && nav) {
        menuButton.addEventListener('click', function () {
            nav.classList.toggle('open');
        });
    }

    const modal = document.getElementById('editModal');
    const openButton = document.getElementById('openEditModal');
    const closeButton = document.getElementById('closeEditModal');
    const backdrop = document.getElementById('closeEditBackdrop');

    function closeModal() {
        if (!modal) return;
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
    }

    if (openButton && modal) {
        openButton.addEventListener('click', function () {
            modal.classList.add('show');
            modal.setAttribute('aria-hidden', 'false');
        });
    }

    if (closeButton) closeButton.addEventListener('click', closeModal);
    if (backdrop) backdrop.addEventListener('click', closeModal);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeModal();
    });
});
</script>

</body>
</html>
