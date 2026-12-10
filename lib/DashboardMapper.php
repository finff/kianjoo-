<?php
/**
 * Maps a hydrated SenseTime event (from EventStore) into the shapes the
 * Kian Joo VisionAI consumes:
 *   - incident  {id, mod, sev, camera, zone, title, ts, status, image, conf}
 *   - camera    {id, name, zone, mod, res, fps, scene, boxes[]}
 *
 * `mod` buckets a detection into the dashboard's four detection modules
 * (fire / ppe / intr / face / forklift);`sev` maps SenseTime alertLevel to severity.
 */

declare(strict_types=1);

require_once __DIR__ . '/Text.php';

final class DashboardMapper
{
    // Reference frame the SenseTime detect bbox is expressed in (px).
    private const FRAME_W = 2560;
    private const FRAME_H = 1440;

    private const SEV_RANK = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

    public static function incident(array $e): array
    {
        $mod = self::modOf($e);
        if ($mod === 'face' && self::isBlacklisted((string) ($e['person_id'] ?? ''))) {
            $e['blacklist'] = true;   // title + severity below
        }
        $sev = self::sevOf($e, $mod);
        $custom = self::isCustom($e);
        // Face module: only a stranger / blacklisted person is an alert. A known employee is an
        // attendance sighting ("staff face detection"); an unidentified face without the stranger
        // marker is a plain sighting. Neither is an incident (see isQuietFace).
        $quiet      = !$custom && self::isQuietFace($e, $mod);
        $attendance = $quiet && trim((string) ($e['person_id'] ?? '')) !== '';
        if ($custom) {
            // Custom detection (lib/CustomDetect.php): the case severity is authoritative —
            // no module escalation / zone de-escalation triggered by the case name.
            $sev = ['0' => 'low', '1' => 'medium', '2' => 'high', '3' => 'critical'][(string) ($e['alert_level'] ?? '')] ?? 'high';
        }
        // Operator escalation/de-escalation wins over the computed severity.
        if (!empty($e['severity_override']) && isset(self::SEV_RANK[$e['severity_override']])) {
            $sev = (string) $e['severity_override'];
        }
        $status = in_array($e['status'] ?? '', ['open', 'ack', 'resolved'], true) ? $e['status'] : 'open';
        $tsOf = static fn ($v) => !empty($v) ? ((strtotime((string) $v) ?: 0) * 1000 ?: null) : null;
        return [
            'id'       => $e['uuid'] ?: (string) ($e['id'] ?? ''),
            'mod'      => $mod,
            'sev'      => $sev,
            'camera'   => strtoupper((string) ($e['stream'] ?: ($e['device_serial'] ?? 'CAM'))),
            // SenseStudio may return Chinese names — the dashboard is English-only.
            'zone'     => Text::latin($e['policy_name'] ?: ($e['device_name'] ?: ''), 'Zone'),
            'title'    => $custom ? self::customTitle($e)
                : ($attendance && trim((string) ($e['person_name'] ?? '')) !== ''
                    ? Text::latin((string) $e['person_name'], '') . ' — staff face detection'
                    : self::titleOf($e, $mod)),
            'ts'       => self::tsOf($e),
            'status'   => $status,
            'assignee' => $e['assignee'] ?: 'Unassigned',
            'image'    => $e['images']['trigger'] ?? null,
            // Face events carry three frames: the trigger crop, the full scene
            // behind it, and the enrolled profile photo it matched against.
            'imageBk'    => $e['images']['background'] ?? null,
            'imageMatch' => $e['images']['match'] ?? null,
            // Target bounding box (px) from the SenseTime / Vision AI `detect` record — measured in
            // the full scene frame (images.background), not the trigger crop. Null when absent.
            'box'        => self::detectPx($e),
            'person'     => Text::latin($e['person_name'] ?? '', ''),
            'personId'   => (string) ($e['person_id'] ?? ''),
            'similarity' => (string) ($e['similarity'] ?? ''),
            'conf'     => self::personConf($e),
            // full detail for the event modal
            'device'     => Text::latin($e['device_name'] ?? '', ''),
            'serial'     => $e['device_serial'] ?: '',
            'feed'       => (string) ($e['feed_kind'] ?? ''),   // face | body | ''
            'policy'     => Text::latin($e['policy_name'] ?? '', ''),
            'policyDesc' => Text::latin($e['policy_desc'] ?? '', ''),
            'triggerType'=> $e['trigger_image_type'] ?: '',
            'eventType'  => $e['event_type'] ?: '',
            'alertLevel' => (string) ($e['alert_level'] ?? ''),
            'triggerTime'=> $e['trigger_time'] ?: '',
            'detectedAt' => ($e['trigger_at'] ?? '') ?: ($e['received_at'] ?: ''),
            'received'   => $e['received_at'] ?: '',
            'ackedAt'    => $e['acked_at'] ?? null,
            'decoded'    => self::normalizeDecoded(is_array($e['decoded'] ?? null) ? $e['decoded'] : []) + ($custom ? self::customDecoded($e) : []),
            // incident-ticket lifecycle (SLA / elapsed / history live off these)
            'ticket'     => $e['ticket_no'] ?? null,
            'ticketedTs' => $tsOf($e['ticketed_at'] ?? null),
            'ackedTs'    => $tsOf($e['acked_at'] ?? null),
            'resolvedTs' => $tsOf($e['resolved_at'] ?? null),
            // Workstream A: unattended-alert escalation (lib/Escalation.php)
            'escLevel'   => (int) ($e['esc_level'] ?? 0),
            'escTs'      => $tsOf($e['esc_at'] ?? null),
            'escMin'     => isset($e['esc_min']) ? (int) $e['esc_min'] : null,
            // Incident episode (lib/IncidentGroups.php): groupId = the episode's first event id;
            // groupCount / groupLastTs are kept on that leader row only.
            'eventId'     => isset($e['id']) ? (int) $e['id'] : null,
            'relayOnly'   => !empty($e['relay_only']),
            'groupId'     => !empty($e['group_id']) ? (int) $e['group_id'] : null,
            'groupCount'  => !empty($e['group_count']) ? (int) $e['group_count'] : null,
            'groupLastTs' => $tsOf($e['group_last_at'] ?? null),
            // Known-employee face match: an attendance sighting, not an incident (UI shows a neutral chip).
            'attendance'  => $attendance,
            'sighting'    => $quiet,   // any non-alert face event (staff or unidentified, no stranger marker)
        ];
    }

    /** One camera tile from the latest event of a stream. */
    public static function camera(array $e): array
    {
        $mod = self::modOf($e);
        $sev = self::sevOf($e, $mod);
        $img = $e['images']['trigger'] ?? null;
        $scene = $img
            ? "url('" . $img . "') center/cover no-repeat"
            : 'linear-gradient(160deg,#0e1119,#151824 55%,#0a0d14)';

        $box = self::boxOf($e, $sev);
        return [
            'id'     => strtoupper((string) ($e['stream'] ?: ($e['device_serial'] ?? 'CAM'))),
            'stream' => (string) ($e['stream'] ?: ''),
            'serial' => (string) ($e['device_serial'] ?: ''),
            'name'  => Text::latin($e['device_name'] ?? '', (string) ($e['stream'] ?: 'Camera')),
            'zone'  => Text::latin($e['policy_name'] ?? '', 'Zone'),
            'mod'   => $mod,
            'res'   => '1440p',
            'fps'   => 25,
            'scene' => $scene,
            'img'   => $img,
            'boxes' => $box ? [$box] : [],
        ];
    }

    // ── classification ───────────────────────────────────────

    private const INTR_RE = '/roi|intrusion|intrude|crossline|cross|tripwire|perimeter|region|area|breach|loiter|tailgat/';

    /**
     * True only when the policy / trigger type itself is a boundary or zone
     * detection — not modOf()'s fallback, which also calls an attribute-less
     * event 'intr'. Restricted-zone checks key on this.
     */
    public static function isIntrusionPolicy(array $e): bool
    {
        $t = strtolower(($e['trigger_image_type'] ?? '') . ' ' . ($e['event_type'] ?? '') . ' '
            . ($e['policy_name'] ?? '') . ' ' . ($e['policy_desc'] ?? ''));
        return !preg_match('/fire|smoke|flame|thermal|ppe|helmet|hardhat|hard.?hat|vest|glove|safety/', $t)
            && (bool) preg_match(self::INTR_RE, $t);
    }

    public static function modOf(array $e): string
    {
        // policy_name included so a SenseStudio policy named e.g. "TMLabFire"
        // buckets correctly even when the model's type string is opaque.
        $t = strtolower(
            ($e['trigger_image_type'] ?? '') . ' ' .
            ($e['event_type'] ?? '') . ' ' .
            ($e['policy_name'] ?? '') . ' ' .
            ($e['policy_desc'] ?? '')
        );
        $dec = $e['decoded'] ?? [];

        // Module is driven by the policy / trigger type (what SenseStudio was
        // configured to detect), not by incidental body attributes — otherwise
        // every person without a vest would look like a PPE violation.
        if (preg_match('/fire|smoke|flame|thermal/', $t)) {
            return 'fire';
        }
        // Smoking is a specific detected behaviour → surface on Fire & Smoke.
        if (($dec['Smoking'] ?? '') === 'IsSmoking') {
            return 'fire';
        }
        // Workstream C: a behaviour algorithm (fight / fall / cleaning /
        // loitering) tagged at ingest by lib/Behaviour.php.
        if (!empty($dec['BehKind'])) {
            return 'behaviour';
        }
        // A forklift-zone verdict (lib/Forklift.php) or a forklift policy.
        if (!empty($dec['FkVerdict']) || preg_match('/forklift|fork.?lift/', $t)) {
            return 'forklift';
        }
        // A person missing PPE required at their location (Settings → PPE
        // Area Rules) is a PPE incident whatever feed delivered it.
        if (!empty($dec['PpeMissing'])) {
            return 'ppe';
        }
        if (preg_match('/ppe|helmet|hardhat|hard.?hat|vest|glove|mask.?policy|safety/', $t)) {
            return 'ppe';
        }
        if (preg_match(self::INTR_RE, $t)) {
            return 'intr';
        }
        if (preg_match('/face|stranger/', $t) || self::isStranger($e)) {
            return 'face';
        }
        // Structural/body-attribute event with no intrusion context.
        return $dec ? 'face' : 'intr';
    }

    /**
     * SenseStudio face-monitor pushes tag strangers with Person Group -99
     * (§5.2.4.1). Also honour an explicit "stranger" event/policy type.
     */
    public static function isStranger(array $e): bool
    {
        foreach (($e['attributes'] ?? []) as $a) {
            if ((string) ($a['key'] ?? '') === '0' && (string) ($a['value'] ?? '') === '-99') {
                return true;
            }
        }
        // Live pushes carry the marker in triggerTargets (person group -99 =
        // stranger library), not in the decoded attribute list.
        $raw = is_array($e['raw'] ?? null) ? $e['raw'] : [];
        foreach (($raw['triggerTargets'] ?? []) as $t) {
            if ((string) ($t['targetValue'] ?? '') === '-99') {
                return true;
            }
        }
        return stripos(($e['event_type'] ?? '') . ($e['policy_name'] ?? ''), 'stranger') !== false;
    }

    /** Person ids (incl. SenseStudio / Vision AI uid aliases) whose profile is marked Blacklist. */
    private static ?array $blacklist = null;

    /** Loaded by EventStore::personProfiles() / EventStore::primeBlacklist(). */
    public static function setBlacklist(array $ids): void
    {
        self::$blacklist = array_fill_keys(array_map('strval', array_filter($ids, static fn ($v) => (string) $v !== '')), true);
    }

    public static function blacklistLoaded(): bool
    {
        return self::$blacklist !== null;
    }

    public static function isBlacklisted(string $personId): bool
    {
        $personId = trim($personId);
        return $personId !== '' && isset((self::$blacklist ?? [])[$personId]);
    }

    /**
     * Site rule: a face match of a KNOWN employee is attendance, never an alert —
     * no open incident, KPI, escalation, e-mail / Telegram or review item.
     * Known = recognised against the face library (person id present), not a
     * stranger (Person Group -99) and not marked Blacklist on the profile.
     * Only module 'face' — a face event re-tagged as PPE (PpeMissing) stays a PPE alert.
     */
    public static function isAttendanceFace(array $e, ?string $mod = null): bool
    {
        return trim((string) ($e['person_id'] ?? '')) !== '' && self::isQuietFace($e, $mod);
    }

    /**
     * Face-module event that is NOT an alert: no stranger marker (Person Group / targetValue
     * -99, or an explicit "stranger" event / policy) and not a blacklisted person. A missing
     * person id alone does not make a stranger — that is an unidentified face sighting.
     */
    public static function isQuietFace(array $e, ?string $mod = null): bool
    {
        $pid = trim((string) ($e['person_id'] ?? ''));
        if ($pid === '-99' || ($mod ?? self::modOf($e)) !== 'face') {
            return false;
        }
        return !self::isStranger($e) && empty($e['blacklist']) && !self::isBlacklisted($pid);
    }

    /**
     * Is a module "armed" right now for a window spec like "22:00-06:00"?
     * "always"/'' → true, "off" → false. Overnight spans wrap midnight.
     */
    public static function armedNow(string $window): bool
    {
        $window = strtolower(trim($window));
        if ($window === '' || $window === 'always') {
            return true;
        }
        if ($window === 'off') {
            return false;
        }
        if (!preg_match('/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $window, $m)) {
            return true; // unparseable → fail open
        }
        $now   = (int) date('G') * 60 + (int) date('i');
        $start = (int) $m[1] * 60 + (int) $m[2];
        $end   = (int) $m[3] * 60 + (int) $m[4];
        return $start <= $end
            ? ($now >= $start && $now < $end)
            : ($now >= $start || $now < $end);   // overnight window, e.g. 22:00-06:00
    }

    public static function sevOf(array $e, string $mod): string
    {
        // Base severity is the policy's configured alertLevel (0 Low … 3 Severe).
        $map = ['0' => 'low', '1' => 'medium', '2' => 'high', '3' => 'critical'];
        $sev = $map[(string) ($e['alert_level'] ?? '')] ?? 'low';

        // Only a specific detected hazard escalates beyond the configured level.
        $dec = $e['decoded'] ?? [];
        if (($dec['Smoking'] ?? '') === 'IsSmoking') {
            $sev = self::maxSev($sev, 'high');
        }
        // Real smoke/flame from the fire X-model is never a "low" event.
        if ($mod === 'fire' && ($dec['Smoking'] ?? '') !== 'IsSmoking') {
            $sev = self::maxSev($sev, 'high');
        }
        if (self::isStranger($e)) {
            $sev = self::maxSev($sev, 'high');
        }
        // Missing PPE in an area that requires it is a safety violation.
        if (!empty($dec['PpeMissing'])) {
            $sev = self::maxSev($sev, 'high');
        }
        // Restricted zone verdict: confirmed unauthorized entry is High, an
        // unverifiable one Medium (for review), a cleared one Low.
        $ra = (string) ($dec['RaVerdict'] ?? '');
        if ($ra === 'violation') {
            $sev = self::maxSev($sev, 'high');
        } elseif ($ra === 'review') {
            $sev = self::maxSev($sev, 'medium');
        } elseif ($ra === 'authorized' || $ra === 'outside_hours') {
            $sev = 'low';
        }
        // Forklift zone verdict: a violation is High; logged / cleared Low.
        $fk = (string) ($dec['FkVerdict'] ?? '');
        if ($fk === 'violation') {
            $sev = self::maxSev($sev, 'high');
        } elseif ($fk === 'logged' || $fk === 'cleared') {
            $sev = 'low';
        }
        // Workstream C: fighting is Critical, a fall High, a loitering
        // algorithm Medium; cleaning activity is evidence (Low).
        if ($mod === 'behaviour') {
            $beh = (string) ($dec['BehType'] ?? '');
            if ($beh === 'fight') {
                $sev = 'critical';
            } elseif ($beh === 'fall') {
                $sev = self::maxSev($sev, 'high');
            } elseif (($dec['BehKind'] ?? '') === 'loiter') {
                $sev = self::maxSev($sev, 'medium');
            } elseif (($dec['BehKind'] ?? '') === 'cleaning') {
                $sev = 'low';
            }
        }
        // Face recognition (attendance sightings, matches, strangers) is always Low,
        // whatever alertLevel the Vision AI / SenseStudio policy carries. Events
        // re-tagged to another module (e.g. PpeMissing → ppe) keep their own rules;
        // an operator's severity_override still wins in incident().
        if ($mod === 'face') {
            // …except a person marked Blacklist on their profile (critical e-mail too).
            return !empty($e['blacklist']) ? 'critical' : 'low';
        }
        return $sev;
    }

    /** Backfill display fixes for maps decoded before dictionary updates (e.g. Gender 99/2 → Unknown). */
    private static function normalizeDecoded(array $dec): array
    {
        if (isset($dec['Gender']) && !in_array($dec['Gender'], ['Male', 'Female'], true)) {
            $dec['Gender'] = 'Unknown';
        }
        // Attribute names/values can arrive Chinese from a Cn-only policy.
        $out = [];
        foreach ($dec as $k => $v) {
            $key = Text::latin((string) $k, (string) $k);
            $out[$key] = is_string($v) ? Text::latin($v, $v) : $v;
        }
        return $out;
    }

    public static function titleOf(array $e, string $mod): string
    {
        // A SenseStudio person-group match names the person — lead with that.
        $matched = Text::latin((string) ($e['person_name'] ?? ''), '');
        if (!empty($e['blacklist']) && $mod === 'face') {
            return 'BLACKLISTED person detected — ' . ($matched !== '' ? $matched : 'person');
        }
        if ($matched !== '' && $mod === 'face') {
            return 'Face match — ' . $matched;
        }

        $dec = $e['decoded'] ?? [];
        $gender = $dec['Gender'] ?? null;
        $age    = $dec['Age'] ?? null;
        // Only Male/Female are identifying; 99/2/"Unknown"/blank read as a plain "person".
        $genderLabel = in_array($gender, ['Male', 'Female'], true) ? $gender : 'person';
        $person = trim(($age ? $age . ' ' : '') . $genderLabel);

        if ($mod === 'fire') {
            return ($dec['Smoking'] ?? '') === 'IsSmoking'
                ? 'Smoking detected — ' . $person
                : 'Smoke / flame detected';
        }
        if ($mod === 'face' && self::isStranger($e)) {
            return 'Stranger detected — ' . $person . ' (no watchlist match)';
        }
        if ($mod === 'behaviour') {
            $at = Text::latin((string) (($e['device_name'] ?? '') ?: strtoupper((string) ($e['stream'] ?? ''))), 'camera');
            return [
                'fight'  => 'Abnormal: fighting / altercation — ' . $at,
                'fall'   => 'Abnormal: person fall — ' . $at,
            ][(string) ($dec['BehType'] ?? '')] ?? ([
                'cleaning' => 'Cleaning activity detected — ' . $at,
                'loiter'   => 'Chit-chat / loitering — ' . $at,
            ][(string) ($dec['BehKind'] ?? '')] ?? 'Behaviour event — ' . $at);
        }
        if ($mod === 'forklift') {
            $cam  = strtoupper((string) (($e['stream'] ?? '') ?: (($e['device_serial'] ?? '') ?: 'camera')));
            $zone = (string) (($dec['FkZone'] ?? '') ?: $cam);
            // Workstream B: pedestrian in a forklift-only zone / operator PPE.
            $fkKind = (string) ($dec['FkKind'] ?? '');
            if ($fkKind === 'pedestrian') {
                return (($dec['FkVerdict'] ?? '') === 'violation' ? 'Pedestrian in forklift-only zone — ' : 'Pedestrian logged — ') . $zone;
            }
            if (!empty($dec['FkOpMissing']) && ($dec['FkVerdict'] ?? '') !== 'cleared') {
                return 'Driving forklift without PPE — no ' . $dec['FkOpMissing'] . ' · ' . $zone;
            }
            if ($fkKind === 'operator') {
                return 'Forklift operator — ' . $zone;
            }
            if (($dec['FkVerdict'] ?? '') === 'violation') {
                return (($dec['FkRule'] ?? '') === 'restricted' ? 'Forklift outside permitted hours — ' : 'Forklift in prohibited zone — ') . $zone;
            }
            return 'Forklift detected — ' . $zone;
        }
        $ra = (string) ($dec['RaVerdict'] ?? '');
        if ($mod === 'intr' && $ra !== '') {
            $zone = (string) ($dec['RaZone'] ?? 'restricted zone');
            $who  = (string) ($dec['RaWho'] ?? 'unidentified person');
            return [
                'violation'     => 'Unauthorized entry — ' . $zone . ' (' . $who . ')',
                'review'        => 'Restricted area entry — needs review · ' . $zone . ' (' . $who . ')',
                'authorized'    => 'Authorized entry — ' . $zone . ' (' . $who . ')',
                'outside_hours' => 'Entry outside restricted hours — ' . $zone,
            ][$ra] ?? ('Restricted area entry — ' . $zone);
        }
        if ($mod === 'ppe' && !empty($dec['PpeMissing'])) {
            if (!empty($dec['PpeCleaning'])) {
                return 'PPE violation during cleaning — no ' . $dec['PpeMissing'] . ' · ' . $dec['PpeCleaning'] . ' (' . $person . ')';
            }
            return 'PPE violation — no ' . $dec['PpeMissing'] . ' (' . $person . ')';
        }
        if ($mod === 'ppe') {
            $missing = [];
            if (($dec['WithReflectiveVest'] ?? '') === 'NoReflectiveVest') {
                $missing[] = 'vest';
            }
            if (($dec['HatsType'] ?? '') === 'NoHat') {
                $missing[] = 'helmet';
            }
            return 'PPE violation' . ($missing ? ' — no ' . implode(', ', $missing) : '') . ' (' . $person . ')';
        }

        $base = $mod === 'intr'
            ? 'Intrusion — ' . $person . ' in monitored zone'
            : 'Body attribute — ' . $person;

        $bits = [];
        if (($dec['TopsType'] ?? '')) {
            $bits[] = strtolower((string) $dec['TopsType']);
        }
        if (($dec['WithMask'] ?? '') === 'WithMask') {
            $bits[] = 'masked';
        }
        return $bits ? $base . ' · ' . implode(' · ', $bits) : $base;
    }

    /** Detection time (ms): events.trigger_at (normalised trigger time, see EventStore::detectedAt), else the raw trigger / receive time. */
    private static function tsOf(array $e): int
    {
        $ta = (string) ($e['trigger_at'] ?? '');
        if ($ta !== '' && ($ts = strtotime($ta))) {
            return $ts * 1000;
        }
        $t = (string) ($e['trigger_time'] ?? '');
        if ($t !== '') {
            $ts = strtotime(preg_replace('/\.\d+$/', '', $t) ?: $t);
            if ($ts) {
                return $ts * 1000;
            }
        }
        $ts = strtotime((string) ($e['received_at'] ?? '')) ?: time();
        return $ts * 1000;
    }

    private static function personConf(array $e): ?float
    {
        foreach (($e['attributes'] ?? []) as $a) {
            if (($a['key'] ?? '') === '-1' && isset($a['conf'])) {
                return round((float) $a['conf'], 2);
            }
        }
        return null;
    }

    /**
     * The event's `detect` box as pixel {x, y, w, h} in the scene (background) image.
     * Vision AI eventSearch sends {left, top, width, height}; SenseStudio push sends
     * {left, top, right, bottom}. The client normalises against the scene image's natural size.
     */
    public static function detectPx(array $e): ?array
    {
        $d = $e['detect'] ?? null;
        if (!is_array($d) || !isset($d['left'], $d['top'])) {
            return null;
        }
        $l = (float) $d['left'];
        $t = (float) $d['top'];
        if (isset($d['width'], $d['height'])) {
            $w = (float) $d['width'];
            $h = (float) $d['height'];
        } elseif (isset($d['right'], $d['bottom'])) {
            $w = (float) $d['right'] - $l;
            $h = (float) $d['bottom'] - $t;
        } else {
            return null;
        }
        if ($l < 0 || $t < 0 || $w <= 0 || $h <= 0) {
            return null;
        }
        return ['x' => (int) round($l), 'y' => (int) round($t), 'w' => (int) round($w), 'h' => (int) round($h), 'ref' => 'scene'];
    }

    private static function boxOf(array $e, string $sev): ?array
    {
        $d = $e['detect'] ?? null;
        if (!is_array($d)) {
            return null;
        }
        $l = (float) ($d['left'] ?? 0);
        $t = (float) ($d['top'] ?? 0);
        $r = (float) ($d['right'] ?? 0);
        $b = (float) ($d['bottom'] ?? 0);
        if ($r <= $l || $b <= $t) {
            return null;
        }
        $left = max(0, min(100, $l / self::FRAME_W * 100));
        $top  = max(0, min(100, $t / self::FRAME_H * 100));
        $w    = max(1, min(100 - $left, ($r - $l) / self::FRAME_W * 100));
        $h    = max(1, min(100 - $top, ($b - $t) / self::FRAME_H * 100));

        $conf  = self::personConf($e);
        $label = 'PERSON' . ($conf !== null ? ' ' . number_format($conf, 2) : '');

        return [
            'top'   => round($top, 1) . '%',
            'left'  => round($left, 1) . '%',
            'w'     => round($w, 1) . '%',
            'h'     => round($h, 1) . '%',
            'sev'   => $sev,
            'label' => $label,
            // Event time (ms) so the client can expire boxes that no longer
            // reflect where the target is.
            'ts'    => self::tsOf($e),
        ];
    }

    // ── custom detection (lib/CustomDetect.php) ──────────────

    /** An event stored by a Claude custom-detection case (msgSource customDetect). */
    public static function isCustom(array $e): bool
    {
        return ($e['msg_source'] ?? '') === 'customDetect';
    }

    /** Title = the operator's case name, at the camera. */
    private static function customTitle(array $e): string
    {
        $name = Text::latin((string) ($e['policy_name'] ?? ''), 'Custom detection');
        $at   = Text::latin((string) (($e['device_name'] ?? '') ?: strtoupper((string) ($e['stream'] ?? ''))), 'camera');
        return $name . ' — ' . $at;
    }

    /** The AI verdict (kept in raw_json.customDetect) as modal detail rows. */
    private static function customDecoded(array $e): array
    {
        $cd = is_array($e['raw']['customDetect'] ?? null) ? $e['raw']['customDetect'] : [];
        if (!$cd) {
            return [];
        }
        $out = ['AI detection' => 'AI vision (custom detection)'];
        if (isset($cd['confidence']) && is_numeric($cd['confidence'])) {
            $out['AI confidence'] = round((float) $cd['confidence'] * 100) . '%';
        }
        if (!empty($cd['reason'])) {
            $out['AI reason'] = (string) $cd['reason'];
        }
        $labels = is_array($cd['param_labels'] ?? null) ? $cd['param_labels'] : [];
        foreach ((is_array($cd['params'] ?? null) ? $cd['params'] : []) as $k => $v) {
            $out[(string) ($labels[$k] ?? $k)] = is_bool($v) ? ($v ? 'Yes' : 'No') : (is_scalar($v) ? (string) $v : json_encode($v));
        }
        return $out;
    }

    /** Public box accessor so the feed can add boxes from additional events. */
    public static function boxFor(array $e): ?array
    {
        $mod = self::modOf($e);
        return self::boxOf($e, self::sevOf($e, $mod));
    }

    private static function maxSev(string $a, string $b): string
    {
        return (self::SEV_RANK[$a] ?? 0) >= (self::SEV_RANK[$b] ?? 0) ? $a : $b;
    }
}
