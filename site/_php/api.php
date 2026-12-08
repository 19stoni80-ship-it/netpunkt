<?php
// Netpunkt – API für das PHP-Hosting. Aufruf über .htaccess: /api/... -> _php/api.php
// Gleiche Endpunkte und Antworten wie site/_server/server.js.
declare(strict_types=1);
require __DIR__ . '/lib.php';

function send(int $code, $obj, array $headers = []): never {
  http_response_code($code);
  sicherheitsHeader();
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  foreach ($headers as $h) header($h, false);
  echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
function body(int $limit = MAX_BODY): array {
  $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
  if ($len > $limit) throw new Fehler(413, 'Anfrage zu groß');
  $t = file_get_contents('php://input', false, null, 0, $limit + 1);
  if (strlen((string) $t) > $limit) throw new Fehler(413, 'Anfrage zu groß');
  if ($t === '' || $t === false) return [];
  $j = json_decode($t, true);
  if (!is_array($j)) throw new Fehler(400, 'ungültiges JSON');
  return $j;
}
function sessionCookie(string $token, int $maxAge): string {
  return "Set-Cookie: npid=$token; Path=/; HttpOnly; SameSite=Strict; Max-Age=$maxAge" . (istHttps() ? '; Secure' : '');
}
function currentUser(): ?array {
  $t = $_COOKIE['npid'] ?? ''; if (!$t) return null;
  $r = one('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token=? AND s.expires>?', [$t, now()]);
  return $r && !$r['disabled'] ? $r : null;
}
function pub(array $u): array {
  return ['id' => (int) $u['id'], 'username' => $u['username'], 'display' => $u['display'], 'admin' => (bool) $u['is_admin'], 'mustChange' => (bool) $u['must_change']];
}
function token(int $bytes): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

// Sperren gegen Spam und Passwort-Raten (in der Datenbank, weil PHP keinen Speicher zwischen Aufrufen hat)
function zaehle(string $art, string $ip, int $fensterMs): int {
  q('DELETE FROM sperren WHERE t<?', [now() - 3600e3]);
  return (int) q('SELECT COUNT(*) FROM sperren WHERE art=? AND ip=? AND t>?', [$art, $ip, now() - $fensterMs])->fetchColumn();
}
function merke(string $art, string $ip): void { q('INSERT INTO sperren(art,ip,t) VALUES(?,?,?)', [$art, $ip, now()]); }
const SENDEN_FENSTER = 3600000, LOGIN_FENSTER = 600000;

function statusOut(string $k): array { return ['key' => $k, 'label' => STATUS[$k][0] ?? $k, 'offen' => STATUS[$k][1] ?? true]; }
function statusliste(): array { return array_map('statusOut', array_keys(STATUS)); }
function eintraege(int $id, bool $alle): array {
  $rows = q('SELECT id,art,text,von,created FROM anfrage_eintraege WHERE anfrage_id=? ' . ($alle ? '' : "AND art IN ('kunde','antwort','status')") . ' ORDER BY created, id', [$id])->fetchAll();
  return array_map(fn($e) => ['id' => (int) $e['id'], 'art' => $e['art'], 'text' => $e['text'], 'von' => $e['von'], 'created' => (int) $e['created']], $rows);
}
function neuerEintrag(int $id, string $art, string $text, string $von): void {
  q('INSERT INTO anfrage_eintraege(anfrage_id,art,text,von,created) VALUES(?,?,?,?,?)', [$id, $art, $text, $von, now()]);
  q('UPDATE anfragen SET updated=? WHERE id=?', [now(), $id]);
}

function bildSpeichern($dataUrl): string {
  global $IMG_DIR;
  if (!preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=]+)$/', (string) $dataUrl, $m)) throw new Fehler(400, 'Bitte ein Foto im Format JPG, PNG oder WebP wählen.');
  $buf = base64_decode($m[2], true);
  if ($buf === false) throw new Fehler(400, 'Die Datei ist kein gültiges Bild.');
  if (strlen($buf) > MAX_IMAGE_BYTES) throw new Fehler(413, 'Das Foto ist zu groß (höchstens 4 MB).');
  $ok = match ($m[1]) {
    'jpeg' => substr($buf, 0, 2) === "\xFF\xD8",
    'png' => substr($buf, 0, 4) === "\x89PNG",
    'webp' => substr($buf, 8, 4) === 'WEBP',
  };
  if (!$ok) throw new Fehler(400, 'Die Datei ist kein gültiges Bild.');
  $name = bin2hex(random_bytes(12)) . '.' . ($m[1] === 'jpeg' ? 'jpg' : $m[1]);
  file_put_contents("$IMG_DIR/$name", $buf);
  return $name;
}
function bildLoeschen(?string $name): void {
  global $IMG_DIR;
  if ($name && preg_match('/^[a-f0-9]{24}\.(jpg|png|webp)$/', $name)) @unlink("$IMG_DIR/$name");
}
function angebotFelder(array $b): array {
  $titel = str($b['titel'] ?? '', 80);
  if ($titel === '') throw new Fehler(400, 'Bitte einen Titel eingeben.');
  $gueltig = str($b['gueltigBis'] ?? '', 10);
  if ($gueltig !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $gueltig)) throw new Fehler(400, 'Ungültiges Datum.');
  return [str($b['titel'] ?? '', 80), str($b['text'] ?? '', 400), str($b['etikett'] ?? '', 20), cent($b['preis'] ?? null), cent($b['preisAlt'] ?? null),
    empty($b['preisAb']) ? 0 : 1, empty($b['hervorheben']) ? 0 : 1, $gueltig ?: null, str($b['hinweis'] ?? '', 60), ($b['aktiv'] ?? true) === false ? 0 : 1];
}

// ---------- Ablauf ----------
try {
  $m = $_SERVER['REQUEST_METHOD'];
  $p = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
  $p = rtrim($p, '/') ?: '/';

  if ($m !== 'GET') { // CSRF-Schutz: nur von der eigenen Seite, nur JSON
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o && parse_url($o, PHP_URL_HOST) . (parse_url($o, PHP_URL_PORT) ? ':' . parse_url($o, PHP_URL_PORT) : '') !== ($_SERVER['HTTP_HOST'] ?? '')) send(403, ['error' => 'Fremde Herkunft']);
    if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) send(415, ['error' => 'JSON erwartet']);
  }
  if ($p === '/api/angebote' && $m === 'GET') send(200, ['angebote' => array_map('angebotOut', sichtbare())]);

  // Anfrage über das Formular der Homepage (öffentlich)
  if ($p === '/api/anfragen' && $m === 'POST') {
    $ip = ipOf(); $b = body();
    if (!empty($b['website'])) send(200, ['nr' => 0, 'token' => '']); // Falle für Spam-Programme
    if (zaehle('senden', $ip, SENDEN_FENSTER) >= 5) send(429, ['error' => 'Zu viele Anfragen. Bitte später noch einmal versuchen oder anrufen.']);
    $name = str($b['name'] ?? '', 80); $kontakt = str($b['kontakt'] ?? '', 120);
    if ($name === '' || $kontakt === '') send(400, ['error' => 'Bitte gib deinen Namen und eine Telefonnummer oder E-Mail an.']);
    if (empty($b['einwilligung'])) send(400, ['error' => 'Bitte bestätige die Einwilligung.']);
    $token = token(18);
    q('INSERT INTO anfragen(token,name,kontakt,marke,modell,problem,text,created,updated) VALUES(?,?,?,?,?,?,?,?,?)',
      [$token, $name, $kontakt, str($b['marke'] ?? '', 40), str($b['modell'] ?? '', 60), str($b['problem'] ?? '', 40), str($b['text'] ?? '', 2000), now(), now()]);
    $nr = (int) db()->lastInsertId();
    merke('senden', $ip);
    send(200, ['nr' => $nr, 'token' => $token]);
  }
  // Statusseite für Kunden (über den geheimen Link)
  if (preg_match('/^\/api\/anfrage\/([A-Za-z0-9_-]{20,40})$/', $p, $km)) {
    $a = one('SELECT * FROM anfragen WHERE token=?', [$km[1]]);
    if (!$a) send(404, ['error' => 'Diese Anfrage gibt es nicht (mehr).']);
    if ($m === 'POST') {
      $ip = ipOf();
      if (zaehle('senden', $ip, SENDEN_FENSTER) >= 5) send(429, ['error' => 'Zu viele Nachrichten. Bitte später noch einmal versuchen oder anrufen.']);
      $text = str(body()['text'] ?? '', 2000);
      if ($text === '') send(400, ['error' => 'Bitte eine Nachricht eingeben.']);
      if (!(STATUS[$a['status']][1] ?? true)) send(400, ['error' => 'Diese Anfrage ist abgeschlossen. Bitte stell eine neue Anfrage oder ruf uns an.']);
      neuerEintrag((int) $a['id'], 'kunde', $text, $a['name']); merke('senden', $ip);
      q('UPDATE anfragen SET ungelesen=1 WHERE id=?', [$a['id']]);
    }
    $e = array_map(fn($x) => $x['art'] === 'status' ? [...$x, 'von' => ''] : $x, eintraege((int) $a['id'], false));
    send(200, ['nr' => (int) $a['id'], 'name' => $a['name'], 'marke' => $a['marke'], 'modell' => $a['modell'], 'problem' => $a['problem'], 'text' => $a['text'],
      'created' => (int) $a['created'], 'status' => statusOut($a['status']), 'eintraege' => $e]);
  }

  if ($p === '/api/login' && $m === 'POST') {
    $ip = ipOf();
    if (zaehle('login', $ip, LOGIN_FENSTER) >= 10) send(429, ['error' => 'Zu viele Versuche – bitte 10 Minuten warten.']);
    $b = body();
    $u = one('SELECT * FROM users WHERE username=?', [strtolower(str($b['username'] ?? '', 40))]);
    if (!$u || !password_verify((string) ($b['password'] ?? ''), $u['pass'])) { merke('login', $ip); send(401, ['error' => 'Benutzername oder Passwort falsch.']); }
    if ($u['disabled']) send(403, ['error' => 'Dieser Zugang ist gesperrt.']);
    $token = token(32);
    q('INSERT INTO sessions(token,user_id,created,expires) VALUES(?,?,?,?)', [$token, $u['id'], now(), now() + SESSION_DAYS * 86400000]);
    q('UPDATE users SET last_login=? WHERE id=?', [now(), $u['id']]);
    q('DELETE FROM sessions WHERE expires<?', [now()]);
    q("DELETE FROM sperren WHERE art='login' AND ip=?", [$ip]);
    send(200, ['user' => pub($u)], [sessionCookie($token, SESSION_DAYS * 86400)]);
  }
  if ($p === '/api/logout' && $m === 'POST') {
    if (!empty($_COOKIE['npid'])) q('DELETE FROM sessions WHERE token=?', [$_COOKIE['npid']]);
    send(200, ['ok' => true], [sessionCookie('', 0)]);
  }

  $u = currentUser();
  if (!$u) send(401, ['error' => 'Bitte anmelden.']);
  if ($p === '/api/me' && $m === 'GET') send(200, ['user' => pub($u)]);
  if ($p === '/api/passwort' && $m === 'POST') {
    $b = body();
    if (!password_verify((string) ($b['alt'] ?? ''), $u['pass'])) send(400, ['error' => 'Das bisherige Passwort stimmt nicht.']);
    $neu = (string) ($b['neu'] ?? '');
    if (mb_strlen($neu) < 10) send(400, ['error' => 'Das neue Passwort braucht mindestens 10 Zeichen.']);
    q('UPDATE users SET pass=?, must_change=0 WHERE id=?', [password_hash($neu, PASSWORD_DEFAULT), $u['id']]);
    q('DELETE FROM sessions WHERE user_id=? AND token<>?', [$u['id'], $_COOKIE['npid']]);
    if ($u['is_admin']) @unlink($DATA_DIR . '/admin-erstpasswort.txt');
    send(200, ['ok' => true]);
  }
  if ($u['must_change']) send(403, ['error' => 'Bitte zuerst ein eigenes Passwort festlegen.']);

  // Angebote verwalten (alle angemeldeten Mitarbeiter)
  if ($p === '/api/verwaltung/angebote' && $m === 'GET')
    send(200, ['angebote' => array_map('angebotOut', q('SELECT * FROM angebote ORDER BY sort, id')->fetchAll()), 'heute' => heute()]);
  if ($p === '/api/verwaltung/angebote' && $m === 'POST') {
    $b = body(MAX_IMAGE_BODY);
    $f = angebotFelder($b);
    $bild = !empty($b['bildNeu']) ? bildSpeichern($b['bildNeu']) : null;
    $min = q('SELECT MIN(sort) FROM angebote')->fetchColumn();
    $sort = ($min === null ? 1 : (int) $min) - 1; // neue Angebote zuerst
    q('INSERT INTO angebote(titel,text,etikett,preis,preis_alt,preis_ab,hervorheben,gueltig_bis,hinweis,aktiv,bild,sort,created,updated,geaendert_von) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [...$f, $bild, $sort, now(), now(), $u['display']]);
    send(200, ['angebot' => angebotOut(one('SELECT * FROM angebote WHERE id=?', [(int) db()->lastInsertId()]))]);
  }
  if ($p === '/api/verwaltung/reihenfolge' && $m === 'POST') {
    $ids = body()['ids'] ?? [];
    if (is_array($ids)) { $i = 0; foreach ($ids as $id) if (is_int($id) || ctype_digit((string) $id)) q('UPDATE angebote SET sort=? WHERE id=?', [++$i, (int) $id]); }
    send(200, ['ok' => true]);
  }
  if (preg_match('/^\/api\/verwaltung\/angebote\/(\d+)$/', $p, $am)) {
    $a = one('SELECT * FROM angebote WHERE id=?', [(int) $am[1]]);
    if (!$a) send(404, ['error' => 'Angebot nicht gefunden.']);
    if ($m === 'DELETE') { q('DELETE FROM angebote WHERE id=?', [$a['id']]); bildLoeschen($a['bild']); send(200, ['ok' => true]); }
    if ($m === 'PUT') {
      $b = body(MAX_IMAGE_BODY);
      $f = angebotFelder($b);
      $bild = $a['bild'];
      if (!empty($b['bildNeu'])) { $bild = bildSpeichern($b['bildNeu']); bildLoeschen($a['bild']); }
      elseif (!empty($b['bildEntfernen'])) { $bild = null; bildLoeschen($a['bild']); }
      q('UPDATE angebote SET titel=?,text=?,etikett=?,preis=?,preis_alt=?,preis_ab=?,hervorheben=?,gueltig_bis=?,hinweis=?,aktiv=?,bild=?,updated=?,geaendert_von=? WHERE id=?',
        [...$f, $bild, now(), $u['display'], $a['id']]);
      send(200, ['angebot' => angebotOut(one('SELECT * FROM angebote WHERE id=?', [$a['id']]))]);
    }
  }

  // Anfragen bearbeiten (alle angemeldeten Mitarbeiter)
  if ($p === '/api/verwaltung/anfragen' && $m === 'GET') {
    $list = q("SELECT a.id,a.name,a.kontakt,a.marke,a.modell,a.problem,a.status,a.ungelesen,a.created,a.updated,
      (SELECT COUNT(*) FROM anfrage_eintraege e WHERE e.anfrage_id=a.id AND e.art IN ('kunde','antwort')) nachrichten FROM anfragen a ORDER BY a.ungelesen DESC, a.updated DESC")->fetchAll();
    send(200, ['anfragen' => array_map(fn($a) => [...$a, 'id' => (int) $a['id'], 'created' => (int) $a['created'], 'updated' => (int) $a['updated'],
      'nachrichten' => (int) $a['nachrichten'], 'ungelesen' => (bool) $a['ungelesen'], 'status' => statusOut($a['status'])], $list), 'statusliste' => statusliste()]);
  }
  if (preg_match('/^\/api\/verwaltung\/anfragen\/(\d+)(\/eintrag)?$/', $p, $tm)) {
    $a = one('SELECT * FROM anfragen WHERE id=?', [(int) $tm[1]]);
    if (!$a) send(404, ['error' => 'Anfrage nicht gefunden.']);
    $id = (int) $a['id']; $eintrag = !empty($tm[2]);
    if ($m === 'GET' && !$eintrag) {
      q('UPDATE anfragen SET ungelesen=0 WHERE id=?', [$id]);
      send(200, ['anfrage' => [...$a, 'id' => $id, 'created' => (int) $a['created'], 'updated' => (int) $a['updated'], 'ungelesen' => false,
        'status' => statusOut($a['status']), 'eintraege' => eintraege($id, true)], 'statusliste' => statusliste()]);
    }
    if ($m === 'POST' && $eintrag) {
      $b = body(); $text = str($b['text'] ?? '', 4000); $art = ($b['art'] ?? '') === 'notiz' ? 'notiz' : 'antwort';
      $st = !empty($b['status']) && is_string($b['status']) && isset(STATUS[$b['status']]) && $b['status'] !== $a['status'] ? $b['status'] : null;
      if ($text === '' && !$st) send(400, ['error' => 'Bitte eine Nachricht schreiben oder einen neuen Status wählen.']);
      if ($text !== '') neuerEintrag($id, $art, $text, $u['display']);
      if ($st) { q('UPDATE anfragen SET status=? WHERE id=?', [$st, $id]); neuerEintrag($id, 'status', STATUS[$st][0], $u['display']); }
      send(200, ['ok' => true]);
    }
    if ($m === 'DELETE' && !$eintrag) {
      if (!$u['is_admin']) send(403, ['error' => 'Nur der Admin kann Anfragen löschen.']);
      q('DELETE FROM anfragen WHERE id=?', [$id]);
      send(200, ['ok' => true]);
    }
  }

  // Mitarbeiter-Zugänge (nur Admin)
  if (str_starts_with($p, '/api/verwaltung/benutzer')) {
    if (!$u['is_admin']) send(403, ['error' => 'Nur für den Admin.']);
    if ($p === '/api/verwaltung/benutzer' && $m === 'GET') {
      $rows = q('SELECT id,username,display,is_admin,disabled,must_change,last_login FROM users ORDER BY is_admin DESC, display')->fetchAll();
      send(200, ['benutzer' => array_map(fn($x) => ['id' => (int) $x['id'], 'username' => $x['username'], 'display' => $x['display'], 'admin' => (int) $x['is_admin'],
        'disabled' => (int) $x['disabled'], 'mustChange' => (int) $x['must_change'], 'lastLogin' => $x['last_login'] === null ? null : (int) $x['last_login']], $rows)]);
    }
    if ($p === '/api/verwaltung/benutzer' && $m === 'POST') {
      $b = body();
      $username = strtolower(str($b['username'] ?? '', 30)); $display = str($b['display'] ?? '', 60) ?: $username;
      if (!preg_match('/^[a-z0-9._-]{3,30}$/', $username)) send(400, ['error' => 'Benutzername: 3 bis 30 Zeichen, nur Kleinbuchstaben, Ziffern, Punkt, Minus.']);
      if (one('SELECT 1 FROM users WHERE username=?', [$username])) send(400, ['error' => 'Diesen Benutzernamen gibt es schon.']);
      $pw = genPassword();
      q('INSERT INTO users(username,display,pass,is_admin,must_change,created) VALUES(?,?,?,0,1,?)', [$username, $display, password_hash($pw, PASSWORD_DEFAULT), now()]);
      send(200, ['username' => $username, 'passwort' => $pw]);
    }
    if ($m === 'POST' && preg_match('/^\/api\/verwaltung\/benutzer\/(\d+)\/(passwort|sperren|entsperren)$/', $p, $bm)) {
      $x = one('SELECT * FROM users WHERE id=?', [(int) $bm[1]]);
      if (!$x) send(404, ['error' => 'Unbekannt']);
      if ((int) $x['id'] === (int) $u['id']) send(400, ['error' => 'Den eigenen Zugang bitte über „Passwort ändern“ verwalten.']);
      if ($bm[2] === 'passwort') {
        $pw = genPassword();
        q('UPDATE users SET pass=?, must_change=1 WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $x['id']]);
        q('DELETE FROM sessions WHERE user_id=?', [$x['id']]);
        send(200, ['username' => $x['username'], 'passwort' => $pw]);
      }
      q('UPDATE users SET disabled=? WHERE id=?', [$bm[2] === 'sperren' ? 1 : 0, $x['id']]);
      if ($bm[2] === 'sperren') q('DELETE FROM sessions WHERE user_id=?', [$x['id']]);
      send(200, ['ok' => true]);
    }
  }
  send(404, ['error' => 'Unbekannt']);
} catch (Fehler $e) {
  send(in_array($e->status, [400, 413], true) ? $e->status : 500, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
  error_log('Netpunkt: ' . $e);
  send(500, ['error' => 'Serverfehler']);
}
