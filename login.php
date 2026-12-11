<?php
session_start();

require_once __DIR__ . "/config/database.php";

// Redirect users who are already authenticated.
if (isset($_SESSION['admin_id']) && ($_SESSION['admin_role'] ?? '') === 'admin') {
    header("Location: admin-dashboard.php");
    exit;
}

if (isset($_SESSION['customer_id'])) {
    header("Location: home.php");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $identifier = trim($_POST['identifier'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = "Invalid request. Please try again.";
    } elseif ($identifier === '' || $password === '') {
        $error = "Please enter your email/customer ID and password.";
    } else {
        try {
            // Check the admin account first. Admin credentials are stored in `users`.
            $adminStmt = $pdo->prepare("
                SELECT user_id, full_name, email, password_hash, role
                FROM users
                WHERE (email = :email_identifier OR full_name = :name_identifier)
                  AND role = 'admin'
                LIMIT 1
            ");
            $adminStmt->execute([
                'email_identifier' => $identifier,
                'name_identifier' => $identifier
            ]);
            $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);

            if ($admin && password_verify($password, $admin['password_hash']) && $admin['role'] === 'admin') {
                session_regenerate_id(true);

                // Use the same session keys expected by the existing admin pages.
                $_SESSION['admin_id'] = $admin['user_id'];
                $_SESSION['admin_name'] = $admin['full_name'];
                $_SESSION['admin_email'] = $admin['email'];
                $_SESSION['admin_role'] = $admin['role'];

                // Clear any customer identity in this session.
                unset($_SESSION['customer_id'], $_SESSION['customer_name'], $_SESSION['customer_email']);

                if (isset($_POST['remember_me'])) {
                    setcookie('aura_admin_email', $admin['email'], [
                        'expires' => time() + (30 * 24 * 60 * 60),
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                } else {
                    setcookie('aura_admin_email', '', [
                        'expires' => time() - 3600,
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                }

                header("Location: admin-dashboard.php");
                exit;
            }

            // If the credentials are not an admin account, check the customer table.
            $customerStmt = $pdo->prepare("
                SELECT * FROM customers
                WHERE email = :email_identifier OR customer_code = :code_identifier
                LIMIT 1
            ");
            $customerStmt->execute([
                'email_identifier' => $identifier,
                'code_identifier' => $identifier
            ]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

            if (
                $customer &&
                password_verify($password, $customer['password_hash']) &&
                ($customer['account_status'] ?? '') === 'active'
            ) {
                session_regenerate_id(true);

                $_SESSION['customer_id'] = $customer['id'];
                $_SESSION['customer_name'] = $customer['full_name'];
                $_SESSION['customer_email'] = $customer['email'];

                // Clear any admin identity in this session.
                unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_email'], $_SESSION['admin_role']);

                if (isset($_POST['remember_me'])) {
                    setcookie('aura_remember_email', $customer['email'], [
                        'expires' => time() + (30 * 24 * 60 * 60),
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                } else {
                    setcookie('aura_remember_email', '', [
                        'expires' => time() - 3600,
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                }

                header("Location: home.php");
                exit;
            }

            $error = "Invalid login credentials. Please try again.";
        } catch (PDOException $e) {
            error_log("AURA Unified Login Error: " . $e->getMessage());
            $error = "Unable to log in right now. Please try again.";
        }
    }
}

$rememberedEmail = $_COOKIE['aura_remember_email'] ?? ($_COOKIE['aura_admin_email'] ?? '');

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Customer Login | AURA Wellness & Spa</title>

    <link rel="stylesheet" href="assets/css/login.css">
    <style>
        .input-group {
            position: relative;
        }
        .input-group input#password {
            padding-right: 48px;
        }
        .input-group .eye-button {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            padding: 5px;
            border: 0;
            background: transparent;
            color: #174b32;
            cursor: pointer;
            z-index: 2;
        }
        .input-group .eye-button svg {
            display: block;
            width: 21px;
            height: 21px;
        }
        .input-group .eye-button:focus-visible {
            outline: 2px solid #b58a25;
            outline-offset: 2px;
            border-radius: 5px;
        }
    </style>
</head>

<body>

<header class="navbar">

    <nav>
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>

    <div class="nav-buttons">
        <a href="login.php" class="nav-login">Log In</a>
        <a href="booking.php" class="nav-book">
            Book Appointment
        </a>
    </div>

</header>

<main class="login-container">

    <section class="brand-panel">

            <div class="decorative-line">
                ✦
            </div>

        </div>

    </section>

    <section class="form-panel">

        <div class="login-card">

            <h1>Welcome Back!</h1>

            <p class="subtitle">
                Log in to manage your appointments
                and personalized spa experience.
            </p>

            <?php if ($error): ?>
                <div class="error-message">
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                >

                <div class="input-group">
                    <span>✉</span>

                    <input
                        type="text"
                        name="identifier"
                        placeholder="Email Address or Customer ID"
                        value="<?= htmlspecialchars($rememberedEmail) ?>"
                        required
                    >
                </div>

                <div class="input-group">
                    <span>♙</span>

                    <input
                        type="password"
                        id="password"
                        name="password"
                        placeholder="Password"
                        required
                    >

                    <button
                        type="button"
                        class="eye-button"
                        id="togglePassword"
                        aria-label="Show password"
                        aria-pressed="false"
                    >
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                             stroke-width="1.8" stroke-linecap="round"
                             stroke-linejoin="round" aria-hidden="true">
                            <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>

                <div class="form-options">

                    <label>
                        <input
                            type="checkbox"
                            name="remember_me"
                        >
                        Remember me
                    </label>

                    <a href="forgot-password.php">
                        Forgot Password?
                    </a>

                </div>

                <button type="submit" class="login-button">
                    Log In
                </button>

            </form>

            <div class="divider">
                <span></span>
                <p>or</p>
                <span></span>
            </div>

            <a href="register.php" class="register-button">
                ♙ Create New Account
            </a>

        </div>

    </section>

</main>

<script src="assets/js/login.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const passwordInput = document.getElementById('password');
    const toggleButton = document.getElementById('togglePassword');

    if (!passwordInput || !toggleButton) return;

    const eyeIcon = `
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="1.8" stroke-linecap="round"
             stroke-linejoin="round" aria-hidden="true">
            <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>`;

    const eyeOffIcon = `
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="1.8" stroke-linecap="round"
             stroke-linejoin="round" aria-hidden="true">
            <path d="M3 3l18 18"/>
            <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
            <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.8"/>
            <path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.1 0 2.1-.2 3-.5"/>
        </svg>`;

    toggleButton.addEventListener('click', function () {
        const isHidden = passwordInput.type === 'password';
        passwordInput.type = isHidden ? 'text' : 'password';
        toggleButton.innerHTML = isHidden ? eyeOffIcon : eyeIcon;
        toggleButton.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        toggleButton.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
    });
});
</script>

</body>
</html>