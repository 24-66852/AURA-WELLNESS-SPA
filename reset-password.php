
<?php
session_start();

require_once __DIR__ . "/config/database.php";

// CSRF protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";
$validToken = false;
$resetRequest = null;

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$tokenHash = '';

if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $tokenHash = hash('sha256', $token);

    try {
        $stmt = $pdo->prepare("
            SELECT
                pr.id AS reset_id,
                pr.customer_id
            FROM password_resets pr
            INNER JOIN customers c ON c.id = pr.customer_id
            WHERE pr.token_hash = :token_hash
              AND pr.used_at IS NULL
              AND pr.expires_at > NOW()
              AND c.account_status = 'active'
            LIMIT 1
        ");

        $stmt->execute(['token_hash' => $tokenHash]);
        $resetRequest = $stmt->fetch();

        if ($resetRequest) {
            $validToken = true;
        }

    } catch (PDOException $e) {
        error_log("AURA Reset Password Error: " . $e->getMessage());
        $error = "Unable to verify your reset link. Please try again.";
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && $validToken) {

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        $error = "Invalid request. Please refresh the page.";

    } else {
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($password === '' || $confirmPassword === '') {
            $error = "Please complete both password fields.";

        } elseif (strlen($password) < 8) {
            $error = "Password must contain at least 8 characters.";

        } elseif (!preg_match('/[A-Z]/', $password)) {
            $error = "Password must contain at least one uppercase letter.";

        } elseif (!preg_match('/[a-z]/', $password)) {
            $error = "Password must contain at least one lowercase letter.";

        } elseif (!preg_match('/[0-9]/', $password)) {
            $error = "Password must contain at least one number.";

        } elseif (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $error = "Password must contain at least one special character.";

        } elseif ($password !== $confirmPassword) {
            $error = "Passwords do not match.";

        } else {
            try {
                $pdo->beginTransaction();

                $checkStmt = $pdo->prepare("
                    SELECT customer_id
                    FROM password_resets
                    WHERE id = :id
                      AND token_hash = :token_hash
                      AND used_at IS NULL
                      AND expires_at > NOW()
                    FOR UPDATE
                ");

                $checkStmt->execute([
                    'id' => $resetRequest['reset_id'],
                    'token_hash' => $tokenHash
                ]);

                $currentRequest = $checkStmt->fetch();

                if (!$currentRequest) {
                    $pdo->rollBack();
                    $validToken = false;
                    $error = "This reset link has expired or has already been used.";

                } else {
                    $passwordHash = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $updateStmt = $pdo->prepare("
                        UPDATE customers
                        SET password_hash = :password_hash
                        WHERE id = :customer_id
                    ");

                    $updateStmt->execute([
                        'password_hash' => $passwordHash,
                        'customer_id' => $currentRequest['customer_id']
                    ]);

                    $usedStmt = $pdo->prepare("
                        UPDATE password_resets
                        SET used_at = NOW()
                        WHERE id = :id
                    ");

                    $usedStmt->execute([
                        'id' => $resetRequest['reset_id']
                    ]);

                    $pdo->commit();

                    $success = "Your password has been successfully reset. You can now log in using your new password.";
                    $validToken = false;
                    $token = '';
                }

            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("AURA Password Update Error: " . $e->getMessage());
                $error = "Unable to update your password. Please try again.";
            }
        }
    }
}

if (!$validToken && !$success && !$error) {
    $error = "This password reset link is invalid, expired, or has already been used.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password | AURA Wellness &amp; Spa</title>
    <link rel="stylesheet" href="assets/css/reset-password.css">
</head>
<body>

<header class="site-header">
    <a href="home.php" class="header-logo" aria-label="AURA Wellness and Spa Home">
        <span class="logo-symbol">❀</span>
        <span class="logo-words">
            <strong>AURA</strong>
            <small>WELLNESS &amp; SPA</small>
        </span>
    </a>

    <nav class="main-nav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>

    <div class="header-actions">
        <a href="login.php" class="header-login">
            <span class="user-icon">●</span> Log In
        </a>
        <a href="booking.php" class="header-book">
            <span>▦</span> Book Appointment
        </a>
    </div>
</header>

<main class="reset-layout">

    <section class="brand-panel">
        <div class="brand-content">
            <div class="brand-lotus"></div>
            <div class="brand-name"></div>
            <div class="brand-subtitle"></div>
            <p class="brand-tagline">
        
            </p>
        </div>
    </section>

    <section class="form-area">
        <div class="leaf-decoration leaf-top">❧</div>

        <div class="reset-card">

            <div class="reset-icon">
                <span class="lock-icon">♙</span>
                <span class="reset-arrow">↻</span>
            </div>

            <h1>Reset Password</h1>
            <p class="form-description">
                Create a new password for your account.
            </p>

            <?php if ($success): ?>

                <div class="message success-message">
                    <?= htmlspecialchars($success) ?>
                </div>

                <a href="login.php" class="submit-button success-button">
                    Back to Login
                </a>

            <?php elseif ($validToken): ?>

                <?php if ($error): ?>
                    <div class="message error-message">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <form method="POST"
                      action="reset-password.php?token=<?= htmlspecialchars(urlencode($token)) ?>"
                      id="resetForm">

                    <input type="hidden" name="token"
                           value="<?= htmlspecialchars($token) ?>">

                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

                    <div class="field-group">
                        <label for="password">New Password <span>*</span></label>

                        <div class="password-input">
                            <span class="field-lock">♙</span>
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Enter new password"
                                autocomplete="new-password"
                                required
                            >
                            <button type="button" class="toggle-password"
                                    data-target="password" aria-label="Show password">
                                ◉
                            </button>
                        </div>
                    </div>

                    <div class="field-group">
                        <label for="confirm_password">Confirm New Password <span>*</span></label>

                        <div class="password-input">
                            <span class="field-lock">♙</span>
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Confirm new password"
                                autocomplete="new-password"
                                required
                            >
                            <button type="button" class="toggle-password"
                                    data-target="confirm_password" aria-label="Show password">
                                ◉
                            </button>
                        </div>
                    </div>

                    <div class="requirements-box">
                        <div class="requirements-heading">
                            <span class="info-icon">i</span>
                            <strong>Password must contain:</strong>
                        </div>

                        <ul class="requirements-list">
                            <li id="req-length"><span class="check-box"></span>At least 8 characters</li>
                            <li id="req-upper"><span class="check-box"></span>One uppercase letter (A–Z)</li>
                            <li id="req-lower"><span class="check-box"></span>One lowercase letter (a–z)</li>
                            <li id="req-number"><span class="check-box"></span>One number (0–9)</li>
                            <li id="req-special"><span class="check-box"></span>One special character (e.g., !@#$%)</li>
                        </ul>
                    </div>

                    <div id="match-message" class="match-message"></div>

                    <button type="submit" class="submit-button">
                        <span class="button-icon">↻</span>
                        Reset Password
                    </button>
                </form>

                <div class="back-login-wrap">
                    <span></span>
                    <a href="login.php">Back to Log In</a>
                    <span></span>
                </div>

            <?php else: ?>

                <div class="message error-message">
                    <?= htmlspecialchars($error) ?>
                </div>

                <a href="forgot-password.php" class="submit-button">
                    Request a New Reset Link
                </a>

                <div class="back-login-wrap">
                    <span></span>
                    <a href="login.php">Back to Log In</a>
                    <span></span>
                </div>

            <?php endif; ?>

        </div>

        <div class="leaf-decoration leaf-bottom">❧</div>
    </section>
</main>

<footer class="site-footer">
    <div class="footer-brand">
        <span class="footer-lotus">❀</span>
        <span>
            <strong>AURA</strong>
            <small>WELLNESS &amp; SPA</small>
        </span>
    </div>

    <div class="footer-item">
        <span class="footer-icon">♦</span>
        <p>123 Wellness Ave.,<br>Quezon City, Philippines</p>
    </div>

    <div class="footer-item">
        <span class="footer-icon">☎</span>
        <p>(02) 8123-4567</p>
    </div>

    <div class="footer-item">
        <span class="footer-icon">✉</span>
        <p>inquiry@aurawellnessspa.com</p>
    </div>

    <div class="footer-social">
        <a href="#" aria-label="Facebook">f</a>
        <a href="#" aria-label="Instagram">◎</a>
        <a href="#" aria-label="TikTok">♪</a>
    </div>
</footer>

<script>
const passwordInput = document.getElementById('password');
const confirmInput = document.getElementById('confirm_password');

if (passwordInput && confirmInput) {
    const rules = {
        'req-length': value => value.length >= 8,
        'req-upper': value => /[A-Z]/.test(value),
        'req-lower': value => /[a-z]/.test(value),
        'req-number': value => /[0-9]/.test(value),
        'req-special': value => /[^A-Za-z0-9]/.test(value)
    };

    function updateRequirements() {
        const value = passwordInput.value;

        Object.entries(rules).forEach(([id, test]) => {
            const item = document.getElementById(id);
            const passed = test(value);

            item.classList.toggle('passed', passed);
            item.querySelector('.check-box').textContent = passed ? '✓' : '';
        });

        updateMatchMessage();
    }

    function updateMatchMessage() {
        const message = document.getElementById('match-message');

        if (!confirmInput.value) {
            message.textContent = '';
            message.className = 'match-message';
            return;
        }

        if (passwordInput.value === confirmInput.value) {
            message.textContent = 'Passwords match.';
            message.className = 'match-message match-success';
        } else {
            message.textContent = 'Passwords do not match.';
            message.className = 'match-message match-error';
        }
    }

    passwordInput.addEventListener('input', updateRequirements);
    confirmInput.addEventListener('input', updateMatchMessage);

    document.querySelectorAll('.toggle-password').forEach(button => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.dataset.target);
            const isPassword = input.type === 'password';

            input.type = isPassword ? 'text' : 'password';
            button.textContent = isPassword ? '◎' : '◉';
            button.setAttribute(
                'aria-label',
                isPassword ? 'Hide password' : 'Show password'
            );
        });
    });

    document.getElementById('resetForm').addEventListener('submit', event => {
        const allValid = Object.values(rules).every(test => test(passwordInput.value));

        if (!allValid) {
            event.preventDefault();
            alert('Please complete all password requirements.');
            return;
        }

        if (passwordInput.value !== confirmInput.value) {
            event.preventDefault();
            alert('Passwords do not match.');
        }
    });
}
</script>

</body>
</html>
