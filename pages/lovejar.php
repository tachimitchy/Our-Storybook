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

// The five note colors
$cats = [
  'love'     => ['name' => 'Pink',   'prompt' => 'I love you because…', 'paper' => '#f9c3d2', 'heart' => '#ee7f9f'],
  'remember' => ['name' => 'Orange', 'prompt' => 'Remember when…',      'paper' => '#fcd1a0', 'heart' => '#f2994a'],
  'lyrics'   => ['name' => 'Yellow', 'prompt' => 'Song lyrics',         'paper' => '#fbeb9a', 'heart' => '#e8c230'],
  'date'     => ['name' => 'Blue',   'prompt' => 'Date ideas',          'paper' => '#b9dcf5', 'heart' => '#5aa9e0'],
  'random'   => ['name' => 'Purple', 'prompt' => 'Randoms',             'paper' => '#d8c4f2', 'heart' => '#9a6fd6'],
];

// Who is in my couple? (the database only returns me and my partner)
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&order=created_at.asc', null, $jwt);
$people = $pr['ok'] ? $pr['data'] : [];
$me = null;
$names = [];
foreach ($people as $p) {
  $names[$p['id']] = $p['display_name'];
  if ($p['id'] === ($user['id'] ?? '')) $me = $p;
}

// Add or delete a note (the page sends these in the background)
if ($me && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) reply(['ok' => false, 'error' => 'This page expired. Please refresh.'], 403);
  $action = (string)($_POST['action'] ?? '');

  if ($action === 'add') {
    $cat  = (string)($_POST['category'] ?? '');
    $body = trim((string)($_POST['body'] ?? ''));
    if (!isset($cats[$cat]))                         reply(['ok' => false, 'error' => 'Pick a note color first.'], 422);
    if ($body === '')                                reply(['ok' => false, 'error' => 'Write something first ♥'], 422);
    if (mb_strlen($body) > 2000)                     reply(['ok' => false, 'error' => 'That note is too long (2000 letters max).'], 422);
    $r = rest('POST', '/rest/v1/love_notes',
      ['couple_id' => $me['couple_id'], 'author_id' => $me['id'], 'category' => $cat, 'body' => $body],
      $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your note. Please try again.'], 500);
    reply(['ok' => true, 'note' => [
      'id' => $row['id'], 'category' => $row['category'], 'body' => $row['body'],
      'author_id' => $row['author_id'], 'created_at' => $row['created_at'],
    ]]);
  }

  if ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad note.'], 422);
    $r = rest('DELETE', '/rest/v1/love_notes?id=eq.' . rawurlencode($id), null, $jwt);   // only your own can be deleted
    reply(['ok' => $r['ok']]);
  }
  reply(['ok' => false], 400);
}

$notes = [];
if ($me) {
  $nr = rest('GET', '/rest/v1/love_notes?select=id,category,body,author_id,created_at&order=created_at.asc&limit=300', null, $jwt);
  $notes = $nr['ok'] ? $nr['data'] : [];
}

$boot = json_encode([
  'me'    => $me['id'] ?? '',
  'names' => $names,
  'cats'  => $cats,
  'notes' => $notes,
  'csrf'  => $csrf,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#d9b98a">
<title>The Love Jar</title>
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

a.back{position:fixed;left:max(10px,env(safe-area-inset-left));top:max(10px,env(safe-area-inset-top));z-index:20;
  font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink-soft);text-decoration:none;
  padding:4px 14px;background:rgba(255,250,235,.92);border:1.5px solid rgba(184,138,46,.6);border-radius:999px}

/* ===== Notepad (left page) ===== */
.pad{--paper:#f9c3d2;position:relative;height:100%;display:flex;flex-direction:column;
  padding:calc(var(--u)*1.1) calc(var(--u)*1) calc(var(--u)*.9);background:var(--paper);border-radius:4px 4px 8px 8px;
  transform:rotate(-1deg);transition:background .3s,opacity .25s;
  box-shadow:0 calc(var(--u)*.35) calc(var(--u)*1) rgba(91,58,41,.3),0 1px 0 rgba(255,255,255,.5) inset}
.pad::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.7);width:calc(var(--u)*5);height:calc(var(--u)*1.5);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.7);border:1px solid rgba(184,138,46,.3)}
.pad.away{opacity:0}
.swatches{display:flex;justify-content:center;gap:calc(var(--u)*.7);margin-bottom:calc(var(--u)*.6)}
.sw{width:max(28px,calc(var(--u)*2.1));height:max(28px,calc(var(--u)*2.1));border-radius:50%;background:var(--c);cursor:pointer;
  border:2px solid rgba(91,58,41,.3);transition:transform .15s,box-shadow .15s}
.sw[aria-checked="true"]{border-color:var(--ink);transform:scale(1.2);box-shadow:0 0 0 3px rgba(255,255,255,.6)}
.prompt{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;text-align:center;font-size:max(18px,calc(var(--u)*1.55));line-height:1.1;margin-bottom:calc(var(--u)*.4)}
.pad textarea{flex:1;min-height:0;width:100%;resize:none;border:0;outline:0;background-color:transparent;color:var(--ink);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(18px,calc(var(--u)*1.5));line-height:1.35em;
  background-image:repeating-linear-gradient(transparent 0,transparent calc(1.35em - 1px),rgba(91,58,41,.22) calc(1.35em - 1px),rgba(91,58,41,.22) 1.35em);
  background-attachment:local}
.go{width:100%;height:max(38px,calc(var(--u)*2.8));margin-top:calc(var(--u)*.5);font-family:'Caveat',cursive;font-weight:700;
  font-size:max(18px,calc(var(--u)*1.55));color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);
  border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1.1em;margin-top:calc(var(--u)*.3);text-align:center;font-weight:700;font-size:max(15px,calc(var(--u)*1.2));color:#a3223d;line-height:1.05}

/* ===== The jar (right page) ===== */
.jarwrap{position:relative;height:100%;aspect-ratio:300/380;margin:0 auto}
.jarwrap svg.back,.jarwrap svg.glare{position:absolute;inset:0;width:100%;height:100%;display:block;pointer-events:none}
.hearts{position:absolute;left:14%;right:14%;top:25%;bottom:5%}
.empty{position:absolute;left:18%;right:18%;top:48%;text-align:center;font-size:max(16px,calc(var(--u)*1.35));line-height:1.1;color:var(--ink-soft)}
.h{position:absolute;width:20%;aspect-ratio:1;border:0;background:none;cursor:pointer;
  transform:rotate(var(--r)) scale(1);transition:transform .15s}
.h:hover,.h:focus-visible{transform:rotate(var(--r)) scale(1.22);z-index:999!important}
.h svg{width:100%;height:100%;display:block;overflow:visible;fill:var(--c);stroke:rgba(91,58,41,.5);stroke-width:.8;filter:drop-shadow(0 1px 1px rgba(91,58,41,.35))}
.h.drop{animation:drop .75s cubic-bezier(.3,.7,.4,1) both}
@keyframes drop{
  0%{transform:translate(var(--dx),var(--dy)) rotate(0) scale(1.5);opacity:0}
  20%{opacity:1}
  100%{transform:translate(0,0) rotate(var(--r)) scale(1);opacity:1}}

/* The heart that flies from the notepad to the jar */
.flyer{position:fixed;z-index:40;pointer-events:none;overflow:hidden;padding:12px;font-family:'Caveat',cursive;font-weight:700;font-size:16px;line-height:1.2;
  color:var(--ink);border-radius:4px;box-shadow:0 6px 18px rgba(91,58,41,.35);white-space:pre-wrap}
.flyheart{position:fixed;z-index:40;pointer-events:none;width:72px;height:72px}
.flyheart svg{width:100%;height:100%;fill:var(--c);stroke:rgba(91,58,41,.5);stroke-width:.8;filter:drop-shadow(0 4px 6px rgba(91,58,41,.4))}

/* ===== Reading a note ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.55)}
.sheet{--paper:#f9c3d2;width:100%;max-width:420px;max-height:80dvh;display:flex;flex-direction:column;padding:26px 24px 20px;
  background:var(--paper);border-radius:6px;box-shadow:0 18px 50px rgba(0,0,0,.45);transform:rotate(-1deg)}
.sheet h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.6rem;line-height:1.1;margin-bottom:10px}
.sheet .txt{flex:1;overflow:auto;font-size:1.65rem;line-height:1.25;font-weight:700;white-space:pre-wrap;word-wrap:break-word}
.sheet .meta{margin-top:12px;font-size:1.2rem;color:var(--ink-soft)}
.sheet .row{display:flex;gap:10px;justify-content:flex-end;margin-top:12px}
.ghost{height:38px;padding:0 18px;font-family:'Caveat',cursive;font-weight:700;font-size:1.2rem;color:var(--ink);cursor:pointer;
  background:rgba(255,250,235,.7);border:1.5px solid rgba(91,58,41,.4);border-radius:999px}
.ghost.del{color:#a3223d}

@media (prefers-reduced-motion:reduce){.h.drop{animation:none}.pad{transition:none}}

/* ===== Phones held upright: stack the two equal pages ===== */
@media (max-width:760px),(max-aspect-ratio:1/1){
  .scene{padding:52px 12px 24px}
  .stage{--u:min(3.5vw,14px)}
  .pages{grid-template-columns:1fr;height:auto;min-height:0;gap:14px;overflow:visible;box-shadow:none;border-radius:0}
  .page{border-radius:14px;box-shadow:0 12px 30px rgba(0,0,0,.45),0 0 0 3px #b88a2e;padding:42px 32px 36px}
  .pad{height:380px}
  .jarwrap{height:360px;width:auto;max-width:100%}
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

<?php if (!$me): ?>
    <div class="pages"><section class="page left" style="grid-column:1/-1"><p class="prompt">Your account isn't linked to a couple yet.</p></section></div>
<?php else: ?>
    <div class="pages">
      <section class="page left" aria-label="Write a note">
        <form class="pad" id="pad" autocomplete="off">
          <div class="swatches" role="radiogroup" aria-label="Note color">
<?php foreach ($cats as $key => $c): ?>
            <button type="button" class="sw" role="radio" data-cat="<?= h($key) ?>" aria-checked="false"
                    aria-label="<?= h($c['name'] . ' – ' . $c['prompt']) ?>" title="<?= h($c['name'] . ' – ' . $c['prompt']) ?>"
                    style="--c:<?= h($c['paper']) ?>"></button>
<?php endforeach; ?>
          </div>
          <p class="prompt" id="prompt"></p>
          <label class="sr" for="noteBody">Your note</label>
          <textarea id="noteBody" maxlength="2000" placeholder="write it here…"></textarea>
          <button class="go" id="send" type="submit">Fold it into the jar 💌</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="The love jar">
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
        <div class="jarwrap" id="jar">
          <svg class="back" viewBox="0 0 300 380" aria-hidden="true">
            <defs>
              <linearGradient id="gl" x1="0" x2="1"><stop offset="0" stop-color="#fff" stop-opacity=".55"/><stop offset=".5" stop-color="#fff" stop-opacity=".18"/><stop offset="1" stop-color="#e9f3f5" stop-opacity=".5"/></linearGradient>
              <linearGradient id="lid" x1="0" x2="1"><stop offset="0" stop-color="#8f6a1f"/><stop offset=".45" stop-color="#e2bd5e"/><stop offset="1" stop-color="#8f6a1f"/></linearGradient>
            </defs>
            <ellipse cx="150" cy="368" rx="104" ry="8" fill="rgba(91,58,41,.25)"/>
            <path d="M74 62H226C262 88 272 130 272 176V318C272 350 252 364 220 364H80C48 364 28 350 28 318V176C28 130 38 88 74 62Z" fill="url(#gl)" stroke="rgba(120,90,60,.55)" stroke-width="3"/>
            <rect x="78" y="46" width="144" height="20" rx="7" fill="url(#gl)" stroke="rgba(120,90,60,.55)" stroke-width="3"/>
          </svg>
          <p class="empty" id="empty">The jar is empty. Write the first note ♥</p>
          <div class="hearts" id="hearts"></div>
          <svg class="glare" viewBox="0 0 300 380" aria-hidden="true">
            <path d="M50 150C50 128 56 108 70 92" fill="none" stroke="#fff" stroke-opacity=".8" stroke-width="7" stroke-linecap="round"/>
            <path d="M46 176V300" fill="none" stroke="#fff" stroke-opacity=".5" stroke-width="6" stroke-linecap="round"/>
            <path d="M252 170V230" fill="none" stroke="#fff" stroke-opacity=".35" stroke-width="4" stroke-linecap="round"/>
            <rect x="82" y="10" width="136" height="38" rx="9" fill="url(#lid)" stroke="#6d4f14" stroke-width="2"/>
            <path d="M96 18V40M112 18V40M128 18V40M144 18V40M160 18V40M176 18V40M192 18V40M208 18V40" stroke="#6d4f14" stroke-opacity=".35" stroke-width="2"/>
            <path d="M78 58H222" stroke="#c9566f" stroke-width="7" stroke-linecap="round"/>
            <path d="M150 58c-14-16-30-8-24 4s24 2 24-4zM150 58c14-16 30-8 24 4s-24 2-24-4z" fill="#e07a90" stroke="#8f3149" stroke-width="1.5"/>
          </svg>
        </div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden>
  <div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="mTitle">
    <h2 id="mTitle"></h2>
    <p class="txt" id="mText"></p>
    <p class="meta" id="mMeta"></p>
    <div class="row">
      <button type="button" class="ghost del" id="mDel" hidden>Delete</button>
      <button type="button" class="ghost" id="mClose">Close</button>
    </div>
  </div>
</div>

<script>
window.JAR = <?= $boot ?>;
(function () {
  var D = window.JAR, NS = 'http://www.w3.org/2000/svg';
  var pad = document.getElementById('pad');
  if (!pad) return;
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var body = document.getElementById('noteBody'), prompt = document.getElementById('prompt'),
      err = document.getElementById('err'), send = document.getElementById('send'),
      hearts = document.getElementById('hearts'), jar = document.getElementById('jar'),
      empty = document.getElementById('empty'), sws = pad.querySelectorAll('.sw');
  var cat = 'love', notes = D.notes.slice();

  function pick(k) {
    cat = k;
    pad.style.setProperty('--paper', D.cats[k].paper);
    prompt.textContent = D.cats[k].prompt;
    sws.forEach(function (b) { b.setAttribute('aria-checked', b.dataset.cat === k ? 'true' : 'false'); });
  }
  sws.forEach(function (b) { b.addEventListener('click', function () { pick(b.dataset.cat); body.focus(); }); });
  pick('love');

  function hash(s) { var h = 2166136261; for (var i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619); return h >>> 0; }
  function when(iso) {
    try { return new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium', timeStyle: 'short' }); }
    catch (e) { return ''; }
  }
  function heartSvg() {
    var s = document.createElementNS(NS, 'svg'), u = document.createElementNS(NS, 'use');
    s.setAttribute('viewBox', '0 0 24 24'); u.setAttribute('href', '#hrt'); s.appendChild(u); return s;
  }

  function makeHeart(n, i) {
    var h = hash(n.id), x, y;
    if (i < 35) { x = (i % 5) * 17 + 2 + ((h % 7) - 3); y = Math.floor(i / 5) * 12 + (((h >>> 8) % 5) - 2); }
    else { x = h % 80; y = (h >>> 9) % 72; }
    x = Math.max(0, Math.min(80, x)); y = Math.max(0, Math.min(74, y));
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'h'; b.dataset.id = n.id;
    b.style.cssText = 'left:' + x + '%;bottom:' + y + '%;z-index:' + (i % 100) + ';--r:' + (((h >>> 16) % 50) - 25) + 'deg;--c:' + D.cats[n.category].heart;
    b.setAttribute('aria-label', 'Open a ' + D.cats[n.category].name.toLowerCase() + ' note: ' + D.cats[n.category].prompt);
    b.appendChild(heartSvg());
    b.addEventListener('click', function () { openNote(n); });
    return b;
  }

  function render() {
    hearts.textContent = '';
    notes.forEach(function (n, i) { if (D.cats[n.category]) hearts.appendChild(makeHeart(n, i)); });
    empty.hidden = notes.length > 0;
  }
  render();

  /* ---- read a note ---- */
  var modal = document.getElementById('modal'), sheet = document.getElementById('sheet'),
      mDel = document.getElementById('mDel'), mClose = document.getElementById('mClose'), current = null, opener = null;
  function openNote(n) {
    current = n; opener = document.activeElement;
    var c = D.cats[n.category];
    sheet.style.setProperty('--paper', c.paper);
    document.getElementById('mTitle').textContent = c.prompt;
    document.getElementById('mText').textContent = n.body;
    document.getElementById('mMeta').textContent = (n.author_id === D.me ? 'You' : (D.names[n.author_id] || 'Your partner')) + ' · ' + when(n.created_at);
    mDel.hidden = n.author_id !== D.me;
    modal.hidden = false;
    if (!reduce) sheet.animate([{ transform: 'scale(.15) rotate(40deg)', opacity: 0 }, { transform: 'scale(1) rotate(-1deg)', opacity: 1 }], { duration: 380, easing: 'cubic-bezier(.2,.8,.3,1.1)' });
    mClose.focus();
  }
  function closeNote() { modal.hidden = true; current = null; if (opener && opener.focus) opener.focus(); }
  mClose.addEventListener('click', closeNote);
  modal.addEventListener('click', function (e) { if (e.target === modal) closeNote(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeNote(); });
  mDel.addEventListener('click', function () {
    if (!current || !confirm('Take this note out of the jar?')) return;
    var id = current.id, fd = new FormData();
    fd.append('csrf', D.csrf); fd.append('action', 'delete'); fd.append('id', id);
    post(fd).then(function (r) {
      if (r.ok) { notes = notes.filter(function (n) { return n.id !== id; }); render(); closeNote(); }
      else alert('Could not delete that note. Please try again.');
    });
  });

  function post(fd) {
    return fetch('/lovejar', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }

  /* ---- fold the note into a heart and send it to the jar ---- */
  function wait(a) { return a.finished.catch(function () {}); }
  function target() {
    var r = jar.getBoundingClientRect();
    return { x: r.left + r.width / 2, y: r.top + r.height * 0.1 };
  }

  async function foldAndFly(text, c) {
    var r = pad.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
    var fl = document.createElement('div');
    fl.className = 'flyer'; fl.textContent = text;
    fl.style.cssText = 'left:' + r.left + 'px;top:' + r.top + 'px;width:' + r.width + 'px;height:' + r.height + 'px;background:' + c.paper;
    document.body.appendChild(fl);
    pad.classList.add('away');
    var e = 'ease-in-out', f = { fill: 'forwards' };
    await wait(fl.animate([{ transform: 'scale(1,1)' }, { transform: 'scale(1,.5)' }], Object.assign({ duration: 380, easing: e }, f)));      // fold in half
    await wait(fl.animate([{ transform: 'scale(1,.5)' }, { transform: 'scale(.4,.5) rotate(4deg)' }], Object.assign({ duration: 380, easing: e }, f))); // fold again
    fl.remove();

    var hf = document.createElement('div');                                                                                                      // becomes a heart
    hf.className = 'flyheart'; hf.style.cssText = 'left:' + (cx - 36) + 'px;top:' + (cy - 36) + 'px;--c:' + c.heart;
    hf.appendChild(heartSvg()); document.body.appendChild(hf);
    await wait(hf.animate([{ transform: 'scale(.3) rotate(-20deg)' }, { transform: 'scale(1.25) rotate(8deg)' }, { transform: 'scale(1) rotate(0)' }], { duration: 420, easing: 'ease-out' }));

    var t = target(), dx = t.x - cx, dy = t.y - cy;                                                                                              // fly to the jar
    await wait(hf.animate([
      { transform: 'translate(0,0) scale(1) rotate(0)' },
      { transform: 'translate(' + dx * 0.55 + 'px,' + (dy - 140) + 'px) scale(.85) rotate(170deg)' },
      { transform: 'translate(' + dx + 'px,' + dy + 'px) scale(.6) rotate(340deg)' }
    ], { duration: 800, easing: 'ease-in-out', fill: 'forwards' }));
    return hf;
  }

  function land(n) {
    notes.push(n);
    empty.hidden = true;
    var el = makeHeart(n, notes.length - 1);
    hearts.appendChild(el);
    if (!reduce) {
      var tg = target(), hr = el.getBoundingClientRect();
      el.style.setProperty('--dx', (tg.x - (hr.left + hr.width / 2)) + 'px');
      el.style.setProperty('--dy', (tg.y - (hr.top + hr.height / 2)) + 'px');
      el.classList.add('drop');
      jar.animate([{ transform: 'rotate(0)' }, { transform: 'rotate(-1.6deg)' }, { transform: 'rotate(1.2deg)' }, { transform: 'rotate(0)' }], { duration: 420, delay: 420 });
    }
  }

  function showErr(m) { err.textContent = m || ''; }

  pad.addEventListener('submit', async function (ev) {
    ev.preventDefault();
    var text = body.value.trim();
    if (!text) { showErr('Write something first ♥'); body.focus(); return; }
    showErr(''); send.disabled = true;
    var fd = new FormData();
    fd.append('csrf', D.csrf); fd.append('action', 'add'); fd.append('category', cat); fd.append('body', text);
    var req = post(fd), c = D.cats[cat], hf = null;
    if (!reduce) hf = await foldAndFly(text, c);
    var res = await req;
    if (hf) hf.remove();
    pad.classList.remove('away');
    if (res.ok && res.note) {
      land(res.note);
      body.value = '';
    } else {
      showErr(res.error || 'Could not save your note. Please try again.');
    }
    send.disabled = false;
  });
})();
</script>
</body>
</html>