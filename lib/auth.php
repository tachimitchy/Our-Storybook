<?php
require_once __DIR__ . '/env.php';

const SB_ACCESS   = 'sb_access';
const SB_REFRESH  = 'sb_refresh';
const CSRF_COOKIE = 'sb_csrf';

function h(?string $v): string {
  return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function redirect(string $to) {
  header('Location: ' . $to, true, 303);
  exit;
}

function is_https(): bool {
  return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

// Low-level call to Supabase.
function sb_curl(string $method, string $path, ?array $body, array $headers): array {
  $url = rtrim((string)env('SUPABASE_URL'), '/') . $path;
  $ch  = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $raw    = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $data = is_string($raw) ? json_decode($raw, true) : null;
  return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'data' => is_array($data) ? $data : []];
}

// Call as a normal visitor or as a logged-in user (public key only).
function sb_call(string $method, string $path, ?array $body = null, ?string $jwt = null): array {
  $headers = ['apikey: ' . env('SUPABASE_ANON_KEY')];
  if ($jwt) $headers[] = 'Authorization: Bearer ' . $jwt;
  return sb_curl($method, $path, $body, $headers);
}

// Call with the SECRET key. Server-only. Used to create the two accounts.
function sb_admin(string $method, string $path, ?array $body = null, array $extra = []): array {
  $key     = (string)env('SUPABASE_SERVICE_ROLE_KEY');
  $headers = ['apikey: ' . $key];
  if (strpos($key, 'eyJ') === 0) $headers[] = 'Authorization: Bearer ' . $key;   // old-style JWT keys
  return sb_curl($method, $path, $body, array_merge($headers, $extra));
}

function put_cookie(string $name, string $value, int $ttl): void {
  setcookie($name, $value, [
    'expires'  => $ttl > 0 ? time() + $ttl : time() - 3600,
    'path'     => '/',
    'secure'   => is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
}

function store_session(array $t): void {
  put_cookie(SB_ACCESS,  (string)($t['access_token']  ?? ''), 60 * 60 * 24 * 30);
  put_cookie(SB_REFRESH, (string)($t['refresh_token'] ?? ''), 60 * 60 * 24 * 30);
}

function clear_session(): void {
  put_cookie(SB_ACCESS, '', 0);
  put_cookie(SB_REFRESH, '', 0);
}

// Returns the logged-in user, or null. Refreshes an expired login automatically.
function current_user(): ?array {
  static $cache = false;
  if ($cache !== false) return $cache;

  $access  = (string)($_COOKIE[SB_ACCESS]  ?? '');
  $refresh = (string)($_COOKIE[SB_REFRESH] ?? '');

  if ($access !== '') {
    $r = sb_call('GET', '/auth/v1/user', null, $access);
    if ($r['ok'] && isset($r['data']['id'])) {
      return $cache = $r['data'] + ['jwt' => $access];
    }
  }
  if ($refresh !== '') {
    $r = sb_call('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $refresh]);
    $u = $r['data']['user'] ?? null;
    if ($r['ok'] && !empty($r['data']['access_token']) && is_array($u) && isset($u['id'])) {
      store_session($r['data']);
      return $cache = $u + ['jwt' => $r['data']['access_token']];
    }
  }
  if ($access !== '' || $refresh !== '') clear_session();
  return $cache = null;
}

function require_login(): array {
  $u = current_user();
  if (!$u) redirect('/login');
  return $u;
}

// CSRF protection (a random token in a cookie, repeated in each form)
function csrf_token(): string {
  $t = (string)($_COOKIE[CSRF_COOKIE] ?? '');
  if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
    $t = bin2hex(random_bytes(32));
    put_cookie(CSRF_COOKIE, $t, 60 * 60 * 2);
    $_COOKIE[CSRF_COOKIE] = $t;
  }
  return $t;
}

function csrf_ok($posted): bool {
  $c = (string)($_COOKIE[CSRF_COOKIE] ?? '');
  return $c !== '' && is_string($posted) && hash_equals($c, $posted);
}