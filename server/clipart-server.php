<?php
/* The Craft clip-art server for a web host (Apache/Nginx + PHP 7.4 or newer with PDO): the same API as
   clipart-server.js, so the Craft apps can't tell them apart. Put this folder on the web server and open …/setup
   (or clipart-server.php/setup): make the admin login, then the databases (SQLite needs nothing; MySQL/MariaDB needs
   a host and login, and the database is made the first time). The settings are kept in clipart-settings.php, the same
   file the Node server uses. With .htaccess (Apache) the links are /clipart/Name.png; without it they still work as
   clipart-server.php/clipart/Name.png. Changes need the key (on the setup page; the apps ask for it once). */
declare(strict_types=1);
const VERSION = '1.0';
const APP_OK = '/^[a-z0-9][a-z0-9_-]{0,39}$/i';
const COLS = ['id', 'type', 'name', 'original', 'seen', 'matched', 'category', 'style', 'form', 'tags', 'description', 'kind', 'width', 'height', 'frames', 'colours', 'source', 'author', 'licence', 'hash', 'privacy', 'owner', 'sorted', 'added', 'changed', 'files'];
const FILE_KINDS = ['png', 'svg', 'anim', 'orig', 'thumb', 'model']; // model: a 3D mesh
// a thumbnail (at most 160 pixels, see-through kept) made from a picture, when this PHP has GD; else null
function make_thumb(string $b): ?string {
  if (!function_exists('imagecreatefromstring') || $b === '') return null; $im = @imagecreatefromstring($b); if (!$im) return null;
  $w = imagesx($im); $h = imagesy($im); $k = min(1, 160 / max($w, $h, 1)); $tw = max(1, (int) round($w * $k)); $th = max(1, (int) round($h * $k));
  $t = imagecreatetruecolor($tw, $th); imagealphablending($t, false); imagesavealpha($t, true); imagefill($t, 0, 0, imagecolorallocatealpha($t, 0, 0, 0, 127));
  imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $h); ob_start(); imagepng($t); $out = (string) ob_get_clean(); imagedestroy($im); imagedestroy($t); return $out !== '' ? $out : null;
}
const TYPES = ['clipart', 'model'];
// look-ups beside the picture (one small table of name + value, one link table: never a text list to filter on)
//   app    which apps use it (abdgcraft, presscraft …)     part  artwork, segment, corner, decoration, centre …
//   size   s, m, l (1 = s, 2 = m, 3 = l, as accents: light, mid, heavy)
//   art    svg-bw, svg-colour, svg-picture (a painting or photo-like drawing kept as SVG), image (PNG/JPG only)
//   stroke the pen or brush it is drawn with                set   the collection it came in
//   subject what it shows (network hardware, office, holidays, plants …): one field any app can browse by
//   marks  what it is made of / made for: seg, corner, deco, brush, stamp, math (the marks shown on every preview)
//   layers the four-layer code (docs/four-layers.md): which of Ground, Form, Ink, Light it holds, always in that order: g, f, i, fi, gfil …
const FACETS = ['app', 'part', 'size', 'art', 'stroke', 'set', 'subject', 'marks', 'layers'];
function facet_val(string $n, $v): string {
  $v = mb_strtolower(trim((string) $v));
  if ($n === 'size') $v = ['1' => 's', '2' => 'm', '3' => 'l', 'small' => 's', 'medium' => 'm', 'large' => 'l', 'light' => 's', 'mid' => 'm', 'heavy' => 'l'][$v] ?? $v;
  if ($n === 'art') $v = ['bw' => 'svg-bw', 'line' => 'svg-bw', 'line art' => 'svg-bw', 'colour' => 'svg-colour', 'color' => 'svg-colour', 'svg-color' => 'svg-colour', 'picture' => 'svg-picture', 'painting' => 'svg-picture', 'photo' => 'image', 'raster' => 'image', 'png' => 'image', 'jpg' => 'image'][$v] ?? $v;
  if ($n === 'subject') $v = ['network' => 'network hardware', 'networking' => 'network hardware', 'network devices' => 'network hardware', 'desk' => 'desk objects', 'holiday' => 'holidays'][$v] ?? $v;
  if ($n === 'marks') $v = ['segment' => 'seg', 'line' => 'seg', 'decoration' => 'deco', 'maths' => 'math', 'formula' => 'math'][$v] ?? $v;
  if ($n === 'part') $v = ['segments' => 'segment', 'line' => 'segment', 'lines' => 'segment', 'brushes' => 'brush', 'stamps' => 'stamp', 'corners' => 'corner', 'decorations' => 'decoration', 'centre piece' => 'centre', 'center' => 'centre', 'art' => 'artwork', 'textures' => 'texture', 'paper texture' => 'texture', 'surface' => 'texture', 'surfaces' => 'texture', 'picture' => 'artwork'][$v] ?? $v;
  if ($n === 'layers') { $w = preg_replace(['/ground/', '/form/', '/ink/', '/light/'], ['g', 'f', 'i', 'l'], $v); $o = ''; foreach (['g', 'f', 'i', 'l'] as $c) if (str_contains($w, $c)) $o .= $c; $v = $o; }   // (any spelling → the code in order)
  return mb_substr($v, 0, 120);
}
// the look-ups asked for in a query: ?part=segment,corner&size=m&art=svg-bw&app=abdgcraft (commas: any of these; names: all of them)
function facets_of_query(array $Q): array { $o = []; foreach (FACETS as $n) if (isset($Q[$n]) && (string) $Q[$n] !== '') { $vs = array_values(array_filter(array_map(fn ($v) => facet_val($n, $v), explode(',', (string) $Q[$n])), 'strlen')); if ($vs) $o[$n] = $vs; } return $o; }
const MIME = ['png' => 'image/png', 'svg' => 'image/svg+xml', 'gif' => 'image/gif', 'webp' => 'image/webp', 'apng' => 'image/apng', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'glb' => 'model/gltf-binary', 'gltf' => 'model/gltf+json', 'obj' => 'model/obj', 'stl' => 'model/stl', 'ply' => 'application/ply', '3mf' => 'model/3mf'];

// ------------------------------------------------------------------ settings: clipart-settings.php (shared with the Node server)
// A first line that stops PHP showing it, then JSON: { key, main, admin, connections: [{ id, name, db: 'sqlite'|'mysql',
// path, host, port, database, user, password, files }] }. The setup page edits it.
const SETTINGS = __DIR__ . '/clipart-settings.php';
function cid(): string { return 'k' . bin2hex(random_bytes(4)); }
// an old clipart-config.php library ['dsn' => …, 'user', 'password', 'files'] as a connection
function conn_from_dsn(string $name, array $l): array {
  $dsn = $l['dsn'] ?? '';
  if (stripos($dsn, 'mysql:') === 0) { $o = []; foreach (explode(';', substr($dsn, 6)) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[strtolower(trim($k))] = trim($v); }
    return ['id' => cid(), 'name' => $name, 'db' => 'mysql', 'host' => $o['host'] ?? '127.0.0.1', 'port' => (int) ($o['port'] ?? 3306), 'database' => $o['dbname'] ?? 'clipart', 'user' => $l['user'] ?? '', 'password' => $l['password'] ?? '', 'files' => $l['files'] ?? ''];
  }
  return ['id' => cid(), 'name' => $name, 'db' => 'sqlite', 'path' => dirname(substr($dsn, 7) ?: "libraries/$name/clipart.sqlite")];
}
function cfg(?array $set = null): array {
  static $c = null; if ($set !== null) return $c = $set; if ($c !== null) return $c;
  if (is_file(SETTINGS)) $c = json_decode(preg_replace('/^<\?php[^\n]*\n/', '', (string) file_get_contents(SETTINGS)), true);
  if (!$c) { // the old clipart-config.php, moved over once
    $old = is_file(__DIR__ . '/clipart-config.php') ? (require __DIR__ . '/clipart-config.php') : [];
    $c = ['key' => $old['key'] ?? '', 'connections' => array_map(fn ($n) => conn_from_dsn((string) $n, $old['libraries'][$n]), array_keys($old['libraries'] ?? []))];
    $c['main'] = $c['connections'][0]['name'] ?? 'main';
  }
  $c += ['key' => '', 'main' => '', 'connections' => [], 'admin' => null, 'port' => 8790, 'share' => false];
  if (!$c['connections']) $c['connections'][] = ['id' => cid(), 'name' => 'main', 'db' => 'sqlite', 'path' => 'libraries/main'];
  if (!in_array($c['main'], array_column($c['connections'], 'name'), true)) $c['main'] = $c['connections'][0]['name'];
  if ($c['key'] === '') { $c['key'] = bin2hex(random_bytes(12)); save_cfg($c); }
  return $c;
}
function save_cfg(array $c): bool { return @file_put_contents(SETTINGS, "<?php exit; ?>\n" . json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false; }
// the admin login: only a salted hash (PBKDF2-SHA256, the same as the Node server makes)
function make_login(string $user, string $password): array { $salt = bin2hex(random_bytes(16)); return ['user' => $user, 'salt' => $salt, 'rounds' => 100000, 'hash' => hash_pbkdf2('sha256', $password, $salt, 100000, 64)]; }
function check_login(?array $a, string $user, string $password): bool {
  if (!$a || strtolower($user) !== strtolower((string) $a['user'])) return false;
  return hash_equals((string) $a['hash'], hash_pbkdf2('sha256', $password, (string) $a['salt'], (int) ($a['rounds'] ?? 100000), 64));
}
function out(int $code, $data, string $type = 'application/json; charset=utf-8', array $extra = []): void {
  http_response_code($code);
  header('Content-Type: ' . $type); header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Headers: *');
  header('Access-Control-Allow-Methods: GET,POST,PATCH,PUT,DELETE,OPTIONS'); header('Access-Control-Allow-Private-Network: true');
  foreach ($extra as $k => $v) header("$k: $v");
  echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
}
function fail(int $code, string $msg): void { out($code, ['error' => $msg]); }
function uid(): string { return 'c' . base_convert((string) floor(microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(3)); }
function slug(string $s): string { $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s; $s = trim(preg_replace('/[^\w\- ]+/', '', $s)); return preg_replace('/\s+/', '_', $s) ?: 'item'; }
function ext_of(string $n): string { return preg_match('/\.([a-z0-9]+)$/i', $n, $m) ? strtolower($m[1]) : 'png'; }
function now(): string { return gmdate('Y-m-d\TH:i:s.v\Z'); }

// ------------------------------------------------------------------ a library: database (SQLite or MySQL/MariaDB) + its pictures
class Library {
  public string $name; public PDO $db; public string $files; public bool $mysql;
  public string $where = '';
  // $c: a connection from the settings (problems are thrown, so the setup page's Test can show them)
  function __construct(string $name, array $c) {
    $this->name = $name; $db = $c['db'] ?? 'sqlite'; $this->mysql = $db === 'mysql';
    $abs = fn (string $p): string => preg_match('#^(/|[A-Za-z]:)#', $p) ? $p : __DIR__ . '/' . $p;
    if ($db === 'json') throw new RuntimeException('The PHP server keeps libraries in SQLite or MySQL/MariaDB (a JSON folder is for export and import).');
    if ($this->mysql) {
      $dbname = trim((string) ($c['database'] ?? '')) ?: 'clipart'; $host = trim((string) ($c['host'] ?? '')) ?: '127.0.0.1'; $port = (int) ($c['port'] ?? 3306) ?: 3306;
      // through the socket file the login is user@localhost (on a QNAP only root@localhost may do everything)
      $socket = trim((string) ($c['socket'] ?? ''));
      $dsn = $socket !== '' ? "mysql:unix_socket=$socket;dbname=$dbname;charset=utf8mb4" : "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4";
      $files = $abs(trim((string) ($c['files'] ?? '')) ?: "libraries/$name/files"); $this->where = $socket !== '' ? "$socket/$dbname" : "$host:$port/$dbname";
    } else {
      if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('This PHP has no SQLite (pdo_sqlite); use MySQL/MariaDB.');
      $dir = $abs(trim((string) ($c['path'] ?? '')) ?: "libraries/$name"); @mkdir($dir, 0775, true); $dsn = "sqlite:$dir/clipart.sqlite"; $files = "$dir/files"; $this->where = $dir;
    }
    $this->files = $files; @mkdir($this->files, 0775, true);
    if (!is_dir($this->files) || !is_writable($this->files)) throw new RuntimeException("The pictures folder {$this->files} cannot be made or written (the web server needs write access to the server folder).");
    $o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $user = $this->mysql ? (string) ($c['user'] ?? '') : null; $pass = $this->mysql ? (string) ($c['password'] ?? '') : null;
    try { $this->db = new PDO($dsn, $user, $pass, $o); }
    catch (PDOException $e) {
      // the first time: MySQL/MariaDB has no such database yet (1049), so it is made, then opened
      $code = (int) ($e->errorInfo[1] ?? 0);
      if ($this->mysql && $code === 1044) throw new RuntimeException("This login may not use the database “{$dbname}” (it may not exist yet, and this login may not make it). Make it in phpMyAdmin and give this login all rights on it, or use a login that may create databases.");
      if ($this->mysql && $code === 1045) throw new RuntimeException('MySQL/MariaDB did not accept that user ID and password.');
      if ($this->mysql && $code === 2002) throw new RuntimeException($socket !== '' ? "There is no MariaDB socket at {$socket} (over SSH, ls /var/run/*.sock /tmp/*.sock shows where it is)." : "Nothing answered at {$this->where} (is the host and port right? the QNAP's MariaDB 10 is usually port 3307).");
      if (!$this->mysql || $code !== 1049) throw new RuntimeException('The library database could not be opened: ' . $e->getMessage());
      try {
        $server = new PDO(preg_replace('/dbname=[^;]*;?/i', '', $dsn), $user, $pass, $o);
        $server->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $dbname) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->db = new PDO($dsn, $user, $pass, $o);
      } catch (Throwable $e2) { throw new RuntimeException("The database “{$dbname}” does not exist yet, and this login may not make it (" . $e2->getMessage() . '). Make it in phpMyAdmin, or use a login that may create databases.'); }
    }
    $big = $this->mysql ? 'MEDIUMTEXT' : 'TEXT';
    $this->db->exec("CREATE TABLE IF NOT EXISTS items (id VARCHAR(40) PRIMARY KEY, type VARCHAR(20), name VARCHAR(200) NOT NULL, original VARCHAR(200), seen VARCHAR(200), matched VARCHAR(200), category VARCHAR(200), style VARCHAR(40), form VARCHAR(40), tags $big, description $big,
      kind VARCHAR(20), width INTEGER, height INTEGER, frames INTEGER, colours INTEGER, source VARCHAR(500), author VARCHAR(200), licence VARCHAR(200),
      hash VARCHAR(64), privacy VARCHAR(60), owner VARCHAR(60), sorted VARCHAR(120), added VARCHAR(40), changed VARCHAR(40), files $big)" . ($this->mysql ? ' CHARACTER SET utf8mb4' : ''));
    if ($this->mysql) $this->db->exec('CREATE TABLE IF NOT EXISTS files (item VARCHAR(40) NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(250), data LONGBLOB, PRIMARY KEY (item, kind))');
    // what apps know about an item (ABDCraft: its anchors, repeat unit, margins, merge zones …): one row per item per app
    $this->db->exec("CREATE TABLE IF NOT EXISTS item_meta (item VARCHAR(40) NOT NULL, app VARCHAR(40) NOT NULL, data $big, changed VARCHAR(40), PRIMARY KEY (item, app))" . ($this->mysql ? ' CHARACTER SET utf8mb4' : ''));
    // look-ups (FACETS): the name + value pairs once, and which item has which
    $this->db->exec('CREATE TABLE IF NOT EXISTS facet (id INTEGER PRIMARY KEY ' . ($this->mysql ? 'AUTO_INCREMENT' : 'AUTOINCREMENT') . ', name VARCHAR(30) NOT NULL, value VARCHAR(120) NOT NULL, UNIQUE (name, value))' . ($this->mysql ? ' CHARACTER SET utf8mb4' : ''));
    $this->db->exec('CREATE TABLE IF NOT EXISTS item_facet (item VARCHAR(40) NOT NULL, facet INTEGER NOT NULL, PRIMARY KEY (item, facet)' . ($this->mysql ? ', KEY by_facet (facet)) CHARACTER SET utf8mb4' : ')'));
    if (!$this->mysql) $this->db->exec('CREATE INDEX IF NOT EXISTS item_facet_by_facet ON item_facet (facet)');
    // item_meta.item compared with items.id in the same collation (else MySQL refuses: "Illegal mix of collations")
    if ($this->mysql) { try { $c = $this->db->query("SELECT TABLE_NAME t, COLLATION_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'items' AND COLUMN_NAME = 'id') OR (TABLE_NAME = 'item_meta' AND COLUMN_NAME = 'item'))")->fetchAll(PDO::FETCH_KEY_PAIR);
      if (!empty($c['items']) && ($c['item_meta'] ?? '') !== $c['items'] && preg_match('/^[a-z0-9_]+$/i', $c['items'])) { $cs = explode('_', $c['items'])[0]; $this->db->exec("ALTER TABLE item_meta CONVERT TO CHARACTER SET $cs COLLATE {$c['items']}"); } } catch (Throwable $e) { /* left as it is */ } }
    // columns added since the first version: an older database gets them now
    foreach (['type VARCHAR(20)', 'style VARCHAR(40)', 'form VARCHAR(40)', 'original VARCHAR(200)', 'seen VARCHAR(200)', 'matched VARCHAR(200)', 'privacy VARCHAR(60)', 'owner VARCHAR(60)', 'sorted VARCHAR(120)'] as $c) try { $this->db->exec("ALTER TABLE items ADD COLUMN $c"); } catch (Throwable $e) { /* has it */ }
    if ($this->mysql) { try { $this->db->exec('ALTER TABLE items MODIFY privacy VARCHAR(60)'); } catch (Throwable $e) { /* already */ } }
  }
  // who is looking (null: they see everything). Otherwise: pictures for everyone, their own 'me' ones, their companies' and locations'
  public $viewer = null;
  function see(): array { $v = $this->viewer; if (!$v) return ["COALESCE(privacy, '') = ''", []]; $g = $v['groups'] ?? [];
    return ["(COALESCE(privacy, '') = '' OR (privacy = 'me' AND owner = ?)" . ($g ? ' OR privacy IN (' . implode(',', array_fill(0, count($g), '?')) . ')' : '') . ')', array_merge([(string) ($v['owner'] ?? '')], $g)]; }
  private function q(string $sql, array $a = []): array { $s = $this->db->prepare($sql); $s->execute($a); return $s->fetchAll(); }
  private function row(?array $r): ?array { if (!$r) return null; $r['tags'] = array_values(array_filter(array_map('trim', explode(',', (string) $r['tags'])), 'strlen')); $r['files'] = json_decode($r['files'] ?: '{}', true) ?: []; foreach (['width', 'height', 'frames', 'colours'] as $k) if ($r[$k] !== null) $r[$k] = (int) $r[$k]; return $r; }
  private function nocase(): string { return $this->mysql ? '' : ' COLLATE NOCASE'; }
  // (starts: names beginning with these letters, or '0-9' (a digit) or '#' (neither a letter nor a digit): the A–Z bar)
  // (unsorted: only the pictures no AI has sorted yet: what the maintenance tool asks for)
  public array $hashq = [];   // ?hash=a,b: items whose hash is one of these (the same picture, a book’s fingerprint): find a twin from any app
  public array $facetq = [];   // look-ups of the current query (facets_of_query): every list, count and A–Z bar uses them
  function filter(string $text, ?string $cat, ?string $type = null, bool $everyone = true, ?string $since = null, string $starts = '', bool $unsorted = false, string $meta = ''): array {
    $w = []; $a = []; if ($unsorted) $w[] = "COALESCE(sorted, '') = ''"; if ($meta !== '') { $w[] = $this->mysql ? 'EXISTS (SELECT 1 FROM item_meta m WHERE BINARY m.app = BINARY ? AND BINARY m.item = BINARY items.id)' : 'id IN (SELECT item FROM item_meta WHERE app = ?)'; $a[] = $meta; } // (as bytes on MySQL: the two tables may have different collations)
    if ($starts === '0-9') $w[] = "(SUBSTR(name, 1, 1) BETWEEN '0' AND '9')"; elseif ($starts === '#') $w[] = "NOT (UPPER(SUBSTR(name, 1, 1)) BETWEEN 'A' AND 'Z' OR SUBSTR(name, 1, 1) BETWEEN '0' AND '9')"; elseif ($starts !== '') { $w[] = "LOWER(name) LIKE ? ESCAPE '!'"; $a[] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($starts)) . '%'; } if (!$everyone) { [$sw, $sa] = $this->see(); $w[] = $sw; array_push($a, ...$sa); } if ($since) { $w[] = 'changed > ?'; $a[] = $since; } if ($type) { $w[] = "COALESCE(type, 'clipart') = ?"; $a[] = $type; } $all = $this->mysql ? "CONCAT_WS(' ', name, original, seen, matched, tags, category, style, form, description)" : "(COALESCE(name,'') || ' ' || COALESCE(original,'') || ' ' || COALESCE(seen,'') || ' ' || COALESCE(matched,'') || ' ' || COALESCE(tags,'') || ' ' || COALESCE(category,'') || ' ' || COALESCE(style,'') || ' ' || COALESCE(form,'') || ' ' || COALESCE(description,''))";
    foreach (preg_split('/\s+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) { $w[] = "LOWER($all) LIKE ?"; $a[] = "%$word%"; }
    if ($cat !== null) { $w[] = "COALESCE(category, '') = ?"; $a[] = $cat; }
    if ($this->hashq) { $w[] = 'LOWER(COALESCE(hash, \'\')) IN (' . implode(',', array_fill(0, count($this->hashq), '?')) . ')'; array_push($a, ...$this->hashq); }
    foreach ($this->facetq as $n => $vs) { $w[] = ($this->mysql ? 'EXISTS (SELECT 1 FROM item_facet x JOIN facet f ON f.id = x.facet WHERE BINARY x.item = BINARY items.id AND ' : 'id IN (SELECT x.item FROM item_facet x JOIN facet f ON f.id = x.facet WHERE ') . 'f.name = ? AND f.value IN (' . implode(',', array_fill(0, count($vs), '?')) . '))'; $a[] = $n; array_push($a, ...$vs); }
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $a];
  }
  // sort orders (?order=): '' or name A–Z · name-desc Z–A · newest · oldest · changed (paging order) · category (then name) · size (largest first)
  function order_by(string $o): string { $n = "name{$this->nocase()}";
    return ['changed' => 'changed, id', 'newest' => 'added DESC, id', 'oldest' => 'added, id', 'name-desc' => "$n DESC", 'category' => "COALESCE(category, ''){$this->nocase()}, $n", 'size' => 'COALESCE(width, 0) * COALESCE(height, 0) DESC, ' . $n][$o] ?? $n; }
  // (order 'changed': the order they were added or changed, new ones at the end: a reader paging through while pictures are
  // being added misses none; else by name)
  function list(string $text = '', ?string $cat = null, int $limit = 200, int $offset = 0, ?string $type = null, bool $all = true, ?string $since = null, string $order = '', string $starts = '', bool $unsorted = false, string $meta = ''): array {
    [$w, $a] = $this->filter($text, $cat, $type, $all, $since, $starts, $unsorted, $meta);
    return ['total' => (int) $this->q("SELECT COUNT(*) n FROM items $w", $a)[0]['n'], 'items' => $this->with_facets(array_map([$this, 'row'], $this->q("SELECT * FROM items $w ORDER BY " . $this->order_by($order) . " LIMIT $limit OFFSET $offset", $a)))];
  }
  // app meta: { app: data } for one item; one app's data for many items; set (null removes)
  function get_meta(string $id): array { $o = []; foreach ($this->q('SELECT app, data FROM item_meta WHERE item = ?', [$id]) as $r) $o[$r['app']] = json_decode((string) $r['data'], true); return $o; }
  function meta_for(array $ids, string $app): array { if (!$ids) return []; $o = []; foreach ($this->q('SELECT item, data FROM item_meta WHERE app = ? AND item IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$app], $ids)) as $r) $o[$r['item']] = json_decode((string) $r['data'], true); return $o; }
  function put_meta(string $id, string $app, $data): void {
    if (!preg_match(APP_OK, $app)) fail(400, 'An app name in meta is letters, digits, - and _ (up to 40).');
    if ($data === null) { $this->q('DELETE FROM item_meta WHERE item = ? AND app = ?', [$id, $app]); return; }
    $j = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); if (strlen($j) > 2000000) fail(413, "The $app meta is too big (2 MB at most).");
    $this->q(($this->mysql ? 'REPLACE' : 'INSERT OR REPLACE') . ' INTO item_meta (item, app, data, changed) VALUES (?, ?, ?, ?)', [$id, $app, $j, now()]);
  }
  function get(string $id): ?array { $r = $this->row($this->q('SELECT * FROM items WHERE id = ?', [$id])[0] ?? null); return $r ? $this->with_facets([$r])[0] : null; }
  // look-ups: { name: [values] } for items; set some names for one item (the names given are replaced, others kept); counts
  function with_facets(array $items): array { if (!$items) return $items; $ids = array_column($items, 'id'); $F = [];
    foreach ($this->q('SELECT x.item, f.name, f.value FROM item_facet x JOIN facet f ON f.id = x.facet WHERE x.item IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY f.name, f.value', $ids) as $r) $F[$r['item']][$r['name']][] = $r['value'];
    foreach ($items as &$it) $it['facets'] = (object) ($F[$it['id']] ?? []); return $items; }
  function all_facets(): array { return $this->q('SELECT id, name, value FROM facet ORDER BY id'); }
  function facet_id(string $n, string $v): int { $r = $this->q('SELECT id FROM facet WHERE name = ? AND value = ?', [$n, $v]); if ($r) return (int) $r[0]['id']; $this->q('INSERT INTO facet (name, value) VALUES (?, ?)', [$n, $v]); return (int) $this->db->lastInsertId(); }
  function put_facets(string $id, array $F): void {
    foreach ($F as $n => $vs) { if (!in_array($n, FACETS, true)) fail(400, 'Look-ups are ' . implode(', ', FACETS) . '.');
      $this->q('DELETE FROM item_facet WHERE item = ? AND facet IN (SELECT id FROM facet WHERE name = ?)', [$id, $n]);
      foreach (array_unique(array_filter(array_map(fn ($v) => facet_val($n, $v), is_array($vs) ? $vs : [$vs]), 'strlen')) as $v) $this->q(($this->mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO item_facet (item, facet) VALUES (?, ?)', [$id, $this->facet_id($n, $v)]); } }
  // what kind of art it is, when the sender did not say: from its files and colours (exceptions are set by hand)
  function guess_art(array $it): ?string { $f = $it['files'] ?? []; if (!empty($f['svg'])) return (isset($it['colours']) && $it['colours'] !== null && (int) $it['colours'] <= 2) || preg_match('/line art|black and white|\bbw\b/i', (string) ($it['form'] ?? '') . ' ' . (string) ($it['style'] ?? '')) ? 'svg-bw' : 'svg-colour'; return !empty($f['png']) || !empty($f['jpg']) ? 'image' : null; }
  // (MySQL: the ids compared as bytes, as EXISTS: the tables may have different collations, and MariaDB 11 loses BINARY inside IN (subquery))
  function facet_counts(string $text, ?string $cat, bool $all): array { [$w, $a] = $this->filter($text, $cat, null, $all);
    return array_map(fn ($r) => ['name' => $r['name'], 'value' => $r['value'], 'n' => (int) $r['n']], $this->q('SELECT f.name, f.value, COUNT(*) n FROM item_facet x JOIN facet f ON f.id = x.facet WHERE ' . ($this->mysql ? 'EXISTS (SELECT 1 FROM items WHERE BINARY items.id = BINARY x.item' . ($w ? ' AND (' . substr($w, 6) . ')' : '') . ')' : 'x.item IN (SELECT id FROM items ' . $w . ')') . ' GROUP BY f.name, f.value ORDER BY f.name, f.value', $a)); }
  function by_name(string $n): ?array { return $this->row($this->q("SELECT * FROM items WHERE name = ?{$this->nocase()}", [$n])[0] ?? null); }
  // how many names begin with each letter (depth 1), or with each first three letters (depth 3): the A–Z bar
  function letters(string $text, ?string $cat, bool $all, string $starts, int $depth): array { [$w, $a] = $this->filter($text, $cat, null, $all, null, $starts); $e = $depth >= 3 ? 'LOWER(SUBSTR(name, 1, 3))' : 'UPPER(SUBSTR(name, 1, 1))'; return array_map(fn ($r) => ['k' => (string) $r['k'], 'n' => (int) $r['n']], $this->q("SELECT $e k, COUNT(*) n FROM items $w GROUP BY $e ORDER BY $e", $a)); }
  function categories(bool $all = true): array { return array_map(fn ($r) => ['category' => $r['category'], 'n' => (int) $r['n']], $this->q("SELECT COALESCE(category, '') category, COUNT(*) n FROM items " . ($all ? '' : 'WHERE ' . $this->see()[0] . ' ') . "GROUP BY COALESCE(category, '') ORDER BY category", $all ? [] : $this->see()[1])); }
  // names stay unique: a name already used gets _002, _003… (the first one keeps its plain name)
  function unique_name(string $name, string $id): string {
    $name = trim($name) ?: 'Untitled'; $base = preg_replace('/_\d{3,}$/', '', $name);
    $taken = []; foreach ($this->q("SELECT id, name FROM items WHERE name = ?{$this->nocase()} OR name LIKE ? ESCAPE '!'", [$base, str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $base) . '!_%']) as $r) if ($r['id'] !== $id) $taken[mb_strtolower($r['name'])] = 1;
    if (!isset($taken[mb_strtolower($name)])) return $name;
    for ($n = 2; ; $n++) { $t = $base . '_' . str_pad((string) $n, 3, '0', STR_PAD_LEFT); if (!isset($taken[mb_strtolower($t)])) return $t; }
  }
  function read_file(array $it, string $k): ?string {
    $f = $it['files'][$k] ?? null; if (!$f) return null; $p = $this->files . '/' . $f; $have = is_file($p);
    // a folder copy older than the item's last change: another server on this database changed it, so the database's is newer
    $stale = $have && $this->mysql && !empty($it['changed']) && filemtime($p) < strtotime((string) $it['changed']) - 2;
    if ($have && !$stale) return file_get_contents($p);
    // sent through another server on this database: from the database, then kept in the folder
    if (!$this->mysql) return null; $r = $this->q('SELECT data FROM files WHERE item = ? AND kind = ?', [$it['id'], $k])[0] ?? null; if (!$r) return $have ? file_get_contents($p) : null;
    @file_put_contents($this->files . '/' . $f, $r['data']); return $r['data'];
  }
  // every picture file in the folder that the database has not got yet, copied into it
  /* PNG check: every picture should have a PNG (the apps use it; thumbnails come from it). Lists the ones with none, and the
     ones whose PNG is listed but whose data is nowhere (neither in the folder nor in the database: a save that was cut off) */
  function png_check(): array {
    $inDb = []; if ($this->mysql) foreach ($this->q("SELECT item FROM files WHERE kind = 'png' AND data IS NOT NULL AND LENGTH(data) > 0") as $r) $inDb[$r['item']] = 1;
    $has = function (array $f, string $k, string $id) use (&$inDb): bool { if (empty($f[$k])) return false; if ($k === 'png' && isset($inDb[$id])) return true; if (is_file($this->files . '/' . $f[$k])) return true; return $this->mysql && (bool) ($this->q('SELECT 1 x FROM files WHERE item = ? AND kind = ? AND LENGTH(data) > 0', [$id, $k])[0] ?? null); };
    $out = []; $total = 0;
    foreach ($this->q('SELECT id, name, files, changed FROM items') as $r) {
      $total++; $f = json_decode($r['files'] ?: '{}', true) ?: [];
      if (!empty($f['png']) && $has($f, 'png', $r['id'])) continue;
      $out[] = ['id' => $r['id'], 'name' => $r['name'], 'why' => empty($f['png']) ? 'none' : 'lost', 'changed' => $r['changed'], 'from' => array_values(array_filter(['svg', 'orig', 'anim'], fn ($k) => $has($f, $k, $r['id'])))];
    }
    return ['total' => $total, 'missing' => $out];
  }
  function files_to_db(): int {
    if (!$this->mysql) return 0; $have = []; foreach ($this->q('SELECT item, kind FROM files') as $r) $have[$r['item'] . '|' . $r['kind']] = 1; $n = 0;
    for ($off = 0; ; $off += 500) { $r = $this->list('', null, 500, $off); if (!$r['items']) break;
      foreach ($r['items'] as $it) foreach ($it['files'] as $k => $f) { if (isset($have[$it['id'] . '|' . $k]) || !is_file($this->files . '/' . $f)) continue; $this->q('REPLACE INTO files (item, kind, name, data) VALUES (?, ?, ?, ?)', [$it['id'], $k, $f, file_get_contents($this->files . '/' . $f)]); $n++; }
      if ($off + count($r['items']) >= $r['total']) break; }
    return $n;
  }
  // add or change an item: fields and/or pictures ['png' => bytes, 'pngExt' => 'png', …]
  function save(array $meta, array $pics = []): array {
    if (isset($meta['type']) && !in_array($meta['type'], TYPES, true)) fail(400, 'The type is ' . implode(' or ', TYPES) . '.');
    $old = !empty($meta['id']) ? $this->get($meta['id']) : null; $t = now();
    $it = $old ?: ['id' => $meta['id'] ?? uid(), 'type' => 'clipart', 'added' => $t, 'files' => []];
    foreach (COLS as $c) if (!in_array($c, ['id', 'files', 'added', 'changed'], true) && array_key_exists($c, $meta)) $it[$c] = $meta[$c];
    foreach (['width', 'height', 'frames', 'colours'] as $c) if (isset($it[$c]) && !is_numeric($it[$c])) $it[$c] = null; // ('' is not a number: MySQL refuses it)
    $it['changed'] = $t;
    if (!$old || (isset($meta['name']) && $meta['name'] !== $old['name'])) $it['name'] = $this->unique_name((string) ($meta['name'] ?? ($old['name'] ?? 'Untitled')), $it['id']);
    // the picture changed without a new thumbnail: one made here (GD), else the old one dropped (the picture is shown instead)
    if ((array_key_exists('png', $pics) || array_key_exists('svg', $pics)) && !array_key_exists('thumb', $pics) && ($old || !empty($pics['png']))) { $pics['thumb'] = isset($pics['png']) ? make_thumb((string) $pics['png']) : null; $pics['thumbExt'] = 'png'; }
    foreach (FILE_KINDS as $k) if (array_key_exists($k, $pics)) {
      if (!empty($it['files'][$k])) @unlink($this->files . '/' . $it['files'][$k]);
      if ($pics[$k] === null) { unset($it['files'][$k]); if ($this->mysql) $this->q('DELETE FROM files WHERE item = ? AND kind = ?', [$it['id'], $k]); continue; }
      $it['files'][$k] = $it['id'] . ".$k." . preg_replace('/[^a-z0-9]/', '', strtolower($pics[$k . 'Ext'] ?? ($k === 'svg' ? 'svg' : 'png')));
      file_put_contents($this->files . '/' . $it['files'][$k], $pics[$k]);
      if ($this->mysql) $this->q('REPLACE INTO files (item, kind, name, data) VALUES (?, ?, ?, ?)', [$it['id'], $k, $it['files'][$k], $pics[$k]]);
    }
    $r = []; foreach (COLS as $c) $r[] = $c === 'tags' ? (is_array($it['tags'] ?? null) ? implode(', ', $it['tags']) : ($it['tags'] ?? '')) : ($c === 'files' ? json_encode((object) $it['files']) : ($it[$c] ?? null));
    $this->q(($this->mysql ? 'REPLACE' : 'INSERT OR REPLACE') . ' INTO items (' . implode(',', COLS) . ') VALUES (' . implode(',', array_fill(0, count(COLS), '?')) . ')', $r);
    if (isset($meta['meta']) && is_array($meta['meta'])) foreach ($meta['meta'] as $app => $data) $this->put_meta($it['id'], (string) $app, $data);
    $F = isset($meta['facets']) && (is_array($meta['facets']) || is_object($meta['facets'])) ? (array) $meta['facets'] : [];   // (an object when copied from another library)
    if (!isset($F['art']) && (!$old || array_key_exists('svg', $pics) || array_key_exists('png', $pics)) && !$this->q('SELECT 1 FROM item_facet x JOIN facet f ON f.id = x.facet WHERE x.item = ? AND f.name = ?', [$it['id'], 'art'])) { $g = $this->guess_art($it); if ($g) $F['art'] = $g; }
    if ($F) $this->put_facets($it['id'], $F);
    return $this->get($it['id']);
  }
  function remove(string $id): bool { $it = $this->get($id); if (!$it) return false; foreach ($it['files'] as $f) @unlink($this->files . '/' . $f); if ($this->mysql) $this->q('DELETE FROM files WHERE item = ?', [$id]); $this->q('DELETE FROM item_meta WHERE item = ?', [$id]); $this->q('DELETE FROM item_facet WHERE item = ?', [$id]); $this->q('DELETE FROM items WHERE id = ?', [$id]); return true; }
}

// ------------------------------------------------------------------ http
$C = cfg();
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
// where this server lives: …/clipart-server.php/api/… (no rewriting), the folder (Apache with .htaccess), or PHP's
// own test server (php -S host:port clipart-server.php), where every request comes here
$self = '/' . basename(__FILE__); $script = $_SERVER['SCRIPT_NAME'] ?? '';
if (($i = strpos($uri, $self)) !== false) { $prefix = substr($uri, 0, $i + strlen($self)); $rest = substr($uri, $i + strlen($self)); }
elseif (substr($script, -strlen($self)) === $self) { $prefix = rtrim(str_replace('\\', '/', dirname($script)), '/'); $rest = substr($uri, strlen($prefix)); }
elseif (preg_match('#^(.*?)(/(?:api|clipart)(?:/.*)?|/setup/?)$#', $uri, $m)) { $prefix = $m[1]; $rest = $m[2]; }
else { $prefix = rtrim($uri, '/'); $rest = ''; }
$base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $prefix;
$p = array_values(array_filter(array_map('rawurldecode', explode('/', $rest)), 'strlen'));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET'; $Q = $_GET;
$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$key = $_SERVER['HTTP_X_CRAFT_KEY'] ?? '';
// the admin's login, sent with each setup call as x-craft-login: base64("user:password")
$login_ok = (function () use ($C): bool { $t = base64_decode((string) ($_SERVER['HTTP_X_CRAFT_LOGIN'] ?? ''), true); if (!$t || ($i = strpos($t, ':')) === false) return false; return check_login($C['admin'], substr($t, 0, $i), substr($t, $i + 1)); })();
$key_ok = $local || ($C['key'] !== '' && hash_equals((string) $C['key'], $key)) || $login_ok;
// ---- the Craft login (AccountCraft, on this web server): asked once a minute per login; only the login's hash is kept
function acct_url(string $prefix): string { $i = strpos($prefix, '/clipartcraft/'); return ($i !== false ? substr($prefix, 0, $i) : '') . '/accountcraft/account.php'; }
function acct_get(string $tok, string $url, string $path) {
  $full = 'http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? 80) . $url;
  $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 4, 'ignore_errors' => true, 'header' => "x-craft-token: $tok\r\nHost: " . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "\r\n"]]);
  return json_decode((string) @file_get_contents("$full/api/$path", false, $ctx), true);
}
function acct_who(string $tok, string $url): ?array {
  if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
  $dir = __DIR__ . '/data'; $f = "$dir/acct-" . hash('sha256', $tok) . '.json';
  if (is_file($f) && filemtime($f) > time() - 60) { $u = json_decode((string) file_get_contents($f), true); return is_array($u) && $u ? $u : null; }
  $me = acct_get($tok, $url, 'me'); $u = is_array($me) && isset($me['user']['id']) && ($me['user']['status'] ?? '') === 'active' ? $me['user'] : null;
  if ($u) { $l = acct_get($tok, $url, 'locations'); $g = []; foreach ((array) ($l['locations'] ?? []) as $x) { $g[] = 'loc:' . $x['id']; if (!empty($x['company'])) $g[] = 'co:' . $x['company']; } $u['groups'] = array_values(array_unique($g)); }
  if (!is_dir($dir)) @mkdir($dir, 0775, true); if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "Require all denied
"); @file_put_contents($f, json_encode($u ?: false));
  if (mt_rand(1, 50) === 1) foreach ((array) glob("$dir/acct-*.json") as $g) if (filemtime($g) < time() - 3600) @unlink($g);
  return $u;
}
$acct = acct_who((string) ($_SERVER['HTTP_X_CRAFT_TOKEN'] ?? ''), acct_url($prefix));
// a key issued for a purpose (AccountCraft › App keys: ck-…, sent as x-craft-key): the right it gives here, asked once a minute per key
function issued_key(string $k, string $url): ?array {
  if (!preg_match('/^ck-[a-f0-9]{32}$/', $k)) return null;
  $dir = __DIR__ . '/data'; $f = "$dir/akey-" . hash('sha256', $k) . '.json';
  if (is_file($f) && filemtime($f) > time() - 60) { $u = json_decode((string) file_get_contents($f), true); return is_array($u) && $u ? $u : null; }
  $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 4, 'ignore_errors' => true, 'header' => "x-craft-appkey: $k

Host: " . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "

"]]);
  $r = json_decode((string) @file_get_contents('http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? 80) . "$url/api/appkeys/check?app=clipartcraft", false, $ctx), true);
  $u = is_array($r) && !empty($r['ok']) ? ['name' => (string) $r['name'], 'right' => (string) $r['right']] : null;
  if (!is_dir($dir)) @mkdir($dir, 0775, true); if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "Require all denied
"); @file_put_contents($f, json_encode($u ?: false));
  return $u;
}
$issued = !$key_ok && $key !== '' ? issued_key($key, acct_url($prefix)) : null;
// rights here: the main site admin is admin; others as AccountCraft says (People › Apps…): look, add, editor, admin
$arole = null;
if ($acct) { $apps = $acct['apps'] ?? null; if (($acct['role'] ?? '') === 'owner') $arole = 'admin'; elseif ($apps === null || in_array('clipartcraft', (array) $apps, true)) { $r = (string) (($acct['approles'] ?? [])['clipartcraft'] ?? 'look'); $arole = in_array($r, ['look', 'add', 'editor', 'admin'], true) ? $r : 'look'; } }
if ($issued && !$arole) $arole = in_array($issued['right'], ['look', 'add', 'editor', 'admin'], true) ? $issued['right'] : 'look';
$may_write = $key_ok || in_array($arole, ['add', 'editor', 'admin'], true);
$see_all = $key_ok || in_array($arole, ['editor', 'admin'], true);
$login_ok = $login_ok || $arole === 'admin';
$me_name = (string) ($acct['name'] ?? ($issued ? 'key: ' . $issued['name'] : '')); $groups = (array) ($acct['groups'] ?? []);
$can_see = fn (?array $it): bool => $it !== null && ($see_all || ($it['privacy'] ?? '') === '' || (($it['privacy'] ?? '') === 'me' && $me_name !== '' && ($it['owner'] ?? '') === $me_name) || in_array($it['privacy'] ?? '', $groups, true));
// changing one: editors and admins (and the key) any; others only their own
$can_change = fn (?array $it): bool => $it !== null && ($see_all || ($me_name !== '' && ($it['owner'] ?? '') === $me_name));
$may_import = $key_ok || $arole === 'admin';

if ($method === 'OPTIONS') out(204, '');
// the libraries: one per connection, opened when first used (one that is down does not stop the others)
$conn_of = fn (?string $n): ?array => array_values(array_filter($C['connections'], fn ($c) => $c['name'] === ($n ?: $C['main'])))[0] ?? null;
$lib_of = function (?string $n) use ($conn_of, $C): Library { static $open = []; $c = $conn_of($n) ?? $conn_of($C['main']); if (!$c) fail(404, 'No such library.'); return $open[$c['name']] ??= new Library($c['name'], $c); };

// ------------------------------------------------------------------ the setup page and its calls
if (($p[0] ?? '') === 'setup' && count($p) === 1) { header('Cache-Control: no-cache'); out(200, (string) file_get_contents(__DIR__ . '/setup.html'), 'text/html; charset=utf-8'); }
if (($p[0] ?? '') === 'api' && ($p[1] ?? '') === 'setup') {
  @set_time_limit(0);
  $j = $method === 'GET' ? [] : (json_decode((string) file_get_contents('php://input'), true) ?: []);
  if (($p[2] ?? '') === 'admin' && $method === 'POST') {
    if ($C['admin'] && !$local && !$login_ok) fail(403, 'Log in first.');
    $user = trim((string) ($j['user'] ?? '')); if ($user === '' || strlen((string) ($j['password'] ?? '')) < 6) fail(400, 'Give a user ID and a password of at least 6 characters.');
    $C['admin'] = make_login($user, (string) $j['password']); if (!save_cfg($C)) fail(500, 'The settings could not be saved: the web server needs write access to the server folder (clipart-settings.php).');
    out(200, ['saved' => true, 'user' => $user]);
  }
  if (!$C['admin'] && !$local) out(200, ['needAdmin' => true, 'server' => 'php']);
  if (!$local && !$login_ok) out(403, ['error' => 'The user ID or password is not right.', 'login' => true]);
  $hide = fn (array $c): array => array_merge(array_diff_key($c, ['password' => 1]), ['hasPassword' => !empty($c['password'])]);
  if (!isset($p[2]) && $method === 'GET') out(200, ['server' => 'php', 'drivers' => array_values(array_filter(['sqlite', 'mysql'], fn ($d) => in_array($d, PDO::getAvailableDrivers(), true))), 'main' => $C['main'], 'admin' => $C['admin']['user'] ?? '', 'key' => $C['key'], 'connections' => array_map($hide, $C['connections']), 'file' => SETTINGS]);
  // a password left empty on the page means: keep the one saved for that connection
  $with_password = function (array $c) use ($C): array { if (!array_key_exists('password', $c)) { foreach ($C['connections'] as $o) if (($o['id'] ?? '') === ($c['id'] ?? '-')) $c['password'] = $o['password'] ?? ''; } unset($c['hasPassword']); return $c; };
  if (!isset($p[2]) && $method === 'PUT') {
    $list = []; $names = [];
    foreach (($j['connections'] ?? []) as $c) { $c = $with_password($c); $c['id'] = $c['id'] ?? cid(); $c['name'] = trim((string) ($c['name'] ?? ''));
      if (!preg_match('/^[\w\- ]{1,40}$/', $c['name'])) fail(400, "“{$c['name']}” cannot be a library name: use letters, numbers, spaces, - and _ (up to 40).");
      if (isset($names[strtolower($c['name'])])) fail(400, 'Two libraries have the same name.'); $names[strtolower($c['name'])] = 1; $list[] = $c; }
    if (!$list) fail(400, 'Keep at least one library.');
    $C['connections'] = $list; $C['main'] = in_array($j['main'] ?? '', array_column($list, 'name'), true) ? $j['main'] : $list[0]['name'];
    if (!save_cfg($C)) fail(500, 'The settings could not be saved: the web server needs write access to the server folder (clipart-settings.php).');
    out(200, ['saved' => true, 'restart' => false, 'main' => $C['main'], 'connections' => array_map($hide, $C['connections'])]);
  }
  if (($p[2] ?? '') === 'test' && $method === 'POST') {
    $c = $with_password((array) ($j['connection'] ?? []));
    try { $l = new Library((string) ($c['name'] ?? 'test'), $c); $r = $l->list('', null, 1, 0); out(200, ['ok' => true, 'items' => $r['total'], 'where' => $l->where, 'database' => $l->mysql ? 'mysql' : 'sqlite']); }
    catch (Throwable $e) { out(200, ['ok' => false, 'error' => $e->getMessage()]); }
  }
  if (($p[2] ?? '') === 'filesdb' && $method === 'POST') {
    $done = []; foreach ($C['connections'] as $c) { if (($c['db'] ?? '') !== 'mysql') continue; try { $done[] = ['name' => $c['name'], 'copied' => $lib_of($c['name'])->files_to_db()]; } catch (Throwable $e) { $done[] = ['name' => $c['name'], 'error' => $e->getMessage()]; } }
    out(200, ['libraries' => $done]);
  }
  if (($p[2] ?? '') === 'copy' && $method === 'POST') {
    if (($j['from'] ?? '') === ($j['to'] ?? '')) fail(400, 'Choose two different libraries.');
    foreach (['from', 'to'] as $w) if (!$conn_of((string) ($j[$w] ?? '')) || ($j[$w] ?? '') === '') fail(400, 'There is no library called “' . ($j[$w] ?? '') . '” (save the libraries first).');
    try { $from = $lib_of($j['from'] ?? null); $to = $lib_of($j['to'] ?? null); } catch (Throwable $e) { fail(500, $e->getMessage()); }
    $n = 0;
    try { for ($off = 0; ; $off += 200) { $r = $from->list('', null, 200, $off); if (!$r['items']) break;
      foreach ($r['items'] as $it) { $pics = []; foreach ($it['files'] as $k => $f) { $pics[$k] = $from->read_file($it, $k); $pics[$k . 'Ext'] = ext_of($f); } $meta = $it; $meta['meta'] = $from->get_meta($it['id']); unset($meta['files'], $meta['id']); $to->save($meta, $pics); $n++; } } }
    catch (Throwable $e) { fail(500, "Copying stopped after $n items: " . $e->getMessage()); }
    out(200, ['copied' => $n, 'from' => $from->name, 'to' => $to->name]);
  }
  fail(404, 'Not found.');
}

if ($method !== 'GET' && $method !== 'HEAD' && !$may_write) fail(403, $acct ? 'Your account may look at the pictures here, not change them (AccountCraft › People › Apps… gives the right).' : 'Changing the library needs your Craft login with the right to add, or the key (on the server’s setup page).');
// a picture only for me: its links carry its own pass (not the key), so whoever was given the link can open that one picture
$secret = (string) (!empty($C['key']) ? $C['key'] : json_encode($C['admin'] ?? 'craft'));
$pass = fn (array $it): string => substr(hash_hmac('sha256', (string) $it['id'], $secret), 0, 20);
$mine = fn (?array $it): bool => $it !== null && ($it['privacy'] ?? '') === 'me';
$shown = function (Library $lib, ?array $it) use ($base, $C, $pass, $mine) { if (!$it) return null; $L = $lib->name === $C['main'] ? '' : rawurlencode($lib->name) . '/'; $links = []; $t = '?' . implode('&', array_filter(['v=' . preg_replace('/\D/', '', (string) ($it['changed'] ?? '')), $mine($it) ? 't=' . $pass($it) : ''])); // (v: the time it last changed, so a changed picture has a new link and no browser shows an old copy)
  foreach ($it['files'] as $k => $f) $links[$k] = "$base/clipart/$L" . rawurlencode($it['name']) . ($k === 'png' || $k === 'svg' ? '' : ".$k") . '.' . ext_of($f) . $t;
  unset($it['files']); $it['links'] = (object) $links; $it['library'] = $lib->name; return $it; };
// what this PHP lets in (php.ini): the apps make what they send fit, instead of the limits being raised
function ini_bytes(string $k): int { $v = trim((string) ini_get($k)); if ($v === '' || $v === '-1') return 0; $n = (int) $v; $u = strtolower(substr($v, -1)); return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n)); }
function body_limits(int $app, int $packet = 0): array { $post = ini_bytes('post_max_size'); $mem = ini_bytes('memory_limit'); $max = $app; if ($post) $max = min($max, $post); if ($mem) $max = min($max, intdiv($mem, 6)); if ($packet > 0) $max = min($max, max(256 << 10, intdiv($packet * 5, 4) - (64 << 10))); /* a picture is unpacked several times over (JSON, base64, thumbnails) */ return ['maxBody' => $max, 'postMax' => $post, 'memory' => $mem, 'uploadMax' => ini_bytes('upload_max_filesize'), 'dbPacket' => $packet]; }
/* MySQL takes at most max_allowed_packet bytes in one go (error 1153 otherwise): asked when a body comes or the info is asked */
$packet = in_array($method, ['POST', 'PUT', 'PATCH'], true) || (($p[0] ?? '') === 'api' && ($p[1] ?? '') === 'info') ? (function () use ($lib_of): int { try { $L = $lib_of(null); return $L->mysql ? (int) $L->db->query('SELECT @@max_allowed_packet')->fetchColumn() : 0; } catch (Throwable $e) { return 0; } })() : 0;
$body = fn () => file_get_contents('php://input');
if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && ($cl = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0)) > body_limits(512 << 20, $packet)['maxBody'] + 200) fail(413, 'That is too big for this server (' . round($cl / 1048576, 1) . ' MB; it takes up to ' . round(body_limits(512 << 20, $packet)['maxBody'] / 1048576, 1) . ' MB).', ['limits' => body_limits(512 << 20)]);

try {
  // pictures: /clipart/[library/]Name.png | Name.svg | Name.thumb.png | Name.anim.gif
  if (($p[0] ?? '') === 'clipart' && count($p) >= 2) {
    $lib = count($p) > 2 ? $lib_of($p[1]) : $lib_of(null); $f = end($p);
    if (!preg_match('/^(.*?)(?:\.(thumb|anim|orig|model))?\.([a-z0-9]+)$/i', $f, $m)) fail(404, 'No such picture.');
    $it = $lib->by_name($m[1]) ?: $lib->get($m[1]); $k = $m[2] ?: (strtolower($m[3]) === 'svg' ? 'svg' : 'png');
    if (!$can_see($it) && !hash_equals($pass($it), (string) ($Q['t'] ?? ''))) $it = null;
    $b = $it ? ($lib->read_file($it, $k) ?? ($k === 'thumb' ? $lib->read_file($it, 'png') : null)) : null;
    if ($b === null) fail(404, 'No such picture.');
    out(200, $b, MIME[ext_of($it['files'][$k] ?? $it['files']['png'])] ?? 'application/octet-stream', ['Cache-Control' => 'no-cache']);
  }
  if (($p[0] ?? '') !== 'api') {
    if (!$p) out(200, "<!doctype html><meta charset=\"utf-8\"><title>Craft clip-art server</title><body style=\"font:16px system-ui;margin:2em;max-width:40em\"><h1>Craft clip-art server</h1><p>It is running. Open ClipArtCraft and connect to <b>" . htmlspecialchars($base) . "</b>, or see <a href=\"" . htmlspecialchars($prefix) . "/api/info\">api/info</a>.</p>", 'text/html; charset=utf-8');
    fail(404, 'Not found.');
  }
  $what = $p[1] ?? '';
  // where it can be reached from: the web server's own address (whoever can open this site can use it)
  if ($what === 'info') out(200, ['server' => 'Craft clip-art server (PHP)', 'version' => VERSION, 'api' => 1, 'limits' => body_limits(512 << 20, $packet), 'writable' => $may_write, 'account' => $acct ? ['name' => $me_name, 'right' => $arole, 'groups' => $groups] : null, 'main' => $C['main'], 'libraries' => array_map(fn ($c) => ['name' => $c['name'], 'database' => $c['db'] ?? 'sqlite'], $C['connections']),
    'reach' => ['kind' => 'php', 'host' => gethostname() ?: '', 'shared' => true, 'here' => $base, 'addresses' => array_values(array_unique(array_filter([$base, !empty($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] !== '127.0.0.1' && $_SERVER['SERVER_ADDR'] !== '::1' ? preg_replace('#//[^/:]+#', '//' . (str_contains($_SERVER['SERVER_ADDR'], ':') ? '[' . $_SERVER['SERVER_ADDR'] . ']' : $_SERVER['SERVER_ADDR']), $base, 1) : ''])))]]);
  $lib = $lib_of($Q['library'] ?? null); $lib->viewer = $see_all ? null : ['owner' => $me_name, 'groups' => $groups]; $lib->facetq = facets_of_query($Q); $lib->hashq = array_values(array_filter(array_map(fn ($h) => strtolower(preg_replace('/[^0-9a-f]/i', '', $h)), explode(',', (string) ($Q['hash'] ?? ''))), 'strlen'));
  // the look-ups with how many items have each (within the other filters asked for): for pickers, menus and side bars
  if ($what === 'facets' && $method === 'GET') out(200, ['names' => FACETS, 'facets' => $lib->facet_counts((string) ($Q['q'] ?? ''), isset($Q['category']) ? (string) $Q['category'] : null, $see_all)]);
  if ($what === 'pngcheck' && $method === 'GET') { if (!$see_all) fail(403, 'The PNG check needs the key, or the login of an editor or the admin.'); out(200, $lib->png_check()); }
  if ($what === 'categories') out(200, $lib->categories($see_all));
  if ($what === 'letters') out(200, $lib->letters((string) ($Q['q'] ?? ''), isset($Q['category']) ? (string) $Q['category'] : null, $see_all, (string) ($Q['starts'] ?? ''), (int) ($Q['depth'] ?? 1)));
  // a SQL copy of the library with the pictures themselves (files table, as hex): MySQL/MariaDB, or SQLite (to keep offline)
  if ($what === 'export.sql') {
    if (!$may_write) fail(403, 'A copy of the database needs the key (on the server’s setup page).');
    $sqlite = ($Q['dialect'] ?? '') === 'sqlite'; $cs = $sqlite ? '' : ' CHARACTER SET utf8mb4'; $big = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
    $q = fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : "'" . str_replace("'", "''", $sqlite ? (string) $v : str_replace('\\', '\\\\', (string) $v)) . "'");
    @set_time_limit(0); while (ob_get_level()) ob_end_clean();
    http_response_code(200); header('Content-Type: application/sql; charset=utf-8'); header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Headers: *'); header('Access-Control-Expose-Headers: Content-Disposition');
    header('Content-Disposition: attachment; filename="' . slug($lib->name) . ' clip art' . ($sqlite ? ' (SQLite)' : '') . '.sql"');
    echo '-- Craft clip-art library “' . $lib->name . '”, ' . now() . ": the items and their pictures (files).\n-- " . ($sqlite ? 'SQLite: sqlite3 clipart.sqlite < this.sql' : 'MySQL/MariaDB: mysql -u USER -p DATABASE < this.sql, or phpMyAdmin › Import') . "\n";
    if (!$sqlite) echo "SET NAMES utf8mb4;\n";
    echo "DROP TABLE IF EXISTS item_facet;\nDROP TABLE IF EXISTS facet;\nCREATE TABLE IF NOT EXISTS facet (id INTEGER PRIMARY KEY" . ($sqlite ? ' AUTOINCREMENT' : ' AUTO_INCREMENT') . ", name VARCHAR(30) NOT NULL, value VARCHAR(120) NOT NULL, UNIQUE (name, value))$cs;\nCREATE TABLE IF NOT EXISTS item_facet (item VARCHAR(40) NOT NULL, facet INTEGER NOT NULL, PRIMARY KEY (item, facet))$cs;\n";
    echo "DROP TABLE IF EXISTS item_meta;\nCREATE TABLE IF NOT EXISTS item_meta (item VARCHAR(40) NOT NULL, app VARCHAR(40) NOT NULL, data $big, changed VARCHAR(40), PRIMARY KEY (item, app))$cs;\n";
    echo "DROP TABLE IF EXISTS items;\nDROP TABLE IF EXISTS files;\nCREATE TABLE IF NOT EXISTS items (id VARCHAR(40) PRIMARY KEY, type VARCHAR(20), name VARCHAR(200) NOT NULL, original VARCHAR(200), seen VARCHAR(200), matched VARCHAR(200), category VARCHAR(200), style VARCHAR(40), form VARCHAR(40), tags $big, description $big, kind VARCHAR(20), width INTEGER, height INTEGER, frames INTEGER, colours INTEGER, source VARCHAR(500), author VARCHAR(200), licence VARCHAR(200), hash VARCHAR(64), privacy VARCHAR(60), owner VARCHAR(60), sorted VARCHAR(120), added VARCHAR(40), changed VARCHAR(40), files $big)$cs;\n";
    echo 'CREATE TABLE IF NOT EXISTS files (item VARCHAR(40) NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(250), data ' . ($sqlite ? 'BLOB' : 'LONGBLOB') . ", PRIMARY KEY (item, kind))$cs;\nBEGIN;\n";
    foreach ($lib->all_facets() as $f) echo 'INSERT INTO facet (id, name, value) VALUES (' . (int) $f['id'] . ', ' . $q($f['name']) . ', ' . $q($f['value']) . ");\n";
    for ($off = 0; ; $off += 200) { $r = $lib->list('', null, 200, $off); if (!$r['items']) break;
      foreach ($r['items'] as $it) { $v = []; foreach (COLS as $c) $v[] = $q($c === 'tags' ? implode(', ', $it['tags']) : ($c === 'files' ? json_encode((object) $it['files'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ($it[$c] ?? null)));
        echo 'INSERT INTO items (' . implode(', ', COLS) . ') VALUES (' . implode(', ', $v) . ");\n";
        foreach ($lib->get_meta($it['id']) as $app => $data) echo 'INSERT INTO item_meta (item, app, data, changed) VALUES (' . $q($it['id']) . ', ' . $q((string) $app) . ', ' . $q(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . ', ' . $q($it['changed'] ?? null) . ");\n";
        foreach ((array) ($it['facets'] ?? []) as $fn => $fvs) foreach ($fvs as $fv) echo 'INSERT INTO item_facet (item, facet) SELECT ' . $q($it['id']) . ', id FROM facet WHERE name = ' . $q((string) $fn) . ' AND value = ' . $q((string) $fv) . ";\n";
        foreach ($it['files'] as $k => $f) { $b = $lib->read_file($it, $k); if ($b !== null) echo 'INSERT INTO files (item, kind, name, data) VALUES (' . $q($it['id']) . ', ' . $q($k) . ', ' . $q($f) . ", X'" . bin2hex($b) . "');\n"; }
        flush(); }
      if ($off + count($r['items']) >= $r['total']) break; }
    echo "COMMIT;\n"; exit;
  }
  if ($what === 'import' && $method === 'POST' && !$may_import) fail(403, 'Bringing in a whole set is for the clip-art admin (AccountCraft › People › Apps…).');
  if ($what === 'export.zip' || ($what === 'import' && $method === 'POST')) {
    if (!class_exists('ZipArchive')) fail(501, 'This PHP has no ZIP support (the zip extension); export and import need it.');
    $tmp = tempnam(sys_get_temp_dir(), 'cz');
    if ($what === 'export.zip') {
      $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE); $list = []; $used = [];
      for ($off = 0; ; $off += 500) { $r = $lib->list($Q['q'] ?? '', $Q['category'] ?? null, 500, $off, $Q['type'] ?? null, $see_all); if (!$r['items']) break;
        foreach ($r['items'] as $it) { $b0 = slug($it['name']); $b = $b0; $k = 2; while (isset($used[strtolower($b)])) $b = $b0 . '_' . $k++; $used[strtolower($b)] = 1;
          $e = $it; unset($e['files']); $m = $lib->get_meta($it['id']); if ($m) $e['meta'] = $m; foreach ($it['files'] as $fk => $f) { $nm = $b . ($fk === 'png' || $fk === 'svg' ? '' : ".$fk") . '.' . ext_of($f); $bytes = $lib->read_file($it, $fk); if ($bytes !== null) { $z->addFromString($nm, $bytes); $e[$fk] = $nm; } }
          $list[] = $e; } }
      $z->addFromString('library.json', json_encode(['library' => $lib->name, 'made' => now(), 'by' => 'Craft clip-art server (PHP)', 'items' => $list], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); $z->close();
      $data = file_get_contents($tmp); @unlink($tmp); out(200, $data, 'application/zip', ['Content-Disposition' => 'attachment; filename="' . slug($lib->name) . ' clip art.zip"']);
    }
    file_put_contents($tmp, $body()); $z = new ZipArchive(); if ($z->open($tmp) !== true) fail(400, 'Not a ZIP file.');
    $by = []; for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); if (substr($n, -1) !== '/') $by[basename($n)] = $i; }
    $items = isset($by['library.json']) ? (json_decode($z->getFromIndex($by['library.json']), true)['items'] ?? null) : null;
    if (!$items) { $items = []; foreach (array_keys($by) as $n) if (preg_match('/^(.*)\.(png|jpe?g|gif|webp|avif|bmp)$/i', $n, $m)) $items[] = ['name' => str_replace(['_', '-'], ' ', $m[1]), 'png' => $n, 'svg' => isset($by[$m[1] . '.svg']) ? $m[1] . '.svg' : null]; foreach (array_keys($by) as $n) if (preg_match('/^(.*)\.svg$/i', $n, $m) && !array_filter(array_keys($by), fn ($o) => $o !== $n && pathinfo($o, PATHINFO_FILENAME) === $m[1])) $items[] = ['name' => str_replace(['_', '-'], ' ', $m[1]), 'svg' => $n]; }
    $made = [];
    foreach ($items as $it) { $pics = []; foreach (FILE_KINDS as $k) if (!empty($it[$k]) && isset($by[$it[$k]])) { $pics[$k] = $z->getFromIndex($by[$it[$k]]); $pics[$k . 'Ext'] = ext_of($it[$k]); }
      if (!isset($pics['png']) && !isset($pics['svg']) && !isset($pics['anim']) && !isset($pics['model'])) continue;
      $meta = array_intersect_key($it, array_flip(array_diff(COLS, ['id', 'files']))); if (isset($it['meta']) && is_array($it['meta'])) $meta['meta'] = $it['meta']; if (!empty($Q['category']) && empty($meta['category'])) $meta['category'] = $Q['category']; if (isset($Q['privacy'])) $meta['privacy'] = $Q['privacy'] === 'me' ? 'me' : '';
      $made[] = $shown($lib, $lib->save($meta, $pics)); }
    $z->close(); @unlink($tmp); out(200, ['added' => count($made), 'items' => $made]);
  }
  if ($what === 'items') {
    $id = $p[2] ?? null;
    if (!$id && $method === 'GET') { $r = $lib->list($Q['q'] ?? '', $Q['category'] ?? null, min((int) ($Q['limit'] ?? 200) ?: 200, 5000), (int) ($Q['offset'] ?? 0), $Q['type'] ?? null, $see_all, ($Q['since'] ?? '') !== '' ? (string) $Q['since'] : null, (string) ($Q['order'] ?? ''), (string) ($Q['starts'] ?? ''), !empty($Q['unsorted']), $mq = preg_match(APP_OK, (string) ($Q['meta'] ?? '')) ? (string) $Q['meta'] : ''); $M = $mq !== '' ? $lib->meta_for(array_column($r['items'], 'id'), $mq) : null; out(200, ['total' => $r['total'], 'hidden' => $may_write ? 0 : (int) $lib->list('', null, 1, 0, null, true)['total'] - (int) $lib->list('', null, 1, 0, null, false)['total'], 'items' => array_map(function ($it) use ($shown, $lib, $M, $mq) { $x = $shown($lib, $it); if ($M !== null) $x['meta'] = [$mq => $M[$it['id']] ?? null]; return $x; }, $r['items'])]); } // (hidden: pictures only for me, left out of this list because the key was not sent)
    if ((!$id && $method === 'POST') || ($id && $method === 'PATCH')) {
      $j = json_decode($body() ?: '{}', true) ?: []; $pics = [];
      foreach (FILE_KINDS as $k) if (array_key_exists($k, $j)) { $pics[$k] = $j[$k] === null ? null : ($k === 'svg' && empty($j['svgBase64']) ? $j[$k] : base64_decode($j[$k])); $pics[$k . 'Ext'] = $j[$k . 'Ext'] ?? null; unset($j[$k]); }
      if ($id && !$lib->get($id)) fail(404, 'No such item.');
      if ($id && !$can_change($lib->get($id))) fail(403, 'That picture was added by someone else: an editor or the admin changes it.');
      if (!$id) $j['owner'] = $me_name; else unset($j['owner']);
      if (array_key_exists('privacy', $j)) { $pv = (string) $j['privacy']; if (!($pv === '' || $pv === 'me' || (preg_match('/^(co|loc):[\w-]{1,40}$/', $pv) && ($see_all || in_array($pv, $groups, true))))) fail(400, 'Who may see it: everyone, only me, one of your companies or one of your locations.'); }
      $j['id'] = $id ?: ($j['id'] ?? null); $x = $shown($lib, $lib->save($j, $pics)); $x['meta'] = (object) $lib->get_meta($x['id']); out($id ? 200 : 201, $x);
    }
    if ($id && isset($p[3]) && $method === 'PUT') { if (!$lib->get($id)) fail(404, 'No such item.'); if (!$can_change($lib->get($id))) fail(403, 'That picture was added by someone else.'); out(200, $shown($lib, $lib->save(['id' => $id], [$p[3] => $body(), $p[3] . 'Ext' => $Q['ext'] ?? ($p[3] === 'svg' ? 'svg' : 'png')]))); }
    if ($id && $method === 'GET') { $it = $lib->get($id) ?: $lib->by_name($id); if (!$can_see($it)) $it = null; if (!$it) fail(404, 'No such item.'); $x = $shown($lib, $it); $x['meta'] = (object) $lib->get_meta($it['id']); out(200, $x); }
    if ($id && $method === 'DELETE' && !($key_ok || $arole === 'admin' || $can_change($lib->get($id)))) fail(403, 'Deleting pictures others added is for the clip-art admin.');
    if ($id && $method === 'DELETE') $lib->remove($id) ? out(200, ['deleted' => $id]) : fail(404, 'No such item.');
  }
  fail(404, 'Not found.');
} catch (Throwable $e) {
  $m = $e->getMessage(); $code = (string) (($e instanceof PDOException && is_array($e->errorInfo)) ? ($e->errorInfo[1] ?? '') : $e->getCode());
  if ($code === '1153' || $code === '2006' || stripos($m, 'max_allowed_packet') !== false || stripos($m, 'gone away') !== false) fail(413, 'That picture is too big for the database (MySQL takes up to ' . round($packet / 1048576, 1) . ' MB at once): it is made smaller and sent again.', ['limits' => body_limits(512 << 20, $packet)]);
  fail(500, $m);
}
