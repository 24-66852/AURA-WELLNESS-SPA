<?php
session_start();

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/config/database.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit('Database connection is not available. Check config/database.php.');
}

// AJAX: Check all room availability for the selected date and time.
if (($_GET['action'] ?? '') === 'check_rooms') {
    header('Content-Type: application/json; charset=utf-8');

    $date = $_GET['date'] ?? '';
    $time = $_GET['time'] ?? '';
    $serviceIdCheck = (int)($_GET['service_id'] ?? 0);
    $guestCountCheck = (int)($_GET['guest_count'] ?? 1);

    if (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
        !preg_match('/^\d{2}:\d{2}$/', $time) ||
        $serviceIdCheck <= 0
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Please select a valid date, time, and service.'
        ]);
        exit;
    }

    $serviceStmt = $pdo->prepare(
        "SELECT service_name, duration_minutes
         FROM services
         WHERE service_id = ? AND active = 1
         LIMIT 1"
    );
    $serviceStmt->execute([$serviceIdCheck]);
    $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);

    if (!$service) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid service.']);
        exit;
    }

    $start = new DateTime($date . ' ' . $time . ':00');
    $end = clone $start;
    $end->modify('+' . (int)$service['duration_minutes'] . ' minutes');
    $cleaningEnd = clone $end;
    $cleaningEnd->modify('+30 minutes');

    $roomsStmt = $pdo->prepare(
        "SELECT
            r.room_id,
            r.room_code,
            r.room_type,
            r.capacity,
            r.room_status,
            CASE
                WHEN r.room_status <> 'Available' THEN 0
                WHEN EXISTS (
                    SELECT 1
                    FROM appointments a
                    WHERE a.room_id = r.room_id
                      AND a.appointment_date = ?
                      AND a.status IN ('Pending', 'Confirmed')
                      AND a.start_time < ?
                      AND COALESCE(a.cleaning_until, a.end_time) > ?
                ) THEN 0
                ELSE 1
            END AS is_available
         FROM rooms r
         WHERE r.active = 1
           AND r.room_type = ?
         ORDER BY r.room_id ASC"
    );

    $roomsStmt->execute([
        $date,
        $cleaningEnd->format('H:i:s'),
        $start->format('H:i:s'),
        $service['service_name']
    ]);

    $availableRooms = [];

    foreach ($roomsStmt->fetchAll(PDO::FETCH_ASSOC) as $room) {
        $availableRooms[] = [
            'id' => (int)$room['room_id'],
            'code' => $room['room_code'],
            'capacity' => (int)$room['capacity'],
            'available' =>
                (bool)$room['is_available'] &&
                (int)$room['capacity'] >= $guestCountCheck
        ];
    }

    echo json_encode([
        'success' => true,
        'rooms' => $availableRooms
    ]);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* Payment records are separate from appointment status.
   An appointment remains Pending until an admin verifies the receipt. */
$pdo->exec("CREATE TABLE IF NOT EXISTS appointment_payments (
    payment_id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL UNIQUE,
    payment_method VARCHAR(30) NOT NULL DEFAULT 'GCash',
    amount DECIMAL(10,2) NOT NULL,
    receipt_path VARCHAR(255) DEFAULT NULL,
    payment_status ENUM('Unpaid','Submitted','Verified','Rejected') NOT NULL DEFAULT 'Unpaid',
    admin_note VARCHAR(500) DEFAULT NULL,
    submitted_at DATETIME DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    verified_by INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_appointment_payments_appointment
      FOREIGN KEY (appointment_id) REFERENCES appointments(appointment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$gcashSettings = [];
try {
    $gcashQuery = $pdo->query("SELECT setting_key, setting_value FROM aura_system_settings
        WHERE setting_key IN ('gcash_qr_path','gcash_account_name','gcash_number','gcash_payment_instructions')");
    foreach ($gcashQuery->fetchAll(PDO::FETCH_ASSOC) as $setting) {
        $gcashSettings[$setting['setting_key']] = $setting['setting_value'];
    }
} catch (Throwable $e) {
    $gcashSettings = [];
}
$gcashQrPath = $gcashSettings['gcash_qr_path'] ?? '';

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$isLoggedIn = isset($_SESSION['customer_id']);
$customerId = $isLoggedIn ? (int)$_SESSION['customer_id'] : 0;

if (!$isLoggedIn || $customerId <= 0) {
    header('Location: login.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Customer information
|--------------------------------------------------------------------------
*/
$customerStmt = $pdo->prepare(
    "SELECT id, full_name, email FROM customers WHERE id = ? LIMIT 1"
);
$customerStmt->execute([$customerId]);
$customer = $customerStmt->fetch();

if (!$customer) {
    session_destroy();
    header('Location: login.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Existing database services and rooms
|--------------------------------------------------------------------------
*/
$servicesStmt = $pdo->query(
    "SELECT service_id, service_name, description, base_price,
            duration_minutes, capacity_min, capacity_max
     FROM services
     WHERE active = 1
     ORDER BY service_id ASC"
);
$services = $servicesStmt->fetchAll();

$roomsStmt = $pdo->query(
    "SELECT room_id, room_code, room_type, capacity, room_status
     FROM rooms
     WHERE active = 1
     ORDER BY room_id ASC"
);
$rooms = $roomsStmt->fetchAll();

$serviceImages = [
    'Single Room Massage' => 'assets/images/single-room-massage.jpg',
    'Couples Suite' => 'assets/images/couples-suite.jpg',
    'Barkada / Family Spa Lounge' => 'assets/images/family-spa-lounge.jpg'
];

// Read the active soundscape catalogue maintained by the admin page.
// Keep the table structure in sync so the customer page works even on first run.
$pdo->exec("CREATE TABLE IF NOT EXISTS soundscapes (
    soundscape_id INT AUTO_INCREMENT PRIMARY KEY,
    soundscape_name VARCHAR(120) NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'Ambient',
    description TEXT DEFAULT NULL,
    spotify_playlist_url VARCHAR(500) DEFAULT NULL,
    spotify_playlist_id VARCHAR(64) DEFAULT NULL,
    spotify_enabled TINYINT(1) NOT NULL DEFAULT 0,
    default_volume VARCHAR(20) NOT NULL DEFAULT 'Medium',
    duration_mode VARCHAR(40) NOT NULL DEFAULT 'Continuous (Loop)',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_soundscape_name (soundscape_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$soundscapeColumns = $pdo->query("SHOW COLUMNS FROM soundscapes")->fetchAll(PDO::FETCH_COLUMN);
foreach ([
    'spotify_playlist_url' => "ALTER TABLE soundscapes ADD COLUMN spotify_playlist_url VARCHAR(500) DEFAULT NULL AFTER description",
    'spotify_playlist_id' => "ALTER TABLE soundscapes ADD COLUMN spotify_playlist_id VARCHAR(64) DEFAULT NULL AFTER spotify_playlist_url",
    'spotify_enabled' => "ALTER TABLE soundscapes ADD COLUMN spotify_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER spotify_playlist_id"
] as $column => $migration) {
    if (!in_array($column, $soundscapeColumns, true)) $pdo->exec($migration);
}

// Preserve the six established AURA options, but only show entries enabled by admin.
$activeSoundscapesStmt = $pdo->query("SELECT soundscape_name, category, description,
    spotify_playlist_id, spotify_enabled, default_volume
    FROM soundscapes WHERE active = 1 ORDER BY soundscape_id ASC");
$soundscapeRows = $activeSoundscapesStmt->fetchAll(PDO::FETCH_ASSOC);
if (!$soundscapeRows) {
    $defaultSoundscapes = [
        ['Nature Serenity','Nature','Calming nature sounds with birds and gentle breeze.'],
        ['Ocean Calm','Water','Soothing ocean waves for deep relaxation.'],
        ['Rainy Retreat','Weather','Gentle rainfall ambience to relieve stress.'],
        ['Zen Meditation','Meditation','Peaceful and minimal sounds ideal for mindfulness.'],
        ['Spa Instrumentals','Music','Soft, relaxing instrumentals designed for spa treatments.'],
        ['Silent Sanctuary','Ambient','A quiet environment with no background sound.']
    ];
    $seedSoundscape = $pdo->prepare("INSERT IGNORE INTO soundscapes (soundscape_name, category, description) VALUES (?, ?, ?)");
    foreach ($defaultSoundscapes as $defaultSoundscape) $seedSoundscape->execute($defaultSoundscape);
    $soundscapeRows = $pdo->query("SELECT soundscape_name, category, description,
        spotify_playlist_id, spotify_enabled, default_volume
        FROM soundscapes WHERE active = 1 ORDER BY soundscape_id ASC")->fetchAll(PDO::FETCH_ASSOC);
}
$soundscapes = array_column($soundscapeRows, 'soundscape_name');
if (!$soundscapes) $soundscapes = ['Silent Sanctuary'];
$soundscape = $_POST['soundscape'] ?? 'Silent Sanctuary';

if (!in_array($soundscape, $soundscapes, true)) {
    $soundscape = $soundscapes[0];
}
// Local audio files supplied for the six customer soundscape choices.
// These play directly in the browser and do not depend on Spotify login or embeds.
$localSoundscapeAudio = [
    'Nature Serenity' => 'assets/audio/soundscapes/nature-serenity.mp3',
    'Ocean Calm' => 'assets/audio/soundscapes/ocean-calm.mp3',
    'Rainy Retreat' => 'assets/audio/soundscapes/rainy-retreat.mp3',
    'Zen Meditation' => 'assets/audio/soundscapes/zen-meditation.mp3',
    'Spa Instrumentals' => 'assets/audio/soundscapes/spa-instrumentals.mp3',
    'Silent Sanctuary' => 'assets/audio/soundscapes/silent-sanctuary.mp3'
];

$soundscapePlayback = [];
foreach ($soundscapeRows as $soundscapeRow) {
    $soundName = $soundscapeRow['soundscape_name'];
    $soundscapePlayback[$soundName] = [
        'trackId' => (int)$soundscapeRow['spotify_enabled'] === 1 ? (string)($soundscapeRow['spotify_playlist_id'] ?? '') : '',
        'enabled' => (int)$soundscapeRow['spotify_enabled'] === 1,
        'audioSrc' => $localSoundscapeAudio[$soundName] ?? '',
        'volume' => (string)($soundscapeRow['default_volume'] ?? 'Medium')
    ];
}

$timeOptions = [
    '13:00' => '1:00 PM – 2:00 PM',
    '14:00' => '2:00 PM – 3:00 PM',
    '15:00' => '3:00 PM – 4:00 PM',
    '16:00' => '4:00 PM – 5:00 PM',
    '17:00' => '5:00 PM – 6:00 PM',
    '18:00' => '6:00 PM – 7:00 PM',
    '19:00' => '7:00 PM – 8:00 PM',
    '20:00' => '8:00 PM – 9:00 PM'
];

$errors = [];
$bookingSaved = false;
$receipt = null;

$fullName = $customer['full_name'];
$email = $customer['email'];
$contact = '';
$serviceId = (int)($_POST['service_id'] ?? 2);
$roomId = (int)($_POST['room_id'] ?? 0);
$guestCount = (int)($_POST['guest_count'] ?? 2);
$appointmentDate = $_POST['appointment_date'] ?? '';
$startTime = $_POST['start_time'] ?? '';
$soundscape = $_POST['soundscape'] ?? 'Nature Serenity';
$volume = (int)($_POST['volume_level'] ?? 50);
$notes = trim($_POST['notes'] ?? '');
$termsAccepted = isset($_POST['terms']);

$selectedService = null;
foreach ($services as $item) {
    if ((int)$item['service_id'] === $serviceId) {
        $selectedService = $item;
        break;
    }
}
if (!$selectedService && !empty($services)) {
    $selectedService = $services[0];
    $serviceId = (int)$selectedService['service_id'];
}

function formatTimeRange(string $start, string $end): string {
    return date('g:i A', strtotime($start)) . ' - ' .
           date('g:i A', strtotime($end));
}


/* Upload the GCash proof from the same Review & Confirm page. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_payment_receipt'])) {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $postedToken)) {
        http_response_code(403);
        exit('Invalid request. Please refresh the page and try again.');
    }

    $paymentAppointmentId = filter_input(INPUT_POST, 'appointment_id', FILTER_VALIDATE_INT);
    $paymentCheck = $pdo->prepare(
        "SELECT appointment_id, total_price, status FROM appointments
         WHERE appointment_id = ? AND customer_id = ? LIMIT 1"
    );
    $paymentCheck->execute([(int)$paymentAppointmentId, $customerId]);
    $paymentAppointment = $paymentCheck->fetch(PDO::FETCH_ASSOC);

    if (!$paymentAppointment || !$paymentAppointmentId) {
        http_response_code(404);
        exit('Booking not found.');
    }
    if ($paymentAppointment['status'] !== 'Pending') {
        $_SESSION['payment_page_message'] = 'This appointment is no longer accepting payment receipts.';
        $_SESSION['aura_pending_payment_appointment'] = (int)$paymentAppointmentId;
        header('Location: upload-payment.php?id=' . (int)$paymentAppointmentId);
        exit;
    }

    $file = $_FILES['payment_receipt'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['payment_page_message'] = 'Please choose your GCash receipt image.';
    } elseif ($file['size'] > 5 * 1024 * 1024) {
        $_SESSION['payment_page_message'] = 'Receipt image must be 5 MB or smaller.';
    } else {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime])) {
            $_SESSION['payment_page_message'] = 'Only JPG, PNG, and WEBP receipt images are accepted.';
        } else {
            $uploadDir = __DIR__ . '/uploads/payment_receipts';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                $_SESSION['payment_page_message'] = 'Unable to create the receipt upload folder. Contact the administrator.';
            } else {
                $fileName = 'gcash_' . (int)$paymentAppointmentId . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
                $destination = $uploadDir . '/' . $fileName;
                if (!move_uploaded_file($file['tmp_name'], $destination)) {
                    $_SESSION['payment_page_message'] = 'Receipt upload failed. Please try again.';
                } else {
                    $relativePath = 'uploads/payment_receipts/' . $fileName;
                    $savePayment = $pdo->prepare(
                        "INSERT INTO appointment_payments
                         (appointment_id, payment_method, amount, receipt_path, payment_status, submitted_at)
                         VALUES (?, 'GCash', ?, ?, 'Submitted', NOW())
                         ON DUPLICATE KEY UPDATE
                           amount = VALUES(amount), receipt_path = VALUES(receipt_path),
                           payment_status = 'Submitted', admin_note = NULL,
                           submitted_at = NOW(), verified_at = NULL, verified_by = NULL"
                    );
                    $savePayment->execute([
                        (int)$paymentAppointmentId,
                        (float)$paymentAppointment['total_price'],
                        $relativePath
                    ]);
                    $_SESSION['payment_page_message'] = 'Payment receipt submitted successfully. Please wait for admin verification.';
                }
            }
        }
    }

    $_SESSION['aura_pending_payment_appointment'] = (int)$paymentAppointmentId;
    header('Location: booking.php?payment=1');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_booking'])) {
    $fullName = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $contact = trim($_POST['contact'] ?? '');

    if ($fullName === '') {
        $errors[] = 'Please enter your full name.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }

    if (!preg_match('/^09[0-9]{9}$/', $contact)) {
        $errors[] = 'Incorrect contact number. Please enter exactly 11 digits starting with 09.';
    }

    if (!$selectedService) {
        $errors[] = 'Please select a valid service.';
    }

    if ($selectedService) {
        $minGuests = (int)$selectedService['capacity_min'];
        $maxGuests = (int)$selectedService['capacity_max'];

        if ($guestCount < $minGuests || $guestCount > $maxGuests) {
            $errors[] = 'The selected number of guests is not valid for this service.';
        }
    }

    if ($appointmentDate === '' || $appointmentDate < date('Y-m-d')) {
        $errors[] = 'Please select a valid appointment date.';
    }

    if (!array_key_exists($startTime, $timeOptions)) {
        $errors[] = 'Please select a valid appointment time.';
    }

    if (!in_array($soundscape, $soundscapes, true)) {
        $errors[] = 'Please select a valid soundscape.';
    }

    if (!in_array($volume, [25, 50, 75, 100], true)) {
        $errors[] = 'Please select a valid volume level.';
    }

    if (mb_strlen($notes) > 200) {
        $errors[] = 'Additional requests must not exceed 200 characters.';
    }

    if (!$termsAccepted) {
        $errors[] = 'Please confirm that your booking information is correct.';
    }

    $selectedRoom = null;

    if (!$errors) {
        foreach ($rooms as $roomItem) {
            if ((int)$roomItem['room_id'] === $roomId) {
                $selectedRoom = $roomItem;
                break;
            }
        }

        if (!$selectedRoom) {
            $errors[] = 'Please select a valid room.';
        } elseif ($selectedRoom['room_type'] !== $selectedService['service_name']) {
            $errors[] = 'The selected room does not belong to this service.';
        } elseif ($selectedRoom['room_status'] !== 'Available') {
            $errors[] = 'The selected room is currently unavailable.';
        } elseif ((int)$selectedRoom['capacity'] < $guestCount) {
            $errors[] = 'The selected room does not have enough capacity.';
        }
    }

    if (!$errors) {
        $duration = (int)$selectedService['duration_minutes'];
        $startDateTime = new DateTime($appointmentDate . ' ' . $startTime . ':00');

        $endDateTime = clone $startDateTime;
        $endDateTime->modify('+' . $duration . ' minutes');

        $cleaningDateTime = clone $endDateTime;
        $cleaningDateTime->modify('+30 minutes');

        $startSql = $startDateTime->format('H:i:s');
        $endSql = $endDateTime->format('H:i:s');
        $cleaningSql = $cleaningDateTime->format('H:i:s');

        $manilaNow = new DateTime('now', new DateTimeZone('Asia/Manila'));

if ($startDateTime <= $manilaNow) {
    $errors[] = 'The selected appointment time has already passed. Please choose another schedule.';
}

        $basePrice = (float)$selectedService['base_price'];
        $totalPrice = $basePrice;

        if (
            $selectedService['service_name'] === 'Barkada / Family Spa Lounge'
            && $guestCount > 4
        ) {
            $totalPrice += ($guestCount - 4) * 750;
        }

        if (!$errors) {
            try {
                $pdo->beginTransaction();

                /*
                 * Lock the room row while checking and inserting so two
                 * simultaneous requests cannot both reserve the same room.
                 */
                $lockRoom = $pdo->prepare(
                    "SELECT room_id FROM rooms WHERE room_id = ? FOR UPDATE"
                );
                $lockRoom->execute([$roomId]);
                if (!$lockRoom->fetchColumn()) {
                    throw new RuntimeException('The selected room no longer exists. Please choose another room.');
                }

                /*
                 * Check room schedule overlap.
                 * A 30-minute cleaning period is included.
                 */
                $availabilityStmt = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM appointments
                     WHERE room_id = ?
                       AND appointment_date = ?
                       AND status IN ('Pending', 'Confirmed')
                       AND start_time < ?
                       AND COALESCE(cleaning_until, end_time) > ?"
                );

                $availabilityStmt->execute([
                    $roomId,
                    $appointmentDate,
                    $cleaningSql,
                    $startSql
                ]);

                if ((int)$availabilityStmt->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'This room is already booked for the selected time. Please choose another room or time.'
                    );
                }

                /*
                 * Save appointment using the actual database columns.
                 */
                $insertAppointment = $pdo->prepare(
                    "INSERT INTO appointments
                    (
                        customer_id,
                        service_id,
                        room_id,
                        appointment_date,
                        start_time,
                        end_time,
                        cleaning_until,
                        guest_count,
                        total_price,
                        status
                    )
                    VALUES
                    (
                        :customer_id,
                        :service_id,
                        :room_id,
                        :appointment_date,
                        :start_time,
                        :end_time,
                        :cleaning_until,
                        :guest_count,
                        :total_price,
                        'Pending'
                    )"
                );

                $insertAppointment->execute([
                    ':customer_id' => $customerId,
                    ':service_id' => $serviceId,
                    ':room_id' => $roomId,
                    ':appointment_date' => $appointmentDate,
                    ':start_time' => $startSql,
                    ':end_time' => $endSql,
                    ':cleaning_until' => $cleaningSql,
                    ':guest_count' => $guestCount,
                    ':total_price' => $totalPrice
                ]);

                $appointmentId = (int)$pdo->lastInsertId();

                /*
                 * Save soundscape preference.
                 * volume_level is an integer in your database.
                 */
                $insertPreference = $pdo->prepare(
                    "INSERT INTO soundscape_preferences
                    (
                        appointment_id,
                        soundscape_type,
                        volume_level,
                        notes
                    )
                    VALUES (?, ?, ?, ?)"
                );

                $insertPreference->execute([
                    $appointmentId,
                    $soundscape,
                    $volume,
                    $notes !== '' ? $notes : null
                ]);

                $pdo->commit();

                // Move the customer directly to the dedicated GCash payment page.
                $_SESSION['aura_pending_payment_appointment'] = $appointmentId;
                header('Location: upload-payment.php?id=' . (int)$appointmentId);
                exit;

                /* Legacy receipt rendering below is retained for backward compatibility. */
                $receipt = [
                    'appointment_id' => $appointmentId,
                    'customer_name' => $fullName,
                    'email' => $email,
                    'contact' => $contact,
                    'service' => $selectedService['service_name'],
                    'room' => $selectedRoom['room_code'],
                    'guests' => $guestCount,
                    'date' => $appointmentDate,
                    'start' => $startSql,
                    'end' => $endSql,
                    'soundscape' => $soundscape,
                    'volume' => $volume,
                    'notes' => $notes,
                    'total' => $totalPrice,
                    'status' => 'Pending'
                ];

            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $errors[] = $ex instanceof RuntimeException
                    ? $ex->getMessage()
                    : 'Your booking could not be saved. Please check your database settings and try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Values used by the page and JavaScript
|--------------------------------------------------------------------------
*/
$selectedService = null;
foreach ($services as $item) {
    if ((int)$item['service_id'] === $serviceId) {
        $selectedService = $item;
        break;
    }
}

if (!$selectedService && !empty($services)) {
    $selectedService = $services[0];
    $serviceId = (int)$selectedService['service_id'];
}

$serviceData = [];
foreach ($services as $item) {
    $serviceName = $item['service_name'];
    $serviceData[(string)$item['service_id']] = [
        'name' => $serviceName,
        'price' => (float)$item['base_price'],
        'duration' => (int)$item['duration_minutes'],
        'min' => (int)$item['capacity_min'],
        'max' => (int)$item['capacity_max'],
        'image' => $serviceImages[$serviceName] ?? 'assets/images/spa-ambience.jpg'
    ];
}

$roomData = [];
foreach ($rooms as $roomItem) {
    $roomData[] = [
        'id' => (int)$roomItem['room_id'],
        'code' => $roomItem['room_code'],
        'type' => $roomItem['room_type'],
        'capacity' => (int)$roomItem['capacity'],
        'status' => $roomItem['room_status']
    ];
}

/* Restore the just-created booking after the same-page payment form submits. */
$activePaymentAppointmentId = (int)($_SESSION['aura_pending_payment_appointment'] ?? 0);
$paymentRecord = null;
$paymentPageMessage = $_SESSION['payment_page_message'] ?? '';
unset($_SESSION['payment_page_message']);

if (!$bookingSaved && $activePaymentAppointmentId > 0 && isset($_GET['payment'])) {
    $savedBookingStmt = $pdo->prepare(
        "SELECT a.appointment_id, a.total_price, a.appointment_date, a.start_time, a.end_time,
                a.guest_count, a.status, c.full_name, c.email, cp.contact_number,
                s.service_name, r.room_code, sp.soundscape_type, sp.volume_level, sp.notes
         FROM appointments a
         JOIN customers c ON c.id = a.customer_id
         LEFT JOIN customer_profiles cp ON cp.customer_id = c.id
         JOIN services s ON s.service_id = a.service_id
         JOIN rooms r ON r.room_id = a.room_id
         LEFT JOIN soundscape_preferences sp ON sp.appointment_id = a.appointment_id
         WHERE a.appointment_id = ? AND a.customer_id = ? LIMIT 1"
    );
    $savedBookingStmt->execute([$activePaymentAppointmentId, $customerId]);
    $savedBooking = $savedBookingStmt->fetch(PDO::FETCH_ASSOC);
    if ($savedBooking) {
        $bookingSaved = true;
        $receipt = [
            'appointment_id' => $savedBooking['appointment_id'],
            'customer_name' => $savedBooking['full_name'],
            'email' => $savedBooking['email'],
            'contact' => $savedBooking['contact_number'] ?? '',
            'service' => $savedBooking['service_name'],
            'room' => $savedBooking['room_code'],
            'guests' => $savedBooking['guest_count'],
            'date' => $savedBooking['appointment_date'],
            'start' => $savedBooking['start_time'],
            'end' => $savedBooking['end_time'],
            'soundscape' => $savedBooking['soundscape_type'] ?? 'None',
            'volume' => $savedBooking['volume_level'] ?? 50,
            'notes' => $savedBooking['notes'] ?? '',
            'total' => $savedBooking['total_price'],
            'status' => $savedBooking['status']
        ];
    } else {
        unset($_SESSION['aura_pending_payment_appointment']);
    }
}
if ($bookingSaved && $receipt) {
    $paymentStmt = $pdo->prepare("SELECT * FROM appointment_payments WHERE appointment_id = ? LIMIT 1");
    $paymentStmt->execute([(int)$receipt['appointment_id']]);
    $paymentRecord = $paymentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book an Appointment | AURA Wellness &amp; Spa</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="assets/css/booking.css">

<style>
.aura-payment-panel{max-width:900px;margin:28px auto;padding:30px;background:#eef1dc;border:1px solid #dce3c5;border-radius:24px;color:#073f32}
.aura-payment-panel h2{font-family:Georgia,serif;font-size:30px;margin:0 0 14px}
.aura-gcash-qr{display:block;max-width:220px;max-height:320px;object-fit:contain;background:#fff;padding:10px;border:1px solid #ddd;border-radius:14px;margin:14px 0}
.aura-receipt-upload{display:grid;gap:12px;margin-top:20px}
.aura-receipt-upload label{font-weight:700}
.aura-receipt-upload input[type=file]{background:#fff;padding:12px;border:1px solid #cbd3c2;border-radius:10px}
.aura-receipt-upload button{border:0;border-radius:999px;padding:16px 24px;background:#00523e;color:#fff;font-weight:700;font-size:16px;cursor:pointer}
.aura-payment-alert{padding:13px 16px;margin:14px 0;background:#fff3d7;border:1px solid #ead39a;border-radius:12px;color:#684d12}
.aura-payment-alert.success{background:#e7f4df;border-color:#c8dfb8;color:#205b2d}
.aura-payment-alert.error{background:#fde8e5;border-color:#efc3bc;color:#8a2b20}
.aura-payment-note{font-weight:700;margin-top:20px}
@media(max-width:700px){.aura-payment-panel{padding:20px;margin:20px 0}.aura-payment-panel h2{font-size:24px}}
</style>

</head>
<body>

<header class="site-header">
    <a class="brand" href="home.php">
        <span class="brand-mark">♧</span>
        <span class="brand-name">
            AURA
            <small>— WELLNESS &amp; SPA —</small>
        </span>
    </a>

    <button class="mobile-menu" id="mobileMenu" type="button" aria-label="Toggle navigation">☰</button>

    <nav class="main-nav" id="mainNav">
        <a href="home.php">Home</a>
        <a href="about.php">About Us</a>
        <a href="services.php">Services</a>
        <a href="gallery.php">Gallery</a>
    </nav>

    <div class="header-actions">
        <a class="login-link" href="dashboard/index.php">◉ <?= e($customer['full_name']) ?></a>
        <a class="book-button" href="booking.php">▦ Book Appointment</a>
    </div>
</header>

<section class="booking-hero">
    <div class="hero-copy">
        <h1>Book an Appointment</h1>
        <div class="hero-flourish"></div>
        <p>Schedule your relaxing spa experience at AURA Wellness &amp; Spa.</p>
    </div>
</section>

<main class="page-shell">

    <?php if ($errors): ?>
        <div class="alert alert-error">
            <?php foreach ($errors as $error): ?>
                <p><?= e($error) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($bookingSaved && $receipt): ?>

        <section class="receipt-card" id="printReceipt">
            <div class="receipt-top">
                <div class="receipt-logo">♧ AURA</div>
                <p>WELLNESS &amp; SPA</p>
                <h1>Booking Receipt</h1>
                <p class="receipt-subtitle">Thank you for choosing AURA Wellness &amp; Spa.</p>
            </div>

            <div class="receipt-status">
                <span>Booking Status</span>
                <strong><?= e($receipt['status']) ?></strong>
            </div>

            <div class="receipt-number">
                <span>Appointment Reference</span>
                <strong>#AURA-<?= str_pad((string)$receipt['appointment_id'], 6, '0', STR_PAD_LEFT) ?></strong>
            </div>

            <div class="receipt-section">
                <h2>Customer Information</h2>
                <div><span>Full Name</span><strong><?= e($receipt['customer_name']) ?></strong></div>
                <div><span>Email Address</span><strong><?= e($receipt['email']) ?></strong></div>
                <div><span>Contact Number</span><strong><?= e($receipt['contact']) ?></strong></div>
            </div>

            <div class="receipt-section">
                <h2>Booking Details</h2>
                <div><span>Service</span><strong><?= e($receipt['service']) ?></strong></div>
                <div><span>Number of Guests</span><strong><?= (int)$receipt['guests'] ?></strong></div>
                <div><span>Room</span><strong><?= e($receipt['room']) ?></strong></div>
                <div><span>Date</span><strong><?= date('F j, Y', strtotime($receipt['date'])) ?></strong></div>
                <div><span>Time</span><strong><?= e(formatTimeRange($receipt['start'], $receipt['end'])) ?></strong></div>
            </div>

            <div class="receipt-section">
                <h2>Preferences</h2>
                <div><span>Spa Soundscape</span><strong><?= e($receipt['soundscape']) ?></strong></div>
                <div><span>Volume</span><strong><?= (int)$receipt['volume'] ?>%</strong></div>
                <div><span>Additional Requests</span><strong><?= e($receipt['notes'] ?: 'None') ?></strong></div>
            </div>

            <div class="receipt-total">
                <span>Total Price</span>
                <strong>₱<?= number_format((float)$receipt['total'], 2) ?></strong>
            </div>

            <div class="receipt-reminder">
                <h3>Important Reminder</h3>
                <ul>
                    <li>Please arrive at least 10–15 minutes before your scheduled time.</li>
                    <li>A 30-minute cleaning and preparation period is allotted between bookings.</li>
                   <li>Cancellations or rescheduling must be done at least 6 hours before the appointment. <br>
                   Late cancellations will forfeit any downpayment made.</li>
                    <li>Your booking is currently pending confirmation.</li>
                </ul>
            </div>

            <div class="receipt-footer">
                123 Wellness Ave., Batangas City, Philippines<br>
                (02) 8123-4567 · inquiry@aurawellnessspa.com
            </div>
        </section>


        <section class="aura-payment-panel no-print" id="gcashPayment">
            <h2>₱ GCash Payment</h2>
            <?php if ($paymentPageMessage !== ''): ?>
                <div class="aura-payment-alert"><?= e($paymentPageMessage) ?></div>
            <?php endif; ?>

            <?php if ($paymentRecord && $paymentRecord['payment_status'] === 'Submitted'): ?>
                <div class="aura-payment-alert">Your receipt has been submitted. Please wait while the admin verifies your payment. Your appointment is still pending.</div>
                <?php if (!empty($paymentRecord['receipt_path'])): ?>
                    <p><a href="<?= e($paymentRecord['receipt_path']) ?>" target="_blank" rel="noopener">View uploaded receipt</a></p>
                <?php endif; ?>
            <?php elseif ($paymentRecord && $paymentRecord['payment_status'] === 'Verified'): ?>
                <div class="aura-payment-alert success">Payment verified! Your appointment status will be updated by the administrator.</div>
            <?php elseif ($paymentRecord && $paymentRecord['payment_status'] === 'Rejected'): ?>
                <div class="aura-payment-alert error">Your receipt was rejected. Please review the admin note and upload a valid receipt again.</div>
                <?php if (!empty($paymentRecord['admin_note'])): ?><p><strong>Admin note:</strong> <?= e($paymentRecord['admin_note']) ?></p><?php endif; ?>
            <?php endif; ?>

            <?php if ($gcashQrPath !== '' && is_file(__DIR__ . '/' . $gcashQrPath)): ?>
                <p>Scan the official AURA GCash QR code and pay <strong>₱<?= number_format((float)$receipt['total'], 2) ?></strong>.</p>
                <img class="aura-gcash-qr" src="<?= e($gcashQrPath) ?>" alt="Official AURA GCash QR code">
                <?php if (!empty($gcashSettings['gcash_account_name'])): ?><p><strong>Account Name:</strong> <?= e($gcashSettings['gcash_account_name']) ?></p><?php endif; ?>
                <?php if (!empty($gcashSettings['gcash_number'])): ?><p><strong>GCash Number:</strong> <?= e($gcashSettings['gcash_number']) ?></p><?php endif; ?>
                <p><?= e($gcashSettings['gcash_payment_instructions'] ?? 'Scan the QR code using GCash, complete the payment, then upload a screenshot of your successful transaction.') ?></p>

                <?php if (!$paymentRecord || in_array($paymentRecord['payment_status'], ['Unpaid', 'Rejected'], true)): ?>
                    <form method="POST" action="booking.php" enctype="multipart/form-data" class="aura-receipt-upload">
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="appointment_id" value="<?= (int)$receipt['appointment_id'] ?>">
                        <label for="payment_receipt">Upload GCash transaction receipt (JPG, PNG, WEBP; max 5 MB)</label>
                        <input id="payment_receipt" type="file" name="payment_receipt" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
                        <button type="submit" name="submit_payment_receipt" value="1">Submit Payment Receipt</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <div class="aura-payment-alert error">The official GCash QR code is not configured yet. Please contact AURA before making a payment.</div>
            <?php endif; ?>
            <p class="aura-payment-note">Your booking is not confirmed until the administrator verifies your payment.</p>
        </section>
        <div class="receipt-actions no-print">
            <button type="button" class="next-button" onclick="window.print()">Print / Save as PDF</button>
            <a class="back-button" href="my_bookings.php">View My Bookings</a>
            <a class="back-button" href="home.php">Back to Home</a>
        </div>

    <?php else: ?>

    <div class="steps" id="stepNavigation">
        <div class="step active" data-step-indicator="1"><span>1</span><b>Customer Information</b></div>
        <i></i>
        <div class="step" data-step-indicator="2"><span>2</span><b>Booking Details</b></div>
        <i></i>
        <div class="step" data-step-indicator="3"><span>3</span><b>Preferences</b></div>
        <i></i>
        <div class="step" data-step-indicator="4"><span>4</span><b>Review &amp; Confirm</b></div>
    </div>

    <form class="booking-form" method="POST" action="booking.php" id="bookingForm">
        <input type="hidden" name="service_id" id="serviceIdHidden" value="<?= (int)$serviceId ?>">

        <section class="booking-panel form-step active" data-step="1">
            <div class="panel-heading">
                <span class="heading-icon">♙</span>
                <div>
                    <h2>Customer Information</h2>
                    <p>Please provide your contact information and appointment schedule.</p>
                </div>
            </div>

            <div class="field-grid">
                <label>Full Name <em>*</em>
                    <input type="text" name="full_name" id="fullName" value="<?= e($fullName) ?>" required>
                </label>

                <label>Email Address <em>*</em>
                    <input type="email" name="email" id="email" value="<?= e($email) ?>" required>
                </label>

                <label>Contact Number <em>*</em>
                    <input type="tel" name="contact" id="contactNumber" placeholder="09XX XXX XXXX" value="<?= e($_POST['contact'] ?? '') ?>" maxlength="11" minlength="11" pattern="09[0-9]{9}" inputmode="numeric" autocomplete="tel" required>
                </label>

                <label>Appointment Date <em>*</em>
                    <input type="date" name="appointment_date" id="appointmentDate" min="<?= date('Y-m-d') ?>" value="<?= e($appointmentDate) ?>" required>
                </label>

                <label>Appointment Time <em>*</em>
                    <select name="start_time" id="startTime" required>
                        <option value="">Select a time</option>
                        <?php foreach ($timeOptions as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $startTime === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <div class="panel-actions">
                <a class="back-button" href="home.php">← Back</a>
                <button type="button" class="next-button" data-next>Next: Booking Details →</button>
            </div>
        </section>

        <section class="booking-panel form-step" data-step="2">
            <div class="panel-heading">
                <span class="heading-icon">♨</span>
                <div>
                    <h2>Booking Details</h2>
                    <p>Choose your desired service, number of guests, and room.</p>
                </div>
            </div>

            <label class="field-label">Select a Service <em>*</em></label>

            <div class="service-grid">
                <?php foreach ($services as $item):
                    $sid = (int)$item['service_id'];
                    $image = $serviceImages[$item['service_name']] ?? 'assets/images/spa-ambience.jpg';
                ?>
                    <label class="service-card <?= $sid === $serviceId ? 'selected' : '' ?>">
                        <input type="radio" name="service_choice" value="<?= $sid ?>" <?= $sid === $serviceId ? 'checked' : '' ?>>
                        <span class="radio-dot"></span>
                        <img src="<?= e($image) ?>" alt="<?= e($item['service_name']) ?>">
                        <strong><?= e($item['service_name']) ?></strong>
                        <div class="service-price">₱<?= number_format((float)$item['base_price']) ?> <small>/ session</small></div>

                        <?php if ($item['service_name'] === 'Barkada / Family Spa Lounge'): ?>
                            <small class="extra-price">+₱750 per additional guest<br>(Maximum of 6 guests)</small>
                        <?php endif; ?>

                        <ul class="service-facts">
                            <li>♙ &nbsp;Capacity: <?= (int)$item['capacity_min'] === (int)$item['capacity_max'] ? (int)$item['capacity_max'] . ' persons' : (int)$item['capacity_min'] . '–' . (int)$item['capacity_max'] . ' guests' ?></li>
                            <li>◷ &nbsp;Duration: <?= $item['duration_minutes'] == 90 ? '1.5 hours' : ((int)$item['duration_minutes'] / 60) . ' hour' ?></li>
                            <li>▤ &nbsp;Rooms:
                                <?php
                                $serviceRoomCodes = array_column(
                                    array_filter($rooms, fn($r) => $r['room_type'] === $item['service_name']),
                                    'room_code'
                                );
                                echo e(implode(', ', $serviceRoomCodes));
                                ?>
                            </li>
                        </ul>
                    </label>
                <?php endforeach; ?>
            </div>

            <div class="booking-controls">
                <div class="control-group">
                    <label for="guestCount">Number of Guests <em>*</em></label>
                    <div class="select-wrap">
                        <span>♧</span>
                        <select name="guest_count" id="guestCount" required>
                            <?php for ($i = 1; $i <= 6; $i++): ?>
                                <option value="<?= $i ?>" <?= $guestCount === $i ? 'selected' : '' ?>><?= $i ?> <?= $i === 1 ? 'Guest' : 'Guests' ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>

                <div class="control-group room-group">
                    <label for="roomId">Preferred Room <em>*</em></label>
                    <div class="select-wrap">
                        <span>▤</span>
                        <select name="room_id" id="roomId" required>
                            <option value="">Select a room</option>
                            <?php foreach ($rooms as $roomItem): ?>
                                <option
                                    value="<?= (int)$roomItem['room_id'] ?>"
                                    data-room-type="<?= e($roomItem['room_type']) ?>"
                                    data-capacity="<?= (int)$roomItem['capacity'] ?>"
                                    data-status="<?= e($roomItem['room_status']) ?>"
                                    <?= (int)$roomItem['room_id'] === $roomId ? 'selected' : '' ?>
                                >
                                    <?= e($roomItem['room_code']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="availability" id="availabilityLabel">✓ Available</div>
            </div>

            <div class="panel-actions">
                <button type="button" class="back-button" data-back>← Back</button>
                <button type="button" class="next-button" data-next>Next: Preferences →</button>
            </div>
        </section>

        <section class="booking-panel form-step" data-step="3">
            <div class="panel-heading">
                <span class="heading-icon">♬</span>
                <div>
                    <h2>Preferences</h2>
                    <p>Personalize your spa experience to make it more relaxing and enjoyable.</p>
                </div>
            </div>

            <div class="sub-heading">
                <h3>Choose Your Spa Soundscape</h3>
                <p>Select a relaxing background sound that will play during your session.</p>
            </div>

            <div class="soundscape-grid">
                <?php
                $soundImages = [
                    'Nature Serenity' => 'assets/images/nature-serenity.jpg',
                    'Ocean Calm' => 'assets/images/ocean-calm.jpg',
                    'Rainy Retreat' => 'assets/images/rainy-retreat.jpg',
                    'Zen Meditation' => 'assets/images/zen-meditation.jpg',
                    'Spa Instrumentals' => 'assets/images/spa-instrumentals.jpg',
                    'Silent Sanctuary' => 'assets/images/silent-sanctuary.jpg'
                ];
                foreach ($soundscapes as $index => $sound):
                    $soundImage = $soundImages[$sound] ?? 'assets/images/spa-ambience.jpg';
                    $soundTrackId = $soundscapePlayback[$sound]['trackId'] ?? '';
                    $soundEnabled = !empty($soundscapePlayback[$sound]['enabled']);
                    $soundAudioSrc = $soundscapePlayback[$sound]['audioSrc'] ?? '';
                ?>
                    <label class="sound-card <?= $sound === $soundscape ? 'selected' : '' ?>" data-soundscape-name="<?= e($sound) ?>" data-audio-src="<?= e($soundAudioSrc) ?>" data-spotify-track="<?= e($soundTrackId) ?>" data-spotify-enabled="<?= $soundEnabled ? '1' : '0' ?>">
                        <input type="radio" name="soundscape" value="<?= e($sound) ?>" <?= $sound === $soundscape ? 'checked' : '' ?> required>
                        <img src="<?= e($soundImage) ?>" alt="<?= e($sound) ?>">
                        <span class="sound-check">✓</span>
                        <strong><?= e($sound) ?></strong>
                    </label>
                <?php endforeach; ?>
            </div>

            <div class="aura-soundscape-preview" id="soundscapePreview" aria-live="polite">
                <div class="aura-preview-copy">
                    <strong id="soundscapePreviewTitle">Soundscape Preview</strong>
                    <span id="soundscapePreviewMessage">Choose a soundscape, then press Play Preview to listen.</span>
                </div>
                <button type="button" class="aura-preview-button" id="soundscapePreviewButton">▶ Play Preview</button>
                <audio
                    id="soundscapeAudio"
                    controls
                    preload="metadata"
                    class="soundscape-audio"
                    style="width: 100%;">
                    Your browser does not support audio playback.
                </audio>
            </div>
            <style>
                .aura-soundscape-preview{margin:16px 0 22px;padding:16px 18px;border:1px solid #dce5cf;border-radius:16px;background:#f2f6e5;display:flex;align-items:center;gap:14px;flex-wrap:wrap}
                .aura-preview-copy{display:flex;flex:1;min-width:200px;flex-direction:column;gap:4px;color:#06452e}
                .aura-preview-copy span{font-size:13px;color:#53665a}
                .aura-preview-button{border:0;border-radius:24px;background:#004b31;color:#fff;padding:11px 19px;font-weight:700;cursor:pointer;white-space:nowrap}
                .aura-preview-button:disabled{opacity:.5;cursor:not-allowed}
                .aura-soundscape-audio{width:100%;height:40px;min-width:240px;accent-color:#006044}
                @media(max-width:600px){.aura-preview-button{width:100%}.aura-soundscape-audio{min-width:0}}
            </style>

            <div class="volume-control">
                <label for="volumeLevel">Volume Level</label>
                <select name="volume_level" id="volumeLevel">
                    <option value="25" <?= $volume === 25 ? 'selected' : '' ?>>Low</option>
                    <option value="50" <?= $volume === 50 ? 'selected' : '' ?>>Medium</option>
                    <option value="75" <?= $volume === 75 ? 'selected' : '' ?>>High</option>
                    <option value="100" <?= $volume === 100 ? 'selected' : '' ?>>Maximum</option>
                </select>
            </div>

            <div class="sub-heading additional-heading">
                <h3>Additional Requests <small>(Optional)</small></h3>
                <p>Let us know if you have any special requests, preferences, or notes.</p>
            </div>

            <textarea name="notes" id="notes" maxlength="200" rows="3" placeholder="Enter your request here..."><?= e($notes) ?></textarea>
            <div class="character-count"><span id="noteCount"><?= mb_strlen($notes) ?></span> / 200</div>

            <div class="panel-actions">
                <button type="button" class="back-button" data-back>← Back</button>
                <button type="button" class="next-button" data-next>Next: Review &amp; Confirm →</button>
            </div>
        </section>

        <section class="booking-panel form-step" data-step="4">
            <div class="panel-heading">
                <span class="heading-icon">▣</span>
                <div>
                    <h2>Review &amp; Confirm</h2>
                    <p>Please review your appointment details before confirming your booking.</p>
                </div>
            </div>

            <div class="review-card">
                <div class="review-card-heading">
                    <span>♙</span><h3>Customer Information</h3>
                    <button type="button" class="edit-button" data-edit-step="1">✎ Edit</button>
                </div>
                <div class="review-columns">
                    <div>
                        <p><b>Full Name:</b> <span id="reviewName"></span></p>
                        <p><b>Email Address:</b> <span id="reviewEmail"></span></p>
                    </div>
                    <div>
                        <p><b>Contact Number:</b> <span id="reviewContact"></span></p>
                    </div>
                </div>
            </div>

            <div class="review-card">
                <div class="review-card-heading">
                    <span>▦</span><h3>Booking Details</h3>
                    <button type="button" class="edit-button" data-edit-step="2">✎ Edit</button>
                </div>
                <div class="review-columns">
                    <div>
                        <p><b>Service:</b> <span id="reviewService"></span></p>
                        <p><b>Number of Guests:</b> <span id="reviewGuests"></span></p>
                    </div>
                    <div>
                        <p><b>Room:</b> <span id="reviewRoom"></span></p>
                        <p><b>Date:</b> <span id="reviewDate"></span></p>
                        <p><b>Time:</b> <span id="reviewTime"></span></p>
                    </div>
                </div>
            </div>

            <div class="review-card">
                <div class="review-card-heading">
                    <span>♬</span><h3>Preferences</h3>
                    <button type="button" class="edit-button" data-edit-step="3">✎ Edit</button>
                </div>
                <div class="review-columns">
                    <div>
                        <p><b>Spa Soundscape:</b> <span id="reviewSoundscape"></span></p>
                    </div>
                    <div>
                        <p><b>Volume:</b> <span id="reviewVolume"></span></p>
                        <p><b>Additional Requests:</b> <span id="reviewNotes"></span></p>
                    </div>
                </div>
            </div>

            <label class="terms">
                <input type="checkbox" name="terms" id="terms" required>
                I confirm that the information above is accurate and agree to the AURA Wellness &amp; Spa Booking Terms and Privacy Policy.
            </label>

            <div class="panel-actions">
                <button type="button" class="back-button" data-back>← Back</button>
                <button type="submit" class="confirm-button" name="submit_booking" value="1">✓ &nbsp;Confirm Booking</button>
            </div>
        </section>

        <aside class="summary-panel">
            <div class="summary-heading"><span>▦</span><h2>Booking Summary</h2></div>
            <p class="summary-intro">Review your booking details and preferences.</p>

            <div class="summary-service">
                <img id="summaryImage" src="<?= e($serviceImages[$selectedService['service_name']] ?? 'assets/images/spa-ambience.jpg') ?>" alt="Selected service">
                <div>
                    <strong id="summaryService"><?= e($selectedService['service_name']) ?></strong>
                    <small>A relaxing spa experience</small>
                </div>
            </div>

            <div class="summary-row"><span>♧</span><label>Number of Guests</label><strong id="summaryGuests"><?= $guestCount ?></strong></div>
            <div class="summary-row"><span>▤</span><label>Room</label><strong id="summaryRoom">Not selected</strong></div>
            <div class="summary-row"><span>▦</span><label>Date</label><strong id="summaryDate">Not selected</strong></div>
            <div class="summary-row"><span>◷</span><label>Time</label><strong id="summaryTime">Not selected</strong></div>
            <div class="summary-row"><span>♫</span><label>Spa Soundscape</label><strong id="summarySoundscape"><?= e($soundscape) ?></strong></div>
            <div class="summary-row"><span>◖</span><label>Volume</label><strong id="summaryVolume">Medium</strong></div>

            <div class="summary-total">
                <span>Total Price</span>
                <strong id="summaryPrice">₱<?= number_format((float)$selectedService['base_price']) ?></strong>
            </div>

            <div class="summary-reminder">
                <h3>ⓘ Important Reminder</h3>
                <ul>
                    <li>Please arrive at least 10–15 minutes before your scheduled time.</li>
                    <li>A 30-minute cleaning and preparation period is allotted between bookings.</li>
                    <li>Cancellations or rescheduling must be done at least 6 hours before the appointment. <br>
                    Late cancellations will forfeit any downpayment made.</li>
                </ul>
            </div>
        </aside>
    </form>

    <?php endif; ?>
</main>

<footer class="site-footer">
    <div class="footer-brand"><span>❀</span><strong>AURA<small>— WELLNESS &amp; SPA —</small></strong></div>
    <div class="footer-item">⌖ <span>123 Wellness Ave.,<br>Quezon City, Philippines</span></div>
    <div class="footer-item">☎ <span>(02) 8123-4567</span></div>
    <div class="footer-item">✉ <span>inquiry@aurawellnessspa.com</span></div>
    <div class="socials">● ◎ ♪</div>
</footer>

<script>
window.AURA_SERVICES = <?= json_encode($serviceData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
window.AURA_ROOMS = <?= json_encode($roomData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
window.AURA_SOUNDSCAPES = <?= json_encode($soundscapePlayback, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
window.AURA_INITIAL = <?= json_encode([
    'serviceId' => $serviceId,
    'roomId' => $roomId,
    'guests' => $guestCount,
    'date' => $appointmentDate,
    'time' => $startTime
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
</script>
<script src="assets/js/booking.js"></script>
</body>
</html>