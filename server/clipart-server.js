#!/usr/bin/env node
/* The Craft clip-art server: the shared clip-art library over http, so every Craft app (and any other program) can
   use it, with a real link for every picture. Nothing to install: Node 22.5 or newer (it has SQLite built in).

     node clipart-server.js                      start it (http://localhost:8790), libraries in ./libraries
     node clipart-server.js --share              let other computers on the network use it too (writes need the key)
     node clipart-server.js copy FROM TO         move or copy a library between databases, e.g.
         copy sqlite:libraries/main json:backup              (to library.json + pictures, the export format)
         copy json:backup sqlite:libraries/main              (back again)
         copy sqlite:libraries/main mysql://user:pass@host/clipart?files=libraries/main/files

   A library = a database (SQLite file, or MySQL/MariaDB) for the names, tags and properties + a folder of pictures.
   The JSON + files format (library.json beside the pictures) is the one for export, import and moving between servers.
   The same API is served by clipart-server.php for a web host. API.md lists it. */
'use strict';
const http = require('node:http'), fs = require('node:fs'), path = require('node:path'), zlib = require('node:zlib'), crypto = require('node:crypto'), os = require('node:os');
const VERSION = '1.0';
const HERE = __dirname;

// ------------------------------------------------------------------ settings: clipart-settings.php beside this file
// The same file as the PHP server's, so the folder works under either: a first line that stops PHP showing it, then JSON.
// { key, port, share, main, connections: [{ id, name, db: 'sqlite'|'mysql'|'json', path, host, port, database, user,
//   password, files }] }. Each connection is a library; the setup page (/setup) edits them.
const SETTINGS = path.join(HERE, 'clipart-settings.php'), GUARD = '<?php exit; ?>\n';
const cid = () => 'k' + crypto.randomBytes(4).toString('hex');
// an old-style spec ('sqlite:folder', 'json:folder', 'mysql://user:pass@host:port/db?files=folder') as a connection
function connOf(name, spec) {
  if (/^(mysql|mariadb):/i.test(spec)) { const u = new URL(spec.replace(/^mariadb:/i, 'mysql:')); return { id: cid(), name, db: 'mysql', host: u.hostname, port: +u.port || 3306, database: decodeURIComponent(u.pathname.slice(1)), user: decodeURIComponent(u.username), password: decodeURIComponent(u.password), files: u.searchParams.get('files') || '' }; }
  if (/^json:/i.test(spec)) return { id: cid(), name, db: 'json', path: spec.slice(5) };
  return { id: cid(), name, db: 'sqlite', path: spec.replace(/^sqlite:/i, '') };
}
// a connection as the spec openDb() takes
function specOf(c) {
  if (c.db === 'mysql') return `mysql://${encodeURIComponent(c.user || '')}:${encodeURIComponent(c.password || '')}@${c.host || '127.0.0.1'}:${+c.port || 3306}/${encodeURIComponent(c.database || 'clipart')}?files=${encodeURIComponent(c.files || path.join('libraries', c.name, 'files'))}${c.socket ? '&socket=' + encodeURIComponent(c.socket) : ''}`;
  return `${c.db === 'json' ? 'json' : 'sqlite'}:${c.path || path.join('libraries', c.name)}`;
}
function settings() {
  let s = null;
  try { s = JSON.parse(fs.readFileSync(SETTINGS, 'utf8').replace(/^<\?php[^\n]*\n/, '')); } catch (e) { /* first run */ }
  if (!s) { // the old clipart-server.json, moved over once
    let old = {}; try { old = JSON.parse(fs.readFileSync(path.join(HERE, 'clipart-server.json'), 'utf8')); } catch (e) { /* none */ }
    s = { port: old.port || 8790, share: !!old.share, key: old.key || '', main: 'main', connections: Object.entries(old.libraries || { main: 'sqlite:libraries/main' }).map(([n, spec]) => connOf(n, spec)) };
  }
  s = { port: 8790, share: false, key: '', main: '', connections: [], ...s };
  if (!s.connections.length) s.connections.push({ id: cid(), name: 'main', db: 'sqlite', path: 'libraries/main' });
  if (!s.connections.some((c) => c.name === s.main)) s.main = s.connections[0].name;
  if (!s.key) s.key = crypto.randomBytes(12).toString('hex');
  saveSettings(s); return s;
}
// the admin login: only a salted hash is kept (PBKDF2-SHA256, 100,000 rounds; PHP checks the same with hash_pbkdf2)
function makeLogin(user, password) { const salt = crypto.randomBytes(16).toString('hex'); return { user, salt, rounds: 100000, hash: crypto.pbkdf2Sync(password, salt, 100000, 32, 'sha256').toString('hex') }; }
function checkLogin(a, user, password) {
  if (!a || String(user).toLowerCase() !== String(a.user).toLowerCase()) return false;
  const h = crypto.pbkdf2Sync(password, a.salt, a.rounds || 100000, 32, 'sha256'), want = Buffer.from(a.hash, 'hex');
  return h.length === want.length && crypto.timingSafeEqual(h, want);
}
// ------------------------------------------------------------------ the debug log: debug.log beside this file, and /debug
// Every request, error, database test and copy, so problems can be looked at afterwards. Never passwords, keys or logins.
const DEBUG_FILE = path.join(HERE, 'debug.log'), LOG = [];
function dlog(kind, text, extra) {
  const e = { t: new Date().toISOString(), kind, text: String(text), ...(extra ? { extra } : {}) }; LOG.push(e); if (LOG.length > 600) LOG.shift();
  try { if (fs.existsSync(DEBUG_FILE) && fs.statSync(DEBUG_FILE).size > 2e6) fs.renameSync(DEBUG_FILE, DEBUG_FILE + '.old'); fs.appendFileSync(DEBUG_FILE, `${e.t} [${kind}] ${e.text}${extra ? ' ' + JSON.stringify(extra) : ''}\n`); } catch (err) { /* read-only folder */ }
}
process.on('uncaughtException', (e) => { dlog('crash', e.stack || e); console.error(e); });
process.on('unhandledRejection', (e) => dlog('crash', (e && e.stack) || e));
function saveSettings(s) { try { fs.writeFileSync(SETTINGS, GUARD + JSON.stringify(s, null, 2)); return true; } catch (e) { return false; } }

// ------------------------------------------------------------------ the item: what every database keeps
// Columns are plain text and numbers so SQLite, MySQL and MariaDB hold them the same way.
const COLS = ['id', 'type', 'name', 'original', 'seen', 'matched', 'category', 'style', 'form', 'tags', 'description', 'kind', 'width', 'height', 'frames', 'colours', 'source', 'author', 'licence', 'hash', 'privacy', 'sorted', 'added', 'changed', 'files'];
const FILE_KINDS = ['png', 'svg', 'anim', 'orig', 'thumb', 'model']; // the files one item may have (model: a 3D mesh)
const TYPES = ['clipart', 'model']; // what an item is: clip art, or a 3D model (its png/thumb are pictures of it)
const MIME = { png: 'image/png', svg: 'image/svg+xml', gif: 'image/gif', webp: 'image/webp', apng: 'image/apng', jpg: 'image/jpeg', jpeg: 'image/jpeg', avif: 'image/avif', bmp: 'image/bmp', ico: 'image/x-icon', tif: 'image/tiff', tiff: 'image/tiff', json: 'application/json', zip: 'application/zip', glb: 'model/gltf-binary', gltf: 'model/gltf+json', obj: 'model/obj', stl: 'model/stl', ply: 'application/ply', '3mf': 'model/3mf' };
const toRow = (it) => ({ ...Object.fromEntries(COLS.map((c) => [c, it[c] ?? null])), tags: Array.isArray(it.tags) ? it.tags.join(', ') : it.tags || '', files: JSON.stringify(it.files || {}) });
const fromRow = (r) => r && ({ ...r, tags: String(r.tags || '').split(',').map((t) => t.trim()).filter(Boolean), files: (() => { try { return JSON.parse(r.files || '{}'); } catch (e) { return {}; } })() });
const uid = () => 'c' + Date.now().toString(36) + crypto.randomBytes(3).toString('hex');
const slug = (s) => String(s || 'item').normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '_') || 'item';
const extOf = (n) => (String(n).match(/\.([a-z0-9]+)$/i) || [, 'png'])[1].toLowerCase();

// Names stay unique in a library: a name already used gets _002, _003… (the first one keeps its plain name)
async function uniqueName(db, name, id) {
  const base = String(name || 'Untitled').trim().replace(/_\d{3,}$/, ''), taken = new Set((await db.namesLike(base)).filter((r) => r.id !== id).map((r) => r.name.toLowerCase()));
  if (!taken.has(base.toLowerCase()) && base === String(name).trim()) return base;
  if (!taken.has(String(name).trim().toLowerCase())) return String(name).trim();
  for (let n = 2; ; n++) { const t = `${base}_${String(n).padStart(3, '0')}`; if (!taken.has(t.toLowerCase())) return t; }
}

// ------------------------------------------------------------------ databases (drivers): sqlite, mysql/mariadb, json
// columns added since the first version: an older database gets them when it is opened
const ADDED = ['type VARCHAR(20)', 'style VARCHAR(40)', 'form VARCHAR(40)', 'original VARCHAR(200)', 'seen VARCHAR(200)', 'matched VARCHAR(200)', 'privacy VARCHAR(10)', 'sorted VARCHAR(120)'];
const SCHEMA = (big) => `CREATE TABLE IF NOT EXISTS items (id VARCHAR(40) PRIMARY KEY, type VARCHAR(20), name VARCHAR(200) NOT NULL, original VARCHAR(200), seen VARCHAR(200), matched VARCHAR(200), category VARCHAR(200), style VARCHAR(40), form VARCHAR(40), tags ${big}, description ${big},
  kind VARCHAR(20), width INTEGER, height INTEGER, frames INTEGER, colours INTEGER, source VARCHAR(500), author VARCHAR(200), licence VARCHAR(200),
  hash VARCHAR(64), privacy VARCHAR(10), sorted VARCHAR(120), added VARCHAR(40), changed VARCHAR(40), files ${big})`;

function sqliteDb(dir) {
  const { DatabaseSync } = require('node:sqlite');
  fs.mkdirSync(path.join(dir, 'files'), { recursive: true });
  const d = new DatabaseSync(path.join(dir, 'clipart.sqlite'));
  d.exec(SCHEMA('TEXT')); d.exec(META_TABLE('TEXT')); for (const c of ADDED) try { d.exec(`ALTER TABLE items ADD COLUMN ${c}`); } catch (e) { /* has it */ } d.exec('CREATE INDEX IF NOT EXISTS items_type ON items(type); CREATE INDEX IF NOT EXISTS items_name ON items(name); CREATE INDEX IF NOT EXISTS items_cat ON items(category); CREATE INDEX IF NOT EXISTS items_hash ON items(hash)');
  const q = (sql, ...a) => d.prepare(sql).all(...a), one = (sql, ...a) => d.prepare(sql).get(...a);
  return {
    kind: 'sqlite', where: dir, filesDir: path.join(dir, 'files'),
    async list({ q: text = '', category = null, type = null, limit = 200, offset = 0, all = true, since = '', order = '', starts = '', unsorted = false, meta = '' } = {}) { const [w, a] = filter(text, category, type, all, since, starts, unsorted, meta); return { total: one(`SELECT COUNT(*) n FROM items ${w}`, ...a).n, items: q(`SELECT * FROM items ${w} ORDER BY ${orderSql(order, ' COLLATE NOCASE')} LIMIT ? OFFSET ?`, ...a, +limit, +offset).map(fromRow) }; },
    async get(id) { return fromRow(one('SELECT * FROM items WHERE id = ?', id)); },
    async byName(name) { return fromRow(one('SELECT * FROM items WHERE name = ? COLLATE NOCASE', name)); },
    async namesLike(base) { return q("SELECT id, name FROM items WHERE name = ? COLLATE NOCASE OR name LIKE ? ESCAPE '\\'", base, base.replace(/[\\%_]/g, '\\$&') + '\\_%'); },
    async put(it) { const r = toRow(it); d.prepare(`INSERT OR REPLACE INTO items (${COLS.join(',')}) VALUES (${COLS.map(() => '?').join(',')})`).run(...COLS.map((c) => r[c])); return it; },
    async remove(id) { d.prepare('DELETE FROM items WHERE id = ?').run(id); d.prepare('DELETE FROM item_meta WHERE item = ?').run(id); },
    async getMeta(id) { return metaRows(q('SELECT app, data FROM item_meta WHERE item = ?', id)); },
    async putMeta(id, app, data) { if (data === null || data === undefined) d.prepare('DELETE FROM item_meta WHERE item = ? AND app = ?').run(id, app); else d.prepare('INSERT OR REPLACE INTO item_meta (item, app, data, changed) VALUES (?, ?, ?, ?)').run(id, app, JSON.stringify(data), new Date().toISOString()); },
    async metaFor(ids, app) { if (!ids.length) return {}; return Object.fromEntries(q(`SELECT item, data FROM item_meta WHERE app = ? AND item IN (${ids.map(() => '?').join(',')})`, app, ...ids).map((r) => { try { return [r.item, JSON.parse(r.data)]; } catch (e) { return [r.item, null]; } })); },
    async letters({ q: text = '', category = null, all = true, starts = '', depth = 1 } = {}) { const [w, a] = filter(text, category, null, all, '', starts), e = depth >= 3 ? 'LOWER(SUBSTR(name, 1, 3))' : 'UPPER(SUBSTR(name, 1, 1))'; return q(`SELECT ${e} k, COUNT(*) n FROM items ${w} GROUP BY ${e} ORDER BY ${e}`, ...a); },
    async categories(all = true) { return q(`SELECT COALESCE(category, '') category, COUNT(*) n FROM items ${all ? '' : "WHERE COALESCE(privacy, '') <> 'me' "}GROUP BY COALESCE(category, '') ORDER BY category`); },
    async close() { d.close(); },
  };
}
// a search: every word must be found in the name, tags, category or description
// (starts: names beginning with these letters, or '0-9' (a digit) or '#' (neither a letter nor a digit): the A–Z bar)
const startsOk = (name, s) => { if (!s) return true; const c = String(name || '').charAt(0); return s === '0-9' ? /[0-9]/.test(c) : s === '#' ? !/[a-z0-9]/i.test(c) : String(name || '').toLowerCase().startsWith(String(s).toLowerCase()); };
// (unsorted: only the pictures no AI has sorted yet: what the maintenance tool asks for)
// sort orders (?order=), the same as the PHP server: '' name A–Z · name-desc · newest · oldest · changed (paging order) · category · size (largest first)
function orderSql(o, nc) { const n = 'name' + nc; return { changed: 'changed, id', newest: 'added DESC, id', oldest: 'added, id', 'name-desc': n + ' DESC', category: "COALESCE(category, '')" + nc + ', ' + n, size: 'COALESCE(width, 0) * COALESCE(height, 0) DESC, ' + n }[o] || n; }
function orderJs(o) { const nm = (a, b) => String(a.name || '').localeCompare(String(b.name || ''), undefined, { numeric: true }), s = (x) => String(x || '');
  return { changed: (a, b) => s(a.changed).localeCompare(s(b.changed)) || s(a.id).localeCompare(s(b.id)), newest: (a, b) => s(b.added).localeCompare(s(a.added)) || s(a.id).localeCompare(s(b.id)), oldest: (a, b) => s(a.added).localeCompare(s(b.added)) || s(a.id).localeCompare(s(b.id)),
    'name-desc': (a, b) => nm(b, a), category: (a, b) => s(a.category).localeCompare(s(b.category)) || nm(a, b), size: (a, b) => ((+b.width || 0) * (+b.height || 0)) - ((+a.width || 0) * (+a.height || 0)) || nm(a, b) }[o] || nm; }
function filter(text, category, type, all = true, since = '', starts = '', unsorted = false, meta = '', bin = false) {
  const w = [], a = []; if (unsorted) w.push("COALESCE(sorted, '') = ''"); if (meta) { w.push(bin ? 'EXISTS (SELECT 1 FROM item_meta m WHERE BINARY m.app = BINARY ? AND BINARY m.item = BINARY items.id)' : 'id IN (SELECT item FROM item_meta WHERE app = ?)'); a.push(meta); } // (as bytes on MySQL: the two tables may have different collations)
  if (starts === '0-9') w.push("(SUBSTR(name, 1, 1) BETWEEN '0' AND '9')"); else if (starts === '#') w.push("NOT (UPPER(SUBSTR(name, 1, 1)) BETWEEN 'A' AND 'Z' OR SUBSTR(name, 1, 1) BETWEEN '0' AND '9')"); else if (starts) { w.push("LOWER(name) LIKE ? ESCAPE '!'"); a.push(String(starts).toLowerCase().replace(/[!%_]/g, (c) => '!' + c) + '%'); } if (!all) w.push("COALESCE(privacy, '') <> 'me'"); if (since) { w.push('changed > ?'); a.push(String(since)); } if (type) { w.push("COALESCE(type, 'clipart') = ?"); a.push(type); } for (const word of String(text).toLowerCase().split(/\s+/).filter(Boolean)) { w.push("LOWER(CONCAT_WS(' ', name, original, seen, matched, tags, category, style, form, description)) LIKE ?"); a.push(`%${word}%`); }
  if (category !== null && category !== undefined) { w.push("COALESCE(category, '') = ?"); a.push(category); }
  return [w.length ? 'WHERE ' + w.join(' AND ') : '', a];
}

// MySQL / MariaDB: the same table. Needs the mysql2 package (npm install mysql2), only when this database is chosen.
function mysqlDb(url) {
  let mysql; try { mysql = require('mysql2/promise'); } catch (e) { throw new Error('MySQL/MariaDB needs the mysql2 package: run "npm install mysql2" in the server folder.'); }
  const u = new URL(url), files = u.searchParams.get('files') || path.join('libraries', decodeURIComponent(u.pathname.slice(1)) || 'mysql', 'files'), socket = u.searchParams.get('socket'); u.search = '';
  const filesDir = path.resolve(HERE, files); fs.mkdirSync(filesDir, { recursive: true });
  // through a socket file the login is user@localhost (on a QNAP only root@localhost may do everything)
  const how = (db) => socket ? { socketPath: socket, user: decodeURIComponent(u.username), password: decodeURIComponent(u.password), database: db || undefined, charset: 'utf8mb4' } : { uri: (() => { const x = new URL(u.toString()); x.pathname = '/' + (db ? encodeURIComponent(db) : ''); return x.toString(); })(), charset: 'utf8mb4' };
  // the first time the database may not be there yet: it is made (if this login may), then the table in it
  const dbName = decodeURIComponent(u.pathname.slice(1)), made = (async () => {
    if (!dbName) throw new Error('The MySQL/MariaDB address needs a database name: mysql://user:pass@host:port/clipart');
    const c = await mysql.createConnection(how(''));
    try { await c.query(`CREATE DATABASE IF NOT EXISTS \`${dbName.replace(/`/g, '``')}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`); }
    catch (e) { const [rows] = await c.query('SHOW DATABASES LIKE ?', [dbName]); if (!rows.length) throw new Error(`The database “${dbName}” does not exist yet, and this login may not make it (${e.message}). Make it in phpMyAdmin, or use a login that may create databases.`); }
    finally { await c.end(); }
  })();
  // utf8mb4 always: a database made elsewhere may default to latin1 / utf8mb3, which turns away names and AI descriptions
  // with curly quotes (’), Chinese or Japanese text and emoji ("Incorrect string value"). An items table made that way is
  // converted once (lossless; the files table is left alone, it holds the pictures and could be very big).
  const CS = ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
  const toMb4 = async () => {
    const [r] = await pool.query("SELECT TABLE_COLLATION c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'");
    if (r[0] && !/^utf8mb4/i.test(r[0].c || '')) { dlog('db', `items table is ${r[0].c}: converting it to utf8mb4 (once)`); await pool.query(`ALTER TABLE items CONVERT TO${CS}`); dlog('db', 'items table is utf8mb4 now'); }
  };
  const pool = mysql.createPool(how(dbName)), ready = made.then(() => pool.query(SCHEMA('MEDIUMTEXT') + CS)).then(() => pool.query(FILES_TABLE + CS)).then(() => pool.query(META_TABLE('MEDIUMTEXT') + CS)).then(async () => { const [r] = await pool.query("SELECT TABLE_NAME t, COLLATION_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'items' AND COLUMN_NAME = 'id') OR (TABLE_NAME = 'item_meta' AND COLUMN_NAME = 'item'))"); const c = Object.fromEntries(r.map((x) => [x.t, x.c])); if (c.items && c.item_meta !== c.items && /^[a-z0-9_]+$/i.test(c.items)) await pool.query(`ALTER TABLE item_meta CONVERT TO CHARACTER SET ${c.items.split('_')[0]} COLLATE ${c.items}`); }).then(toMb4).then(() => Promise.all(ADDED.map((c) => pool.query(`ALTER TABLE items ADD COLUMN ${c}`).catch(() => {})))).catch((e) => { throw new Error('The MySQL/MariaDB database could not be opened: ' + e.message); });
  const q = async (sql, a = []) => { await ready; return (await pool.query(sql, a))[0]; };
  return {
    kind: 'mysql', where: `${u.host}${u.pathname}`, filesDir,
    async list({ q: text = '', category = null, type = null, limit = 200, offset = 0, all = true, since = '', order = '', starts = '', unsorted = false, meta = '' } = {}) { const [w, a] = filter(text, category, type, all, since, starts, unsorted, meta, true); return { total: (await q(`SELECT COUNT(*) n FROM items ${w}`, a))[0].n, items: (await q(`SELECT * FROM items ${w} ORDER BY ${orderSql(order, '')} LIMIT ? OFFSET ?`, [...a, +limit, +offset])).map(fromRow) }; },
    async get(id) { return fromRow((await q('SELECT * FROM items WHERE id = ?', [id]))[0]); },
    async byName(name) { return fromRow((await q('SELECT * FROM items WHERE name = ?', [name]))[0]); },
    async namesLike(base) { return q("SELECT id, name FROM items WHERE name = ? OR name LIKE ?", [base, base.replace(/[\\%_]/g, '\\$&') + '\\_%']); },
    async put(it) { const r = toRow(it); await q(`REPLACE INTO items (${COLS.join(',')}) VALUES (${COLS.map(() => '?').join(',')})`, COLS.map((c) => r[c])); return it; },
    async remove(id) { await q('DELETE FROM items WHERE id = ?', [id]); await q('DELETE FROM item_meta WHERE item = ?', [id]); },
    async getMeta(id) { return metaRows(await q('SELECT app, data FROM item_meta WHERE item = ?', [id])); },
    async putMeta(id, app, data) { if (data === null || data === undefined) await q('DELETE FROM item_meta WHERE item = ? AND app = ?', [id, app]); else await q('REPLACE INTO item_meta (item, app, data, changed) VALUES (?, ?, ?, ?)', [id, app, JSON.stringify(data), new Date().toISOString()]); },
    async metaFor(ids, app) { if (!ids.length) return {}; return Object.fromEntries((await q(`SELECT item, data FROM item_meta WHERE app = ? AND item IN (${ids.map(() => '?').join(',')})`, [app, ...ids])).map((r) => { try { return [r.item, JSON.parse(r.data)]; } catch (e) { return [r.item, null]; } })); },
    async letters({ q: text = '', category = null, all = true, starts = '', depth = 1 } = {}) { const [w, a] = filter(text, category, null, all, '', starts), e = depth >= 3 ? 'LOWER(SUBSTR(name, 1, 3))' : 'UPPER(SUBSTR(name, 1, 1))'; return (await q(`SELECT ${e} k, COUNT(*) n FROM items ${w} GROUP BY ${e} ORDER BY ${e}`, a)).map((r) => ({ k: String(r.k), n: Number(r.n) })); },
    async categories(all = true) { return q(`SELECT COALESCE(category, '') category, COUNT(*) n FROM items ${all ? '' : "WHERE COALESCE(privacy, '') <> 'me' "}GROUP BY COALESCE(category, '') ORDER BY category`); },
    // the picture files kept in the database too (every server on it can hand them over, whichever one was sent them)
    async putBlob(item, kind, name, data) { await q('REPLACE INTO files (item, kind, name, data) VALUES (?, ?, ?, ?)', [item, kind, name, data]); },
    async getBlob(item, kind) { const r = (await q('SELECT name, data FROM files WHERE item = ? AND kind = ?', [item, kind]))[0]; return r ? { name: r.name, data: Buffer.from(r.data) } : null; },
    async delBlobs(item, kind) { await q(kind ? 'DELETE FROM files WHERE item = ? AND kind = ?' : 'DELETE FROM files WHERE item = ?', kind ? [item, kind] : [item]); },
    async blobKeys() { return new Set((await q('SELECT item, kind FROM files')).map((r) => `${r.item}|${r.kind}`)); },
    async close() { await pool.end(); },
  };
}
// what apps know about an item (ABDCraft: its anchors, repeat unit, margins, merge zones …): one row per item per app, filtered by app
const META_TABLE = (big) => `CREATE TABLE IF NOT EXISTS item_meta (item VARCHAR(40) NOT NULL, app VARCHAR(40) NOT NULL, data ${big}, changed VARCHAR(40), PRIMARY KEY (item, app))`;
const APP_OK = /^[a-z0-9][a-z0-9_-]{0,39}$/i;
const metaRows = (rows) => Object.fromEntries(rows.map((r) => { try { return [r.app, JSON.parse(r.data)]; } catch (e) { return [r.app, null]; } }));
const FILES_TABLE = 'CREATE TABLE IF NOT EXISTS files (item VARCHAR(40) NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(250), data LONGBLOB, PRIMARY KEY (item, kind))';

// JSON + files: library.json beside the pictures (named after the items). The format for export, import and moving.
function jsonDb(dir) {
  fs.mkdirSync(dir, { recursive: true });
  const f = path.join(dir, 'library.json'); let lib = { library: path.basename(dir), items: [] };
  try { lib = JSON.parse(fs.readFileSync(f, 'utf8')); } catch (e) { /* new */ }
  const items = (lib.items || []).map((it) => ({ ...it, id: it.id || uid(), files: it.files || Object.fromEntries(FILE_KINDS.filter((k) => it[k]).map((k) => [k, it[k]])) }));
  const save = () => fs.writeFileSync(f, JSON.stringify({ library: lib.library, made: new Date().toISOString(), by: 'Craft clip-art server', items: items.map((it) => ({ ...it, ...it.files, files: undefined })) }, null, 1));
  return {
    kind: 'json', where: dir, filesDir: dir, named: true,
    async list({ q: text = '', category = null, type = null, limit = 200, offset = 0, all = true, since = '', order = '', starts = '', unsorted = false, meta = '' } = {}) { const words = String(text).toLowerCase().split(/\s+/).filter(Boolean), m = items.filter((it) => (!meta || (it.meta && it.meta[meta] != null)) && (all || it.privacy !== 'me') && (!since || String(it.changed || '') > since) && startsOk(it.name, starts) && (!unsorted || !it.sorted) && (category === null || category === undefined || (it.category || '') === category) && words.every((w) => [it.name, it.original, it.seen, it.matched, (it.tags || []).join(' '), it.category, it.style, it.form, it.description].join(' ').toLowerCase().includes(w))).sort(orderJs(order)); return { total: m.length, items: m.slice(+offset, +offset + +limit) }; },
    async get(id) { return items.find((it) => it.id === id); },
    async byName(name) { return items.find((it) => it.name.toLowerCase() === String(name).toLowerCase()); },
    async namesLike(base) { const b = base.toLowerCase(); return items.filter((it) => it.name.toLowerCase() === b || it.name.toLowerCase().startsWith(b + '_')); },
    async put(it) { const i = items.findIndex((x) => x.id === it.id); if (i >= 0) items[i] = it; else items.push(it); save(); return it; },
    async remove(id) { const i = items.findIndex((x) => x.id === id); if (i >= 0) items.splice(i, 1); save(); },
    async getMeta(id) { const it = items.find((x) => x.id === id); return (it && it.meta) || {}; },
    async putMeta(id, app, data) { const it = items.find((x) => x.id === id); if (!it) return; const m = { ...(it.meta || {}) }; if (data === null || data === undefined) delete m[app]; else m[app] = data; it.meta = Object.keys(m).length ? m : undefined; save(); },
    async metaFor(ids, app) { return Object.fromEntries(items.filter((x) => ids.includes(x.id) && x.meta && x.meta[app] != null).map((x) => [x.id, x.meta[app]])); },
    async letters({ q: text = '', category = null, all = true, starts = '', depth = 1 } = {}) { const { items: l } = await this.list({ q: text, category, all, starts, limit: 1e9 }), m = new Map(); for (const it of l) { const k = depth >= 3 ? String(it.name).slice(0, 3).toLowerCase() : String(it.name).charAt(0).toUpperCase(); m.set(k, (m.get(k) || 0) + 1); } return [...m].sort().map(([k, n]) => ({ k, n })); },
    async categories(all = true) { const m = new Map(); items.filter((it) => all || it.privacy !== 'me').forEach((it) => m.set(it.category || '', (m.get(it.category || '') || 0) + 1)); return [...m].sort().map(([category, n]) => ({ category, n })); },
    async close() { save(); },
  };
}

function openDb(spec) {
  if (/^mysql:|^mariadb:/i.test(spec)) return mysqlDb(spec.replace(/^mariadb:/i, 'mysql:'));
  if (/^json:/i.test(spec)) return jsonDb(path.resolve(HERE, spec.slice(5)));
  return sqliteDb(path.resolve(HERE, spec.replace(/^sqlite:/i, '')));
}

// ------------------------------------------------------------------ a library: database + its pictures
function library(name, spec) {
  const db = openDb(spec);
  // where a picture is kept: by id (sqlite/mysql), or by the item's name (json, so the folder is easy to browse)
  const fileName = (it, k, ext) => db.named ? `${slug(it.name)}${k === 'png' || k === 'svg' ? '' : '.' + k}.${ext}` : `${it.id}.${k}.${ext}`;
  async function setFile(it, k, bytes, ext) {
    if (it.files[k]) try { fs.unlinkSync(path.join(db.filesDir, it.files[k])); } catch (e) { /* gone */ }
    if (!bytes) { delete it.files[k]; if (db.delBlobs) await db.delBlobs(it.id, k); return; }
    it.files[k] = fileName(it, k, ext); fs.writeFileSync(path.join(db.filesDir, it.files[k]), bytes);
    if (db.putBlob) await db.putBlob(it.id, k, it.files[k], bytes);
  }
  const readFile = (it, k) => { if (!it.files || !it.files[k]) return null; try { return fs.readFileSync(path.join(db.filesDir, it.files[k])); } catch (e) { return null; } };
  // a picture from the folder, or (sent through another server on this database) from the database, then kept in the folder
  async function readFileAny(it, k) {
    let b = readFile(it, k), old = null;
    // a folder copy older than the item's last change: another server on the same database changed it, so the database's is newer
    if (b && db.getBlob && it.changed && it.files && it.files[k]) { try { if (fs.statSync(path.join(db.filesDir, it.files[k])).mtimeMs < Date.parse(it.changed) - 2000) { old = b; b = null; } } catch (e) { /* no copy */ } }
    if (b || !db.getBlob || !it.files || !it.files[k]) return b;
    const r = await db.getBlob(it.id, k); if (!r) return old; try { fs.writeFileSync(path.join(db.filesDir, it.files[k]), r.data); } catch (e) { /* read-only folder */ } return r.data;
  }
  // every picture file in the folder that the database has not got yet, copied into it (the ones sent before it kept them)
  async function filesToDb(log = () => {}) {
    if (!db.putBlob) return 0; const have = await db.blobKeys(); let n = 0;
    for (let off = 0; ; off += 1000) { const r = await db.list({ limit: 1000, offset: off }); if (!r.items.length) break;
      for (const it of r.items) for (const k of Object.keys(it.files || {})) { if (have.has(`${it.id}|${k}`)) continue; const b = readFile(it, k); if (!b) continue; await db.putBlob(it.id, k, it.files[k], b); n++; if (n % 100 === 0) log(`${n} copied`); }
      if (off + r.items.length >= r.total) break; }
    return n;
  }
  // add or change an item: meta fields and/or pictures { png: Buffer, svg: Buffer|string, … } with { ext }
  async function save(meta, pics = {}) {
    const old = meta.id ? await db.get(meta.id) : null, now = new Date().toISOString();
    const it = { ...(old || { id: meta.id || uid(), type: 'clipart', added: now, files: {} }), ...pick(meta), changed: now };
    for (const c of ['width', 'height', 'frames', 'colours']) if (it[c] !== undefined && it[c] !== null && !isFinite(Number(it[c])) || it[c] === '') it[c] = null; // ('' is not a number: MySQL refuses it)
    it.files = { ...(old ? old.files : {}) };
    if (!old || (meta.name !== undefined && meta.name !== old.name)) it.name = await uniqueName(db, meta.name || (old && old.name) || 'Untitled', it.id);
    if (db.named && old && old.name !== it.name) for (const k of Object.keys(it.files)) { const b = await readFileAny(old, k); if (b) await setFile(it, k, b, extOf(old.files[k])); }
    // the picture changed without a new thumbnail: the old one dropped (no picture library here: the picture is shown instead)
    if ((pics.png !== undefined || pics.svg !== undefined) && pics.thumb === undefined && old) pics.thumb = null;
    for (const k of FILE_KINDS) if (pics[k] !== undefined) await setFile(it, k, pics[k] && Buffer.from(pics[k]), pics[k + 'Ext'] || (k === 'svg' ? 'svg' : 'png'));
    const put = await db.put(it);
    if (meta.meta && typeof meta.meta === 'object') for (const [app, data] of Object.entries(meta.meta)) { if (!APP_OK.test(app)) throw Object.assign(new Error('An app name in meta is letters, digits, - and _ (up to 40).'), { code: 400 }); if (data != null && JSON.stringify(data).length > 2e6) throw Object.assign(new Error(`The ${app} meta is too big (2 MB at most).`), { code: 413 }); await db.putMeta(it.id, app, data); }
    return put;
  }
  const pick = (m) => m.type !== undefined && !TYPES.includes(m.type) ? (() => { throw Object.assign(new Error(`The type is ${TYPES.join(' or ')}.`), { code: 400 }); })() : Object.fromEntries(COLS.filter((c) => !['id', 'files', 'added', 'changed'].includes(c) && m[c] !== undefined).map((c) => [c, m[c]]));
  async function remove(id) { const it = await db.get(id); if (!it) return false; for (const k of Object.keys(it.files)) try { fs.unlinkSync(path.join(db.filesDir, it.files[k])); } catch (e) { /* gone */ } if (db.delBlobs) await db.delBlobs(id); await db.remove(id); return true; }
  return { name, spec, db, save, remove, readFile, readFileAny, filesToDb };
}

// copy every item (and its pictures) from one library to another: the way to move between SQLite, MySQL/MariaDB and JSON
async function copyLibrary(from, to, log = console.log) {
  let n = 0; for (let off = 0; ; off += 500) {
    const { items, total } = await from.db.list({ limit: 500, offset: off }); if (!items.length) break;
    for (const it of items) { const pics = {}; for (const k of Object.keys(it.files || {})) { pics[k] = await from.readFileAny(it, k); pics[k + 'Ext'] = extOf(it.files[k]); }
      const { files, ...meta } = it; const m = await from.db.getMeta(it.id); if (Object.keys(m).length) meta.meta = m; await to.save(meta, pics); n++; }
    log(`  ${Math.min(off + items.length, total)} of ${total}`);
  }
  return n;
}

// ------------------------------------------------------------------ ZIP (library.json + pictures), stored out, stored/deflated in
const CRC = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
const crc32 = (b) => { let c = 0xffffffff; for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
function zip(files) {
  const parts = [], dir = []; let pos = 0;
  for (const f of files) { const nm = Buffer.from(f.name), c = crc32(f.bytes), h = Buffer.alloc(30);
    h.writeUInt32LE(0x04034b50, 0); h.writeUInt16LE(20, 4); h.writeUInt16LE(0x800, 6); h.writeUInt32LE(c, 14); h.writeUInt32LE(f.bytes.length, 18); h.writeUInt32LE(f.bytes.length, 22); h.writeUInt16LE(nm.length, 26);
    parts.push(h, nm, f.bytes); const d = Buffer.alloc(46); d.writeUInt32LE(0x02014b50, 0); d.writeUInt16LE(20, 4); d.writeUInt16LE(20, 6); d.writeUInt16LE(0x800, 8); d.writeUInt32LE(c, 16); d.writeUInt32LE(f.bytes.length, 20); d.writeUInt32LE(f.bytes.length, 24); d.writeUInt16LE(nm.length, 28); d.writeUInt32LE(pos, 42); dir.push(d, nm); pos += 30 + nm.length + f.bytes.length; }
  const ds = dir.reduce((a, b) => a + b.length, 0), e = Buffer.alloc(22); e.writeUInt32LE(0x06054b50, 0); e.writeUInt16LE(files.length, 8); e.writeUInt16LE(files.length, 10); e.writeUInt32LE(ds, 12); e.writeUInt32LE(pos, 16);
  return Buffer.concat([...parts, ...dir, e]);
}
function unzip(b) {
  let e = b.length - 22; while (e >= 0 && b.readUInt32LE(e) !== 0x06054b50) e--; if (e < 0) throw new Error('Not a ZIP file.');
  const out = []; let p = b.readUInt32LE(e + 16); const n = b.readUInt16LE(e + 10);
  for (let i = 0; i < n; i++) { const m = b.readUInt16LE(p + 10), size = b.readUInt32LE(p + 20), nl = b.readUInt16LE(p + 28), el = b.readUInt16LE(p + 30), cl = b.readUInt16LE(p + 32), off = b.readUInt32LE(p + 42), name = b.toString('utf8', p + 46, p + 46 + nl);
    const st = off + 30 + b.readUInt16LE(off + 26) + b.readUInt16LE(off + 28), raw = b.subarray(st, st + size);
    if (!name.endsWith('/') && (m === 0 || m === 8)) out.push({ name, bytes: m === 0 ? raw : zlib.inflateRawSync(raw) }); p += 46 + nl + el + cl; }
  return out;
}
// a SQL copy of a library with the pictures themselves (the files table, as hex): for MySQL/MariaDB, or SQLite (one file
// to keep, or to load where there is no server: sqlite3 clipart.sqlite < it.sql)
async function* sqlDump(lib, sqlite) {
  const q = (v) => (v === null || v === undefined ? 'NULL' : typeof v === 'number' ? String(v) : `'${(sqlite ? String(v) : String(v).replace(/\\/g, '\\\\')).replace(/'/g, "''")}'`);
  yield `-- Craft clip-art library “${lib.name}”, ${new Date().toISOString()}: the items and their pictures (files).\n-- ${sqlite ? 'SQLite: sqlite3 clipart.sqlite < this.sql' : 'MySQL/MariaDB: mysql -u USER -p DATABASE < this.sql, or phpMyAdmin › Import'}\n`;
  if (!sqlite) yield 'SET NAMES utf8mb4;\n';
  const cs = sqlite ? '' : ' CHARACTER SET utf8mb4';
  yield `DROP TABLE IF EXISTS items;\nDROP TABLE IF EXISTS files;\nDROP TABLE IF EXISTS item_meta;\n${SCHEMA(sqlite ? 'TEXT' : 'MEDIUMTEXT')}${cs};\n${META_TABLE(sqlite ? 'TEXT' : 'MEDIUMTEXT')}${cs};\n${FILES_TABLE.replace('LONGBLOB', sqlite ? 'BLOB' : 'LONGBLOB')}${cs};\nBEGIN;\n`;
  for (let off = 0; ; off += 200) {
    const r = await lib.db.list({ limit: 200, offset: off }); if (!r.items.length) break;
    for (const it of r.items) {
      yield `INSERT INTO items (${COLS.join(', ')}) VALUES (${COLS.map((c) => q(c === 'tags' ? (Array.isArray(it.tags) ? it.tags.join(', ') : it.tags) : c === 'files' ? JSON.stringify(it.files || {}) : it[c])).join(', ')});\n`;
      for (const [app, data] of Object.entries(await lib.db.getMeta(it.id))) yield `INSERT INTO item_meta (item, app, data, changed) VALUES (${q(it.id)}, ${q(app)}, ${q(JSON.stringify(data))}, ${q(it.changed)});\n`;
      for (const k of Object.keys(it.files || {})) { const b = await lib.readFileAny(it, k); if (b) yield `INSERT INTO files (item, kind, name, data) VALUES (${q(it.id)}, ${q(k)}, ${q(it.files[k])}, X'${b.toString('hex')}');\n`; }
    }
    if (off + r.items.length >= r.total) break;
  }
  yield 'COMMIT;\n';
}
// export: library.json + pictures named after the items (what ClipArtCraft and ImageCraft read)
async function exportZip(lib, opts = {}) {
  const files = [], list = [], used = new Set();
  for (let off = 0; ; off += 500) { const { items } = await lib.db.list({ ...opts, limit: 500, offset: off }); if (!items.length) break;
    for (const it of items) { let base = slug(it.name), k = 2; while (used.has(base.toLowerCase())) base = `${slug(it.name)}_${k++}`; used.add(base.toLowerCase());
      const e = { ...it, files: undefined }; { const m = await lib.db.getMeta(it.id); if (Object.keys(m).length) e.meta = m; } for (const fk of Object.keys(it.files || {})) { const ext = extOf(it.files[fk]), nm = `${base}${fk === 'png' || fk === 'svg' ? '' : '.' + fk}.${ext}`; const bytes = await lib.readFileAny(it, fk); if (bytes) { files.push({ name: nm, bytes }); e[fk] = nm; } }
      list.push(e); } }
  files.push({ name: 'library.json', bytes: Buffer.from(JSON.stringify({ library: lib.name, made: new Date().toISOString(), by: 'Craft clip-art server', items: list }, null, 1)) });
  return zip(files);
}
async function importEntries(lib, entries, { category, privacy } = {}) {
  const by = new Map(entries.map((e) => [e.name.replace(/^.*\//, ''), e.bytes])), j = entries.find((e) => /(^|\/)library\.json$/i.test(e.name));
  let items; try { items = JSON.parse(j.bytes.toString('utf8')).items; } catch (e) { items = null; }
  if (!items) items = [...new Set(entries.filter((e) => /\.(png|jpe?g|gif|webp|svg|avif|bmp)$/i.test(e.name)).map((e) => e.name.replace(/^.*\//, '').replace(/\.[^.]+$/, '')))].map((n) => ({ name: n.replace(/[_-]+/g, ' '), png: [...by.keys()].find((k) => k.replace(/\.[^.]+$/, '') === n && !/\.svg$/i.test(k)), svg: [...by.keys()].find((k) => k === n + '.svg') }));
  const made = [];
  for (const it of items) { const pics = {}; for (const k of FILE_KINDS) if (it[k] && by.get(it[k])) { pics[k] = by.get(it[k]); pics[k + 'Ext'] = extOf(it[k]); } if (!pics.png && !pics.svg && !pics.anim && !pics.model) continue;
    const meta = Object.fromEntries(COLS.filter((c) => it[c] !== undefined && c !== 'files' && c !== 'id').map((c) => [c, it[c]])); if (it.meta && typeof it.meta === 'object') meta.meta = it.meta; if (category && !meta.category) meta.category = category; if (privacy !== undefined) meta.privacy = privacy === 'me' ? 'me' : '';
    made.push(await lib.save(meta, pics)); }
  return made;
}

// ------------------------------------------------------------------ http
function serve(S) {
  // the libraries, opened when first used (a database that is down does not stop the others)
  let libs = new Map();
  const libOf = (n) => {
    const c = S.connections.find((x) => x.name === (n || S.main)) || S.connections.find((x) => x.name === S.main); if (!c) throw Object.assign(new Error('No such library.'), { code: 404 });
    if (!libs.has(c.name)) libs.set(c.name, library(c.name, specOf(c))); return libs.get(c.name);
  };
  const closeAll = async () => { const old = [...libs.values()]; libs = new Map(); for (const l of old) try { await l.db.close(); } catch (e) { /* gone */ } };
  const base = (req) => `http://${req.headers.host}`;
  // what the API returns for an item: its fields and a real link for each picture
  // a picture only for me (privacy 'me'): its links carry its own pass (not the key), so whoever was given the link can open that one picture
  const pass = (it) => crypto.createHmac('sha256', S.key || JSON.stringify(S.admin || 'craft')).update(String(it.id)).digest('hex').slice(0, 20), mine = (it) => !!it && it.privacy === 'me';
  const shown = (req, lib, it) => { if (!it) return null; const L = lib.name === S.main ? '' : encodeURIComponent(lib.name) + '/', nm = encodeURIComponent(it.name), links = {}, t = '?' + [`v=${String(it.changed || '').replace(/\D/g, '')}`, mine(it) ? 't=' + pass(it) : ''].filter(Boolean).join('&'); // (v: the time it last changed, so a changed picture has a new link and no browser shows an old copy)
    for (const k of Object.keys(it.files || {})) links[k] = `${base(req)}/clipart/${L}${nm}${k === 'png' || k === 'svg' ? '' : '.' + k}.${extOf(it.files[k])}${t}`;
    return { ...it, files: undefined, links, library: lib.name }; };
  const body = (req) => new Promise((ok, no) => { const c = []; let n = 0; req.on('data', (d) => { n += d.length; if (n > 200e6) { no(Object.assign(new Error('Too big.'), { code: 413 })); req.destroy(); } else c.push(d); }); req.on('end', () => ok(Buffer.concat(c))); req.on('error', no); });
  const send = (res, code, data, type = 'application/json; charset=utf-8', extra = {}) => { if (data && typeof data === 'object' && !Buffer.isBuffer(data) && (data.error || data.ok === false)) res.craftError = data.error; res.writeHead(code, { 'Content-Type': type, 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*', 'Access-Control-Allow-Methods': 'GET,POST,PATCH,PUT,DELETE,OPTIONS', 'Access-Control-Allow-Private-Network': 'true', ...extra }); res.end(Buffer.isBuffer(data) || typeof data === 'string' ? data : JSON.stringify(data)); };
  const local = (req) => ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress);
  // the admin's login, sent with each setup call as x-craft-login: base64("user:password")
  const loginOk = (req) => { if (!S.admin || !req.headers['x-craft-login']) return false; const t = Buffer.from(String(req.headers['x-craft-login']), 'base64').toString('utf8'), i = t.indexOf(':'); return i > 0 && checkLogin(S.admin, t.slice(0, i), t.slice(i + 1)); };
  const mayWrite = (req) => local(req) || req.headers['x-craft-key'] === S.key || loginOk(req);

  // what the server and its databases are, for the debug page (no passwords)
  const env = () => {
    let mysql2 = 'not installed (npm install mysql2)'; try { mysql2 = require('mysql2/package.json').version; } catch (e) { /* none */ }
    let sqlite = '?'; try { const { DatabaseSync } = require('node:sqlite'); const d = new DatabaseSync(':memory:'); sqlite = d.prepare('select sqlite_version() v').get().v; d.close(); } catch (e) { sqlite = 'not available: ' + e.message; }
    let writable = true; try { fs.accessSync(HERE, fs.constants.W_OK); } catch (e) { writable = false; }
    return { server: 'node', version: VERSION, node: process.version, platform: `${process.platform} ${os.release()}`, host: os.hostname(), folder: HERE, writable, settings: SETTINGS, mysql2, sqlite,
      port: S.port, share: S.share, main: S.main, admin: S.admin ? S.admin.user : '(not made yet)', started: STARTED, memoryMB: Math.round(process.memoryUsage().rss / 1048576),
      connections: S.connections.map((c) => ({ ...c, password: undefined, hasPassword: !!c.password, open: libs.has(c.name) })) };
  };
  const STARTED = new Date().toISOString();
  dlog('start', `server ${VERSION} on port ${S.port}${S.share ? ' (shared)' : ''}`, { node: process.version, libraries: S.connections.map((c) => `${c.name}: ${c.db}`) });

  return http.createServer(async (req, res) => {
    const u = new URL(req.url, 'http://x'), p = decodeURIComponent(u.pathname).split('/').filter(Boolean), Q = Object.fromEntries(u.searchParams), t0 = Date.now();
    if (p[1] !== 'debug') res.on('finish', () => dlog('http', `${req.method} ${u.pathname} → ${res.statusCode} (${Date.now() - t0} ms)`, { from: req.socket.remoteAddress, ...(res.craftError ? { error: res.craftError } : {}) }));
    try {
      if (req.method === 'OPTIONS') return send(res, 204, '');
      // the debug page and its log: the same people as the setup (this computer, or the admin login)
      if (p[0] === 'debug' && p.length === 1) return send(res, 200, fs.readFileSync(path.join(HERE, 'debug.html')), 'text/html; charset=utf-8', { 'Cache-Control': 'no-cache' });
      if (p[0] === 'api' && p[1] === 'debug') {
        if (!local(req) && !loginOk(req)) return send(res, 403, { error: 'The debug page needs the admin login.', login: true });
        if (req.method === 'GET') return send(res, 200, { env: env(), log: LOG.slice(-(+Q.n || 300)) });
        const j = JSON.parse((await body(req)).toString('utf8') || '{}');
        if (p[2] === 'clear') { LOG.length = 0; try { fs.writeFileSync(DEBUG_FILE, ''); } catch (e) { /* read-only */ } dlog('debug', 'log cleared'); return send(res, 200, { cleared: true }); }
        if (p[2] === 'note') { dlog('note', String(j.text || '').slice(0, 4000)); return send(res, 200, { noted: true }); }
        if (p[2] === 'client') { dlog('client', String(j.text || '').slice(0, 4000), j.extra); return send(res, 200, { noted: true }); }
        return send(res, 404, { error: 'Not found.' });
      }
      // the setup has its own login (below); everything else that changes the library needs this computer, the key or that login
      if (req.method !== 'GET' && req.method !== 'HEAD' && !(p[0] === 'api' && p[1] === 'setup') && !mayWrite(req)) return send(res, 403, { error: 'Only this computer, or a program with the key, can change the library.' });
      // pictures: /clipart/[library/]Name.png | Name.svg | Name.thumb.png | Name.anim.gif
      if (p[0] === 'clipart' && p.length >= 2) {
        const lib = p.length > 2 ? libOf(p[1]) : libOf(S.main), f = p[p.length - 1], m = f.match(/^(.*?)(?:\.(thumb|anim|orig|model))?\.([a-z0-9]+)$/i); if (!m) return send(res, 404, { error: 'No such picture.' });
        let it = (await lib.db.byName(m[1])) || (await lib.db.get(m[1])); const k = m[2] || (m[3].toLowerCase() === 'svg' ? 'svg' : 'png');
        if (mine(it) && !mayWrite(req) && String(u.searchParams.get('t') || '') !== pass(it)) it = null;
        const b = it && ((await lib.readFileAny(it, k)) || (k === 'thumb' && (await lib.readFileAny(it, 'png')))); if (!b) return send(res, 404, { error: 'No such picture.' });
        return send(res, 200, b, MIME[extOf((it.files[k] || it.files.png))] || 'application/octet-stream', { 'Cache-Control': 'no-cache' });
      }
      if (p[0] === 'setup' && p.length === 1) return send(res, 200, fs.readFileSync(path.join(HERE, 'setup.html')), 'text/html; charset=utf-8', { 'Cache-Control': 'no-cache' });
      // the setup page's calls: the connections (passwords are never sent back), test one, copy one library into another
      if (p[0] === 'api' && p[1] === 'setup') {
        // who may: this computer, or the admin's user ID and password (made the first time the page is opened)
        const j = req.method === 'GET' ? {} : JSON.parse((await body(req)).toString('utf8') || '{}');
        if (p[2] === 'admin' && req.method === 'POST') {
          if (S.admin && !local(req) && !loginOk(req)) return send(res, 403, { error: 'Log in first.' });
          const user = String(j.user || '').trim(); if (!user || String(j.password || '').length < 6) return send(res, 400, { error: 'Give a user ID and a password of at least 6 characters.' });
          S.admin = makeLogin(user, String(j.password)); if (!saveSettings(S)) return send(res, 500, { error: 'The settings could not be saved (is the server folder read-only?).' });
          return send(res, 200, { saved: true, user });
        }
        if (!S.admin && !local(req)) return send(res, 200, { needAdmin: true, server: 'node' });
        if (!local(req) && !loginOk(req)) return send(res, 403, { error: 'The user ID or password is not right.', login: true });
        const hide = (c) => ({ ...c, password: undefined, hasPassword: !!c.password });
        if (!p[2] && req.method === 'GET') return send(res, 200, { server: 'node', drivers: ['sqlite', 'mysql', 'json'], port: S.port, share: S.share, main: S.main, admin: S.admin ? S.admin.user : '', key: S.key, connections: S.connections.map(hide), file: SETTINGS });
        const withPassword = (c) => ({ ...c, password: c.password !== undefined ? c.password : (S.connections.find((x) => x.id === c.id) || {}).password || '' });
        if (!p[2] && req.method === 'PUT') {
          const list = (j.connections || []).map((c) => withPassword({ ...c, id: c.id || cid(), name: String(c.name || '').trim() }));
          const bad = list.find((c) => !/^[\w\- ]{1,40}$/.test(c.name)); if (bad) return send(res, 400, { error: `“${bad.name}” cannot be a library name: use letters, numbers, spaces, - and _ (up to 40).` });
          if (new Set(list.map((c) => c.name.toLowerCase())).size !== list.length) return send(res, 400, { error: 'Two libraries have the same name.' });
          if (!list.length) return send(res, 400, { error: 'Keep at least one library.' });
          const restart = (j.port && +j.port !== S.port) || (j.share !== undefined && !!j.share !== S.share);
          Object.assign(S, { connections: list, main: list.some((c) => c.name === j.main) ? j.main : list[0].name, port: +j.port || S.port, share: j.share !== undefined ? !!j.share : S.share });
          if (j.key) S.key = String(j.key);
          await closeAll(); if (!saveSettings(S)) return send(res, 500, { error: 'The settings could not be saved (is the server folder read-only?).' });
          dlog('setup', `saved: main ${S.main}`, { libraries: S.connections.map((c) => `${c.name}: ${c.db}${c.db === 'mysql' ? ` ${c.socket || `${c.host}:${c.port}`}/${c.database} as ${c.user}` : ` ${c.path || ''}`}`) });
          return send(res, 200, { saved: true, restart, main: S.main, connections: S.connections.map(hide) });
        }
        if (p[2] === 'test' && req.method === 'POST') {
          const c = withPassword(j.connection || {}); let l = null;
          const what = { name: c.name, db: c.db, host: c.host, port: c.port, database: c.database, user: c.user, socket: c.socket, path: c.path, hasPassword: !!c.password };
          try { l = library(c.name || 'test', specOf(c)); const r = await l.db.list({ limit: 1 }); dlog('test', `${c.name}: connected, ${r.total} items (${l.db.where})`, what); return send(res, 200, { ok: true, items: r.total, where: l.db.where, database: l.db.kind }); }
          catch (e) { dlog('test', `${c.name}: FAILED ${e.message || e}`, { ...what, code: e.code, errno: e.errno }); return send(res, 200, { ok: false, error: String(e.message || e) }); } finally { if (l) try { await l.db.close(); } catch (e) { /* gone */ } }
        }
        if (p[2] === 'filesdb' && req.method === 'POST') { const done = []; for (const c of S.connections) { if (c.db !== 'mysql') continue; try { done.push({ name: c.name, copied: await libOf(c.name).filesToDb() }); } catch (e) { done.push({ name: c.name, error: String(e.message || e) }); } } return send(res, 200, { libraries: done }); }
        if (p[2] === 'copy' && req.method === 'POST') {
          if (j.from === j.to) return send(res, 400, { error: 'Choose two different libraries.' });
          for (const w of ['from', 'to']) if (!S.connections.some((c) => c.name === j[w])) return send(res, 400, { error: `There is no library called “${j[w] || ''}” (save the libraries first).` });
          dlog('copy', `${j.from} → ${j.to}: starting`); const n = await copyLibrary(libOf(j.from), libOf(j.to), (m) => dlog('copy', m.trim())); dlog('copy', `${j.from} → ${j.to}: ${n} items copied`); return send(res, 200, { copied: n, from: j.from, to: j.to });
        }
        return send(res, 404, { error: 'Not found.' });
      }
      if (p[0] !== 'api') {
        if (!p.length) return send(res, 200, `<!doctype html><meta charset="utf-8"><title>Craft clip-art server</title><body style="font:16px system-ui;margin:2em;max-width:40em"><h1>Craft clip-art server</h1><p>It is running. Open ClipArtCraft and connect to <b>${base(req)}</b>, or see <a href="/api/info">/api/info</a>.</p>`, 'text/html; charset=utf-8');
        return send(res, 404, { error: 'Not found.' });
      }
      const lib = libOf(Q.library), db = lib.db;
      // where it can be reached from: this computer, and (when shared) the other computers on the network
      if (p[1] === 'info') { const ips = S.share ? Object.values(os.networkInterfaces()).flat().filter((i) => i && i.family === 'IPv4' && !i.internal).map((i) => i.address) : [];
        return send(res, 200, { server: 'Craft clip-art server', version: VERSION, api: 1, writable: mayWrite(req), main: S.main, libraries: S.connections.map((c) => ({ name: c.name, database: c.db })),
          reach: { kind: 'node', host: os.hostname(), port: S.port, shared: !!S.share, here: base(req), addresses: [`http://localhost:${S.port}`, ...ips.map((ip) => `http://${ip}:${S.port}`)] } }); }
      if (p[1] === 'categories') return send(res, 200, await db.categories(mayWrite(req)));
      if (p[1] === 'letters') return send(res, 200, await db.letters({ q: Q.q || '', category: Q.category, all: mayWrite(req), starts: Q.starts || '', depth: +Q.depth || 1 }));
      // a SQL copy of the library, pictures included (only this computer, or with the key)
      if (p[1] === 'export.sql') {
        if (!mayWrite(req)) return send(res, 403, { error: 'A copy of the database needs the key (on the server’s setup page).' });
        const sqlite = Q.dialect === 'sqlite'; res.writeHead(200, { 'Content-Type': 'application/sql; charset=utf-8', 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*', 'Access-Control-Expose-Headers': 'Content-Disposition', 'Content-Disposition': `attachment; filename="${slug(lib.name)} clip art${sqlite ? ' (SQLite)' : ''}.sql"` });
        for await (const s of sqlDump(lib, sqlite)) if (!res.write(s)) await new Promise((r) => res.once('drain', r));
        return res.end();
      }
      if (p[1] === 'export.zip') return send(res, 200, await exportZip(lib, { q: Q.q, category: Q.category, type: Q.type, all: mayWrite(req) }), 'application/zip', { 'Content-Disposition': `attachment; filename="${slug(lib.name)} clip art.zip"` });
      if (p[1] === 'import' && req.method === 'POST') { const made = await importEntries(lib, unzip(await body(req)), { category: Q.category, privacy: Q.privacy }); return send(res, 200, { added: made.length, items: made.map((it) => shown(req, lib, it)) }); }
      if (p[1] === 'items') {
        const id = p[2];
        if (!id && req.method === 'GET') { const r = await db.list({ q: Q.q || '', category: Q.category, type: Q.type, limit: Math.min(+Q.limit || 200, 5000), offset: +Q.offset || 0, all: mayWrite(req), since: Q.since || '', order: Q.order || '', starts: Q.starts || '', unsorted: !!Q.unsorted, meta: APP_OK.test(Q.meta || '') ? Q.meta : '' }); if (APP_OK.test(Q.meta || '')) { const M = await db.metaFor(r.items.map((it) => it.id), Q.meta); r.items.forEach((it) => { it.meta = { [Q.meta]: M[it.id] ?? null }; }); } const hidden = mayWrite(req) ? 0 : (await db.list({ limit: 1 })).total - (await db.list({ limit: 1, all: false })).total; return send(res, 200, { total: r.total, hidden, items: r.items.map((it) => shown(req, lib, it)) }); } // (hidden: pictures only for me, left out because the key was not sent)
        // POST: a new item (or PATCH an old one) as JSON; pictures inside as base64: { png: 'base64', pngExt: 'png', svg: '<svg…' }
        if ((!id && req.method === 'POST') || (id && req.method === 'PATCH')) {
          const j = JSON.parse((await body(req)).toString('utf8') || '{}'), pics = {};
          for (const k of FILE_KINDS) if (j[k] !== undefined) { pics[k] = j[k] === null ? null : k === 'svg' && !j.svgBase64 ? Buffer.from(j[k]) : Buffer.from(j[k], 'base64'); pics[k + 'Ext'] = j[k + 'Ext']; delete j[k]; }
          if (id && !(await db.get(id))) return send(res, 404, { error: 'No such item.' });
          const sv = shown(req, lib, await lib.save({ ...j, id: id || j.id }, pics)); sv.meta = await db.getMeta(sv.id); return send(res, id ? 200 : 201, sv);
        }
        if (id && p[3] && req.method === 'PUT') { const it = await db.get(id); if (!it) return send(res, 404, { error: 'No such item.' }); return send(res, 200, shown(req, lib, await lib.save({ id }, { [p[3]]: await body(req), [p[3] + 'Ext']: Q.ext || (p[3] === 'svg' ? 'svg' : 'png') }))); }
        if (id && req.method === 'GET') { let it = (await db.get(id)) || (await db.byName(id)); if (mine(it) && !mayWrite(req)) it = null; if (!it) return send(res, 404, { error: 'No such item.' }); const sv = shown(req, lib, it); sv.meta = await db.getMeta(it.id); return send(res, 200, sv); }
        if (id && req.method === 'DELETE') return (await lib.remove(id)) ? send(res, 200, { deleted: id }) : send(res, 404, { error: 'No such item.' });
      }
      send(res, 404, { error: 'Not found.' });
    } catch (e) { dlog('error', `${req.method} ${u.pathname}: ${(e && e.stack) || e}`); send(res, e.code >= 400 && e.code < 600 ? e.code : 500, { error: String(e.message || e) }); }
  });
}

// ------------------------------------------------------------------ command line
if (require.main === module) {
  const a = process.argv.slice(2);
  if (a[0] === 'copy') {
    if (a.length < 3) { console.log('node clipart-server.js copy FROM TO   (sqlite:folder, json:folder, mysql://user:pass@host/db?files=folder)'); process.exit(1); }
    // FROM and TO: a library's name from the settings, or a spec (sqlite:folder, json:folder, mysql://…)
    const S = settings(), lib = (x) => { const c = S.connections.find((k) => k.name === x); return library(c ? c.name : 'copy', c ? specOf(c) : x); };
    (async () => { const from = lib(a[1]), to = lib(a[2]); console.log(`Copying ${from.db.kind} ${from.db.where} → ${to.db.kind} ${to.db.where}`); const n = await copyLibrary(from, to); await from.db.close(); await to.db.close(); console.log(`Done: ${n} item${n === 1 ? '' : 's'}.`); })().catch((e) => { console.error(e.message); process.exit(1); });
  } else {
    // --port and --share are remembered, so the next start without them is the same
    const S = settings(); if (a.includes('--share')) S.share = true; const pi = a.indexOf('--port'); if (pi >= 0 && +a[pi + 1] > 0) S.port = +a[pi + 1];
    if (pi >= 0 || a.includes('--share')) saveSettings(S);
    const srv = serve(S); srv.listen(S.port, S.share ? '0.0.0.0' : '127.0.0.1', () => {
      // (MySQL/MariaDB libraries keep the picture files in the database too: any picture it has not got yet goes in now)
      setTimeout(async () => { for (const c of S.connections) if (c.db === 'mysql') { try { const l = library(c.name, specOf(c)), n = await l.filesToDb((m) => console.log(`  ${c.name}: pictures into the database: ${m}`)); if (n) console.log(`  ${c.name}: ${n} picture files copied into the database (every server on it has them now)`); dlog('files', `${c.name}: ${n} picture files copied into the database`); await l.db.close(); } catch (e) { console.log(`  ${c.name}: copying the pictures into the database failed: ${e.message}`); dlog('files', `${c.name}: FAILED ${e.message}`); } } }, 500);
      console.log(`Craft clip-art server ${VERSION}: http://localhost:${S.port}/`);
      for (const c of S.connections) console.log(`  library “${c.name}”${c.name === S.main ? ' (main)' : ''}: ${c.db === 'mysql' ? `MySQL/MariaDB ${c.host}:${c.port}/${c.database}` : `${c.db} ${c.path}`}`);
      console.log(`  set up the databases: http://localhost:${S.port}/setup${S.admin ? '' : ' (make the admin login there first)'}`);
      if (S.share) { const ips = Object.values(os.networkInterfaces()).flat().filter((i) => i && i.family === 'IPv4' && !i.internal).map((i) => i.address); console.log(`  shared on the network: ${ips.map((ip) => `http://${ip}:${S.port}/`).join(' ')}`); console.log('  other computers can look; to change the library they need the key (on the setup page) or the admin login'); }
      console.log('Close this window to stop it.');
    });
  }
}
module.exports = { serve, library, copyLibrary, openDb, uniqueName, exportZip, importEntries, zip, unzip };
