
<?php
session_start();

$isLoggedIn = isset($_SESSION['customer_id']);
$customerName = $_SESSION['customer_name'] ?? 'My Account';

// Load the next active appointment for the signed-in customer.
$upcomingBooking = null;
if ($isLoggedIn) {
    require_once __DIR__ . '/config/database.php';
    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            $upcomingStmt = $pdo->prepare(
                "SELECT a.appointment_id, a.appointment_date, a.start_time,
                        a.end_time, a.total_price, a.status,
                        s.service_name, r.room_code
                 FROM appointments a
                 INNER JOIN services s ON s.service_id = a.service_id
                 LEFT JOIN rooms r ON r.room_id = a.room_id
                 WHERE a.customer_id = ?
                   AND a.status IN ('Pending', 'Confirmed')
                   AND a.appointment_date >= CURDATE()
                 ORDER BY a.appointment_date ASC, a.start_time ASC, a.appointment_id ASC
                 LIMIT 1"
            );
            $upcomingStmt->execute([(int)$_SESSION['customer_id']]);
            $upcomingBooking = $upcomingStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $exception) {
            // Keep the public homepage available if booking data cannot be loaded.
            $upcomingBooking = null;
        }
    }
}

$services = [
    [
        'name' => 'Single Room Massage',
        'description' => 'A relaxing private massage experience.',
        'capacity' => '1 person',
        'duration' => '1 hour',
        'rooms' => 'SR-1, SR-2, SR-3',
        'price' => 800,
        'image' => 'service-single-room.jpg'
    ],
    [
        'name' => 'Couples Suite',
        'description' => 'A shared wellness experience for two.',
        'capacity' => '2 persons',
        'duration' => '1 hour',
        'rooms' => 'CS-1, CS-2',
        'price' => 1800,
        'image' => 'service-couples-suite.jpg',
        'extra' => 'Complimentary herbal tea'
    ],
    [
        'name' => 'Barkada / Family Spa Lounge',
        'description' => 'Relax and unwind together.',
        'capacity' => '1–6 guests',
        'duration' => '1.5 hours',
        'rooms' => 'FL-1, FL-2',
        'price' => 4000,
        'image' => 'service-family-lounge.jpg',
        'extra' => 'Additional ₱750 per guest beyond 4, up to 6 guests'
    ]
];

$sounds = [
    ['name' => 'Nature Serenity', 'icon' => '🌿'],
    ['name' => 'Ocean Calm', 'icon' => '〰'],
    ['name' => 'Rainy Retreat', 'icon' => '☁'],
    ['name' => 'Zen Meditation', 'icon' => '❀'],
    ['name' => 'Spa Instrumentals', 'icon' => '♫'],
    ['name' => 'Silent Sanctuary', 'icon' => '🔇']
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AURA Wellness & Spa | Home</title>
   <link rel="stylesheet" href="assets/css/home.css?v=20261122-02">

    <style>
        /* Shared AURA brand lockup: leaf mark + wordmark */
        .brand-logo,
        .footer-brand {
            display: inline-flex;
            align-items: center;
            justify-content: flex-start;
            gap: 10px;
            flex: 0 0 auto;
            text-decoration: none;
        }
        .aura-logo-image {
            display: block;
            width: 58px;
            height: 58px;
            flex: 0 0 58px;
            object-fit: contain;
            object-position: center;
        }
        .aura-brand-copy {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            line-height: 1;
            white-space: nowrap;
        }
        .aura-brand-name {
            color: #204936;
            font-family: Georgia, 'Times New Roman', serif;
            font-size: 37px;
            font-weight: 400;
            letter-spacing: 3px;
            line-height: .95;
        }
        .aura-brand-tagline {
            color: #204936;
            font-family: Arial, sans-serif;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 2px;
            margin-top: 6px;
        }
        .footer-logo-image {
            display: block;
            width: 48px;
            height: 48px;
            flex: 0 0 48px;
            object-fit: contain;
        }
        .footer-brand .aura-brand-name { font-size: 30px; }
        .footer-brand .aura-brand-tagline { font-size: 8px; }
        @media (max-width: 640px) {
            .brand-logo, .footer-brand { gap: 7px; }
            .aura-logo-image { width: 44px; height: 44px; flex-basis: 44px; }
            .aura-brand-name { font-size: 29px; letter-spacing: 2px; }
            .aura-brand-tagline { font-size: 8px; letter-spacing: 1.5px; margin-top: 5px; }
        }
    </style>

</head>
<body>

<header class="navbar">

    <a href="home.php" class="brand-logo" aria-label="AURA Wellness and Spa Home">
        <img src="assets/images/aura-logo.png" class="aura-logo-image" alt="">
        <span class="aura-brand-copy">
            <span class="aura-brand-name">AURA</span>
            <span class="aura-brand-tagline">WELLNESS &amp; SPA</span>
        </span>
    </a>

    <button class="menu-toggle" id="menuToggle"
        type="button" aria-label="Toggle navigation"
        aria-expanded="false">
        ☰
    </button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php" class="active">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
        <?php if ($isLoggedIn): ?>
            <a href="my_bookings.php">My Bookings</a>
        <?php endif; ?>
    </nav>

    <div class="nav-actions">

        <a href="booking.php" class="nav-book-button">
            <span aria-hidden="true">▦</span>
            Book Appointment
        </a>

        <?php if ($isLoggedIn): ?>
            <span class="customer-name">
                <span class="user-icon" aria-hidden="true">♟</span>
                <?= htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8') ?>
            </span>
        <?php else: ?>
            <a href="login.php" class="login-link">
                <span class="user-icon" aria-hidden="true">♟</span>
                Log In
            </a>
        <?php endif; ?>

        <?php if ($isLoggedIn): ?>
            <a href="logout.php" class="logout-link">Log Out</a>
        <?php endif; ?>

    </div>
</header>

<main>

    <section class="hero">
        <div class="hero-content">

            <p class="hero-eyebrow">YOUR PERSONAL WELLNESS HAVEN</p>

            <h1>
                Welcome to<br>
                AURA Wellness & Spa
            </h1>

            <h2>Relax, Rejuvenate, and Restore Your Balance.</h2>

            <p class="hero-description">
                A serene wellness haven offering premium spa services
                designed to refresh your body, calm your mind,
                and renew your spirit.
            </p>

            <a href="booking.php" class="hero-button">
                <span>▦</span>
                Book an Appointment
                <span class="arrow">→</span>
            </a>

        </div>
    </section>

    <?php if ($isLoggedIn): ?>
        <section class="home-booking-section" aria-labelledby="homeBookingTitle">
            <div class="home-booking-heading">
                <div>
                    <span class="home-booking-eyebrow"><span></span> YOUR AURA ACCOUNT <span></span></span>
                    <h2 id="homeBookingTitle">Your Upcoming Booking <i aria-hidden="true"></i></h2>
                    <p>Keep track of your reservation even after leaving the confirmation page.</p>
                </div>
                <a class="home-booking-history-link" href="my_bookings.php?status=All"><span class="history-icon" aria-hidden="true">▦</span> View Booking History <span class="history-arrow">→</span></a>
            </div>

            <?php if ($upcomingBooking): ?>
                <?php
                    $homeStatus = (string)$upcomingBooking['status'];
                    $homeStatusClass = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $homeStatus));
                    $homeReference = 'AURA-' . date('Ymd', strtotime($upcomingBooking['appointment_date'])) . '-' . str_pad((string)$upcomingBooking['appointment_id'], 3, '0', STR_PAD_LEFT);
                    $serviceImageMap = [
                        'Single Room Massage' => 'assets/images/service-single-room.jpg',
                        'Couples Suite' => 'assets/images/service-couples-suite.jpg',
                        'Barkada / Family Spa Lounge' => 'assets/images/service-family-lounge.jpg'
                    ];
                    $homeServiceImage = $serviceImageMap[$upcomingBooking['service_name']] ?? 'assets/images/hero-spa.jpg';
                    $homeStatusLabel = $homeStatus === 'Pending' ? 'Pending Confirmation' : $homeStatus;
                ?>
                <article class="home-booking-card">
                    <div class="home-booking-photo">
                        <img src="<?= htmlspecialchars($homeServiceImage, ENT_QUOTES, 'UTF-8') ?>"
                             alt="<?= htmlspecialchars($upcomingBooking['service_name'], ENT_QUOTES, 'UTF-8') ?>"
                             onerror="this.onerror=null;this.src='assets/images/hero-spa.jpg';">
                    </div>
                    <div class="home-booking-main">
                        <div class="home-booking-title-row">
                            <h3><?= htmlspecialchars($upcomingBooking['service_name'], ENT_QUOTES, 'UTF-8') ?></h3>
                            <span class="home-booking-status status-<?= htmlspecialchars($homeStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                <span class="status-dot" aria-hidden="true"></span>
                                <?= htmlspecialchars($homeStatusLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <div class="home-booking-meta">
                            <span class="booking-reference"><span class="meta-icon" aria-hidden="true">▤</span><span>Reference:<strong><?= htmlspecialchars($homeReference, ENT_QUOTES, 'UTF-8') ?></strong></span></span>
                            <span><span class="meta-icon" aria-hidden="true">▦</span><?= date('F j, Y', strtotime($upcomingBooking['appointment_date'])) ?></span>
                            <span><span class="meta-icon" aria-hidden="true">◷</span><?= date('g:i A', strtotime($upcomingBooking['start_time'])) ?> – <?= date('g:i A', strtotime($upcomingBooking['end_time'])) ?></span>
                            <span><span class="meta-icon" aria-hidden="true">▱</span><?= htmlspecialchars($upcomingBooking['room_code'] ?: 'Room to be assigned', ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </div>
                    <div class="home-booking-action">
                        <a class="home-booking-view-button" href="my_bookings.php?id=<?= (int)$upcomingBooking['appointment_id'] ?>">View Booking Details <span>→</span></a>
                    </div>
                </article>
                <p class="home-booking-note"><span aria-hidden="true">ⓘ</span> You can check your booking status here anytime.</p>
            <?php else: ?>
                <div class="home-booking-empty">
                    <div class="home-booking-empty-icon">♡</div>
                    <div>
                        <h3>No upcoming appointments</h3>
                        <p>Your future pending or confirmed reservations will appear here.</p>
                    </div>
                    <a class="home-booking-view-button" href="booking.php">Book an Appointment <span>→</span></a>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="services-section" id="services">

        <div class="section-heading">
            <span class="heading-line"></span>

            <div class="heading-center">
                <span class="lotus-symbol">♧</span>
                <h2>Our Spa Services</h2>
            </div>

            <span class="heading-line"></span>
        </div>

        <div class="services-grid">

            <?php foreach ($services as $service): ?>
                <article class="service-card">

                    <div class="service-image">
                        <img
                            src="assets/images/<?= htmlspecialchars($service['image'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="service-details">

                        <h3><?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?></h3>

                        <ul class="service-info">
                            <li>
                                <span class="info-icon">♙</span>
                                Capacity: <?= htmlspecialchars($service['capacity'], ENT_QUOTES, 'UTF-8') ?>
                            </li>

                            <li>
                                <span class="info-icon">◷</span>
                                Duration: <?= htmlspecialchars($service['duration'], ENT_QUOTES, 'UTF-8') ?>
                            </li>

                            <li>
                                <span class="info-icon">▤</span>
                                Rooms: <?= htmlspecialchars($service['rooms'], ENT_QUOTES, 'UTF-8') ?>
                            </li>

                            <?php if (!empty($service['extra'])): ?>
                                <li class="extra-info">
                                    <span class="info-icon">♨</span>
                                    <?= htmlspecialchars($service['extra'], ENT_QUOTES, 'UTF-8') ?>
                                </li>
                            <?php endif; ?>
                        </ul>

                        <div class="service-bottom">
                            <span class="service-price">
                                ₱<?= number_format($service['price']) ?>
                            </span>

                            <a
                                href="booking.php?service=<?= urlencode($service['name']) ?>"
                                class="service-book-button">
                                Book Now <span>→</span>
                            </a>
                        </div>

                    </div>
                </article>
            <?php endforeach; ?>

        </div>
    </section>

    <section class="soundscape-section">

        <div class="soundscape-image">
            <img src="assets/images/soundscape.jpg"
                alt="Spa towels and relaxing headphones">
        </div>

        <div class="soundscape-description">
            <h2>Personalized Spa Soundscape</h2>

            <p>
                Create a more personal and immersive spa experience
                by choosing the relaxing sounds that match your mood.
            </p>

            <p class="selected-sound" id="selectedSound">
                Selected: Nature Serenity
            </p>
        </div>

        <div class="sound-divider"></div>

        <div class="sound-options">
            <?php foreach ($sounds as $index => $sound): ?>
                <button
                    type="button"
                    class="sound-option <?= $index === 0 ? 'selected' : '' ?>"
                    data-sound="<?= htmlspecialchars($sound['name'], ENT_QUOTES, 'UTF-8') ?>"
                    aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>">

                    <span class="sound-icon"><?= $sound['icon'] ?></span>
                    <span><?= htmlspecialchars($sound['name'], ENT_QUOTES, 'UTF-8') ?></span>
                </button>
            <?php endforeach; ?>
        </div>

    </section>

    <section class="why-section">

        <div class="why-heading">
            <h2>
                Why Choose<br>
                <span>AURA?</span>
            </h2>
        </div>

        <div class="why-item">
            <span class="why-icon">♧</span>
            <h3>Professional Care</h3>
            <p>Trained and dedicated<br>spa therapists.</p>
        </div>

        <div class="why-item">
            <span class="why-icon">✣</span>
            <h3>Relaxing Ambience</h3>
            <p>A peaceful and rejuvenating<br>environment.</p>
        </div>

        <div class="why-item">
            <span class="why-icon">☷</span>
            <h3>Personalized Experience</h3>
            <p>Including your choice of<br>spa soundscape.</p>
        </div>

        <div class="why-item">
            <span class="why-icon">♢</span>
            <h3>Safe & Hygienic</h3>
            <p>Clean, well-maintained rooms<br>and a comfortable space.</p>
        </div>

    </section>

</main>

<footer class="footer">

    <div class="footer-brand">
        <img src="assets/images/aura-logo.png" class="footer-logo-image" alt="">
        <span class="aura-brand-copy">
            <span class="aura-brand-name">AURA</span>
            <span class="aura-brand-tagline">WELLNESS &amp; SPA</span>
        </span>
    </div>

    <div class="footer-info">
        <span class="footer-icon">📍</span>
        <p>123 Wellness Ave.,<br>Batangas City, Philippines</p>
    </div>

    <div class="footer-info">
        <span class="footer-icon">☎</span>
        <p>(02) 8123-4567</p>
    </div>

    <div class="footer-info">
        <span class="footer-icon">✉</span>
        <p>inquiry@aurawellnessspa.com</p>
    </div>

    <div class="social-links">
        <a href="#" aria-label="Facebook">f</a>
        <a href="#" aria-label="Instagram">◎</a>
        <a href="#" aria-label="TikTok">♪</a>
    </div>

</footer>

<script src="assets/js/home.js"></script>
</body>
</html>
