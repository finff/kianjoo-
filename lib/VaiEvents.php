<?php
/**
 * Vision AI (TM One VAI, Studio v3) detections → the dashboard's event store.
 *
 * VAI runs the detection policies (e.g. scene template "KianJooForklist" on CAM05) but
 * its push is not configured, so the site PULLS: EVENTHANDLER /realTime/eventSearch per
 * scene template (page size ≥ 10), newest first, until it reaches events it already has.
 * Each record is stored through EventStore::store() with a SenseStudio-shaped payload
 * (msgSource 'vai'), so every page, incident grouping and alert treats it like a pushed
 * detection.
 *
 * Images: VAI returns an object key (bkImageUrl) that only its API can serve
 * (/UTILITY/files/downloadImage). Events store a signed site URL
 * /api/vai/image?k=<key>&s=<hmac>; the image is fetched from VAI when first viewed and
 * cached under storage/vai_img/ for a few days — thousands of ~1 MB frames a day are
 * never bulk-copied.
 *
 * Connection: $config['vai_tmone'] (external account KIANJOO-WEB) through its own token
 * cache; the lockout guard in SenseApi applies. Runs only while the detection source is
 * Vision AI (Settings → Detection source), at most once a minute, under a file lock.
 */

declare(strict_types=1);

require_once __DIR__ . '/SenseApi.php';
require_once __DIR__ . '/EventStore.php';
require_once __DIR__ . '/CamDetect.php';

final class VaiEvents
{
    private const STATE      = 'vai_events_state.json';
    private const LOCK       = 'vai_events.lock';
    private const TOKEN      = 'vai_tmone_token.json';
    private const EVERY      = 60;      // s between automatic pulls
    private const PAGE       = 50;      // eventSearch page size (VAI requires ≥ 10)
    private const MAX_RUN    = 300;     // events stored per run at most
    private const OVERLAP    = 120;     // s re-read before the cursor (late-arriving records)
    private const FIRST_BACK = 3600;    // first run: look back this far
    private const META_TTL   = 3600;    // template / device list cache
    private const VERIFY_MAX  = 20;     // forklift AI checks per run (cost / time guard)
    private const VERIFY_WAIT = 1200;   // s: a forklift detection not checkable for this long is stored unverified
    public const  IMG_DIR    = 'vai_img';
    public const  IMG_KEEP   = 7 * 86400;   // ticket images are kept for good in storage/evidence/ (lib/TicketEvidence.php)

    /** @var array<string, array{id:string, name:string}> VAI person uid → employee */
    private array $vaiPeople = [];
    /** Forklift AI checks left in this run. */
    private int $verifyLeft = 0;
    private int $ppeLeft = 0;      // PPE AI checks left this run (own budget: forklift checks must not starve PPE / faces)
    /** Why the last verify returned null: 'budget' (checks used up this run — retry, never store unverified), or an AI / image problem. */
    private string $verifyErr = '';

    /** A VAI scene template whose detections are forklift use cases (KianJooForklist / forklift algo). */
    public static function isForkliftTpl(array $tpl): bool
    {
        return (bool) preg_match('/fork.?li(ft|st)/i', ($tpl['name'] ?? '') . ' ' . ($tpl['algo'] ?? ''));
    }

    /**
     * Ask the AI whether the detected person is on / operating a forklift.
     * Crops around VAI's detection box (wide enough to show the vehicle) and sends that.
     * @return array{ok:bool, confidence:?float, reason:string, model?:string}|null  null = not checked now (retry)
     */
    private function verifyForklift(SenseApi $api, array $r): ?array
    {
        $this->verifyErr = '';
        if ($this->verifyLeft <= 0) {
            $this->verifyErr = 'budget';
            return null;
        }
        require_once __DIR__ . '/Claude.php';
        require_once __DIR__ . '/ImageTool.php';
        $claude = Claude::fromConfig($this->config);
        if (!$claude->ready()) {
            $this->verifyErr = 'AI not configured';
            return null;
        }
        $key = (string) ($r['bkImageUrl'] ?? '');
        $raw = $key !== '' ? self::image($this->config, $this->storageDir, $key) : null;
        if ($raw === null) {
            $this->verifyErr = 'image unavailable';
            return null;
        }
        $this->verifyLeft--;
        $img = is_array($r['detect'] ?? null) ? ImageTool::cropBox($raw, $r['detect']) : null;
        $img ??= ImageTool::forVision($raw, 'image/jpeg', 1024);
        // Driver PPE checked at the same time ("Driving forklift without PPE"): vest / helmet / boots.
        $ppeIt = array_values(array_intersect(['vest', 'helmet', 'boots'], (array) ($this->config['vai_events']['forklift_ppe'] ?? ['vest', 'helmet', 'boots'])));
        $ppeProps = [];
        foreach ($ppeIt as $it) {
            $ppeProps[$it] = ['type' => 'string', 'enum' => ['worn', 'not_worn', 'cannot_tell']];
        }
        $props = [
            'person_on_forklift' => ['type' => 'boolean'],
            'forklift_visible'   => ['type' => 'boolean'],
            'confidence'         => ['type' => 'number'],
            'reason'             => ['type' => 'string'],
        ];
        if ($ppeIt) {
            $props['driver_ppe'] = ['type' => 'object', 'additionalProperties' => false, 'required' => $ppeIt, 'properties' => $ppeProps];
        }
        $schema = ['type' => 'object', 'additionalProperties' => false,
            'required' => array_keys($props), 'properties' => $props];
        $system = 'You verify forklift safety detections from factory CCTV. A camera rule flagged the person near the '
            . 'centre of this image. Answer only from what is visible. person_on_forklift = true only when that person '
            . 'is riding, seated on, standing on, or driving/operating a forklift (counterbalance, reach truck, '
            . 'pallet stacker with operator platform). Someone walking past, standing beside, pushing a hand pallet '
            . 'jack, or carrying goods is false. confidence 0-1. reason: one short sentence.'
            . ($ppeIt ? ' driver_ppe, for the person on the forklift only, each item worn | not_worn | cannot_tell. '
                . 'vest = high-visibility / reflective safety vest: if you can see the colour of their shirt / top and it has '
                . 'no vest over it, that is not_worn. helmet = safety helmet / hard hat: if you can see their head bare or in a '
                . 'cap, hair net or cloth hat, that is not_worn. boots = safety boots / safety shoes: cannot_tell unless the feet '
                . 'are clearly visible. Use cannot_tell only when that body part is hidden or too blurry to judge. Keep your '
                . 'reason consistent with these answers.' : '');
        $res = $claude->json('forklift_verify', $system, [['role' => 'user', 'content' => [
            Claude::imageBlock($img['bytes'], $img['mime']),
            ['type' => 'text', 'text' => 'Is the flagged person on or operating a forklift?'],
        ]]], $schema);
        if (empty($res['ok']) || !is_array($res['data'] ?? null)) {
            error_log('[vai events] forklift verify ' . ($r['eventId'] ?? '') . ': ' . ($res['error'] ?? 'no verdict'));
            $this->verifyErr = 'AI error: ' . mb_substr((string) ($res['error'] ?? 'no verdict'), 0, 120);
            return null;   // transient (busy / timeout): retried next run, stored unverified after VERIFY_WAIT
        }
        $d    = $res['data'];
        $conf = isset($d['confidence']) ? (float) $d['confidence'] : null;
        $min  = (float) ($this->config['vai_events']['forklift_min_conf'] ?? 0.6);
        $miss = $worn = $unseen = [];
        foreach ($ppeIt as $it) {
            $v = (string) ($d['driver_ppe'][$it] ?? 'cannot_tell');
            if ($v === 'worn') {
                $worn[] = $it;
            } elseif ($v === 'not_worn') {
                $miss[] = $it;   // visible and not worn
            } else {
                $unseen[] = $it;
            }
        }
        return ['ok' => !empty($d['person_on_forklift']) && ($conf === null || $conf >= $min),
                'ppe' => ['missing' => $miss, 'worn' => $worn, 'unseen' => $unseen],
                'confidence' => $conf, 'forklift_visible' => !empty($d['forklift_visible']),
                'reason' => mb_substr((string) ($d['reason'] ?? ''), 0, 200), 'model' => (string) ($res['model'] ?? '')];
    }

    /** How each PPE item is described to the AI. */
    private const PPE_ASK = [
        'helmet'  => 'a safety helmet / hard hat (a cloth cap, bonnet or other hat does NOT count)',
        'vest'    => 'a high-visibility / reflective safety vest',
        'goggles' => 'safety goggles or safety glasses',
        'gloves'  => 'gloves on the hands (work / safety / rubber gloves)',
        'boots'   => 'safety boots / safety shoes',
        'hairnet' => 'a hair net / hair cap covering the hair',
        'ear'     => 'ear muffs or ear plugs',
    ];

    /**
     * PPE AI filter: Vision AI says the person is missing $items — ask the AI whether each
     * one is in fact worn. Only a confident "worn" clears the item.
     * @param list<string> $items
     * @return array{worn:list<string>, missing:list<string>, reason:string, model?:string}|null  null = not checked now (retry)
     */
    private function verifyPpe(array $r, array $items): ?array
    {
        $this->verifyErr = '';
        if ($this->ppeLeft <= 0 || !$items) {
            $this->verifyErr = 'budget';
            return null;
        }
        require_once __DIR__ . '/Claude.php';
        require_once __DIR__ . '/ImageTool.php';
        $claude = Claude::fromConfig($this->config);
        if (!$claude->ready()) {
            $this->verifyErr = 'AI not configured';
            return null;
        }
        $key = (string) ($r['bkImageUrl'] ?? '');
        $raw = $key !== '' ? self::image($this->config, $this->storageDir, $key) : null;
        if ($raw === null) {
            $this->verifyErr = 'image unavailable';
            return null;
        }
        $this->ppeLeft--;
        $img = is_array($r['detect'] ?? null) ? ImageTool::cropBox($raw, $r['detect'], 1.5) : null;
        $img ??= ImageTool::forVision($raw, 'image/jpeg', 1024);
        $props = [];
        foreach ($items as $it) {
            $props[$it] = ['type' => 'object', 'additionalProperties' => false, 'required' => ['worn', 'visible', 'confidence'],
                'properties' => ['worn' => ['type' => 'boolean'], 'visible' => ['type' => 'boolean'], 'confidence' => ['type' => 'number']]];
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['items', 'reason'],
            'properties' => ['items' => ['type' => 'object', 'additionalProperties' => false, 'required' => $items, 'properties' => $props],
                             'reason' => ['type' => 'string']]];
        $ask = implode('; ', array_map(static fn ($i) => $i . ' = ' . (self::PPE_ASK[$i] ?? $i), $items));
        $system = 'You verify PPE (personal protective equipment) detections from factory CCTV. A camera model said the '
            . 'person near the centre of this image is NOT wearing some items. For each item say whether that person is '
            . 'wearing it. Answer only from what is visible. visible = false when the body part is hidden or too blurry '
            . 'to tell. worn = true only when you can actually see it worn. confidence 0-1. reason: one short sentence.';
        $res = $claude->json('ppe_verify', $system, [['role' => 'user', 'content' => [
            Claude::imageBlock($img['bytes'], $img['mime']),
            ['type' => 'text', 'text' => 'Items: ' . $ask],
        ]]], $schema);
        if (empty($res['ok']) || !is_array($res['data']['items'] ?? null)) {
            error_log('[vai events] ppe verify ' . ($r['eventId'] ?? '') . ': ' . ($res['error'] ?? 'no verdict'));
            $this->verifyErr = 'AI error: ' . mb_substr((string) ($res['error'] ?? 'no verdict'), 0, 120);
            return null;
        }
        $min  = (float) ($this->config['vai_events']['ppe_min_conf'] ?? 0.6);
        $worn = $miss = [];
        foreach ($items as $it) {
            $v = $res['data']['items'][$it] ?? null;
            $ok = is_array($v) && !empty($v['worn']) && !empty($v['visible']) && (float) ($v['confidence'] ?? 0) >= $min;
            if ($ok) {
                $worn[] = $it;
            } else {
                $miss[] = $it;
            }
        }
        return ['worn' => $worn, 'missing' => $miss, 'reason' => mb_substr((string) ($res['data']['reason'] ?? ''), 0, 200),
                'model' => (string) ($res['model'] ?? '')];
    }

    public function __construct(private PDO $pdo, private array $config, private string $storageDir)
    {
    }

    /** Detection source is Vision AI and the TM One account is configured. */
    public static function enabled(array $config): bool
    {
        $t = $config['vai_tmone'] ?? [];
        return ($config['detection']['source'] ?? 'sense') === 'vai'
            && !empty($t['base']) && !empty($t['account']) && !empty($t['password']);
    }

    /** SenseApi on the TM One connection (the proxy host keeps the pinned CA of 'vai'). */
    public static function api(array $config, string $storageDir): SenseApi
    {
        $t   = $config['vai_tmone'] ?? [];
        $cfg = ['base' => rtrim((string) ($t['base'] ?? ''), '/'), 'account' => (string) ($t['account'] ?? ''), 'password' => (string) ($t['password'] ?? '')];
        $vai = $config['vai'] ?? [];
        if (!empty($vai['ca_file']) && parse_url($cfg['base'], PHP_URL_HOST) === parse_url((string) ($vai['base'] ?? ''), PHP_URL_HOST)) {
            $cfg['ca_file'] = $vai['ca_file'];
        }
        return new SenseApi($cfg, $storageDir, self::TOKEN);
    }

    /** Piggy-backed on the feed poll: pull when due. Never throws. */
    public static function maybePull(PDO $pdo, array $config, string $storageDir): ?array
    {
        if (!self::enabled($config)) {
            return null;
        }
        $st = self::state($storageDir);
        if (time() - (int) ($st['last_run'] ?? 0) < self::EVERY) {
            return null;
        }
        try {
            return (new self($pdo, $config, $storageDir))->pull();
        } catch (Throwable $e) {
            error_log('[vai events] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * One pull run.
     * @return array{ok:bool, stored:int, seen:int, templates:array, error:string}
     */
    /**
     * @param int|null $since backfill: re-read every template from this timestamp (cursor untouched,
     *                        no early stop on known pages); call repeatedly until stored = 0 and nothing pending.
     * @param int      $pageFrom backfill: first eventSearch page to read (20 pages per call).
     */
    public function pull(bool $dry = false, bool $refresh = false, ?int $since = null, int $pageFrom = 1): array
    {
        $out = ['ok' => false, 'stored' => 0, 'seen' => 0, 'skipped' => 0, 'templates' => [], 'error' => ''];
        $pageFrom = max(1, $pageFrom);
        $lock = @fopen($this->storageDir . '/' . self::LOCK, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $out['error'] = 'another pull is running';
            return $out;
        }
        try {
            $st = self::state($this->storageDir);
            $st['last_run'] = time();
            self::saveState($this->storageDir, $st);   // claim the slot before network calls

            if ($refresh) {
                unset($st['meta']);   // re-read scene templates + devices now
            }
            $api = self::api($this->config, $this->storageDir);
            [$templates, $devices] = $this->meta($api, $st);
            if ($api->loginBlocked()) {
                $out['error'] = 'Vision AI login failed (' . (string) ((json_decode((string) @file_get_contents($this->storageDir . '/' . self::TOKEN), true) ?: [])['failed_msg'] ?? '?') . ')';
                $st['last_error'] = $out['error'];
                self::saveState($this->storageDir, $st);
                return $out;
            }
            $store = new EventStore($this->pdo, $this->config);
            // VAI person uid → dashboard employee (profiles carry vaiUid from the staff pull),
            // so a VAI face recognition counts for that employee's attendance.
            $this->vaiPeople = [];
            foreach ($store->personProfiles() as $pid => $prof) {
                if (!empty($prof['vaiUid'])) {
                    $this->vaiPeople[(string) $prof['vaiUid']] = ['id' => (string) $pid, 'name' => (string) ($prof['name'] ?? '')];
                }
            }
            $now   = time();
            $budget = self::MAX_RUN;
            $t0     = microtime(true);   // backfill calls stop after ~80 s so they finish inside the request limit
            // Forklift AI filter: on unless switched off (vai_forklift_ai), and the AI is usable.
            $fkFilter = !empty($this->config['vai_events']['forklift_ai'])
                && ($this->config['ai']['source'] ?? 'claude') !== 'off';
            // Backfill reads a whole day: allow more AI checks per call so the backlog clears in fewer calls.
            $this->verifyLeft = $since !== null ? 3 * self::VERIFY_MAX : self::VERIFY_MAX;
            $this->ppeLeft    = $since !== null ? 3 * self::VERIFY_MAX : self::VERIFY_MAX;
            // PPE AI filter: items whose VAI "missing" verdict the AI double-checks (Settings → AI Engine).
            $ppeItems = ($this->config['ai']['source'] ?? 'claude') !== 'off'
                ? (array) ($this->config['vai_events']['ppe_ai_items'] ?? []) : [];
            $pendTs = null;
            foreach ((array) ($st['fk_rejected'] ?? []) as $id => $at) {   // forget rejections after 3 days
                if ($now - (int) $at > 3 * 86400) {
                    unset($st['fk_rejected'][$id]);
                }
            }
            if ($since !== null) {
                // Backfill: attendance first (face, no AI wait), then PPE, forklift last (slowest AI checks).
                $rank = static fn (array $t): int => preg_match('/face/i', (string) ($t['name'] ?? '')) ? 0
                    : (self::isForkliftTpl($t) ? 2 : 1);
                uasort($templates, static fn ($a, $b) => $rank($a) <=> $rank($b));
            }
            foreach ($templates as $tid => $tpl) {
                $cur   = (int) ($st['cursor'][$tid] ?? 0);
                $from  = $since !== null ? $since : ($cur > 0 ? $cur - self::OVERLAP : $now - self::FIRST_BACK);
                $row   = ['name' => $tpl['name'], 'from' => date('Y-m-d H:i:s', $from), 'found' => 0, 'stored' => 0, 'total' => null];
                $maxTs = $cur;
                for ($page = $pageFrom; $page < $pageFrom + 20 && $budget > 0; $page++) {
                    $row['page'] = $page;
                    $res = $api->eventSearch([
                        'current' => $page, 'size' => self::PAGE, 'sceneTemplateId' => (string) $tid,
                        'startDate' => date('Ymd_H:i:s', $from), 'endDate' => date('Ymd_H:i:s', $now),
                        'cameraIds' => array_keys($devices), 'exportNum' => 0, 'marker' => '',
                    ]);
                    if (empty($res['ok'])) {
                        $row['error'] = (string) ($res['msg'] ?? ($res['error'] ?? 'eventSearch failed'));
                        break;
                    }
                    $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                    $recs = is_array($data['eventRecords'] ?? null) ? $data['eventRecords'] : [];
                    $row['total'] = $data['total'] ?? $row['total'];
                    if (!$recs) {
                        break;
                    }
                    $ids  = array_values(array_filter(array_map(static fn ($r) => is_array($r) ? (string) ($r['eventId'] ?? '') : '', $recs)));
                    $have = $ids ? $store->findByUuids($ids) : [];
                    $new  = 0;
                    foreach ($recs as $r) {
                        if ($since !== null && microtime(true) - $t0 > 80) {
                            $budget = 0;
                            $out['time_up'] = true;
                            break;
                        }
                        if (!is_array($r) || ($r['eventId'] ?? '') === '') {
                            continue;
                        }
                        $out['seen']++;
                        $row['found']++;
                        $ts = strtotime((string) ($r['triggerTime'] ?? '')) ?: 0;
                        $maxTs = max($maxTs, $ts);
                        if (isset($have[(string) $r['eventId']]) || isset($st['fk_rejected'][(string) $r['eventId']])) {
                            $out['skipped']++;   // stored already, or rejected by the forklift filter
                            continue;
                        }
                        $new++;
                        $row['new'] = ($row['new'] ?? 0) + 1;
                        if ($dry) {
                            continue;
                        }
                        // Forklift filter (AI): VAI's forklift rule flags anyone in the zone — keep
                        // only people actually on / operating a forklift.
                        $aiFk = null;
                        // Forklift switched off for this camera (lib/CamDetect.php): stored suppressed, no AI spend.
                        $rCam = (string) (($r['deviceName'] ?? '') ?: ($devices[(string) ($r['deviceId'] ?? '')] ?? '') ?: ($r['deviceId'] ?? ''));
                        if ($fkFilter && self::isForkliftTpl($tpl) && CamDetect::on($this->config, $rCam, 'forklift')) {
                            $aiFk = $this->verifyForklift($api, $r);
                            if ($aiFk === null) {
                                if ($this->verifyErr !== 'budget') {
                                    $out['ai_unavailable'] = $this->verifyErr;
                                }
                                // Checks used up this run (e.g. a backlog after an outage): wait for the
                                // next run however old — never let a backlog skip the filter.
                                if ($this->verifyErr === 'budget' || $now - $ts < self::VERIFY_WAIT) {
                                    $pendTs = $pendTs === null ? $ts : min($pendTs, $ts);   // retry next run
                                    $out['ai_pending'] = ($out['ai_pending'] ?? 0) + 1;
                                    continue;
                                }
                                $aiFk = ['ok' => true, 'unverified' => true, 'reason' => 'AI check unavailable — stored unverified'];
                            } elseif (empty($aiFk['ok'])) {
                                $st['fk_rejected'][(string) $r['eventId']] = $now;
                                $out['ai_rejected'] = ($out['ai_rejected'] ?? 0) + 1;
                                continue;
                            } else {
                                $out['ai_confirmed'] = ($out['ai_confirmed'] ?? 0) + 1;
                                if (!empty($aiFk['ppe']['missing'])) {
                                    $out['fk_no_ppe'] = ($out['fk_no_ppe'] ?? 0) + 1;
                                }
                            }
                        }
                        try {
                            $p = $this->payload($r, $tpl, $devices);
                        } catch (Throwable $e) {
                            error_log('[vai events] payload ' . $r['eventId'] . ': ' . $e->getMessage());
                            continue;
                        }
                        // PPE filter (AI): VAI says an item is missing — the AI checks the image; an
                        // item it clearly sees worn is not a violation (Ppe::itemState via AiPpeWorn).
                        $aiPpe = null;
                        if ($ppeItems) {
                            $ev  = $store->ppePreview($p);
                            $ask = $ev ? array_values(array_intersect($ev['missing'], $ppeItems)) : [];
                            if ($ask) {
                                $aiPpe = $this->verifyPpe($r, $ask);
                                // Face Recognition (attendance) is never held back for a PPE check: store it now,
                                // PPE unverified, so check-ins are not lost behind the AI queue.
                                $isFace = (bool) preg_match('/face/i', (string) ($tpl['name'] ?? ''));
                                if ($aiPpe === null && $isFace) {
                                    $aiPpe = ['worn' => [], 'missing' => $ask, 'unverified' => true, 'reason' => 'Face event — PPE not AI-checked'];
                                } elseif ($aiPpe === null) {
                                    if ($this->verifyErr === 'budget' || $now - $ts < self::VERIFY_WAIT) {
                                        $pendTs = $pendTs === null ? $ts : min($pendTs, $ts);   // retry next run
                                        $out['ppe_pending'] = ($out['ppe_pending'] ?? 0) + 1;
                                        continue;
                                    }
                                    $aiPpe = ['worn' => [], 'missing' => $ask, 'unverified' => true, 'reason' => 'AI check unavailable — stored unverified'];
                                } elseif ($aiPpe['worn']) {
                                    $p['aiPpeWorn'] = $aiPpe['worn'];
                                    $out['ppe_cleared'] = ($out['ppe_cleared'] ?? 0) + 1;
                                } else {
                                    $out['ppe_confirmed'] = ($out['ppe_confirmed'] ?? 0) + 1;
                                }
                            }
                        }
                        try {
                            if ($aiFk !== null) {
                                $p['vai']['aiForklift'] = $aiFk;   // kept in the raw payload (incident modal)
                                if (!empty($aiFk['ok']) && !empty($aiFk['ppe']['missing'])) {
                                    $p['fkOpMissing'] = $aiFk['ppe']['missing'];   // → "Driving forklift without PPE" (EventStore)
                                }
                            }
                            if ($aiPpe !== null) {
                                $p['vai']['aiPpe'] = $aiPpe;
                            }
                            if ($since !== null) {
                                $p['_backfill'] = true;   // late import: no alert e-mail / escalation (EventStore)
                            }
                            $store->store($p, null, 'vai', $p['personId'] !== '' ? 'face' : 'body');
                            $row['stored']++;
                            $out['stored']++;
                            $budget--;
                        } catch (Throwable $e) {
                            error_log('[vai events] store ' . $r['eventId'] . ': ' . $e->getMessage());
                        }
                        if ($budget <= 0) {
                            break;
                        }
                    }
                    // Newest first: a page with nothing new means the rest is known.
                    if (($new === 0 && $since === null) || count($recs) < self::PAGE) {
                        $row['end'] = true;
                        break;
                    }
                }
                if (!$dry && $since === null && $maxTs > 0 && empty($row['error'])) {
                    // Never move past a forklift detection still waiting for its AI check.
                    $st['cursor'][$tid] = $pendTs !== null ? min($maxTs, $now, $pendTs) : min($maxTs, $now);
                }
                $pendTs = null;
                $out['templates'][] = $row;
            }
            $out['ok'] = !array_filter($out['templates'], static fn ($r) => !empty($r['error']));
            $st['last_ok']    = $out['ok'] ? $now : ($st['last_ok'] ?? 0);
            $st['last_error'] = $out['ok'] ? '' : implode('; ', array_map(static fn ($r) => $r['name'] . ': ' . ($r['error'] ?? ''), array_filter($out['templates'], static fn ($r) => !empty($r['error']))));
            $st['last_stats'] = ['stored' => $out['stored'], 'seen' => $out['seen'], 'at' => date('Y-m-d H:i:s', $now),
                                 'ai_confirmed' => $out['ai_confirmed'] ?? 0, 'ai_rejected' => $out['ai_rejected'] ?? 0, 'ai_pending' => $out['ai_pending'] ?? 0, 'ai_unavailable' => $out['ai_unavailable'] ?? '', 'fk_no_ppe' => $out['fk_no_ppe'] ?? 0,
                                 'ppe_confirmed' => $out['ppe_confirmed'] ?? 0, 'ppe_cleared' => $out['ppe_cleared'] ?? 0, 'ppe_pending' => $out['ppe_pending'] ?? 0];
            $st['fk_totals'] = [
                'no_ppe'    => (int) (($st['fk_totals']['no_ppe'] ?? 0) + ($out['fk_no_ppe'] ?? 0)),
                'confirmed' => (int) (($st['fk_totals']['confirmed'] ?? 0) + ($out['ai_confirmed'] ?? 0)),
                'rejected'  => (int) (($st['fk_totals']['rejected'] ?? 0) + ($out['ai_rejected'] ?? 0)),
                'since'     => $st['fk_totals']['since'] ?? date('Y-m-d H:i:s', $now),
            ];
            $st['ppe_totals'] = [
                'confirmed' => (int) (($st['ppe_totals']['confirmed'] ?? 0) + ($out['ppe_confirmed'] ?? 0)),
                'cleared'   => (int) (($st['ppe_totals']['cleared'] ?? 0) + ($out['ppe_cleared'] ?? 0)),
                'since'     => $st['ppe_totals']['since'] ?? date('Y-m-d H:i:s', $now),
            ];
            if (!$dry) {
                self::saveState($this->storageDir, $st);
            }
            // Spare AI checks this run: re-check forklift detections stored unverified earlier.
            if (!$dry && $fkFilter && $this->verifyLeft > 0 && empty($out['ai_pending']) && empty($out['ai_unavailable'])) {
                try {
                    $out['reverify'] = $this->reverifyForklift($this->verifyLeft);
                } catch (Throwable $e) {
                    error_log('[vai events] reverify: ' . $e->getMessage());
                }
            }
            // Name the person on PPE / forklift detections from a face match on the same camera.
            if (!$dry) {
                try {
                    $out['linked'] = $this->linkPeople()['linked'];
                } catch (Throwable $e) {
                    error_log('[vai events] link people: ' . $e->getMessage());
                }
            }
            self::sweepImages($this->storageDir);
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Re-check forklift detections that were stored without the AI filter ("stored unverified",
     * e.g. a backlog after a camera outage): rejected ones are removed like the filter would
     * have dropped them, confirmed ones get the verdict. At most $max checks per call.
     * @return array{checked:int, confirmed:int, removed:int, failed:int, left:int, error?:string}
     */
    public function reverifyForklift(int $max = 20, bool $dry = false): array
    {
        $out = ['checked' => 0, 'confirmed' => 0, 'removed' => 0, 'failed' => 0, 'left' => 0];
        $q = $this->pdo->prepare("SELECT id, uuid, raw_json, detect_json FROM events
                                   WHERE msg_source = 'vai' AND policy_desc LIKE :fk AND raw_json LIKE :uv ORDER BY id DESC");
        $q->execute(['fk' => '%orklift%', 'uv' => '%"unverified":true%']);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $out['left'] = count($rows);
        if ($dry || !$rows) {
            return $out;
        }
        $st = self::state($this->storageDir);
        $this->verifyLeft = max(1, min(60, $max));
        $api = self::api($this->config, $this->storageDir);
        $upd = $this->pdo->prepare('UPDATE events SET raw_json = :j WHERE id = :id');
        foreach ($rows as $row) {
            if ($this->verifyLeft <= 0) {
                break;
            }
            $raw = json_decode((string) $row['raw_json'], true) ?: [];
            parse_str((string) parse_url((string) ($raw['bkImageUrl'] ?? ''), PHP_URL_QUERY), $qs);
            $r = ['eventId' => (string) $row['uuid'], 'bkImageUrl' => (string) ($qs['k'] ?? ''),
                  'detect' => is_array($raw['detect'] ?? null) ? $raw['detect'] : (json_decode((string) ($row['detect_json'] ?? ''), true) ?: null)];
            $v = $this->verifyForklift($api, $r);
            if ($v === null) {
                if ($this->verifyErr !== 'image unavailable') {
                    $out['error'] = $this->verifyErr;
                    break;   // AI down / budget: stop, try again later
                }
                $out['failed']++;
                continue;
            }
            $out['checked']++;
            if (!empty($v['ok'])) {
                $raw['vai']['aiForklift'] = $v;
                $upd->execute(['j' => json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $row['id']]);
                if (!empty($v['ppe']['missing'])) {
                    require_once __DIR__ . '/Ppe.php';
                    $dq = $this->pdo->prepare('SELECT decoded_json FROM events WHERE id = :id');
                    $dq->execute(['id' => $row['id']]);
                    $dec = json_decode((string) $dq->fetchColumn(), true) ?: [];
                    $dec['FkOpMissing'] = Ppe::missingText($v['ppe']['missing']);
                    $dec['FkVerdict']   = 'violation';
                    $this->pdo->prepare('UPDATE events SET decoded_json = :j WHERE id = :id')
                        ->execute(['j' => json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $row['id']]);
                    $out['no_ppe'] = ($out['no_ppe'] ?? 0) + 1;
                }
                $out['confirmed']++;
            } else {
                $id = (int) $row['id'];
                foreach (['event_attributes', 'forklift_events', 'ppe_checks', 'behaviour_events', 'restricted_events'] as $t) {
                    try {
                        $this->pdo->prepare("DELETE FROM {$t} WHERE event_id = :id")->execute(['id' => $id]);
                    } catch (Throwable $e) {
                    }
                }
                $this->pdo->prepare('DELETE FROM incident_log WHERE uuid = :u')->execute(['u' => (string) $row['uuid']]);
                $this->pdo->prepare('DELETE FROM events WHERE id = :id')->execute(['id' => $id]);
                $st['fk_rejected'][(string) $row['uuid']] = time();
                $out['removed']++;
            }
        }
        $st['fk_totals']['confirmed'] = (int) ($st['fk_totals']['confirmed'] ?? 0) + $out['confirmed'];
        $st['fk_totals']['rejected']  = (int) ($st['fk_totals']['rejected'] ?? 0) + $out['removed'];
        self::saveState($this->storageDir, $st);
        $out['left'] -= $out['checked'] + $out['failed'];
        return $out;
    }

    /**
     * Identify the person on detections that carry no identity (PPE, forklift, …): the
     * employee recognised by Face Recognition on the SAME camera within ±window seconds
     * (nearest match). Ambiguous moments (two different people within 5 s of the nearest)
     * stay unidentified. Sets person_id / person_name, tags decoded PersonLinkedBy, and
     * updates the PPE check row. Only touches VAI events from the last $sinceSec.
     * @return array{linked:int, candidates:int}
     */
    public function linkPeople(int $sinceSec = 7200, ?int $window = null): array
    {
        $window = max(5, min(300, $window ?? (int) ($this->config['vai_events']['person_window'] ?? 30)));
        $since  = date('Y-m-d H:i:s', time() - max(600, $sinceSec));
        $out    = ['linked' => 0, 'candidates' => 0];
        $q = $this->pdo->prepare("SELECT id, stream, trigger_time, decoded_json FROM events
                                   WHERE msg_source = 'vai' AND received_at >= :s
                                     AND (person_id IS NULL OR person_id = '') AND (feed_kind IS NULL OR feed_kind <> 'face')
                                   ORDER BY id DESC LIMIT 2000");
        $q->execute(['s' => $since]);
        $todo = $q->fetchAll();
        if (!$todo) {
            return $out;
        }
        $out['candidates'] = count($todo);
        $profiles = (new EventStore($this->pdo, $this->config))->personProfiles();
        $f = $this->pdo->prepare("SELECT stream, trigger_time, person_id, person_name FROM events
                                   WHERE msg_source = 'vai' AND feed_kind = 'face' AND received_at >= :s
                                     AND person_id IS NOT NULL AND person_id <> ''");
        $f->execute(['s' => date('Y-m-d H:i:s', strtotime($since) - 3600)]);
        $faces = [];   // stream → list of [ts, pid, name]
        foreach ($f->fetchAll() as $r) {
            $pid = (string) $r['person_id'];
            if (!isset($profiles[$pid])) {
                continue;   // only enrolled employees (not strangers)
            }
            $faces[(string) $r['stream']][] = [strtotime((string) $r['trigger_time']) ?: 0, $pid,
                (string) (($r['person_name'] ?? '') ?: ($profiles[$pid]['name'] ?? ''))];
        }
        $upd  = $this->pdo->prepare('UPDATE events SET person_id = :p, person_name = :n, decoded_json = :j WHERE id = :id AND (person_id IS NULL OR person_id = \'\')');
        $updC = $this->pdo->prepare('UPDATE ppe_checks SET person_id = :p WHERE event_id = :id AND (person_id IS NULL OR person_id = \'\')');
        foreach ($todo as $e) {
            $list = $faces[(string) $e['stream']] ?? [];
            $ts   = strtotime((string) $e['trigger_time']) ?: 0;
            if (!$list || !$ts) {
                continue;
            }
            $best = null;
            foreach ($list as $c) {
                $d = abs($c[0] - $ts);
                if ($d <= $window && ($best === null || $d < $best[0])) {
                    $best = [$d, $c[1], $c[2]];
                }
            }
            if ($best === null) {
                continue;
            }
            foreach ($list as $c) {   // another person almost as close → ambiguous
                if ($c[1] !== $best[1] && abs($c[0] - $ts) <= $best[0] + 5) {
                    continue 2;
                }
            }
            $dec = json_decode((string) ($e['decoded_json'] ?? ''), true) ?: [];
            $dec['PersonLinkedBy'] = 'Face match on the same camera, ' . $best[0] . ' s apart';
            $upd->execute(['p' => $best[1], 'n' => $best[2], 'j' => json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $e['id']]);
            if ($upd->rowCount() > 0) {
                try {
                    $updC->execute(['p' => $best[1], 'id' => $e['id']]);
                } catch (Throwable $x) {
                    // ppe_checks may not exist yet — never break the pull
                }
                $out['linked']++;
            }
        }
        return $out;
    }

    /**
     * Add VAI body attributes to VAI events stored before attributes were kept (decoded_json
     * empty): re-read eventSearch over the last $hours, write decoded_json + event_attributes
     * like an ingest, then let the PPE check re-run (ppe_cursor reset). Read-only on VAI.
     * @return array{updated:int, seen:int, error:string}
     */
    public function backfillAttributes(int $hours = 24): array
    {
        require_once __DIR__ . '/Attributes.php';
        $out = ['updated' => 0, 'seen' => 0, 'error' => ''];
        $st  = self::state($this->storageDir);
        $api = self::api($this->config, $this->storageDir);
        [$templates, $devices] = $this->meta($api, $st);
        if ($api->loginBlocked()) {
            $out['error'] = 'Vision AI login failed';
            return $out;
        }
        $now  = time();
        $from = $now - max(1, min(168, $hours)) * 3600;
        $find = $this->pdo->prepare("SELECT id, decoded_json FROM events WHERE uuid = :u AND msg_source = 'vai' LIMIT 1");
        $upd  = $this->pdo->prepare('UPDATE events SET decoded_json = :j WHERE id = :id');
        $ins  = $this->pdo->prepare('INSERT INTO event_attributes (event_id, attr_key, feature_name, category, value, value_name, conf)
                                     VALUES (:event_id, :attr_key, :feature_name, :category, :value, :value_name, :conf)');
        foreach ($templates as $tid => $tpl) {
            for ($page = 1; $page <= 40; $page++) {
                $res = $api->eventSearch(['current' => $page, 'size' => self::PAGE, 'sceneTemplateId' => (string) $tid,
                    'startDate' => date('Ymd_H:i:s', $from), 'endDate' => date('Ymd_H:i:s', $now),
                    'cameraIds' => array_keys($devices), 'exportNum' => 0, 'marker' => '']);
                $recs = (array) (($res['data'] ?? [])['eventRecords'] ?? []);
                if (empty($res['ok']) || !$recs) {
                    break;
                }
                foreach ($recs as $r) {
                    if (!is_array($r) || empty($r['attributes']) || ($r['eventId'] ?? '') === '') {
                        continue;
                    }
                    $out['seen']++;
                    $find->execute(['u' => (string) $r['eventId']]);
                    $ev = $find->fetch();
                    if (!$ev || (json_decode((string) ($ev['decoded_json'] ?? ''), true) ?: [])) {
                        continue;   // not stored, or already has attributes
                    }
                    $dec = Attributes::decodeAll(array_map(static fn ($a) => ['key' => (string) ($a['key'] ?? ''), 'value' => (string) ($a['value'] ?? ''),
                        'conf' => (string) ($a['conf'] ?? '')], array_filter((array) $r['attributes'], 'is_array')));
                    if (!$dec['map']) {
                        continue;
                    }
                    $upd->execute(['j' => json_encode($dec['map'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $ev['id']]);
                    foreach ($dec['list'] as $a) {
                        $ins->execute(['event_id' => $ev['id'], 'attr_key' => $a['key'], 'feature_name' => $a['feature'], 'category' => $a['category'],
                                       'value' => $a['value'], 'value_name' => $a['value_name'], 'conf' => $a['conf']]);
                    }
                    $out['updated']++;
                }
                if (count($recs) < self::PAGE) {
                    break;
                }
            }
        }
        if ($out['updated'] > 0) {
            @unlink($this->storageDir . '/ppe_cursor.json');   // PPE checks re-run over the recent window
        }
        return $out;
    }

    /** SenseStudio-shaped payload for EventStore::store(). */
    private function payload(array $r, array $tpl, array $devices): array
    {
        $did  = (string) ($r['deviceId'] ?? '');
        $cam  = (string) (($r['deviceName'] ?? '') ?: ($devices[$did] ?? '') ?: $did);
        $conf = null;
        $mo = json_decode((string) ($r['modelOriginalOutput'] ?? ''), true);
        if (is_array($mo) && isset($mo['confidence'])) {
            $conf = round((float) $mo['confidence'], 4);
        }
        $bk  = (string) ($r['bkImageUrl'] ?? '');
        $trg = (string) (($r['triggerImageUrl'] ?? '') ?: ($r['targetImageUrl'] ?? ''));
        // A recognised VAI person becomes the linked employee (attendance); an unknown
        // VAI uid stays as-is (stranger / not yet imported).
        $vaiPid  = (string) ($r['personId'] ?? '');
        $emp     = $vaiPid !== '' ? ($this->vaiPeople[$vaiPid] ?? null) : null;
        $r['personId'] = $emp['id'] ?? $vaiPid;
        if ($emp && ($r['personEnName'] ?? '') === '' && ($r['personCnName'] ?? '') === '') {
            $r['personEnName'] = $emp['name'];
        }
        if ($r['personId'] !== '' && is_numeric($r['similarity'] ?? null) && (float) $r['similarity'] > 0) {
            $conf = null;   // face events: similarity is the recognition score, not the detector confidence
        }
        return [
            'uuid'             => (string) $r['eventId'],
            'triggerEventId'   => (string) $r['eventId'],
            'msgSource'        => 'vai',
            'eventType'        => ($r['personId'] ?? '') !== '' ? 'faceMonitorTriggerEvent' : 'imageMonitorTriggerEvent',
            'policyId'         => (string) ($r['policyId'] ?? ''),
            'policyName'       => (string) (($r['sceneTemplateName'] ?? '') ?: $tpl['name']),
            'policyType'       => 'sceneTemplate',
            // The algorithm id names the use case (e.g. spiralEssosKianJooForkliftAlgo) — lets the
            // module classifier see "forklift" even though the template is called "KianJooForklist".
            'policyDesc'       => trim($tpl['algo'] . ' ' . (string) ($r['description'] ?? '')),
            'triggerImageType' => 'vai',
            'deviceId'         => $did,
            'deviceSerial'     => $cam,
            'deviceName'       => $cam,
            'alertLevel'       => (string) ($r['alertLevel'] ?? ''),
            'personId'         => (string) ($r['personId'] ?? ''),
            'personName'       => (string) (($r['personEnName'] ?? '') ?: ($r['personCnName'] ?? '')),
            'similarity'       => $conf !== null ? (string) $conf : (string) ($r['similarity'] ?? ''),
            'triggerTime'      => (string) ($r['triggerTime'] ?? date('Y-m-d H:i:s')),
            'bkImageUrl'       => $bk !== '' ? self::imageUrl($this->config, $bk) : '',
            'triggerImgUrl'    => $trg !== '' ? self::imageUrl($this->config, $trg) : ($bk !== '' ? self::imageUrl($this->config, $bk) : ''),
            'detect'           => is_array($r['detect'] ?? null) ? $r['detect'] : null,
            // Body attributes in SenseStudio's own {key, value, conf} form (e.g. key 62 = reflective
            // vest): decoded by Attributes, so PPE checks / the PPE page work on VAI detections.
            'attributes'       => array_values(array_filter(array_map(static fn ($a) => is_array($a) && isset($a['key'])
                ? ['key' => (string) $a['key'], 'value' => (string) ($a['value'] ?? ''), 'conf' => (string) ($a['conf'] ?? '')] : null,
                (array) ($r['attributes'] ?? [])))),
            'vai'              => ['sceneTemplateId' => (string) ($r['sceneTemplateId'] ?? ''), 'confidence' => $conf, 'vaiPersonId' => $vaiPid,
                                   'pushResult' => (string) ($r['pushResult'] ?? '')],
        ];
    }

    /**
     * Kian Joo scene templates (cached): Settings vai_scene_templates (ids, comma-separated)
     * or every template whose name contains "kianjoo"; plus the VAI device list (did → name).
     * @return array{0: array<string, array{name:string, algo:string}>, 1: array<string,string>}
     */
    private function meta(SenseApi $api, array &$st): array
    {
        $m = $st['meta'] ?? [];
        if (!empty($m['at']) && time() - (int) $m['at'] < self::META_TTL && !empty($m['templates'])) {
            return [$m['templates'], $m['devices'] ?? []];
        }
        $want = array_filter(array_map('trim', explode(',', (string) ($this->config['vai_events']['templates'] ?? ''))));
        $tpls = [];
        $r = $api->sceneTemplates();
        foreach ((array) ($r['data']['list'] ?? $r['data']['records'] ?? (is_array($r['data'] ?? null) && array_is_list($r['data']) ? $r['data'] : [])) as $t) {
            if (!is_array($t) || empty($t['sceneTemplateId'])) {
                continue;
            }
            $id = (string) $t['sceneTemplateId'];
            $nm = (string) (($t['sceneTemplateNameEn'] ?? '') ?: ($t['sceneTemplateName'] ?? $id));
            // Default: Kian Joo's own templates plus the stock ones deployed on its cameras
            // (Face Recognition → attendance, PPE Compliance, Smoke/Fire Detection, and the
            // Fight / Loitering / Fall Detection behaviour use cases once tasks run on its cameras).
            if ($want ? in_array($id, $want, true)
                : (stripos($nm, 'kianjoo') !== false || stripos($nm, 'kian joo') !== false
                   || in_array(strtolower(trim($nm)), ['face recognition', 'ppe compliance', 'smoke/fire detection',
                                                           'fight detection', 'loitering detection', 'fall detection'], true))) {
                $tpls[$id] = ['name' => $nm, 'algo' => (string) ($t['algoId'] ?? '')];
            }
        }
        $devs = [];
        $d = $api->listDevices(1, 100);
        foreach ((array) ($d['data']['list'] ?? $d['data']['records'] ?? (is_array($d['data'] ?? null) && array_is_list($d['data']) ? $d['data'] : [])) as $x) {
            if (is_array($x) && !empty($x['did'])) {
                $devs[(string) $x['did']] = (string) (($x['deviceName'] ?? '') ?: ($x['name'] ?? '') ?: ($x['deviceSerial'] ?? ''));
            }
        }
        if ($tpls) {
            $st['meta'] = ['at' => time(), 'templates' => $tpls, 'devices' => $devs];
        }
        return [$tpls, $devs];
    }

    // ── images ───────────────────────────────────────────────

    public static function sign(array $config, string $key): string
    {
        return substr(hash_hmac('sha256', 'vai-img:' . $key, (string) ($config['auth']['ingest_token'] ?? 'kj')), 0, 32);
    }

    /** Site-relative signed URL for a VAI image key. */
    public static function imageUrl(array $config, string $key): string
    {
        return '/api/vai/image?k=' . rawurlencode($key) . '&s=' . self::sign($config, $key);
    }

    /** Cache file of a key (may not exist). */
    public static function cacheFile(string $storageDir, string $key): string
    {
        return rtrim($storageDir, '/') . '/' . self::IMG_DIR . '/' . sha1($key) . '.jpg';
    }

    /** JPEG bytes for a key (cache, else a ticket's kept copy, else download from VAI). Null when unavailable. */
    public static function image(array $config, string $storageDir, string $key): ?string
    {
        $f   = self::cacheFile($storageDir, $key);
        $dir = dirname($f);
        if (is_file($f) && filesize($f) > 0) {
            return (string) file_get_contents($f);
        }
        // Incident-ticket evidence (lib/TicketEvidence.php) outlives the cache and VAI's own retention.
        require_once __DIR__ . '/TicketEvidence.php';
        $kept = TicketEvidence::bytesByKey($config, $key);
        if ($kept !== null) {
            return $kept;
        }
        if (!self::enabled($config) && empty($config['vai_tmone']['password'])) {
            return null;
        }
        $bytes = self::api($config, $storageDir)->downloadImage($key);
        if ($bytes === null || $bytes === '') {
            return null;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($f . '.tmp', $bytes);
        @rename($f . '.tmp', $f);
        return $bytes;
    }

    /** Drop cached images older than IMG_KEEP (cheap; at most every hour). */
    private static function sweepImages(string $storageDir): void
    {
        $dir = rtrim($storageDir, '/') . '/' . self::IMG_DIR;
        $mark = $dir . '/.swept';
        if (!is_dir($dir) || (is_file($mark) && time() - (int) filemtime($mark) < 3600)) {
            return;
        }
        @touch($mark);
        foreach ((array) glob($dir . '/*.jpg') as $f) {
            if (is_string($f) && time() - (int) @filemtime($f) > self::IMG_KEEP) {
                @unlink($f);
            }
        }
    }

    // ── state ────────────────────────────────────────────────

    public static function state(string $storageDir): array
    {
        $f = rtrim($storageDir, '/') . '/' . self::STATE;
        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    private static function saveState(string $storageDir, array $st): void
    {
        @file_put_contents(rtrim($storageDir, '/') . '/' . self::STATE, json_encode($st, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
