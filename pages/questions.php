<?php
require_once __DIR__ . '/../lib/auth.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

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

// Couple profiles (for nicknames)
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

  if ($action === 'add') {
    $q = trim((string)($_POST['question'] ?? ''));
    if ($q === '')              reply(['ok' => false, 'error' => 'Write a question first ♥'], 422);
    if (mb_strlen($q) > 1000)   reply(['ok' => false, 'error' => 'That question is too long (1000 letters max).'], 422);

    $r = rest('POST', '/rest/v1/questions', [
      'couple_id' => $me['couple_id'],
      'author_id' => $me['id'],
      'question'  => $q,
    ], $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your question. Please try again.'], 500);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'answer') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad question.'], 422);
    $ans = trim((string)($_POST['answer'] ?? ''));
    if ($ans === '')              reply(['ok' => false, 'error' => 'Write an answer first ♥'], 422);
    if (mb_strlen($ans) > 5000)   reply(['ok' => false, 'error' => 'That answer is too long (5000 letters max).'], 422);

    $r = rest('PATCH', '/rest/v1/questions?id=eq.' . rawurlencode($id), [
      'answer'      => $ans,
      'answered_by' => $me['id'],
      'answered_at' => gmdate('c'),
    ], $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your answer.'], 500);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'update') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad question.'], 422);
    $q = trim((string)($_POST['question'] ?? ''));
    if ($q === '')              reply(['ok' => false, 'error' => 'Question cannot be empty.'], 422);
    if (mb_strlen($q) > 1000)   reply(['ok' => false, 'error' => 'That question is too long (1000 letters max).'], 422);

    $r = rest('PATCH', '/rest/v1/questions?id=eq.' . rawurlencode($id), [
      'question'  => $q,
      'edited_at' => gmdate('c'),
    ], $jwt, ['Prefer: return=representation']);
    $row = $r['ok'] ? ($r['data'][0] ?? null) : null;
    if (!$row) reply(['ok' => false, 'error' => 'Could not save your changes.'], 500);
    reply(['ok' => true, 'item' => $row]);
  }

  if ($action === 'delete') {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $id)) reply(['ok' => false, 'error' => 'Bad question.'], 422);
    $r = rest('DELETE', '/rest/v1/questions?select=id&id=eq.' . rawurlencode($id), null, $jwt, ['Prefer: return=representation']);
    reply(['ok' => $r['ok'] && !empty($r['data'])]);
  }

  reply(['ok' => false], 400);
}

$items = [];
if ($me) {
  $hr = rest('GET', '/rest/v1/questions?select=id,author_id,question,answer,answered_by,answered_at,created_at,edited_at&order=created_at.desc&limit=300', null, $jwt);
  $items = $hr['ok'] ? $hr['data'] : [];
}

$boot = json_encode([
  'me'     => $me['id'] ?? '',
  'myName' => $me['display_name'] ?? 'Me',
  'names'  => $names,
  'items'  => $items,
  'csrf'   => $csrf,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#d9b98a">
<title>Questions to Ask</title>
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

/* ===== Left page: Question notepad ===== */
.pad{position:relative;height:100%;display:flex;flex-direction:column;padding:calc(var(--u)*1.05) calc(var(--u)*.95) calc(var(--u)*.85);
  background:#fffaf0;border-radius:4px 4px 8px 8px;transform:rotate(-1deg);
  box-shadow:0 calc(var(--u)*.35) calc(var(--u)*1) rgba(91,58,41,.3),0 1px 0 rgba(255,255,255,.6) inset}
.pad::before{content:"";position:absolute;left:50%;top:calc(var(--u)*-.65);width:calc(var(--u)*4.8);height:calc(var(--u)*1.3);
  transform:translateX(-50%) rotate(2deg);background:rgba(255,248,225,.75);border:1px solid rgba(184,138,46,.3)}
.pad-h{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;text-align:center;font-size:max(18px,calc(var(--u)*1.55));line-height:1.05;margin-bottom:calc(var(--u)*.25)}
.asker{text-align:center;font-size:max(14px,calc(var(--u)*1.15));color:var(--rose);font-weight:700;margin-bottom:calc(var(--u)*.45)}
.pad textarea{flex:1;min-height:0;width:100%;resize:none;border:0;outline:0;background-color:transparent;color:var(--ink);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(18px,calc(var(--u)*1.5));line-height:1.35em;
  background-image:repeating-linear-gradient(transparent 0,transparent calc(1.35em - 1px),rgba(91,58,41,.2) calc(1.35em - 1px),rgba(91,58,41,.2) 1.35em);
  background-attachment:local}
.pad textarea::placeholder{color:rgba(91,58,41,.45);font-weight:500}
.go{width:100%;height:max(38px,calc(var(--u)*2.75));margin-top:calc(var(--u)*.5);font-family:'Caveat',cursive;font-weight:700;
  font-size:max(17px,calc(var(--u)*1.5));color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);
  border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.err{min-height:1em;margin-top:calc(var(--u)*.25);text-align:center;font-weight:700;font-size:max(14px,calc(var(--u)*1.1));color:#a3223d;line-height:1.05}

/* ===== Right page: Q&A cards ===== */
.list{height:100%;overflow-y:auto;display:flex;flex-direction:column;gap:calc(var(--u)*.65);padding:calc(var(--u)*.3);
  scrollbar-width:thin;scrollbar-color:rgba(184,138,46,.6) transparent}
.qcard{padding:calc(var(--u)*.65) calc(var(--u)*.8);background:#fffdf6;border:1.5px solid rgba(184,138,46,.55);border-radius:10px;
  box-shadow:0 3px 8px rgba(91,58,41,.16);cursor:pointer;transition:transform .14s,border-color .14s}
.qcard:hover{transform:translateY(-2px);border-color:var(--rose)}
.qhead{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:3px}
.nick{display:inline-block;padding:1px 8px;border-radius:999px;font-size:max(12px,calc(var(--u)*1));font-weight:700;color:#fff8e8}
.nick.me{background:#c9566f}
.nick.partner{background:#3f7f8c}
.qtime{font-size:max(12px,calc(var(--u)*.95));color:var(--ink-soft)}
.qtxt{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:max(16px,calc(var(--u)*1.35));line-height:1.15;color:var(--ink)}
.qans{margin-top:5px;padding-top:4px;border-top:1px dashed rgba(184,138,46,.45);font-size:max(14px,calc(var(--u)*1.15));line-height:1.15;color:var(--ink)}
.qans.wait{color:var(--ink-soft);font-style:italic}
.none{height:100%;display:grid;place-items:center;text-align:center;font-size:max(18px,calc(var(--u)*1.55));line-height:1.15;color:var(--ink-soft);padding:0 calc(var(--u)*1)}

/* ===== Modal ===== */
.modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:20px;background:rgba(43,29,20,.6);overflow:auto}
.sheet{width:100%;max-width:460px;max-height:88dvh;overflow:auto;display:flex;flex-direction:column;gap:10px;padding:24px 22px 18px;
  background:#fffaf0;border:2px solid var(--gold);border-radius:16px;box-shadow:0 18px 50px rgba(0,0,0,.45)}
.sheet h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.65rem;line-height:1.15}
.ansbox{padding:12px;background:rgba(246,232,200,.5);border-radius:10px;border:1px solid rgba(184,138,46,.45)}
.ansbox .alabel{font-size:1.1rem;color:var(--ink-soft);margin-bottom:4px}
.ansbox .atxt{font-size:1.45rem;line-height:1.25;white-space:pre-wrap;word-wrap:break-word}
.sheet textarea{width:100%;min-height:96px;padding:8px 10px;resize:vertical;font-family:'Caveat',cursive;font-weight:700;font-size:1.4rem;
  color:var(--ink);background:rgba(255,250,235,.9);border:1.5px solid rgba(184,138,46,.65);border-radius:8px;outline:none}
.sheet textarea:focus{border-color:var(--rose)}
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
  .pad{height:280px}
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
      <section class="page left" aria-label="Ask a question">
        <form class="pad" id="pad" autocomplete="off">
          <h1 class="pad-h">Questions to Ask</h1>
          <p class="asker">Asking as <?= h($me['display_name']) ?> ♥</p>
          <label class="sr" for="qBody">Your question</label>
          <textarea id="qBody" maxlength="1000" placeholder="what's on your mind? ask anything…"></textarea>
          <button class="go" id="send" type="submit">Ask this question 💭</button>
          <p class="err" id="err" role="alert"></p>
        </form>
      </section>

      <section class="page right" aria-label="Questions and answers">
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
        <p class="none" id="none">No questions yet.<br>Ask the first one ♥</p>
        <div class="list" id="list" hidden></div>
      </section>
    </div>
<?php endif; ?>
  </div>
</main>

<div class="modal" id="modal" hidden>
  <div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="mHead">
    <div>
      <span class="nick" id="mNick"></span>
    </div>
    <h2 id="mHead"></h2>

    <div id="mView">
      <div class="ansbox" id="mAnsBox" hidden>
        <p class="alabel" id="mAnsMeta"></p>
        <p class="atxt" id="mAnsTxt"></p>
      </div>
      <div style="margin-top:8px">
        <label for="mAnsIn" style="display:block;font-size:1.2rem;color:var(--ink-soft);margin-bottom:4px" id="mAnsLabel">Write your answer:</label>
        <textarea id="mAnsIn" maxlength="5000" placeholder="type your answer here…"></textarea>
      </div>
    </div>

    <div id="mEditBox" hidden>
      <label for="eQ" style="display:block;font-size:1.2rem;color:var(--ink-soft);margin-bottom:4px">Edit your question:</label>
      <textarea id="eQ" maxlength="1000"></textarea>
    </div>

    <p class="meta" id="mMeta"></p>
    <p class="err" id="mErr" role="alert"></p>
    <div class="row">
      <button type="button" class="ghost del" id="mDel" hidden>Delete</button>
      <button type="button" class="ghost" id="mEditBtn" hidden>Edit Q</button>
      <button type="button" class="ghost main" id="mAnsBtn">Save Answer 💌</button>
      <button type="button" class="ghost" id="mCancel" hidden>Cancel</button>
      <button type="button" class="ghost main" id="mSave" hidden>Save</button>
      <button type="button" class="ghost" id="mClose">Close</button>
    </div>
  </div>
</div>

<script>
window.QUESTIONS = <?= $boot ?>;
(function () {
  var Q = window.QUESTIONS, pad = document.getElementById('pad');
  if (!pad) return;
  var $ = function (id) { return document.getElementById(id); };
  var items = Q.items.slice(), cur = null;

  function showErr(m) { $('err').textContent = m || ''; }
  function nick(id) { return Q.names[id] || (id === Q.me ? Q.myName : 'Partner'); }
  function when(iso) {
    try { return new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' }); } catch (e) { return ''; }
  }
  function post(fd) {
    return fetch('/questions', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'No connection. Please try again.' }; });
  }

  function render() {
    var list = $('list');
    list.textContent = '';
    items.forEach(function (it) {
      var card = document.createElement('article');
      card.className = 'qcard'; card.tabIndex = 0;
      card.addEventListener('click', function () { openModal(it); });
      card.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openModal(it); } });

      var head = document.createElement('div'); head.className = 'qhead';
      var badge = document.createElement('span');
      badge.className = 'nick ' + (it.author_id === Q.me ? 'me' : 'partner');
      badge.textContent = 'Asked by ' + nick(it.author_id);

      var tm = document.createElement('span'); tm.className = 'qtime'; tm.textContent = when(it.created_at);
      head.appendChild(badge); head.appendChild(tm);

      var qt = document.createElement('p'); qt.className = 'qtxt'; qt.textContent = it.question;
      card.appendChild(head); card.appendChild(qt);

      var ans = document.createElement('p');
      if (it.answer) {
        ans.className = 'qans';
        ans.textContent = nick(it.answered_by) + ': ' + it.answer;
      } else {
        ans.className = 'qans wait';
        ans.textContent = 'Tap to answer…';
      }
      card.appendChild(ans);
      list.appendChild(card);
    });
    $('none').hidden = items.length > 0;
    list.hidden = items.length === 0;
  }
  render();

  pad.addEventListener('submit', async function (e) {
    e.preventDefault();
    var text = $('qBody').value.trim();
    if (!text) { showErr('Write a question first ♥'); $('qBody').focus(); return; }
    showErr(''); $('send').disabled = true; $('send').textContent = 'Sending…';
    var fd = new FormData();
    fd.append('csrf', Q.csrf); fd.append('action', 'add'); fd.append('question', text);
    var res = await post(fd);
    $('send').disabled = false; $('send').textContent = 'Ask this question 💭';
    if (res.ok && res.item) {
      items.unshift(res.item);
      $('qBody').value = '';
      render();
    } else showErr(res.error || 'Could not save your question.');
  });

  function setEdit(on) {
    $('mView').hidden = on; $('mEditBox').hidden = !on;
    var mine = cur && cur.author_id === Q.me;
    $('mEditBtn').hidden = on || !mine;
    $('mDel').hidden = on || !mine;
    $('mAnsBtn').hidden = on;
    $('mSave').hidden = !on; $('mCancel').hidden = !on; $('mClose').hidden = on;
    $('mErr').textContent = '';
  }

  function fillModal() {
    var nk = $('mNick');
    nk.className = 'nick ' + (cur.author_id === Q.me ? 'me' : 'partner');
    nk.textContent = 'Asked by ' + nick(cur.author_id);
    $('mHead').textContent = cur.question;

    if (cur.answer) {
      $('mAnsBox').hidden = false;
      $('mAnsMeta').textContent = 'Answered by ' + nick(cur.answered_by) + ' · ' + when(cur.answered_at);
      $('mAnsTxt').textContent = cur.answer;
      $('mAnsLabel').textContent = 'Update answer:';
      $('mAnsIn').value = cur.answer;
    } else {
      $('mAnsBox').hidden = true;
      $('mAnsLabel').textContent = 'Write your answer:';
      $('mAnsIn').value = '';
    }
    $('mMeta').textContent = 'Asked ' + when(cur.created_at) + (cur.edited_at ? ' · edited ' + when(cur.edited_at) : '');
  }

  function openModal(it) {
    cur = it; fillModal(); setEdit(false); $('modal').hidden = false; $('mAnsIn').focus();
  }
  function closeModal() { $('modal').hidden = true; cur = null; }

  $('mClose').addEventListener('click', closeModal);
  $('modal').addEventListener('click', function (e) { if (e.target === $('modal') && $('mEditBox').hidden) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('modal').hidden) closeModal(); });

  $('mAnsBtn').addEventListener('click', async function () {
    var ans = $('mAnsIn').value.trim();
    if (!ans) { $('mErr').textContent = 'Write an answer first ♥'; return; }
    $('mAnsBtn').disabled = true;
    var fd = new FormData();
    fd.append('csrf', Q.csrf); fd.append('action', 'answer'); fd.append('id', cur.id); fd.append('answer', ans);
    var res = await post(fd);
    $('mAnsBtn').disabled = false;
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fillModal(); render();
    } else $('mErr').textContent = res.error || 'Could not save your answer.';
  });

  $('mEditBtn').addEventListener('click', function () {
    $('eQ').value = cur.question; setEdit(true); $('eQ').focus();
  });
  $('mCancel').addEventListener('click', function () { setEdit(false); });

  $('mSave').addEventListener('click', async function () {
    var q = $('eQ').value.trim();
    if (!q) { $('mErr').textContent = 'Question cannot be empty.'; return; }
    $('mSave').disabled = true;
    var fd = new FormData();
    fd.append('csrf', Q.csrf); fd.append('action', 'update'); fd.append('id', cur.id); fd.append('question', q);
    var res = await post(fd);
    $('mSave').disabled = false;
    if (res.ok && res.item) {
      var i = items.findIndex(function (x) { return x.id === cur.id; });
      if (i > -1) items[i] = res.item;
      cur = res.item; fillModal(); render(); setEdit(false);
    } else $('mErr').textContent = res.error || 'Could not save changes.';
  });

  $('mDel').addEventListener('click', async function () {
    if (!cur || !confirm('Delete this question?')) return;
    var id = cur.id, fd = new FormData();
    fd.append('csrf', Q.csrf); fd.append('action', 'delete'); fd.append('id', id);
    var res = await post(fd);
    if (res.ok) { items = items.filter(function (x) { return x.id !== id; }); render(); closeModal(); }
    else $('mErr').textContent = 'Could not delete that question.';
  });
})();
</script>
</body>
</html>
