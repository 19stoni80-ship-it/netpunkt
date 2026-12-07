// Netpunkt Handyshop – Homepage mit Angebots-Verwaltung
// Liefert die statische Seite aus site/ aus und setzt die aktuellen Angebote serverseitig in index.html ein.
// Verwaltung unter /verwaltung: Anmeldung, Angebote anlegen/bearbeiten/sortieren, Fotos hochladen,
// Mitarbeiter-Zugänge (nur Admin).
// Keine externen Abhängigkeiten: node:http, node:crypto, node:sqlite (Node >= 22.5).
'use strict';
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const zlib = require('node:zlib');
const { DatabaseSync } = require('node:sqlite');

const PORT = +(process.env.PORT || 80);
const DATA_DIR = process.env.DATA_DIR || '/data';
const SITE_DIR = process.env.SITE_DIR || path.join(__dirname, '..');
const ADMIN_USER = (process.env.ADMIN_USER || 'thomas').toLowerCase();
const ADMIN_NAME = process.env.ADMIN_NAME || 'Thomas';
const TZ = 'Europe/Vienna';
const SESSION_DAYS = 30;
const MAX_BODY = 64 * 1024;
const MAX_IMAGE_BYTES = 4 * 1024 * 1024, MAX_IMAGE_BODY = 7 * 1024 * 1024;
const IMG_DIR = path.join(DATA_DIR, 'bilder');

fs.mkdirSync(IMG_DIR, { recursive: true });
const db = new DatabaseSync(path.join(DATA_DIR, 'netpunkt.db'));
db.exec(`
PRAGMA journal_mode=WAL;
PRAGMA foreign_keys=ON;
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
`);
// Anfrage-Nummern beginnen bei 1001
if (!db.prepare('SELECT 1 FROM anfragen LIMIT 1').get()) { try { db.exec("INSERT INTO sqlite_sequence(name,seq) SELECT 'anfragen',1000 WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name='anfragen')"); } catch {} }
// Statustypen der Anfragen: Schlüssel -> [Bezeichnung, offen?]
const STATUS = { neu: ['Neu', 1], in_bearbeitung: ['In Bearbeitung', 1], wartet_kunde: ['Wartet auf Kunden', 1], wartet_teil: ['Wartet auf Ersatzteil', 1],
  abholbereit: ['Fertig zur Abholung', 1], erledigt: ['Erledigt', 0], abgelehnt: ['Abgelehnt', 0] };

const now = () => Date.now();
const heute = () => new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const genPassword = () => {
  const a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  return Array.from(crypto.randomBytes(12), x => a[x % a.length]).join('');
};
function hashPw(pw) {
  const salt = crypto.randomBytes(16);
  const h = crypto.scryptSync(pw, salt, 32, { N: 16384, r: 8, p: 1 });
  return `scrypt$${salt.toString('base64')}$${h.toString('base64')}`;
}
function checkPw(pw, stored) {
  try {
    const [, s, h] = stored.split('$');
    const hh = crypto.scryptSync(pw, Buffer.from(s, 'base64'), 32, { N: 16384, r: 8, p: 1 });
    return crypto.timingSafeEqual(hh, Buffer.from(h, 'base64'));
  } catch { return false; }
}

// ---------- Admin und Musterangebote beim allerersten Start ----------
(function ersterStart() {
  if (db.prepare('SELECT COUNT(*) c FROM users WHERE is_admin=1').get().c === 0) {
    const pw = process.env.ADMIN_PASSWORD || genPassword();
    db.prepare('INSERT INTO users(username,display,pass,is_admin,must_change,created) VALUES(?,?,?,1,1,?)')
      .run(ADMIN_USER, ADMIN_NAME, hashPw(pw), now());
    if (!process.env.ADMIN_PASSWORD) {
      const f = path.join(DATA_DIR, 'admin-erstpasswort.txt');
      fs.writeFileSync(f, `Benutzer: ${ADMIN_USER}\nErst-Passwort: ${pw}\n(Wird beim ersten Login geändert. Diese Datei wird danach automatisch gelöscht.)\n`, { mode: 0o600 });
      console.log(`Admin "${ADMIN_USER}" angelegt. Erst-Passwort steht in ${f}`);
    }
  }
  if (db.prepare('SELECT COUNT(*) c FROM angebote').get().c === 0) {
    const ins = db.prepare(`INSERT INTO angebote(titel,text,etikett,preis,preis_alt,preis_ab,hervorheben,gueltig_bis,hinweis,sort,created,updated,geaendert_von)
      VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'Muster')`);
    const t = now();
    ins.run('Schutz-Set: Hülle und Panzerglas', 'Passende Hülle und Panzerglas für dein Smartphone, Panzerglas direkt im Geschäft aufgeklebt.', '−30 %', 1990, 2990, 0, 0, '2026-12-31', '', 1, t, t);
    ins.run('Akkutausch für iPhone', 'Neuer Akku für iPhone 11 bis iPhone 14, meist in rund einer Stunde erledigt.', 'Aktion', 5900, null, 1, 1, '2026-12-31', '', 2, t, t);
    ins.run('Geprüftes Smartphone', 'Samsung Galaxy A54, 128 GB, sehr guter Zustand, mit 12 Monaten Gewährleistung.', 'Gebraucht', 19900, 24900, 0, 0, null, 'solange der Vorrat reicht', 3, t, t);
  }
})();

// ---------- Hilfen ----------
const SEC = { 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'same-origin', 'X-Frame-Options': 'SAMEORIGIN' };
function send(res, code, obj, headers = {}) {
  res.writeHead(code, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', ...SEC, ...headers });
  res.end(obj === undefined ? '' : JSON.stringify(obj));
}
const fehler = (code, msg) => Object.assign(new Error(msg), { code });
function readBody(req, limit = MAX_BODY) {
  return new Promise((ok, fail) => {
    let size = 0; const parts = [];
    req.on('data', c => { size += c.length; if (size > limit) { fail(fehler(413, 'Anfrage zu groß')); req.destroy(); } else parts.push(c); });
    req.on('end', () => { try { const t = Buffer.concat(parts).toString('utf8'); ok(t ? JSON.parse(t) : {}); } catch { fail(fehler(400, 'ungültiges JSON')); } });
    req.on('error', fail);
  });
}
function cookies(req) {
  const o = {}; (req.headers.cookie || '').split(';').forEach(p => { const i = p.indexOf('='); if (i > 0) o[p.slice(0, i).trim()] = decodeURIComponent(p.slice(i + 1).trim()); });
  return o;
}
const isHttps = req => (req.headers['x-forwarded-proto'] || '').split(',')[0].trim() === 'https';
const sessionCookie = (req, token, maxAge) => `npid=${token}; Path=/; HttpOnly; SameSite=Strict; Max-Age=${maxAge}${isHttps(req) ? '; Secure' : ''}`;
function currentUser(req) {
  const t = cookies(req).npid; if (!t) return null;
  const r = db.prepare('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token=? AND s.expires>?').get(t, now());
  return r && !r.disabled ? r : null;
}
const pub = u => ({ id: u.id, username: u.username, display: u.display, admin: !!u.is_admin, mustChange: !!u.must_change });
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const str = (v, max) => String(v ?? '').trim().slice(0, max);
// Preis "19,90" / "19.90" / "19" -> Cent; leer -> null
function cent(v) {
  const s = String(v ?? '').trim().replace(/\s|€/g, '').replace(',', '.');
  if (!s) return null;
  if (!/^\d{1,6}(\.\d{1,2})?$/.test(s)) throw fehler(400, `Preis „${v}“ verstehe ich nicht. Bitte z. B. 19,90 eingeben.`);
  return Math.round(parseFloat(s) * 100);
}
const euro = c => c == null ? '' : (c % 100 ? (c / 100).toFixed(2).replace('.', ',') : String(c / 100)) + ' €';
const datumAT = d => d ? d.split('-').reverse().join('.') : '';

// ---------- Angebote ----------
const angebotOut = a => ({ id: a.id, titel: a.titel, text: a.text, etikett: a.etikett, preis: a.preis, preisAlt: a.preis_alt, preisAb: !!a.preis_ab,
  hervorheben: !!a.hervorheben, gueltigBis: a.gueltig_bis, hinweis: a.hinweis, bild: a.bild ? `/bilder/${a.bild}` : null, aktiv: !!a.aktiv,
  sort: a.sort, updated: a.updated, geaendertVon: a.geaendert_von, abgelaufen: !!(a.gueltig_bis && a.gueltig_bis < heute()) });
const sichtbare = () => db.prepare("SELECT * FROM angebote WHERE aktiv=1 AND (gueltig_bis IS NULL OR gueltig_bis>=?) ORDER BY sort, id").all(heute());

const ICON = `<svg viewBox="0 0 80 80" aria-hidden="true"><rect x="22" y="6" width="36" height="68" rx="8" fill="#141414"/><rect x="26" y="12" width="28" height="56" rx="4" fill="#e6007e" opacity=".85"/><circle cx="56" cy="58" r="14" fill="#ffd200"/><path d="M50 58h12M56 52v12" stroke="#141414" stroke-width="3.5" stroke-linecap="round"/></svg>`;
function karteHtml(a) {
  const gueltig = a.gueltig_bis ? `gültig bis ${datumAT(a.gueltig_bis)}` : a.hinweis;
  const pr = a.preis == null ? '' : `<div class="pr">${a.preis_ab ? '<span class="ab">ab</span>' : ''}${a.preis_alt != null ? `<s>${esc(euro(a.preis_alt))}</s>` : ''}<b>${esc(euro(a.preis))}</b></div>`;
  return `<article class="offer${a.hervorheben ? ' hot' : ''}${a.bild ? ' foto' : ''}">
      ${a.etikett ? `<span class="tag">${esc(a.etikett)}</span>` : ''}
      ${a.bild ? `<img class="ofoto" src="/bilder/${esc(a.bild)}" alt="" loading="lazy">` : `<div class="oi">${ICON}</div>`}
      <h3>${esc(a.titel)}</h3>
      ${a.text ? `<p>${esc(a.text)}</p>` : ''}
      ${pr}
      ${gueltig ? `<p class="until">${esc(gueltig)}</p>` : ''}
    </article>`;
}
// Ersetzt in index.html den Bereich zwischen <!--ANGEBOTE-START--> und <!--ANGEBOTE-ENDE-->.
// Keine Angebote -> der ganze Bereich (samt Menüpunkt) verschwindet.
function indexMitAngeboten(html) {
  const list = sichtbare();
  if (!list.length) return html.replace(/<!--ANGEBOTE-START-->[\s\S]*?<!--ANGEBOTE-ENDE-->/, '').replace(/<a[^>]*href="#angebote"[^>]*>Angebote<\/a>\s*/g, '');
  if (!list.some(a => a.geaendert_von === 'Muster')) html = html.replace(/<!--MUSTER-->[\s\S]*?<!--\/MUSTER-->/, '');
  return html.replace(/<div class="offers[^"]*">[\s\S]*?<\/div><!--OFFERS-ENDE-->/, () => `<div class="offers n${list.length}">\n    ${list.map(karteHtml).join('\n    ')}\n  </div><!--OFFERS-ENDE-->`);
}

function bildSpeichern(dataUrl) {
  const m = /^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$/.exec(String(dataUrl || ''));
  if (!m) throw fehler(400, 'Bitte ein Foto im Format JPG, PNG oder WebP wählen.');
  const buf = Buffer.from(m[2], 'base64');
  if (buf.length > MAX_IMAGE_BYTES) throw fehler(413, 'Das Foto ist zu groß (höchstens 4 MB).');
  const magic = { jpeg: b => b[0] === 0xff && b[1] === 0xd8, png: b => b.slice(0, 4).toString('hex') === '89504e47', webp: b => b.slice(8, 12).toString() === 'WEBP' };
  if (!magic[m[1]](buf)) throw fehler(400, 'Die Datei ist kein gültiges Bild.');
  const name = crypto.randomBytes(12).toString('hex') + '.' + (m[1] === 'jpeg' ? 'jpg' : m[1]);
  fs.writeFileSync(path.join(IMG_DIR, name), buf);
  return name;
}
const bildLoeschen = name => { if (name && /^[a-f0-9]{24}\.(jpg|png|webp)$/.test(name)) fs.rm(path.join(IMG_DIR, name), { force: true }, () => {}); };

function angebotFelder(b) {
  const titel = str(b.titel, 80);
  if (!titel) throw fehler(400, 'Bitte einen Titel eingeben.');
  const gueltig = str(b.gueltigBis, 10);
  if (gueltig && !/^\d{4}-\d{2}-\d{2}$/.test(gueltig)) throw fehler(400, 'Ungültiges Datum.');
  return { titel, text: str(b.text, 400), etikett: str(b.etikett, 20), preis: cent(b.preis), preis_alt: cent(b.preisAlt),
    preis_ab: b.preisAb ? 1 : 0, hervorheben: b.hervorheben ? 1 : 0, gueltig_bis: gueltig || null, hinweis: str(b.hinweis, 60), aktiv: b.aktiv === false ? 0 : 1 };
}

// ---------- Anfragen (Tickets) ----------
const ipOf = req => (req.headers['x-forwarded-for'] || req.socket.remoteAddress || '').split(',')[0].trim();
const sends = new Map(); // höchstens 5 Anfragen bzw. Nachrichten pro Stunde und IP
const zuViele = ip => { const t = now(), l = (sends.get(ip) || []).filter(x => t - x < 3600e3); sends.set(ip, l); return l.length >= 5; };
const merke = ip => sends.get(ip).push(now());
const statusOut = k => ({ key: k, label: (STATUS[k] || [k])[0], offen: !!(STATUS[k] || [0, 1])[1] });
const eintraege = (id, alle) => db.prepare(`SELECT id,art,text,von,created FROM anfrage_eintraege WHERE anfrage_id=? ${alle ? '' : "AND art IN ('kunde','antwort','status')"} ORDER BY created, id`).all(id);
function neuerEintrag(id, art, text, von) {
  db.prepare('INSERT INTO anfrage_eintraege(anfrage_id,art,text,von,created) VALUES(?,?,?,?,?)').run(id, art, text, von, now());
  db.prepare('UPDATE anfragen SET updated=? WHERE id=?').run(now(), id);
}

// einfacher Schutz gegen Passwort-Raten
const fails = new Map();
const tooMany = ip => { const f = fails.get(ip); return f && f.n >= 10 && now() - f.t < 10 * 60e3; };
const noteFail = ip => { const f = fails.get(ip); if (!f || now() - f.t > 10 * 60e3) fails.set(ip, { n: 1, t: now() }); else f.n++; };

// ---------- API ----------
async function api(req, res, url) {
  const m = req.method, p = url.pathname;
  if (m !== 'GET') { // CSRF-Schutz: nur von der eigenen Seite, nur JSON
    const o = req.headers.origin;
    if (o && new URL(o).host !== req.headers.host) return send(res, 403, { error: 'Fremde Herkunft' });
    if (!(req.headers['content-type'] || '').includes('application/json')) return send(res, 415, { error: 'JSON erwartet' });
  }
  if (p === '/api/angebote' && m === 'GET') return send(res, 200, { angebote: sichtbare().map(angebotOut) });

  // Anfrage über das Formular der Homepage (öffentlich)
  if (p === '/api/anfragen' && m === 'POST') {
    const ip = ipOf(req);
    const b = await readBody(req);
    if (b.website) return send(res, 200, { nr: 0, token: '' }); // Falle für Spam-Programme (verstecktes Feld)
    if (zuViele(ip)) return send(res, 429, { error: 'Zu viele Anfragen. Bitte später noch einmal versuchen oder anrufen.' });
    const name = str(b.name, 80), kontakt = str(b.kontakt, 120);
    if (!name || !kontakt) return send(res, 400, { error: 'Bitte gib deinen Namen und eine Telefonnummer oder E-Mail an.' });
    if (!b.einwilligung) return send(res, 400, { error: 'Bitte bestätige die Einwilligung.' });
    const token = crypto.randomBytes(18).toString('base64url');
    const r = db.prepare('INSERT INTO anfragen(token,name,kontakt,marke,modell,problem,text,created,updated) VALUES(?,?,?,?,?,?,?,?,?)')
      .run(token, name, kontakt, str(b.marke, 40), str(b.modell, 60), str(b.problem, 40), str(b.text, 2000), now(), now());
    merke(ip);
    return send(res, 200, { nr: Number(r.lastInsertRowid), token });
  }
  // Statusseite für Kunden (über den geheimen Link)
  const km = p.match(/^\/api\/anfrage\/([A-Za-z0-9_-]{20,40})$/);
  if (km) {
    const a = db.prepare('SELECT * FROM anfragen WHERE token=?').get(km[1]);
    if (!a) return send(res, 404, { error: 'Diese Anfrage gibt es nicht (mehr).' });
    if (m === 'POST') {
      const ip = ipOf(req);
      if (zuViele(ip)) return send(res, 429, { error: 'Zu viele Nachrichten. Bitte später noch einmal versuchen oder anrufen.' });
      const b = await readBody(req), text = str(b.text, 2000);
      if (!text) return send(res, 400, { error: 'Bitte eine Nachricht eingeben.' });
      if (!STATUS[a.status][1]) return send(res, 400, { error: 'Diese Anfrage ist abgeschlossen. Bitte stell eine neue Anfrage oder ruf uns an.' });
      neuerEintrag(a.id, 'kunde', text, a.name); merke(ip);
      db.prepare('UPDATE anfragen SET ungelesen=1 WHERE id=?').run(a.id);
    }
    return send(res, 200, { nr: a.id, name: a.name, marke: a.marke, modell: a.modell, problem: a.problem, text: a.text, created: a.created,
      status: statusOut(a.status), eintraege: eintraege(a.id, false).map(e => e.art === 'status' ? { ...e, von: '' } : e) });
  }

  if (p === '/api/login' && m === 'POST') {
    const ip = (req.headers['x-forwarded-for'] || req.socket.remoteAddress || '').split(',')[0].trim();
    if (tooMany(ip)) return send(res, 429, { error: 'Zu viele Versuche – bitte 10 Minuten warten.' });
    const b = await readBody(req);
    const u = db.prepare('SELECT * FROM users WHERE username=?').get(str(b.username, 40).toLowerCase());
    if (!u || !checkPw(String(b.password || ''), u.pass)) { noteFail(ip); return send(res, 401, { error: 'Benutzername oder Passwort falsch.' }); }
    if (u.disabled) return send(res, 403, { error: 'Dieser Zugang ist gesperrt.' });
    const token = crypto.randomBytes(32).toString('base64url');
    db.prepare('INSERT INTO sessions(token,user_id,created,expires) VALUES(?,?,?,?)').run(token, u.id, now(), now() + SESSION_DAYS * 864e5);
    db.prepare('UPDATE users SET last_login=? WHERE id=?').run(now(), u.id);
    db.prepare('DELETE FROM sessions WHERE expires<?').run(now());
    fails.delete(ip);
    return send(res, 200, { user: pub(u) }, { 'Set-Cookie': sessionCookie(req, token, SESSION_DAYS * 86400) });
  }
  if (p === '/api/logout' && m === 'POST') {
    const t = cookies(req).npid; if (t) db.prepare('DELETE FROM sessions WHERE token=?').run(t);
    return send(res, 200, { ok: true }, { 'Set-Cookie': sessionCookie(req, '', 0) });
  }

  const u = currentUser(req);
  if (!u) return send(res, 401, { error: 'Bitte anmelden.' });
  if (p === '/api/me' && m === 'GET') return send(res, 200, { user: pub(u) });
  if (p === '/api/passwort' && m === 'POST') {
    const b = await readBody(req);
    if (!checkPw(String(b.alt || ''), u.pass)) return send(res, 400, { error: 'Das bisherige Passwort stimmt nicht.' });
    const neu = String(b.neu || '');
    if (neu.length < 10) return send(res, 400, { error: 'Das neue Passwort braucht mindestens 10 Zeichen.' });
    db.prepare('UPDATE users SET pass=?, must_change=0 WHERE id=?').run(hashPw(neu), u.id);
    db.prepare('DELETE FROM sessions WHERE user_id=? AND token<>?').run(u.id, cookies(req).npid);
    if (u.is_admin) fs.rm(path.join(DATA_DIR, 'admin-erstpasswort.txt'), { force: true }, () => {});
    return send(res, 200, { ok: true });
  }
  if (u.must_change) return send(res, 403, { error: 'Bitte zuerst ein eigenes Passwort festlegen.' });

  // Angebote verwalten (alle angemeldeten Mitarbeiter)
  if (p === '/api/verwaltung/angebote' && m === 'GET') return send(res, 200, { angebote: db.prepare('SELECT * FROM angebote ORDER BY sort, id').all().map(angebotOut), heute: heute() });
  if (p === '/api/verwaltung/angebote' && m === 'POST') {
    const b = await readBody(req, MAX_IMAGE_BODY);
    const f = angebotFelder(b);
    const bild = b.bildNeu ? bildSpeichern(b.bildNeu) : null;
    const sort = (db.prepare('SELECT MIN(sort) s FROM angebote').get().s ?? 1) - 1; // neue Angebote zuerst
    const r = db.prepare(`INSERT INTO angebote(titel,text,etikett,preis,preis_alt,preis_ab,hervorheben,gueltig_bis,hinweis,aktiv,bild,sort,created,updated,geaendert_von)
      VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`).run(f.titel, f.text, f.etikett, f.preis, f.preis_alt, f.preis_ab, f.hervorheben, f.gueltig_bis, f.hinweis, f.aktiv, bild, sort, now(), now(), u.display);
    return send(res, 200, { angebot: angebotOut(db.prepare('SELECT * FROM angebote WHERE id=?').get(r.lastInsertRowid)) });
  }
  if (p === '/api/verwaltung/reihenfolge' && m === 'POST') {
    const b = await readBody(req);
    const ids = Array.isArray(b.ids) ? b.ids.map(Number).filter(Number.isInteger) : [];
    const upd = db.prepare('UPDATE angebote SET sort=? WHERE id=?');
    ids.forEach((id, i) => upd.run(i + 1, id));
    return send(res, 200, { ok: true });
  }
  const am = p.match(/^\/api\/verwaltung\/angebote\/(\d+)$/);
  if (am) {
    const a = db.prepare('SELECT * FROM angebote WHERE id=?').get(+am[1]);
    if (!a) return send(res, 404, { error: 'Angebot nicht gefunden.' });
    if (m === 'DELETE') { db.prepare('DELETE FROM angebote WHERE id=?').run(a.id); bildLoeschen(a.bild); return send(res, 200, { ok: true }); }
    if (m === 'PUT') {
      const b = await readBody(req, MAX_IMAGE_BODY);
      const f = angebotFelder(b);
      let bild = a.bild;
      if (b.bildNeu) { bild = bildSpeichern(b.bildNeu); bildLoeschen(a.bild); }
      else if (b.bildEntfernen) { bild = null; bildLoeschen(a.bild); }
      db.prepare(`UPDATE angebote SET titel=?,text=?,etikett=?,preis=?,preis_alt=?,preis_ab=?,hervorheben=?,gueltig_bis=?,hinweis=?,aktiv=?,bild=?,updated=?,geaendert_von=? WHERE id=?`)
        .run(f.titel, f.text, f.etikett, f.preis, f.preis_alt, f.preis_ab, f.hervorheben, f.gueltig_bis, f.hinweis, f.aktiv, bild, now(), u.display, a.id);
      return send(res, 200, { angebot: angebotOut(db.prepare('SELECT * FROM angebote WHERE id=?').get(a.id)) });
    }
  }

  // Anfragen bearbeiten (alle angemeldeten Mitarbeiter)
  if (p === '/api/verwaltung/anfragen' && m === 'GET') {
    const list = db.prepare(`SELECT a.id,a.name,a.kontakt,a.marke,a.modell,a.problem,a.status,a.ungelesen,a.created,a.updated,
      (SELECT COUNT(*) FROM anfrage_eintraege e WHERE e.anfrage_id=a.id AND e.art IN ('kunde','antwort')) nachrichten FROM anfragen a ORDER BY a.ungelesen DESC, a.updated DESC`).all();
    return send(res, 200, { anfragen: list.map(a => ({ ...a, ungelesen: !!a.ungelesen, status: statusOut(a.status) })), statusliste: Object.keys(STATUS).map(statusOut) });
  }
  const tm = p.match(/^\/api\/verwaltung\/anfragen\/(\d+)(\/eintrag)?$/);
  if (tm) {
    const a = db.prepare('SELECT * FROM anfragen WHERE id=?').get(+tm[1]);
    if (!a) return send(res, 404, { error: 'Anfrage nicht gefunden.' });
    if (m === 'GET' && !tm[2]) {
      db.prepare('UPDATE anfragen SET ungelesen=0 WHERE id=?').run(a.id);
      return send(res, 200, { anfrage: { ...a, ungelesen: false, status: statusOut(a.status), eintraege: eintraege(a.id, true) }, statusliste: Object.keys(STATUS).map(statusOut) });
    }
    if (m === 'POST' && tm[2]) {
      const b = await readBody(req), text = str(b.text, 4000), art = b.art === 'notiz' ? 'notiz' : 'antwort';
      const st = b.status && STATUS[b.status] && b.status !== a.status ? b.status : null;
      if (!text && !st) return send(res, 400, { error: 'Bitte eine Nachricht schreiben oder einen neuen Status wählen.' });
      if (text) neuerEintrag(a.id, art, text, u.display);
      if (st) { db.prepare('UPDATE anfragen SET status=? WHERE id=?').run(st, a.id); neuerEintrag(a.id, 'status', STATUS[st][0], u.display); }
      return send(res, 200, { ok: true });
    }
    if (m === 'DELETE' && !tm[2]) {
      if (!u.is_admin) return send(res, 403, { error: 'Nur der Admin kann Anfragen löschen.' });
      db.prepare('DELETE FROM anfragen WHERE id=?').run(a.id);
      return send(res, 200, { ok: true });
    }
  }

  // Mitarbeiter-Zugänge (nur Admin)
  if (p.startsWith('/api/verwaltung/benutzer')) {
    if (!u.is_admin) return send(res, 403, { error: 'Nur für den Admin.' });
    if (p === '/api/verwaltung/benutzer' && m === 'GET')
      return send(res, 200, { benutzer: db.prepare('SELECT id,username,display,is_admin admin,disabled,must_change mustChange,last_login lastLogin FROM users ORDER BY is_admin DESC, display').all() });
    if (p === '/api/verwaltung/benutzer' && m === 'POST') {
      const b = await readBody(req);
      const username = str(b.username, 30).toLowerCase(), display = str(b.display, 60) || username;
      if (!/^[a-z0-9._-]{3,30}$/.test(username)) return send(res, 400, { error: 'Benutzername: 3 bis 30 Zeichen, nur Kleinbuchstaben, Ziffern, Punkt, Minus.' });
      if (db.prepare('SELECT 1 FROM users WHERE username=?').get(username)) return send(res, 400, { error: 'Diesen Benutzernamen gibt es schon.' });
      const pw = genPassword();
      db.prepare('INSERT INTO users(username,display,pass,is_admin,must_change,created) VALUES(?,?,?,0,1,?)').run(username, display, hashPw(pw), now());
      return send(res, 200, { username, passwort: pw });
    }
    const bm = p.match(/^\/api\/verwaltung\/benutzer\/(\d+)\/(passwort|sperren|entsperren)$/);
    if (bm && m === 'POST') {
      const x = db.prepare('SELECT * FROM users WHERE id=?').get(+bm[1]);
      if (!x) return send(res, 404, { error: 'Unbekannt' });
      if (x.id === u.id) return send(res, 400, { error: 'Den eigenen Zugang bitte über „Passwort ändern“ verwalten.' });
      if (bm[2] === 'passwort') {
        const pw = genPassword();
        db.prepare('UPDATE users SET pass=?, must_change=1 WHERE id=?').run(hashPw(pw), x.id);
        db.prepare('DELETE FROM sessions WHERE user_id=?').run(x.id);
        return send(res, 200, { username: x.username, passwort: pw });
      }
      db.prepare('UPDATE users SET disabled=? WHERE id=?').run(bm[2] === 'sperren' ? 1 : 0, x.id);
      if (bm[2] === 'sperren') db.prepare('DELETE FROM sessions WHERE user_id=?').run(x.id);
      return send(res, 200, { ok: true });
    }
  }
  return send(res, 404, { error: 'Unbekannt' });
}

// ---------- Seiten und Dateien ----------
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.png': 'image/png', '.jpg': 'image/jpeg',
  '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const cache = new Map();
function antwort(req, res, type, buf, cacheCtl) {
  const gz = /gzip/.test(req.headers['accept-encoding'] || '') && /html|javascript|css|svg/.test(type);
  const out = gz ? zlib.gzipSync(buf, { level: 6 }) : buf;
  res.writeHead(200, { 'Content-Type': type, 'Cache-Control': cacheCtl, ...SEC, ...(gz ? { 'Content-Encoding': 'gzip', Vary: 'Accept-Encoding' } : {}) });
  res.end(req.method === 'HEAD' ? undefined : out);
}
function serveStatic(req, res, url) {
  let rel;
  try { rel = decodeURIComponent(url.pathname); } catch { res.writeHead(400, SEC); return res.end(); }
  if (rel === '/' || rel === '') rel = '/index.html';
  if (rel === '/verwaltung') rel = '/verwaltung.html';
  if (rel === '/impressum') rel = '/impressum.html';
  if (rel === '/datenschutz') rel = '/datenschutz.html';
  if (rel === '/anfrage') rel = '/anfrage.html';
  let base = SITE_DIR;
  const bm = rel.match(/^\/bilder\/([a-f0-9]{24}\.(jpg|png|webp))$/);
  if (bm) { base = IMG_DIR; rel = '/' + bm[1]; }
  const f = path.normalize(path.join(base, rel));
  if (!f.startsWith(path.normalize(base + path.sep)) || rel.split('/').some(s => s.startsWith('_') || s.startsWith('.'))) { res.writeHead(404, SEC); return res.end('Nicht gefunden'); }
  fs.stat(f, (err, st) => {
    if (err || !st.isFile()) { res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8', ...SEC }); return res.end('Nicht gefunden'); }
    const type = TYPES[path.extname(f)] || 'application/octet-stream';
    const cacheCtl = bm ? 'public, max-age=31536000, immutable' : /font|image/.test(type) ? 'public, max-age=604800' : 'no-cache';
    if (rel === '/index.html') { // Angebote bei jedem Aufruf frisch einsetzen
      return fs.readFile(f, 'utf8', (e2, html) => e2 ? (res.writeHead(500, SEC), res.end()) : antwort(req, res, type, Buffer.from(indexMitAngeboten(html)), 'no-cache'));
    }
    const key = f + ':' + st.mtimeMs;
    if (cache.has(key)) return antwort(req, res, type, cache.get(key), cacheCtl);
    fs.readFile(f, (e2, buf) => {
      if (e2) { res.writeHead(404, SEC); return res.end('Nicht gefunden'); }
      if (!bm && buf.length < 5e6) cache.set(key, buf);
      antwort(req, res, type, buf, cacheCtl);
    });
  });
}

http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://x');
  try {
    if (url.pathname.startsWith('/api/')) return await api(req, res, url);
    if (req.method !== 'GET' && req.method !== 'HEAD') { res.writeHead(405, SEC); return res.end(); }
    serveStatic(req, res, url);
  } catch (e) {
    if (!res.headersSent) send(res, e.code === 413 ? 413 : e.code === 400 ? 400 : 500, { error: e.code ? e.message : 'Serverfehler' });
    if (!e.code) console.error(e);
  }
}).listen(PORT, () => console.log(`Netpunkt läuft auf Port ${PORT}`));
