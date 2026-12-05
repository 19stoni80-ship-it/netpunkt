# Netpunkt Homepage

- Seite in `site/`, ausgeliefert von `site/_server/server.js` (Node ohne Abhängigkeiten, SQLite + Fotos im Volume `netpunkt-data`, Container `netpunkt`, Docker-Netz `web`, hinter Caddy). Angebote kommen aus der Verwaltung `/verwaltung` und werden serverseitig zwischen `<!--ANGEBOTE-START-->` und `<!--ANGEBOTE-ENDE-->` in `index.html` eingesetzt. Volume `netpunkt-data` nie löschen ohne Rückfrage. Live unter https://netpunkt.tonisteiner.com (Server `/opt/apps/netpunkt`). Manuell: `deploy.ps1`; automatisch nach `setup-autodeploy.ps1` bei jedem Push auf `main`.
- Sprache der Seite und der Doku: Deutsch (Österreich). Farben: Schwarz, Netpunkt-Pink #e6007e, Gelb #ffd200.
- Keine Schlüssel, Passwörter, Server-Adressen oder `.env`-Dateien ins Repository (es ist öffentlich).
- Server-Regeln: nur dieser Server; keine Firewall-/SSH-/Benutzer-Änderungen ohne Rückfrage; vor dem Löschen von Containern, Volumes oder Daten fragen. Die Erben, Der Ankick, Global 1940 und Abo-Sale laufen auf demselben Server – dort nur über deren eigene Repositories ändern.
