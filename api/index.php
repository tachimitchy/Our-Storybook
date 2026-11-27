<?php
require_once __DIR__ . '/../lib/auth.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

// Pictures from the /assets folder, for example /asset?f=book.jpg
if ($path === '/asset') {
  $name  = basename((string)($_GET['f'] ?? ''));
  $ext   = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
  $file  = __DIR__ . '/../assets/' . $name;
  if (!isset($types[$ext]) || !is_file($file)) { http_response_code(404); exit; }
  header('Content-Type: ' . $types[$ext]);
  header('Cache-Control: public, max-age=86400');
  header('Content-Length: ' . filesize($file));
  readfile($file);
  exit;
}

header('Cache-Control: no-store');

if ($path === '/logout') {
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok($_POST['csrf'] ?? null)) {
    $u = current_user();
    if ($u) sb_call('POST', '/auth/v1/logout?scope=local', null, $u['jwt']);
    clear_session();
  }
  redirect('/login');
}

if ($path === '/') redirect('/login');

$pages = ['/login' => 'login.php', '/signup' => 'signup.php', '/home' => 'home.php'];
if (isset($pages[$path])) {
  require __DIR__ . '/../pages/' . $pages[$path];
  exit;
}

http_response_code(404);
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>Lost page</title><body style="margin:0;display:grid;place-items:center;min-height:100vh;background:#f3e3c3;color:#5b3a29;font-family:Georgia,serif;text-align:center">'
   . '<div><h1>This page is still blank</h1><p><a href="/login" style="color:#c9566f">Back to the book</a></p></div>';