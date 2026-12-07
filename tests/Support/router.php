<?php

// A fake Fixroom for `php -S`: appends each request to FIXROOM_FAKE_LOG as a
// JSON line, and answers from FIXROOM_FAKE_CONTROL when it exists
// ({"status": 503, "headers": {...}, "body": "..."}), else 200 / 201.

$log = getenv('FIXROOM_FAKE_LOG');
$control = getenv('FIXROOM_FAKE_CONTROL');
$body = file_get_contents('php://input');
$headers = function_exists('getallheaders') ? getallheaders() : [];
file_put_contents($log, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'headers' => array_change_key_case($headers, CASE_LOWER),
    'body' => json_decode((string) $body, true),
]) . "\n", FILE_APPEND | LOCK_EX);

$answer = null;
if ($control && is_file($control)) {
    $answer = json_decode((string) file_get_contents($control), true);
}
header('Content-Type: application/json');
if (is_array($answer)) {
    http_response_code((int) $answer['status']);
    foreach ($answer['headers'] ?? [] as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $answer['body'] ?? '{}';
    return true;
}
$decoded = json_decode((string) $body, true);
if (str_ends_with((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/feedback')) {
    http_response_code(201);
    echo json_encode(['id' => 'tk_test']);
    return true;
}
echo json_encode(['accepted' => is_array($decoded['logs'] ?? null) ? count($decoded['logs']) : 0, 'dropped' => 0]);
return true;
