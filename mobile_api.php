<?php
/**
 * mobile_api.php — Local-Only Authenticated Mobile API Gateway for MShare Flutter APK.
 *
 * Strictly bound to the local Wi-Fi/LAN subnet (`isLocalLanClient()`).
 * Exempted cleanly in `/var/www/html/ci_guard.php` (via `mobile_api.php` URI check)
 * and enforces its own master-password pairing (`wish2026`) -> persistent SHA-256
 * mobile device tokens stored in `/var/www/html/mshare/data/mobile_tokens.json`.
 */

require_once '/var/www/html/mobile_cloud_guard.php';
require_once '/var/www/html/gateway_qr_lib.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$DATA_DIR = __DIR__ . '/data';
$DB_FILE = $DATA_DIR . '/db.json';
$DB_LOCK = $DATA_DIR . '/db.json.lock';
$UPLOADS_DIR = $DATA_DIR . '/uploads';
$CHUNKS_DIR = $DATA_DIR . '/chunks';
$TOKENS_FILE = $DATA_DIR . '/mobile_tokens.json';

foreach ([$DATA_DIR, $UPLOADS_DIR, $CHUNKS_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

function getMasterPassword(): string {
    if (function_exists('gwQrMasterPassword')) {
        $pw = gwQrMasterPassword();
        if ($pw !== '') return $pw;
    }
    $envVal = getenv('GATEWAY_MASTER_PASSWORD');
    if (is_string($envVal) && trim($envVal) !== '') {
        return trim($envVal);
    }
    foreach (['/etc/mphatic-gateway.env', '/home/mphatic/.config/mphatic-gateway/gateway.env', '/var/www/html/.env'] as $envPath) {
        if (!is_readable($envPath)) continue;
        foreach ((array)@file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, 'GATEWAY_MASTER_PASSWORD=') === 0) {
                $val = trim(substr($line, strlen('GATEWAY_MASTER_PASSWORD=')), " \t\n\r\0\x0B\"'");
                if ($val !== '') return $val;
            }
        }
    }
    $guardPath = '/var/www/html/ci_guard.php';
    if (is_file($guardPath)) {
        $src = @file_get_contents($guardPath);
        if (is_string($src) && preg_match("/\\\$MASTER_PASSWORD\\s*=\\s*['\"]([^'\"]+)['\"]/", $src, $m)) {
            return (string)$m[1];
        }
    }
    return '';
}

function getClientIp(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function isLocalLanClient(): bool {
    return isStrictLocalLanClient();
}

function getGatewayIdentity(): array {
    $lanIp = '';
    $out = @shell_exec("ip -o -4 addr show up 2>/dev/null");
    if (is_string($out)) {
        foreach (explode("\n", trim($out)) as $line) {
            if (preg_match('/^\d+:\s+(\S+)\s+inet\s+([0-9.]+)\//', trim($line), $m)) {
                $iface = $m[1];
                $addr = $m[2];
                if ($iface === 'lo' || preg_match('/^(docker|br-|veth|virbr|tun|tap|wg|tailscale)/i', $iface)) {
                    continue;
                }
                if (str_starts_with($addr, '127.')) {
                    continue;
                }
                $lanIp = $addr;
                if (preg_match('/^(wl|wlan|eth|en)/i', $iface)) {
                    break;
                }
            }
        }
    }
    $ssid = '';
    $iw = @shell_exec("iwgetid -r 2>/dev/null");
    if (is_string($iw)) {
        $ssid = trim($iw);
    }
    $host = gethostname() ?: 'mphatic';
    $gatewayId = substr(hash('sha256', 'mshare_gateway_v1_' . $host . '_' . getMasterPassword()), 0, 24);
    return [
        'service' => 'MSHARE_GATEWAY_V1',
        'gateway_id' => $gatewayId,
        'lan_ip' => $lanIp ?: '127.0.0.1',
        'hostname' => 'mphatic.local',
        'wifi_ssid' => $ssid,
        'http_port' => 80,
        'name' => 'MShare Local Room Hub',
    ];
}

function jsonOut(array $payload, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function readJsonInput(): array {
    $raw = @file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return $_POST;
}

function loadTokens(): array {
    global $TOKENS_FILE;
    if (!is_file($TOKENS_FILE)) {
        return [];
    }
    $fp = @fopen($TOKENS_FILE, 'rb');
    if (!$fp) {
        return [];
    }
    @flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : [];
}

function saveTokens(array $tokens): void {
    global $TOKENS_FILE;
    $fp = @fopen($TOKENS_FILE, 'c+b');
    if (!$fp) {
        return;
    }
    @flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($tokens, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    fflush($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);
    @chmod($TOKENS_FILE, 0666);
}

function extractRequestToken(): string {
    $token = trim((string)($_SERVER['HTTP_X_MSHARE_TOKEN'] ?? ''));
    if ($token !== '') {
        return $token;
    }
    $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return trim((string)($_REQUEST['token'] ?? ''));
}

function requireMobileAuth(): array {
    $token = extractRequestToken();
    if ($token === '' || strlen($token) < 32) {
        jsonOut(['ok' => false, 'error' => 'Unauthorized: pair device first'], 401);
    }
    $tokens = loadTokens();
    $matched = null;
    foreach ($tokens as $entry) {
        if (!is_array($entry) || empty($entry['token'])) {
            continue;
        }
        if (hash_equals((string)$entry['token'], $token)) {
            $matched = $entry;
            break;
        }
    }
    if (!$matched) {
        jsonOut(['ok' => false, 'error' => 'Invalid or revoked device token'], 401);
    }
    return $matched;
}

function ensureRecycleRoom(array &$db): void {
    if (!isset($db['rooms']) || !is_array($db['rooms'])) {
        $db['rooms'] = [];
    }
    foreach ($db['rooms'] as $r) {
        if (($r['id'] ?? '') === 'recycle_room') {
            return;
        }
    }
    $db['rooms'][] = [
        'id' => 'recycle_room',
        'name' => 'Recycle Room',
        'is_system' => true,
        'max_devices' => 999,
        'devices' => [],
        'device_log' => [],
        'files' => [],
        'created_at' => time(),
    ];
}

function readDb(): array {
    global $DB_FILE, $DB_LOCK;
    $lockFp = @fopen($DB_LOCK, 'c');
    if ($lockFp) {
        @flock($lockFp, LOCK_SH);
    }
    $raw = is_file($DB_FILE) ? @file_get_contents($DB_FILE) : '';
    if ($lockFp) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        $data = ['rooms' => []];
    }
    ensureRecycleRoom($data);
    return $data;
}

function withLockedDb(callable $callback) {
    global $DB_FILE, $DB_LOCK;
    $lockFp = @fopen($DB_LOCK, 'c');
    if (!$lockFp) {
        throw new RuntimeException('Cannot open MShare DB lock');
    }
    @flock($lockFp, LOCK_EX);
    try {
        $raw = is_file($DB_FILE) ? @file_get_contents($DB_FILE) : '';
        $db = json_decode((string)$raw, true);
        if (!is_array($db)) {
            $db = ['rooms' => []];
        }
        ensureRecycleRoom($db);
        $modified = false;
        $result = $callback($db, $modified);
        if ($modified) {
            $tmp = $DB_FILE . '.tmp.' . getmypid();
            $json = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json !== false && @file_put_contents($tmp, $json) !== false) {
                @chmod($tmp, 0666);
                @rename($tmp, $DB_FILE);
            }
        }
        return $result;
    } finally {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
}

function formatHumanBytes(float $bytes): string {
    if ($bytes < 1024) {
        return ((int)$bytes) . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $u = -1;
    do {
        $bytes /= 1024.0;
        $u++;
    } while ($bytes >= 1024.0 && $u < count($units) - 1);
    return round($bytes, 2) . ' ' . $units[$u];
}

function buildStorageStats(): array {
    global $UPLOADS_DIR, $DATA_DIR;
    $used = 0.0;
    $count = 0;
    if (is_dir($UPLOADS_DIR)) {
        $items = @scandir($UPLOADS_DIR);
        if (is_array($items)) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $full = $UPLOADS_DIR . '/' . $name;
                if (is_file($full)) {
                    $sz = @filesize($full);
                    if ($sz !== false) {
                        $used += (float)$sz;
                    }
                    $count++;
                }
            }
        }
    }
    $free = @disk_free_space($DATA_DIR);
    if ($free === false) {
        $free = 0.0;
    }
    return [
        'used_bytes' => (int)$used,
        'used_label' => formatHumanBytes($used),
        'free_bytes' => (int)$free,
        'free_label' => formatHumanBytes((float)$free),
        'file_count' => $count,
    ];
}

function findRoomIndex(array $rooms, string $roomId): int {
    foreach ($rooms as $i => $room) {
        if (($room['id'] ?? '') === $roomId) {
            return (int)$i;
        }
    }
    return -1;
}

if (!isStrictLocalLanClient() && !isCloudflareTunnelRequest()) {
    jsonOut([
        'ok' => false,
        'error' => 'MShare mobile gateway denies external public IPs outside Local Wi-Fi / paired Cloud Tunnel.',
    ], 403);
}

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'state'));

if ($action === 'beacon') {
    $matchedToken = null;
    if (isCloudflareTunnelRequest()) {
        $matchedToken = requireMobileAuth();
    } else {
        $tok = extractRequestToken();
        if ($tok !== '' && strlen($tok) >= 32) {
            foreach (loadTokens() as $entry) {
                if (is_array($entry) && !empty($entry['token']) && hash_equals((string)$entry['token'], $tok)) {
                    $matchedToken = $entry;
                    break;
                }
            }
        }
    }
    $id = getGatewayIdentity();
    if (empty($id['lan_ip']) || $id['lan_ip'] === '127.0.0.1') {
        $phys = detectGatewayPhysicalLanIp();
        if ($phys !== '') {
            $id['lan_ip'] = $phys;
        }
    }
    jsonOut([
        'ok' => true,
        'gateway' => $id,
        'client_ip' => getClientIp(),
        'token_valid' => ($matchedToken !== null),
        'via_cloud' => isCloudflareTunnelRequest(),
        'timestamp' => time(),
    ]);
}

if ($action === 'pair') {
    enforcePairingLocalOnly();
    $input = readJsonInput();
    $password = trim((string)($input['password'] ?? ''));
    $deviceName = trim((string)($input['device_name'] ?? 'Android Phone'));
    if ($deviceName === '') {
        $deviceName = 'Android Phone';
    }
    $deviceName = substr($deviceName, 0, 40);

    if (!hash_equals(getMasterPassword(), $password)) {
        jsonOut(['ok' => false, 'error' => 'Incorrect Gateway passkey'], 403);
    }

    $token = bin2hex(random_bytes(32));
    $deviceId = 'dev_' . bin2hex(random_bytes(8));
    $tokens = loadTokens();
    $tokens[] = [
        'token' => $token,
        'device_id' => $deviceId,
        'device_name' => $deviceName,
        'ip' => getClientIp(),
        'created_at' => time(),
        'last_seen' => time(),
    ];
    if (count($tokens) > 64) {
        $tokens = array_slice($tokens, -64);
    }
    saveTokens($tokens);

    jsonOut([
        'ok' => true,
        'token' => $token,
        'device_id' => $deviceId,
        'device_name' => $deviceName,
        'gateway' => getGatewayIdentity(),
    ]);
}

if ($action === 'qr_pair') {
    enforcePairingLocalOnly();
    $input = array_merge($_GET, readJsonInput());
    $ticket = trim((string)($input['ticket'] ?? $input['q'] ?? ''));
    $deviceName = trim((string)($input['device_name'] ?? 'Android Phone'));
    if ($deviceName === '') {
        $deviceName = 'Android Phone';
    }
    $deviceName = substr($deviceName, 0, 40);

    if (!gwQrVerifyTicket('mshare', $ticket)) {
        jsonOut(['ok' => false, 'error' => 'QR ticket expired or invalid. Refresh QR on MShare PC and scan again.'], 401);
    }

    $token = bin2hex(random_bytes(32));
    $deviceId = trim((string)($input['device_id'] ?? '')) ?: ('dev_' . bin2hex(random_bytes(8)));
    $tokens = loadTokens();
    $tokens[] = [
        'token' => $token,
        'device_id' => $deviceId,
        'device_name' => $deviceName,
        'ip' => getClientIp(),
        'created_at' => time(),
        'last_seen' => time(),
    ];
    if (count($tokens) > 64) {
        $tokens = array_slice($tokens, -64);
    }
    saveTokens($tokens);

    $gw = getGatewayIdentity();
    $net = gwQrDetectNetwork(false, false);
    if ($net['online']) {
        $gw['lan_ip'] = $net['lan_ip'];
        if ($net['ssid'] !== '') {
            $gw['wifi_ssid'] = $net['ssid'];
        }
    }

    jsonOut([
        'ok' => true,
        'token' => $token,
        'device_id' => $deviceId,
        'device_name' => $deviceName,
        'lan_ip' => $gw['lan_ip'],
        'wifi_ssid' => $gw['wifi_ssid'] ?? '',
        'gateway' => $gw,
    ]);
}

if ($action === 'verify_token') {
    $auth = requireMobileAuth();
    jsonOut([
        'ok' => true,
        'device_id' => $auth['device_id'] ?? '',
        'device_name' => $auth['device_name'] ?? 'Android Phone',
        'gateway' => getGatewayIdentity(),
    ]);
}

// All actions below require valid LAN device token
$authDevice = requireMobileAuth();

if ($action === 'state') {
    $db = readDb();
    $recycleCount = 0;
    foreach ($db['rooms'] as $r) {
        if (($r['id'] ?? '') === 'recycle_room') {
            $recycleCount = count($r['files'] ?? []);
            break;
        }
    }
    jsonOut([
        'ok' => true,
        'rooms' => array_values($db['rooms']),
        'recycle_count' => $recycleCount,
        'storage' => buildStorageStats(),
        'server_time' => time(),
    ]);
}

if ($action === 'create_room') {
    $input = readJsonInput();
    $name = trim((string)($input['name'] ?? ''));
    $maxDevices = (int)($input['max_devices'] ?? 4);
    if ($name === '') {
        jsonOut(['ok' => false, 'error' => 'Room name is required'], 400);
    }
    $name = substr($name, 0, 50);
    $maxDevices = max(2, min(50, $maxDevices));

    $created = withLockedDb(function (&$db, &$modified) use ($name, $maxDevices) {
        $room = [
            'id' => 'room_' . bin2hex(random_bytes(7)),
            'name' => $name,
            'max_devices' => $maxDevices,
            'devices' => [],
            'device_log' => [],
            'files' => [],
            'created_at' => time(),
        ];
        // Insert before recycle_room
        $pos = count($db['rooms']);
        foreach ($db['rooms'] as $i => $r) {
            if (($r['id'] ?? '') === 'recycle_room') {
                $pos = $i;
                break;
            }
        }
        array_splice($db['rooms'], $pos, 0, [$room]);
        $modified = true;
        return $room;
    });

    jsonOut(['ok' => true, 'room' => $created]);
}

if ($action === 'join_room') {
    $input = readJsonInput();
    $roomId = trim((string)($input['room_id'] ?? ''));
    $deviceId = trim((string)($input['device_id'] ?? ($authDevice['device_id'] ?? '')));
    $deviceName = trim((string)($input['device_name'] ?? ($authDevice['device_name'] ?? 'Mobile')));
    if ($roomId === '' || $deviceId === '' || $deviceName === '') {
        jsonOut(['ok' => false, 'error' => 'room_id, device_id and device_name are required'], 400);
    }
    $deviceName = substr($deviceName, 0, 40);

    $res = withLockedDb(function (&$db, &$modified) use ($roomId, $deviceId, $deviceName) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return ['ok' => false, 'error' => 'Room not found', 'code' => 404];
        }
        $room =& $db['rooms'][$idx];
        if (!isset($room['devices']) || !is_array($room['devices'])) {
            $room['devices'] = [];
        }
        if (!isset($room['device_log']) || !is_array($room['device_log'])) {
            $room['device_log'] = [];
        }

        $now = time();
        $foundIdx = -1;
        foreach ($room['devices'] as $di => $dev) {
            if (($dev['id'] ?? '') === $deviceId) {
                $foundIdx = (int)$di;
                break;
            }
        }

        $maxDevices = (int)($room['max_devices'] ?? 4);
        if ($foundIdx < 0 && count($room['devices']) >= $maxDevices && $roomId !== 'recycle_room') {
            return ['ok' => false, 'error' => "Room is full ({$maxDevices} devices max)", 'code' => 409];
        }

        if ($foundIdx >= 0) {
            $room['devices'][$foundIdx]['name'] = $deviceName;
            $room['devices'][$foundIdx]['joined_at'] = $now;
        } else {
            $room['devices'][] = [
                'id' => $deviceId,
                'name' => $deviceName,
                'joined_at' => $now,
            ];
        }

        $inLog = false;
        foreach ($room['device_log'] as &$logEntry) {
            if (($logEntry['id'] ?? '') === $deviceId) {
                $logEntry['name'] = $deviceName;
                $inLog = true;
                break;
            }
        }
        unset($logEntry);
        if (!$inLog) {
            $room['device_log'][] = [
                'id' => $deviceId,
                'name' => $deviceName,
                'first_joined_at' => $now,
            ];
        }

        $modified = true;
        return ['ok' => true, 'room' => $room, 'code' => 200];
    });

    $code = (int)($res['code'] ?? 200);
    unset($res['code']);
    jsonOut($res, $code);
}

if ($action === 'leave_room') {
    $input = readJsonInput();
    $roomId = trim((string)($input['room_id'] ?? ''));
    $deviceId = trim((string)($input['device_id'] ?? ($authDevice['device_id'] ?? '')));
    if ($roomId === '' || $deviceId === '') {
        jsonOut(['ok' => false, 'error' => 'room_id and device_id are required'], 400);
    }

    withLockedDb(function (&$db, &$modified) use ($roomId, $deviceId) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return;
        }
        $before = count($db['rooms'][$idx]['devices'] ?? []);
        $db['rooms'][$idx]['devices'] = array_values(array_filter(
            $db['rooms'][$idx]['devices'] ?? [],
            static fn($d) => ($d['id'] ?? '') !== $deviceId
        ));
        if (count($db['rooms'][$idx]['devices']) !== $before) {
            $modified = true;
        }
    });

    jsonOut(['ok' => true]);
}

if ($action === 'delete_file') {
    $input = readJsonInput();
    $roomId = trim((string)($input['room_id'] ?? ''));
    $fileId = trim((string)($input['file_id'] ?? ''));
    if ($roomId === '' || $fileId === '') {
        jsonOut(['ok' => false, 'error' => 'room_id and file_id are required'], 400);
    }

    $res = withLockedDb(function (&$db, &$modified) use ($roomId, $fileId, $UPLOADS_DIR) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return ['ok' => false, 'error' => 'Room not found', 'code' => 404];
        }
        $recIdx = findRoomIndex($db['rooms'], 'recycle_room');
        $files = $db['rooms'][$idx]['files'] ?? [];
        $target = null;
        $remaining = [];
        foreach ($files as $f) {
            if (($f['id'] ?? '') === $fileId && $target === null) {
                $target = $f;
            } else {
                $remaining[] = $f;
            }
        }
        if ($target === null) {
            return ['ok' => false, 'error' => 'File not found in room', 'code' => 404];
        }
        $db['rooms'][$idx]['files'] = $remaining;

        if ($roomId === 'recycle_room' || $recIdx < 0) {
            $safe = basename((string)($target['safe_name'] ?? ''));
            if ($safe !== '') {
                $path = $UPLOADS_DIR . '/' . $safe;
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        } else {
            $target['deleted_from'] = $db['rooms'][$idx]['name'] ?? $roomId;
            $target['deleted_from_id'] = $roomId;
            $target['deleted_at'] = time();
            $db['rooms'][$recIdx]['files'][] = $target;
        }

        $modified = true;
        return ['ok' => true, 'code' => 200];
    });

    $code = (int)($res['code'] ?? 200);
    unset($res['code']);
    jsonOut($res, $code);
}

if ($action === 'purge_file') {
    $input = readJsonInput();
    $fileId = trim((string)($input['file_id'] ?? ''));
    if ($fileId === '') {
        jsonOut(['ok' => false, 'error' => 'file_id is required'], 400);
    }

    $res = withLockedDb(function (&$db, &$modified) use ($fileId, $UPLOADS_DIR) {
        foreach ($db['rooms'] as $i => $room) {
            $kept = [];
            $found = false;
            foreach ($room['files'] ?? [] as $f) {
                if (($f['id'] ?? '') === $fileId) {
                    $found = true;
                    $safe = basename((string)($f['safe_name'] ?? ''));
                    if ($safe !== '' && is_file($UPLOADS_DIR . '/' . $safe)) {
                        @unlink($UPLOADS_DIR . '/' . $safe);
                    }
                } else {
                    $kept[] = $f;
                }
            }
            if ($found) {
                $db['rooms'][$i]['files'] = $kept;
                $modified = true;
                return ['ok' => true, 'code' => 200];
            }
        }
        return ['ok' => false, 'error' => 'File not found', 'code' => 404];
    });

    $code = (int)($res['code'] ?? 200);
    unset($res['code']);
    jsonOut($res, $code);
}

if ($action === 'clean_room') {
    $input = readJsonInput();
    $roomId = trim((string)($input['room_id'] ?? ''));
    if ($roomId === '') {
        jsonOut(['ok' => false, 'error' => 'room_id is required'], 400);
    }

    $res = withLockedDb(function (&$db, &$modified) use ($roomId, $UPLOADS_DIR) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return ['ok' => false, 'error' => 'Room not found', 'code' => 404];
        }
        $recIdx = findRoomIndex($db['rooms'], 'recycle_room');
        $files = $db['rooms'][$idx]['files'] ?? [];
        if ($roomId === 'recycle_room') {
            foreach ($files as $f) {
                $safe = basename((string)($f['safe_name'] ?? ''));
                if ($safe !== '' && is_file($UPLOADS_DIR . '/' . $safe)) {
                    @unlink($UPLOADS_DIR . '/' . $safe);
                }
            }
        } elseif ($recIdx >= 0) {
            $now = time();
            $roomName = $db['rooms'][$idx]['name'] ?? $roomId;
            foreach ($files as $f) {
                $f['deleted_from'] = $roomName;
                $f['deleted_from_id'] = $roomId;
                $f['deleted_at'] = $now;
                $db['rooms'][$recIdx]['files'][] = $f;
            }
        }
        $db['rooms'][$idx]['files'] = [];
        $modified = true;
        return ['ok' => true, 'code' => 200];
    });

    $code = (int)($res['code'] ?? 200);
    unset($res['code']);
    jsonOut($res, $code);
}

if ($action === 'demolish_room') {
    $input = readJsonInput();
    $roomId = trim((string)($input['room_id'] ?? ''));
    if ($roomId === '' || $roomId === 'recycle_room') {
        jsonOut(['ok' => false, 'error' => 'Cannot demolish system room'], 400);
    }

    $res = withLockedDb(function (&$db, &$modified) use ($roomId) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return ['ok' => false, 'error' => 'Room not found', 'code' => 404];
        }
        $recIdx = findRoomIndex($db['rooms'], 'recycle_room');
        $roomName = $db['rooms'][$idx]['name'] ?? $roomId;
        $files = $db['rooms'][$idx]['files'] ?? [];
        if ($recIdx >= 0 && count($files) > 0) {
            $now = time();
            foreach ($files as $f) {
                $f['deleted_from'] = $roomName;
                $f['deleted_from_id'] = $roomId;
                $f['deleted_at'] = $now;
                $db['rooms'][$recIdx]['files'][] = $f;
            }
        }
        array_splice($db['rooms'], $idx, 1);
        $modified = true;
        return ['ok' => true, 'code' => 200];
    });

    $code = (int)($res['code'] ?? 200);
    unset($res['code']);
    jsonOut($res, $code);
}

if ($action === 'upload_chunk') {
    set_time_limit(0);
    $fileId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['file_id'] ?? ''));
    $chunkIndex = (int)($_POST['chunk_index'] ?? -1);
    $totalChunks = (int)($_POST['total_chunks'] ?? 0);
    $originalName = basename((string)($_POST['original_name'] ?? 'file.bin'));
    $totalSize = (int)($_POST['total_size'] ?? 0);
    $roomId = trim((string)($_POST['room_id'] ?? ''));
    $deviceId = trim((string)($_POST['device_id'] ?? ($authDevice['device_id'] ?? 'mobile')));
    $deviceName = trim((string)($_POST['device_name'] ?? ($authDevice['device_name'] ?? 'Mobile')));

    if ($fileId === '' || $chunkIndex < 0 || $totalChunks <= 0 || $chunkIndex >= $totalChunks || $roomId === '') {
        jsonOut(['ok' => false, 'error' => 'Invalid chunk metadata'], 400);
    }
    if (!isset($_FILES['chunk']) || ($_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        jsonOut(['ok' => false, 'error' => 'Missing or failed upload chunk'], 400);
    }

    $chunkDir = $CHUNKS_DIR . '/' . $fileId;
    if (!is_dir($chunkDir)) {
        @mkdir($chunkDir, 0775, true);
    }
    $chunkPath = $chunkDir . '/' . sprintf('%06d', $chunkIndex) . '.part';
    if (!@move_uploaded_file($_FILES['chunk']['tmp_name'], $chunkPath)) {
        jsonOut(['ok' => false, 'error' => 'Failed to save chunk'], 500);
    }

    $assembleLock = @fopen($chunkDir . '/assemble.lock', 'c');
    if ($assembleLock) {
        @flock($assembleLock, LOCK_EX);
    }

    $allPresent = true;
    for ($i = 0; $i < $totalChunks; $i++) {
        if (!is_file($chunkDir . '/' . sprintf('%06d', $i) . '.part')) {
            $allPresent = false;
            break;
        }
    }

    if (!$allPresent) {
        if ($assembleLock) {
            @flock($assembleLock, LOCK_UN);
            @fclose($assembleLock);
        }
        jsonOut(['ok' => true, 'complete' => false, 'chunk_index' => $chunkIndex]);
    }

    $cleanName = preg_replace('/[^A-Za-z0-9._-]/', '', $originalName);
    if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
        $cleanName = 'upload.bin';
    }
    $safeName = $fileId . '_' . $cleanName;
    $destPath = $UPLOADS_DIR . '/' . $safeName;
    $tmpDest = $destPath . '.tmp.' . getmypid();

    $outFp = @fopen($tmpDest, 'wb');
    if (!$outFp) {
        if ($assembleLock) {
            @flock($assembleLock, LOCK_UN);
            @fclose($assembleLock);
        }
        jsonOut(['ok' => false, 'error' => 'Failed creating assembled upload file'], 500);
    }

    $actualSize = 0;
    for ($i = 0; $i < $totalChunks; $i++) {
        $p = $chunkDir . '/' . sprintf('%06d', $i) . '.part';
        $inFp = @fopen($p, 'rb');
        if ($inFp) {
            while (!feof($inFp)) {
                $buf = fread($inFp, 1048576);
                if ($buf === false || $buf === '') {
                    break;
                }
                fwrite($outFp, $buf);
                $actualSize += strlen($buf);
            }
            fclose($inFp);
        }
        @unlink($p);
    }
    fclose($outFp);
    @chmod($tmpDest, 0666);
    @rename($tmpDest, $destPath);

    if ($assembleLock) {
        @flock($assembleLock, LOCK_UN);
        @fclose($assembleLock);
    }
    @unlink($chunkDir . '/assemble.lock');
    @rmdir($chunkDir);

    $fileRecord = [
        'id' => $fileId,
        'name' => $originalName,
        'safe_name' => $safeName,
        'size' => $actualSize > 0 ? $actualSize : $totalSize,
        'sender_id' => $deviceId,
        'sender_name' => substr($deviceName, 0, 40),
        'timestamp' => time(),
    ];

    $saved = withLockedDb(function (&$db, &$modified) use ($roomId, $fileRecord) {
        $idx = findRoomIndex($db['rooms'], $roomId);
        if ($idx < 0) {
            return false;
        }
        if (!isset($db['rooms'][$idx]['files']) || !is_array($db['rooms'][$idx]['files'])) {
            $db['rooms'][$idx]['files'] = [];
        }
        $db['rooms'][$idx]['files'][] = $fileRecord;
        $modified = true;
        return true;
    });

    if (!$saved) {
        @unlink($destPath);
        jsonOut(['ok' => false, 'error' => 'Target room no longer exists'], 404);
    }

    jsonOut(['ok' => true, 'complete' => true, 'file' => $fileRecord]);
}

if ($action === 'download') {
    set_time_limit(0);
    $roomId = trim((string)($_GET['room_id'] ?? ''));
    $fileId = trim((string)($_GET['file_id'] ?? ''));
    if ($fileId === '') {
        http_response_code(400);
        exit('Missing file_id');
    }

    $db = readDb();
    $targetFile = null;
    foreach ($db['rooms'] as $r) {
        if ($roomId !== '' && ($r['id'] ?? '') !== $roomId) {
            continue;
        }
        foreach ($r['files'] ?? [] as $f) {
            if (($f['id'] ?? '') === $fileId) {
                $targetFile = $f;
                break 2;
            }
        }
    }
    if ($targetFile === null && $roomId !== '') {
        foreach ($db['rooms'] as $r) {
            foreach ($r['files'] ?? [] as $f) {
                if (($f['id'] ?? '') === $fileId) {
                    $targetFile = $f;
                    break 2;
                }
            }
        }
    }

    if ($targetFile === null) {
        http_response_code(404);
        exit('File metadata not found');
    }

    $safeName = basename((string)($targetFile['safe_name'] ?? ''));
    $path = $UPLOADS_DIR . '/' . $safeName;
    if ($safeName === '' || !is_file($path)) {
        http_response_code(404);
        exit('File missing on disk');
    }

    $size = filesize($path);
    $displayName = str_replace(["\r", "\n", '"'], '', (string)($targetFile['name'] ?? $safeName));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $start = 0;
    $end = $size > 0 ? ($size - 1) : 0;
    $isPartial = false;

    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', $_SERVER['HTTP_RANGE'], $m)) {
        $isPartial = true;
        if ($m[1] !== '') {
            $start = (int)$m[1];
        }
        if ($m[2] !== '') {
            $end = min((int)$m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            exit;
        }
    }

    $length = $size > 0 ? ($end - $start + 1) : 0;
    if ($isPartial) {
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    } else {
        http_response_code(200);
    }

    $mime = @mime_content_type($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    header('Content-Disposition: attachment; filename="' . $displayName . '"');
    require_once '/var/www/html/mobile_cloud_guard.php';
require_once '/var/www/html/gateway_qr_lib.php';

header('X-Content-Type-Options: nosniff');

    $fp = @fopen($path, 'rb');
    if (!$fp) {
        exit;
    }
    if ($start > 0) {
        fseek($fp, $start);
    }
    $remaining = $length;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = min(1048576, $remaining);
        $buf = fread($fp, $chunk);
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        flush();
        $remaining -= strlen($buf);
    }
    fclose($fp);
    exit;
}

jsonOut(['ok' => false, 'error' => 'Unknown action'], 400);
