<?php
/**
 * Permanent evidence images for incident tickets (INC-…, lib/EventStore.php ticket()).
 *
 * Vision AI keeps event images only a few days (forklift frames < ~72 h) and the site's
 * own cache (storage/vai_img/, VaiEvents::IMG_KEEP) is swept after a week, so a ticket
 * would lose its photos. When a detection becomes a ticket, its episode's images are
 * copied here — the leader's trigger + background frames and the newest MAX_EVENTS
 * member events (the leader = first, the newest = last are always kept) — and so is
 * every member that joins the episode later while the ticket is open.
 *
 *   table  ticket_evidence (id, ticket_no, event_id, event_uuid, kind trigger|background|match,
 *                           src_hash = sha1(VAI image key), stored_path, mime, bytes, width,
 *                           height, created_at)
 *   files  storage/evidence/<ticket_no>/<event_uuid>_<kind>.jpg   (storage/ is web-blocked)
 *
 * Serving: VaiEvents::image() (the /api/vai/image proxy, floor-plan thumbs, e-mail links)
 * falls back to the kept copy by src_hash once the cache and VAI no longer have the image,
 * so every existing image URL keeps working — no client change. GET /api/evidence/{id}
 * serves a copy directly.
 *
 * Copies are fetched only through VaiEvents::image() (cache, else the one cached VAI login),
 * deferred to after the HTTP response (shutdown), time-boxed, size-capped and never throw:
 * a failed copy is logged and never fails the ticket or the ingest.
 *
 * Retention: rows + files live as long as the ticket does — sweepOrphans() (Retention,
 * DataPurge, the events purge) drops evidence whose ticket number no longer exists.
 */

declare(strict_types=1);

final class TicketEvidence
{
    public const VERSION    = 1;
    public const DIR        = 'evidence';
    public const MAX_EVENTS = 24;                 // newest member events kept per ticket (+ the leader)
    public const MAX_IMG    = 5 * 1024 * 1024;    // one image
    public const MAX_EVENT  = 8 * 1024 * 1024;    // all images of one event
    private const FETCH_RESERVE = 17.0;           // s a VAI download may take (SenseApi 15 s timeout)
    private const DEFER_BUDGET  = 25.0;           // s per request for deferred copies
    private const STATE = 'evidence_backfill.json';

    /** ticket_evidence exists (migrated in this request). */
    public static bool $ready = false;

    /** @var array<string, array{leader:int, full:bool, events:array<int,bool>}> deferred work */
    private static array $queue = [];
    private static ?array $cfg = null;
    private static bool $hooked = false;

    // ── schema ───────────────────────────────────────────────

    public static function migrate(PDO $pdo, string $driver, ?string $storageDir = null, bool $force = false): void
    {
        $sq     = $driver === 'sqlite';
        $marker = $storageDir ? rtrim($storageDir, '/') . '/evidence_schema.ver' : null;
        $tag    = self::VERSION . ':' . $driver . ':' . md5(self::dbName($pdo, $sq));
        if (!$force && $marker && is_file($marker) && trim((string) @file_get_contents($marker)) === $tag) {
            self::$ready = true;
            return;
        }
        try {
            if ($sq) {
                $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ticket_evidence (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_no   TEXT NOT NULL,
    event_id    INTEGER NOT NULL DEFAULT 0,
    event_uuid  TEXT,
    kind        TEXT NOT NULL,
    src_hash    TEXT,
    stored_path TEXT NOT NULL,
    mime        TEXT,
    bytes       INTEGER NOT NULL DEFAULT 0,
    width       INTEGER,
    height      INTEGER,
    created_at  TEXT,
    UNIQUE (ticket_no, event_id, kind)
)
SQL);
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tev_ticket ON ticket_evidence(ticket_no)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tev_uuid ON ticket_evidence(event_uuid)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tev_src ON ticket_evidence(src_hash)');
            } else {
                $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ticket_evidence (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_no   VARCHAR(40) NOT NULL,
    event_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    event_uuid  VARCHAR(100) NULL,
    kind        VARCHAR(12) NOT NULL,
    src_hash    CHAR(40) NULL,
    stored_path VARCHAR(255) NOT NULL,
    mime        VARCHAR(40) NULL,
    bytes       INT UNSIGNED NOT NULL DEFAULT 0,
    width       INT NULL,
    height      INT NULL,
    created_at  DATETIME NULL,
    UNIQUE KEY uq_tev_item (ticket_no, event_id, kind),
    KEY idx_tev_ticket (ticket_no),
    KEY idx_tev_uuid (event_uuid),
    KEY idx_tev_src (src_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            }
        } catch (Throwable $e) {
            error_log('[evidence] migrate: ' . $e->getMessage());
            return;
        }
        self::$ready = true;
        if ($marker) {
            @file_put_contents($marker, $tag, LOCK_EX);
        }
    }

    private static function dbName(PDO $pdo, bool $sq): string
    {
        try {
            if ($sq) {
                $r = $pdo->query('PRAGMA database_list')->fetch();
                return (string) ($r['file'] ?? 'sqlite');
            }
            return (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function storageDir(): string
    {
        return dirname(__DIR__) . '/storage';
    }

    // ── triggers (cheap; the copying runs after the response) ─

    /** A detection became ticket $ticketNo (episode leader $leaderId): copy the episode's images. */
    public static function onTicketed(array $config, string $ticketNo, int $leaderId): void
    {
        if (!self::$ready || $ticketNo === '' || $leaderId <= 0) {
            return;
        }
        $q = self::$queue[$ticketNo] ?? ['leader' => $leaderId, 'full' => false, 'events' => []];
        $q['full'] = true;
        self::$queue[$ticketNo] = $q;
        self::hook($config);
    }

    /**
     * A new event $row (id $eventId) joined episode $leaderId at ingest: if that episode
     * carries an open ticket, copy this member's images too.
     */
    public static function onJoined(PDO $pdo, array $config, int $leaderId, int $eventId, array $row): void
    {
        if (!self::$ready || $leaderId <= 0 || $eventId <= 0) {
            return;
        }
        $hasVai = false;
        foreach (['trigger_img_url', 'bk_image_url', 'match_image_url'] as $c) {
            $hasVai = $hasVai || self::vaiKey((string) ($row[$c] ?? '')) !== null;
        }
        if (!$hasVai) {
            return;
        }
        try {
            $st = $pdo->prepare('SELECT ticket_no, status FROM events WHERE id = :id');
            $st->execute(['id' => $leaderId]);
            $l = $st->fetch();
            $no = trim((string) ($l['ticket_no'] ?? ''));
            if ($no === '' || (string) ($l['status'] ?? '') === 'resolved') {
                return;
            }
            $q = self::$queue[$no] ?? ['leader' => $leaderId, 'full' => false, 'events' => []];
            $q['events'][$eventId] = true;
            self::$queue[$no] = $q;
            self::hook($config);
        } catch (Throwable $e) {
            error_log('[evidence] join: ' . $e->getMessage());
        }
    }

    private static function hook(array $config): void
    {
        self::$cfg = $config;
        if (!self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'runDeferred']);
        }
    }

    /** Shutdown: finish the HTTP response first, then copy within DEFER_BUDGET. Never throws. */
    public static function runDeferred(): void
    {
        if (!self::$queue || self::$cfg === null) {
            return;
        }
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            ignore_user_abort(true);
            @set_time_limit((int) self::DEFER_BUDGET + 40);
            if (PHP_SAPI !== 'cli') {
                if (function_exists('litespeed_finish_request')) {
                    @litespeed_finish_request();
                } elseif (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
            }
            require_once __DIR__ . '/Database.php';
            $pdo = Database::connect(self::$cfg['storage']);
            $deadline = microtime(true) + self::DEFER_BUDGET;
            $queue = self::$queue;
            self::$queue = [];
            foreach ($queue as $no => $q) {
                $r = $q['full']
                    ? self::captureTicket($pdo, self::$cfg, (string) $no, (int) $q['leader'], $deadline)
                    : self::captureEvents($pdo, self::$cfg, (string) $no, (int) $q['leader'], array_keys($q['events']), $deadline);
                if ($r['missing'] > 0 || $r['failed'] > 0 || !empty($r['partial'])) {
                    error_log('[evidence] ' . $no . ' ' . json_encode($r));
                }
            }
        } catch (Throwable $e) {
            error_log('[evidence] deferred: ' . $e->getMessage());
        }
    }

    // ── capture ──────────────────────────────────────────────

    private static function blank(): array
    {
        return ['events' => 0, 'copied' => 0, 'existing' => 0, 'missing' => 0, 'failed' => 0, 'skipped' => 0, 'bytes' => 0, 'partial' => false];
    }

    private static function add(array $a, array $b): array
    {
        foreach ($a as $k => $v) {
            $a[$k] = is_bool($v) ? ($v || !empty($b[$k])) : $v + (int) ($b[$k] ?? 0);
        }
        return $a;
    }

    /** The leader + its newest MAX_EVENTS members. partial = stopped at the deadline. */
    public static function captureTicket(PDO $pdo, array $config, string $ticketNo, int $leaderId, float $deadline): array
    {
        $out = self::blank();
        if (!self::$ready) {
            return $out;
        }
        try {
            $cols = 'id, uuid, trigger_img_url, bk_image_url, match_image_url';
            $st = $pdo->prepare("SELECT {$cols} FROM events WHERE id = :id");
            $st->execute(['id' => $leaderId]);
            $rows = $st->fetchAll();
            if (!$rows) {
                return $out;
            }
            try {
                $m = $pdo->prepare("SELECT {$cols} FROM events WHERE group_id = :g AND id <> :g2 ORDER BY id DESC LIMIT " . self::MAX_EVENTS);
                $m->execute(['g' => $leaderId, 'g2' => $leaderId]);
                $rows = array_merge($rows, $m->fetchAll());
            } catch (Throwable $e) {
                // episodes not migrated: the leader alone
            }
            foreach ($rows as $r) {
                $out = self::add($out, self::captureEvent($pdo, $config, $ticketNo, $r, $deadline));
                if ($out['partial']) {
                    break;
                }
            }
            self::prune($pdo, $ticketNo, $leaderId);
        } catch (Throwable $e) {
            error_log('[evidence] ticket ' . $ticketNo . ': ' . $e->getMessage());
            $out['failed']++;
        }
        return $out;
    }

    /** Later members of a ticketed episode. */
    public static function captureEvents(PDO $pdo, array $config, string $ticketNo, int $leaderId, array $ids, float $deadline): array
    {
        $out = self::blank();
        $ids = array_values(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0));
        if (!self::$ready || !$ids) {
            return $out;
        }
        try {
            rsort($ids);
            $ids = array_slice($ids, 0, self::MAX_EVENTS);
            $st = $pdo->prepare('SELECT id, uuid, trigger_img_url, bk_image_url, match_image_url FROM events WHERE id IN ('
                . implode(',', $ids) . ') ORDER BY id DESC');
            $st->execute();
            foreach ($st->fetchAll() as $r) {
                $out = self::add($out, self::captureEvent($pdo, $config, $ticketNo, $r, $deadline));
                if ($out['partial']) {
                    break;
                }
            }
            self::prune($pdo, $ticketNo, $leaderId);
        } catch (Throwable $e) {
            error_log('[evidence] members ' . $ticketNo . ': ' . $e->getMessage());
            $out['failed']++;
        }
        return $out;
    }

    /** Copy one event's VAI images (trigger / background / match; the same image once). */
    private static function captureEvent(PDO $pdo, array $config, string $ticketNo, array $ev, float $deadline): array
    {
        require_once __DIR__ . '/VaiEvents.php';
        $out = self::blank();
        $out['events'] = 1;
        $sd   = self::storageDir();
        $eid  = (int) $ev['id'];
        $uuid = (string) (($ev['uuid'] ?? '') ?: $eid);
        $have = $pdo->prepare('SELECT kind, src_hash FROM ticket_evidence WHERE ticket_no = :t AND event_id = :e');
        $have->execute(['t' => $ticketNo, 'e' => $eid]);
        $kinds = [];
        $hashes = [];
        foreach ($have->fetchAll() as $h) {
            $kinds[(string) $h['kind']] = true;
            $hashes[(string) $h['src_hash']] = true;
        }
        $total = 0;
        foreach (['trigger' => 'trigger_img_url', 'background' => 'bk_image_url', 'match' => 'match_image_url'] as $kind => $col) {
            $key = self::vaiKey((string) ($ev[$col] ?? ''));
            if ($key === null) {
                continue;
            }
            $hash = sha1($key);
            if (isset($kinds[$kind]) || isset($hashes[$hash])) {
                $out['existing']++;
                continue;
            }
            $cached = is_file(VaiEvents::cacheFile($sd, $key));
            if (!$cached && microtime(true) + self::FETCH_RESERVE > $deadline) {
                $out['partial'] = true;   // no time left for a Vision AI download — next run
                break;
            }
            $bytes = VaiEvents::image($config, $sd, $key);
            if ($bytes === null || $bytes === '') {
                $out['missing']++;
                continue;
            }
            $len = strlen($bytes);
            if ($len > self::MAX_IMG || $total + $len > self::MAX_EVENT) {
                $out['skipped']++;
                continue;
            }
            $info = @getimagesizefromstring($bytes);
            $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
            $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if ($ext === null) {
                $out['skipped']++;
                continue;
            }
            $rel = self::DIR . '/' . self::safe($ticketNo) . '/' . self::safe($uuid) . '_' . $kind . '.' . $ext;
            $abs = $sd . '/' . $rel;
            if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0775, true) && !is_dir(dirname($abs))) {
                $out['failed']++;
                continue;
            }
            if (@file_put_contents($abs . '.tmp', $bytes) !== $len || !@rename($abs . '.tmp', $abs)) {
                @unlink($abs . '.tmp');
                $out['failed']++;
                continue;
            }
            try {
                $pdo->prepare('INSERT INTO ticket_evidence (ticket_no, event_id, event_uuid, kind, src_hash, stored_path, mime, bytes, width, height, created_at)
                    VALUES (:t, :e, :u, :k, :h, :p, :m, :b, :w, :hh, :c)')->execute([
                    't' => $ticketNo, 'e' => $eid, 'u' => $uuid, 'k' => $kind, 'h' => $hash, 'p' => $rel, 'm' => $mime,
                    'b' => $len, 'w' => (int) ($info[0] ?? 0) ?: null, 'hh' => (int) ($info[1] ?? 0) ?: null, 'c' => date('Y-m-d H:i:s'),
                ]);
            } catch (Throwable $e) {
                $out['existing']++;   // a parallel copy won the unique key — same file, keep it
                continue;
            }
            $kinds[$kind] = true;
            $hashes[$hash] = true;
            $total += $len;
            $out['copied']++;
            $out['bytes'] += $len;
        }
        return $out;
    }

    /** Keep the leader + the newest MAX_EVENTS events of a ticket; drop older member copies. */
    private static function prune(PDO $pdo, string $ticketNo, int $leaderId): void
    {
        $st = $pdo->prepare('SELECT DISTINCT event_id FROM ticket_evidence WHERE ticket_no = :t AND event_id <> :l ORDER BY event_id DESC');
        $st->execute(['t' => $ticketNo, 'l' => $leaderId]);
        $old = array_slice(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), self::MAX_EVENTS);
        if (!$old) {
            return;
        }
        $in = implode(',', $old);
        $q = $pdo->prepare("SELECT stored_path FROM ticket_evidence WHERE ticket_no = :t AND event_id IN ({$in})");
        $q->execute(['t' => $ticketNo]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) {
            self::unlinkStored((string) $p);
        }
        $pdo->prepare("DELETE FROM ticket_evidence WHERE ticket_no = :t AND event_id IN ({$in})")->execute(['t' => $ticketNo]);
    }

    // ── serving ──────────────────────────────────────────────

    /** The VAI image key of a stored image URL (/api/vai/image?k=…), else null. */
    public static function vaiKey(string $url): ?string
    {
        if ($url === '' || !str_contains($url, '/api/vai/image')) {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
        $k = (string) ($qs['k'] ?? '');
        return $k !== '' ? $k : null;
    }

    /** Kept bytes of a VAI image key (any ticket), else null. Never throws. */
    public static function bytesByKey(array $config, string $key): ?string
    {
        try {
            require_once __DIR__ . '/Database.php';
            $pdo = Database::connect($config['storage']);
            if (!self::$ready) {
                return null;
            }
            $st = $pdo->prepare('SELECT stored_path FROM ticket_evidence WHERE src_hash = :h ORDER BY id LIMIT 3');
            $st->execute(['h' => sha1($key)]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
                $f = self::resolve((string) $p);
                if ($f !== null) {
                    return (string) file_get_contents($f);
                }
            }
        } catch (Throwable $e) {
            error_log('[evidence] lookup: ' . $e->getMessage());
        }
        return null;
    }

    /** One row by id (+ absolute file), or null. */
    public static function find(PDO $pdo, int $id): ?array
    {
        if (!self::$ready) {
            return null;
        }
        $st = $pdo->prepare('SELECT * FROM ticket_evidence WHERE id = :id');
        $st->execute(['id' => $id]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $r['file'] = self::resolve((string) $r['stored_path']);
        return $r;
    }

    /** Evidence rows of one ticket (newest event first). */
    public static function listFor(PDO $pdo, string $ticketNo): array
    {
        if (!self::$ready) {
            return [];
        }
        $st = $pdo->prepare('SELECT id, ticket_no, event_id, event_uuid, kind, mime, bytes, width, height, created_at
            FROM ticket_evidence WHERE ticket_no = :t ORDER BY event_id DESC, id');
        $st->execute(['t' => $ticketNo]);
        return array_map(static fn ($r) => $r + ['url' => '/api/evidence/' . (int) $r['id']], $st->fetchAll());
    }

    /** Absolute path of a stored file when it resolves inside storage/evidence/. */
    private static function resolve(string $rel): ?string
    {
        $base = realpath(self::storageDir() . '/' . self::DIR);
        $f    = realpath(self::storageDir() . '/' . ltrim($rel, '/\\'));
        return ($base !== false && $f !== false && str_starts_with($f, $base . DIRECTORY_SEPARATOR) && is_file($f)) ? $f : null;
    }

    private static function unlinkStored(string $rel): int
    {
        $f = self::resolve($rel);
        return $f !== null && @unlink($f) ? 1 : 0;
    }

    private static function safe(string $s): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '_', $s), 0, 80) ?: 'x';
    }

    // ── retention ────────────────────────────────────────────

    /**
     * Drop evidence (rows + files) whose ticket no longer exists — neither an incident
     * (events.ticket_no) nor an ITSM ticket (tickets.ticket_no). Returns files removed.
     */
    public static function sweepOrphans(PDO $pdo): int
    {
        if (!self::$ready) {
            return 0;
        }
        $n = 0;
        try {
            $hasTickets = true;
            try {
                $pdo->query('SELECT 1 FROM tickets LIMIT 1');
            } catch (Throwable $e) {
                $hasTickets = false;
            }
            $ev = $pdo->prepare('SELECT 1 FROM events WHERE ticket_no = :t LIMIT 1');
            $tk = $hasTickets ? $pdo->prepare('SELECT 1 FROM tickets WHERE ticket_no = :t LIMIT 1') : null;
            foreach ($pdo->query('SELECT DISTINCT ticket_no FROM ticket_evidence')->fetchAll(PDO::FETCH_COLUMN) as $no) {
                $no = (string) $no;
                $ev->execute(['t' => $no]);
                if ($ev->fetchColumn()) {
                    continue;
                }
                if ($tk) {
                    $tk->execute(['t' => $no]);
                    if ($tk->fetchColumn()) {
                        continue;
                    }
                }
                $q = $pdo->prepare('SELECT stored_path FROM ticket_evidence WHERE ticket_no = :t');
                $q->execute(['t' => $no]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) {
                    $n += self::unlinkStored((string) $p);
                }
                $pdo->prepare('DELETE FROM ticket_evidence WHERE ticket_no = :t')->execute(['t' => $no]);
                @rmdir(self::storageDir() . '/' . self::DIR . '/' . self::safe($no));
            }
        } catch (Throwable $e) {
            error_log('[evidence] sweep: ' . $e->getMessage());
        }
        return $n;
    }

    // ── backfill + status (maintenance routes) ───────────────

    /**
     * Copy what is still retrievable for open / ongoing incident tickets, oldest
     * first, within $budget seconds. Resumable (storage/evidence_backfill.json);
     * call again while done = false. $reset starts over (already-kept images are skipped).
     * $resolved = true also covers resolved tickets (they still exist and keep their photos).
     */
    public static function backfill(PDO $pdo, array $config, float $budget = 45.0, bool $reset = false, bool $resolved = false): array
    {
        if (!self::$ready) {
            return ['done' => true, 'error' => 'ticket_evidence table not migrated'];
        }
        $deadline = microtime(true) + $budget;
        $f  = self::storageDir() . '/' . self::STATE;
        $s  = !$reset && is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
        $s += ['cursor' => 0, 'tickets' => 0, 'started' => date('c')] + self::blank();
        unset($s['partial']);
        $open = $resolved ? '' : "AND COALESCE(NULLIF(status, ''), 'open') <> 'resolved'";
        $sel = $pdo->prepare("SELECT id, ticket_no FROM events WHERE ticket_no IS NOT NULL AND ticket_no <> ''
            {$open} AND id > :c ORDER BY id LIMIT 50");
        $run = self::blank();
        $done = false;
        while (microtime(true) < $deadline) {
            $sel->execute(['c' => (int) $s['cursor']]);
            $rows = $sel->fetchAll();
            if (!$rows) {
                $done = true;
                break;
            }
            foreach ($rows as $r) {
                $res = self::captureTicket($pdo, $config, (string) $r['ticket_no'], (int) $r['id'], $deadline);
                $run = self::add($run, $res);
                if ($res['partial']) {
                    break 2;   // resume this ticket on the next call
                }
                $s['cursor'] = (int) $r['id'];
                $s['tickets']++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
        $partial = $run['partial'];
        unset($run['partial']);
        foreach ($run as $k => $v) {
            $s[$k] = (int) ($s[$k] ?? 0) + $v;
        }
        $s['updated'] = date('c');
        $s['done'] = $done;
        @file_put_contents($f, json_encode($s, JSON_UNESCAPED_SLASHES), LOCK_EX);
        $left = $pdo->prepare("SELECT COUNT(*) FROM events WHERE ticket_no IS NOT NULL AND ticket_no <> ''
            {$open} AND id > :c");
        $left->execute(['c' => (int) $s['cursor']]);
        return ['done' => $done, 'this_call' => $run + ['stopped_mid_ticket' => $partial],
                'totals' => $s, 'tickets_left' => (int) $left->fetchColumn()];
    }

    /** Evidence footprint + the VAI image cache size (read-only). */
    public static function status(PDO $pdo): array
    {
        $out = ['ready' => self::$ready, 'rows' => 0, 'tickets' => 0, 'bytes' => 0];
        if (self::$ready) {
            $r = $pdo->query('SELECT COUNT(*) AS n, COUNT(DISTINCT ticket_no) AS t, COALESCE(SUM(bytes), 0) AS b FROM ticket_evidence')->fetch();
            $out = ['ready' => true, 'rows' => (int) $r['n'], 'tickets' => (int) $r['t'], 'bytes' => (int) $r['b']];
        }
        require_once __DIR__ . '/VaiEvents.php';
        $dir = self::storageDir() . '/' . VaiEvents::IMG_DIR;
        $c = ['files' => 0, 'bytes' => 0, 'oldest' => null, 'keep_days' => intdiv(VaiEvents::IMG_KEEP, 86400), 'per_day' => []];
        $t0 = microtime(true);
        foreach (is_dir($dir) ? (glob($dir . '/*.jpg') ?: []) : [] as $p) {
            $m = (int) @filemtime($p);
            $b = (int) @filesize($p);
            $c['files']++;
            $c['bytes'] += $b;
            $c['oldest'] = $c['oldest'] === null || $m < $c['oldest'] ? $m : $c['oldest'];
            $d = date('Y-m-d', $m);
            $c['per_day'][$d] = ($c['per_day'][$d] ?? 0) + $b;
            if (microtime(true) - $t0 > 10) {
                $c['partial'] = true;
                break;
            }
        }
        ksort($c['per_day']);
        $c['oldest'] = $c['oldest'] ? date('Y-m-d H:i:s', $c['oldest']) : null;
        $out['vai_cache'] = $c;
        $free = @disk_free_space(self::storageDir());
        $tot  = @disk_total_space(self::storageDir());
        $out['disk'] = ['free' => $free === false ? null : (int) $free, 'total' => $tot === false ? null : (int) $tot];
        $f = self::storageDir() . '/' . self::STATE;
        $out['backfill'] = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return $out;
    }
}
