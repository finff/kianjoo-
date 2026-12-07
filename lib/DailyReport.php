<?php
/**
 * Daily report e-mail — sent once a day at/after reports.daily_hour (default
 * 08:00) for the PREVIOUS calendar day, to the Auto Reports recipients, with
 * four PDF attachments and a short summary in the body:
 *
 *   1. Attendance      (lib/Attendance.php daily register, same wiring as GET /attendance/daily)
 *   2. Alerts          (events table, classified with lib/DashboardMapper.php)
 *   3. Tickets         (tickets table: created / resolved yesterday, backlog, SLA)
 *   4. Server health   (Vision AI pull, cameras, detections per camera, mail,
 *                       DB + storage, disk, PHP, AI key, SLA breaches) — as of build time
 *
 * Triggered from the every-minute cron (/api/pipeline/run) and the dashboard
 * poll (feed.php) through maybeSend(), which self-throttles (one check / 60 s),
 * holds a lock file so parallel callers never double-send, and records the
 * outcome in storage/daily_report_last.json:
 *   {date, sent_at, ok, error, recipients, attempts, last_try}
 * A failed send is retried at most every 15 min, up to 8 attempts per date.
 *
 * Config read: reports.daily_enabled (default true), reports.daily_hour
 * (default 8), reports.recipients (→ mail.to fallback), mail.*.
 *
 * Renderers take plain arrays (renderAttendance / renderAlerts / renderTickets /
 * renderHealth) so they can be exercised without a database.
 */

declare(strict_types=1);

final class DailyReport
{
    public const KINDS = ['attendance', 'alerts', 'tickets', 'health'];

    private const STATE        = 'daily_report_last.json';
    private const LOCK         = 'daily_report.lock';
    private const CHECK        = 'daily_report_check.lock';
    private const CHECK_EVERY  = 60;     // s between due-checks
    private const RETRY_EVERY  = 900;    // s between failed attempts
    private const MAX_ATTEMPTS = 8;      // per report date

    private const MAX_ATT_ROWS    = 500;   // full attendance table (dompdf ≈ 1.6 ms per cell)
    private const MAX_LIST_ROWS   = 300;   // absent / late / alert incidents
    private const MAX_TICKET_ROWS = 200;
    private const MAX_SCAN        = 60000; // event rows scanned at most

    private const FILES = [
        'attendance' => 'KJ_Attendance_%s.pdf',
        'alerts'     => 'KJ_Alerts_%s.pdf',
        'tickets'    => 'KJ_Tickets_%s.pdf',
        'health'     => 'KJ_Server_Health_%s.pdf',
    ];

    private const MOD_LABELS = ['fire' => 'Fire & Smoke', 'ppe' => 'PPE', 'intr' => 'Intrusion', 'face' => 'Face & Body',
                                'forklift' => 'Forklift', 'behaviour' => 'Behaviour'];
    private const SEV_ORDER  = ['critical', 'high', 'medium', 'low'];
    private const SEV_COLORS = ['critical' => '#E23434', 'high' => '#E77320', 'medium' => '#D89A16', 'low' => '#2E7FD6'];
    private const ST_COLORS  = ['OK' => '#199468', 'WARN' => '#D89A16', 'FAIL' => '#E23434'];

    // ── Scheduling ───────────────────────────────────────────

    /**
     * Send yesterday's report when due. Returns null when nothing was done,
     * else the send() result.
     */
    public static function maybeSend(array $config, PDO $pdo): ?array
    {
        $rep = $config['reports'] ?? [];
        if (in_array($rep['daily_enabled'] ?? true, [false, 0, '0', 'off', 'false'], true)) {
            return null;
        }
        $dir = self::storageDir($config);
        if (!is_dir($dir)) {
            return null;
        }
        // Throttle the check itself (the feed polls every few seconds).
        $check = $dir . '/' . self::CHECK;
        clearstatcache(true, $check);
        if (is_file($check) && (time() - (int) @filemtime($check)) < self::CHECK_EVERY) {
            return null;
        }
        @touch($check);

        $hour = max(0, min(23, (int) ($rep['daily_hour'] ?? 8)));
        if ((int) date('G') < $hour) {
            return null;
        }
        $date = date('Y-m-d', strtotime('yesterday'));

        $lock = @fopen($dir . '/' . self::LOCK, 'c');
        if (!$lock) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;   // another caller is building / sending right now
        }
        try {
            $st   = self::status($config);
            $same = ($st['date'] ?? '') === $date;
            if ($same && !empty($st['ok'])) {
                return null;
            }
            $attempts = $same ? (int) ($st['attempts'] ?? 0) : 0;
            if ($same && ($attempts >= self::MAX_ATTEMPTS || (time() - (int) ($st['last_try'] ?? 0)) < self::RETRY_EVERY)) {
                return null;
            }
            $attempts++;
            // Claim the attempt before the (slow) build so a crash still counts.
            self::saveState($dir, ['date' => $date, 'sent_at' => $st['sent_at'] ?? null, 'ok' => false,
                'error' => 'in progress', 'recipients' => [], 'attempts' => $attempts, 'last_try' => time()]);
            try {
                $r = self::send($config, $pdo, $date);
            } catch (Throwable $e) {
                $r = ['ok' => false, 'date' => $date, 'recipients' => [], 'error' => 'exception: ' . $e->getMessage()];
            }
            self::saveState($dir, [
                'date' => $date, 'sent_at' => !empty($r['ok']) ? date('c') : null, 'ok' => !empty($r['ok']),
                'error' => !empty($r['ok']) ? '' : (string) ($r['error'] ?? 'send failed'),
                'recipients' => array_values((array) ($r['recipients'] ?? [])), 'attempts' => $attempts, 'last_try' => time(),
            ]);
            if (empty($r['ok'])) {
                error_log('[daily report] ' . $date . ' attempt ' . $attempts . ': ' . ($r['error'] ?? 'send failed'));
            }
            return $r;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Contents of storage/daily_report_last.json ([] before the first run). */
    public static function status(array $config): array
    {
        $f = self::storageDir($config) . '/' . self::STATE;
        clearstatcache(true, $f);
        $st = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($st) ? $st : [];
    }

    // ── Build + send ─────────────────────────────────────────

    /**
     * Build the four PDFs + summary for $date and e-mail them. $dry = build only.
     * @param string[]|null $to explicit recipients (null = configured report recipients)
     */
    public static function send(array $config, PDO $pdo, string $date, ?array $to = null, bool $dry = false): array
    {
        $date = self::cleanDate($date);
        @set_time_limit(180);
        require_once __DIR__ . '/Mailer.php';
        $rcpt = Mailer::parseList($to ?: (($config['reports']['recipients'] ?? []) ?: ($config['mail']['to'] ?? [])), 30);

        $data    = self::collect($config, $pdo, $date);
        $summary = self::summarize($data, $date);
        $pdfs    = [];
        $errors  = [];
        foreach (self::KINDS as $k) {
            try {
                $pdfs[$k] = self::render($k, $data[$k] ?? [], $date);
            } catch (Throwable $e) {
                $errors[] = $k . ' PDF: ' . $e->getMessage();
                error_log('[daily report] ' . $k . ' PDF: ' . $e->getMessage());
            }
        }

        if ($dry) {
            return ['ok' => true, 'dry' => true, 'date' => $date, 'recipients' => $rcpt, 'summary' => $summary,
                    'pdfs' => array_map('strlen', $pdfs)] + ($errors ? ['errors' => $errors] : []);
        }
        if (!$rcpt) {
            return ['ok' => false, 'date' => $date, 'recipients' => [], 'error' => 'no report recipients configured'];
        }
        $attach = [];
        foreach ($pdfs as $k => $bytes) {
            $attach[] = ['name' => sprintf(self::FILES[$k], $date), 'bytes' => $bytes, 'mime' => 'application/pdf'];
        }
        $html    = self::emailHtml($summary, $date, count($attach), $errors);
        $subject = 'Kian Joo VisionAI — Daily report ' . date('j M Y', strtotime($date));
        $mailer  = new Mailer($config['mail'] ?? []);
        $ok      = $mailer->send($subject, $html, $rcpt, $attach);
        $out = ['ok' => $ok, 'date' => $date, 'recipients' => $rcpt, 'attachments' => count($attach)];
        if (!$ok) {
            $out['error'] = $mailer->lastError !== '' ? $mailer->lastError : 'send failed';
        } elseif ($errors) {
            $out['warnings'] = $errors;
        }
        return $out;
    }

    /** One report as PDF bytes; kind ∈ attendance|alerts|tickets|health. Null on unknown kind / failure. */
    public static function pdf(array $config, PDO $pdo, string $kind, string $date): ?string
    {
        if (!in_array($kind, self::KINDS, true)) {
            return null;
        }
        $date = self::cleanDate($date);
        try {
            @set_time_limit(120);
            $d = match ($kind) {
                'attendance' => self::guard(static fn () => self::collectAttendance($config, $pdo, $date)),
                'alerts'     => self::guard(static fn () => self::collectAlerts($config, $pdo, $date)),
                'tickets'    => self::guard(static fn () => self::collectTickets($config, $pdo, $date)),
                'health'     => self::collectHealth($config, $pdo, $date,
                    self::guard(static fn () => self::collectAlerts($config, $pdo, $date))),
            };
            return self::render($kind, $d, $date);
        } catch (Throwable $e) {
            error_log('[daily report] pdf ' . $kind . ': ' . $e->getMessage());
            return null;
        }
    }

    /** The numbers used in the e-mail body. */
    public static function summary(array $config, PDO $pdo, string $date): array
    {
        $date = self::cleanDate($date);
        return self::summarize(self::collect($config, $pdo, $date), $date);
    }

    /** File name of a report attachment. */
    public static function fileName(string $kind, string $date): string
    {
        return sprintf(self::FILES[$kind] ?? 'KJ_Report_%s.pdf', self::cleanDate($date));
    }

    // ── Data collection ──────────────────────────────────────

    private static function collect(array $config, PDO $pdo, string $date): array
    {
        $alerts = self::guard(static fn () => self::collectAlerts($config, $pdo, $date));
        return [
            'attendance' => self::guard(static fn () => self::collectAttendance($config, $pdo, $date)),
            'alerts'     => $alerts,
            'tickets'    => self::guard(static fn () => self::collectTickets($config, $pdo, $date)),
            'health'     => self::collectHealth($config, $pdo, $date, $alerts),
        ];
    }

    /** Run a collector; a failure becomes ['error' => msg] so the rest of the report still builds. */
    private static function guard(callable $fn): array
    {
        try {
            $r = $fn();
            return is_array($r) ? $r : ['error' => 'no data'];
        } catch (Throwable $e) {
            error_log('[daily report] collect: ' . $e->getMessage());
            return ['error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** Daily register — wired exactly like GET /attendance/daily (EventStore + Overtime capture). */
    private static function collectAttendance(array $config, PDO $pdo, string $date): array
    {
        require_once __DIR__ . '/EventStore.php';
        require_once __DIR__ . '/Attendance.php';
        require_once __DIR__ . '/Overtime.php';
        $store = new EventStore($pdo, $config);
        $att   = (new Attendance($store, $config))->withOvertime(new Overtime($pdo, $config));
        $day   = $att->daily($date, []);
        $rows  = [];
        foreach ((array) ($day['rows'] ?? []) as $r) {
            $rows[] = [
                'staffId' => (string) ($r['staffId'] ?? ''), 'name' => (string) ($r['name'] ?? ''),
                'department' => (string) ($r['department'] ?? ''), 'plant' => (string) ($r['plant'] ?? ''),
                'shift' => trim((string) ($r['shift'] ?? '') . ' ' . ($r['shiftStart'] ?? '') . '–' . ($r['shiftEnd'] ?? ''), ' –'),
                'clockIn' => $r['clockIn'] ?? null, 'clockInLoc' => (string) ($r['clockInLoc'] ?? ''),
                'clockOut' => $r['clockOut'] ?? null, 'clockOutLoc' => (string) ($r['clockOutLoc'] ?? ''),
                'hours' => $r['hours'] ?? null, 'status' => (string) ($r['status'] ?? ''),
                'lateMin' => (int) ($r['lateMin'] ?? 0), 'flags' => (array) ($r['flags'] ?? []),
                'otMin' => is_array($r['ot'] ?? null) ? Overtime::effective($r['ot']) : 0,
            ];
        }
        return ['kpi' => (array) ($day['kpi'] ?? []), 'rows' => $rows, 'enrolled' => count($store->personProfiles())];
    }

    /**
     * The day's detections. trigger_time (fallback received_at) decides the day;
     * a widened received_at window catches Vision AI events stored hours late.
     */
    private static function collectAlerts(array $config, PDO $pdo, string $date): array
    {
        require_once __DIR__ . '/DashboardMapper.php';
        require_once __DIR__ . '/EventStore.php';
        require_once __DIR__ . '/Text.php';
        $from = date('Y-m-d 00:00:00', strtotime($date . ' -1 day'));
        $to   = date('Y-m-d 00:00:00', strtotime($date . ' +3 days'));
        $sql  = 'SELECT id, uuid, stream, device_serial, device_name, policy_name, policy_desc, trigger_image_type, event_type,'
              . ' alert_level, person_name, person_id, similarity, trigger_time, received_at, status, assignee, acked_at,'
              . ' resolved_at, severity_override, ticket_no, ticketed_at, feed_kind, msg_source, attributes_json, decoded_json,'
              . " CASE WHEN raw_json LIKE '%\"targetValue\":\"-99\"%' OR raw_json LIKE '%\"targetValue\":-99%' THEN 1 ELSE 0 END AS raw99"
              . ' FROM events WHERE received_at >= :f AND received_at < :t ORDER BY id LIMIT ' . self::MAX_SCAN;
        $st = $pdo->prepare($sql);
        $st->execute(['f' => $from, 't' => $to]);

        $out = ['total' => 0, 'byMod' => [], 'bySev' => array_fill_keys(self::SEV_ORDER, 0), 'byCam' => [], 'byStream' => [],
                'byStatus' => ['open' => 0, 'ack' => 0, 'resolved' => 0], 'byHour' => array_fill(0, 24, 0),
                'recognitions' => 0, 'strangers' => 0, 'highCrit' => 0, 'ticketed' => 0, 'incidents' => [], 'incidentsTotal' => 0,
                'scanned' => 0, 'truncatedScan' => false];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out['scanned']++;
            $e = $row;
            $e['attributes'] = $row['attributes_json'] ? (json_decode((string) $row['attributes_json'], true) ?: []) : [];
            $e['decoded']    = $row['decoded_json'] ? (json_decode((string) $row['decoded_json'], true) ?: []) : [];
            unset($e['attributes_json'], $e['decoded_json']);
            $e['raw']    = (int) ($row['raw99'] ?? 0) === 1 ? ['triggerTargets' => [['targetValue' => '-99']]] : [];
            $e['images'] = [];
            foreach (['uuid', 'stream', 'device_serial', 'device_name', 'policy_name', 'policy_desc', 'trigger_image_type',
                      'event_type', 'assignee', 'trigger_time', 'received_at'] as $k) {
                $e[$k] = (string) ($e[$k] ?? '');
            }
            $inc = DashboardMapper::incident($e);
            $ts  = (int) intdiv((int) $inc['ts'], 1000);
            if (date('Y-m-d', $ts) !== $date) {
                continue;
            }
            $mod      = (string) $inc['mod'];
            $sev      = (string) $inc['sev'];
            $stranger = DashboardMapper::isStranger($e);
            $routine  = $mod === 'face' && !$stranger && trim((string) $inc['person']) !== '';
            $camName  = Text::latin($e['device_name'], '') ?: (string) $inc['camera'];
            $streamK  = EventStore::streamLabel($e['stream'] !== '' ? $e['stream'] : $e['device_serial']);

            $out['total']++;
            $out['byMod'][$mod]          = ($out['byMod'][$mod] ?? 0) + 1;
            $out['bySev'][$sev]          = ($out['bySev'][$sev] ?? 0) + 1;
            $out['byCam'][$camName]      = ($out['byCam'][$camName] ?? 0) + 1;
            $out['byStream'][$streamK]   = ($out['byStream'][$streamK] ?? 0) + 1;
            $out['byStatus'][$inc['status']] = ($out['byStatus'][$inc['status']] ?? 0) + 1;
            $out['byHour'][(int) date('G', $ts)]++;
            if (!empty($inc['ticket'])) {
                $out['ticketed']++;
            }
            if ($routine) {
                $out['recognitions']++;
                continue;   // employee recognitions are attendance, not incidents
            }
            if ($stranger) {
                $out['strangers']++;
            }
            $hc = $sev === 'high' || $sev === 'critical';
            if ($hc) {
                $out['highCrit']++;
            }
            if ($hc || $stranger) {
                $out['incidentsTotal']++;
                if (count($out['incidents']) < 20000) {   // grouped into episodes below
                    $out['incidents'][] = [
                        'ts' => $ts, 'camera' => $camName, 'mod' => $mod, 'sev' => $sev,
                        'title' => mb_substr((string) $inc['title'], 0, 120), 'person' => $stranger ? 'Stranger' : (string) $inc['person'],
                        'status' => (string) $inc['status'], 'ticket' => (string) ($inc['ticket'] ?? ''),
                    ];
                }
            }
        }
        $out['truncatedScan'] = $out['scanned'] >= self::MAX_SCAN;
        arsort($out['byMod']);
        arsort($out['byCam']);
        // Group repeats into episodes: same camera + module + violation + person, each
        // detection within 10 min of the previous → one row with a count and time span.
        usort($out['incidents'], static fn ($a, $b) => $a['ts'] <=> $b['ts']);
        $groups = [];
        $open   = [];
        foreach ($out['incidents'] as $r) {
            $what = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', (string) $r['title']));   // drop "(Adult Male)"
            $key  = $r['camera'] . '|' . $r['mod'] . '|' . $what . '|' . $r['person'];
            if (isset($open[$key]) && $r['ts'] - $groups[$open[$key]]['last'] <= 600) {
                $g = &$groups[$open[$key]];
                $g['last'] = $r['ts'];
                $g['n']++;
                if (($r['sev'] === 'critical') && $g['sev'] !== 'critical') {
                    $g['sev'] = 'critical';
                }
                if ($r['status'] !== 'resolved') {
                    $g['status'] = $r['status'];
                }
                unset($g);
                continue;
            }
            $open[$key] = count($groups);
            $groups[] = $r + ['title' => $what, 'last' => $r['ts'], 'n' => 1];
            $groups[count($groups) - 1]['title'] = $what;
        }
        $out['incidentsDetections'] = $out['incidentsTotal'];
        $out['incidentsTotal'] = count($groups);
        $out['incidents'] = array_slice($groups, 0, self::MAX_LIST_ROWS);
        return $out;
    }

    private static function ticketCols(): string
    {
        return 'id, ticket_no, title, category, source, priority, status, created_at, resolved_at, closed_at, response_due_at,'
             . ' resolution_due_at, first_response_at, response_breached, resolution_breached, assignee_name, location, camera';
    }

    /** SLA breach flags computed live (same rule as Tickets::slaState). */
    private static function breach(array $t, int $now): array
    {
        $calc = static function ($due, $met) use ($now): bool {
            $d = $due ? (strtotime((string) $due) ?: null) : null;
            $m = $met ? (strtotime((string) $met) ?: null) : null;
            return $d !== null && ($m !== null ? $m > $d : $now > $d);
        };
        return [
            'response'   => $calc($t['response_due_at'] ?? null, $t['first_response_at'] ?? null) || (int) ($t['response_breached'] ?? 0) === 1,
            'resolution' => $calc($t['resolution_due_at'] ?? null, $t['resolved_at'] ?? null) || (int) ($t['resolution_breached'] ?? 0) === 1,
        ];
    }

    private static function collectTickets(array $config, PDO $pdo, string $date): array
    {
        $a   = $date . ' 00:00:00';
        $b   = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $now = time();
        $cols = self::ticketCols();
        $q = static function (string $where, array $args, int $limit) use ($pdo, $cols): array {
            $st = $pdo->prepare('SELECT ' . $cols . ' FROM tickets WHERE ' . $where . ' ORDER BY id LIMIT ' . $limit);
            $st->execute($args);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        $created  = $q('created_at >= :a AND created_at < :b', ['a' => $a, 'b' => $b], 3000);
        $resolved = $q('(resolved_at >= :a AND resolved_at < :b) OR (closed_at >= :a2 AND closed_at < :b2)',
                       ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b], 3000);
        $open     = $q("status NOT IN ('resolved', 'closed')", [], 5000);

        $prio = ['critical', 'high', 'medium', 'low'];
        $stat = ['new', 'ack', 'in_progress'];
        $matrix = [];
        foreach ($prio as $p) {
            $matrix[$p] = array_fill_keys($stat, 0);
        }
        $overdue = [];
        $openRespBreach = $openResBreach = 0;
        foreach ($open as $t) {
            $p = in_array($t['priority'], $prio, true) ? $t['priority'] : 'medium';
            $s = (string) $t['status'];
            $matrix[$p][$s] = ($matrix[$p][$s] ?? 0) + 1;
            $br = self::breach($t, $now);
            $openRespBreach += $br['response'] ? 1 : 0;
            $openResBreach  += $br['resolution'] ? 1 : 0;
            if ($br['response'] || $br['resolution']) {
                $overdue[] = $t + ['_br' => $br];
            }
        }
        $createdBreach = 0;
        $byPrio = array_fill_keys($prio, 0);
        $byCat  = [];
        $list   = [];
        foreach ($created as $t) {
            $br = self::breach($t, $now);
            $createdBreach += ($br['response'] || $br['resolution']) ? 1 : 0;
            $byPrio[$t['priority']] = ($byPrio[$t['priority']] ?? 0) + 1;
            $byCat[(string) $t['category']] = ($byCat[(string) $t['category']] ?? 0) + 1;
            if (count($list) < self::MAX_TICKET_ROWS) {
                $list[] = $t + ['_br' => $br];
            }
        }
        arsort($byCat);
        $rank = array_flip($prio);
        usort($overdue, static fn ($x, $y) => [$rank[$x['priority']] ?? 9, (string) $x['created_at']] <=> [$rank[$y['priority']] ?? 9, (string) $y['created_at']]);
        $res = [];
        foreach ($resolved as $t) {
            $c = strtotime((string) $t['created_at']) ?: 0;
            $r = strtotime((string) ($t['resolved_at'] ?: $t['closed_at'])) ?: 0;
            if ($c && $r >= $c) {
                $res[] = ($r - $c) / 60;
            }
        }
        return [
            'created' => count($created), 'resolved' => count($resolved), 'open' => count($open),
            'createdBreach' => $createdBreach, 'openRespBreach' => $openRespBreach, 'openResBreach' => $openResBreach,
            'mttrMin' => $res ? round(array_sum($res) / count($res)) : null,
            'byPrio' => $byPrio, 'byCat' => $byCat, 'matrix' => $matrix,
            'list' => $list, 'overdue' => array_slice($overdue, 0, self::MAX_TICKET_ROWS), 'overdueTotal' => count($overdue),
        ];
    }

    /** Server health as of build time. Every check is isolated: one failure never breaks the report. */
    private static function collectHealth(array $config, PDO $pdo, string $date, array $alerts = []): array
    {
        $root   = dirname(__DIR__);
        $checks = [];
        $cams   = [];
        $add = static function (string $name, callable $fn) use (&$checks): void {
            try {
                [$status, $detail] = $fn();
            } catch (Throwable $e) {
                [$status, $detail] = ['WARN', 'check failed: ' . mb_substr($e->getMessage(), 0, 160)];
            }
            $checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
        };

        $add('Database', static function () use ($pdo): array {
            $pdo->query('SELECT 1')->fetchColumn();
            return ['OK', 'Connected (' . (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) . ')'];
        });

        $add('Detections received', static function () use ($pdo): array {
            $last = (string) ($pdo->query('SELECT MAX(received_at) FROM events')->fetchColumn() ?: '');
            if ($last === '') {
                return ['FAIL', 'No detections stored yet'];
            }
            $age = time() - (strtotime($last) ?: 0);
            $txt = 'Last detection received ' . $last . ' (' . self::ago($age) . ' ago)';
            return [$age <= 7200 ? 'OK' : ($age <= 86400 ? 'WARN' : 'FAIL'), $txt];
        });

        $add('Vision AI event pull (cron)', static function () use ($config, $root): array {
            require_once __DIR__ . '/VaiEvents.php';
            if (!VaiEvents::enabled($config)) {
                return ['OK', 'Not used (detection source: ' . (string) ($config['detection']['source'] ?? 'sense') . ')'];
            }
            $st  = VaiEvents::state($root . '/storage');
            $run = (int) ($st['last_run'] ?? 0);
            if ($run === 0) {
                return ['FAIL', 'Never ran — check the every-minute cron (/api/pipeline/run)'];
            }
            $age = time() - $run;
            $okAge = time() - (int) ($st['last_ok'] ?? 0);
            $stats = (array) ($st['last_stats'] ?? []);
            $txt = 'Last run ' . self::ago($age) . ' ago, last success ' . (!empty($st['last_ok']) ? self::ago($okAge) . ' ago' : 'never')
                 . (isset($stats['stored']) ? ' · last run stored ' . (int) $stats['stored'] . ' of ' . (int) ($stats['seen'] ?? 0) : '');
            $err = trim((string) ($st['last_error'] ?? ''));
            if ($age > 1800) {
                return ['FAIL', $txt . ' — cron not running'];
            }
            if ($age > 300) {
                return ['WARN', $txt . ' — cron late (> 5 min)'];
            }
            if ($err !== '') {
                return ['WARN', $txt . ' · last error: ' . mb_substr($err, 0, 160)];
            }
            return ['OK', $txt];
        });

        $add('Cameras online', static function () use ($config, $alerts, &$cams): array {
            require_once __DIR__ . '/LiveBridge.php';
            require_once __DIR__ . '/EventStore.php';
            $fleet = LiveBridge::fleetRows($config, false);
            if (!$fleet) {
                return ['WARN', 'No camera registry cached yet (open the Live view once to load it)'];
            }
            $by = (array) ($alerts['byStream'] ?? []);
            $off = [];
            $on = 0;
            foreach ($fleet as $r) {
                $ser = EventStore::streamLabel((string) ($r['serial'] ?? ''));
                $liv = (string) ($r['stream'] ?? '') !== '' ? EventStore::streamLabel((string) $r['stream']) : '';
                $n   = (int) ($by[$ser] ?? 0) + ($liv !== '' && $liv !== $ser ? (int) ($by[$liv] ?? 0) : 0);
                $online = isset($r['online']) ? (bool) $r['online'] : null;
                $name = trim((string) ($r['name'] ?? '')) ?: strtoupper($ser);
                $cams[] = ['name' => $name, 'serial' => (string) ($r['serial'] ?? ''), 'online' => $online, 'detections' => $n];
                if ($online === false) {
                    $off[] = $name;
                } else {
                    $on++;
                }
            }
            $n = count($fleet);
            if ($off) {
                return [$on === 0 ? 'FAIL' : 'WARN', $on . ' of ' . $n . ' online · offline: ' . implode(', ', array_slice($off, 0, 12)) . (count($off) > 12 ? ' …' : '')];
            }
            return ['OK', 'All ' . $n . ' cameras online (registry cache)'];
        });

        $add('Detections per camera (report day)', static function () use ($alerts, &$cams): array {
            if (isset($alerts['error'])) {
                return ['WARN', 'Detections unavailable: ' . $alerts['error']];
            }
            if (!$cams) {
                return ['OK', (int) ($alerts['total'] ?? 0) . ' detections from ' . count((array) ($alerts['byCam'] ?? [])) . ' camera(s)'];
            }
            $zero = array_values(array_map(static fn ($c) => $c['name'], array_filter($cams, static fn ($c) => $c['detections'] === 0)));
            if ($zero) {
                return ['WARN', count($zero) . ' camera(s) with no detections: ' . implode(', ', array_slice($zero, 0, 12)) . (count($zero) > 12 ? ' …' : '')];
            }
            return ['OK', 'Every camera reported detections (' . (int) ($alerts['total'] ?? 0) . ' total)'];
        });

        $add('E-mail', static function () use ($config): array {
            require_once __DIR__ . '/Mailer.php';
            $m = new Mailer($config['mail'] ?? []);
            if (!$m->enabled()) {
                return ['FAIL', 'System e-mail is switched off'];
            }
            if (!$m->canSend()) {
                return ['FAIL', 'SMTP not configured'];
            }
            $tail = $m->logTail(20);
            $fails = count(array_filter($tail, static fn ($l) => str_contains((string) $l, "\tfail\t")));
            return [$fails > 0 ? 'WARN' : 'OK', 'SMTP configured' . ($fails > 0 ? ' · ' . $fails . ' of the last ' . count($tail) . ' sends failed' : '')];
        });

        $add('Database & storage size', static function () use ($config, $pdo): array {
            require_once __DIR__ . '/Retention.php';
            $s = (new Retention($pdo, $config))->storage();
            return ['OK', 'DB ' . self::bytes((int) $s['db_bytes']) . ' · total ' . self::bytes((int) $s['total_bytes'])
                . ' · ' . number_format((int) $s['events']) . ' events (' . $s['events_per_day'] . '/day)'
                . ' · retention ' . ((int) $s['retention_days'] > 0 ? (int) $s['retention_days'] . ' days' : 'off')];
        });

        $add('Disk space', static function () use ($root): array {
            $free = @disk_free_space($root);
            if ($free === false) {
                return ['OK', 'Not reported by the host'];
            }
            $tot = @disk_total_space($root);
            $txt = self::bytes((int) $free) . ' free' . ($tot ? ' of ' . self::bytes((int) $tot) : '');
            return [$free < 1073741824 ? 'FAIL' : ($free < 5368709120 ? 'WARN' : 'OK'), $txt];
        });

        $add('PHP', static function (): array {
            $ok = version_compare(PHP_VERSION, '8.1.0', '>=');
            return [$ok ? 'OK' : 'WARN', 'PHP ' . PHP_VERSION . ' · memory_limit ' . (string) ini_get('memory_limit')
                . (function_exists('curl_init') ? '' : ' · cURL missing')];
        });

        $add('AI assistant key', static function () use ($config): array {
            require_once __DIR__ . '/Claude.php';
            return Claude::fromConfig($config)->ready() ? ['OK', 'AI key configured'] : ['WARN', 'AI key not configured'];
        });

        $add('Ticket SLA', static function () use ($pdo): array {
            $now = time();
            $n = $crit = 0;
            foreach ($pdo->query("SELECT priority, response_due_at, first_response_at, resolution_due_at, resolved_at, response_breached, resolution_breached FROM tickets WHERE status NOT IN ('resolved', 'closed') LIMIT 5000") as $t) {
                $br = self::breach($t, $now);
                if ($br['response'] || $br['resolution']) {
                    $n++;
                    $crit += $t['priority'] === 'critical' ? 1 : 0;
                }
            }
            return [$n > 0 ? 'WARN' : 'OK', $n > 0 ? $n . ' open ticket(s) past SLA' . ($crit ? ' (' . $crit . ' critical)' : '') : 'No open ticket past SLA'];
        });

        $rank = ['OK' => 0, 'WARN' => 1, 'FAIL' => 2];
        $overall = 'OK';
        foreach ($checks as $c) {
            if (($rank[$c['status']] ?? 0) > $rank[$overall]) {
                $overall = $c['status'];
            }
        }
        usort($cams, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return ['overall' => $overall, 'checks' => $checks, 'cameras' => $cams, 'at' => date('Y-m-d H:i:s')];
    }

    // ── Summary + e-mail body ────────────────────────────────

    /** Key numbers from the collected data (also usable on sample arrays). */
    public static function summarize(array $data, string $date): array
    {
        $a  = (array) ($data['attendance'] ?? []);
        $al = (array) ($data['alerts'] ?? []);
        $t  = (array) ($data['tickets'] ?? []);
        $h  = (array) ($data['health'] ?? []);
        $k  = (array) ($a['kpi'] ?? []);
        $topMod = '';
        foreach ((array) ($al['byMod'] ?? []) as $m => $n) {
            if ($m !== 'face') {
                $topMod = (self::MOD_LABELS[$m] ?? ucfirst((string) $m)) . ' (' . $n . ')';
                break;
            }
        }
        return [
            'date' => $date,
            'attendance' => isset($a['error']) ? ['error' => $a['error']] : [
                'scheduled' => (int) ($k['total'] ?? 0), 'present' => (int) ($k['present'] ?? 0), 'late' => (int) ($k['late'] ?? 0),
                'absent' => (int) ($k['absent'] ?? 0), 'missingOut' => (int) ($k['missingOut'] ?? 0), 'off' => (int) ($k['off'] ?? 0),
                'otPeople' => (int) ($k['otPeople'] ?? 0), 'otHours' => round(((int) ($k['otMin'] ?? 0)) / 60, 1),
                'rate' => !empty($k['total']) ? round(100 * (int) $k['present'] / (int) $k['total'], 1) : null,
            ],
            'alerts' => isset($al['error']) ? ['error' => $al['error']] : [
                'total' => (int) ($al['total'] ?? 0), 'highCrit' => (int) ($al['highCrit'] ?? 0),
                'critical' => (int) ($al['bySev']['critical'] ?? 0), 'strangers' => (int) ($al['strangers'] ?? 0),
                'recognitions' => (int) ($al['recognitions'] ?? 0), 'unresolved' => (int) (($al['byStatus']['open'] ?? 0) + ($al['byStatus']['ack'] ?? 0)),
                'topModule' => $topMod,
            ],
            'tickets' => isset($t['error']) ? ['error' => $t['error']] : [
                'created' => (int) ($t['created'] ?? 0), 'resolved' => (int) ($t['resolved'] ?? 0), 'open' => (int) ($t['open'] ?? 0),
                'overdue' => (int) ($t['overdueTotal'] ?? 0), 'createdBreach' => (int) ($t['createdBreach'] ?? 0),
            ],
            'health' => [
                'overall' => (string) ($h['overall'] ?? 'WARN'),
                'issues' => array_values(array_map(static fn ($c) => ['name' => $c['name'], 'status' => $c['status'], 'detail' => $c['detail']],
                    array_filter((array) ($h['checks'] ?? []), static fn ($c) => ($c['status'] ?? 'OK') !== 'OK'))),
                'checks' => count((array) ($h['checks'] ?? [])),
            ],
        ];
    }

    /** HTML body (lib/EmailTemplate.php). */
    public static function emailHtml(array $s, string $date, int $attached = 4, array $errors = []): string
    {
        require_once __DIR__ . '/EmailTemplate.php';
        $section = static fn (string $t) => '<div style="font-family:Arial,Helvetica,sans-serif;font-size:11px;'
            . 'font-weight:bold;letter-spacing:1.5px;color:#868DA8;margin:16px 0 4px;">' . htmlspecialchars(strtoupper($t)) . '</div>';
        $err = static fn (string $m) => EmailTemplate::rows([['Unavailable', $m, '#E23434']]);
        $day = date('l, j F Y', strtotime($date));

        $a = $s['attendance'] ?? [];
        $attHtml = isset($a['error']) ? $err((string) $a['error']) : EmailTemplate::rows([
            ['Present', $a['present'] . ' of ' . $a['scheduled'] . ($a['rate'] !== null ? '  (' . $a['rate'] . '%)' : '')],
            ['Late', (string) $a['late'], $a['late'] > 0 ? '#E77320' : null],
            ['Absent', (string) $a['absent'], $a['absent'] > 0 ? '#E23434' : null],
            ['Missing clock-out', (string) $a['missingOut']],
            ['Overtime', $a['otPeople'] . ' people · ' . $a['otHours'] . ' h'],
        ]);
        $al = $s['alerts'] ?? [];
        $alHtml = isset($al['error']) ? $err((string) $al['error']) : EmailTemplate::rows(array_values(array_filter([
            ['Detections', (string) $al['total']],
            ['High / critical incidents', $al['highCrit'] . ($al['critical'] ? '  (' . $al['critical'] . ' critical)' : ''), $al['highCrit'] > 0 ? '#E77320' : null],
            ['Stranger faces', (string) $al['strangers'], $al['strangers'] > 0 ? '#E23434' : null],
            ['Still open / acknowledged', (string) $al['unresolved']],
            ['Employee recognitions', (string) $al['recognitions']],
            $al['topModule'] !== '' ? ['Most frequent', $al['topModule']] : null,
        ])));
        $t = $s['tickets'] ?? [];
        $tHtml = isset($t['error']) ? $err((string) $t['error']) : EmailTemplate::rows([
            ['Created', (string) $t['created']],
            ['Resolved / closed', (string) $t['resolved']],
            ['Open backlog', (string) $t['open']],
            ['Open past SLA', (string) $t['overdue'], $t['overdue'] > 0 ? '#E23434' : null],
        ]);
        $h = $s['health'] ?? ['overall' => 'WARN', 'issues' => []];
        $hRows = [['Overall', (string) $h['overall'], self::ST_COLORS[$h['overall']] ?? null]];
        foreach (array_slice((array) $h['issues'], 0, 10) as $i) {
            $hRows[] = [$i['status'] . ' · ' . $i['name'], mb_substr((string) $i['detail'], 0, 160), self::ST_COLORS[$i['status']] ?? null];
        }
        if (count($hRows) === 1) {
            $hRows[] = ['Checks', 'All ' . (int) ($h['checks'] ?? 0) . ' checks passed', '#199468'];
        }

        $html = EmailTemplate::heading('Daily report — ' . $day)
            . EmailTemplate::sub('Previous-day summary · generated ' . date('Y-m-d H:i') . ' MYT')
            . $section('1 · Attendance') . $attHtml
            . $section('2 · Alerts') . $alHtml
            . $section('3 · Tickets') . $tHtml
            . $section('4 · Server health (now)') . EmailTemplate::rows($hRows)
            . EmailTemplate::p('<b>' . $attached . ' PDF report' . ($attached === 1 ? '' : 's') . ' attached</b> — attendance, alerts, tickets and server health for ' . htmlspecialchars($day) . '.')
            . ($errors ? EmailTemplate::note(implode(' · ', $errors), 'NOT ATTACHED') : '')
            . '<div style="margin-top:18px">' . EmailTemplate::buttons([['Open Dashboard', EmailTemplate::host() . '/', true]]) . '</div>';
        return EmailTemplate::shell(
            'Daily report ' . date('j M Y', strtotime($date)) . ' — ' . (isset($a['error']) ? '' : $a['present'] . ' present, ')
                . (isset($al['error']) ? '' : $al['highCrit'] . ' high/critical alerts, ') . 'server ' . $h['overall'],
            'DAILY REPORT', EmailTemplate::COLORS['brand'], $html,
            'Daily report from <b>Kian Joo VisionAI Monitoring</b>, sent every morning for the previous day. Recipients are managed under <b>Settings &rsaquo; Auto Reports</b>.'
        );
    }

    // ── PDF renderers (plain arrays in, PDF bytes out) ───────

    public static function render(string $kind, array $data, string $date): string
    {
        return match ($kind) {
            'attendance' => self::renderAttendance($data, $date),
            'alerts'     => self::renderAlerts($data, $date),
            'tickets'    => self::renderTickets($data, $date),
            'health'     => self::renderHealth($data, $date),
            default      => throw new InvalidArgumentException('unknown report kind ' . $kind),
        };
    }

    public static function renderAttendance(array $d, string $date): string
    {
        if (isset($d['error'])) {
            return self::toPdf(self::page('Attendance Report', $date, self::errorBox($d['error'])), 'landscape');
        }
        $k = (array) ($d['kpi'] ?? []);
        $rows = (array) ($d['rows'] ?? []);
        $hm = static fn ($t) => $t ? substr((string) $t, 11, 5) : '—';
        $statusTxt = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'pending' => 'Not yet in', 'off' => 'Off day'];
        $flagTxt   = ['missing_out' => 'Missing clock-out', 'early_out' => 'Early clock-out', 'off_day' => 'Worked on off day'];
        $stColor   = ['present' => '#199468', 'late' => '#E77320', 'absent' => '#E23434', 'pending' => '#868DA8', 'off' => '#868DA8'];
        $total = (int) ($k['total'] ?? 0);

        $body = self::tiles([
            ['Scheduled', $total, '#3826F2'],
            ['Present', (int) ($k['present'] ?? 0), '#199468', $total ? round(100 * (int) ($k['present'] ?? 0) / $total) . '%' : ''],
            ['Late', (int) ($k['late'] ?? 0), '#E77320'],
            ['Absent', (int) ($k['absent'] ?? 0), '#E23434'],
            ['Missing clock-out', (int) ($k['missingOut'] ?? 0), '#D89A16'],
            ['Off day', (int) ($k['off'] ?? 0), '#525A78'],
            ['Overtime', (int) ($k['otPeople'] ?? 0), '#3826F2', round(((int) ($k['otMin'] ?? 0)) / 60, 1) . ' h'],
        ]);
        if (isset($d['enrolled'])) {
            $body .= '<p class="muted">' . (int) $d['enrolled'] . ' enrolled people · ' . count($rows) . ' active employees in the register'
                . (!empty($k['unknown']) ? ' · ' . (int) $k['unknown'] . ' unknown face(s) seen' : '') . '</p>';
        }

        $absent = array_values(array_filter($rows, static fn ($r) => $r['status'] === 'absent'));
        $late   = array_values(array_filter($rows, static fn ($r) => $r['status'] === 'late'));
        usort($late, static fn ($a, $b) => $b['lateMin'] <=> $a['lateMin']);

        $body .= '<h2>Absent (' . count($absent) . ')</h2>';
        $dp = static fn (array $r) => trim($r['department'] . ($r['department'] !== '' && $r['plant'] !== '' ? ' · ' : '') . $r['plant']);
        $body .= $absent ? self::table(['Staff ID', 'Employee', 'Department · Plant', 'Shift'],
            array_map(static fn ($r) => [$r['staffId'], $r['name'], $dp($r), $r['shift']], array_slice($absent, 0, self::MAX_LIST_ROWS)),
            count($absent)) : '<p class="muted">Nobody absent.</p>';

        $body .= '<h2>Late (' . count($late) . ')</h2>';
        $body .= $late ? self::table(['Staff ID', 'Employee', 'Department · Plant', 'Shift', 'Clock-in (late)'],
            array_map(static fn ($r) => [$r['staffId'], $r['name'], $dp($r), $r['shift'], $hm($r['clockIn']) . '  (+' . $r['lateMin'] . ' min)'],
                array_slice($late, 0, self::MAX_LIST_ROWS)), count($late)) : '<p class="muted">Nobody late.</p>';

        $body .= '<h2 class="pb">Full register (' . count($rows) . ')</h2>';
        $full = [];
        foreach (array_slice($rows, 0, self::MAX_ATT_ROWS) as $r) {
            $col = $stColor[$r['status']] ?? '#525A78';
            $full[] = [
                $r['staffId'], $r['name'], $dp($r), $r['shift'],
                ($r['clockIn'] || $r['clockOut']) ? $hm($r['clockIn']) . ' – ' . $hm($r['clockOut']) . ($r['hours'] !== null ? '  (' . $r['hours'] . ' h)' : '') : '—',
                ['html' => '<b style="color:' . $col . '">' . self::h($statusTxt[$r['status']] ?? $r['status']) . '</b>'],
                ($r['lateMin'] || $r['otMin']) ? ($r['lateMin'] ?: '–') . ' / ' . ($r['otMin'] ?: '–') : '',
                implode('; ', array_map(static fn ($x) => $flagTxt[$x] ?? (string) $x, $r['flags'])),
            ];
        }
        $body .= $rows ? self::table(['Staff ID', 'Employee', 'Department · Plant', 'Shift', 'In – Out (hours)', 'Status', 'Late / OT (min)', 'Exceptions'],
            $full, count($rows), [6], 'small') : '<p class="muted">No active employees.</p>';

        return self::toPdf(self::page('Attendance Report', $date, $body), 'landscape');
    }

    public static function renderAlerts(array $d, string $date): string
    {
        if (isset($d['error'])) {
            return self::toPdf(self::page('Alert Report', $date, self::errorBox($d['error'])), 'portrait');
        }
        $sev = (array) ($d['bySev'] ?? []);
        $body = self::tiles([
            ['Detections', (int) ($d['total'] ?? 0), '#3826F2'],
            ['Critical', (int) ($sev['critical'] ?? 0), '#E23434'],
            ['High', (int) ($sev['high'] ?? 0), '#E77320'],
            ['Strangers', (int) ($d['strangers'] ?? 0), '#E23434'],
            ['Recognitions', (int) ($d['recognitions'] ?? 0), '#199468'],
            ['Ticketed', (int) ($d['ticketed'] ?? 0), '#525A78'],
        ]);
        $st = (array) ($d['byStatus'] ?? []);
        $body .= '<p class="muted">Status now: ' . (int) ($st['open'] ?? 0) . ' open · ' . (int) ($st['ack'] ?? 0) . ' acknowledged · '
            . (int) ($st['resolved'] ?? 0) . ' resolved. Employee face recognitions are counted in the totals only (they feed attendance).'
            . (!empty($d['truncatedScan']) ? ' <b>Scan capped at ' . number_format(self::MAX_SCAN) . ' events.</b>' : '') . '</p>';

        $total = max(1, (int) ($d['total'] ?? 0));
        $modRows = [];
        foreach ((array) ($d['byMod'] ?? []) as $m => $n) {
            $modRows[] = [self::MOD_LABELS[$m] ?? ucfirst((string) $m), (string) $n, round(100 * $n / $total) . '%'];
        }
        $sevRows = [];
        foreach (self::SEV_ORDER as $s) {
            $n = (int) ($sev[$s] ?? 0);
            $sevRows[] = [['html' => '<b style="color:' . self::SEV_COLORS[$s] . '">' . ucfirst($s) . '</b>'], (string) $n, round(100 * $n / $total) . '%'];
        }
        $body .= '<table class="layout"><tr><td style="width:50%;padding-right:8px">'
            . '<h2>By module</h2>' . ($modRows ? self::table(['Module', 'Count', 'Share'], $modRows, null, [1, 2]) : '<p class="muted">No detections.</p>')
            . '</td><td style="width:50%;padding-left:8px">'
            . '<h2>By severity</h2>' . self::table(['Severity', 'Count', 'Share'], $sevRows, null, [1, 2])
            . '</td></tr></table>';

        $camRows = [];
        foreach (array_slice((array) ($d['byCam'] ?? []), 0, 40, true) as $c => $n) {
            $camRows[] = [(string) $c, (string) $n, round(100 * $n / $total) . '%'];
        }
        $body .= '<h2>By camera</h2>' . ($camRows ? self::table(['Camera', 'Detections', 'Share'], $camRows, count((array) ($d['byCam'] ?? [])), [1, 2]) : '<p class="muted">No detections.</p>');

        $hours = (array) ($d['byHour'] ?? []);
        if (array_sum($hours) > 0) {
            $max = max(1, max($hours));
            $cells = '';
            $labels = '';
            for ($i = 0; $i < 24; $i++) {
                $n = (int) ($hours[$i] ?? 0);
                $h = (int) round(60 * $n / $max);
                $cells .= '<td class="bar"><div class="num">' . ($n ?: '') . '</div><div style="height:' . max(1, $h) . 'px;background:' . ($n ? '#3826F2' : '#E2E5F1') . '"></div></td>';
                $labels .= '<td class="bl">' . sprintf('%02d', $i) . '</td>';
            }
            $body .= '<h2>By hour</h2><table class="hours"><tr>' . $cells . '</tr><tr>' . $labels . '</tr></table>';
        }

        $inc = (array) ($d['incidents'] ?? []);
        $body .= '<h2 class="pb">High / critical incidents &amp; stranger faces (' . (int) ($d['incidentsTotal'] ?? count($inc)) . ' incidents'
            . (isset($d['incidentsDetections']) ? ' from ' . number_format((int) $d['incidentsDetections']) . ' detections' : '') . ')</h2>'
            . '<p class="muted">Repeated detections of the same violation on the same camera (and person) within 10 minutes are one row.</p>';
        $body .= $inc ? self::table(['Time', 'Detections', 'Camera', 'Module', 'Severity', 'Title', 'Person', 'Status'],
            array_map(static fn ($r) => [
                date('H:i', (int) $r['ts']) . (isset($r['last']) && (int) $r['last'] - (int) $r['ts'] >= 60 ? '–' . date('H:i', (int) $r['last']) : ''),
                (string) ($r['n'] ?? 1), $r['camera'], self::MOD_LABELS[$r['mod']] ?? ucfirst((string) $r['mod']),
                ['html' => '<b style="color:' . (self::SEV_COLORS[$r['sev']] ?? '#525A78') . '">' . self::h(ucfirst((string) $r['sev'])) . '</b>'],
                $r['title'], $r['person'], ucfirst((string) $r['status']) . ($r['ticket'] !== '' ? ' · ' . $r['ticket'] : ''),
            ], $inc), (int) ($d['incidentsTotal'] ?? count($inc)), [], 'small')
            : '<p class="muted">No high or critical incidents and no stranger faces.</p>';

        return self::toPdf(self::page('Alert Report', $date, $body), 'portrait');
    }

    public static function renderTickets(array $d, string $date): string
    {
        if (isset($d['error'])) {
            return self::toPdf(self::page('Ticket Report', $date, self::errorBox($d['error'])), 'landscape');
        }
        $body = self::tiles([
            ['Created', (int) ($d['created'] ?? 0), '#3826F2'],
            ['Resolved / closed', (int) ($d['resolved'] ?? 0), '#199468'],
            ['Open backlog', (int) ($d['open'] ?? 0), '#525A78'],
            ['Open past SLA', (int) ($d['overdueTotal'] ?? 0), '#E23434'],
            ['New tickets past SLA', (int) ($d['createdBreach'] ?? 0), '#E77320'],
            ['Avg resolve time', isset($d['mttrMin']) ? self::mins((int) $d['mttrMin']) : '—', '#525A78'],
        ]);
        $body .= '<p class="muted">Open tickets past SLA: ' . (int) ($d['openRespBreach'] ?? 0) . ' response · ' . (int) ($d['openResBreach'] ?? 0) . ' resolution.</p>';

        $mx = [];
        $stat = ['new', 'ack', 'in_progress'];
        foreach ((array) ($d['matrix'] ?? []) as $p => $byS) {
            $row = [['html' => '<b style="color:' . (self::SEV_COLORS[$p] ?? '#525A78') . '">' . self::h(ucfirst((string) $p)) . '</b>']];
            $sum = 0;
            foreach ($stat as $s) {
                $row[] = (string) (int) ($byS[$s] ?? 0);
                $sum += (int) ($byS[$s] ?? 0);
            }
            $row[] = ['html' => '<b>' . $sum . '</b>'];
            $mx[] = $row;
        }
        $created = [];
        foreach ((array) ($d['byPrio'] ?? []) as $p => $n) {
            $created[] = [ucfirst((string) $p), (string) $n];
        }
        foreach (array_slice((array) ($d['byCat'] ?? []), 0, 8, true) as $c => $n) {
            $created[] = ['Category: ' . str_replace('_', ' ', (string) $c), (string) $n];
        }
        $body .= '<table class="layout"><tr><td style="width:55%;padding-right:8px">'
            . '<h2>Open backlog by priority &amp; status</h2>' . self::table(['Priority', 'New', 'Acknowledged', 'In progress', 'Total'], $mx, null, [1, 2, 3, 4])
            . '</td><td style="width:45%;padding-left:8px">'
            . '<h2>Created on the day</h2>' . ($created ? self::table(['Breakdown', 'Count'], $created, null, [1]) : '<p class="muted">None.</p>')
            . '</td></tr></table>';

        $fmt = static function (array $t, bool $age = false): array {
            $br = (array) ($t['_br'] ?? []);
            $sla = trim((!empty($br['response']) ? 'Response ' : '') . (!empty($br['resolution']) ? 'Resolution' : ''));
            return [
                (string) ($t['ticket_no'] ?? $t['id'] ?? ''), mb_substr((string) ($t['title'] ?? ''), 0, 90),
                ['html' => '<b style="color:' . (self::SEV_COLORS[$t['priority'] ?? ''] ?? '#525A78') . '">' . self::h(ucfirst((string) ($t['priority'] ?? ''))) . '</b>'],
                str_replace('_', ' ', (string) ($t['status'] ?? '')), str_replace('_', ' ', (string) ($t['category'] ?? '')),
                (string) ($t['assignee_name'] ?? '') ?: '—', (string) ($t['location'] ?? '') ?: ((string) ($t['camera'] ?? '') ?: '—'),
                $age ? substr((string) ($t['created_at'] ?? ''), 0, 16) : substr((string) ($t['created_at'] ?? ''), 11, 5),
                $sla !== '' ? ['html' => '<b style="color:#E23434">' . self::h($sla) . '</b>'] : 'OK',
            ];
        };
        $list = (array) ($d['list'] ?? []);
        $body .= '<h2>Tickets created on the day (' . (int) ($d['created'] ?? count($list)) . ')</h2>';
        $body .= $list ? self::table(['Ticket', 'Title', 'Priority', 'Status', 'Category', 'Assignee', 'Location', 'Created', 'SLA breach'],
            array_map(static fn ($t) => $fmt($t), $list), (int) ($d['created'] ?? count($list)), [], 'small') : '<p class="muted">No tickets created.</p>';

        $od = (array) ($d['overdue'] ?? []);
        $body .= '<h2>Open tickets past SLA (' . (int) ($d['overdueTotal'] ?? count($od)) . ')</h2>';
        $body .= $od ? self::table(['Ticket', 'Title', 'Priority', 'Status', 'Category', 'Assignee', 'Location', 'Created', 'SLA breach'],
            array_map(static fn ($t) => $fmt($t, true), $od), (int) ($d['overdueTotal'] ?? count($od)), [], 'small') : '<p class="muted">No open ticket is past its SLA.</p>';

        return self::toPdf(self::page('Ticket Report', $date, $body), 'landscape');
    }

    public static function renderHealth(array $d, string $date): string
    {
        $overall = (string) ($d['overall'] ?? 'WARN');
        $checks  = (array) ($d['checks'] ?? []);
        $cnt = ['OK' => 0, 'WARN' => 0, 'FAIL' => 0];
        foreach ($checks as $c) {
            $cnt[$c['status']] = ($cnt[$c['status']] ?? 0) + 1;
        }
        $body = self::tiles([
            ['Overall', $overall, self::ST_COLORS[$overall] ?? '#525A78'],
            ['OK', $cnt['OK'], '#199468'],
            ['Warnings', $cnt['WARN'], '#D89A16'],
            ['Failures', $cnt['FAIL'], '#E23434'],
        ]);
        $body .= '<p class="muted">Status as of ' . self::h((string) ($d['at'] ?? date('Y-m-d H:i:s'))) . ' (report day ' . self::h($date) . ').</p>';
        $body .= '<h2>Checks</h2>' . self::table(['Check', 'Status', 'Detail'], array_map(static fn ($c) => [
            ['html' => '<b>' . self::h((string) $c['name']) . '</b>'],
            ['html' => '<span class="chip" style="background:' . (self::ST_COLORS[$c['status']] ?? '#525A78') . '">' . self::h((string) $c['status']) . '</span>'],
            (string) $c['detail'],
        ], $checks));

        $cams = (array) ($d['cameras'] ?? []);
        if ($cams) {
            $body .= '<h2>Cameras — detections on the report day</h2>' . self::table(['Camera', 'Serial', 'Status', 'Detections'], array_map(static fn ($c) => [
                (string) $c['name'], (string) $c['serial'],
                $c['online'] === null ? 'Unknown' : ['html' => '<b style="color:' . ($c['online'] ? '#199468' : '#E23434') . '">' . ($c['online'] ? 'Online' : 'Offline') . '</b>'],
                (int) $c['detections'] === 0 ? ['html' => '<b style="color:#D89A16">0</b>'] : (string) $c['detections'],
            ], $cams), null, [3]);
        }
        return self::toPdf(self::page('Server Health Check', $date, $body), 'portrait');
    }

    // ── HTML / PDF helpers ───────────────────────────────────

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function errorBox(string $msg): string
    {
        return '<div class="err"><b>This report could not be built.</b><br>' . self::h($msg) . '</div>';
    }

    /** KPI tile row: [label, value, colour, optional sub-line]. */
    private static function tiles(array $tiles): string
    {
        $w = (int) floor(100 / max(1, count($tiles)));
        $out = '<table class="tiles"><tr>';
        foreach ($tiles as $t) {
            $out .= '<td style="width:' . $w . '%"><div class="tile" style="border-top:3px solid ' . $t[2] . '">'
                . '<div class="tv" style="color:' . $t[2] . '">' . self::h((string) $t[1]) . '</div>'
                . '<div class="tl">' . self::h((string) $t[0]) . (isset($t[3]) && $t[3] !== '' ? ' · ' . self::h((string) $t[3]) : '') . '</div>'
                . '</div></td>';
        }
        return $out . '</tr></table>';
    }

    /**
     * Zebra table. Cells are strings (escaped) or ['html' => raw].
     * $total > count($rows) adds a "+N more" line; $num = right-aligned column indexes.
     */
    private static function table(array $head, array $rows, ?int $total = null, array $num = [], string $cls = ''): string
    {
        $out = '<table class="grid ' . $cls . '"><thead><tr>';
        foreach ($head as $i => $hd) {
            $out .= '<th' . (in_array($i, $num, true) ? ' class="r"' : '') . '>' . self::h((string) $hd) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($rows as $n => $r) {
            $out .= '<tr' . ($n % 2 ? ' class="z"' : '') . '>';
            foreach (array_values($r) as $i => $c) {
                $txt = is_array($c) ? (string) ($c['html'] ?? '') : self::h((string) $c);
                $out .= '<td' . (in_array($i, $num, true) ? ' class="r"' : '') . '>' . $txt . '</td>';
            }
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';
        if ($total !== null && $total > count($rows)) {
            $out .= '<p class="more">+' . number_format($total - count($rows)) . ' more — see the dashboard for the full list.</p>';
        }
        return $out;
    }

    private static function page(string $title, string $date, string $body): string
    {
        $day = date('l, j F Y', strtotime($date));
        $css = '@page{margin:46pt 34pt 50pt 34pt}'
            . 'body{font-family:"DejaVu Sans",sans-serif;font-size:8.6pt;color:#1A2033}'
            . '.hdr{border-bottom:2px solid #0E1122;padding-bottom:6pt;margin-bottom:10pt}'
            . '.brand{font-size:8pt;font-weight:bold;letter-spacing:1.5pt;color:#3826F2}'
            . 'h1{font-size:17pt;margin:2pt 0 0;color:#0E1122}'
            . '.day{font-size:10pt;color:#525A78;margin-top:2pt}'
            . 'h2{font-size:10.5pt;color:#0E1122;margin:14pt 0 5pt;border-left:3px solid #3826F2;padding-left:6pt}'
            . '.pb{page-break-before:auto}'
            . 'table{border-collapse:collapse}'
            . 'table.tiles{width:100%;margin:0 0 6pt}table.tiles td{padding:0 3pt;vertical-align:top}'
            . '.tile{background:#F4F5FB;border:1px solid #E2E5F1;padding:7pt 8pt}'
            . '.tv{font-size:16pt;font-weight:bold;line-height:1.1}.tl{font-size:7.4pt;color:#525A78;margin-top:2pt}'
            . 'table.grid{width:100%;margin:0 0 4pt}'
            . 'table.grid th{background:#0E1122;color:#fff;font-size:7.6pt;text-align:left;padding:4pt 5pt;font-weight:bold}'
            . 'table.grid td{padding:2.5pt 5pt;border-bottom:1px solid #E7EAF4;vertical-align:top;line-height:1.15}'
            . 'table.grid tr.z td{background:#F6F7FC}'
            . 'table.grid.small td{font-size:7.4pt;padding:2pt 4pt}table.grid.small th{font-size:7.2pt;padding:3.5pt 4pt}'
            . '.r{text-align:right}'
            . 'table.layout{width:100%}table.layout td{vertical-align:top}'
            . 'table.hours{width:100%;table-layout:fixed}td.bar{vertical-align:bottom;padding:0 1pt;height:72px}'
            . 'td.bar .num{font-size:6pt;color:#525A78;text-align:center}td.bl{font-size:6pt;color:#868DA8;text-align:center}'
            . '.muted{color:#868DA8;font-size:7.8pt;margin:3pt 0 4pt}.more{color:#525A78;font-size:7.6pt;font-style:italic;margin:2pt 0 6pt}'
            . '.chip{color:#fff;font-weight:bold;font-size:7pt;padding:1.5pt 6pt}'
            . '.err{border:1px solid #E23434;background:#FDECEC;color:#8A1C1C;padding:10pt}';
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>'
            . '<div class="hdr"><div class="brand">KIAN JOO VISIONAI</div><h1>' . self::h($title) . '</h1>'
            . '<div class="day">' . self::h($day) . '</div></div>'
            . $body . '</body></html>';
    }

    private static function toPdf(string $html, string $orientation): string
    {
        $auto = __DIR__ . '/pdf/dompdf/autoload.inc.php';
        if (!is_file($auto)) {
            throw new RuntimeException('The PDF engine is not installed (lib/pdf/dompdf).');
        }
        require_once $auto;
        $lim = (string) ini_get('memory_limit');
        if ($lim !== '-1' && self::iniBytes($lim) < 512 * 1048576) {
            @ini_set('memory_limit', '512M');
        }
        $fontCache = dirname(__DIR__) . '/storage/pdf_fonts';
        if (!is_dir($fontCache)) {
            @mkdir($fontCache, 0775, true);
        }
        $opts = new \Dompdf\Options();
        $opts->setIsRemoteEnabled(false);
        $opts->setIsPhpEnabled(false);
        $opts->setIsJavascriptEnabled(false);
        $opts->setChroot([__DIR__ . '/pdf']);
        $opts->setFontCache(is_dir($fontCache) && is_writable($fontCache) ? $fontCache : sys_get_temp_dir());
        $opts->setTempDir(sys_get_temp_dir());
        $opts->setDefaultFont('DejaVu Sans');
        $opts->setDefaultPaperSize('a4');
        $dom = new \Dompdf\Dompdf($opts);
        $dom->loadHtml($html, 'UTF-8');
        $dom->setPaper('A4', $orientation);
        $dom->render();
        $gen = 'Generated ' . date('D, j M Y H:i') . ' MYT · Kian Joo VisionAI';
        $dom->getCanvas()->page_script(static function (int $pg, int $total, $c, $fm) use ($gen) {
            $w   = $c->get_width();
            $hgt = $c->get_height();
            $reg = $fm->getFont('DejaVu Sans');
            $grey = [0.42, 0.45, 0.50];
            $c->line(34, $hgt - 38, $w - 34, $hgt - 38, [0.80, 0.84, 0.89], 0.6);
            $c->text(34, $hgt - 32, $gen, $reg, 6.8, $grey);
            $pn = 'Page ' . $pg . ' of ' . $total;
            $c->text($w - 34 - $fm->getTextWidth($pn, $reg, 6.8), $hgt - 32, $pn, $reg, 6.8, $grey);
        });
        $bytes = (string) $dom->output();
        if (!str_starts_with($bytes, '%PDF')) {
            throw new RuntimeException('The PDF engine returned no document.');
        }
        return $bytes;
    }

    // ── small utils ──────────────────────────────────────────

    private static function storageDir(array $config): string
    {
        $raw = (string) ($config['storage']['raw_log'] ?? '');
        return $raw !== '' ? dirname($raw) : dirname(__DIR__) . '/storage';
    }

    private static function saveState(string $dir, array $st): void
    {
        $f = $dir . '/' . self::STATE;
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $f);
        } else {
            @file_put_contents($f, json_encode($st, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    }

    private static function cleanDate(string $d): string
    {
        $d = trim($d);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false) {
            return $d;
        }
        return date('Y-m-d', strtotime('yesterday'));
    }

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
        };
    }

    private static function bytes(int $b): string
    {
        foreach (['TB' => 1099511627776, 'GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $u => $f) {
            if ($b >= $f) {
                return round($b / $f, 1) . ' ' . $u;
            }
        }
        return $b . ' B';
    }

    private static function ago(int $s): string
    {
        $s = max(0, $s);
        return $s < 120 ? $s . ' s' : ($s < 7200 ? round($s / 60) . ' min' : ($s < 172800 ? round($s / 3600, 1) . ' h' : round($s / 86400) . ' days'));
    }

    private static function mins(int $m): string
    {
        return $m < 60 ? $m . ' min' : ($m < 2880 ? round($m / 60, 1) . ' h' : round($m / 1440, 1) . ' d');
    }
}
