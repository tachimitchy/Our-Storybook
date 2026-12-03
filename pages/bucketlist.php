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
  $action = (string)($_POST['action'] ?? '');
  $id     = (string)($_POST['id'] ?? '');
  $title  = trim((string)($_POST['title'] ?? ''));
  $note   = trim((string)($_POST['note'] ?? ''));

  if ($action === 'add') {
    if ($title === '' || mb_strlen($title) > 120) reply(['ok' => false, 'error' => 'Write a bucket list item (up to 120 letters).'], 422);
    if (mb_strlen($note) > 1000)                  reply(['ok' => false, 'error' => 'That note is too long (1000 letters max).'], 422);

    // 1) Create the bucket list item
    $r = rest('POST', '/rest/v1/bucket_items', [
      'couple_id' => $me['couple_id'],
      'author_id' => $me['id'],
      'title'     => $title,
      'note'      => $note === '' ? null : $note,
    ], $jwt, ['Prefer: return=representation']);
    $item = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$item) reply(['ok' => false, 'error' => 'Could not save your bucket list item.'], 500);

    // 2) Create the linked LOCKED entry in journey_photos
    $jr = rest('POST', '/rest/v1/journey_photos', [
      'couple_id'      => $me['couple_id'],
      'author_id'      => $me['id'],
      'title'          => $title,
      'note'           => $note === '' ? null : $note,
      'is_locked'      => true,
      'bucket_item_id' => $item['id'],
    ], $jwt, ['Prefer: return=representation']);
    $jrow = $jr['ok'] ? ($jr['data'][0] ?? null) : null;

    if ($jrow) {
      $up = rest('PATCH', '/rest/v1/bucket_items?id=eq.' . rawurlencode($item['id']),
        ['journey_photo_id' => $jrow['id']], $jwt, ['Prefer: return=representation']);
      if ($up['ok'] && !empty($up['data'][0])) $item = $up['data'][0];
    }

    reply(['ok' => true, 'item' => $item]);
  }

  if ($action === 'update') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad item.'], 422);
    if ($title === '' || mb_strlen($title) > 120) reply(['ok' => false, 'error' => 'Write a bucket list item (up to 120 letters).'], 422);
    if (mb_strlen($note) > 1000)                  reply(['ok' => false, 'error' => 'That note is too long (1000 letters max).'], 422);

    $r = rest('PATCH', '/rest/v1/bucket_items?id=eq.' . rawurlencode($id), [
      'title'     => $title,
      'note'      => $note === '' ? null : $note,
      'edited_at' => gmdate('c'),
    ], $jwt, ['Prefer: return=representation']);
    $item = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$item) reply(['ok' => false, 'error' => 'Could not save your changes.'], 500);

    // Keep linked Journey entry title/note in sync
    if (!empty($item['journey_photo_id'])) {
      rest('PATCH', '/rest/v1/journey_photos?id=eq.' . rawurlencode((string)$item['journey_photo_id']), [
        'title' => $title,
        'note'  => $note === '' ? null : $note,
      ], $jwt);
    }

    reply(['ok' => true, 'item' => $item]);
  }

  if ($action === 'unlock') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad item.'], 422);

    $curR = rest('GET', '/rest/v1/bucket_items?select=*&limit=1&id=eq.' . rawurlencode($id), null, $jwt);
    $item = $curR['ok'] ? ($curR['data'][0] ?? null) : null;
    if (!$item) reply(['ok' => false, 'error' => 'Bucket list item not found.'], 404);

    $taken = trim((string)($_POST['taken_on'] ?? ''));
    $today = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $taken, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || (int)$dm[1] < 1900) {
      reply(['ok' => false, 'error' => 'Please pick the date this proof photo was taken.'], 422);
    }
    if ($taken > $today) reply(['ok' => false, 'error' => 'That date is still in the future.'], 422);

    $f = $_FILES['photo'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) {
      reply(['ok' => false, 'error' => 'Upload a proof photo to unlock this memory 📸'], 422);
    }
    if ($f['size'] > 4000000) reply(['ok' => false, 'error' => 'That photo is too big. Try a smaller one.'], 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime]) || !@getimagesize($f['tmp_name'])) {
      reply(['ok' => false, 'error' => 'Please use a JPG, PNG or WebP photo.'], 422);
    }

    $path = $me['couple_id'] . '/' . bin2hex(random_bytes(16)) . '.' . $exts[$mime];
    $put  = storage_call('POST', storage_url($path), file_get_contents($f['tmp_name']), $jwt, ['Content-Type: ' . $mime, 'x-upsert: false']);
    if (!$put['ok']) reply(['ok' => false, 'error' => 'Could not upload the proof photo.'], 500);

    $proofNote = trim((string)($_POST['note'] ?? ''));
    if (mb_strlen($proofNote) > 1000) $proofNote = mb_substr($proofNote, 0, 1000);

    $jid = (string)($item['journey_photo_id'] ?? '');
    if ($jid !== '') {
      $jr = rest('PATCH', '/rest/v1/journey_photos?id=eq.' . rawurlencode($jid), [
        'photo_path' => $path,
        'taken_on'   => $taken,
        'is_locked'  => false,
        'note'       => $proofNote === '' ? ($item['note'] ?? null) : $proofNote,
      ], $jwt, ['Prefer: return=representation']);
      $jrow = $jr['ok'] ? ($jr['data'][0] ?? null) : null;
    } else {
      $jr = rest('POST', '/rest/v1/journey_photos', [
        'couple_id'      => $me['couple_id'],
        'author_id'      => $me['id'],
        'title'          => $item['title'],
        'note'           => $proofNote === '' ? ($item['note'] ?? null) : $proofNote,
        'taken_on'       => $taken,
        'photo_path'     => $path,
        'is_locked'      => false,
        'bucket_item_id' => $item['id'],
      ], $jwt, ['Prefer: return=representation']);
      $jrow = $jr['ok'] ? ($jr['data'][0] ?? null) : null;
      $jid  = $jrow['id'] ?? '';
    }

    if (!$jrow) {
      storage_call('DELETE', storage_url($path), null, $jwt);
      reply(['ok' => false, 'error' => 'Could not unlock the Journey photo.'], 500);
    }

    $ur = rest('PATCH', '/rest/v1/bucket_items?id=eq.' . rawurlencode($id), [
      'completed_at'     => gmdate('c'),
      'completed_by'     => $me['id'],
      'journey_photo_id' => $jid,
    ], $jwt, ['Prefer: return=representation']);
    $updated = $ur['ok'] ? ($ur['data'][0] ?? null) : null;
    reply(['ok' => true, 'item' => $updated ?: $item]);
  }

  if ($action === 'delete') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad item.'], 422);
    $curR = rest('GET', '/rest/v1/bucket_items?select=id,journey_photo_id&limit=1&id=eq.' . rawurlencode($id), null, $jwt);
    $item = $curR['ok'] ? ($curR['data'][0] ?? null) : null;
    if (!$item) reply(['ok' => false, 'error' => 'Item not found.'], 404);

    if (!empty($item['journey_photo_id'])) {
      $jd = rest('DELETE', '/rest/v1/journey_photos?select=photo_path&id=eq.' . rawurlencode((string)$item['journey_photo_id']), null, $jwt, ['Prefer: return=representation']);
      $jrow = $jd['ok'] ? ($jd['data'][0] ?? null) : null;
      if ($jrow && !empty($jrow['photo_path'])) storage_call('DELETE', storage_url((string)$jrow['photo_path']), null, $jwt);
    }

    $r = rest('DELETE', '/rest/v1/bucket_items?select=id&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    reply(['ok' => $r['ok'] && !empty($r['data'])]);
  }
  reply(['ok' => false], 400);
}

$items = [];
if ($me) {
  $hr = rest('GET', '/rest/v1/bucket_items?select=id,author_id,title,note,journey_photo_id,completed_at,completed_by,created_at,edited_at&order=created_at.asc&limit=300', null, $jwt);
  $items = $hr['ok'] ? $hr['data'] : [];
}

$boot = json_encode([
  'me'     => $me['id'] ?? '',
  'names'  => $names,
  'items'  => $items,
  'csrf'   => $csrf,
  'unlock' => (string)($_GET['unlock'] ?? ''),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#d9b98a">
<title>Bucket List</title>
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

/* ===== Left page: Bucket List notepad ===== */
.pad{position:relative;height:100%;display:flex;flex-direction:column;padding:calc(var(--u)*1) calc(var(--u)*.95) calc(var(--u)*.85);
  background:#fffaf0;border-radius:4px 4px 8px 8px;transform:rotate(-1deg);
  box-shadow:0 calc(var(--u)*.35) calc(var(--u)*1) rgba(91,58,41,.3),0 1px 0 rgba(255,255,255,.6) inset}
.pad::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.65);width:calc(var(--u)*4.8);height:calc(var(--u)*1.3);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.75);border:1px solid rgba(184,138,46,.3)}
.pad-h{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;text-align:center;font-size:max(18px,calc(var(--u)*1.55));line-height:1.05;margin-bottom:calc(var(--u)*.35)}
.sub{text-align:center;font-size:max(13px,calc(var(--u)*1.08));color:var(--ink-soft);margin-bottom:calc(var(--u)*.45);line-height:1.1}
.pad input[type=text],.pad textarea{
  width:100%;margin-bottom:calc(var(--u)*.45);padding:0 calc(var(--u)*.65);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(17px,calc(var(--u)*1.4));color:var(--ink);
  background:rgba(255,250,235,.85);border:1.5px solid rgba(184,138,46,.55);border-radius:8px;outline:none}
.pad input[type=text]{height:max(34px,calc(var(--u)*2.5))}
.pad textarea{flex:1;min-height:calc(var(--u)*4);padding-top:calc(var(--u)*.3);resize:none;line-height:1.3em;border-radius:0;border-left:0;border-right:0;
  background-color:transparent;background-image:repeating-linear-gradient(transparent 0,transparent calc(1.3em - 1px),rgba(91,58,41,.18) calc(1.3em - 1px),rgba(91,58,41,.18) 1.3em);background-attachment:local}
.pad input:focus,.pad textarea:focus{border-color:var(--rose)}
.pad ::placeholder{color:rgba(91,58,41,.48);font-weight:500}
.go{width:100%;height:max(38px,calc(var(--u)*2.7));font-family:'Caveat',cursive;font-weight:700;font-size:max(17px,calc(var(--u)*1.5));
  color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;
  box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1em;margin-top:calc(var(--u)*.25);text-align:center;font-weight:700;font-size:max(14px,calc(var(--u)*1.1));color:#a3223d;line-height:1.05}

/* ===== Right page: Numbered notepad ===== */
.notepad{height:100%;display:flex;flex-direction:column;padding:calc(var(--u)*.7) calc(var(--u)*.8);background:#fffdf6;
  border-radius:6px;border:1.5px solid rgba(184,138,46,.5);box-shadow:0 4px 14px rgba(91,58,41,.2)}
.np-head{display:flex;align-items:center;justify-content:space-between;padding-bottom:calc(var(--u)*.4);border-bottom:1.5px dashed rgba(184,138,46,.5);margin-bottom:calc(var(--u)*.4)}
.np-head h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:max(17px,calc(var(--u)*1.4));line-height:1}
.np-head span{font-size:max(13px,calc(var(--u)*1.05));color:var(--ink-soft)}
.bullets{flex:1;min-height:0;overflow-y:auto;list-style:none;scrollbar-width:thin;scrollbar-color:rgba(184,138,46,.6) transparent}
.brow{display:flex;align-items:center;gap:calc(var(--u)*.45);padding:calc(var(--u)*.4) calc(var(--u)*.25);
  border-bottom:1px solid rgba(91,58,41,.14)}
.bnum{flex:0 0 auto;min-width:calc(var(--u)*1.7);font-weight:700;font-size:max(16px,calc(var(--u)*1.3));color:var(--gold)}
.btxt{flex:1;min-width:0;font-size:max(16px,calc(var(--u)*1.3));font-weight:700;line-height:1.12;word-break:break-word}
.btxt.done{text-decoration:line-through;color:var(--ink-soft)}
.bstat{flex:0 0 auto;font-size:max(13px,calc(var(--u)*1.05));margin-right:2px}
.bacts{display:flex;align-items:center;gap:4px;flex:0 0 auto}
.ibtn{width:max(26px,calc(var(--u)*1.9));height:max(26px,calc(var(--u)*1.9));display:grid;place-items:center;
  border:1px solid rgba(184,138,46,.55);border-radius:7px;background:rgba(255,250,235,.9);color:var(--ink);cursor:pointer;padding:0}
.ibtn:hover{border-color:var(--rose);background:#fff}
.ibtn.del{color:#a3223d}
.ibtn svg{width:58%;height:58%;display:block}
.none{flex:1;display:grid;place-items:center;text-align:center;font-size:max(17px,calc(var(--u)*1.45));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*.6)}

/* ===== Modal ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.6);overflow:auto}
.sheet{width:100%;max-width:460px;max-height:88dvh;overflow:auto;display:flex;flex-direction:column;gap:10px;padding:24px 22px 18px;
  background:#fffaf0;border:2px solid var(--gold);border-radius:16px;box-shadow:0 18px 50px rgba(0,0,0,.45)}
.sheet h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.7rem;line-height:1.1}
.pill{display:inline-flex;align-items:center;gap:6px;align-self:flex-start;padding:3px 12px;border-radius:999px;font-size:1.15rem;font-weight:700}
.pill.locked{background:#f9e6c4;color:#8f5b1f;border:1px solid var(--gold)}
.pill.unlocked{background:#e3f4e8;color:#276749;border:1px solid #68b884}
.sheet .txt{font-size:1.45rem;line-height:1.25;white-space:pre-wrap;word-wrap:break-word}
.sheet img.proof{width:100%;max-height:240px;object-fit:cover;border-radius:10px;border:3px solid #fff;box-shadow:0 4px 12px rgba(91,58,41,.25)}
.unlockbox{padding:12px;background:rgba(246,232,200,.55);border:1.5px dashed var(--gold);border-radius:12px;display:flex;flex-direction:column;gap:8px}
.unlockbox h3{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.3rem}
.sheet input[type=text],.sheet input[type=date],.sheet textarea{
  width:100%;padding:7px 10px;font-family:'Caveat',cursive;font-weight:700;font-size:1.35rem;color:var(--ink);
  background:rgba(255,250,235,.9);border:1.5px solid rgba(184,138,46,.65);border-radius:8px;outline:none}
.sheet textarea{min-height:86px;resize:vertical}
.sheet .meta{font-size:1.1rem;color:var(--ink-soft)}
.sheet .row{display:flex;gap:8px;justify-content:flex-end;margin-top:4px;flex-wrap:wrap}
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
  .pad,.notepad{height:auto}
  .pad textarea{min-height:90px}
  .bullets{overflow:visible}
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
      <section class="page left" aria-label="Add to bucket list">
        <form class="pad" id="pad" autocomplete="off">
          <h1 class="pad-h">Bucket List</h1>
          <p class="sub">Adding here creates a locked memory in <a href="/journey" style="color:#a3223d">Our Journey</a> until you upload proof!</p>
          <label class="sr" for="title">Bucket list goal</label>
          <input type="text" id="title" maxlength="120" placeholder="what should we do together?" required>
          <label class="sr" for="note">Details (optional)</label>
          <textarea id="note" maxlength="1000" placeholder="details or dream notes (optional)…"></textarea>
          <button class="go" id="send" type="submit">Add to Bucket List ✨</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="Our bucket list">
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
        <div class="notepad">
          <div class="np-head">
            <h2>Our Goals</h2>
            <span id="tally">0 / 0 done</span>
          </div>
          <p class="none" id="none">Nothing on the list yet.<br>Add your first dream ♥</p>
          <ol class="bullets" id="bullets" hidden></ol>
        </div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden>
  <div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="mHead">
    <h2 id="mHead"></h2>
    <div id="mView">
      <span class="pill" id="mPill"></span>
      <p class="txt" id="mText" style="margin-top:8px"></p>
      <img class="proof" id="mProof" alt="" hidden style="margin-top:8px">
      <div class="unlockbox" id="unlockBox" hidden style="margin-top:10px">
        <h3>Unlock this Journey memory 📸</h3>
        <input type="file" id="uFile" accept="image/*">
        <div style="display:flex;align-items:center;gap:8px">
          <label for="uDate" style="font-size:1.15rem;color:var(--ink-soft);white-space:nowrap">Date taken:</label>
          <input type="date" id="uDate" min="1900-01-01">
        </div>
        <textarea id="uNote" maxlength="1000" placeholder="add a memory note (optional)…"></textarea>
        <button type="button" class="ghost main" id="uBtn">Upload Proof &amp; Unlock 🔓</button>
      </div>
    </div>

    <div id="mEditBox" hidden>
      <input type="text" id="eTitle" maxlength="120" placeholder="Bucket list goal">
      <textarea id="eNote" maxlength="1000" placeholder="Details (optional)" style="margin-top:8px"></textarea>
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
window.BUCKET = <?= $boot ?>;
(function () {
  var B = window.BUCKET, pad = document.getElementById('pad');
  if (!pad) return;
  var $ = function (id) { return document.getElementById(id); };
  var items = B.items.slice(), cur = null;

  var ICON_EYE   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/></svg>';
  var ICON_EDIT  = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>';
  var ICON_TRASH = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/></svg>';

  function showErr(m) { $('err').textContent = m || ''; }
  function who(id) { return id === B.me ? 'You' : (B.names[id] || 'Your partner'); }
  function when(iso) {
    try { return new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' }); } catch (e) { return ''; }
  }
  function post(fd) {
    return fetch('/bucketlist', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }

  async function shrink(f) {
    var bmp = await createImageBitmap(f), s = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    var c = document.createElement('canvas'); c.width = Math.round(bmp.width * s); c.height = Math.round(bmp.height * s);
    var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
    var q = 0.86, blob;
    do { blob = await new Promise(function (r) { c.toBlob(r, 'image/jpeg', q); }); q -= 0.12; } while (blob && blob.size > 3500000 && q > 0.3);
    if (!blob) throw new Error('blob');
    return blob;
  }

  function render() {
    var list = $('bullets');
    list.textContent = '';
    var doneCount = 0;
    items.forEach(function (it, idx) {
      if (it.completed_at) doneCount++;
      var li = document.createElement('li');
      li.className = 'brow';

      var num = document.createElement('span');
      num.className = 'bnum'; num.textContent = (idx + 1) + '.';

      var stat = document.createElement('span');
      stat.className = 'bstat';
      stat.textContent = it.completed_at ? '🔓' : '🔒';
      stat.title = it.completed_at ? 'Unlocked in Journey' : 'Locked in Journey';

      var txt = document.createElement('span');
      txt.className = 'btxt' + (it.completed_at ? ' done' : '');
      txt.textContent = it.title;

      var acts = document.createElement('div');
      acts.className = 'bacts';

      var vBtn = document.createElement('button');
      vBtn.type = 'button'; vBtn.className = 'ibtn'; vBtn.title = 'View'; vBtn.setAttribute('aria-label', 'View ' + it.title);
      vBtn.innerHTML = ICON_EYE;
      vBtn.addEventListener('click', function () { openModal(it, false); });

      var eBtn = document.createElement('button');
      eBtn.type = 'button'; eBtn.className = 'ibtn'; eBtn.title = 'Edit'; eBtn.setAttribute('aria-label', 'Edit ' + it.title);
      eBtn.innerHTML = ICON_EDIT;
      eBtn.addEventListener('click', function () { openModal(it, true); });

      var dBtn = document.createElement('button');
      dBtn.type = 'button'; dBtn.className = 'ibtn del'; dBtn.title = 'Delete'; dBtn.setAttribute('aria-label', 'Delete ' + it.title);
      dBtn.innerHTML = ICON_TRASH;
      dBtn.addEventListener('click', function () { deleteItem(it); });

      acts.appendChild(vBtn); acts.appendChild(eBtn); acts.appendChild(dBtn);
      li.appendChild(num); li.appendChild(stat); li.appendChild(txt); li.appendChild(acts);
      list.appendChild(li);
    });
    $('tally').textContent = doneCount + ' / ' + items.length + ' done';
    $('none').hidden = items.length > 0;
    list.hidden = items.length === 0;
  }
  render();

  pad.addEventListener('submit', async function (e) {
    e.preventDefault();
    var title = $('title').value.trim();
    if (!title) { showErr('Write a bucket list item first ♥'); $('title').focus(); return; }
    showErr(''); $('send').disabled = true; $('send').textContent = 'Saving…';
    var fd = new FormData();
    fd.append('csrf', B.csrf); fd.append('action', 'add');
    fd.append('title', title); fd.append('note', $('note').value.trim());
    var res = await post(fd);
    $('send').disabled = false; $('send').textContent = 'Add to Bucket List ✨';
    if (res.ok && res.item) {
      items.push(res.item);
      $('title').value = ''; $('note').value = '';
      render();
    } else showErr(res.error || 'Could not save that item.');
  });

  async function deleteItem(it) {
    if (!confirm('Delete "' + it.title + '"? This will also remove its linked Journey entry.')) return;
    var fd = new FormData();
    fd.append('csrf', B.csrf); fd.append('action', 'delete'); fd.append('id', it.id);
    var res = await post(fd);
    if (res.ok) {
      items = items.filter(function (x) { return x.id !== it.id; });
      if (cur && cur.id === it.id) closeModal();
      render();
    } else alert(res.error || 'Could not delete that item.');
  }

  /* ---- Modal ---- */
  $('uDate').max = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });

  function setEdit(on) {
    $('mView').hidden = on; $('mEditBox').hidden = !on;
    $('mEditBtn').hidden = on; $('mDel').hidden = on;
    $('mSave').hidden = !on; $('mCancel').hidden = !on; $('mClose').hidden = on;
    $('mErr').textContent = '';
  }

  function fillModal() {
    $('mHead').textContent = cur.title;
    var done = !!cur.completed_at;
    var pill = $('mPill');
    pill.className = 'pill ' + (done ? 'unlocked' : 'locked');
    pill.textContent = done ? ('🔓 Unlocked ' + when(cur.completed_at)) : '🔒 Locked in Journey — upload proof photo to unlock';

    $('mText').textContent = cur.note || ''; $('mText').hidden = !cur.note;

    var proof = $('mProof');
    if (done && cur.journey_photo_id) {
      proof.src = '/journey?img=' + encodeURIComponent(cur.journey_photo_id) + '&t=' + Date.now();
      proof.alt = cur.title; proof.hidden = false;
    } else {
      proof.hidden = true; proof.removeAttribute('src');
    }

    $('unlockBox').hidden = done;
    if (!done) {
      $('uFile').value = '';
      $('uDate').value = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });
      $('uNote').value = cur.note || '';
    }

    $('mMeta').textContent = 'Added by ' + who(cur.author_id) + ' · ' + when(cur.created_at) +
      (done && cur.completed_by ? ' · unlocked by ' + who(cur.completed_by) : '');
  }

  function openModal(it, editFirst) {
    cur = it;
    fillModal();
    if (editFirst) {
      $('eTitle').value = cur.title || '';
      $('eNote').value = cur.note || '';
      setEdit(true);
    } else {
      setEdit(false);
    }
    $('modal').hidden = false;
    (editFirst ? $('eTitle') : $('mClose')).focus();
  }
  function closeModal() { $('modal').hidden = true; cur = null; }

  $('mClose').addEventListener('click', closeModal);
  $('modal').addEventListener('click', function (e) { if (e.target === $('modal') && $('mEditBox').hidden) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('modal').hidden) closeModal(); });

  $('mEditBtn').addEventListener('click', function () {
    $('eTitle').value = cur.title || '';
    $('eNote').value = cur.note || '';
    setEdit(true); $('eTitle').focus();
  });
  $('mCancel').addEventListener('click', function () { setEdit(false); });

  $('mSave').addEventListener('click', async function () {
    var title = $('eTitle').value.trim();
    if (!title) { $('mErr').textContent = 'Goal cannot be empty.'; return; }
    $('mSave').disabled = true;
    var fd = new FormData();
    fd.append('csrf', B.csrf); fd.append('action', 'update'); fd.append('id', cur.id);
    fd.append('title', title); fd.append('note', $('eNote').value.trim());
    var res = await post(fd);
    $('mSave').disabled = false;
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fillModal(); render(); setEdit(false);
    } else $('mErr').textContent = res.error || 'Could not save changes.';
  });

  $('mDel').addEventListener('click', function () { if (cur) deleteItem(cur); });

  $('uBtn').addEventListener('click', async function () {
    var f = $('uFile').files && $('uFile').files[0];
    if (!f) { $('mErr').textContent = 'Choose a proof photo first 📸'; return; }
    var d = $('uDate').value;
    if (!d) { $('mErr').textContent = 'Pick the date it was taken.'; return; }
    $('mErr').textContent = ''; $('uBtn').disabled = true; $('uBtn').textContent = 'Unlocking…';

    var blob;
    try { blob = await shrink(f); }
    catch (x) { $('mErr').textContent = "That photo can't be opened."; $('uBtn').disabled = false; $('uBtn').textContent = 'Upload Proof & Unlock 🔓'; return; }

    var fd = new FormData();
    fd.append('csrf', B.csrf); fd.append('action', 'unlock'); fd.append('id', cur.id);
    fd.append('taken_on', d); fd.append('note', $('uNote').value.trim()); fd.append('photo', blob, 'proof.jpg');
    var res = await post(fd);
    $('uBtn').disabled = false; $('uBtn').textContent = 'Upload Proof & Unlock 🔓';
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fillModal(); render();
    } else $('mErr').textContent = res.error || 'Could not unlock this memory.';
  });

  if (B.unlock) {
    var target = items.find(function (x) { return x.id === B.unlock; });
    if (target) openModal(target, false);
  }
})();
</script>
</body>
</html>
