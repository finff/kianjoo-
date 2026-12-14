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

    /**
     * A PPE-policy detection (e.g. a "PPE Compliance" template) with no PpeMissing tag whose
     * attributes report missing only items NOT required at its camera — e.g. "no vest" at a
     * camera where the vest was switched off: text of those items ("vest"), else null.
     * Only for cameras with their own PPE rule switched on (Ppe::camRule); elsewhere the
     * policy's own verdict stands, as before.
     */
    public static function ppeOnlyUnrequired(array $config, string $stream, array $dec, string $policyText, int $ts): ?string
    {
        require_once __DIR__ . '/Ppe.php';
        if (($dec['PpeMissing'] ?? '') !== '' || !empty($dec['FkVerdict']) || trim($stream) === '' || Ppe::camRule($config, $stream) === null) {
            return null;
        }
        $req = Ppe::requirement(Ppe::pointOf($config, $stream), $ts, $config, $stream)['items'];
        $req = array_values(array_unique(array_merge($req, Ppe::customItems($policyText))));
        $ctx = Ppe::ctx($config, $policyText);
        $off = [];
        foreach (array_keys(Ppe::ITEMS) as $it) {
            if (Ppe::itemState($it, $dec, $ctx) === false) {
                if (in_array($it, $req, true)) {
                    return null;   // a required item is missing: a real violation
                }
                $off[] = $it;
            }
        }
        return $off ? Ppe::missingText($off) : null;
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
     * Re-apply the current switches to open / acknowledged detections (today by default):
     * each one whose module is off at its camera (or a PPE violation whose missing items
     * are no longer required there) is tagged CamOff and resolved, with a history entry.
     * $dry = count only. Custom detections are never touched.
     *
     * $opt (all optional):
     *  - since  'Y-m-d' / 'Y-m-d H:i:s' — start of the window (default today 00:00)
     *  - cam    camera key ("cam06" / "hcpkjcam6"): only that camera (either key)
     *  - after  event id cursor (resume a long run: pass the returned `next`)
     *  - item   PPE item key ("vest"): only PPE alerts whose suppressed items include it
     *  - by     marker stored on each row (decoded.CamOffBy) and used as the history actor
     * A run stops after ~20 s; `next` is then the id to resume from (null = done).
     * Reversible: rows carry CamOff + CamOffBy + CamOffAt; re-open by clearing CamOff.
     *
     * @return array{matched:int, resolved:int, byCam:array<string,array<string,int>>, reasons:array<string,int>, next:?int, unmatched?:array<string,int>}
     */
    public static function apply(PDO $pdo, array $config, EventStore $store, bool $dry, string $actor, array $opt = []): array
    {
        require_once __DIR__ . '/Ppe.php';
        $out = ['matched' => 0, 'resolved' => 0, 'byCam' => [], 'reasons' => [], 'next' => null];
        $since = trim((string) ($opt['since'] ?? ''));
        $since = preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $since) ? $since : date('Y-m-d');
        if (strlen($since) === 10) {
            $since .= ' 00:00:00';
        }
        $after = max(0, (int) ($opt['after'] ?? 0));
        $by    = substr(trim((string) ($opt['by'] ?? '')), 0, 80);
        // Item filter: only PPE alerts whose suppressed items include this one (e.g. "vest").
        $item  = isset(Ppe::ITEMS[(string) ($opt['item'] ?? '')]) ? Ppe::missingText([(string) $opt['item']]) : '';
        // Camera filter: the key and its alias (serial "cam06" ⇄ live label "hcpkjcam6").
        $camKeys = [];
        if (($ck0 = self::key((string) ($opt['cam'] ?? ''))) !== '') {
            $camKeys = [$ck0];
            if (($a = (string) (($config['ppe']['aliases'] ?? [])[$ck0] ?? '')) !== '') {
                $camKeys[] = $a;
            }
            $out['unmatched'] = [];
        }
        $sql = "SELECT id, uuid, stream, device_serial, policy_name, policy_desc, trigger_image_type, event_type,
                    msg_source, decoded_json, attributes_json, status, trigger_at, received_at
               FROM events WHERE trigger_at >= :f AND id > :a AND COALESCE(NULLIF(status, ''), 'open') <> 'resolved'";
        $bind = ['f' => $since, 'a' => $after];
        if ($camKeys) {
            $or = [];
            foreach ($camKeys as $i => $k) {
                $or[] = "LOWER(stream) LIKE :c{$i} OR LOWER(device_serial) LIKE :c{$i}";
                $bind["c{$i}"] = '%' . $k . '%';
            }
            $sql .= ' AND (' . implode(' OR ', $or) . ')';
        }
        $st = $pdo->prepare($sql . ' ORDER BY id LIMIT 2000');
        // Status only (no acked_at / resolved_at): not an operator response, so response-time KPIs ignore it.
        $upd = $pdo->prepare("UPDATE events SET status = 'resolved', decoded_json = :j WHERE id = :id");
        $t0  = microtime(true);
        do {
            $bind['a'] = $after;
            $st->execute($bind);
            $rows = $st->fetchAll();
            if (!$dry && $rows) {
                $pdo->beginTransaction();
            }
            try {
                foreach ($rows as $r) {
                    $after = (int) $r['id'];
                    if (($r['msg_source'] ?? '') === 'customDetect') {
                        continue;
                    }
                    $dec = json_decode((string) ($r['decoded_json'] ?? ''), true) ?: [];
                    if (($dec['CamOff'] ?? '') !== '') {
                        continue;
                    }
                    $stream = (string) (($r['stream'] ?? '') ?: ($r['device_serial'] ?? ''));
                    if ($camKeys && !in_array(self::key($stream), $camKeys, true)
                        && !in_array(self::key((string) ($r['device_serial'] ?? '')), $camKeys, true)) {
                        continue;
                    }
                    $mod = self::moduleOf($r + ['decoded' => $dec, 'attributes' => json_decode((string) ($r['attributes_json'] ?? ''), true) ?: []]);
                    $why = null;
                    $whyItems = '';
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
                            $whyItems = (string) $dec['PpeMissing'];
                        }
                    }
                    if ($why === null && $mod === 'ppe' && ($dec['PpeMissing'] ?? '') === ''
                        && ($nr = self::ppeOnlyUnrequired($config, $stream, $dec, Ppe::policyText($r), strtotime(EventStore::at($r)) ?: time())) !== null) {
                        $why = 'PPE item(s) ' . $nr . ' not required at this camera';
                        $whyItems = $nr;
                    }
                    if ($why !== null && $item !== '' && !in_array($item, array_map('trim', explode(',', $whyItems)), true)) {
                        $why = null;   // suppressed for another reason / item than the one asked for
                    }
                    if ($why === null) {
                        if ($camKeys && $mod === 'ppe') {
                            $u = 'ppe: ' . ((string) ($dec['PpeMissing'] ?? '') ?: '(no PpeMissing) ' . substr((string) ($r['policy_name'] ?? ''), 0, 40));
                            $out['unmatched'][$u] = ($out['unmatched'][$u] ?? 0) + 1;
                        }
                        continue;
                    }
                    $out['matched']++;
                    $ck = self::key($stream);
                    $out['byCam'][$ck][$mod] = ($out['byCam'][$ck][$mod] ?? 0) + 1;
                    $out['reasons'][$why] = ($out['reasons'][$why] ?? 0) + 1;
                    if ($dry) {
                        continue;
                    }
                    $dec['CamOff'] = $mod;
                    $dec['CamOffAt'] = date('Y-m-d H:i:s');
                    if ($by !== '') {
                        $dec['CamOffBy'] = $by;
                    }
                    $upd->execute(['j' => json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => (int) $r['id']]);
                    $store->addLog((string) (($r['uuid'] ?? '') ?: $r['id']), 'status', $by !== '' ? $by : $actor, (string) ($r['status'] ?: 'open'), 'resolved',
                        'Suppressed: ' . $why . ' (Settings → Customise detection / Cameras & RTSP → Detections per camera)');
                    $out['resolved']++;
                }
                if (!$dry && $rows) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $more = count($rows) === 2000;
        } while ($more && microtime(true) - $t0 < 20);
        $out['next'] = $more ? $after : null;
        return $out;
    }
}
