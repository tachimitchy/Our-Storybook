<?php
require_once __DIR__ . '/../lib/auth.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

const BUCKET = 'journey';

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

function upload_optional_photo(array $me, string $jwt, string $prefix = 'plans-'): array {
  $f = $_FILES['photo'] ?? null;
  if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return ['ok' => true, 'path' => null];
  if (($f['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) {
    return ['ok' => false, 'error' => 'Could not read that photo.'];
  }
  if ($f['size'] > 4000000) return ['ok' => false, 'error' => 'That photo is too big. Try a smaller one.'];
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
  $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
  if (!isset($exts[$mime]) || !@getimagesize($f['tmp_name'])) {
    return ['ok' => false, 'error' => 'Please use a JPG, PNG or WebP photo.'];
  }
  $path = $me['couple_id'] . '/' . $prefix . bin2hex(random_bytes(16)) . '.' . $exts[$mime];
  $put  = storage_call('POST', storage_url($path), file_get_contents($f['tmp_name']), $jwt, ['Content-Type: ' . $mime, 'x-upsert: false']);
  if (!$put['ok']) return ['ok' => false, 'error' => 'Could not upload the photo. Please try again.'];
  return ['ok' => true, 'path' => $path];
}

// Serve an attached plan photo
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['img'])) {
  $id = (string)$_GET['img'];
  if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) { http_response_code(404); exit; }
  $r = rest('GET', '/rest/v1/little_plans?select=photo_path&limit=1&id=eq.' . rawurlencode($id), null, $jwt);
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

// Couple profiles
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&order=created_at.asc', null, $jwt);
$people = $pr['ok'] ? $pr['data'] : [];
$me = null;
$names = [];
foreach ($people as $p) {
  $names[$p['id']] = $p['display_name'];
  if ($p['id'] === ($user['id'] ?? '')) $me = $p;
}

if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) reply(['ok' => false, 'error' => 'This page expired. Please refresh.'], 403);
  $action   = (string)($_POST['action'] ?? '');
  $id       = (string)($_POST['id'] ?? '');
  $title    = trim((string)($_POST['title'] ?? ''));
  $note     = trim((string)($_POST['note'] ?? ''));
  $location = trim((string)($_POST['location'] ?? ''));
  $planned  = trim((string)($_POST['planned_on'] ?? ''));

  if ($action === 'add' || $action === 'update') {
    if ($title === '' || mb_strlen($title) > 100) reply(['ok' => false, 'error' => 'Write a plan title (up to 100 letters).'], 422);
    if (mb_strlen($note) > 2000)                 reply(['ok' => false, 'error' => 'That note is too long (2000 letters max).'], 422);
    if (mb_strlen($location) > 200)              reply(['ok' => false, 'error' => 'Location is too long (200 letters max).'], 422);
    if ($planned !== '') {
      if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $planned, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || (int)$dm[1] < 1900) {
        reply(['ok' => false, 'error' => 'Please pick a valid date.'], 422);
      }
    }
  }

  if ($action === 'add') {
    $up = upload_optional_photo($me, $jwt);
    if (!$up['ok']) reply(['ok' => false, 'error' => $up['error']], 422);
    $path = $up['path'];

    $r = rest('POST', '/rest/v1/little_plans', [
      'couple_id'  => $me['couple_id'],
      'author_id'  => $me['id'],
      'title'      => $title,
      'note'       => $note === '' ? null : $note,
      'planned_on' => $planned === '' ? null : $planned,
      'location'   => $location === '' ? null : $location,
      'photo_path' => $path,
    ], $jwt, ['Prefer: return=representation']);

    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) {
      if ($path) storage_call('DELETE', storage_url($path), null, $jwt);
      reply(['ok' => false, 'error' => 'Could not save your plan. Please try again.'], 500);
    }
    $row['has_photo'] = !empty($row['photo_path']);
    unset($row['photo_path']);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'update') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad plan.'], 422);
    $curR = rest('GET', '/rest/v1/little_plans?select=id,photo_path&limit=1&id=eq.' . rawurlencode($id), null, $jwt);
    $curRow = $curR['ok'] ? ($curR['data'][0] ?? null) : null;
    if (!$curRow) reply(['ok' => false, 'error' => 'Plan not found.'], 404);

    $oldPath = $curRow['photo_path'] ?? null;
    $newPath = $oldPath;
    $removePhoto = ((string)($_POST['remove_photo'] ?? '') === '1');

    $up = upload_optional_photo($me, $jwt);
    if (!$up['ok']) reply(['ok' => false, 'error' => $up['error']], 422);

    if ($up['path']) {
      $newPath = $up['path'];
    } elseif ($removePhoto) {
      $newPath = null;
    }

    $r = rest('PATCH', '/rest/v1/little_plans?id=eq.' . rawurlencode($id), [
      'title'      => $title,
      'note'       => $note === '' ? null : $note,
      'planned_on' => $planned === '' ? null : $planned,
      'location'   => $location === '' ? null : $location,
      'photo_path' => $newPath,
      'edited_at'  => gmdate('c'),
    ], $jwt, ['Prefer: return=representation']);

    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) {
      if ($up['path']) storage_call('DELETE', storage_url($up['path']), null, $jwt);
      reply(['ok' => false, 'error' => 'Could not save your changes.'], 500);
    }
    if ($oldPath && ($up['path'] || $removePhoto) && $oldPath !== $newPath) {
      storage_call('DELETE', storage_url($oldPath), null, $jwt);
    }
    $row['has_photo'] = !empty($row['photo_path']);
    unset($row['photo_path']);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'delete') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad plan.'], 422);
    $r = rest('DELETE', '/rest/v1/little_plans?select=id,photo_path&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if ($row && !empty($row['photo_path'])) storage_call('DELETE', storage_url((string)$row['photo_path']), null, $jwt);
    reply(['ok' => (bool)$row]);
  }
  reply(['ok' => false], 400);
}

$items = [];
if ($me) {
  $hr = rest('GET', '/rest/v1/little_plans?select=id,author_id,title,note,planned_on,location,photo_path,created_at,edited_at&order=created_at.desc&limit=300', null, $jwt);
  if ($hr['ok']) {
    foreach ($hr['data'] as $row) {
      $row['has_photo'] = !empty($row['photo_path']);
      unset($row['photo_path']);
      $items[] = $row;
    }
  }
}

$boot = json_encode([
  'me' => $me['id'] ?? '', 'names' => $names, 'items' => $items, 'csrf' => $csrf,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#d9b98a">
<title>Our Little Plans</title>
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

/* ===== Left page: Plan notepad ===== */
.pad{position:relative;height:100%;display:flex;flex-direction:column;padding:calc(var(--u)*.95) calc(var(--u)*.9) calc(var(--u)*.8);
  background:#fffaf0;border-radius:4px 4px 8px 8px;transform:rotate(-1deg);
  box-shadow:0 calc(var(--u)*.35) calc(var(--u)*1) rgba(91,58,41,.3),0 1px 0 rgba(255,255,255,.6) inset}
.pad::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.65);width:calc(var(--u)*4.8);height:calc(var(--u)*1.3);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.75);border:1px solid rgba(184,138,46,.3)}
.pad-h{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;text-align:center;font-size:max(18px,calc(var(--u)*1.5));line-height:1.05;margin-bottom:calc(var(--u)*.4)}
.pad input[type=text],.pad input[type=date],.pad textarea{
  width:100%;margin-bottom:calc(var(--u)*.4);padding:0 calc(var(--u)*.65);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(16px,calc(var(--u)*1.35));color:var(--ink);
  background:rgba(255,250,235,.85);border:1.5px solid rgba(184,138,46,.55);border-radius:8px;outline:none}
.pad input[type=text],.pad input[type=date]{height:max(30px,calc(var(--u)*2.25))}
.pad textarea{flex:1;min-height:calc(var(--u)*3.5);padding-top:calc(var(--u)*.25);resize:none;line-height:1.25em;border-radius:0;border-left:0;border-right:0;
  background-color:transparent;background-image:repeating-linear-gradient(transparent 0,transparent calc(1.25em - 1px),rgba(91,58,41,.18) calc(1.25em - 1px),rgba(91,58,41,.18) 1.25em);background-attachment:local}
.pad input:focus,.pad textarea:focus{border-color:var(--rose)}
.pad ::placeholder{color:rgba(91,58,41,.48);font-weight:500}
.optrow{display:flex;align-items:center;gap:calc(var(--u)*.4);margin-bottom:calc(var(--u)*.4)}
.optrow label{font-size:max(14px,calc(var(--u)*1.15));color:var(--ink-soft);white-space:nowrap}
.optrow input{margin-bottom:0!important;flex:1;min-width:0}
.phbtn{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;height:max(30px,calc(var(--u)*2.2));margin-bottom:calc(var(--u)*.4);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(15px,calc(var(--u)*1.2));color:var(--ink);cursor:pointer;
  background:rgba(246,232,200,.7);border:1.5px dashed rgba(184,138,46,.75);border-radius:8px}
.phprev{display:flex;align-items:center;gap:8px;margin-bottom:calc(var(--u)*.4);padding:4px 8px;background:rgba(246,232,200,.6);border-radius:8px}
.phprev img{width:38px;height:38px;object-fit:cover;border-radius:5px;border:1px solid var(--gold)}
.phprev span{flex:1;font-size:max(14px,calc(var(--u)*1.1));overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.phprev button{border:0;background:none;color:#a3223d;font-family:'Caveat',cursive;font-weight:700;font-size:max(14px,calc(var(--u)*1.1));cursor:pointer;text-decoration:underline}
.go{width:100%;height:max(36px,calc(var(--u)*2.6));font-family:'Caveat',cursive;font-weight:700;font-size:max(17px,calc(var(--u)*1.5));
  color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;
  box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1em;margin-top:calc(var(--u)*.25);text-align:center;font-weight:700;font-size:max(14px,calc(var(--u)*1.1));color:#a3223d;line-height:1.05}

/* ===== Right page: Plans list ===== */
.list{height:100%;overflow-y:auto;display:flex;flex-direction:column;gap:calc(var(--u)*.65);padding:calc(var(--u)*.3);
  scrollbar-width:thin;scrollbar-color:rgba(184,138,46,.6) transparent}
.card{position:relative;padding:calc(var(--u)*.65) calc(var(--u)*.75);background:#fffdf6;border:1.5px solid rgba(184,138,46,.55);border-radius:10px;
  box-shadow:0 3px 8px rgba(91,58,41,.16);cursor:pointer;transition:transform .14s,border-color .14s}
.card:hover{transform:translateY(-2px);border-color:var(--rose)}
.card-top{display:flex;gap:calc(var(--u)*.6);align-items:flex-start}
.card-thumb{width:calc(var(--u)*3.8);height:calc(var(--u)*3.8);flex:0 0 auto;border-radius:6px;object-fit:cover;border:1.5px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.2)}
.card-main{flex:1;min-width:0}
.card-title{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(17px,calc(var(--u)*1.38));line-height:1.12;color:var(--ink)}
.card-badges{display:flex;flex-wrap:wrap;gap:4px 8px;margin-top:3px;font-size:max(13px,calc(var(--u)*1.05));color:var(--ink-soft)}
.maplink{color:#a3223d;font-weight:700;text-decoration:underline}
.card-note{margin-top:4px;font-size:max(15px,calc(var(--u)*1.18));line-height:1.12;color:var(--ink);
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.none{height:100%;display:grid;place-items:center;text-align:center;font-size:max(18px,calc(var(--u)*1.6));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*1)}

/* ===== Modal ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.6);overflow:auto}
.sheet{width:100%;max-width:460px;max-height:88dvh;overflow:auto;display:flex;flex-direction:column;gap:8px;padding:24px 22px 18px;
  background:#fffaf0;border:2px solid var(--gold);border-radius:16px;box-shadow:0 18px 50px rgba(0,0,0,.45)}
.sheet h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.7rem;line-height:1.1}
.sheet img.mimg{width:100%;max-height:240px;object-fit:cover;border-radius:10px;border:3px solid #fff;box-shadow:0 4px 12px rgba(91,58,41,.25)}
.sheet .mbadges{display:flex;flex-wrap:wrap;gap:8px 14px;font-size:1.25rem;color:var(--ink-soft)}
.sheet .txt{font-size:1.45rem;line-height:1.25;white-space:pre-wrap;word-wrap:break-word;padding:6px 0}
.sheet input[type=text],.sheet input[type=date],.sheet textarea{
  width:100%;padding:7px 10px;font-family:'Caveat',cursive;font-weight:700;font-size:1.35rem;color:var(--ink);
  background:rgba(255,250,235,.9);border:1.5px solid rgba(184,138,46,.65);border-radius:8px;outline:none}
.sheet textarea{min-height:90px;resize:vertical}
.sheet .meta{font-size:1.1rem;color:var(--ink-soft)}
.sheet .row{display:flex;gap:8px;justify-content:flex-end;margin-top:6px;flex-wrap:wrap}
.ghost{height:38px;padding:0 16px;font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink);cursor:pointer;
  background:rgba(255,250,235,.7);border:1.5px solid rgba(91,58,41,.4);border-radius:999px}
.ghost.del{color:#a3223d}
.ghost.main{color:#fff8e8;background:linear-gradient(#e07a90,#c9566f);border-color:var(--gold)}
.ghost:disabled{opacity:.6;cursor:wait}

@media (max-width:760px),(max-aspect-ratio:1/1){
  .scene{padding:52px 12px 24px}
  .stage{--u:min(3.5vw,14px)}
  .pages{grid-template-columns:1fr;height:auto;min-height:0;gap:14px;overflow:visible;box-shadow:none;border-radius:0}
  .page{border-radius:14px;box-shadow:0 12px 30px rgba(0,0,0,.45),0 0 0 3px #b88a2e;padding:42px 32px 36px}
  .pad{height:auto}
  .pad textarea{min-height:90px}
  .list{height:auto;overflow:visible}
  .none{height:120px}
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
      <section class="page left" aria-label="Add a little plan">
        <form class="pad" id="pad" autocomplete="off">
          <h1 class="pad-h">Our Little Plans</h1>
          <label class="sr" for="title">Plan title</label>
          <input type="text" id="title" maxlength="100" placeholder="what do we want to do? (e.g. Cozy Cafe Date)" required>
          <div class="optrow">
            <label for="plannedOn">📅 Date</label>
            <input type="date" id="plannedOn">
          </div>
          <label class="sr" for="location">Location (optional)</label>
          <input type="text" id="location" maxlength="200" placeholder="📍 location (optional, opens in Maps)">
          <input type="file" id="file" accept="image/*" class="sr" tabindex="-1">
          <button type="button" class="phbtn" id="pickBtn">📷 Attach a photo (optional)</button>
          <div class="phprev" id="phPrev" hidden>
            <img id="phImg" alt="Chosen photo">
            <span id="phName">Photo ready</span>
            <button type="button" id="phClear">remove</button>
          </div>
          <label class="sr" for="note">Notes (optional)</label>
          <textarea id="note" maxlength="2000" placeholder="notes or ideas for this plan (optional)…"></textarea>
          <button class="go" id="send" type="submit">Pin our plan 📌</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="Saved plans">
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
        <p class="none" id="none">No plans yet.<br>Dream up the first one ♥</p>
        <div class="list" id="list" hidden></div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden>
  <div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="mHead">
    <h2 id="mHead"></h2>
    <div id="mView">
      <img class="mimg" id="mImg" alt="" hidden>
      <div class="mbadges" id="mBadges"></div>
      <p class="txt" id="mText"></p>
    </div>
    <div id="mEditBox" hidden>
      <input type="text" id="eTitle" maxlength="100" placeholder="Plan title">
      <input type="date" id="eDate" style="margin-top:6px">
      <input type="text" id="eLoc" maxlength="200" placeholder="Location (optional)" style="margin-top:6px">
      <textarea id="eNote" maxlength="2000" placeholder="Notes (optional)" style="margin-top:6px"></textarea>
      <input type="file" id="eFile" accept="image/*" class="sr" tabindex="-1">
      <div style="display:flex;gap:8px;align-items:center;margin-top:6px;flex-wrap:wrap">
        <button type="button" class="ghost" id="ePickBtn">📷 Change/Add photo</button>
        <button type="button" class="ghost del" id="eRemPhoto" hidden>Remove photo</button>
        <span id="ePhStatus" style="font-size:1.1rem;color:var(--ink-soft)"></span>
      </div>
    </div>
    <p class="meta" id="mMeta"></p>
    <p class="err" id="mErr" role="alert"></p>
    <div class="row">
      <button type="button" class="ghost del" id="mDel" hidden>Delete</button>
      <button type="button" class="ghost" id="mEditBtn" hidden>Edit</button>
      <button type="button" class="ghost" id="mCancel" hidden>Cancel</button>
      <button type="button" class="ghost main" id="mSave" hidden>Save</button>
      <button type="button" class="ghost" id="mClose">Close</button>
    </div>
  </div>
</div>

<script>
window.PLANS = <?= $boot ?>;
(function () {
  var P = window.PLANS, pad = document.getElementById('pad');
  if (!pad) return;
  var $ = function (id) { return document.getElementById(id); };
  var items = P.items.slice(), file = null, previewUrl = null;
  var editFile = null, editRemovePhoto = false, cur = null;

  function showErr(m) { $('err').textContent = m || ''; }
  function who(n) { return n.author_id === P.me ? 'You' : (P.names[n.author_id] || 'Your partner'); }
  function day(s) {
    try { return new Date(s + 'T00:00:00Z').toLocaleDateString('en-PH', { timeZone: 'UTC', dateStyle: 'medium' }); } catch (e) { return s; }
  }
  function when(iso) {
    try { return new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' }); } catch (e) { return ''; }
  }
  function mapUrl(loc) {
    return 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(loc);
  }
  function imgSrc(id) { return '/plans?img=' + encodeURIComponent(id); }

  async function shrink(f) {
    var bmp = await createImageBitmap(f), s = Math.min(1, 1400 / Math.max(bmp.width, bmp.height));
    var c = document.createElement('canvas'); c.width = Math.round(bmp.width * s); c.height = Math.round(bmp.height * s);
    var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
    var q = 0.85, blob;
    do { blob = await new Promise(function (r) { c.toBlob(r, 'image/jpeg', q); }); q -= 0.12; } while (blob && blob.size > 3500000 && q > 0.3);
    if (!blob) throw new Error('blob');
    return blob;
  }

  function post(fd) {
    return fetch('/plans', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }

  /* ---- Add form photo picker ---- */
  $('pickBtn').addEventListener('click', function () { $('file').click(); });
  $('file').addEventListener('change', function () {
    var f = this.files && this.files[0];
    if (!f) return;
    if (f.type && f.type.indexOf('image/') !== 0) { showErr('Please choose an image file.'); this.value = ''; return; }
    file = f; showErr('');
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = URL.createObjectURL(f);
    $('phImg').src = previewUrl; $('phName').textContent = f.name || 'Photo ready';
    $('pickBtn').hidden = true; $('phPrev').hidden = false;
  });
  function clearAddPhoto() {
    file = null; $('file').value = '';
    if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
    $('phPrev').hidden = true; $('pickBtn').hidden = false;
  }
  $('phClear').addEventListener('click', clearAddPhoto);

  function render() {
    var list = $('list');
    list.textContent = '';
    items.forEach(function (it) {
      var card = document.createElement('article');
      card.className = 'card'; card.tabIndex = 0;
      card.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('a')) return;
        openModal(it);
      });
      card.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openModal(it); }
      });

      var top = document.createElement('div'); top.className = 'card-top';
      if (it.has_photo) {
        var im = document.createElement('img'); im.className = 'card-thumb'; im.src = imgSrc(it.id); im.alt = it.title;
        top.appendChild(im);
      }
      var main = document.createElement('div'); main.className = 'card-main';
      var t = document.createElement('div'); t.className = 'card-title'; t.textContent = it.title;
      main.appendChild(t);

      var badges = document.createElement('div'); badges.className = 'card-badges';
      if (it.planned_on) {
        var sp = document.createElement('span'); sp.textContent = '📅 ' + day(it.planned_on); badges.appendChild(sp);
      }
      if (it.location) {
        var a = document.createElement('a');
        a.className = 'maplink'; a.href = mapUrl(it.location); a.target = '_blank'; a.rel = 'noopener noreferrer';
        a.textContent = '📍 ' + it.location;
        badges.appendChild(a);
      }
      if (badges.childNodes.length) main.appendChild(badges);
      if (it.note) {
        var nt = document.createElement('p'); nt.className = 'card-note'; nt.textContent = it.note;
        main.appendChild(nt);
      }
      top.appendChild(main); card.appendChild(top);
      list.appendChild(card);
    });
    $('none').hidden = items.length > 0;
    list.hidden = items.length === 0;
  }
  render();

  pad.addEventListener('submit', async function (e) {
    e.preventDefault();
    var title = $('title').value.trim();
    if (!title) { showErr('Write a plan title first ♥'); $('title').focus(); return; }
    showErr(''); $('send').disabled = true; $('send').textContent = 'Saving…';

    var fd = new FormData();
    fd.append('csrf', P.csrf); fd.append('action', 'add');
    fd.append('title', title);
    fd.append('planned_on', $('plannedOn').value);
    fd.append('location', $('location').value.trim());
    fd.append('note', $('note').value.trim());

    if (file) {
      try { fd.append('photo', await shrink(file), 'plan.jpg'); }
      catch (x) { showErr("That photo can't be opened. Try a JPG or PNG."); $('send').disabled = false; $('send').textContent = 'Pin our plan 📌'; return; }
    }

    var res = await post(fd);
    $('send').disabled = false; $('send').textContent = 'Pin our plan 📌';
    if (res.ok && res.item) {
      items.unshift(res.item);
      $('title').value = ''; $('plannedOn').value = ''; $('location').value = ''; $('note').value = '';
      clearAddPhoto(); render();
    } else {
      showErr(res.error || 'Could not save your plan.');
    }
  });

  /* ---- Modal: View / Edit / Delete ---- */
  function setEdit(on) {
    $('mView').hidden = on; $('mEditBox').hidden = !on;
    $('mEditBtn').hidden = on; $('mDel').hidden = on || !cur || cur.author_id !== P.me;
    $('mSave').hidden = !on; $('mCancel').hidden = !on; $('mClose').hidden = on;
    $('mErr').textContent = '';
  }

  function fillModal() {
    $('mHead').textContent = cur.title;
    var im = $('mImg');
    if (cur.has_photo) { im.src = imgSrc(cur.id) + '&t=' + Date.now(); im.alt = cur.title; im.hidden = false; }
    else { im.hidden = true; im.removeAttribute('src'); }

    var b = $('mBadges'); b.textContent = '';
    if (cur.planned_on) {
      var s = document.createElement('span'); s.textContent = '📅 ' + day(cur.planned_on); b.appendChild(s);
    }
    if (cur.location) {
      var a = document.createElement('a');
      a.className = 'maplink'; a.href = mapUrl(cur.location); a.target = '_blank'; a.rel = 'noopener noreferrer';
      a.textContent = '📍 Open "' + cur.location + '" in Maps ↗';
      b.appendChild(a);
    }
    $('mText').textContent = cur.note || ''; $('mText').hidden = !cur.note;
    $('mMeta').textContent = 'Added by ' + who(cur) + ' · ' + when(cur.created_at) + (cur.edited_at ? ' · edited ' + when(cur.edited_at) : '');
  }

  function openModal(it) {
    cur = it; editFile = null; editRemovePhoto = false;
    fillModal(); setEdit(false); $('modal').hidden = false; $('mClose').focus();
  }
  function closeModal() { $('modal').hidden = true; cur = null; }

  $('mClose').addEventListener('click', closeModal);
  $('modal').addEventListener('click', function (e) { if (e.target === $('modal') && $('mEditBox').hidden) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('modal').hidden) closeModal(); });

  $('mEditBtn').addEventListener('click', function () {
    editFile = null; editRemovePhoto = false; $('eFile').value = '';
    $('eTitle').value = cur.title || '';
    $('eDate').value = cur.planned_on || '';
    $('eLoc').value = cur.location || '';
    $('eNote').value = cur.note || '';
    $('eRemPhoto').hidden = !cur.has_photo;
    $('ePhStatus').textContent = cur.has_photo ? 'Current photo attached' : '';
    setEdit(true); $('eTitle').focus();
  });
  $('ePickBtn').addEventListener('click', function () { $('eFile').click(); });
  $('eFile').addEventListener('change', function () {
    var f = this.files && this.files[0];
    if (!f) return;
    editFile = f; editRemovePhoto = false;
    $('ePhStatus').textContent = 'New: ' + (f.name || 'photo');
    $('eRemPhoto').hidden = false;
  });
  $('eRemPhoto').addEventListener('click', function () {
    editFile = null; $('eFile').value = ''; editRemovePhoto = true;
    $('ePhStatus').textContent = 'Photo will be removed';
    $('eRemPhoto').hidden = true;
  });
  $('mCancel').addEventListener('click', function () { setEdit(false); });

  $('mSave').addEventListener('click', async function () {
    var title = $('eTitle').value.trim();
    if (!title) { $('mErr').textContent = 'Plan title cannot be empty.'; return; }
    $('mSave').disabled = true;
    var fd = new FormData();
    fd.append('csrf', P.csrf); fd.append('action', 'update'); fd.append('id', cur.id);
    fd.append('title', title); fd.append('planned_on', $('eDate').value);
    fd.append('location', $('eLoc').value.trim()); fd.append('note', $('eNote').value.trim());
    if (editRemovePhoto) fd.append('remove_photo', '1');
    if (editFile) {
      try { fd.append('photo', await shrink(editFile), 'plan.jpg'); }
      catch (x) { $('mErr').textContent = "That photo can't be opened."; $('mSave').disabled = false; return; }
    }
    var res = await post(fd);
    $('mSave').disabled = false;
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fillModal(); render(); setEdit(false);
    } else $('mErr').textContent = res.error || 'Could not save changes.';
  });

  $('mDel').addEventListener('click', async function () {
    if (!cur || !confirm('Delete this plan?')) return;
    var id = cur.id, fd = new FormData();
    fd.append('csrf', P.csrf); fd.append('action', 'delete'); fd.append('id', id);
    var res = await post(fd);
    if (res.ok) { items = items.filter(function (x) { return x.id !== id; }); render(); closeModal(); }
    else $('mErr').textContent = 'Could not delete that plan.';
  });
})();
</script>
</body>
</html>
