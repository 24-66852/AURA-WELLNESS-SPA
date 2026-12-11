<?php
session_start();

require_once __DIR__ . "/config/database.php";

// Redirect logged-in customers.
if (isset($_SESSION['customer_id'])) {
    header("Location: home.php");
    exit;
}

// Generate CSRF token.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";
$customerCode = "";
$firstName = "";
$lastName = "";
$email = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $terms = isset($_POST['terms']);

    $fullName = trim($firstName . " " . $lastName);

    // Validate CSRF token.
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = "Invalid request. Please try again.";
    } elseif (
        $firstName === '' ||
        $lastName === '' ||
        $email === '' ||
        $password === '' ||
        $confirmPassword === ''
    ) {
        $error = "Please complete all required fields.";
    } elseif (mb_strlen($firstName) > 75 || mb_strlen($lastName) > 75) {
        $error = "First name and last name must each be 75 characters or fewer.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif (strlen($email) > 255) {
        $error = "Email address is too long.";
    } elseif (
        strlen($password) < 8 ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[a-z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[^A-Za-z0-9]/', $password)
    ) {
        $error = "Password must be at least 8 characters and include an uppercase letter, lowercase letter, number, and special character.";
    } elseif ($password !== $confirmPassword) {
        $error = "Passwords do not match.";
    } elseif (!$terms) {
        $error = "Please agree to the Terms and Conditions and Privacy Policy.";
    } else {
        try {
            // Check whether the email is already registered.
            $check = $pdo->prepare(
                "SELECT id FROM customers WHERE email = :email LIMIT 1"
            );
            $check->execute(['email' => $email]);

            if ($check->fetch()) {
                $error = "This email address is already registered.";
            } else {
                // Generate a unique customer code.
                do {
                    $customerCode = "AURA" . strtoupper(bin2hex(random_bytes(4)));

                    $codeCheck = $pdo->prepare(
                        "SELECT id FROM customers WHERE customer_code = :code LIMIT 1"
                    );
                    $codeCheck->execute(['code' => $customerCode]);
                } while ($codeCheck->fetch());

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                // Keep the existing database column: first + last name are saved as full_name.
                $sql = "INSERT INTO customers
                    (customer_code, full_name, email, password_hash, account_status)
                    VALUES
                    (:customer_code, :full_name, :email, :password_hash, 'active')";

                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    'customer_code' => $customerCode,
                    'full_name' => $fullName,
                    'email' => $email,
                    'password_hash' => $passwordHash
                ]);

                $success = "Your account has been created successfully!";
                $firstName = "";
                $lastName = "";
                $email = "";

                // Regenerate CSRF token after successful registration.
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $error = "Unable to create your account. Please try again.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account | AURA Wellness &amp; Spa</title>
    <link rel="stylesheet" href="assets/css/register.css">

    <style>
        /* Signup form refinements */
        .name-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .password-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }
        .password-wrapper input {
            width: 100%;
            padding-right: 52px !important;
        }
        .eye-button {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #174b32;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 7px;
        }
        .eye-button svg {
            width: 21px;
            height: 21px;
            display: block;
        }
        .password-rules {
            margin: 9px 0 0;
            padding: 12px 15px;
            border-radius: 10px;
            background: #f1f5ed;
            color: #294b37;
            font-size: 12px;
            line-height: 1.7;
        }
        .password-rules strong {
            display: block;
            margin-bottom: 4px;
        }
        .password-rules ul {
            margin: 0;
            padding-left: 19px;
        }
        .password-rules li.valid {
            color: #18834b;
            font-weight: 600;
        }
        .terms a {
            color: #174b32;
            text-decoration: underline;
            font-weight: 600;
            cursor: pointer;
        }
        .terms a:hover { color: #b58a25; }
        .modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(15, 31, 22, .55);
        }
        .modal-backdrop.show { display: flex; }
        .policy-modal {
            width: min(560px, 100%);
            max-height: min(78vh, 680px);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            background: #fffdf8;
            border-radius: 18px;
            box-shadow: 0 18px 55px rgba(0,0,0,.25);
        }
        .policy-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 20px 24px;
            border-bottom: 1px solid #e8e1d5;
        }
        .policy-modal-header h2 {
            margin: 0;
            color: #174b32;
            font-size: 21px;
        }
        .modal-close {
            border: 0;
            background: transparent;
            color: #26382d;
            font-size: 28px;
            line-height: 1;
            cursor: pointer;
        }
        .policy-modal-content {
            padding: 20px 24px;
            overflow-y: auto;
            color: #4d514d;
            line-height: 1.65;
            font-size: 14px;
        }
        .policy-modal-content h3 {
            margin: 15px 0 5px;
            color: #174b32;
            font-size: 15px;
        }
        .policy-modal-content h3:first-child { margin-top: 0; }
        .policy-modal-footer {
            padding: 15px 24px 20px;
            border-top: 1px solid #e8e1d5;
            text-align: right;
        }
        .policy-modal-footer button {
            border: 0;
            border-radius: 9px;
            padding: 11px 28px;
            background: #174b32;
            color: white;
            font-weight: 600;
            cursor: pointer;
        }
        .policy-modal-footer button:hover { background: #236341; }
        .message { margin-bottom: 16px; }
        @media (max-width: 600px) {
            .name-row { grid-template-columns: 1fr; gap: 0; }
            .policy-modal-header, .policy-modal-content { padding-left: 18px; padding-right: 18px; }
        }
    </style>
</head>
<body>

<header class="navbar">
    <div class="nav-logo">
        AURA <span>WELLNESS &amp; SPA</span>
    </div>
    <nav>
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>
    <div class="nav-buttons">
        <a href="login.php" class="nav-login">Log In</a>
        <a href="booking.php" class="nav-book">Book Appointment</a>
    </div>
</header>

<main class="register-container">
    <section class="brand-panel">
        <!-- The spa branding image/background is controlled by register.css. -->
    </section>

    <section class="form-panel">
        <div class="register-card">
            <div class="heading">
                <span class="small-label">WELCOME TO AURA</span>
                <h1>Create Account</h1>
                <p class="subtitle">Begin your journey to relaxation and wellness.</p>
            </div>

            <?php if ($error): ?>
                <div class="message error-message" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="message success-message" role="status">
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                    <p class="customer-code-label">Your Customer ID:</p>
                    <strong class="customer-code">
                        <?= htmlspecialchars($customerCode, ENT_QUOTES, 'UTF-8') ?>
                    </strong>
                    <p><a href="login.php">Proceed to Log In</a></p>
                </div>
            <?php else: ?>
                <form method="POST" action="register.php" id="registerForm">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <div class="name-row">
                        <div class="input-field">
                            <label for="first_name">First Name</label>
                            <input
                                type="text"
                                id="first_name"
                                name="first_name"
                                placeholder="Enter your first name"
                                value="<?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?>"
                                maxlength="75"
                                autocomplete="given-name"
                                required
                            >
                        </div>

                        <div class="input-field">
                            <label for="last_name">Last Name</label>
                            <input
                                type="text"
                                id="last_name"
                                name="last_name"
                                placeholder="Enter your last name"
                                value="<?= htmlspecialchars($lastName, ENT_QUOTES, 'UTF-8') ?>"
                                maxlength="75"
                                autocomplete="family-name"
                                required
                            >
                        </div>
                    </div>

                    <div class="input-field">
                        <label for="email">Email Address</label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            placeholder="Enter your email address"
                            value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                            maxlength="255"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="input-field">
                        <label for="password">Password</label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Create a password"
                                minlength="8"
                                autocomplete="new-password"
                                aria-describedby="passwordRules"
                                required
                            >
                            <button type="button" class="eye-button" data-target="password" aria-label="Show password" aria-pressed="false">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>
                        </div>
                        <div class="password-rules" id="passwordRules">
                            <strong>Your password must meet the following requirements:</strong>
                            <ul>
                                <li id="rule-length">At least 8 characters</li>
                                <li id="rule-upper">At least one uppercase letter (A–Z)</li>
                                <li id="rule-lower">At least one lowercase letter (a–z)</li>
                                <li id="rule-number">At least one number (0–9)</li>
                                <li id="rule-special">At least one special character (!@#$%^&amp;*)</li>
                            </ul>
                        </div>
                    </div>

                    <div class="input-field">
                        <label for="confirm_password">Confirm Password</label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Enter your password again"
                                minlength="8"
                                autocomplete="new-password"
                                required
                            >
                            <button type="button" class="eye-button" data-target="confirm_password" aria-label="Show password" aria-pressed="false">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <label class="terms">
                        <input type="checkbox" name="terms" id="terms" required>
                        <span>
                            I agree to the
                            <a href="#" class="open-policy" data-modal="termsModal">Terms and Conditions</a>
                            and
                            <a href="#" class="open-policy" data-modal="privacyModal">Privacy Policy</a>.
                        </span>
                    </label>

                    <button type="submit" class="register-button">Create My Account</button>
                </form>
            <?php endif; ?>

            <div class="divider">
                <span></span>
                <p>Already have an account?</p>
                <span></span>
            </div>

            <a href="login.php" class="login-link">Log In to Your Account</a>
        </div>
    </section>
</main>

<!-- Terms and Conditions modal -->
<div class="modal-backdrop" id="termsModal" aria-hidden="true">
    <section class="policy-modal" role="dialog" aria-modal="true" aria-labelledby="termsTitle">
        <div class="policy-modal-header">
            <h2 id="termsTitle">Terms and Conditions</h2>
            <button type="button" class="modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="policy-modal-content">
            <h3>1. Account Registration</h3>
            <p>You must provide accurate and complete information when creating an AURA Wellness &amp; Spa account. You are responsible for keeping your login credentials confidential.</p>
            <h3>2. Use of Services</h3>
            <p>Your account is intended for personal use. Please provide truthful information when requesting or managing spa services and appointments.</p>
            <h3>3. Appointments and Payments</h3>
            <p>Appointments are subject to service availability and the spa's booking policies. Any required payment must be completed using the payment instructions provided by AURA Wellness &amp; Spa.</p>
            <h3>4. Cancellations and Changes</h3>
            <p>Appointment changes and cancellations are subject to the cancellation policy displayed by the spa when booking.</p>
            <h3>5. Account Security</h3>
            <p>Please notify the spa if you believe your account has been accessed without your permission. AURA may restrict accounts used in violation of these terms.</p>
            <h3>6. Updates to These Terms</h3>
            <p>These terms may be updated when service policies change. The current version will be made available through the registration page.</p>
        </div>
        <div class="policy-modal-footer">
            <button type="button" class="modal-done">Close</button>
        </div>
    </section>
</div>

<!-- Privacy Policy modal -->
<div class="modal-backdrop" id="privacyModal" aria-hidden="true">
    <section class="policy-modal" role="dialog" aria-modal="true" aria-labelledby="privacyTitle">
        <div class="policy-modal-header">
            <h2 id="privacyTitle">Privacy Policy</h2>
            <button type="button" class="modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="policy-modal-content">
            <h3>1. Information We Collect</h3>
            <p>When you register, AURA Wellness &amp; Spa collects information such as your name, email address, and account credentials. Booking-related information may also be collected when you use the system.</p>
            <h3>2. How We Use Your Information</h3>
            <p>Your information is used to create and manage your account, process appointment requests, communicate booking updates, and provide spa services.</p>
            <h3>3. Information Protection</h3>
            <p>Passwords are stored using secure password hashing. Access to personal information is limited to authorized purposes related to operating the spa system.</p>
            <h3>4. Sharing of Information</h3>
            <p>Your personal information is not intended for public display. It may be accessed by authorized personnel when necessary to manage your account and appointments, or when required by law.</p>
            <h3>5. Data Accuracy and Requests</h3>
            <p>Please provide accurate information and contact AURA Wellness &amp; Spa if your account details need correction or if you have questions about your personal information.</p>
            <h3>6. Policy Updates</h3>
            <p>This policy may be updated to reflect changes in the system or applicable requirements. The latest version will be shown on this page.</p>
        </div>
        <div class="policy-modal-footer">
            <button type="button" class="modal-done">Close</button>
        </div>
    </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Show/hide password using an eye icon.
    document.querySelectorAll('.eye-button').forEach(function (button) {
        button.addEventListener('click', function () {
            const input = document.getElementById(button.dataset.target);
            const showing = input.type === 'password';
            input.type = showing ? 'text' : 'password';
            button.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', showing ? 'true' : 'false');
            button.innerHTML = showing
                ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.8"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.1 0 2.1-.2 3-.5"/></svg>'
                : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
        });
    });

    // Live password requirement indicators.
    const password = document.getElementById('password');
    if (password) {
        const rules = [
            { id: 'rule-length', test: value => value.length >= 8 },
            { id: 'rule-upper', test: value => /[A-Z]/.test(value) },
            { id: 'rule-lower', test: value => /[a-z]/.test(value) },
            { id: 'rule-number', test: value => /[0-9]/.test(value) },
            { id: 'rule-special', test: value => /[^A-Za-z0-9]/.test(value) }
        ];

        password.addEventListener('input', function () {
            rules.forEach(function (rule) {
                const item = document.getElementById(rule.id);
                item.classList.toggle('valid', rule.test(password.value));
            });
        });
    }

    // Open policy content in an on-page modal; no page navigation.
    document.querySelectorAll('.open-policy').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            const modal = document.getElementById(link.dataset.modal);
            modal.classList.add('show');
            modal.setAttribute('aria-hidden', 'false');
            const closeButton = modal.querySelector('.modal-close');
            if (closeButton) closeButton.focus();
        });
    });

    function closeModal(modal) {
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.querySelectorAll('.modal-backdrop').forEach(function (modal) {
        modal.querySelectorAll('.modal-close, .modal-done').forEach(function (button) {
            button.addEventListener('click', function () {
                closeModal(modal);
            });
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal) closeModal(modal);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            document.querySelectorAll('.modal-backdrop.show').forEach(closeModal);
        }
    });

    // Client-side validation mirrors the server-side password rules.
    const form = document.getElementById('registerForm');
    if (form) {
        form.addEventListener('submit', function (event) {
            const value = password ? password.value : '';
            const validPassword =
                value.length >= 8 &&
                /[A-Z]/.test(value) &&
                /[a-z]/.test(value) &&
                /[0-9]/.test(value) &&
                /[^A-Za-z0-9]/.test(value);

            const confirm = document.getElementById('confirm_password');
            if (!validPassword) {
                event.preventDefault();
                alert('Password must be at least 8 characters and include uppercase, lowercase, number, and special character.');
                password.focus();
                return;
            }

            if (confirm.value !== value) {
                event.preventDefault();
                alert('Passwords do not match.');
                confirm.focus();
            }
        });
    }
});
</script>
</body>
</html>
