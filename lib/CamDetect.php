<?php
/**
 * Per-camera detection switches (Settings → Cameras & RTSP → Detections per camera).
 *
 * app_settings `cam_detect`: {camKey → {face, ppe, forklift, behaviour, intr, fire, cleaning}}
 * — a module set to false is off for that camera; a camera / module left out is on.
 * camKey is the camera's canonical (VAI serial) key, e.g. "cam06"; its live-video label
 * ("hcpkjcam6") resolves through $config['ppe']['aliases'], so either key matches.
 *
 * "Off" = the detection is still stored (audit trail, attendance, movement) but:
 *  - tagged decoded.CamOff = <module> and stored resolved, never escalated;
 *  - raises no alert, e-mail, Telegram, review item, webhook, ticket or incident episode;
 *  - writes no module record (ppe_checks / forklift_events / restricted / behaviour rows);
 *  - is hidden from incident / detection lists, KPIs and the daily report (VISIBLE_SQL).
 * Face sightings keep counting for attendance and movement (those read person_id rows
 * directly and ignore CamOff). PPE items are per camera in ppe_cams (an item not listed is
 * not required there); cam_detect.ppe = false skips the PPE check at that camera entirely.
 */

declare(strict_types=1);

final class CamDetect
{
    public const MODULES = [
        'face'      => 'Face recognition',
        'ppe'       => 'PPE',
        'forklift'  => 'Forklift',
        'behaviour' => 'Behaviour',
        'intr'      => 'Restricted area / intrusion',
        'fire'      => 'Fire & smoke',
        'cleaning'  => 'Cleaning',
    ];

    /** SQL condition: events not suppressed by a per-camera switch (decoded_json is written compact). */
    public const VISIBLE_SQL = "(decoded_json IS NULL OR decoded_json NOT LIKE '%\"CamOff\":%')";

    public static function key(string $stream): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $stream));
    }

    /** Sanitized map for app_settings: only cameras with at least one module off are kept. */
    public static function sanitize($in): array
    {
        $out = [];
        if (!is_array($in)) {
            return $out;
        }
        foreach (array_slice($in, 0, 300, true) as $k => $mods) {
            $k = self::key(substr((string) $k, 0, 64));
            if ($k === '' || !is_array($mods)) {
                continue;
            }
            $row = [];
            foreach (array_keys(self::MODULES) as $m) {
                $row[$m] = array_key_exists($m, $mods) ? filter_var($mods[$m], FILTER_VALIDATE_BOOLEAN) : true;
            }
            if (in_array(false, $row, true)) {
                $out[$k] = $row;
            }
        }
        return $out;
    }

    /** Module → on, for a camera (direct key first, then its alias). */
    public static function rule(array $config, ?string $stream): array
    {
        $all = array_fill_keys(array_keys(self::MODULES), true);
        $map = (array) ($config['cam_detect'] ?? []);
        $k   = self::key((string) $stream);
        if (!$map || $k === '') {
            return $all;
        }
        $r = $map[$k] ?? null;
        if ($r === null && ($a = (string) (($config['ppe']['aliases'] ?? [])[$k] ?? '')) !== '') {
            $r = $map[$a] ?? null;
        }
        if (!is_array($r)) {
            return $all;
        }
        foreach ($all as $m => $_) {
            $all[$m] = !array_key_exists($m, $r) || (bool) $r[$m];
        }
        return $all;
    }

    public static function on(array $config, ?string $stream, string $mod): bool
    {
        return self::rule($config, $stream)[$mod] ?? true;
    }

    /**
     * Switch module of an event: DashboardMapper::modOf, with cleaning (a behaviour kind)
     * split out. $e: trigger_image_type, event_type, policy_name, policy_desc, decoded (+ attributes).
     */
    public static function moduleOf(array $e): string
    {
        require_once __DIR__ . '/DashboardMapper.php';
        $mod = DashboardMapper::modOf($e);
        if ($mod === 'behaviour' && (string) (($e['decoded'] ?? [])['BehKind'] ?? '') === 'cleaning') {
            return 'cleaning';
        }
        return $mod;
    }

    /** True when the event row carries a suppression tag. */
    public static function isOff(array $e): bool
    {
        if (is_array($e['decoded'] ?? null)) {
            return ($e['decoded']['CamOff'] ?? '') !== '';
        }
        return isset($e['decoded_json']) && str_contains((string) $e['decoded_json'], '"CamOff":');
    }

    /**
     * Detections suppressed today, per camera key and module: {cam → {mod → n}}.
     */
    public static function todayCounts(PDO $pdo): array
    {
        $out = [];
        try {
            $st = $pdo->prepare("SELECT stream, decoded_json FROM events WHERE trigger_at >= :f AND decoded_json LIKE '%\"CamOff\":%' LIMIT 20000");
            $st->execute(['f' => date('Y-m-d 00:00:00')]);
            foreach ($st->fetchAll() as $r) {
                $m = (string) ((json_decode((string) $r['decoded_json'], true) ?: [])['CamOff'] ?? '');
                $k = self::key((string) $r['stream']);
                if ($m !== '' && $k !== '') {
                    $out[$k][$m] = ($out[$k][$m] ?? 0) + 1;
                }
            }
        } catch (Throwable $e) {
            error_log('[cam-detect] counts: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Re-apply the current switches to today's open / acknowledged detections: each one
     * whose module is off at its camera (or a PPE violation whose missing items are no
     * longer required there) is tagged CamOff and resolved, with a history entry.
     * $dry = count only. Custom detections are never touched.
     *
     * @return array{matched:int, resolved:int, byCam:array<string,array<string,int>>}
     */
    public static function apply(PDO $pdo, array $config, EventStore $store, bool $dry, string $actor): array
    {
        require_once __DIR__ . '/Ppe.php';
        $out = ['matched' => 0, 'resolved' => 0, 'byCam' => []];
        $st = $pdo->prepare("SELECT id, uuid, stream, device_serial, policy_name, policy_desc, trigger_image_type, event_type,
                    msg_source, decoded_json, attributes_json, status, trigger_at, received_at
               FROM events WHERE trigger_at >= :f AND COALESCE(NULLIF(status, ''), 'open') <> 'resolved' ORDER BY id LIMIT 5000");
        $st->execute(['f' => date('Y-m-d 00:00:00')]);
        // Status only (no acked_at / resolved_at): not an operator response, so response-time KPIs ignore it.
        $upd = $pdo->prepare("UPDATE events SET status = 'resolved', decoded_json = :j WHERE id = :id");
        foreach ($st->fetchAll() as $r) {
            if (($r['msg_source'] ?? '') === 'customDetect') {
                continue;
            }
            $dec = json_decode((string) ($r['decoded_json'] ?? ''), true) ?: [];
            if (($dec['CamOff'] ?? '') !== '') {
                continue;
            }
            $stream = (string) (($r['stream'] ?? '') ?: ($r['device_serial'] ?? ''));
            $mod = self::moduleOf($r + ['decoded' => $dec, 'attributes' => json_decode((string) ($r['attributes_json'] ?? ''), true) ?: []]);
            $why = null;
            if (!self::on($config, $stream, $mod)) {
                $why = (self::MODULES[$mod] ?? $mod) . ' detections are switched off for this camera';
            } elseif ($mod === 'ppe' && ($dec['PpeMissing'] ?? '') !== '' && empty($dec['FkVerdict'])) {
                // PPE item switched off here: none of the items reported missing is still required.
                $req  = Ppe::requirement(Ppe::pointOf($config, $stream), strtotime(EventStore::at($r)) ?: time(), $config, $stream)['items'];
                $req  = array_values(array_unique(array_merge($req, Ppe::customItems(Ppe::policyText($r)))));
                $miss = array_map('trim', explode(',', (string) $dec['PpeMissing']));
                $still = array_filter($req, static fn ($i) => in_array(Ppe::missingText([$i]), $miss, true));
                if (!$still) {
                    $why = 'PPE item(s) ' . $dec['PpeMissing'] . ' no longer required at this camera';
                }
            }
            if ($why === null) {
                continue;
            }
            $out['matched']++;
            $ck = self::key($stream);
            $out['byCam'][$ck][$mod] = ($out['byCam'][$ck][$mod] ?? 0) + 1;
            if ($dry) {
                continue;
            }
            $dec['CamOff'] = $mod;
            $upd->execute(['j' => json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => (int) $r['id']]);
            $store->addLog((string) (($r['uuid'] ?? '') ?: $r['id']), 'status', $actor, (string) ($r['status'] ?: 'open'), 'resolved',
                'Suppressed: ' . $why . ' (Settings → Cameras & RTSP → Detections per camera)');
            $out['resolved']++;
        }
        return $out;
    }
}
