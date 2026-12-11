
<?php
session_start();

require_once "config/database.php";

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

$fullName = "";
$email = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $fullName = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $terms = isset($_POST['terms']);

    // Validate CSRF token.
    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        $error = "Invalid request. Please try again.";

    } elseif (
        $fullName === '' ||
        $email === '' ||
        $password === '' ||
        $confirmPassword === ''
    ) {
        $error = "Please complete all required fields.";

    } elseif (strlen($fullName) > 150) {
        $error = "Full name is too long.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";

    } elseif (strlen($email) > 255) {
        $error = "Email address is too long.";

    } elseif (strlen($password) < 8) {
        $error = "Password must be at least 8 characters.";

    } elseif ($password !== $confirmPassword) {
        $error = "Passwords do not match.";

    } elseif (!$terms) {
        $error = "Please agree to the Terms and Conditions.";

    } else {

        try {

            // Check existing email.
            $check = $pdo->prepare(
                "SELECT id FROM customers
                 WHERE email = :email LIMIT 1"
            );

            $check->execute([
                'email' => $email
            ]);

            if ($check->fetch()) {

                $error = "This email address is already registered.";

            } else {

                // Generate unique customer code.
                do {

                    $customerCode = "AURA" . strtoupper(
                        bin2hex(random_bytes(4))
                    );

                    $codeCheck = $pdo->prepare(
                        "SELECT id FROM customers
                         WHERE customer_code = :code LIMIT 1"
                    );

                    $codeCheck->execute([
                        'code' => $customerCode
                    ]);

                } while ($codeCheck->fetch());

                // Secure password hashing.
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // Insert customer account.
                $sql = "INSERT INTO customers
                    (
                        customer_code,
                        full_name,
                        email,
                        password_hash,
                        account_status
                    )
                    VALUES
                    (
                        :customer_code,
                        :full_name,
                        :email,
                        :password_hash,
                        'active'
                    )";

                $stmt = $pdo->prepare($sql);

                $stmt->execute([
                    'customer_code' => $customerCode,
                    'full_name' => $fullName,
                    'email' => $email,
                    'password_hash' => $passwordHash
                ]);

                $success = "Your account has been created successfully!";
                
                // Clear form values.
                $fullName = "";
                $email = "";

                // Regenerate CSRF token.
                $_SESSION['csrf_token'] = bin2hex(
                    random_bytes(32)
                );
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

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Create Account | AURA Wellness & Spa</title>

    <link rel="stylesheet" href="assets/css/register.css">

</head>

<body>

<!-- NAVIGATION BAR -->

<header class="navbar">

    <div class="nav-logo">
        AURA <span>WELLNESS & SPA</span>
    </div>

    <nav>
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>

    <div class="nav-buttons">

        <a href="login.php" class="nav-login">
            Log In
        </a>

        <a href="booking.php" class="nav-book">
            Book Appointment
        </a>

    </div>

</header>


<!-- MAIN REGISTRATION CONTAINER -->

<main class="register-container">


    <!-- LEFT SPA IMAGE PANEL -->

    <section class="brand-panel">
        <!-- Logo and tagline are already included in the image. -->
    </section>


    <!-- RIGHT REGISTRATION FORM -->

    <section class="form-panel">

        <div class="register-card">

            <div class="heading">

                <span class="small-label">
                    WELCOME TO AURA
                </span>

                <h1>Create Account</h1>

                <p class="subtitle">
                    Begin your journey to relaxation and wellness.
                </p>

            </div>


            <!-- ERROR MESSAGE -->

            <?php if ($error): ?>

                <div class="message error-message">
                    <?= htmlspecialchars($error) ?>
                </div>

            <?php endif; ?>


            <!-- SUCCESS MESSAGE -->

            <?php if ($success): ?>

                <div class="message success-message">

                    <?= htmlspecialchars($success) ?>

                    <p class="customer-code-label">
                        Your Customer ID:
                    </p>

                    <strong class="customer-code">
                        <?= htmlspecialchars($customerCode) ?>
                    </strong>

                    <a href="login.php">
                        Proceed to Log In
                    </a>

                </div>

            <?php endif; ?>


            <!-- REGISTRATION FORM -->

            <form method="POST" action="register.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                >


                <!-- FULL NAME -->

                <div class="input-field">

                    <label for="full_name">
                        Full Name
                    </label>

                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        placeholder="Enter your full name"
                        value="<?= htmlspecialchars($fullName) ?>"
                        maxlength="150"
                        autocomplete="name"
                        required
                    >

                </div>


                <!-- EMAIL -->

                <div class="input-field">

                    <label for="email">
                        Email Address
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        value="<?= htmlspecialchars($email) ?>"
                        maxlength="255"
                        autocomplete="email"
                        required
                    >

                </div>


                <!-- PASSWORD -->

                <div class="input-field">

                    <label for="password">
                        Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Create a password"
                            minlength="8"
                            autocomplete="new-password"
                            required
                        >

                        <button
                            type="button"
                            class="eye-button"
                            data-target="password"
                            aria-label="Show password"
                        >
                            ◉
                        </button>

                    </div>

                    <small>
                        Use at least 8 characters.
                    </small>

                </div>


                <!-- CONFIRM PASSWORD -->

                <div class="input-field">

                    <label for="confirm_password">
                        Confirm Password
                    </label>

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

                        <button
                            type="button"
                            class="eye-button"
                            data-target="confirm_password"
                            aria-label="Show password"
                        >
                            ◉
                        </button>

                    </div>

                </div>


                <!-- TERMS AND CONDITIONS -->

                <label class="terms">

                    <input
                        type="checkbox"
                        name="terms"
                        required
                    >

                    <span>
                        I agree to the
                        <a href="terms.php">Terms and Conditions</a>
                        and
                        <a href="privacy.php">Privacy Policy</a>.
                    </span>

                </label>


                <!-- SUBMIT BUTTON -->

                <button type="submit" class="register-button">

                    Create My Account

                </button>

            </form>


            <!-- DIVIDER -->

            <div class="divider">

                <span></span>

                <p>Already have an account?</p>

                <span></span>

            </div>


            <!-- LOGIN LINK -->

            <a href="login.php" class="login-link">

                Log In to Your Account

            </a>

        </div>

    </section>

</main>


<script src="assets/js/register.js"></script>

</body>
</html>
