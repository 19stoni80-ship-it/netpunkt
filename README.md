# Netpunkt Homepage

Homepage für Netpunkt Handyshop, Oswald-Redlich-Straße 36, 1210 Wien: Reparatur, Passfoto, Zubehör, An- und Verkauf, Entsperren sowie Paketshop für GLS und DPD.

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

## Geheimnisse

Keine Schlüssel, Passwörter oder Server-Adressen ins Repository – es ist öffentlich.

## Noch offen

- Reparatur-Anfrageformular an einen Versanddienst anbinden (verschickt im Test nichts)
- Impressum und Datenschutzerklärung (in Österreich Pflicht vor dem echten Start)
- `<meta name="robots" content="noindex">` in `site/index.html` entfernen, sobald die Seite offiziell ist

## Sperren des Deploy-Zugangs

Am Server in `~/.ssh/authorized_keys` die Zeile mit `netpunkt-deploy` löschen.
