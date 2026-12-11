<?php

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

function sendAppointmentStatusEmail(PDO $pdo, int $appointmentId, string $newStatus): void
{
    $mailConfigPath = __DIR__ . '/../config/mail.php';
    if (!is_file($mailConfigPath)) {
        throw new RuntimeException('Email configuration file is missing: config/mail.php');
    }

    $mailConfig = require $mailConfigPath;
    foreach (['host', 'port', 'username', 'password', 'encryption', 'from_email', 'from_name'] as $key) {
        if (!isset($mailConfig[$key]) || $mailConfig[$key] === '') {
            throw new RuntimeException('Missing mail configuration value: ' . $key);
        }
    }

    $stmt = $pdo->prepare(" 
        SELECT
            a.appointment_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.guest_count,
            a.total_price,
            a.status,
            c.full_name,
            c.email,
            s.service_name,
            r.room_code
        FROM appointments a
        INNER JOIN customers c ON c.id = a.customer_id
        INNER JOIN services s ON s.service_id = a.service_id
        LEFT JOIN rooms r ON r.room_id = a.room_id
        WHERE a.appointment_id = :appointment_id
        LIMIT 1
    ");
    $stmt->execute([':appointment_id' => $appointmentId]);
    $appointment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$appointment) {
        throw new RuntimeException('Appointment not found for email notification.');
    }
    if (empty($appointment['email']) || !filter_var($appointment['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Customer email address is missing or invalid.');
    }

    $statusMessages = [
        'Confirmed' => 'Your appointment has been approved and confirmed.',
        'Rejected' => 'Unfortunately, your appointment request has been rejected.',
        'Cancelled' => 'Your appointment has been cancelled.',
        'Completed' => 'Your appointment has been marked as completed.'
    ];
    $statusMessage = $statusMessages[$newStatus] ?? ('Your appointment status has been updated to ' . $newStatus . '.');

    $safe = static function ($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    };

    $customerName = $safe($appointment['full_name']);
    $serviceName = $safe($appointment['service_name']);
    $date = $safe(date('F j, Y', strtotime($appointment['appointment_date'])));
    $startTime = $safe(date('g:i A', strtotime($appointment['start_time'])));
    $endTime = $safe(date('g:i A', strtotime($appointment['end_time'])));
    $room = !empty($appointment['room_code']) ? $safe($appointment['room_code']) : 'To be assigned';
    $status = $safe($newStatus);
    $message = $safe($statusMessage);
    $guestCount = (int)$appointment['guest_count'];
    $totalPrice = number_format((float)$appointment['total_price'], 2);

    $mail = new PHPMailer(true);

    // TEMPORARY SMTP diagnostics: details are written to the PHP error log.
    // Remove or set SMTPDebug to 0 after successful testing.
    $mail->SMTPDebug = 2;
    $mail->Debugoutput = static function ($debugMessage, $level): void {
        error_log('AURA SMTP [' . $level . ']: ' . $debugMessage);
    };

    $mail->isSMTP();
    $mail->Host = $mailConfig['host'];
    $mail->SMTPAuth = true;
    $mail->Username = $mailConfig['username'];
    $mail->Password = $mailConfig['password'];
    $mail->Port = (int)$mailConfig['port'];

    if (strtolower((string)$mailConfig['encryption']) === 'tls') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    } elseif (strtolower((string)$mailConfig['encryption']) === 'ssl') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    }

    $mail->CharSet = 'UTF-8';
    $mail->setFrom($mailConfig['from_email'], $mailConfig['from_name']);
    $mail->addAddress($appointment['email'], $appointment['full_name']);
    $mail->isHTML(true);
    $mail->Subject = 'Appointment Status Update - AURA Wellness & Spa';
    $mail->Body = "
        <div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:28px;color:#183e29;background:#f8f5ef;'>
            <h2 style='color:#204b30;'>AURA Wellness &amp; Spa</h2>
            <h3>Appointment Status Update</h3>
            <p>Hello {$customerName},</p>
            <p>{$message}</p>
            <p><strong>Appointment Details</strong></p>
            <table style='border-collapse:collapse;width:100%;'>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Appointment ID</td><td style='padding:8px;border-bottom:1px solid #ddd;'>#{$appointmentId}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Service</td><td style='padding:8px;border-bottom:1px solid #ddd;'>{$serviceName}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Date</td><td style='padding:8px;border-bottom:1px solid #ddd;'>{$date}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Time</td><td style='padding:8px;border-bottom:1px solid #ddd;'>{$startTime} - {$endTime}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Guests</td><td style='padding:8px;border-bottom:1px solid #ddd;'>{$guestCount}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Room</td><td style='padding:8px;border-bottom:1px solid #ddd;'>{$room}</td></tr>
                <tr><td style='padding:8px;border-bottom:1px solid #ddd;'>Total</td><td style='padding:8px;border-bottom:1px solid #ddd;'>₱{$totalPrice}</td></tr>
                <tr><td style='padding:8px;'>Status</td><td style='padding:8px;'><strong>{$status}</strong></td></tr>
            </table>
            <p style='margin-top:24px;'>Thank you for choosing AURA Wellness &amp; Spa.</p>
            <hr>
            <p style='font-size:12px;color:#777;'>This is an automated notification. Please do not reply to this email.</p>
        </div>
    ";
    $mail->AltBody = "Hello {$appointment['full_name']},\n\n{$statusMessage}\n\nAppointment #{$appointmentId}\nService: {$appointment['service_name']}\nDate: {$appointment['appointment_date']}\nTime: {$appointment['start_time']} - {$appointment['end_time']}\nStatus: {$newStatus}\n\nThank you for choosing AURA Wellness & Spa.";

    $mail->send();
    error_log('AURA appointment email sent successfully for appointment #' . $appointmentId . '.');
}
