<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

// Refuse to collect IDs when the site's document root exposes the data directory.
if (realpath($_SERVER['DOCUMENT_ROOT']) !== __DIR__) {
    http_response_code(503);
    exit('Set the site running directory (document root) to public before using this kiosk.');
}
$root = dirname(__DIR__);
if (!in_array(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), ['/', '/index.php'], true)) {
    http_response_code(404);
    exit;
}
$api = $_GET['api'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
header('Content-Type: application/json; charset=UTF-8');
require $root . '/hosted.php';
try {
    if ($api === '' && $method === 'GET') {
        prepare_log($root . '/data');
        header('Content-Type: text/html; charset=UTF-8');
        readfile($root . '/kiosk.html');
        exit;
    }
    if ($api === 'download' && $method === 'GET') {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff download</title><main><h1>Download visitor log</h1><form method="post" action="?api=download"><label>Staff download key <input type="password" name="key" required autocomplete="off"></label> <button>Download visitors.xlsx</button></form></main></html>';
        exit;
    }
    if ($api === 'download' && $method === 'POST') {
        $key = trim((string) @file_get_contents($root . '/data/staff-key.txt'));
        if (strlen($key) !== 64 || !is_string($_POST['key'] ?? null) || !hash_equals($key, $_POST['key'])) {
            http_response_code(403);
            exit('{"error":"Staff download key required."}');
        }
        prepare_log($root . '/data');
        $file = fopen($root . '/data/visitors.xlsx', 'rb');
        if (!$file) throw new RuntimeException();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="visitors.xlsx"');
        fpassthru($file);
        fclose($file);
        exit;
    }
    if ($api === 'reasons' && $method === 'GET') {
        $result = REASONS;
    } elseif (in_array($api, ['scan', 'visit'], true) && $method === 'POST') {
        if (explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0] !== 'application/json') {
            http_response_code(415);
            exit('{"error":"JSON required."}');
        }
        $body = file_get_contents('php://input', false, null, 0, 100001);
        if (strlen($body) > 100000) throw new InvalidArgumentException('Scan too long.');
        $data = json_decode($body, true, 8);
        [$name, $number] = identity($data['raw'] ?? null);
        $result = ['name' => $name];
        if ($api === 'visit') {
            save_visit($root . '/data', $name, $number, $data);
            $result = ['saved' => true];
        }
    } else {
        http_response_code(404);
        $result = ['error' => 'Unknown endpoint.'];
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    $result = ['error' => $e->getMessage()];
} catch (Throwable $e) {
    http_response_code(503);
    $result = ['error' => 'Could not save. Ask reception to check PHP zip support, disk space and data folder permissions.'];
}
echo json_encode($result);
