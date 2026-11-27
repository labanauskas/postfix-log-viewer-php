<?php
declare(strict_types=1);
require __DIR__ . '/../src/web.php';

// Sign out only via POST with a valid CSRF token, so other sites cannot log you out with a link.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
    header('Location: ' . (is_logged_in() ? 'index.php' : 'login.php'));
    exit;
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
        'httponly' => $p['httponly'], 'samesite' => $p['samesite']]);
}
session_destroy();
header('Location: login.php');
