<?php
declare(strict_types=1);

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; img-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

function mixFail(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

if (strtolower($_SERVER['HTTP_HOST'] ?? '') !== 'staging.music-matters.me') {
    mixFail(404, 'Not found.');
}
$action = $_GET['action'] ?? 'manage';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$preview = ($_GET['preview'] ?? '') === '1';
$publicRequest = !$preview && in_array($method, ['GET', 'HEAD'], true)
    && in_array($action, ['player', 'audio', 'cover', 'metadata', 'library'], true);
$session = null;
if (!$publicRequest) {
    if (empty($_COOKIE['dj_desk_session'])) {
        mixFail(401, 'Sign in to DJ Desk to open Mix Lounge.');
    }
    require_once __DIR__ . '/api/Auth.php';
    try {
        $config = require __DIR__ . '/config.php';
        DJ_Database::init($config);
        $session = DJ_Auth::get_current_session();
    } catch (Throwable $error) {
        mixFail(503, 'DJ Desk is temporarily unavailable.');
    }
    if (($session['user']['role'] ?? '') !== 'admin') {
        mixFail(403, 'Administrator access required.');
    }
}

$documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
$root = $documentRoot === '' ? false : realpath($documentRoot);
if ($root === false || $root !== realpath(dirname(__DIR__)) || basename($root) !== 'public_html') {
    mixFail(503, 'The Staging document root could not be verified.');
}
// A SiteGround subdomain can be nested inside the main site's public_html.
$webRoot = $root;
for ($dir = dirname($root); $dir !== dirname($dir); $dir = dirname($dir)) {
    if (basename($dir) === 'public_html') {
        $webRoot = $dir;
    }
}
$storage = dirname($webRoot) . '/staging-mix-lounge-private';
umask(0077);
if (is_link($storage) || (!is_dir($storage) && !@mkdir($storage, 0700) && !is_dir($storage))
    || !is_writable($storage) || (DIRECTORY_SEPARATOR === '/' && (fileperms($storage) & 0777) !== 0700)) {
    mixFail(503, 'Protected mix storage is unavailable.');
}

require __DIR__ . '/mix-lounge-data.php';

$library = !$preview && in_array($action, ['player', 'library'], true) ? publicMixLibrary($storage) : [];
if ($action === 'library' && in_array($method, ['GET', 'HEAD'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $entries = [];
    foreach ($library as $mixId => $title) {
        $entries[] = ['id' => (string)$mixId, 'title' => $title];
    }
    echo json_encode($entries, JSON_UNESCAPED_UNICODE);
    exit;
}

$id = $_GET['id'] ?? (string)(array_key_first($library) ?? 'dance-mix-1');
if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $id)) {
    mixFail(400, 'Invalid mix ID.');
}
if ($method === 'POST') {
    if ($action !== 'save' || !hash_equals($session['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        mixFail(403, 'Invalid save request.');
    }
    saveMix($storage, $id);
    header('Content-Type: application/json');
    exit('{"saved":true}');
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    mixFail(405, 'Method not allowed.');
}

$mix = loadMix($storage, $id);
if ($action === 'metadata') {
    if (empty($mix['enabled']) || empty($mix['audio'])) {
        mixFail(404, 'No mix is available.');
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['title' => $mix['title'], 'description' => $mix['description'], 'cover' => !empty($mix['cover']), 'tracks' => $mix['tracks']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'audio' || $action === 'cover') {
    if (!$preview && empty($mix['enabled'])) {
        mixFail(404, 'This mix is disabled.');
    }
    if ($action === 'cover') {
        if (empty($mix['cover'])) {
            mixFail(404, 'No artwork is available.');
        }
        sendMixFile($storage . '/' . $mix['cover']['name'], $mix['cover']['type'], $method);
    }
    if (empty($mix['audio'])) {
        mixFail(404, 'No recording is available.');
    }
    sendMixFile($storage . '/' . $mix['audio'], 'audio/mpeg', $method);
}
if (!in_array($action, ['manage', 'player'], true)) {
    mixFail(404, 'Not found.');
}
$manage = $action === 'manage';
if (!$manage && !$preview && !isset($library[$id]) && (isset($_GET['id']) || $library !== [])) {
    mixFail(404, 'This mix is disabled.');
}

function mixHtml(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$query = '&id=' . rawurlencode($id);
$recording = ($manage || $preview || isset($library[$id])) && !empty($mix['audio']) && is_file($storage . '/' . $mix['audio']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= mixHtml($mix['title'] ?: 'Mix Lounge') ?> · DJ Jesse B</title>
<link rel="stylesheet" href="mix-lounge.css?v=2">
<script src="mix-lounge.js?v=3" defer></script>
</head>
<body>
<main data-csrf="<?= mixHtml($session['csrf'] ?? '') ?>" data-id="<?= mixHtml($id) ?>">
<header>
<?php if ($manage): ?><a href="./">← DJ Desk</a><?php endif; ?>
<p>DJ JESSE B · MUSIC MATTERS</p>
<h1>The Mix Lounge</h1>
<?php if ($manage || $preview): ?><span>Staging Admin Preview</span><?php endif; ?>
<?php if ($manage): ?>
<div class="actions library-actions"><button id="new-mix" type="button">Upload a new mix</button><a href="#mix-library">Manage saved mixes</a></div>
<?php endif; ?>
</header>
<section>
<?php if (!$manage && !$preview && $library !== []): ?>
<form id="public-mix-picker" method="get">
<input type="hidden" name="action" value="player">
<label>Choose a mix
<select name="id">
<?php foreach ($library as $mixId => $title): ?>
<option value="<?= mixHtml((string)$mixId) ?>" <?= (string)$mixId === $id ? 'selected' : '' ?>><?= mixHtml($title) ?></option>
<?php endforeach; ?>
</select></label>
<button type="submit">Load mix</button>
</form>
<?php endif; ?>
<?php if (!empty($mix['cover']) && ($manage || $preview || isset($library[$id]))): ?>
<img class="cover" src="?action=cover<?= mixHtml($query) ?><?= ($manage || $preview) ? '&amp;preview=1' : '' ?>" alt="">
<?php endif; ?>
<h2><?= mixHtml(($manage || $preview || isset($library[$id])) ? ($mix['title'] ?: 'New mix') : 'No mixes available') ?></h2>
<?php if (($manage || $preview || isset($library[$id])) && $mix['description'] !== ''): ?><p><?= mixHtml($mix['description']) ?></p><?php endif; ?>
<?php if ($manage && $recording): ?>
<a class="popout" href="?action=player&amp;preview=1<?= mixHtml($query) ?>" target="_blank" rel="noopener">Open pop-out player</a>
<?php endif; ?>
<?php if ($recording): ?>
<p class="now"><strong id="current-title">Awaiting a transition marker</strong><span id="current-artist"></span></p>
<audio controls preload="metadata" src="?action=audio<?= mixHtml($query) ?><?= ($manage || $preview) ? '&amp;preview=1' : '' ?>"></audio>
<p id="time" class="time"></p>
<?php else: ?>
<?php if ($manage || $preview): ?><p>Upload a recording in DJ Desk to start playback.</p><?php endif; ?>
<?php endif; ?>
<?php if (!$manage && $recording): ?>
<ol id="playlist">
<?php foreach ($mix['tracks'] as $track): ?>
<li data-start="<?= mixHtml((string)($track['start'] ?? '')) ?>"><strong><?= mixHtml($track['title']) ?></strong><span><?= mixHtml($track['artist']) ?></span></li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
</section>
<?php if ($manage): ?>
<section id="mix-library">
<h2>Manage mixes</h2>
<ul class="mix-list">
<?php foreach (mixLibrary($storage) as $entry): ?>
<li><a href="?id=<?= mixHtml($entry) ?>"><?= mixHtml(loadMix($storage, $entry)['title']) ?></a></li>
<?php endforeach; ?>
</ul>
<form id="editor"><input type="hidden" name="revision" value="<?= mixHtml($mix['revision'] ?? '') ?>">
<label>Title <input name="title" required maxlength="160" value="<?= mixHtml($mix['title']) ?>"></label>
<label>Description <textarea name="description" maxlength="2000"><?= mixHtml($mix['description']) ?></textarea></label>
<label><?= $recording ? 'Replace MP3' : 'Upload MP3' ?> <input type="file" name="audio" accept=".mp3,audio/mpeg"></label>
<label>Cover artwork <input type="file" name="cover" accept="image/jpeg,image/png,image/webp"></label>
<label class="check"><input type="checkbox" name="enabled" <?= !empty($mix['enabled']) ? 'checked' : '' ?>> Enable public listening on Staging</label>
<p>Enter transition times in seconds or capture the current playback position. Blank markers remain unset.</p>
<ol id="tracks">
<?php foreach ($mix['tracks'] as $track): ?>
<li class="track">
<label>Artist <input class="artist" required maxlength="200" value="<?= mixHtml($track['artist']) ?>"></label>
<label>Title <input class="title" required maxlength="200" value="<?= mixHtml($track['title']) ?>"></label>
<label>Start (seconds) <input class="start" type="number" min="0" step="0.001" value="<?= mixHtml((string)($track['start'] ?? '')) ?>"></label>
<div class="actions"><button type="button" data-action="mark" <?= $recording ? '' : 'disabled' ?>>Mark current time</button><button type="button" data-action="up">Move up</button><button type="button" data-action="down">Move down</button><button type="button" data-action="remove">Remove</button></div>
</li>
<?php endforeach; ?>
</ol>
<template id="track-template"><li class="track">
<label>Artist <input class="artist" required maxlength="200"></label>
<label>Title <input class="title" required maxlength="200"></label>
<label>Start (seconds) <input class="start" type="number" min="0" step="0.001"></label>
<div class="actions"><button type="button" data-action="mark" <?= $recording ? '' : 'disabled' ?>>Mark current time</button><button type="button" data-action="up">Move up</button><button type="button" data-action="down">Move down</button><button type="button" data-action="remove">Remove</button></div>
</li></template>
<div class="actions"><button type="button" id="add-track">Add track</button><button type="submit">Save mix</button></div>
<p id="status" role="status"><?= isset($_GET['saved']) ? 'Mix saved.' : '' ?></p>
</form>
</section>
<?php endif; ?>
</main>
</body>
</html>
