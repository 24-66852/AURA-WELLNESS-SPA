
<?php
session_start();

require_once __DIR__ . "/config/database.php";

// If already logged in as admin, go to dashboard
if (
    isset($_SESSION['admin_id']) &&
    ($_SESSION['admin_role'] ?? '') === 'admin'
) {
    header("Location: admin-dashboard.php");
    exit;
}

// CSRF token
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$error = "";
$rememberedEmail = $_COOKIE['aura_admin_email'] ?? "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $identifier = trim($_POST['identifier'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!hash_equals(
        $_SESSION['admin_csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        $error = "Invalid request. Please try again.";

    } elseif ($identifier === '' || $password === '') {
        $error = "Please enter your email and password.";

    } else {

        try {
            $stmt = $pdo->prepare("
                SELECT user_id, full_name, email, password_hash, role
                FROM users
                WHERE (email = :identifier OR full_name = :identifier)
                AND role = 'admin'
                LIMIT 1
            ");

            $stmt->execute([
                'identifier' => $identifier
            ]);

            $admin = $stmt->fetch();

            if (
                $admin &&
                password_verify($password, $admin['password_hash']) &&
                $admin['role'] === 'admin'
            ) {

                session_regenerate_id(true);

                $_SESSION['admin_id'] = $admin['user_id'];
                $_SESSION['admin_name'] = $admin['full_name'];
                $_SESSION['admin_email'] = $admin['email'];
                $_SESSION['admin_role'] = $admin['role'];

                if (isset($_POST['remember_me'])) {
                    setcookie('aura_admin_email', $admin['email'], [
                        'expires' => time() + (30 * 24 * 60 * 60),
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']),
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                } else {
                    setcookie('aura_admin_email', '', [
                        'expires' => time() - 3600,
                        'path' => '/'
                    ]);
                }

                header("Location: admin-dashboard.php");
                exit;

            } else {
                $error = "Invalid admin credentials. Please try again.";
            }

        } catch (PDOException $e) {
            error_log("AURA Admin Login Error: " . $e->getMessage());
            $error = "Unable to log in right now. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Login | AURA Wellness &amp; Spa</title>

    <link rel="stylesheet" href="assets/css/admin-login.css">
</head>

<body>

<main class="admin-login-container">

    <!-- LEFT BRAND PANEL -->
    <section class="admin-brand-panel">
        <div class="brand-content">
        </div>
    </section>

    <!-- RIGHT LOGIN AREA -->
    <section class="admin-main-panel">

        <div class="admin-card">

            <!-- LOGIN FORM -->
            <div class="admin-form-section">

                <div class="admin-icon">♙⚙</div>

                <h1>Admin Log In</h1>

                <p class="admin-subtitle">
                    Access the AURA Wellness &amp; Spa Management Portal
                </p>

                <?php if ($error): ?>
                    <div class="admin-error">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="admin-login.php">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['admin_csrf_token']) ?>"
                    >

                    <label for="identifier">Username / Email <span>*</span></label>

                    <div class="admin-input-group">
                        <span>♙</span>
                        <input
                            type="text"
                            id="identifier"
                            name="identifier"
                            placeholder="Enter your username or email"
                            value="<?= htmlspecialchars($rememberedEmail) ?>"
                            autocomplete="username"
                            required
                        >
                    </div>

                    <label for="password">Password <span>*</span></label>

                    <div class="admin-input-group">
                        <span>♙</span>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >
                        <button
                            type="button"
                            class="toggle-password"
                            onclick="toggleAdminPassword()"
                            aria-label="Show or hide password"
                        >◉</button>
                    </div>

                    <div class="admin-options">
                        <label class="remember-label">
                            <input type="checkbox" name="remember_me">
                            Remember me
                        </label>

                        <a href="forgot-password.php">Forgot Password?</a>
                    </div>

                    <button type="submit" class="admin-login-button">
                        ⇥ &nbsp; Log In
                    </button>

                </form>

                <div class="back-link">
                    <span></span>
                    <a href="home.php">⌂ &nbsp; Back to Customer Site</a>
                    <span></span>
                </div>

            </div>

            <!-- ADMIN PORTAL INFORMATION -->
            <aside class="admin-portal">

                <h2>▣ &nbsp; Admin Portal</h2>

                <p>
                    Manage and oversee the spa’s operations,
                    bookings, and services.
                </p>

                <ul>
                    <li><span>▦</span> Manage Appointments</li>
                    <li><span>♧</span> Manage Customers</li>
                    <li><span>⬡</span> Manage Rooms &amp; Services</li>
                    <li><span>♫</span> Manage Spa Soundscapes</li>
                    <li><span>▥</span> View Reports &amp; Analytics</li>
                    <li><span>⚙</span> System Settings</li>
                </ul>

            </aside>

        </div>

    </section>

</main>

<!-- FOOTER -->
<footer class="admin-footer">

    <div class="footer-brand">
        <span>♧</span>
        <div>
            <strong>AURA</strong>
            <small>WELLNESS &amp; SPA</small>
        </div>
    </div>

    <div class="footer-item">
        <span>📍</span>
        <p>123 Wellness Ave.,<br>Quezon City, Philippines</p>
    </div>

    <div class="footer-item">
        <span>☎</span>
        <p>(02) 8123-4567</p>
    </div>

    <div class="footer-item">
        <span>✉</span>
        <p>inquiry@aurawellnessspa.com</p>
    </div>

    <div class="footer-social">
        f &nbsp; ◎ &nbsp; ♪
    </div>

</footer>

<script>
function toggleAdminPassword() {
    const password = document.getElementById("password");

    password.type = password.type === "password"
        ? "text"
        : "password";
}
</script>

</body>
</html>
