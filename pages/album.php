<?php
require_once __DIR__ . '/../lib/auth.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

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
function storage_url(string $bucket, string $path, bool $authenticated = false): string {
  $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
  return rtrim((string)env('SUPABASE_URL'), '/') . '/storage/v1/object/' . ($authenticated ? 'authenticated/' : '') . $bucket . '/' . $enc;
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
  $raw  = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return ['ok' => $code >= 200 && $code < 300, 'body' => is_string($raw) ? $raw : ''];
}

// The three places a photo can come from: j = Our Journey, l = Life Update, a = added straight to the Album
const SOURCES = [
  'j' => ['table' => 'journey_photos', 'bucket' => 'journey'],
  'l' => ['table' => 'life_updates',   'bucket' => 'life'],
  'a' => ['table' => 'album_photos',   'bucket' => 'album'],
];

// Show one picture (only if the database lets this person see its entry)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['img'])) {
  if (!preg_match('/^([jla]):([0-9a-fA-F-]{36})$/', (string)$_GET['img'], $m)) { http_response_code(404); exit; }
  $src = SOURCES[$m[1]];
  $r = rest('GET', '/rest/v1/' . $src['table'] . '?select=photo_path&limit=1&id=eq.' . rawurlencode($m[2]), null, $jwt);
  $path = $r['ok'] ? ($r['data'][0]['photo_path'] ?? null) : null;
  if (!$path) { http_response_code(404); exit; }
  $f = storage_call('GET', storage_url($src['bucket'], $path, true), null, $jwt);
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

// Add or delete an album photo (the page sends these in the background)
if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) reply(['ok' => false, 'error' => 'This page expired. Please refresh.'], 403);
  $action = (string)($_POST['action'] ?? '');

  if ($action === 'add') {
    $f = $_FILES['photo'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file($f['tmp_name'])) reply(['ok' => false, 'error' => 'Choose a photo first.'], 422);
    if ($f['size'] > 4000000) reply(['ok' => false, 'error' => 'That photo is too big. Try a smaller one.'], 422);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime]) || !@getimagesize($f['tmp_name'])) reply(['ok' => false, 'error' => 'Please use a JPG, PNG or WebP photo.'], 422);

    $path = $me['couple_id'] . '/' . bin2hex(random_bytes(16)) . '.' . $exts[$mime];
    $put  = storage_call('POST', storage_url('album', $path), file_get_contents($f['tmp_name']), $jwt, ['Content-Type: ' . $mime, 'x-upsert: false']);
    if (!$put['ok']) reply(['ok' => false, 'error' => 'Could not upload the photo. Please try again.'], 500);

    $r = rest('POST', '/rest/v1/album_photos',
      ['couple_id' => $me['couple_id'], 'author_id' => $me['id'], 'photo_path' => $path],
      $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) {
      storage_call('DELETE', storage_url('album', $path), null, $jwt);   // clean up the orphan file
      reply(['ok' => false, 'error' => 'Could not save your photo. Please try again.'], 500);
    }
    reply(['ok' => true, 'item' => ['id' => $row['id'], 's' => 'a', 'a' => $row['author_id'], 'd' => $row['created_at']]]);
  }

  if ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad photo.'], 422);
    // Only your own album photo can be deleted; the file goes only if the entry did
    $r = rest('DELETE', '/rest/v1/album_photos?select=photo_path&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if ($row) storage_call('DELETE', storage_url('album', (string)$row['photo_path']), null, $jwt);
    reply(['ok' => (bool)$row]);
  }
  reply(['ok' => false], 400);
}

// Gather every photo: Our Journey + Life Update + the album's own
$items = [];
if ($me) {
  $jr = rest('GET', '/rest/v1/journey_photos?select=id,author_id,title,taken_on,created_at&order=created_at.desc&limit=300', null, $jwt);
  if ($jr['ok']) foreach ($jr['data'] as $x) {
    $items[] = ['id' => $x['id'], 's' => 'j', 'a' => $x['author_id'], 't' => $x['title'], 'd' => $x['taken_on'] . 'T12:00:00+00:00', 'td' => $x['taken_on']];
  }
  $lr = rest('GET', '/rest/v1/life_updates?select=id,author_id,created_at&order=created_at.desc&limit=300', null, $jwt);
  if ($lr['ok']) foreach ($lr['data'] as $x) {
    $items[] = ['id' => $x['id'], 's' => 'l', 'a' => $x['author_id'], 'd' => $x['created_at']];
  }
  $ar = rest('GET', '/rest/v1/album_photos?select=id,author_id,created_at&order=created_at.desc&limit=300', null, $jwt);
  if ($ar['ok']) foreach ($ar['data'] as $x) {
    $items[] = ['id' => $x['id'], 's' => 'a', 'a' => $x['author_id'], 'd' => $x['created_at']];
  }
  usort($items, fn($p, $q) => strcmp(gmdate('c', strtotime($p['d'])), gmdate('c', strtotime($q['d']))));   // oldest first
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
<title>Our Album</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:ital,wght@0,600;0,700;1,500&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--ink:#5b3a29;--ink-soft:#8a6a52;--gold:#b88a2e;--rose:#c9566f}
[hidden]{display:none!important}
html,body{height:100%}
body{background:#2b1d14;color:var(--ink);font-family:'Caveat','Segoe Script',cursive;overflow:hidden;-webkit-font-smoothing:antialiased}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
:focus-visible{outline:3px solid var(--rose);outline-offset:2px}

/* ===== Book fills the screen, everything sized from the book's width (--u) ===== */
.scene{position:fixed;inset:0;overflow:hidden;background:#e9d3a8}
.stage{--u:1cqw;position:absolute;left:50%;top:50%;width:max(100vw,191.04vh);width:max(100vw,191.04dvh);
  aspect-ratio:1280/670;transform:translate(-50%,-50%);container-type:inline-size;touch-action:pan-y}
.art{position:absolute;inset:0;width:100%;height:100%;display:block;object-fit:cover;user-select:none;-webkit-user-drag:none}
.pages{display:contents}
.page{position:absolute}

/* Where the two pages sit on the picture. Nudge these if needed. */
.left {left:29.8%;top:29%;width:21.8%;height:50%}
.right{left:55.8%;top:27%;width:24%;height:52%}

.pill{position:fixed;top:max(10px,env(safe-area-inset-top));z-index:20;font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink-soft);
  text-decoration:none;padding:4px 14px;background:rgba(255,250,235,.92);border:1.5px solid rgba(184,138,46,.6);border-radius:999px;cursor:pointer}
.back{left:max(10px,env(safe-area-inset-left))}
.addbtn{right:max(10px,env(safe-area-inset-right));color:#fff8e8;background:linear-gradient(#e07a90,#c9566f);border-color:var(--gold)}
.addbtn:disabled{opacity:.7;cursor:wait}

/* ===== One page of photos ===== */
.pg{height:100%;display:flex;flex-direction:column}
.ph{flex:1 1 0;min-height:calc(var(--u)*8);position:relative;margin-top:calc(var(--u)*.7);background:#fffdf6;
  box-shadow:0 calc(var(--u)*.3) calc(var(--u)*.8) rgba(91,58,41,.35)}
.left .ph{transform:rotate(-1deg)}
.right .ph{transform:rotate(1deg)}
.ph::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.6);width:calc(var(--u)*4.5);height:calc(var(--u)*1.2);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.75);border:1px solid rgba(184,138,46,.3)}
.ph button{position:absolute;inset:calc(var(--u)*.5) calc(var(--u)*.5) calc(var(--u)*.4);border:0;background:#fffdf6;cursor:zoom-in;padding:0}
.ph img{display:block;width:100%;height:100%;object-fit:contain}
.cap{flex:0 0 auto;min-height:1.1em;margin-top:calc(var(--u)*.6);text-align:center;font-weight:700;font-size:max(15px,calc(var(--u)*1.2));color:var(--ink-soft);line-height:1.05}
.link{border:0;background:none;font-family:'Caveat',cursive;font-weight:700;font-size:inherit;color:#a3223d;cursor:pointer;text-decoration:underline;margin-left:6px}
.foot{flex:0 0 auto;display:flex;align-items:center;justify-content:space-between;margin-top:calc(var(--u)*.3);min-height:max(34px,calc(var(--u)*2.6))}
.num{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(16px,calc(var(--u)*1.3));color:var(--ink-soft)}
.arr,.sp{width:max(40px,calc(var(--u)*3));height:max(34px,calc(var(--u)*2.6))}
.arr{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(22px,calc(var(--u)*1.9));line-height:1;
  color:var(--ink);cursor:pointer;background:rgba(255,250,235,.85);border:1.5px solid rgba(184,138,46,.7);border-radius:999px}
.arr:disabled{opacity:.3;cursor:default}
.none{height:100%;display:grid;place-items:center;text-align:center;font-size:max(18px,calc(var(--u)*1.6));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*1)}
.blank{flex:1;display:grid;place-items:center;font-size:max(24px,calc(var(--u)*2.2));color:rgba(184,138,46,.45)}

/* ===== Messages ===== */
.toast{position:fixed;left:50%;top:max(54px,calc(env(safe-area-inset-top) + 44px));z-index:60;transform:translateX(-50%);max-width:calc(100vw - 24px);
  padding:8px 20px;background:#fffaf0;border:2px solid var(--gold);border-radius:999px;box-shadow:0 8px 24px rgba(43,29,20,.35);
  font-weight:700;font-size:1.3rem;line-height:1.1;text-align:center}

/* ===== Big view ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.7);cursor:zoom-out}
.modal figure{max-width:min(94vw,900px);text-align:center;color:#fff8e8;font-family:'Caveat',cursive;font-weight:700;font-size:1.6rem;line-height:1.15}
.modal img{max-width:100%;max-height:82dvh;display:block;margin:0 auto 10px;border:8px solid #fffdf6;box-shadow:0 18px 50px rgba(0,0,0,.5)}

/* ===== Phones held upright: banner picture, then the two pages stacked on a parchment card ===== */
@media (max-aspect-ratio:23/20),(max-height:560px){
  body{overflow:auto}
  .scene{position:static;min-height:100dvh;overflow:visible;background:linear-gradient(#f5e8c9,#e8cf9f)}
  .stage{--u:min(3.9vw,16px);position:relative;left:auto;top:auto;transform:none;width:100%;aspect-ratio:auto;container-type:normal}
  .art{position:static;height:22dvh;min-height:130px;max-height:220px;object-position:50% 58%;
       -webkit-mask-image:linear-gradient(#000 78%,transparent);mask-image:linear-gradient(#000 78%,transparent)}
  .pages{display:block;position:relative;z-index:2;width:calc(100% - 28px);max-width:500px;margin:-18px auto 28px;padding:30px 20px 22px;
         background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:24px;
         box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}
  .page{position:static;width:auto;height:auto}
  .left{margin-bottom:24px}
  .pg{height:auto}
  .ph{flex:none;height:min(78vw,400px)}
  .blank{height:80px}
}
</style>
</head>
<body>
<a class="pill back" href="/home">← Table of contents</a>
<button type="button" class="pill addbtn" id="addBtn">＋ Add photos</button>
<input type="file" id="file" accept="image/*" multiple class="sr" tabindex="-1">
<div class="toast" id="msg" role="status" hidden></div>

<main class="scene">
  <div class="stage" id="stage">
    <img class="art" src="/asset?f=book.jpg" width="1280" height="670" alt="An open storybook on a wooden desk" fetchpriority="high">

<?php if (!$me): ?>
    <div class="pages"><section class="page left" style="left:30%;width:44%"><p class="none">Your account isn't linked to a couple yet.</p></section></div>
<?php else: ?>
    <div class="pages">
      <section class="page left" aria-label="Left album page">
        <div class="pg">
          <p class="none" id="none" hidden>Your album is empty.<br>Add the first photo ♥</p>
          <div class="ph" id="lPh"><button type="button" id="lBtn" aria-label="View big photo"><img id="lImg" alt=""></button></div>
          <p class="cap"><span id="lCap"></span><button type="button" class="link" id="lDel" hidden>delete</button></p>
          <div class="foot"><button type="button" class="arr" id="prev" aria-label="Earlier photos">‹</button><span class="num" id="lNum"></span><span class="sp"></span></div>
        </div>
      </section>

      <section class="page right" aria-label="Right album page">
        <div class="pg">
          <div class="ph" id="rPh"><button type="button" id="rBtn" aria-label="View big photo"><img id="rImg" alt=""></button></div>
          <div class="blank" id="rBlank" hidden>♥</div>
          <p class="cap"><span id="rCap"></span><button type="button" class="link" id="rDel" hidden>delete</button></p>
          <div class="foot"><span class="sp"></span><span class="num" id="rNum"></span><button type="button" class="arr" id="next" aria-label="Later photos">›</button></div>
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
window.ALBUM = <?= $boot ?>;
(function () {
  var D = window.ALBUM;
  if (!document.getElementById('prev')) return;
  var $ = function (id) { return document.getElementById(id); };
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var items = D.items.slice(), pos = 0;   // pos = the photo on the left page; the right page shows the next one

  function t(x) { return new Date(x).getTime(); }
  function sortItems() { items.sort(function (a, b) { return t(a.d) - t(b.d); }); }
  sortItems();

  function who(n) { return n.a === D.me ? 'You' : (D.names[n.a] || 'Your partner'); }
  function day(n) {
    try {
      if (n.td) return new Date(n.td + 'T00:00:00Z').toLocaleDateString('en-PH', { timeZone: 'UTC', dateStyle: 'medium' });
      return new Date(n.d).toLocaleDateString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' });
    } catch (e) { return ''; }
  }
  function caption(n) { return (n.t ? n.t + ' · ' : '') + who(n) + ' · ' + day(n); }
  function src(n) { return '/album?img=' + encodeURIComponent(n.s + ':' + n.id); }

  function fill(side, n, num) {
    var ph = $(side + 'Ph'), has = !!n;
    ph.hidden = !has; $(side + 'Num').textContent = has ? String(num) : '';
    $(side + 'Cap').textContent = has ? caption(n) : '';
    $(side + 'Del').hidden = !(has && n.s === 'a' && n.a === D.me);
    if (has) { $(side + 'Img').src = src(n); $(side + 'Img').alt = 'Photo by ' + who(n); }
  }

  function render(mode, dir) {
    if (pos >= items.length) pos = Math.max(0, items.length - (items.length % 2 === 0 ? 2 : 1));
    var l = items[pos], r = items[pos + 1];
    $('none').hidden = items.length > 0;
    fill('l', l, pos + 1); fill('r', r, pos + 2);
    $('rBlank').hidden = !!r || !l;
    if (!items.length) { $('lPh').hidden = true; $('rPh').hidden = true; $('rBlank').hidden = true; }
    $('prev').disabled = pos <= 0; $('next').disabled = pos + 2 >= items.length;
    [pos - 2, pos - 1, pos + 2, pos + 3].forEach(function (i) { if (items[i]) (new Image()).src = src(items[i]); });
    if (reduce) return;
    var els = [$('lPh'), $('rPh')];
    if (mode === 'pop') els.forEach(function (e, i) { e.animate([{ transform: 'scale(.3) rotate(' + (i ? 12 : -12) + 'deg)', opacity: 0 }, { transform: 'scale(1.05)', opacity: 1, offset: .7 }, { transform: 'scale(1) rotate(' + (i ? 1 : -1) + 'deg)', opacity: 1 }], { duration: 600, easing: 'ease-out' }); });
    else if (mode === 'turn') els.forEach(function (e, i) { e.animate([{ transform: 'translateX(' + dir * 40 + 'px) rotate(' + dir * 4 + 'deg)', opacity: 0 }, { transform: 'rotate(' + (i ? 1 : -1) + 'deg)', opacity: 1 }], { duration: 300, easing: 'ease-out' }); });
  }
  function flip(dir) {
    var np = pos + dir * 2;
    if (np < 0 || np >= items.length) return;
    pos = np; render('turn', dir);
  }
  $('prev').addEventListener('click', function () { flip(-1); });
  $('next').addEventListener('click', function () { flip(1); });
  document.addEventListener('keydown', function (e) {
    if (!$('modal').hidden) return;
    if (e.key === 'ArrowLeft') flip(-1); else if (e.key === 'ArrowRight') flip(1);
  });

  // Swipe side to side
  var sx = null, sy = null;
  var stage = $('stage');
  stage.addEventListener('pointerdown', function (e) { if (e.target.closest && e.target.closest('button,a,input')) { sx = null; return; } sx = e.clientX; sy = e.clientY; });
  stage.addEventListener('pointerup', function (e) {
    if (sx === null) return;
    var dx = e.clientX - sx, dy = e.clientY - sy; sx = null;
    if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) flip(dx < 0 ? 1 : -1);
  });
  stage.addEventListener('pointercancel', function () { sx = null; });

  /* ---- big view ---- */
  var modal = $('modal');
  function openBig(i) {
    var n = items[i]; if (!n) return;
    $('bigImg').src = src(n); $('bigImg').alt = 'Photo by ' + who(n); $('bigCap').textContent = caption(n); modal.hidden = false;
  }
  $('lBtn').addEventListener('click', function () { openBig(pos); });
  $('rBtn').addEventListener('click', function () { openBig(pos + 1); });
  modal.addEventListener('click', function () { modal.hidden = true; });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') modal.hidden = true; });

  /* ---- messages ---- */
  var msgTimer = null;
  function say(text) {
    var m = $('msg'); m.textContent = text; m.hidden = false;
    clearTimeout(msgTimer); msgTimer = setTimeout(function () { m.hidden = true; }, 4500);
  }

  /* ---- add photos (no notes needed) ---- */
  function post(fd) {
    return fetch('/album', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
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
  var addBtn = $('addBtn'), fileIn = $('file');
  addBtn.addEventListener('click', function () { fileIn.click(); });
  fileIn.addEventListener('change', async function () {
    var files = Array.prototype.slice.call(fileIn.files || [], 0, 12);
    fileIn.value = '';
    if (!files.length) return;
    addBtn.disabled = true;
    var ok = 0, bad = 0, lastId = null, lastErr = '';
    for (var i = 0; i < files.length; i++) {
      addBtn.textContent = 'Adding ' + (i + 1) + ' / ' + files.length + '…';
      var blob;
      try { blob = await shrink(files[i]); } catch (x) { bad++; lastErr = "One photo couldn't be opened. Try JPG or PNG."; continue; }
      var fd = new FormData(); fd.append('csrf', D.csrf); fd.append('action', 'add'); fd.append('photo', blob, 'photo.jpg');
      var res = await post(fd);
      if (res.ok && res.item) { items.push(res.item); lastId = res.item.id; ok++; } else { bad++; lastErr = res.error || ''; }
    }
    addBtn.disabled = false; addBtn.textContent = '＋ Add photos';
    if (ok) {
      sortItems();
      var at = items.findIndex(function (x) { return x.id === lastId; });
      pos = at - (at % 2); render('pop');
    }
    if (bad) say(ok ? ok + ' added, ' + bad + " couldn't be added. " + lastErr : (lastErr || "Couldn't add the photo. Please try again."));
    else if (ok) say(ok === 1 ? 'Photo added to the album ♥' : ok + ' photos added to the album ♥');
  });

  /* ---- delete (only your own album photos) ---- */
  function del(i) {
    var n = items[i];
    if (!n || n.s !== 'a' || !confirm('Remove this photo from the album?')) return;
    var fd = new FormData(); fd.append('csrf', D.csrf); fd.append('action', 'delete'); fd.append('id', n.id);
    post(fd).then(function (r) {
      if (!r.ok) { say('Could not delete that photo. Please try again.'); return; }
      items.splice(i, 1); render();
    });
  }
  $('lDel').addEventListener('click', function () { del(pos); });
  $('rDel').addEventListener('click', function () { del(pos + 1); });

  render();
})();
</script>
</body>
</html>