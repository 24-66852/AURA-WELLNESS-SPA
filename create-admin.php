
<?php
require_once __DIR__ . "/config/database.php";

// EDIT THESE DETAILS
$fullName = "AURA Administrator";
$email = "admin@aura.com";
$password = "Admin@12345";

// Check if email already exists
$check = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
$check->execute([$email]);

if ($check->fetch()) {
    exit("Admin email already exists. No new account was created.");
}

// Securely hash the password
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

// Create admin account
$stmt = $pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role)
    VALUES (?, ?, ?, 'admin')
");

$stmt->execute([$fullName, $email, $passwordHash]);

echo "Admin account successfully created!";
?>
