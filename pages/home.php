<?php
require_once __DIR__ . '/../lib/db.php';

$user = require_login();
$jwt  = $user['jwt'];
$csrf = csrf_token();

// The chapters of the table of contents, in order: title, page address, picture
$chapters = [
  ['title' => 'The Love Jar',      'href' => '/lovejar',     'img' => 'toc-row-1.jpg'],
  ['title' => 'Our Journey',       'href' => '/journey',     'img' => 'toc-row-2.jpg'],
  ['title' => 'Our Prayers',       'href' => '/prayers',     'img' => 'toc-row-3.jpg'],
  ['title' => 'Our Little Plans',  'href' => '/plans',       'img' => 'toc-row-4.jpg'],
  ['title' => 'Bucket List',       'href' => '/bucketlist',  'img' => 'toc-row-5.jpg'],
  ['title' => 'Questions to Ask',  'href' => '/questions',   'img' => 'toc-row-6.jpg'],
  ['title' => 'Life Update',       'href' => '/lifeupdate',  'img' => 'toc-row-7.jpg'],
  ['title' => 'Album',             'href' => '/album',       'img' => 'toc-row-8.jpg'],
];

// Who am I, and which couple am I in? (the database only returns my own couple)
$me = null;
$pr = rest('GET', '/rest/v1/profiles?select=id,couple_id,display_name&limit=10', null, $jwt);
if ($pr['ok']) {
  foreach ($pr['data'] as $p) { if ($p['id'] === ($user['id'] ?? '')) $me = $p; }
}

$coupleName = 'Our Storybook';
$hasCover   = false;
if ($me) {
  $cr = rest('GET', '/rest/v1/couples?select=name,cover_image&limit=1', null, $jwt);
  if ($cr['ok'] && !empty($cr['data'][0])) {
    $coupleName = (string)($cr['data'][0]['name'] ?? $coupleName);
    $hasCover   = !empty($cr['data'][0]['cover_image']);
  }
}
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
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:ital,wght@0,600;0,700;1,600&display=swap" rel="stylesheet">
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

/* Printed on the pages: the pictures "multiply" onto the paper so only the ink shows */
.ov{position:absolute;display:block;mix-blend-mode:multiply;user-select:none}
.ov img{display:block;width:100%;height:auto}

/* Page 1: the cover art on the left page, the contents page on the right page */
.cover{left:29.766%;top:36.02%;width:21.25%;transition:opacity .45s,visibility 0s}
.cover-fb{position:absolute;left:29%;top:37%;width:23%;height:24%;display:grid;place-items:center;text-align:center;
  font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:calc(var(--u)*2.4);line-height:1.05;color:#6d4326;transition:opacity .45s,visibility 0s}
.castle{left:60.94%;top:29.95%;width:13.75%;
  transition:left .85s cubic-bezier(.6,0,.2,1),top .85s cubic-bezier(.6,0,.2,1),width .85s cubic-bezier(.6,0,.2,1)}

/* Page 2: the contents page slides to the left page and the seven chapters pop in */
.s2 .castle{left:33.125%;top:28.56%;width:14.84%}
.s2 .cover,.s2 .cover-fb{opacity:0;visibility:hidden;transition:opacity .45s,visibility 0s linear .45s}

.row{left:59.6875%;width:16.25%;opacity:0;visibility:hidden;pointer-events:none;
  transition:opacity .3s,visibility 0s linear .3s,scale .18s,translate .18s,filter .18s}
.s2 .row{opacity:1;visibility:visible;pointer-events:auto;
  animation:pop .6s cubic-bezier(.2,1.3,.4,1) both;animation-delay:calc(.45s + var(--i)*.1s);
  transition:scale .18s,translate .18s,filter .18s}
.s2 .row:hover,.s2 .row:focus-visible{scale:1.035;translate:calc(var(--u)*.4) 0;outline:none;
  filter:drop-shadow(0 0 calc(var(--u)*.7) rgba(255,170,40,.95))}
@keyframes pop{
  0%{opacity:0;transform:scale(.7) translateY(calc(var(--u)*1))}
  60%{opacity:1;transform:scale(1.06)}
  100%{opacity:1;transform:scale(1)}
}

/* The gold arrow buttons */
.turn{
  position:absolute;transform:translate(-50%,-50%);
  width:max(34px,calc(var(--u)*2.7));height:max(34px,calc(var(--u)*2.7));padding:0;
  display:grid;place-items:center;color:#8f3149;cursor:pointer;
  background:radial-gradient(circle at 35% 30%,#fff8e6,#f0d79a);
  border:2px solid var(--gold);border-radius:50%;
  box-shadow:0 2px 0 #8f5b1f,0 5px 10px rgba(91,58,41,.3);
  transition:opacity .35s,visibility 0s,scale .15s;
  animation:nudge 1.8s ease-in-out infinite;
}
.turn svg{width:54%;height:54%}
.turn:hover{scale:1.12}
.turn:focus-visible{outline:3px solid var(--rose);outline-offset:3px}
.next{left:62.97%;top:67.46%}
.back{left:40.55%;top:69.55%;opacity:0;visibility:hidden;animation-name:nudgeL;transition:opacity .35s,visibility 0s linear .35s,scale .15s}
.s2 .next{opacity:0;visibility:hidden;transition:opacity .35s,visibility 0s linear .35s,scale .15s}
.s2 .back{opacity:1;visibility:visible;transition:opacity .35s .5s,visibility 0s,scale .15s}
@keyframes nudge {0%,100%{transform:translate(-50%,-50%)}50%{transform:translate(calc(-50% + var(--u)*.35),-50%)}}
@keyframes nudgeL{0%,100%{transform:translate(-50%,-50%)}50%{transform:translate(calc(-50% - var(--u)*.35),-50%)}}

/* Sparkles */
.spark{position:absolute;width:calc(var(--u)*.6);height:calc(var(--u)*.6);border-radius:50%;pointer-events:none;
  background:radial-gradient(circle,#fff6c9 0%,rgba(255,236,160,0) 70%);animation:tw 3.2s ease-in-out infinite}
.k1{left:30%;top:24%}.k2{left:70%;top:22%;animation-delay:.6s}.k3{left:52%;top:18%;animation-delay:1.2s}
.k4{left:38%;top:72%;animation-delay:1.8s}.k5{left:66%;top:74%;animation-delay:.9s}.k6{left:82%;top:34%;animation-delay:2.2s}
@keyframes tw{0%,100%{opacity:.15;transform:scale(.6)}50%{opacity:1;transform:scale(1.3)}}

/* Close the book */
.out{position:fixed;top:max(10px,env(safe-area-inset-top));right:12px;z-index:30}
.out button{height:34px;padding:0 14px;font-family:'Caveat',cursive;font-weight:700;font-size:1.1rem;color:var(--ink);cursor:pointer;
  background:rgba(255,248,230,.92);border:1.5px solid rgba(184,138,46,.8);border-radius:999px;box-shadow:0 2px 6px rgba(60,30,10,.25)}

.msg{position:absolute;inset:0;display:grid;place-items:center;padding:20px;text-align:center;font-size:1.6rem}

@media (prefers-reduced-motion:reduce){
  .spark,.turn{animation:none}
  .castle,.cover,.row{transition:none}
  .s2 .row{animation:none}
}

/* ===== Phones held upright: the book becomes a banner and the pages become cards ===== */
.m{display:none}
@media (max-aspect-ratio:23/20),(max-height:560px){
  body{overflow:auto}
  .scene{position:static;min-height:100dvh;overflow:visible;background:linear-gradient(#f5e8c9,#e8cf9f)}
  .stage{display:none}
  .m{display:block;--u:min(3.9vw,16px)}
  .m-art{display:block;width:100%;height:30dvh;min-height:170px;max-height:300px;object-fit:cover;object-position:50% 60%;
    -webkit-mask-image:linear-gradient(#000 78%,transparent);mask-image:linear-gradient(#000 78%,transparent)}
  .m-card{position:relative;z-index:2;width:calc(100% - 28px);max-width:500px;margin:-22px auto 28px;padding:18px 16px 22px;text-align:center;
    background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid var(--gold);border-radius:24px;
    box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}
  .m-card img{display:block;mix-blend-mode:multiply;margin:0 auto}
  .m-cover{width:100%}
  .m-fb{font-family:'Cormorant Garamond',Georgia,serif;font-weight:700;font-size:calc(var(--u)*2.6);padding:20px 0;line-height:1.05;color:#6d4326}
  .m-castle{width:min(62%,240px)}
  .m-btn{display:inline-flex;align-items:center;gap:8px;height:48px;padding:0 24px;margin-top:14px;
    font-family:'Caveat',cursive;font-weight:700;font-size:1.5rem;color:#fff8e8;cursor:pointer;
    background:linear-gradient(#e07a90,#c9566f);border:2px solid var(--gold);border-radius:999px;box-shadow:0 3px 0 #8f3149,0 6px 10px rgba(91,58,41,.25)}
  .m-btn:active{transform:translateY(2px)}
  .m-btn.soft{height:40px;font-size:1.2rem;color:var(--ink);background:rgba(255,248,230,.9);box-shadow:0 2px 0 rgba(184,138,46,.7)}
  .m-btn svg{width:20px;height:20px}
  .m-s2{display:none}
  .s2 .m-s1{display:none}
  .s2 .m-s2{display:block}
  .m-h{font-family:'Cormorant Garamond',Georgia,serif;font-style:italic;font-weight:700;font-size:calc(var(--u)*2.2);margin-bottom:8px;color:#7a4a2a}
  .m-row{display:block;width:100%;max-width:400px;margin:2px auto;-webkit-tap-highlight-color:rgba(201,86,111,.15)}
  .m-row img{width:100%;height:auto}
  .m-row:active img{filter:brightness(.92)}
}
</style>
</head>
<body>
<main class="scene" id="scene">
  <h1 class="sr">Our Storybook</h1>

<?php if (!$me): ?>
  <div class="msg"><p>Your account isn't linked to a couple yet.<br>Please ask for your couple's secret code to log in again.</p></div>
<?php else: ?>

  <!-- ===== The open book (laptops and wide screens) ===== -->
  <div class="stage" id="stage">
    <img class="art" src="/asset?f=book.jpg" width="1280" height="670" alt="An open storybook on a wooden desk" fetchpriority="high">
    <i class="spark k1"></i><i class="spark k2"></i><i class="spark k3"></i><i class="spark k4"></i><i class="spark k5"></i><i class="spark k6"></i>

<?php if ($hasCover): ?>
    <img class="ov cover" src="/cover" alt="<?= h($coupleName) ?>">
<?php else: ?>
    <div class="cover-fb"><span><?= h($coupleName) ?></span></div>
<?php endif; ?>

    <img class="ov castle" src="/asset?f=toc-castle.jpg" alt="Table of Contents">

    <button type="button" class="turn next" id="nextBtn" aria-label="Next page">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
    </button>
    <button type="button" class="turn back" id="backBtn" aria-label="Back to the cover">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
    </button>

<?php foreach ($chapters as $i => $c):
  $top = round((190 + $i * 40.2) / 670 * 100, 3); ?>
    <a class="ov row" style="--i:<?= $i ?>;top:<?= $top ?>%" href="<?= h($c['href']) ?>" aria-label="<?= h($c['title']) ?>">
      <img src="/asset?f=<?= h($c['img']) ?>" width="356" height="74" alt="">
    </a>
<?php endforeach; ?>
  </div>

  <!-- ===== The same book as cards (phones held upright) ===== -->
  <div class="m">
    <img class="m-art" src="/asset?f=book.jpg" alt="">
    <section class="m-card">
      <div class="m-s1">
<?php if ($hasCover): ?>
        <img class="m-cover" src="/cover" alt="<?= h($coupleName) ?>">
<?php else: ?>
        <p class="m-fb"><?= h($coupleName) ?></p>
<?php endif; ?>
        <img class="m-castle" src="/asset?f=toc-castle.jpg" alt="Table of Contents">
        <button type="button" class="m-btn" id="mNext">Open the book
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </button>
      </div>
      <div class="m-s2">
        <h2 class="m-h">Table of Contents</h2>
<?php foreach ($chapters as $c): ?>
        <a class="m-row" href="<?= h($c['href']) ?>" aria-label="<?= h($c['title']) ?>"><img src="/asset?f=<?= h($c['img']) ?>" width="356" height="74" alt=""></a>
<?php endforeach; ?>
        <button type="button" class="m-btn soft" id="mBack">← back to the cover</button>
      </div>
    </section>
  </div>

<?php endif; ?>

  <form class="out" method="post" action="/logout">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <button type="submit">Close the book</button>
  </form>
</main>

<script>
(function () {
  var scene = document.getElementById('scene');
  if (!document.getElementById('stage')) return;

  function show(n) {
    scene.classList.toggle('s2', n === 2);
    try { history.replaceState(null, '', n === 2 ? '#contents' : location.pathname); } catch (e) {}
  }

  [['nextBtn', 2], ['mNext', 2], ['backBtn', 1], ['mBack', 1]].forEach(function (p) {
    var el = document.getElementById(p[0]);
    if (el) el.addEventListener('click', function () { show(p[1]); });
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowRight') show(2);
    else if (e.key === 'ArrowLeft') show(1);
  });

  if (location.hash === '#contents') show(2);   // coming back from a chapter opens the contents page
})();
</script>
</body>
</html>