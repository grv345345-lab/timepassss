<?php
/*
 * Mini Drive - basic procedural PHP, no login, no database.
 * Metadata -> storage/meta.json, files -> storage/files/<id>
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');

define('DATA_DIR', __DIR__ . '/storage');
define('FILES_DIR', DATA_DIR . '/files');
define('TMP_DIR', DATA_DIR . '/tmp');
define('META_FILE', DATA_DIR . '/meta.json');

/* ---- URL se download (remote upload) settings ---- */
define('ALLOW_REMOTE', true);           // false = feature band
define('REMOTE_MAX_BYTES', 0);          // 0 = koi limit nahi, warna max bytes (e.g. 2*1024*1024*1024)
define('REMOTE_ALLOW_PRIVATE', false);  // true = localhost/LAN ke URLs bhi chalenge (risky, sirf private server par)

/* ---------- setup ---------- */
foreach ([DATA_DIR, FILES_DIR, TMP_DIR] as $d) {
    if (!is_dir($d)) @mkdir($d, 0755, true);
}
if (!is_file(DATA_DIR . '/.htaccess')) {
    // storage ko direct URL se access hone se roko (sab kuch index.php se serve hoga)
    @file_put_contents(DATA_DIR . '/.htaccess',
        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}
if (!is_file(META_FILE)) @file_put_contents(META_FILE, '{}');

/* ---------- helpers ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function meta_read() {
    $fp = fopen(META_FILE, 'r');
    flock($fp, LOCK_SH);
    $m = json_decode(stream_get_contents($fp), true);
    flock($fp, LOCK_UN);
    fclose($fp);
    return is_array($m) ? $m : [];
}

// read-modify-write ek lock ke andar, taaki 2 uploads ek saath aaye to data na bigde
function meta_update($fn) {
    $fp = fopen(META_FILE, 'c+');
    flock($fp, LOCK_EX);
    $m = json_decode(stream_get_contents($fp), true);
    if (!is_array($m)) $m = [];
    $res = $fn($m);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $res;
}

function clean_name($n) {
    $n = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', (string)$n);
    $n = trim($n);
    if (function_exists('mb_substr')) $n = mb_substr($n, 0, 200); else $n = substr($n, 0, 200);
    return ($n === '' || $n === '.' || $n === '..') ? '' : $n;
}

function json_out($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr);
    exit;
}

function human_size($b) {
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return ($i ? round($b, 1) : (int)$b) . ' ' . $u[$i];
}

function get_mime($name) {
    $map = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
        'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'flac' => 'audio/flac',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'log' => 'text/plain', 'md' => 'text/plain',
        'json' => 'application/json', 'csv' => 'text/csv',
    ];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return $map[$ext] ?? 'application/octet-stream';
}

function kind_of($mime) {
    if (strpos($mime, 'image/') === 0) return 'image';
    if (strpos($mime, 'video/') === 0) return 'video';
    if (strpos($mime, 'audio/') === 0) return 'audio';
    if ($mime === 'application/pdf') return 'pdf';
    if ($mime === 'text/plain') return 'text';
    return 'other';
}

function delete_tree(&$m, $id) {
    foreach ($m as $cid => $it) {
        if ($it['parent'] === $id) delete_tree($m, $cid);
    }
    if (isset($m[$id])) {
        if ($m[$id]['type'] === 'file') @unlink(FILES_DIR . '/' . $id);
        unset($m[$id]);
    }
}

// "Home / A / B" type path label (search results ke liye)
function path_label($meta, $parent) {
    $parts = [];
    $g = 0;
    while ($parent !== '' && isset($meta[$parent]) && $g++ < 50) {
        array_unshift($parts, $meta[$parent]['name']);
        $parent = $meta[$parent]['parent'];
    }
    return 'Home' . ($parts ? ' / ' . implode(' / ', $parts) : '');
}

function ids_from_post() {
    $ids = json_decode($_POST['ids'] ?? '[]', true);
    if (!is_array($ids)) return [];
    return array_values(array_filter($ids, 'is_string'));
}

// file serve (Range support => video seek/stream chalega)
function serve_file($it, $download) {
    $path = FILES_DIR . '/' . $it['id'];
    if (!is_file($path)) { http_response_code(404); exit('Not found'); }
    $size = filesize($path);
    $start = 0;
    $end = $size - 1;
    $status = 200;

    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $r)) {
        if ($r[1] === '') {
            $start = max(0, $size - (int)$r[2]);
        } else {
            $start = (int)$r[1];
            if ($r[2] !== '') $end = min($end, (int)$r[2]);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $status = 206;
    }

    $mime = get_mime($it['name']);
    $inline = !$download && kind_of($mime) !== 'other';
    $fname = $it['name'];
    $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fname);

    http_response_code($status);
    header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    if ($mime === 'image/svg+xml' || $mime === 'text/plain') header("Content-Security-Policy: sandbox"); // script na chale
    header('Content-Encoding: identity');
    header('Cache-Control: private, max-age=0');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($fname));
    header('Content-Length: ' . ($end - $start + 1));
    if ($status === 206) header("Content-Range: bytes $start-$end/$size");

    @ini_set('zlib.output_compression', 'Off');
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp) && !connection_aborted()) {
        $buf = fread($fp, min(8192 * 16, $left));
        if ($buf === false) break;
        echo $buf;
        $left -= strlen($buf);
        flush();
    }
    fclose($fp);
    exit;
}

/* ---------- remote download helpers ---------- */
function ip_is_public($ip) {
    if (REMOTE_ALLOW_PRIVATE) return true;
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    if (strpos($ip, ':') !== false) { // IPv6: mapped/translated/link-local/ULA block
        return !preg_match('/^(::ffff:|64:ff9b:|fe[89ab]|f[cd])/i', $ip);
    }
    $l = ip2long($ip);
    if ($l >= ip2long('100.64.0.0') && $l <= ip2long('100.127.255.255')) return false; // CGNAT
    return true;
}

// URL ko check karo (SSRF se bachne ke liye): sirf http/https, public IP, safe ports
function remote_check_url($url, &$why) {
    $u = parse_url($url);
    if (!$u || empty($u['host']) || empty($u['scheme'])) { $why = 'URL galat hai'; return null; }
    $scheme = strtolower($u['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') { $why = 'Sirf http/https links chalenge'; return null; }
    if (isset($u['user']) || isset($u['pass'])) { $why = 'Username/password wale URL allowed nahi'; return null; }
    $port = $u['port'] ?? ($scheme === 'https' ? 443 : 80);
    if (!REMOTE_ALLOW_PRIVATE && !in_array($port, [80, 443, 8080, 8443], true)) { $why = 'Port ' . $port . ' allowed nahi'; return null; }
    $host = trim($u['host'], '[]');
    $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if ($literal) {
        $ips = [$host];
    } else {
        if (preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*$/i', $host)) { $why = 'Host galat hai'; return null; } // decimal/hex IP tricks
        $ips = gethostbynamel($host);
        if (!$ips) { $why = 'Domain resolve nahi hua'; return null; }
    }
    foreach ($ips as $ip) {
        if (!ip_is_public($ip)) { $why = 'Private/internal address allowed nahi'; return null; }
    }
    return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'literal' => $literal];
}

function abs_url($base, $loc) {
    if (preg_match('#^https?://#i', $loc)) return $loc;
    $u = parse_url($base);
    $root = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    if (strpos($loc, '//') === 0) return $u['scheme'] . ':' . $loc;
    if ($loc[0] === '/') return $root . $loc;
    return $root . rtrim(dirname($u['path'] ?? '/'), '/') . '/' . $loc;
}

function name_from_headers($cd, $url) {
    $n = '';
    if (preg_match("/filename\\*\\s*=\\s*UTF-8''([^;]+)/i", $cd, $m)) $n = rawurldecode(trim($m[1], ' "'));
    elseif (preg_match('/filename\s*=\s*"?([^";]+)"?/i', $cd, $m)) $n = trim($m[1]);
    if ($n === '') $n = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
    $n = clean_name(basename(str_replace('\\', '/', $n)));
    return $n === '' ? 'download' : $n;
}

// URL se file tmp me utaro. Redirects khud follow karte hain taaki har hop par IP check ho sake.
function remote_fetch($url, $job) {
    $jobFile = TMP_DIR . '/job_' . $job . '.json';
    $cancel = TMP_DIR . '/job_' . $job . '.cancel';
    $part = TMP_DIR . '/' . $job . '.part';
    $fail = function ($msg) use ($part) { @unlink($part); return ['err' => $msg]; };

    for ($hop = 0; $hop <= 5; $hop++) {
        $chk = remote_check_url($url, $why);
        if (!$chk) return $fail($why);

        $st = ['status' => 0, 'loc' => '', 'len' => 0, 'cd' => ''];
        $out = null;
        $written = 0;
        $lastT = 0;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_LOW_SPEED_LIMIT => 1024,   // 60 sec tak 1KB/s se kam => stuck maan ke band
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (MiniDrive)',
            CURLOPT_PROXY => '',               // env proxy ignore, hamari checked IP par hi jao
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$st) {
                $t = trim($line);
                if (stripos($t, 'HTTP/') === 0) {
                    preg_match('/\s(\d{3})/', $t, $m);
                    $st = ['status' => (int)($m[1] ?? 0), 'loc' => '', 'len' => 0, 'cd' => ''];
                } elseif (stripos($t, 'location:') === 0) $st['loc'] = trim(substr($t, 9));
                elseif (stripos($t, 'content-length:') === 0) $st['len'] = (int)trim(substr($t, 15));
                elseif (stripos($t, 'content-disposition:') === 0) $st['cd'] = trim(substr($t, 20));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, $data) use (&$st, &$out, &$written, $part) {
                if ($st['status'] !== 200) return strlen($data); // redirect/error body ignore
                if ($out === null) $out = fopen($part, 'wb');
                $n = fwrite($out, $data);
                $written += $n;
                if (REMOTE_MAX_BYTES && $written > REMOTE_MAX_BYTES) return 0;
                return $n === strlen($data) ? $n : 0;
            },
            CURLOPT_PROGRESSFUNCTION => function ($c, $dt, $dn) use (&$st, &$written, &$lastT, $jobFile, $cancel) {
                $now = microtime(true);
                if ($now - $lastT < 0.4) return 0;
                $lastT = $now;
                clearstatcache(true, $cancel);
                if (file_exists($cancel)) return 1; // user ne cancel dabaya
                if ($st['status'] === 200) {
                    @file_put_contents($jobFile, json_encode(['state' => 'downloading', 'done' => $written,
                        'total' => $st['len'] ?: (int)$dt]), LOCK_EX);
                }
                return 0;
            },
        ]);
        if (!$chk['literal']) curl_setopt($ch, CURLOPT_RESOLVE, [$chk['host'] . ':' . $chk['port'] . ':' . $chk['ip']]);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($out) fclose($out);

        clearstatcache(true, $cancel);
        if (file_exists($cancel)) return $fail('Download cancel kiya');
        if ($errno) {
            if (REMOTE_MAX_BYTES && $written > REMOTE_MAX_BYTES) return $fail('File size limit se badi hai');
            return $fail('Download fail: ' . $cerr);
        }
        if ($st['status'] >= 300 && $st['status'] < 400 && $st['loc'] !== '') {
            $url = abs_url($url, $st['loc']);
            @unlink($part);
            continue;
        }
        if ($st['status'] !== 200) return $fail('Server ne HTTP ' . $st['status'] . ' diya');
        if ($out === null) file_put_contents($part, ''); // 0 byte file
        return ['part' => $part, 'size' => $written, 'cd' => $st['cd'], 'url' => $url];
    }
    return $fail('Bahut zyada redirects');
}

/* ---------- actions ---------- */
$a = $_GET['a'] ?? '';

// direct URL: index.php/f/<id>/<filename>  (filename sirf dikhane ke liye, file id se milti hai)
$pi = $_SERVER['PATH_INFO'] ?? '';
if ($pi === '' && isset($_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'])) {
    $ru = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (strpos($ru, $_SERVER['SCRIPT_NAME'] . '/') === 0) $pi = substr($ru, strlen($_SERVER['SCRIPT_NAME']));
}
if (preg_match('#^/f/([a-f0-9]{16})(/|$)#', $pi, $pm)) { $a = 'view'; $_GET['id'] = $pm[1]; }
if ($a === 'view' && isset($_GET['dl'])) $a = 'download'; // ?dl=1 lagao to download hogi

function direct_url($it) {
    return $_SERVER['SCRIPT_NAME'] . '/f/' . $it['id'] . '/' . rawurlencode($it['name']);
}
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($a === 'view' || $a === 'download') {
    $m = meta_read();
    $id = $_GET['id'] ?? '';
    if (!isset($m[$id]) || $m[$id]['type'] !== 'file') { http_response_code(404); exit('Not found'); }
    serve_file($m[$id], $a === 'download');
}

if ($a === 'upload' && $isPost) {
    $uid = $_POST['uid'] ?? '';
    if (!preg_match('/^[a-f0-9]{16,32}$/', $uid)) json_out(['ok' => false, 'error' => 'bad uid'], 400);
    $offset = (int)($_POST['offset'] ?? 0);
    $total = (int)($_POST['total'] ?? 0);
    $name = clean_name($_POST['name'] ?? '');
    $parent = $_POST['parent'] ?? '';
    if ($name === '') json_out(['ok' => false, 'error' => 'bad name'], 400);

    $m = meta_read();
    if ($parent !== '' && (!isset($m[$parent]) || $m[$parent]['type'] !== 'folder')) {
        json_out(['ok' => false, 'error' => 'folder nahi mila'], 400);
    }

    $tmp = TMP_DIR . '/' . $uid;
    if ($offset === 0) @file_put_contents($tmp, '');
    clearstatcache(true, $tmp);
    if (!is_file($tmp) || filesize($tmp) !== $offset) {
        json_out(['ok' => false, 'error' => 'chunk order mismatch'], 409);
    }

    if ($total > 0) {
        if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
            json_out(['ok' => false, 'error' => 'chunk upload fail (php limit?)'], 400);
        }
        $in = fopen($_FILES['chunk']['tmp_name'], 'rb');
        $out = fopen($tmp, 'ab');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        clearstatcache(true, $tmp);
    }

    $got = filesize($tmp);
    if ($got < $total) json_out(['ok' => true, 'done' => false, 'received' => $got]);

    // last chunk -> finalize
    $id = bin2hex(random_bytes(8));
    rename($tmp, FILES_DIR . '/' . $id);
    $mime = get_mime($name);
    meta_update(function (&$mm) use ($id, $name, $parent, $got, $mime) {
        $mm[$id] = ['id' => $id, 'type' => 'file', 'name' => $name, 'parent' => $parent,
                    'size' => $got, 'mime' => $mime, 'created' => time()];
    });
    json_out(['ok' => true, 'done' => true, 'id' => $id]);
}

if ($a === 'mkdir' && $isPost) {
    $name = clean_name($_POST['name'] ?? '');
    $parent = $_POST['parent'] ?? '';
    $ensure = !empty($_POST['ensure']); // folder upload: same naam ka folder ho to wahi use karo
    if ($name === '') json_out(['ok' => false, 'error' => 'Naam daalo'], 400);
    $res = meta_update(function (&$mm) use ($name, $parent, $ensure) {
        if ($parent !== '' && (!isset($mm[$parent]) || $mm[$parent]['type'] !== 'folder')) {
            return ['err' => 'Parent folder nahi mila'];
        }
        if ($ensure) {
            foreach ($mm as $it) {
                if ($it['type'] === 'folder' && $it['parent'] === $parent && $it['name'] === $name) return ['id' => $it['id']];
            }
        }
        $id = bin2hex(random_bytes(8));
        $mm[$id] = ['id' => $id, 'type' => 'folder', 'name' => $name, 'parent' => $parent,
                    'size' => 0, 'mime' => '', 'created' => time()];
        return ['id' => $id];
    });
    isset($res['err']) ? json_out(['ok' => false, 'error' => $res['err']], 400) : json_out(['ok' => true, 'id' => $res['id']]);
}

if ($a === 'rename' && $isPost) {
    $id = $_POST['id'] ?? '';
    $name = clean_name($_POST['name'] ?? '');
    if ($name === '') json_out(['ok' => false, 'error' => 'Naam daalo'], 400);
    meta_update(function (&$mm) use ($id, $name) {
        if (isset($mm[$id])) {
            $mm[$id]['name'] = $name;
            if ($mm[$id]['type'] === 'file') $mm[$id]['mime'] = get_mime($name);
        }
    });
    json_out(['ok' => true]);
}

if ($a === 'delete' && $isPost) {
    $ids = ids_from_post();
    meta_update(function (&$mm) use ($ids) {
        foreach ($ids as $id) delete_tree($mm, $id);
    });
    json_out(['ok' => true]);
}

// files/folders ko ek folder se dusre me move karo (sirf meta.json badalta hai, disk par kuch nahi hilta)
if ($a === 'move' && $isPost) {
    $ids = ids_from_post();
    $dest = $_POST['dest'] ?? '';
    $err = meta_update(function (&$mm) use ($ids, $dest) {
        if ($dest !== '' && (!isset($mm[$dest]) || $mm[$dest]['type'] !== 'folder')) return 'Destination folder nahi mila';
        foreach ($ids as $id) {
            if (!isset($mm[$id]) || $mm[$id]['type'] !== 'folder') continue;
            $p = $dest;
            $g = 0;
            while ($p !== '' && $g++ < 100) {
                if ($p === $id) return 'Folder ko apne hi andar move nahi kar sakte';
                $p = $mm[$p]['parent'] ?? '';
            }
        }
        foreach ($ids as $id) {
            if (isset($mm[$id])) $mm[$id]['parent'] = $dest;
        }
        return '';
    });
    $err ? json_out(['ok' => false, 'error' => $err], 400) : json_out(['ok' => true]);
}

// URL se server par direct download. Request tab tak chalti hai jab tak download poora na ho;
// progress alag request (remote_status) se poll hota hai.
if ($a === 'remote' && $isPost) {
    if (!ALLOW_REMOTE) json_out(['ok' => false, 'error' => 'Yeh feature band hai'], 403);
    if (!function_exists('curl_init')) json_out(['ok' => false, 'error' => 'Server par PHP cURL extension nahi hai'], 500);
    $job = $_POST['job'] ?? '';
    if (!preg_match('/^[a-f0-9]{16,32}$/', $job)) json_out(['ok' => false, 'error' => 'bad job'], 400);
    $url = trim((string)($_POST['url'] ?? ''));
    $parent = $_POST['parent'] ?? '';
    $m = meta_read();
    if ($parent !== '' && (!isset($m[$parent]) || $m[$parent]['type'] !== 'folder')) {
        json_out(['ok' => false, 'error' => 'folder nahi mila'], 400);
    }
    ignore_user_abort(true); // tab band ho jaye tab bhi download poora ho
    @set_time_limit(0);
    $jobFile = TMP_DIR . '/job_' . $job . '.json';
    @file_put_contents($jobFile, json_encode(['state' => 'connecting', 'done' => 0, 'total' => 0]));

    $res = remote_fetch($url, $job);
    @unlink($jobFile);
    @unlink(TMP_DIR . '/job_' . $job . '.cancel');
    if (isset($res['err'])) json_out(['ok' => false, 'error' => $res['err']], 400);

    $name = clean_name($_POST['name'] ?? '');
    if ($name === '') $name = name_from_headers($res['cd'], $res['url']);
    $id = bin2hex(random_bytes(8));
    rename($res['part'], FILES_DIR . '/' . $id);
    $size = filesize(FILES_DIR . '/' . $id);
    $mime = get_mime($name);
    meta_update(function (&$mm) use ($id, $name, $parent, $size, $mime) {
        $mm[$id] = ['id' => $id, 'type' => 'file', 'name' => $name, 'parent' => $parent,
                    'size' => $size, 'mime' => $mime, 'created' => time()];
    });
    json_out(['ok' => true, 'id' => $id, 'name' => $name]);
}

if ($a === 'remote_status') {
    $job = $_GET['job'] ?? '';
    if (!preg_match('/^[a-f0-9]{16,32}$/', $job)) json_out(['state' => 'none'], 400);
    $f = TMP_DIR . '/job_' . $job . '.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    json_out(is_array($d) ? $d : ['state' => 'connecting', 'done' => 0, 'total' => 0]);
}

if ($a === 'remote_cancel' && $isPost) {
    $job = $_POST['job'] ?? '';
    if (preg_match('/^[a-f0-9]{16,32}$/', $job)) @file_put_contents(TMP_DIR . '/job_' . $job . '.cancel', '1');
    json_out(['ok' => true]);
}

/* ---------- page ---------- */
$meta = meta_read();
$cur = $_GET['f'] ?? '';
if ($cur !== '' && (!isset($meta[$cur]) || $meta[$cur]['type'] !== 'folder')) $cur = '';
$q = trim((string)($_GET['q'] ?? ''));
$s = in_array($_GET['s'] ?? '', ['name', 'size', 'date'], true) ? $_GET['s'] : 'name';
$desc = ($_GET['d'] ?? '') === 'desc';

function url_with($over) {
    global $cur, $s, $desc, $q;
    $p = array_merge(['f' => $cur, 's' => $s, 'd' => $desc ? 'desc' : 'asc', 'q' => $q], $over);
    if (($p['f'] ?? '') === '') unset($p['f']);
    if (($p['s'] ?? '') === 'name') unset($p['s']);
    if (($p['d'] ?? '') === 'asc') unset($p['d']);
    if (($p['q'] ?? '') === '') unset($p['q']);
    return '?' . http_build_query($p);
}

// breadcrumb
$crumbs = [];
$p = $cur;
$guard = 0;
while ($p !== '' && isset($meta[$p]) && $guard++ < 50) {
    array_unshift($crumbs, $meta[$p]);
    $p = $meta[$p]['parent'];
}

// items: search ho to poore drive me, warna current folder me
if ($q !== '') {
    $items = array_filter($meta, function ($it) use ($q) { return stripos($it['name'], $q) !== false; });
} else {
    $items = array_filter($meta, function ($it) use ($cur) { return $it['parent'] === $cur; });
}
usort($items, function ($x, $y) use ($s, $desc) {
    if ($x['type'] !== $y['type']) return $x['type'] === 'folder' ? -1 : 1; // folders hamesha pehle
    if ($s === 'size') $c = $x['size'] <=> $y['size'];
    elseif ($s === 'date') $c = $x['created'] <=> $y['created'];
    else $c = strcasecmp($x['name'], $y['name']);
    if ($c === 0) $c = strcasecmp($x['name'], $y['name']);
    return $desc ? -$c : $c;
});
$totalSize = array_sum(array_column($meta, 'size'));

$allFolders = [];
foreach ($meta as $it) {
    if ($it['type'] === 'folder') $allFolders[] = ['id' => $it['id'], 'name' => $it['name'], 'parent' => $it['parent']];
}

$sortOpts = [
    ['Name A → Z', 'name', 'asc'], ['Name Z → A', 'name', 'desc'],
    ['Newest first', 'date', 'desc'], ['Oldest first', 'date', 'asc'],
    ['Largest first', 'size', 'desc'], ['Smallest first', 'size', 'asc'],
];
?>
<!DOCTYPE html>
<html lang="hi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mini Drive</title>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f6f7f9;color:#1f2430}
header{background:#fff;border-bottom:1px solid #e3e6ec;padding:12px 20px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
header h1{font-size:18px;margin:0 10px 0 0}
.sp{flex:1}
.btn{border:1px solid #cfd5df;background:#fff;color:#1f2430;padding:8px 14px;border-radius:8px;font-size:14px;cursor:pointer;text-decoration:none;display:inline-block}
.btn:hover{background:#eef1f6}
.btn.pri{background:#2563eb;border-color:#2563eb;color:#fff}
.btn.pri:hover{background:#1d4fd0}
.btn.danger{color:#b91c1c}
.btn.sm{padding:5px 10px;font-size:13px}
input[type=search],select{border:1px solid #cfd5df;border-radius:8px;padding:8px 10px;font-size:14px;background:#fff}
input[type=search]{width:180px}
main{max-width:1100px;margin:0 auto;padding:18px 20px 80px}
.crumbs{font-size:14px;margin-bottom:12px;color:#5b6475}
.crumbs a{color:#2563eb;text-decoration:none;padding:2px 4px;border-radius:5px}
.crumbs a:hover{text-decoration:underline}
.over{outline:2px dashed #2563eb;background:#dbe7ff !important}
.bar2{display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap}
.stat{font-size:12px;color:#7a8396}
#selbar{display:none;position:sticky;top:0;z-index:20;background:#1f2430;color:#fff;border-radius:10px;padding:8px 12px;margin-bottom:12px;align-items:center;gap:8px;flex-wrap:wrap}
#selbar .btn{background:#2d3444;border-color:#3b4458;color:#fff}
#selbar .btn:hover{background:#3b4458}
#selbar .btn.danger{color:#fca5a5}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}
.card{position:relative;background:#fff;border:1px solid #e3e6ec;border-radius:12px;overflow:hidden;display:flex;flex-direction:column}
.card.picked{border-color:#2563eb;box-shadow:0 0 0 2px #2563eb55}
.card .sel{position:absolute;top:8px;left:8px;width:18px;height:18px;z-index:2;cursor:pointer;opacity:.0}
.card:hover .sel,.card.picked .sel,body.selmode .card .sel{opacity:1}
.thumb{position:relative;height:110px;display:flex;align-items:center;justify-content:center;background:#f0f2f6;font-size:44px;cursor:pointer;overflow:hidden;text-decoration:none;color:inherit}
.thumb img,.thumb video{width:100%;height:100%;object-fit:cover;pointer-events:none}
.thumb.v::after{content:"▶";position:absolute;right:8px;bottom:8px;width:26px;height:26px;border-radius:50%;background:rgba(0,0,0,.55);color:#fff;font-size:11px;display:flex;align-items:center;justify-content:center;padding-left:2px}
.info{padding:8px 10px;font-size:13px;min-width:0;flex:1}
.nm{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sub{color:#7a8396;font-size:12px;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.acts{display:flex;gap:3px;padding:0 8px 8px}
.acts a,.acts button{flex:1;font-size:12px;padding:5px 0;min-width:0;border:1px solid #e3e6ec;border-radius:6px;background:#fff;color:#1f2430;text-decoration:none;text-align:center;cursor:pointer}
.acts a:hover,.acts button:hover{background:#eef1f6}
.acts .del:hover{background:#fee2e2;border-color:#fca5a5}
/* list view */
.grid.list{grid-template-columns:1fr;gap:8px}
.grid.list .card{flex-direction:row;align-items:center}
.grid.list .thumb{width:64px;height:56px;flex:none;font-size:26px}
.grid.list .info{padding:6px 12px}
.grid.list .acts{padding:0 10px 0 0;width:260px;flex:none}
.grid.list .card .sel{top:50%;transform:translateY(-50%);left:6px}
.empty{text-align:center;color:#7a8396;padding:60px 0}
#drop{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(37,99,235,.12);border:3px dashed #2563eb;z-index:50;align-items:center;justify-content:center;font-size:24px;color:#1d4fd0;pointer-events:none}
/* upload panel */
#up{position:fixed;right:16px;bottom:16px;width:380px;max-width:calc(100vw - 32px);background:#fff;border:1px solid #cfd5df;border-radius:12px;box-shadow:0 8px 30px rgba(0,0,0,.15);display:none;z-index:60}
#up .hd{padding:10px 14px;border-bottom:1px solid #e3e6ec;font-weight:600;font-size:14px;display:flex;justify-content:space-between}
#up .bd{padding:10px 14px;max-height:280px;overflow:auto}
.bar{height:8px;background:#e5e9f0;border-radius:99px;overflow:hidden}
.bar i{display:block;height:100%;width:0;background:#2563eb;transition:width .15s}
.bar.ok i{background:#16a34a}.bar.err i{background:#dc2626}
.row{margin:8px 0;font-size:12px}
.row .t{display:flex;justify-content:space-between;gap:8px;margin-bottom:3px}
.row .t span:first-child{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#overall{font-size:13px;margin-bottom:2px}
#eta{font-size:12px;color:#5b6475;margin-bottom:6px}
/* preview modal */
#modal{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:#0b0d12;z-index:100;flex-direction:column;width:100%;height:100%}
#modal .top{display:flex;align-items:center;padding:10px 16px;color:#fff}
#modal .top>*{margin-left:10px}#modal .top>b{margin-left:0}
#modal .top b{flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#modal .top a,#modal .top button{color:#fff;border:1px solid #ffffff55;background:transparent;border-radius:8px;padding:6px 12px;text-decoration:none;cursor:pointer;font-size:14px}
#stage{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 64px 16px;min-height:0}
#stage img,#stage video{max-width:100%;max-height:100%;border-radius:6px}
#stage iframe{width:100%;height:100%;border:0;background:#fff;border-radius:6px}
#stage audio{width:min(600px,100%)}
.nav{position:absolute;top:50%;transform:translateY(-50%);width:44px;height:64px;border:0;border-radius:10px;background:#ffffff22;color:#fff;font-size:28px;cursor:pointer}
.nav:hover{background:#ffffff44}
#prev{left:8px}#next{right:8px}
@media (max-width:640px){
 #modal .top{flex-wrap:wrap;padding:8px 10px}
 #modal .top>b{flex:1 1 100%;margin-bottom:6px}
 #modal .top>*{margin-left:0;margin-right:6px}
 #modal .top a,#modal .top button{padding:5px 8px;font-size:13px}
 #stage{padding:0 8px 8px}
 .nav{width:34px;height:52px;font-size:22px;opacity:.8}
 #prev{left:2px}#next{right:2px}
}
#cnt{color:#ffffffaa;font-size:13px}
/* move modal */
#mv{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(10,12,18,.5);z-index:110;align-items:center;justify-content:center}
#mv .box{background:#fff;border-radius:12px;width:420px;max-width:calc(100vw - 32px);max-height:80vh;display:flex;flex-direction:column}
#mv .hd{padding:12px 16px;border-bottom:1px solid #e3e6ec;font-weight:600}
#mv .lst{overflow:auto;padding:6px}
#mv .lst button{display:block;width:100%;text-align:left;border:0;background:none;padding:9px 12px;border-radius:8px;font-size:14px;cursor:pointer}
#mv .lst button:hover{background:#eef1f6}
#mv .ft{padding:10px 16px;border-top:1px solid #e3e6ec;text-align:right}
#rm{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(10,12,18,.5);z-index:110;align-items:center;justify-content:center}
#rm .box{background:#fff;border-radius:12px;width:460px;max-width:calc(100vw - 32px)}
#rm .hd{padding:12px 16px;border-bottom:1px solid #e3e6ec;font-weight:600}
#rm .bdy{padding:14px 16px;display:flex;flex-direction:column;gap:10px}
#rm .bdy input{width:100%;border:1px solid #cfd5df;border-radius:8px;padding:9px 10px;font-size:14px}
#rm .ft{padding:10px 16px;border-top:1px solid #e3e6ec;text-align:right;display:flex;gap:8px;justify-content:flex-end}
#rmtxt{font-size:13px}#rmeta{font-size:12px;color:#5b6475;margin:2px 0 6px}
#rmerr{color:#b91c1c;font-size:13px;display:none}
#rm .hint{font-size:12px;color:#7a8396}
#toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#1f2430;color:#fff;padding:9px 16px;border-radius:8px;font-size:14px;display:none;z-index:200}
</style>
</head>
<body>

<header>
    <h1>📂 Mini Drive</h1>
    <button class="btn" onclick="newFolder()">＋ New Folder</button>
    <button class="btn pri" onclick="document.getElementById('pick').click()">⬆ Upload Files</button>
    <button class="btn" onclick="document.getElementById('pickdir').click()">⬆ Upload Folder</button>
    <?php if (ALLOW_REMOTE): ?><button class="btn" onclick="openRemote()">🔗 Upload from URL</button><?php endif; ?>
    <input type="file" id="pick" multiple hidden>
    <input type="file" id="pickdir" webkitdirectory multiple hidden>
    <span class="sp"></span>
    <form method="get" style="display:flex;gap:6px">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search files…">
        <button class="btn" type="submit">🔍</button>
    </form>
</header>

<main>
    <div class="crumbs">
        <?php if ($q !== ''): ?>
            <a href="<?= h(url_with(['q' => ''])) ?>">🏠 Home</a> / Search: <b><?= h($q) ?></b> (<?= count($items) ?> mila)
        <?php else: ?>
            <a href="<?= h(url_with(['f' => ''])) ?>" data-drop="">🏠 Home</a>
            <?php foreach ($crumbs as $c): ?>
                / <a href="<?= h(url_with(['f' => $c['id']])) ?>" data-drop="<?= h($c['id']) ?>"><?= h($c['name']) ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="bar2">
        <select onchange="location=this.value" title="Sort">
            <?php foreach ($sortOpts as $o): ?>
                <option value="<?= h(url_with(['s' => $o[1], 'd' => $o[2]])) ?>" <?= ($s === $o[1] && $desc === ($o[2] === 'desc')) ? 'selected' : '' ?>><?= h($o[0]) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn sm" id="viewbtn" onclick="toggleView()">☰ List view</button>
        <button class="btn sm" onclick="selAll()">☑ Select all</button>
        <span class="sp"></span>
        <span class="stat">Total used: <?= h(human_size($totalSize)) ?></span>
    </div>

    <div id="selbar">
        <b id="selcnt">0 selected</b>
        <button class="btn sm" onclick="moveSelected()">↪ Move</button>
        <button class="btn sm" onclick="dlSelected()">⬇ Download</button>
        <button class="btn sm danger" onclick="delSelected()">🗑 Delete</button>
        <span class="sp"></span>
        <button class="btn sm" onclick="clearSel()">✕ Clear</button>
    </div>

    <?php if (!$items): ?>
        <div class="empty"><?= $q !== '' ? 'Kuch nahi mila.' : 'Yeh folder khali hai.<br>Files ya folders yahan drag &amp; drop karo, ya "Upload" dabao.' ?></div>
    <?php else: ?>
    <div class="grid" id="grid">
    <?php foreach ($items as $it):
        $isF = $it['type'] === 'folder';
        $mime = $isF ? '' : get_mime($it['name']);
        $kind = $isF ? 'folder' : kind_of($mime);
        $icons = ['folder' => '📁', 'image' => '🖼️', 'video' => '🎬', 'audio' => '🎵', 'pdf' => '📕', 'text' => '📄', 'other' => '📦'];
        $viewUrl = '?a=view&id=' . $it['id'];
        $dlUrl = '?a=download&id=' . $it['id'];
    ?>
        <div class="card" draggable="true" data-id="<?= h($it['id']) ?>" data-folder="<?= $isF ? 1 : 0 ?>" <?= $isF ? 'data-drop="' . h($it['id']) . '"' : '' ?>>
            <input type="checkbox" class="sel" onchange="selChanged()" title="Select">
            <?php if ($isF): ?>
                <a class="thumb" draggable="false" href="<?= h(url_with(['f' => $it['id'], 'q' => ''])) ?>"><?= $icons['folder'] ?></a>
            <?php else: ?>
                <div class="thumb <?= $kind === 'video' ? 'v' : '' ?>" <?= $kind !== 'other' ? 'onclick="preview(this)"' : '' ?>
                     data-id="<?= h($it['id']) ?>" data-direct="<?= h(direct_url($it)) ?>" data-kind="<?= h($kind) ?>" data-src="<?= h($viewUrl) ?>" data-dl="<?= h($dlUrl) ?>" data-name="<?= h($it['name']) ?>">
                    <?php if ($kind === 'image'): ?>
                        <img src="<?= h($viewUrl) ?>" loading="lazy" alt="" draggable="false">
                    <?php elseif ($kind === 'video'): ?>
                        <video src="<?= h($viewUrl) ?>#t=0.5" preload="metadata" muted playsinline draggable="false" onerror="this.replaceWith(document.createTextNode('🎬'))"></video>
                    <?php else: echo $icons[$kind]; endif; ?>
                </div>
            <?php endif; ?>
            <div class="info">
                <div class="nm" title="<?= h($it['name']) ?>"><?= h($it['name']) ?></div>
                <div class="sub"><?php
                    if ($q !== '') echo h(path_label($meta, $it['parent']));
                    else echo $isF ? 'Folder' : h(human_size($it['size'])) . ' · ' . date('d M Y', $it['created']);
                ?></div>
            </div>
            <div class="acts">
                <?php if (!$isF): ?><a href="<?= h($dlUrl) ?>" title="Download">⬇</a><?php endif; ?>
                <button title="Rename" onclick="renameItem('<?= h($it['id']) ?>', this.dataset.n)" data-n="<?= h($it['name']) ?>">✏️</button>
                <button title="Move" onclick="openMove(['<?= h($it['id']) ?>'])">↪</button>
                <?php if (!$isF): ?>
                    <button title="Direct link copy karo" data-u="<?= h(direct_url($it)) ?>" onclick="copyLink(this.dataset.u)">🔗</button>
                    <a href="<?= h(direct_url($it)) ?>" target="_blank" rel="noopener" title="Direct URL par kholo">🌐</a>
                <?php endif; ?>
                <button class="del" title="Delete" onclick="delItems(['<?= h($it['id']) ?>'], <?= $isF ? 'true' : 'false' ?>)">🗑</button>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</main>

<div id="drop">Files ya folder yahan chhod do</div>
<div id="toast"></div>

<div id="up">
    <div class="hd"><span>Uploading…</span><span id="upclose" style="cursor:pointer;display:none" onclick="location.reload()">✕</span></div>
    <div class="bd">
        <div id="overall"></div>
        <div id="eta"></div>
        <div class="bar" id="obar"><i></i></div>
        <div id="rows"></div>
    </div>
</div>

<div id="modal">
    <div class="top">
        <b id="mname"></b><span id="cnt"></span>
        <button onclick="copyLink(curDirect)">🔗 Copy link</button>
        <a id="mopen" href="#" target="_blank" rel="noopener">🌐 Direct URL</a>
        <a id="mdl" href="#">⬇ Download</a>
        <button onclick="closeModal()">✕ Close</button>
    </div>
    <button class="nav" id="prev" onclick="nav(-1)">‹</button>
    <button class="nav" id="next" onclick="nav(1)">›</button>
    <div id="stage"></div>
</div>

<div id="rm">
    <div class="box">
        <div class="hd">🔗 Link se seedha server par download</div>
        <div class="bdy">
            <input type="url" id="rmurl" placeholder="https://example.com/video.mp4">
            <input type="text" id="rmname" placeholder="File ka naam (optional)">
            <div class="hint">File aapke computer se nahi, seedha server se download hogi — to net tez/slow hone se farak nahi padta.</div>
            <div id="rmprog" style="display:none">
                <div id="rmtxt"></div>
                <div id="rmeta"></div>
                <div class="bar"><i id="rmfill"></i></div>
            </div>
            <div id="rmerr"></div>
        </div>
        <div class="ft">
            <button class="btn sm" id="rmbtn2" onclick="rmSecond()">Close</button>
            <button class="btn pri sm" id="rmgo" onclick="startRemote()">Download start</button>
        </div>
    </div>
</div>

<div id="mv">
    <div class="box">
        <div class="hd">Kahan move karna hai?</div>
        <div class="lst" id="mvlist"></div>
        <div class="ft"><button class="btn sm" onclick="closeMove()">Cancel</button></div>
    </div>
</div>

<script>
var PARENT = <?= json_encode($cur) ?>;
var FOLDERS = <?= json_encode($allFolders) ?>;
var CHUNK = 1024 * 1024; // 1MB chunks => bade files bhi PHP limit ke bina upload honge

function toast(msg) {
    var t = document.getElementById('toast');
    t.textContent = msg;
    t.style.display = 'block';
    clearTimeout(toast.t);
    toast.t = setTimeout(function () { t.style.display = 'none'; }, 2000);
}

/* ----- basic actions ----- */
function post(action, data) {
    var fd = new FormData();
    for (var k in data) fd.append(k, data[k]);
    return fetch('?a=' + action, {method: 'POST', body: fd}).then(function (r) { return r.json(); });
}
function newFolder() {
    var n = prompt('Folder ka naam:');
    if (!n) return;
    post('mkdir', {name: n, parent: PARENT}).then(function (r) { r.ok ? location.reload() : alert(r.error); });
}
function renameItem(id, old) {
    var n = prompt('Naya naam:', old);
    if (!n || n === old) return;
    post('rename', {id: id, name: n}).then(function (r) { r.ok ? location.reload() : alert(r.error); });
}
function delItems(ids, hasFolder) {
    var msg = hasFolder ? 'Folder aur uske andar ki sab files delete ho jayengi. Pakka?'
                        : (ids.length > 1 ? ids.length + ' files delete karni hain?' : 'Yeh file delete karni hai?');
    if (!confirm(msg)) return;
    post('delete', {ids: JSON.stringify(ids)}).then(function () { location.reload(); });
}
function copyLink(path) {
    var url = /^https?:/i.test(path) ? path : location.origin + path; // e.g. https://domain.com/index.php/f/ID/movie.mp4
    var done = function () { toast('Link copy ho gaya ✓'); };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(url).then(done, function () { prompt('Link copy karo:', url); });
    } else {
        var ta = document.createElement('textarea');
        ta.value = url; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); done(); } catch (e) { prompt('Link copy karo:', url); }
        ta.remove();
    }
}

/* ----- URL se download ----- */
var rmRunning = false, rmJob = '', rmTimer = null, rmSamples = [];
function openRemote() {
    document.getElementById('rm').style.display = 'flex';
    document.getElementById('rmurl').focus();
}
function closeRemote() {
    if (rmRunning) return;
    document.getElementById('rm').style.display = 'none';
}
function rmSecond() {
    if (!rmRunning) return closeRemote();
    post('remote_cancel', {job: rmJob});
    document.getElementById('rmtxt').textContent = 'Cancel ho raha hai…';
}
function rmErr(msg) {
    var e = document.getElementById('rmerr');
    e.textContent = msg;
    e.style.display = msg ? 'block' : 'none';
}
function rmStop() {
    rmRunning = false;
    clearInterval(rmTimer);
    document.getElementById('rmgo').disabled = false;
    document.getElementById('rmbtn2').textContent = 'Close';
}
function pollRemote() {
    fetch('?a=remote_status&job=' + rmJob).then(function (r) { return r.json(); }).then(function (d) {
        if (!rmRunning) return;
        var txt = document.getElementById('rmtxt'), eta = document.getElementById('rmeta'), fill = document.getElementById('rmfill');
        if (d.state !== 'downloading') { txt.textContent = 'Server connect ho raha hai…'; return; }
        var now = Date.now();
        rmSamples.push({t: now, b: d.done});
        while (rmSamples.length > 2 && now - rmSamples[0].t > 8000) rmSamples.shift();
        var a = rmSamples[0], b = rmSamples[rmSamples.length - 1], dt = (b.t - a.t) / 1000;
        var sp = (dt >= 1.5 && b.b > a.b) ? (b.b - a.b) / dt : 0;
        if (d.total > 0) {
            var pct = Math.min(100, d.done / d.total * 100);
            fill.style.width = pct + '%';
            txt.textContent = fmt(d.done) + ' / ' + fmt(d.total) + ' · ' + pct.toFixed(0) + '%';
            eta.textContent = sp ? fmt(sp) + '/s · baaki ~' + fmtTime((d.total - d.done) / sp) : 'Speed/ETA calculate ho raha hai…';
        } else {
            fill.style.width = '0';
            txt.textContent = fmt(d.done) + ' download hua (total size pata nahi)';
            eta.textContent = sp ? fmt(sp) + '/s' : '';
        }
    }).catch(function () {});
}
function startRemote() {
    var url = document.getElementById('rmurl').value.trim();
    if (!/^https?:\/\//i.test(url)) { rmErr('http:// ya https:// se shuru hone wala link daalo'); return; }
    rmErr('');
    rmJob = rid(); rmRunning = true; rmSamples = [];
    document.getElementById('rmprog').style.display = 'block';
    document.getElementById('rmtxt').textContent = 'Server connect ho raha hai…';
    document.getElementById('rmeta').textContent = '';
    document.getElementById('rmfill').style.width = '0';
    document.getElementById('rmgo').disabled = true;
    document.getElementById('rmbtn2').textContent = 'Cancel';
    rmTimer = setInterval(pollRemote, 700);
    post('remote', {url: url, name: document.getElementById('rmname').value, parent: PARENT, job: rmJob}).then(function (r) {
        rmStop();
        if (r.ok) { toast('Download complete ✓'); setTimeout(function () { location.reload(); }, 600); }
        else { document.getElementById('rmprog').style.display = 'none'; rmErr(r.error || 'Fail ho gaya'); }
    }).catch(function () {
        rmStop();
        document.getElementById('rmprog').style.display = 'none';
        rmErr('Server se response nahi aaya (timeout ho sakta hai). Page reload karke check karo, file aa gayi ho sakti hai.');
    });
}

/* ----- list / grid view ----- */
function applyView(v) {
    var g = document.getElementById('grid');
    if (g) g.classList.toggle('list', v === 'list');
    document.getElementById('viewbtn').textContent = v === 'list' ? '▦ Grid view' : '☰ List view';
}
function toggleView() {
    var v = 'grid';
    try { v = localStorage.getItem('md_view') === 'list' ? 'grid' : 'list'; localStorage.setItem('md_view', v); } catch (e) { v = (document.getElementById('grid') || {classList: {contains: function () { return false; }}}).classList.contains('list') ? 'grid' : 'list'; }
    applyView(v);
}
(function () { var v = 'grid'; try { v = localStorage.getItem('md_view') || 'grid'; } catch (e) {} applyView(v); })();

/* ----- multi select ----- */
function pickedCards() { return Array.prototype.slice.call(document.querySelectorAll('.card.picked')); }
function selChanged() {
    var cards = document.querySelectorAll('.card');
    for (var i = 0; i < cards.length; i++) cards[i].classList.toggle('picked', cards[i].querySelector('.sel').checked);
    var n = pickedCards().length;
    document.getElementById('selbar').style.display = n ? 'flex' : 'none';
    document.getElementById('selcnt').textContent = n + ' selected';
    document.body.classList.toggle('selmode', n > 0);
}
function selAll() {
    var boxes = document.querySelectorAll('.card .sel');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = true;
    selChanged();
}
function clearSel() {
    var boxes = document.querySelectorAll('.card .sel');
    for (var i = 0; i < boxes.length; i++) boxes[i].checked = false;
    selChanged();
}
function selIds() { return pickedCards().map(function (c) { return c.dataset.id; }); }
function delSelected() {
    var cards = pickedCards();
    delItems(selIds(), cards.some(function (c) { return c.dataset.folder === '1'; }));
}
function moveSelected() { openMove(selIds()); }
function dlSelected() {
    var files = pickedCards().filter(function (c) { return c.dataset.folder === '0'; });
    if (!files.length) { toast('Folder download nahi hota, sirf files select karo'); return; }
    files.forEach(function (c, i) {
        setTimeout(function () {
            var a = document.createElement('a');
            a.href = '?a=download&id=' + c.dataset.id;
            document.body.appendChild(a); a.click(); a.remove();
        }, i * 500);
    });
    toast(files.length + ' file download ho rahi hain (browser permission maange to Allow karo)');
}

/* ----- move ----- */
var folderById = {};
FOLDERS.forEach(function (f) { folderById[f.id] = f; });
function folderPath(id) {
    var parts = [], g = 0;
    while (id && folderById[id] && g++ < 50) { parts.unshift(folderById[id].name); id = folderById[id].parent; }
    return 'Home' + (parts.length ? ' / ' + parts.join(' / ') : '');
}
function isInside(id, ancestor) { // id, ancestor ke andar (ya wahi) hai?
    var g = 0;
    while (id && g++ < 50) { if (id === ancestor) return true; id = folderById[id] ? folderById[id].parent : ''; }
    return false;
}
var moveIds = [];
function openMove(ids) {
    moveIds = ids;
    var list = document.getElementById('mvlist');
    list.innerHTML = '';
    var opts = [{id: '', label: '🏠 Home'}];
    FOLDERS.forEach(function (f) {
        var bad = ids.some(function (m) { return isInside(f.id, m); }); // khud ya apne child folder me nahi
        if (!bad) opts.push({id: f.id, label: '📁 ' + folderPath(f.id)});
    });
    opts.sort(function (a, b) { return a.label.localeCompare(b.label); });
    opts.forEach(function (o) {
        var b = document.createElement('button');
        b.textContent = o.label;
        b.onclick = function () { doMove(moveIds, o.id); };
        list.appendChild(b);
    });
    document.getElementById('mv').style.display = 'flex';
}
function closeMove() { document.getElementById('mv').style.display = 'none'; }
function doMove(ids, dest) {
    post('move', {ids: JSON.stringify(ids), dest: dest}).then(function (r) {
        r.ok ? location.reload() : alert(r.error);
    });
}

/* ----- drag & drop (cards -> folder / breadcrumb) ----- */
function isFileDrag(e) { var t = e.dataTransfer && e.dataTransfer.types; return t && Array.prototype.indexOf.call(t, 'Files') !== -1; }
document.addEventListener('dragstart', function (e) {
    var card = e.target.closest ? e.target.closest('.card') : null;
    if (!card) return;
    var ids = card.classList.contains('picked') ? selIds() : [card.dataset.id];
    e.dataTransfer.setData('text/plain', 'minidrive:' + JSON.stringify(ids));
    e.dataTransfer.effectAllowed = 'move';
});
function dropTarget(e) { return e.target.closest ? e.target.closest('[data-drop]') : null; }
document.addEventListener('dragover', function (e) {
    if (isFileDrag(e)) return;
    var t = dropTarget(e);
    if (t) { e.preventDefault(); t.classList.add('over'); }
});
document.addEventListener('dragleave', function (e) {
    var t = dropTarget(e);
    if (t) t.classList.remove('over');
});
document.addEventListener('drop', function (e) {
    if (isFileDrag(e)) return;
    var t = dropTarget(e);
    if (!t) return;
    e.preventDefault();
    t.classList.remove('over');
    var d = e.dataTransfer.getData('text/plain') || '';
    if (d.indexOf('minidrive:') !== 0) return;
    var ids = JSON.parse(d.slice(10)), dest = t.getAttribute('data-drop');
    ids = ids.filter(function (id) { return id !== dest; });
    if (ids.length) doMove(ids, dest);
});

/* ----- preview + gallery ----- */
var gallery = [], gi = -1, curId = '', curDirect = '';
function preview(el) {
    gallery = Array.prototype.slice.call(document.querySelectorAll('.thumb[data-kind]'))
        .filter(function (t) { return t.dataset.kind !== 'other'; });
    gi = gallery.indexOf(el);
    show();
    document.getElementById('modal').style.display = 'flex';
}
function show() {
    var el = gallery[gi], k = el.dataset.kind, src = el.dataset.src, st = document.getElementById('stage');
    st.innerHTML = ''; // purana video/audio band
    var node;
    if (k === 'image') { node = document.createElement('img'); node.src = src; }
    else if (k === 'video') {
        node = document.createElement('video'); node.src = src; node.controls = true; node.autoplay = true; node.preload = 'metadata';
        node.onerror = function () { st.insertAdjacentHTML('beforeend', '<div style="color:#fff;padding:20px">⚠️ Yeh video browser me play nahi ho sakti (codec/format support nahi). Upar se Download karke VLC me chalao, ya H.264 .mp4 me convert karo.</div>'); };
    }
    else if (k === 'audio') { node = document.createElement('audio'); node.src = src; node.controls = true; node.autoplay = true; }
    else { node = document.createElement('iframe'); node.src = src; }
    st.appendChild(node);
    curId = el.dataset.id;
    curDirect = el.dataset.direct;
    document.getElementById('mopen').href = curDirect;
    document.getElementById('mname').textContent = el.dataset.name;
    document.getElementById('mdl').href = el.dataset.dl;
    document.getElementById('cnt').textContent = (gi + 1) + ' / ' + gallery.length;
    var multi = gallery.length > 1;
    document.getElementById('prev').style.display = multi ? 'block' : 'none';
    document.getElementById('next').style.display = multi ? 'block' : 'none';
}
function nav(d) {
    if (gallery.length < 2) return;
    gi = (gi + d + gallery.length) % gallery.length;
    show();
}
function closeModal() {
    document.getElementById('stage').innerHTML = '';
    document.getElementById('modal').style.display = 'none';
}
document.addEventListener('keydown', function (e) {
    var open = document.getElementById('modal').style.display === 'flex';
    if (e.key === 'Escape') { closeModal(); closeMove(); closeRemote(); }
    else if (open && e.key === 'ArrowLeft') nav(-1);
    else if (open && e.key === 'ArrowRight') nav(1);
});

/* ----- upload with progress + ETA ----- */
function fmt(b) {
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < 4) { b /= 1024; i++; }
    return (i ? b.toFixed(1) : b) + ' ' + u[i];
}
function fmtTime(sec) {
    sec = Math.max(1, Math.round(sec));
    if (sec < 60) return sec + ' sec';
    if (sec < 3600) return Math.floor(sec / 60) + ' min ' + (sec % 60) + ' sec';
    return Math.floor(sec / 3600) + ' hr ' + Math.floor(sec % 3600 / 60) + ' min';
}
function rid() {
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
}

var queue = [], doneBytes = 0, totalBytes = 0, doneFiles = 0, failed = 0, running = false;
var samples = [], folderCache = {};

// pichhle ~8 sec ke sample se speed nikalte hain, taaki ETA kudke nahi
function trackSpeed(cur) {
    var now = Date.now(), last = samples[samples.length - 1];
    if (!last || now - last.t >= 250) samples.push({t: now, b: cur});
    while (samples.length > 2 && now - samples[0].t > 8000) samples.shift();
}
function setOverall(extra) {
    var cur = doneBytes + extra;
    var pct = totalBytes ? Math.min(100, cur / totalBytes * 100) : 100;
    trackSpeed(cur);
    document.getElementById('overall').textContent =
        doneFiles + ' / ' + queue.length + ' files uploaded · ' + pct.toFixed(0) + '% · baaki ' + (queue.length - doneFiles - failed) + ' file' +
        (failed ? ' · ' + failed + ' fail' : '');
    document.querySelector('#obar i').style.width = pct + '%';

    var eta = document.getElementById('eta');
    var a = samples[0], b = samples[samples.length - 1], dt = (b.t - a.t) / 1000;
    if (cur >= totalBytes) { eta.textContent = ''; }
    else if (samples.length < 2 || dt < 1.5 || b.b <= a.b) { eta.textContent = 'Speed/ETA calculate ho raha hai…'; }
    else {
        var sp = (b.b - a.b) / dt;
        eta.textContent = fmt(sp) + '/s · baaki ~' + fmtTime((totalBytes - cur) / sp);
    }
}

function sendChunk(file, parent, uid, offset, row, tries) {
    return new Promise(function (resolve, reject) {
        var end = Math.min(offset + CHUNK, file.size);
        var fd = new FormData();
        fd.append('uid', uid);
        fd.append('name', file.name);
        fd.append('parent', parent);
        fd.append('offset', offset);
        fd.append('total', file.size);
        if (file.size > 0) fd.append('chunk', file.slice(offset, end), 'chunk');

        var xhr = new XMLHttpRequest();
        xhr.open('POST', '?a=upload');
        xhr.upload.onprogress = function (e) {
            if (!e.lengthComputable) return;
            var cur = offset + Math.min(e.loaded, end - offset);
            row.set(cur);
            setOverall(cur);
        };
        xhr.onload = function () {
            var r = null;
            try { r = JSON.parse(xhr.responseText); } catch (x) {}
            if (xhr.status === 200 && r && r.ok) return resolve({r: r, end: end});
            if (tries > 1 && xhr.status !== 400 && xhr.status !== 409) return resolve(sendChunk(file, parent, uid, offset, row, tries - 1));
            reject(new Error((r && r.error) || ('HTTP ' + xhr.status)));
        };
        xhr.onerror = function () {
            if (tries > 1) return resolve(sendChunk(file, parent, uid, offset, row, tries - 1));
            reject(new Error('Network error'));
        };
        xhr.send(fd);
    });
}

// "a/b/c.txt" ke liye folders a, a/b banao (already ho to wahi use karo), final parent id lautao
async function resolveParent(rel) {
    var dirs = rel.split('/').slice(0, -1), pid = PARENT;
    for (var i = 0; i < dirs.length; i++) {
        var key = pid + '/' + dirs[i];
        if (!folderCache[key]) {
            var r = await post('mkdir', {name: dirs[i], parent: pid, ensure: 1});
            if (!r.ok) throw new Error(r.error || 'folder fail');
            folderCache[key] = r.id;
        }
        pid = folderCache[key];
    }
    return pid;
}

async function uploadOne(item, row) {
    var file = item.file, parent = await resolveParent(item.rel), uid = rid(), offset = 0;
    while (true) {
        var res = await sendChunk(file, parent, uid, offset, row, 3);
        offset = res.end;
        if (res.r.done) break;
        if (offset >= file.size && !res.r.done) throw new Error('Incomplete');
    }
}

function makeRow(item) {
    var d = document.createElement('div');
    d.className = 'row';
    d.innerHTML = '<div class="t"><span></span><span>0%</span></div><div class="bar"><i></i></div>';
    d.querySelector('span').textContent = item.rel + ' (' + fmt(item.file.size) + ')';
    document.getElementById('rows').appendChild(d);
    var pctEl = d.querySelectorAll('span')[1], bar = d.querySelector('.bar'), fill = bar.querySelector('i');
    return {
        set: function (cur) {
            var p = item.file.size ? cur / item.file.size * 100 : 100;
            fill.style.width = p + '%';
            pctEl.textContent = p.toFixed(0) + '%';
        },
        ok: function () { fill.style.width = '100%'; pctEl.textContent = '✓ done'; bar.classList.add('ok'); },
        err: function (m) { pctEl.textContent = '✗ ' + m; bar.classList.add('err'); fill.style.width = '100%'; }
    };
}

function plainItems(files) {
    return Array.prototype.slice.call(files).map(function (f) { return {file: f, rel: f.webkitRelativePath || f.name}; });
}

async function startUpload(items) {
    if (!items.length) return;
    if (running) { alert('Pehle wala upload khatam hone do.'); return; }
    running = true;
    queue = items; doneBytes = 0; doneFiles = 0; failed = 0; samples = []; folderCache = {};
    totalBytes = items.reduce(function (s, it) { return s + it.file.size; }, 0);
    document.getElementById('rows').innerHTML = '';
    document.getElementById('up').style.display = 'block';
    var rows = items.map(makeRow);
    setOverall(0);
    window.onbeforeunload = function () { return 'Upload chal raha hai'; };

    for (var i = 0; i < items.length; i++) {
        try {
            await uploadOne(items[i], rows[i]);
            rows[i].ok();
            doneFiles++;
        } catch (e) {
            rows[i].err(e.message);
            failed++;
        }
        doneBytes += items[i].file.size;
        setOverall(0);
    }
    window.onbeforeunload = null;
    running = false;
    document.getElementById('eta').textContent = '';
    document.getElementById('upclose').style.display = 'inline';
    document.querySelector('#up .hd span').textContent = failed ? 'Upload complete (kuch fail)' : 'Upload complete ✓';
    if (!failed) setTimeout(function () { location.reload(); }, 800);
}

document.getElementById('pick').addEventListener('change', function () { startUpload(plainItems(this.files)); this.value = ''; });
document.getElementById('pickdir').addEventListener('change', function () { startUpload(plainItems(this.files)); this.value = ''; });

// dropped folder ko recursively padho
function readDir(entry, path) {
    return new Promise(function (resolve) {
        if (entry.isFile) {
            entry.file(function (f) { resolve([{file: f, rel: path + f.name}]); }, function () { resolve([]); });
        } else if (entry.isDirectory) {
            var reader = entry.createReader(), all = [];
            (function next() {
                reader.readEntries(function (batch) {
                    if (!batch.length) {
                        Promise.all(all.map(function (e) { return readDir(e, path + entry.name + '/'); }))
                            .then(function (parts) { resolve([].concat.apply([], parts)); });
                    } else { all = all.concat(Array.prototype.slice.call(batch)); next(); }
                }, function () { resolve([]); });
            })();
        } else resolve([]);
    });
}

var dc = 0, dz = document.getElementById('drop');
window.addEventListener('dragenter', function (e) { if (!isFileDrag(e)) return; e.preventDefault(); dc++; dz.style.display = 'flex'; });
window.addEventListener('dragleave', function (e) { if (!isFileDrag(e)) return; e.preventDefault(); if (--dc <= 0) { dc = 0; dz.style.display = 'none'; } });
window.addEventListener('dragover', function (e) { if (isFileDrag(e)) e.preventDefault(); });
window.addEventListener('drop', function (e) {
    if (!isFileDrag(e)) return;
    e.preventDefault(); dc = 0; dz.style.display = 'none';
    var dt = e.dataTransfer, entries = [];
    if (dt.items && dt.items.length && dt.items[0].webkitGetAsEntry) {
        for (var i = 0; i < dt.items.length; i++) { var en = dt.items[i].webkitGetAsEntry(); if (en) entries.push(en); } // sync lena zaroori hai
        Promise.all(entries.map(function (en) { return readDir(en, ''); }))
            .then(function (parts) { startUpload([].concat.apply([], parts)); });
    } else if (dt.files.length) {
        startUpload(plainItems(dt.files));
    }
});
</script>
</body>
</html>
