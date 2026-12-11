
<?php
session_start();

require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/vendor/autoload.php";

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Gmail SMTP configuration
$mailConfig = require __DIR__ . "/config/mail.php";

// CSRF protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$success = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $email = trim($_POST['email'] ?? '');

    // Validate CSRF token
    if (
        !hash_equals(
            $_SESSION['csrf_token'],
            $_POST['csrf_token'] ?? ''
        )
    ) {
        $error = "Invalid request. Please try again.";

    } elseif (
        $email === '' ||
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $error = "Please enter a valid email address.";

    } else {

        try {

            // Find registered active customer
            $stmt = $pdo->prepare("
                SELECT id, full_name, email
                FROM customers
                WHERE email = :email
                AND account_status = 'active'
                LIMIT 1
            ");

            $stmt->execute([
                'email' => $email
            ]);

            $customer = $stmt->fetch();

            // Use a generic response to avoid revealing
            // whether an email is registered.
            if ($customer) {

                // Generate secure reset token
                $token = bin2hex(random_bytes(32));

                // Store only the SHA-256 hash
                $tokenHash = hash('sha256', $token);

               // Expiration will be calculated using MySQL time.

                // Remove previous reset requests
                $deleteStmt = $pdo->prepare("
                    DELETE FROM password_resets
                    WHERE customer_id = :customer_id
                ");

                $deleteStmt->execute([
                    'customer_id' => $customer['id']
                ]);

                // Save new reset request
               $insertStmt = $pdo->prepare("
    INSERT INTO password_resets
    (customer_id, token_hash, expires_at)
    VALUES
    (:customer_id, :token_hash,
     DATE_ADD(NOW(), INTERVAL 15 MINUTE))
");

$insertStmt->execute([
    'customer_id' => $customer['id'],
    'token_hash' => $tokenHash
]);
                // Build reset URL
                $basePath = rtrim(
                    dirname($_SERVER['SCRIPT_NAME']),
                    '/\\'
                );

                $protocol = (
                    !empty($_SERVER['HTTPS']) &&
                    $_SERVER['HTTPS'] !== 'off'
                ) ? 'https://' : 'http://';

                $resetLink = $protocol .
                    $_SERVER['HTTP_HOST'] .
                    $basePath .
                    '/reset-password.php?token=' .
                    urlencode($token);

                // Send email using PHPMailer
                $mail = new PHPMailer(true);

                $mail->isSMTP();
                $mail->Host = $mailConfig['host'];
                $mail->SMTPAuth = true;

                $mail->Username = $mailConfig['username'];
                $mail->Password = $mailConfig['password'];

                $mail->Port = (int) $mailConfig['port'];

                if ($mailConfig['encryption'] === 'tls') {
                    $mail->SMTPSecure =
                        PHPMailer::ENCRYPTION_STARTTLS;
                } elseif ($mailConfig['encryption'] === 'ssl') {
                    $mail->SMTPSecure =
                        PHPMailer::ENCRYPTION_SMTPS;
                }

                $mail->CharSet = 'UTF-8';

                $mail->setFrom(
                    $mailConfig['from_email'],
                    $mailConfig['from_name']
                );

                $mail->addAddress(
                    $customer['email'],
                    $customer['full_name']
                );

                $mail->isHTML(true);

                $mail->Subject =
                    'Password Reset - AURA Wellness & Spa';

                $safeName = htmlspecialchars(
                    $customer['full_name'],
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeLink = htmlspecialchars(
                    $resetLink,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $mail->Body = "
                    <div style='font-family:Arial,sans-serif;
                                max-width:600px;
                                margin:auto;
                                padding:30px;
                                color:#183e29;
                                background:#f8f5ef;'>

                        <h2 style='color:#204b30;'>
                            AURA Wellness &amp; Spa
                        </h2>

                        <h3>Password Reset Request</h3>

                        <p>Hello {$safeName},</p>

                        <p>
                            We received a request to reset
                            your AURA account password.
                        </p>

                        <p>
                            Click the button below to create
                            a new password.
                        </p>

                        <p style='margin:30px 0;'>
                            <a href='{$safeLink}'
                               style='background:#204b30;
                                      color:#ffffff;
                                      padding:14px 25px;
                                      text-decoration:none;
                                      border-radius:8px;
                                      display:inline-block;'>
                                Reset My Password
                            </a>
                        </p>

                        <p>
                            This link will expire in
                            <strong>15 minutes</strong>.
                        </p>

                        <p>
                            If you did not request a password
                            reset, you can safely ignore
                            this email.
                        </p>

                        <hr>

                        <p style='font-size:12px;color:#777;'>
                            AURA Wellness &amp; Spa
                        </p>

                    </div>
                ";

                $mail->AltBody =
                    "Hello " . $customer['full_name'] .
                    ",\n\nReset your password using this link:\n" .
                    $resetLink .
                    "\n\nThis link expires in 15 minutes.";

                $mail->send();
            }

            $success = "
                If an active account exists with that email
                address, a password reset link has been sent.
                Please check your inbox.
            ";

        } catch (Throwable $e) {

            // Log technical errors without displaying
            // sensitive server details to customers.
            error_log(
                "AURA Password Reset Error: " . $e->getMessage()
            );

            $error =
                "Unable to process your request right now. " .
                "Please try again later.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Forgot Password | AURA Wellness &amp; Spa</title>

    <link rel="stylesheet" href="assets/css/login.css">

    <style>
        .forgot-description {
            color: #777;
            line-height: 1.7;
            margin-bottom: 30px;
        }

        .forgot-card h1 {
            margin-bottom: 12px;
        }

        .forgot-card .input-group {
            margin-bottom: 22px;
        }

        .forgot-card .login-button {
            width: 100%;
            cursor: pointer;
            border: none;
        }

        .back-login {
            display: block;
            text-align: center;
            margin-top: 25px;
            color: #204b30;
            text-decoration: none;
            font-weight: 600;
        }

        .back-login:hover {
            text-decoration: underline;
        }

        .success-message {
            background: #e8f5e9;
            color: #245b32;
            border: 1px solid #b7d9bc;
            padding: 14px;
            border-radius: 10px;
            margin-bottom: 20px;
            line-height: 1.5;
        }

        .error-message {
            margin-bottom: 20px;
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
        <div class="decorative-line">✦</div>
    </section>

    <section class="form-panel">

        <div class="login-card forgot-card">

            <h1>Forgot Password?</h1>

            <p class="forgot-description">
                Don't worry! Enter your registered email
                address and we'll send you a link to reset
                your password.
            </p>

            <?php if ($success): ?>

                <div class="success-message">
                    <?= htmlspecialchars($success) ?>
                </div>

            <?php endif; ?>

            <?php if ($error): ?>

                <div class="error-message">
                    <?= htmlspecialchars($error) ?>
                </div>

            <?php endif; ?>

            <form method="POST" action="forgot-password.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars(
                        $_SESSION['csrf_token']
                    ) ?>"
                >

                <div class="input-group">

                    <span>✉</span>

                    <input
                        type="email"
                        name="email"
                        placeholder="Enter your email address"
                        value="<?= htmlspecialchars(
                            $_POST['email'] ?? ''
                        ) ?>"
                        required
                    >

                </div>

                <button type="submit" class="login-button">
                    Send Reset Link
                </button>

            </form>

            <a href="login.php" class="back-login">
                ← Back to Login
            </a>

        </div>

    </section>

</main>

</body>
</html>
