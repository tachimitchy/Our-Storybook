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

// Who is in my couple? (the database only returns me and my partner)
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&order=created_at.asc', null, $jwt);
$people = $pr['ok'] ? $pr['data'] : [];
$me = null;
$names = [];
foreach ($people as $p) {
  $names[$p['id']] = $p['display_name'];
  if ($p['id'] === ($user['id'] ?? '')) $me = $p;
}

// Add, edit or delete a prayer (the page sends these in the background)
if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) reply(['ok' => false, 'error' => 'This page expired. Please refresh.'], 403);
  $action = (string)($_POST['action'] ?? '');
  $body   = trim((string)($_POST['body'] ?? ''));
  $id     = (string)($_POST['id'] ?? '');

  if ($action === 'add' || $action === 'update') {
    if ($body === '')              reply(['ok' => false, 'error' => 'Write your prayer first ♥'], 422);
    if (mb_strlen($body) > 5000)   reply(['ok' => false, 'error' => 'That prayer is too long (5000 letters max).'], 422);
  }

  if ($action === 'add') {
    $r = rest('POST', '/rest/v1/prayers',
      ['couple_id' => $me['couple_id'], 'author_id' => $me['id'], 'body' => $body],
      $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your prayer. Please try again.'], 500);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'update') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad prayer.'], 422);
    // Only your own prayer can be changed (the database checks too)
    $r = rest('PATCH', '/rest/v1/prayers?id=eq.' . rawurlencode($id),
      ['body' => $body, 'edited_at' => gmdate('c')], $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your changes.'], 500);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'delete') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad prayer.'], 422);
    $r = rest('DELETE', '/rest/v1/prayers?select=id&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    reply(['ok' => $r['ok'] && !empty($r['data'])]);
  }
  reply(['ok' => false], 400);
}

$items = [];
if ($me) {
  $hr = rest('GET', '/rest/v1/prayers?select=id,author_id,body,created_at,edited_at&order=created_at.desc&limit=300', null, $jwt);
  $items = $hr['ok'] ? $hr['data'] : [];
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
<title>Our Prayers</title>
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
  aspect-ratio:1280/670;transform:translate(-50%,-50%);container-type:inline-size}
.art{position:absolute;inset:0;width:100%;height:100%;display:block;object-fit:cover;user-select:none;-webkit-user-drag:none}
.pages{display:contents}
.page{position:absolute}

/* Where the two pages sit on the picture. Nudge these if needed. */
.left {left:29.8%;top:29.5%;width:21.8%;height:49%}
.right{left:55.8%;top:27%;width:24%;height:52%}

.back{position:fixed;left:max(10px,env(safe-area-inset-left));top:max(10px,env(safe-area-inset-top));z-index:20;
  font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink-soft);text-decoration:none;
  padding:4px 14px;background:rgba(255,250,235,.9);border:1.5px solid rgba(184,138,46,.6);border-radius:999px}

/* ===== Left page: a plain sheet of paper ===== */
.pad{position:relative;height:100%;display:flex;flex-direction:column;padding:calc(var(--u)*1.1) calc(var(--u)*1) calc(var(--u)*.9);
  background:#fffaf0;border-radius:4px 4px 8px 8px;transform:rotate(-1deg);transition:opacity .25s;
  box-shadow:0 calc(var(--u)*.35) calc(var(--u)*1) rgba(91,58,41,.3),0 1px 0 rgba(255,255,255,.6) inset}
.pad.away{opacity:0}
.pad textarea{flex:1;min-height:0;width:100%;resize:none;border:0;outline:0;background-color:transparent;color:var(--ink);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(18px,calc(var(--u)*1.5));line-height:1.35em;
  background-image:repeating-linear-gradient(transparent 0,transparent calc(1.35em - 1px),rgba(91,58,41,.2) calc(1.35em - 1px),rgba(91,58,41,.2) 1.35em);
  background-attachment:local}
.pad textarea::placeholder{color:rgba(91,58,41,.45);font-weight:500}
.go{width:100%;height:max(38px,calc(var(--u)*2.8));margin-top:calc(var(--u)*.5);font-family:'Caveat',cursive;font-weight:700;
  font-size:max(18px,calc(var(--u)*1.55));color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);
  border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1.1em;margin-top:calc(var(--u)*.3);text-align:center;font-weight:700;font-size:max(15px,calc(var(--u)*1.2));color:#a3223d;line-height:1.05}

/* ===== Right page: the envelopes ===== */
.grid{height:100%;overflow-y:auto;display:grid;grid-template-columns:repeat(2,1fr);gap:calc(var(--u)*.8) calc(var(--u)*.7);align-content:start;
  padding:calc(var(--u)*.4) calc(var(--u)*.4) calc(var(--u)*1);scrollbar-width:thin;scrollbar-color:rgba(184,138,46,.6) transparent}
.env{position:relative;display:block;width:100%;aspect-ratio:3/2;border:0;background:none;cursor:pointer;
  transform:rotate(var(--r));transition:transform .15s;filter:drop-shadow(0 calc(var(--u)*.25) calc(var(--u)*.4) rgba(91,58,41,.35))}
.env:hover,.env:focus-visible{transform:rotate(var(--r)) translateY(calc(var(--u)*-.35)) scale(1.04)}
.env svg{width:100%;height:100%;display:block;overflow:visible}
.env .eb{fill:#fbf1d6;stroke:#b88a2e;stroke-width:2.5}
.env .ef{fill:#f3e2b8;stroke:#b88a2e;stroke-width:2.5;stroke-linejoin:round}
.env .el{fill:none;stroke:#b88a2e;stroke-opacity:.55;stroke-width:2}
.env .seal{fill:var(--seal);stroke:rgba(0,0,0,.25);stroke-width:1}
.env .sh{fill:#fff8e8}
.env span{position:absolute;left:0;right:0;bottom:7%;text-align:center;font-weight:700;font-size:max(14px,calc(var(--u)*1.2));color:var(--ink);line-height:1}
.none{height:100%;display:grid;place-items:center;text-align:center;font-size:max(18px,calc(var(--u)*1.6));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*1)}

/* The envelope that flies from the paper to the right page */
.flyer{position:fixed;z-index:40;pointer-events:none;overflow:hidden;padding:12px;font-family:'Caveat',cursive;font-weight:700;font-size:16px;line-height:1.2;
  color:var(--ink);background:#fffaf0;border-radius:4px;box-shadow:0 6px 18px rgba(91,58,41,.35);white-space:pre-wrap}
.flyenv{position:fixed;z-index:40;pointer-events:none;width:140px;height:93px;--seal:#c9566f;--r:0deg;transform:none}
.flyenv span{position:absolute;left:0;right:0;bottom:7%;text-align:center;font-weight:700;font-size:14px;color:var(--ink);line-height:1}

/* ===== Reading a prayer ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.55)}
.sheet{width:100%;max-width:440px;max-height:84dvh;display:flex;flex-direction:column;padding:26px 24px 18px;background:#fffaf0;border-radius:6px;
  box-shadow:0 18px 50px rgba(0,0,0,.45)}
.sheet h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.6rem;line-height:1.1;margin-bottom:10px}
.sheet .txt,.sheet textarea{flex:1;min-height:140px;overflow:auto;font-family:'Caveat',cursive;font-size:1.65rem;line-height:1.3;font-weight:700;color:var(--ink);
  background-image:repeating-linear-gradient(transparent 0,transparent calc(1.3em - 1px),rgba(91,58,41,.2) calc(1.3em - 1px),rgba(91,58,41,.2) 1.3em);background-attachment:local}
.sheet .txt{white-space:pre-wrap;word-wrap:break-word}
.sheet textarea{width:100%;resize:none;border:1.5px solid rgba(184,138,46,.65);border-radius:8px;padding:6px 10px;outline:0;background-color:rgba(255,250,235,.8)}
.sheet textarea:focus{border-color:var(--rose);box-shadow:0 0 0 3px rgba(201,86,111,.2)}
.sheet .meta{margin-top:12px;font-size:1.15rem;color:var(--ink-soft);line-height:1.1}
.sheet .err{font-size:1.2rem}
.sheet .row{display:flex;gap:10px;justify-content:flex-end;margin-top:10px;flex-wrap:wrap}
.ghost{height:38px;padding:0 18px;font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink);cursor:pointer;
  background:rgba(255,250,235,.7);border:1.5px solid rgba(91,58,41,.4);border-radius:999px}
.ghost.del{color:#a3223d}
.ghost.main{color:#fff8e8;background:linear-gradient(#e07a90,#c9566f);border-color:var(--gold)}
.ghost:disabled{opacity:.6;cursor:wait}

@media (prefers-reduced-motion:reduce){.env,.pad{transition:none}}

/* ===== Phones held upright: banner picture, then paper and envelopes stacked on a parchment card ===== */
@media (max-aspect-ratio:23/20),(max-height:560px){
  body{overflow:auto}
  .scene{position:static;min-height:100dvh;overflow:visible;background:linear-gradient(#f5e8c9,#e8cf9f)}
  .stage{--u:min(3.9vw,16px);position:relative;left:auto;top:auto;transform:none;width:100%;aspect-ratio:auto;container-type:normal}
  .art{position:static;height:26dvh;min-height:150px;max-height:260px;object-position:50% 58%;
       -webkit-mask-image:linear-gradient(#000 78%,transparent);mask-image:linear-gradient(#000 78%,transparent)}
  .pages{display:block;position:relative;z-index:2;width:calc(100% - 28px);max-width:500px;margin:-18px auto 28px;padding:30px 20px 22px;
         background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:24px;
         box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}
  .page{position:static;width:auto;height:auto}
  .pad{height:340px}
  .left{margin-bottom:28px}
  .grid{height:auto;max-height:none;overflow:visible}
  .none{height:140px}
}
</style>
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="hrt" viewBox="0 0 24 24"><path d="M12 21s-7.6-4.6-9.6-9.3C.9 8 3.3 4.4 7 4.4c2 0 3.6 1.1 5 3 1.4-1.9 3-3 5-3 3.7 0 6.1 3.6 4.6 7.3C19.6 16.4 12 21 12 21z"/></symbol>
</svg>

<a class="back" href="/home#contents">← Table of contents</a>

<main class="scene">
  <div class="stage">
    <img class="art" src="/asset?f=book.jpg" width="1280" height="670" alt="An open storybook on a wooden desk" fetchpriority="high">

<?php if (!$me): ?>
    <div class="pages"><section class="page left" style="left:30%;width:44%"><p class="none">Your account isn't linked to a couple yet.</p></section></div>
<?php else: ?>
    <div class="pages">
      <section class="page left" aria-label="Write a prayer">
        <form class="pad" id="pad" autocomplete="off">
          <label class="sr" for="body">Your prayer</label>
          <textarea id="body" maxlength="5000" placeholder="write your prayer here…"></textarea>
          <button class="go" id="send" type="submit">Seal it in an envelope 💌</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="Our prayers">
        <p class="none" id="none">No prayers yet.<br>Write the first one ♥</p>
        <div class="grid" id="grid" hidden></div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden>
  <div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="mHead">
    <h2 id="mHead"></h2>
    <p class="txt" id="mText"></p>
    <textarea id="mEdit" maxlength="5000" aria-label="Edit your prayer" hidden></textarea>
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
window.PRAYERS = <?= $boot ?>;
(function () {
  var P = window.PRAYERS, pad = document.getElementById('pad');
  if (!pad) return;
  var $ = function (id) { return document.getElementById(id); };
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var items = P.items.slice(), grid = $('grid'), body = $('body'), err = $('err');
  var ENV = '<svg viewBox="0 0 150 100" aria-hidden="true"><rect class="eb" x="3" y="3" width="144" height="94" rx="7"/>' +
            '<path class="el" d="M3 95L58 48M147 95L92 48"/><path class="ef" d="M3 10L75 58 147 10"/>' +
            '<circle class="seal" cx="75" cy="56" r="11"/><use class="sh" href="#hrt" x="68" y="49" width="14" height="14"/></svg>';

  function hash(s) { var h = 2166136261; for (var i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619); return h >>> 0; }
  function when(iso, full) {
    try { return new Date(iso).toLocaleString('en-PH', full ? { timeZone: 'Asia/Manila', dateStyle: 'medium', timeStyle: 'short' } : { timeZone: 'Asia/Manila', dateStyle: 'medium' }); }
    catch (e) { return ''; }
  }
  function who(n) { return n.author_id === P.me ? 'You' : (P.names[n.author_id] || 'Your partner'); }
  function seal(n) { return n.author_id === P.me ? '#c9566f' : '#3f7f8c'; }

  function envEl(n) {
    var b = document.createElement('button'), s = document.createElement('span');
    b.type = 'button'; b.className = 'env'; b.dataset.id = n.id;
    b.style.setProperty('--seal', seal(n));
    b.style.setProperty('--r', (((hash(n.id) >>> 4) % 7) - 3) + 'deg');
    b.title = 'From ' + who(n);
    b.setAttribute('aria-label', 'Open the prayer from ' + who(n) + ', ' + when(n.created_at));
    b.insertAdjacentHTML('afterbegin', ENV);
    s.textContent = when(n.created_at); b.appendChild(s);
    b.addEventListener('click', function () { openPrayer(n); });
    return b;
  }
  function render() {
    grid.textContent = '';
    items.forEach(function (n) { grid.appendChild(envEl(n)); });
    $('none').hidden = items.length > 0; grid.hidden = items.length === 0;
  }
  render();

  function showErr(m) { err.textContent = m || ''; }
  function post(fd) {
    return fetch('/prayers', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }
  function form(action, extra) {
    var fd = new FormData(); fd.append('csrf', P.csrf); fd.append('action', action);
    for (var k in extra) fd.append(k, extra[k]);
    return fd;
  }
  function wait(a) { return a.finished.catch(function () {}); }

  /* ---- fold the paper, seal it in an envelope, send it to the right page ---- */
  async function foldAndSeal(text) {
    var r = pad.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
    var fl = document.createElement('div');
    fl.className = 'flyer'; fl.textContent = text;
    fl.style.cssText = 'left:' + r.left + 'px;top:' + r.top + 'px;width:' + r.width + 'px;height:' + r.height + 'px';
    document.body.appendChild(fl); pad.classList.add('away');
    var o = { duration: 360, easing: 'ease-in-out', fill: 'forwards' };
    await wait(fl.animate([{ transform: 'scale(1,1)' }, { transform: 'scale(1,.62)' }], o));                // fold in thirds
    await wait(fl.animate([{ transform: 'scale(1,.62)' }, { transform: 'scale(1,.34)' }], o));
    await wait(fl.animate([{ transform: 'scale(1,.34)' }, { transform: 'scale(.44,.3)' }], o));
    fl.remove();
    var fe = document.createElement('div');                                                                   // becomes an envelope
    fe.className = 'flyenv'; fe.style.left = (cx - 70) + 'px'; fe.style.top = (cy - 46) + 'px';
    fe.insertAdjacentHTML('afterbegin', ENV);
    var sp = document.createElement('span'); sp.textContent = when(new Date().toISOString()); fe.appendChild(sp);
    fe.firstChild.style.cssText = 'width:100%;height:100%;display:block;overflow:visible;filter:drop-shadow(0 4px 6px rgba(91,58,41,.4))';
    fe.querySelector('.eb').setAttribute('style', 'fill:#fbf1d6;stroke:#b88a2e;stroke-width:2.5');
    fe.querySelector('.ef').setAttribute('style', 'fill:#f3e2b8;stroke:#b88a2e;stroke-width:2.5;stroke-linejoin:round');
    fe.querySelector('.el').setAttribute('style', 'fill:none;stroke:#b88a2e;stroke-opacity:.55;stroke-width:2');
    fe.querySelector('.seal').setAttribute('style', 'fill:#c9566f');
    fe.querySelector('.sh').setAttribute('style', 'fill:#fff8e8');
    document.body.appendChild(fe);
    await wait(fe.animate([{ transform: 'scale(.3) rotate(-12deg)' }, { transform: 'scale(1.15) rotate(3deg)', offset: .7 }, { transform: 'scale(1) rotate(0)' }], { duration: 420, easing: 'ease-out' }));
    return { fe: fe, cx: cx, cy: cy };
  }

  async function land(n, flight) {
    items.unshift(n); render(); grid.scrollTop = 0;
    var first = grid.firstChild;
    if (!flight) return;
    var tr = first.getBoundingClientRect();
    if (tr.top > innerHeight || tr.bottom < 0) { flight.fe.remove(); return; }                                // off screen on phones: skip the flight
    first.style.visibility = 'hidden';
    var dx = tr.left + tr.width / 2 - flight.cx, dy = tr.top + tr.height / 2 - flight.cy, s = tr.width / 140;
    await wait(flight.fe.animate([
      { transform: 'translate(0,0) scale(1) rotate(0)' },
      { transform: 'translate(' + dx * .5 + 'px,' + (dy - 90) + 'px) scale(' + (1 + s) / 2 + ') rotate(-8deg)' },
      { transform: 'translate(' + dx + 'px,' + dy + 'px) scale(' + s + ') rotate(' + getComputedStyle(first).getPropertyValue('--r') + ')' }
    ], { duration: 760, easing: 'ease-in-out', fill: 'forwards' }));
    first.style.visibility = ''; flight.fe.remove();
    first.animate([{ transform: 'scale(1.12)' }, { transform: 'scale(1)' }], { duration: 260, easing: 'ease-out' });
  }

  pad.addEventListener('submit', async function (e) {
    e.preventDefault();
    var text = body.value.trim();
    if (!text) { showErr('Write your prayer first ♥'); body.focus(); return; }
    showErr(''); $('send').disabled = true;
    var req = post(form('add', { body: text })), flight = null;
    if (!reduce) flight = await foldAndSeal(text);
    var res = await req;
    pad.classList.remove('away');
    if (res.ok && res.item) { body.value = ''; await land(res.item, flight); }
    else { if (flight) flight.fe.remove(); showErr(res.error || 'Could not save your prayer. Please try again.'); }
    $('send').disabled = false;
  });

  /* ---- open, edit, delete ---- */
  var modal = $('modal'), sheet = $('sheet'), cur = null, opener = null;
  function setMode(edit) {
    $('mText').hidden = edit; $('mEdit').hidden = !edit;
    var mine = cur && cur.author_id === P.me;
    $('mEditBtn').hidden = edit || !mine; $('mDel').hidden = edit || !mine;
    $('mSave').hidden = !edit; $('mCancel').hidden = !edit; $('mClose').hidden = edit;
  }
  function fill() {
    $('mHead').textContent = cur.author_id === P.me ? 'Your prayer' : 'A prayer from ' + who(cur);
    $('mText').textContent = cur.body;
    $('mMeta').textContent = 'Sealed ' + when(cur.created_at, true) + (cur.edited_at ? ' · edited ' + when(cur.edited_at) : '');
    $('mErr').textContent = '';
  }
  function openPrayer(n) {
    cur = n; opener = document.activeElement; fill(); setMode(false); modal.hidden = false;
    if (!reduce) sheet.animate([{ transform: 'translateY(70px) scale(.92)', opacity: 0 }, { transform: 'none', opacity: 1 }], { duration: 360, easing: 'cubic-bezier(.2,.8,.3,1)' });
    $('mClose').focus();
  }
  function closePrayer() { modal.hidden = true; cur = null; if (opener && opener.focus) opener.focus(); }
  $('mClose').addEventListener('click', closePrayer);
  modal.addEventListener('click', function (e) { if (e.target === modal && $('mEdit').hidden) closePrayer(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closePrayer(); });

  $('mEditBtn').addEventListener('click', function () { $('mEdit').value = cur.body; setMode(true); $('mEdit').focus(); });
  $('mCancel').addEventListener('click', function () { setMode(false); $('mErr').textContent = ''; });
  $('mSave').addEventListener('click', async function () {
    var text = $('mEdit').value.trim();
    if (!text) { $('mErr').textContent = 'A prayer can\'t be empty.'; return; }
    $('mSave').disabled = true;
    var res = await post(form('update', { id: cur.id, body: text }));
    $('mSave').disabled = false;
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fill(); setMode(false);
    } else $('mErr').textContent = res.error || 'Could not save your changes.';
  });
  $('mDel').addEventListener('click', async function () {
    if (!cur || !confirm('Delete this prayer? This can\'t be undone.')) return;
    var id = cur.id, res = await post(form('delete', { id: id }));
    if (res.ok) { items = items.filter(function (x) { return x.id !== id; }); render(); closePrayer(); }
    else $('mErr').textContent = 'Could not delete that prayer. Please try again.';
  });
})();
</script>
</body>
</html>