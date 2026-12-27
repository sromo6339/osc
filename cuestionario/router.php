<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = urldecode($uri);

if (preg_match('#^/api/([a-z0-9_-]+\.php)$#i', $uri, $m)) {
    $file = __DIR__ . '/api/' . $m[1];
    if (is_file($file)) { require $file; return true; }
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Endpoint no encontrado']);
    return true;
}

$staticPath = __DIR__ . '/public' . $uri;
if ($uri === '/' || $uri === '') {
    $staticPath = __DIR__ . '/public/index.html';
}
if (is_file($staticPath)) {
    $ext = strtolower(pathinfo($staticPath, PATHINFO_EXTENSION));
    $mimes = [
        'html' => 'text/html; charset=utf-8',
        'css'  => 'text/css; charset=utf-8',
        'js'   => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg'  => 'image/svg+xml',
        'ico'  => 'image/x-icon',
    ];
    header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
    readfile($staticPath);
    return true;
}

http_response_code(404);
echo 'No encontrado';
return true;