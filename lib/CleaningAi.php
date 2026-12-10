<?php
/**
 * AI-detected cleaning activity (built-in check next to the forklift PPE check).
 *
 * The Cleaning module (lib/Cleaning.php) knows WHEN cleaning is scheduled and
 * WHO was seen at the area, but SenseStudio cannot recognise cleaning itself.
 * This check sends the scene frame of a person / body detection on chosen
 * cameras to Claude vision (CLAUDE_API_KEY2, else the main key) and asks one
 * conservative question: is someone visibly cleaning — mopping, sweeping,
 * wiping / scrubbing a surface, vacuuming, pushing a cleaning trolley?
 *
 *   Settings (app_settings.json → $config['ai']['cleaning_ai'], config/config.php):
 *     cl_ai_auto      bool    off by default
 *     cl_ai_cams      csv     stream labels; blank = every camera
 *     cl_ai_rate      int s   min seconds between checks per camera (default 120, ≥ 30)
 *     cl_ai_min_conf  float   confidence needed to count as detected (default 0.6)
 *
 * Wiring: api/index.php calls afterIngest() after SenseStudio has its 200;
 * the /settings route reads settingsOut() / writes sanitizeSettings().
 *
 * Every check is a row in cleaning_ai_checks (self-migrating, sqlite + mysql);
 * the per-camera rate gate counts rows BEFORE the Claude call, and a 'pending'
 * row is written first so a burst of pushes pays for one review. A detection
 * (cleaning && confidence ≥ min) keeps a WebP proof under storage/proofs/cleaning/,
 * served to signed-in users by GET /cleaning/ai/proof/{id} (lib/CleaningButtonRoutes.php).
 *
 * AI results are supporting evidence only: they never confirm a session —
 * the supervisor record in cleaning_log stays the authoritative human answer.
 */

declare(strict_types=1);

require_once __DIR__ . '/Claude.php';
require_once __DIR__ . '/ImageTool.php';
require_once __DIR__ . '/EventStore.php';

final class CleaningAi
{
    public const ACTIVITIES = ['mopping', 'sweeping', 'wiping', 'vacuuming', 'scrubbing', 'trolley', 'other', 'none'];

    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'cleaning'        => ['type' => 'boolean'],
            'activity'        => ['type' => 'string', 'enum' => self::ACTIVITIES],
            'people_cleaning' => ['type' => 'integer'],
            'tools'           => ['type' => 'array', 'items' => ['type' => 'string']],
            'confidence'      => ['type' => 'number'],
            'reason'          => ['type' => 'string'],
        ],
        'required' => ['cleaning', 'activity', 'people_cleaning', 'tools', 'confidence', 'reason'],
        'additionalProperties' => false,
    ];

    private string $dir;
    private bool $sqlite;

    public function __construct(private PDO $pdo, private array $config)
    {
        $this->dir    = rtrim((string) ($config['ai']['storage_dir'] ?? dirname(__DIR__) . '/storage'), '/');
        $this->sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $this->migrate();
    }

    // ── Settings ─────────────────────────────────────────────

    /** The four Settings keys as the settings page reads them. */
    public static function settingsOut(array $config): array
    {
        $o = self::opt($config);
        return ['cl_ai_auto' => $o['auto'], 'cl_ai_cams' => implode(', ', $o['cams']),
                'cl_ai_rate' => $o['rate_sec'], 'cl_ai_min_conf' => $o['min_conf']];
    }

    /** Validate the four keys from a POST /settings body; only keys present are returned. */
    public static function sanitizeSettings(array $in): array
    {
        $out = [];
        if (array_key_exists('cl_ai_auto', $in)) {
            $out['cl_ai_auto'] = filter_var($in['cl_ai_auto'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('cl_ai_cams', $in)) {
            $list = is_array($in['cl_ai_cams']) ? $in['cl_ai_cams'] : explode(',', (string) $in['cl_ai_cams']);
            $cams = array_values(array_unique(array_filter(array_map(
                static fn ($c) => is_scalar($c) && trim((string) $c) !== '' ? EventStore::streamLabel((string) $c) : '', $list))));
            $out['cl_ai_cams'] = implode(',', array_slice($cams, 0, 200));
        }
        if (array_key_exists('cl_ai_rate', $in)) {
            $out['cl_ai_rate'] = max(30, min(86400, (int) $in['cl_ai_rate']));
        }
        if (array_key_exists('cl_ai_min_conf', $in)) {
            $out['cl_ai_min_conf'] = self::conf($in['cl_ai_min_conf']);
        }
        return $out;
    }

    private static function conf($v): float
    {
        $f = is_numeric($v) ? (float) $v : 0.6;
        if ($f > 1 && $f <= 100) {
            $f /= 100;   // "60" typed as a percentage
        }
        return round(max(0.1, min(1.0, $f)), 2);
    }

    private static function opt(array $config): array
    {
        $o = (array) ($config['ai']['cleaning_ai'] ?? []);
        return [
            'auto'     => !empty($o['auto']),
            'cams'     => array_values(array_filter(array_map(static fn ($c) => EventStore::streamLabel((string) $c), (array) ($o['cams'] ?? [])))),
            'rate_sec' => max(30, (int) (($o['rate_sec'] ?? 0) ?: 120)),
            'min_conf' => self::conf($o['min_conf'] ?? 0.6),
        ];
    }

    /** Is the check switched on for this camera? (blank camera list = every camera) */
    public static function cameraEnabled(array $config, string $camera): bool
    {
        $o = self::opt($config);
        require_once __DIR__ . '/CamDetect.php';
        return $o['auto'] && (!$o['cams'] || in_array(EventStore::streamLabel($camera), $o['cams'], true))
            && CamDetect::on($config, $camera, 'cleaning');   // cleaning switched off for this camera (lib/CamDetect.php)
    }

    /** Seconds between checks per camera. */
    public static function autoRate(array $config): int
    {
        return self::opt($config)['rate_sec'];
    }

    /**
     * Auto-check from /api/ingest: switched on, allowed camera, a person
     * detection (face or body feed — both show the scene) with an image, and
     * not one of our own Claude custom-detection events.
     */
    public static function wantsAuto(array $config, array $rec): bool
    {
        if (!self::cameraEnabled($config, (string) ($rec['stream'] ?? ''))) {
            return false;
        }
        if (strcasecmp((string) ($rec['msg_source'] ?? ''), 'customDetect') === 0) {
            return false;
        }
        if (!in_array((string) ($rec['feed_kind'] ?? ''), ['face', 'body'], true)) {
            return false;
        }
        return self::imageRef($rec) !== '';
    }

    /** The scene frame (whole view) when present, else the trigger crop. */
    public static function imageRef(array $rec): string
    {
        return trim((string) (($rec['bk_image_url'] ?? '') ?: ($rec['trigger_img_url'] ?? '')));
    }

    // ── Ingest hook ──────────────────────────────────────────

    /** Called by api/index.php after the ingest response is sent. Never throws. */
    public static function afterIngest(PDO $pdo, array $config, array $rec, array $payload): void
    {
        try {
            if (!self::wantsAuto($config, $rec)) {
                return;
            }
            $ai = new self($pdo, $config);
            if ($ai->recentlyChecked((string) $rec['stream'], self::autoRate($config))) {
                return;
            }
            $ai->check($rec, self::imageRef($rec));
        } catch (Throwable $e) {
            error_log('[cleaning ai] ' . $e->getMessage());
        }
    }

    /** True when this camera had a check (or one still pending) within $rate seconds. */
    public function recentlyChecked(string $camera, int $rate): bool
    {
        $st = $this->pdo->prepare('SELECT MAX(checked_at) FROM cleaning_ai_checks WHERE camera = :c');
        $st->execute(['c' => EventStore::streamLabel($camera)]);
        $last = (string) ($st->fetchColumn() ?: '');
        return $last !== '' && time() - (int) strtotime($last) < $rate;
    }

    // ── Check ────────────────────────────────────────────────

    /** Claude client on the alert key (CLAUDE_API_KEY2), else the main key. */
    public function claude(): Claude
    {
        $key = (string) (($this->config['ai']['claude_alert_key'] ?? '') ?: ($this->config['ai']['claude_key'] ?? ''));
        return new Claude($key, $this->dir);
    }

    /**
     * Review one detection's frame. $rec is an events row (id, uuid, stream,
     * received_at / trigger_time …). Returns the stored check row (presented).
     */
    public function check(array $rec, string $imageRef): array
    {
        $o      = self::opt($this->config);
        $camera = EventStore::streamLabel((string) ($rec['stream'] ?? 'unknown'));
        $loc    = (string) (($this->config['poc']['cam_locations'][$camera] ?? '') ?: strtoupper($camera));
        $at     = self::eventTime($rec);
        $this->pdo->prepare('INSERT INTO cleaning_ai_checks (event_id, event_uuid, camera, location, event_at, checked_at, cleaning, detected,
                                                             activity, image_ref)
                             VALUES (:e, :u, :c, :l, :a, :t, 0, 0, :act, :r)')
            ->execute(['e' => isset($rec['id']) && is_numeric($rec['id']) ? (int) $rec['id'] : null,
                       'u' => mb_substr((string) ($rec['uuid'] ?? ''), 0, 191) ?: null, 'c' => mb_substr($camera, 0, 64),
                       'l' => mb_substr($loc, 0, 120), 'a' => $at, 't' => date('Y-m-d H:i:s'), 'act' => 'pending',
                       'r' => mb_substr($imageRef, 0, 1000)]);
        $id = (int) $this->pdo->lastInsertId();
        $done = function (array $set) use ($id): array {
            $cols = [];
            foreach (array_keys($set) as $k) {
                $cols[] = "$k = :$k";
            }
            $this->pdo->prepare('UPDATE cleaning_ai_checks SET ' . implode(', ', $cols) . ' WHERE id = :id')->execute($set + ['id' => $id]);
            return $this->find($id) ?? [];
        };

        $img = ImageTool::fetch($this->imageUrl($imageRef), dirname(__DIR__));
        if (!$img) {
            return $done(['activity' => 'error', 'error' => 'Could not load the detection image']);
        }
        $claude = $this->claude();
        if (!$claude->ready()) {
            return $done(['activity' => 'error', 'error' => 'AI key missing (Settings → AI alert key)']);
        }
        $res = $this->review($claude, $img, $camera, $loc);
        if (!$res['ok']) {
            return $done(['activity' => 'error', 'model' => (string) ($res['model'] ?? ''),
                          'error' => mb_substr('AI: ' . ($res['error'] ?? 'review failed'), 0, 500)]);
        }
        $v        = (array) $res['data'];
        $conf     = isset($v['confidence']) ? max(0.0, min(1.0, (float) $v['confidence'])) : 0.0;
        $act      = in_array($v['activity'] ?? '', self::ACTIVITIES, true) ? (string) $v['activity'] : 'other';
        $claimed  = !empty($v['cleaning']) && $act !== 'none';
        $detected = $claimed && $conf >= $o['min_conf'];
        $tools    = array_slice(array_values(array_filter(array_map(static fn ($t) => mb_substr(trim((string) $t), 0, 40), (array) ($v['tools'] ?? [])))), 0, 8);
        $proof    = null;
        if ($detected) {
            $dest = $this->dir . '/proofs/cleaning/' . date('Y/m') . '/cl-' . $id . '-' . bin2hex(random_bytes(4)) . '.webp';
            $w    = ImageTool::toWebp($img['bytes'], $dest, 80, 1920);
            $proof = $w ? ltrim(substr($w['path'], strlen($this->dir)), '/') : null;   // relative to storage/
        }
        return $done([
            'cleaning' => $claimed ? 1 : 0, 'detected' => $detected ? 1 : 0, 'activity' => $claimed ? $act : 'none',
            'people' => max(0, (int) ($v['people_cleaning'] ?? 0)), 'tools' => implode(', ', $tools),
            'confidence' => $conf, 'reason' => mb_substr((string) ($v['reason'] ?? ''), 0, 500), 'proof_path' => $proof,
            'model' => (string) ($res['model'] ?? Claude::modelFor('vision_review')),
        ]);
    }

    /** One conservative vision question with a strict JSON schema. */
    public function review(Claude $claude, array $img, string $camera, string $loc): array
    {
        $v = ImageTool::forVision($img['bytes'], $img['mime']);
        $system = 'You are a vision reviewer for Kian Joo factory CCTV. You judge only what is visible in this single frame. '
            . 'Be conservative: report cleaning only when a person is clearly and actively cleaning. Respond with the JSON object only.';
        $prompt = "Camera {$camera}, location \"{$loc}\". A person was just detected on this camera.\n\n"
            . "Question: is any person in this image actively CLEANING — mopping a floor, sweeping with a broom, wiping or scrubbing a "
            . "surface / machine / table with a cloth or brush, vacuuming, or pushing / working from a cleaning trolley or cart?\n\n"
            . "Rules:\n"
            . "- cleaning = true only if a person is visibly performing the cleaning action or holding a cleaning tool in use (mop, broom, "
            . "cloth, brush, squeegee, vacuum, cleaning trolley). A tool merely standing nearby, or a person just walking, standing, "
            . "operating a machine or carrying ordinary goods, is NOT cleaning.\n"
            . "- activity: mopping | sweeping | wiping | vacuuming | scrubbing | trolley (pushing / working from a cleaning cart) | other "
            . "(clearly cleaning, another way) | none (no cleaning).\n"
            . "- people_cleaning: how many people are cleaning (0 when cleaning = false).\n"
            . "- tools: cleaning tools you can see in use (short nouns, e.g. \"mop\", \"bucket\").\n"
            . "- If the image is too dark, blurred or occluded to tell, cleaning = false.\n"
            . "- confidence is 0.0–1.0 for your cleaning decision.\n- reason: one short sentence describing what you see.";
        return $claude->json('vision_review', $system, [[
            'role' => 'user',
            'content' => [Claude::imageBlock($v['bytes'], $v['mime']), ['type' => 'text', 'text' => $prompt]],
        ]], self::SCHEMA);
    }

    // ── Reading (lib/Cleaning.php) ───────────────────────────

    /**
     * AI checks at $cams / $location with the detection time in [$a, $b).
     * Summary for a cleaning session; null when no camera of the area has the
     * check on and nothing was checked there.
     */
    public function sessionInfo(array $cams, string $location, string $a, string $b, string $state): ?array
    {
        $cams = array_values(array_unique(array_map(static fn ($c) => EventStore::streamLabel((string) $c), $cams)));
        $on   = array_values(array_filter($cams, fn ($c) => self::cameraEnabled($this->config, $c)));
        $rows = $this->rows($cams, $location, $a, $b);
        if (!$on && !$rows) {
            return null;
        }
        $hits = array_values(array_filter($rows, static fn ($r) => (int) $r['detected'] === 1));
        $best = null;
        foreach ($hits as $r) {
            if ($best === null || (float) $r['confidence'] > (float) $best['confidence']) {
                $best = $r;
            }
        }
        $checked = count(array_filter($rows, static fn ($r) => !in_array($r['activity'], ['pending', 'error'], true)));
        $status  = $hits ? 'detected' : ($state === 'upcoming' ? 'upcoming' : ($checked ? 'not_seen' : 'no_checks'));
        return [
            'status' => $status,
            'label'  => ['detected' => 'Cleaning detected by AI', 'not_seen' => 'No cleaning seen by AI',
                         'no_checks' => 'No AI checks in window', 'upcoming' => 'AI check pending'][$status],
            'cameras' => $on, 'checks' => $checked, 'count' => count($hits),
            'first' => $hits ? min(array_column($hits, 'event_at')) : null,
            'last'  => $hits ? max(array_column($hits, 'event_at')) : null,
            'activities' => array_values(array_unique(array_column($hits, 'activity'))),
            'best' => $best ? $this->present($best) : null,
        ];
    }

    /**
     * AI-detected cleaning in [from, to] that falls outside every scheduled
     * session of its area (ad-hoc cleaning). Newest first.
     */
    public function unscheduled(string $from, string $to, array $schedules, ?callable $keep = null, int $limit = 50): array
    {
        $st = $this->pdo->prepare('SELECT * FROM cleaning_ai_checks WHERE detected = 1 AND event_at >= :a AND event_at < :b ORDER BY event_at DESC LIMIT 500');
        $st->execute(['a' => $from . ' 00:00:00', 'b' => date('Y-m-d', strtotime($to) + 86400) . ' 00:00:00']);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if (($keep && !$keep($r)) || $this->inSession((string) $r['location'], (string) $r['camera'], (int) strtotime((string) $r['event_at']), $schedules)) {
                continue;
            }
            $out[] = $this->present($r);
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Is the detection inside a scheduled session for its area (by location, or by a camera mapped to it)? */
    private function inSession(string $loc, string $camera, int $ts, array $schedules): bool
    {
        require_once __DIR__ . '/Cleaning.php';   // lazily: the ingest hook never needs the schedule maths
        $mapped = (string) ($this->config['poc']['cam_locations'][$camera] ?? '');
        foreach (array_unique(array_filter([$loc, $mapped])) as $l) {
            if (Cleaning::activeAt($l, $ts, $schedules)) {
                return true;
            }
        }
        return false;
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM cleaning_ai_checks WHERE id = :i');
        $st->execute(['i' => $id]);
        $r = $st->fetch();
        return $r ? $this->present($r) : null;
    }

    public function recent(int $limit = 20): array
    {
        $st = $this->pdo->query('SELECT * FROM cleaning_ai_checks ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        return array_map([$this, 'present'], $st->fetchAll());
    }

    /** Absolute path of a check's WebP proof (guarded to stay inside storage/proofs/cleaning). */
    public function proofFile(int $id): ?string
    {
        $st = $this->pdo->prepare('SELECT proof_path FROM cleaning_ai_checks WHERE id = :i');
        $st->execute(['i' => $id]);
        $rel = (string) ($st->fetchColumn() ?: '');
        if ($rel === '' || !preg_match('#^proofs/cleaning/[A-Za-z0-9/_.-]+\.webp$#', $rel) || str_contains($rel, '..')) {
            return null;
        }
        $path = realpath($this->dir . '/' . $rel);
        $root = realpath($this->dir . '/proofs/cleaning');
        return ($path && $root && str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $root) . '/') && is_file($path)) ? $path : null;
    }

    private function rows(array $cams, string $location, string $a, string $b): array
    {
        $bind = ['a' => $a, 'b' => $b, 'l' => $location];
        $in   = [];
        foreach ($cams as $i => $c) {
            $in[] = ':c' . $i;
            $bind['c' . $i] = $c;
        }
        $where = $in ? '(location = :l OR camera IN (' . implode(',', $in) . '))' : 'location = :l';
        $st = $this->pdo->prepare("SELECT * FROM cleaning_ai_checks WHERE $where AND event_at >= :a AND event_at < :b ORDER BY event_at ASC");
        $st->execute($bind);
        return $st->fetchAll();
    }

    private function present(array $r): array
    {
        $proof = !empty($r['proof_path']) ? '/api/cleaning/ai/proof/' . (int) $r['id'] : null;
        $scene = $this->publicImage((string) ($r['image_ref'] ?? ''));
        return [
            'id' => (int) $r['id'], 'eventId' => $r['event_id'] !== null ? (int) $r['event_id'] : null,
            'uuid' => (string) ($r['event_uuid'] ?? ''), 'camera' => (string) $r['camera'], 'location' => (string) $r['location'],
            'time' => (string) $r['event_at'], 'checkedAt' => (string) $r['checked_at'],
            'cleaning' => (int) $r['cleaning'] === 1, 'detected' => (int) $r['detected'] === 1,
            'activity' => (string) $r['activity'], 'people' => (int) ($r['people'] ?? 0),
            'tools' => array_values(array_filter(array_map('trim', explode(',', (string) ($r['tools'] ?? ''))))),
            'confidence' => $r['confidence'] !== null ? round((float) $r['confidence'], 2) : null,
            'reason' => (string) ($r['reason'] ?? ''), 'error' => $r['error'] !== null ? (string) $r['error'] : null,
            'model' => (string) ($r['model'] ?? ''),
            'image' => $proof ?: $scene, 'proof' => $proof, 'scene' => $scene,
        ];
    }

    /** Detection time: SenseStudio trigger time when parseable, else when we received it. */
    private static function eventTime(array $rec): string
    {
        if (($ta = (string) ($rec['trigger_at'] ?? '')) !== '' && strtotime($ta)) {
            return $ta;   // normalised at ingest (EventStore::detectedAt)
        }
        $t = trim((string) ($rec['trigger_time'] ?? ''));
        $ts = $t !== '' ? (ctype_digit($t) ? (strlen($t) > 10 ? intdiv((int) $t, 1000) : (int) $t) : strtotime($t)) : false;
        if (!$ts || abs($ts - time()) > 2 * 86400) {
            $ts = strtotime((string) ($rec['received_at'] ?? '')) ?: time();
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /** Fetchable URL for an event image value (relative SenseStudio paths → images.base). */
    private function imageUrl(string $path): string
    {
        if (preg_match('#^https?://#i', $path) || preg_match('#^/?(uploads|storage)/#i', $path)) {
            return $path;
        }
        $base = rtrim((string) ($this->config['images']['base'] ?? ''), '/');
        return $base === '' ? $path : $base . '/' . ltrim($path, '/');
    }

    /** Browser URL for an event image value (same rule as EventStore::fullUrl). */
    private function publicImage(string $path): ?string
    {
        if ($path === '') {
            return null;
        }
        if (preg_match('#^/?uploads/#i', $path)) {
            return '/' . ltrim($path, '/');
        }
        return $this->imageUrl($path);
    }

    private function migrate(): void
    {
        $id  = $this->sqlite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $txt = $this->sqlite ? 'TEXT' : 'VARCHAR(1000)';
        $keys = $this->sqlite ? '' : ', KEY cleaning_ai_cam (camera, checked_at), KEY cleaning_ai_at (event_at)';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS cleaning_ai_checks (
            {$id},
            event_id BIGINT NULL,
            event_uuid VARCHAR(191) NULL,
            camera VARCHAR(64) NOT NULL,
            location VARCHAR(120) NOT NULL,
            event_at VARCHAR(20) NOT NULL,
            checked_at VARCHAR(20) NOT NULL,
            cleaning INT NOT NULL DEFAULT 0,
            detected INT NOT NULL DEFAULT 0,
            activity VARCHAR(20) NOT NULL,
            people INT NULL,
            tools VARCHAR(400) NULL,
            confidence REAL NULL,
            reason {$txt} NULL,
            image_ref {$txt} NULL,
            proof_path VARCHAR(255) NULL,
            model VARCHAR(80) NULL,
            error {$txt} NULL{$keys}
        )");
        if ($this->sqlite) {
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS cleaning_ai_cam ON cleaning_ai_checks (camera, checked_at)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS cleaning_ai_at ON cleaning_ai_checks (event_at)');
        }
    }
}
