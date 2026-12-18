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

/* ---------- actions ---------- */
$a = $_GET['a'] ?? '';

if ($a === 'view' || $a === 'download') {
    $m = meta_read();
    $id = $_GET['id'] ?? '';
    if (!isset($m[$id]) || $m[$id]['type'] !== 'file') { http_response_code(404); exit('Not found'); }
    serve_file($m[$id], $a === 'download');
}

if ($a === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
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

if ($a === 'mkdir' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = clean_name($_POST['name'] ?? '');
    $parent = $_POST['parent'] ?? '';
    if ($name === '') json_out(['ok' => false, 'error' => 'Naam daalo'], 400);
    $err = meta_update(function (&$mm) use ($name, $parent) {
        if ($parent !== '' && (!isset($mm[$parent]) || $mm[$parent]['type'] !== 'folder')) return 'Parent folder nahi mila';
        $id = bin2hex(random_bytes(8));
        $mm[$id] = ['id' => $id, 'type' => 'folder', 'name' => $name, 'parent' => $parent,
                    'size' => 0, 'mime' => '', 'created' => time()];
        return '';
    });
    json_out($err ? ['ok' => false, 'error' => $err] : ['ok' => true], $err ? 400 : 200);
}

if ($a === 'rename' && $_SERVER['REQUEST_METHOD'] === 'POST') {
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

if ($a === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = $_POST['id'] ?? '';
    meta_update(function (&$mm) use ($id) { delete_tree($mm, $id); });
    json_out(['ok' => true]);
}

/* ---------- page ---------- */
$meta = meta_read();
$cur = $_GET['f'] ?? '';
if ($cur !== '' && (!isset($meta[$cur]) || $meta[$cur]['type'] !== 'folder')) $cur = '';

// breadcrumb
$crumbs = [];
$p = $cur;
$guard = 0;
while ($p !== '' && isset($meta[$p]) && $guard++ < 50) {
    array_unshift($crumbs, $meta[$p]);
    $p = $meta[$p]['parent'];
}

// current folder ke items (folders pehle)
$items = array_filter($meta, function ($it) use ($cur) { return $it['parent'] === $cur; });
usort($items, function ($x, $y) {
    if ($x['type'] !== $y['type']) return $x['type'] === 'folder' ? -1 : 1;
    return strcasecmp($x['name'], $y['name']);
});
$totalSize = array_sum(array_column($meta, 'size'));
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
header{background:#fff;border-bottom:1px solid #e3e6ec;padding:12px 20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
header h1{font-size:18px;margin:0 12px 0 0}
.sp{flex:1}
.btn{border:1px solid #cfd5df;background:#fff;color:#1f2430;padding:8px 14px;border-radius:8px;font-size:14px;cursor:pointer}
.btn:hover{background:#eef1f6}
.btn.pri{background:#2563eb;border-color:#2563eb;color:#fff}
.btn.pri:hover{background:#1d4fd0}
main{max-width:1100px;margin:0 auto;padding:18px 20px 80px}
.crumbs{font-size:14px;margin-bottom:14px;color:#5b6475}
.crumbs a{color:#2563eb;text-decoration:none}
.crumbs a:hover{text-decoration:underline}
.stat{font-size:12px;color:#7a8396;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}
.card{background:#fff;border:1px solid #e3e6ec;border-radius:12px;overflow:hidden;display:flex;flex-direction:column}
.thumb{height:110px;display:flex;align-items:center;justify-content:center;background:#f0f2f6;font-size:44px;cursor:pointer;overflow:hidden;text-decoration:none;color:inherit}
.thumb img{width:100%;height:100%;object-fit:cover}
.info{padding:8px 10px;font-size:13px}
.nm{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sub{color:#7a8396;font-size:12px;margin-top:2px}
.acts{display:flex;gap:4px;padding:0 8px 8px}
.acts a,.acts button{flex:1;font-size:12px;padding:5px 0;border:1px solid #e3e6ec;border-radius:6px;background:#fff;color:#1f2430;text-decoration:none;text-align:center;cursor:pointer}
.acts a:hover,.acts button:hover{background:#eef1f6}
.acts .del:hover{background:#fee2e2;border-color:#fca5a5}
.empty{text-align:center;color:#7a8396;padding:60px 0}
#drop{display:none;position:fixed;inset:0;background:rgba(37,99,235,.12);border:3px dashed #2563eb;z-index:50;align-items:center;justify-content:center;font-size:24px;color:#1d4fd0;pointer-events:none}
/* upload panel */
#up{position:fixed;right:16px;bottom:16px;width:360px;max-width:calc(100vw - 32px);background:#fff;border:1px solid #cfd5df;border-radius:12px;box-shadow:0 8px 30px rgba(0,0,0,.15);display:none;z-index:60}
#up .hd{padding:10px 14px;border-bottom:1px solid #e3e6ec;font-weight:600;font-size:14px;display:flex;justify-content:space-between}
#up .bd{padding:10px 14px;max-height:260px;overflow:auto}
.bar{height:8px;background:#e5e9f0;border-radius:99px;overflow:hidden}
.bar i{display:block;height:100%;width:0;background:#2563eb;transition:width .15s}
.bar.ok i{background:#16a34a}.bar.err i{background:#dc2626}
.row{margin:8px 0;font-size:12px}
.row .t{display:flex;justify-content:space-between;gap:8px;margin-bottom:3px}
.row .t span:first-child{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#overall{font-size:13px;margin-bottom:6px}
/* preview modal */
#modal{display:none;position:fixed;inset:0;background:rgba(10,12,18,.88);z-index:100;flex-direction:column}
#modal .top{display:flex;align-items:center;gap:10px;padding:10px 16px;color:#fff}
#modal .top b{flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#modal .top a,#modal .top button{color:#fff;border:1px solid #ffffff55;background:transparent;border-radius:8px;padding:6px 12px;text-decoration:none;cursor:pointer;font-size:14px}
#stage{flex:1;display:flex;align-items:center;justify-content:center;padding:0 16px 16px;min-height:0}
#stage img,#stage video{max-width:100%;max-height:100%;border-radius:6px}
#stage iframe{width:100%;height:100%;border:0;background:#fff;border-radius:6px}
#stage audio{width:min(600px,100%)}
</style>
</head>
<body>

<header>
    <h1>📂 Mini Drive</h1>
    <button class="btn" onclick="newFolder()">＋ New Folder</button>
    <button class="btn pri" onclick="document.getElementById('pick').click()">⬆ Upload Files</button>
    <input type="file" id="pick" multiple hidden>
    <span class="sp"></span>
    <span style="font-size:12px;color:#7a8396">Total used: <?= h(human_size($totalSize)) ?></span>
</header>

<main>
    <div class="crumbs">
        <a href="?">🏠 Home</a>
        <?php foreach ($crumbs as $c): ?>
            / <a href="?f=<?= h($c['id']) ?>"><?= h($c['name']) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!$items): ?>
        <div class="empty">Yeh folder khali hai.<br>Files yahan drag &amp; drop karo ya "Upload Files" dabao.</div>
    <?php else: ?>
    <div class="grid">
    <?php foreach ($items as $it):
        $isF = $it['type'] === 'folder';
        $kind = $isF ? 'folder' : kind_of(get_mime($it['name']));
        $icons = ['folder' => '📁', 'image' => '🖼️', 'video' => '🎬', 'audio' => '🎵', 'pdf' => '📕', 'text' => '📄', 'other' => '📦'];
        $viewUrl = '?a=view&id=' . $it['id'];
        $dlUrl = '?a=download&id=' . $it['id'];
    ?>
        <div class="card">
            <?php if ($isF): ?>
                <a class="thumb" href="?f=<?= h($it['id']) ?>"><?= $icons['folder'] ?></a>
            <?php else: ?>
                <div class="thumb" <?= $kind !== 'other' ? 'onclick="preview(this)"' : '' ?>
                     data-kind="<?= h($kind) ?>" data-src="<?= h($viewUrl) ?>" data-dl="<?= h($dlUrl) ?>" data-name="<?= h($it['name']) ?>">
                    <?php if ($kind === 'image'): ?>
                        <img src="<?= h($viewUrl) ?>" loading="lazy" alt="">
                    <?php else: echo $icons[$kind]; endif; ?>
                </div>
            <?php endif; ?>
            <div class="info">
                <div class="nm" title="<?= h($it['name']) ?>"><?= h($it['name']) ?></div>
                <div class="sub"><?= $isF ? 'Folder' : h(human_size($it['size'])) . ' · ' . date('d M Y', $it['created']) ?></div>
            </div>
            <div class="acts">
                <?php if (!$isF): ?><a href="<?= h($dlUrl) ?>">⬇</a><?php endif; ?>
                <button onclick="renameItem('<?= h($it['id']) ?>', this.dataset.n)" data-n="<?= h($it['name']) ?>">✏️</button>
                <button class="del" onclick="delItem('<?= h($it['id']) ?>', <?= $isF ? 'true' : 'false' ?>)">🗑</button>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</main>

<div id="drop">Files yahan chhod do</div>

<div id="up">
    <div class="hd"><span>Uploading…</span><span id="upclose" style="cursor:pointer;display:none" onclick="location.reload()">✕</span></div>
    <div class="bd">
        <div id="overall"></div>
        <div class="bar" id="obar"><i></i></div>
        <div id="rows"></div>
    </div>
</div>

<div id="modal">
    <div class="top"><b id="mname"></b><a id="mdl" href="#">⬇ Download</a><button onclick="closeModal()">✕ Close</button></div>
    <div id="stage"></div>
</div>

<script>
var PARENT = <?= json_encode($cur) ?>;
var CHUNK = 1024 * 1024; // 1MB chunks => bade files bhi PHP limit ke bina upload honge

/* ----- folder / rename / delete ----- */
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
function delItem(id, isFolder) {
    if (!confirm(isFolder ? 'Folder aur uske andar ki sab files delete ho jayengi. Pakka?' : 'Yeh file delete karni hai?')) return;
    post('delete', {id: id}).then(function () { location.reload(); });
}

/* ----- preview ----- */
function preview(el) {
    var k = el.dataset.kind, src = el.dataset.src, st = document.getElementById('stage');
    st.innerHTML = '';
    var node;
    if (k === 'image') { node = document.createElement('img'); node.src = src; }
    else if (k === 'video') { node = document.createElement('video'); node.src = src; node.controls = true; node.autoplay = true; node.preload = 'metadata';
        node.onerror = function () { st.insertAdjacentHTML('beforeend', '<div style="color:#fff;padding:20px">⚠️ Yeh video browser me play nahi ho sakti (codec/format support nahi). Upar se Download karke VLC me chalao, ya H.264 .mp4 me convert karo.</div>'); }; }
    else if (k === 'audio') { node = document.createElement('audio'); node.src = src; node.controls = true; node.autoplay = true; }
    else { node = document.createElement('iframe'); node.src = src; }
    st.appendChild(node);
    document.getElementById('mname').textContent = el.dataset.name;
    document.getElementById('mdl').href = el.dataset.dl;
    document.getElementById('modal').style.display = 'flex';
}
function closeModal() {
    document.getElementById('stage').innerHTML = ''; // video stream band
    document.getElementById('modal').style.display = 'none';
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });

/* ----- upload with progress ----- */
function fmt(b) {
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
    while (b >= 1024 && i < 4) { b /= 1024; i++; }
    return (i ? b.toFixed(1) : b) + ' ' + u[i];
}
function rid() {
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
}

var queue = [], doneBytes = 0, totalBytes = 0, doneFiles = 0, failed = 0, running = false;

function setOverall(extra) {
    var pct = totalBytes ? Math.min(100, (doneBytes + extra) / totalBytes * 100) : 100;
    document.getElementById('overall').textContent =
        doneFiles + ' / ' + queue.length + ' files uploaded · ' + pct.toFixed(0) + '% · baaki ' + (queue.length - doneFiles - failed) + ' file' +
        (failed ? ' · ' + failed + ' fail' : '');
    document.querySelector('#obar i').style.width = pct + '%';
}

function sendChunk(file, uid, offset, row, tries) {
    return new Promise(function (resolve, reject) {
        var end = Math.min(offset + CHUNK, file.size);
        var fd = new FormData();
        fd.append('uid', uid);
        fd.append('name', file.name);
        fd.append('parent', PARENT);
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
            if (tries > 1 && xhr.status !== 400 && xhr.status !== 409) return resolve(sendChunk(file, uid, offset, row, tries - 1));
            reject(new Error((r && r.error) || ('HTTP ' + xhr.status)));
        };
        xhr.onerror = function () {
            if (tries > 1) return resolve(sendChunk(file, uid, offset, row, tries - 1));
            reject(new Error('Network error'));
        };
        xhr.send(fd);
    });
}

async function uploadOne(file, row) {
    var uid = rid(), offset = 0;
    while (true) {
        var res = await sendChunk(file, uid, offset, row, 3);
        offset = res.end;
        if (res.r.done) break;
        if (offset >= file.size && !res.r.done) throw new Error('Incomplete');
    }
}

function makeRow(file) {
    var d = document.createElement('div');
    d.className = 'row';
    d.innerHTML = '<div class="t"><span></span><span>0%</span></div><div class="bar"><i></i></div>';
    d.querySelector('span').textContent = file.name + ' (' + fmt(file.size) + ')';
    document.getElementById('rows').appendChild(d);
    var pctEl = d.querySelectorAll('span')[1], bar = d.querySelector('.bar'), fill = bar.querySelector('i');
    return {
        set: function (cur) {
            var p = file.size ? cur / file.size * 100 : 100;
            fill.style.width = p + '%';
            pctEl.textContent = p.toFixed(0) + '%';
        },
        ok: function () { fill.style.width = '100%'; pctEl.textContent = '✓ done'; bar.classList.add('ok'); },
        err: function (m) { pctEl.textContent = '✗ ' + m; bar.classList.add('err'); fill.style.width = '100%'; }
    };
}

async function startUpload(files) {
    files = Array.prototype.slice.call(files);
    if (!files.length) return;
    if (running) { alert('Pehle wala upload khatam hone do.'); return; }
    running = true;
    queue = files; doneBytes = 0; doneFiles = 0; failed = 0;
    totalBytes = files.reduce(function (s, f) { return s + f.size; }, 0);
    document.getElementById('rows').innerHTML = '';
    document.getElementById('up').style.display = 'block';
    var rows = files.map(makeRow);
    setOverall(0);
    window.onbeforeunload = function () { return 'Upload chal raha hai'; };

    for (var i = 0; i < files.length; i++) {
        try {
            await uploadOne(files[i], rows[i]);
            rows[i].ok();
            doneFiles++;
        } catch (e) {
            rows[i].err(e.message);
            failed++;
        }
        doneBytes += files[i].size;
        setOverall(0);
    }
    window.onbeforeunload = null;
    running = false;
    document.getElementById('upclose').style.display = 'inline';
    document.querySelector('#up .hd span').textContent = failed ? 'Upload complete (kuch fail)' : 'Upload complete ✓';
    if (!failed) setTimeout(function () { location.reload(); }, 800);
}

document.getElementById('pick').addEventListener('change', function () { startUpload(this.files); this.value = ''; });

// drag & drop
var dc = 0, dz = document.getElementById('drop');
window.addEventListener('dragenter', function (e) { e.preventDefault(); dc++; dz.style.display = 'flex'; });
window.addEventListener('dragleave', function (e) { e.preventDefault(); if (--dc <= 0) { dc = 0; dz.style.display = 'none'; } });
window.addEventListener('dragover', function (e) { e.preventDefault(); });
window.addEventListener('drop', function (e) {
    e.preventDefault(); dc = 0; dz.style.display = 'none';
    if (e.dataTransfer && e.dataTransfer.files.length) startUpload(e.dataTransfer.files);
});
</script>
</body>
</html>
