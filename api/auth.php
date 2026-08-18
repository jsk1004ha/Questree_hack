<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$userFile = '../data/users.json';

if (!file_exists('../data')) {
    mkdir('../data', 0777, true);
}

function setSessionCookie(string $token): void {
    $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
    setcookie('questree_session', $token, [
        'expires' => time() + 60 * 60 * 24 * 30,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function requestSessionToken(): string {
    return trim((string)($_POST['session_token'] ?? $_COOKIE['questree_session'] ?? ''));
}

function loadUsers(string $path): array {
    $fp = fopen($path, 'c+');
    if (!$fp) return [];

    $users = [];
    if (flock($fp, LOCK_SH)) {
        rewind($fp);
        $content = stream_get_contents($fp);
        $users = json_decode($content !== '' ? $content : '{}', true) ?? [];
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return $users;
}

function updateUser(string $path, callable $callback) {
    $fp = fopen($path, 'c+');
    if (!$fp) return false;

    if (flock($fp, LOCK_EX)) {
        rewind($fp);
        $content = stream_get_contents($fp);
        $users = json_decode($content !== '' ? $content : '{}', true) ?? [];
        $result = $callback($users);

        if ($result !== false) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($users, JSON_UNESCAPED_UNICODE));
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        return $result;
    }

    fclose($fp);
    return false;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$action = $_POST['action'] ?? '';
$id = trim((string)($_POST['id'] ?? ''));

if ($action === 'register') {
    $pw = trim((string)($_POST['pw'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    if (!$id || !$pw || !$name) {
        echo json_encode(['success' => false, 'message' => '모든 필드를 입력해주세요.']);
        exit;
    }

    $res = updateUser($userFile, function (&$users) use ($id, $pw, $name) {
        if (isset($users[$id])) return ['error' => '이미 존재하는 아이디입니다.'];

        $sessionToken = bin2hex(random_bytes(32));
        $users[$id] = [
            'name' => $name,
            'pw' => password_hash($pw, PASSWORD_DEFAULT),
            'session_token' => $sessionToken,
            'joined_at' => date('Y-m-d H:i:s'),
            'last_activity' => time(),
            'pvp_stats' => ['wins' => 0, 'losses' => 0],
        ];
        return ['success' => true, 'session_token' => $sessionToken];
    });

    if (isset($res['error'])) {
        echo json_encode(['success' => false, 'message' => $res['error']]);
    } elseif (!is_array($res) || empty($res['success'])) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => '계정을 저장하지 못했습니다.']);
    } else {
        setSessionCookie($res['session_token']);
        echo json_encode($res);
    }
    exit;
}

if ($action === 'login') {
    $pw = trim((string)($_POST['pw'] ?? ''));
    if (!$id || !$pw) {
        echo json_encode(['success' => false, 'message' => '아이디와 비밀번호를 입력해주세요.']);
        exit;
    }

    $forceLogin = isset($_POST['force']) && $_POST['force'] === 'true';
    $res = updateUser($userFile, function (&$users) use ($id, $pw, $forceLogin) {
        if (!isset($users[$id])) return ['error' => '존재하지 않는 아이디입니다.'];
        if (is_string($users[$id])) return ['error' => '구버전 계정입니다. 재가입해주세요.'];
        if (!password_verify($pw, (string)($users[$id]['pw'] ?? ''))) {
            return ['error' => '비밀번호가 일치하지 않습니다.'];
        }

        $lastActivity = (int)($users[$id]['last_activity'] ?? 0);
        if (!$forceLogin && (time() - $lastActivity) < 10) {
            return ['duplicate' => true, 'message' => '이미 다른 기기에서 로그인 중입니다. 강제 로그인하시겠습니까?'];
        }

        $sessionToken = bin2hex(random_bytes(32));
        $users[$id]['session_token'] = $sessionToken;
        $users[$id]['last_activity'] = time();

        return [
            'success' => true,
            'name' => $users[$id]['name'],
            'avatar' => $users[$id]['avatar'] ?? '',
            'achievements' => $users[$id]['achievements'] ?? [],
            'pvp_stats' => $users[$id]['pvp_stats'] ?? ['wins' => 0, 'losses' => 0],
            'session_token' => $sessionToken,
        ];
    });

    if (isset($res['error'])) {
        echo json_encode(['success' => false, 'message' => $res['error']]);
    } elseif (isset($res['duplicate'])) {
        echo json_encode(['success' => false, 'duplicate' => true, 'message' => $res['message']]);
    } elseif (!is_array($res) || empty($res['success'])) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => '로그인 상태를 저장하지 못했습니다.']);
    } else {
        setSessionCookie($res['session_token']);
        echo json_encode($res);
    }
    exit;
}

if ($action === 'validate_session') {
    $token = requestSessionToken();
    $users = loadUsers($userFile);
    $stored = isset($users[$id]) && is_array($users[$id])
        ? (string)($users[$id]['session_token'] ?? '')
        : '';
    $isValid = $token !== '' && $stored !== '' && hash_equals($stored, $token);

    if ($isValid) {
        $last = (int)($users[$id]['last_activity'] ?? 0);
        if (time() - $last > 60) {
            updateUser($userFile, function (&$currentUsers) use ($id, $token) {
                $current = (string)($currentUsers[$id]['session_token'] ?? '');
                if ($current === '' || !hash_equals($current, $token)) return false;
                $currentUsers[$id]['last_activity'] = time();
                return true;
            });
        }
    }

    echo json_encode(['valid' => $isValid]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid action']);
?>
