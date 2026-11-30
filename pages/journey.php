<?php
require_once __DIR__ . '/../lib/auth.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

const BUCKET = 'journey';

// Talks to the database AS THE LOGGED-IN PERSON, so the database rules (RLS) apply.
function rest(string $method, string $path, ?array $body, string $jwt, array $extra = []): array {
  return sb_curl($method, $path, $body, array_merge(
    ['apikey: ' . env('SUPABASE_ANON_KEY'), 'Authorization: Bearer ' . $jwt], $extra));
}

function reply(array $d, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json');
  echo json_encode($d);
  exit;
}

// ---- Picture files (private storage, also as the logged-in person) ----
function storage_url(string $path, bool $authenticated = false): string {
  $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
  return rtrim((string)env('SUPABASE_URL'), '/') . '/storage/v1/object/' . ($authenticated ? 'authenticated/' : '') . BUCKET . '/' . $enc;
}

function storage_call(string $method, string $url, ?string $body, string $jwt, array $headers = []): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => array_merge(['apikey: ' . env('SUPABASE_ANON_KEY'), 'Authorization: Bearer ' . $jwt], $headers),
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 5,
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  $raw   = curl_exec($ch);
  $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
  curl_close($ch);
  return ['ok' => $code >= 200 && $code < 300, 'body' => is_string($raw) ? $raw : '', 'type' => $ctype];
}

// Show one picture (only if the database lets this person see its entry)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['img'])) {
  $id = (string)$_GET['img'];
  if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) { http_response_code(404); exit; }
  $r = rest('GET', '/rest/v1/journey_photos?select=photo_path&limit=1&id=eq.' . rawurlencode($id), null, $jwt);
  $path = $r['ok'] ? ($r['data'][0]['photo_path'] ?? null) : null;
  if (!$path) { http_response_code(404); exit; }
  $f = storage_call('GET', storage_url($path, true), null, $jwt);
  if (!$f['ok'] || $f['body'] === '') { http_response_code(404); exit; }
  $ext   = strtolower(pathinfo($path, PATHINFO_EXTENSION));
  $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
  header('Content-Type: ' . ($types[$ext] ?? 'image/jpeg'));
  header('Cache-Control: private, max-age=86400');
  header('Content-Length: ' . strlen($f['body']));
  echo $f['body'];
  exit;
}

// Who is in my couple? (the database only returns me and my partner)
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&order=created_at.asc', null, $jwt);
$people = $pr['ok'] ? $pr['data'] : [];
$me = null;
$names = [];
foreach ($people as $p) {
  $names[$p['id']] = $p['display_name'];
  if ($p['id'] === ($user['id'] ?? '')) $me = $p;
}

// Add or delete a photo (the page sends these in the background)
if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) reply(['ok' => false, 'error' => 'This page expired. Please refresh.'], 403);
  $action = (string)($_POST['action'] ?? '');

  if ($action === 'add') {
    $title = trim((string)($_POST['title'] ?? ''));
    $note  = trim((string)($_POST['note'] ?? ''));
    if ($title === '' || mb_strlen($title) > 80) reply(['ok' => false, 'error' => 'Please name this photo (up to 80 letters).'], 422);
    if (mb_strlen($note) > 1000)                 reply(['ok' => false, 'error' => 'That note is too long (1000 letters max).'], 422);

    $taken = trim((string)($_POST['taken_on'] ?? ''));
    $today = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $taken, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || (int)$dm[1] < 1900)
      reply(['ok' => false, 'error' => 'Please pick the date this photo was taken.'], 422);
    if ($taken > $today) reply(['ok' => false, 'error' => 'That date is still in the future.'], 422);

    $f = $_FILES['photo'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) reply(['ok' => false, 'error' => 'Choose a photo first.'], 422);
    if ($f['size'] > 4000000)                    reply(['ok' => false, 'error' => 'That photo is too big. Try a smaller one.'], 422);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime]) || !@getimagesize($f['tmp_name'])) reply(['ok' => false, 'error' => 'Please use a JPG, PNG or WebP photo.'], 422);

    $path = $me['couple_id'] . '/' . bin2hex(random_bytes(16)) . '.' . $exts[$mime];
    $put  = storage_call('POST', storage_url($path), file_get_contents($f['tmp_name']), $jwt, ['Content-Type: ' . $mime, 'x-upsert: false']);
    if (!$put['ok']) reply(['ok' => false, 'error' => 'Could not upload the photo. Please try again.'], 500);

    $r = rest('POST', '/rest/v1/journey_photos',
      ['couple_id' => $me['couple_id'], 'author_id' => $me['id'], 'title' => $title, 'note' => $note === '' ? null : $note, 'taken_on' => $taken, 'photo_path' => $path],
      $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) {
      storage_call('DELETE', storage_url($path), null, $jwt);   // clean up the orphan file
      reply(['ok' => false, 'error' => 'Could not save your photo. Please try again.'], 500);
    }
    reply(['ok' => true, 'photo' => [
      'id' => $row['id'], 'title' => $row['title'], 'note' => $row['note'], 'taken_on' => $row['taken_on'],
      'author_id' => $row['author_id'], 'created_at' => $row['created_at'],
    ]]);
  }

  if ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad photo.'], 422);
    // Only your own entry can be deleted; the file goes only if the entry did
    $r = rest('DELETE', '/rest/v1/journey_photos?select=photo_path&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if ($row && !empty($row['photo_path'])) storage_call('DELETE', storage_url((string)$row['photo_path']), null, $jwt);
    reply(['ok' => (bool)$row]);
  }
  reply(['ok' => false], 400);
}

$photos = [];
if ($me) {
  $hr = rest('GET', '/rest/v1/journey_photos?select=id,title,note,taken_on,is_locked,bucket_item_id,author_id,created_at&order=taken_on.desc.nullslast,created_at.desc&limit=300', null, $jwt);
  $photos = $hr['ok'] ? array_reverse($hr['data']) : [];   // oldest date first, newest date last
}

$boot = json_encode([
  'me' => $me['id'] ?? '', 'names' => $names, 'photos' => $photos, 'csrf' => $csrf,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#d9b98a">
<title>Our Journey</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:ital,wght@0,600;0,700;1,500&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--ink:#5b3a29;--ink-soft:#8a6a52;--gold:#b88a2e;--rose:#c9566f}
[hidden]{display:none!important}
html,body{height:100%}
body{background:radial-gradient(circle at 50% 40%,#4a3222,#24170f);color:var(--ink);font-family:'Caveat','Segoe Script',cursive;min-height:100dvh;overflow-x:hidden;-webkit-font-smoothing:antialiased}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
:focus-visible{outline:3px solid var(--rose);outline-offset:2px}

/* ===== Two equal-size book pages side by side ===== */
.scene{min-height:100dvh;display:grid;place-items:center;padding:clamp(46px,6vh,68px) clamp(14px,3vw,36px) 24px}
.stage{--u:min(1.05vw,1.5vh,13px);width:min(100%,1160px)}
.pages{display:grid;grid-template-columns:1fr 1fr;gap:0;width:100%;height:min(80dvh,680px);min-height:470px;
  border-radius:14px;overflow:hidden;box-shadow:0 22px 60px rgba(0,0,0,.55),0 0 0 6px #4b3121,0 0 0 8px #b88a2e}
.page{position:relative;height:100%;min-height:0;display:flex;flex-direction:column;
  padding:clamp(42px,8%,66px) clamp(36px,8.5%,62px) clamp(36px,7%,54px)}
.left {background:url('/asset?f=page-left.jpg') center/100% 100% no-repeat;box-shadow:inset -18px 0 28px -18px rgba(59,36,20,.45)}
.right{background:url('/asset?f=page-right.jpg') center/100% 100% no-repeat;box-shadow:inset 18px 0 28px -18px rgba(59,36,20,.45)}
.sun-deco{position:absolute;top:clamp(6px,4%,18px);left:50%;transform:translateX(-50%);width:clamp(44px,9%,66px);height:auto;pointer-events:none;opacity:.92;z-index:2;filter:drop-shadow(0 2px 6px rgba(184,138,46,.55))}

.back{position:fixed;left:max(10px,env(safe-area-inset-left));top:max(10px,env(safe-area-inset-top));z-index:20;
  font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink-soft);text-decoration:none;
  padding:4px 14px;background:rgba(255,250,235,.92);border:1.5px solid rgba(184,138,46,.6);border-radius:999px}

/* ===== Left page: the camera ===== */
.add{height:100%;display:flex;flex-direction:column}
.cambox{position:relative;flex:0 0 auto;height:calc(var(--u)*10);margin-bottom:calc(var(--u)*.6)}
.cam{display:block;height:100%;aspect-ratio:4/3;margin:0 auto;border:0;background:none;cursor:pointer;position:relative;
  filter:drop-shadow(0 calc(var(--u)*.3) calc(var(--u)*.5) rgba(91,58,41,.35));transition:transform .15s}
.cam:hover{transform:scale(1.04) rotate(-1.5deg)}
.cam svg{width:100%;height:100%;display:block}
.shot{height:100%;margin:0 auto;display:block;padding:calc(var(--u)*.4) calc(var(--u)*.4) calc(var(--u)*1.2);background:#fffdf6;border:0;cursor:pointer;
  transform:rotate(-2deg);box-shadow:0 calc(var(--u)*.3) calc(var(--u)*.7) rgba(91,58,41,.35)}
.shot img{height:100%;width:auto;max-width:100%;display:block;object-fit:cover}
.flash{position:absolute;inset:-20%;background:radial-gradient(circle,#fff 0,rgba(255,255,255,.85) 40%,rgba(255,255,255,0) 70%);opacity:0;pointer-events:none}
.hint{text-align:center;font-size:max(15px,calc(var(--u)*1.15));color:var(--ink-soft);margin-bottom:calc(var(--u)*.4);line-height:1}
.add input[type=text],.add textarea{display:block;width:100%;margin-bottom:calc(var(--u)*.5);padding:0 calc(var(--u)*.8);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(17px,calc(var(--u)*1.45));color:var(--ink);
  background:rgba(255,250,235,.78);border:1.5px solid rgba(184,138,46,.65);border-radius:max(8px,calc(var(--u)*.8));outline:none}
.add input[type=text]{height:max(34px,calc(var(--u)*2.6))}
.daterow{display:flex;align-items:center;gap:calc(var(--u)*.5);margin-bottom:calc(var(--u)*.5)}
.daterow label{flex:1;font-weight:700;font-size:max(16px,calc(var(--u)*1.3));color:var(--ink-soft);line-height:1}
.daterow input{flex:0 0 52%;margin:0!important;height:max(34px,calc(var(--u)*2.6));font-size:max(16px,calc(var(--u)*1.3))!important}
.add textarea{flex:1;min-height:calc(var(--u)*3.4);padding-top:calc(var(--u)*.4);resize:none;line-height:1.1}
.add input:focus,.add textarea:focus{border-color:var(--rose);box-shadow:0 0 0 3px rgba(201,86,111,.2)}
.add ::placeholder{color:rgba(91,58,41,.5);font-weight:500}
.go{width:100%;height:max(38px,calc(var(--u)*2.8));font-family:'Caveat',cursive;font-weight:700;font-size:max(18px,calc(var(--u)*1.55));
  color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;
  box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1.1em;margin-top:calc(var(--u)*.3);text-align:center;font-weight:700;font-size:max(15px,calc(var(--u)*1.2));color:#a3223d;line-height:1.05}

/* ===== Right page: the photo ===== */
.view{height:100%;display:flex;flex-direction:column}
.frame{flex:0 0 auto;padding:calc(var(--u)*.5) calc(var(--u)*.5) calc(var(--u)*.4);background:#fffdf6;transform:rotate(-1deg);
  box-shadow:0 calc(var(--u)*.3) calc(var(--u)*.8) rgba(91,58,41,.35);position:relative}
.frame::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.6);width:calc(var(--u)*4.5);height:calc(var(--u)*1.2);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.75);border:1px solid rgba(184,138,46,.3)}
.frame button{display:block;width:100%;border:0;background:#efe3c6;cursor:zoom-in;padding:0}
.frame img{display:block;width:100%;height:calc(var(--u)*13);object-fit:cover}
.locked-box{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:calc(var(--u)*.4);
  width:100%;height:calc(var(--u)*13);padding:calc(var(--u)*.8);text-align:center;
  background:linear-gradient(135deg,#f4e5c3,#e8d09f);border:1.5px dashed var(--gold);color:var(--ink)}
.locked-box svg{width:calc(var(--u)*2.8);height:calc(var(--u)*2.8);color:var(--gold)}
.locked-box span{font-size:max(14px,calc(var(--u)*1.2));font-weight:700;line-height:1.1}
.locked-box a{display:inline-block;padding:4px 12px;border-radius:999px;font-size:max(13px,calc(var(--u)*1.1));font-weight:700;
  color:#fff8e8;background:linear-gradient(#e07a90,#c9566f);border:1.5px solid var(--gold);text-decoration:none}
.cap{margin-top:calc(var(--u)*.8);text-align:center;font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(20px,calc(var(--u)*1.7));line-height:1.1}
.taken{text-align:center;font-weight:700;font-size:max(16px,calc(var(--u)*1.25));color:var(--rose);line-height:1;margin-top:calc(var(--u)*.2)}
.note{flex:1;min-height:0;overflow:auto;margin-top:calc(var(--u)*.3);font-weight:700;font-size:max(17px,calc(var(--u)*1.4));line-height:1.12;white-space:pre-wrap;word-wrap:break-word;text-align:center}
.meta{display:flex;justify-content:center;align-items:center;gap:10px;margin-top:calc(var(--u)*.3);font-size:max(15px,calc(var(--u)*1.1));color:var(--ink-soft)}
.link{border:0;background:none;font-family:'Caveat',cursive;font-weight:700;font-size:inherit;color:#a3223d;cursor:pointer;text-decoration:underline}
.nav{display:flex;align-items:center;justify-content:space-between;margin-top:calc(var(--u)*.3)}
.arr{width:max(40px,calc(var(--u)*3));height:max(34px,calc(var(--u)*2.6));font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(22px,calc(var(--u)*1.9));line-height:1;
  color:var(--ink);cursor:pointer;background:rgba(255,250,235,.85);border:1.5px solid rgba(184,138,46,.7);border-radius:999px}
.arr:disabled{opacity:.3;cursor:default}
.count{font-size:max(16px,calc(var(--u)*1.25));color:var(--ink-soft)}
.none{height:100%;display:grid;place-items:center;text-align:center;font-size:max(18px,calc(var(--u)*1.6));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*1)}

/* ===== Big view ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.7);cursor:zoom-out}
.modal figure{max-width:min(94vw,900px);text-align:center;color:#fff8e8;font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:1.5rem}
.modal img{max-width:100%;max-height:82dvh;display:block;margin:0 auto 10px;border:8px solid #fffdf6;box-shadow:0 18px 50px rgba(0,0,0,.5)}

@media (prefers-reduced-motion:reduce){.cam{transition:none}}

/* ===== Phones held upright: stack the two equal pages ===== */
@media (max-width:760px),(max-aspect-ratio:1/1){
  .scene{padding:52px 12px 24px}
  .stage{--u:min(3.5vw,14px)}
  .pages{grid-template-columns:1fr;height:auto;min-height:0;gap:14px;overflow:visible;box-shadow:none;border-radius:0}
  .page{border-radius:14px;box-shadow:0 12px 30px rgba(0,0,0,.45),0 0 0 3px #b88a2e;padding:42px 32px 36px;min-height:460px}
  .cambox{height:150px}
  .add textarea{min-height:76px}
  .frame img,.locked-box{height:min(58vw,280px)}
  .note{max-height:150px}
}
</style>
</head>
<body>
<a class="back" href="/home#contents">← Table of contents</a>

<main class="scene">
  <div class="stage">

<?php if (!$me): ?>
    <div class="pages"><section class="page left" style="grid-column:1/-1"><p class="none">Your account isn't linked to a couple yet.</p></section></div>
<?php else: ?>
    <div class="pages">
      <section class="page left" aria-label="Add a photo">
        <form class="add" id="add" autocomplete="off">
          <div class="cambox" id="cambox">
            <button type="button" class="cam" id="cam" aria-label="Choose a photo">
              <svg viewBox="0 0 200 150" aria-hidden="true">
                <rect x="68" y="10" width="64" height="26" rx="7" fill="#c98a4b" stroke="#5b3a29" stroke-width="5"/>
                <rect x="10" y="28" width="180" height="112" rx="20" fill="#eab87a" stroke="#5b3a29" stroke-width="5"/>
                <path d="M10 48V48a20 20 0 0 1 20-20H170a20 20 0 0 1 20 20V62H10Z" fill="#c98a4b" stroke="#5b3a29" stroke-width="5" stroke-linejoin="round"/>
                <rect x="146" y="38" width="26" height="14" rx="4" fill="#fff3d6" stroke="#5b3a29" stroke-width="3"/>
                <circle cx="100" cy="97" r="41" fill="#5b3a29"/>
                <circle cx="100" cy="97" r="31" fill="#8a6a52"/>
                <circle cx="100" cy="97" r="20" fill="#e9c593"/>
                <circle cx="92" cy="89" r="6" fill="#fff8e8" fill-opacity=".85"/>
                <circle cx="34" cy="46" r="5" fill="#fff3d6" stroke="#5b3a29" stroke-width="2"/>
              </svg>
            </button>
            <button type="button" class="shot" id="shot" aria-label="Change photo" hidden><img id="preview" alt="Your chosen photo"></button>
            <div class="flash" id="flash"></div>
          </div>
          <input type="file" id="file" accept="image/*" class="sr" tabindex="-1">
          <p class="hint" id="hint">tap the camera to pick a photo</p>
          <label class="sr" for="title">Name this photo</label>
          <input type="text" id="title" maxlength="80" placeholder="name it (e.g. Arcade Date)">
          <div class="daterow">
            <label for="taken">when was it taken?</label>
            <input type="date" id="taken" min="1900-01-01" required>
          </div>
          <label class="sr" for="noteIn">Note (optional)</label>
          <textarea id="noteIn" maxlength="1000" placeholder="a little note (optional)…"></textarea>
          <button class="go" id="send" type="submit">Add to our journey 📸</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="Our photos">
        <svg class="sun-deco" viewBox="0 0 80 80" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <defs><radialGradient id="sg" cx="50%" cy="50%" r="50%"><stop offset="0%" stop-color="#ffe97a"/><stop offset="55%" stop-color="#f5b400"/><stop offset="100%" stop-color="#c47e00"/></radialGradient></defs>
          <g stroke="#b88a2e" stroke-linecap="round">
            <line x1="40" y1="4"  x2="40" y2="14" stroke-width="2.5"/>
            <line x1="40" y1="66" x2="40" y2="76" stroke-width="2.5"/>
            <line x1="4"  y1="40" x2="14" y2="40" stroke-width="2.5"/>
            <line x1="66" y1="40" x2="76" y2="40" stroke-width="2.5"/>
            <line x1="12" y1="12" x2="19" y2="19" stroke-width="2"/>
            <line x1="61" y1="61" x2="68" y2="68" stroke-width="2"/>
            <line x1="68" y1="12" x2="61" y2="19" stroke-width="2"/>
            <line x1="12" y1="68" x2="19" y2="61" stroke-width="2"/>
          </g>
          <circle cx="40" cy="40" r="20" fill="url(#sg)" stroke="#b88a2e" stroke-width="1.5"/>
          <circle cx="40" cy="40" r="13" fill="none" stroke="rgba(255,240,100,.55)" stroke-width="1"/>
        </svg>
        <p class="none" id="none">No photos yet.<br>Take the first one ♥</p>
        <div class="view" id="view" hidden>
          <div class="frame" id="frame">
            <button type="button" id="big" aria-label="View big photo"><img id="img" alt=""></button>
            <div class="locked-box" id="lockedBox" hidden>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>
              </svg>
              <span>Locked Bucket List Memory</span>
              <a id="unlockLink" href="/bucketlist">Unlock with proof photo →</a>
            </div>
          </div>
          <p class="cap" id="cap"></p>
          <p class="taken" id="takenOn"></p>
          <p class="note" id="note"></p>
          <p class="meta"><span id="meta"></span><button type="button" class="link" id="del" hidden>delete</button></p>
          <div class="nav">
            <button type="button" class="arr" id="prev" aria-label="Previous photo">‹</button>
            <span class="count" id="count" aria-live="polite"></span>
            <button type="button" class="arr" id="next" aria-label="Next photo">›</button>
          </div>
        </div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden role="dialog" aria-modal="true" aria-label="Big photo">
  <figure><img id="bigImg" alt=""><figcaption id="bigCap"></figcaption></figure>
</div>

<script>
window.JOURNEY = <?= $boot ?>;
(function () {
  var D = window.JOURNEY, form = document.getElementById('add');
  if (!form) return;
  var $ = function (id) { return document.getElementById(id); };
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var photos = D.photos.slice(), idx = photos.length - 1, file = null, previewUrl = null;

  /* ---- choose a photo ---- */
  function pickPhoto() { $('file').click(); }
  $('cam').addEventListener('click', pickPhoto);
  $('shot').addEventListener('click', pickPhoto);
  $('file').addEventListener('change', function () {
    var f = this.files && this.files[0];
    if (!f) return;
    if (f.type && f.type.indexOf('image/') !== 0) { showErr('Please choose a photo (JPG, PNG…).'); this.value = ''; return; }
    file = f; showErr('');
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = URL.createObjectURL(f);
    $('preview').src = previewUrl;
    $('cam').hidden = true; $('shot').hidden = false;
    $('hint').textContent = 'tap the photo to change it';
  });
  function resetForm() {
    file = null; $('file').value = ''; $('title').value = ''; $('taken').value = ''; $('noteIn').value = '';
    if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
    $('shot').hidden = true; $('cam').hidden = false;
    $('hint').textContent = 'tap the camera to pick a photo';
  }

  /* ---- shrink the photo first (phone photos are huge) ---- */
  async function shrink(f) {
    var bmp = await createImageBitmap(f), s = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    var c = document.createElement('canvas'); c.width = Math.round(bmp.width * s); c.height = Math.round(bmp.height * s);
    var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
    var q = 0.86, blob;
    do { blob = await new Promise(function (r) { c.toBlob(r, 'image/jpeg', q); }); q -= 0.12; } while (blob && blob.size > 3500000 && q > 0.3);
    if (!blob) throw new Error('blob');
    return blob;
  }

  function showErr(m) { $('err').textContent = m || ''; }
  function post(fd) {
    return fetch('/journey', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }
  function flash() {
    if (!reduce) $('flash').animate([{ opacity: 0 }, { opacity: 1, offset: .15 }, { opacity: 0 }], { duration: 520, easing: 'ease-out' });
  }

  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    var title = $('title').value.trim();
    if (!file) { showErr('Choose a photo first ♥'); return; }
    if (!title) { showErr('Give your photo a name.'); $('title').focus(); return; }
    var taken = $('taken').value;
    if (!taken) { showErr('Pick the date this photo was taken.'); $('taken').focus(); return; }
    var send = $('send'); send.disabled = true; send.textContent = 'Developing…'; showErr('');
    var blob;
    try { blob = await shrink(file); }
    catch (x) { showErr("That photo can't be opened. Try a JPG or PNG."); send.disabled = false; send.textContent = 'Add to our journey 📸'; return; }
    flash();
    var fd = new FormData();
    fd.append('csrf', D.csrf); fd.append('action', 'add'); fd.append('title', title); fd.append('taken_on', taken);
    fd.append('note', $('noteIn').value.trim()); fd.append('photo', blob, 'photo.jpg');
    var res = await post(fd);
    send.disabled = false; send.textContent = 'Add to our journey 📸';
    if (res.ok && res.photo) {
      photos.push(res.photo); sortPhotos();
      idx = photos.findIndex(function (x) { return x.id === res.photo.id; }); resetForm(); show('pop');
    } else showErr(res.error || 'Could not save your photo. Please try again.');
  });

  /* ---- the photo on the right page ---- */
  $('taken').max = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });
  function sortPhotos() {
    photos.sort(function (a, b) {
      var da = a.taken_on || '9999-99-99', db = b.taken_on || '9999-99-99';
      return da === db ? (a.created_at < b.created_at ? -1 : 1) : (da < db ? -1 : 1);
    });
  }
  function day(s) {
    try { return new Date(s + 'T00:00:00Z').toLocaleDateString('en-PH', { timeZone: 'UTC', dateStyle: 'long' }); } catch (x) { return ''; }
  }
  function when(iso) {
    try { return new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' }); } catch (x) { return ''; }
  }
  function src(p) { return '/journey?img=' + encodeURIComponent(p.id); }
  function show(mode, dir) {
    var has = photos.length > 0;
    $('none').hidden = has; $('view').hidden = !has;
    if (!has) return;
    var p = photos[idx];
    var locked = !!p.is_locked;
    $('big').hidden = locked;
    $('lockedBox').hidden = !locked;
    if (locked) {
      $('img').removeAttribute('src');
      $('unlockLink').href = p.bucket_item_id ? ('/bucketlist?unlock=' + encodeURIComponent(p.bucket_item_id)) : '/bucketlist';
    } else {
      $('img').src = src(p); $('img').alt = p.title;
    }
    $('cap').textContent = p.title;
    $('takenOn').textContent = locked ? '🔒 Waiting to be unlocked' : (p.taken_on ? day(p.taken_on) : '');
    $('note').textContent = p.note || ''; $('note').hidden = !p.note;
    $('meta').textContent = (p.author_id === D.me ? 'You' : (D.names[p.author_id] || 'Your partner')) + ' added this';
    $('del').hidden = p.author_id !== D.me;
    $('count').textContent = (idx + 1) + ' / ' + photos.length;
    $('prev').disabled = idx <= 0; $('next').disabled = idx >= photos.length - 1;
    [idx - 1, idx + 1].forEach(function (i) { if (photos[i] && !photos[i].is_locked) (new Image()).src = src(photos[i]); });
    if (reduce) return;
    var fr = $('frame');
    if (mode === 'pop') fr.animate([{ transform: 'scale(.2) rotate(-14deg)', opacity: 0 }, { transform: 'scale(1.07) rotate(2deg)', opacity: 1, offset: .7 }, { transform: 'scale(1) rotate(-1deg)', opacity: 1 }], { duration: 650, easing: 'ease-out' });
    else if (mode === 'turn') fr.animate([{ transform: 'translateX(' + dir * 30 + 'px) rotate(' + dir * 4 + 'deg)', opacity: 0 }, { transform: 'rotate(-1deg)', opacity: 1 }], { duration: 280, easing: 'ease-out' });
  }
  $('prev').addEventListener('click', function () { if (idx > 0) { idx--; show('turn', -1); } });
  $('next').addEventListener('click', function () { if (idx < photos.length - 1) { idx++; show('turn', 1); } });
  document.addEventListener('keydown', function (e) {
    if (e.target.matches && e.target.matches('input,textarea')) return;
    if (e.key === 'ArrowLeft') $('prev').click(); else if (e.key === 'ArrowRight') $('next').click();
  });
  show();

  $('del').addEventListener('click', function () {
    var p = photos[idx];
    if (!p || !confirm('Remove this photo from our journey?')) return;
    var fd = new FormData(); fd.append('csrf', D.csrf); fd.append('action', 'delete'); fd.append('id', p.id);
    post(fd).then(function (r) {
      if (!r.ok) { alert('Could not delete that photo. Please try again.'); return; }
      photos.splice(idx, 1); idx = Math.max(0, Math.min(idx, photos.length - 1)); show();
    });
  });

  /* ---- big view ---- */
  var modal = $('modal');
  $('big').addEventListener('click', function () {
    var p = photos[idx]; if (!p) return;
    $('bigImg').src = src(p); $('bigImg').alt = p.title; $('bigCap').textContent = p.title; modal.hidden = false;
  });
  modal.addEventListener('click', function () { modal.hidden = true; });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') modal.hidden = true; });
})();
</script>
</body>
</html>