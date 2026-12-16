<?php
require_once('/var/www/html/ci_guard.php');

// db.php
$db_file = __DIR__ . '/../data/db.json';

function get_db() {
    global $db_file;
    if (!file_exists($db_file)) {
        return ['rooms' => []];
    }
    
    $fp = @fopen($db_file, 'r');
    if ($fp) {
        flock($fp, LOCK_SH);
        $content = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    
    return ['rooms' => []];
}

function put_db($data) {
    global $db_file;
    $fp = @fopen($db_file, 'c');
    if ($fp) {
        flock($fp, LOCK_EX);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function update_db($callback) {
    global $db_file;
    if (!file_exists($db_file)) {
        file_put_contents($db_file, json_encode(['rooms' => []]));
    }
    
    $fp = @fopen($db_file, 'c+');
    if ($fp) {
        flock($fp, LOCK_EX);
        $content = stream_get_contents($fp);
        $db = json_decode($content, true);
        if (!is_array($db)) {
            $db = ['rooms' => []];
        }
        
        $callback($db);
        
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($db, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
