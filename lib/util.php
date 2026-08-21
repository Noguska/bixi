<?php
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';
const DATA_DIR = APP_ROOT . '/data';

/**
 * Requests slower than this land in data/logs/slow.log. The app is normally served by
 * PHP's built-in server, which handles ONE request at a time (see run.cmd) — so a slow
 * request doesn't just feel slow, it stalls every other request behind it. Knowing
 * which one ran long, and whether the time went to svn or to PHP, is the only way to
 * tell a genuinely slow working copy from a request that merely waited its turn.
 */
const SLOW_REQUEST_MS = 1500;
const SLOW_LOG_MAX_BYTES = 262144;

/** Milliseconds of server-side work so far in this request. */
function req_elapsed_ms(): float {
    $t0 = (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
    if ($t0 <= 0) return 0.0;                 // CLI / no float clock — timing unavailable
    return (microtime(true) - $t0) * 1000;
}

/**
 * Append one line to the slow-request log, oldest rotated out at SLOW_LOG_MAX_BYTES.
 * Best-effort: a log that can't be written must never break the response.
 */
function slow_log(string $action, float $ms): void {
    $dir = DATA_DIR . '/logs';
    if (!is_dir($dir)) return;                // no logs dir in this install — skip silently
    $file = $dir . '/slow.log';
    if (@filesize($file) > SLOW_LOG_MAX_BYTES) @rename($file, $file . '.1');
    $svn = function_exists('svn_time_summary') ? svn_time_summary() : ['ms' => 0.0, 'calls' => 0, 'slowest' => ''];
    $line = sprintf(
        "%s  %-16s %7.0f ms   svn %6.0f ms / %d call(s)%s\n",
        gmdate('Y-m-d\TH:i:s\Z'), $action !== '' ? $action : '(none)', $ms,
        $svn['ms'], $svn['calls'],
        $svn['slowest'] !== '' ? '   slowest: ' . $svn['slowest'] : ''
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

function json_out($data, int $code = 200): never {
    // `ms` is the server-side cost of this request. The client compares it against its
    // own round-trip so a long wait in the single-request server queue is visible as
    // what it is, instead of looking like a slow endpoint (see api() in assets/app.js).
    $ms = req_elapsed_ms();
    if (is_array($data) && !array_key_exists('ms', $data)) $data['ms'] = round($ms);
    if ($ms >= SLOW_REQUEST_MS) slow_log((string)($_GET['action'] ?? ''), $ms);
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $code = 400): never {
    json_out(['ok' => false, 'error' => $message], $code);
}

/** Decoded JSON request body (POST) merged over query params. */
function req(): array {
    static $req = null;
    if ($req === null) {
        $body = file_get_contents('php://input');
        $json = $body !== '' ? json_decode($body, true) : null;
        $req = array_merge($_GET, is_array($json) ? $json : []);
    }
    return $req;
}

function req_str(string $key, ?string $default = null): string {
    $v = req()[$key] ?? $default;
    if (!is_string($v)) fail("Missing parameter: $key");
    return $v;
}

function new_id(): string {
    return bin2hex(random_bytes(8));
}

/** Normalize to forward slashes, no trailing slash. */
function norm_path(string $path): string {
    $p = str_replace('\\', '/', $path);
    return rtrim($p, '/');
}

/**
 * Validate a repo-relative path: no traversal, no absolute, no drive letters.
 * Returns the normalized relative path.
 */
function safe_rel_path(string $rel): string {
    $rel = norm_path($rel);
    if ($rel === '' || $rel[0] === '/' || preg_match('#^[A-Za-z]:#', $rel)) {
        fail("Invalid path: $rel");
    }
    foreach (explode('/', $rel) as $part) {
        if ($part === '..' || $part === '') fail("Invalid path: $rel");
    }
    return $rel;
}
