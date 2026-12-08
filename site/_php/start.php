<?php
// Netpunkt – Startseite mit den aktuellen Angeboten (Aufruf über .htaccess: / -> _php/start.php)
declare(strict_types=1);
require __DIR__ . '/lib.php';
try {
  $html = indexMitAngeboten((string) file_get_contents($SITE_DIR . '/index.html'));
} catch (Throwable $e) {
  error_log('Netpunkt: ' . $e);
  $html = (string) file_get_contents($SITE_DIR . '/index.html'); // notfalls die Seite ohne frische Angebote
}
sicherheitsHeader();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
echo $html;
