# Netpunkt Homepage

Homepage für Netpunkt Handyshop, Oswald-Redlich-Straße 36, 1210 Wien: Reparatur, Passfoto, Zubehör, An- und Verkauf und Entsperren sowie Kopie, Druck und Scan.

Seite (`site/`) mit kleiner Angebots-Verwaltung: Node-Server ohne Abhängigkeiten (`site/_server/server.js`), SQLite und Fotos im Volume `netpunkt-data`, Container `netpunkt` im Docker-Netz `web` hinter Caddy, auf demselben Server wie die Tonisteiner Spiele.

Adresse: **https://netpunkt.tonisteiner.com** (Domain in `deploy.ps1`, `setup-autodeploy.ps1` und `deploy/caddy-add.sh` änderbar).

## Dateien

| Datei | Zweck |
|---|---|
| `site/index.html`, `site/img/` | Die Seite mit Bildern |
| `site/_server/server.js` | Liefert die Seite aus, setzt die Angebote in `index.html` ein, API für die Verwaltung |
| `site/verwaltung.html` | Verwaltung unter `/verwaltung`: Angebote, Fotos, Mitarbeiter-Zugänge |
| `Dockerfile`, `compose.yml` | Node-Container `netpunkt` im Netz `web`, Volume `netpunkt-data` |
| `Erstpasswort-anzeigen.cmd` | Zeigt das Erst-Passwort des Admins (bis zum ersten Login) |
| `Seite-hochladen.cmd` / `deploy.ps1` | Manueller Deploy vom eigenen Rechner (Doppelklick) |
| `Autodeploy-einrichten.cmd` / `setup-autodeploy.ps1` | Einmalige Einrichtung des automatischen Deploys (Windows) |
| `deploy/server-deploy.sh` | Empfangsskript am Server (`/opt/apps/netpunkt/`) |
| `deploy/caddy-add.sh` | Trägt die Domain einmalig in `/opt/caddy/conf/Caddyfile` ein |
| `.github/workflows/deploy.yml` | Automatischer Deploy bei jedem Push auf `main` (erst nach der Einrichtung aktiv) |

## Erstes Hochladen

1. DNS: `netpunkt.tonisteiner.com` auf den Server zeigen lassen (wie `erben.tonisteiner.com` und `spiele.tonisteiner.com`).
2. Repository auf den Rechner holen und `Seite-hochladen.cmd` doppelklicken.
   Voraussetzung: der SSH-Zugang `tonisteiner` aus Die Erben funktioniert.

## Angebote verwalten

`https://netpunkt.tonisteiner.com/verwaltung` – Admin `thomas`. Das Erst-Passwort zeigt `Erstpasswort-anzeigen.cmd` (bzw. `deploy.ps1`) nach dem ersten Start an; beim ersten Login wird ein eigenes Passwort festgelegt.

- Angebote anlegen, bearbeiten, ausblenden, sortieren, löschen; Foto vom Handy wird im Browser auf 1200 px verkleinert.
- Abgelaufene Angebote (Gültig-bis-Datum, Zeitzone Wien) verschwinden automatisch von der Homepage.
- Gibt es kein sichtbares Angebot, verschwindet der Bereich samt Menüpunkt.
- Der Admin legt unter „Mitarbeiter“ weitere Zugänge an, setzt Passwörter zurück oder sperrt Zugänge.
- Das Volume `netpunkt-data` enthält alle Angebote, Zugänge und Fotos – nie löschen.

## Anfragen (Ticketsystem)

Das Reparatur-Formular der Homepage legt eine Anfrage an (Nr. ab 1001). Der Kunde bekommt einen persönlichen Link `/anfrage?t=…`, unter dem er Status und Antworten sieht und weitere Nachrichten schicken kann.

- Verwaltung, Tab „Anfragen“: Liste mit Filter nach Status und Suche, neue und unbeantwortete Nachrichten oben und markiert.
- Antwort „An Kunden“ (sieht der Kunde über seinen Link) oder „Interne Notiz“ (nur Team).
- Status: Neu, In Bearbeitung, Wartet auf Kunden, Wartet auf Ersatzteil, Fertig zur Abholung, Erledigt, Abgelehnt (in `STATUS` in `server.js` änderbar).
- Kein automatischer E-Mail-Versand: „E-Mail schreiben“ öffnet das eigene Mailprogramm mit vorbereitetem Text und Link.
- Spam-Schutz: verstecktes Feld und höchstens 5 Anfragen pro Stunde und IP.
- Löschen nur durch den Admin.

## Automatischer Deploy (optional)

1. `Autodeploy-einrichten.cmd` doppelklicken. Es erstellt einen eigenen Schlüssel `netpunkt-deploy`, der am Server nur `/opt/apps/netpunkt/server-deploy.sh` ausführen darf.
2. Die drei Werte, die das Skript in die Zwischenablage legt, unter
   **Settings → Secrets and variables → Actions → New repository secret** speichern:
   `NETPUNKT_DEPLOY_KEY`, `NETPUNKT_KNOWN_HOSTS`, `NETPUNKT_DEPLOY_HOST`.

Bis die Secrets gesetzt sind, läuft der Workflow durch, ohne etwas zu tun.
Nicht den Schlüssel von Die Erben oder Abo-Sale verwenden.

## Umzug zu easyname (PHP)

Für Webhosting ohne Node gibt es denselben Server-Teil in PHP (`site/_php/`), mit gleicher API, gleichen Seiten und gleicher Verwaltung.

| Datei | Zweck |
|---|---|
| `site/.htaccess` | Weiterleitungen für Apache: `/` → Startseite mit Angeboten, `/api/…`, `/bilder/…`, kurze Adressen, https, Schutz der internen Dateien |
| `site/_php/lib.php` | Datenbank (SQLite), Angebote, Hilfen |
| `site/_php/api.php` | Alle Schnittstellen (Angebote, Anfragen, Login, Mitarbeiter) |
| `site/_php/start.php`, `bild.php` | Startseite mit Angeboten, Angebotsfotos |
| `site/_php/router-lokal.php` | Nur zum Testen: `NETPUNKT_DATA=/tmp/np php -S 127.0.0.1:8098 -t site site/_php/router-lokal.php` |
| `.github/workflows/easyname.yml` | Upload per SFTP bei jedem Push auf `main` |

Voraussetzungen bei easyname: Paket mit SSH/SFTP-Zugang, PHP 8.2 oder neuer (mit `pdo_sqlite`, bei easyname Standard).

Einrichtung:

1. Im easyname-Kundenbereich die Domain anlegen und auf einen Ordner zeigen lassen, z. B. `netpunkt` (bei easyname: Ordner direkt im Webspace). Ein SSL-Zertifikat (Let's Encrypt) für die Domain aktivieren.
2. Im GitHub-Repository unter **Settings → Secrets and variables → Actions** diese Secrets anlegen (nie in Chat oder Repository schreiben):
   - `EASYNAME_HOST`: SFTP-Server aus dem easyname-Kundenbereich
   - `EASYNAME_USER`, `EASYNAME_PASSWORD`: SFTP-Benutzer und Passwort (am besten ein eigener SFTP-Zugang nur für den Upload)
   - `EASYNAME_PATH`: der Ordner der Domain, so wie ihn SFTP nach dem Login sieht, z. B. `netpunkt`
   - optional `EASYNAME_KNOWN_HOSTS`: Ausgabe von `ssh-keyscan <EASYNAME_HOST>`, damit der Server-Schlüssel fest geprüft wird
   - optional unter **Variables**: `EASYNAME_URL`, z. B. `https://www.netpunkt.at`, für eine Prüfung nach dem Upload
3. Unter **Actions → Upload zu easyname → Run workflow** einmal starten (danach automatisch bei jedem Push).
4. Die Seite einmal aufrufen. Dabei entsteht **neben** dem Domain-Ordner der Datenordner `netpunkt-daten` (Datenbank, Fotos, gesperrt per `.htaccess`). Darin steht `admin-erstpasswort.txt` mit dem Erst-Passwort für `thomas` (per FileZilla oder Dateimanager öffnen). Nach dem ersten Login wird die Datei automatisch gelöscht.

Der Upload löscht am Server nichts und lässt den Datenordner in Ruhe. Soll der Datenordner woanders liegen: am Server eine Datei `_php/config.php` mit `<?php $DATA_DIR = '/pfad/zum/ordner';` anlegen (wird vom Upload nicht überschrieben).

Unterschied zum Node-Server: Passwörter werden mit `password_hash` gespeichert. Beim Übernehmen der alten Datenbank müssen alle Zugänge daher ein neues Passwort bekommen.

## Geheimnisse

Keine Schlüssel, Passwörter oder Server-Adressen ins Repository – es ist öffentlich.

## Noch offen

- Reparatur-Anfrageformular an einen Versanddienst anbinden (verschickt im Test nichts)
- Impressum und Datenschutzerklärung (in Österreich Pflicht vor dem echten Start)
- `<meta name="robots" content="noindex">` in `site/index.html` entfernen, sobald die Seite offiziell ist

## Sperren des Deploy-Zugangs

Am Server in `~/.ssh/authorized_keys` die Zeile mit `netpunkt-deploy` löschen.
