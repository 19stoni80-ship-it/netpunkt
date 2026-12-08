<?php
// Netpunkt – hochgeladene Angebotsfotos aus dem Datenordner ausliefern (/bilder/<name> -> _php/bild.php?n=<name>)
declare(strict_types=1);
require __DIR__ . '/lib.php';
$n = (string) ($_GET['n'] ?? '');
$typ = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
if (!preg_match('/^[a-f0-9]{24}\.(jpg|png|webp)$/', $n, $m) || !is_file("$IMG_DIR/$n")) {
  http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Nicht gefunden'; exit;
}
sicherheitsHeader();
header('Content-Type: ' . $typ[$m[1]]);
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Length: ' . filesize("$IMG_DIR/$n"));
readfile("$IMG_DIR/$n");
