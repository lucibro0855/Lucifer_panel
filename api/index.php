
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = rawurldecode(trim($path, '/'));

if ($path === '' || $path === 'api/index.php') {
    $path = 'index.php';
}

if (
    str_contains($path, '..') ||
    !preg_match('/^[a-zA-Z0-9_\/-]+\.php$/', $path)
) {
    http_response_code(404);
    exit('Not Found');
}

$file = dirname(__DIR__) . '/' . $path;

if (!is_file($file)) {
    http_response_code(404);
    exit('Page Not Found');
}

$_SERVER['PHP_SELF'] = '/' . $path;
$_SERVER['SCRIPT_NAME'] = '/' . $path;

require $file;
