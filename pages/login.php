<?php
require_once __DIR__ . '/../lib/auth.php';

if (current_user()) redirect('/home');

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $email    = trim((string)($_POST['email'] ?? ''));
  $password = (string)($_POST['password'] ?? '');

  if (!csrf_ok($_POST['csrf'] ?? null)) {
    $error = 'This page expired. Please try again.';
  } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    $error = 'Please type your email and password.';
  } else {
    $r = sb_call('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password]);
    if ($r['ok'] && !empty($r['data']['access_token'])) {
      store_session($r['data']);
      redirect('/home');
    }
    $code  = (string)($r['data']['error_code'] ?? '');
    $error = ($code === 'email_not_confirmed') ? 'Please confirm your email first.' : 'Wrong email or password.';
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
<meta name="theme-color" content="#d9b98a">
<title>Our Storybook</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:ital,wght@0,600;0,700;1,500&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--ink:#5b3a29;--ink-soft:#8a6a52;--gold:#b88a2e;--rose:#c9566f}
html,body{height:100%}
body{background:#2b1d14;color:var(--ink);font-family:'Caveat','Segoe Script',cursive;overflow:hidden;-webkit-font-smoothing:antialiased}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}

/* ===== The book fills the screen. Everything is sized from the book's width (--u). ===== */
.scene{position:fixed;inset:0;overflow:hidden;background:#e9d3a8}
.stage{
  --u:1cqw;
  position:absolute;left:50%;top:50%;
  width:max(100vw,191.04vh);
  width:max(100vw,191.04dvh);
  aspect-ratio:1280/670;
  transform:translate(-50%,-50%);
  container-type:inline-size;
}
.art{position:absolute;inset:0;width:100%;height:100%;display:block;object-fit:cover;user-select:none;-webkit-user-drag:none}
.pages{display:contents}
.page{position:absolute;display:flex;flex-direction:column;justify-content:center;animation:rise .9s ease-out both}

/* Where the two pages sit on the picture (percent of the picture). Nudge these if needed. */
.left {left:32.4%;top:36.6%;width:16%;  height:25.4%;align-items:center;text-align:center}
.right{left:59.8%;top:35%;  width:15.2%;height:27%}

/* Left page */
.once{font-family:'Cormorant Garamond',Georgia,serif;font-style:italic;font-weight:500;font-size:calc(var(--u)*1.05);letter-spacing:.04em;color:var(--ink-soft)}
.title{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:calc(var(--u)*2.15);line-height:1.05;white-space:nowrap;margin:calc(var(--u)*.3) 0;color:var(--ink)}
.orn{font-size:calc(var(--u)*1.1);letter-spacing:.35em;color:var(--gold);margin:calc(var(--u)*.2) 0 calc(var(--u)*.4)}
.tag{font-size:calc(var(--u)*1.5);line-height:1.15;font-weight:500;color:var(--ink)}

/* Right page */
.hello{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:calc(var(--u)*1.55);text-align:center;margin-bottom:calc(var(--u)*.6);color:var(--ink)}
.field{position:relative;margin-bottom:calc(var(--u)*.55)}
.field input{
  width:100%;height:max(34px,calc(var(--u)*2.5));padding:0 calc(var(--u)*.7);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(16px,calc(var(--u)*1.5));
  color:var(--ink);background:rgba(255,250,235,.72);
  border:1.5px solid rgba(184,138,46,.65);border-radius:max(8px,calc(var(--u)*.8));outline:none;
}
.field input::placeholder{color:rgba(91,58,41,.5);font-weight:500}
.field input:focus{border-color:var(--rose);box-shadow:0 0 0 3px rgba(201,86,111,.2)}
#pw{padding-right:max(32px,calc(var(--u)*2.6))}
.eye{position:absolute;right:calc(var(--u)*.3);top:50%;transform:translateY(-50%);width:max(28px,calc(var(--u)*2));height:max(28px,calc(var(--u)*2));border:0;background:transparent;cursor:pointer;font-size:max(14px,calc(var(--u)*1.2))}
.go{
  width:100%;height:max(36px,calc(var(--u)*2.7));margin-top:calc(var(--u)*.2);
  font-family:'Caveat',cursive;font-weight:700;font-size:max(17px,calc(var(--u)*1.6));
  color:#fff8e8;cursor:pointer;
  background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;
  box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25);transition:transform .12s,filter .12s,box-shadow .12s;
}
.go:hover{filter:brightness(1.06);transform:translateY(-1px)}
.go:active{transform:translateY(2px);box-shadow:0 1px 0 #8f3149}
.go:disabled{opacity:.7;cursor:wait}
.note{margin-top:calc(var(--u)*.5);text-align:center;font-size:max(14px,calc(var(--u)*1.15));color:var(--ink-soft)}
.err{margin-top:calc(var(--u)*.5);text-align:center;line-height:1.1;font-weight:700;font-size:max(15px,calc(var(--u)*1.25));color:#a3223d}

/* Sparkles */
.spark{position:absolute;width:calc(var(--u)*.6);height:calc(var(--u)*.6);border-radius:50%;pointer-events:none;
  background:radial-gradient(circle,#fff6c9 0%,rgba(255,236,160,0) 70%);animation:tw 3.2s ease-in-out infinite}
.s1{left:30%;top:24%}.s2{left:70%;top:22%;animation-delay:.6s}.s3{left:52%;top:18%;animation-delay:1.2s}
.s4{left:38%;top:70%;animation-delay:1.8s}.s5{left:66%;top:72%;animation-delay:.9s}.s6{left:82%;top:34%;animation-delay:2.2s}.s7{left:24%;top:44%;animation-delay:1.5s}
@keyframes tw{0%,100%{opacity:.15;transform:scale(.6)}50%{opacity:1;transform:scale(1.3)}}
@keyframes rise{from{opacity:0;transform:translateY(calc(var(--u)*.5))}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.page,.spark{animation:none}}

/* ===== Phones held upright: the book becomes a banner and the form sits on a parchment card ===== */
@media (max-aspect-ratio:23/20),(max-height:560px){
  body{overflow:auto}
  .scene{position:static;min-height:100dvh;overflow:visible;background:linear-gradient(#f5e8c9,#e8cf9f)}
  .stage{--u:min(3.9vw,16px);position:relative;left:auto;top:auto;transform:none;width:100%;aspect-ratio:auto;container-type:normal}
  .art{position:static;height:34dvh;min-height:190px;max-height:340px;object-position:50% 58%;
       -webkit-mask-image:linear-gradient(#000 78%,transparent);mask-image:linear-gradient(#000 78%,transparent)}
  .spark{display:none}
  .pages{display:block;position:relative;z-index:2;width:calc(100% - 28px);max-width:500px;margin:-22px auto 28px;padding:26px 22px 24px;
         background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:24px;
         box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}
  .page{position:static;width:auto;height:auto;animation:none}
  .left{margin-bottom:20px}
  .title{font-size:calc(var(--u)*2.6)}
}
</style>
</head>
<body>
<main class="scene">
  <div class="stage">
    <img class="art" src="/asset?f=book.jpg" width="1280" height="670" alt="An open storybook on a wooden desk" fetchpriority="high">
    <i class="spark s1"></i><i class="spark s2"></i><i class="spark s3"></i><i class="spark s4"></i><i class="spark s5"></i><i class="spark s6"></i><i class="spark s7"></i>

    <div class="pages">
      <section class="page left">
        <p class="once">Once upon a time…</p>
        <h1 class="title">Our Storybook</h1>
        <p class="orn" aria-hidden="true">✦ ♥ ✦</p>
        <p class="tag">A book that you never really finish writing.</p>
      </section>

      <section class="page right">
        <h2 class="hello">Open the book</h2>
        <form id="loginForm" method="post" action="/login">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <div class="field">
            <label class="sr" for="email">Email</label>
            <input id="email" name="email" type="email" inputmode="email" autocomplete="username" placeholder="your email" value="<?= h($email) ?>" required>
          </div>
          <div class="field">
            <label class="sr" for="pw">Password</label>
            <input id="pw" name="password" type="password" autocomplete="current-password" placeholder="secret word" required>
            <button type="button" class="eye" id="eye" aria-label="Show password" aria-pressed="false">👁</button>
          </div>
          <button class="go" type="submit">Open our book 💌</button>
        </form>
        <?php if ($error): ?>
          <p class="err" role="alert"><?= h($error) ?></p>
        <?php else: ?>
          <p class="note"><a href="/signup" style="color:#c9566f;font-weight:700">first time? use your code ♥</a></p>
        <?php endif; ?>
      </section>
    </div>
  </div>
</main>

<script>
(function () {
  var eye = document.getElementById('eye'), pw = document.getElementById('pw');
  if (eye && pw) eye.addEventListener('click', function () {
    var show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    eye.setAttribute('aria-pressed', show ? 'true' : 'false');
    eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    eye.textContent = show ? '🙈' : '👁';
  });

  var form = document.getElementById('loginForm');
  if (!form) return;
  var btn = form.querySelector('.go'), label = btn.textContent;
  form.addEventListener('submit', function () { btn.disabled = true; btn.textContent = 'Opening…'; });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { btn.disabled = false; btn.textContent = label; } });
})();
</script>
</body>
</html>