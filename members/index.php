<?php
require_once __DIR__ . '/includes/routes.php';

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Browsers and extensions ask for files such as /robots.txt by themselves. They are not pages.
if (!members_is_page($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    exit;
}

// POST /{channel}/store is a purchase. Every GET is the React shell, signed in or not.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && preg_match('#^/([A-Za-z0-9_]{1,64})/store/?$#i', $path, $m)) {
    $_GET['user'] = $m[1];
    require __DIR__ . '/store.php';
    exit;
}

require __DIR__ . '/includes/spa.php';
