<?php

/**
 * A web site for the agents' tests (Tests\Feature\Concerns\LittleSite):
 *
 *     LITTLE_SITE=/some/folder php -S 127.0.0.1:PORT little-site.php
 *
 * The folder's site.json says what is at each address; every request is noted
 * in its log. `cut` breaks the second request for a file off after so many
 * bytes: the first one only asks what it is.
 */
$dir = getenv('LITTLE_SITE');
$uri = $_SERVER['REQUEST_URI'];
$range = $_SERVER['HTTP_RANGE'] ?? null;
file_put_contents("$dir/log", json_encode([
    'uri' => $uri, 'range' => $range, 'from' => $_SERVER['HTTP_REFERER'] ?? null, 'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null, 'cookie' => $_SERVER['HTTP_COOKIE'] ?? null,
]) . "\n", FILE_APPEND | LOCK_EX);

$pages = json_decode((string)file_get_contents("$dir/site.json"), true) ?: [];
$plain = rawurldecode($uri);
$page = $pages[$uri] ?? $pages[$plain] ?? $pages[explode('?', $plain)[0]] ?? null;
if ($page === null) {
    http_response_code(404);
    echo 'not here';
    return true;
}
if (!empty($page['need_browser']) && stripos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Mozilla/5.0') === false) {
    http_response_code(403);
    echo 'blocked bot';
    return true;
}
if (!empty($page['need_cookie']) && strpos((string)($_SERVER['HTTP_COOKIE'] ?? ''), (string)$page['need_cookie']) === false) {
    http_response_code(403);
    echo 'missing cookie';
    return true;
}
foreach ($page['headers'] ?? [] as $header) header($header, false);
if (isset($page['to'])) {
    header('Location: ' . $page['to'], true, 302);
    return true;
}
$body = isset($page['file']) ? (string)file_get_contents($page['file']) : (string)($page['body'] ?? '');
header('Content-Type: ' . ($page['type'] ?? 'text/html; charset=UTF-8'));
if (isset($page['status'])) {
    http_response_code($page['status']);
    echo $body;
    return true;
}
$mark = '"' . md5($body) . '"';
if (empty($page['unmarked'])) header("ETag: $mark");
$start = 0;
if ($range !== null && preg_match('/^bytes=(\d+)-$/', $range, $m) && ($_SERVER['HTTP_IF_RANGE'] ?? '') === $mark) {
    $start = (int)$m[1];
    if ($start >= strlen($body)) {
        header('Content-Range: bytes */' . strlen($body), true, 416);
        return true;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-" . (strlen($body) - 1) . '/' . strlen($body));
}
header('Content-Length: ' . (strlen($body) - $start));
if (isset($page['cut'])) {
    file_put_contents("$dir/cut-" . md5($uri), '.', FILE_APPEND);
    if (filesize("$dir/cut-" . md5($uri)) === 2) $body = substr($body, 0, $start + $page['cut']);
}
echo substr($body, $start);
return true;
