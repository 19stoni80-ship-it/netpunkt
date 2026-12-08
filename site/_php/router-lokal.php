<?php
// Nur zum Testen am eigenen Rechner: php -S 127.0.0.1:8098 site/_php/router-lokal.php
// Bildet die Regeln aus site/.htaccess nach.
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$site = dirname(__DIR__);
if ($p === '/' || $p === '/index.html') { require __DIR__ . '/start.php'; return true; }
if (str_starts_with($p, '/api/')) { require __DIR__ . '/api.php'; return true; }
if (preg_match('#^/bilder/([a-f0-9]{24}\.(jpg|png|webp))$#', $p, $m)) { $_GET['n'] = $m[1]; require __DIR__ . '/bild.php'; return true; }
if (preg_match('#^/(verwaltung|impressum|datenschutz|anfrage)/?$#', $p, $m)) { header('Content-Type: text/html; charset=utf-8'); readfile("$site/{$m[1]}.html"); return true; }
if (preg_match('#(^|/)[_.]#', $p)) { http_response_code(404); echo 'Nicht gefunden'; return true; }
return false;
