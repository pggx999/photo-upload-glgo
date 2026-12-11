<?php
/**
 * photo-upload-glgo — galería familiar de fotos y videos en un solo archivo.
 * Sin cuentas: se entra con https://dominio/?k=TOKEN (el link es la llave).
 *
 * Configuración (variables de entorno, p. ej. SetEnv en el vhost de Apache,
 * o ../config.php que retorne un array con las mismas claves):
 *   FOTOS_KEY     token de acceso (obligatorio, mín. 16 caracteres)
 *   FOTOS_TITLE   título de la página
 *   FOTOS_DATA    carpeta de datos (por defecto ../data, fuera del DocumentRoot)
 *   FOTOS_MAX_MB  tamaño máximo por archivo en MB (por defecto 4096)
 *
 * Requiere PHP >= 8.0 con gd y fileinfo. Opcional: exif, ffmpeg (miniaturas de video).
 */
declare(strict_types=1);
date_default_timezone_set('America/Santiago');

$cfg = is_file(dirname(__DIR__) . '/config.php') ? (array)require dirname(__DIR__) . '/config.php' : [];
$env = fn(string $k, string $def = ''): string => (string)($cfg[$k] ?? $_SERVER[$k] ?? (getenv($k) ?: $def));

define('KEY',       $env('FOTOS_KEY'));
define('TITLE',     $env('FOTOS_TITLE', 'Fotos de la familia'));
define('DATA_DIR',  rtrim($env('FOTOS_DATA', dirname(__DIR__) . '/data'), '/'));
define('MAX_BYTES', max(1, (int)$env('FOTOS_MAX_MB', '4096')) * 1048576);
define('INDEX',     DATA_DIR . '/index.jsonl');
define('TMP',       DATA_DIR . '/tmp');
const THUMB_SIZE = 480;
const IMG = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const VID = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-m4v' => 'm4v', 'video/3gpp' => '3gp'];
const NAME_RE = '/^\d{8}-\d{6}-[a-f0-9]{8}\.(jpg|png|gif|webp|mp4|mov|webm|m4v|3gp)$/';

if (strlen(KEY) < 16) { http_response_code(500); exit('Configura FOTOS_KEY (mínimo 16 caracteres).'); }

$k = $_GET['k'] ?? '';
if (!is_string($k) || !hash_equals(KEY, $k)) { http_response_code(404); exit; }

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');          // el token no se filtra por Referer
header('X-Content-Type-Options: nosniff');

foreach ([DATA_DIR, DATA_DIR . '/orig', DATA_DIR . '/thumb', TMP] as $d) {
    if (!is_dir($d) && !@mkdir($d, 0750, true)) { http_response_code(500); exit('No se puede crear ' . $d); }
}

// ======================================================================= helpers
function json(mixed $d, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $m, int $code = 400): void { json(['ok' => false, 'error' => $m], $code); }

function items(): array {
    if (!is_file(INDEX)) return [];
    $fh = fopen(INDEX, 'r');
    flock($fh, LOCK_SH);
    $out = [];
    while (($l = fgets($fh)) !== false) {
        $r = json_decode($l, true);
        if (is_array($r)) $out[] = $r;
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $out;
}

function ini_bytes(string $k): int {
    $v = trim((string)ini_get($k));
    $n = (int)$v;
    if ($n <= 0) return PHP_INT_MAX;                       // 0 = sin límite
    return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

/** Tamaño de bloque según los límites de PHP (máx. 8 MB); con valores por defecto queda en 2 MB. */
function chunk_bytes(): int {
    return max(256 << 10, min(8 << 20, ini_bytes('upload_max_filesize'), ini_bytes('post_max_size') - (512 << 10)));
}

/** Envía un archivo con soporte de Range (necesario para reproducir video, sobre todo en iPhone). */
function send_file(string $path, string $mime, ?string $dl = null): void {
    if (!is_file($path)) { http_response_code(404); exit; }
    $size = filesize($path);
    $start = 0;
    $end = $size - 1;
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=31536000, immutable');
    if ($dl) header('Content-Disposition: attachment; filename="' . $dl . '"');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') $end = min((int)$m[2], $size - 1);
        }
        if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    $fh = fopen($path, 'rb');
    fseek($fh, $start);
    for ($left = $end - $start + 1; $left > 0 && !connection_aborted();) {
        $buf = fread($fh, min(1 << 20, $left));
        if ($buf === false || $buf === '') break;
        echo $buf;
        flush();
        $left -= strlen($buf);
    }
    fclose($fh);
    exit;
}

function save_thumb(GdImage $img, string $dst): void {
    $w = imagesx($img);
    $h = imagesy($img);
    $s = min(1, THUMB_SIZE / max($w, $h));
    $t = imagecreatetruecolor(max(1, (int)round($w * $s)), max(1, (int)round($h * $s)));
    imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
    imagecopyresampled($t, $img, 0, 0, 0, 0, imagesx($t), imagesy($t), $w, $h);
    imagejpeg($t, $dst, 82);
}

function image_thumb(string $src, string $mime, string $dst): bool {
    ini_set('memory_limit', '512M');
    if (!@getimagesize($src)) return false;
    $img = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($src),
        'image/png'  => @imagecreatefrompng($src),
        'image/gif'  => @imagecreatefromgif($src),
        'image/webp' => @imagecreatefromwebp($src),
    };
    if (!$img) return false;
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {   // fotos giradas del celular
        $o = (int)(@exif_read_data($src)['Orientation'] ?? 1);
        $img = match ($o) { 3 => imagerotate($img, 180, 0), 6 => imagerotate($img, -90, 0), 8 => imagerotate($img, 90, 0), default => $img };
    }
    save_thumb($img, $dst);
    return true;
}

/** Miniatura de video: ffmpeg si está instalado; si no, la que generó el navegador (campo "poster"). */
function video_thumb(string $src, string $dst): bool {
    if (function_exists('exec') && ($ff = trim((string)@exec('command -v ffmpeg 2>/dev/null'))) !== '') {
        foreach (['1', '0'] as $ss) {
            $out = [];
            @exec(escapeshellarg($ff) . ' -nostdin -loglevel error -y -ss ' . $ss . ' -i ' . escapeshellarg($src)
                . ' -frames:v 1 -update 1 -vf ' . escapeshellarg('scale=' . THUMB_SIZE . ':' . THUMB_SIZE . ':force_original_aspect_ratio=decrease')
                . ' ' . escapeshellarg($dst) . ' 2>&1', $out, $rc);
            if ($rc === 0 && is_file($dst) && filesize($dst) > 0) return true;
        }
    }
    $p = $_FILES['poster'] ?? null;
    if ($p && ($p['error'] ?? 1) === UPLOAD_ERR_OK && $p['size'] > 0 && $p['size'] < (2 << 20)) {
        $img = @imagecreatefromstring((string)file_get_contents($p['tmp_name']));
        if ($img) { save_thumb($img, $dst); return true; }
    }
    return false;
}

function cleanup_tmp(): void {
    foreach (array_merge(glob(TMP . '/*.part') ?: [], glob(TMP . '/*.done') ?: []) as $f) {
        if (@filemtime($f) < time() - 86400) @unlink($f);
    }
}

/** Valida el archivo ya armado, lo mueve a orig/, genera miniatura y lo agrega al índice. */
function finalize(string $part, string $id): array {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($part);
    $isV = isset(VID[$mime]);
    if (!$isV && !isset(IMG[$mime])) { @unlink($part); fail('Formato no soportado (' . $mime . ')'); }
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . ($isV ? VID[$mime] : IMG[$mime]);
    $dst = DATA_DIR . '/orig/' . $name;
    $th = DATA_DIR . '/thumb/' . $name . '.jpg';
    if (!@rename($part, $dst)) fail('No se pudo guardar', 500);
    @chmod($dst, 0640);
    $hasTh = $isV ? video_thumb($dst, $th) : image_thumb($dst, $mime, $th);
    if (!$isV && !$hasTh) { @unlink($dst); fail('Imagen inválida'); }
    $who = trim((string)($_POST['who'] ?? ''));
    $who = function_exists('mb_substr') ? mb_substr($who, 0, 40) : substr($who, 0, 40);
    $rec = ['f' => $name, 'n' => $who, 't' => time(), 'v' => (int)$isV, 'th' => (int)$hasTh,
            's' => filesize($dst), 'c' => hash_file('crc32b', $dst)];
    file_put_contents(INDEX, json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    @touch(TMP . "/$id.done");                       // por si el cliente reintenta el último bloque
    return $rec;
}

/** ZIP sin compresión generado al vuelo (sin archivo temporal), con ZIP64 para > 4 GB. */
function zip_stream(array $list): void {
    $files = [];
    $cd = '';
    $off = 0;
    foreach ($list as $it) {
        $p = DATA_DIR . '/orig/' . $it['f'];
        if (!is_file($p)) continue;
        $name = $it['f'];
        $s = filesize($p);
        $crc = hexdec($it['c'] ?? hash_file('crc32b', $p));
        $d = getdate(filemtime($p));
        $tm = ($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2);
        $dt = (max(0, $d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'];
        $z = $s >= 0xFFFFFFFF;
        $s32 = $z ? 0xFFFFFFFF : $s;
        $lx = $z ? pack('vvPP', 1, 16, $s, $s) : '';
        $lh = pack('VvvvvvVVVvv', 0x04034b50, $z ? 45 : 20, 0x0800, 0, $tm, $dt, $crc, $s32, $s32, strlen($name), strlen($lx)) . $name . $lx;
        $cx = ($z ? pack('PP', $s, $s) : '') . ($off >= 0xFFFFFFFF ? pack('P', $off) : '');
        $cx = $cx !== '' ? pack('vv', 1, strlen($cx)) . $cx : '';
        $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 45, $cx !== '' ? 45 : 20, 0x0800, 0, $tm, $dt, $crc, $s32, $s32,
                    strlen($name), strlen($cx), 0, 0, 0, 0, min($off, 0xFFFFFFFF)) . $name . $cx;
        $files[] = [$p, $lh];
        $off += strlen($lh) + $s;
    }
    $n = count($files);
    $cdLen = strlen($cd);
    $end = '';
    if ($n >= 0xFFFF || $off >= 0xFFFFFFFF || $cdLen >= 0xFFFFFFFF) {
        $end .= pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $n, $n, $cdLen, $off);
        $end .= pack('VVPV', 0x07064b50, 0, $off + $cdLen, 1);
    }
    $end .= pack('VvvvvVVv', 0x06054b50, 0, 0, min($n, 0xFFFF), min($n, 0xFFFF), min($cdLen, 0xFFFFFFFF), min($off, 0xFFFFFFFF), 0);

    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="fotos-familia-' . date('Ymd') . '.zip"');
    header('Content-Length: ' . ($off + $cdLen + strlen($end)));
    header('Cache-Control: no-store');
    foreach ($files as [$p, $lh]) {
        echo $lh;
        $fh = fopen($p, 'rb');
        while (!feof($fh) && !connection_aborted()) { echo fread($fh, 1 << 20); flush(); }
        fclose($fh);
        if (connection_aborted()) exit;
    }
    echo $cd, $end;
    exit;
}

function valid_name(): string {
    $f = $_GET['f'] ?? '';
    if (!is_string($f) || !preg_match(NAME_RE, $f)) { http_response_code(404); exit; }
    return $f;
}

// ======================================================================= acciones
$a = $_GET['a'] ?? '';

if ($a === 'list') {
    json(array_slice(items(), max(0, (int)($_GET['from'] ?? 0))));
}

// Subida por bloques: id (32 hex), off, size, c (bloque); en el último bloque también who y poster.
if ($a === 'up' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        fail(empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? 'El bloque excede post_max_size' : 'Petición inválida');
    }
    if (is_file(TMP . "/$id.done")) json(['ok' => true, 'done' => true]);
    $off = (int)($_POST['off'] ?? -1);
    $size = (int)($_POST['size'] ?? 0);
    if ($size <= 0 || $size > MAX_BYTES) fail('Archivo muy grande (máx. ' . intdiv(MAX_BYTES, 1048576) . ' MB)');
    $c = $_FILES['c'] ?? null;
    if (!$c || !is_int($c['error'] ?? null)) fail('Petición inválida');
    if ($c['error'] !== UPLOAD_ERR_OK) fail('Error de subida (código ' . $c['error'] . ')');
    $len = (int)$c['size'];
    if ($off < 0 || $len <= 0 || $len > chunk_bytes() || $off + $len > $size) fail('Bloque inválido');

    $part = TMP . "/$id.part";
    if ($off === 0 && !is_file($part)) {
        cleanup_tmp();
        $free = @disk_free_space(DATA_DIR);
        if ($free !== false && $free < $size + (512 << 20)) fail('Sin espacio en el servidor', 507);
    }
    $fh = fopen($part, 'c+');
    flock($fh, LOCK_EX);
    $cur = fstat($fh)['size'];
    if ($cur === $off) {
        fseek($fh, $off);
        $in = fopen($c['tmp_name'], 'rb');
        $n = stream_copy_to_stream($in, $fh);
        fclose($in);
        if ($n !== $len) { ftruncate($fh, $off); flock($fh, LOCK_UN); fclose($fh); fail('Bloque incompleto', 500); }
        fflush($fh);
        $cur += $len;
    } elseif ($cur > $size) {
        flock($fh, LOCK_UN); fclose($fh); @unlink($part);
        fail('Archivo corrupto, vuelve a subirlo');
    } elseif ($cur !== $off + $len && $cur < $size) {
        flock($fh, LOCK_UN); fclose($fh);
        json(['ok' => true, 'next' => $cur]);        // el cliente retoma desde donde quedó el servidor
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($cur < $size) json(['ok' => true, 'next' => $cur]);
    json(['ok' => true, 'done' => true, 'item' => finalize($part, $id)]);
}

if ($a === 't') {
    send_file(DATA_DIR . '/thumb/' . valid_name() . '.jpg', 'image/jpeg');
}

if ($a === 'o') {
    $f = valid_name();
    $mime = array_flip(IMG + VID)[pathinfo($f, PATHINFO_EXTENSION)];
    send_file(DATA_DIR . '/orig/' . $f, $mime, isset($_GET['dl']) ? $f : null);
}

if ($a === 'zip') {
    $list = items();
    if (!$list) { http_response_code(404); exit('Sin archivos'); }
    zip_stream($list);
}

// ======================================================================= página
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" href="data:,">
<title><?= htmlspecialchars(TITLE) ?></title>
<style>
*{box-sizing:border-box}
[hidden]{display:none!important}
body{margin:0;font:15px/1.4 system-ui,-apple-system,sans-serif;background:#f4f4f5;color:#18181b}
@media (prefers-color-scheme:dark){body{background:#18181b;color:#f4f4f5}}
header{position:sticky;top:0;z-index:2;display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:10px 12px;background:inherit;border-bottom:1px solid #8883}
h1{font-size:18px;margin:0 auto 0 0}
input[type=text]{padding:8px 10px;border:1px solid #8886;border-radius:8px;background:transparent;color:inherit;width:9em;font:inherit}
.btn{padding:8px 14px;border-radius:8px;border:0;background:#2563eb;color:#fff;cursor:pointer;text-decoration:none;font:inherit;display:inline-block}
.btn.sec{background:#8883;color:inherit}
#st{width:100%;font-size:13px;opacity:.8;min-height:1em}
#pg{height:3px;background:#2563eb;width:0;transition:width .2s}
#grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:4px;padding:4px}
.ph{position:relative;aspect-ratio:1;overflow:hidden;background:#8882;display:block}
.ph.vid{background:#27272a}
.ph img{width:100%;height:100%;object-fit:cover;display:block}
.ph span{position:absolute;left:0;right:0;bottom:0;padding:2px 6px;font-size:12px;color:#fff;background:linear-gradient(transparent,#0009);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ph i{position:absolute;top:6px;right:6px;width:26px;height:26px;border-radius:50%;background:#0009;color:#fff;font-style:normal;font-size:11px;display:grid;place-items:center}
#empty{padding:40px;text-align:center;opacity:.6}
#box{position:fixed;inset:0;z-index:9;background:#000e;display:flex;flex-direction:column}
#stage{flex:1;min-height:0;display:flex}
#bimg,#bvid{flex:1;min-width:0;min-height:0;width:100%;height:100%;object-fit:contain}
#box .bar{display:flex;gap:8px;align-items:center;justify-content:center;padding:10px;color:#fff;flex-wrap:wrap}
#binfo{font-size:13px;opacity:.8;width:100%;text-align:center}
</style>
</head>
<body>
<header>
  <h1><?= htmlspecialchars(TITLE) ?> <small id="count" style="font-weight:400;opacity:.6"></small></h1>
  <input type="text" id="who" placeholder="Tu nombre" maxlength="40">
  <label class="btn">Subir fotos y videos<input type="file" id="file" accept="image/*,video/*" multiple hidden></label>
  <a class="btn sec" id="zip">Descargar todo</a>
  <div id="st"></div>
</header>
<div id="pg"></div>
<div id="grid"></div>
<div id="empty">Aún no hay nada. ¡Sube la primera foto!</div>

<div id="box" hidden>
  <div id="stage">
    <img id="bimg" alt="">
    <video id="bvid" controls playsinline preload="metadata" hidden></video>
  </div>
  <div class="bar">
    <button class="btn sec" id="prev">‹</button>
    <a class="btn" id="bdl">Descargar</a>
    <button class="btn sec" id="next">›</button>
    <button class="btn sec" id="close">✕</button>
    <div id="binfo"></div>
  </div>
</div>

<script>
const CHUNK = <?= chunk_bytes() ?>, MAXB = <?= MAX_BYTES ?>;
const K = new URLSearchParams(location.search).get('k');
const api = q => '?k=' + encodeURIComponent(K) + '&' + q;
const $ = id => document.getElementById(id);
const grid = $('grid'), st = $('st'), pg = $('pg'), who = $('who'), bimg = $('bimg'), bvid = $('bvid');
const mb = b => (b / 1048576).toFixed(b < 10485760 ? 1 : 0) + ' MB';
let items = [], cur = -1;

$('zip').href = api('a=zip');
try { who.value = localStorage.getItem('who') || ''; } catch (e) {}
who.onchange = () => { try { localStorage.setItem('who', who.value.trim()); } catch (e) {} };

// ---------------------------------------------------------------- galería (polling incremental)
let pollP = null, again = false;
function poll() {
  if (pollP) { again = true; return pollP; }
  pollP = (async () => {
    try {
      const r = await fetch(api('a=list&from=' + items.length), {cache: 'no-store'});
      if (r.ok) (await r.json()).forEach(add);
    } catch (e) {}
  })().finally(() => { pollP = null; if (again) { again = false; poll(); } });
  return pollP;
}
function add(it) {
  const i = items.push(it) - 1;
  const a = document.createElement('a');
  a.className = 'ph' + (it.v ? ' vid' : '');
  a.href = api('a=o&f=' + it.f);
  a.onclick = e => { e.preventDefault(); openBox(i); };
  if (it.th) { const img = new Image(); img.loading = 'lazy'; img.alt = ''; img.src = api('a=t&f=' + it.f); a.append(img); }
  if (it.v) { const b = document.createElement('i'); b.textContent = '▶'; a.append(b); }
  if (it.n) { const s = document.createElement('span'); s.textContent = it.n; a.append(s); }
  grid.prepend(a);
  $('count').textContent = '· ' + items.length;
  $('empty').hidden = true;
}
poll();
setInterval(poll, 10000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

// ---------------------------------------------------------------- subida por bloques con reintentos
function send(fd, onp) {
  return new Promise((res, rej) => {
    const x = new XMLHttpRequest();
    x.open('POST', api('a=up'));
    x.upload.onprogress = e => { if (e.lengthComputable) onp(e.loaded); };
    x.onload = () => {
      let j = null; try { j = JSON.parse(x.responseText); } catch (e) {}
      if (j && j.ok) return res(j);
      const err = new Error(j ? j.error : 'HTTP ' + x.status);
      err.fatal = x.status >= 400 && x.status < 500;   // 4xx no se reintenta
      rej(err);
    };
    x.onerror = () => rej(new Error('error de red'));
    x.send(fd);
  });
}
async function sendRetry(fd, onp) {
  for (let i = 0; ; i++) {
    try { return await send(fd, onp); }
    catch (e) { if (e.fatal || i >= 5) throw e; await new Promise(r => setTimeout(r, 1000 * 2 ** i)); }
  }
}
// miniatura de video desde el navegador (respaldo si el servidor no tiene ffmpeg)
function poster(file) {
  return new Promise(res => {
    const v = document.createElement('video'), url = URL.createObjectURL(file);
    let done = false;
    const end = b => { if (done) return; done = true; URL.revokeObjectURL(url); v.removeAttribute('src'); v.load(); res(b); };
    setTimeout(() => end(null), 8000);
    v.muted = true; v.playsInline = true; v.preload = 'auto';
    v.onloadedmetadata = () => { const d = isFinite(v.duration) ? v.duration : 0; v.currentTime = Math.max(0.1, Math.min(1, d / 2)); };
    v.onseeked = () => {
      if (!v.videoWidth) return end(null);
      try {
        const s = Math.min(1, 480 / Math.max(v.videoWidth, v.videoHeight)), c = document.createElement('canvas');
        c.width = Math.round(v.videoWidth * s); c.height = Math.round(v.videoHeight * s);
        c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
        c.toBlob(b => end(b), 'image/jpeg', 0.8);
      } catch (e) { end(null); }
    };
    v.onerror = () => end(null);
    v.src = url;
  });
}
async function upload(file, onp) {
  if (!file.size) throw new Error('archivo vacío');
  if (file.size > MAXB) throw new Error('muy grande (máx. ' + mb(MAXB) + ')');
  const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  const isV = file.type.startsWith('video/') || /\.(mov|mp4|m4v|webm|3gp)$/i.test(file.name);
  const posterP = isV ? poster(file) : Promise.resolve(null);
  let off = 0;
  while (off < file.size) {
    const end = Math.min(off + CHUNK, file.size), base = off;
    const fd = new FormData();
    fd.append('id', id); fd.append('off', off); fd.append('size', file.size);
    if (end === file.size) {
      fd.append('who', who.value.trim());
      const p = await posterP;
      if (p) fd.append('poster', p, 'poster.jpg');
    }
    fd.append('c', file.slice(off, end), 'c');
    const j = await sendRetry(fd, l => onp(Math.min(1, (base + l) / file.size)));
    if (j.done) return j;
    off = j.next;
  }
}
$('file').onchange = async e => {
  const files = [...e.target.files]; e.target.value = '';
  const errs = [];
  for (let i = 0; i < files.length; i++) {
    const f = files[i], lbl = `Subiendo ${i + 1} de ${files.length} (${mb(f.size)})`;
    st.textContent = lbl + '…'; pg.style.width = '0';
    try {
      await upload(f, p => { pg.style.width = (p * 100) + '%'; st.textContent = `${lbl} ${Math.round(p * 100)}%`; });
    } catch (err) { errs.push(f.name + ': ' + err.message); }
    poll();
  }
  pg.style.width = '0';
  st.textContent = errs.length ? 'Con errores → ' + errs.join(' | ') : `✓ ${files.length} archivo(s) subido(s)`;
};

// ---------------------------------------------------------------- visor
function stopMedia() { bvid.pause(); bvid.removeAttribute('src'); bvid.removeAttribute('poster'); bvid.load(); bimg.removeAttribute('src'); }
function openBox(i) {
  if (i < 0 || i >= items.length) return;
  cur = i; const it = items[i];
  stopMedia();
  bimg.hidden = !!it.v; bvid.hidden = !it.v;
  if (it.v) { if (it.th) bvid.poster = api('a=t&f=' + it.f); bvid.src = api('a=o&f=' + it.f); }
  else bimg.src = api('a=o&f=' + it.f);
  $('bdl').href = api('a=o&dl=1&f=' + it.f);
  $('binfo').textContent = [it.n, new Date(it.t * 1000).toLocaleString('es-CL'), it.s ? mb(it.s) : ''].filter(Boolean).join(' · ');
  $('box').hidden = false;
}
const closeBox = () => { stopMedia(); $('box').hidden = true; };
$('prev').onclick = () => openBox(cur + 1);   // más nuevo (la grilla va de nuevo a antiguo)
$('next').onclick = () => openBox(cur - 1);   // más antiguo
$('close').onclick = closeBox;
document.addEventListener('keydown', e => {
  if ($('box').hidden) return;
  if (e.key === 'Escape') closeBox();
  if (e.key === 'ArrowLeft') openBox(cur + 1);
  if (e.key === 'ArrowRight') openBox(cur - 1);
});
let x0 = null;
bimg.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; }, {passive: true});
bimg.addEventListener('touchend', e => {
  if (x0 === null) return;
  const dx = e.changedTouches[0].clientX - x0; x0 = null;
  if (Math.abs(dx) > 50) openBox(dx > 0 ? cur + 1 : cur - 1);
});
</script>
</body>
</html>
