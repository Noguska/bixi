<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';

function store_read(string $file, $default) {
    if (!is_file($file)) return $default;
    $raw = file_get_contents($file);
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function store_write(string $file, $data): void {
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (file_put_contents($file, $json, LOCK_EX) === false) {
        fail("Failed to write $file", 500);
    }
}

// ------------------------------------------------------------- app config
//
// data/config.json — global (not per-project) app settings, e.g.
// { "work_performance_divisor": 2 }

function config_file(): string { return DATA_DIR . '/config.json'; }

function config_all(): array {
    return store_read(config_file(), []);
}

/** One config value, or $default when it isn't set. */
function config_get(string $key, $default = null) {
    $cfg = config_all();
    return array_key_exists($key, $cfg) ? $cfg[$key] : $default;
}

/** Merge $patch into config.json (shallow, top-level keys). Returns the new config. */
function config_set(array $patch): array {
    $cfg = config_all();
    foreach ($patch as $k => $v) $cfg[$k] = $v;
    store_write(config_file(), $cfg);
    return $cfg;
}

// ---------------------------------------------------------------- projects

function projects_file(): string { return DATA_DIR . '/projects.json'; }

function projects_all(): array {
    return store_read(projects_file(), []);
}

function project_get(string $id): array {
    foreach (projects_all() as $p) {
        if ($p['id'] === $id) return $p;
    }
    fail("Unknown project: $id", 404);
}

function project_save(array $project): array {
    $projects = projects_all();
    if (empty($project['id'])) {
        $project['id'] = new_id();
        $projects[] = $project;
    } else {
        $found = false;
        foreach ($projects as $i => $p) {
            if ($p['id'] === $project['id']) { $projects[$i] = $project; $found = true; break; }
        }
        if (!$found) fail("Unknown project: {$project['id']}", 404);
    }
    store_write(projects_file(), $projects);
    return $project;
}

function project_delete(string $id): void {
    $projects = array_values(array_filter(projects_all(), fn($p) => $p['id'] !== $id));
    store_write(projects_file(), $projects);
    foreach ([reviews_file($id), commits_file($id), counts_cache_file($id)] as $f) {
        if (is_file($f)) unlink($f);
    }
    dirs_cache_clear($id);
}

// ----------------------------------------------------------- commit log cache
//
// data/commits/<projectId>.json — a running log of the last 50 commit
// revisions to author names, used for the performance bar. Refreshed only when
// the working-copy revision advances (see commit_stats()).
// {
//   "revision": 12345,                              // base revision the log was taken at
//   "commits": [ { "rev": 12345, "author": "..." }, ... ],  // newest first, up to 50
//   "when": "2026-06-11T12:00:00Z"
// }

function commits_file(string $projectId): string {
    return DATA_DIR . '/commits/' . preg_replace('/[^a-f0-9]/', '', $projectId) . '.json';
}

function commits_load(string $projectId): array {
    $data = store_read(commits_file($projectId), []);
    return [
        'revision' => isset($data['revision']) ? (int)$data['revision'] : null,
        'commits' => is_array($data['commits'] ?? null) ? $data['commits'] : [],
        'when' => $data['when'] ?? null,
    ];
}

function commits_save(string $projectId, array $data): void {
    store_write(commits_file($projectId), $data);
}

// ------------------------------------------------------- directory-tree cache
//
// data/dirs/<projectId>[-i].json — the full working-copy directory list behind the
// `dirs` endpoint. Rebuilding it means a recursive walk of the entire working copy
// (measured at 4-5 s on larger trees), which is far too slow to sit in front of a
// project open — especially under `php -S`, which serves one request at a time, so
// a slow /dirs literally queues ahead of the status call.
//
// The list is therefore served stale-first: the cached copy comes back instantly,
// and the client immediately re-requests with refresh=1 to rebuild in the
// background. Directory structure changes rarely, so the stale window is harmless
// and self-heals on every refresh.
// { "when": "2026-06-11T12:00:00Z", "dirs": ["a", "a/b", ...] }

function dirs_cache_file(string $projectId, bool $includeIgnored): string {
    return DATA_DIR . '/dirs/' . preg_replace('/[^a-f0-9]/', '', $projectId)
         . ($includeIgnored ? '-i' : '') . '.json';
}

/** Cached directory list, or null when nothing usable is stored. */
function dirs_cache_load(string $projectId, bool $includeIgnored): ?array {
    $data = store_read(dirs_cache_file($projectId, $includeIgnored), []);
    if (!is_array($data['dirs'] ?? null)) return null;
    return ['dirs' => $data['dirs'], 'when' => $data['when'] ?? null];
}

function dirs_cache_save(string $projectId, bool $includeIgnored, array $dirs): void {
    store_write(dirs_cache_file($projectId, $includeIgnored), ['when' => gmdate('c'), 'dirs' => $dirs]);
}

function dirs_cache_clear(string $projectId): void {
    foreach ([false, true] as $inc) {
        $f = dirs_cache_file($projectId, $inc);
        if (is_file($f)) @unlink($f);
    }
}

// -------------------------------------------------------- pending-count cache
//
// data/counts/<projectId>.json — the pending-change count on a dashboard card.
// Producing one means a full `svn status` for that working copy (measured at ~10 s
// on a 12k-file tree, and far worse while a pile of unversioned files is sitting in
// it), and the dashboard asks for EVERY registered project at once — so bouncing out
// of a project view and back used to re-walk every working copy from scratch.
//
// Served like the directory cache: the stored count comes back instantly and the
// client re-requests with refresh=1 to recount in the background — but only for
// projects whose stored count has gone stale, so moving between the dashboard and a
// project doesn't recount continuously. The project view refreshes the count for
// free (see the `status` endpoint), which is what keeps it honest after a commit.
// { "when": "2026-06-11T12:00:00Z", "count": 42 }

/** How long a stored count is served without a background recount. */
const COUNT_CACHE_TTL = 30;

function counts_cache_file(string $projectId): string {
    return DATA_DIR . '/counts/' . preg_replace('/[^a-f0-9]/', '', $projectId) . '.json';
}

/** ['count' => int, 'when' => string|null, 'stale' => bool], or null if nothing stored. */
function counts_cache_load(string $projectId): ?array {
    $data = store_read(counts_cache_file($projectId), []);
    if (!isset($data['count']) || !is_int($data['count'])) return null;
    $when = is_string($data['when'] ?? null) ? $data['when'] : null;
    $at = $when !== null ? strtotime($when) : false;
    return [
        'count' => $data['count'],
        'when'  => $when,
        'stale' => $at === false || (time() - $at) >= COUNT_CACHE_TTL,
    ];
}

function counts_cache_save(string $projectId, int $count): void {
    store_write(counts_cache_file($projectId), ['when' => gmdate('c'), 'count' => $count]);
}

// ---------------------------------------------------------------- reviews
//
// data/reviews/<projectId>.json:
// {
//   "meta": { "lastPurge": "2026-06-11T12:00:00Z" },
//   "entries": {
//     "rel/path.php": { "status": "approved"|"rejected", "notes": "...",
//                       "hash": "<md5|deleted>", "size": 1234, "mtime": 1749648000,
//                       "svnStatus": "modified", "when": "2026-06-11T12:00:00Z" }
//
// `size`/`mtime` are an optional fast path for the staleness check (see
// review_entry_matches); `hash` stays the authority.
//   }
// }

function reviews_file(string $projectId): string {
    return DATA_DIR . '/reviews/' . preg_replace('/[^a-f0-9]/', '', $projectId) . '.json';
}

function reviews_load(string $projectId): array {
    $data = store_read(reviews_file($projectId), []);
    return [
        'meta' => $data['meta'] ?? [],
        'entries' => $data['entries'] ?? [],
    ];
}

function reviews_save(string $projectId, array $data): void {
    store_write(reviews_file($projectId), $data);
}

/** Current content hash used to detect changes since review time. */
function review_hash(string $absFile): string {
    if (!file_exists($absFile)) return 'deleted';
    if (is_dir($absFile)) return 'dir';
    $md5 = @md5_file($absFile);
    return $md5 === false ? 'unreadable' : $md5;
}

/**
 * Content stamp stored on a review entry: the authoritative hash plus an optional
 * size/mtime pair used to skip re-hashing on later staleness checks.
 *
 * The pair is recorded ONLY when the file's mtime is at least 2 s in the past.
 * filemtime() has one-second resolution, so a file written in the same second as
 * its review could otherwise change without changing the recorded mtime — and a
 * missed change would silently leave a stale approval looking valid. Skipping the
 * stamp for just-written files closes that window: any later write lands at a
 * strictly greater second than the recorded one, so the fast path can only ever
 * confirm a file that genuinely hasn't been touched.
 */
function review_stamp(string $absFile): array {
    $stamp = ['hash' => review_hash($absFile)];
    if (is_file($absFile)) {
        $mtime = @filemtime($absFile);
        $size = @filesize($absFile);
        if ($mtime !== false && $size !== false && $mtime <= time() - 2) {
            $stamp['size'] = $size;
            $stamp['mtime'] = $mtime;
        }
    }
    return $stamp;
}

/**
 * Does the file still match the content it had when it was reviewed? Takes the
 * size+mtime fast path when the entry carries one (see review_stamp), so a
 * refresh over hundreds of approved files doesn't re-read them all from disk.
 */
function review_entry_matches(array $entry, string $absFile): bool {
    $hash = $entry['hash'] ?? null;
    if ($hash === null) return false;
    if (!file_exists($absFile)) return $hash === 'deleted';
    if (is_dir($absFile)) return $hash === 'dir';
    if (isset($entry['size'], $entry['mtime'])
        && (int)$entry['size'] === (int)@filesize($absFile)
        && (int)$entry['mtime'] === (int)@filemtime($absFile)) {
        return true;
    }
    return $hash === review_hash($absFile);
}

/**
 * Purge review entries that are stale (file content changed since review)
 * or no longer needed (path is no longer SVN-pending). $pending is a map of
 * relpath => svn status for everything currently pending.
 * Returns [data, prunedCount].
 */
function reviews_purge(string $projectId, string $projectPath, array $pending): array {
    $data = reviews_load($projectId);
    $pruned = 0;
    foreach ($data['entries'] as $rel => $entry) {
        $drop = false;
        if (!isset($pending[$rel])) {
            $drop = true; // committed, reverted, or otherwise no longer pending
        } elseif (!review_entry_matches($entry, $projectPath . '/' . $rel)) {
            $drop = true; // file changed since it was reviewed
        }
        if ($drop) { unset($data['entries'][$rel]); $pruned++; }
    }
    $data['meta']['lastPurge'] = gmdate('c');
    reviews_save($projectId, $data);
    return [$data, $pruned];
}
