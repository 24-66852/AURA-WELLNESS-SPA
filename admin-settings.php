<?php
session_start();
require_once __DIR__ . '/config/database.php';

/* AURA ADMIN ACCESS — follows the existing admin-customers.php guard */
if (!isset($_SESSION['admin_id']) || ($_SESSION['admin_role'] ?? '') !== 'admin') {
    header('Location: admin-login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$adminName = $_SESSION['admin_name'] ?? 'Admin';
$notice = $_SESSION['settings_flash'] ?? '';
unset($_SESSION['settings_flash']);
$error = '';
$activeTab = $_GET['tab'] ?? 'general';
$allowedTabs = ['general', 'accounts', 'booking', 'gcash', 'notifications', 'appearance', 'backup'];
if (!in_array($activeTab, $allowedTabs, true)) $activeTab = 'general';

/*
 * Settings are stored in a dedicated key/value table so this page does not
 * assume extra columns in the existing customers, appointments, rooms, or
 * services tables. The table is created automatically on first visit.
 */
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS aura_system_settings (
        setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $ex) {
    error_log('AURA Settings table setup: ' . $ex->getMessage());
    http_response_code(500);
    exit('Unable to initialize system settings. Please check database permissions.');
}

$defaults = [
    'spa_name' => 'AURA Wellness & Spa',
    'tagline' => 'Relax • Rejuvenate • Restore',
    'contact_number' => '',
    'email_address' => '',
    'spa_address' => '',
    'business_hours' => json_encode([
        'monday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'tuesday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'wednesday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'thursday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'friday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'saturday' => ['enabled' => '1', 'open' => '09:00', 'close' => '20:00'],
        'sunday' => ['enabled' => '0', 'open' => '10:00', 'close' => '18:00']
    ]),
    'booking_min_advance' => '2',
    'booking_max_days' => '30',
    'booking_cancel_hours' => '24',
    'booking_guest_limit' => '4',
    'notify_email' => '1',
    'notify_booking' => '1',
    'notify_status' => '1',
    'notify_reminder' => '1',
    'notify_sms' => '0',
    'appearance_theme' => 'green'
];

function loadSettings(PDO $pdo, array $defaults): array {
    $settings = $defaults;
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM aura_system_settings');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['setting_key'], $settings)) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    }
    return $settings;
}

function saveSetting(PDO $pdo, string $key, string $value): void {
    $stmt = $pdo->prepare('INSERT INTO aura_system_settings (setting_key, setting_value) VALUES (:setting_key, :setting_value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $stmt->execute(['setting_key' => $key, 'setting_value' => $value]);
}

$settings = loadSettings($pdo, $defaults);
$businessHours = json_decode((string)$settings['business_hours'], true);
if (!is_array($businessHours)) $businessHours = json_decode($defaults['business_hours'], true);

/* POST actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = 'Your session token has expired. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_general') {
                $values = [
                    'spa_name' => trim($_POST['spa_name'] ?? ''),
                    'tagline' => trim($_POST['tagline'] ?? ''),
                    'contact_number' => trim($_POST['contact_number'] ?? ''),
                    'email_address' => trim($_POST['email_address'] ?? ''),
                    'spa_address' => trim($_POST['spa_address'] ?? '')
                ];
                if ($values['spa_name'] === '') throw new RuntimeException('Spa name is required.');
                if ($values['email_address'] !== '' && !filter_var($values['email_address'], FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Please enter a valid spa email address.');
                }
                foreach ($values as $key => $value) saveSetting($pdo, $key, $value);
                $_SESSION['settings_flash'] = 'Spa information saved successfully.';
                header('Location: admin-settings.php?tab=general'); exit;
            }

            if ($action === 'save_hours') {
                $hours = [];
                $days = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
                foreach ($days as $day) {
                    $enabled = isset($_POST['day_enabled'][$day]) ? '1' : '0';
                    $open = $_POST['open'][$day] ?? '09:00';
                    $close = $_POST['close'][$day] ?? '20:00';
                    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $open) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $close)) {
                        throw new RuntimeException('Please provide valid business hours.');
                    }
                    if ($enabled === '1' && $close <= $open) throw new RuntimeException(ucfirst($day) . ': closing time must be later than opening time.');
                    $hours[$day] = ['enabled' => $enabled, 'open' => $open, 'close' => $close];
                }
                saveSetting($pdo, 'business_hours', json_encode($hours));
                $_SESSION['settings_flash'] = 'Business hours saved successfully.';
                header('Location: admin-settings.php?tab=general#business-hours'); exit;
            }

            if ($action === 'save_booking') {
                $fields = [
                    'booking_min_advance' => [0, 168],
                    'booking_max_days' => [1, 365],
                    'booking_cancel_hours' => [0, 720],
                    'booking_guest_limit' => [1, 20]
                ];
                foreach ($fields as $key => [$min, $max]) {
                    $value = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);
                    if ($value === false || $value < $min || $value > $max) {
                        throw new RuntimeException('Please check the booking rule values.');
                    }
                    saveSetting($pdo, $key, (string)$value);
                }
                $_SESSION['settings_flash'] = 'Booking rules saved successfully.';
                header('Location: admin-settings.php?tab=booking'); exit;
            }


            if ($action === 'save_gcash') {
                $accountName = trim($_POST['gcash_account_name'] ?? '');
                $mobileNumber = trim($_POST['gcash_number'] ?? '');
                if ($mobileNumber !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $mobileNumber)) {
                    throw new RuntimeException('Please enter a valid GCash mobile number.');
                }
                saveSetting($pdo, 'gcash_account_name', $accountName);
                saveSetting($pdo, 'gcash_mobile_number', $mobileNumber);
                saveSetting($pdo, 'gcash_number', $mobileNumber); // compatibility alias

                if (!empty($_POST['remove_gcash_qr'])) {
                    $oldQr = (string)($pdo->query("SELECT setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_qr_image','gcash_qr_path') ORDER BY CASE setting_key WHEN 'gcash_qr_image' THEN 0 ELSE 1 END LIMIT 1")->fetchColumn() ?: '');
                    if ($oldQr !== '' && is_file(__DIR__ . '/' . $oldQr)) @unlink(__DIR__ . '/' . $oldQr);
                    saveSetting($pdo, 'gcash_qr_image', '');
                    saveSetting($pdo, 'gcash_qr_path', '');
                }

                if (isset($_FILES['gcash_qr']) && $_FILES['gcash_qr']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $file = $_FILES['gcash_qr'];
                    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5 * 1024 * 1024) {
                        throw new RuntimeException('QR image must be 5 MB or smaller.');
                    }
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
                    $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
                    if (!isset($extensions[$mime])) throw new RuntimeException('Upload a JPG, PNG, or WEBP QR image.');
                    $directory = __DIR__ . '/uploads/gcash';
                    if (!is_dir($directory) && !mkdir($directory, 0755, true)) throw new RuntimeException('Unable to create the GCash upload folder.');
                    $filename = 'gcash-qr-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
                    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) throw new RuntimeException('Unable to save the GCash QR image.');
                    $oldQr = (string)($pdo->query("SELECT setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_qr_image','gcash_qr_path') ORDER BY CASE setting_key WHEN 'gcash_qr_image' THEN 0 ELSE 1 END LIMIT 1")->fetchColumn() ?: '');
                    if ($oldQr !== '' && is_file(__DIR__ . '/' . $oldQr)) @unlink(__DIR__ . '/' . $oldQr);
                    saveSetting($pdo, 'gcash_qr_image', 'uploads/gcash/' . $filename);
                    saveSetting($pdo, 'gcash_qr_path', 'uploads/gcash/' . $filename);
                }
                $_SESSION['settings_flash'] = 'GCash payment settings saved successfully.';
                header('Location: admin-settings.php?tab=gcash'); exit;
            }

            if ($action === 'save_notifications') {
                foreach (['notify_email','notify_booking','notify_status','notify_reminder','notify_sms'] as $key) {
                    saveSetting($pdo, $key, isset($_POST[$key]) ? '1' : '0');
                }
                $_SESSION['settings_flash'] = 'Notification preferences saved.';
                header('Location: admin-settings.php?tab=notifications'); exit;
            }

            if ($action === 'save_appearance') {
                $theme = $_POST['appearance_theme'] ?? 'green';
                if (!in_array($theme, ['green','sage','dark'], true)) $theme = 'green';
                saveSetting($pdo, 'appearance_theme', $theme);
                $_SESSION['settings_flash'] = 'Appearance preference saved.';
                header('Location: admin-settings.php?tab=appearance'); exit;
            }

            if ($action === 'export_settings') {
                $export = loadSettings($pdo, $defaults);
                $filename = 'aura-settings-backup-' . date('Ymd-His') . '.json';
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                echo json_encode(['product' => 'AURA Wellness & Spa', 'exported_at' => date(DATE_ATOM), 'settings' => $export], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($action === 'reset_settings') {
                $pdo->beginTransaction();
                $pdo->exec('DELETE FROM aura_system_settings');
                $pdo->commit();
                $_SESSION['settings_flash'] = 'Settings reset to the default values. Please review business details before use.';
                header('Location: admin-settings.php?tab=general'); exit;
            }
        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $ex->getMessage();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('AURA Settings Save Error: ' . $ex->getMessage());
            $error = 'Unable to save settings. Please check the database connection and try again.';
        }
    }
    $settings = loadSettings($pdo, $defaults);
    $businessHours = json_decode((string)$settings['business_hours'], true) ?: json_decode($defaults['business_hours'], true);
}

/* Existing admin account details from the active session; no assumed admin-table schema. */
$accountEmail = $_SESSION['admin_email'] ?? 'Not available in session';
$adminId = (int)($_SESSION['admin_id'] ?? 0);
$databaseStatus = 'Connected';
try { $pdo->query('SELECT 1'); } catch (PDOException $ex) { $databaseStatus = 'Unavailable'; }
$lastUpdatedStmt = $pdo->query('SELECT MAX(updated_at) FROM aura_system_settings');
$lastUpdated = $lastUpdatedStmt ? $lastUpdatedStmt->fetchColumn() : null;

$days = ['monday'=>'Monday','tuesday'=>'Tuesday','wednesday'=>'Wednesday','thursday'=>'Thursday','friday'=>'Friday','saturday'=>'Saturday','sunday'=>'Sunday'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>System Settings | AURA Wellness &amp; Spa</title>
<link rel="stylesheet" href="assets/css/admin-dashboard.css">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
<style>
:root{--aura-green:#00532e;--aura-deep:#003b25;--aura-soft:#eff1d9;--aura-cream:#fbf6ef;--aura-border:#e9dfd5;--aura-text:#17251d}
*{box-sizing:border-box}.settings-page{padding:0 22px 32px;background:var(--aura-cream);min-height:calc(100vh - 76px);color:var(--aura-text);font-family:'DM Sans',sans-serif}
.settings-hero{min-height:122px;margin:0 -22px 16px;padding:18px 30px;display:flex;align-items:center;gap:18px;background:linear-gradient(90deg,rgba(250,246,239,.98) 0%,rgba(250,246,239,.87) 48%,rgba(250,246,239,.12) 100%),url('assets/images/Serene%20Spa%20Towels%20and%20Frangipani-1.png') center/cover no-repeat}
.settings-hero-icon{font-size:48px;color:#07552d}.settings-hero h1{font:700 39px 'Playfair Display',Georgia,serif;color:#092719;margin:0 0 4px}.settings-hero p{margin:0;font-size:15px}
.settings-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 17px}.settings-tabs a{display:flex;align-items:center;gap:8px;padding:12px 17px;border:1px solid #d9dfd1;border-radius:26px;background:#fffaf5;color:#173322;text-decoration:none;font-weight:700;font-size:13px}.settings-tabs a.active{background:#00532e;color:#fff;border-color:#00532e}
.settings-grid{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(280px,.8fr);gap:16px;align-items:start}.settings-card{background:#fffaf5;border:1px solid #eee2d7;border-radius:18px;box-shadow:0 3px 8px rgba(55,39,20,.09);overflow:hidden;margin-bottom:16px}.settings-card-head{padding:13px 17px;background:#eff1d9;color:#092719;font:700 20px 'Playfair Display',Georgia,serif}.settings-card-body{padding:17px}.settings-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.field label{display:block;font-size:13px;font-weight:700;margin:0 0 6px}.field input,.field select,.field textarea{width:100%;min-height:43px;border:1px solid #cbd2ce;border-radius:10px;padding:10px 12px;background:#fff;color:#17251d;font:14px 'DM Sans',sans-serif}.field textarea{min-height:78px;resize:vertical}.field.full{grid-column:1/-1}.settings-btn{border:0;border-radius:11px;background:#00532e;color:#fff;padding:12px 18px;font:700 14px 'DM Sans',sans-serif;cursor:pointer}.settings-btn.secondary{background:#fff;color:#16432a;border:1px solid #8da696}.settings-btn.danger{background:#fff;color:#bd2424;border:1px solid #d66}.form-actions{display:flex;justify-content:flex-end;gap:9px;margin-top:17px;flex-wrap:wrap}.flash{padding:12px 15px;border-radius:10px;margin:0 0 14px;font-size:14px}.flash.success{background:#e6f4dc;color:#205b20}.flash.error{background:#fde8e8;color:#9b1c1c}
.hours-table{width:100%;border-collapse:collapse}.hours-table th,.hours-table td{padding:10px 8px;border-bottom:1px solid #eee8df;text-align:left;font-size:13px}.hours-table th{background:#f6f5e9}.hours-table input[type=time]{border:1px solid #cbd2ce;border-radius:8px;padding:7px;font:13px 'DM Sans',sans-serif}.hours-table input[type=checkbox]{accent-color:#00532e;width:17px;height:17px}.toggle-list{display:grid;gap:0}.toggle-row{display:flex;justify-content:space-between;align-items:center;gap:15px;padding:14px 2px;border-bottom:1px solid #eee8df}.toggle-row strong{display:block;font-size:14px}.toggle-row small{display:block;color:#69736c;margin-top:3px;font-size:12px}.switch{position:relative;display:inline-block;width:48px;height:26px;flex-shrink:0}.switch input{opacity:0;width:0;height:0}.slider{position:absolute;inset:0;background:#c9ceca;border-radius:20px;cursor:pointer;transition:.2s}.slider:before{content:'';position:absolute;width:20px;height:20px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}.switch input:checked+.slider{background:#08713a}.switch input:checked+.slider:before{transform:translateX(22px)}
.overview-line{display:flex;justify-content:space-between;gap:10px;padding:13px 2px;border-bottom:1px solid #eee8df;font-size:13px}.status-ok{color:#17652d;background:#e5f2d6;border-radius:18px;padding:5px 10px;font-weight:700}.status-muted{color:#7a5a13;background:#fff0cc;border-radius:18px;padding:5px 10px;font-weight:700}.info-note{font-size:12px;color:#657067;line-height:1.55;margin:10px 0 0}.tab-intro{font-size:13px;color:#657067;margin:0 0 15px}.account-box{display:flex;align-items:center;gap:14px;padding:14px;background:#f5f5e9;border:1px solid #e2e6d1;border-radius:13px}.account-avatar{width:52px;height:52px;border-radius:50%;background:#07532f;color:#fff;display:grid;place-items:center;font-size:24px}.account-box strong{display:block}.account-box small{color:#68736b}
@media(max-width:950px){.settings-grid{grid-template-columns:1fr}.settings-tabs a{font-size:12px;padding:10px 12px}}@media(max-width:600px){.settings-page{padding:0 10px 24px}.settings-hero{margin:0 -10px 13px;padding:14px;min-height:95px}.settings-hero h1{font-size:29px}.settings-hero-icon{font-size:36px}.settings-form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.hours-wrap{overflow-x:auto}.hours-table{min-width:540px}}
</style>
</head>
<body>
<div class="admin-layout">
<aside class="sidebar">
    <a href="admin-dashboard.php" class="sidebar-brand"><span class="brand-lotus">❀</span><strong>AURA</strong><small>WELLNESS &amp; SPA</small><span class="portal-label">Admin Portal</span></a>
    <nav class="sidebar-nav">
        <a href="admin-dashboard.php" class="nav-item"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
        <a href="admin-appointments.php" class="nav-item"><span class="nav-icon">▦</span><span>Appointments</span></a>
        <a href="admin-customers.php" class="nav-item"><span class="nav-icon">♧</span><span>Customers</span></a>
        <a href="admin-rooms.php" class="nav-item"><span class="nav-icon">◈</span><span>Rooms &amp; Services</span></a>
        <a href="admin-therapists.php" class="nav-item"><span class="nav-icon">♙</span><span>Therapists</span></a>
        <a href="admin-soundscapes.php" class="nav-item"><span class="nav-icon">♫</span><span>Spa Soundscapes</span></a>
        <a href="admin-reports.php" class="nav-item"><span class="nav-icon">▥</span><span>Reports &amp; Analytics</span></a>
        <a href="admin-settings.php" class="nav-item active"><span class="nav-icon">⚙</span><span>System Settings</span></a>
    </nav>
    <form method="POST" action="admin-customers.php" class="logout-form"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><button type="submit" name="logout" value="1" class="logout-button"><span>⇥</span> Log Out</button></form>
</aside>
<main class="main-content">
<header class="topbar"><div class="mobile-brand">AURA <span>Admin</span></div><div class="topbar-search"><span>⌕</span><input type="search" id="globalSearch" placeholder="Search appointment, customer, or reference no."></div><div class="topbar-actions"><a href="admin-appointments.php" class="notification-button" title="View appointments">♧</a><div class="admin-profile"><span class="profile-avatar">♟</span><span><?= e($adminName) ?></span><span class="profile-arrow">⌄</span></div></div></header>
<div class="settings-page">
<section class="settings-hero"><div class="settings-hero-icon">⚙</div><div><h1>System Settings <span style="color:#a6c77a;font-size:27px">〰</span></h1><p>Manage AURA Wellness &amp; Spa information, booking rules, and system preferences.</p></div></section>
<?php if ($notice): ?><div class="flash success"><?= e($notice) ?></div><?php endif; ?>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<nav class="settings-tabs">
<a class="<?= $activeTab==='general'?'active':'' ?>" href="admin-settings.php?tab=general">⚙ General</a>
<a class="<?= $activeTab==='accounts'?'active':'' ?>" href="admin-settings.php?tab=accounts">♙ User Accounts</a>
<a class="<?= $activeTab==='booking'?'active':'' ?>" href="admin-settings.php?tab=booking">▦ Booking Rules</a>
<a class="<?= $activeTab==='gcash'?'active':'' ?>" href="admin-settings.php?tab=gcash">₱ GCash Payments</a>
<a class="<?= $activeTab==='notifications'?'active':'' ?>" href="admin-settings.php?tab=notifications">♧ Notifications</a>
<a class="<?= $activeTab==='appearance'?'active':'' ?>" href="admin-settings.php?tab=appearance">◉ Appearance</a>
<a class="<?= $activeTab==='backup'?'active':'' ?>" href="admin-settings.php?tab=backup">▤ Backup &amp; Maintenance</a>
</nav>

<?php if ($activeTab === 'general'): ?>
<div class="settings-grid">
<div>
<section class="settings-card"><div class="settings-card-head">ⓘ &nbsp;Spa Information</div><div class="settings-card-body">
<form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_general">
<div class="settings-form-grid">
<div class="field"><label>Spa Name *</label><input name="spa_name" maxlength="150" required value="<?= e($settings['spa_name']) ?>"></div>
<div class="field"><label>Tagline</label><input name="tagline" maxlength="180" value="<?= e($settings['tagline']) ?>"></div>
<div class="field"><label>Contact Number</label><input name="contact_number" maxlength="30" value="<?= e($settings['contact_number']) ?>" placeholder="Enter official spa contact"></div>
<div class="field"><label>Email Address</label><input type="email" name="email_address" maxlength="150" value="<?= e($settings['email_address']) ?>" placeholder="Enter official spa email"></div>
<div class="field full"><label>Business Address</label><textarea name="spa_address" maxlength="500" placeholder="Enter the official AURA Wellness &amp; Spa address"><?= e($settings['spa_address']) ?></textarea></div>
</div><div class="form-actions"><button class="settings-btn" type="submit">✓ Save Spa Information</button></div></form>
</div></section>
<section class="settings-card" id="business-hours"><div class="settings-card-head">◷ &nbsp;Business Hours</div><div class="settings-card-body"><p class="tab-intro">Set the operating schedule shown to administrators; these settings are stored separately and do not automatically change existing appointment records.</p>
<form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_hours"><div class="hours-wrap"><table class="hours-table"><thead><tr><th>Day</th><th>Open</th><th>Close</th><th>Open</th></tr></thead><tbody>
<?php foreach ($days as $key=>$label): $day = $businessHours[$key] ?? ['enabled'=>'0','open'=>'09:00','close'=>'18:00']; ?><tr><td><strong><?= e($label) ?></strong></td><td><input type="time" name="open[<?= e($key) ?>]" value="<?= e($day['open'] ?? '09:00') ?>"></td><td><input type="time" name="close[<?= e($key) ?>]" value="<?= e($day['close'] ?? '18:00') ?>"></td><td><input type="checkbox" name="day_enabled[<?= e($key) ?>]" value="1" <?= ($day['enabled'] ?? '0')==='1'?'checked':'' ?> aria-label="Open on <?= e($label) ?>"></td></tr><?php endforeach; ?>
</tbody></table></div><p class="info-note">Tick Open for each day the spa operates. Unchecked means the spa is closed that day.</p><div class="form-actions"><button class="settings-btn" type="submit">✓ Save Business Hours</button></div></form>
</div></section>
</div>
<aside>
<section class="settings-card"><div class="settings-card-head">▥ &nbsp;System Overview</div><div class="settings-card-body">
<div class="overview-line"><span>Database Status</span><strong class="<?= $databaseStatus==='Connected'?'status-ok':'status-muted' ?>"><?= e($databaseStatus) ?></strong></div>
<div class="overview-line"><span>Administrator</span><strong><?= e($adminName) ?></strong></div>
<div class="overview-line"><span>Admin ID</span><strong>#<?= $adminId ?></strong></div>
<div class="overview-line"><span>Last Settings Update</span><strong><?= $lastUpdated ? e(date('M d, Y g:i A',strtotime($lastUpdated))) : 'Not yet updated' ?></strong></div>
<p class="info-note">Database status checks the current PDO connection. It does not represent a full server-health or storage-capacity audit.</p>
</div></section>
<section class="settings-card"><div class="settings-card-head">✦ &nbsp;AURA Quick Links</div><div class="settings-card-body"><p class="tab-intro">Open the connected admin modules.</p><div style="display:grid;gap:9px"><a class="settings-btn secondary" href="admin-appointments.php" style="text-decoration:none;text-align:center">▦ Appointment Management</a><a class="settings-btn secondary" href="admin-customers.php" style="text-decoration:none;text-align:center">♧ Customer Management</a><a class="settings-btn secondary" href="admin-rooms.php" style="text-decoration:none;text-align:center">◈ Rooms &amp; Services</a></div></div></section>
</aside></div>

<?php elseif ($activeTab === 'accounts'): ?>
<div class="settings-grid"><section class="settings-card"><div class="settings-card-head">♙ &nbsp;Administrator Account</div><div class="settings-card-body"><p class="tab-intro">This page reads the signed-in administrator identity from the existing login session. It does not assume a separate admin table or create additional accounts.</p><div class="account-box"><div class="account-avatar">♟</div><div><strong><?= e($adminName) ?></strong><small>Administrator · Admin ID #<?= $adminId ?></small><br><small><?= e($accountEmail) ?></small></div></div><p class="info-note">For security, account creation, password changes, and role assignment should continue through the existing AURA authentication workflow.</p><div class="form-actions"><a href="admin-dashboard.php" class="settings-btn" style="text-decoration:none">Back to Dashboard</a></div></div></section><aside class="settings-card"><div class="settings-card-head">ⓘ &nbsp;Access Control</div><div class="settings-card-body"><div class="overview-line"><span>Current Role</span><strong class="status-ok">Admin</strong></div><div class="overview-line"><span>Session</span><strong>Authenticated</strong></div><p class="info-note">Only users with an active admin session can access this settings page.</p></div></aside></div>

<?php elseif ($activeTab === 'booking'): ?>
<div class="settings-grid"><section class="settings-card"><div class="settings-card-head">▦ &nbsp;Booking Rules</div><div class="settings-card-body"><p class="tab-intro">Configure AURA booking policy values for reference. These values are saved in the settings table; appointment validation must be wired to read them before they affect customer booking behavior.</p><form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_booking"><div class="settings-form-grid">
<div class="field"><label>Minimum Advance Booking (hours)</label><input type="number" min="0" max="168" name="booking_min_advance" value="<?= e($settings['booking_min_advance']) ?>" required></div>
<div class="field"><label>Maximum Advance Booking (days)</label><input type="number" min="1" max="365" name="booking_max_days" value="<?= e($settings['booking_max_days']) ?>" required></div>
<div class="field"><label>Cancellation Notice (hours)</label><input type="number" min="0" max="720" name="booking_cancel_hours" value="<?= e($settings['booking_cancel_hours']) ?>" required></div>
<div class="field"><label>Maximum Guests per Booking</label><input type="number" min="1" max="20" name="booking_guest_limit" value="<?= e($settings['booking_guest_limit']) ?>" required></div>
</div><div class="form-actions"><button class="settings-btn" type="submit">✓ Save Booking Rules</button></div></form></div></section><aside class="settings-card"><div class="settings-card-head">ⓘ &nbsp;Implementation Note</div><div class="settings-card-body"><p class="info-note">The current appointment page uses the existing appointments, rooms, and services tables. To enforce these settings in live bookings, the customer booking form and appointment validation code must read these saved values.</p></div></aside></div>

<?php elseif ($activeTab === 'gcash'): ?>
<?php
$gcashQrPath = (string)($pdo->query("SELECT setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_qr_image','gcash_qr_path') ORDER BY CASE setting_key WHEN 'gcash_qr_image' THEN 0 ELSE 1 END LIMIT 1")->fetchColumn() ?: '');
$gcashName = (string)($pdo->query("SELECT setting_value FROM aura_system_settings WHERE setting_key='gcash_account_name'")->fetchColumn() ?: '');
$gcashNumber = (string)($pdo->query("SELECT setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_mobile_number','gcash_number') AND setting_value IS NOT NULL AND setting_value<>'' ORDER BY CASE setting_key WHEN 'gcash_mobile_number' THEN 0 ELSE 1 END LIMIT 1")->fetchColumn() ?: '');
?>
<div class="settings-grid">
<section class="settings-card"><div class="settings-card-head">₱ &nbsp;GCash Payment Setup</div><div class="settings-card-body">
<p class="tab-intro">Upload the official AURA GCash QR code. Customers scan it, pay the booking amount, and upload a screenshot of their transaction receipt. Admin verification is required before confirming an appointment.</p>
<form method="POST" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_gcash">
<div class="settings-form-grid">
<div class="field"><label>GCash Account Name</label><input name="gcash_account_name" maxlength="120" value="<?= e($gcashName) ?>" placeholder="AURA Wellness &amp; Spa"></div>
<div class="field"><label>GCash Mobile Number</label><input name="gcash_number" maxlength="20" value="<?= e($gcashNumber) ?>" placeholder="09XXXXXXXXX"></div>
<div class="field full"><label>GCash QR Code Image (JPG, PNG, or WEBP; maximum 5 MB)</label><input type="file" name="gcash_qr" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"></div>
</div>
<?php if ($gcashQrPath !== '' && is_file(__DIR__ . '/' . $gcashQrPath)): ?>
<div style="margin-top:15px"><strong>Current GCash QR Code</strong><br><img src="<?= e($gcashQrPath) ?>" alt="Current GCash QR Code" style="display:block;max-width:190px;max-height:280px;object-fit:contain;margin-top:8px;padding:10px;background:#fff;border:1px solid #ddd;border-radius:12px"></div>
<label style="display:flex;align-items:center;gap:8px;margin-top:12px;font-size:13px"><input type="checkbox" name="remove_gcash_qr" value="1"> Remove current QR image</label>
<?php else: ?><p class="info-note">No GCash QR image uploaded yet. Upload your official QR code to enable customer payment instructions.</p><?php endif; ?>
<div class="form-actions"><button class="settings-btn" type="submit">✓ Save GCash Settings</button></div>
</form></div></section>
<aside class="settings-card"><div class="settings-card-head">ⓘ &nbsp;Payment Verification Flow</div><div class="settings-card-body">
<div class="overview-line"><span>QR Code</span><strong class="<?= $gcashQrPath!==''?'status-ok':'status-muted' ?>"><?= $gcashQrPath!==''?'Uploaded':'Not uploaded' ?></strong></div>
<div class="overview-line"><span>Verification Method</span><strong>Manual by Admin</strong></div>
<div class="overview-line"><span>Booking Confirmation</span><strong>After verification</strong></div>
<p class="info-note">A submitted receipt does not automatically confirm payment. Admin must inspect the receipt and verify the transaction in GCash.</p>
</div></aside></div>

<?php elseif ($activeTab === 'notifications'): ?>
<div class="settings-grid"><section class="settings-card"><div class="settings-card-head">♧ &nbsp;Notification Preferences</div><div class="settings-card-body"><p class="tab-intro">Save notification preferences for the AURA system. Actual email or SMS delivery requires a configured mail or SMS service.</p><form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_notifications"><div class="toggle-list">
<?php $notificationItems = ['notify_email'=>['Email Notifications','Allow the system to use email notifications.'],'notify_booking'=>['New Booking Alerts','Preference for new appointment notifications.'],'notify_status'=>['Appointment Status Updates','Preference for confirmation, rejection, and cancellation alerts.'],'notify_reminder'=>['Appointment Reminders','Preference for upcoming appointment reminders.'],'notify_sms'=>['SMS Notifications','Requires an SMS gateway integration.']]; foreach ($notificationItems as $key=>$item): ?><div class="toggle-row"><div><strong><?= e($item[0]) ?></strong><small><?= e($item[1]) ?></small></div><label class="switch"><input type="checkbox" name="<?= e($key) ?>" value="1" <?= $settings[$key]==='1'?'checked':'' ?>><span class="slider"></span></label></div><?php endforeach; ?>
</div><div class="form-actions"><button class="settings-btn" type="submit">✓ Save Preferences</button></div></form></div></section><aside class="settings-card"><div class="settings-card-head">ⓘ &nbsp;Delivery Status</div><div class="settings-card-body"><div class="overview-line"><span>Preference Storage</span><strong class="status-ok">Available</strong></div><div class="overview-line"><span>Email / SMS Provider</span><strong class="status-muted">Not verified</strong></div><p class="info-note">The switches save preferences only. They do not send email or SMS until a delivery provider and sending workflow are configured.</p></div></aside></div>

<?php elseif ($activeTab === 'appearance'): ?>
<div class="settings-grid"><section class="settings-card"><div class="settings-card-head">◉ &nbsp;Appearance</div><div class="settings-card-body"><p class="tab-intro">Choose a saved appearance preference for the AURA admin portal.</p><form method="POST"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_appearance"><div class="settings-form-grid"><div class="field full"><label>Admin Theme</label><select name="appearance_theme"><option value="green" <?= $settings['appearance_theme']==='green'?'selected':'' ?>>AURA Forest Green &amp; Cream (Default)</option><option value="sage" <?= $settings['appearance_theme']==='sage'?'selected':'' ?>>Soft Sage</option><option value="dark" <?= $settings['appearance_theme']==='dark'?'selected':'' ?>>Dark Green</option></select></div></div><div class="form-actions"><button class="settings-btn" type="submit">✓ Save Appearance</button></div></form><p class="info-note">The preference is stored; applying alternate themes across all admin pages requires connecting the theme value to the shared admin stylesheet.</p></div></section><aside class="settings-card"><div class="settings-card-head">✦ &nbsp;Current Brand Style</div><div class="settings-card-body"><div style="display:flex;gap:9px;align-items:center"><span style="width:48px;height:48px;border-radius:12px;background:#00532e"></span><span style="width:48px;height:48px;border-radius:12px;background:#eff1d9"></span><span style="width:48px;height:48px;border-radius:12px;background:#fbf6ef;border:1px solid #ddd"></span></div><p class="info-note">Forest green, soft sage, and warm cream to match the existing AURA Wellness &amp; Spa admin interface.</p></div></aside></div>

<?php elseif ($activeTab === 'backup'): ?>
<div class="settings-grid"><section class="settings-card"><div class="settings-card-head">▤ &nbsp;Backup &amp; Maintenance</div><div class="settings-card-body"><p class="tab-intro">Export or reset the AURA settings stored by this page.</p><div class="overview-line"><span>Settings Table</span><strong class="status-ok">Ready</strong></div><div class="overview-line"><span>Last Settings Update</span><strong><?= $lastUpdated ? e(date('M d, Y g:i A',strtotime($lastUpdated))) : 'Not yet updated' ?></strong></div><form method="POST" class="form-actions"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><button class="settings-btn" type="submit" name="action" value="export_settings">↓ Export Settings (JSON)</button></form><form method="POST" class="form-actions" onsubmit="return confirm('Reset all saved AURA settings to their default values? This will not delete customers, appointments, rooms, or services.')"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><button class="settings-btn danger" type="submit" name="action" value="reset_settings">↻ Reset Settings to Default</button></form><p class="info-note">The export contains this page's settings only, not the full MySQL database. For a complete database backup, use phpMyAdmin Export or a verified server backup process. Resetting affects only aura_system_settings.</p></div></section><aside class="settings-card"><div class="settings-card-head">⚠ &nbsp;Maintenance Information</div><div class="settings-card-body"><p class="info-note">No database tables containing customer records, appointment records, room inventory, services, or administrator credentials are deleted by the reset action.</p></div></aside></div>
<?php endif; ?>
</div></main></div>
<script>
const globalSearch=document.getElementById('globalSearch');
if(globalSearch){globalSearch.addEventListener('keydown',function(event){if(event.key==='Enter'){const q=this.value.trim();window.location='admin-customers.php?q='+encodeURIComponent(q);}});}
</script>
</body></html>
