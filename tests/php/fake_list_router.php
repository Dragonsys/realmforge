<?php

declare(strict_types=1);

/**
 * Router script of FakeList's `php -S`: it logs every request (method, path, headers, body) as a line of JSON and answers
 * what the state file says: {"status":201,"body":"...","type":"application/json","sleep":0.0,"location":"..."}.
 */

$state = json_decode((string)@file_get_contents((string)getenv('FAKE_LIST_STATE')), true);
$state = is_array($state) ? $state : ['status' => 200, 'body' => '{}'];

$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}
file_put_contents((string)getenv('FAKE_LIST_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'headers' => $headers,
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND | LOCK_EX);

if (($state['sleep'] ?? 0) > 0) {
    usleep((int)($state['sleep'] * 1_000_000));
}
http_response_code((int)($state['status'] ?? 200));
if (isset($state['location'])) {
    header('Location: ' . $state['location']);
}
header('Content-Type: ' . ($state['type'] ?? 'application/json'));
echo $state['body'] ?? '{}';
