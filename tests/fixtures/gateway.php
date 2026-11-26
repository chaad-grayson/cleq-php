<?php

// Router for `php -S`: answers with the status and Retry-After given in the query and echoes the request.
http_response_code((int) ($_GET['status'] ?? 200));
if (isset($_GET['retry_after'])) {
    header('Retry-After: ' . $_GET['retry_after']);
}
header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
    'body' => file_get_contents('php://input'),
]);
