<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/config/database.php';

/*
 * AURA Wellness & Spa — Rooms & Services
 * Save as: admin-rooms.php
 *
 * Expects config/database.php to create a PDO connection named $pdo.
 * Uses the existing rooms and services tables.
 */

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not found. Check config/database.php.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Match the existing AURA admin authentication session used by admin-dashboard.php.
if (empty($_SESSION['admin_id']) || strtolower((string)($_SESSION['admin_role'] ?? '')) !== 'admin') {
    header('Location: admin-login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectTo(string $query = ''): void {
    header('Location: admin-rooms.php' . $query);
    exit;
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf_token'], $token)) {
        throw new RuntimeException('Your session token is invalid. Refresh the page and try again.');
    }
}

function logRoomActivity(PDO $pdo, string $action, string $type, int $id): void {
    // Activity logging is optional; do not block the main operation if the
    // installation does not contain the optional admin_activity_logs table.
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_activity_logs (admin_user_id, action, record_type, record_id)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([(int)$_SESSION['admin_id'], $action, $type, $id]);
    } catch (PDOException $exception) {
        error_log('AURA activity log: ' . $exception->getMessage());
    }
}

$notice = $_SESSION['room_notice'] ?? '';
unset($_SESSION['room_notice']);
$error = '';

$tab = ($_GET['tab'] ?? 'rooms') === 'services' ? 'services' : 'rooms';
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) {
    $statusFilter = 'all';
}
$sort = (string)($_GET['sort'] ?? 'default');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 7;
$selectedRoomId = max(0, (int)($_GET['room'] ?? 0));
$selectedServiceId = max(0, (int)($_GET['service'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verifyCsrf();
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save_room') {
            $id = (int)($_POST['room_id'] ?? 0);
            $code = strtoupper(trim((string)($_POST['room_code'] ?? '')));
            $type = trim((string)($_POST['room_type'] ?? ''));
            $capacity = (int)($_POST['capacity'] ?? 0);
            $status = (string)($_POST['room_status'] ?? 'Available');

            if ($code === '' || $type === '' || $capacity < 1) {
                throw new RuntimeException('Complete all required room fields.');
            }
            if (!in_array($status, ['Available', 'Reserved', 'Occupied', 'Cleaning'], true)) {
                throw new RuntimeException('Select a valid room status.');
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE rooms SET room_code = ?, room_type = ?, capacity = ?, room_status = ?
                     WHERE room_id = ?'
                );
                $stmt->execute([$code, $type, $capacity, $status, $id]);
                logRoomActivity($pdo, 'Updated room ' . $code, 'room', $id);
                $_SESSION['room_notice'] = 'Room updated successfully.';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO rooms (room_code, room_type, capacity, room_status, active)
                     VALUES (?, ?, ?, ?, 1)'
                );
                $stmt->execute([$code, $type, $capacity, $status]);
                $newId = (int)$pdo->lastInsertId();
                logRoomActivity($pdo, 'Added room ' . $code, 'room', $newId);
                $_SESSION['room_notice'] = 'Room added successfully.';
            }
            redirectTo('?tab=rooms');
        }

        if ($action === 'save_service') {
            $id = (int)($_POST['service_id'] ?? 0);
            $name = trim((string)($_POST['service_name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $price = (float)($_POST['base_price'] ?? 0);
            $duration = (int)($_POST['duration_minutes'] ?? 0);
            $min = (int)($_POST['capacity_min'] ?? 1);
            $max = (int)($_POST['capacity_max'] ?? 1);

            if ($name === '' || $price < 0 || $duration < 1 || $min < 1 || $max < $min) {
                throw new RuntimeException('Enter valid service information.');
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE services
                     SET service_name = ?, description = ?, base_price = ?,
                         duration_minutes = ?, capacity_min = ?, capacity_max = ?
                     WHERE service_id = ?'
                );
                $stmt->execute([$name, $description, $price, $duration, $min, $max, $id]);
                logRoomActivity($pdo, 'Updated service ' . $name, 'service', $id);
                $_SESSION['room_notice'] = 'Service updated successfully.';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO services
                     (service_name, description, base_price, duration_minutes, capacity_min, capacity_max, active)
                     VALUES (?, ?, ?, ?, ?, ?, 1)'
                );
                $stmt->execute([$name, $description, $price, $duration, $min, $max]);
                $newId = (int)$pdo->lastInsertId();
                logRoomActivity($pdo, 'Added service ' . $name, 'service', $newId);
                $_SESSION['room_notice'] = 'Service added successfully.';
            }
            redirectTo('?tab=services');
        }

        if ($action === 'toggle_room') {
            $id = (int)($_POST['room_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT room_code, active FROM rooms WHERE room_id = ?');
            $stmt->execute([$id]);
            $record = $stmt->fetch();
            if (!$record) {
                throw new RuntimeException('Room not found.');
            }

            $newActive = (int)$record['active'] === 1 ? 0 : 1;

            if ($newActive === 0) {
                $check = $pdo->prepare(
                    "SELECT COUNT(*) FROM appointments
                     WHERE room_id = ? AND appointment_date >= CURDATE()
                     AND status IN ('Pending', 'Confirmed')"
                );
                $check->execute([$id]);
                if ((int)$check->fetchColumn() > 0) {
                    throw new RuntimeException('This room has upcoming bookings. Resolve them before deactivating this room.');
                }
            }

            // Keep room_status values within the room-status vocabulary.
            $newStatus = $newActive ? 'Available' : 'Cleaning';
            $stmt = $pdo->prepare('UPDATE rooms SET active = ?, room_status = ? WHERE room_id = ?');
            $stmt->execute([$newActive, $newStatus, $id]);
            logRoomActivity($pdo, ($newActive ? 'Activated room ' : 'Deactivated room ') . $record['room_code'], 'room', $id);
            $_SESSION['room_notice'] = $newActive ? 'Room activated.' : 'Room deactivated.';
            redirectTo('?tab=rooms&room=' . $id);
        }

        if ($action === 'toggle_service') {
            $id = (int)($_POST['service_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT service_name, active FROM services WHERE service_id = ?');
            $stmt->execute([$id]);
            $record = $stmt->fetch();
            if (!$record) {
                throw new RuntimeException('Service not found.');
            }

            $newActive = (int)$record['active'] === 1 ? 0 : 1;
            $stmt = $pdo->prepare('UPDATE services SET active = ? WHERE service_id = ?');
            $stmt->execute([$newActive, $id]);
            logRoomActivity($pdo, ($newActive ? 'Activated service ' : 'Deactivated service ') . $record['service_name'], 'service', $id);
            $_SESSION['room_notice'] = $newActive ? 'Service activated.' : 'Service deactivated.';
            redirectTo('?tab=services&service=' . $id);
        }

        throw new RuntimeException('Unknown action.');
    } catch (Throwable $exception) {
        $error = $exception instanceof PDOException
            ? 'The operation could not be completed. Check the database fields and try again.'
            : $exception->getMessage();
        if ($exception instanceof PDOException) {
            error_log('AURA Rooms POST: ' . $exception->getMessage());
        }
    }
}

try {
    $stats = $pdo->query(
        "SELECT
            (SELECT COUNT(*) FROM rooms WHERE active = 1) AS total_rooms,
            (SELECT COUNT(*) FROM rooms WHERE active = 1 AND room_status = 'Available') AS available_rooms,
            (SELECT COUNT(*) FROM services) AS total_services,
            (SELECT COUNT(*) FROM services WHERE active = 1) AS active_services"
    )->fetch();

    $roomWhere = ['1=1'];
    $roomParams = [];
    if ($search !== '') {
        $roomWhere[] = '(room_code LIKE ? OR room_type LIKE ?)';
        $roomParams[] = '%' . $search . '%';
        $roomParams[] = '%' . $search . '%';
    }
    if ($statusFilter === 'active') $roomWhere[] = 'active = 1';
    if ($statusFilter === 'inactive') $roomWhere[] = 'active = 0';

    $roomOrder = match ($sort) {
        'name' => 'room_code ASC',
        'capacity' => 'capacity DESC',
        default => 'room_id ASC'
    };
    $roomWhereSql = implode(' AND ', $roomWhere);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM rooms WHERE $roomWhereSql");
    $countStmt->execute($roomParams);
    $roomCount = (int)$countStmt->fetchColumn();
    $roomPages = max(1, (int)ceil($roomCount / $perPage));
    $page = min($page, $roomPages);
    $offset = ($page - 1) * $perPage;
    $stmt = $pdo->prepare("SELECT * FROM rooms WHERE $roomWhereSql ORDER BY $roomOrder LIMIT $perPage OFFSET $offset");
    $stmt->execute($roomParams);
    $rooms = $stmt->fetchAll();

    $serviceWhere = ['1=1'];
    $serviceParams = [];
    if ($search !== '') {
        $serviceWhere[] = '(service_name LIKE ? OR description LIKE ?)';
        $serviceParams[] = '%' . $search . '%';
        $serviceParams[] = '%' . $search . '%';
    }
    if ($statusFilter === 'active') $serviceWhere[] = 'active = 1';
    if ($statusFilter === 'inactive') $serviceWhere[] = 'active = 0';

    $serviceOrder = match ($sort) {
        'name' => 'service_name ASC',
        'price' => 'base_price DESC',
        'duration' => 'duration_minutes ASC',
        default => 'service_id ASC'
    };
    $serviceWhereSql = implode(' AND ', $serviceWhere);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM services WHERE $serviceWhereSql");
    $countStmt->execute($serviceParams);
    $serviceCount = (int)$countStmt->fetchColumn();
    $servicePages = max(1, (int)ceil($serviceCount / $perPage));
    $servicePage = min($page, $servicePages);
    $serviceOffset = ($servicePage - 1) * $perPage;
    $stmt = $pdo->prepare("SELECT * FROM services WHERE $serviceWhereSql ORDER BY $serviceOrder LIMIT $perPage OFFSET $serviceOffset");
    $stmt->execute($serviceParams);
    $services = $stmt->fetchAll();

    if (!$selectedRoomId && $rooms) $selectedRoomId = (int)$rooms[0]['room_id'];
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE room_id = ? LIMIT 1');
    $stmt->execute([$selectedRoomId]);
    $selectedRoom = $stmt->fetch();

    if (!$selectedServiceId && $services) $selectedServiceId = (int)$services[0]['service_id'];
    $stmt = $pdo->prepare('SELECT * FROM services WHERE service_id = ? LIMIT 1');
    $stmt->execute([$selectedServiceId]);
    $selectedService = $stmt->fetch();

    $activeServices = $pdo->query('SELECT * FROM services WHERE active = 1 ORDER BY service_name')->fetchAll();
} catch (PDOException $exception) {
    error_log('AURA Rooms load: ' . $exception->getMessage());
    http_response_code(500);
    exit('Unable to load Rooms & Services. Verify that the existing database contains the expected rooms and services columns.');
}

$adminName = $_SESSION['admin_name'] ?? 'Admin';
$currentCount = $tab === 'rooms' ? $roomCount : $serviceCount;
$currentPages = $tab === 'rooms' ? $roomPages : $servicePages;
$currentPage = min($page, $currentPages);

function pageLink(int $number, string $tab, string $search, string $status, string $sort): string {
    return 'admin-rooms.php?' . http_build_query([
        'tab' => $tab, 'q' => $search, 'status' => $status, 'sort' => $sort, 'page' => $number
    ]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rooms & Services | AURA Wellness & Spa</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">
<style>
:root{
 --green:#004b2d;--green2:#006b35;--green3:#2f8b28;--deep:#003b26;
 --lime:#e8efc9;--lime2:#d9e8a9;--cream:#fbf7f0;--line:#e7e0d6;
 --text:#101b16;--muted:#68716b;--red:#df1717;--shadow:0 2px 5px rgba(35,45,30,.12);
}
*{box-sizing:border-box}
body{margin:0;background:var(--cream);color:var(--text);font-family:'DM Sans',Arial,sans-serif;font-size:15px}
button,input,select,textarea{font:inherit}
button{cursor:pointer}
.app{min-height:100vh}
.sidebar{position:fixed;inset:0 auto 0 0;width:252px;background:linear-gradient(160deg,#003b27,#00452c 65%,#003522);color:#fff;padding:20px 12px;display:flex;flex-direction:column;z-index:20;overflow-y:auto}
.brand{text-align:center;padding:5px 8px 30px}
.brand-mark{font-size:43px;line-height:1.05}
.brand-name{font-family:'Playfair Display',serif;font-size:38px;letter-spacing:2px;line-height:1.1}
.brand-sub{font-size:12px;letter-spacing:1.5px;font-weight:700}
.portal{font-size:19px;font-weight:700;margin-top:22px}
.nav{display:grid;gap:8px}
.nav a{color:#fff;text-decoration:none;padding:12px 15px;border-radius:12px;display:flex;align-items:center;gap:14px;font-size:17px;font-weight:600}
.nav a .ico{width:27px;text-align:center;font-size:24px}
.nav a.active,.nav a:hover{background:#398b25}
.logout{margin:auto 12px 10px;border:1px solid #d4d7b8;color:#fff;background:transparent;border-radius:30px;padding:12px;font-weight:700;font-size:16px}
.main{margin-left:252px;min-height:100vh}
.topbar{height:58px;background:rgba(255,252,247,.96);border-bottom:1px solid #e8e0d5;display:flex;justify-content:flex-end;align-items:center;padding:0 32px;gap:35px;position:sticky;top:0;z-index:10}
.global-search{width:min(400px,45vw);height:39px;border:1px solid #cfd2cc;border-radius:13px;background:#fff;padding:0 14px;display:flex;align-items:center;gap:10px}
.global-search input{border:0;outline:0;width:100%;background:transparent}
.top-user{font-weight:700;font-size:17px;display:flex;align-items:center;gap:12px}
.avatar-small{width:39px;height:39px;border-radius:50%;background:var(--deep);color:white;display:grid;place-items:center;font-size:22px}
.content{padding:0 24px 34px;max-width:1700px;margin:auto}
.hero{height:98px;margin:0 -24px 0;padding:10px 38px;display:flex;align-items:center;gap:17px;background:linear-gradient(90deg,rgba(251,247,240,.96),rgba(251,247,240,.45)),url('assets/images/spa-banner.jpg') center/cover no-repeat}
.hero-icon{font-size:48px;color:var(--green)}
.hero h1{font-family:'Playfair Display',serif;font-size:39px;margin:0;line-height:1.1;color:#071b12}
.hero p{margin:3px 0 0;font-size:16px}
.leaf{color:#91b65c;font-size:38px}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin:0 0 17px}
.stat{min-height:80px;border:1px solid #eee6dc;border-radius:17px;background:rgba(255,252,247,.85);box-shadow:var(--shadow);display:flex;align-items:center;gap:15px;padding:12px 18px}
.stat-icon{width:62px;height:54px;border-radius:13px;background:#e8efc9;color:#27752a;display:grid;place-items:center;font-size:30px;flex-shrink:0}
.stat-label{font-size:14px;font-weight:700;white-space:nowrap}
.stat-number{font-family:'Playfair Display',serif;font-size:34px;font-weight:700;line-height:1.05;color:#062e1d}
.workspace{display:grid;grid-template-columns:minmax(0,1fr) 458px;gap:20px;align-items:start}
.left-col{min-width:0}
.tabs-row{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 10px}
.tabs{display:flex;border:1px solid #c9d0c5;border-radius:30px;overflow:hidden;width:370px;max-width:100%;background:#fff}
.tabs a{flex:1;text-align:center;padding:9px 15px;text-decoration:none;color:#101b16;font-size:16px;font-weight:700}
.tabs a.active{background:#006329;color:#fff;border-radius:30px}
.primary{border:0;background:linear-gradient(90deg,#00652e,#004a2d);color:#fff;border-radius:14px;padding:11px 22px;font-weight:700;font-size:16px;display:inline-flex;align-items:center;justify-content:center;gap:10px}
.primary:hover{filter:brightness(1.08)}
.plus{font-size:25px;line-height:15px}
.panel{background:rgba(255,252,247,.92);border:1px solid #e8e0d6;border-radius:17px;box-shadow:var(--shadow);padding:8px 12px 12px;margin-bottom:14px}
.filters{display:flex;align-items:center;gap:12px;padding:8px 2px 13px;flex-wrap:wrap}
.searchbox{height:43px;border:1px solid #c9d0ce;border-radius:13px;background:#fff;display:flex;align-items:center;gap:10px;padding:0 13px;flex:1;min-width:210px}
.searchbox input{border:0;outline:0;width:100%;min-width:0}
.filters label{font-weight:600;white-space:nowrap}
.filters select{height:43px;border:1px solid #c9d0ce;border-radius:12px;background:#fff;padding:0 32px 0 13px;min-width:135px}
.table-wrap{overflow-x:auto}
table{border-collapse:collapse;width:100%;min-width:650px}
thead{background:#edf0d6}
th{font-size:14px;font-weight:800;text-align:left;padding:12px 10px;white-space:nowrap}
td{padding:8px 10px;border-bottom:1px solid #e9e3db;font-size:14px;vertical-align:middle}
tbody tr:hover{background:#f4f6e7}
tbody tr.selected{background:#eaf2cb}
.room-code{font-size:17px;font-weight:800}
.type-icon{width:34px;height:29px;border-radius:12px;background:#e7edc7;color:#164c28;display:grid;place-items:center;font-size:19px}
.status{display:inline-block;padding:4px 15px;border-radius:20px;font-size:13px;font-weight:700;white-space:nowrap}
.status.available,.status.active{background:#d8f2a9;color:#183e13}
.status.occupied,.status.reserved{background:#ffe3a0;color:#704100}
.status.cleaning,.status.inactive{background:#dedede;color:#333}
.action-btn{border:1px solid #9ab69d;color:#003e25;background:transparent;border-radius:9px;min-width:43px;padding:3px 8px;font-size:18px;margin-right:5px}
.action-btn:hover{background:#eaf2d8}
.pagination{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 0 0;font-size:14px}
.pages{display:flex;align-items:center;gap:7px}
.pages a,.pages span{border:1px solid #e2ddd5;border-radius:10px;padding:8px 13px;color:#111;text-decoration:none;background:#fff}
.pages a.current{background:#006329;color:#fff;border-color:#006329}
.pages a.disabled{opacity:.45;pointer-events:none}
.section-title{display:flex;align-items:center;justify-content:space-between;padding:3px 4px 9px}
.section-title h2{font-family:'Playfair Display',serif;font-size:24px;margin:0;color:#062d1c}
.service-name{font-weight:800}
.detail-panel{background:rgba(255,252,247,.96);border:1px solid #e8e0d6;border-radius:18px;box-shadow:var(--shadow);overflow:hidden;position:sticky;top:72px}
.detail-head{background:#edf0d6;padding:13px 17px;display:flex;align-items:center;justify-content:space-between}
.detail-head h2{font-family:'Playfair Display',serif;font-size:23px;margin:0;color:#092b1c}
.close-detail{border:0;background:transparent;font-size:25px;color:#111}
.detail-body{padding:18px}
.room-info{display:grid;grid-template-columns:185px minmax(0,1fr);gap:18px;align-items:start}
.room-photo{width:100%;height:148px;object-fit:cover;border-radius:13px;background:#e8e5d8}
.room-info h3{font-family:'Playfair Display',serif;font-size:30px;margin:0 0 2px}
.room-type{font-size:17px;margin-bottom:12px}
.info-line{display:flex;gap:10px;align-items:flex-start;margin:7px 0;font-size:13px}
.info-icon{color:#07572d;font-size:17px;width:24px;flex-shrink:0}
.description{font-size:12px;line-height:1.4}
.detail-divider{height:1px;background:#e8e0d6;margin:19px 0}
.assigned-title{font-weight:800;font-size:16px;display:flex;gap:10px;align-items:center;margin-bottom:10px}
.assigned-row{display:flex;justify-content:space-between;gap:10px;padding:11px 12px;border:1px solid #e6e1d8;border-radius:11px;margin-bottom:5px;font-size:13px;font-weight:600}
.assigned-row span:last-child{white-space:nowrap}
.detail-actions{display:flex;gap:12px;margin-top:28px}
.detail-actions form{flex:1}
.detail-actions button{width:100%;height:44px}
.danger{background:#fff7f5;color:#d71919;border:1px solid #e21d1d;border-radius:13px;font-weight:700}
.empty{padding:28px;text-align:center;color:var(--muted)}
.notice{padding:11px 15px;border-radius:10px;margin:10px 0;background:#e9f5df;color:#185523}
.error{padding:11px 15px;border-radius:10px;margin:10px 0;background:#ffeded;color:#a40000}
.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.48);z-index:50;align-items:center;justify-content:center;padding:18px}
.modal.open{display:flex}
.modal-card{width:min(540px,100%);background:#fffdf8;border-radius:18px;box-shadow:0 15px 50px rgba(0,0,0,.25);overflow:hidden}
.modal-head{background:#edf0d6;padding:16px 20px;display:flex;justify-content:space-between;align-items:center}
.modal-head h2{font-family:'Playfair Display',serif;margin:0;font-size:24px}
.modal-head button{border:0;background:none;font-size:25px}
.modal-body{padding:20px;display:grid;grid-template-columns:1fr 1fr;gap:13px}
.field{display:flex;flex-direction:column;gap:6px}
.field.full{grid-column:1/-1}
.field label{font-size:13px;font-weight:700}
.field input,.field select,.field textarea{width:100%;border:1px solid #ccd3c9;border-radius:9px;padding:10px;background:white;outline-color:#4a9143}
.field textarea{min-height:75px;resize:vertical}
.modal-actions{padding:0 20px 20px;display:flex;justify-content:flex-end;gap:10px}
.secondary{background:#fff;border:1px solid #cbd2c9;border-radius:10px;padding:10px 17px;font-weight:700}
@media(max-width:1250px){
 .workspace{grid-template-columns:minmax(0,1fr) 390px}
 .room-info{grid-template-columns:130px minmax(0,1fr)}
 .room-photo{height:130px}
 .stats{gap:10px}.stat{padding:10px}.stat-icon{width:48px;height:48px}
}
@media(max-width:1000px){
 .sidebar{width:76px;padding:15px 8px}.brand-name,.brand-sub,.portal,.nav a span:not(.ico),.logout span{display:none}
 .brand{padding-bottom:25px}.brand-mark{font-size:34px}
 .nav a{justify-content:center;padding:13px 5px}.nav a .ico{font-size:25px}
 .logout{margin: auto 0 8px;font-size:20px}
 .main{margin-left:76px}
 .workspace{grid-template-columns:1fr}
 .detail-panel{position:static}
 .stats{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:650px){
 .content{padding:0 12px 25px}.hero{margin:0 -12px;padding:10px 16px;height:90px}
 .hero h1{font-size:27px}.hero p{font-size:12px}.hero-icon{font-size:34px}
 .topbar{padding:0 12px;gap:10px}.global-search{width:70%}.top-user{font-size:0}
 .stats{grid-template-columns:1fr 1fr;gap:8px}.stat{min-height:70px;gap:8px;padding:8px}.stat-icon{width:38px;height:40px;font-size:22px}.stat-label{font-size:11px}.stat-number{font-size:25px}
 .tabs-row{align-items:stretch;flex-direction:column}.tabs{width:100%}.tabs-row>.primary{align-self:flex-end}
 .filters{align-items:stretch}.searchbox{flex-basis:100%}.filters label{display:none}.filters select{flex:1;min-width:0}
 .room-info{grid-template-columns:110px 1fr}.room-photo{height:115px}.room-info h3{font-size:24px}
 .pagination{align-items:flex-start;flex-direction:column}.pages{flex-wrap:wrap}
 .modal-body{grid-template-columns:1fr}.field.full{grid-column:auto}
}
</style>
</head>
<body>
<div class="app">
<aside class="sidebar">
    <div class="brand">
        <div class="brand-mark">♧</div>
        <div class="brand-name">AURA</div>
        <div class="brand-sub">— WELLNESS &amp; SPA —</div>
        <div class="portal">Admin Portal</div>
    </div>
    <nav class="nav">
        <a href="admin-dashboard.php"><span class="ico">⌂</span><span>Dashboard</span></a>
        <a href="admin-appointments.php"><span class="ico">▦</span><span>Appointments</span></a>
        <a href="admin-customers.php"><span class="ico">♧</span><span>Customers</span></a>
        <a class="active" href="admin-rooms.php"><span class="ico">▱</span><span>Rooms &amp; Services</span></a>
        <a href="admin-therapists.php"><span class="ico">♙</span><span>Therapists</span></a>
        <a href="admin-soundscapes.php"><span class="ico">♫</span><span>Spa Soundscapes</span></a>
        <a href="admin-reports.php"><span class="ico">▥</span><span>Reports &amp; Analytics</span></a>
        <a href="admin-settings.php"><span class="ico">⚙</span><span>System Settings</span></a>
    </nav>
    <button class="logout" type="button" onclick="if(confirm('Log out of AURA Admin?')) location.href='logout.php'">⇥ <span>Log Out</span></button>
</aside>

<main class="main">
    <header class="topbar">
        <div class="global-search"><span>⌕</span><input type="search" placeholder="Search appointment, customer, or reference no..." id="globalSearch"></div>
        <div style="font-size:23px">♧</div>
        <div class="top-user"><div class="avatar-small">●</div><?= e($adminName) ?>⌄</div>
    </header>

    <div class="content">
        <section class="hero">
            <div class="hero-icon">▱</div>
            <div>
                <h1>Rooms &amp; Services <span class="leaf">⌁</span></h1>
                <p>Manage spa rooms, services, pricing, and availability.</p>
            </div>
        </section>

        <?php if ($notice): ?><div class="notice"><?= e($notice) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="error"><?= e($error) ?></div><?php endif; ?>

        <section class="stats">
            <div class="stat"><div class="stat-icon">▯</div><div><div class="stat-label">Total Rooms</div><div class="stat-number"><?= (int)$stats['total_rooms'] ?></div></div></div>
            <div class="stat"><div class="stat-icon">▱</div><div><div class="stat-label">Available Rooms</div><div class="stat-number"><?= (int)$stats['available_rooms'] ?></div></div></div>
            <div class="stat"><div class="stat-icon">♧</div><div><div class="stat-label">Total Services</div><div class="stat-number"><?= (int)$stats['total_services'] ?></div></div></div>
            <div class="stat"><div class="stat-icon">▱</div><div><div class="stat-label">Active Services</div><div class="stat-number"><?= (int)$stats['active_services'] ?></div></div></div>
        </section>

        <section class="workspace">
            <div class="left-col">
                <div class="tabs-row">
                    <nav class="tabs">
                        <a class="<?= $tab === 'rooms' ? 'active' : '' ?>" href="admin-rooms.php?tab=rooms">Rooms</a>
                        <a class="<?= $tab === 'services' ? 'active' : '' ?>" href="admin-rooms.php?tab=services">Services</a>
                    </nav>
                    <button class="primary" type="button" onclick="openModal('<?= $tab === 'rooms' ? 'room' : 'service' ?>')"><span class="plus">＋</span> Add <?= $tab === 'rooms' ? 'Room' : 'Service' ?></button>
                </div>

                <div class="panel">
                    <form class="filters" method="get" action="admin-rooms.php">
                        <input type="hidden" name="tab" value="<?= e($tab) ?>">
                        <div class="searchbox"><span style="font-size:22px">⌕</span><input name="q" value="<?= e($search) ?>" placeholder="<?= $tab === 'rooms' ? 'Search room code or room type...' : 'Search service name...' ?>"></div>
                        <label for="status">Status:</label>
                        <select id="status" name="status" onchange="this.form.submit()">
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All <?= $tab === 'rooms' ? 'Rooms' : 'Services' ?></option>
                            <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                        <label for="sort">Sort By:</label>
                        <select id="sort" name="sort" onchange="this.form.submit()">
                            <option value="default" <?= $sort === 'default' ? 'selected' : '' ?>>Default</option>
                            <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Name</option>
                            <?php if ($tab === 'rooms'): ?>
                            <option value="capacity" <?= $sort === 'capacity' ? 'selected' : '' ?>>Capacity</option>
                            <?php else: ?>
                            <option value="price" <?= $sort === 'price' ? 'selected' : '' ?>>Price</option>
                            <option value="duration" <?= $sort === 'duration' ? 'selected' : '' ?>>Duration</option>
                            <?php endif; ?>
                        </select>
                        <button class="secondary" type="submit">Search</button>
                    </form>

                    <?php if ($tab === 'rooms'): ?>
                    <div class="table-wrap">
                    <table>
                        <thead><tr><th></th><th>Room Code</th><th>Room Type</th><th>Capacity</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($rooms as $room): ?>
                        <tr class="<?= (int)$room['room_id'] === $selectedRoomId ? 'selected' : '' ?>">
                            <td><span class="type-icon">▱</span></td>
                            <td class="room-code"><?= e($room['room_code']) ?></td>
                            <td><?= e($room['room_type']) ?></td>
                            <td><?= (int)$room['capacity'] ?></td>
                            <td><span class="status <?= (int)$room['active'] ? strtolower(e($room['room_status'])) : 'inactive' ?>"><?= (int)$room['active'] ? e($room['room_status']) : 'Inactive' ?></span></td>
                            <td>
                                <a class="action-btn" title="View room" href="admin-rooms.php?tab=rooms&room=<?= (int)$room['room_id'] ?>">◎</a>
                                <button class="action-btn" title="Edit room" type="button"
                                  onclick='editRoom(<?= json_encode([
                                      "room_id" => (int)$room["room_id"],
                                      "room_code" => $room["room_code"],
                                      "room_type" => $room["room_type"],
                                      "capacity" => (int)$room["capacity"],
                                      "room_status" => $room["room_status"]
                                  ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>✎</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$rooms): ?><tr><td colspan="6" class="empty">No rooms found.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <div class="table-wrap">
                    <table>
                        <thead><tr><th></th><th>Service Name</th><th>Duration</th><th>Price</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($services as $service): ?>
                        <tr class="<?= (int)$service['service_id'] === $selectedServiceId ? 'selected' : '' ?>">
                            <td><span class="type-icon">♧</span></td>
                            <td class="service-name"><?= e($service['service_name']) ?></td>
                            <td>◷ <?= (int)$service['duration_minutes'] ?> mins</td>
                            <td>₱<?= number_format((float)$service['base_price'], 2) ?></td>
                            <td><span class="status <?= (int)$service['active'] ? 'active' : 'inactive' ?>"><?= (int)$service['active'] ? 'Active' : 'Inactive' ?></span></td>
                            <td>
                                <a class="action-btn" title="View service" href="admin-rooms.php?tab=services&service=<?= (int)$service['service_id'] ?>">◎</a>
                                <button class="action-btn" title="Edit service" type="button"
                                  onclick='editService(<?= json_encode([
                                      "service_id" => (int)$service["service_id"],
                                      "service_name" => $service["service_name"],
                                      "description" => $service["description"],
                                      "base_price" => $service["base_price"],
                                      "duration_minutes" => (int)$service["duration_minutes"],
                                      "capacity_min" => (int)$service["capacity_min"],
                                      "capacity_max" => (int)$service["capacity_max"]
                                  ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>✎</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$services): ?><tr><td colspan="6" class="empty">No services found.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php endif; ?>

                    <div class="pagination">
                        <span>Showing <?= $currentCount ? min(($currentPage - 1) * $perPage + 1, $currentCount) : 0 ?>–<?= min($currentPage * $perPage, $currentCount) ?> of <?= $currentCount ?> <?= $tab ?></span>
                        <div class="pages">
                            <a class="<?= $currentPage <= 1 ? 'disabled' : '' ?>" href="<?= e(pageLink(max(1, $currentPage - 1), $tab, $search, $statusFilter, $sort)) ?>">‹ Previous</a>
                            <?php for ($i = 1; $i <= $currentPages; $i++): ?>
                                <?php if ($i === 1 || $i === $currentPages || abs($i - $currentPage) <= 1): ?>
                                    <a class="<?= $i === $currentPage ? 'current' : '' ?>" href="<?= e(pageLink($i, $tab, $search, $statusFilter, $sort)) ?>"><?= $i ?></a>
                                <?php elseif (abs($i - $currentPage) === 2): ?><span>…</span><?php endif; ?>
                            <?php endfor; ?>
                            <a class="<?= $currentPage >= $currentPages ? 'disabled' : '' ?>" href="<?= e(pageLink(min($currentPages, $currentPage + 1), $tab, $search, $statusFilter, $sort)) ?>">Next ›</a>
                        </div>
                    </div>
                </div>
            </div>

            <aside class="detail-panel">
                <div class="detail-head">
                    <h2><?= $tab === 'rooms' ? '▱ &nbsp; Room Details' : '♧ &nbsp; Service Details' ?></h2>
                    <button class="close-detail" type="button" title="Close details" onclick="this.closest('.detail-panel').style.display='none'">×</button>
                </div>
                <div class="detail-body">
                    <?php if ($tab === 'rooms' && $selectedRoom): ?>
                        <div class="room-info">
                            <img class="room-photo" src="assets/images/room-default.jpg" alt="Spa room"
                                 onerror="this.style.display='none'">
                            <div>
                                <h3><?= e($selectedRoom['room_code']) ?></h3>
                                <div class="room-type"><?= e($selectedRoom['room_type']) ?></div>
                                <div class="info-line"><span class="info-icon">♧</span>Capacity: <?= (int)$selectedRoom['capacity'] ?> Person(s)</div>
                                <div class="info-line"><span class="info-icon">▱</span>Status: <span class="status <?= (int)$selectedRoom['active'] ? strtolower(e($selectedRoom['room_status'])) : 'inactive' ?>"><?= (int)$selectedRoom['active'] ? e($selectedRoom['room_status']) : 'Inactive' ?></span></div>
                                <div class="info-line"><span class="info-icon">ⓘ</span><div><b>Description:</b><div class="description">A comfortable spa room for relaxation and wellness treatments.</div></div></div>
                            </div>
                        </div>
                        <div class="detail-divider"></div>
                        <div class="assigned-title"><span style="color:#17632f;font-size:22px">♧</span> Services List (<?= count($activeServices) ?>)</div>
                        <?php foreach ($activeServices as $service): ?>
                            <div class="assigned-row">
                                <span><?= e($service['service_name']) ?></span>
                                <span>◷ <?= (int)$service['duration_minutes'] ?> mins</span>
                                <span>₱<?= number_format((float)$service['base_price'], 2) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$activeServices): ?><div class="empty">No active services available.</div><?php endif; ?>
                        <div class="detail-actions">
                            <button class="primary" type="button" onclick='editRoom(<?= json_encode([
                                "room_id" => (int)$selectedRoom["room_id"],
                                "room_code" => $selectedRoom["room_code"],
                                "room_type" => $selectedRoom["room_type"],
                                "capacity" => (int)$selectedRoom["capacity"],
                                "room_status" => $selectedRoom["room_status"]
                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>✎ Edit Room</button>
                            <form method="post" onsubmit="return confirm('<?= (int)$selectedRoom['active'] ? 'Deactivate' : 'Activate' ?> this room?')">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="toggle_room">
                                <input type="hidden" name="room_id" value="<?= (int)$selectedRoom['room_id'] ?>">
                                <button class="danger" type="submit"><?= (int)$selectedRoom['active'] ? '⊘ Deactivate' : '✓ Activate' ?></button>
                            </form>
                        </div>
                    <?php elseif ($tab === 'services' && $selectedService): ?>
                        <div>
                            <h3 style="font-family:'Playfair Display',serif;font-size:29px;margin:0 0 8px"><?= e($selectedService['service_name']) ?></h3>
                            <div class="info-line"><span class="info-icon">◷</span>Duration: <?= (int)$selectedService['duration_minutes'] ?> minutes</div>
                            <div class="info-line"><span class="info-icon">₱</span>Price: ₱<?= number_format((float)$selectedService['base_price'], 2) ?></div>
                            <div class="info-line"><span class="info-icon">♧</span>Capacity: <?= (int)$selectedService['capacity_min'] ?>–<?= (int)$selectedService['capacity_max'] ?> guest(s)</div>
                            <div class="info-line"><span class="info-icon">●</span>Status: <span class="status <?= (int)$selectedService['active'] ? 'active' : 'inactive' ?>"><?= (int)$selectedService['active'] ? 'Active' : 'Inactive' ?></span></div>
                            <div class="detail-divider"></div>
                            <b>Description</b>
                            <p style="line-height:1.55"><?= e($selectedService['description'] ?: 'No description provided.') ?></p>
                        </div>
                        <div class="detail-actions">
                            <button class="primary" type="button" onclick='editService(<?= json_encode([
                                "service_id" => (int)$selectedService["service_id"],
                                "service_name" => $selectedService["service_name"],
                                "description" => $selectedService["description"],
                                "base_price" => $selectedService["base_price"],
                                "duration_minutes" => (int)$selectedService["duration_minutes"],
                                "capacity_min" => (int)$selectedService["capacity_min"],
                                "capacity_max" => (int)$selectedService["capacity_max"]
                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>✎ Edit Service</button>
                            <form method="post" onsubmit="return confirm('<?= (int)$selectedService['active'] ? 'Deactivate' : 'Activate' ?> this service?')">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="toggle_service">
                                <input type="hidden" name="service_id" value="<?= (int)$selectedService['service_id'] ?>">
                                <button class="danger" type="submit"><?= (int)$selectedService['active'] ? '⊘ Deactivate' : '✓ Activate' ?></button>
                            </form>
                        </div>
                    <?php else: ?>
                        <div class="empty">Select a <?= $tab === 'rooms' ? 'room' : 'service' ?> to view its details.</div>
                    <?php endif; ?>
                </div>
            </aside>
        </section>
    </div>
</main>
</div>

<!-- Room modal -->
<div class="modal" id="roomModal" role="dialog" aria-modal="true" aria-labelledby="roomModalTitle">
    <div class="modal-card">
        <div class="modal-head"><h2 id="roomModalTitle">Add Room</h2><button type="button" onclick="closeModal('roomModal')">×</button></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_room">
            <input type="hidden" name="room_id" id="room_id" value="0">
            <div class="modal-body">
                <div class="field"><label for="room_code">Room Code *</label><input id="room_code" name="room_code" required maxlength="20" placeholder="e.g. SR-1"></div>
                <div class="field"><label for="room_type">Room Type *</label><select id="room_type" name="room_type" required><option value="">Select room type</option><option>Single Room</option><option>Couples Suite</option><option>Family Lounge</option></select></div>
                <div class="field"><label for="capacity">Capacity *</label><input id="capacity" name="capacity" type="number" min="1" required value="1"></div>
                <div class="field"><label for="room_status">Status</label><select id="room_status" name="room_status"><option>Available</option><option>Reserved</option><option>Occupied</option><option>Cleaning</option></select></div>
            </div>
            <div class="modal-actions"><button class="secondary" type="button" onclick="closeModal('roomModal')">Cancel</button><button class="primary" type="submit">Save Room</button></div>
        </form>
    </div>
</div>

<!-- Service modal -->
<div class="modal" id="serviceModal" role="dialog" aria-modal="true" aria-labelledby="serviceModalTitle">
    <div class="modal-card">
        <div class="modal-head"><h2 id="serviceModalTitle">Add Service</h2><button type="button" onclick="closeModal('serviceModal')">×</button></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_service">
            <input type="hidden" name="service_id" id="service_id" value="0">
            <div class="modal-body">
                <div class="field full"><label for="service_name">Service Name *</label><input id="service_name" name="service_name" required placeholder="e.g. Swedish Massage"></div>
                <div class="field"><label for="duration_minutes">Duration (minutes) *</label><input id="duration_minutes" name="duration_minutes" type="number" min="1" required value="60"></div>
                <div class="field"><label for="base_price">Price (₱) *</label><input id="base_price" name="base_price" type="number" min="0" step="0.01" required value="1200"></div>
                <div class="field"><label for="capacity_min">Minimum Guests</label><input id="capacity_min" name="capacity_min" type="number" min="1" required value="1"></div>
                <div class="field"><label for="capacity_max">Maximum Guests</label><input id="capacity_max" name="capacity_max" type="number" min="1" required value="1"></div>
                <div class="field full"><label for="description">Description</label><textarea id="description" name="description" placeholder="Describe the service..."></textarea></div>
            </div>
            <div class="modal-actions"><button class="secondary" type="button" onclick="closeModal('serviceModal')">Cancel</button><button class="primary" type="submit">Save Service</button></div>
        </form>
    </div>
</div>

<script>
function openModal(type) {
    if (type === 'room') {
        document.getElementById('roomModalTitle').textContent = 'Add Room';
        document.getElementById('room_id').value = '0';
        document.getElementById('room_code').value = '';
        document.getElementById('room_type').value = '';
        document.getElementById('capacity').value = '1';
        document.getElementById('room_status').value = 'Available';
        document.getElementById('roomModal').classList.add('open');
    } else {
        document.getElementById('serviceModalTitle').textContent = 'Add Service';
        document.getElementById('service_id').value = '0';
        document.getElementById('service_name').value = '';
        document.getElementById('description').value = '';
        document.getElementById('base_price').value = '0';
        document.getElementById('duration_minutes').value = '60';
        document.getElementById('capacity_min').value = '1';
        document.getElementById('capacity_max').value = '1';
        document.getElementById('serviceModal').classList.add('open');
    }
}
function editRoom(data) {
    document.getElementById('roomModalTitle').textContent = 'Edit Room';
    document.getElementById('room_id').value = data.room_id;
    document.getElementById('room_code').value = data.room_code;
    document.getElementById('room_type').value = data.room_type;
    document.getElementById('capacity').value = data.capacity;
    document.getElementById('room_status').value = data.room_status;
    document.getElementById('roomModal').classList.add('open');
}
function editService(data) {
    document.getElementById('serviceModalTitle').textContent = 'Edit Service';
    document.getElementById('service_id').value = data.service_id;
    document.getElementById('service_name').value = data.service_name;
    document.getElementById('description').value = data.description || '';
    document.getElementById('base_price').value = data.base_price;
    document.getElementById('duration_minutes').value = data.duration_minutes;
    document.getElementById('capacity_min').value = data.capacity_min;
    document.getElementById('capacity_max').value = data.capacity_max;
    document.getElementById('serviceModal').classList.add('open');
}
function closeModal(id) {
    document.getElementById(id).classList.remove('open');
}
document.querySelectorAll('.modal').forEach(modal => {
    modal.addEventListener('click', event => {
        if (event.target === modal) modal.classList.remove('open');
    });
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') document.querySelectorAll('.modal.open').forEach(modal => modal.classList.remove('open'));
});
document.getElementById('globalSearch')?.addEventListener('keydown', event => {
    if (event.key === 'Enter') {
        event.preventDefault();
        const query = event.target.value.trim();
        if (query) window.location.href = 'admin-rooms.php?tab=rooms&q=' + encodeURIComponent(query);
    }
});
</script>
</body>
</html>
