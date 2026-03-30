<?php
session_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

define('DATA_DIR', __DIR__ . '/data/');
define('UPLOADS_DIR', __DIR__ . '/uploads/');
define('ADMIN_NAME', 'LA7ZA');
define('ADMIN_PASSWORD', '2011');
define('MAX_PHOTOS_PER_USER', 3);
define('MAX_VIDEOS_PER_USER', 3);
define('MAX_VIDEO_DURATION', 10);

// Create directories
foreach ([DATA_DIR, UPLOADS_DIR . 'photos/', UPLOADS_DIR . 'videos/', UPLOADS_DIR . 'avatars/'] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

function readJSON($file, $default = []) {
    $path = DATA_DIR . $file;
    if (!file_exists($path)) return $default;
    $data = json_decode(file_get_contents($path), true);
    return $data ?? $default;
}

function writeJSON($file, $data) {
    file_put_contents(DATA_DIR . $file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function getMessages() {
    $msgs = readJSON('messages.json', []);
    // Keep only last 200 messages
    if (count($msgs) > 200) $msgs = array_slice($msgs, -200);
    return $msgs;
}

function getUsers() { return readJSON('users.json', []); }
function getBanned() { return readJSON('banned.json', []); }

function isUserBanned($username, $ip) {
    $banned = getBanned();
    $now = time();
    foreach ($banned as $ban) {
        if (($ban['username'] === $username || $ban['ip'] === $ip)) {
            if ($ban['type'] === 'permanent') return ['banned' => true, 'reason' => 'permanent'];
            if ($ban['type'] === 'temp' && $ban['until'] > $now) {
                return ['banned' => true, 'reason' => 'temp', 'until' => $ban['until']];
            }
        }
    }
    return ['banned' => false];
}

function cleanOldData() {
    // Remove users inactive > 30 seconds
    $users = getUsers();
    $now = time();
    $updated = [];
    foreach ($users as $u) {
        if ($now - $u['last_seen'] < 30) $updated[] = $u;
    }
    writeJSON('users.json', $updated);
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

switch ($action) {

    // ─── JOIN ───
    case 'join':
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (empty($username)) { echo json_encode(['success' => false, 'error' => 'اكتب اسمك']); exit; }
        if (strlen($username) > 20) { echo json_encode(['success' => false, 'error' => 'الاسم طويل جداً']); exit; }

        // Admin check
        $isAdmin = false;
        if (strtoupper($username) === strtoupper(ADMIN_NAME)) {
            if ($password !== ADMIN_PASSWORD) {
                echo json_encode(['success' => false, 'error' => 'كلمة السر غلط! اسم LA7ZA محجوز للادمن']);
                exit;
            }
            $isAdmin = true;
            $username = ADMIN_NAME;
        }

        // Check ban
        $banStatus = isUserBanned($username, $ip);
        if ($banStatus['banned']) {
            $msg = $banStatus['reason'] === 'permanent' ? 'أنت محظور نهائياً من الشات' : 'أنت محظور مؤقتاً حتى ' . date('H:i', $banStatus['until']);
            echo json_encode(['success' => false, 'error' => $msg]);
            exit;
        }

        // Handle avatar upload
        $avatarUrl = '';
        if (!empty($_FILES['avatar']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
                $fname = 'av_' . md5($username . time()) . '.' . $ext;
                move_uploaded_file($_FILES['avatar']['tmp_name'], UPLOADS_DIR . 'avatars/' . $fname);
                $avatarUrl = 'uploads/avatars/' . $fname;
            }
        }

        $sessionId = md5($username . $ip . time() . rand());
        $_SESSION['username'] = $username;
        $_SESSION['is_admin'] = $isAdmin;
        $_SESSION['session_id'] = $sessionId;
        $_SESSION['ip'] = $ip;

        // Update users list
        $users = getUsers();
        // Remove old entry for same username
        $users = array_filter($users, fn($u) => $u['username'] !== $username);
        $users = array_values($users);
        $users[] = [
            'username' => $username,
            'avatar' => $avatarUrl,
            'is_admin' => $isAdmin,
            'last_seen' => time(),
            'session_id' => $sessionId,
            'ip' => $ip,
            'photos_sent' => 0,
            'videos_sent' => 0
        ];
        writeJSON('users.json', $users);

        echo json_encode(['success' => true, 'username' => $username, 'is_admin' => $isAdmin, 'avatar' => $avatarUrl, 'session_id' => $sessionId]);
        break;

    // ─── HEARTBEAT ───
    case 'heartbeat':
        $sessionId = $_POST['session_id'] ?? '';
        $users = getUsers();
        foreach ($users as &$u) {
            if ($u['session_id'] === $sessionId) {
                $u['last_seen'] = time();
                break;
            }
        }
        writeJSON('users.json', $users);
        cleanOldData();
        $activeUsers = array_values(array_filter(getUsers(), fn($u) => time() - $u['last_seen'] < 30));
        echo json_encode(['success' => true, 'online_count' => count($activeUsers)]);
        break;

    // ─── GET MESSAGES ───
    case 'get_messages':
        $since = (int)($_GET['since'] ?? 0);
        $msgs = getMessages();
        $new = array_filter($msgs, fn($m) => $m['id'] > $since);
        $activeUsers = array_values(array_filter(getUsers(), fn($u) => time() - $u['last_seen'] < 30));
        echo json_encode(['success' => true, 'messages' => array_values($new), 'online' => count($activeUsers), 'users' => $activeUsers]);
        break;

    // ─── SEND MESSAGE ───
    case 'send_message':
        $sessionId = $_POST['session_id'] ?? '';
        $text = trim($_POST['text'] ?? '');
        $username = $_SESSION['username'] ?? '';

        if (empty($username) || empty($sessionId)) { echo json_encode(['success' => false, 'error' => 'غير مسجل']); exit; }

        $banStatus = isUserBanned($username, $ip);
        if ($banStatus['banned']) { echo json_encode(['success' => false, 'error' => 'أنت محظور']); exit; }

        if (empty($text) && empty($_FILES['media']['tmp_name'])) { echo json_encode(['success' => false, 'error' => 'الرسالة فارغة']); exit; }

        $users = getUsers();
        $currentUser = null;
        foreach ($users as $u) {
            if ($u['session_id'] === $sessionId) { $currentUser = $u; break; }
        }
        if (!$currentUser) { echo json_encode(['success' => false, 'error' => 'جلسة منتهية']); exit; }

        $isAdmin = $currentUser['is_admin'] ?? false;
        $mediaUrl = '';
        $mediaType = '';

        // Handle media upload
        if (!empty($_FILES['media']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['media']['name'], PATHINFO_EXTENSION));
            $isPhoto = in_array($ext, ['jpg','jpeg','png','gif','webp']);
            $isVideo = in_array($ext, ['mp4','webm','mov']);

            if (!$isAdmin) {
                if ($isPhoto && ($currentUser['photos_sent'] ?? 0) >= MAX_PHOTOS_PER_USER) {
                    echo json_encode(['success' => false, 'error' => 'وصلت للحد الأقصى (3 صور)']); exit;
                }
                if ($isVideo && ($currentUser['videos_sent'] ?? 0) >= MAX_VIDEOS_PER_USER) {
                    echo json_encode(['success' => false, 'error' => 'وصلت للحد الأقصى (3 فيديوهات)']); exit;
                }
            }

            if ($isPhoto) {
                $fname = 'ph_' . md5(time() . rand()) . '.' . $ext;
                move_uploaded_file($_FILES['media']['tmp_name'], UPLOADS_DIR . 'photos/' . $fname);
                $mediaUrl = 'uploads/photos/' . $fname;
                $mediaType = 'photo';
                // Update counter
                foreach ($users as &$u) {
                    if ($u['session_id'] === $sessionId) { $u['photos_sent'] = ($u['photos_sent'] ?? 0) + 1; break; }
                }
                writeJSON('users.json', $users);
            } elseif ($isVideo) {
                $fname = 'vd_' . md5(time() . rand()) . '.' . $ext;
                move_uploaded_file($_FILES['media']['tmp_name'], UPLOADS_DIR . 'videos/' . $fname);
                $mediaUrl = 'uploads/videos/' . $fname;
                $mediaType = 'video';
                foreach ($users as &$u) {
                    if ($u['session_id'] === $sessionId) { $u['videos_sent'] = ($u['videos_sent'] ?? 0) + 1; break; }
                }
                writeJSON('users.json', $users);
            }
        }

        $msgs = getMessages();
        $newId = count($msgs) > 0 ? max(array_column($msgs, 'id')) + 1 : 1;
        $newMsg = [
            'id' => $newId,
            'username' => $username,
            'avatar' => $currentUser['avatar'] ?? '',
            'is_admin' => $isAdmin,
            'text' => htmlspecialchars($text),
            'media_url' => $mediaUrl,
            'media_type' => $mediaType,
            'time' => date('H:i'),
            'timestamp' => time()
        ];
        $msgs[] = $newMsg;
        writeJSON('messages.json', $msgs);

        echo json_encode(['success' => true, 'message' => $newMsg]);
        break;

    // ─── DELETE MESSAGE (Admin only) ───
    case 'delete_message':
        $sessionId = $_POST['session_id'] ?? '';
        $msgId = (int)($_POST['msg_id'] ?? 0);
        $username = $_SESSION['username'] ?? '';

        if ($username !== ADMIN_NAME) { echo json_encode(['success' => false, 'error' => 'ممنوع']); exit; }

        $msgs = getMessages();
        $msgs = array_filter($msgs, fn($m) => $m['id'] !== $msgId);
        writeJSON('messages.json', array_values($msgs));
        echo json_encode(['success' => true]);
        break;

    // ─── BAN USER (Admin only) ───
    case 'ban_user':
        $sessionId = $_POST['session_id'] ?? '';
        $targetUsername = trim($_POST['target'] ?? '');
        $banType = $_POST['ban_type'] ?? 'temp'; // temp or permanent
        $duration = (int)($_POST['duration'] ?? 60); // minutes for temp
        $username = $_SESSION['username'] ?? '';

        if ($username !== ADMIN_NAME) { echo json_encode(['success' => false, 'error' => 'ممنوع']); exit; }
        if (empty($targetUsername)) { echo json_encode(['success' => false, 'error' => 'اختر مستخدم']); exit; }

        $users = getUsers();
        $targetUser = null;
        foreach ($users as $u) {
            if ($u['username'] === $targetUsername) { $targetUser = $u; break; }
        }

        $banned = getBanned();
        $ban = [
            'username' => $targetUsername,
            'ip' => $targetUser['ip'] ?? '',
            'type' => $banType,
            'until' => $banType === 'temp' ? time() + ($duration * 60) : 0,
            'by' => ADMIN_NAME,
            'at' => time()
        ];
        $banned[] = $ban;
        writeJSON('banned.json', $banned);

        // Remove user from active users
        $users = array_filter($users, fn($u) => $u['username'] !== $targetUsername);
        writeJSON('users.json', array_values($users));

        echo json_encode(['success' => true]);
        break;

    // ─── GET ONLINE USERS ───
    case 'get_users':
        cleanOldData();
        $activeUsers = array_values(array_filter(getUsers(), fn($u) => time() - $u['last_seen'] < 30));
        echo json_encode(['success' => true, 'users' => $activeUsers, 'count' => count($activeUsers)]);
        break;

    // ─── LEAVE ───
    case 'leave':
        $sessionId = $_POST['session_id'] ?? '';
        $users = getUsers();
        $users = array_filter($users, fn($u) => $u['session_id'] !== $sessionId);
        writeJSON('users.json', array_values($users));
        session_destroy();
        echo json_encode(['success' => true]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'action غير معروف']);
}
