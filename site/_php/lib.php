<?php
// Netpunkt Handyshop – gemeinsamer Teil für das PHP-Hosting (easyname)
// Gegenstück zu site/_server/server.js (Node). Gleiche API, gleiche Seiten.
// Daten (SQLite-Datenbank und hochgeladene Fotos) liegen außerhalb des Upload-Ordners,
// damit der automatische Upload sie nie überschreibt.
declare(strict_types=1);

const TZ = 'Europe/Vienna';
const SESSION_DAYS = 30;
const MAX_BODY = 65536;
const MAX_IMAGE_BYTES = 4 * 1024 * 1024;
const MAX_IMAGE_BODY = 7 * 1024 * 1024;
const ADMIN_USER = 'thomas';
const ADMIN_NAME = 'Thomas';
date_default_timezone_set(TZ);

$SITE_DIR = dirname(__DIR__);
// Datenordner: in config.php am Server änderbar (Datei liegt nicht im Repository)
$DATA_DIR = getenv('NETPUNKT_DATA') ?: dirname($SITE_DIR) . '/netpunkt-daten';
if (is_file(__DIR__ . '/config.php')) require __DIR__ . '/config.php';
$IMG_DIR = $DATA_DIR . '/bilder';
if (!is_dir($IMG_DIR)) @mkdir($IMG_DIR, 0750, true);
// Falls der Datenordner doch im Web erreichbar ist: Zugriff sperren
if (!is_file($DATA_DIR . '/.htaccess')) @file_put_contents($DATA_DIR . '/.htaccess', "Require all denied\n");

const STATUS = [
  'neu' => ['Neu', true], 'in_bearbeitung' => ['In Bearbeitung', true], 'wartet_kunde' => ['Wartet auf Kunden', true],
  'wartet_teil' => ['Wartet auf Ersatzteil', true], 'abholbereit' => ['Fertig zur Abholung', true],
  'erledigt' => ['Erledigt', false], 'abgelehnt' => ['Abgelehnt', false],
];

function db(): PDO {
  static $db = null;
  global $DATA_DIR;
  if ($db) return $db;
  $db = new PDO('sqlite:' . $DATA_DIR . '/netpunkt.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $db->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;');
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS users(
  id INTEGER PRIMARY KEY, username TEXT UNIQUE NOT NULL, display TEXT NOT NULL,
  pass TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, disabled INTEGER NOT NULL DEFAULT 0,
  must_change INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, last_login INTEGER);
CREATE TABLE IF NOT EXISTS sessions(
  token TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created INTEGER NOT NULL, expires INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS angebote(
  id INTEGER PRIMARY KEY, titel TEXT NOT NULL, text TEXT NOT NULL DEFAULT '', etikett TEXT NOT NULL DEFAULT '',
  preis INTEGER, preis_alt INTEGER, preis_ab INTEGER NOT NULL DEFAULT 0, hervorheben INTEGER NOT NULL DEFAULT 0,
  gueltig_bis TEXT, hinweis TEXT NOT NULL DEFAULT '', bild TEXT, aktiv INTEGER NOT NULL DEFAULT 1,
  sort INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, updated INTEGER NOT NULL, geaendert_von TEXT);
CREATE TABLE IF NOT EXISTS anfragen(
  id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT UNIQUE NOT NULL, name TEXT NOT NULL, kontakt TEXT NOT NULL,
  marke TEXT NOT NULL DEFAULT '', modell TEXT NOT NULL DEFAULT '', problem TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'neu', ungelesen INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS anfrage_eintraege(
  id INTEGER PRIMARY KEY, anfrage_id INTEGER NOT NULL REFERENCES anfragen(id) ON DELETE CASCADE,
  art TEXT NOT NULL, text TEXT NOT NULL, von TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS ix_eintraege ON anfrage_eintraege(anfrage_id);
CREATE TABLE IF NOT EXISTS sperren(art TEXT NOT NULL, ip TEXT NOT NULL, t INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS ix_sperren ON sperren(art, ip, t);
SQL);
  if (!$db->query("SELECT 1 FROM anfragen LIMIT 1")->fetch())
    $db->exec("INSERT INTO sqlite_sequence(name,seq) SELECT 'anfragen',1000 WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name='anfragen')");
  ersterStart($db);
  return $db;
}

function now(): int { return (int) round(microtime(true) * 1000); }
function heute(): string { return date('Y-m-d'); }
function genPassword(): string {
  $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $p = '';
  for ($i = 0; $i < 12; $i++) $p .= $a[random_int(0, strlen($a) - 1)];
  return $p;
}
function q(string $sql, array $args = []): PDOStatement { $s = db()->prepare($sql); $s->execute($args); return $s; }
function one(string $sql, array $args = []): ?array { $r = q($sql, $args)->fetch(); return $r ?: null; }

function ersterStart(PDO $db): void {
  global $DATA_DIR;
  if ((int) $db->query('SELECT COUNT(*) FROM users WHERE is_admin=1')->fetchColumn() === 0) {
    $pw = genPassword();
    $db->prepare('INSERT INTO users(username,display,pass,is_admin,must_change,created) VALUES(?,?,?,1,1,?)')
      ->execute([ADMIN_USER, ADMIN_NAME, password_hash($pw, PASSWORD_DEFAULT), now()]);
    file_put_contents($DATA_DIR . '/admin-erstpasswort.txt', "Benutzer: " . ADMIN_USER . "\nErst-Passwort: $pw\n(Wird beim ersten Login geändert. Diese Datei wird danach automatisch gelöscht.)\n");
    @chmod($DATA_DIR . '/admin-erstpasswort.txt', 0600);
  }
  if ((int) $db->query('SELECT COUNT(*) FROM angebote')->fetchColumn() === 0) {
    $ins = $db->prepare("INSERT INTO angebote(titel,text,etikett,preis,preis_alt,preis_ab,hervorheben,gueltig_bis,hinweis,sort,created,updated,geaendert_von) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'Muster')");
    $t = now();
    $ins->execute(['Schutz-Set: Hülle und Panzerglas', 'Passende Hülle und Panzerglas für dein Smartphone, Panzerglas direkt im Geschäft aufgeklebt.', '−30 %', 1990, 2990, 0, 0, '2026-12-31', '', 1, $t, $t]);
    $ins->execute(['Akkutausch für iPhone', 'Neuer Akku für iPhone 11 bis iPhone 14, meist in rund einer Stunde erledigt.', 'Aktion', 5900, null, 1, 1, '2026-12-31', '', 2, $t, $t]);
    $ins->execute(['Geprüftes Smartphone', 'Samsung Galaxy A54, 128 GB, sehr guter Zustand, mit 12 Monaten Gewährleistung.', 'Gebraucht', 19900, 24900, 0, 0, null, 'solange der Vorrat reicht', 3, $t, $t]);
  }
}

// ---------- Hilfen ----------
function sicherheitsHeader(): void {
  header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: SAMEORIGIN');
}
class Fehler extends Exception { public function __construct(public int $status, string $msg) { parent::__construct($msg); } }
function esc($s): string { return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function str($v, int $max): string { return mb_substr(trim((string) ($v ?? '')), 0, $max); }
function cent($v): ?int {
  $s = str_replace([' ', '€', ','], ['', '', '.'], trim((string) ($v ?? '')));
  if ($s === '') return null;
  if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $s)) throw new Fehler(400, "Preis „{$v}“ verstehe ich nicht. Bitte z. B. 19,90 eingeben.");
  return (int) round(((float) $s) * 100);
}
function euro(?int $c): string { if ($c === null) return ''; return ($c % 100 ? number_format($c / 100, 2, ',', '') : (string) intdiv($c, 100)) . ' €'; }
function datumAT(?string $d): string { return $d ? implode('.', array_reverse(explode('-', $d))) : ''; }
function istHttps(): bool {
  return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]) === 'https';
}
function ipOf(): string { return $_SERVER['REMOTE_ADDR'] ?? ''; }

// ---------- Angebote ----------
function sichtbare(): array {
  return q("SELECT * FROM angebote WHERE aktiv=1 AND (gueltig_bis IS NULL OR gueltig_bis>=?) ORDER BY sort, id", [heute()])->fetchAll();
}
function angebotOut(array $a): array {
  return ['id' => (int) $a['id'], 'titel' => $a['titel'], 'text' => $a['text'], 'etikett' => $a['etikett'],
    'preis' => $a['preis'] === null ? null : (int) $a['preis'], 'preisAlt' => $a['preis_alt'] === null ? null : (int) $a['preis_alt'],
    'preisAb' => (bool) $a['preis_ab'], 'hervorheben' => (bool) $a['hervorheben'], 'gueltigBis' => $a['gueltig_bis'], 'hinweis' => $a['hinweis'],
    'bild' => $a['bild'] ? '/bilder/' . $a['bild'] : null, 'aktiv' => (bool) $a['aktiv'], 'sort' => (int) $a['sort'], 'updated' => (int) $a['updated'],
    'geaendertVon' => $a['geaendert_von'], 'abgelaufen' => (bool) ($a['gueltig_bis'] && $a['gueltig_bis'] < heute())];
}
const ICON = '<svg viewBox="0 0 80 80" aria-hidden="true"><rect x="22" y="6" width="36" height="68" rx="8" fill="#141414"/><rect x="26" y="12" width="28" height="56" rx="4" fill="#e6007e" opacity=".85"/><circle cx="56" cy="58" r="14" fill="#ffd200"/><path d="M50 58h12M56 52v12" stroke="#141414" stroke-width="3.5" stroke-linecap="round"/></svg>';
function karteHtml(array $a): string {
  $gueltig = $a['gueltig_bis'] ? 'gültig bis ' . datumAT($a['gueltig_bis']) : $a['hinweis'];
  $pr = '';
  if ($a['preis'] !== null) {
    $pr = '<div class="pr">' . ($a['preis_ab'] ? '<span class="ab">ab</span>' : '') . ($a['preis_alt'] !== null ? '<s>' . esc(euro((int) $a['preis_alt'])) . '</s>' : '') . '<b>' . esc(euro((int) $a['preis'])) . '</b></div>';
  }
  return '<article class="offer' . ($a['hervorheben'] ? ' hot' : '') . ($a['bild'] ? ' foto' : '') . '">'
    . ($a['etikett'] !== '' ? '<span class="tag">' . esc($a['etikett']) . '</span>' : '')
    . ($a['bild'] ? '<img class="ofoto" src="/bilder/' . esc($a['bild']) . '" alt="" loading="lazy">' : '<div class="oi">' . ICON . '</div>')
    . '<h3>' . esc($a['titel']) . '</h3>' . ($a['text'] !== '' ? '<p>' . esc($a['text']) . '</p>' : '') . $pr
    . ($gueltig ? '<p class="until">' . esc($gueltig) . '</p>' : '') . '</article>';
}
function indexMitAngeboten(string $html): string {
  $list = sichtbare();
  if (!$list) {
    $html = preg_replace('/<!--ANGEBOTE-START-->[\s\S]*?<!--ANGEBOTE-ENDE-->/', '', $html);
    return preg_replace('/<a[^>]*href="#angebote"[^>]*>Angebote<\/a>\s*/', '', $html);
  }
  $muster = false; foreach ($list as $a) if ($a['geaendert_von'] === 'Muster') $muster = true;
  if (!$muster) $html = preg_replace('/<!--MUSTER-->[\s\S]*?<!--\/MUSTER-->/', '', $html);
  $karten = implode("\n    ", array_map('karteHtml', $list));
  return preg_replace_callback('/<div class="offers[^"]*">[\s\S]*?<\/div><!--OFFERS-ENDE-->/',
    fn() => '<div class="offers n' . count($list) . "\">\n    $karten\n  </div><!--OFFERS-ENDE-->", $html, 1);
}
