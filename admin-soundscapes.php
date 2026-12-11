<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/config/database.php';

/* AURA Wellness & Spa — Spa Soundscape Management
 * Save in the project root as admin-soundscapes.php.
 * Existing soundscape_preferences are preserved as appointment history.
 * A separate soundscapes catalogue is created because the supplied SQL dump
 * contains preferences only, not a master catalogue for admin management.
 */
if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not found. Check config/database.php.');
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

if (empty($_SESSION['admin_id']) || strtolower((string)($_SESSION['admin_role'] ?? '')) !== 'admin') {
    header('Location: admin-login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function soundscapeRedirect(array $params = []): never {
    $url = 'admin-soundscapes.php';
    if ($params) $url .= '?' . http_build_query($params);
    header('Location: ' . $url); exit;
}
function verifySoundscapeCsrf(): void {
    if (empty($_POST['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token']))
        throw new RuntimeException('Your session token is invalid. Refresh the page and try again.');
}
function soundscapeLog(PDO $pdo, string $action, int $id): void {
    try {
        $s = $pdo->prepare('INSERT INTO admin_activity_logs (admin_user_id, action, record_type, record_id) VALUES (?, ?, ?, ?)');
        $s->execute([(int)$_SESSION['admin_id'], $action, 'soundscape', $id]);
    } catch (Throwable $ex) { error_log('AURA soundscape activity log: '.$ex->getMessage()); }
}
function spotifyTrackId(string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    if (!filter_var($url, FILTER_VALIDATE_URL)) throw new RuntimeException('Enter a valid Spotify track URL.');
    $parts = parse_url($url);
    if (strtolower($parts['host'] ?? '') !== 'open.spotify.com') throw new RuntimeException('Use a Spotify track link from open.spotify.com.');
    if (!preg_match('~^/track/([A-Za-z0-9]+)$~', $parts['path'] ?? '', $m)) throw new RuntimeException('The URL must point to one Spotify track, not a playlist or album.');
    return $m[1];
}
function categoryClass(string $category): string {
    return match (strtolower($category)) {
        'nature' => 'nature', 'water' => 'water', 'weather' => 'weather',
        'meditation' => 'meditation', 'music' => 'music', default => 'ambient'
    };
}
function categoryIcon(string $category): string {
    return match (strtolower($category)) {
        'nature' => '♣', 'water' => '≋', 'weather' => '☁',
        'meditation' => '❀', 'music' => '♫', default => '◖))'
    };
}

// The original dump has soundscape_preferences but no admin catalogue.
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

// Upgrade installations created before Spotify fields were added.
$existingColumns = $pdo->query("SHOW COLUMNS FROM soundscapes")->fetchAll(PDO::FETCH_COLUMN);
$columnMigrations = [
    'spotify_playlist_url' => "ALTER TABLE soundscapes ADD COLUMN spotify_playlist_url VARCHAR(500) DEFAULT NULL AFTER description",
    'spotify_playlist_id' => "ALTER TABLE soundscapes ADD COLUMN spotify_playlist_id VARCHAR(64) DEFAULT NULL AFTER spotify_playlist_url",
    'spotify_enabled' => "ALTER TABLE soundscapes ADD COLUMN spotify_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER spotify_playlist_id"
];
foreach ($columnMigrations as $column => $sql) {
    if (!in_array($column, $existingColumns, true)) $pdo->exec($sql);
}


// Seed the six Figma catalogue entries only when the new catalogue is empty.
$count = (int)$pdo->query('SELECT COUNT(*) FROM soundscapes')->fetchColumn();
if ($count === 0) {
    $seed = [
        ['Nature Serenity','Nature','Calming nature sounds with birds and gentle breeze.'],
        ['Ocean Calm','Water','Soothing ocean waves for deep relaxation.'],
        ['Rainy Retreat','Weather','Gentle rainfall ambience to relieve stress.'],
        ['Zen Meditation','Meditation','Peaceful and minimal sounds ideal for mindfulness.'],
        ['Spa Instrumentals','Music','Soft, relaxing instrumentals designed for spa treatments.'],
        ['Silent Sanctuary','Ambient','A quiet environment with no background sound.']
    ];
    $ins = $pdo->prepare('INSERT INTO soundscapes (soundscape_name, category, description) VALUES (?, ?, ?)');
    foreach ($seed as $item) $ins->execute($item);
}

$notice = $_SESSION['soundscape_notice'] ?? ''; unset($_SESSION['soundscape_notice']);
$error = '';
$view = ($_GET['view'] ?? 'list') === 'analytics' ? 'analytics' : 'list';
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all','active','inactive'], true)) $statusFilter = 'all';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 6;
$selectedId = max(0, (int)($_GET['soundscape'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verifySoundscapeCsrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save_soundscape') {
            $id = max(0, (int)($_POST['soundscape_id'] ?? 0));
            $name = trim((string)($_POST['soundscape_name'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $spotifyUrl = trim((string)($_POST['spotify_playlist_url'] ?? ''));
            $spotifyEnabled = isset($_POST['spotify_enabled']) ? 1 : 0;
            $spotifyId = spotifyTrackId($spotifyUrl);
            if ($spotifyEnabled && $spotifyId === '') throw new RuntimeException('Add a Spotify track URL before enabling Spotify playback.');
            $volume = (string)($_POST['default_volume'] ?? 'Medium');
            $duration = (string)($_POST['duration_mode'] ?? 'Continuous (Loop)');
            if ($name === '' || mb_strlen($name) > 120) throw new RuntimeException('Enter a soundscape name (maximum 120 characters).');
            if (!in_array($category, ['Nature','Water','Weather','Meditation','Music','Ambient'], true)) throw new RuntimeException('Choose a valid category.');
            if (!in_array($volume, ['Low','Medium','High'], true)) throw new RuntimeException('Choose a valid default volume.');
            if (!in_array($duration, ['Continuous (Loop)','Fixed Duration'], true)) throw new RuntimeException('Choose a valid duration mode.');
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE soundscapes SET soundscape_name=?, category=?, description=?, spotify_playlist_url=?, spotify_playlist_id=?, spotify_enabled=?, default_volume=?, duration_mode=? WHERE soundscape_id=?');
                $stmt->execute([$name,$category,$description,$spotifyUrl ?: null,$spotifyId ?: null,$spotifyEnabled,$volume,$duration,$id]);
                soundscapeLog($pdo, 'Updated soundscape', $id);
                $_SESSION['soundscape_notice'] = 'Soundscape updated successfully.';
            } else {
                $stmt = $pdo->prepare('INSERT INTO soundscapes (soundscape_name, category, description, spotify_playlist_url, spotify_playlist_id, spotify_enabled, default_volume, duration_mode) VALUES (?,?,?,?,?,?,?,?)');
                $stmt->execute([$name,$category,$description,$spotifyUrl ?: null,$spotifyId ?: null,$spotifyEnabled,$volume,$duration]);
                $newId = (int)$pdo->lastInsertId(); soundscapeLog($pdo, 'Added soundscape', $newId);
                $_SESSION['soundscape_notice'] = 'Soundscape added successfully.';
            }
            soundscapeRedirect(['view'=>$view]);
        }
        if ($action === 'delete_soundscape') {
            $id = max(1, (int)($_POST['soundscape_id'] ?? 0));
            $stmt = $pdo->prepare('DELETE FROM soundscapes WHERE soundscape_id=?');
            $stmt->execute([$id]);
            if (!$stmt->rowCount()) throw new RuntimeException('Soundscape not found.');
            soundscapeLog($pdo, 'Deleted soundscape', $id);
            $_SESSION['soundscape_notice'] = 'Soundscape deleted. Existing appointment preference history was preserved.';
            soundscapeRedirect(['view'=>$view]);
        }
        if ($action === 'toggle_soundscape') {
            $id = max(1, (int)($_POST['soundscape_id'] ?? 0));
            $stmt = $pdo->prepare('UPDATE soundscapes SET active = IF(active=1,0,1) WHERE soundscape_id=?');
            $stmt->execute([$id]);
            if (!$stmt->rowCount()) throw new RuntimeException('Soundscape not found.');
            soundscapeLog($pdo, 'Toggled soundscape status', $id);
            $_SESSION['soundscape_notice'] = 'Soundscape status updated.';
            soundscapeRedirect(['view'=>$view,'soundscape'=>$id]);
        }
    } catch (PDOException $ex) {
        $error = $ex->getCode() === '23000' ? 'A soundscape with that name already exists.' : 'Database error: '.$ex->getMessage();
    } catch (Throwable $ex) { $error = $ex->getMessage(); }
}

$totals = $pdo->query('SELECT COUNT(*) total, SUM(active=1) active_count, SUM(active=0) inactive_count FROM soundscapes')->fetch() ?: [];
$totalSoundscapes = (int)($totals['total'] ?? 0);
$activeCount = (int)($totals['active_count'] ?? 0);
$inactiveCount = (int)($totals['inactive_count'] ?? 0);

$usageRows = $pdo->query("SELECT soundscape_type, COUNT(*) usage_count FROM soundscape_preferences GROUP BY soundscape_type ORDER BY usage_count DESC, soundscape_type ASC")->fetchAll();
$usageMap = [];
foreach ($usageRows as $u) $usageMap[$u['soundscape_type']] = (int)$u['usage_count'];
$totalUses = array_sum($usageMap);

$where = []; $params = [];
if ($search !== '') { $where[] = '(soundscape_name LIKE ? OR category LIKE ? OR description LIKE ?)'; $like='%'.$search.'%'; array_push($params,$like,$like,$like); }
if ($statusFilter === 'active') $where[] = 'active=1';
if ($statusFilter === 'inactive') $where[] = 'active=0';
$whereSql = $where ? ' WHERE '.implode(' AND ',$where) : '';
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM soundscapes'.$whereSql); $countStmt->execute($params);
$totalFiltered = (int)$countStmt->fetchColumn();
$totalPages = max(1,(int)ceil($totalFiltered/$perPage)); $page=min($page,$totalPages); $offset=($page-1)*$perPage;
$listStmt = $pdo->prepare('SELECT * FROM soundscapes'.$whereSql.' ORDER BY soundscape_id ASC LIMIT '.$perPage.' OFFSET '.$offset);
$listStmt->execute($params); $soundscapes=$listStmt->fetchAll();

$selected = null;
if ($selectedId > 0) {
    $s=$pdo->prepare('SELECT * FROM soundscapes WHERE soundscape_id=?'); $s->execute([$selectedId]); $selected=$s->fetch() ?: null;
}
if (!$selected && $soundscapes && $view === 'list') { $selected=$soundscapes[0]; $selectedId=(int)$selected['soundscape_id']; }
$selectedUsage = $selected ? ($usageMap[$selected['soundscape_name']] ?? 0) : 0;
$adminName = (string)($_SESSION['admin_name'] ?? 'Admin');
function soundscapeLink(int $page, string $view, string $q, string $status, int $id=0): string {
    return 'admin-soundscapes.php?'.http_build_query(['page'=>$page,'view'=>$view,'q'=>$q,'status'=>$status,'soundscape'=>$id]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Spa Soundscape Management | AURA Wellness &amp; Spa</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">
<style>
:root{--green:#00452c;--deep:#003b27;--leaf:#287d32;--pale:#edf3d6;--cream:#fffaf5;--line:#e7e1d8;--ink:#111b16;--muted:#657168;--shadow:0 3px 10px #33271912,0 1px 2px #33271912}
*{box-sizing:border-box}body{margin:0;background:#faf6f0;color:var(--ink);font-family:'DM Sans',Arial,sans-serif;font-size:15px}.app{min-height:100vh}.sidebar{position:fixed;inset:0 auto 0 0;width:253px;background:linear-gradient(160deg,#00432b,#003c29 70%,#002f21);color:#fff;padding:18px 10px 24px;display:flex;flex-direction:column;z-index:5;overflow:auto}.brand{text-align:center;padding:8px 10px 32px}.brand-mark{font-size:43px;line-height:1}.brand-name{font:700 39px 'Playfair Display',serif;letter-spacing:2px}.brand-sub{font-size:12px;letter-spacing:2px}.portal{font-size:17px;font-weight:700;margin-top:22px}.nav{display:grid;gap:5px}.nav a{color:#fff;text-decoration:none;padding:13px 18px;border-radius:12px;display:flex;align-items:center;gap:15px;font-size:17px}.nav a span{font-size:24px;width:25px;text-align:center}.nav a:hover,.nav a.active{background:linear-gradient(90deg,#378e25,#286e24)}.logout{margin:auto 15px 0;border:1px solid #d8e5d8;border-radius:28px;padding:12px;text-align:center;color:white;text-decoration:none;font-weight:700;font-size:17px}.main{margin-left:253px;min-height:100vh}.topbar{height:75px;background:#fffdf9eb;border-bottom:1px solid #e9e3da;display:flex;justify-content:flex-end;align-items:center;padding:0 35px;gap:32px;position:sticky;top:0;z-index:4}.global-search{width:min(520px,50vw);border:1px solid #cbd3cf;border-radius:15px;padding:12px 18px;font:inherit;background:#fff}.top-user{font-weight:700;font-size:17px}.content{padding:15px 22px 35px;max-width:1700px;margin:auto;background:radial-gradient(ellipse at 76% 0%,#e6ecd5 0,transparent 20%),linear-gradient(110deg,#fffaf5,#f9f4ed)}.hero{min-height:94px;display:flex;justify-content:space-between;align-items:center;gap:20px;padding:0 12px 12px;background:linear-gradient(90deg,#fffaf5ed 0%,#fffaf5bd 55%,#fffaf500 100%)}.hero-title{display:flex;align-items:center;gap:17px}.hero-icon{font-size:43px;color:var(--green)}h1{font:800 39px 'Playfair Display',serif;color:#062e20;margin:0}.hero p{font-size:17px;margin:2px 0 0}.btn{border:0;border-radius:18px;padding:13px 22px;background:linear-gradient(100deg,#006039,#00452c);color:#fff;font:700 16px 'DM Sans';cursor:pointer;box-shadow:var(--shadow);text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:8px}.btn:hover{filter:brightness(1.08)}.btn-danger{background:#fff2f0;border:1px solid #ed2424;color:#c91919}.btn-outline{background:#fff;border:1px solid #9bb5a5;color:#153d2b}.notice{padding:12px 16px;border-radius:12px;background:#e9f5df;color:#174b25;margin:8px 0}.error{background:#fff0ed;color:#a51e1e}.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px;margin:8px 0 22px;max-width:950px}.stat{min-height:96px;border-radius:19px;background:linear-gradient(120deg,#f1f6df,#edf3e1);box-shadow:var(--shadow);display:flex;align-items:center;gap:20px;padding:16px 24px}.stat:nth-child(3){background:linear-gradient(120deg,#fff4dc,#fff8eb)}.stat-icon{width:64px;height:64px;border-radius:16px;background:#e4edc5;color:#17642c;display:grid;place-items:center;font-size:37px}.stat-label{font-weight:700;font-size:16px}.stat-number{font:700 36px 'Playfair Display',serif;color:#0a3020;line-height:1.1}.toolbar{display:flex;align-items:center;justify-content:space-between;gap:15px;margin:0 0 12px;flex-wrap:wrap}.tabs{display:flex;border:1px solid #c8d2cb;border-radius:28px;overflow:hidden;background:#fffaf5}.tabs a{padding:12px 28px;text-decoration:none;color:#101a14;font-weight:700;min-width:220px;text-align:center}.tabs a.active{background:linear-gradient(100deg,#005331,#003f29);color:white;border-radius:28px}.filters{display:flex;gap:14px;align-items:center}.filters select,.filters input{height:47px;border:1px solid #cbd5ce;border-radius:14px;background:#fffdf9;padding:0 16px;font:inherit}.filters select{min-width:155px}.filters input{width:238px}.layout{display:grid;grid-template-columns:minmax(550px,1fr) 418px;gap:16px;align-items:start}.list-card,.detail-card,.analytics-card{background:#fffaf6eF;border:1px solid #eee8df;border-radius:20px;box-shadow:var(--shadow);overflow:hidden}.table-wrap{padding:8px 10px 0;overflow-x:auto}table{width:100%;border-collapse:collapse}th{text-align:left;background:#eff2dc;padding:14px 12px;font-weight:800;white-space:nowrap}th:first-child{border-radius:10px 0 0 10px}th:last-child{border-radius:0 10px 10px 0}td{padding:13px 12px;border-bottom:1px solid #ece7df;vertical-align:middle}tbody tr{cursor:pointer}tbody tr:hover,tbody tr.selected{background:#f0f5df}.num{text-align:center;font-weight:700;width:42px}.sound-name{font-weight:700;white-space:nowrap}.play{display:inline-grid;place-items:center;width:27px;height:27px;border-radius:50%;background:#005331;color:#fff;margin-right:9px;font-size:14px}.category{display:inline-flex;align-items:center;gap:8px;padding:7px 13px;border-radius:18px;font-weight:700;white-space:nowrap}.nature{background:#e5f0d2;color:#205b27}.water{background:#dceeff;color:#064b9d}.weather{background:#e7e7ff;color:#252d70}.meditation{background:#f2e0f5;color:#63336d}.music{background:#fff0cf;color:#70420c}.ambient{background:#e9e9e9;color:#343b40}.desc{max-width:245px;line-height:1.35}.status{display:inline-flex;align-items:center;gap:7px;padding:7px 13px;border-radius:20px;background:#e3f2c9;color:#145b22;font-weight:700;white-space:nowrap}.status.inactive{background:#eee;color:#555}.actions{display:flex;gap:7px}.action{width:40px;height:37px;border:1px solid #b7c9bf;border-radius:10px;background:#fff;color:#073e29;font-size:20px;cursor:pointer}.pagination{display:flex;justify-content:space-between;align-items:center;padding:17px 18px;gap:12px;flex-wrap:wrap}.pages{display:flex;gap:7px;align-items:center}.pages a{border:1px solid #dedbd4;border-radius:10px;padding:9px 13px;text-decoration:none;color:#17231b}.pages a.current{background:#00512f;color:#fff}.pages a.disabled{opacity:.4;pointer-events:none}.detail-card{padding:0 17px 18px}.detail-head{display:flex;align-items:center;justify-content:space-between;padding:17px 0;border-bottom:1px solid #e6e1d6}.detail-head h2,.section-title{font:700 24px 'Playfair Display',serif;color:#0b3925;margin:0}.detail-head a{font-size:28px;text-decoration:none;color:#111}.detail-body{padding:14px 0}.featured{display:flex;align-items:center;gap:15px;background:#eff4dc;border-radius:14px;padding:15px;margin-bottom:15px}.featured-play{width:48px;height:48px;border:3px solid #17632b;border-radius:50%;display:grid;place-items:center;color:#17632b;font-size:24px}.featured-name{font-size:19px;font-weight:800}.featured-category{margin-top:3px;color:#294a36}.featured .status{margin-left:auto}.detail-row{display:grid;grid-template-columns:28px 118px 10px 1fr;gap:8px;align-items:start;padding:8px 0;font-size:15px}.detail-row .ico{font-size:20px;color:#07502f}.detail-row .value{font-weight:600;line-height:1.35}.detail-divider{height:1px;background:#e7e1d8;margin:13px 0}.detail-actions{display:grid;gap:10px;margin-top:17px}.detail-actions .btn{width:100%}.analytics-card{padding:18px}.analytics-card h2{font:700 24px 'Playfair Display';color:#0b3925;margin:0 0 16px}.usage-row{display:grid;grid-template-columns:160px 1fr 40px;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid #eee8df}.bar{height:12px;border-radius:20px;background:#e9eddf;overflow:hidden}.bar span{display:block;height:100%;background:linear-gradient(90deg,#78a83b,#005331);border-radius:20px}.empty{text-align:center;color:#68736b;padding:35px}.modal{display:none;position:fixed;inset:0;background:#001d16a6;z-index:20;align-items:center;justify-content:center;padding:18px}.modal.open{display:flex}.modal-card{width:min(600px,100%);background:#fffaf6;border-radius:20px;box-shadow:0 20px 60px #0004;overflow:hidden}.modal-head{display:flex;align-items:center;justify-content:space-between;padding:17px 22px;background:#eff3dc}.modal-head h2{font:700 24px 'Playfair Display';margin:0;color:var(--green)}.modal-head button{font-size:27px;border:0;background:none;cursor:pointer}.modal-body{padding:20px 22px;display:grid;grid-template-columns:1fr 1fr;gap:14px}.field{display:flex;flex-direction:column;gap:6px}.field.full{grid-column:1/-1}.field label{font-weight:700}.field input,.field select,.field textarea{border:1px solid #cbd5ce;border-radius:10px;padding:11px;font:inherit;background:#fff}.field textarea{min-height:90px;resize:vertical}.modal-actions{display:flex;justify-content:flex-end;gap:10px;padding:0 22px 20px}.mobile-menu{display:none}
@media(max-width:1250px){.layout{grid-template-columns:minmax(0,1fr) 360px}.stats{max-width:none}.tabs a{min-width:170px;padding:11px 18px}}
@media(max-width:1000px){.sidebar{width:78px;padding:12px 7px}.brand-name,.brand-sub,.portal{display:none}.brand{padding:8px 0 25px}.brand-mark{font-size:30px}.nav a{justify-content:center;padding:13px 4px;font-size:0}.nav a span{font-size:22px}.logout{font-size:0;margin: auto 0 5px}.main{margin-left:78px}.layout{grid-template-columns:1fr}.detail-card{max-width:none}.hero h1{font-size:32px}}
@media(max-width:650px){.topbar{height:60px;padding:0 12px;gap:10px}.global-search{width:65%;font-size:12px}.content{padding:12px 9px}.hero{align-items:flex-start;flex-direction:column}.hero h1{font-size:27px}.hero p{font-size:13px}.hero-icon{font-size:32px}.stats{grid-template-columns:1fr;gap:8px}.stat{min-height:76px;padding:10px 14px}.stat-icon{width:45px;height:45px;font-size:25px}.stat-number{font-size:27px}.toolbar{align-items:stretch}.tabs{width:100%}.tabs a{min-width:0;flex:1;padding:11px 6px;font-size:13px}.filters{width:100%;display:grid;grid-template-columns:1fr 1fr}.filters input{width:100%;grid-column:1/-1}.filters select{min-width:0;width:100%}.usage-row{grid-template-columns:115px 1fr 28px;font-size:12px}.detail-row{grid-template-columns:25px 100px 8px 1fr}.modal-body{grid-template-columns:1fr}.field.full{grid-column:auto}}
</style>
</head>
<body>
<div class="app">
<aside class="sidebar">
    <div class="brand"><div class="brand-mark">♧</div><div class="brand-name">AURA</div><div class="brand-sub">— WELLNESS &amp; SPA —</div><div class="portal">Admin Portal</div></div>
    <nav class="nav">
        <a href="admin-dashboard.php"><span>⌂</span>Dashboard</a>
        <a href="admin-appointments.php"><span>▦</span>Appointments</a>
        <a href="admin-customers.php"><span>♧</span>Customers</a>
        <a href="admin-rooms.php"><span>▱</span>Rooms &amp; Services</a>
        <a href="admin-therapists.php"><span>♙</span>Therapists</a>
        <a class="active" href="admin-soundscapes.php"><span>♫</span>Spa Soundscapes</a>
        <a href="admin-reports.php"><span>▥</span>Reports &amp; Analytics</a>
        <a href="admin-settings.php"><span>⚙</span>System Settings</a>
    </nav>
    <a class="logout" href="admin-logout.php">⇥ &nbsp; Log Out</a>
</aside>
<main class="main">
<header class="topbar"><input class="global-search" id="globalSearch" type="search" placeholder="⌕  Search soundscape, category, or description..."><span style="font-size:23px">♧</span><span class="top-user">● &nbsp;<?= e($adminName) ?>⌄</span></header>
<div class="content">
    <section class="hero"><div><div class="hero-title"><span class="hero-icon">♫</span><h1>Spa Soundscape Management</h1></div><p>Manage, add, and update the spa soundscape options available for customer appointments.</p></div><button class="btn" type="button" onclick="openSoundscapeModal()">＋ &nbsp; Add Soundscape</button></section>
    <?php if ($notice): ?><div class="notice"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>
    <section class="stats">
        <div class="stat"><div class="stat-icon">♫</div><div><div class="stat-label">Total Soundscapes</div><div class="stat-number"><?= $totalSoundscapes ?></div></div></div>
        <div class="stat"><div class="stat-icon">✓</div><div><div class="stat-label">Active</div><div class="stat-number"><?= $activeCount ?></div></div></div>
        <div class="stat"><div class="stat-icon">Ⅱ</div><div><div class="stat-label">Inactive</div><div class="stat-number"><?= $inactiveCount ?></div></div></div>
    </section>
    <section class="toolbar">
        <div class="tabs"><a class="<?= $view==='list'?'active':'' ?>" href="<?= e(soundscapeLink(1,'list',$search,$statusFilter,$selectedId)) ?>">☷ &nbsp; Soundscape List</a><a class="<?= $view==='analytics'?'active':'' ?>" href="<?= e(soundscapeLink(1,'analytics',$search,$statusFilter,$selectedId)) ?>">▥ &nbsp; Usage Analytics</a></div>
        <form class="filters" method="get"><input type="hidden" name="view" value="<?= e($view) ?>"><select name="status" aria-label="Filter by status"><option value="all" <?= $statusFilter==='all'?'selected':'' ?>>All Status</option><option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option><option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option></select><input type="search" name="q" value="<?= e($search) ?>" placeholder="⌕  Search soundscape..."></form>
    </section>
    <section class="layout">
        <div class="list-card">
        <?php if ($view==='list'): ?>
            <div class="table-wrap"><table><thead><tr><th class="num">#</th><th>Soundscape Name</th><th>Category</th><th>Description</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php foreach($soundscapes as $index=>$sc): $cls=categoryClass($sc['category']); $payload=['soundscape_id'=>(int)$sc['soundscape_id'],'soundscape_name'=>$sc['soundscape_name'],'category'=>$sc['category'],'description'=>$sc['description'],'spotify_playlist_url'=>$sc['spotify_playlist_url'],'spotify_enabled'=>(int)$sc['spotify_enabled'],'default_volume'=>$sc['default_volume'],'duration_mode'=>$sc['duration_mode']]; ?>
                <tr class="<?= (int)$sc['soundscape_id']===$selectedId?'selected':'' ?>" onclick="location.href='<?= e(soundscapeLink($page,'list',$search,$statusFilter,(int)$sc['soundscape_id'])) ?>'"><td class="num"><?= $offset+$index+1 ?></td><td class="sound-name"><span class="play">▶</span><?= e($sc['soundscape_name']) ?></td><td><span class="category <?= e($cls) ?>"><?= e(categoryIcon($sc['category'])) ?> &nbsp;<?= e($sc['category']) ?></span></td><td class="desc"><?= e($sc['description']) ?></td><td><span class="status <?= (int)$sc['active']?'':'inactive' ?>"><?= (int)$sc['active']?'● Active':'Ⅱ Inactive' ?></span></td><td onclick="event.stopPropagation()"><div class="actions"><button class="action" title="Edit" type="button" onclick='editSoundscape(<?= json_encode($payload,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>)'>✎</button><button class="action" title="More options" type="button" onclick="location.href='<?= e(soundscapeLink($page,'list',$search,$statusFilter,(int)$sc['soundscape_id'])) ?>'">•••</button></div></td></tr>
            <?php endforeach; ?>
            <?php if (!$soundscapes): ?><tr><td colspan="6" class="empty">No soundscapes found.</td></tr><?php endif; ?>
            </tbody></table></div>
            <div class="pagination"><span>Showing <?= $totalFiltered?(($page-1)*$perPage+1):0 ?>–<?= min($page*$perPage,$totalFiltered) ?> of <?= $totalFiltered ?> soundscapes</span><div class="pages"><a class="<?= $page<=1?'disabled':'' ?>" href="<?= e(soundscapeLink(max(1,$page-1),'list',$search,$statusFilter,$selectedId)) ?>">‹</a><?php for($i=1;$i<=$totalPages;$i++): ?><a class="<?= $i===$page?'current':'' ?>" href="<?= e(soundscapeLink($i,'list',$search,$statusFilter,$selectedId)) ?>"><?= $i ?></a><?php endfor; ?><a class="<?= $page>=$totalPages?'disabled':'' ?>" href="<?= e(soundscapeLink(min($totalPages,$page+1),'list',$search,$statusFilter,$selectedId)) ?>">›</a></div></div>
        <?php else: ?>
            <div class="analytics-card"><h2>Soundscape Usage Analytics</h2><p style="color:#66736a;margin-top:-8px">Selections recorded in customer appointment preferences.</p><?php if (!$usageRows): ?><div class="empty">No soundscape usage has been recorded yet.</div><?php else: foreach($usageRows as $u): $pct=$totalUses?round(((int)$u['usage_count']/$totalUses)*100):0; ?><div class="usage-row"><strong><?= e($u['soundscape_type']) ?></strong><div class="bar"><span style="width:<?= $pct ?>%"></span></div><strong><?= (int)$u['usage_count'] ?></strong></div><?php endforeach; endif; ?><div class="detail-divider"></div><strong>Total recorded selections: <?= $totalUses ?></strong></div>
        <?php endif; ?>
        </div>
        <aside class="detail-card"><div class="detail-head"><h2>♫ &nbsp; Soundscape Details</h2><a href="admin-soundscapes.php?view=<?= e($view) ?>" title="Close details">×</a></div>
        <?php if ($selected): $selectedUsage=$usageMap[$selected['soundscape_name']]??0; ?>
            <div class="detail-body">
                <div class="featured"><div class="featured-play">▶</div><div><div class="featured-name"><?= e($selected['soundscape_name']) ?></div><div class="featured-category"><?= e($selected['category']) ?></div></div><span class="status <?= (int)$selected['active']?'':'inactive' ?>"><?= (int)$selected['active']?'● Active':'Ⅱ Inactive' ?></span></div>
                <div class="detail-row"><span class="ico">❀</span><strong>Category</strong><span>:</span><span class="value"><?= e($selected['category']) ?></span></div>
                <div class="detail-row"><span class="ico">▤</span><strong>Description</strong><span>:</span><span class="value"><?= e($selected['description'] ?: 'No description provided.') ?></span></div>
                <div class="detail-row"><span class="ico">◖))</span><strong>Default Volume</strong><span>:</span><span class="value"><?= e($selected['default_volume']) ?></span></div>
                <div class="detail-row"><span class="ico">♫</span><strong>Spotify</strong><span>:</span><span class="value"><?= (int)$selected['spotify_enabled'] && !empty($selected['spotify_playlist_id']) ? 'Enabled — track connected' : 'Not connected / disabled' ?></span></div>
                <div class="detail-row"><span class="ico">◷</span><strong>Duration</strong><span>:</span><span class="value"><?= e($selected['duration_mode']) ?></span></div>
                <div class="detail-row"><span class="ico">▦</span><strong>Date Added</strong><span>:</span><span class="value"><?= e(date('M d, Y',strtotime($selected['created_at']))) ?></span></div>
                <div class="detail-row"><span class="ico">⟳</span><strong>Last Updated</strong><span>:</span><span class="value"><?= e(date('M d, Y',strtotime($selected['updated_at']))) ?></span></div>
                <div class="detail-divider"></div>
                <div class="detail-row"><span class="ico">▥</span><strong>Appointment Uses</strong><span>:</span><span class="value"><?= $selectedUsage ?> recorded selection<?= $selectedUsage===1?'':'s' ?></span></div>
                <div class="detail-actions"><button class="btn" type="button" onclick='editSoundscape(<?= json_encode(['soundscape_id'=>(int)$selected['soundscape_id'],'soundscape_name'=>$selected['soundscape_name'],'category'=>$selected['category'],'description'=>$selected['description'],'spotify_playlist_url'=>$selected['spotify_playlist_url'],'spotify_enabled'=>(int)$selected['spotify_enabled'],'default_volume'=>$selected['default_volume'],'duration_mode'=>$selected['duration_mode']],JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>'>✎ &nbsp; Edit Soundscape</button><form method="post" onsubmit="return confirm('<?= (int)$selected['active']?'Deactivate':'Activate' ?> this soundscape? Existing appointment preference records will be preserved.')"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="toggle_soundscape"><input type="hidden" name="soundscape_id" value="<?= (int)$selected['soundscape_id'] ?>"><button class="btn btn-danger" type="submit">▤ &nbsp; <?= (int)$selected['active']?'Deactivate':'Activate' ?></button></form><form method="post" onsubmit="return confirm('Delete this soundscape? Existing appointment history will remain.')"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="delete_soundscape"><input type="hidden" name="soundscape_id" value="<?= (int)$selected['soundscape_id'] ?>"><button class="btn btn-outline" type="submit">Delete Soundscape</button></form></div>
            </div>
        <?php else: ?><div class="empty">Select a soundscape to view its details.</div><?php endif; ?></aside>
    </section>
</div></main></div>
<div class="modal" id="soundscapeModal" role="dialog" aria-modal="true" aria-labelledby="soundscapeModalTitle"><div class="modal-card"><div class="modal-head"><h2 id="soundscapeModalTitle">Add Soundscape</h2><button type="button" onclick="closeSoundscapeModal()">×</button></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="save_soundscape"><input type="hidden" name="soundscape_id" id="soundscape_id" value="0"><div class="modal-body"><div class="field full"><label for="soundscape_name">Soundscape Name *</label><input id="soundscape_name" name="soundscape_name" maxlength="120" required placeholder="Enter soundscape name"></div><div class="field"><label for="category">Category *</label><select id="category" name="category" required><option>Nature</option><option>Water</option><option>Weather</option><option>Meditation</option><option>Music</option><option>Ambient</option></select></div><div class="field"><label for="default_volume">Default Volume</label><select id="default_volume" name="default_volume"><option>Low</option><option selected>Medium</option><option>High</option></select></div><div class="field full"><label for="duration_mode">Duration</label><select id="duration_mode" name="duration_mode"><option>Continuous (Loop)</option><option>Fixed Duration</option></select></div><div class="field full"><label for="description">Description</label><textarea id="description" name="description" maxlength="2000" placeholder="Describe the soundscape..."></textarea></div><div class="field full"><label for="spotify_playlist_url">Spotify Track URL</label><input type="url" id="spotify_playlist_url" name="spotify_playlist_url" maxlength="500" placeholder="https://open.spotify.com/track/..."><small>Paste the link to one song copied from Spotify.</small></div><div class="field full"><label><input type="checkbox" id="spotify_enabled" name="spotify_enabled" value="1"> Enable Spotify track for customers</label></div></div><div class="modal-actions"><button class="btn btn-outline" type="button" onclick="closeSoundscapeModal()">Cancel</button><button class="btn" type="submit">Save Soundscape</button></div></form></div></div>
<script>
function openSoundscapeModal(){document.getElementById('soundscapeModalTitle').textContent='Add Soundscape';document.getElementById('soundscape_id').value='0';document.getElementById('soundscape_name').value='';document.getElementById('category').value='Nature';document.getElementById('default_volume').value='Medium';document.getElementById('duration_mode').value='Continuous (Loop)';document.getElementById('description').value='';document.getElementById('spotify_playlist_url').value='';document.getElementById('spotify_enabled').checked=false;document.getElementById('soundscapeModal').classList.add('open');}
function editSoundscape(data){document.getElementById('soundscapeModalTitle').textContent='Edit Soundscape';document.getElementById('soundscape_id').value=data.soundscape_id;document.getElementById('soundscape_name').value=data.soundscape_name||'';document.getElementById('category').value=data.category||'Ambient';document.getElementById('default_volume').value=data.default_volume||'Medium';document.getElementById('duration_mode').value=data.duration_mode||'Continuous (Loop)';document.getElementById('description').value=data.description||'';document.getElementById('spotify_playlist_url').value=data.spotify_playlist_url||'';document.getElementById('spotify_enabled').checked=Number(data.spotify_enabled)===1;document.getElementById('soundscapeModal').classList.add('open');}
function closeSoundscapeModal(){document.getElementById('soundscapeModal').classList.remove('open');}
document.getElementById('soundscapeModal').addEventListener('click',e=>{if(e.target.id==='soundscapeModal')closeSoundscapeModal();});document.addEventListener('keydown',e=>{if(e.key==='Escape')closeSoundscapeModal();});
document.getElementById('globalSearch').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();location.href='admin-soundscapes.php?q='+encodeURIComponent(e.target.value.trim());}});
</script>
</body></html>
