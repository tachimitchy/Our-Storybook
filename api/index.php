<?php
require_once __DIR__ . '/../lib/auth.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

function lq_send_image(string $file, array $types, string $cache): void {
  $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  if (!isset($types[$ext]) || !is_file($file)) { http_response_code(404); exit; }
  header('Content-Type: ' . $types[$ext]);
  header('Cache-Control: ' . $cache);
  header('Content-Length: ' . filesize($file));
  readfile($file);
  exit;
}

// Pictures from the /assets folder, for example /asset?f=book.jpg
if ($path === '/asset') {
  lq_send_image(__DIR__ . '/../assets/' . basename((string)($_GET['f'] ?? '')), $types, 'public, max-age=86400');
}

header('Cache-Control: no-store');

// The cover picture of the couple that is logged in (nobody else can load it)
if ($path === '/cover') {
  $u = current_user();
  if (!$u) { http_response_code(404); exit; }
  $r = sb_curl('GET', '/rest/v1/couples?select=cover_image&limit=1', null,
    ['apikey: ' . env('SUPABASE_ANON_KEY'), 'Authorization: Bearer ' . $u['jwt']]);
  $name = basename((string)($r['data'][0]['cover_image'] ?? ''));
  if ($name === '') { http_response_code(404); exit; }
  lq_send_image(__DIR__ . '/../assets/covers/' . $name, $types, 'private, max-age=3600');
}

if ($path === '/logout') {
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok($_POST['csrf'] ?? null)) {
    $u = current_user();
    if ($u) sb_call('POST', '/auth/v1/logout?scope=local', null, $u['jwt']);
    clear_session();
  }
  redirect('/login');
}

if ($path === '/') redirect('/login');

// Every page of the site. The six chapters of the table of contents are 1 to 6.
$pages = [
  '/login'      => 'login.php',
  '/signup'     => 'signup.php',
  '/home'       => 'home.php',        // the book (table of contents)
  '/lovejar'    => 'lovejar.php',     // 1. The Love Jar
  '/journey'    => 'journey.php',     // 2. Our Journey
  '/prayers'    => 'prayers.php',     // 3. Our Prayers
  '/plans'      => 'plans.php',       // 4. Our Little Plans   (not built yet)
  '/bucketlist' => 'bucketlist.php',  // 5. Bucket List        (not built yet)
  '/questions'  => 'questions.php',   // 6. Questions to Ask   (not built yet)
];

// Chapters that don't have a page yet show a friendly "still blank" page
$soon = ['/plans' => 'Our Little Plans', '/bucketlist' => 'Bucket List', '/questions' => 'Questions to Ask'];

if (isset($pages[$path])) {
  $file = __DIR__ . '/../pages/' . $pages[$path];
  if (is_file($file)) {
    require $file;
    exit;
  }
  if (isset($soon[$path])) {
    require_login();
    $t = htmlspecialchars($soon[$path], ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
       . '<title>' . $t . '</title>'
       . '<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:wght@700&display=swap" rel="stylesheet">'
       . '<style>*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;display:grid;place-items:center;padding:20px;'
       . 'background:linear-gradient(#f5e8c9,#e8cf9f);color:#5b3a29;font-family:"Caveat",cursive;text-align:center}'
       . '.c{width:100%;max-width:440px;padding:34px 26px;background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid #b88a2e;border-radius:24px;'
       . 'box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}'
       . 'h1{font-family:"Cormorant Garamond",Georgia,serif;font-size:2.1rem;margin-bottom:8px}p{font-size:1.5rem;line-height:1.2;margin-bottom:18px}'
       . 'a{display:inline-block;padding:8px 20px;font-size:1.3rem;font-weight:700;color:#fff8e8;text-decoration:none;'
       . 'background:linear-gradient(#e07a90,#c9566f);border:2px solid #b88a2e;border-radius:999px}</style></head>'
       . '<body><main class="c"><h1>' . $t . '</h1><p>This chapter is still blank…<br>we\'ll write it together soon ♥</p>'
       . '<a href="/home#contents">← Table of Contents</a></main></body></html>';
    exit;
  }
}

http_response_code(404);
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>Lost page</title><body style="margin:0;display:grid;place-items:center;min-height:100vh;background:#f3e3c3;color:#5b3a29;font-family:Georgia,serif;text-align:center">'
   . '<div><h1>This page is still blank</h1><p><a href="/login" style="color:#c9566f">Back to the book</a></p></div>';