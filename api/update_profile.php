<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$userFile = '../data/users.json';
$rankFile = '../data/rankings.json';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$id = trim((string)($_POST['id'] ?? ''));
$sessionToken = trim((string)($_POST['session_token'] ?? $_COOKIE['questree_session'] ?? ''));
$newName = trim((string)($_POST['new_name'] ?? ''));
$newAvatar = trim((string)($_POST['avatar'] ?? ''));

if ($id === '' || $sessionToken === '') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required']);
    exit;
}
if (!file_exists($userFile)) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'No users found']);
    exit;
}
if ($newName === '' && $newAvatar === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No profile change supplied']);
    exit;
}
if ($newName !== '') {
    $nameLength = function_exists('mb_strlen') ? mb_strlen($newName, 'UTF-8') : strlen($newName);
    if ($nameLength < 1 || $nameLength > 30) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Name must be 1-30 characters']);
        exit;
    }
}
if ($newAvatar !== '') {
    $avatarLength = function_exists('mb_strlen') ? mb_strlen($newAvatar, 'UTF-8') : strlen($newAvatar);
    if ($avatarLength > 8) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Avatar value is too long']);
        exit;
    }
}

$fp = fopen($userFile, 'c+');
if (!$fp || !flock($fp, LOCK_EX)) {
    if ($fp) fclose($fp);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to lock user data']);
    exit;
}

rewind($fp);
$content = stream_get_contents($fp);
$users = json_decode($content !== '' ? $content : '{}', true) ?? [];
if (!isset($users[$id]) || !is_array($users[$id])) {
    flock($fp, LOCK_UN);
    fclose($fp);
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'User not found']);
    exit;
}

$storedToken = (string)($users[$id]['session_token'] ?? '');
if ($storedToken === '' || !hash_equals($storedToken, $sessionToken)) {
    flock($fp, LOCK_UN);
    fclose($fp);
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid session']);
    exit;
}

$oldName = (string)($users[$id]['name'] ?? '');
if ($newName !== '') $users[$id]['name'] = $newName;
if ($newAvatar !== '') $users[$id]['avatar'] = $newAvatar;
$users[$id]['last_activity'] = time();

ftruncate($fp, 0);
rewind($fp);
$written = fwrite($fp, json_encode($users, JSON_UNESCAPED_UNICODE));
fflush($fp);
flock($fp, LOCK_UN);
fclose($fp);

if ($written === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to write user data']);
    exit;
}

if ($newName !== '' && $oldName !== $newName && file_exists($rankFile)) {
    $rankFp = fopen($rankFile, 'c+');
    if ($rankFp && flock($rankFp, LOCK_EX)) {
        rewind($rankFp);
        $rankContent = stream_get_contents($rankFp);
        $rankings = json_decode($rankContent !== '' ? $rankContent : '{}', true) ?? [];
        $changed = false;
        foreach ($rankings as &$list) {
            if (!is_array($list)) continue;
            foreach ($list as &$row) {
                if (($row['name'] ?? null) === $oldName) {
                    $row['name'] = $newName;
                    $changed = true;
                }
            }
            unset($row);
        }
        unset($list);
        if ($changed) {
            ftruncate($rankFp, 0);
            rewind($rankFp);
            fwrite($rankFp, json_encode($rankings, JSON_UNESCAPED_UNICODE));
            fflush($rankFp);
        }
        flock($rankFp, LOCK_UN);
        fclose($rankFp);
    } elseif ($rankFp) {
        fclose($rankFp);
    }
}

echo json_encode([
    'success' => true,
    'message' => 'Profile updated',
    'name' => $users[$id]['name'] ?? '',
    'avatar' => $users[$id]['avatar'] ?? '',
]);
?>
