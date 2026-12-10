<?php
/**
 * Alert-detection endpoint: forklift operated without PPE.
 *
 *   POST /api/alerts/forklift-ppe[?wait=1]   [ingest token]
 *        body: a SenseStudio HTTP-push payload, or
 *              {"image_url"|"image_base64", "camera", "location"?, "time"?, "id"?}
 *   GET  /api/alerts/forklift-ppe[?limit=]   recent alerts + verdicts [read token]
 *
 * Each alert image is reviewed by Claude vision (the same prompt / verdict
 * schema as lib/PpeForkliftPipeline.php) using CLAUDE_API_KEY2. A confirmed
 * violation (confidence ≥ min_confidence) opens an ITSM ticket in category
 * ppe_forklift with the image as proof; follow-up alerts from the same camera
 * within the episode gap extend that ticket instead of paying for a new review.
 *
 * Every alert is recorded in forklift_alerts (idempotent per alert id), so a
 * re-pushed alert is never reviewed twice.
 */

declare(strict_types=1);

require_once __DIR__ . '/Claude.php';
require_once __DIR__ . '/ImageTool.php';
require_once __DIR__ . '/Tickets.php';
require_once __DIR__ . '/EventStore.php';
require_once __DIR__ . '/PpeForkliftPipeline.php';

final class ForkliftAlert
{
    private array $opt;
    private string $dir;
    private bool $sqlite;

    public function __construct(private PDO $pdo, private array $config)
    {
        $p = (array) ($config['ai']['pipeline'] ?? []);
        $this->opt = [
            'gap_sec'        => max(60, (int) ($p['gap_sec'] ?? 600)),
            'rate_sec'       => max(10, (int) ($p['alert_rate_sec'] ?? 30)),
            'min_confidence' => (float) ($p['min_confidence'] ?? 0.6),
        ];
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

    /** Normalise an incoming alert body. @return array{id:string, camera:string, location:string, at:string, image:?string, b64:?string, sense:bool} */
    public function parse(array $in): array
    {
        $s = static function (array $a, array $keys): string {
            foreach ($keys as $k) {
                if (isset($a[$k]) && is_scalar($a[$k]) && trim((string) $a[$k]) !== '') {
                    return trim((string) $a[$k]);
                }
            }
            return '';
        };
        $sense  = isset($in['triggerEventId']) || isset($in['deviceSerial']) || isset($in['bkImageUrl']);
        $camRaw = $s($in, ['camera', 'stream', 'deviceSerial', 'device_serial', 'deviceName', 'device_name']);
        $camera = $camRaw !== '' ? EventStore::streamLabel($camRaw) : 'unknown';
        $locMap = (array) ($this->config['poc']['cam_locations'] ?? []);
        $loc    = $s($in, ['location']) ?: (string) ($locMap[$camera] ?? '') ?: ($this->config['forklift']['zones'][$camera]['name'] ?? '') ?: strtoupper($camera);
        $at     = $s($in, ['time', 'triggerTime', 'trigger_time', 'timestamp', 'captureTime']);
        $ts     = $at !== '' ? (ctype_digit($at) ? (int) (strlen($at) > 10 ? intdiv((int) $at, 1000) : (int) $at) : strtotime($at)) : false;
        // The scene / background frame shows the whole forklift; the trigger crop may not.
        $image  = $s($in, ['image_url', 'imageUrl', 'bkImageUrl', 'bk_image_url', 'sceneImageUrl', 'triggerImgUrl', 'trigger_img_url', 'captureImageUrl']);
        $b64    = $s($in, ['image_base64', 'imageBase64', 'image']);
        if ($b64 !== '' && preg_match('#^https?://#i', $b64)) {
            $image = $image ?: $b64;
            $b64 = '';
        }
        $id = $s($in, ['id', 'alert_id', 'uuid', 'triggerEventId', 'trigger_event_id']);
        if ($id === '') {
            $id = 'a' . substr(sha1($camera . '|' . ($ts ?: microtime(true)) . '|' . ($image ?: substr($b64, 0, 256))), 0, 24);
        }
        return [
            'id' => mb_substr($id, 0, 120), 'camera' => mb_substr($camera, 0, 64), 'location' => mb_substr((string) $loc, 0, 120),
            'at' => date('Y-m-d H:i:s', $ts ?: time()), 'image' => $image !== '' ? $image : null, 'b64' => $b64 !== '' ? $b64 : null, 'sense' => $sense,
        ];
    }

    /** Record the alert (idempotent). Returns the existing row when this id was seen before. */
    public function accept(array $a): array
    {
        $old = $this->find($a['id']);
        if ($old) {
            return ['duplicate' => true, 'alert' => $old];
        }
        $this->pdo->prepare('INSERT INTO forklift_alerts (alert_id, camera, location, alert_at, image_ref, status, created_at)
                             VALUES (:i, :c, :l, :a, :r, :s, :n)')
            ->execute(['i' => $a['id'], 'c' => $a['camera'], 'l' => $a['location'], 'a' => $a['at'],
                       'r' => $a['image'] !== null ? mb_substr($a['image'], 0, 1000) : ($a['b64'] !== null ? '(base64)' : null),
                       's' => 'pending', 'n' => date('Y-m-d H:i:s')]);
        return ['duplicate' => false, 'alert' => $this->find($a['id'])];
    }

    /**
     * Auto-check from /api/ingest: a body-attribute detection where SenseStudio
     * itself reports a missing helmet or vest, on an allowed camera, while the
     * check is switched on (Settings → Forklift PPE check).
     */
    public static function wantsAuto(array $config, array $rec): bool
    {
        $o = (array) ($config['ai']['forklift_alert'] ?? []);
        if (empty($o['auto'])) {
            return false;
        }
        require_once __DIR__ . '/CamDetect.php';
        if (!CamDetect::on($config, (string) ($rec['stream'] ?? ''), 'forklift')) {
            return false;   // forklift switched off for this camera — no AI spend
        }
        $cams = array_filter(array_map(static fn ($c) => EventStore::streamLabel((string) $c), (array) ($o['cams'] ?? [])));
        if ($cams && !in_array((string) ($rec['stream'] ?? ''), $cams, true)) {
            return false;
        }
        // Skip only when SenseStudio itself confirms both helmet and vest. Person-presence
        // policies (e.g. "All(Human)" ROI events) carry no PPE attributes — Claude judges those.
        // Ppe::itemState reads every attribute style (HatsType, WithReflectiveVest, "Reflective vest": "1" …).
        require_once __DIR__ . '/Ppe.php';
        $d = (array) ($rec['decoded'] ?? []);
        return !(Ppe::itemState('helmet', $d) === true && Ppe::itemState('vest', $d) === true);
    }

    /** True when this camera had a review (or an alert still pending) within $rate seconds. */
    public function recentlyChecked(string $camera, int $rate): bool
    {
        $st = $this->pdo->prepare("SELECT MAX(created_at) FROM forklift_alerts WHERE camera = :c AND status IN ('pending','clear','violation','low_confidence','extended')");
        $st->execute(['c' => $camera]);
        $last = (string) ($st->fetchColumn() ?: '');
        return $last !== '' && time() - (int) strtotime($last) < $rate;
    }

    /** Seconds between auto-check reviews per camera (Settings, default 300). */
    public static function autoRate(array $config): int
    {
        return max(30, (int) (($config['ai']['forklift_alert']['rate_sec'] ?? 0) ?: 300));
    }

    /** Review the alert and open / extend a ticket. Returns the updated alert row. */
    public function process(array $a, ?int $rateSec = null): array
    {
        $rate = $rateSec ?? $this->opt['rate_sec'];
        $done = function (string $status, array $extra = []) use ($a): array {
            $set = ['status = :s', 'processed_at = :p'];
            $bind = ['s' => $status, 'p' => date('Y-m-d H:i:s'), 'i' => $a['id']];
            foreach ($extra as $k => $v) {
                $set[] = "$k = :$k";
                $bind[$k] = $v;
            }
            $this->pdo->prepare('UPDATE forklift_alerts SET ' . implode(', ', $set) . ' WHERE alert_id = :i')->execute($bind);
            return $this->find($a['id']) ?? [];
        };

        // 1) No blind "ongoing episode" extension: a forklift camera sees forklifts all day, so
        //    extending an open ticket without a review would count every detection as a PPE
        //    violation. Only a confirmed verdict (step 5) joins / extends the open ticket.

        // 2) Rate gate per camera (bursty alert sources).
        $st = $this->pdo->prepare("SELECT MAX(processed_at) FROM forklift_alerts WHERE camera = :c AND status IN ('clear','violation','low_confidence') AND alert_id <> :i");
        $st->execute(['c' => $a['camera'], 'i' => $a['id']]);
        $last = (string) ($st->fetchColumn() ?: '');
        if ($last !== '' && time() - (int) strtotime($last) < $rate) {
            return $done('skipped', ['note' => 'Rate limit: camera reviewed ' . (time() - (int) strtotime($last)) . ' s ago']);
        }

        // 3) Image.
        $img = null;
        if ($a['b64'] !== null) {
            $bytes = base64_decode((string) preg_replace('#^data:[^,]*,#', '', $a['b64']), true);
            $mime  = $bytes !== false ? ImageTool::mimeOf($bytes) : null;
            $img   = $mime ? ['bytes' => $bytes, 'mime' => $mime] : null;
        } elseif ($a['image'] !== null) {
            $img = ImageTool::fetch($this->imageUrl($a['image']), dirname(__DIR__));
        }
        if (!$img) {
            return $done('error', ['note' => 'Could not load the alert image']);
        }

        // 4) Claude vision review (CLAUDE_API_KEY2).
        $claude = $this->claude();
        if (!$claude->ready()) {
            return $done('error', ['note' => 'AI key missing (Settings → AI alert key)']);
        }
        $needed = $this->config['forklift']['zones'][$a['camera']]['op_ppe'] ?? ['helmet', 'vest'];
        $res = (new PpeForkliftPipeline($this->pdo, $this->config))->review($claude, $img, $a['camera'], $a['location'], $needed,
            'An alert-detection system flagged this camera image as a possible forklift / PPE alert.');
        if (!$res['ok']) {
            return $done('error', ['note' => mb_substr('AI: ' . ($res['error'] ?? 'review failed'), 0, 500)]);
        }
        $v    = (array) $res['data'];
        $conf = isset($v['confidence']) ? (float) $v['confidence'] : null;
        $claimed   = !empty($v['violation']) && !empty($v['person_operating_forklift']);
        $violation = $claimed && ($conf === null || $conf >= $this->opt['min_confidence']);
        $verdict = ['verdict_json' => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'confidence' => $conf,
                    'model' => (string) ($res['model'] ?? Claude::modelFor('vision_review')), 'note' => mb_substr((string) ($v['reason'] ?? ''), 0, 500)];
        if (!$violation) {
            return $done($claimed ? 'low_confidence' : 'clear', $verdict);
        }

        // 5) Confirmed → join the camera's open ticket if it was confirmed within the gap,
        //    else a new ticket with the image as proof.
        $open = $this->openTicket($a['camera'], $a['location']);
        if ($open && strtotime((string) ($open['event_last_at'] ?: $open['created_at'])) >= strtotime($a['at']) - $this->opt['gap_sec']) {
            $this->extend($open, $a['at']);
            return $done('violation', $verdict + ['ticket_id' => (int) $open['id'], 'note' => mb_substr('Confirmed again — joined ' . $open['ticket_no'] . '. ' . ($v['reason'] ?? ''), 0, 500)]);
        }
        $t = $this->openTicketFor($a, $v, $res);
        if ($t['created']) {
            $tickets = new Tickets($this->pdo, $this->dir);
            $proof = $tickets->attachProof($t['ticket'], $img['bytes'], null);
            $tickets->message((int) $t['ticket']['id'], [], 'ai',
                'AI vision review (alert ' . $a['id'] . '): ' . ($v['reason'] ?? 'violation confirmed')
                . ($proof ? '' : ' — proof image could not be encoded to WebP.'), false, null, null, true);
            $tickets->notifyCreated($t['ticket']);
        }
        return $done('violation', $verdict + ['ticket_id' => (int) $t['ticket']['id']]);
    }

    public function find(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM forklift_alerts WHERE alert_id = :i');
        $st->execute(['i' => $id]);
        $r = $st->fetch();
        return $r ? $this->present($r) : null;
    }

    public function recent(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT * FROM forklift_alerts ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute();
        return array_map([$this, 'present'], $st->fetchAll());
    }

    private function present(array $r): array
    {
        $ticketNo = null;
        if (!empty($r['ticket_id'])) {
            $st = $this->pdo->prepare('SELECT ticket_no FROM tickets WHERE id = :i');
            $st->execute(['i' => (int) $r['ticket_id']]);
            $ticketNo = $st->fetchColumn() ?: null;
        }
        return [
            'id' => (string) $r['alert_id'], 'camera' => (string) $r['camera'], 'location' => (string) $r['location'],
            'at' => (string) $r['alert_at'], 'status' => (string) $r['status'],
            'confidence' => $r['confidence'] !== null ? (float) $r['confidence'] : null,
            'verdict' => $r['verdict_json'] ? json_decode((string) $r['verdict_json'], true) : null,
            'note' => (string) ($r['note'] ?? ''), 'ticket' => $ticketNo,
            'received_at' => (string) $r['created_at'], 'processed_at' => $r['processed_at'] ? (string) $r['processed_at'] : null,
        ];
    }

    private function imageUrl(string $path): string
    {
        if (preg_match('#^https?://#i', $path) || preg_match('#^/?(uploads|storage)/#i', $path)) {
            return $path;
        }
        $base = rtrim((string) ($this->config['images']['base'] ?? ''), '/');
        return $base === '' ? $path : $base . '/' . ltrim($path, '/');
    }

    private function openTicket(string $camera, string $loc): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM tickets WHERE category = :c AND source = 'ai_alert' AND camera = :cam AND location = :l
                                   AND status NOT IN ('resolved','closed') ORDER BY id DESC LIMIT 1");
        $st->execute(['c' => PpeForkliftPipeline::CATEGORY, 'cam' => $camera, 'l' => $loc]);
        return $st->fetch() ?: null;
    }

    private function extend(array $t, string $at): void
    {
        $this->pdo->prepare('UPDATE tickets SET event_last_at = CASE WHEN event_last_at IS NULL OR event_last_at < :a THEN :a2 ELSE event_last_at END,
                                    detection_count = detection_count + 1, updated_at = :u WHERE id = :id')
            ->execute(['a' => $at, 'a2' => $at, 'u' => date('Y-m-d H:i:s'), 'id' => $t['id']]);
    }

    private function openTicketFor(array $a, array $v, array $res): array
    {
        $dedup = 'fkalert:' . sha1($a['camera'] . '|' . $a['location']) . ':' . date('YmdHis', strtotime($a['at']) ?: time());
        $missing = array_values(array_filter(array_map('strval', (array) ($v['missing_ppe'] ?? []))));
        $tickets = new Tickets($this->pdo, $this->dir);
        try {
            $t = $tickets->create([
                'title' => 'Forklift operated without PPE' . ($missing ? ' (' . implode(', ', $missing) . ')' : '') . ' @ ' . $a['location'],
                'description' => (string) ($v['reason'] ?? 'AI vision review confirmed a forklift operator without required PPE.'),
                'priority' => 'high', 'category' => PpeForkliftPipeline::CATEGORY, 'source' => 'ai_alert',
                'location' => $a['location'], 'camera' => $a['camera'],
                'dedup_key' => $dedup, 'event_first_at' => $a['at'], 'event_last_at' => $a['at'],
                'detection_count' => 1, 'defer_notify' => true,
                'meta' => ['alert_id' => $a['id'], 'model' => $res['model'] ?? null, 'confidence' => $v['confidence'] ?? null,
                           'missing_ppe' => $missing, 'helmet' => $v['helmet'] ?? null, 'vest' => $v['vest'] ?? null],
            ], ['id' => 0, 'name' => 'VisionAI alert review', 'tier' => 'admin', 'perms' => []], true);
            return ['created' => true, 'ticket' => $t];
        } catch (PDOException $e) {
            $st = $this->pdo->prepare('SELECT * FROM tickets WHERE dedup_key = :k');
            $st->execute(['k' => $dedup]);
            $t = $st->fetch();
            if (!$t) {
                throw $e;
            }
            $this->extend($t, $a['at']);
            return ['created' => false, 'ticket' => $t];
        }
    }

    private function migrate(): void
    {
        $id = $this->sqlite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $txt = $this->sqlite ? 'TEXT' : 'VARCHAR(1000)';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS forklift_alerts (
            {$id},
            alert_id VARCHAR(120) NOT NULL UNIQUE,
            camera VARCHAR(64) NOT NULL,
            location VARCHAR(120) NOT NULL,
            alert_at VARCHAR(20) NOT NULL,
            image_ref {$txt},
            status VARCHAR(20) NOT NULL,
            confidence REAL NULL,
            model VARCHAR(80) NULL,
            verdict_json TEXT NULL,
            note {$txt} NULL,
            ticket_id INT NULL,
            created_at VARCHAR(20) NOT NULL,
            processed_at VARCHAR(20) NULL
        )");
    }
}
