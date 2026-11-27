<?php
require_once __DIR__ . '/../lib/auth.php';

$user  = require_login();
$csrf  = csrf_token();
$email = h($user['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Our Storybook</title>
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;700&family=Cormorant+Garamond:wght@700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;display:grid;place-items:center;padding:20px;background:linear-gradient(#f5e8c9,#e8cf9f);color:#5b3a29;font-family:'Caveat',cursive;text-align:center}
.card{width:100%;max-width:460px;padding:34px 26px;background:linear-gradient(#fffaf0,#f6e8c8);border:2px solid #b88a2e;border-radius:24px;box-shadow:0 10px 30px rgba(91,58,41,.28),inset 0 0 0 5px rgba(255,250,235,.8)}
h1{font-family:'Cormorant Garamond',Georgia,serif;font-size:2.2rem;margin-bottom:8px}
p{font-size:1.5rem;line-height:1.2;margin-bottom:10px}
small{display:block;margin-bottom:20px;font-size:1.1rem;color:#8a6a52}
button{height:44px;padding:0 24px;font-family:'Caveat',cursive;font-weight:700;font-size:1.3rem;color:#fff8e8;cursor:pointer;background:linear-gradient(#e07a90,#c9566f);border:2px solid #b88a2e;border-radius:999px}
</style>
</head>
<body>
  <main class="card">
    <h1>Our Storybook</h1>
    <p>The first page is still blank…<br>we'll fill it together ♥</p>
    <small>logged in as <?= $email ?></small>
    <form method="post" action="/logout">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <button type="submit">Close the book</button>
    </form>
  </main>
</body>
</html>