<?php
/**
 * Camera / detection outage monitor.
 *
 * Raises an e-mail (and Telegram, when that channel is ready) to the outage
 * recipients when
 *   - no detection of any kind (any camera, incl. face / attendance sightings)
 *     has arrived for `no_detect_hours` (newest events.trigger_at), or
 *   - every configured camera has been reported offline by Vision AI's device
 *     status (fleet `online` flag) for `offline_minutes` in a row.
 * Partial outages (some cameras offline) and the state of our own Vision AI
 * pull (lib/VaiEvents.php) are reported in the body as diagnosis lines.
 *
 * Cadence: one mail when the outage starts, a reminder every `remind_hours`
 * while it lasts (0 = none), one "Recovered" mail when detections resume and
 * the cameras are back. A failed send is retried at most every 10 min.
 * With e-mail paused (mail.enabled = false) the step is recorded as handled
 * ("skipped: mail paused") — no retries and no backlog when e-mail is resumed.
 *
 * Runs from lib/CronJobs.php (every server cron entry point) and feed.php (the
 * dashboard poll): maybeCheck() self-throttles to one check per minute
 * (storage/outage_monitor.check mtime) and holds storage/outage_monitor.lock.
 * State: storage/outage_monitor.json. Settings: config['outage'] (outage_* keys).
 */

declare(strict_types=1);

final class OutageMonitor
{
    private const STATE       = 'outage_monitor.json';
    private const LOCK        = 'outage_monitor.lock';
    private const CHECK       = 'outage_monitor.check';
    private const CHECK_EVERY = 60;     // s between checks
    private const RETRY_EVERY = 600;    // s between retries of a failed send
    private const FLEET_TTL   = 180;    // s: refresh the Vision AI device list when the cache is older
    private const FLEET_STALE = 1800;   // s: device status older than this is "unknown"
    private const PULL_STALE  = 900;    // s: our Vision AI pull not run for this long is reported
    public const DEFAULT_RECIPIENTS = ['azri@weststar-engineering.com', 'Teojs@kianjoocan.com.my'];

    /** Normalised settings (config['outage']). */
    public static function opts(array $config): array
    {
        $o = $config['outage'] ?? [];
        return [
            'enabled'         => ($o['enabled'] ?? true) !== false,
            'recipients'      => array_values($o['recipients'] ?? []) ?: self::DEFAULT_RECIPIENTS,
            'no_detect_hours' => max(0.5, (float) ($o['no_detect_hours'] ?? 2)),
            'offline_minutes' => max(1, (int) ($o['offline_minutes'] ?? 10)),
            'remind_hours'    => max(0.0, (float) ($o['remind_hours'] ?? 6)),
        ];
    }

    /** Throttled, locked check for the cron / feed poll. Never throws. */
    public static function maybeCheck(array $config, PDO $pdo): ?array
    {
        try {
            if (!self::opts($config)['enabled']) {
                return null;
            }
            $dir   = self::dir($config);
            $check = $dir . '/' . self::CHECK;
            clearstatcache(true, $check);
            if (is_file($check) && (time() - (int) @filemtime($check)) < self::CHECK_EVERY) {
                return null;
            }
            @touch($check);
            return self::check($config, $pdo);
        } catch (Throwable $e) {
            error_log('[outage] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * One check: gather facts, evaluate, send the due mail (unless $dry), save state.
     * $dry: evaluate + build the mail but send / save nothing.
     */
    public static function check(array $config, PDO $pdo, bool $dry = false): array
    {
        $dir  = self::dir($config);
        $lock = @fopen($dir . '/' . self::LOCK, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'error' => 'another check is running'];
        }
        try {
            $now   = time();
            $opt   = self::opts($config);
            $st    = self::state($config);
            $facts = self::facts($config, $pdo, $now);
            $ev    = self::evaluate($opt, $facts, $st, $now);
            $next  = $ev['state'];
            $out   = ['ok' => true, 'dry' => $dry, 'action' => $ev['action'], 'active' => $ev['active'],
                      'reasons' => $ev['reasons'], 'facts' => self::factsOut($facts, $now)];
            if ($ev['action'] !== null) {
                $mail = self::compose($config, $opt, $facts, $next, $ev['action'], $now);
                $out['mail'] = ['subject' => $mail['subject'], 'recipients' => $opt['recipients'], 'headline' => $mail['headline']];
                if ($dry) {
                    $out['mail']['html'] = $mail['html'];
                    $out['mail']['telegram'] = $mail['tg'];
                    return $out;
                }
                $sent = self::deliver($config, $opt['recipients'], $mail);
                $out['mail'] += $sent;
                $next = self::apply($st, $next, $ev['action'], $now, $sent['ok'], $mail['subject'], $opt['recipients'], $sent['error']);
            } elseif ($dry) {
                $out['mail'] = null;
                return $out;
            }
            $next['last_check'] = $now;
            self::save($config, $next);
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Pure decision step.
     * $facts: last_event_ts ?int, fleet_known bool, total int, offline string[] (keys), pull_* …
     * @return array{state:array, action:?string, active:bool, reasons:string[]}
     *   action: start | remind | recover | null. The returned state assumes the mail goes out;
     *   apply() folds in the actual send result.
     */
    public static function evaluate(array $opt, array $facts, array $st, int $now): array
    {
        $total   = (int) ($facts['total'] ?? 0);
        $offline = count($facts['offline'] ?? []);
        $known   = !empty($facts['fleet_known']) && $total > 0;
        $lastTs  = $facts['last_event_ts'] ?? null;

        // All-offline streak (Vision AI device status), carried across checks.
        $allOff = $known && $offline >= $total;
        if ($known) {
            if ($allOff) {
                if (empty($st['all_offline_since'])) {
                    // First sighting: never observed before → the outage began no later than the last detection.
                    $first = empty($st['fleet_seen_at']) && $lastTs !== null && $lastTs < $now;
                    $st['all_offline_since'] = $first ? (int) $lastTs : $now;
                }
            } else {
                unset($st['all_offline_since']);
            }
            $st['fleet_seen_at'] = $now;
        }

        $reasons = [];
        if ($lastTs !== null && ($now - $lastTs) >= $opt['no_detect_hours'] * 3600) {
            $reasons[] = 'no_detections';
        }
        if (!empty($st['all_offline_since']) && $allOff && ($now - (int) $st['all_offline_since']) >= $opt['offline_minutes'] * 60) {
            $reasons[] = 'all_offline';
        }
        $active = $reasons !== [];
        $was    = !empty($st['active']);
        $action = null;
        if ($active && !$was) {
            $action = 'start';
            $starts = [];
            if (in_array('no_detections', $reasons, true)) {
                $starts[] = (int) $lastTs;
            }
            if (in_array('all_offline', $reasons, true)) {
                $starts[] = (int) $st['all_offline_since'];
            }
            $st['pending_start'] = $starts ? min($starts) : $now;
        } elseif ($active && $was && $opt['remind_hours'] > 0 && ($now - (int) ($st['last_mail_at'] ?? 0)) >= $opt['remind_hours'] * 3600) {
            $action = 'remind';
        } elseif (!$active && $was) {
            $action = 'recover';
        }
        if ($action !== null && !empty($st['last_fail_at']) && ($now - (int) $st['last_fail_at']) < self::RETRY_EVERY
            && ($st['last_fail_kind'] ?? '') === $action) {
            $action = null;   // the same mail failed a moment ago: wait before retrying
        }
        $st['reasons'] = $reasons;
        return ['state' => $st, 'action' => $action, 'active' => $active, 'reasons' => $reasons];
    }

    /** Fold a send result into the state. */
    public static function apply(array $old, array $st, string $action, int $now, bool $ok, string $subject = '', array $to = [], string $err = ''): array
    {
        $st['last_mail'] = ['kind' => $action, 'at' => $now, 'ok' => $ok, 'subject' => $subject, 'recipients' => $to, 'error' => $err];
        if (!$ok) {
            $st['last_fail_at']   = $now;
            $st['last_fail_kind'] = $action;
            unset($st['pending_start']);
            return $st;
        }
        unset($st['last_fail_at'], $st['last_fail_kind']);
        if ($action === 'start') {
            $st['active']       = true;
            $st['started_at']   = (int) ($st['pending_start'] ?? $now);
            $st['alerted_at']   = $now;
            $st['last_mail_at'] = $now;
            $st['reminders']    = 0;
            unset($st['recovered_at'], $st['last_duration']);
        } elseif ($action === 'remind') {
            $st['last_mail_at'] = $now;
            $st['reminders']    = (int) ($st['reminders'] ?? 0) + 1;
        } elseif ($action === 'recover') {
            $st['last_duration'] = $now - (int) ($st['started_at'] ?? $now);
            $st['recovered_at']  = $now;
            $st['active']        = false;
            $st['last_mail_at']  = $now;
            unset($st['started_at'], $st['alerted_at'], $st['reminders']);
        }
        unset($st['pending_start']);
        return $st;
    }

    // ── facts ───────────────────────────────────────────────

    private static function facts(array $config, PDO $pdo, int $now): array
    {
        $root = dirname(__DIR__);
        require_once $root . '/lib/LiveBridge.php';
        require_once $root . '/lib/EventStore.php';
        $f = ['last_event_ts' => null, 'last_event_stream' => '', 'last_event_serial' => '', 'fleet_known' => false,
              'total' => 0, 'offline' => [], 'online' => [], 'names' => [], 'fleet_age' => null,
              'pull_enabled' => false, 'pull_last_run' => 0, 'pull_last_ok' => 0, 'pull_error' => ''];

        // Newest detection of any kind (future-dated rows ignored).
        $col  = Database::$triggerAtReady ? 'trigger_at' : 'received_at';
        $stmt = $pdo->prepare("SELECT stream, device_serial, $col AS at FROM events WHERE $col <= :mx ORDER BY $col DESC, id DESC LIMIT 1");
        $stmt->execute([':mx' => date('Y-m-d H:i:s', $now + 600)]);
        if ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $ts = strtotime((string) $r['at']);
            if ($ts !== false) {
                $f['last_event_ts']     = $ts;
                $f['last_event_stream'] = (string) ($r['stream'] ?? '');
                $f['last_event_serial'] = (string) ($r['device_serial'] ?? '');
            }
        }

        // Vision AI device status (the cams cache feed.php keeps; refreshed here when stale).
        [$rows, $age] = self::fleet($config, $now);
        if ($rows && $age !== null && $age <= self::FLEET_STALE) {
            $f['fleet_known'] = true;
            $f['fleet_age']   = $age;
            $f['total']       = count($rows);
            foreach ($rows as $r) {
                $key = strtolower((string) ($r['stream'] ?? '')) ?: EventStore::streamLabel((string) ($r['serial'] ?? ''));
                $f['names'][$key] = [self::location($config, (string) ($r['stream'] ?? ''), (string) ($r['serial'] ?? ''), (string) ($r['name'] ?? '')),
                                     (string) ($r['serial'] ?? '') ?: strtoupper($key)];
                $f[!empty($r['online']) ? 'online' : 'offline'][] = $key;
            }
        } elseif ($age !== null) {
            $f['fleet_age'] = $age;
        }

        // Our own Vision AI pull.
        try {
            require_once $root . '/lib/VaiEvents.php';
            $f['pull_enabled'] = VaiEvents::enabled($config);
            $vs = VaiEvents::state($root . '/storage');
            $f['pull_last_run'] = (int) ($vs['last_run'] ?? 0);
            $f['pull_last_ok']  = (int) ($vs['last_ok'] ?? 0);
            $f['pull_error']    = (string) ($vs['last_error'] ?? '');
        } catch (Throwable $e) {
        }
        return $f;
    }

    /** @return array{0:array,1:?int} allowed fleet rows + cache age (s), null age = no data. */
    private static function fleet(array $config, int $now): array
    {
        $cache = LiveBridge::camsCacheFile($config);
        clearstatcache(true, $cache);
        $age = is_file($cache) ? max(0, $now - (int) filemtime($cache)) : null;
        if ($age === null || $age > self::FLEET_TTL) {
            [$reg, $tokenFile] = LiveBridge::registryApi($config);
            if (!empty($reg['base']) && !empty($reg['account']) && !empty($reg['password'])) {
                try {
                    require_once __DIR__ . '/SenseApi.php';
                    $res = (new SenseApi($reg, LiveBridge::storageDir($config), $tokenFile))->listDevices(1, 100);
                    if (!empty($res['ok']) && is_array($res['data'] ?? null)) {
                        $rows = LiveBridge::mapDevices($res['data'], $config['live']['rtsp'] ?? []);
                        @file_put_contents($cache, json_encode($rows, JSON_UNESCAPED_SLASHES));
                        $age = 0;
                    }
                } catch (Throwable $e) {
                    error_log('[outage] device list: ' . $e->getMessage());
                }
            }
        }
        $rows = [];
        if (is_file($cache)) {
            $c = json_decode((string) file_get_contents($cache), true);
            $rows = is_array($c) ? LiveBridge::allowedFleet($config, array_values(array_filter($c, 'is_array'))) : [];
        }
        return [$rows, $age];
    }

    /** Location name of a camera (Settings → camera points), else its device name. */
    private static function location(array $config, string $stream, string $serial, string $name = ''): string
    {
        $map = $config['poc']['cam_locations'] ?? [];
        foreach ([strtolower($stream), EventStore::streamLabel($serial), EventStore::streamLabel($stream)] as $k) {
            if ($k !== '' && $k !== 'default' && trim((string) ($map[$k] ?? '')) !== '') {
                return trim((string) $map[$k]);
            }
        }
        return $name !== '' ? $name : ($serial !== '' ? $serial : strtoupper($stream));
    }

    private static function factsOut(array $f, int $now): array
    {
        return [
            'last_event_at'  => $f['last_event_ts'] ? date('c', $f['last_event_ts']) : null,
            'last_event_ago_min' => $f['last_event_ts'] ? intdiv($now - $f['last_event_ts'], 60) : null,
            'last_event_cam' => $f['last_event_serial'] ?: $f['last_event_stream'],
            'fleet_known'    => $f['fleet_known'],
            'cameras'        => $f['total'],
            'offline'        => count($f['offline']),
            'fleet_age_s'    => $f['fleet_age'],
            'pull_last_ok'   => $f['pull_last_ok'] ? date('c', $f['pull_last_ok']) : null,
            'pull_error'     => $f['pull_error'],
        ];
    }

    // ── mail ────────────────────────────────────────────────

    public static function dur(int $s): string
    {
        $s = max(0, $s);
        if ($s < 3600) {
            return max(1, intdiv($s, 60)) . ' min';
        }
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        return $h >= 10 || $m === 0 ? $h . ' h' : $h . ' h ' . $m . ' min';
    }

    private static function when(int $ts): string
    {
        return date('j M H:i', $ts);
    }

    /** "Plant 1 Gate (×2), Oven" — location names, duplicates folded. */
    private static function places(array $f, array $keys): string
    {
        $n = [];
        foreach ($keys as $k) {
            $loc = $f['names'][$k][0] ?? strtoupper($k);
            $n[$loc] = ($n[$loc] ?? 0) + 1;
        }
        $out = [];
        foreach ($n as $loc => $c) {
            $out[] = $c > 1 ? $loc . ' (×' . $c . ')' : $loc;
        }
        return implode(', ', $out);
    }

    /** @return array{subject:string, headline:string, html:string, tg:string} */
    private static function compose(array $config, array $opt, array $f, array $st, string $action, int $now): array
    {
        require_once __DIR__ . '/EmailTemplate.php';
        $total   = $f['total'];
        $off     = count($f['offline']);
        $lastTs  = $f['last_event_ts'];
        $lastLoc = $lastTs ? self::location($config, $f['last_event_stream'], $f['last_event_serial']) : '';
        $since   = (int) ($st['started_at'] ?? $st['pending_start'] ?? $now);
        $reasons = $st['reasons'] ?? [];
        $pullAge = $f['pull_last_run'] ? $now - $f['pull_last_run'] : null;
        $pullBad = $f['pull_enabled'] && ($f['pull_error'] !== '' || $pullAge === null || $pullAge > self::PULL_STALE);

        // Headline.
        $parts = [];
        if ($f['fleet_known'] && $off >= $total && $total > 0) {
            $parts[] = 'All ' . $total . ' cameras offline' . (!empty($st['all_offline_since']) ? ' since ' . self::when((int) $st['all_offline_since']) : '');
        } elseif ($f['fleet_known'] && $off > 0) {
            $parts[] = $off . ' of ' . $total . ' cameras offline';
        }
        if ($lastTs && in_array('no_detections', $reasons, true)) {
            $parts[] = 'no detections for ' . self::dur($now - $lastTs);
        }
        if ($pullBad && !($f['fleet_known'] && $off > 0)) {
            $parts[] = 'Vision AI pull ' . ($f['pull_error'] !== '' ? 'failing' : 'not running');
        }
        $headline = $parts ? ucfirst(implode(' — ', $parts)) : 'Camera outage';

        if ($action === 'recover') {
            $dur      = self::dur($now - (int) ($st['started_at'] ?? $now));
            $headline = 'Cameras back — detections resumed after ' . $dur;
            $subject  = 'Recovered: ' . $headline;
            $body = EmailTemplate::heading($headline, EmailTemplate::COLORS['ok'])
                . EmailTemplate::sub('The outage reported on ' . self::when((int) ($st['alerted_at'] ?? $now)) . ' is over.')
                . EmailTemplate::rows([
                    ['Status', 'Recovered', EmailTemplate::COLORS['ok']],
                    ['Outage began', self::when((int) ($st['started_at'] ?? $now))],
                    ['Recovered at', self::when($now)],
                    ['Outage lasted', $dur],
                    $lastTs ? ['Latest detection', self::when($lastTs) . ($lastLoc !== '' ? ' · ' . $lastLoc : '')] : null,
                    $f['fleet_known'] ? ['Cameras online', ($total - $off) . ' of ' . $total, $off ? EmailTemplate::COLORS['high'] : EmailTemplate::COLORS['ok']] : null,
                ])
                . ($f['fleet_known'] && $off ? EmailTemplate::p('<b>Still offline:</b> ' . htmlspecialchars(self::places($f, $f['offline']))) : '')
                . EmailTemplate::buttons([['Open Cameras', EmailTemplate::host() . '/#cameras', true, EmailTemplate::COLORS['ok']]]);
            $tg = '✅ <b>Kian Joo VisionAI — recovered</b>' . "\n" . self::tgEsc($headline);
            return ['subject' => '[Kian Joo VisionAI] ' . $subject, 'headline' => $headline,
                    'html' => EmailTemplate::shell($headline, 'RECOVERED', EmailTemplate::COLORS['ok'], $body, self::footer($opt, $f)), 'tg' => $tg];
        }

        $remind  = $action === 'remind';
        $subject = ($remind ? 'Reminder — still down: ' : 'Camera outage: ') . $headline;

        // Diagnosis lines.
        $diag = [];
        if ($f['fleet_known']) {
            $diag[] = $off >= $total
                ? 'Vision AI reports <b>every camera offline</b> (its own device status) — it is not receiving video either.'
                : ($off > 0 ? 'Vision AI reports ' . $off . ' of ' . $total . ' cameras offline.' : 'Vision AI reports all cameras online, yet no detections arrive.');
        } else {
            $diag[] = 'Camera status could not be read from Vision AI just now' . ($f['fleet_age'] !== null ? ' (last known ' . self::dur((int) $f['fleet_age']) . ' ago)' : '') . '.';
        }
        if ($f['pull_enabled']) {
            if ($f['pull_error'] !== '') {
                $diag[] = '<b>Our Vision AI pull is failing:</b> ' . htmlspecialchars(mb_substr($f['pull_error'], 0, 200)) . ' — detections may exist in Vision AI but are not reaching the dashboard.';
            } elseif ($pullAge === null || $pullAge > self::PULL_STALE) {
                $diag[] = '<b>Our Vision AI pull has not run for ' . ($pullAge === null ? 'a long time' : self::dur($pullAge)) . '</b> (no server cron and nobody has the dashboard open) — detections may not have been fetched yet.';
            } else {
                $diag[] = 'Our Vision AI pull is working (last successful pull ' . self::when($f['pull_last_ok'] ?: $f['pull_last_run']) . ') — Vision AI simply has no new detections, so the problem is at the site / cameras, not this dashboard.';
            }
        }

        $chk = [
            'Site power — was there a power cut or maintenance around ' . self::when($since) . '?',
            'NVR, PoE switch and camera network — powered on, not hung; reboot if needed.',
            'Network / firewall / VLAN between the video relay box and the cameras (any recent change, DHCP address change, NVR password change or lockout).',
            'Video relay at 175.140.166.217 (MediaMTX) — check its logs for the camera paths ("source timed out").',
            'Afterwards confirm in Vision AI that the cameras show online again; detections then resume on their own.',
        ];
        $color = EmailTemplate::COLORS['critical'];
        $body = EmailTemplate::heading($headline, $color)
            . EmailTemplate::sub(($remind ? 'Still ongoing — reminder ' . ((int) ($st['reminders'] ?? 0) + 1) . '. ' : '')
                . 'Outage since ' . self::when($since) . ' (' . self::dur($now - $since) . ' ago). Checked ' . self::when($now) . '.')
            . EmailTemplate::rows([
                ['Status', $remind ? 'Still down' : 'Outage detected', $color],
                $f['fleet_known'] ? ['Cameras offline', $off . ' of ' . $total, $off ? $color : EmailTemplate::COLORS['ok']] : ['Cameras offline', 'Unknown'],
                ['Last detection', $lastTs ? self::when($lastTs) . ' · ' . $lastLoc . ' (' . self::dur($now - $lastTs) . ' ago)' : 'None stored'],
                ['Outage since', self::when($since)],
            ])
            . ($f['fleet_known'] && $off ? EmailTemplate::p('<b>Offline cameras:</b> ' . htmlspecialchars(self::places($f, $f['offline'])))
                . ($f['online'] ? EmailTemplate::p('<b>Online:</b> ' . htmlspecialchars(self::places($f, $f['online']))) : '') : '')
            . EmailTemplate::p('<b>Diagnosis</b><br>' . implode('<br>', array_map(static fn ($l) => '• ' . $l, $diag)))
            . EmailTemplate::p('<b>Please check (Kian Joo IT / site)</b><br>' . implode('<br>', array_map(static fn ($l, $i) => ($i + 1) . '. ' . htmlspecialchars($l), $chk, array_keys($chk))))
            . EmailTemplate::buttons([['Open Cameras page', EmailTemplate::host() . '/#cameras', true, $color]]);
        $tg = '🚨 <b>Kian Joo VisionAI — ' . ($remind ? 'still down' : 'camera outage') . '</b>' . "\n" . self::tgEsc($headline)
            . ($lastTs ? "\nLast detection: " . self::tgEsc(self::when($lastTs) . ' · ' . $lastLoc) : '');
        return ['subject' => '[Kian Joo VisionAI] ' . $subject, 'headline' => $headline,
                'html' => EmailTemplate::shell($headline, $remind ? 'OUTAGE · REMINDER' : 'CAMERA OUTAGE', $color, $body, self::footer($opt, $f)), 'tg' => $tg];
    }

    private static function footer(array $opt, array $f): string
    {
        $ids = [];
        foreach ($f['offline'] as $k) {
            $ids[] = $f['names'][$k][1] ?? strtoupper($k);
        }
        natcasesort($ids);
        return 'Outage monitor: alerts after ' . rtrim(rtrim(number_format($opt['no_detect_hours'], 1), '0'), '.') . ' h without detections or '
            . $opt['offline_minutes'] . ' min with every camera offline; reminders every ' . rtrim(rtrim(number_format($opt['remind_hours'], 1), '0'), '.') . ' h. '
            . 'Change under Settings &rsaquo; Alert rules &rsaquo; Camera outage alert.'
            . ($ids ? '<br>Technical: offline ' . htmlspecialchars(implode(', ', $ids)) : '')
            . ($f['last_event_serial'] !== '' ? ' &middot; last detection ' . htmlspecialchars($f['last_event_serial']) : '');
    }

    /** @return array{ok:bool, error:string, telegram:?bool} */
    private static function deliver(array $config, array $to, array $mail): array
    {
        require_once __DIR__ . '/Mailer.php';
        $m  = new Mailer($config['mail'] ?? []);
        $ok = $m->send($mail['subject'], $mail['html'], $to);
        // E-mail paused (System e-mail off): count the step as handled so it is not retried
        // every 10 min nor sent as a backlog on resume — the next due reminder / recovery mails normally.
        $paused = !$ok && !$m->enabled();
        $tg = null;
        try {
            require_once __DIR__ . '/Telegram.php';
            if (Telegram::ready($config['telegram'] ?? [])) {
                $tg = !empty(Telegram::send($config['telegram'], $mail['tg'])['ok']);
            }
        } catch (Throwable $e) {
            $tg = false;
        }
        if ($paused) {
            return ['ok' => true, 'skipped' => true, 'error' => 'skipped: mail paused', 'telegram' => $tg];
        }
        return ['ok' => $ok, 'error' => $ok ? '' : ($m->lastError ?: 'send failed'), 'telegram' => $tg];
    }

    // ── state ───────────────────────────────────────────────

    private static function dir(array $config): string
    {
        $raw = (string) ($config['storage']['raw_log'] ?? '');
        return $raw !== '' ? dirname($raw) : dirname(__DIR__) . '/storage';
    }

    public static function state(array $config): array
    {
        $f = self::dir($config) . '/' . self::STATE;
        $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($s) ? $s : [];
    }

    private static function save(array $config, array $st): void
    {
        @file_put_contents(self::dir($config) . '/' . self::STATE, json_encode($st, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function tgEsc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8');
    }

    /** Small status block for Settings / the feed banner (no network). */
    public static function status(array $config): array
    {
        $st = self::state($config);
        $iso = static fn ($t) => !empty($t) ? date('c', (int) $t) : null;
        return [
            'enabled'      => self::opts($config)['enabled'],
            'active'       => !empty($st['active']),
            'since'        => $iso($st['started_at'] ?? null),
            'reasons'      => array_values($st['reasons'] ?? []),
            'alerted_at'   => $iso($st['alerted_at'] ?? null),
            'reminders'    => (int) ($st['reminders'] ?? 0),
            'last_check'   => $iso($st['last_check'] ?? null),
            'last_mail'    => isset($st['last_mail']) ? ['kind' => $st['last_mail']['kind'] ?? '', 'at' => $iso($st['last_mail']['at'] ?? null),
                                                         'ok' => !empty($st['last_mail']['ok']), 'subject' => (string) ($st['last_mail']['subject'] ?? ''),
                                                         'error' => (string) ($st['last_mail']['error'] ?? '')] : null,
            'recovered_at' => $iso($st['recovered_at'] ?? null),
            'last_duration_min' => isset($st['last_duration']) ? intdiv((int) $st['last_duration'], 60) : null,
        ];
    }
}

