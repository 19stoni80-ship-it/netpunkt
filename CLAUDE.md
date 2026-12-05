# Netpunkt Homepage

- Statische Seite in `site/` (nginx-Container `netpunkt`, Docker-Netz `web`, hinter Caddy). Live unter https://netpunkt.tonisteiner.com (Server `/opt/apps/netpunkt`). Manuell: `deploy.ps1`; automatisch nach `setup-autodeploy.ps1` bei jedem Push auf `main`.
- Sprache der Seite und der Doku: Deutsch (Österreich). Farben: Schwarz, Netpunkt-Pink #e6007e, Gelb #ffd200.
- Keine Schlüssel, Passwörter, Server-Adressen oder `.env`-Dateien ins Repository (es ist öffentlich).
- Server-Regeln: nur dieser Server; keine Firewall-/SSH-/Benutzer-Änderungen ohne Rückfrage; vor dem Löschen von Containern, Volumes oder Daten fragen. Die Erben, Der Ankick, Global 1940 und Abo-Sale laufen auf demselben Server – dort nur über deren eigene Repositories ändern.
