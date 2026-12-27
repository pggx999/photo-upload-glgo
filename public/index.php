<?php
/**
 * photo-upload-glgo — galería familiar de fotos y videos en un solo archivo.
 * Sin cuentas: se entra con https://dominio/?k=TOKEN (el link es la llave).
 * Modo privado (por defecto): cada visitante, identificado por una cookie, ve solo lo que subió él.
 * Con el token de administrador (?k=TOKEN_ADMIN) se ve todo, se puede borrar y se activa
 * "Compartir con todos" para que cualquier visitante vea todas las fotos.
 *
 * Configuración (variables de entorno, p. ej. SetEnv en el vhost de Apache,
 * o ../config.php que retorne un array con las mismas claves):
 *   FOTOS_KEY        token de acceso familiar (obligatorio, mín. 16 caracteres)
 *   FOTOS_ADMIN_KEY  token de administrador para borrar (opcional, mín. 16, distinto del anterior)
 *   FOTOS_TITLE      título de la página
 *   FOTOS_DATA       carpeta de datos (por defecto ../data, fuera del DocumentRoot)
 *   FOTOS_MAX_MB     tamaño máximo por archivo en MB (por defecto 4096)
 *
 * Requiere PHP >= 8.0 con gd y fileinfo. Opcional: exif, zlib (gzip), ffmpeg (miniaturas de video).
 */
declare(strict_types=1);
date_default_timezone_set('America/Santiago');

$cfg = is_file(dirname(__DIR__) . '/config.php') ? (array)require dirname(__DIR__) . '/config.php' : [];
$env = fn(string $k, string $def = ''): string => (string)($cfg[$k] ?? $_SERVER[$k] ?? (getenv($k) ?: $def));

define('KEY',       $env('FOTOS_KEY'));
define('ADMIN_KEY', $env('FOTOS_ADMIN_KEY'));
define('TITLE',     $env('FOTOS_TITLE', 'Fotos de la familia'));
define('DATA_DIR',  rtrim($env('FOTOS_DATA', dirname(__DIR__) . '/data'), '/'));
define('MAX_BYTES', max(1, (int)$env('FOTOS_MAX_MB', '4096')) * 1048576);
define('INDEX',     DATA_DIR . '/index.jsonl');
define('SETTINGS',  DATA_DIR . '/settings.json');
define('TMP',       DATA_DIR . '/tmp');
const COOKIE = 'fotos_uid';
const THUMB_SIZE = 480;
const IMG = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const VID = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-m4v' => 'm4v', 'video/3gpp' => '3gp'];
const NAME_RE = '/^\d{8}-\d{6}-[a-f0-9]{8}\.(jpg|png|gif|webp|mp4|mov|webm|m4v|3gp)$/';

if (strlen(KEY) < 16) { http_response_code(500); exit('Configura FOTOS_KEY (mínimo 16 caracteres).'); }

$k = $_GET['k'] ?? '';
$k = is_string($k) ? $k : '';
define('IS_ADMIN', strlen(ADMIN_KEY) >= 16 && ADMIN_KEY !== KEY && hash_equals(ADMIN_KEY, $k));
if (!IS_ADMIN && !hash_equals(KEY, $k)) { http_response_code(404); exit; }

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');          // el token no se filtra por Referer
header('X-Content-Type-Options: nosniff');

foreach ([DATA_DIR, DATA_DIR . '/orig', DATA_DIR . '/thumb', TMP] as $d) {
    if (!is_dir($d) && !@mkdir($d, 0750, true)) { http_response_code(500); exit('No se puede crear ' . $d); }
}

// Visitante: id aleatorio en cookie HttpOnly. Se renueva en cada visita (los navegadores limitan a ~400 días).
// En el índice se guarda solo un hash del id ("o"), y nunca se envía al navegador.
$uid = $_COOKIE[COOKIE] ?? '';
$newUid = !is_string($uid) || !preg_match('/^[a-f0-9]{32}$/', $uid);
if ($newUid) $uid = bin2hex(random_bytes(16));
if ($newUid || ($_GET['a'] ?? '') === '') {
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    setcookie(COOKIE, $uid, ['expires' => time() + 400 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
}
define('OWNER', substr(hash('sha256', 'photo-upload-glgo|' . $uid), 0, 24));

// ======================================================================= helpers
/** gzip para respuestas de texto (HTML/JSON). Fotos, videos y ZIP ya vienen comprimidos y no pasan por aquí. */
function gz(): void {
    if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
}

function json(mixed $d, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    gz();
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $m, int $code = 400): void { json(['ok' => false, 'error' => $m], $code); }

/** Registros crudos del índice (solo se agregan líneas: archivos y lápidas {"d": nombre} de borrados). */
function records(): array {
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
/** Archivos vigentes (sin los borrados). */
function live(array $recs): array {
    $del = [];
    foreach ($recs as $r) if (isset($r['d'])) $del[$r['d']] = true;
    return array_values(array_filter($recs, fn($r) => isset($r['f']) && !isset($del[$r['f']])));
}
function append_index(string $lines): void {
    file_put_contents(INDEX, $lines, FILE_APPEND | LOCK_EX);
}

/** ¿Está activado "Compartir con todos"? (lo cambia el admin; se guarda en data/settings.json) */
function shared(): bool {
    $j = is_file(SETTINGS) ? json_decode((string)@file_get_contents(SETTINGS), true) : null;
    return !empty($j['shared']);
}
function set_shared(bool $v): void {
    $tmp = SETTINGS . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode(['shared' => $v, 't' => time()]));
    rename($tmp, SETTINGS);                            // reemplazo atómico
}
/** Un registro (archivo o lápida) es visible para el admin, para todos si está compartido, o para su dueño. */
function can_see(array $r, bool $shared): bool {
    return IS_ADMIN || $shared || (($r['o'] ?? '') === OWNER);
}
/** Lo que se envía al navegador: sin el dueño. */
function pub(array $r): array {
    unset($r['o']);
    return $r;
}
/** Para miniaturas y originales: 404 si el archivo no es visible para este visitante. */
function require_visible(string $f): void {
    if (IS_ADMIN || shared()) return;
    foreach (live(records()) as $r) {
        if ($r['f'] === $f && ($r['o'] ?? '') === OWNER) return;
    }
    http_response_code(404);
    exit;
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
    imageinterlace($t, true);                              // JPEG progresivo: se ve antes en conexiones lentas
    imagejpeg($t, $dst, 80);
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
            's' => filesize($dst), 'c' => hash_file('crc32b', $dst), 'o' => OWNER];
    append_index(json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n");
    @touch(TMP . "/$id.done");                       // por si el cliente reintenta el último bloque
    return pub($rec);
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

// Lista incremental: from=0 -> archivos vigentes; from=N -> registros nuevos desde N (incluye lápidas de borrado).
// Solo se devuelve lo que este visitante puede ver; "s" indica si está activado "Compartir con todos".
if ($a === 'list') {
    $recs = records();
    $from = max(0, (int)($_GET['from'] ?? 0));
    $sh = shared();
    $out = array_filter($from === 0 ? live($recs) : array_slice($recs, $from), fn($r) => can_see($r, $sh));
    json(['n' => count($recs), 's' => (int)$sh, 'r' => array_map('pub', array_values($out))]);
}

// Interruptor "Compartir con todos" (solo admin)
if ($a === 'share' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!IS_ADMIN) fail('No autorizado', 403);
    $v = ($_POST['v'] ?? '') === '1';
    set_shared($v);
    json(['ok' => true, 's' => (int)$v]);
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

// Borrado (solo con el token de administrador): f[] = nombres. Deja una lápida en el índice para que
// todos los navegadores abiertos quiten el archivo en su siguiente actualización.
if ($a === 'del' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!IS_ADMIN) fail('No autorizado', 403);
    $names = $_POST['f'] ?? [];
    $names = is_array($names) ? $names : [$names];
    $vigentes = array_column(live(records()), null, 'f');
    $lines = '';
    $n = 0;
    foreach (array_unique($names) as $f) {
        if (!is_string($f) || !preg_match(NAME_RE, $f) || !isset($vigentes[$f])) continue;
        @unlink(DATA_DIR . '/orig/' . $f);
        @unlink(DATA_DIR . '/thumb/' . $f . '.jpg');
        // la lápida lleva el dueño: así solo le llega a quien podía ver el archivo
        $lines .= json_encode(['d' => $f, 'o' => $vigentes[$f]['o'] ?? '', 't' => time()]) . "\n";
        $n++;
    }
    if ($lines !== '') append_index($lines);
    json(['ok' => true, 'deleted' => $n]);
}

if ($a === 't') {
    $f = valid_name();
    require_visible($f);
    send_file(DATA_DIR . '/thumb/' . $f . '.jpg', 'image/jpeg');
}

if ($a === 'o') {
    $f = valid_name();
    require_visible($f);
    $mime = array_flip(IMG + VID)[pathinfo($f, PATHINFO_EXTENSION)];
    send_file(DATA_DIR . '/orig/' . $f, $mime, isset($_GET['dl']) ? $f : null);
}

if ($a === 'zip') {
    $sh = shared();
    $list = array_values(array_filter(live(records()), fn($r) => can_see($r, $sh)));
    if (!$list) { http_response_code(404); exit('Sin archivos'); }
    zip_stream($list);
}

// ======================================================================= página
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
gz();
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#18181b">
<link rel="icon" href="data:,">
<title><?= htmlspecialchars(TITLE) ?></title>
<style>
*{box-sizing:border-box}
[hidden]{display:none!important}
html{-webkit-text-size-adjust:100%;text-size-adjust:100%;touch-action:manipulation}
body{margin:0;overflow-x:clip;font:15px/1.4 system-ui,-apple-system,sans-serif;background:#f4f4f5;color:#18181b;-webkit-tap-highlight-color:transparent}
body.lock{overflow:hidden}
@media (prefers-color-scheme:dark){body{background:#18181b;color:#f4f4f5}}
header{position:sticky;top:0;z-index:2;display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:inherit;border-bottom:1px solid #8883;
  padding:max(10px,env(safe-area-inset-top)) max(12px,env(safe-area-inset-right)) 10px max(12px,env(safe-area-inset-left))}
h1{font-size:18px;margin:0 auto 0 0;min-width:0;overflow-wrap:anywhere}
.adm{font-size:11px;font-weight:600;background:#dc2626;color:#fff;padding:2px 6px;border-radius:4px;vertical-align:middle}
input[type=text]{flex:1 1 8em;min-width:0;max-width:14em;padding:8px 10px;border:1px solid #8886;border-radius:8px;background:transparent;color:inherit;font:inherit;font-size:16px}
.btn{padding:8px 14px;border-radius:8px;border:0;background:#2563eb;color:#fff;cursor:pointer;text-decoration:none;font:inherit;font-size:16px;display:inline-block;white-space:nowrap}
.btn.sec{background:#8883;color:inherit}
.btn.danger{background:#dc2626;color:#fff}
.btn:disabled{opacity:.5;cursor:default}
#st{width:100%;font-size:13px;opacity:.8;min-height:1em;overflow-wrap:anywhere}
#mode{width:100%;font-size:13px;padding:6px 10px;border-radius:8px;background:#f59e0b26;overflow-wrap:anywhere}
#mode.on{background:#16a34a26}
.btn.on{background:#16a34a;color:#fff}
#pg{height:3px;background:#2563eb;width:0;transition:width .2s}
#grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:4px;
  padding:4px max(4px,env(safe-area-inset-right)) max(4px,env(safe-area-inset-bottom)) max(4px,env(safe-area-inset-left))}
.ph{position:relative;aspect-ratio:1;overflow:hidden;background:#8882;display:block;min-width:0}
.ph.vid{background:#27272a}
.ph img{width:100%;height:100%;object-fit:cover;display:block}
.ph span{position:absolute;left:0;right:0;bottom:0;padding:2px 6px;font-size:12px;color:#fff;background:linear-gradient(transparent,#0009);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ph i{position:absolute;top:6px;right:6px;width:26px;height:26px;border-radius:50%;background:#0009;color:#fff;font-style:normal;font-size:11px;display:grid;place-items:center}
.ph.sel{outline:4px solid #2563eb;outline-offset:-4px}
.ph.sel::after{content:'✓';position:absolute;top:6px;left:6px;width:24px;height:24px;border-radius:50%;background:#2563eb;color:#fff;font-size:14px;display:grid;place-items:center}
#empty{padding:40px;text-align:center;opacity:.6}
#box{position:fixed;inset:0;z-index:9;background:#000;display:flex;flex-direction:column;overscroll-behavior:contain}
#stage{flex:1;min-height:0;display:flex}
#bimg,#bvid{flex:1;min-width:0;min-height:0;width:100%;height:100%;object-fit:contain}
#box .bar{display:flex;gap:8px;align-items:center;justify-content:center;flex-wrap:wrap;color:#fff;
  padding:10px max(10px,env(safe-area-inset-right)) max(10px,env(safe-area-inset-bottom)) max(10px,env(safe-area-inset-left))}
#binfo{font-size:13px;opacity:.8;width:100%;text-align:center;overflow-wrap:anywhere}
#drop{position:fixed;inset:0;z-index:20;display:grid;place-items:center;padding:24px;background:#1e40afd9;color:#fff;pointer-events:none}
#drop div{width:100%;height:100%;display:grid;place-items:center;border:3px dashed #fff9;border-radius:16px;font-size:22px;font-weight:600;text-align:center}
@media (hover:hover) and (pointer:fine){#st:empty::before{content:'También puedes arrastrar fotos, videos o carpetas a esta ventana.';opacity:.75}}
/* presentación (admin) */
#show{position:fixed;inset:0;z-index:30;background:#000;color:#fff;overflow:hidden}
#show img,#show video{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
#show img{opacity:0;transition:opacity .9s ease}
#show img.on{opacity:1}
#show img.kb.on{animation:kb var(--ms,5s) linear forwards}
@keyframes kb{from{transform:scale(1)}to{transform:scale(1.08)}}
#smsg{position:absolute;inset:0;display:grid;place-items:center;font-size:26px;opacity:.7}
#scap{position:absolute;left:28px;bottom:26px;right:28px;font-size:20px;text-shadow:0 1px 6px #000;opacity:.9}
#sbar{position:absolute;left:0;bottom:0;height:4px;width:0;background:#fff7}
#sctl{position:absolute;left:50%;top:16px;transform:translateX(-50%);display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:center;
  max-width:calc(100% - 24px);padding:8px 14px;border-radius:12px;background:#000b;font-size:14px;transition:opacity .4s}
#sctl button{background:#fff2;color:#fff;border:0;border-radius:8px;padding:6px 12px;font-size:18px;cursor:pointer}
#sctl label{display:flex;gap:4px;align-items:center;white-space:nowrap}
#sctl select{font-size:14px}
#show.idle{cursor:none}
#show.idle #sctl{opacity:0;pointer-events:none}
</style>
</head>
<body>
<header>
  <h1><?= htmlspecialchars(TITLE) ?> <small id="count" style="font-weight:400;opacity:.6"></small><?= IS_ADMIN ? ' <span class="adm">ADMIN</span>' : '' ?></h1>
  <input type="text" id="who" placeholder="Tu nombre" maxlength="40" autocomplete="given-name">
  <label class="btn">Subir fotos y videos<input type="file" id="file" accept="image/*,video/*" multiple hidden></label>
  <a class="btn sec" id="zip">Descargar todo</a>
<?php if (IS_ADMIN): ?>
  <button class="btn sec" id="sharebtn" type="button"></button>
  <button class="btn sec" id="showbtn" type="button">▶ Presentación</button>
  <button class="btn sec" id="selbtn" type="button">Seleccionar</button>
  <button class="btn danger" id="delsel" type="button" hidden>Borrar (0)</button>
<?php endif ?>
  <div id="mode"></div>
  <div id="st"></div>
</header>
<div id="pg"></div>
<div id="grid"></div>
<div id="empty" hidden>Aún no hay nada. ¡Sube la primera foto!</div>
<div id="drop" hidden><div>Suelta aquí tus fotos y videos</div></div>
<?php if (IS_ADMIN): ?>
<div id="show" hidden>
  <img id="s0" alt=""><img id="s1" alt="">
  <video id="sv" playsinline hidden></video>
  <div id="smsg"></div>
  <div id="scap"></div>
  <div id="sbar"></div>
  <div id="sctl">
    <button id="sprev" type="button" title="Anterior (←)">⏮</button>
    <button id="splay" type="button" title="Pausa (espacio)">⏸</button>
    <button id="snext" type="button" title="Siguiente (→)">⏭</button>
    <span id="scount"></span>
    <label>Cada <select id="sms">
      <option value="3000">3 s</option><option value="5000">5 s</option><option value="8000">8 s</option>
      <option value="10000">10 s</option><option value="15000">15 s</option><option value="30000">30 s</option>
    </select></label>
    <label><input type="checkbox" id="srandom"> Aleatorio</label>
    <label><input type="checkbox" id="svideos"> Videos</label>
    <label><input type="checkbox" id="ssound"> Sonido</label>
    <label><input type="checkbox" id="snames"> Nombres</label>
    <label><input type="checkbox" id="szoom"> Zoom suave</label>
    <button id="sfs" type="button" title="Pantalla completa (F)">⛶</button>
    <button id="sx" type="button" title="Salir (Esc)">✕</button>
  </div>
</div>
<?php endif ?>

<div id="box" hidden>
  <div id="stage">
    <img id="bimg" alt="">
    <video id="bvid" controls playsinline preload="metadata" hidden></video>
  </div>
  <div class="bar">
    <button class="btn sec" id="prev" type="button">‹</button>
    <a class="btn" id="bdl">Descargar</a>
    <button class="btn sec" id="next" type="button">›</button>
<?php if (IS_ADMIN): ?>
    <button class="btn danger" id="bdel" type="button">Borrar</button>
<?php endif ?>
    <button class="btn sec" id="close" type="button">✕</button>
    <div id="binfo"></div>
  </div>
</div>

<script>
const CHUNK = <?= chunk_bytes() ?>, MAXB = <?= MAX_BYTES ?>, ADMIN = <?= IS_ADMIN ? 'true' : 'false' ?>;
let shared = <?= (int)shared() ?>;   // "Compartir con todos" (lo actualiza cada consulta de la lista)
const K = new URLSearchParams(location.search).get('k');
const api = q => '?k=' + encodeURIComponent(K) + '&' + q;
const $ = id => document.getElementById(id);
const grid = $('grid'), st = $('st'), pg = $('pg'), who = $('who'), box = $('box'), bimg = $('bimg'), bvid = $('bvid');
const mb = b => (b / 1048576).toFixed(b < 10485760 ? 1 : 0) + ' MB';
let items = [], seen = 0, cur = -1, selMode = false, loaded = false;   // items: de más antiguo a más nuevo
const tiles = new Map(), sel = new Set();

$('zip').href = api('a=zip');
try { who.value = localStorage.getItem('who') || ''; } catch (e) {}
who.onchange = () => { try { localStorage.setItem('who', who.value.trim()); } catch (e) {} };

function refresh() {
  $('count').textContent = items.length ? '· ' + items.length : '';
  $('empty').hidden = !loaded || items.length > 0;
  $('empty').textContent = shared || ADMIN ? 'Aún no hay nada. ¡Sube la primera foto!' : 'Aún no has subido nada desde este dispositivo.';
  const mode = $('mode');
  mode.classList.toggle('on', !!shared);
  if (ADMIN) {
    mode.textContent = shared ? '🔓 Compartido: todos los visitantes ven todas las fotos.'
                              : '🔒 Privado: cada visitante ve solo lo que subió. Tú ves todo.';
    $('sharebtn').textContent = shared ? 'Dejar privado' : 'Compartir con todos';
    $('sharebtn').classList.toggle('on', !shared);
  } else {
    mode.hidden = !!shared && navigator.cookieEnabled;
    mode.textContent = !navigator.cookieEnabled
      ? '⚠️ Tu navegador bloquea cookies: no podrás ver lo que subas hasta que se compartan las fotos.'
      : '🔒 Por ahora solo ves lo que subes desde este dispositivo y navegador. Cuando termine el evento se compartirán todas las fotos.';
  }
  if (ADMIN) {
    $('selbtn').textContent = selMode ? 'Cancelar' : 'Seleccionar';
    $('delsel').hidden = !selMode;
    $('delsel').disabled = !sel.size;
    $('delsel').textContent = `Borrar (${sel.size})`;
  }
}

// ---------------------------------------------------------------- galería (polling incremental)
let pollP = null, again = false;
function poll() {
  if (pollP) { again = true; return pollP; }
  pollP = (async () => {
    try {
      const r = await fetch(api('a=list&from=' + seen), {cache: 'no-store'});
      if (!r.ok) return;
      const j = await r.json();
      if (j.s !== shared) { shared = j.s; clearAll(); again = true; refresh(); return; }   // cambió el modo: recargar todo
      if (j.n < seen) { clearAll(); again = true; return; }   // índice editado a mano: recargar todo
      for (const rec of j.r) rec.d ? removeItem(rec.d) : add(rec);
      seen = j.n; loaded = true;
      if (SH.reset) { SH.reset = false; if (SH.on) showBuild(SH.cur); }
      refresh();
    } catch (e) {}
  })().finally(() => { pollP = null; if (again) { again = false; poll(); } });
  return pollP;
}
function add(it) {
  if (!it.f || tiles.has(it.f)) return;
  items.push(it);
  const a = document.createElement('a');
  a.className = 'ph' + (it.v ? ' vid' : '');
  a.href = api('a=o&f=' + it.f);
  a.onclick = e => {
    e.preventDefault();
    if (selMode) toggleSel(it.f); else openBox(items.findIndex(x => x.f === it.f));
  };
  if (it.th) {
    const img = new Image(); img.loading = 'lazy'; img.decoding = 'async'; img.alt = '';
    img.src = api('a=t&f=' + it.f); a.append(img);
  }
  if (it.v) { const b = document.createElement('i'); b.textContent = '▶'; a.append(b); }
  if (it.n) { const s = document.createElement('span'); s.textContent = it.n; a.append(s); }
  tiles.set(it.f, a);
  grid.prepend(a);
  showAdded(it);
}
function removeItem(f) {
  const i = items.findIndex(x => x.f === f);
  if (i < 0) return;
  items.splice(i, 1);
  tiles.get(f)?.remove(); tiles.delete(f); sel.delete(f);
  showRemoved(f);
  if (!box.hidden) {
    if (i === cur) items.length ? openBox(Math.min(i, items.length - 1)) : closeBox();
    else if (i < cur) cur--;
  }
}
function clearAll() {
  if (!box.hidden) closeBox();
  SH.reset = true;                       // la presentación rearma su orden cuando vuelva la lista
  tiles.forEach(t => t.remove()); tiles.clear(); sel.clear(); items = []; seen = 0;
}
refresh();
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
// ---------------------------------------------------------------- cola de subida
// Una sola cola para todo: botón, arrastrar y soltar. Se pueden agregar más archivos mientras se sube.
const PARALLEL = 3;
const Q = {list: [], workers: 0, total: 0, done: 0, bytesTotal: 0, bytesDone: 0, active: new Map(), failed: [], skipped: 0};
const isMedia = f => /^(image|video)\//.test(f.type) || /\.(jpe?g|png|gif|webp|heic|heif|mp4|mov|m4v|webm|3gp)$/i.test(f.name);

function enqueue(files) {
  if (!Q.workers) Object.assign(Q, {total: 0, done: 0, bytesTotal: 0, bytesDone: 0, failed: [], skipped: 0});
  const ok = files.filter(isMedia);
  Q.skipped += files.length - ok.length;
  for (const f of ok) { Q.list.push(f); Q.total++; Q.bytesTotal += f.size; }
  while (Q.workers < PARALLEL && Q.list.length) worker();   // cada worker toma un archivo al partir
  Q.workers ? showProgress() : finish();
}
async function worker() {
  Q.workers++;
  while (Q.list.length) {
    const f = Q.list.shift();
    Q.active.set(f, 0);
    try { await upload(f, p => { Q.active.set(f, p * f.size); showProgress(); }); }
    catch (err) { Q.failed.push(f.name + ': ' + err.message); }
    Q.active.delete(f); Q.done++; Q.bytesDone += f.size;
    showProgress(); poll();
  }
  if (--Q.workers === 0) finish();
}
function showProgress() {
  let sent = Q.bytesDone;
  Q.active.forEach(b => sent += b);
  const p = Q.bytesTotal ? sent / Q.bytesTotal : 0;
  pg.style.width = (p * 100) + '%';
  st.textContent = `Subiendo… ${Q.done} de ${Q.total} listos (${Math.round(p * 100)}%)`
    + (Q.failed.length ? ` · ${Q.failed.length} con error` : '');
}
function finish() {
  pg.style.width = '0';
  const ok = Q.done - Q.failed.length;
  let msg = Q.total ? `✓ ${ok} archivo(s) subido(s)` : '';
  if (Q.skipped) msg += (msg ? ' · ' : '') + `se omitieron ${Q.skipped} que no son fotos ni videos`;
  if (Q.failed.length) msg += ` · ${Q.failed.length} con error → ` + Q.failed.join(' | ');
  st.textContent = msg;
}
addEventListener('beforeunload', e => { if (Q.workers) { e.preventDefault(); e.returnValue = ''; } });

$('file').onchange = e => { const files = [...e.target.files]; e.target.value = ''; enqueue(files); };

// ---------------------------------------------------------------- arrastrar y soltar (archivos o carpetas)
function filesFromDrop(dt) {
  // Las entradas se leen antes del primer await: el DataTransfer deja de ser válido al terminar el evento
  const entries = [...(dt.items || [])].map(i => i.webkitGetAsEntry ? i.webkitGetAsEntry() : null).filter(Boolean);
  const plain = [...dt.files];
  if (!entries.length) return Promise.resolve(plain);
  const out = [];
  const walk = async en => {
    if (en.isFile) {
      const f = await new Promise(res => en.file(res, () => res(null)));
      if (f) out.push(f);
    } else if (en.isDirectory) {
      const rd = en.createReader();
      for (;;) {   // readEntries entrega en tandas (≈100); se repite hasta que vuelva vacío
        const batch = await new Promise(res => rd.readEntries(res, () => res([])));
        if (!batch.length) break;
        for (const c of batch) await walk(c);
      }
    }
  };
  return (async () => { for (const en of entries) await walk(en); return out; })();
}
const hasFiles = e => [...(e.dataTransfer?.types || [])].includes('Files');
let dropT = 0;
const dragOn = e => {
  if (!hasFiles(e)) return;
  e.preventDefault();
  e.dataTransfer.dropEffect = 'copy';
  $('drop').hidden = false;
  clearTimeout(dropT);
  dropT = setTimeout(() => { $('drop').hidden = true; }, 250);   // se oculta solo si el arrastre sale de la ventana
};
addEventListener('dragenter', dragOn);
addEventListener('dragover', dragOn);
addEventListener('drop', e => {
  if (!hasFiles(e)) return;
  e.preventDefault();
  clearTimeout(dropT);
  $('drop').hidden = true;
  filesFromDrop(e.dataTransfer).then(enqueue);
});

// ---------------------------------------------------------------- visor (el botón "atrás" del celular lo cierra)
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
  if (box.hidden) {
    box.hidden = false;
    document.body.classList.add('lock');
    history.pushState({box: 1}, '');
  }
}
function hideBox() { stopMedia(); box.hidden = true; document.body.classList.remove('lock'); }
function closeBox() { if (history.state && history.state.box) history.back(); else hideBox(); }
addEventListener('popstate', () => { if (!box.hidden) hideBox(); });
$('prev').onclick = () => openBox(cur + 1);   // más nuevo (la grilla va de nuevo a antiguo)
$('next').onclick = () => openBox(cur - 1);   // más antiguo
$('close').onclick = closeBox;
document.addEventListener('keydown', e => {
  if (box.hidden) return;
  if (e.key === 'Escape') closeBox();
  if (e.key === 'ArrowLeft') openBox(cur + 1);
  if (e.key === 'ArrowRight') openBox(cur - 1);
});
let x0 = null;
bimg.addEventListener('touchstart', e => { x0 = e.touches.length === 1 ? e.touches[0].clientX : null; }, {passive: true});
bimg.addEventListener('touchend', e => {
  if (x0 === null || window.visualViewport?.scale > 1.05) { x0 = null; return; }   // sin cambiar de foto si está con zoom
  const dx = e.changedTouches[0].clientX - x0; x0 = null;
  if (Math.abs(dx) > 50) openBox(dx > 0 ? cur + 1 : cur - 1);
});

// ---------------------------------------------------------------- administración (solo con token de admin)
async function del(fs) {
  const fd = new FormData();
  fs.forEach(f => fd.append('f[]', f));
  try {
    const r = await fetch(api('a=del'), {method: 'POST', body: fd});
    const j = await r.json();
    if (!j.ok) throw new Error(j.error);
    st.textContent = `🗑 ${j.deleted} archivo(s) borrado(s)`;
  } catch (e) { st.textContent = 'Error al borrar: ' + e.message; }
  await poll();
}
function toggleSel(f) {
  sel.has(f) ? sel.delete(f) : sel.add(f);
  tiles.get(f)?.classList.toggle('sel', sel.has(f));
  refresh();
}
if (ADMIN) {
  $('sharebtn').onclick = async () => {
    const v = shared ? 0 : 1;
    if (!confirm(v ? '¿Compartir TODAS las fotos con todos los visitantes?'
                   : '¿Volver a privado? Cada visitante verá solo lo que subió.')) return;
    const fd = new FormData(); fd.append('v', v);
    try {
      const j = await (await fetch(api('a=share'), {method: 'POST', body: fd})).json();
      if (!j.ok) throw new Error(j.error);
    } catch (e) { st.textContent = 'Error: ' + e.message; }
    await poll();
  };
  $('selbtn').onclick = () => {
    selMode = !selMode;
    if (!selMode) { sel.forEach(f => tiles.get(f)?.classList.remove('sel')); sel.clear(); }
    refresh();
  };
  $('delsel').onclick = async () => {
    if (!sel.size || !confirm(`¿Borrar ${sel.size} archivo(s)? No se puede deshacer.`)) return;
    await del([...sel]);
    sel.forEach(f => tiles.get(f)?.classList.remove('sel'));
    selMode = false; sel.clear(); refresh();
  };
  $('bdel').onclick = async () => {
    const it = items[cur];
    if (it && confirm('¿Borrar este archivo? No se puede deshacer.')) await del([it.f]);
  };
}

// ---------------------------------------------------------------- presentación para proyector (solo admin)
// Pantalla completa, avance automático con fundido, videos completos, y lo recién subido entra primero.
const SH = {on: false, order: [], pos: -1, fresh: [], cur: null, timer: 0, paused: false, reset: false, layer: 0, wake: null, idleT: 0,
            cfg: {ms: 5000, random: false, videos: true, sound: true, names: true, zoom: false}};
try { Object.assign(SH.cfg, JSON.parse(localStorage.getItem('show') || '{}')); } catch (e) {}
const showOk = it => SH.cfg.videos || !it.v;
const shuffle = a => { for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; };

function showBuild(keep) {                       // orden de la presentación (cronológico o aleatorio)
  SH.order = items.filter(showOk).map(x => x.f);
  if (SH.cfg.random) shuffle(SH.order);
  SH.pos = keep ? SH.order.indexOf(keep) : -1;
  SH.fresh = [];
}
function showAdded(it) { if (SH.on && !SH.reset && showOk(it)) SH.fresh.push(it.f); }
function showRemoved(f) {
  if (!SH.on) return;
  SH.fresh = SH.fresh.filter(x => x !== f);
  const i = SH.order.indexOf(f);
  if (i >= 0) { SH.order.splice(i, 1); if (i <= SH.pos) SH.pos--; }
  if (SH.cur === f) showStep(1);
}
function progress(ms) {
  const b = $('sbar');
  b.style.transition = 'none'; b.style.width = '0';
  if (!ms) return;
  void b.offsetWidth;
  b.style.transition = `width ${ms}ms linear`; b.style.width = '100%';
}
function schedule() {
  clearTimeout(SH.timer);
  progress(SH.paused ? 0 : SH.cfg.ms);
  if (!SH.paused) SH.timer = setTimeout(() => showStep(1), SH.cfg.ms);
}
function stopVideo() { const v = $('sv'); v.pause(); v.onended = v.onerror = null; v.removeAttribute('src'); v.load(); v.hidden = true; }
function showStep(step) {
  if (!SH.on) return;
  clearTimeout(SH.timer);
  let f = null;
  if (step > 0 && SH.fresh.length) {             // lo recién subido se muestra a continuación
    f = SH.fresh.shift();
    SH.order.splice(SH.pos + 1, 0, f);
    SH.pos++;
  } else if (SH.order.length) {
    let p = SH.pos + step;
    if (p >= SH.order.length) { p = 0; if (SH.cfg.random) shuffle(SH.order); }
    if (p < 0) p = SH.order.length - 1;
    SH.pos = p; f = SH.order[p];
  }
  if (!f) {                                      // aún no hay nada: esperar a que suban
    SH.cur = null; stopVideo(); $('s0').classList.remove('on'); $('s1').classList.remove('on');
    $('smsg').textContent = 'Esperando fotos…'; $('scap').textContent = ''; $('scount').textContent = '';
    progress(0);
    SH.timer = setTimeout(() => showStep(1), 3000);
    return;
  }
  const it = items.find(x => x.f === f);
  if (!it) { SH.order.splice(SH.pos, 1); SH.pos--; return showStep(1); }
  $('smsg').textContent = '';
  showRender(it);
}
function showRender(it) {
  SH.cur = it.f;
  const url = api('a=o&f=' + it.f), layers = [$('s0'), $('s1')], sv = $('sv');
  $('scap').textContent = SH.cfg.names
    ? [it.n, new Date(it.t * 1000).toLocaleString('es-CL', {dateStyle: 'medium', timeStyle: 'short'})].filter(Boolean).join(' · ') : '';
  $('scount').textContent = (SH.pos + 1) + ' / ' + SH.order.length;
  if (it.v) {
    layers.forEach(l => l.classList.remove('on'));
    stopVideo();
    sv.hidden = false; sv.muted = !SH.cfg.sound; sv.src = url;
    const skip = () => { if (SH.cur === it.f) SH.timer = setTimeout(() => showStep(1), 1000); };   // formato no soportado: saltar
    sv.onended = () => showStep(1);
    sv.onerror = skip;
    progress(0);
    if (!SH.paused) sv.play().catch(err => {     // si el navegador bloquea el sonido, reintenta en silencio
      if (SH.cur !== it.f || err.name === 'AbortError') return;
      sv.muted = true; sv.play().catch(skip);
    });
    return;
  }
  const nx = layers[1 - SH.layer];
  nx.onload = () => {
    if (SH.cur !== it.f || !SH.on) return;       // ya se avanzó mientras cargaba
    stopVideo();
    $('show').style.setProperty('--ms', (SH.cfg.ms + 900) + 'ms');
    nx.classList.remove('kb'); void nx.offsetWidth; nx.classList.toggle('kb', SH.cfg.zoom);
    nx.classList.add('on'); layers[SH.layer].classList.remove('on');
    SH.layer = 1 - SH.layer;
    schedule();
    preload();
  };
  nx.onerror = () => { if (SH.cur === it.f) SH.timer = setTimeout(() => showStep(1), 1000); };
  if (nx.getAttribute('src') === url && nx.complete && nx.naturalWidth) nx.onload(); else nx.src = url;
}
function preload() {                             // deja lista la siguiente foto para que no haya pausa
  const f = SH.fresh[0] || SH.order[(SH.pos + 1) % SH.order.length];
  const it = f && items.find(x => x.f === f);
  if (it && !it.v) new Image().src = api('a=o&f=' + it.f);
}
function showPause(p) {
  SH.paused = p;
  $('splay').textContent = p ? '▶' : '⏸';
  const it = items.find(x => x.f === SH.cur);
  if (it && it.v) { p ? $('sv').pause() : $('sv').play().catch(() => {}); }
  else if (p) { clearTimeout(SH.timer); progress(0); }
  else if (SH.cur) schedule();
}
function showIdle() {                            // controles y cursor se ocultan tras 2,5 s sin mover el mouse
  $('show').classList.remove('idle');
  clearTimeout(SH.idleT);
  SH.idleT = setTimeout(() => $('show').classList.add('idle'), 2500);
}
function keepAwake() { navigator.wakeLock?.request('screen').then(l => { SH.wake = l; }).catch(() => {}); }
function toggleFs() {
  if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
  else $('show').requestFullscreen?.().catch(() => {});
}
function showStart() {
  $('show').hidden = false;
  $('show').requestFullscreen?.().catch(() => {});   // dentro del clic: el navegador lo exige
  showBuild(null);
  Object.assign(SH, {on: true, paused: false, cur: null});
  $('splay').textContent = '⏸';
  document.body.classList.add('lock');
  keepAwake();
  showIdle();
  showStep(1);
}
function showStop() {
  SH.on = false;
  clearTimeout(SH.timer); clearTimeout(SH.idleT);
  stopVideo();
  ['s0', 's1'].forEach(id => { $(id).classList.remove('on'); $(id).removeAttribute('src'); });
  $('show').hidden = true;
  document.body.classList.remove('lock');
  if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
  SH.wake?.release().catch(() => {}); SH.wake = null;
}
if (ADMIN) {
  const saveCfg = () => { try { localStorage.setItem('show', JSON.stringify(SH.cfg)); } catch (e) {} };
  const bind = (id, key, after) => {
    const el = $(id);
    el.checked = !!SH.cfg[key];
    el.onchange = () => { SH.cfg[key] = el.checked; saveCfg(); after?.(); };
  };
  $('sms').value = String(SH.cfg.ms);
  $('sms').onchange = () => { SH.cfg.ms = +$('sms').value; saveCfg(); if (!SH.paused && SH.cur && !$('sv').src) schedule(); };
  bind('srandom', 'random', () => showBuild(SH.cur));
  bind('svideos', 'videos', () => { showBuild(SH.cur); if (!SH.cfg.videos && SH.pos < 0) showStep(1); });
  bind('ssound', 'sound', () => { $('sv').muted = !SH.cfg.sound; });
  bind('snames', 'names', () => { const it = items.find(x => x.f === SH.cur); if (it) $('scap').textContent = SH.cfg.names ? [it.n, new Date(it.t * 1000).toLocaleString('es-CL', {dateStyle: 'medium', timeStyle: 'short'})].filter(Boolean).join(' · ') : ''; });
  bind('szoom', 'zoom');
  $('showbtn').onclick = showStart;
  $('sx').onclick = showStop;
  $('sprev').onclick = () => showStep(-1);
  $('snext').onclick = () => showStep(1);
  $('splay').onclick = () => showPause(!SH.paused);
  $('sfs').onclick = toggleFs;
  ['mousemove', 'touchstart', 'click'].forEach(ev => $('show').addEventListener(ev, showIdle, {passive: true}));
  document.addEventListener('visibilitychange', () => { if (SH.on && !document.hidden) keepAwake(); });
  document.addEventListener('keydown', e => {
    if (!SH.on) return;
    if (e.key === 'Escape') showStop();
    else if (e.key === ' ') { e.preventDefault(); showPause(!SH.paused); }
    else if (e.key === 'ArrowRight') showStep(1);
    else if (e.key === 'ArrowLeft') showStep(-1);
    else if (e.key === 'f' || e.key === 'F') toggleFs();
    else return;
    e.stopPropagation(); showIdle();
  }, true);
}
</script>
</body>
</html>
