# Netpunkt Handyshop – Homepage + Angebots-Verwaltung (Node ohne Abhängigkeiten, SQLite im Volume)
FROM node:24-alpine
WORKDIR /app
COPY site/ /app/site/
# Dateien von Windows (ZIP/scp) haben oft keine Leserechte für andere Benutzer – hier fest setzen.
RUN chmod -R a+rX /app/site
ENV NODE_ENV=production \
    PORT=80 \
    DATA_DIR=/data \
    SITE_DIR=/app/site \
    TZ=Europe/Vienna
EXPOSE 80
CMD ["node", "--disable-warning=ExperimentalWarning", "/app/site/_server/server.js"]
