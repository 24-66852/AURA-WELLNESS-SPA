
<?php
session_start();
require_once __DIR__ . '/config/database.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit('Database connection is not available.');
}

if (!isset($_SESSION['customer_id']) || (int)$_SESSION['customer_id'] <= 0) {
    header('Location: login.php');
    exit;
}

$customerId = (int)$_SESSION['customer_id'];
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$appointmentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$appointmentId || $appointmentId <= 0) {
    header('Location: dashboard/index.php');
    exit;
}
function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
/*
|--------------------------------------------------------------------------
| Retrieve the customer's saved appointment
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare(
    "SELECT
        a.appointment_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.guest_count,
        a.total_price,
        a.status,
        s.service_name,
        r.room_code,
        sp.soundscape_type,
        sp.volume_level,
        sp.notes
    FROM appointments a
    INNER JOIN services s
        ON a.service_id = s.service_id
    INNER JOIN rooms r
        ON a.room_id = r.room_id
    LEFT JOIN soundscape_preferences sp
        ON a.appointment_id = sp.appointment_id
    WHERE a.appointment_id = :appointment_id
      AND a.customer_id = :customer_id
    LIMIT 1"
);

$stmt->execute([
    ':appointment_id' => $appointmentId,
    ':customer_id' => $customerId
]);

$booking = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$booking) {
    header('Location: dashboard/index.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Display values
|--------------------------------------------------------------------------
*/
$appointmentDate = date(
    'M j, Y',
    strtotime($booking['appointment_date'])
);

$appointmentTime =
    date('g:i A', strtotime($booking['start_time'])) .
    ' – ' .
    date('g:i A', strtotime($booking['end_time']));

$referenceNumber = 'AURA-' .
    date('Ymd', strtotime($booking['appointment_date'])) .
    '-' .
    str_pad((string)$booking['appointment_id'], 3, '0', STR_PAD_LEFT);

$volumeLabels = [
    25 => 'Low',
    50 => 'Medium',
    75 => 'High',
    100 => 'Maximum'
];

$volumeLevel = (int)($booking['volume_level'] ?? 50);
$volumeText = $volumeLabels[$volumeLevel] ?? 'Medium';

$soundscape = $booking['soundscape_type'] ?? 'Not selected';
$additionalRequests = trim((string)($booking['notes'] ?? ''));
$status = $booking['status'] ?? 'Pending';

$statusText = $status === 'Pending'
    ? 'Pending Confirmation'
    : $status;

$guestText = (int)$booking['guest_count'] .
    ((int)$booking['guest_count'] === 1 ? ' Person' : ' Persons');

$totalPrice = (float)$booking['total_price'];

$customerStmt = $pdo->prepare(
    "SELECT full_name FROM customers WHERE id = ? LIMIT 1"
);
$customerStmt->execute([$customerId]);
$customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

$customerName = $customer['full_name'] ?? 'Customer';

$pdo->exec("CREATE TABLE IF NOT EXISTS appointment_payments (
 payment_id INT AUTO_INCREMENT PRIMARY KEY, appointment_id INT NOT NULL UNIQUE,
 payment_method VARCHAR(30) NOT NULL DEFAULT 'GCash', amount DECIMAL(10,2) NOT NULL,
 receipt_path VARCHAR(255) DEFAULT NULL,
 payment_status ENUM('Unpaid','Submitted','Verified','Rejected') NOT NULL DEFAULT 'Unpaid',
 admin_note VARCHAR(500) DEFAULT NULL, submitted_at DATETIME DEFAULT NULL,
 verified_at DATETIME DEFAULT NULL, verified_by INT DEFAULT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_appointment_payments_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$paymentStmt = $pdo->prepare("SELECT * FROM appointment_payments WHERE appointment_id=? LIMIT 1");
$paymentStmt->execute([$appointmentId]);
$payment = $paymentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
$gcashSettings = [];
$gcashStmt = $pdo->query("SELECT setting_key,setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_qr_path','gcash_account_name','gcash_number')");
foreach ($gcashStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) $gcashSettings[$setting['setting_key']] = $setting['setting_value'];
$gcashQrPath = $gcashSettings['gcash_qr_path'] ?? '';
$paymentMessage = $_SESSION['payment_flash'] ?? '';
unset($_SESSION['payment_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Booking Confirmation | AURA Wellness &amp; Spa</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="assets/css/booking_confirmation.css">
<style>.payment-alert{padding:11px 13px;background:#fff3d7;border:1px solid #ead39a;border-radius:10px;color:#684d12;margin:10px 0}.payment-alert.success{background:#e7f4df;border-color:#c8dfb8;color:#205b2d}.payment-alert.error{background:#fde8e8;border-color:#efc0c0;color:#982626}</style></head>

<body>

<!-- HEADER -->
<header class="confirmation-header">

    <a href="home.php" class="confirmation-brand">
        <span class="brand-symbol">♧</span>

        <span class="brand-name">
            AURA
            <small>— WELLNESS &amp; SPA —</small>
        </span>
    </a>

    <button
        type="button"
        class="confirmation-menu"
        id="confirmationMenu"
        aria-label="Toggle navigation"
    >
        ☰
    </button>

    <nav class="confirmation-nav" id="confirmationNav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>

    <div class="confirmation-header-actions">
        <a href="dashboard/index.php" class="confirmation-login">
            <span>◉</span>
            <?= e($customerName) ?>
        </a>

        <a href="booking.php" class="confirmation-book-button">
            <span>▦</span>
            Book Appointment
        </a>
    </div>

</header>


<!-- SUCCESS HERO -->
<section class="confirmation-hero">

    <div class="success-icon">
        <span>✓</span>
    </div>

    <div class="success-divider"></div>

    <h1>Booking Request Submitted!</h1>

    <p class="success-thank-you">
        Thank you for choosing AURA Wellness &amp; Spa.
    </p>

    <p class="success-description">
        Your appointment request has been successfully received and is now pending for confirmation.
    </p>

</section>


<!-- MAIN CONTENT -->
<main class="confirmation-container">

    <!-- LEFT: BOOKING DETAILS -->
    <section class="booking-details-card">

        <div class="details-heading">

            <div class="details-title">
                <span class="details-main-icon">▦</span>
                <h2>Booking Details</h2>
            </div>

            <div class="reference-box">
                <span>Booking Reference No.</span>
                <strong><?= e($referenceNumber) ?></strong>
            </div>

        </div>


        <div class="booking-detail-list">

            <div class="booking-detail-row">
                <span class="detail-icon">♧</span>
                <strong>Service</strong>
                <span class="detail-value">
                    <?= e($booking['service_name']) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">♟</span>
                <strong>Number of Guests</strong>
                <span class="detail-value">
                    <?= e($guestText) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">▤</span>
                <strong>Room</strong>
                <span class="detail-value">
                    <?= e($booking['room_code']) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">▦</span>
                <strong>Appointment Date</strong>
                <span class="detail-value">
                    <?= e($appointmentDate) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">◷</span>
                <strong>Appointment Time</strong>
                <span class="detail-value">
                    <?= e($appointmentTime) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">♫</span>
                <strong>Spa Soundscape</strong>
                <span class="detail-value">
                    <?= e($soundscape) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">◖</span>
                <strong>Volume</strong>
                <span class="detail-value">
                    <?= e($volumeText) ?>
                </span>
            </div>

            <div class="booking-detail-row">
                <span class="detail-icon">▤</span>
                <strong>Additional Requests</strong>
                <span class="detail-value">
                    <?= e($additionalRequests !== '' ? $additionalRequests : 'None') ?>
                </span>
            </div>

        </div>


        <div class="booking-total">
            <span>Total Price</span>
            <strong>₱<?= number_format($totalPrice, 2) ?></strong>
        </div>

    </section>


    <!-- RIGHT: STATUS AND NEXT STEPS -->
    <section class="confirmation-right">

        <div class="booking-status-banner">

            <span class="status-icon">⌛</span>

            <h2>
                Status: <?= e($statusText) ?>
            </h2>

        </div>


        <div class="next-steps-card">

            <div class="next-steps-heading">
                <span>ⓘ</span>
                <h2>What Happens Next?</h2>
            </div>


            <div class="timeline">

                <div class="timeline-item">

                    <div class="timeline-number">1</div>

                    <div class="timeline-content">
                        <h3>Review &amp; Confirmation</h3>
                        <p>
                            Our staff will review your booking and check room availability.
                        </p>
                    </div>

                </div>


                <div class="timeline-item">

                    <div class="timeline-number">2</div>

                    <div class="timeline-content">
                        <h3>Notification</h3>
                        <p>
                            You will receive a confirmation or update through the notification channels provided by the spa.
                        </p>
                    </div>

                </div>


                <div class="timeline-item">

                    <div class="timeline-number">3</div>

                    <div class="timeline-content">
                        <h3>Visit the Spa</h3>
                        <p>
                            Once confirmed, simply arrive at least 15 minutes before your scheduled time and enjoy your AURA experience.
                        </p>
                    </div>

                </div>

            </div>

        </div>


        <section class="next-steps-card" style="margin-bottom:20px">
            <div class="next-steps-heading"><span>₱</span><h2>GCash Payment</h2></div>
            <?php if ($paymentMessage !== ''): ?><p class="payment-alert"><?= e($paymentMessage) ?></p><?php endif; ?>
            <?php if ($payment && $payment['payment_status'] === 'Verified'): ?>
                <p class="payment-alert success">Your GCash payment has been verified. Please wait for the administrator to confirm your appointment.</p>
            <?php elseif ($payment && $payment['payment_status'] === 'Submitted'): ?>
                <p class="payment-alert">Your receipt has been submitted. Please wait while the administrator verifies your payment.</p>
            <?php elseif ($payment && $payment['payment_status'] === 'Rejected'): ?>
                <p class="payment-alert error">Your previous receipt was rejected. You may review the payment instructions and submit a new receipt.</p>
            <?php endif; ?>
            <?php if (!$payment || in_array($payment['payment_status'], ['Unpaid','Rejected'], true)): ?>
                <?php if ($gcashQrPath !== '' && is_file(__DIR__ . '/' . $gcashQrPath)): ?>
                    <p>Your booking request is saved. Please pay <strong>₱<?= number_format($totalPrice, 2) ?></strong> using the official AURA GCash QR code.</p>
                    <img src="<?= e($gcashQrPath) ?>" alt="AURA GCash QR Code" style="display:block;max-width:220px;max-height:300px;object-fit:contain;background:#fff;padding:10px;border:1px solid #ddd;border-radius:12px;margin:12px 0">
                    <?php if (!empty($gcashSettings['gcash_account_name'])): ?><p><strong>Account Name:</strong> <?= e($gcashSettings['gcash_account_name']) ?></p><?php endif; ?>
                    <?php if (!empty($gcashSettings['gcash_number'])): ?><p><strong>GCash Number:</strong> <?= e($gcashSettings['gcash_number']) ?></p><?php endif; ?>
                    <p>After completing your payment, continue to the next page to upload your transaction receipt.</p>
                    <a class="btn-view-bookings" href="upload-payment.php?id=<?= (int)$appointmentId ?>" style="display:inline-flex;margin-top:12px;text-decoration:none">Continue to Upload Receipt</a>
                <?php else: ?>
                    <p>The spa has not uploaded its GCash QR code yet. Please contact AURA before making a payment.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($payment && !empty($payment['receipt_path'])): ?><p style="margin-top:12px"><a href="<?= e($payment['receipt_path']) ?>" target="_blank" rel="noopener">View uploaded receipt</a></p><?php endif; ?>
        </section>

        <!-- ACTION BUTTONS -->
        <div class="confirmation-actions">

          <a href="my_bookings.php?status=All" class="btn-view-bookings">
    <i class="fas fa-calendar-alt"></i>
    <span>View My Bookings</span>
</a>

            <a href="home.php" class="back-home-button">
                <span>⌂</span>
                Back to Home
            </a>

        </div>

    </section>

</main>


<!-- FOOTER -->
<footer class="confirmation-footer">

    <div class="footer-brand">
        <span class="footer-logo-symbol">❀</span>

        <span class="footer-logo-name">
            AURA
            <small>— WELLNESS &amp; SPA —</small>
        </span>
    </div>


    <div class="footer-divider"></div>


    <div class="footer-contact">
        <span class="footer-icon">⌖</span>
        <span>
            123 Wellness Ave.,<br>
            Quezon City, Philippines
        </span>
    </div>


    <div class="footer-divider"></div>


    <div class="footer-contact">
        <span class="footer-icon">☎</span>
        <span>(02) 8123-4567</span>
    </div>


    <div class="footer-divider"></div>


    <div class="footer-contact">
        <span class="footer-icon">✉</span>
        <span>inquiry@aurawellnessspa.com</span>
    </div>


    <div class="footer-divider"></div>


    <div class="footer-socials">
        <span>f</span>
        <span>◎</span>
        <span>♪</span>
    </div>

</footer>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const menuButton = document.getElementById('confirmationMenu');
    const navigation = document.getElementById('confirmationNav');

    if (menuButton && navigation) {
        menuButton.addEventListener('click', function () {
            navigation.classList.toggle('open');
        });
    }
});
</script>

</body>
</html>
