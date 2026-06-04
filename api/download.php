<?php
require 'db.php';

$file_id = $_GET['file_id'] ?? '';
$room_id = $_GET['room_id'] ?? '';

if (empty($file_id) || empty($room_id)) {
    die("Missing parameters");
}

$db = get_db();
$target_file = null;

foreach ($db['rooms'] as $room) {
    if ($room['id'] === $room_id) {
        foreach ($room['files'] as $f) {
            if ($f['id'] === $file_id) {
                $target_file = $f;
                break 2;
            }
        }
    }
}

if (!$target_file) {
    die("File not found");
}

$filepath = __DIR__ . '/../data/uploads/' . $target_file['safe_name'];

if (file_exists($filepath)) {
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($target_file['name']) . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($filepath));
    readfile($filepath);
    exit;
} else {
    die("File does not exist on disk");
}
