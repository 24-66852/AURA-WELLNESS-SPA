<?php
session_start();
require_once __DIR__ . '/config/database.php';
if (!isset($pdo) || !($pdo instanceof PDO)) { http_response_code(500); exit('Database connection is not available.'); }
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
if (!isset($_SESSION['customer_id']) || (int)$_SESSION['customer_id'] <= 0) { header('Location: login.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Invalid request. Refresh and try again.'); }
$customerId = (int)$_SESSION['customer_id'];
$appointmentId = filter_input(INPUT_POST, 'appointment_id', FILTER_VALIDATE_INT);
if (!$appointmentId || $appointmentId <= 0) exit('Invalid appointment.');
$check = $pdo->prepare("SELECT appointment_id,total_price,status FROM appointments WHERE appointment_id=? AND customer_id=? LIMIT 1");
$check->execute([$appointmentId,$customerId]);
$appointment = $check->fetch(PDO::FETCH_ASSOC);
if (!$appointment) { http_response_code(404); exit('Booking not found.'); }
if ($appointment['status'] !== 'Pending') exit('This appointment is no longer accepting payment receipts.');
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
if (!isset($_FILES['payment_receipt']) || $_FILES['payment_receipt']['error'] !== UPLOAD_ERR_OK) { $_SESSION['payment_flash']='Please select a valid receipt image.'; header('Location: upload-payment.php?id='.$appointmentId); exit; }
$file=$_FILES['payment_receipt'];
if ($file['size'] > 5*1024*1024) { $_SESSION['payment_flash']='Receipt image must be 5 MB or smaller.'; header('Location: upload-payment.php?id='.$appointmentId); exit; }
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
$exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
if (!isset($exts[$mime])) { $_SESSION['payment_flash']='Only JPG, PNG, and WEBP receipt images are accepted.'; header('Location: upload-payment.php?id='.$appointmentId); exit; }
$dir=__DIR__.'/uploads/payment_receipts';
if (!is_dir($dir) && !mkdir($dir,0755,true)) { $_SESSION['payment_flash']='Unable to prepare receipt upload folder.'; header('Location: upload-payment.php?id='.$appointmentId); exit; }
$name='receipt-'.$appointmentId.'-'.bin2hex(random_bytes(8)).'.'.$exts[$mime];
if (!move_uploaded_file($file['tmp_name'],$dir.'/'.$name)) { $_SESSION['payment_flash']='Unable to save receipt image.'; header('Location: upload-payment.php?id='.$appointmentId); exit; }
$relative='uploads/payment_receipts/'.$name;
$old=$pdo->prepare("SELECT receipt_path FROM appointment_payments WHERE appointment_id=?"); $old->execute([$appointmentId]); $oldPath=$old->fetchColumn();
$save=$pdo->prepare("INSERT INTO appointment_payments (appointment_id,amount,receipt_path,payment_status,submitted_at) VALUES (?,?,?,'Submitted',NOW()) ON DUPLICATE KEY UPDATE amount=VALUES(amount),receipt_path=VALUES(receipt_path),payment_status='Submitted',admin_note=NULL,submitted_at=NOW(),verified_at=NULL,verified_by=NULL");
$save->execute([$appointmentId,$appointment['total_price'],$relative]);
if ($oldPath && $oldPath !== $relative && is_file(__DIR__.'/'.$oldPath)) @unlink(__DIR__.'/'.$oldPath);
$_SESSION['payment_flash']='GCash receipt uploaded successfully. Please wait for admin verification.';
header('Location: upload-payment.php?id='.$appointmentId); exit;
