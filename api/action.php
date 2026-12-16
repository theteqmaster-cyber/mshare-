<?php
require_once('/var/www/html/ci_guard.php');

require 'db.php';

header('Content-Type: application/json');

// --- Ensure the Recycle Room always exists ---
function ensure_recycle_room(&$db) {
    foreach ($db['rooms'] as $r) {
        if ($r['id'] === 'recycle_room') return;
    }
    $db['rooms'][] = [
        'id'         => 'recycle_room',
        'name'       => 'Recycle Room',
        'is_system'  => true,
        'max_devices'=> 999,
        'devices'    => [],
        'device_log' => [],
        'files'      => [],
        'created_at' => time(),
    ];
}

$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    // ---- Create Room ----
    if ($action === 'create_room') {
        $room_id    = uniqid('room_');
        $room_name  = $input['name'] ?? 'New Room';
        $max_devices = intval($input['max_devices'] ?? 2);
        if ($max_devices < 2) $max_devices = 2;

        $new_room = [
            'id'          => $room_id,
            'name'        => $room_name,
            'max_devices' => $max_devices,
            'devices'     => [],
            'device_log'  => [],
            'files'       => [],
            'created_at'  => time(),
        ];

        update_db(function(&$db) use ($new_room) {
            ensure_recycle_room($db);
            $db['rooms'][] = $new_room;
        });

        echo json_encode(['success' => true, 'room' => $new_room]);
        exit;
    }

    // ---- Join Room ----
    if ($action === 'join_room') {
        $room_id     = $input['room_id']    ?? '';
        $device_id   = $input['device_id']  ?? '';
        $device_name = $input['device_name'] ?? 'Unknown Device';

        $response = ['success' => false, 'error' => 'Room not found'];

        update_db(function(&$db) use ($room_id, $device_id, $device_name, &$response) {
            ensure_recycle_room($db);
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    $device_exists = false;
                    foreach ($room['devices'] as $dev) {
                        if ($dev['id'] === $device_id) { $device_exists = true; break; }
                    }

                    if (!$device_exists) {
                        // Recycle room has no device cap
                        if (!($room['is_system'] ?? false) && count($room['devices']) >= $room['max_devices']) {
                            $response = ['success' => false, 'error' => 'Room is full'];
                            return;
                        }
                        $room['devices'][] = ['id' => $device_id, 'name' => $device_name, 'joined_at' => time()];

                        if (!isset($room['device_log'])) $room['device_log'] = [];
                        $log_exists = false;
                        foreach ($room['device_log'] as $ld) {
                            if ($ld['id'] === $device_id) { $log_exists = true; break; }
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

    // ---- Leave Room ----
    if ($action === 'leave_room') {
        $room_id   = $input['room_id']   ?? '';
        $device_id = $input['device_id'] ?? '';

        update_db(function(&$db) use ($room_id, $device_id) {
            ensure_recycle_room($db);
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    $room['devices'] = array_values(array_filter($room['devices'], fn($d) => $d['id'] !== $device_id));
                    break;
                }
            }
            // Rooms are NEVER auto-deleted — they persist until demolished.
        });

        echo json_encode(['success' => true]);
        exit;
    }

    // ---- Delete Individual File → moves to Recycle Room ----
    if ($action === 'delete_file') {
        $room_id = $input['room_id'] ?? '';
        $file_id = $input['file_id'] ?? '';
        $response = ['success' => false, 'error' => 'Not found'];

        update_db(function(&$db) use ($room_id, $file_id, &$response) {
            ensure_recycle_room($db);
            $file_data = null;

            // Find and remove from source room
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    foreach ($room['files'] as $i => $f) {
                        if ($f['id'] === $file_id) {
                            $file_data = $f;
                            $file_data['deleted_from']      = $room['name'];
                            $file_data['deleted_from_id']   = $room_id;
                            $file_data['deleted_at']        = time();
                            array_splice($room['files'], $i, 1);
                            break;
                        }
                    }
                    break;
                }
            }

            if ($file_data) {
                // Place in recycle room
                foreach ($db['rooms'] as &$r) {
                    if ($r['id'] === 'recycle_room') {
                        $r['files'][] = $file_data;
                        break;
                    }
                }
                $response = ['success' => true];
            }
        });

        echo json_encode($response);
        exit;
    }

    // ---- Permanently Delete File from Recycle Room ----
    if ($action === 'purge_file') {
        $file_id = $input['file_id'] ?? '';
        $response = ['success' => false, 'error' => 'Not found'];

        update_db(function(&$db) use ($file_id, &$response) {
            ensure_recycle_room($db);
            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === 'recycle_room') {
                    foreach ($room['files'] as $i => $f) {
                        if ($f['id'] === $file_id) {
                            $filepath = __DIR__ . '/../data/uploads/' . $f['safe_name'];
                            if (file_exists($filepath)) @unlink($filepath);
                            array_splice($room['files'], $i, 1);
                            $response = ['success' => true];
                            break 2;
                        }
                    }
                }
            }
        });

        echo json_encode($response);
        exit;
    }

    // ---- Clean Room → all files sent to Recycle ----
    if ($action === 'clean_room') {
        $room_id  = $input['room_id'] ?? '';
        $response = ['success' => false, 'error' => 'Room not found'];

        update_db(function(&$db) use ($room_id, &$response) {
            ensure_recycle_room($db);
            $moved = [];

            foreach ($db['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    foreach ($room['files'] as &$f) {
                        $f['deleted_from']    = $room['name'];
                        $f['deleted_from_id'] = $room_id;
                        $f['deleted_at']      = time();
                        $moved[] = $f;
                    }
                    $room['files'] = [];
                    $response = ['success' => true];
                    break;
                }
            }

            if (!empty($moved)) {
                foreach ($db['rooms'] as &$r) {
                    if ($r['id'] === 'recycle_room') {
                        $r['files'] = array_merge($r['files'], $moved);
                        break;
                    }
                }
            }
        });

        echo json_encode($response);
        exit;
    }

    // ---- Demolish Room → files sent to Recycle, room deleted ----
    if ($action === 'demolish_room') {
        $room_id  = $input['room_id'] ?? '';
        if ($room_id === 'recycle_room') {
            echo json_encode(['success' => false, 'error' => 'Cannot demolish the Recycle Room']);
            exit;
        }
        $response = ['success' => false, 'error' => 'Room not found'];

        update_db(function(&$db) use ($room_id, &$response) {
            ensure_recycle_room($db);
            $moved    = [];
            $roomName = '';

            foreach ($db['rooms'] as $idx => $room) {
                if ($room['id'] === $room_id) {
                    $roomName = $room['name'];
                    foreach ($room['files'] as $f) {
                        $f['deleted_from']    = $room['name'];
                        $f['deleted_from_id'] = $room_id;
                        $f['deleted_at']      = time();
                        $moved[] = $f;
                    }
                    array_splice($db['rooms'], $idx, 1);
                    $response = ['success' => true];
                    break;
                }
            }

            if (!empty($moved)) {
                foreach ($db['rooms'] as &$r) {
                    if ($r['id'] === 'recycle_room') {
                        $r['files'] = array_merge($r['files'], $moved);
                        break;
                    }
                }
            }
        });

        echo json_encode($response);
        exit;
    }

    // ---- Legacy delete_room (kept for safety) ----
    if ($action === 'delete_room') {
        $room_id = $input['room_id'] ?? '';
        update_db(function(&$db) use ($room_id) {
            $db['rooms'] = array_values(array_filter($db['rooms'], fn($r) => $r['id'] !== $room_id));
        });
        echo json_encode(['success' => true]);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'state') {
        $db = get_db();

        // Ensure recycle room always exists
        ensure_recycle_room($db);
        put_db($db); // persist if we just created it

        // Annotate each room with total disk usage
        foreach ($db['rooms'] as &$room) {
            $total = 0;
            foreach ($room['files'] as $f) {
                $total += isset($f['size']) ? (int)$f['size'] : 0;
            }
            $room['total_size'] = $total;
        }
        unset($room);

        echo json_encode(['success' => true, 'state' => $db]);
        exit;
    }
}

echo json_encode(['success' => false, 'error' => 'Invalid action']);
