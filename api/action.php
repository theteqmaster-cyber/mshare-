<?php
require 'db.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if ($action === 'create_room') {
        $room_id = uniqid('room_');
        $room_name = $input['name'] ?? 'New Room';
        $max_devices = intval($input['max_devices'] ?? 2);
        if ($max_devices < 2) $max_devices = 2;
        
        $new_room = [
            'id' => $room_id,
            'name' => $room_name,
            'max_devices' => $max_devices,
            'devices' => [],
            'device_log' => [],
            'files' => [],
            'created_at' => time()
        ];
        
        update_db(function(&$db) use ($new_room) {
            $db['rooms'][] = $new_room;
        });
        
        echo json_encode(['success' => true, 'room' => $new_room]);
        exit;
    }
    
    if ($action === 'join_room') {
        $room_id = $input['room_id'] ?? '';
        $device_id = $input['device_id'] ?? '';
        $device_name = $input['device_name'] ?? 'Unknown Device';
        
        $response = ['success' => false, 'error' => 'Room not found'];
        
        update_db(function(&$db) use ($room_id, $device_id, $device_name, &$response) {
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    $device_exists = false;
                    foreach ($room['devices'] as $dev) {
                        if ($dev['id'] === $device_id) {
                            $device_exists = true;
                            break;
                        }
                    }
                    
                    if (!$device_exists) {
                        if (count($room['devices']) >= $room['max_devices']) {
                            $response = ['success' => false, 'error' => 'Room is full'];
                            return;
                        }
                        $room['devices'][] = ['id' => $device_id, 'name' => $device_name, 'joined_at' => time()];
                        
                        if (!isset($room['device_log'])) {
                            $room['device_log'] = [];
                        }
                        $log_exists = false;
                        foreach ($room['device_log'] as $log_dev) {
                            if ($log_dev['id'] === $device_id) {
                                $log_exists = true;
                                break;
                            }
                        }
                        if (!$log_exists) {
                            $room['device_log'][] = ['id' => $device_id, 'name' => $device_name, 'first_joined_at' => time()];
                        }
                    }
                    $response = ['success' => true];
                    break;
                }
            }
        });
        
        echo json_encode($response);
        exit;
    }
    
    if ($action === 'leave_room') {
        $room_id = $input['room_id'] ?? '';
        $device_id = $input['device_id'] ?? '';
        
        update_db(function(&$db) use ($room_id, $device_id) {
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    $room['devices'] = array_filter($room['devices'], function($dev) use ($device_id) {
                        return $dev['id'] !== $device_id;
                    });
                    $room['devices'] = array_values($room['devices']);
                    break;
                }
            }
            
            // Auto delete empty rooms
            $db['rooms'] = array_filter($db['rooms'], function($room) {
                return count($room['devices']) > 0 || (time() - $room['created_at']) < 60;
            });
            $db['rooms'] = array_values($db['rooms']);
        });
        
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'delete_room') {
        $room_id = $input['room_id'] ?? '';
        update_db(function(&$db) use ($room_id) {
            $db['rooms'] = array_filter($db['rooms'], function($room) use ($room_id) {
                return $room['id'] !== $room_id;
            });
            $db['rooms'] = array_values($db['rooms']);
        });
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'clean_room') {
        $room_id = $input['room_id'] ?? '';
        $response = ['success' => false, 'error' => 'Room not found'];
        update_db(function(&$db) use ($room_id, &$response) {
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    foreach ($room['files'] as $file) {
                        $filepath = __DIR__ . '/../data/uploads/' . $file['safe_name'];
                        if (file_exists($filepath)) {
                            unlink($filepath);
                        }
                    }
                    $room['files'] = [];
                    $response = ['success' => true];
                    break;
                }
            }
        });
        echo json_encode($response);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'state') {
        $db = get_db();
        echo json_encode(['success' => true, 'state' => $db]);
        exit;
    }
}

echo json_encode(['success' => false, 'error' => 'Invalid action']);
