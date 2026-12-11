
<?php
session_start();

$isLoggedIn = isset($_SESSION['customer_id']);
$customerName = $_SESSION['customer_name'] ?? 'My Account';

$coreValues = [
    [
        'icon' => '❀',
        'title' => 'Relaxation',
        'description' => 'A peaceful space to unwind and release stress.'
    ],
    [
        'icon' => '♧',
        'title' => 'Rejuvenation',
        'description' => 'Therapies that refresh your body and restore energy.'
    ],
    [
        'icon' => '♨',
        'title' => 'Balance',
        'description' => 'Holistic care for a healthier and more harmonious life.'
    ],
    [
        'icon' => '♡',
        'title' => 'Personalized Care',
        'description' => 'Attentive and customized service for every guest.'
    ]
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>About Us | AURA Wellness & Spa</title>
    <link rel="stylesheet" href="assets/css/about.css">

    <style>
        :root {
            --aura-forest: #1d4935;
            --aura-deep: #173f2e;
            --aura-cream: #fffdf7;
            --aura-sage: #e2e5c6;
            --aura-gold: #c9a448;
            --aura-olive: #87964d;
        }

        .aura-navbar {
            width: 100%;
            min-height: 72px;
            box-sizing: border-box;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: clamp(12px, 1.7vw, 28px);
            padding: 7px clamp(24px, 4.5vw, 80px);
            background: var(--aura-cream);
            position: relative;
            z-index: 50;
        }

        .aura-navbar .brand-logo {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            flex: 0 0 auto;
            min-width: max-content;
            text-decoration: none;
        }

        .aura-lotus-mark {
            display: block;
            width: 58px;
            height: 52px;
            object-fit: contain;
            object-position: center;
            flex: 0 0 auto;
        }

        .aura-navbar .logo-text {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            color: var(--aura-forest);
            line-height: 1;
        }

        .aura-navbar .logo-name {
            font-family: Georgia, "Times New Roman", serif;
            font-size: 39px;
            font-weight: 400;
            letter-spacing: 3px;
            line-height: .88;
        }

        .aura-navbar .logo-text small {
            display: block;
            margin-top: 7px;
            font-family: Arial, sans-serif;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 2px;
            white-space: nowrap;
        }

        .aura-navbar .main-nav {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: clamp(5px, 1.1vw, 20px);
            flex: 1 1 auto;
            min-width: 0;
        }

        .aura-navbar .main-nav a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 14px clamp(12px, 1.5vw, 26px);
            border-radius: 16px;
            color: #082f2b;
            text-decoration: none;
            font-weight: 600;
            white-space: nowrap;
            transition: background .2s ease;
        }

        .aura-navbar .main-nav a:hover,
        .aura-navbar .main-nav a.active {
            background: #e1e4c5;
        }

        .aura-navbar .nav-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(10px, 1.2vw, 22px);
            flex: 0 0 auto;
        }

        .aura-navbar .nav-book-button,
        .aura-navbar .logout-link {
            min-height: 50px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-sizing: border-box;
            padding: 0 23px;
            border-radius: 15px;
            background: var(--aura-forest);
            color: #fff;
            text-decoration: none;
            font-weight: 700;
            white-space: nowrap;
        }

        .aura-navbar .logout-link {
            background: var(--aura-deep);
            min-width: 112px;
        }

        .aura-navbar .bsu-link,
        .aura-navbar .login-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #123e35;
            text-decoration: none;
            font-size: 17px;
            white-space: nowrap;
        }

        .aura-navbar .menu-toggle {
            display: none;
            border: 0;
            background: transparent;
            color: var(--aura-forest);
            font-size: 27px;
            cursor: pointer;
        }

        .about-hero,
        .about-introduction,
        .philosophy-section,
        .core-values-section {
            box-sizing: border-box;
        }

        .about-hero-content {
            max-width: 1360px;
            margin: 0 auto;
            padding-left: clamp(28px, 6vw, 100px);
            padding-right: clamp(28px, 6vw, 100px);
        }

        .about-introduction {
            width: min(100% - 80px, 1600px);
            margin: 0 auto;
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
            align-items: center;
            gap: clamp(28px, 3vw, 52px);
        }

        .about-introduction .reception-image img {
            display: block;
            width: 100%;
            height: clamp(280px, 24vw, 390px);
            object-fit: cover;
            border-radius: 26px;
        }

        .introduction-content,
        .intro-description,
        .mission-vision,
        .philosophy-description {
            min-width: 0;
        }

        .mission-vision {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .info-card {
            min-width: 0;
            border-radius: 22px;
            padding: 24px;
            box-sizing: border-box;
        }

        .info-card p {
            overflow-wrap: anywhere;
        }

        .philosophy-section {
            width: min(100% - 80px, 1600px);
            margin: 45px auto 0;
            display: grid;
            grid-template-columns: minmax(260px, .8fr) minmax(0, 1.2fr);
            align-items: center;
            gap: 32px;
        }

        .philosophy-gallery {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            min-width: 0;
        }

        .philosophy-gallery img {
            display: block;
            width: 100%;
            height: 190px;
            object-fit: cover;
            border-radius: 20px;
        }

        .core-values-section {
            width: min(100% - 80px, 1500px);
            margin: 55px auto;
        }

        .values-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 20px;
        }

        @media (max-width: 1180px) {
            .aura-navbar {
                flex-wrap: wrap;
                padding: 12px 24px;
            }
            .aura-navbar .menu-toggle {
                display: inline-flex;
                margin-left: auto;
            }
            .aura-navbar .main-nav {
                display: none;
                order: 4;
                flex-basis: 100%;
                flex-wrap: wrap;
                justify-content: flex-start;
            }
            .aura-navbar .main-nav.open {
                display: flex;
            }
            .aura-navbar .nav-actions {
                order: 3;
            }
            .about-introduction {
                grid-template-columns: 1fr 1fr;
            }
            .philosophy-section {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 720px) {
            .aura-navbar {
                gap: 10px;
                padding: 10px 16px;
            }
            .aura-lotus-mark {
                width: 46px;
                height: 42px;
            }
            .aura-navbar .logo-name {
                font-size: 30px;
            }
            .aura-navbar .logo-text small {
                font-size: 8px;
                letter-spacing: 1.5px;
            }
            .aura-navbar .nav-actions {
                order: 5;
                flex-basis: 100%;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 8px;
            }
            .aura-navbar .nav-book-button,
            .aura-navbar .logout-link {
                min-height: 43px;
                padding: 0 13px;
                font-size: 13px;
            }
            .about-hero-content {
                padding: 30px 24px;
            }
            .about-introduction,
            .philosophy-section,
            .core-values-section {
                width: min(100% - 36px, 620px);
            }
            .about-introduction {
                grid-template-columns: 1fr;
                gap: 24px;
            }
            .mission-vision {
                grid-template-columns: 1fr;
            }
            .philosophy-gallery {
                grid-template-columns: 1fr;
            }
            .philosophy-gallery img {
                height: 220px;
            }
            .values-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>

</head>
<body>

<header class="navbar aura-navbar">

    <a href="home.php" class="brand-logo" aria-label="AURA Wellness and Spa Home">
        <img class="aura-lotus-mark" src="assets/images/aura-logo.png" alt="AURA lotus logo">
        <span class="logo-text">
            <span class="logo-name">AURA</span>
            <small>WELLNESS &amp; SPA</small>
        </span>
    </a>

    <button class="menu-toggle" id="menuToggle"
        type="button" aria-label="Toggle navigation"
        aria-expanded="false" aria-controls="mainNav">
        ☰
    </button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php">Home</a>
        <a href="about.php" class="active" aria-current="page">About Us</a>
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

        <a class="bsu-link" href="https://www.batstate-u.edu.ph/" target="_blank" rel="noopener noreferrer">
            <span aria-hidden="true">♟</span> BSU
        </a>

        <?php if ($isLoggedIn): ?>
            <a href="logout.php" class="logout-link">Log Out</a>
        <?php else: ?>
            <a href="login.php" class="login-link">Log In</a>
        <?php endif; ?>
    </div>

</header>

<main>

    <section class="about-hero">
        <div class="about-hero-content">
            <h1>About Us</h1>

            <div class="title-decoration">
                <span></span> ❧
            </div>

            <p>
                Know more about AURA Wellness & Spa, our purpose,
                <br class="desktop-break">
                our philosophy, and the relaxing experience we offer.
            </p>
        </div>
    </section>

    <section class="about-introduction">

        <div class="reception-image">
            <img src="assets/images/about-reception.jpg"
                alt="AURA Wellness and Spa reception area">
        </div>

        <div class="introduction-content">

            <h2>About AURA Wellness & Spa</h2>

            <div class="intro-description">
                <span class="leaf-decoration">❧</span>
                <p>
                    AURA Wellness & Spa is a serene wellness haven
                    that offers relaxing and rejuvenating spa services
                    designed to refresh your body, calm your mind,
                    and restore your inner balance.
                </p>
            </div>

            <div class="mission-vision">

                <article class="info-card mission-card">
                    <div class="info-card-heading">
                        <span class="info-icon">◎</span>
                        <h3>Our Mission</h3>
                    </div>
                    <p>
                        To provide high-quality and personalized
                        wellness and spa services that promote
                        relaxation, rejuvenation, and overall
                        well-being in a calm and safe environment.
                    </p>
                </article>

                <article class="info-card vision-card">
                    <div class="info-card-heading">
                        <span class="info-icon">◉</span>
                        <h3>Our Vision</h3>
                    </div>
                    <p>
                        To be a premier wellness spa known for
                        exceptional customer care, a relaxing
                        ambiance, and holistic spa experiences
                        that enhance the quality of life.
                    </p>
                </article>

            </div>
        </div>
    </section>

    <section class="philosophy-section">

        <div class="philosophy-description">
            <div class="philosophy-icon">♨</div>

            <div>
                <h2>Our Wellness Philosophy</h2>
                <p>
                    We believe in the harmony of mind, body, and spirit.
                    Our services are designed to help you unwind from
                    daily stress, restore your energy, and achieve a
                    healthier, more balanced lifestyle.
                </p>
            </div>
        </div>

        <div class="philosophy-gallery">
            <img src="assets/images/philosophy-single-room.jpg"
                alt="Single room massage">

            <img src="assets/images/philosophy-couples-suite.jpg"
                alt="Couples spa suite">

            <img src="assets/images/family-spa-lounge.jpg"
                alt="Family spa lounge">
        </div>

    </section>

    <section class="core-values-section">

        <div class="core-heading">
            <span class="core-line"></span>

            <div>
                <span class="core-lotus">♧</span>
                <h2>Our Core Values</h2>
            </div>

            <span class="core-line"></span>
        </div>

        <div class="values-grid">

            <?php foreach ($coreValues as $value): ?>
                <article class="value-item">

                    <div class="value-icon">
                        <?= htmlspecialchars($value['icon'], ENT_QUOTES, 'UTF-8') ?>
                    </div>

                    <div class="value-content">
                        <h3>
                            <?= htmlspecialchars($value['title'], ENT_QUOTES, 'UTF-8') ?>
                        </h3>

                        <p>
                            <?= htmlspecialchars($value['description'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>

                </article>
            <?php endforeach; ?>

        </div>
    </section>

</main>

<footer class="footer">

    <a href="home.php" class="footer-brand">
        <span class="footer-lotus">♧</span>
        <span class="footer-logo">
            AURA
            <small>WELLNESS & SPA</small>
        </span>
    </a>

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


<script>
document.addEventListener('DOMContentLoaded', function () {
    const toggle = document.getElementById('menuToggle');
    const nav = document.getElementById('mainNav');
    if (!toggle || !nav) return;

    toggle.addEventListener('click', function () {
        const isOpen = nav.classList.toggle('open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
});
</script>

<script src="assets/js/home.js"></script>
</body>
</html>
