<?php
session_start();
require_once __DIR__ . '/config/database.php';
if (!isset($pdo) || !($pdo instanceof PDO)) exit('Database connection is not available.');
if (!isset($_SESSION['customer_id']) || (int)$_SESSION['customer_id'] <= 0) { header('Location: login.php'); exit; }
$customerId = (int)$_SESSION['customer_id'];
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$appointmentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$appointmentId || $appointmentId <= 0) { header('Location: my_bookings.php'); exit; }
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
$pdo->exec("CREATE TABLE IF NOT EXISTS appointment_payments (
 payment_id INT AUTO_INCREMENT PRIMARY KEY, appointment_id INT NOT NULL UNIQUE,
 payment_method VARCHAR(30) NOT NULL DEFAULT 'GCash', amount DECIMAL(10,2) NOT NULL,
 receipt_path VARCHAR(255) DEFAULT NULL,
 payment_status ENUM('Unpaid','Submitted','Verified','Rejected') NOT NULL DEFAULT 'Unpaid',
 admin_note VARCHAR(500) DEFAULT NULL, submitted_at DATETIME DEFAULT NULL,
 verified_at DATETIME DEFAULT NULL, verified_by INT DEFAULT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_appointment_payments_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$stmt=$pdo->prepare("SELECT a.appointment_id,a.total_price,a.status,s.service_name FROM appointments a JOIN services s ON s.service_id=a.service_id WHERE a.appointment_id=? AND a.customer_id=? LIMIT 1");
$stmt->execute([$appointmentId,$customerId]); $booking=$stmt->fetch(PDO::FETCH_ASSOC);
if (!$booking) { http_response_code(404); exit('Booking not found.'); }
$ps=$pdo->prepare("SELECT * FROM appointment_payments WHERE appointment_id=? LIMIT 1"); $ps->execute([$appointmentId]); $payment=$ps->fetch(PDO::FETCH_ASSOC) ?: null;
if ($booking['status'] !== 'Pending' && !($booking['status'] === 'Confirmed' && ($payment['payment_status'] ?? '') === 'Verified')) { exit('This booking is no longer accepting payment receipts.'); }

$settings=[];
$q=$pdo->query("SELECT setting_key,setting_value FROM aura_system_settings WHERE setting_key IN ('gcash_qr_image','gcash_qr_path','gcash_account_name','gcash_mobile_number','gcash_number')");
foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) $settings[$row['setting_key']]=$row['setting_value'];
$qr=trim((string)($settings['gcash_qr_path'] ?? ''));
if ($qr === '') $qr=trim((string)($settings['gcash_qr_image'] ?? ''));
$gcashNumber=trim((string)($settings['gcash_number'] ?? ($settings['gcash_mobile_number'] ?? '')));
$paymentStatus=$payment['payment_status'] ?? 'Unpaid';
$paymentMessage=$_SESSION['payment_flash'] ?? '';
unset($_SESSION['payment_flash']);
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GCash Payment | AURA Wellness &amp; Spa</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet"><style>
*{box-sizing:border-box}body{margin:0;background:#faf7ef;color:#092f25;font-family:Montserrat,Arial,sans-serif}.wrap{max-width:980px;margin:48px auto;padding:0 22px}.card{background:#fffdf8;border:1px solid #e8e0d1;border-radius:22px;padding:34px;box-shadow:0 8px 28px #183b2910}.eyebrow{color:#668e43;font-weight:700;letter-spacing:.08em;text-transform:uppercase;font-size:12px}h1,h2{font-family:'Cormorant Garamond',Georgia,serif;color:#004b37;margin:8px 0 14px}h1{font-size:42px}h2{font-size:29px}.amount{font-size:22px;margin:12px 0 22px}.qr{width:220px;max-width:100%;height:auto;max-height:390px;object-fit:contain;background:#fff;padding:12px;border:1px solid #ddd;border-radius:14px;display:block;margin:18px 0}.details{background:#eff1df;border-radius:14px;padding:18px;margin:18px 0;line-height:1.9}.upload{margin-top:26px;padding-top:22px;border-top:1px solid #e5dfd2}label{display:block;font-weight:700;margin:0 0 10px}input[type=file]{width:100%;padding:13px;border:1px solid #d4d8c8;border-radius:10px;background:white}button,.back{display:inline-block;border:0;border-radius:40px;background:#00533d;color:#fff;padding:16px 26px;font-weight:700;font-size:16px;text-decoration:none;cursor:pointer;margin-top:16px}button{width:100%}.hint{color:#6a746d;font-size:13px;line-height:1.6}.alert{background:#fff2d7;border:1px solid #ead49e;border-radius:12px;padding:14px;margin:16px 0}.success{background:#e7f4df;border-color:#c8dfb8;color:#205b2d}.status{display:inline-block;padding:8px 14px;border-radius:30px;background:#fff2d7;font-weight:700}.status.submitted{background:#e7f4df;color:#205b2d}.status.rejected{background:#fde8e8;color:#982626}@media(max-width:600px){.card{padding:22px}h1{font-size:34px}}
</style></head><body><main class="wrap"><section class="card"><div class="eyebrow">AURA Wellness &amp; Spa · Secure Payment</div><h1>GCash Payment</h1><p>Pay for your appointment using the official AURA GCash QR code. After payment, upload a screenshot of your successful transaction on this page.</p><div class="amount">Amount to Pay: <strong>₱<?=number_format((float)$booking['total_price'],2)?></strong></div>
<div class="details"><div><strong>Booking Reference:</strong> AURA-<?=date('Ymd')?>-<?=str_pad((string)$appointmentId,3,'0',STR_PAD_LEFT)?></div><div><strong>Service:</strong> <?=e($booking['service_name'])?></div><?php if(!empty($settings['gcash_account_name'])):?><div><strong>Account Name:</strong> <?=e($settings['gcash_account_name'])?></div><?php endif;?><?php if($gcashNumber!==''):?><div><strong>GCash Number:</strong> <?=e($gcashNumber)?></div><?php endif;?></div>
<?php if($paymentMessage!==''):?><div class="alert"><?=e($paymentMessage)?></div><?php endif;?>
<?php if($qr!=='' && is_file(__DIR__.'/'.$qr)): ?><img class="qr" src="<?=e($qr)?>" alt="Official AURA GCash QR Code"><?php else: ?><div class="alert">The official GCash QR code is not configured. Please ask the administrator to upload it in Admin Settings → GCash.</div><?php endif; ?>
<?php if($paymentStatus==='Submitted'):?><div class="alert success"><strong>Payment receipt submitted.</strong><br>Your booking is waiting for admin payment verification. Your appointment is not confirmed yet.</div>
<?php elseif($paymentStatus==='Verified'):?><div class="alert success"><strong>Payment verified!</strong><br>Your appointment has been confirmed. You can view your booking details in My Bookings.</div>
<?php else:?><?php if($paymentStatus==='Rejected'):?><div class="alert">Your previous receipt was rejected. Please review the admin note and upload a new receipt.</div><?php endif;?>
<?php if($qr!=='' && is_file(__DIR__.'/'.$qr)):?><form class="upload" method="POST" action="upload-payment-receipt.php" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><input type="hidden" name="appointment_id" value="<?=(int)$appointmentId?>"><label for="payment_receipt">Upload GCash transaction receipt (JPG, PNG, or WEBP; maximum 5 MB)</label><input id="payment_receipt" type="file" name="payment_receipt" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required><p class="hint">Make sure your screenshot clearly shows the transaction amount, date, and reference number. The admin will manually verify your payment before your appointment is confirmed.</p><button type="submit">Submit Payment Receipt</button></form><?php endif;?><?php endif;?>
<a class="back" href="my_bookings.php">View My Bookings</a></section></main></body></html>