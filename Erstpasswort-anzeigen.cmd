@echo off
rem Zeigt das Erst-Passwort des Admins fuer die Verwaltung an (nur bis zum ersten Login vorhanden)
ssh tonisteiner "docker exec netpunkt cat /data/admin-erstpasswort.txt 2>/dev/null || echo Kein Erst-Passwort mehr vorhanden."
echo.
pause
