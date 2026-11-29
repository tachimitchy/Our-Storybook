<?php
require_once __DIR__ . '/../lib/db.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

$sec = SECTIONS[$section] ?? null;
if (!$sec) { http_response_code(404); exit; }

$error = '';
$title = '';
$body  = '';

// Who is in my couple?
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&order=created_at.asc', null, $jwt);
$me = null;
$names = [];
foreach (($pr['ok'] ? $pr['data'] : []) as $p) {
  $names[$p['id']] = $p['display_name'];
  if ($p['id'] === ($user['id'] ?? '')) $me = $p;
}
if (!$me) redirect('/home');

$self = '/book/' . $section;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok($_POST['csrf'] ?? null)) {
    $error = 'This page expired. Please try again.';
  } else {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'add') {
      $title = trim((string)($_POST['title'] ?? ''));
      $body  = trim((string)($_POST['body'] ?? ''));
      if ($title === '' || mb_strlen($title) > 120) {
        $error = 'Please give it a title (up to 120 letters).';
      } elseif (mb_strlen($body) > 20000) {
        $error = 'That is too long.';
      } else {
        $r = rest('POST', '/rest/v1/chapters',
          ['couple_id' => $me['couple_id'], 'author_id' => $me['id'], 'section' => $section, 'title' => $title, 'body' => $body],
          $jwt, ['Prefer: return=minimal']);
        if ($r['ok']) redirect($self);
        $error = 'Could not save. Please try again.';
      }
    } elseif ($action === 'delete') {
      $id = (string)($_POST['id'] ?? '');
      if (preg_match('/^[0-9a-fA-F-]{36}$/', $id)) {
        rest('DELETE', '/rest/v1/chapters?id=eq.' . rawurlencode($id), null, $jwt);   // only your own can be deleted
      }
      redirect($self);
    }
  }
}

$hr = rest('GET', '/rest/v1/chapters?select=id,title,body,author_id,created_at'
  . '&section=eq.' . rawurlencode($section) . '&order=created_at.desc&limit=100', null, $jwt);
$entries = $hr['ok'] ? $hr['data'] : [];

$partner = '';
foreach ($names as $id => $n) { if ($id !== $me['id']) $partner = $n; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($sec['title']) ?> · Our Storybook</title>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:wght@700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--ink:#5b3a29;--ink-soft:#8a6a52;--gold:#b88a2e;--rose:#c9566f}
body{min-height:100vh;padding:18px 14px 40px;background:linear-gradient(#f5e8c9,#e8cf9f);color:var(--ink);font-family:'Caveat','Segoe Script',cursive}
.wrap{max-width:640px;margin:0 auto}
.card{padding:22px 20px;margin-bottom:16px;background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:22px;
  box-shadow:0 8px 24px rgba(91,58,41,.22),inset 0 0 0 4px rgba(255,250,235,.8)}
.back{display:inline-block;margin-bottom:12px;padding:6px 14px;font-size:1.25rem;font-weight:700;color:var(--ink);text-decoration:none;
  background:rgba(255,248,230,.9);border:1.5px solid rgba(184,138,46,.8);border-radius:999px}
h1{font-family:'Cormorant Garamond',Georgia,serif;font-size:2.1rem;line-height:1.1}
.who{font-size:1.3rem;color:var(--ink-soft);margin-top:4px}
h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.4rem;margin-bottom:10px}
input,textarea{display:block;width:100%;margin-bottom:10px;padding:10px 12px;font-family:'Caveat',cursive;font-weight:700;font-size:1.3rem;color:var(--ink);
  background:rgba(255,250,235,.85);border:1.5px solid rgba(184,138,46,.65);border-radius:12px;outline:none}
textarea{min-height:120px;resize:vertical;line-height:1.2}
input:focus,textarea:focus{border-color:var(--rose);box-shadow:0 0 0 3px rgba(201,86,111,.2)}
button{font-family:'Caveat',cursive;font-weight:700;cursor:pointer}
.go{height:44px;padding:0 24px;font-size:1.35rem;color:#fff8e8;background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.ghost{height:36px;padding:0 14px;font-size:1.1rem;color:var(--ink-soft);background:transparent;border:1.5px solid rgba(184,138,46,.6);border-radius:999px}
.err{margin-bottom:10px;font-size:1.25rem;font-weight:700;color:#a3223d}
.entry h3{font-family:'Cormorant Garamond',Georgia,serif;font-size:1.35rem;line-height:1.15}
.meta{font-size:1.1rem;color:var(--ink-soft);margin:2px 0 8px}
.text{font-size:1.35rem;line-height:1.25;word-wrap:break-word}
.mine{border-color:var(--rose)}
.empty{font-size:1.4rem;color:var(--ink-soft);text-align:center}
</style>
</head>
<body>
<div class="wrap">
  <a class="back" href="/home#contents">← Table of Contents</a>

  <div class="card">
    <h1><?= h($sec['title']) ?></h1>
    <p class="who"><?= h($me['display_name']) ?> ♥ <?= $partner !== '' ? h($partner) : 'waiting for your partner to join…' ?></p>
  </div>

  <div class="card">
    <h2><?= h($sec['add']) ?></h2>
    <?php if ($error): ?><p class="err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <form method="post" action="<?= h($self) ?>">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="add">
      <input type="text" name="title" maxlength="120" placeholder="title" value="<?= h($title) ?>" required>
      <textarea name="body" maxlength="20000" placeholder="<?= h($sec['ph']) ?>"><?= h($body) ?></textarea>
      <button class="go" type="submit">Add to our book 💌</button>
    </form>
  </div>

  <?php if (!$entries): ?>
    <div class="card"><p class="empty"><?= h($sec['empty']) ?></p></div>
  <?php endif; ?>

  <?php foreach ($entries as $c):
    $mine   = ($c['author_id'] === $me['id']);
    $author = $mine ? 'You' : ($names[$c['author_id']] ?? 'Your partner');
  ?>
    <article class="card entry<?= $mine ? ' mine' : '' ?>">
      <h3><?= h($c['title']) ?></h3>
      <p class="meta"><?= h($author) ?> · <?= h(when((string)$c['created_at'])) ?></p>
      <?php if (trim((string)$c['body']) !== ''): ?>
        <p class="text"><?= nl2br(h($c['body'])) ?></p>
      <?php endif; ?>
      <?php if ($mine): ?>
        <form method="post" action="<?= h($self) ?>" style="margin-top:10px" onsubmit="return confirm('Delete this?')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= h($c['id']) ?>">
          <button class="ghost" type="submit">Delete</button>
        </form>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</div>
</body>
</html>