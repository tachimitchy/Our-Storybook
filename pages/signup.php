<?php
require_once __DIR__ . '/../lib/auth.php';

if (current_user()) redirect('/home');

$error  = '';
$name   = '';
$email  = '';
$closed = false;   // both places in the book are already taken
$broken = false;   // the database is not set up yet

// Which places in the book are already taken?
$taken = [];
$r = sb_admin('GET', '/rest/v1/profiles?select=slot');
if ($r['ok']) {
  foreach ($r['data'] as $row) $taken[] = (int)($row['slot'] ?? 0);
  $closed = count($taken) >= 2;
} else {
  $broken = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$closed && !$broken) {
  $name     = trim((string)($_POST['name'] ?? ''));
  $email    = trim((string)($_POST['email'] ?? ''));
  $password = (string)($_POST['password'] ?? '');
  $code     = trim((string)($_POST['code'] ?? ''));

  // Which code was typed? (1 = couple 1, 2 = couple 2)
  $c1   = (string)env('COUPLE_1_SIGNUP_CODE', '');
  $c2   = (string)env('COUPLE_2_SIGNUP_CODE', '');
  $slot = 0;
  if ($c1 !== '' && hash_equals($c1, $code))      $slot = 1;
  elseif ($c2 !== '' && hash_equals($c2, $code))  $slot = 2;

  if (!csrf_ok($_POST['csrf'] ?? null)) {
    $error = 'This page expired. Please try again.';
  } elseif ($name === '' || mb_strlen($name) > 40) {
    $error = 'Please type your name (up to 40 letters).';
  } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $error = 'Please type a valid email.';
  } elseif (strlen($password) < 8) {
    $error = 'Your password needs at least 8 characters.';
  } elseif ($slot === 0) {
    usleep(600000);   // slow down guessing
    $error = "That code doesn't open the book.";
  } elseif (in_array($slot, $taken, true)) {
    $error = 'This code has already been used.';
  } else {
    // 1) create the account (already confirmed, no email needed)
    $cr = sb_admin('POST', '/auth/v1/admin/users', [
      'email'         => $email,
      'password'      => $password,
      'email_confirm' => true,
      'user_metadata' => ['display_name' => $name],
    ]);

    if (!$cr['ok'] || empty($cr['data']['id'])) {
      $c = (string)($cr['data']['error_code'] ?? '');
      if ($c === 'email_exists')        $error = 'That email already has an account.';
      elseif ($c === 'weak_password')   $error = 'Please pick a stronger password.';
      else                              $error = 'Could not create the account. Please try again.';
    } else {
      $uid = (string)$cr['data']['id'];

      // 2) give this person their place in the book
      $pr = sb_admin('POST', '/rest/v1/profiles',
        ['id' => $uid, 'slot' => $slot, 'display_name' => $name],
        ['Prefer: return=minimal']);

      if (!$pr['ok']) {
        sb_admin('DELETE', '/auth/v1/admin/users/' . rawurlencode($uid));   // undo
        $error = 'That place in the book was just taken.';
      } else {
        // 3) log them in
        $lr = sb_call('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password]);
        if ($lr['ok'] && !empty($lr['data']['access_token'])) {
          store_session($lr['data']);
          redirect('/home');
        }
        redirect('/login');
      }
    }
  }
}

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Join our Storybook</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:wght@700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--ink:#5b3a29;--ink-soft:#8a6a52;--gold:#b88a2e;--rose:#c9566f}
body{min-height:100vh;min-height:100dvh;display:grid;place-items:center;padding:20px;color:var(--ink);font-family:'Caveat','Segoe Script',cursive;background:#e8cf9f}
.bg{position:fixed;inset:-20px;z-index:0;background:url('/asset?f=book.jpg') center/cover no-repeat;filter:blur(6px) brightness(.85)}
.card{position:relative;z-index:1;width:100%;max-width:430px;padding:30px 26px 26px;text-align:center;
  background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:24px;
  box-shadow:0 14px 40px rgba(60,30,10,.4),inset 0 0 0 5px rgba(255,250,235,.8)}
h1{font-family:'Cormorant Garamond',Georgia,serif;font-size:2.1rem;line-height:1.1;margin-bottom:6px}
.sub{font-size:1.35rem;color:var(--ink-soft);margin-bottom:18px;line-height:1.1}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
input{display:block;width:100%;height:46px;margin-bottom:12px;padding:0 14px;font-family:'Caveat',cursive;font-weight:700;font-size:1.35rem;
  color:var(--ink);background:rgba(255,250,235,.8);border:1.5px solid rgba(184,138,46,.65);border-radius:12px;outline:none}
input::placeholder{color:rgba(91,58,41,.5);font-weight:500}
input:focus{border-color:var(--rose);box-shadow:0 0 0 3px rgba(201,86,111,.2)}
button.go{width:100%;height:48px;margin-top:4px;font-family:'Caveat',cursive;font-weight:700;font-size:1.5rem;color:#fff8e8;cursor:pointer;
  background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
button.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
button.go:disabled{opacity:.7;cursor:wait}
.err{margin-bottom:12px;font-size:1.3rem;font-weight:700;line-height:1.1;color:#a3223d}
.note{margin-top:16px;font-size:1.25rem;color:var(--ink-soft)}
.note a{color:var(--rose);font-weight:700}
</style>
</head>
<body>
<div class="bg" aria-hidden="true"></div>
<main class="card">
  <?php if ($broken): ?>
    <h1>Almost ready…</h1>
    <p class="sub">The database isn't set up yet.<br>Run the SQL file in Supabase, then come back.</p>
  <?php elseif ($closed): ?>
    <h1>Our Storybook</h1>
    <p class="sub">The book already has its two writers ♥</p>
    <p class="note"><a href="/login">Open the book</a></p>
  <?php else: ?>
    <h1>Join our Storybook</h1>
    <p class="sub">Use your secret code to take your place in the book ♥</p>
    <?php if ($error): ?><p class="err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <form id="signupForm" method="post" action="/signup">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <label class="sr" for="name">Your name</label>
      <input id="name" name="name" type="text" maxlength="40" autocomplete="nickname" placeholder="your name" value="<?= h($name) ?>" required>
      <label class="sr" for="email">Email</label>
      <input id="email" name="email" type="email" inputmode="email" autocomplete="username" placeholder="your email" value="<?= h($email) ?>" required>
      <label class="sr" for="password">Password</label>
      <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" placeholder="password (8+ characters)" required>
      <label class="sr" for="code">Secret code</label>
      <input id="code" name="code" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="your secret code" required>
      <button class="go" type="submit">Take my place 💌</button>
    </form>
    <p class="note">Already have a place? <a href="/login">Open the book</a></p>
  <?php endif; ?>
</main>
<script>
(function () {
  var f = document.getElementById('signupForm');
  if (!f) return;
  var b = f.querySelector('.go'), label = b.textContent;
  f.addEventListener('submit', function () { b.disabled = true; b.textContent = 'Opening…'; });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { b.disabled = false; b.textContent = label; } });
})();
</script>
</body>
</html>