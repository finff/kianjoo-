<?php
/**
 * Normalizes a raw SenseTime HTTP-Push payload, persists it (SQLite + JSONL),
 * decodes attributes, optionally mirrors to a Firebase RTDB feed, and provides
 * read queries for downstream use cases.
 */

declare(strict_types=1);

require_once __DIR__ . '/Attributes.php';
require_once __DIR__ . '/Text.php';

final class EventStore
{
    /** Incident status enum is open | ack | resolved; ITSM-style names accepted on write. */
    private const STATUS_ALIAS = ['new' => 'open', 'acknowledged' => 'ack', 'in_progress' => 'ack', 'closed' => 'resolved'];

    private PDO $pdo;
    private array $cfg;
    private string $imageBase;
    /** True while the detection simulator stores events: no raw-log append, forwarding or e-mail alerts. */
    public bool $silent = false;

    public function __construct(PDO $pdo, array $cfg)
    {
        $this->pdo = $pdo;
        $this->cfg = $cfg;
        $this->imageBase = rtrim((string) ($cfg['images']['base'] ?? ''), '/');
    }

    /**
     * Turn a relative /images/... path into a viewable absolute URL by
     * prepending SENSE_IMAGE_BASE. Absolute URLs and empty values pass through.
     */
    public function fullUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return $path;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        // Photos uploaded to the dashboard itself (employee profile pictures)
        // are served by this site, never by SenseStudio.
        if (preg_match('#^/?uploads/#i', $path)) {
            return '/' . ltrim($path, '/');
        }
        // Site routes (Vision AI images: /api/vai/image?k=…&s=…, lib/VaiEvents.php).
        if (str_starts_with($path, '/api/')) {
            return $path;
        }
        if ($this->imageBase === '') {
            return $path;
        }
        return $this->imageBase . '/' . ltrim($path, '/');
    }

    /**
     * Store one event. Returns the normalized record (including new DB id and
     * decoded attributes).
     *
     * @param array<string,mixed> $payload  Decoded JSON body.
     * @param string|null $stream            Camera/stream label (from URL path).
     */
    public function store(array $payload, ?string $stream, ?string $remoteIp, ?string $feedKind = null): array
    {
        $now = date('Y-m-d H:i:s');
        // Detection time (camera / Vision AI trigger time): zone hours, PPE schedules and
        // incident episodes are judged at the moment it was seen, not when it reached us.
        $detAt = self::detectedAt($this->str($payload, 'triggerTime'), $now, $this->str($payload, 'msgSource'));
        $detTs = strtotime($detAt) ?: time();

        // Derive the stream if the caller did not supply one via the URL. The
        // derived label is normalized the same way the device registry does
        // (serial lower-cased, non-alphanumerics stripped) so a push without a
        // stream segment still lines up with the camera it came from.
        $stream = $stream !== null && $stream !== ''
            ? $stream
            : self::streamLabel($this->str($payload, 'deviceSerial') ?: $this->str($payload, 'deviceName') ?: 'default');

        $attributesRaw = isset($payload['attributes']) && is_array($payload['attributes']) ? $payload['attributes'] : [];
        $this->loadLiveDictionary();
        $decoded       = Attributes::decodeAll($attributesRaw);
        // Workstream D: operator-tuned thresholds (Settings → Models) — a face
        // match below the similarity cut-off becomes unknown, a PPE attribute
        // below the confidence cut-off counts as not reported.
        require_once __DIR__ . '/AiMetrics.php';
        [$payload, $decoded] = AiMetrics::applyThresholds($payload, $decoded, $this->cfg);
        // PPE AI filter verdict (lib/VaiEvents.php): items the AI saw worn — Ppe::itemState counts them as worn.
        if (!empty($payload['aiPpeWorn']) && is_array($payload['aiPpeWorn'])) {
            $decoded['map']['AiPpeWorn'] = implode(',', array_map('strval', $payload['aiPpeWorn']));
        }

        // A custom detection (lib/CustomDetect.php) already carries Claude's verdict
        // for the operator's case: skip the module re-classifiers below (PPE rule,
        // forklift zone, restricted zone, behaviour) — they would re-judge it from
        // the case name (e.g. auto-resolve a "forklift …" case as a logged forklift).
        $custom = $this->str($payload, 'msgSource') === 'customDetect';
        // Per-camera detection switches (lib/CamDetect.php); custom detections carry their own camera list.
        require_once __DIR__ . '/CamDetect.php';
        $camRule = $custom ? array_fill_keys(array_keys(CamDetect::MODULES), true) : CamDetect::rule($this->cfg, (string) $stream);

        // PPE area rule: a person at a location that requires PPE they are not
        // wearing is tagged PpeMissing → classified, titled and alerted as PPE.
        $ppeEval = null;
        $ppeLoc  = '';
        $ppeReq = null;
        // Workstream B: custom SenseStudio PPE algorithms (hair net, ear
        // protection, safety boots) are matched by policy name — see Ppe::check().
        require_once __DIR__ . '/Ppe.php';
        $ppeText = Ppe::policyText(['trigger_image_type' => $this->str($payload, 'triggerImageType') ?? '',
            'event_type' => $this->str($payload, 'eventType') ?? '', 'policy_name' => $this->str($payload, 'policyName') ?? '',
            'policy_desc' => $this->str($payload, 'policyDesc') ?? '']);
        if (!$custom && (((!empty($this->cfg['ppe']['rules']) || !empty($this->cfg['ppe']['cams']) || !empty($this->cfg['cleaning']['schedules'])) && $decoded['map'])
            || Ppe::customItems($ppeText))) {
            $ppeLoc  = Ppe::pointOf($this->cfg, (string) ($stream ?: ''));
            $ppeChk  = Ppe::check($decoded['map'], $ppeLoc, $detTs, $this->cfg, $ppeText, (string) ($stream ?: ''));
            $ppeReq  = $ppeChk['req'];
            $ppeEval = $ppeChk['eval'];
            if ($ppeEval && $ppeEval['missing']) {
                $decoded['map']['PpeMissing'] = Ppe::missingText($ppeEval['missing']);
                if ($ppeReq['schedule']) {
                    $decoded['map']['PpeCleaning'] = $ppeReq['schedule']['name'];   // violation during a cleaning session
                }
            }
        }

        // Forklift zone: a vehicle / forklift detection at a configured
        // forklift-zone camera (or from a policy named "forklift") gets a zone
        // verdict (violation / logged).
        $fkZone = $fkJudge = null;
        $fkProbe = [
            'trigger_image_type' => $this->str($payload, 'triggerImageType') ?? '',
            'event_type'  => $this->str($payload, 'eventType') ?? '',
            'policy_name' => $this->str($payload, 'policyName') ?? '',
            'policy_desc' => $this->str($payload, 'policyDesc') ?? '',
            'decoded'     => $decoded['map'],
        ];
        if (!$custom && $camRule['forklift'] && (!empty($this->cfg['forklift']['zones']) || preg_match('/fork.?lift/i', implode(' ', array_slice($fkProbe, 0, 4))))) {
            require_once __DIR__ . '/Forklift.php';
            [$fkRec, $fkZone] = (new Forklift($this->pdo, $this->cfg, $this))
                ->applies($fkProbe, $stream, $this->str($payload, 'deviceName'));
            if ($fkRec) {
                $fkJudge = Forklift::judge($fkZone, $detTs);
                $decoded['map'] = Forklift::tag($decoded['map'], $fkZone, $fkJudge, (string) $stream);
            }
            // Vision AI forklift filter saw the driver without PPE (lib/VaiEvents.php):
            // "Driving forklift without PPE" — a forklift violation (High).
            if ($fkJudge !== null && !empty($payload['fkOpMissing']) && is_array($payload['fkOpMissing'])) {
                require_once __DIR__ . '/Ppe.php';
                $miss = Ppe::missingText(array_map('strval', $payload['fkOpMissing']));
                $fkJudge = ['verdict' => 'violation', 'rule' => $fkJudge['rule'] ?? '', 'kind' => 'operator',
                            'reason' => 'Driving forklift without PPE — no ' . $miss];
                $decoded['map']['FkVerdict']   = 'violation';
                $decoded['map']['FkOpMissing'] = $miss;
            }
            // Workstream B: forklift operator PPE (people within ±N s of a forklift)
            // and pedestrians in forklift-only zones.
            if (!empty($this->cfg['forklift']['zones'])) {
                try {
                    $fkx = (new Forklift($this->pdo, $this->cfg, $this))->assessIngest(
                        $fkProbe + ['person_id' => $this->str($payload, 'personId') ?: $this->str($payload, 'triggerPersonId')],
                        $stream, $this->str($payload, 'deviceName'), $fkJudge !== null ? $fkZone : null, $fkJudge,
                        $decoded['map'], $detTs);
                    if ($fkx !== null) {
                        [$fkZone, $fkJudge, $decoded['map']] = $fkx;
                    }
                } catch (Throwable $e) {
                    error_log('[forklift-safety] ' . $e->getMessage());
                }
            }
        }

        // Restricted zone: an intrusion detection at a configured zone camera
        // gets an authorization verdict (authorized / violation / review).
        // A forklift detection is a vehicle, not a person entry — skip it.
        $raZone = $raJudge = null;
        if (!$custom && !empty($this->cfg['restricted']['zones']) && $fkJudge === null) {
            require_once __DIR__ . '/Restricted.php';
            $ra     = new Restricted($this->pdo, $this->cfg, $this);
            $raZone = $ra->zoneOf($stream, $this->str($payload, 'deviceName'));
            $isIntr = $raZone !== null && DashboardMapper::isIntrusionPolicy([
                'trigger_image_type' => $this->str($payload, 'triggerImageType') ?? '',
                'event_type'  => $this->str($payload, 'eventType') ?? '',
                'policy_name' => $this->str($payload, 'policyName') ?? '',
                'policy_desc' => $this->str($payload, 'policyDesc') ?? '',
            ]);
            if ($isIntr) {
                $raJudge = Restricted::judge($raZone,
                    $this->str($payload, 'personId') ?: $this->str($payload, 'triggerPersonId'),
                    $detTs, $this->personProfiles(), $ra->aliases());
                $decoded['map']['RaVerdict'] = $raJudge['verdict'];
                $decoded['map']['RaZone']    = (string) $raZone['name'];
                $decoded['map']['RaWho']     = $raJudge['name'] !== '' ? $raJudge['name'] : 'unidentified person';
            }
        }

        // Workstream C — behaviour algorithm (fight / fall / cleaning /
        // loitering policy) → tagged BehKind so it alerts as module "beh".
        $behKind = null;
        if ($fkJudge === null && !$custom) {
            require_once __DIR__ . '/Behaviour.php';
            $behKind = Behaviour::classify($fkProbe);
            if ($behKind !== null && ($raJudge === null || $behKind[0] === 'abnormal')) {
                $decoded['map'] = Behaviour::tag($decoded['map'], $behKind[0], $behKind[1]);
            } else {
                $behKind = null;
            }
        }

        // Detection type switched off for this camera: stored (audit, attendance, movement)
        // but tagged CamOff, resolved, and kept out of alerts / episodes / lists (lib/CamDetect.php).
        $camOff = null;
        if (!$custom && in_array(false, $camRule, true)) {
            $offMod = CamDetect::moduleOf(['decoded' => $decoded['map'], 'attributes' => $attributesRaw] + $fkProbe);
            if (!($camRule[$offMod] ?? true)) {
                $camOff = $offMod;
                $decoded['map']['CamOff'] = $offMod;
            }
        }
        // A PPE-policy detection reporting only items not required at this camera (e.g. no vest
        // where the vest is switched off) is not a violation: suppressed like a switched-off type.
        if ($camOff === null && !$custom && empty($decoded['map']['PpeMissing'])
            && CamDetect::moduleOf(['decoded' => $decoded['map'], 'attributes' => $attributesRaw] + $fkProbe) === 'ppe'
            && ($ppeOff = CamDetect::ppeOnlyUnrequired($this->cfg, (string) ($stream ?: ''), $decoded['map'], $ppeText, $detTs)) !== null) {
            $camOff = 'ppe';
            $decoded['map']['CamOff'] = 'ppe';
            $decoded['map']['CamOffBy'] = 'PPE item(s) ' . $ppeOff . ' not required at this camera';
        }

        $row = [
            'uuid'               => $this->str($payload, 'uuid'),
            'trigger_event_id'   => $this->str($payload, 'triggerEventId'),
            'stream'             => $stream,
            'msg_source'         => $this->str($payload, 'msgSource'),
            'event_type'         => $this->str($payload, 'eventType'),
            'policy_id'          => $this->str($payload, 'policyId'),
            'policy_name'        => $this->str($payload, 'policyName'),
            'policy_type'        => $this->str($payload, 'policyType'),
            'policy_desc'        => $this->str($payload, 'policyDesc'),
            'trigger_image_type' => $this->str($payload, 'triggerImageType'),
            'device_id'          => $this->str($payload, 'deviceId'),
            'device_serial'      => $this->str($payload, 'deviceSerial'),
            'device_name'        => $this->str($payload, 'deviceName'),
            'device_tag'         => $this->str($payload, 'deviceTag'),
            'alert_level'        => $this->str($payload, 'alertLevel'),
            'person_name'        => $this->str($payload, 'personName'),
            'person_id'          => $this->str($payload, 'personId') ?: $this->str($payload, 'triggerPersonId'),
            'similarity'         => $this->str($payload, 'similarity'),
            'trigger_time'       => $this->str($payload, 'triggerTime'),
            'trigger_img_url'    => $this->str($payload, 'triggerImgUrl'),
            'bk_image_url'       => $this->str($payload, 'bkImageUrl'),
            'match_image_url'    => $this->str($payload, 'matchImageUrl'),
            'detect_json'        => isset($payload['detect']) ? json_encode($payload['detect'], JSON_UNESCAPED_SLASHES) : null,
            'attributes_json'    => $attributesRaw ? json_encode($attributesRaw, JSON_UNESCAPED_SLASHES) : null,
            'decoded_json'       => json_encode($decoded['map'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'raw_json'           => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'remote_ip'          => $remoteIp,
            'received_at'        => $now,
            'trigger_at'         => $detAt,
            'feed_kind'          => self::feedKind($payload, $feedKind),
        ];
        if (!Database::$triggerAtReady) {
            unset($row['trigger_at']);   // migration not applied yet: never break the ingest
        }

        // Durable append-only backup first — survives even if the DB write fails.
        if (!$this->silent) {
            $this->appendRawLog($row['raw_json']);
        }

        // Incident episode (lib/IncidentGroups.php): a repeat of the same violation
        // (type + camera + person) within the merge gap joins the open episode —
        // one incident row, one alert. Never blocks the ingest.
        $grp = null;
        $grpPlan = null;
        require_once __DIR__ . '/IncidentGroups.php';
        if (IncidentGroups::ready()) {
            try {
                $grp = new IncidentGroups($this->pdo, $this->cfg);
                $grpPlan = $grp->plan(IncidentGroups::keyOf($row + ['decoded' => $decoded['map']]), self::at($row));
                $row += IncidentGroups::insertCols($grpPlan, self::at($row));
            } catch (Throwable $e) {
                error_log('[incident-groups] plan: ' . $e->getMessage());
                $grp = $grpPlan = null;
            }
        }
        $joined = $grpPlan !== null && $grpPlan['leader'] !== null;

        $cols = array_keys($row);
        $ph   = array_map(static fn ($c) => ':' . $c, $cols);
        $stmt = $this->pdo->prepare(
            'INSERT INTO events (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')'
        );
        $stmt->execute($row);
        $eventId = (int) $this->pdo->lastInsertId();
        if ($grp !== null && $grpPlan !== null) {
            try {
                $grp->commit($eventId, $grpPlan, self::at($row));
                $row['group_id'] = $grpPlan['leader'] ?? $eventId;
            } catch (Throwable $e) {
                error_log('[incident-groups] commit: ' . $e->getMessage());
            }
            if ($joined) {
                // A member of a ticketed episode: keep its photos with the ticket (deferred, never throws).
                require_once __DIR__ . '/TicketEvidence.php';
                TicketEvidence::onJoined($this->pdo, $this->cfg, (int) $grpPlan['leader'], $eventId, $row);
            }
        }

        // Normalized attribute rows for cross-use-case querying.
        if ($decoded['list']) {
            $attStmt = $this->pdo->prepare(
                'INSERT INTO event_attributes (event_id, attr_key, feature_name, category, value, value_name, conf)
                 VALUES (:event_id, :attr_key, :feature_name, :category, :value, :value_name, :conf)'
            );
            foreach ($decoded['list'] as $a) {
                $attStmt->execute([
                    'event_id'     => $eventId,
                    'attr_key'     => $a['key'],
                    'feature_name' => $a['feature'],
                    'category'     => $a['category'],
                    'value'        => $a['value'],
                    'value_name'   => $a['value_name'],
                    'conf'         => $a['conf'],
                ]);
            }
        }

        if ($raJudge !== null && $camRule['intr']) {
            try {
                (new Restricted($this->pdo, $this->cfg, $this))->record($eventId, $row, $raZone, $raJudge);
            } catch (Throwable $e) {
                error_log('[restricted] ' . $e->getMessage());
            }
        }
        if ($fkJudge !== null) {
            try {
                (new Forklift($this->pdo, $this->cfg, $this))->record($eventId, $row, $fkZone, $fkJudge);
            } catch (Throwable $e) {
                error_log('[forklift] ' . $e->getMessage());
            }
        }
        if ($ppeEval !== null) {
            try {
                (new Ppe($this->pdo, $this->cfg, $this))->record($eventId, $row, $ppeEval, $ppeLoc, $ppeReq['schedule'] ?? null);
            } catch (Throwable $e) {
                error_log('[ppe] ' . $e->getMessage());
            }
        }
        if ($behKind !== null && ($camRule[$behKind[0] === 'cleaning' ? 'cleaning' : 'behaviour'] ?? true)) {
            try {
                (new Behaviour($this->pdo, $this->cfg, $this))->record($eventId, $row, $behKind[0], $behKind[1]);
            } catch (Throwable $e) {
                error_log('[behaviour] ' . $e->getMessage());
            }
        }

        // Known employee face match → attendance sighting, not an alert (closed now; no e-mail / review).
        $attendance = false;
        if (!$custom && empty($this->cfg['alerts']['face_all'])) {
            try {
                $this->primeBlacklist();
                $probe = $row + ['decoded' => $decoded['map'], 'attributes' => $attributesRaw, 'raw' => $payload];
                if (DashboardMapper::isQuietFace($probe)) {
                    $attendance = true;
                    $this->closeAsAttendance($eventId, (string) ($row['uuid'] ?? ''), ($row['person_id'] ?? '') !== '');
                    $row['status'] = 'resolved';
                }
            } catch (Throwable $e) {
                error_log('[attendance-face] ' . $e->getMessage());
            }
        }

        $this->pruneIfNeeded();
        if ($camOff !== null) {
            // Switched off for this camera: resolved at once, never escalated, no alert / review /
            // webhook / stranger alert / forward (the detection stays for audit + attendance).
            try {
                // No acked_at / resolved_at: not an operator response, so response-time KPIs ignore it.
                $this->pdo->prepare("UPDATE events SET status = 'resolved', esc_level = 3, esc_min = 0 WHERE id = :id")
                    ->execute(['id' => $eventId]);
                $row['status'] = 'resolved';
            } catch (Throwable $e) {
                error_log('[cam-detect] resolve: ' . $e->getMessage());
            }
        } elseif (!$this->silent) {
            $this->forwardFirebase($stream, $payload);
            $this->forwardWestarAI($payload);
            // One alert per episode: a detection that joined an open episode is
            // already covered by the alert its first detection raised.
            if (!empty($payload['_backfill'])) {
                // Late import of an earlier detection (VAI backfill): visible on the dashboard, but no
                // alert e-mail now and no escalation chain (esc_level at max, esc_min 0 = not really escalated).
                try {
                    $this->pdo->prepare('UPDATE events SET esc_level = 3, esc_min = 0 WHERE id = :id')->execute(['id' => $eventId]);
                } catch (Throwable $e) {
                    error_log('[backfill] esc mark: ' . $e->getMessage());
                }
            } elseif (!$joined && !$attendance) {
                $this->notifyIfSevere($row, $decoded['map']);
                // Human review (lib/ReviewQueue.php): a new episode whose own
                // detection score is below the configured threshold (off by default).
                try {
                    require_once __DIR__ . '/ReviewQueue.php';
                    (new ReviewQueue($this->pdo, $this->cfg))->fromEvent($row + ['id' => $eventId], $decoded['map'], $attributesRaw);
                } catch (Throwable $e) {
                    error_log('[review-queue] ' . $e->getMessage());
                }
            }
            // Workstream D: outbound integration webhooks (≤ 2 s budget, never throws).
            require_once __DIR__ . '/Integration.php';
            Integration::dispatch($this->pdo, $this->cfg, $this, $row + ['id' => $eventId], $decoded['map']);
            // Stranger movement alert (Settings › Alert rules › Stranger alerts, default off; never throws).
            if (!empty($this->cfg['strangers']['alert_enabled']) && ($row['person_id'] ?? '') !== '') {
                require_once __DIR__ . '/Strangers.php';
                Strangers::onIngest($this->pdo, $this->cfg, $this, $row + ['id' => $eventId]);
            }
        }

        $row['id']              = $eventId;
        $row['decoded']         = $decoded['map'];
        $row['decoded_list']    = $decoded['list'];
        $row['images']          = $this->imageSet($row);
        return $row;
    }

    /** List events with filters. */
    public function query(array $f): array
    {
        $this->primeBlacklist();   // DashboardMapper flags blacklisted face matches
        $where  = [];
        $params = [];

        foreach ([
            'stream'             => 'stream',
            'device_serial'      => 'device_serial',
            'trigger_image_type' => 'trigger_image_type',
            'event_type'         => 'event_type',
            'policy_name'        => 'policy_name',
            'person_id'          => 'person_id',
            'feed_kind'          => 'feed_kind',
            'status'             => 'status',
            'uuid'               => 'uuid',
        ] as $key => $col) {
            if (!empty($f[$key])) {
                $where[]        = "$col = :$key";
                $params[$key]   = $f[$key];
            }
        }
        // e.g. status_not = 'resolved' → everything still needing attention.
        if (!empty($f['status_not'])) {
            $where[]              = '(status IS NULL OR status <> :status_not)';
            $params['status_not'] = $f['status_not'];
        }
        if (!empty($f['from'])) {
            $where[]        = 'trigger_at >= :from';
            $params['from'] = $f['from'];
        }
        if (!empty($f['to'])) {
            $where[]      = 'trigger_at <= :to';
            $params['to'] = $f['to'];
        }
        // Detections switched off for their camera (lib/CamDetect.php) stay out of lists / KPIs;
        // a person's own history (person_id) still shows them, like attendance and movement.
        if (empty($f['person_id']) && empty($f['with_off'])) {
            require_once __DIR__ . '/CamDetect.php';
            $where[] = CamDetect::VISIBLE_SQL;
        }

        $sql = 'SELECT * FROM events';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY ' . (Database::$triggerAtReady ? 'trigger_at DESC, ' : '') . 'id DESC LIMIT :limit OFFSET :offset';

        $limit  = max(1, min(500, (int) ($f['limit'] ?? 50)));
        $offset = max(0, (int) ($f['offset'] ?? 0));

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll());
    }

    /** The most recent event for a stream (Firebase-feed replacement). */
    public function latest(?string $stream): ?array
    {
        if ($stream !== null && $stream !== '') {
            $stmt = $this->pdo->prepare('SELECT * FROM events WHERE stream = :s ORDER BY ' . (Database::$triggerAtReady ? 'trigger_at DESC, ' : '') . 'id DESC LIMIT 1');
            $stmt->execute(['s' => $stream]);
        } else {
            $stmt = $this->pdo->query('SELECT * FROM events ORDER BY ' . (Database::$triggerAtReady ? 'trigger_at DESC, ' : '') . 'id DESC LIMIT 1');
        }
        $row = $stmt->fetch();
        return $row ? $this->hydrate($row) : null;
    }

    public function find(string $uuid): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM events WHERE uuid = :u ORDER BY id DESC LIMIT 1');
        $stmt->execute(['u' => $uuid]);
        $row = $stmt->fetch();
        return $row ? $this->hydrate($row) : null;
    }

    /** @return array<string,array> Newest local record for each matching UUID. */
    public function findByUuids(array $uuids): array
    {
        if (!$uuids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($uuids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM events WHERE uuid IN ($in) ORDER BY id DESC");
        $stmt->execute($uuids);
        $found = [];
        while ($row = $stmt->fetch()) {
            $found[$row['uuid']] ??= $this->hydrate($row);
        }
        return $found;
    }

    /**
     * Record a triage action. First ack stamps acked_at; resolve stamps
     * resolved_at. Returns true when the event exists and the status is valid
     * (also for a no-op repeat), false otherwise.
     */
    public function setStatus(string $uuid, string $status, ?string $assignee = null, bool $wholeEpisode = true): bool
    {
        // ITSM-style names from the unified Tickets table map onto the event enum.
        $status = self::STATUS_ALIAS[strtolower(trim($status))] ?? $status;
        if (!in_array($status, ['open', 'ack', 'resolved'], true)) {
            return false;
        }
        // Previous status → change-history entry with per-stage timing. The
        // row's existence (not rowCount — MySQL reports 0 for a no-op UPDATE,
        // e.g. re-acknowledging) decides found / not found.
        $old = 'open';
        $where = 'uuid = :uuid';
        $logUuid = $uuid;
        $params = ['uuid' => $uuid];
        try {
            $grouped = $this->groupsReady();
            $sel = 'SELECT id, uuid, status' . ($grouped ? ', group_id' : '') . ' FROM events';
            $q = $this->pdo->prepare($sel . ' WHERE uuid = :u ORDER BY id DESC LIMIT 1');
            $q->execute(['u' => $uuid]);
            $cur = $q->fetch();
            if (!$cur && ctype_digit($uuid)) {
                // Events pushed without a uuid are addressed by numeric id (DashboardMapper id fallback).
                $q = $this->pdo->prepare($sel . ' WHERE id = :u LIMIT 1');
                $q->execute(['u' => (int) $uuid]);
                $cur = $q->fetch();
                $where = 'id = :uuid';
            }
            if (!$cur) {
                return false;
            }
            $old = (string) ($cur['status'] ?: 'open');
            // Incident episode: the action applies to every detection of the episode,
            // and the change history lives on the episode's first event.
            // ($wholeEpisode = false: an automatic per-detection correction, e.g. Forklift reclassification.)
            $gid = $grouped && $wholeEpisode ? (int) ($cur['group_id'] ?? 0) : 0;
            if ($gid > 0) {
                $lq = $this->pdo->prepare('SELECT id, uuid, status FROM events WHERE id = :g');
                $lq->execute(['g' => $gid]);
                $lead = $lq->fetch();
                $where  = '(id = :gid OR group_id = :gid2)';
                $params = ['gid' => $gid, 'gid2' => $gid];
                if ($lead) {
                    $old = (string) ($lead['status'] ?: 'open');
                    $logUuid = (string) ($lead['uuid'] ?: $lead['id']);
                }
            }
        } catch (Throwable $e) {
        }
        $now = date('Y-m-d H:i:s');
        $sets = ['status = :status'];
        $params['status'] = $status;
        if ($status === 'ack' || $status === 'resolved') {
            $sets[] = 'acked_at = COALESCE(acked_at, :now)';
            $params['now'] = $now;
        }
        if ($status === 'resolved') {
            $sets[] = 'resolved_at = :rnow';
            $params['rnow'] = $now;
        }
        if ($assignee !== null && $assignee !== '') {
            $sets[] = 'assignee = :assignee';
            $params['assignee'] = $assignee;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE events SET ' . implode(', ', $sets) . ' WHERE ' . $where
        );
        $stmt->execute($params);
        if ($old !== $status) {
            $this->addLog($logUuid, 'status', $assignee ?: 'Operator', $old, $status,
                $logUuid !== $uuid ? 'Applied to the whole incident episode (from detection ' . $uuid . ')' : null);
        }
        return true;
    }

    private function groupsReady(): bool
    {
        require_once __DIR__ . '/IncidentGroups.php';
        return IncidentGroups::ready();
    }

    /** The episode's first event (hydrated) for an event row — the row itself when ungrouped. */
    public function leaderOf(array $row): array
    {
        $gid = $this->groupsReady() ? (int) ($row['group_id'] ?? 0) : 0;
        if ($gid <= 0 || $gid === (int) ($row['id'] ?? 0)) {
            return $row;
        }
        return $this->findById($gid) ?? $row;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM events WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->hydrate($row) : null;
    }

    /** @return list<array> hydrated rows, in id order */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM events WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
        $stmt->execute($ids);
        return array_map([$this, 'hydrate'], $stmt->fetchAll());
    }

    // ── Incident tickets & change log ────────────────────────

    /** Append an entry to the incident change log. */
    public function addLog(string $uuid, string $kind, ?string $actor, ?string $from, ?string $to, ?string $note): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO incident_log (uuid, kind, actor, from_val, to_val, note, created_at)
                 VALUES (:uuid, :kind, :actor, :f, :t, :note, :now)'
            );
            return $stmt->execute([
                'uuid' => $uuid, 'kind' => $kind, 'actor' => $actor ?: 'Operator',
                'f' => $from, 't' => $to, 'note' => $note, 'now' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            error_log('[ilog] ' . $e->getMessage());
            return false;
        }
    }

    /** Full change history for one incident, oldest first. */
    public function getLog(string $uuid): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT kind, actor, from_val, to_val, note, created_at
             FROM incident_log WHERE uuid = :u ORDER BY id ASC'
        );
        $stmt->execute(['u' => $uuid]);
        return $stmt->fetchAll();
    }

    /** Escalate a detection into an incident ticket (idempotent). */
    public function ticket(string $uuid, ?string $actor): ?string
    {
        $row = $this->find($uuid) ?? (ctype_digit($uuid) ? $this->findById((int) $uuid) : null);
        if (!$row) {
            return null;
        }
        if (!empty($row['ticket_no'])) {
            return (string) $row['ticket_no'];
        }
        // One ticket per incident episode: it lives on the episode's first event.
        $lead = $this->leaderOf($row);
        if (!empty($lead['ticket_no'])) {
            return (string) $lead['ticket_no'];
        }
        $no = 'INC-' . date('ymd') . '-' . str_pad((string) ((int) $lead['id'] % 10000), 4, '0', STR_PAD_LEFT);
        $stmt = $this->pdo->prepare('UPDATE events SET ticketed_at = :now, ticket_no = :no WHERE id = :id');
        $stmt->execute(['now' => date('Y-m-d H:i:s'), 'no' => $no, 'id' => (int) $lead['id']]);
        $count = (int) ($lead['group_count'] ?? 0);
        $this->addLog((string) ($lead['uuid'] ?: $lead['id']), 'ticketed', $actor, null, $no,
            'Detection escalated to incident ticket' . ($count > 1 ? ' (episode of ' . $count . ' detections)' : ''));
        // Keep the episode's photos for good (copied after the response; never fails the ticket).
        require_once __DIR__ . '/TicketEvidence.php';
        TicketEvidence::onTicketed($this->cfg, $no, (int) $lead['id']);
        return $no;
    }

    /** Escalate / de-escalate the incident level (severity override), logged. */
    public function setSeverity(string $uuid, string $sev, ?string $actor, ?string $note = null): bool
    {
        if (!in_array($sev, ['low', 'medium', 'high', 'critical'], true)) {
            return false;
        }
        $row = $this->find($uuid);
        if (!$row) {
            return false;
        }
        $lead = $this->leaderOf($row);
        if ((int) $lead['id'] !== (int) $row['id'] || (int) ($row['group_id'] ?? 0) === (int) $row['id']) {
            // Escalating an incident episode escalates every detection in it.
            $gid = (int) $lead['id'];
            $stmt = $this->pdo->prepare('UPDATE events SET severity_override = :s WHERE id = :g OR group_id = :g2');
            $stmt->execute(['s' => $sev, 'g' => $gid, 'g2' => $gid]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE events SET severity_override = :s WHERE uuid = :u');
            $stmt->execute(['s' => $sev, 'u' => $uuid]);
        }
        $this->addLog((string) ($lead['uuid'] ?: $uuid), 'severity', $actor, (string) ($lead['severity_override'] ?? ''), $sev, $note);
        return true;
    }

    /** Average seconds from received_at → acked_at over acknowledged events. */
    public function avgAckSeconds(): ?int
    {
        // One sample per incident episode (its first detection), not per repeat detection.
        $lw  = $this->groupsReady() ? ' AND ' . IncidentGroups::leaderWhere() : '';
        $sql = (Database::driver() === 'sqlite'
            ? "SELECT AVG(strftime('%s', acked_at) - strftime('%s', received_at)) FROM events WHERE acked_at IS NOT NULL"
            : 'SELECT AVG(TIMESTAMPDIFF(SECOND, received_at, acked_at)) FROM events WHERE acked_at IS NOT NULL') . $lw;
        $v = $this->pdo->query($sql)->fetchColumn();
        return $v !== null && $v !== false ? max(0, (int) round((float) $v)) : null;
    }

    /**
     * Response-time metrics for the Incidents page: overall MTTA/MTTR, resolved
     * in the last 24h, and a per-severity (alertLevel) breakdown matrix.
     */
    public function responseMetrics(): array
    {
        $sqlite = Database::driver() === 'sqlite';
        $ack = $sqlite ? "strftime('%s',acked_at)-strftime('%s',received_at)" : 'TIMESTAMPDIFF(SECOND,received_at,acked_at)';
        $res = $sqlite ? "strftime('%s',resolved_at)-strftime('%s',received_at)" : 'TIMESTAMPDIFF(SECOND,received_at,resolved_at)';
        // Counts and timings are per incident episode (lib/IncidentGroups.php).
        $lw = $this->groupsReady() ? IncidentGroups::leaderWhere() : '';
        $w  = $lw !== '' ? ' WHERE ' . $lw : '';
        $a  = $lw !== '' ? ' AND ' . $lw : '';

        $overall = $this->pdo->query(
            "SELECT AVG(CASE WHEN acked_at IS NOT NULL THEN {$ack} END) mtta,
                    AVG(CASE WHEN resolved_at IS NOT NULL THEN {$res} END) mttr FROM events{$w}"
        )->fetch() ?: [];

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM events WHERE resolved_at IS NOT NULL AND resolved_at >= :f' . $a);
        $stmt->execute(['f' => date('Y-m-d H:i:s', time() - 86400)]);
        $resolved24h = (int) $stmt->fetchColumn();

        // Closed by the system with no operator response (known-employee face = attendance,
        // detection switched off for the camera) is not an incident — keep it out of the matrix.
        $sys = ($w !== '' ? ' AND ' : ' WHERE ') . "NOT (COALESCE(status, '') = 'resolved' AND resolved_at IS NULL AND acked_at IS NULL)";
        $rows = $this->pdo->query(
            "SELECT alert_level,
                    COUNT(*) cnt,
                    SUM(CASE WHEN status='open' THEN 1 ELSE 0 END) open_cnt,
                    SUM(CASE WHEN status='ack' THEN 1 ELSE 0 END) ack_cnt,
                    SUM(CASE WHEN status='resolved' THEN 1 ELSE 0 END) resolved_cnt,
                    AVG(CASE WHEN acked_at IS NOT NULL THEN {$ack} END) mtta,
                    AVG(CASE WHEN resolved_at IS NOT NULL THEN {$res} END) mttr
             FROM events{$w}{$sys} GROUP BY alert_level ORDER BY alert_level DESC"
        )->fetchAll();

        $sevName = ['0' => 'Low', '1' => 'Medium', '2' => 'High', '3' => 'Severe'];
        $matrix = [];
        foreach ($rows as $r) {
            $matrix[] = [
                'severity' => $sevName[(string) $r['alert_level']] ?? ('L' . $r['alert_level']),
                'count'    => (int) $r['cnt'],
                'open'     => (int) $r['open_cnt'],
                'ack'      => (int) $r['ack_cnt'],
                'resolved' => (int) $r['resolved_cnt'],
                'mtta'     => $r['mtta'] !== null ? (int) round((float) $r['mtta']) : null,
                'mttr'     => $r['mttr'] !== null ? (int) round((float) $r['mttr']) : null,
            ];
        }
        return [
            'mtta'        => isset($overall['mtta']) && $overall['mtta'] !== null ? (int) round((float) $overall['mtta']) : null,
            'mttr'        => isset($overall['mttr']) && $overall['mttr'] !== null ? (int) round((float) $overall['mttr']) : null,
            'resolved24h' => $resolved24h,
            'matrix'      => $matrix,
        ];
    }

    /**
     * Per-module detection report (24h) for the Fire / PPE / Intrusion pages —
     * hourly trend, by-camera, by-severity, avg confidence, plus a module-
     * specific attribute breakdown. $mod is one of fire|ppe|intr|face.
     */
    public function modReport(string $mod): array
    {
        require_once __DIR__ . '/DashboardMapper.php';
        $from = date('Y-m-d H:i:s', time() - 86400);
        require_once __DIR__ . '/CamDetect.php';
        $stmt = $this->pdo->prepare('SELECT * FROM events WHERE trigger_at >= :f AND ' . CamDetect::VISIBLE_SQL . ' ORDER BY trigger_at DESC, id DESC LIMIT 3000');
        $stmt->execute(['f' => $from]);
        $rows = array_map([$this, 'hydrate'], $stmt->fetchAll());

        $now = time();
        $hourly = array_fill(0, 24, 0);
        $byCam = [];
        $bySev = ['Low' => 0, 'Medium' => 0, 'High' => 0, 'Severe' => 0];
        $sevName = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Severe'];
        $attr = [];   // module-specific attribute → value → count
        $confSum = 0.0; $confN = 0; $total = 0; $openCnt = 0;

        // Which decoded attributes matter per module.
        $attrKeys = [
            'fire' => ['Smoking'],
            'ppe'  => ['WithReflectiveVest', 'HatsType', 'WithMask', 'WithGlove'],
            'intr' => ['Gender', 'Age', 'Angle'],
            'face' => ['Gender', 'Age'],
        ][$mod] ?? [];

        foreach ($rows as $e) {
            if (DashboardMapper::modOf($e) !== $mod) {
                continue;
            }
            $total++;
            if (($e['status'] ?? 'open') === 'open') {
                $openCnt++;
            }
            $cam = strtoupper((string) ($e['stream'] ?: ($e['device_serial'] ?: 'CAM')));
            $byCam[$cam] = ($byCam[$cam] ?? 0) + 1;
            $sev = $sevName[DashboardMapper::sevOf($e, $mod)] ?? 'Low';
            $bySev[$sev] = ($bySev[$sev] ?? 0) + 1;
            $ago = (int) floor(($now - (strtotime(self::at($e)) ?: $now)) / 3600);
            if ($ago >= 0 && $ago <= 23) {
                $hourly[23 - $ago]++;
            }
            foreach (($e['attributes'] ?? []) as $a) {
                if (($a['key'] ?? '') === '-1' && isset($a['conf'])) {
                    $confSum += (float) $a['conf'];
                    $confN++;
                }
            }
            $dec = $e['decoded'] ?? [];
            foreach ($attrKeys as $k) {
                if (isset($dec[$k]) && $dec[$k] !== '') {
                    $attr[$k][$dec[$k]] = ($attr[$k][$dec[$k]] ?? 0) + 1;
                }
            }
        }
        arsort($byCam);

        return [
            'mod'      => $mod,
            'total'    => $total,
            'open'     => $openCnt,
            'avgConf'  => $confN ? round($confSum / $confN, 2) : null,
            'hourly'   => $hourly,
            'byCam'    => $byCam,
            'bySeverity' => $bySev,
            'attr'     => $attr,
        ];
    }

    /**
     * Distinct SenseStudio policies seen per camera (a policy that has fired is
     * an enabled policy on that device). Powers the Settings → Detection Models
     * panel, which counts policies for the cameras shown on Live Monitoring.
     *
     * @return array<int, array{stream:string,serial:string,policy:string,type:string,c:int,last:?string}>
     */
    public function policyMatrix(int $days = 30): array
    {
        $from = date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $stmt = $this->pdo->prepare(
            "SELECT stream, device_serial, policy_name, trigger_image_type, event_type,
                    COUNT(*) c, MAX(trigger_at) last
             FROM events
             WHERE trigger_at >= :f AND policy_name IS NOT NULL AND policy_name <> ''
               AND (decoded_json IS NULL OR decoded_json NOT LIKE '%\"CamOff\":%')
             GROUP BY stream, device_serial, policy_name, trigger_image_type, event_type
             ORDER BY c DESC"
        );
        $stmt->execute(['f' => $from]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = [
                'stream' => (string) ($r['stream'] ?? ''),
                'serial' => (string) ($r['device_serial'] ?? ''),
                'policy' => (string) ($r['policy_name'] ?? ''),
                'mod'    => DashboardMapper::modOf([
                    'trigger_image_type' => $r['trigger_image_type'] ?? '',
                    'event_type'         => $r['event_type'] ?? '',
                    'policy_name'        => $r['policy_name'] ?? '',
                ]),
                'c'      => (int) ($r['c'] ?? 0),
                'last'   => $r['last'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * PPE (reflective vest) stats + recent detections list for the last 24h,
     * from decoded body attributes.
     */
    public function ppeStats(int $limit = 100): array
    {
        $from = date('Y-m-d H:i:s', time() - 86400);
        $stmt = $this->pdo->prepare(
            "SELECT e.uuid, e.stream, e.device_name, e.trigger_time, e.received_at, e.trigger_at,
                    e.trigger_img_url, e.decoded_json, a.value_name
             FROM event_attributes a
             JOIN events e ON e.id = a.event_id
             WHERE a.feature_name = 'WithReflectiveVest' AND e.trigger_at >= :f
             ORDER BY e.trigger_at DESC, e.id DESC LIMIT " . (int) $limit
        );
        $stmt->execute(['f' => $from]);

        $wearing = 0;
        $missing = 0;
        $list = [];
        foreach ($stmt->fetchAll() as $r) {
            $has = $r['value_name'] === 'ReflectiveVest';
            $has ? $wearing++ : $missing++;
            $dec = $r['decoded_json'] ? (json_decode((string) $r['decoded_json'], true) ?: []) : [];
            $list[] = [
                'uuid'    => $r['uuid'],
                'stream'  => $r['stream'],
                'device'  => Text::latin((string) $r['device_name'], (string) $r['stream']),
                'time'    => self::at($r),
                'vest'    => $has,
                'person'  => trim(($dec['Age'] ?? '') . ' ' . (in_array($dec['Gender'] ?? '', ['Male', 'Female'], true) ? $dec['Gender'] : 'person')),
                'tops'    => $dec['TopsType'] ?? null,
                'image'   => $this->fullUrl($r['trigger_img_url'] ?? null),
            ];
        }
        // Totals cover the whole 24 h window; only the list is capped at $limit.
        $cnt = $this->pdo->prepare(
            "SELECT a.value_name, COUNT(*) AS n
             FROM event_attributes a
             JOIN events e ON e.id = a.event_id
             WHERE a.feature_name = 'WithReflectiveVest' AND e.trigger_at >= :f
             GROUP BY a.value_name"
        );
        $cnt->execute(['f' => $from]);
        $wearing = $missing = 0;
        foreach ($cnt->fetchAll() as $c) {
            $c['value_name'] === 'ReflectiveVest' ? $wearing += (int) $c['n'] : $missing += (int) $c['n'];
        }
        $total = $wearing + $missing;
        return [
            'wearing' => $wearing,
            'missing' => $missing,
            'total'   => $total,
            'pct'     => $total > 0 ? (int) round($wearing / $total * 100) : 100,
            'list'    => $list,
        ];
    }

    /**
     * Face & Body 24h report: per-attribute value counts (gender, age bands,
     * clothing, mask, vest, hats), hourly person trend and per-camera counts —
     * all from the normalized event_attributes rows.
     */
    public function faceReport(): array
    {
        $from = date('Y-m-d H:i:s', time() - 86400);

        $stmt = $this->pdo->prepare(
            "SELECT a.feature_name f, a.value_name v, COUNT(*) c
             FROM event_attributes a JOIN events e ON e.id = a.event_id
             WHERE e.trigger_at >= :f AND a.category = 'pedestrian'
             GROUP BY a.feature_name, a.value_name"
        );
        $stmt->execute(['f' => $from]);
        $agg = [];
        foreach ($stmt->fetchAll() as $r) {
            if ($r['v'] !== null && $r['v'] !== '') {
                $agg[$r['f']][$r['v']] = (int) $r['c'];
            }
        }

        // Person-bearing events → hourly trend + per-camera counts.
        $stmt = $this->pdo->prepare(
            'SELECT e.stream, e.device_name, e.received_at, e.trigger_at FROM events e
             WHERE e.trigger_at >= :f AND EXISTS (
                 SELECT 1 FROM event_attributes a
                 WHERE a.event_id = e.id AND a.category = \'pedestrian\')
             ORDER BY e.id DESC LIMIT 2000'
        );
        $stmt->execute(['f' => $from]);
        $hourly = array_fill(0, 24, 0);
        $byCam  = [];
        $total  = 0;
        $now    = time();
        foreach ($stmt->fetchAll() as $r) {
            $total++;
            $cam = strtoupper(Text::latin((string) ($r['stream'] ?: $r['device_name'] ?: 'CAM'), 'CAM'));
            $byCam[$cam] = ($byCam[$cam] ?? 0) + 1;
            $ago = (int) floor(($now - (strtotime(self::at($r)) ?: $now)) / 3600);
            if ($ago >= 0 && $ago <= 23) {
                $hourly[23 - $ago]++;
            }
        }
        arsort($byCam);

        return [
            'total'     => $total,
            'hourly'    => $hourly,
            'byCam'     => $byCam,
            'gender'    => $agg['Gender'] ?? [],
            'age'       => $agg['Age'] ?? [],
            'topsColor' => $agg['TopsColor'] ?? [],
            'topsType'  => $agg['TopsType'] ?? [],
            'mask'      => $agg['WithMask'] ?? [],
            'vest'      => $agg['WithReflectiveVest'] ?? [],
            'hats'      => $agg['HatsType'] ?? [],
        ];
    }

    /**
     * "Find people in records": filter events by decoded body attributes
     * (each filter is an EXISTS over the indexed event_attributes rows).
     * $f keys: gender, age, tops_color, tops_type, mask, vest, hat,
     * stream, hours (lookback), limit.
     */
    public function findPeople(array $f): array
    {
        $map = [
            'gender'     => 'Gender',
            'age'        => 'Age',
            'tops_color' => 'TopsColor',
            'tops_type'  => 'TopsType',
            'mask'       => 'WithMask',
            'vest'       => 'WithReflectiveVest',
            'hat'        => 'HatsType',
        ];
        $sql    = 'SELECT e.* FROM events e WHERE 1=1';
        $params = [];
        $i      = 0;
        foreach ($map as $param => $feature) {
            $val = trim((string) ($f[$param] ?? ''));
            if ($val === '' || strtolower($val) === 'any') {
                continue;
            }
            $sql .= " AND EXISTS (SELECT 1 FROM event_attributes a$i
                      WHERE a$i.event_id = e.id AND a$i.feature_name = :f$i AND a$i.value_name = :v$i)";
            $params["f$i"] = $feature;
            $params["v$i"] = $val;
            $i++;
        }
        if (!empty($f['stream'])) {
            $sql .= ' AND e.stream = :stream';
            $params['stream'] = $f['stream'];
        }
        $hours = max(1, min(24 * 30, (int) ($f['hours'] ?? 24)));
        $sql  .= ' AND e.trigger_at >= :from';
        $params['from'] = date('Y-m-d H:i:s', time() - $hours * 3600);
        // Only person-bearing events qualify as "people records".
        $sql .= " AND EXISTS (SELECT 1 FROM event_attributes ap
                  WHERE ap.event_id = e.id AND ap.category = 'pedestrian')";
        $sql .= ' ORDER BY e.id DESC LIMIT ' . max(1, min(60, (int) ($f['limit'] ?? 24)));

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([$this, 'hydrate'], $stmt->fetchAll());
    }

    /** Aggregate counts, useful for dashboards / health. */
    public function stats(): array
    {
        $total   = (int) $this->pdo->query('SELECT COUNT(*) FROM events')->fetchColumn();
        $streams = $this->pdo->query(
            'SELECT stream, COUNT(*) c, MAX(trigger_at) last FROM events GROUP BY stream ORDER BY c DESC'
        )->fetchAll();
        $types = $this->pdo->query(
            'SELECT trigger_image_type type, COUNT(*) c FROM events GROUP BY trigger_image_type ORDER BY c DESC'
        )->fetchAll();
        return ['total' => $total, 'streams' => $streams, 'trigger_image_types' => $types];
    }

    /**
     * One row per unique tracked person (SenseStudio personId) seen in face
     * detections, newest first: capture count, first/last seen, cameras and the
     * most recent frames. This is what the People roster lists — the raw event
     * feed repeats the same person once per capture.
     *
     * @return array<int,array<string,mixed>>
     */
    public function personRoster(int $days = 7, int $limit = 200): array
    {
        $from = date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $stmt = $this->pdo->prepare(
            "SELECT person_id, COUNT(*) captures,
                    MIN(trigger_at) first_seen, MAX(trigger_at) last_seen,
                    MAX(similarity) similarity
             FROM events
             WHERE person_id IS NOT NULL AND person_id <> '' AND trigger_at >= :f
             GROUP BY person_id
             ORDER BY MAX(trigger_at) DESC
             LIMIT " . (int) $limit
        );
        $stmt->execute(['f' => $from]);
        $rows = $stmt->fetchAll();
        if (!$rows) {
            return [];
        }

        // Latest frame + the cameras each person was seen on.
        $ids  = array_column($rows, 'person_id');
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $lStmt = $this->pdo->prepare(
            "SELECT person_id, stream, device_name, trigger_img_url, bk_image_url,
                    match_image_url, person_name, received_at, trigger_at
             FROM events
             WHERE person_id IN ($in) AND trigger_at >= ?
             ORDER BY trigger_at DESC, id DESC"
        );
        $lStmt->execute(array_merge($ids, [$from]));
        $latest = [];
        $cams   = [];
        foreach ($lStmt->fetchAll() as $r) {
            $pid = (string) $r['person_id'];
            if (!isset($latest[$pid]) && !empty($r['trigger_img_url'])) {
                $latest[$pid] = $r;
            }
            $cam = strtoupper(Text::latin((string) ($r['stream'] ?: $r['device_name'] ?: ''), ''));
            if ($cam !== '') {
                $cams[$pid][$cam] = true;
            }
        }

        $profiles = $this->personProfiles();
        $out = [];
        foreach ($rows as $r) {
            $pid = (string) $r['person_id'];
            $l   = $latest[$pid] ?? [];
            $pr  = $profiles[$pid] ?? null;
            $senseName  = Text::latin((string) ($l['person_name'] ?? ''), '');
            $senseMatch = $this->fullUrl($l['match_image_url'] ?? null);
            // "Registered" = SenseStudio holds an identity for this face (a
            // person-group match: it returns the name and/or the enrolled photo)
            // or an operator created a local profile for it here.
            $out[] = [
                'personId'   => $pid,
                'captures'   => (int) $r['captures'],
                'firstSeen'  => (string) $r['first_seen'],
                'lastSeen'   => (string) $r['last_seen'],
                'similarity' => (string) ($r['similarity'] ?? ''),
                'cameras'    => array_keys($cams[$pid] ?? []),
                'image'      => $this->fullUrl($l['trigger_img_url'] ?? null),
                'imageBk'    => $this->fullUrl($l['bk_image_url'] ?? null),
                'senseName'  => $senseName,
                'senseMatch' => $senseMatch,
                'inSense'    => $senseName !== '' || !empty($senseMatch),
                'registered' => $senseName !== '' || !empty($senseMatch) || $pr !== null,
                'profile'    => $pr,
            ];
        }
        return $out;
    }

    /** Operator-created profiles keyed by personId. */
    public function personProfiles(): array
    {
        try {
            $rows = $this->pdo->query('SELECT * FROM person_profiles')->fetchAll();
        } catch (Throwable $e) {
            self::shareBlacklist([]);
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['person_id']] = [
                'personId' => (string) $r['person_id'],
                'name'     => (string) $r['name'],
                'staffId'  => (string) ($r['staff_id'] ?? ''),
                'age'      => (string) ($r['age'] ?? ''),
                'gender'   => (string) ($r['gender'] ?? ''),
                'about'    => (string) ($r['notes'] ?? ''),
                'notes'    => (string) ($r['notes'] ?? ''),   // legacy alias
                'photo'    => $this->fullUrl($r['photo_url'] ?? null),
                'since'    => (string) ($r['created_at'] ?? ''),
                'by'       => (string) ($r['created_by'] ?? ''),
                'department' => (string) ($r['department'] ?? ''),
                'plant'      => (string) ($r['plant'] ?? ''),
                'shift'      => (string) ($r['shift'] ?? ''),
                'active'     => ($r['active'] ?? '1') !== '0',
                'blacklist'  => ($r['blacklist'] ?? '0') === '1',
                'ssUid'      => (string) ($r['ss_uid'] ?? ''),
                'ssSync'     => (string) ($r['ss_sync'] ?? ''),
                'ssError'    => (string) ($r['ss_error'] ?? ''),
                'ssSynced'   => (string) ($r['ss_synced'] ?? ''),
                'vaiUid'     => (string) ($r['vai_uid'] ?? ''),
                // Side faces (lib/Faces.php). `photo` above stays the FRONT face.
                'photoLeft'  => (string) $this->fullUrl($r['photo_left'] ?? null),
                'photoRight' => (string) $this->fullUrl($r['photo_right'] ?? null),
                'faces'      => (int) (($r['photo_url'] ?? '') !== '') + (int) (($r['photo_left'] ?? '') !== '')
                              + (int) (($r['photo_right'] ?? '') !== ''),
                'ssFaces'    => (object) (json_decode((string) ($r['ss_faces'] ?? ''), true) ?: []),
            ];
        }
        self::shareBlacklist($out);
        return $out;
    }

    /** Hand the Blacklist person ids (+ SenseStudio / Vision AI uid aliases) to DashboardMapper. */
    private static function shareBlacklist(array $profiles): void
    {
        require_once __DIR__ . '/DashboardMapper.php';
        $ids = [];
        foreach ($profiles as $pid => $p) {
            if (!empty($p['blacklist'])) {
                array_push($ids, (string) $pid, (string) ($p['ssUid'] ?? ''), (string) ($p['vaiUid'] ?? ''),
                    ($p['vaiUid'] ?? '') !== '' ? 'vai-' . $p['vaiUid'] : '');
            }
        }
        DashboardMapper::setBlacklist($ids);
    }

    /** Load the Blacklist ids once per request before events are mapped (cheap: profiles table). */
    public function primeBlacklist(): void
    {
        require_once __DIR__ . '/DashboardMapper.php';
        if (!DashboardMapper::blacklistLoaded()) {
            $this->personProfiles();
        }
    }

    /**
     * Known-employee face match (DashboardMapper::isAttendanceFace) → logged for
     * attendance, not an alert: closed at once ('resolved', escalation chain off) with
     * an incident-log line. Strangers / blacklisted people / PPE-tagged faces stay open.
     */
    public function closeAsAttendance(int $eventId, string $uuid, bool $known = true): void
    {
        // No acked_at / resolved_at: not an operator response, so response-time KPIs ignore it.
        $st  = $this->pdo->prepare("UPDATE events SET status = 'resolved', esc_level = 3, esc_min = 0
                                    WHERE id = :id AND (status IS NULL OR status = '' OR status = 'open')");
        $st->execute(['id' => $eventId]);
        if ($st->rowCount() > 0) {
            $this->addLog($uuid !== '' ? $uuid : (string) $eventId, 'status', self::ATTENDANCE_ACTOR, 'open', 'resolved',
                $known ? 'Known employee face match — logged for attendance, not an alert'
                       : 'Unidentified face sighting (no stranger marker) — logged, not an alert');
        }
    }

    public const ATTENDANCE_ACTOR = 'system: attendance';

    /**
     * One-off: close every still-open known-employee face match (pre-rule backlog).
     * Dry run by default; returns counts. Uses the same predicate as ingest.
     */
    public function closeOpenAttendanceFaces(bool $apply, int $limit = 20000): array
    {
        require_once __DIR__ . '/DashboardMapper.php';
        $this->personProfiles();   // load the Blacklist
        $st = $this->pdo->prepare("SELECT * FROM events WHERE (status IS NULL OR status = '' OR status IN ('open','ack'))
                                   ORDER BY id ASC LIMIT " . max(1, $limit));
        $st->execute();
        $out = ['scanned' => 0, 'attendance' => 0, 'unidentified' => 0, 'closed' => 0, 'kept_alert' => 0, 'kept_by_mod' => [], 'apply' => $apply];
        while ($r = $st->fetch()) {
            $out['scanned']++;
            $e   = $this->hydrate($r);
            $mod = DashboardMapper::modOf($e);
            if (!DashboardMapper::isQuietFace($e, $mod) || !empty($e['ticket_no']) || !empty($e['severity_override'])) {
                $out['kept_alert']++;
                $out['kept_by_mod'][$mod] = ($out['kept_by_mod'][$mod] ?? 0) + 1;
                continue;
            }
            $known = trim((string) ($e['person_id'] ?? '')) !== '';
            $out[$known ? 'attendance' : 'unidentified']++;
            if ($apply) {
                $u = $this->pdo->prepare("UPDATE events SET status = 'resolved', esc_level = 3
                                          WHERE id = :id AND (status IS NULL OR status = '' OR status IN ('open','ack'))");
                $u->execute(['id' => (int) $r['id']]);
                if ($u->rowCount() > 0) {
                    $out['closed']++;
                    $this->addLog((string) ($r['uuid'] ?: $r['id']), 'status', self::ATTENDANCE_ACTOR, (string) ($r['status'] ?: 'open'), 'resolved',
                        ($known ? 'Known employee face match — attendance' : 'Unidentified face sighting (no stranger marker)') . ', not an alert (backlog cleanup)');
                }
            }
        }
        return $out;
    }

    /**
     * Create or update a profile for a tracked person.
     *
     * @param array{name:string,age?:string,gender?:string,about?:string,photo?:?string} $p
     */
    public function savePersonProfile(string $personId, array $p, ?string $actor): bool
    {
        $now   = date('Y-m-d H:i:s');
        $args  = [
            'p' => $personId,
            'n' => substr(trim($p['name']), 0, 160),
            's' => substr(trim((string) ($p['staff_id'] ?? '')), 0, 64),
            'a' => substr(trim((string) ($p['age'] ?? '')), 0, 8),
            'g' => substr(trim((string) ($p['gender'] ?? '')), 0, 16),
            'd' => substr(trim((string) ($p['about'] ?? '')), 0, 500),
            'i' => $p['photo'] ?? null,
        ];
        // Employee fields are optional: a caller that does not send one (the
        // kiosk enrol, the quick rename) leaves the stored value alone.
        $emp = [];
        foreach (['department' => 80, 'plant' => 80, 'shift' => 40] as $k => $len) {
            if (array_key_exists($k, $p)) {
                $emp[$k] = substr(trim((string) $p[$k]), 0, $len);
            }
        }
        if (array_key_exists('active', $p)) {
            $emp['active'] = $p['active'] ? '1' : '0';
        }
        if (array_key_exists('blacklist', $p)) {
            $emp['blacklist'] = $p['blacklist'] ? '1' : '0';
        }
        $bind = [];
        foreach ($emp as $k => $v) {
            $bind['e_' . $k] = $v;
        }
        $has = $this->pdo->prepare('SELECT COUNT(*) FROM person_profiles WHERE person_id = :p');
        $has->execute(['p' => $personId]);
        if ((int) $has->fetchColumn() > 0) {
            $set = '';
            foreach (array_keys($emp) as $k) {
                $set .= ", {$k} = :e_{$k}";
            }
            $st = $this->pdo->prepare(
                'UPDATE person_profiles
                    SET name = :n, staff_id = :s, age = :a, gender = :g, notes = :d,
                        photo_url = COALESCE(:i, photo_url), updated_at = :u' . $set . '
                  WHERE person_id = :p'
            );
            return $st->execute($args + ['u' => $now] + $bind);
        }
        if (!isset($emp['active'])) {
            $emp['active'] = '1';
            $bind['e_active'] = '1';
        }
        $cols = implode(', ', array_keys($emp));
        $vals = implode(', ', array_map(static fn ($k) => ':e_' . $k, array_keys($emp)));
        $st = $this->pdo->prepare(
            "INSERT INTO person_profiles (person_id, name, staff_id, age, gender, notes, photo_url, created_by, created_at, updated_at, {$cols})
             VALUES (:p, :n, :s, :a, :g, :d, :i, :b, :c, :c, {$vals})"
        );
        return $st->execute($args + ['b' => $actor, 'c' => $now] + $bind);
    }

    /** Record the outcome of a SenseStudio sync for one employee. */
    public function setSyncState(string $personId, ?string $uid, string $state, ?string $error): void
    {
        $st = $this->pdo->prepare(
            'UPDATE person_profiles
                SET ss_uid = COALESCE(:uid, ss_uid), ss_sync = :st, ss_error = :er, ss_synced = :t
              WHERE person_id = :p'
        );
        $st->execute(['uid' => $uid, 'st' => $state, 'er' => $error !== null ? substr($error, 0, 255) : null,
                      't' => date('Y-m-d H:i:s'), 'p' => $personId]);
    }

    /** Link a profile to its TM Vision AI person uid (staff pull, ?source=vai). */
    public function setVaiUid(string $personId, string $uid): void
    {
        $st = $this->pdo->prepare('UPDATE person_profiles SET vai_uid = :u WHERE person_id = :p');
        $st->execute(['u' => substr($uid, 0, 64), 'p' => $personId]);
    }

    /** Per-side SenseStudio face-check verdicts ({front|left|right: {state,msg,src,uri?,at}}). */
    public function setFaceChecks(string $personId, array $faces): void
    {
        try {
            $st = $this->pdo->prepare('UPDATE person_profiles SET ss_faces = :f WHERE person_id = :p');
            $st->execute(['f' => $faces ? json_encode($faces, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                          'p' => $personId]);
        } catch (Throwable $e) {
            error_log('[faces] ' . $e->getMessage());   // column not migrated yet — never break a sync
        }
    }

    public function deletePersonProfile(string $personId): bool
    {
        $st = $this->pdo->prepare('DELETE FROM person_profiles WHERE person_id = :p');
        return $st->execute(['p' => $personId]);
    }

    /**
     * Camera stream → named POC camera point ("Plant 1 Guard Post", …).
     * Unmapped cameras fall back to their stream label so detections at
     * cameras outside the agreed points still show up, just unlabelled.
     */
    private function locOf(?string $stream, ?string $device, array $locMap): string
    {
        $key = self::streamLabel((string) ($stream ?: $device ?: ''));
        if ($key !== '' && isset($locMap[$key]) && $locMap[$key] !== '') {
            return (string) $locMap[$key];
        }
        return strtoupper(Text::latin((string) ($stream ?: $device ?: ''), '')) ?: '—';
    }

    /**
     * POC Use Case 1 — attendance from facial-recognition events.
     * One row per tracked person in the window: first detection (= attendance /
     * entry), latest detection, latest-known location, and the camera points
     * visited in order. The caller merges profiles to split Known vs Unknown
     * Personnel. The last detection is NOT an exit event — per the agreed rule
     * it only marks the latest known location, qualified by $inactivityMin.
     *
     * @param array<string,string> $locMap stream label → location name
     */
    public function attendanceReport(array $locMap, int $days = 1, int $inactivityMin = 45): array
    {
        $from = date('Y-m-d H:i:s', time() - max(1, min(90, $days)) * 86400);

        $people = [];
        foreach ($this->sightings(null, $from, $locMap) as $r) {
            $pid = $r['person_id'];
            $loc = $r['location'];
            $ts  = $r['time'];
            $img = $r['image'];
            if (!isset($people[$pid])) {
                $people[$pid] = [
                    'personId' => $pid, 'captures' => 0,
                    'firstSeen' => $ts, 'firstLoc' => $loc, 'firstImage' => $img,
                    'firstSource' => $r['source'], 'firstAttrs' => $r['attrs'],
                    'lastSeen' => $ts, 'lastLoc' => $loc, 'lastImage' => $img,
                    'lastAttrs' => $r['attrs'],
                    'route' => [],
                ];
            }
            $p = &$people[$pid];
            $p['captures']++;
            $p['lastSeen'] = $ts;
            $p['lastLoc']  = $loc;
            if ($img) {
                $p['lastImage'] = $img;
            }
            if ($r['attrs']) {
                $p['lastAttrs'] = $r['attrs'];
            }
            // Ordered, de-duplicated movement sequence (consecutive repeats collapse).
            if (!$p['route'] || end($p['route']) !== $loc) {
                $p['route'][] = $loc;
            }
            unset($p);
        }

        $now = time();
        foreach ($people as &$p) {
            $lastTs = strtotime($p['lastSeen']) ?: $now;
            $p['minsAgo'] = (int) floor(($now - $lastTs) / 60);
            // "On-site" = detected within the agreed inactivity interval. Past
            // it the person may have left without passing a camera point, so
            // the dashboard only claims a latest-known location.
            $p['onSite'] = $p['minsAgo'] <= max(1, $inactivityMin);
        }
        unset($p);
        return array_values($people);
    }

    /**
     * POC Use Case 1 — chronological movement journey of one person across the
     * predefined camera points, plus per-location "visits" with dwell times
     * (consecutive detections at the same point grouped together). Dwell also
     * feeds the Line 5 loitering rule: chit-chat is represented as measurable
     * dwell time, never as conversation content.
     *
     * A visit never spans midnight: a new calendar day always starts a new
     * visit (same rule as the person drawer and the Movement log), so dwell is
     * never "18:02 → 07:49 next day".
     *
     * Window: $date (YYYY-MM-DD) = that calendar day 00:00–24:00; otherwise the
     * rolling last $days × 24 h. The window used is returned as from / to.
     *
     * @param array<string,string> $locMap stream label → location name
     */
    public function movementJourney(string $personId, array $locMap, int $days = 7, int $limit = 1000, ?string $date = null): array
    {
        $to = null;
        if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date . ' 00:00:00') !== false) {
            $from = $date . ' 00:00:00';
            $to   = date('Y-m-d H:i:s', (int) strtotime($date . ' 00:00:00 +1 day'));
        } else {
            $date = null;
            $from = date('Y-m-d H:i:s', time() - max(1, min(90, $days)) * 86400);
        }

        $steps  = [];
        $visits = [];
        foreach (array_slice($this->sightings($personId, $from, $locMap, $to), 0, $limit) as $r) {
            $loc  = $r['location'];
            $ts   = $r['time'];
            $img  = $r['image'];
            $cam  = (string) $r['camera'];
            $steps[] = [
                'time'       => $ts,
                'location'   => $loc,
                'camera'     => $cam,
                'image'      => $img,
                'similarity' => $r['similarity'],
                'source'     => $r['source'],
                'attrs'      => $r['attrs'],
            ];
            $last = $visits ? count($visits) - 1 : -1;
            if ($last >= 0 && $visits[$last]['location'] === $loc
                && substr((string) $visits[$last]['depart'], 0, 10) === substr((string) $ts, 0, 10)) {   // never merge across midnight
                $visits[$last]['depart'] = $ts;
                $visits[$last]['captures']++;
                if ($img) {
                    $visits[$last]['image'] = $img;
                }
                if ($cam !== '' && !in_array($cam, $visits[$last]['cameras'], true)) {
                    $visits[$last]['cameras'][] = $cam;
                }
            } else {
                $visits[] = ['location' => $loc, 'arrive' => $ts, 'depart' => $ts,
                             'captures' => 1, 'image' => $img, 'camera' => $cam,
                             'cameras' => $cam !== '' ? [$cam] : [], 'source' => $r['source']];
            }
        }
        foreach ($visits as &$v) {
            $a = strtotime($v['arrive']) ?: 0;
            $d = strtotime($v['depart']) ?: $a;
            $v['dwellMin'] = max(0, (int) round(($d - $a) / 60));
        }
        unset($v);
        return ['steps' => $steps, 'visits' => $visits, 'from' => $from, 'to' => $to ?? date('Y-m-d H:i:s'),
                'date' => $date, 'days' => $date !== null ? 1 : max(1, min(90, $days))];
    }

    /**
     * Every face sighting in time order, from both attendance sources:
     * SenseStudio face events (location via the camera-point map) and browser
     * kiosk check-ins (location chosen on the kiosk). `attrs` carries the
     * captured attributes — age / gender / expression from the kiosk, the
     * decoded SenseStudio attributes from a camera event.
     *
     * @return list<array{person_id:string,time:string,location:string,camera:string,image:?string,similarity:string,source:string,attrs:array}>
     */
    private function sightings(?string $personId, string $from, array $locMap, ?string $to = null): array
    {
        // An employee synced to SenseStudio is matched by camera under the
        // person uid SenseStudio gave it — fold that uid back onto the profile.
        $alias = [];   // ss uid → profile person_id
        try {
            foreach ($this->pdo->query("SELECT person_id, ss_uid FROM person_profiles WHERE ss_uid IS NOT NULL AND ss_uid <> ''")->fetchAll() as $a) {
                if ((string) $a['ss_uid'] !== (string) $a['person_id']) {
                    $alias[(string) $a['ss_uid']] = (string) $a['person_id'];
                }
            }
        } catch (Throwable $e) {
            // employee columns not migrated yet
        }

        $out  = [];
        $bind = ['f' => $from] + ($to !== null ? ['t' => $to] : []);
        $in   = '';
        if ($personId !== null) {
            $ids = array_merge([$personId], array_map('strval', array_keys(array_filter($alias, static fn ($v) => $v === $personId))));
            foreach ($ids as $i => $id) {
                $in .= ($i ? ',' : '') . ':p' . $i;
                $bind['p' . $i] = $id;
            }
        }
        $sql = "SELECT person_id, stream, device_name, received_at, trigger_at, trigger_img_url, similarity, decoded_json
                FROM events
                WHERE person_id IS NOT NULL AND person_id <> '' AND trigger_at >= :f"
             . ($to !== null ? ' AND trigger_at < :t' : '')
             . ($personId !== null ? " AND person_id IN ({$in})" : '') . ' ORDER BY trigger_at ASC, id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        foreach ($stmt->fetchAll() as $r) {
            $dec = json_decode((string) ($r['decoded_json'] ?? ''), true) ?: [];
            $pid = (string) $r['person_id'];
            $out[] = [
                'person_id'  => $alias[$pid] ?? $pid,
                'cam_key'    => self::streamLabel((string) ($r['stream'] ?: $r['device_name'] ?: '')),
                'time'       => self::at($r),
                'location'   => $this->locOf($r['stream'] ?? null, $r['device_name'] ?? null, $locMap),
                'camera'     => strtoupper(Text::latin((string) ($r['stream'] ?: $r['device_name'] ?: ''), '')),
                'image'      => $this->fullUrl($r['trigger_img_url'] ?? null),
                'similarity' => (string) ($r['similarity'] ?? ''),
                'source'     => 'camera',
                'attrs'      => array_filter([
                    'gender' => in_array($dec['Gender'] ?? '', ['Male', 'Female'], true) ? $dec['Gender'] : null,
                    'age'    => isset($dec['Age']) ? Text::latin((string) $dec['Age'], '') : null,
                    'mask'   => $dec['WithMask'] ?? null,
                ]),
            ];
        }

        try {
            $sql = 'SELECT person_id, kiosk, location, captured_at, similarity, snapshot, attrs_json
                    FROM kiosk_checkins WHERE captured_at >= :f'
                 . ($to !== null ? ' AND captured_at < :t' : '')
                 . ($personId !== null ? ' AND person_id = :p' : '') . ' ORDER BY id ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['f' => $from] + ($to !== null ? ['t' => $to] : []) + ($personId !== null ? ['p' => $personId] : []));
            $base = rtrim((string) ($this->cfg['app']['url'] ?? ''), '/');
            foreach ($stmt->fetchAll() as $r) {
                $out[] = [
                    'person_id'  => (string) $r['person_id'],
                    'cam_key'    => 'kiosk',
                    'time'       => (string) ($r['captured_at'] ?? ''),
                    'location'   => (string) ($r['location'] ?: 'Check-in kiosk'),
                    'camera'     => 'KIOSK ' . strtoupper((string) ($r['kiosk'] ?? '')),
                    'image'      => !empty($r['snapshot']) ? $base . '/api/kiosk/snap?f=' . rawurlencode((string) $r['snapshot']) : null,
                    'similarity' => (string) ($r['similarity'] ?? ''),
                    'source'     => 'kiosk',
                    'attrs'      => array_filter(json_decode((string) ($r['attrs_json'] ?? ''), true) ?: [],
                        static fn ($v) => $v !== null && $v !== ''),
                ];
            }
        } catch (Throwable $e) {
            // kiosk table not migrated yet — camera events only
        }

        usort($out, static fn ($a, $b) => strcmp($a['time'], $b['time']));
        return $out;
    }

    /**
     * Sightings in [$from, $to) for the attendance engine and reports — the
     * same merged camera + kiosk stream the journey uses.
     */
    public function sightingsBetween(string $from, string $to, array $locMap, ?string $personId = null): array
    {
        return $this->sightings($personId, $from, $locMap, $to);
    }

    /** Device serial → dashboard stream label (lower-case, alphanumeric only). */
    /**
     * The PPE verdict store() would give this payload (no write): used by the Vision AI
     * PPE filter to see which items would be reported missing before storing.
     * @return array{required:list<string>,missing:list<string>,unknown:list<string>}|null
     */
    public function ppePreview(array $payload): ?array
    {
        require_once __DIR__ . '/AiMetrics.php';
        require_once __DIR__ . '/Ppe.php';
        $stream = self::streamLabel($this->str($payload, 'deviceSerial') ?: $this->str($payload, 'deviceName') ?: 'default');
        $this->loadLiveDictionary();
        $decoded = Attributes::decodeAll(is_array($payload['attributes'] ?? null) ? $payload['attributes'] : []);
        [$payload, $decoded] = AiMetrics::applyThresholds($payload, $decoded, $this->cfg);
        $text = Ppe::policyText(['trigger_image_type' => $this->str($payload, 'triggerImageType') ?? '',
            'event_type' => $this->str($payload, 'eventType') ?? '', 'policy_name' => $this->str($payload, 'policyName') ?? '',
            'policy_desc' => $this->str($payload, 'policyDesc') ?? '']);
        if (!$decoded['map'] && !Ppe::customItems($text)) {
            return null;
        }
        return Ppe::check($decoded['map'], Ppe::pointOf($this->cfg, $stream), time(), $this->cfg, $text, $stream)['eval'];
    }

    /**
     * Detection time of an event ('Y-m-d H:i:s', APP_TZ) — the camera / Vision AI
     * trigger time, normalised (ISO, fractional seconds, epoch s / ms), falling back
     * to the receive time when the trigger time is missing or implausible:
     *  - before 2020, or more than 5 min after it was received (camera clock ahead);
     *  - a live push (not a Vision AI pull) whose trigger time is > 6 h before it was
     *    received — a SenseStudio clock / zone mismatch (same rule as Playback).
     * Vision AI pulls may legitimately arrive hours late (backfill): trusted.
     * Stored as events.trigger_at at ingest; every page buckets / filters by it.
     */
    public static function detectedAt(?string $trigger, string $received, ?string $source = null): string
    {
        $recv = strtotime($received) ?: time();
        $t    = trim((string) $trigger);
        $ts   = false;
        if ($t !== '') {
            if (ctype_digit($t)) {
                $ts = strlen($t) > 11 ? intdiv((int) $t, 1000) : (int) $t;
            } else {
                $ts = strtotime(preg_replace('/(\d{2}:\d{2}:\d{2})[.,]\d+/', '$1', $t) ?: $t);
            }
        }
        if (!$ts || $ts < 1577836800 || $ts > $recv + 300
            || ($source !== 'vai' && $recv - $ts > 6 * 3600)) {
            $ts = $recv;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /** Detection time of a stored row: trigger_at, else received_at (rows read before the backfill). */
    public static function at(array $r): string
    {
        return (string) (($r['trigger_at'] ?? '') ?: ($r['received_at'] ?? ''));
    }

    public static function streamLabel(string $serial): string
    {
        $s = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $serial));
        return $s !== '' ? $s : 'default';
    }

    /**
     * Which SenseStudio push feed an event came from.
     *
     * The ingest URL decides it (/api/ingest/face/{stream} → 'face'); when a
     * policy still posts to the legacy URL we infer it: a face-recognition push
     * carries a match image / person identity, a body-attribution push carries
     * the human attribute list.
     */
    public static function feedKind(array $payload, ?string $explicit = null): string
    {
        $explicit = strtolower(trim((string) $explicit));
        if ($explicit === 'face' || $explicit === 'body') {
            return $explicit;
        }
        $has = static fn (string $k): bool => !empty($payload[$k]);
        if ($has('matchImageUrl') || $has('personName') || $has('personId') || $has('groupName')) {
            return 'face';
        }
        if (!empty($payload['attributes']) && is_array($payload['attributes'])) {
            return 'body';
        }
        $t = strtolower((string) ($payload['triggerImageType'] ?? '') . ' ' . (string) ($payload['eventType'] ?? ''));
        if (str_contains($t, 'face')) {
            return 'face';
        }
        if (str_contains($t, 'human') || str_contains($t, 'body') || str_contains($t, 'pedestrian')) {
            return 'body';
        }
        return '';
    }

    /**
     * Feed the decoder SenseStudio's own feature naming (cached by feed.php from
     * the monitor-policy API) so stored attributes carry the same key/value
     * labels the operator sees in SenseStudio. No API call on the ingest path.
     */
    private function loadLiveDictionary(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;
        $path = ($this->cfg['storage']['raw_log'] ?? '') . '.attrs.json';
        if ($path === '.attrs.json' || !is_file($path)) {
            return;
        }
        $d = json_decode((string) file_get_contents($path), true);
        if (is_array($d) && !empty($d['features'])) {
            Attributes::useLiveDictionary($d['features']);
        }
    }

    // ── internals ────────────────────────────────────────────

    private function hydrate(array $row): array
    {
        foreach (['detect_json' => 'detect', 'attributes_json' => 'attributes', 'decoded_json' => 'decoded', 'raw_json' => 'raw'] as $col => $out) {
            $row[$out] = isset($row[$col]) && $row[$col] !== null ? json_decode((string) $row[$col], true) : null;
            unset($row[$col]);
        }
        $row['images'] = $this->imageSet($row);
        return $row;
    }

    /** Absolute, viewable image URLs for an event row. */
    private function imageSet(array $row): array
    {
        return [
            'trigger'    => $this->fullUrl($row['trigger_img_url'] ?? null),
            'background' => $this->fullUrl($row['bk_image_url'] ?? null),
            'match'      => $this->fullUrl($row['match_image_url'] ?? null),
        ];
    }

    private function appendRawLog(string $json): void
    {
        $path = $this->cfg['storage']['raw_log'] ?? '';
        if ($path === '') {
            return;
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, $json . "\n", FILE_APPEND | LOCK_EX);
    }

    private function pruneIfNeeded(): void
    {
        $max = (int) ($this->cfg['storage']['max_events'] ?? 0);
        if ($max <= 0) {
            return;
        }
        // Keep only the newest $max rows: delete everything with id at or below
        // (highest id - max). ON DELETE CASCADE removes the attribute rows too.
        $maxId = (int) $this->pdo->query('SELECT MAX(id) FROM events')->fetchColumn();
        $threshold = $maxId - $max;
        if ($threshold > 0) {
            $stmt = $this->pdo->prepare('DELETE FROM events WHERE id <= :t');
            $stmt->execute(['t' => $threshold]);
        }
    }

    /**
     * Mirror the event to the legacy Firebase RTDB feed so existing consumers of
     * {base}/{stream}.json keep working during migration. Best-effort, non-fatal.
     */
    private function forwardFirebase(string $stream, array $payload): void
    {
        $base = $this->cfg['forward']['firebase_base'] ?? '';
        if ($base === '' || !function_exists('curl_init')) {
            return;
        }
        $url = $base . '/' . rawurlencode($stream) . '.json';
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'PUT',
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    /**
     * Alert for a stored event whose verdict arrived after ingest (the Claude PPE
     * check tags PpeMissing later — lib/PpeAiCheck.php). Same channels, cooldowns
     * and rules as an alert raised at ingest.
     */
    public function alertLate(int $id): void
    {
        if ($this->silent) {
            return;
        }
        $st = $this->pdo->prepare('SELECT * FROM events WHERE id = :id');
        $st->execute(['id' => $id]);
        $row = $st->fetch();
        if ($row) {
            $this->notifyIfSevere($row, json_decode((string) ($row['decoded_json'] ?? ''), true) ?: []);
        }
    }

    /**
     * Email an alert for severe detections: alertLevel ≥ 2 (High/Severe) or an
     * IsSmoking body attribute. Throttled per stream+type via a cooldown file.
     */
    private function notifyIfSevere(array $row, array $decoded): void
    {
        $mailCfg = $this->cfg['mail'] ?? [];
        // Workstream A: each channel is gated by its own config — Telegram must
        // work even when SMTP is not configured (and vice versa).
        require_once __DIR__ . '/Telegram.php';
        require_once __DIR__ . '/Alerting.php';
        $tgCfg  = $this->cfg['telegram'] ?? [];
        // Base list OR any escalation-matrix target counts as a recipient.
        $routing = $this->cfg['routing'] ?? [];
        $mailOn = !empty($mailCfg['host']) && !empty($mailCfg['username'])
            && ($mailCfg['enabled'] ?? true) !== false
            && (!empty($mailCfg['to']) || array_filter($routing))
            && (($this->cfg['alerts']['email_enabled'] ?? true) !== false);
        $tgOn   = Telegram::ready($tgCfg);
        if (!$mailOn && !$tgOn) {
            return;
        }
        require_once __DIR__ . '/DashboardMapper.php';
        // Reconstruct the classification inputs from the stored row. policy_name
        // and raw attributes matter: fire policies can match by name, strangers
        // by the Person Group -99 attribute.
        $ev  = ['trigger_image_type' => $row['trigger_image_type'] ?? '', 'event_type' => $row['event_type'] ?? '',
                'policy_name' => $row['policy_name'] ?? '', 'policy_desc' => $row['policy_desc'] ?? '',
                'alert_level' => $row['alert_level'] ?? '', 'decoded' => $decoded,
                'attributes' => isset($row['attributes_json']) && $row['attributes_json'] ? (json_decode((string) $row['attributes_json'], true) ?: []) : [],
                'raw' => isset($row['raw_json']) && $row['raw_json'] ? (json_decode((string) $row['raw_json'], true) ?: []) : []];
        $mod = DashboardMapper::modOf($ev);
        $sev = DashboardMapper::sevOf($ev, $mod);
        // Face detections are for attendance: no e-mail / Telegram alert for a recognised
        // employee — only for a stranger (no match) or a person marked Blacklist on their profile.
        $faceForce = false;
        if ($mod === 'face') {
            $fpid  = trim((string) ($row['person_id'] ?? ''));
            // Stranger only on the real marker (Person Group / targetValue -99); a face with no
            // person id but no marker is an unidentified sighting, not an alert.
            $isStr = $fpid === '-99' || DashboardMapper::isStranger($ev);
            $isBl  = $fpid !== '' && !empty(($this->personProfiles()[$fpid] ?? [])['blacklist']);
            if (!$isStr && !$isBl && empty($this->cfg['alerts']['face_all'])) {
                return;
            }
            $faceForce = true;
            if ($isBl) {
                $ev['blacklist'] = true;
                $ev['person_name'] = (string) ($row['person_name'] ?? '');
                $sev = 'critical';
            }
        }
        // A restricted-zone entry cleared by the access rules is logged, not alerted.
        if (in_array($decoded['RaVerdict'] ?? '', ['authorized', 'outside_hours'], true)) {
            return;
        }

        $alerts = $this->cfg['alerts'] ?? ['min_severity' => 'high', 'always_mods' => ['fire'], 'intr_armed' => 'always'];
        $rank = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];
        $min  = $alerts['min_severity'] ?? 'high';

        // Predefined condition rules (Alert Rules → Condition rules): a match
        // alerts in real time even below the global minimum severity / module switch.
        $cond = Alerting::matchCondition($alerts['conditions'] ?? [], $mod, $sev, (string) ($row['stream'] ?? ''),
            implode(' ', [$row['policy_name'] ?? '', $row['policy_desc'] ?? '', $row['trigger_image_type'] ?? '', DashboardMapper::titleOf($ev, $mod)]));

        $eligible = $min !== 'off';
        // Dashboard-managed switches (Alert Rules page → storage/alert_settings.json).
        $modsEnabled = $alerts['mods_enabled'] ?? null;
        if (is_array($modsEnabled) && array_key_exists($mod, $modsEnabled) && !$modsEnabled[$mod]) {
            $eligible = false;
        }
        $eligible = $eligible && (($rank[$sev] ?? 0) >= ($rank[$min] ?? 2)
            || in_array($mod, $alerts['always_mods'] ?? [], true));
        if ($faceForce && $min !== 'off') {
            $eligible = true;   // stranger / blacklisted person always alerts
        }

        // Intrusion armed-window gate (overnight-aware via DashboardMapper).
        if ($mod === 'intr' && $eligible) {
            $eligible = DashboardMapper::armedNow((string) ($alerts['intr_armed'] ?? 'always'));
        }
        if (!$eligible && $cond === null) {
            return;
        }
        if (!$eligible) {
            // Alerting only because of a condition rule → that rule's channels.
            $mailOn = $mailOn && !empty($cond['channels']['email']);
            $tgOn   = $tgOn && !empty($cond['channels']['telegram']);
            if (!$mailOn && !$tgOn) {
                return;
            }
        }

        // Cooldown: one alert per stream+trigger type per MAIL_COOLDOWN_MIN (all channels).
        $key  = preg_replace('/[^a-z0-9]+/i', '_', ($row['stream'] ?? 'x') . '-' . ($row['trigger_image_type'] ?? 'evt'));
        $gate = dirname($this->cfg['storage']['raw_log']) . '/mail_' . $key . '.lock';
        if (is_file($gate) && (time() - (int) filemtime($gate)) < max(1, (int) ($mailCfg['cooldown'] ?? 5)) * 60) {
            return;
        }
        @touch($gate);

        require_once __DIR__ . '/Mailer.php';
        require_once __DIR__ . '/EmailTemplate.php';
        $img      = $this->fullUrl($row['trigger_img_url'] ?? null);
        $sevTag   = strtoupper($sev);
        $modLabel = Alerting::modLabel($mod);
        $what     = DashboardMapper::titleOf($ev, $mod);
        $sevCol   = EmailTemplate::sevColor($sev);

        $attrRows = [];
        foreach (['Gender' => 'Gender', 'Age' => 'Age group', 'TopsType' => 'Tops', 'TopsColor' => 'Tops colour',
                  'PpeMissing' => 'Missing PPE (area rule)', 'PpeCleaning' => 'Cleaning session', 'BehType' => 'Behaviour',
                  'FkOpMissing' => 'Forklift operator PPE missing', 'FkKind' => 'Forklift-zone detection', 'RaZone' => 'Restricted zone', 'RaWho' => 'Identified as',
                  'HatsType' => 'Head cover', 'WithMask' => 'Mask', 'WithReflectiveVest' => 'Reflective vest', 'WithGlove' => 'Gloves',
                  'Smoking' => 'Smoking'] as $k => $label) {
            if (isset($decoded[$k])) {
                $attrRows[] = [$label, (string) $decoded[$k]];
            }
        }
        // POC: name the person where facial recognition matched an enrolled
        // profile (staff ID included); everyone else is Unknown Personnel.
        $pid = (string) ($row['person_id'] ?? '');
        $personRow = null;
        if ($pid !== '') {
            $pr = $this->personProfiles()[$pid] ?? null;
            $personRow = $pr
                ? ['Person', ($pr['name'] ?: 'Enrolled person')
                    . (($pr['staffId'] ?? '') !== '' ? ' · Staff ID ' . $pr['staffId'] : '')]
                : ['Person', 'Unknown personnel · tracked #' . $pid, EmailTemplate::COLORS['high']];
        }
        $loc = $this->locOf($row['stream'] ?? null, $row['device_name'] ?? null,
            $this->cfg['poc']['cam_locations'] ?? []);
        $camId  = strtoupper((string) ($row['stream'] ?: ''));
        $camL   = $loc !== '' && $loc !== '—' && strcasecmp($loc, $camId) !== 0 ? $loc . ($camId !== '' ? ' (' . $camId . ')' : '') : $camId;   // "Lobby Exit (CAM07)"
        $logDir = dirname((string) $this->cfg['storage']['raw_log']);

        // Workstream A: Telegram (photo + caption when the frame URL is public).
        if ($tgOn) {
            $text = Alerting::eventText([
                'sev' => $sev, 'mod' => $mod, 'banner' => $sevTag . ' ' . $modLabel . ' ALERT', 'title' => $what,
                'camera' => $camL . (($row['device_name'] ?? '') !== '' ? ' · ' . $row['device_name'] : ''),
                'location' => $loc, 'zone' => (string) ($row['policy_name'] ?? ''),
                'person' => $personRow ? (string) $personRow[1] : '', 'rule' => $cond !== null && !$eligible ? 'Condition · ' . $cond['name'] : '',
                'time' => self::at($row), 'url' => EmailTemplate::host() . '/',
            ]);
            $tr = Telegram::send($tgCfg, $text, $img);
            Alerting::logSend('telegram', $tr['ok'], 'alert', (string) ($row['uuid'] ?? ''), $tr['errors'] ? implode('; ', $tr['errors']) : $what, false, $logDir);
        }
        if (!$mailOn) {
            return;
        }

        $content = EmailTemplate::heading($what)
            . EmailTemplate::sub($modLabel . ' detection at ' . $camL . ' — action may be required.')
            . '<div style="margin:0 0 16px;">' . EmailTemplate::chip($sevTag . ' SEVERITY', $sevCol) . ' '
            . EmailTemplate::chip('OPEN', EmailTemplate::COLORS['low']) . '</div>'
            . EmailTemplate::image($img, 'Detection frame · ' . (string) ($row['device_name'] ?: $row['stream']))
            . EmailTemplate::rows([
                $personRow,
                ['Camera', $camL !== '' ? $camL : '—'],
                ['Location', $loc],
                ['Device', (string) ($row['device_name'] ?: '—')],
                ['Zone / Policy', (string) ($row['policy_name'] ?: '—')],
                ['Trigger type', (string) ($row['trigger_image_type'] ?: '—')],
                ['Severity', $sevTag, $sevCol],
                ['Trigger time', (string) ($row['trigger_time'] ?: '—')],
                ['Received', (string) ($row['received_at'] ?: '—')],
            ])
            . ($attrRows ? '<div style="font-family:Arial,Helvetica,sans-serif;font-size:11px;font-weight:bold;letter-spacing:1px;color:#868DA8;margin:0 0 6px;">DETECTED ATTRIBUTES</div>'
                . EmailTemplate::rows($attrRows) : '')
            . EmailTemplate::buttons([
                ['Open dashboard', EmailTemplate::host() . '/', true],
                ['Acknowledge & triage', EmailTemplate::host() . '/', false],
            ]);
        $html = EmailTemplate::shell(
            $sevTag . ' ' . $modLabel . ' — ' . $what,
            $modLabel . ' ALERT · ' . $sevTag,
            $sevCol,
            $content
        );

        // Escalation-matrix routing: severity adds the configured targets
        // (Settings → Notifications) on top of the base recipients.
        $to = (array) ($mailCfg['to'] ?? []);
        if ($sev === 'critical') {
            $to = array_merge($to, $routing['tmforce'] ?? [], $routing['soc'] ?? [], $routing['admin'] ?? []);
        } elseif ($sev === 'high') {
            $to = array_merge($to, $routing['soc'] ?? []);
        } elseif ($sev === 'medium') {
            $to = array_merge($to, $routing['supervisor'] ?? []);
        }
        $to = Mailer::parseList($to, 100);
        if (!$to) {
            return;   // severity added no matrix target and the base list is empty
        }

        try {
            $sentOk = (new Mailer($mailCfg))->send('[Kian Joo VisionAI] ' . $sevTag . ' ' . $modLabel . ' — ' . $what . ' @ ' . ($camL !== '' ? $camL : (string) ($row['device_name'] ?? '')), $html, $to);
            Alerting::logSend('email', $sentOk, 'alert', (string) ($row['uuid'] ?? ''), $what, false, $logDir);
        } catch (Throwable $e) {
            error_log('[mailer] ' . $e->getMessage());
        }
    }

    /**
     * Forward the raw event to the Weststar AI SenseTime middleware so it can run
     * LLM review + power the dashboard's AI analytics. Best-effort, non-fatal.
     */
    private function forwardWestarAI(array $payload): void
    {
        $base = $this->cfg['ai']['base'] ?? '';
        if ($base === '' || empty($this->cfg['ai']['forward']) || !function_exists('curl_init')) {
            return;
        }
        // Detections can arrive dozens per minute; the middleware is small.
        // Cap the rate and stop entirely for 10 minutes after a failure.
        require_once __DIR__ . '/Upstream.php';
        $dir = dirname((string) ($this->cfg['storage']['raw_log'] ?? (__DIR__ . '/../storage/x')));
        if (!Upstream::allow('westar_forward', $dir, 12)) {
            return;
        }
        $ch = curl_init($base . '/events');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err !== '' || $code === 0 || $code >= 500) {
            Upstream::failed('westar_forward', $dir);
        } else {
            Upstream::ok('westar_forward', $dir);
        }
    }

    private function str(array $a, string $key): ?string
    {
        if (!array_key_exists($key, $a) || $a[$key] === null) {
            return null;
        }
        return is_scalar($a[$key]) ? (string) $a[$key] : json_encode($a[$key], JSON_UNESCAPED_SLASHES);
    }
}
