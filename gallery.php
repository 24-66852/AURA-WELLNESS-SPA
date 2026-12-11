
<?php
session_start();

$isLoggedIn = isset($_SESSION['customer_id']);
$customerName = $_SESSION['customer_name'] ?? 'BSU';

$galleryItems = [
    [
        'title' => 'Single Room (SR-1)',
        'category' => 'rooms',
        'image' => 'single room.png',
        'icon' => '▤'
    ],
    [
        'title' => 'Couples Suite (CS-1)',
        'category' => 'rooms',
        'image' => 'couples-suite.jpg',
        'icon' => '▤'
    ],
    [
        'title' => 'Family Spa Lounge (FL-1)',
        'category' => 'rooms',
        'image' => 'family-spa-lounge.jpg',
        'icon' => '♧'
    ],
    [
        'title' => 'Massage Service',
        'category' => 'services',
        'image' => 'massage-service.jpg',
        'icon' => '♨'
    ],
    [
        'title' => 'Complimentary Herbal Tea',
        'category' => 'facilities',
        'image' => 'herbal-tea.jpg',
        'icon' => '☕'
    ],
    [
        'title' => 'Spa Soundscape Experience',
        'category' => 'ambience',
        'image' => 'soundscape.jpg',
        'icon' => '♫'
    ],
    [
        'title' => 'Reception Area',
        'category' => 'facilities',
        'image' => 'reception.jpg',
        'icon' => '♧'
    ],
    [
        'title' => 'Spa Ambience',
        'category' => 'ambience',
        'image' => 'spa-ambience.jpg',
        'icon' => '✦'
    ]
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gallery | AURA Wellness & Spa</title>
    <link rel="stylesheet" href="assets/css/gallery.css">
</head>
<body>

<header class="navbar aura-navbar">
    <a href="home.php" class="brand-logo" aria-label="AURA Wellness and Spa Home">
        <img
            class="logo-symbol"
            src="assets/images/aura-logo.png"
            alt="AURA lotus logo"
            style="display:block;width:64px;height:58px;object-fit:contain;flex:0 0 auto;"
        >
        <span class="logo-text">
            AURA
            <small>WELLNESS &amp; SPA</small>
        </span>
    </a>

    <button class="menu-toggle" id="menuToggle"
        type="button" aria-label="Open navigation" aria-expanded="false">
        ☰
    </button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php" class="active">Gallery</a>
        <?php if ($isLoggedIn): ?>
            <a href="my_bookings.php?status=All">My Bookings</a>
        <?php endif; ?>
    </nav>

    <div class="nav-actions">
        <?php if ($isLoggedIn): ?>
            <a href="dashboard/index.php" class="login-link">
                <span class="user-icon">♟</span>
                <span><?= htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        <?php else: ?>
            <a href="login.php" class="login-link">
                <span class="user-icon">♟</span>
                <span>Log In</span>
            </a>
        <?php endif; ?>

        <a href="booking.php" class="nav-book-button">
            <span class="calendar-icon">▦</span>
            Book Appointment
        </a>

        <?php if ($isLoggedIn): ?>
            <a href="logout.php" class="logout-link">Log Out</a>
        <?php endif; ?>
    </div>
</header>

<style>
/* Shared AURA header styling to keep Gallery consistent with Services. */
.aura-navbar {
    box-sizing: border-box;
    min-height: 74px;
    width: 100%;
    padding: 8px clamp(24px, 5.5vw, 100px);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    background: #fffdf7;
    position: relative;
    z-index: 20;
}
.aura-navbar .brand-logo {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    flex: 0 0 auto;
    color: #174b37;
    text-decoration: none;
    min-width: 250px;
}
.aura-navbar .logo-text {
    display: flex;
    flex-direction: column;
    color: #174b37;
    font-family: Georgia, "Times New Roman", serif;
    font-size: 42px;
    line-height: .86;
    letter-spacing: 2px;
}
.aura-navbar .logo-text small {
    display: block;
    margin-top: 7px;
    font-family: Arial, sans-serif;
    font-size: 11px;
    line-height: 1;
    font-weight: 700;
    letter-spacing: 2px;
    text-align: center;
}
.aura-navbar .main-nav {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: clamp(18px, 3vw, 54px);
    flex: 1 1 auto;
}
.aura-navbar .main-nav a {
    color: #082f25;
    text-decoration: none;
    white-space: nowrap;
    font-weight: 600;
}
.aura-navbar .main-nav a.active {
    padding: 14px 25px;
    border-radius: 17px;
    background: #e5e7c9;
}
.aura-navbar .nav-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 14px;
    flex: 0 0 auto;
}
.aura-navbar .login-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #123f32;
    text-decoration: none;
    white-space: nowrap;
}
.aura-navbar .nav-book-button,
.aura-navbar .logout-link {
    min-height: 48px;
    padding: 0 24px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    border-radius: 15px;
    background: #174b37;
    color: #fff;
    text-decoration: none;
    font-weight: 700;
    white-space: nowrap;
}
.aura-navbar .logout-link { background: #103d30; }
.aura-navbar .menu-toggle { display: none; }

@media (max-width: 1100px) {
    .aura-navbar { padding-inline: 24px; gap: 14px; }
    .aura-navbar .brand-logo { min-width: auto; }
    .aura-navbar .logo-text { font-size: 34px; }
    .aura-navbar .main-nav { gap: 16px; }
    .aura-navbar .nav-actions { gap: 8px; }
    .aura-navbar .nav-book-button,
    .aura-navbar .logout-link { padding-inline: 14px; }
}
@media (max-width: 760px) {
    .aura-navbar { min-height: 70px; flex-wrap: wrap; }
    .aura-navbar .logo-symbol { width: 48px !important; height: 48px !important; }
    .aura-navbar .logo-text { font-size: 30px; }
    .aura-navbar .logo-text small { font-size: 9px; }
    .aura-navbar .menu-toggle {
        display: block;
        margin-left: auto;
        border: 0;
        background: transparent;
        color: #174b37;
        font-size: 27px;
        cursor: pointer;
    }
    .aura-navbar .main-nav {
        display: none;
        width: 100%;
        flex: 0 0 100%;
        flex-direction: column;
        align-items: stretch;
        gap: 4px;
        padding: 10px 0;
    }
    .aura-navbar .main-nav.open { display: flex; }
    .aura-navbar .main-nav a { padding: 12px 14px; }
    .aura-navbar .main-nav a.active { padding: 12px 14px; }
    .aura-navbar .nav-actions {
        display: flex;
        width: 100%;
        flex: 0 0 100%;
        justify-content: flex-start;
        flex-wrap: wrap;
        padding-bottom: 10px;
    }
    .aura-navbar .nav-book-button,
    .aura-navbar .logout-link { min-height: 42px; }
}
</style>

<section class="gallery-hero">
    <div class="hero-content">
        <h1>Gallery</h1>
        <div class="hero-decoration"></div>

        <p>
            Take a look at our relaxing spaces, premium facilities,
            <br class="desktop-break">
            and wellness experience at AURA Wellness & Spa.
        </p>
    </div>
</section>

<main class="gallery-section">

    <div class="filter-container">
        <button class="filter-btn active" data-filter="all">All</button>
        <button class="filter-btn" data-filter="rooms">♧ Rooms</button>
        <button class="filter-btn" data-filter="facilities">♧ Facilities</button>
        <button class="filter-btn" data-filter="ambience">♧ Ambience</button>
        <button class="filter-btn" data-filter="services">♧ Services</button>
    </div>

    <div class="gallery-grid" id="galleryGrid">

        <?php foreach ($galleryItems as $index => $item): ?>
            <article
                class="gallery-card"
                data-category="<?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?>"
                data-index="<?= $index ?>">

                <img
                    src="assets/images/<?= rawurlencode($item['image']) ?>"
                    alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                    loading="lazy">

                <div class="image-overlay">

                    <span class="image-label">
                        <span class="item-icon">
                            <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                    </span>

                    <button
                        class="view-image-btn"
                        type="button"
                        aria-label="View <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>">
                        ⛶
                    </button>

                </div>
            </article>
        <?php endforeach; ?>

    </div>

    <p class="empty-message" id="emptyMessage">
        No gallery images found in this category.
    </p>

</main>

<div class="lightbox" id="lightbox" aria-hidden="true">

    <button class="lightbox-close" id="lightboxClose"
        type="button" aria-label="Close image viewer">
        &times;
    </button>

    <button class="lightbox-arrow previous" id="previousImage"
        type="button" aria-label="Previous image">
        &#10094;
    </button>

    <div class="lightbox-content">
        <img src="" alt="" id="lightboxImage">
        <h3 id="lightboxTitle"></h3>
    </div>

    <button class="lightbox-arrow next" id="nextImage"
        type="button" aria-label="Next image">
        &#10095;
    </button>

</div>

<footer class="footer">

    <div class="footer-content">

        <a href="home.php" class="footer-brand">
            <span class="footer-logo">❀</span>
            <span>
                AURA
                <small>WELLNESS & SPA</small>
            </span>
        </a>

        <div class="footer-info">
            <span>📍</span>
            <p>123 Wellness Ave.,<br> Batangas City, Philippines</p>
        </div>

        <div class="footer-info">
            <span>☎</span>
            <p>(02) 8123-4567</p>
        </div>

        <div class="footer-info">
            <span>✉</span>
            <p>inquiry@aurawellnessspa.com</p>
        </div>

        <div class="social-links">
            <a href="#" aria-label="Facebook">f</a>
            <a href="#" aria-label="Instagram">◎</a>
            <a href="#" aria-label="TikTok">♪</a>
        </div>

    </div>

</footer>

<script src="assets/js/gallery.js"></script>
</body>
</html>
