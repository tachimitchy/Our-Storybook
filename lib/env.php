<?php
// Reads a setting from the environment (Vercel) or from the local .env file.
function env(string $key, ?string $default = null): ?string {
  static $loaded = false;
  if (!$loaded) {
    $loaded = true;
    $file = __DIR__ . '/../.env';
    if (is_file($file)) {
      foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\"'");
        if ($k !== '' && getenv($k) === false) {
          putenv($k . '=' . $v);
          $_ENV[$k] = $v;
        }
      }
    }
  }
  $v = getenv($key);
  return ($v === false || $v === '') ? $default : $v;
}