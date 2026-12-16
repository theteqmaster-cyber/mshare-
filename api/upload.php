<?php
require_once('/var/www/html/ci_guard.php');

require 'db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$room_id = $_POST['room_id'] ?? '';
$device_id = $_POST['device_id'] ?? '';
$device_name = $_POST['device_name'] ?? 'Unknown';

if (empty($room_id) || empty($device_id) || empty($_FILES['file'])) {
    echo json_encode(['success' => false, 'error' => 'Missing parameters']);
    exit;
}

$file = $_FILES['file'];
$file_id = uniqid('file_');
$filename = basename($file['name']);
$safe_filename = $file_id . '_' . preg_replace('/[^a-zA-Z0-9.\-_]/', '', $filename);
$target_path = __DIR__ . '/../data/uploads/' . $safe_filename;

if (move_uploaded_file($file['tmp_name'], $target_path)) {
    $response = ['success' => false, 'error' => 'Room not found'];
    
    update_db(function(&$db) use ($room_id, $file_id, $filename, $safe_filename, $file, $device_id, $device_name, &$response, $target_path) {
        $found = false;
        foreach ($db['rooms'] as &$room) {
            if ($room['id'] === $room_id) {
                $room['files'][] = [
                    'id' => $file_id,
                    'name' => $filename,
                    'safe_name' => $safe_filename,
                    'size' => $file['size'],
                    'sender_id' => $device_id,
                    'sender_name' => $device_name,
                    'timestamp' => time()
                ];
                $found = true;
                break;
            }
        }
        
        if ($found) {
            $response = ['success' => true, 'file_id' => $file_id];
        } else {
            // Room not found, delete uploaded file
            unlink($target_path);
        }
    });

    echo json_encode($response);
} else {
    echo json_encode(['success' => false, 'error' => 'Failed to move uploaded file']);
}
