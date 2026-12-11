
<?php
session_start();

$isLoggedIn = isset($_SESSION['customer_id']);
$customerName = $_SESSION['customer_name'] ?? '';

$services = [
    [
        'name' => 'Single Room Massage',
        'image' => 'assets/images/service-single-room.jpg',
        'capacity' => '1 person',
        'duration' => '1 hour',
        'rooms' => 'SR-1, SR-2, SR-3',
        'price' => 800,
        'price_label' => '₱800',
        'description' => 'A private and peaceful massage experience designed for one guest.'
    ],
    [
        'name' => 'Couples Suite',
        'image' => 'assets/images/service-couples-suite.jpg',
        'capacity' => '2 persons',
        'duration' => '1 hour',
        'rooms' => 'CS-1, CS-2',
        'price' => 1800,
        'price_label' => '₱1,800',
        'description' => 'Enjoy a relaxing spa experience together in a private couples suite.'
    ],
    [
        'name' => 'Barkada / Family Spa Lounge',
        'image' => 'assets/images/service-family-lounge.jpg',
        'capacity' => '1–6 guests',
        'duration' => '1.5 hours',
        'rooms' => 'FL-1, FL-2',
        'price' => 4000,
        'price_label' => '₱4,000',
        'description' => 'A comfortable shared spa lounge for families and groups of friends.'
    ]
];

$soundscapes = [
    ['name' => 'Nature Serenity', 'icon' => '♧', 'short' => 'Nature<br>Serenity'],
    ['name' => 'Ocean Calm', 'icon' => '≋', 'short' => 'Ocean<br>Calm'],
    ['name' => 'Rainy Retreat', 'icon' => '☁', 'short' => 'Rainy<br>Retreat'],
    ['name' => 'Zen Meditation', 'icon' => '♧', 'short' => 'Zen<br>Meditation'],
    ['name' => 'Spa Instrumentals', 'icon' => '♫', 'short' => 'Spa<br>Instrumentals'],
    ['name' => 'Silent Sanctuary', 'icon' => '◖', 'short' => 'Silent<br>Sanctuary']
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Services | AURA Wellness & Spa</title>

    <link rel="stylesheet" href="assets/css/services.css">
</head>
<body>

<!-- NAVBAR -->
<header class="navbar">
    <a href="home.php" class="brand-logo" aria-label="AURA Wellness and Spa Home">
        <img class="logo-symbol" src="assets/images/aura-logo.png" alt="" aria-hidden="true" style="display:block;width:64px;height:58px;object-fit:contain;flex:0 0 auto;">

        <span class="logo-text">
            AURA
            <small>WELLNESS &amp; SPA</small>
        </span>
    </a>

    <button class="menu-toggle" id="menuToggle" aria-label="Open navigation" aria-expanded="false">
        ☰
    </button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php" class="active">Services</a>
        <a href="gallery.php">Gallery</a>
        <?php if ($isLoggedIn): ?>
            <a href="my_bookings.php?status=All">My Bookings</a>
        <?php endif; ?>
    </nav>

    <div class="nav-actions">
        <?php if ($isLoggedIn): ?>
            <a href="dashboard/index.php" class="login-link">
                <span class="user-icon">♟</span>
                <span><?= htmlspecialchars($customerName) ?></span>
            </a>
        <?php else: ?>
            <a href="login.php" class="login-link">
                <span class="user-icon">◉</span>
                <span>Log In</span>
            </a>
        <?php endif; ?>

        <a href="booking.php" class="nav-book-button">
            <span class="calendar-icon">▦</span>
            Book Appointment
        </a>
    </div>
</header>

<main>

    <!-- HERO BANNER -->
    
<section class="services-hero">
    <div class="hero-content">
        <h1>Our Services</h1>
        <p>
            Relaxing and personalized spa experiences designed<br>
            to refresh your body, calm your mind, and restore your balance.
        </p>
    </div>
</section>

    <!-- SERVICES SECTION -->
    <section class="services-section">

        <div class="section-heading">
            <div class="heading-decoration">
                <span></span>
                <span class="lotus-icon">♧</span>
                <span></span>
            </div>

            <h2>Spa Services and Rates</h2>
            <p>Choose from our wellness services tailored for your relaxation and well-being.</p>
        </div>

        <div class="service-grid">

            <?php foreach ($services as $index => $service): ?>
                <article class="service-card">

                    <div class="service-image">
                        <img
                            src="<?= htmlspecialchars($service['image']) ?>"
                            alt="<?= htmlspecialchars($service['name']) ?>"
                        >

                        <h3 class="service-label">
                            <?= htmlspecialchars($service['name']) ?>
                        </h3>
                    </div>

                    <div class="service-card-details">

                        <div class="service-features">

                            <div class="feature-row">
                                <span class="feature-icon person-icon">♙</span>
                                <span>Capacity: <?= htmlspecialchars($service['capacity']) ?></span>
                            </div>

                            <div class="feature-row">
                                <span class="feature-icon">◷</span>
                                <span>Duration: <?= htmlspecialchars($service['duration']) ?></span>
                            </div>

                            <div class="feature-row">
                                <span class="feature-icon bed-icon">▤</span>
                                <span>Rooms: <?= htmlspecialchars($service['rooms']) ?></span>
                            </div>

                        </div>

                        <div class="service-price">
                            <strong><?= htmlspecialchars($service['price_label']) ?></strong>

                            <?php if ($index === 2): ?>
                                <small>(1–4 guests)</small>
                                <div class="price-divider"></div>
                                <p><b>+₱750</b> per additional guest</p>
                                <small>(Maximum of 6 guests)</small>
                            <?php else: ?>
                                <small>per session</small>
                            <?php endif; ?>
                        </div>

                    </div>

                    <a
                        href="booking.php?service=<?= urlencode($service['name']) ?>"
                        class="service-book-link"
                        aria-label="Book <?= htmlspecialchars($service['name']) ?>"
                    >
                        Book this service
                    </a>

                </article>
            <?php endforeach; ?>

        </div>

        <!-- SOUNDSCAPE SECTION -->
        <section class="soundscape-section">

            <div class="soundscape-image">
                <img src="assets/images/soundscape.jpg" alt="Spa towels and headphones">
                <span class="sound-wave">♫</span>
            </div>

            <div class="soundscape-description">
                <h2>Personalized Spa Soundscape</h2>
                <p>
                    Enhance your spa experience by choosing a<br class="desktop-break">
                    relaxing sound environment that matches your mood.
                </p>
            </div>

            <div class="soundscape-options" id="soundscapeOptions">

                <?php foreach ($soundscapes as $index => $soundscape): ?>
                    <button
                        type="button"
                        class="soundscape-option <?= $index === 0 ? 'selected' : '' ?>"
                        data-soundscape="<?= htmlspecialchars($soundscape['name']) ?>"
                        aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>"
                    >
                        <span class="soundscape-icon">
                            <?= htmlspecialchars($soundscape['icon']) ?>
                        </span>
                        <span class="soundscape-name">
                            <?= $soundscape['short'] ?>
                        </span>
                    </button>
                <?php endforeach; ?>

            </div>

        </section>

        <!-- BOOKING CALL TO ACTION -->
        <div class="booking-cta">
            <span class="cta-line"></span>

            <a href="booking.php" class="cta-button">
                <span class="cta-calendar">▦</span>
                Book an Appointment Now
                <span class="cta-arrow">→</span>
            </a>

            <span class="cta-line"></span>
        </div>

    </section>

</main>

<!-- FOOTER -->
<footer class="footer">

    <div class="footer-decoration footer-decoration-left">❧</div>

    <div class="footer-brand">
        <span class="footer-lotus">♧</span>
        <span class="footer-logo">
            AURA
            <small>WELLNESS &amp; SPA</small>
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

    <div class="footer-decoration footer-decoration-right">❧</div>

</footer>

<script src="assets/js/services.js"></script>

</body>
</html>
