<?php
/**
 * Claude PPE check per camera (Settings → Custom detection → PPE compliance,
 * per-camera "AI check when SenseStudio sends no PPE attributes").
 *
 * A person detection from a camera whose PPE rule has `ai` on, carrying no
 * usable attribute for any required item (e.g. the body-attribute policy only
 * pushes All(Human)), is reviewed by Claude vision after /api/ingest has
 * answered SenseStudio. Each person Claude judges becomes a normal PPE check
 * (ppe_checks, source = 'claude'), so the PPE page counts it exactly like an
 * attribute check; a missing item tags the event PpeMissing and raises the
 * same alert an attribute violation raises at ingest.
 *
 * Uses the alert key (CLAUDE_API_KEY2, else the main key), at most one review
 * per camera every ppe_ai_rate seconds (default 300). Every attempt is logged
 * in ppe_ai_checks (one per event), errors included, so a failing key never
 * turns into a request per detection.
 */

declare(strict_types=1);

require_once __DIR__ . '/Claude.php';
require_once __DIR__ . '/ImageTool.php';
require_once __DIR__ . '/EventStore.php';
require_once __DIR__ . '/Ppe.php';

final class PpeAiCheck
{
    /** How each item is described to Claude. */
    private const ASK = [
        'helmet'  => 'a safety helmet / hard hat (a cloth cap, bonnet or other hat does NOT count)',
        'vest'    => 'a high-visibility / reflective safety vest',
        'goggles' => 'safety goggles or safety glasses',
        'gloves'  => 'safety gloves',
        'boots'   => 'safety boots',
        'hairnet' => 'a hair net / hair cap covering the hair',
        'ear'     => 'ear muffs or ear plugs',
    ];
    private const MAX_PEOPLE = 6;

    private string $dir;
    private bool $sqlite;

    public function __construct(private PDO $pdo, private array $config)
    {
        $this->dir    = (string) ($config['ai']['storage_dir'] ?? dirname(__DIR__) . '/storage');
        $this->sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $this->migrate();
    }

    /** Claude client on the alert key (CLAUDE_API_KEY2), else the main key. */
    public function claude(): Claude
    {
        $key = (string) (($this->config['ai']['claude_alert_key'] ?? '') ?: ($this->config['ai']['claude_key'] ?? ''));
        return new Claude($key, $this->dir);
    }

    /** Seconds between Claude PPE checks per camera (Settings, default 300). */
    public static function rate(array $config): int
    {
        return max(30, (int) (($config['ppe']['ai_rate'] ?? 0) ?: 300));
    }

    /**
     * The PPE items to ask Claude about for a freshly stored detection, or []
     * when no check is due: the camera's rule has the AI check off, the event is
     * not a person detection, it is already a violation, or SenseStudio reported
     * at least one required item itself.
     *
     * @return list<string>
     */
    public static function wants(array $config, array $rec): array
    {
        try {
            if (($rec['msg_source'] ?? '') === 'customDetect') {
                return [];
            }
            $stream = (string) ($rec['stream'] ?? '');
            $rule   = Ppe::camRule($config, $stream);
            if (!$rule || empty($rule['ai'])) {
                return [];
            }
            $dec = (array) ($rec['decoded'] ?? []);
            if (!empty($dec['PpeMissing'])) {
                return [];
            }
            if ((isset($dec['All(Vehicle)']) || isset($dec['All(Moped)'])) && !isset($dec['All(Human)'])) {
                return [];   // a vehicle, not a person
            }
            if ((string) ($rec['trigger_img_url'] ?? '') === '' && (string) ($rec['bk_image_url'] ?? '') === '') {
                return [];
            }
            $req = Ppe::requirement(Ppe::pointOf($config, $stream), time(), $config, $stream)['items'];
            $ctx = Ppe::ctx($config, Ppe::policyText($rec));
            foreach ($req as $it) {
                if (Ppe::itemState($it, $dec, $ctx) !== null) {
                    return [];   // SenseStudio answered for this event — the attribute check stands
                }
            }
            return array_values(array_intersect(array_keys(self::ASK), $req));
        } catch (Throwable $e) {
            error_log('[ppe ai] wants: ' . $e->getMessage());
            return [];
        }
    }

    /** True when this camera had a Claude PPE check attempt within $rate seconds. */
    public function recentlyChecked(string $camera, int $rate): bool
    {
        $st = $this->pdo->prepare('SELECT MAX(created_at) FROM ppe_ai_checks WHERE camera = :c');
        $st->execute(['c' => EventStore::streamLabel($camera)]);
        $last = (string) ($st->fetchColumn() ?: '');
        return $last !== '' && time() - (int) strtotime($last) < $rate;
    }

    /**
     * Review one stored detection (row as returned by EventStore::store) and
     * record the verdict. Returns the ppe_ai_checks row.
     */
    public function process(array $rec, array $items): array
    {
        $eventId = (int) ($rec['id'] ?? 0);
        $camera  = EventStore::streamLabel((string) ($rec['stream'] ?? ''));
        try {
            $this->pdo->prepare('INSERT INTO ppe_ai_checks (event_id, camera, items, status, created_at) VALUES (:e, :c, :i, :s, :n)')
                ->execute(['e' => $eventId, 'c' => $camera, 'i' => implode(',', $items), 's' => 'pending', 'n' => date('Y-m-d H:i:s')]);
        } catch (PDOException $e) {
            return $this->find($eventId) ?? [];   // already checked
        }
        $done = function (string $status, array $extra = []) use ($eventId): array {
            $set  = ['status = :s', 'processed_at = :p'];
            $bind = ['s' => $status, 'p' => date('Y-m-d H:i:s'), 'e' => $eventId];
            foreach ($extra as $k => $v) {
                $set[] = "$k = :$k";
                $bind[$k] = $v;
            }
            $this->pdo->prepare('UPDATE ppe_ai_checks SET ' . implode(', ', $set) . ' WHERE event_id = :e')->execute($bind);
            return $this->find($eventId) ?? [];
        };

        // Image: the person crop SenseStudio detected, else the scene frame.
        $store = new EventStore($this->pdo, $this->config);
        $img   = null;
        foreach (['trigger_img_url', 'bk_image_url'] as $col) {
            $url = $store->fullUrl(($rec[$col] ?? '') !== '' ? (string) $rec[$col] : null);
            if ($url && ($img = ImageTool::fetch($url, dirname(__DIR__)))) {
                break;
            }
        }
        if (!$img) {
            return $done('error', ['note' => 'Could not load the detection image']);
        }
        $claude = $this->claude();
        if (!$claude->ready()) {
            return $done('error', ['note' => 'Claude key missing (CLAUDE_API_KEY2 / Settings → AI alert key)']);
        }
        $loc = Ppe::pointOf($this->config, $camera);
        $res = $this->review($claude, $img, $camera, $loc, $items);
        if (!$res['ok']) {
            return $done('error', ['note' => mb_substr('Claude: ' . ($res['error'] ?? 'review failed'), 0, 500)]);
        }
        $v       = (array) $res['data'];
        $verdict = ['verdict_json' => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'model' => (string) ($res['model'] ?? Claude::modelFor('vision_review')),
                    'note' => mb_substr((string) ($v['reason'] ?? ''), 0, 500)];

        // One PPE check per person judged. A "missing" below the confidence floor counts as unclear.
        $min   = (float) ($this->config['ai']['pipeline']['min_confidence'] ?? 0.6);
        $req   = Ppe::requirement($loc, strtotime((string) ($rec['received_at'] ?? '')) ?: time(), $this->config, $camera);
        $ppe   = new Ppe($this->pdo, $this->config, $store);
        $miss  = [];
        $n     = 0;
        foreach (array_slice((array) ($v['people'] ?? []), 0, self::MAX_PEOPLE) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $sure = !isset($p['confidence']) || (float) $p['confidence'] >= $min;
            $m = $u = [];
            foreach ($items as $it) {
                $s = (string) ($p[$it] ?? 'unclear');
                if ($s === 'missing' && $sure) {
                    $m[] = $it;
                } elseif ($s !== 'worn') {
                    $u[] = $it;
                }
            }
            if (count($u) === count($items)) {
                continue;   // nothing visible for this person
            }
            $ppe->record($eventId, $rec, ['required' => $items, 'missing' => $m, 'unknown' => $u], $loc, $req['schedule'], 'claude');
            $miss = array_values(array_unique(array_merge($miss, $m)));
            $n++;
        }
        if ($n === 0) {
            return $done('unclear', $verdict);
        }
        if (!$miss) {
            return $done('compliant', $verdict + ['people' => $n]);
        }

        // Violation: the same tag an attribute check sets at ingest → PPE incident + alert.
        $st = $this->pdo->prepare('SELECT decoded_json FROM events WHERE id = :id');
        $st->execute(['id' => $eventId]);
        $dec = json_decode((string) ($st->fetchColumn() ?: ''), true) ?: [];
        if (empty($dec['PpeMissing'])) {
            $dec['PpeMissing'] = Ppe::missingText($miss);
            $dec['PpeSource']  = 'Claude vision check';
            if ($req['schedule']) {
                $dec['PpeCleaning'] = $req['schedule']['name'];
            }
            $this->pdo->prepare('UPDATE events SET decoded_json = :j WHERE id = :id')
                ->execute(['j' => json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $eventId]);
            try {
                $store->alertLate($eventId);
            } catch (Throwable $e) {
                error_log('[ppe ai] alert: ' . $e->getMessage());
            }
        }
        return $done('violation', $verdict + ['people' => $n, 'missing' => implode(',', $miss)]);
    }

    /** Claude vision: does each visible person wear each item? */
    public function review(Claude $claude, array $img, string $camera, string $loc, array $items): array
    {
        $v = ImageTool::forVision($img['bytes'], $img['mime']);
        $props = [];
        foreach ($items as $it) {
            $props[$it] = ['type' => 'string', 'enum' => ['worn', 'missing', 'unclear']];
        }
        $props['confidence'] = ['type' => 'number'];
        $schema = [
            'type' => 'object',
            'properties' => [
                'people' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $props,
                    'required' => array_keys($props), 'additionalProperties' => false]],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['people', 'reason'],
            'additionalProperties' => false,
        ];
        $list = implode("\n", array_map(static fn ($it) => "- {$it}: " . self::ASK[$it], $items));
        $system = 'You are a workplace-safety vision reviewer for Kian Joo factory CCTV. You judge only what is visible in the image. '
            . 'Respond with the JSON object only.';
        $prompt = "Camera " . strtoupper($camera) . ($loc !== '' ? ", location \"{$loc}\"" : '') . ". SenseStudio detected a person here.\n\n"
            . "For each clearly visible person (at most " . self::MAX_PEOPLE . ", largest first), say whether they wear each required PPE item:\n{$list}\n\n"
            . "Rules:\n- worn = clearly visible on the person; missing = the body part is clearly visible and the item is not there; "
            . "unclear = occluded, out of frame, too small or too blurry to judge.\n"
            . "- Judge every item separately. Do not guess.\n- people = [] when no person is visible.\n"
            . "- confidence is 0.0–1.0 for that person's answers.\n- reason: one short sentence describing what you see.";
        return $claude->json('vision_review', $system, [[
            'role' => 'user',
            'content' => [Claude::imageBlock($v['bytes'], $v['mime']), ['type' => 'text', 'text' => $prompt]],
        ]], $schema);
    }

    public function find(int $eventId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ppe_ai_checks WHERE event_id = :e');
        $st->execute(['e' => $eventId]);
        $r = $st->fetch();
        return $r ? $this->present($r) : null;
    }

    public function recent(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ppe_ai_checks ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute();
        return array_map([$this, 'present'], $st->fetchAll());
    }

    private function present(array $r): array
    {
        return [
            'eventId' => (int) $r['event_id'], 'camera' => strtoupper((string) $r['camera']),
            'items' => array_values(array_filter(explode(',', (string) $r['items']))), 'status' => (string) $r['status'],
            'people' => $r['people'] !== null ? (int) $r['people'] : null,
            'missing' => array_values(array_filter(explode(',', (string) ($r['missing'] ?? '')))),
            'verdict' => $r['verdict_json'] ? json_decode((string) $r['verdict_json'], true) : null,
            'model' => (string) ($r['model'] ?? ''), 'note' => (string) ($r['note'] ?? ''),
            'at' => (string) $r['created_at'], 'processed_at' => $r['processed_at'] ? (string) $r['processed_at'] : null,
        ];
    }

    private function migrate(): void
    {
        $id  = $this->sqlite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $txt = $this->sqlite ? 'TEXT' : 'VARCHAR(1000)';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS ppe_ai_checks (
            {$id},
            event_id BIGINT NOT NULL UNIQUE,
            camera VARCHAR(64) NOT NULL,
            items VARCHAR(120) NOT NULL,
            status VARCHAR(20) NOT NULL,
            people INT NULL,
            missing VARCHAR(120) NULL,
            model VARCHAR(80) NULL,
            verdict_json TEXT NULL,
            note {$txt} NULL,
            created_at VARCHAR(20) NOT NULL,
            processed_at VARCHAR(20) NULL
        )");
    }
}
