<?php
require_once('/var/www/html/ci_guard.php');
require 'db.php';

$file_id = $_GET['file_id'] ?? '';
$room_id = $_GET['room_id'] ?? '';

if (empty($file_id) || empty($room_id)) {
    http_response_code(400);
    die("Missing parameters");
}

$db = get_db();
$target_file = null;

// First try exact room match, then fall back to all rooms (recycle room support)
foreach ($db['rooms'] as $room) {
    if ($room['id'] === $room_id) {
        foreach ($room['files'] as $f) {
            if ($f['id'] === $file_id) { $target_file = $f; break 2; }
        }
    }
}
// Fallback: search recycle room (files moved there still need to be downloadable)
if (!$target_file) {
    foreach ($db['rooms'] as $room) {
        foreach ($room['files'] as $f) {
            if ($f['id'] === $file_id) { $target_file = $f; break 2; }
        }
    }
}

if (!$target_file) {
    http_response_code(404);
    die("File not found");
}

$filepath = __DIR__ . '/../data/uploads/' . $target_file['safe_name'];

if (!file_exists($filepath)) {
    http_response_code(404);
    die("File does not exist on disk");
}

$filesize = filesize($filepath);
$filename = $target_file['name'];

// ---- Range request support (enables resumable downloads & streaming ----
$start = 0;
$end   = $filesize - 1;

if (isset($_SERVER['HTTP_RANGE'])) {
    if (!preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        http_response_code(416);
        header('Content-Range: bytes */' . $filesize);
        exit;
    }
    $start = $m[1] !== '' ? (int)$m[1] : 0;
    $end   = $m[2] !== '' ? (int)$m[2] : $filesize - 1;
    if ($start > $end || $start >= $filesize || $end >= $filesize) {
        http_response_code(416);
        header('Content-Range: bytes */' . $filesize);
        exit;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $filesize);
} else {
    http_response_code(200);
}

$length = $end - $start + 1;

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"');
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');
header('Cache-Control: no-cache');
header('Pragma: no-cache');

// Stream in 1MB chunks — never loads the whole file into memory
$fp = fopen($filepath, 'rb');
fseek($fp, $start);

$remaining = $length;
$chunk_size = 1024 * 1024; // 1MB

while ($remaining > 0 && !feof($fp) && !connection_aborted()) {
    $read = min($chunk_size, $remaining);
    echo fread($fp, $read);
    $remaining -= $read;
    if (ob_get_level()) ob_flush();
    flush();
}

fclose($fp);
exit;
