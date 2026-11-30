<?php
/**
 * Custom detection: operator-defined detection cases checked by Claude vision.
 *
 * A case (Settings → Custom detection) describes in plain words what to look
 * for, which camera streams to watch and how often. Frames arrive two ways:
 *
 *   browser  the dashboard grabs a JPEG from the WebRTC tile and POSTs it to
 *            /api/custom-detect/frame (KJ cameras sit behind MediaMTX; PHP
 *            cannot decode video).
 *   server   maybeRun() (piggy-backed on feed.php) fetches an HTTP snapshot
 *            itself for streams whose source has one (LiveBridge::stillSources).
 *
 * One Claude call per frame answers every due case on that stream. A positive
 * (detected && confidence ≥ min_confidence) saves the frame under
 * uploads/custom/YYYY/MM/, stores an `events` row through EventStore::store()
 * with a SenseStudio-shaped payload (so every page treats it like a SenseStudio
 * detection), and — for action event_ticket — opens or extends an ITSM ticket.
 *
 * Storage:
 *   app_settings.json  custom_detections   case list (config.php → $config['custom_detect']['cases'])
 *   custom_detect_runs                     one row per (call, case): usage + verdict (self-migrating)
 *
 * Claude runs on the alert key (CLAUDE_API_KEY2, else the main key), like
 * lib/ForkliftAlert.php. Nothing returned here carries a key or an RTSP URL.
 */

declare(strict_types=1);

final class CustomDetect
{
    public const SEVERITIES  = ['low', 'medium', 'high', 'critical'];
    public const ACTIONS     = ['event', 'event_ticket'];
    public const MODELS      = ['sonnet', 'haiku'];
    public const PARAM_TYPES = ['yes_no', 'count', 'text'];
    public const SOURCES     = ['browser', 'server', 'test'];
    public const MAX_CASES   = 50;
    public const MAX_FRAME_BYTES = 3 * 1024 * 1024;
    /** A positive within this many seconds of the last one is the same episode (no second ticket). */
    public const EPISODE_GAP = 600;
    /** Browser poll cadence advertised by GET /custom-detect/due. */
    public const POLL_SEC = 15;

    /**
     * USD per million tokens [input, output] — ESTIMATE ONLY, update if pricing
     * changes (Anthropic first-party list prices, Nov 2026). Thinking tokens
     * are billed as output and are included in output_tokens.
     */
    public const PRICING = [
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-haiku-5-5'  => [0.10, 0.50],
    ];
    public const PRICING_NOTE = 'Estimated cost from list prices (Sonnet 5.5 $2 / $10, Haiku 5.5 $0.10 / $0.50 per million input / output tokens). Update CustomDetect::PRICING if pricing changes; the Anthropic Console bill is authoritative.';

    private const ACTOR = ['id' => 0, 'name' => 'VisionAI custom detection', 'tier' => 'admin', 'perms' => []];
    private const SEV_LEVEL = ['low' => '0', 'medium' => '1', 'high' => '2', 'critical' => '3'];

    private bool $sqlite;
    private string $dir;
    /** @var callable|null Test seam: fn(string $useCase, string $system, array $messages, array $schema, array $opts): array (Claude::json shape). */
    private $ai;

    public function __construct(private PDO $pdo, private array $config, ?callable $ai = null)
    {
        $this->sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $this->dir    = rtrim((string) ($config['ai']['storage_dir'] ?? dirname(__DIR__) . '/storage'), '/');
        $this->ai     = $ai;
        $this->migrate();
    }

    // ── cases (app_settings.json) ────────────────────────────

    /** config.php: app_settings custom_detections → $config['custom_detect']. */
    public static function configFrom(array $app): array
    {
        $cases = [];
        foreach ((is_array($app['custom_detections'] ?? null) ? $app['custom_detections'] : []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            try {
                $n = self::normalizeCase($c, null);
            } catch (InvalidArgumentException $e) {
                continue;
            }
            $cases[] = $n;
        }
        return ['cases' => $cases];
    }

    /** @return list<array> normalized cases */
    public static function cases(array $config): array
    {
        return array_values((array) ($config['custom_detect']['cases'] ?? []));
    }

    public static function findCase(array $config, string $id): ?array
    {
        foreach (self::cases($config) as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Validate a case over $cur (null = new). Throws InvalidArgumentException
     * with an operator-readable message.
     */
    public static function normalizeCase(array $in, ?array $cur): array
    {
        $s = static fn ($v, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) (is_scalar($v) ? $v : '')) ?? ''), 0, $max);
        $get = static fn (string $k, $d) => array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $d);

        $id = (string) ($cur['id'] ?? '');
        if ($id === '') {
            $id = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($in['id'] ?? ''))) ?: '';
            $id = $id !== '' ? substr($id, 0, 16) : bin2hex(random_bytes(5));
        }
        $name = $s($get('name', ''), 80);
        if ($name === '') {
            throw new InvalidArgumentException('Give the detection a name.');
        }
        $detect = mb_substr(trim((string) (is_scalar($get('detect', '')) ? $get('detect', '') : '')), 0, 1000);
        if ($detect === '') {
            throw new InvalidArgumentException('Describe what to detect.');
        }

        $params = [];
        $seen = [];
        foreach ((array) $get('params', []) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $label = $s($p['label'] ?? '', 80);
            $key = strtolower((string) ($p['key'] ?? ''));
            $key = trim((string) preg_replace('/[^a-z0-9_]+/', '_', $key !== '' ? $key : strtolower($label)), '_');
            $key = substr($key, 0, 40);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $type = in_array($p['type'] ?? '', self::PARAM_TYPES, true) ? (string) $p['type'] : 'text';
            $params[] = ['key' => $key, 'label' => $label !== '' ? $label : $key, 'type' => $type];
            if (count($params) >= 10) {
                break;
            }
        }

        $streams = [];
        foreach ((array) $get('streams', []) as $st) {
            $st = LiveBridge::label(substr((string) (is_scalar($st) ? $st : ''), 0, 64));
            if ($st !== '' && !in_array($st, $streams, true)) {
                $streams[] = $st;
            }
        }

        $interval = (int) $get('interval_sec', 60);
        $conf = (float) $get('min_confidence', 0.7);
        $sev = (string) $get('severity', 'high');
        $act = (string) $get('action', 'event');
        $model = (string) $get('model', 'sonnet');
        $now = date('Y-m-d H:i:s');
        return [
            'id'             => $id,
            'name'           => $name,
            'detect'         => $detect,
            'params'         => $params,
            'streams'        => array_slice($streams, 0, 64),
            'interval_sec'   => max(30, min(3600, $interval ?: 60)),
            'min_confidence' => round(max(0.0, min(1.0, $conf)), 2),
            'severity'       => in_array($sev, self::SEVERITIES, true) ? $sev : 'high',
            'action'         => in_array($act, self::ACTIONS, true) ? $act : 'event',
            'model'          => in_array($model, self::MODELS, true) ? $model : 'sonnet',
            'enabled'        => filter_var($get('enabled', true), FILTER_VALIDATE_BOOLEAN),
            'created_at'     => (string) ($cur['created_at'] ?? ($in['created_at'] ?? '') ?: $now),
            'updated_at'     => $cur === null && !empty($in['updated_at']) ? (string) $in['updated_at'] : $now,
        ];
    }

    /** Create (empty / unknown id) or update a case; returns the saved case. */
    public static function saveCase(array $in, array &$config): array
    {
        $id = (string) ($in['id'] ?? '');
        $cur = $id !== '' ? self::findCase($config, $id) : null;
        if ($cur === null) {
            unset($in['id'], $in['created_at'], $in['updated_at']);
            if (count(self::cases($config)) >= self::MAX_CASES) {
                throw new InvalidArgumentException('At most ' . self::MAX_CASES . ' custom detections.');
            }
        }
        $new = self::normalizeCase($in, $cur);
        $list = self::patchCases(static function (array $cases) use ($new): array {
            foreach ($cases as $i => $c) {
                if (is_array($c) && ($c['id'] ?? '') === $new['id']) {
                    $cases[$i] = $new;
                    return $cases;
                }
            }
            $cases[] = $new;
            return $cases;
        });
        $config['custom_detect'] = self::configFrom(['custom_detections' => $list]);
        return $new;
    }

    public static function deleteCase(string $id, array &$config): bool
    {
        $found = false;
        $list = self::patchCases(static function (array $cases) use ($id, &$found): array {
            return array_values(array_filter($cases, static function ($c) use ($id, &$found): bool {
                $hit = is_array($c) && ($c['id'] ?? '') === $id;
                $found = $found || $hit;
                return !$hit;
            }));
        });
        $config['custom_detect'] = self::configFrom(['custom_detections' => $list]);
        return $found;
    }

    /** Read-modify-write app_settings.json custom_detections under LOCK_EX; returns the new list. */
    private static function patchCases(callable $fn): array
    {
        $file = dirname(__DIR__) . '/storage/app_settings.json';
        $fp = @fopen($file, 'c+');
        if (!$fp) {
            throw new RuntimeException('Settings file is not writable.');
        }
        try {
            flock($fp, LOCK_EX);
            $app = json_decode((string) stream_get_contents($fp), true);
            $app = is_array($app) ? $app : [];
            $list = array_values($fn(is_array($app['custom_detections'] ?? null) ? $app['custom_detections'] : []));
            $app['custom_detections'] = $list;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($app, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        return $list;
    }

    // ── streams ──────────────────────────────────────────────

    /**
     * Camera streams a case can attach to (no source URLs).
     * @return list<array{name:string, label:string, webrtc:bool, snapshot:bool}>
     */
    public static function streams(array $config): array
    {
        $fleet = LiveBridge::fleetRows($config, false);
        $still = array_flip(LiveBridge::stillSources($config, $fleet));
        $out = [];
        foreach (LiveBridge::desired($config, $fleet) as $name => $d) {
            $name = (string) $name;
            $fn = (string) ($d['fleetName'] ?? '');
            $out[] = [
                'name'     => $name,
                'label'    => $fn !== '' ? $fn : $name,
                'webrtc'   => LiveBridge::webrtcFor($config, $name, $fleet) !== null,
                'snapshot' => isset($still[$name]),
            ];
        }
        return $out;
    }

    // ── scheduling ───────────────────────────────────────────

    private static function aiOff(array $config): bool
    {
        return ($config['ai']['source'] ?? 'claude') === 'off';
    }

    /** Last non-test run per "case|stream". */
    private function lastRuns(): array
    {
        $out = [];
        $st = $this->pdo->query("SELECT case_id, stream, MAX(ran_at) AS last FROM custom_detect_runs WHERE source <> 'test' GROUP BY case_id, stream");
        foreach ($st->fetchAll() as $r) {
            $out[$r['case_id'] . '|' . $r['stream']] = (int) strtotime((string) $r['last']);
        }
        return $out;
    }

    /** Enabled cases attached to $stream whose interval has elapsed (5 s grace for poll jitter). */
    public function due(string $stream, ?array $last = null): array
    {
        if (self::aiOff($this->config)) {
            return [];
        }
        $last ??= $this->lastRuns();
        $now = time();
        $out = [];
        foreach (self::cases($this->config) as $c) {
            if (!$c['enabled'] || !in_array($stream, $c['streams'], true)) {
                continue;
            }
            $t = $last[$c['id'] . '|' . $stream] ?? 0;
            if ($t === 0 || $now - $t >= $c['interval_sec'] - 5) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** Seconds until the next case on $stream becomes due (null = nothing scheduled). */
    public function nextDueIn(string $stream, ?array $last = null): ?int
    {
        $last ??= $this->lastRuns();
        $best = null;
        foreach (self::cases($this->config) as $c) {
            if (!$c['enabled'] || !in_array($stream, $c['streams'], true)) {
                continue;
            }
            $t = $last[$c['id'] . '|' . $stream] ?? 0;
            $in = $t === 0 ? 0 : max(0, $c['interval_sec'] - 5 - (time() - $t));
            $best = $best === null ? $in : min($best, $in);
        }
        return $best;
    }

    /**
     * Streams with due cases right now, for the browser frame grabber.
     * @return list<array{stream:string, case_ids:list<string>, interval_sec:int}>
     */
    public function dueStreams(): array
    {
        if (self::aiOff($this->config)) {
            return [];
        }
        $last = $this->lastRuns();
        $streams = [];
        foreach (self::cases($this->config) as $c) {
            if ($c['enabled']) {
                foreach ($c['streams'] as $s) {
                    $streams[$s] = true;
                }
            }
        }
        $out = [];
        foreach (array_keys($streams) as $s) {
            $due = $this->due((string) $s, $last);
            if ($due) {
                $out[] = ['stream' => (string) $s, 'case_ids' => array_column($due, 'id'),
                          'interval_sec' => min(array_column($due, 'interval_sec'))];
            }
        }
        return $out;
    }

    /**
     * Per-stream exclusive claim so concurrent tabs / the server scheduler
     * never pay twice for the same due slot. Returns the lock handle or null.
     * @return resource|null
     */
    public function claim(string $stream)
    {
        $fp = @fopen($this->dir . '/custom_detect_' . preg_replace('/[^a-z0-9]/', '', $stream) . '.lock', 'c');
        if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
            if ($fp) {
                fclose($fp);
            }
            return null;
        }
        return $fp;
    }

    /** @param resource|null $fp */
    public static function release($fp): void
    {
        if (is_resource($fp)) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Frame from the browser: re-check due cases under the stream claim, then
     * evaluate the due ones.
     * @return array{ran:list<array>, next_due_in:?int, busy?:bool, error?:string}
     */
    public function onFrame(string $stream, string $bytes, string $mime, string $source = 'browser'): array
    {
        if (!$this->due($stream)) {
            return ['ran' => [], 'next_due_in' => $this->nextDueIn($stream)];
        }
        $lock = $this->claim($stream);
        if ($lock === null) {
            return ['ran' => [], 'next_due_in' => self::POLL_SEC, 'busy' => true];
        }
        try {
            $due = $this->due($stream);   // another request may have just run them
            if (!$due) {
                return ['ran' => [], 'next_due_in' => $this->nextDueIn($stream)];
            }
            $res = $this->evaluate($stream, $bytes, $mime, $source, array_column($due, 'id'));
        } finally {
            self::release($lock);
        }
        $ran = [];
        foreach ($res['results'] as $r) {
            $ran[] = array_filter(['case_id' => $r['case_id'], 'detected' => $r['detected'], 'confidence' => $r['confidence'],
                                   'event_id' => $r['event_id'] ?? null, 'ticket_id' => $r['ticket_id'] ?? null],
                static fn ($v) => $v !== null);
        }
        $out = ['ran' => $ran, 'next_due_in' => $this->nextDueIn($stream)];
        if (!$res['ok']) {
            $out['error'] = (string) ($res['error'] ?? 'Evaluation failed');
        }
        return $out;
    }

    /**
     * Server-side scheduler (feed piggyback / cron): due cases on streams with
     * an HTTP snapshot. Throttled to one pass per 30 s via a touch file;
     * returns null when skipped.
     */
    public static function maybeRun(PDO $pdo, array $config, int $budgetSec = 12): ?array
    {
        if (self::aiOff($config) || !self::cases($config)) {
            return null;
        }
        $touch = rtrim((string) ($config['ai']['storage_dir'] ?? dirname(__DIR__) . '/storage'), '/') . '/custom_detect.touch';
        clearstatcache(true, $touch);
        if (is_file($touch) && time() - (int) @filemtime($touch) < 30) {
            return null;
        }
        @touch($touch);
        $wanted = [];
        foreach (self::cases($config) as $c) {
            if ($c['enabled']) {
                foreach ($c['streams'] as $s) {
                    $wanted[$s] = true;
                }
            }
        }
        $fleet = LiveBridge::fleetRows($config, false);
        $stills = array_values(array_filter(LiveBridge::stillSources($config, $fleet), static fn ($s) => isset($wanted[$s])));
        if (!$stills) {
            return null;
        }
        require_once __DIR__ . '/ImageTool.php';
        $self = new self($pdo, $config);
        $desired = LiveBridge::desired($config, $fleet);
        $t0 = time();
        $stats = ['streams' => 0, 'evaluated' => 0, 'hits' => 0, 'no_frame' => 0, 'errors' => 0];
        $last = $self->lastRuns();
        foreach ($stills as $stream) {
            if (time() - $t0 >= $budgetSec) {
                break;
            }
            if (!$self->due($stream, $last)) {
                continue;
            }
            $stats['streams']++;
            $lock = $self->claim($stream);
            if ($lock === null) {
                continue;
            }
            try {
                $due = $self->due($stream);
                if (!$due) {
                    continue;
                }
                $bytes = LiveBridge::fetchStill((string) ($desired[$stream]['src'] ?? ''), 5);
                $mime = $bytes !== null ? ImageTool::mimeOf($bytes) : null;
                if ($bytes === null || $mime === null) {
                    $stats['no_frame']++;
                    continue;
                }
                $res = $self->evaluate($stream, $bytes, $mime, 'server', array_column($due, 'id'));
                $stats['evaluated'] += count($res['results']);
                $stats['hits'] += count(array_filter($res['results'], static fn ($r) => !empty($r['event_id'])));
                if (!$res['ok']) {
                    $stats['errors']++;
                    if (in_array((int) ($res['status'] ?? 0), [401, 403, 429], true)) {
                        break;   // key / quota problem: stop, retry next pass
                    }
                }
            } finally {
                self::release($lock);
            }
        }
        return $stats;
    }

    // ── evaluation ───────────────────────────────────────────

    /** Claude client on the alert key (CLAUDE_API_KEY2), else the main key. */
    private function claude(): Claude
    {
        $key = (string) (($this->config['ai']['claude_alert_key'] ?? '') ?: ($this->config['ai']['claude_key'] ?? ''));
        return new Claude($key, $this->dir);
    }

    /** Strict output schema. Params come back as key/value pairs (strict schemas cannot have free-form objects). */
    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'results' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'case_id'    => ['type' => 'string'],
                        'detected'   => ['type' => 'boolean'],
                        'confidence' => ['type' => 'number'],
                        'reason'     => ['type' => 'string'],
                        'params'     => ['type' => 'array', 'items' => [
                            'type' => 'object',
                            'properties' => ['key' => ['type' => 'string'], 'value' => ['type' => 'string']],
                            'required' => ['key', 'value'],
                            'additionalProperties' => false,
                        ]],
                    ],
                    'required' => ['case_id', 'detected', 'confidence', 'reason', 'params'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['results'],
        'additionalProperties' => false,
    ];

    private const SYSTEM = 'You are a careful industrial-safety vision inspector for a factory CCTV system. '
        . 'You are given one still frame from a fixed security camera and a list of detection cases written by the operator. '
        . 'For EVERY case, decide whether the described situation is clearly visible in THIS frame. '
        . 'Be conservative: report detected=true only when the situation is unambiguously visible; when the relevant person, vehicle or object '
        . 'is absent, too small, blurred, occluded or the frame is dark, report detected=false with a low confidence. '
        . 'Never infer from what might be happening outside the frame. '
        . 'confidence is 0–1 for your detected verdict being a true positive (use ≤ 0.5 for anything uncertain). '
        . 'reason: one short factual sentence about what you see. '
        . 'params: one entry per requested parameter of that case, value as a string — yes_no → "yes" or "no", count → an integer like "2", text → a short phrase. '
        . 'Answer only with the JSON object.';

    /**
     * One Claude call on one frame covering $caseIds (default: all enabled
     * cases on the stream). Records one custom_detect_runs row per case.
     * Positives create events / tickets unless $source is 'test' without
     * $opts['create'].
     *
     * @return array{ok:bool, results:list<array>, model?:string, ms?:int, in_tokens?:int, out_tokens?:int, error?:string, status?:int}
     */
    public function evaluate(string $stream, string $bytes, string $mime, string $source, ?array $caseIds = null, array $opts = []): array
    {
        require_once __DIR__ . '/Claude.php';
        require_once __DIR__ . '/ImageTool.php';
        $source = in_array($source, self::SOURCES, true) ? $source : 'browser';
        $cases = [];
        foreach (self::cases($this->config) as $c) {
            if ($caseIds !== null ? in_array($c['id'], $caseIds, true) : ($c['enabled'] && in_array($stream, $c['streams'], true))) {
                $cases[$c['id']] = $c;
            }
        }
        if (!$cases) {
            return ['ok' => true, 'results' => []];
        }
        if (self::aiOff($this->config)) {
            return ['ok' => false, 'results' => [], 'error' => 'AI is switched off (Settings → AI).'];
        }
        $claude = $this->claude();
        if ($this->ai === null && !$claude->ready()) {
            return ['ok' => false, 'results' => [], 'error' => 'Claude key missing (CLAUDE_API_KEY2 / CLAUDE_API_KEY).'];
        }
        $mime = ImageTool::mimeOf($bytes) ?? $mime;
        $img = ImageTool::forVision($bytes, $mime, 1568);

        // Mixed models on one frame → the stronger one answers all of them.
        $tier = in_array('sonnet', array_column($cases, 'model'), true) ? 'sonnet' : 'haiku';
        $useCase = $tier === 'haiku' ? 'custom_detect_fast' : 'custom_detect';
        $cam = $this->cameraName($stream);
        $lines = [];
        foreach ($cases as $c) {
            $p = $c['params']
                ? "\n  params: " . implode('; ', array_map(static fn ($x) => $x['key'] . ' (' . $x['type'] . ': ' . $x['label'] . ')', $c['params']))
                : "\n  params: none (return an empty params list)";
            $lines[] = '- case_id: ' . $c['id'] . "\n  name: " . $c['name'] . "\n  detect: " . $c['detect'] . $p;
        }
        $prompt = 'Camera: ' . $cam . ' (' . strtoupper($stream) . '), frame time ' . date('Y-m-d H:i') . ".\n"
            . "Evaluate these detection cases on the frame and return one result per case_id:\n" . implode("\n", $lines);
        $msgs = [['role' => 'user', 'content' => [Claude::imageBlock($img['bytes'], $img['mime']), ['type' => 'text', 'text' => $prompt]]]];

        $t0 = microtime(true);
        $res = $this->ai !== null
            ? ($this->ai)($useCase, self::SYSTEM, $msgs, self::SCHEMA, [])
            : $claude->json($useCase, self::SYSTEM, $msgs, self::SCHEMA);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $usage = (array) ($res['usage'] ?? []);
        // Cached system-prompt reads are billed too; count them as input.
        $in  = (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0);
        $out = (int) ($usage['output_tokens'] ?? 0);
        $model = (string) ($res['model'] ?? Claude::modelFor($useCase));
        $callId = bin2hex(random_bytes(8));

        // One call covers several cases: one row per case, tokens split evenly
        // across those rows (remainder on the first) so per-case usage adds up
        // to the real call total.
        $n = count($cases);
        $share = static function (int $total, int $i) use ($n): int {
            return intdiv($total, $n) + ($i === 0 ? $total % $n : 0);
        };

        if (empty($res['ok'])) {
            $err = mb_substr((string) ($res['error'] ?? 'Claude call failed'), 0, 500);
            $i = 0;
            foreach ($cases as $c) {
                $this->record(['call_id' => $callId, 'case_id' => $c['id'], 'stream' => $stream, 'source' => $source, 'model' => $model,
                               'in_tokens' => $share($in, $i), 'out_tokens' => $share($out, $i), 'ms' => $ms, 'detected' => 0, 'error' => $err]);
                $i++;
            }
            return ['ok' => false, 'results' => [], 'error' => $err, 'status' => (int) ($res['status'] ?? 0), 'model' => $model, 'ms' => $ms];
        }

        $byId = [];
        foreach ((array) ($res['data']['results'] ?? []) as $r) {
            if (is_array($r) && isset($r['case_id'])) {
                $byId[(string) $r['case_id']] = $r;
            }
        }
        $results = [];
        $framePath = null;
        $i = 0;
        foreach ($cases as $c) {
            $r = $byId[$c['id']] ?? null;
            $row = ['call_id' => $callId, 'case_id' => $c['id'], 'stream' => $stream, 'source' => $source, 'model' => $model,
                    'in_tokens' => $share($in, $i), 'out_tokens' => $share($out, $i), 'ms' => $ms];
            $i++;
            if ($r === null) {
                $this->record($row + ['detected' => 0, 'error' => 'No verdict returned for this case']);
                $results[] = ['case_id' => $c['id'], 'detected' => false, 'confidence' => null, 'reason' => '', 'params' => (object) [],
                              'error' => 'No verdict returned for this case'];
                continue;
            }
            $conf = isset($r['confidence']) && is_numeric($r['confidence']) ? round(max(0.0, min(1.0, (float) $r['confidence'])), 3) : null;
            $claimed = !empty($r['detected']);
            $hit = $claimed && ($conf ?? 0.0) >= $c['min_confidence'];
            $params = $this->typedParams($c, (array) ($r['params'] ?? []));
            $reason = mb_substr(trim((string) ($r['reason'] ?? '')), 0, 600);
            $out1 = ['case_id' => $c['id'], 'detected' => $claimed, 'confidence' => $conf, 'reason' => $reason,
                     'params' => $params ?: (object) [], 'positive' => $hit];
            $eventId = $ticketId = null;
            if ($hit && ($source !== 'test' || !empty($opts['create']))) {
                try {
                    $framePath ??= $this->saveFrame($bytes, $mime);
                    [$eventId, $ticketId] = $this->onPositive($c, $stream, $cam, $framePath, $bytes, $out1, $model, $source);
                } catch (Throwable $e) {
                    error_log('[custom-detect] positive: ' . $e->getMessage());
                    $row['error'] = mb_substr('Event: ' . $e->getMessage(), 0, 500);
                }
            }
            $this->record($row + ['detected' => $claimed ? 1 : 0, 'confidence' => $conf, 'reason' => $reason,
                                  'params_json' => $params ? json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                                  'event_id' => $eventId, 'ticket_id' => $ticketId]);
            $results[] = $out1 + array_filter(['event_id' => $eventId, 'ticket_id' => $ticketId], static fn ($v) => $v !== null);
        }
        return ['ok' => true, 'results' => $results, 'model' => $model, 'ms' => $ms, 'in_tokens' => $in, 'out_tokens' => $out];
    }

    /** Model key/value strings → typed values for the case's declared params. */
    private function typedParams(array $case, array $pairs): array
    {
        $raw = [];
        foreach ($pairs as $k => $p) {
            if (is_array($p) && isset($p['key'])) {
                $raw[strtolower((string) $p['key'])] = $p['value'] ?? null;
            } elseif (is_string($k)) {
                $raw[strtolower($k)] = $p;   // tolerate an object reply (format fallback)
            }
        }
        $out = [];
        foreach ($case['params'] as $p) {
            if (!array_key_exists($p['key'], $raw)) {
                continue;
            }
            $v = $raw[$p['key']];
            $out[$p['key']] = match ($p['type']) {
                'yes_no' => is_bool($v) ? $v : (in_array(strtolower(trim((string) $v)), ['yes', 'true', 'y', '1'], true)
                    ? true : (in_array(strtolower(trim((string) $v)), ['no', 'false', 'n', '0'], true) ? false : null)),
                'count'  => is_numeric($v) ? max(0, (int) $v) : (preg_match('/\d+/', (string) $v, $m) ? (int) $m[0] : null),
                default  => mb_substr(trim((string) (is_scalar($v) ? $v : json_encode($v))), 0, 200),
            };
        }
        return $out;
    }

    /** Camera display name: SenseStudio name when known, else the stream label upper-cased. */
    private function cameraName(string $stream): string
    {
        $d = LiveBridge::desired($this->config, LiveBridge::fleetRows($this->config, false))[$stream] ?? null;
        $n = is_array($d) ? (string) ($d['fleetName'] ?? '') : '';
        return $n !== '' ? $n : strtoupper($stream);
    }

    /** Save the frame under uploads/custom/YYYY/MM/<uuid>.jpg; returns the web path (/uploads/...). */
    private function saveFrame(string $bytes, string $mime): string
    {
        $rel = 'uploads/custom/' . date('Y/m') . '/' . self::uuid() . '.jpg';
        $abs = dirname(__DIR__) . '/' . $rel;
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0775, true) && !is_dir(dirname($abs))) {
            throw new RuntimeException('uploads/custom is not writable');
        }
        if ($mime !== 'image/jpeg') {
            $bytes = ImageTool::forVision($bytes, $mime, 1920)['bytes'];
        }
        if (@file_put_contents($abs, $bytes, LOCK_EX) === false) {
            throw new RuntimeException('Could not save the frame');
        }
        return '/' . $rel;
    }

    /**
     * Event row (always) + ticket (event_ticket, first positive of an episode).
     * @return array{0:?int, 1:?int} [event id, ticket id]
     */
    private function onPositive(array $c, string $stream, string $cam, string $path, string $bytes, array $v, string $model, string $source): array
    {
        require_once __DIR__ . '/EventStore.php';
        $uuid = 'cd-' . self::uuid();
        $now = DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)));
        $now?->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $trigger = $now ? $now->format('Y-m-d H:i:s.v') : date('Y-m-d H:i:s') . '.000';
        $payload = [
            'uuid'             => $uuid,
            'triggerEventId'   => $uuid,
            'msgSource'        => 'customDetect',
            'eventType'        => 'customDetectEvent',
            'policyId'         => 'cd-' . $c['id'],
            'policyName'       => $c['name'],
            'policyType'       => 'customDetect',
            'triggerImageType' => 'customDetect',
            'deviceSerial'     => strtoupper($stream),
            'deviceName'       => $cam,
            'alertLevel'       => self::SEV_LEVEL[$c['severity']] ?? '2',
            'triggerTime'      => $trigger,
            'triggerImgUrl'    => $path,
            'bkImageUrl'       => $path,
            // Kept in events.raw_json; DashboardMapper surfaces it in the event modal.
            'customDetect'     => [
                'case_id' => $c['id'], 'case_name' => $c['name'], 'detect' => $c['detect'], 'confidence' => $v['confidence'],
                'reason' => $v['reason'], 'params' => $v['params'], 'param_labels' => array_column($c['params'], 'label', 'key'),
                'model' => $model, 'source' => $source, 'severity' => $c['severity'],
            ],
        ];
        $store = new EventStore($this->pdo, $this->config);
        $rec = $store->store($payload, $stream, null, '');
        $eventId = (int) ($rec['id'] ?? 0) ?: null;

        $ticketId = null;
        if ($c['action'] === 'event_ticket') {
            try {
                $ticketId = $this->ticketFor($c, $stream, $cam, $v, $bytes, $eventId, $model);
            } catch (Throwable $e) {
                error_log('[custom-detect] ticket: ' . $e->getMessage());   // the event stands without its ticket
            }
        }
        return [$eventId, $ticketId];
    }

    /** Open a ticket, or extend the one from the same (case, stream) episode (last positive ≤ EPISODE_GAP ago). */
    private function ticketFor(array $c, string $stream, string $cam, array $v, string $bytes, ?int $eventId, string $model): ?int
    {
        require_once __DIR__ . '/Tickets.php';
        $now = date('Y-m-d H:i:s');
        $prefix = 'cd:' . $c['id'] . ':' . $stream . ':';
        $st = $this->pdo->prepare("SELECT * FROM tickets WHERE source = 'custom_detect' AND dedup_key LIKE :p
                                   AND status NOT IN ('resolved','closed') ORDER BY id DESC LIMIT 1");
        $st->execute(['p' => $prefix . '%']);
        $open = $st->fetch() ?: null;
        if ($open && strtotime((string) ($open['event_last_at'] ?: $open['created_at'])) >= time() - self::EPISODE_GAP) {
            $this->extend($open, $now);
            return (int) $open['id'];
        }
        $loc = (string) ($this->config['poc']['cam_locations'][$stream] ?? '') ?: $cam;
        $prio = in_array($c['severity'], Tickets::PRIORITIES, true) ? $c['severity'] : 'high';
        $dedup = $prefix . date('YmdHis');
        $tickets = new Tickets($this->pdo, $this->dir);
        try {
            $t = $tickets->create([
                'title' => mb_substr($c['name'] . ' @ ' . $loc, 0, 200),
                'description' => ($v['reason'] !== '' ? $v['reason'] : 'Custom detection confirmed by AI vision review.')
                    . "\n\nDetection rule: " . $c['detect'],
                'priority' => $prio, 'category' => 'safety', 'source' => 'custom_detect',
                'location' => mb_substr($loc, 0, 120), 'camera' => $stream, 'event_id' => $eventId,
                'dedup_key' => $dedup, 'event_first_at' => $now, 'event_last_at' => $now,
                'detection_count' => 1, 'defer_notify' => true,
                'meta' => ['custom_detect' => $c['id'], 'case_name' => $c['name'], 'model' => $model,
                           'confidence' => $v['confidence'], 'params' => $v['params']],
            ], self::ACTOR, true);
        } catch (PDOException $e) {
            $st = $this->pdo->prepare('SELECT * FROM tickets WHERE dedup_key = :k');
            $st->execute(['k' => $dedup]);
            $t = $st->fetch();
            if (!$t) {
                throw $e;
            }
            $this->extend($t, $now);
            return (int) $t['id'];
        }
        $proof = $tickets->attachProof($t, $bytes, $eventId);
        $tickets->message((int) $t['id'], [], 'ai',
            'AI custom detection "' . $c['name'] . '" (confidence ' . ($v['confidence'] !== null ? round($v['confidence'] * 100) . '%' : 'n/a') . '): '
            . ($v['reason'] ?: 'detected') . ($proof ? '' : ' — proof image could not be encoded to WebP.'), false, null, null, true);
        $tickets->notifyCreated($t);
        return (int) $t['id'];
    }

    private function extend(array $t, string $at): void
    {
        $this->pdo->prepare('UPDATE tickets SET event_last_at = CASE WHEN event_last_at IS NULL OR event_last_at < :a THEN :a2 ELSE event_last_at END,
                                    detection_count = detection_count + 1, updated_at = :u WHERE id = :id')
            ->execute(['a' => $at, 'a2' => $at, 'u' => date('Y-m-d H:i:s'), 'id' => $t['id']]);
    }

    // ── runs / usage ─────────────────────────────────────────

    private function record(array $r): void
    {
        $row = [
            'call_id' => $r['call_id'], 'case_id' => $r['case_id'], 'stream' => $r['stream'], 'ran_at' => date('Y-m-d H:i:s'),
            'source' => $r['source'], 'model' => $r['model'], 'in_tokens' => (int) $r['in_tokens'], 'out_tokens' => (int) $r['out_tokens'],
            'ms' => (int) $r['ms'], 'detected' => (int) ($r['detected'] ?? 0), 'confidence' => $r['confidence'] ?? null,
            'reason' => $r['reason'] ?? null, 'params_json' => $r['params_json'] ?? null, 'event_id' => $r['event_id'] ?? null,
            'ticket_id' => $r['ticket_id'] ?? null, 'error' => $r['error'] ?? null,
        ];
        $cols = array_keys($row);
        $this->pdo->prepare('INSERT INTO custom_detect_runs (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')')->execute($row);
    }

    public static function cost(string $model, int $in, int $out): float
    {
        $p = self::PRICING[$model] ?? self::PRICING['claude-sonnet-5-5'];
        return ($in * $p[0] + $out * $p[1]) / 1_000_000;
    }

    /** Totals since $from: distinct Claude calls, tokens, estimated USD. */
    private function totals(string $from): array
    {
        $st = $this->pdo->prepare('SELECT model, COUNT(DISTINCT call_id) AS calls, SUM(in_tokens) AS tin, SUM(out_tokens) AS tout
                                   FROM custom_detect_runs WHERE ran_at >= :f GROUP BY model');
        $st->execute(['f' => $from]);
        $o = ['calls' => 0, 'in' => 0, 'out' => 0, 'cost' => 0.0];
        foreach ($st->fetchAll() as $r) {
            $o['calls'] += (int) $r['calls'];
            $o['in'] += (int) $r['tin'];
            $o['out'] += (int) $r['tout'];
            $o['cost'] += self::cost((string) $r['model'], (int) $r['tin'], (int) $r['tout']);
        }
        $o['cost'] = round($o['cost'], 4);
        return $o;
    }

    /** usage {today, d7, d30, by_case (30 days)}. */
    public function usage(): array
    {
        $by = [];
        $st = $this->pdo->prepare('SELECT case_id, model, COUNT(*) AS calls, SUM(in_tokens) AS tin, SUM(out_tokens) AS tout,
                                          SUM(CASE WHEN event_id IS NOT NULL THEN 1 ELSE 0 END) AS hits
                                   FROM custom_detect_runs WHERE ran_at >= :f GROUP BY case_id, model');
        $st->execute(['f' => date('Y-m-d 00:00:00', strtotime('-29 days'))]);
        foreach ($st->fetchAll() as $r) {
            $id = (string) $r['case_id'];
            $b = $by[$id] ?? ['calls' => 0, 'in' => 0, 'out' => 0, 'cost' => 0.0, 'hits' => 0];
            $b['calls'] += (int) $r['calls'];
            $b['in'] += (int) $r['tin'];
            $b['out'] += (int) $r['tout'];
            $b['hits'] += (int) $r['hits'];
            $b['cost'] = round($b['cost'] + self::cost((string) $r['model'], (int) $r['tin'], (int) $r['tout']), 4);
            $by[$id] = $b;
        }
        return [
            'today'   => $this->totals(date('Y-m-d 00:00:00')),
            'd7'      => $this->totals(date('Y-m-d 00:00:00', strtotime('-6 days'))),
            'd30'     => $this->totals(date('Y-m-d 00:00:00', strtotime('-29 days'))),
            'by_case' => (object) $by,
            'by_case_period' => '30d',
        ];
    }

    /** Cases + last_run_at, last_hit_at, runs_today, hits_today. */
    public function casesView(): array
    {
        $agg = [];
        $st = $this->pdo->prepare("SELECT case_id, MAX(ran_at) AS last_run, MAX(CASE WHEN detected = 1 THEN ran_at END) AS last_hit,
                                          SUM(CASE WHEN ran_at >= :d THEN 1 ELSE 0 END) AS runs_today,
                                          SUM(CASE WHEN ran_at >= :d2 AND event_id IS NOT NULL THEN 1 ELSE 0 END) AS hits_today
                                   FROM custom_detect_runs GROUP BY case_id");
        $st->execute(['d' => date('Y-m-d 00:00:00'), 'd2' => date('Y-m-d 00:00:00')]);
        foreach ($st->fetchAll() as $r) {
            $agg[(string) $r['case_id']] = $r;
        }
        return array_map(static function (array $c) use ($agg): array {
            $a = $agg[$c['id']] ?? [];
            return $c + [
                'last_run_at' => ($a['last_run'] ?? null) ?: null,
                'last_hit_at' => ($a['last_hit'] ?? null) ?: null,
                'runs_today'  => (int) ($a['runs_today'] ?? 0),
                'hits_today'  => (int) ($a['hits_today'] ?? 0),
            ];
        }, self::cases($this->config));
    }

    public function runs(?string $caseId, int $limit = 50): array
    {
        $sql = 'SELECT * FROM custom_detect_runs' . ($caseId ? ' WHERE case_id = :c' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit));
        $st = $this->pdo->prepare($sql);
        $st->execute($caseId ? ['c' => $caseId] : []);
        return array_map(static function (array $r): array {
            return [
                'id' => (int) $r['id'], 'case_id' => (string) $r['case_id'], 'stream' => (string) $r['stream'], 'ran_at' => (string) $r['ran_at'],
                'source' => (string) $r['source'], 'model' => (string) $r['model'], 'in_tokens' => (int) $r['in_tokens'],
                'out_tokens' => (int) $r['out_tokens'], 'ms' => (int) $r['ms'], 'detected' => (bool) $r['detected'],
                'confidence' => $r['confidence'] !== null ? (float) $r['confidence'] : null, 'reason' => (string) ($r['reason'] ?? ''),
                'params' => $r['params_json'] ? json_decode((string) $r['params_json'], true) : null,
                'event_id' => $r['event_id'] !== null ? (int) $r['event_id'] : null,
                'ticket_id' => $r['ticket_id'] !== null ? (int) $r['ticket_id'] : null,
                'error' => $r['error'] !== null ? (string) $r['error'] : null,
                'cost' => round(self::cost((string) $r['model'], (int) $r['in_tokens'], (int) $r['out_tokens']), 5),
            ];
        }, $st->fetchAll());
    }

    // ── internals ────────────────────────────────────────────

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return bin2hex($b);
    }

    private function migrate(): void
    {
        $id  = $this->sqlite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $txt = $this->sqlite ? 'TEXT' : 'VARCHAR(1000)';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS custom_detect_runs (
            {$id},
            call_id VARCHAR(32) NOT NULL,
            case_id VARCHAR(32) NOT NULL,
            stream VARCHAR(64) NOT NULL,
            ran_at VARCHAR(20) NOT NULL,
            source VARCHAR(10) NOT NULL,
            model VARCHAR(80) NOT NULL,
            in_tokens INT NOT NULL DEFAULT 0,
            out_tokens INT NOT NULL DEFAULT 0,
            ms INT NOT NULL DEFAULT 0,
            detected INT NOT NULL DEFAULT 0,
            confidence REAL NULL,
            reason {$txt} NULL,
            params_json TEXT NULL,
            event_id INT NULL,
            ticket_id INT NULL,
            error {$txt} NULL
        )");
        if ($this->sqlite) {
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_case ON custom_detect_runs(case_id, stream, ran_at)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_cdr_ran ON custom_detect_runs(ran_at)');
        } else {
            try {
                $this->pdo->exec('CREATE INDEX idx_cdr_case ON custom_detect_runs(case_id, stream, ran_at)');
                $this->pdo->exec('CREATE INDEX idx_cdr_ran ON custom_detect_runs(ran_at)');
            } catch (PDOException $e) {
                // already exists
            }
        }
    }
}
