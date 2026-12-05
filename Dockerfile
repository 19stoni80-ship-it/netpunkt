# Netpunkt Handyshop – statische Homepage
FROM nginx:1.27-alpine
COPY site/ /usr/share/nginx/html/
# Dateien, die von Windows (ZIP/scp) kommen, haben oft keine Leserechte für andere Benutzer.
# nginx läuft als Benutzer "nginx" und liefert sonst 403 – deshalb Rechte hier fest setzen.
RUN chmod -R a+rX /usr/share/nginx/html
EXPOSE 80
