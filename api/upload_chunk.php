<?php
require_once('/var/www/html/ci_guard.php');
require 'db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$room_id     = $_POST['room_id']      ?? '';
$device_id   = $_POST['device_id']    ?? '';
$device_name = $_POST['device_name']  ?? 'Unknown';
$file_id     = $_POST['file_id']      ?? ''; // shared across all chunks for this file
$chunk_index = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : 0;
$total_chunks= isset($_POST['total_chunks']) ? (int)$_POST['total_chunks'] : 1;
$original_name = $_POST['original_name'] ?? 'file';
$total_size  = isset($_POST['total_size']) ? (int)$_POST['total_size'] : 0;

if (empty($room_id) || empty($device_id) || empty($file_id) || empty($_FILES['chunk'])) {
    echo json_encode(['success' => false, 'error' => 'Missing parameters']);
    exit;
}

$chunk = $_FILES['chunk'];
if ($chunk['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'error' => 'Chunk upload error: ' . $chunk['error']]);
    exit;
}

// Temp directory for assembling chunks
$temp_dir = __DIR__ . '/../data/chunks/' . $file_id;
if (!is_dir($temp_dir)) {
    mkdir($temp_dir, 0777, true);
    chmod($temp_dir, 0777);
}

// Save this chunk
$chunk_path = $temp_dir . '/chunk_' . $chunk_index;
if (!move_uploaded_file($chunk['tmp_name'], $chunk_path)) {
    echo json_encode(['success' => false, 'error' => 'Failed to save chunk']);
    exit;
}

// Check if all chunks have arrived
$arrived = 0;
for ($i = 0; $i < $total_chunks; $i++) {
    if (file_exists($temp_dir . '/chunk_' . $i)) {
        $arrived++;
    }
}

if ($arrived < $total_chunks) {
    // Not done yet - report progress
    echo json_encode([
        'success'        => true,
        'done'           => false,
        'chunks_received'=> $arrived,
        'total_chunks'   => $total_chunks
    ]);
    exit;
}

// All chunks arrived - assemble
$safe_filename = $file_id . '_' . preg_replace('/[^a-zA-Z0-9.\-_]/', '', basename($original_name));
$target_path   = __DIR__ . '/../data/uploads/' . $safe_filename;

$out = fopen($target_path, 'wb');
if (!$out) {
    echo json_encode(['success' => false, 'error' => 'Could not open output file']);
    exit;
}

for ($i = 0; $i < $total_chunks; $i++) {
    $cpath = $temp_dir . '/chunk_' . $i;
    $in = fopen($cpath, 'rb');
    if ($in) {
        stream_copy_to_stream($in, $out);
        fclose($in);
    }
    unlink($cpath); // clean up chunk
}

fclose($out);
rmdir($temp_dir); // remove temp dir

$actual_size = filesize($target_path);

// Register file in the room DB
$response = ['success' => false, 'error' => 'Room not found'];

update_db(function(&$db) use ($room_id, $file_id, $original_name, $safe_filename, $actual_size, $device_id, $device_name, &$response, $target_path) {
    $found = false;
    foreach ($db['rooms'] as &$room) {
        if ($room['id'] === $room_id) {
            $room['files'][] = [
                'id'          => $file_id,
                'name'        => $original_name,
                'safe_name'   => $safe_filename,
                'size'        => $actual_size,
                'sender_id'   => $device_id,
                'sender_name' => $device_name,
                'timestamp'   => time()
            ];
            $found = true;
            break;
        }
    }

    if ($found) {
        $response = ['success' => true, 'done' => true, 'file_id' => $file_id];
    } else {
        @unlink($target_path);
        $response['error'] = 'Room not found';
    }
});

echo json_encode($response);
