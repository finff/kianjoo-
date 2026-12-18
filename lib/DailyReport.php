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
 *                       DB + storage, disk, PHP, AI key, SLA breaches) — as of build time,
 *                       plus server performance (PHP, memory, load, DB latency, build
 *                       time), storage breakdown (DB tables, storage/ folders, disk),
 *                       detection summary of the day (module / severity / camera / hour /
 *                       source, AI-verified vs rejected) and endpoint availability (the
 *                       site's own /api/health + configured upstreams, 5 s probes)
 *   + Attendance_<date>.csv — every enrolled person (absent and inactive included):
 *                       staff ID, name, position, department, plant, shift, status,
 *                       first / last detection (time, location, camera), hours, OT
 *
 * A SECOND e-mail goes out in the same run, right after the main report: the
 * POC KPI report (lib/PocScorecard.php scorecard + live evidence + AI accuracy
 * from lib/AiMetrics.php) with POC_KPI_<date>.pdf, ONLY to
 * reports.poc_recipients (default azri@weststar-engineering.com). Its outcome
 * is tracked apart in storage/daily_report_poc_last.json, so a failed POC mail
 * never resends the main report and vice versa. sendPoc() builds / sends it on
 * demand ($dry = build only).
 *
 * Triggered from the every-minute server cron (lib/CronJobs.php: bin/ai_worker.php,
 * /api/pipeline/run, /api/report/cron) and the dashboard poll (feed.php) through
 * maybeSend(), which self-throttles (one check / 60 s), holds a lock file so
 * parallel callers never double-send, and records the outcome per report date
 * in storage/daily_report_last.json:
 *   {date, sent_at, ok, error, recipients, attempts, last_try,   ← latest date
 *    history: {date: {sent_at, ok, error, recipients, attempts, last_try}}}
 * A failed send is retried at most every 15 min, up to 8 attempts per date.
 * Catch-up: a day among the last 3 with no successful send (e.g. the cron was
 * down) is sent on a later check, one report per call; a day sent ok —
 * scheduled or by hand (POST /api/report/daily, recordManual()) — never again.
 * Mail paused (Settings › System e-mail off, mail.enabled = false): every date
 * that falls due is recorded as skipped (no build, no attempt) and is never
 * caught up later, so switching e-mail back on does not flood old reports.
 *
 * Config read: reports.daily_enabled (default true), reports.daily_hour
 * (default 8), reports.recipients (→ mail.to fallback), reports.poc_enabled
 * (default true), reports.poc_recipients, mail.*.
 *
 * Renderers take plain arrays (renderAttendance / renderAlerts / renderTickets /
 * renderHealth) so they can be exercised without a database.
 */

declare(strict_types=1);

final class DailyReport
{
    public const KINDS = ['attendance', 'alerts', 'tickets', 'health'];

    /** @var array<string,string> Settings camera points (cam07 => "Lobby Exit"), set by the collectors for the renderers. */
    private static array $camLocs = [];

    /**
     * "Lobby Exit" — the report shows a camera by its location name only (no CAMxx /
     * stream id); the bare id only when no location is configured. Idempotent: a
     * location name passed in comes back unchanged.
     */
    private static function camL(string $cam): string
    {
        $cam = trim($cam);
        $raw = strtolower($cam);
        $loc = (string) (self::$camLocs[$raw] ?? '');
        if ($loc === '') {
            $k = (string) preg_replace('/[^a-z0-9]+/', '', $raw);
            foreach (self::$camLocs as $ck => $cv) {
                if ($k !== '' && (string) preg_replace('/[^a-z0-9]+/', '', strtolower((string) $ck)) === $k) {
                    $loc = (string) $cv;
                    break;
                }
            }
        }
        return $loc !== '' ? $loc : $cam;
    }

    /**
     * Sum a camera => count map into location => count (cameras sharing a location
     * name become one row), sorted by count descending.
     * @return array<string,int>
     */
    private static function byLocation(array $byCam): array
    {
        $out = [];
        foreach ($byCam as $cam => $n) {
            $l = self::camL((string) $cam);
            $out[$l] = ($out[$l] ?? 0) + (int) $n;
        }
        arsort($out);
        return $out;
    }

    /**
     * Location labels for a subset of cameras: "Oven", or "Plant 1 Gate (1 of 2)" when
     * only some of the cameras at that location are in the subset.
     * @param string[] $all    every camera name
     * @param string[] $subset the cameras to list
     * @return string[]
     */
    private static function locLabels(array $all, array $subset): array
    {
        $tot = [];
        foreach ($all as $c) {
            $l = self::camL((string) $c);
            $tot[$l] = ($tot[$l] ?? 0) + 1;
        }
        $sub = [];
        foreach ($subset as $c) {
            $l = self::camL((string) $c);
            $sub[$l] = ($sub[$l] ?? 0) + 1;
        }
        $out = [];
        foreach ($sub as $l => $n) {
            $t = $tot[$l] ?? $n;
            $out[] = $t > 1 && $n < $t ? $l . ' (' . $n . ' of ' . $t . ')' : (string) $l;
        }
        return $out;
    }

    private const STATE        = 'daily_report_last.json';
    private const POC_STATE    = 'daily_report_poc_last.json';
    private const POC_DEFAULT  = ['azri@weststar-engineering.com'];
    private const POC_BUDGET_S = 90;     // s of the run already used → POC mail waits for the next check
    private const PROBE_S      = 5;      // endpoint probe timeout
    private const LOCK         = 'daily_report.lock';
    private const CHECK        = 'daily_report_check.lock';
    private const CHECK_EVERY  = 60;     // s between due-checks
    private const RETRY_EVERY  = 900;    // s between failed attempts
    private const MAX_ATTEMPTS = 8;      // per report date
    private const CATCHUP_DAYS = 3;      // yesterday + the 2 days before it, if missed
    private const HISTORY_DAYS = 21;     // per-date outcomes kept in the state file
    private const HEARTBEAT    = 'cron_heartbeat.json';   // written by lib/CronJobs.php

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
     * Send the daily report when due: yesterday's, or — catch-up — a missed day
     * among the last CATCHUP_DAYS with no successful send recorded (never before
     * the first date the state file knows, so a fresh install sends yesterday
     * only). One report (+ its POC mail) per call. Returns null when nothing was
     * done, else the send() result.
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
        $yesterday = date('Y-m-d', strtotime('yesterday'));

        $lock = @fopen($dir . '/' . self::LOCK, 'c');
        if (!$lock) {
            return null;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;   // another caller is building / sending right now
        }
        try {
            require_once __DIR__ . '/Mailer.php';
            if (!(new Mailer($config['mail'] ?? []))->enabled()) {
                // E-mail paused: mark due dates skipped (main + POC) so resume never catches them up.
                self::skipPaused($dir, self::STATE, $yesterday);
                self::skipPaused($dir, self::POC_STATE, $yesterday);
                return null;
            }
            $t0 = microtime(true);
            // 1) Main report (own state file, own retry budget).
            $r = self::attempt($dir, self::STATE, $yesterday, static fn (string $d) => self::send($config, $pdo, $d), 'daily report');
            // 2) POC KPI report — separate e-mail + state; skipped (not claimed) when the main
            //    build already used most of this request, so the next check sends it.
            $p = null;
            if (self::pocEnabled($config) && (microtime(true) - $t0) < self::POC_BUDGET_S) {
                $p = self::attempt($dir, self::POC_STATE, $yesterday, static fn (string $d) => self::sendPoc($config, $pdo, $d), 'POC KPI report');
            }
            if ($r === null) {
                return $p;
            }
            return $p === null ? $r : $r + ['poc' => $p];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The report date due now for one state file, or null: yesterday first, then the
     * CATCHUP_DAYS-1 days before it — skipping dates already sent ok, dates out of
     * attempts (MAX_ATTEMPTS) and dates whose last failure is under RETRY_EVERY old.
     */
    private static function dueDate(array $st, string $yesterday, ?int $now = null): ?string
    {
        $now   = $now ?? time();
        $hist  = self::history($st);
        $floor = $hist ? (string) min(array_keys($hist)) : $yesterday;
        for ($i = 0; $i < self::CATCHUP_DAYS; $i++) {
            $d = date('Y-m-d', strtotime($yesterday . ' -' . $i . ' day'));
            if ($i > 0 && strcmp($d, $floor) < 0) {
                break;   // never backfill before the first date we know about
            }
            $h = $hist[$d] ?? [];
            if (!empty($h['ok']) || !empty($h['skipped'])) {
                continue;
            }
            $att = (int) ($h['attempts'] ?? 0);
            if ($att >= self::MAX_ATTEMPTS || ($att > 0 && ($now - (int) ($h['last_try'] ?? 0)) < self::RETRY_EVERY)) {
                continue;
            }
            return $d;
        }
        return null;
    }

    /**
     * One due-check + send for one report (main or POC), with its own state file:
     * at most MAX_ATTEMPTS per date, RETRY_EVERY between failures. Null = nothing due.
     */
    private static function attempt(string $dir, string $file, string $yesterday, callable $fn, string $label): ?array
    {
        $st   = self::readState($dir . '/' . $file);
        $date = self::dueDate($st, $yesterday);
        if ($date === null) {
            return null;
        }
        $prev     = self::history($st)[$date] ?? [];
        $attempts = (int) ($prev['attempts'] ?? 0) + 1;
        // Claim the attempt before the (slow) build so a crash still counts.
        self::record($dir, $file, $date, ['sent_at' => $prev['sent_at'] ?? null, 'ok' => false, 'error' => 'in progress',
            'recipients' => [], 'attempts' => $attempts, 'last_try' => time()]);
        try {
            $r = $fn($date);
        } catch (Throwable $e) {
            $r = ['ok' => false, 'date' => $date, 'recipients' => [], 'error' => 'exception: ' . $e->getMessage()];
        }
        self::record($dir, $file, $date, self::outcome($r, $attempts));
        if (empty($r['ok'])) {
            error_log('[' . $label . '] ' . $date . ' attempt ' . $attempts . ': ' . ($r['error'] ?? 'send failed'));
        }
        return $r;
    }

    /** Record every date now due as skipped (e-mail paused) — never sent or caught up later. */
    private static function skipPaused(string $dir, string $file, string $yesterday): void
    {
        for ($n = 0; $n < self::CATCHUP_DAYS; $n++) {
            $st   = self::readState($dir . '/' . $file);
            $date = self::dueDate($st, $yesterday);
            if ($date === null) {
                return;
            }
            $prev = self::history($st)[$date] ?? [];
            self::record($dir, $file, $date, ['sent_at' => null, 'ok' => false, 'skipped' => true,
                'error' => 'skipped: mail paused', 'recipients' => [], 'attempts' => (int) ($prev['attempts'] ?? 0), 'last_try' => time()]);
        }
    }

    /** State entry for a send()/sendPoc() result. */
    private static function outcome(array $r, int $attempts): array
    {
        return [
            'sent_at' => !empty($r['ok']) ? date('c') : null, 'ok' => !empty($r['ok']),
            'error' => !empty($r['ok']) ? '' : (string) ($r['error'] ?? 'send failed'),
            'recipients' => array_values((array) ($r['recipients'] ?? [])), 'attempts' => $attempts, 'last_try' => time(),
        ];
    }

    /**
     * Record a manual send (POST /report/daily to the configured recipients) in the
     * per-date state, so the scheduled / catch-up send never repeats a day already
     * sent ok. Dry runs are ignored.
     */
    public static function recordManual(array $config, array $r, bool $poc = false): void
    {
        $date = (string) ($r['date'] ?? '');
        if (!empty($r['dry']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return;
        }
        $dir  = self::storageDir($config);
        $file = $poc ? self::POC_STATE : self::STATE;
        $prev = self::history(self::readState($dir . '/' . $file))[$date] ?? [];
        if (!empty($prev['ok']) && empty($r['ok'])) {
            return;   // a failed re-send never un-marks a day already delivered
        }
        self::record($dir, $file, $date, self::outcome($r, (int) ($prev['attempts'] ?? 0) + 1) + ['manual' => true]);
    }

    /**
     * Per-date outcomes {date: {sent_at, ok, error, recipients, attempts, last_try}}.
     * Older state files (single last date, no history) are read as a one-entry map.
     * @return array<string,array>
     */
    private static function history(array $st): array
    {
        if (isset($st['history']) && is_array($st['history'])) {
            return $st['history'];
        }
        if (!empty($st['date']) && is_string($st['date'])) {
            return [$st['date'] => array_intersect_key($st, array_flip(['sent_at', 'ok', 'error', 'recipients', 'attempts', 'last_try']))];
        }
        return [];
    }

    /**
     * Merge one date's outcome into the state file (re-read just before writing, so a
     * manual send and the scheduler never drop each other's entries). Top-level fields
     * mirror the latest report date, as before: {date, sent_at, ok, error, recipients,
     * attempts, last_try, history}.
     */
    private static function record(string $dir, string $file, string $date, array $entry): void
    {
        $hist        = self::history(self::readState($dir . '/' . $file));
        $hist[$date] = $entry;
        $cut         = date('Y-m-d', strtotime('-' . self::HISTORY_DAYS . ' days'));
        $hist        = array_filter($hist, static fn ($k) => strcmp((string) $k, $cut) >= 0, ARRAY_FILTER_USE_KEY);
        ksort($hist);
        if (!$hist) {
            return;   // only an out-of-window date — nothing worth keeping
        }
        $latest = (string) array_key_last($hist);
        self::saveState($dir, ['date' => $latest] + $hist[$latest] + ['history' => $hist], $file);
    }

    /**
     * Contents of storage/daily_report_last.json ([] before the first run), plus
     * 'poc' = storage/daily_report_poc_last.json when the POC mail has run, and
     * 'cron' = when the server cron (lib/CronJobs.php) last ran, per entry point.
     */
    public static function status(array $config): array
    {
        $dir  = self::storageDir($config);
        $st   = self::readState($dir . '/' . self::STATE);
        $poc  = self::readState($dir . '/' . self::POC_STATE);
        $cron = self::readState($dir . '/' . self::HEARTBEAT);
        return $st + ($poc ? ['poc' => $poc] : []) + ($cron ? ['cron' => $cron] : []);
    }

    /** Contents of storage/daily_report_poc_last.json ([] before the first run). */
    public static function pocStatus(array $config): array
    {
        return self::readState(self::storageDir($config) . '/' . self::POC_STATE);
    }

    private static function readState(string $f): array
    {
        clearstatcache(true, $f);
        $st = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($st) ? $st : [];
    }

    private static function pocEnabled(array $config): bool
    {
        $rep = $config['reports'] ?? [];
        return !in_array($rep['poc_enabled'] ?? true, [false, 0, '0', 'off', 'false'], true) && self::pocRecipients($config) !== [];
    }

    /** @return string[] */
    private static function pocRecipients(array $config): array
    {
        require_once __DIR__ . '/Mailer.php';
        $rep = $config['reports'] ?? [];
        return Mailer::parseList(array_key_exists('poc_recipients', $rep) ? $rep['poc_recipients'] : self::POC_DEFAULT, 10);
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

        $t0      = microtime(true);
        $data    = self::collect($config, $pdo, $date);
        $collectMs = (int) round(1000 * (microtime(true) - $t0));
        $pdfs    = [];
        $errors  = [];
        foreach (self::KINDS as $k) {
            if ($k === 'health') {
                // Performance numbers as late as possible: collection time + peak memory so far.
                $data['health']['perf']['collect_ms'] = $collectMs;
                $data['health']['perf']['peak_mem']   = memory_get_peak_usage(true);
            }
            try {
                $pdfs[$k] = self::render($k, $data[$k] ?? [], $date);
            } catch (Throwable $e) {
                $errors[] = $k . ' PDF: ' . $e->getMessage();
                error_log('[daily report] ' . $k . ' PDF: ' . $e->getMessage());
            }
        }
        $csv = null;
        try {
            $csv = self::attendanceCsv($data['attendance'] ?? [], $date);
        } catch (Throwable $e) {
            $errors[] = 'attendance CSV: ' . $e->getMessage();
            error_log('[daily report] attendance CSV: ' . $e->getMessage());
        }
        $data['health']['perf']['build_ms'] = (int) round(1000 * (microtime(true) - $t0));
        $data['health']['perf']['peak_mem'] = memory_get_peak_usage(true);
        $summary = self::summarize($data, $date);

        $attach = [];
        foreach ($pdfs as $k => $bytes) {
            $attach[] = ['name' => sprintf(self::FILES[$k], $date), 'bytes' => $bytes, 'mime' => 'application/pdf'];
        }
        if ($csv !== null) {
            $attach[] = ['name' => self::csvName($date), 'bytes' => $csv, 'mime' => 'text/csv'];
        }
        if ($dry) {
            return ['ok' => true, 'dry' => true, 'date' => $date, 'recipients' => $rcpt, 'summary' => $summary,
                    'pdfs' => array_map('strlen', $pdfs),
                    'attachments' => array_map(static fn ($a) => ['name' => $a['name'], 'bytes' => strlen($a['bytes'])], $attach),
                    'poc' => ['enabled' => self::pocEnabled($config), 'recipients' => self::pocRecipients($config)]]
                + ($errors ? ['errors' => $errors] : []);
        }
        if (!$rcpt) {
            return ['ok' => false, 'date' => $date, 'recipients' => [], 'error' => 'no report recipients configured'];
        }
        $html    = self::emailHtml($summary, $date, count($pdfs), $errors, $csv !== null);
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

    /** File name of the attendance sheet CSV. */
    public static function csvName(string $date): string
    {
        return 'Attendance_' . self::cleanDate($date) . '.csv';
    }

    /** File name of the POC KPI PDF. */
    public static function pocFileName(string $date): string
    {
        return 'POC_KPI_' . self::cleanDate($date) . '.pdf';
    }

    /** The attendance sheet CSV for one day (built from the database). */
    public static function attendanceCsvFor(array $config, PDO $pdo, string $date): string
    {
        $date = self::cleanDate($date);
        return self::attendanceCsv(self::guard(static fn () => self::collectAttendance($config, $pdo, $date)), $date);
    }

    // ── POC KPI report (separate e-mail) ─────────────────────

    /**
     * Build the POC KPI report for $date (PDF + summary) and e-mail it to the POC
     * recipients only (reports.poc_recipients, default azri@weststar-engineering.com).
     * $dry = build only, nothing sent.
     * @param string[]|null $to explicit recipients (null = configured POC recipients)
     */
    public static function sendPoc(array $config, PDO $pdo, string $date, ?array $to = null, bool $dry = false): array
    {
        $date = self::cleanDate($date);
        @set_time_limit(150);
        require_once __DIR__ . '/Mailer.php';
        $rcpt = $to ? Mailer::parseList($to, 10) : self::pocRecipients($config);
        $t0   = microtime(true);
        $d    = self::guard(static fn () => self::collectPoc($config, $pdo, $date));
        $errors = [];
        $pdf  = null;
        try {
            $pdf = self::renderPoc($d, $date);
        } catch (Throwable $e) {
            $errors[] = 'POC KPI PDF: ' . $e->getMessage();
            error_log('[POC KPI report] PDF: ' . $e->getMessage());
        }
        $summary = self::pocSummary($d);
        $attach  = $pdf !== null ? [['name' => self::pocFileName($date), 'bytes' => $pdf, 'mime' => 'application/pdf']] : [];
        $buildMs = (int) round(1000 * (microtime(true) - $t0));
        if ($dry) {
            return ['ok' => true, 'dry' => true, 'date' => $date, 'recipients' => $rcpt, 'summary' => $summary, 'build_ms' => $buildMs,
                    'attachments' => array_map(static fn ($a) => ['name' => $a['name'], 'bytes' => strlen($a['bytes'])], $attach)]
                + ($errors ? ['errors' => $errors] : []);
        }
        if (!$rcpt) {
            return ['ok' => false, 'date' => $date, 'recipients' => [], 'error' => 'no POC report recipients configured'];
        }
        $html    = self::pocEmailHtml($summary, $date, $pdf !== null, $errors);
        $subject = 'Kian Joo VisionAI — POC KPI report ' . date('j M Y', strtotime($date));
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

    /** Scorecard (cumulative), test cases with live evidence (24 h / 7 d), AI accuracy (day / 7 d), KPI rows. */
    private static function collectPoc(array $config, PDO $pdo, string $date): array
    {
        require_once __DIR__ . '/PocScorecard.php';
        require_once __DIR__ . '/AiMetrics.php';
        require_once __DIR__ . '/Database.php';
        $sc    = new PocScorecard(WsdSettings::dirOf($config));
        $saved = $sc->load();
        $comp  = $sc->compute($saved);
        $store = new EventStore($pdo, $config);
        $live1 = self::guard(static fn () => PocScorecard::live($pdo, $config, $store, 1));
        $live7 = self::guard(static fn () => PocScorecard::live($pdo, $config, $store, 7));
        $from7 = date('Y-m-d', strtotime($date . ' -6 days'));
        $ai    = new AiMetrics($pdo, $config, $store);
        $slim  = static function (array $s): array {
            if (isset($s['error'])) {
                return $s;
            }
            return ['from' => $s['from'] ?? '', 'to' => $s['to'] ?? '', 'modules' => (array) ($s['modules'] ?? []),
                    'overall' => (array) ($s['overall'] ?? []), 'face' => (array) ($s['face'] ?? []), 'truncated' => !empty($s['truncated'])];
        };
        $aiDay = $slim(self::guard(static fn () => $ai->summary(['from' => $date, 'to' => $date])));
        $ai7   = $slim(self::guard(static fn () => $ai->summary(['from' => $from7, 'to' => $date])));
        $tests = [];
        foreach (PocScorecard::TESTS as [$id, $area, $case, $exp, $crit]) {
            $t = (array) ($saved['tests'][$id] ?? []);
            $tests[] = [
                'id' => $id, 'area' => $area, 'case' => $case, 'expected' => $exp, 'criteria' => $crit,
                'result' => (string) ($t['result'] ?? ''), 'score' => isset($t['score']) && $t['score'] !== null ? (int) $t['score'] : null,
                'actual' => (string) ($t['actual'] ?? ''), 'tested_at' => (string) ($t['tested_at'] ?? ''),
                'live1' => isset($live1['error']) ? null : ($live1[$id] ?? null),
                'live7' => isset($live7['error']) ? null : ($live7[$id] ?? null),
            ];
        }
        return [
            'computed' => $comp, 'tests' => $tests, 'aiDay' => $aiDay, 'ai7' => $ai7, 'from7' => $from7,
            'liveError' => isset($live1['error']) ? (string) $live1['error'] : (isset($live7['error']) ? (string) $live7['error'] : ''),
            'report' => (array) ($saved['report'] ?? []), 'updated_at' => (string) ($saved['updated_at'] ?? ''), 'updated_by' => (string) ($saved['updated_by'] ?? ''),
            'kpis' => self::pocKpis($comp, $tests, $aiDay, $ai7),
        ];
    }

    /**
     * KPI rows: [kpi, target, day, to (7 d / cumulative), result PASS|FAIL|NO DATA|INFO, ref].
     * Targets from docs/POC_TEST_PLAN.md (FR-01 ≥ 95 %, PPE ≥ 90 %, ≥ 100 face / ≥ 30
     * reviewed samples per module) and the scorecard bands (average ≥ 3.0 = acceptable).
     */
    public static function pocKpis(array $comp, array $tests, array $aiDay, array $ai7): array
    {
        $mod = static function (array $ai, string $m): ?array {
            if (isset($ai['error'])) {
                return null;
            }
            foreach ((array) ($ai['modules'] ?? []) as $x) {
                if (($x['module'] ?? '') === $m) {
                    return $x;
                }
            }
            return null;
        };
        $prec = static function (?array $x): string {
            if ($x === null) {
                return 'n/a';
            }
            return ($x['precision'] === null ? '—' : $x['precision'] . ' %') . ' (' . (int) ($x['reviewed'] ?? 0) . ' reviewed)';
        };
        $rows = [];
        $add = static function (string $kpi, string $target, string $day, string $to, ?bool $pass, string $ref = '', bool $info = false) use (&$rows): void {
            $rows[] = ['kpi' => $kpi, 'target' => $target, 'day' => $day, 'to' => $to, 'ref' => $ref,
                       'result' => $info ? 'INFO' : ($pass === null ? 'NO DATA' : ($pass ? 'PASS' : 'FAIL'))];
        };

        $fd = $mod($aiDay, 'face');
        $f7 = $mod($ai7, 'face');
        $add('Face recognition precision', '≥ 95 %', $prec($fd), $prec($f7),
            $f7 && $f7['precision'] !== null ? (float) $f7['precision'] >= 95 : null, 'FR-01 · criteria 1, 29');
        $add('Wrong-employee matches (face false positives)', '0', $fd ? (string) (int) $fd['fp'] : 'n/a', $f7 ? (string) (int) $f7['fp'] : 'n/a',
            $f7 && (int) $f7['reviewed'] > 0 ? (int) $f7['fp'] === 0 : null, 'FR-01');
        $pd = $mod($aiDay, 'ppe');
        $p7 = $mod($ai7, 'ppe');
        $add('PPE classification precision', '≥ 90 %', $prec($pd), $prec($p7),
            $p7 && $p7['precision'] !== null ? (float) $p7['precision'] >= 90 : null, 'PPE-01 / PPE-02 · criteria 17, 18');
        $add('Face samples reviewed', '≥ 100', $fd ? (string) (int) $fd['reviewed'] : 'n/a', $f7 ? (string) (int) $f7['reviewed'] : 'n/a',
            $f7 ? (int) $f7['reviewed'] >= 100 : null, 'Methodology §3');
        $others = isset($ai7['error']) ? [] : array_values(array_filter((array) ($ai7['modules'] ?? []), static fn ($x) => ($x['module'] ?? '') !== 'face'));
        $othersDay = isset($aiDay['error']) ? [] : array_values(array_filter((array) ($aiDay['modules'] ?? []), static fn ($x) => ($x['module'] ?? '') !== 'face'));
        $okMods = count(array_filter($others, static fn ($x) => (int) ($x['reviewed'] ?? 0) >= 30));
        $add('Modules with ≥ 30 reviewed samples', 'all ' . count($others ?: $othersDay), $othersDay ? count(array_filter($othersDay, static fn ($x) => (int) ($x['reviewed'] ?? 0) >= 30)) . ' of ' . count($othersDay) : 'n/a',
            $others ? $okMods . ' of ' . count($others) : 'n/a', $others ? $okMods === count($others) : null, 'Methodology §3');
        $od = isset($aiDay['error']) ? null : (array) ($aiDay['overall'] ?? []);
        $o7 = isset($ai7['error']) ? null : (array) ($ai7['overall'] ?? []);
        $add('Detections received', '> 0 per day', $od ? number_format((int) ($od['detections'] ?? 0)) : 'n/a', $o7 ? number_format((int) ($o7['detections'] ?? 0)) : 'n/a',
            $od ? (int) ($od['detections'] ?? 0) > 0 : null, 'Criterion 54 (ingest stability)');
        $f = static fn ($x) => $x === null ? 'n/a' : (($x['precision'] ?? null) === null ? '—' : $x['precision'] . ' %') . ' P · '
            . (($x['recall'] ?? null) === null ? '—' : $x['recall'] . ' %') . ' R · ' . (($x['f1'] ?? null) === null ? '—' : $x['f1'] . ' %') . ' F1';
        $add('Overall precision / recall / F1', 'report', $f($od), $f($o7), null, 'Criterion 29', true);
        $fmd = isset($aiDay['error']) ? null : ($aiDay['face']['matchRate'] ?? null);
        $fm7 = isset($ai7['error']) ? null : ($ai7['face']['matchRate'] ?? null);
        $add('Face match rate (identified / face detections)', 'report', $fmd === null ? '—' : $fmd . ' %', $fm7 === null ? '—' : $fm7 . ' %', null, 'Criterion 1', true);

        $n = count($tests);
        $ev1 = count(array_filter($tests, static fn ($t) => !empty($t['live1']['ok'])));
        $ev7 = count(array_filter($tests, static fn ($t) => !empty($t['live7']['ok'])));
        $haveLive = (bool) array_filter($tests, static fn ($t) => $t['live1'] !== null);
        $add('Test cases with live system evidence', $n . ' of ' . $n, $haveLive ? $ev1 . ' of ' . $n : 'n/a', $haveLive ? $ev7 . ' of ' . $n : 'n/a',
            $haveLive ? $ev7 === $n : null, '21 test cases');
        $passed = count(array_filter($tests, static fn ($t) => $t['result'] === 'Pass'));
        $failed = count(array_filter($tests, static fn ($t) => $t['result'] === 'Fail'));
        $recorded = count(array_filter($tests, static fn ($t) => $t['result'] !== '' && $t['result'] !== 'Not Tested'));
        $add('Test cases passed (recorded result)', $n . ' of ' . $n, '—',
            $passed . ' pass · ' . $failed . ' fail · ' . ($n - $recorded) . ' not tested', $recorded > 0 ? $passed === $n : null, 'POC Scorecard');

        $o = (array) ($comp['overall'] ?? []);
        $sc = (array) ($comp['statusCount'] ?? []);
        $applicable = count((array) ($comp['rows'] ?? [])) - (int) ($sc['N/A'] ?? 0);
        $scored = count(array_filter((array) ($comp['rows'] ?? []), static fn ($r) => $r['score'] !== null && $r['status'] !== 'N/A'));
        $add('Criteria scored', $applicable . ' of ' . $applicable, '—', $scored . ' of ' . $applicable, $scored > 0 ? $scored === $applicable : null, '54 weighted criteria');
        $add('Average score (0–5)', '≥ 3.0 (acceptable)', '—', ($o['avg'] ?? null) === null ? '—' : $o['avg'] . ' · ' . ($o['band'] ?? ''),
            ($o['avg'] ?? null) === null ? null : (float) $o['avg'] >= 3.0, 'Scoring summary');
        $add('Weighted score', 'report', '—', ($o['weighted'] ?? 0) . ' of ' . ($o['maxWeighted'] ?? 141) . (($o['pct'] ?? null) !== null ? ' (' . $o['pct'] . ' %)' : ''), null, 'Scoring summary', true);
        return $rows;
    }

    /** The numbers used in the POC e-mail body. */
    public static function pocSummary(array $d): array
    {
        if (isset($d['error'])) {
            return ['error' => (string) $d['error']];
        }
        $o = (array) ($d['computed']['overall'] ?? []);
        $k = (array) ($d['kpis'] ?? []);
        $cnt = ['PASS' => 0, 'FAIL' => 0, 'NO DATA' => 0, 'INFO' => 0];
        foreach ($k as $r) {
            $cnt[$r['result']] = ($cnt[$r['result']] ?? 0) + 1;
        }
        $tests = (array) ($d['tests'] ?? []);
        return [
            'overall' => ['pct' => $o['pct'] ?? null, 'avg' => $o['avg'] ?? null, 'band' => (string) ($o['band'] ?? ''),
                          'weighted' => $o['weighted'] ?? 0, 'max' => $o['maxWeighted'] ?? 141],
            'groups' => array_map(static fn ($g) => ['label' => $g['label'], 'pct' => $g['pct'], 'avg' => $g['avg']], (array) ($d['computed']['groups'] ?? [])),
            'kpis' => $k, 'counts' => $cnt,
            'tests' => ['total' => count($tests), 'passed' => count(array_filter($tests, static fn ($t) => $t['result'] === 'Pass')),
                        'evidence24' => count(array_filter($tests, static fn ($t) => !empty($t['live1']['ok'])))],
            'liveError' => (string) ($d['liveError'] ?? ''), 'updated_at' => (string) ($d['updated_at'] ?? ''),
        ];
    }

    public static function pocEmailHtml(array $s, string $date, bool $attached = true, array $errors = []): string
    {
        require_once __DIR__ . '/EmailTemplate.php';
        $day = date('l, j F Y', strtotime($date));
        $font = 'font-family:Arial,Helvetica,sans-serif;';
        $section = static fn (string $t) => '<div style="' . $font . 'font-size:11px;font-weight:bold;letter-spacing:1.5px;color:#868DA8;margin:16px 0 4px;">'
            . htmlspecialchars(strtoupper($t)) . '</div>';
        $resColor = ['PASS' => '#199468', 'FAIL' => '#E23434', 'NO DATA' => '#868DA8', 'INFO' => '#525A78'];
        if (isset($s['error'])) {
            $html = EmailTemplate::heading('POC KPI report — ' . $day)
                . EmailTemplate::rows([['Unavailable', (string) $s['error'], '#E23434']]);
            return EmailTemplate::shell('POC KPI report ' . date('j M Y', strtotime($date)) . ' — could not be built', 'POC KPI', EmailTemplate::COLORS['brand'], $html, '');
        }
        $o = $s['overall'];
        $c = $s['counts'];
        $head = EmailTemplate::rows([
            ['Overall score', ($o['pct'] === null ? '—' : $o['pct'] . ' %') . '  (' . $o['weighted'] . ' of ' . $o['max'] . ' weighted)'],
            ['Average score (0–5)', ($o['avg'] === null ? 'not scored yet' : $o['avg'] . ' · ' . $o['band']), $o['avg'] !== null && $o['avg'] >= 3.0 ? '#199468' : '#E77320'],
            ['KPIs', $c['PASS'] . ' pass · ' . $c['FAIL'] . ' fail · ' . $c['NO DATA'] . ' no data', $c['FAIL'] > 0 ? '#E23434' : '#199468'],
            ['Test cases', $s['tests']['passed'] . ' of ' . $s['tests']['total'] . ' passed (recorded) · ' . $s['tests']['evidence24'] . ' with live evidence in the last 24 h'],
        ]);
        $th = 'style="' . $font . 'font-size:11px;color:#fff;background:#0E1122;text-align:left;padding:7px 8px;"';
        $tbl = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border:1px solid #E7EAF4;margin:6px 0 18px;">'
            . '<tr><td ' . $th . '>KPI</td><td ' . $th . '>Target</td><td ' . $th . '>Previous day</td><td ' . $th . '>Last 7 days / to date</td><td ' . $th . '>Result</td></tr>';
        foreach ((array) $s['kpis'] as $i => $r) {
            $bg = $i % 2 ? '#ffffff' : '#FAFBFE';
            $td = 'style="' . $font . 'font-size:12px;color:#1A2033;padding:7px 8px;border-bottom:1px solid #EEF1F8;background:' . $bg . ';"';
            $tbl .= '<tr><td ' . $td . '><b>' . htmlspecialchars((string) $r['kpi']) . '</b>'
                . ($r['ref'] !== '' ? '<br><span style="color:#868DA8;font-size:10.5px;">' . htmlspecialchars((string) $r['ref']) . '</span>' : '') . '</td>'
                . '<td ' . $td . '>' . htmlspecialchars((string) $r['target']) . '</td>'
                . '<td ' . $td . '>' . htmlspecialchars((string) $r['day']) . '</td>'
                . '<td ' . $td . '>' . htmlspecialchars((string) $r['to']) . '</td>'
                . '<td ' . $td . '><b style="color:' . ($resColor[$r['result']] ?? '#525A78') . '">' . htmlspecialchars((string) $r['result']) . '</b></td></tr>';
        }
        $tbl .= '</table>';
        $groups = [];
        foreach ((array) $s['groups'] as $g) {
            $groups[] = [(string) $g['label'], ($g['pct'] === null ? '—' : $g['pct'] . ' %') . ($g['avg'] !== null ? '  · avg ' . $g['avg'] : '')];
        }
        $html = EmailTemplate::heading('POC KPI report — ' . $day)
            . EmailTemplate::sub('POC KPI scorecard status · generated ' . date('Y-m-d H:i') . ' MYT')
            . $section('Status') . $head
            . $section('KPI scorecard') . $tbl
            . ($groups ? $section('Scoring summary') . EmailTemplate::rows($groups) : '')
            . ($s['liveError'] !== '' ? EmailTemplate::note('Live evidence unavailable: ' . $s['liveError'], 'NOTE') : '')
            . EmailTemplate::p('Previous day = AI accuracy on ' . htmlspecialchars($day) . ' and live evidence of the last 24 h. Last 7 days = AI accuracy and evidence over 7 days; the scorecard rows are cumulative (as last saved'
                . ($s['updated_at'] !== '' ? ' ' . htmlspecialchars($s['updated_at']) : '') . ').')
            . ($attached ? EmailTemplate::p('<b>' . htmlspecialchars(self::pocFileName($date)) . ' attached</b> — KPIs, test cases with evidence, AI accuracy per module and all 54 criteria.') : '')
            . ($errors ? EmailTemplate::note(implode(' · ', $errors), 'NOT ATTACHED') : '')
            . '<div style="margin-top:18px">' . EmailTemplate::buttons([['Open Dashboard', EmailTemplate::host() . '/', true]]) . '</div>';
        return EmailTemplate::shell(
            'POC KPI ' . date('j M Y', strtotime($date)) . ' — ' . $c['PASS'] . ' pass, ' . $c['FAIL'] . ' fail' . ($o['pct'] !== null ? ', score ' . $o['pct'] . ' %' : ''),
            'POC KPI REPORT', EmailTemplate::COLORS['brand'], $html,
            'POC KPI report from <b>Kian Joo VisionAI Monitoring</b>, sent every morning for the previous day to the POC report recipients only.'
        );
    }

    public static function renderPoc(array $d, string $date): string
    {
        if (isset($d['error'])) {
            return self::toPdf(self::page('POC KPI Report', $date, self::errorBox((string) $d['error'])), 'landscape');
        }
        $s = self::pocSummary($d);
        $o = $s['overall'];
        $c = $s['counts'];
        $resColor = ['PASS' => '#199468', 'FAIL' => '#E23434', 'NO DATA' => '#868DA8', 'INFO' => '#525A78',
                     'Pass' => '#199468', 'Fail' => '#E23434', 'Partial' => '#D89A16', 'N/A' => '#868DA8', 'Not Tested' => '#868DA8'];
        $res = static fn (string $r) => ['html' => '<b style="color:' . ($resColor[$r] ?? '#525A78') . '">' . self::h($r !== '' ? $r : 'Not tested') . '</b>'];
        $body = self::tiles([
            ['Overall score', $o['pct'] === null ? '—' : $o['pct'] . ' %', '#3826F2', $o['weighted'] . ' / ' . $o['max']],
            ['Average (0–5)', $o['avg'] === null ? '—' : (string) $o['avg'], '#525A78'],
            ['KPIs passed', $c['PASS'], '#199468'],
            ['KPIs failed', $c['FAIL'], '#E23434'],
            ['No data', $c['NO DATA'], '#868DA8'],
            ['Tests passed', $s['tests']['passed'] . ' / ' . $s['tests']['total'], '#199468'],
        ]);
        $body .= '<p class="muted">' . self::h($o['band'] !== '' ? 'Interpretation: ' . $o['band'] . '. ' : '')
            . 'Previous day = AI accuracy on the report day and live evidence of the last 24 h; last 7 days = ' . self::h((string) ($d['from7'] ?? '')) . ' to ' . self::h($date)
            . '; scorecard rows are cumulative' . ($s['updated_at'] !== '' ? ' (last saved ' . self::h($s['updated_at']) . (($d['updated_by'] ?? '') !== '' ? ' by ' . self::h((string) $d['updated_by']) : '') . ')' : '') . '.'
            . ($s['liveError'] !== '' ? ' Live evidence unavailable: ' . self::h($s['liveError']) . '.' : '') . '</p>';

        $body .= '<h2>KPI scorecard</h2>' . self::table(['KPI', 'Reference', 'Target', 'Previous day', 'Last 7 days / to date', 'Result'],
            array_map(static fn ($r) => [['html' => '<b>' . self::h((string) $r['kpi']) . '</b>'], (string) $r['ref'], (string) $r['target'],
                (string) $r['day'], (string) $r['to'], $res((string) $r['result'])], (array) $s['kpis']));

        $grp = [];
        foreach ((array) ($d['computed']['groups'] ?? []) as $g) {
            $grp[] = [(string) $g['label'], (string) $g['weight'], (string) $g['weighted'], $g['pct'] === null ? '—' : $g['pct'] . ' %', $g['avg'] === null ? '—' : (string) $g['avg']];
        }
        $cat = [];
        foreach ((array) ($d['computed']['categories'] ?? []) as $g) {
            $cat[] = [(string) $g['label'], (string) $g['weight'], $g['pct'] === null ? '—' : $g['pct'] . ' %', $g['avg'] === null ? '—' : (string) $g['avg']];
        }
        $body .= '<table class="layout"><tr><td style="width:45%;padding-right:8px">'
            . '<h2>Scoring summary</h2>' . self::table(['Group', 'Weight', 'Weighted', 'Score', 'Avg'], $grp, null, [1, 2, 3, 4], 'small')
            . '</td><td style="width:55%;padding-left:8px">'
            . '<h2>By category</h2>' . self::table(['Category', 'Weight', 'Score', 'Avg'], $cat, null, [1, 2, 3], 'small')
            . '</td></tr></table>';

        $body .= '<h2 class="pb">Test cases (' . count((array) $d['tests']) . ')</h2>';
        $ev = static fn ($l) => $l === null ? '—' : ['html' => '<b style="color:' . (!empty($l['ok']) ? '#199468' : '#868DA8') . '">' . (!empty($l['ok']) ? '✓ ' : '· ') . '</b>' . self::h((string) ($l['text'] ?? ''))];
        $body .= self::table(['Test', 'Test case', 'Expected (target)', 'Recorded result', 'Score', 'Live evidence — last 24 h', 'Live evidence — last 7 days'],
            array_map(static fn ($t) => [
                ['html' => '<b>' . self::h((string) $t['id']) . '</b>'], $t['area'] . ' — ' . $t['case'], (string) $t['expected'],
                $res((string) $t['result']), $t['score'] === null ? '—' : $t['score'] . ' / 5', $ev($t['live1']), $ev($t['live7']),
            ], (array) $d['tests']), null, [4], 'small');

        $aiRows = [];
        $byMod7 = [];
        foreach ((array) ($d['ai7']['modules'] ?? []) as $m) {
            $byMod7[$m['module']] = $m;
        }
        $pc = static fn ($v) => $v === null ? '—' : $v . ' %';
        foreach ((array) ($d['aiDay']['modules'] ?? []) as $m) {
            $w = $byMod7[$m['module']] ?? [];
            $aiRows[] = [(string) $m['label'], (string) (int) $m['detections'], (int) $m['tp'] . ' / ' . (int) $m['fp'] . ' / ' . (int) $m['fn'],
                $pc($m['precision']), $pc($m['recall']), $pc($m['f1']),
                (string) (int) ($w['detections'] ?? 0), (int) ($w['tp'] ?? 0) . ' / ' . (int) ($w['fp'] ?? 0) . ' / ' . (int) ($w['fn'] ?? 0),
                $pc($w['precision'] ?? null), $pc($w['recall'] ?? null), $pc($w['f1'] ?? null)];
        }
        $body .= '<h2>AI accuracy per module (reviewer verdicts)</h2>';
        if (isset($d['aiDay']['error']) || isset($d['ai7']['error'])) {
            $body .= '<p class="muted">AI metrics unavailable: ' . self::h((string) ($d['aiDay']['error'] ?? $d['ai7']['error'])) . '</p>';
        }
        $body .= $aiRows ? self::table(['Module', 'Day det.', 'Day TP/FP/FN', 'Precision', 'Recall', 'F1', '7 d det.', '7 d TP/FP/FN', 'Precision', 'Recall', 'F1'],
            $aiRows, null, [1, 3, 4, 5, 6, 8, 9, 10], 'small') : '<p class="muted">No AI metrics.</p>';

        $body .= '<h2 class="pb">Evaluation criteria (' . count((array) ($d['computed']['rows'] ?? [])) . ')</h2>';
        $body .= self::table(['No.', 'Category', 'Criterion', 'Weight', 'Score', 'Weighted', 'Status', 'Observation'],
            array_map(static fn ($r) => [(string) $r['no'], (string) $r['category'], (string) $r['criterion'], (string) $r['weight'],
                $r['score'] === null ? '—' : (string) $r['score'], (string) $r['weighted'], $res((string) $r['status']),
                mb_substr((string) $r['observation'], 0, 160)], (array) ($d['computed']['rows'] ?? [])), null, [0, 3, 4, 5], 'small');

        $rep = (array) ($d['report'] ?? []);
        $narr = [];
        foreach (['vendor' => 'Vendor', 'summary' => 'Executive summary', 'strengths' => 'Key strengths', 'gaps' => 'Key gaps',
                  'recommendation' => 'Recommendation', 'prepared_by' => 'Prepared by', 'report_date' => 'Report date'] as $k => $label) {
            if (trim((string) ($rep[$k] ?? '')) !== '') {
                $narr[] = [['html' => '<b>' . self::h($label) . '</b>'], ['html' => nl2br(self::h((string) $rep[$k]))]];
            }
        }
        if ($narr) {
            $body .= '<h2>Final report notes</h2>' . self::table(['Item', 'Text'], $narr);
        }
        return self::toPdf(self::page('POC KPI Report', $date, $body), 'landscape');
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
        self::$camLocs = (array) ($config['poc']['cam_locations'] ?? []);
        $store = new EventStore($pdo, $config);
        $att   = (new Attendance($store, $config))->withOvertime(new Overtime($pdo, $config));
        $day   = $att->daily($date, []);
        $profiles = $store->personProfiles();
        $pos   = self::positions($pdo, $profiles);
        $rows  = [];
        foreach ((array) ($day['rows'] ?? []) as $r) {
            $pid = (string) ($r['personId'] ?? '');
            $ev  = (array) ($r['ot']['evidence'] ?? []);
            $rows[] = [
                'staffId' => (string) ($r['staffId'] ?? ''), 'name' => (string) ($r['name'] ?? ''),
                'department' => (string) ($r['department'] ?? ''), 'plant' => (string) ($r['plant'] ?? ''),
                'shift' => trim((string) ($r['shift'] ?? '') . ' ' . ($r['shiftStart'] ?? '') . '–' . ($r['shiftEnd'] ?? ''), ' –'),
                'clockIn' => $r['clockIn'] ?? null,
                'clockInLoc' => self::camL((string) (($r['clockInLoc'] ?? '') ?: ($ev['inCam'] ?? ''))),
                'clockOut' => $r['clockOut'] ?? null,
                'clockOutLoc' => self::camL((string) (($r['clockOutLoc'] ?? '') ?: ($ev['outCam'] ?? ''))),
                'hours' => $r['hours'] ?? null, 'status' => (string) ($r['status'] ?? ''),
                'lateMin' => (int) ($r['lateMin'] ?? 0), 'flags' => (array) ($r['flags'] ?? []),
                'otMin' => is_array($r['ot'] ?? null) ? Overtime::effective($r['ot']) : 0,
                // Attendance sheet CSV extras.
                'personId' => $pid, 'position' => (string) ($pos[$pid] ?? ''),
                'lastSeen' => $r['lastSeen'] ?? null, 'lastLoc' => self::camL((string) ($r['lastLoc'] ?? '')),
                'sightings' => (int) ($r['sightings'] ?? 0), 'plants' => implode(', ', array_map('strval', (array) ($r['plants'] ?? []))),
            ];
        }
        // Enrolled but switched off in the register (not watch-list entries): listed in the CSV only.
        $inactive = [];
        foreach ($profiles as $pid => $p) {
            if (empty($p['active']) && empty($p['blacklist'])) {
                $inactive[] = ['staffId' => (string) $p['staffId'], 'name' => (string) $p['name'], 'position' => (string) ($pos[(string) $pid] ?? ''),
                               'department' => (string) $p['department'], 'plant' => (string) $p['plant'], 'shift' => (string) $p['shift']];
            }
        }
        return ['kpi' => (array) ($day['kpi'] ?? []), 'rows' => $rows, 'enrolled' => count($profiles), 'inactive' => $inactive];
    }

    /**
     * person_id → position / designation. person_profiles has no designation column
     * today: a designation / position / job_title / title column is used when one is
     * added, else the short one-line "about" note — the same rule the People page uses.
     * @return array<string, string>
     */
    private static function positions(PDO $pdo, array $profiles): array
    {
        $out = [];
        try {
            foreach ($pdo->query('SELECT * FROM person_profiles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                foreach (['designation', 'position', 'job_title', 'jobtitle', 'title'] as $c) {
                    $v = trim((string) ($r[$c] ?? ''));
                    if ($v !== '') {
                        $out[(string) $r['person_id']] = mb_substr($v, 0, 120);
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            // fall back to the about line below
        }
        foreach ($profiles as $pid => $p) {
            $pid = (string) $pid;
            $a = trim((string) ($p['about'] ?? ''));
            if (!isset($out[$pid]) && $a !== '' && mb_strlen($a) <= 48 && !str_contains($a, "\n")) {
                $out[$pid] = $a;
            }
        }
        return $out;
    }

    /**
     * Attendance sheet — one row per enrolled person (active register rows, absent
     * included, then inactive profiles). UTF-8 with BOM so Excel opens it directly;
     * text cells starting with = + - @ (or tab / CR) are prefixed with ' (formula injection).
     */
    public static function attendanceCsv(array $d, string $date): string
    {
        $cell = static function ($v): string {
            if ($v === null) {
                return '';
            }
            if (is_int($v) || is_float($v)) {
                return (string) $v;
            }
            $s = str_replace(["\r\n", "\r", "\n"], ' ', (string) $v);
            return preg_match('/^[=+\-@\t]/', $s) ? "'" . $s : $s;
        };
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        $put = static function (array $row) use ($fh, $cell): void {
            fputcsv($fh, array_map($cell, $row), ',', '"', '');
        };
        if (isset($d['error'])) {
            $put(['Attendance for ' . $date . ' could not be built: ' . $d['error']]);
        } else {
            $statusTxt = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'pending' => 'Not yet in', 'off' => 'Off day'];
            $flagTxt   = ['missing_out' => 'Missing clock-out', 'early_out' => 'Early clock-out', 'off_day' => 'Worked on off day'];
            $put(['Date', 'Staff ID', 'Name', 'Position / Designation', 'Department', 'Plant', 'Shift', 'Status', 'Late (min)',
                  'First detection (in)', 'In location', 'Last detection (out)', 'Out location',
                  'Hours', 'Last seen', 'Last seen location', 'Sightings', 'Plants visited', 'OT (min)', 'Exceptions']);
            $rows = (array) ($d['rows'] ?? []);
            usort($rows, static fn ($a, $b) => [strtolower((string) $a['department']), strtolower((string) $a['name'])]
                <=> [strtolower((string) $b['department']), strtolower((string) $b['name'])]);
            $time = static fn ($t) => $t ? (string) $t : '';
            foreach ($rows as $r) {
                $put([
                    $date, $r['staffId'], $r['name'], $r['position'] ?? '', $r['department'], $r['plant'], $r['shift'],
                    $statusTxt[$r['status']] ?? ucfirst((string) $r['status']), (int) $r['lateMin'],
                    $time($r['clockIn']), $r['clockInLoc'],
                    $time($r['clockOut']), $r['clockOutLoc'],
                    $r['hours'] === null ? '' : (float) $r['hours'],
                    $time($r['lastSeen'] ?? null), $r['lastLoc'] ?? '', (int) ($r['sightings'] ?? 0), $r['plants'] ?? '',
                    (int) $r['otMin'], implode('; ', array_map(static fn ($x) => $flagTxt[$x] ?? (string) $x, (array) $r['flags'])),
                ]);
            }
            foreach ((array) ($d['inactive'] ?? []) as $r) {
                $put([$date, $r['staffId'], $r['name'], $r['position'], $r['department'], $r['plant'], $r['shift'],
                      'Inactive (not on register)', '', '', '', '', '', '', '', '', '', '', '', '']);
            }
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        return $out;
    }

    /**
     * The day's detections: events.trigger_at (the camera / Vision AI trigger time,
     * see EventStore::detectedAt) decides the day, so events stored late still count.
     */
    private static function collectAlerts(array $config, PDO $pdo, string $date): array
    {
        self::$camLocs = (array) ($config['poc']['cam_locations'] ?? []);
        require_once __DIR__ . '/DashboardMapper.php';
        require_once __DIR__ . '/EventStore.php';
        require_once __DIR__ . '/Text.php';
        $from = date('Y-m-d 00:00:00', strtotime($date));
        $to   = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $sql  = 'SELECT id, uuid, stream, device_serial, device_name, policy_name, policy_desc, trigger_image_type, event_type,'
              . ' alert_level, person_name, person_id, similarity, trigger_time, received_at, trigger_at, status, assignee, acked_at,'
              . ' resolved_at, severity_override, ticket_no, ticketed_at, feed_kind, msg_source, attributes_json, decoded_json,'
              . " CASE WHEN raw_json LIKE '%\"targetValue\":\"-99\"%' OR raw_json LIKE '%\"targetValue\":-99%' THEN 1 ELSE 0 END AS raw99"
              . ' FROM events WHERE trigger_at >= :f AND trigger_at < :t'
              . " AND (decoded_json IS NULL OR decoded_json NOT LIKE '%\"CamOff\":%')"   // switched off per camera (lib/CamDetect.php)
              . ' ORDER BY trigger_at, id LIMIT ' . self::MAX_SCAN;
        $st = $pdo->prepare($sql);
        $st->execute(['f' => $from, 't' => $to]);

        $out = ['total' => 0, 'byMod' => [], 'bySev' => array_fill_keys(self::SEV_ORDER, 0), 'byCam' => [], 'byStream' => [],
                'byStatus' => ['open' => 0, 'ack' => 0, 'resolved' => 0], 'byHour' => array_fill(0, 24, 0), 'bySource' => [],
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
                      'event_type', 'assignee', 'trigger_time', 'received_at', 'trigger_at'] as $k) {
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
            $src = trim((string) ($row['msg_source'] ?? '')) ?: 'unspecified';
            $out['bySource'][$src] = ($out['bySource'][$src] ?? 0) + 1;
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
        arsort($out['bySource']);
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
        // Report shows location names only: cameras sharing a location are one row.
        $out['camCount'] = count($out['byCam']);
        $out['byCam'] = self::byLocation($out['byCam']);
        foreach ($out['incidents'] as &$g) {
            $g['camera'] = self::camL((string) $g['camera']);
        }
        unset($g);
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
        self::$camLocs = (array) ($config['poc']['cam_locations'] ?? []);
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
        self::$camLocs = (array) ($config['poc']['cam_locations'] ?? []);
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

        // Extended sections (each isolated): performance, storage, detection summary, endpoints.
        $perf      = self::guard(static fn () => self::collectPerf($pdo, $date));
        $storage   = self::guard(static fn () => self::collectStorage($config, $pdo, $root));
        $detect    = self::guard(static fn () => self::collectDetections($config, $pdo, $date, $alerts, $root));
        $endpoints = self::guard(static fn () => self::probeEndpoints($config));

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
                foreach ([(string) ($r['stream'] ?? ''), (string) ($r['serial'] ?? ''), $name] as $id) {
                    $l = self::camL($id);
                    if (trim($id) !== '' && $l !== trim($id)) {   // shown by its location name, not CAMxx
                        $name = $l;
                        break;
                    }
                }
                $cams[] = ['name' => $name, 'serial' => (string) ($r['serial'] ?? ''), 'online' => $online, 'detections' => $n];
                if ($online === false) {
                    $off[] = $name;
                } else {
                    $on++;
                }
            }
            $n = count($fleet);
            if ($off) {
                $off = self::locLabels(array_column($cams, 'name'), $off);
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
                $nz   = count($zero);
                $zero = self::locLabels(array_column($cams, 'name'), $zero);
                return ['WARN', $nz . ' camera(s) with no detections: ' . implode(', ', array_slice($zero, 0, 12)) . (count($zero) > 12 ? ' …' : '')];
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

        $add('Database & storage size', static function () use ($storage): array {
            if (isset($storage['error'])) {
                throw new RuntimeException((string) $storage['error']);
            }
            $s = $storage;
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

        $add('Server performance', static function () use ($perf): array {
            if (isset($perf['error'])) {
                return ['WARN', 'Not measured: ' . $perf['error']];
            }
            $load = $perf['load'] ?? null;
            $cpus = (int) ($perf['cpus'] ?? 0);
            $ping = $perf['db_ping_ms'] ?? null;
            $txt  = 'DB ping ' . ($ping === null ? '—' : $ping . ' ms')
                . (isset($perf['db_query_ms']) ? ' · day-count query ' . $perf['db_query_ms'] . ' ms' : '')
                . ($load ? ' · load ' . implode(' / ', $load) . ($cpus ? ' on ' . $cpus . ' CPU' : '') : ' · load average not reported by the host');
            $hot = $load && $cpus > 0 && (float) $load[1] > 2 * $cpus;
            $slowDb = $ping !== null && (float) $ping > 250;
            return [$hot || $slowDb ? 'WARN' : 'OK', $txt . ($hot ? ' — server under heavy load' : '') . ($slowDb ? ' — database slow to answer' : '')];
        });

        $add('Endpoint availability', static function () use ($endpoints): array {
            if (isset($endpoints['error'])) {
                return ['WARN', 'Not checked: ' . $endpoints['error']];
            }
            $list = (array) ($endpoints['list'] ?? []);
            if (!$list) {
                return ['WARN', 'No endpoints configured to check'];
            }
            $down = array_values(array_filter($list, static fn ($e) => $e['status'] !== 'OK'));
            $selfDown = array_filter($down, static fn ($e) => !empty($e['self']));
            $txt = (count($list) - count($down)) . ' of ' . count($list) . ' endpoints up';
            if (!$down) {
                return ['OK', $txt];
            }
            // WARN, not FAIL: this report itself runs on the site, so a failed self-probe is
            // usually the host refusing a loop-back request rather than a real outage.
            return ['WARN', $txt . ' · down / degraded: '
                . implode(', ', array_map(static fn ($e) => $e['name'] . ' (' . $e['detail'] . ')', array_slice($down, 0, 8)))
                . ($selfDown ? ' — the self-check may be blocked by the host (loop-back request)' : '')];
        });

        $rank = ['OK' => 0, 'WARN' => 1, 'FAIL' => 2];
        $overall = 'OK';
        foreach ($checks as $c) {
            if (($rank[$c['status']] ?? 0) > $rank[$overall]) {
                $overall = $c['status'];
            }
        }
        usort($cams, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return ['overall' => $overall, 'checks' => $checks, 'cameras' => $cams, 'at' => date('Y-m-d H:i:s'),
                'perf' => $perf, 'storage' => $storage, 'detections' => $detect, 'endpoints' => $endpoints];
    }

    /** PHP / host / database performance as of build time. */
    private static function collectPerf(PDO $pdo, string $date): array
    {
        $ms = static function (callable $fn): float {
            $t = hrtime(true);
            $fn();
            return round((hrtime(true) - $t) / 1e6, 1);
        };
        $pings = [];
        for ($i = 0; $i < 3; $i++) {
            $pings[] = $ms(static fn () => $pdo->query('SELECT 1')->fetchColumn());
        }
        $dayRows = null;
        $qMs = null;
        try {
            $qMs = $ms(static function () use ($pdo, $date, &$dayRows): void {
                $st = $pdo->prepare('SELECT COUNT(*) FROM events WHERE trigger_at >= :a AND trigger_at < :b');
                $st->execute(['a' => $date . ' 00:00:00', 'b' => date('Y-m-d 00:00:00', strtotime($date . ' +1 day'))]);
                $dayRows = (int) $st->fetchColumn();
            });
        } catch (Throwable $e) {
            $qMs = null;
        }
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $cpus = null;
        $cpuinfo = @is_readable('/proc/cpuinfo') ? (string) @file_get_contents('/proc/cpuinfo') : '';
        if ($cpuinfo !== '') {
            $cpus = preg_match_all('/^processor\s*:/m', $cpuinfo) ?: null;
        }
        $uptime = null;
        $up = @is_readable('/proc/uptime') ? (string) @file_get_contents('/proc/uptime') : '';
        if ($up !== '') {
            $uptime = (int) (float) $up;
        }
        $dbVer = '';
        try {
            $dbVer = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (Throwable $e) {
            $dbVer = '';
        }
        $opc = null;
        if (function_exists('opcache_get_status')) {
            $o = @opcache_get_status(false);
            $opc = is_array($o) ? !empty($o['opcache_enabled']) : false;
        }
        return [
            'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'os' => PHP_OS_FAMILY,
            'memory_limit' => (string) ini_get('memory_limit'), 'max_execution_time' => (string) ini_get('max_execution_time'),
            'opcache' => $opc, 'curl' => function_exists('curl_init'),
            'load' => is_array($load) ? array_map(static fn ($v) => round((float) $v, 2), array_slice($load, 0, 3)) : null,
            'cpus' => $cpus, 'uptime_s' => $uptime,
            'db_driver' => (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'db_version' => mb_substr($dbVer, 0, 60),
            'db_ping_ms' => round(array_sum($pings) / count($pings), 1), 'db_ping_max_ms' => max($pings),
            'db_query_ms' => $qMs, 'day_rows' => $dayRows,
            'peak_mem' => memory_get_peak_usage(true), 'mem_now' => memory_get_usage(true),
        ];
    }

    /** Database size (+ largest tables), storage/ and uploads/ folders, disk. */
    private static function collectStorage(array $config, PDO $pdo, string $root): array
    {
        require_once __DIR__ . '/Retention.php';
        $s = (new Retention($pdo, $config))->storage();
        $tables = [];
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            try {
                $st = $pdo->query('SELECT TABLE_NAME AS n, COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS b, COALESCE(TABLE_ROWS, 0) AS r'
                    . ' FROM information_schema.TABLES WHERE table_schema = DATABASE() ORDER BY b DESC LIMIT 12');
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
                    $tables[] = ['name' => (string) $t['n'], 'bytes' => (int) $t['b'], 'rows' => (int) $t['r']];
                }
            } catch (Throwable $e) {
                $tables = [];
            }
        }
        $fs = self::folderSizes($root);
        $free = @disk_free_space($root);
        $tot  = @disk_total_space($root);
        return [
            'driver' => (string) ($s['driver'] ?? ''), 'db_bytes' => (int) $s['db_bytes'], 'raw_log_bytes' => (int) $s['raw_log_bytes'],
            'attachments_bytes' => (int) $s['attachments_bytes'], 'uploads_bytes' => (int) $s['uploads_bytes'],
            'total_bytes' => (int) $s['total_bytes'], 'events' => (int) $s['events'], 'oldest' => (string) $s['oldest'],
            'events_per_day' => $s['events_per_day'], 'retention_days' => (int) $s['retention_days'],
            'projected_bytes' => (int) $s['projected_bytes'], 'projection_days' => (int) $s['projection_days'],
            'tables' => $tables, 'folders' => $fs['folders'], 'folders_total' => $fs['total'], 'partial' => $fs['partial'],
            'disk_free' => $free === false ? null : (int) $free, 'disk_total' => $tot === false ? null : (int) $tot,
        ];
    }

    /**
     * storage/ broken down by sub-folder (files at its top level grouped by kind) +
     * uploads/. Bounded: at most 200 000 files / 15 s walked, else partial = true.
     */
    private static function folderSizes(string $root): array
    {
        $budget = ['files' => 200000, 'until' => microtime(true) + 15, 'partial' => false];
        $walk = static function (string $dir) use (&$budget): array {
            $n = 0;
            $c = 0;
            try {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile()) {
                        $n += (int) $f->getSize();
                        $c++;
                    }
                    if (--$budget['files'] <= 0 || ($c % 500 === 0 && microtime(true) > $budget['until'])) {
                        $budget['partial'] = true;
                        break;
                    }
                }
            } catch (Throwable $e) {
                // unreadable folder: count what was seen
            }
            return [$n, $c];
        };
        $groups = [];
        $addTo = static function (string $label, int $bytes, int $files) use (&$groups): void {
            $groups[$label] ??= ['label' => $label, 'bytes' => 0, 'files' => 0];
            $groups[$label]['bytes'] += $bytes;
            $groups[$label]['files'] += $files;
        };
        $names = ['attachments' => 'Ticket / incident attachments', 'sessions' => 'Login sessions', 'reports' => 'Saved reports',
                  'kiosk' => 'Kiosk captures', 'live_snap' => 'Live snapshots', 'live_relay' => 'Live relay cache',
                  'thumbs' => 'Thumbnails', 'pdf_fonts' => 'PDF font cache', 'proofs' => 'Proof images'];
        $sd = $root . '/storage';
        foreach (is_dir($sd) ? (scandir($sd) ?: []) : [] as $e) {
            if ($e === '.' || $e === '..' || $budget['partial']) {
                continue;
            }
            $p = $sd . '/' . $e;
            if (is_dir($p)) {
                [$b, $c] = $walk($p);
                $addTo('storage/' . $e . (isset($names[$e]) ? ' — ' . $names[$e] : ''), $b, $c);
                continue;
            }
            $b = (int) @filesize($p);
            $label = match (true) {
                (bool) preg_match('/\.log(\.\d+)?$/', $e)            => 'storage — logs (*.log)',
                str_starts_with($e, 'events.jsonl')                   => 'storage — raw event log (events.jsonl*)',
                (bool) preg_match('/\.sqlite(-wal|-shm)?$/', $e)       => 'storage — SQLite database',
                (bool) preg_match('/\.(json|lock|ver|tmp)$/', $e)      => 'storage — state / cache files',
                default                                               => 'storage — other files',
            };
            $addTo($label, $b, 1);
        }
        if (is_dir($root . '/uploads') && !$budget['partial']) {
            [$b, $c] = $walk($root . '/uploads');
            $addTo('uploads/ — photos, floor plans', $b, $c);
        }
        $list = array_values($groups);
        usort($list, static fn ($x, $y) => $y['bytes'] <=> $x['bytes']);
        return ['folders' => $list, 'total' => array_sum(array_column($list, 'bytes')), 'partial' => $budget['partial']];
    }

    /** Detection summary of the report day: alerts breakdown + checks / verdicts per module. */
    private static function collectDetections(array $config, PDO $pdo, string $date, array $alerts, string $root): array
    {
        $a = $date . ' 00:00:00';
        $b = date('Y-m-d 00:00:00', strtotime($date . ' +1 day'));
        $rows = static function (string $sql) use ($pdo, $a, $b): ?array {
            try {
                $st = $pdo->prepare($sql);
                $st->execute(['a' => $a, 'b' => $b]);
                return $st->fetchAll(PDO::FETCH_NUM);
            } catch (Throwable $e) {
                return null;   // table missing on this install
            }
        };
        $out = [];
        if (!isset($alerts['error'])) {
            $hours = (array) ($alerts['byHour'] ?? []);
            $peak = $hours && max($hours) > 0 ? (int) array_search(max($hours), $hours, true) : null;
            $out += [
                'total' => (int) ($alerts['total'] ?? 0), 'byMod' => (array) ($alerts['byMod'] ?? []), 'bySev' => (array) ($alerts['bySev'] ?? []),
                'byCam' => array_slice((array) ($alerts['byCam'] ?? []), 0, 15, true),
                'cameras' => (int) ($alerts['camCount'] ?? count((array) ($alerts['byCam'] ?? []))),
                'locations' => count((array) ($alerts['byCam'] ?? [])),
                'bySource' => (array) ($alerts['bySource'] ?? []), 'byHour' => $hours, 'peakHour' => $peak,
                'recognitions' => (int) ($alerts['recognitions'] ?? 0), 'strangers' => (int) ($alerts['strangers'] ?? 0),
            ];
        } else {
            $out['alertsError'] = (string) $alerts['error'];
        }
        $ppe = $rows("SELECT COUNT(*), SUM(CASE WHEN missing IS NOT NULL AND missing <> '' THEN 1 ELSE 0 END) FROM ppe_checks WHERE checked_at >= :a AND checked_at < :b");
        if ($ppe) {
            $out['ppe'] = ['checks' => (int) $ppe[0][0], 'violations' => (int) ($ppe[0][1] ?? 0)];
        }
        // AI-verified vs rejected: AI PPE checks by status, zone verdicts by module.
        $verify = [];
        foreach ([
            'AI PPE check (status)'     => 'SELECT status, COUNT(*) FROM ppe_ai_checks WHERE created_at >= :a AND created_at < :b GROUP BY status',
            'Restricted area (verdict)' => "SELECT COALESCE(verdict, ''), COUNT(*) FROM restricted_events WHERE detected_at >= :a AND detected_at < :b GROUP BY COALESCE(verdict, '')",
            'Forklift (verdict)'        => "SELECT COALESCE(verdict, ''), COUNT(*) FROM forklift_events WHERE detected_at >= :a AND detected_at < :b GROUP BY COALESCE(verdict, '')",
            'Behaviour (verdict)'       => "SELECT COALESCE(verdict, ''), COUNT(*) FROM behaviour_events WHERE started_at >= :a AND started_at < :b GROUP BY COALESCE(verdict, '')",
        ] as $label => $sql) {
            $r = $rows($sql);
            if ($r) {
                $m = [];
                foreach ($r as [$k, $n]) {
                    $m[(string) $k !== '' ? (string) $k : 'unreviewed'] = (int) $n;
                }
                arsort($m);
                $verify[$label] = $m;
            }
        }
        $out['verify'] = $verify;
        try {
            require_once __DIR__ . '/VaiEvents.php';
            if (VaiEvents::enabled($config)) {
                $st = VaiEvents::state($root . '/storage');
                $ls = (array) ($st['last_stats'] ?? []);
                $out['vaiPull'] = ['last_run' => (int) ($st['last_run'] ?? 0), 'last_ok' => (int) ($st['last_ok'] ?? 0),
                                   'stored' => (int) ($ls['stored'] ?? 0), 'seen' => (int) ($ls['seen'] ?? 0)];
            }
        } catch (Throwable $e) {
            // optional
        }
        return $out;
    }

    /** Public URL safe to print: scheme://host[:port]/path — no user info, query or fragment. */
    private static function safeUrl(string $url): string
    {
        $p = parse_url(trim($url));
        if (!is_array($p) || empty($p['host'])) {
            return '';
        }
        $scheme = strtolower((string) ($p['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        return $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '') . (string) ($p['path'] ?? '');
    }

    /** [name, url, ca file, self] for the dashboard itself + every configured upstream. */
    private static function endpointList(array $config): array
    {
        $self = self::safeUrl((string) ($config['app']['url'] ?? '')) ?: 'https://kianjoo.weststar-dev.com';
        $list = [['Dashboard API (this site)', rtrim($self, '/') . '/api/health', '', true]];
        $vaiOn = (string) ($config['detection']['source'] ?? '') === 'vai';
        $cands = [
            ['Vision AI API', (string) ($config['vai']['base'] ?? ''), (string) ($config['vai']['ca_file'] ?? '')],
            ['TM One Vision AI' . ($vaiOn ? ' (detection source)' : ''), (string) ($config['vai_tmone']['base'] ?? ''), ''],
            ['SenseStudio API', (string) ($config['sense_api']['base'] ?? ''), ''],
            ['Foundry relay', (string) ($config['dashboard_relay']['base'] ?? ''), (string) ($config['dashboard_relay']['ca_file'] ?? '')],
            ['Live bridge (go2rtc)', (string) (($config['live']['api_base'] ?? '') ?: ($config['live']['stream_base'] ?? '')), ''],
            ['MediaMTX WebRTC', (string) ($config['live']['webrtc_base'] ?? ''), ''],
        ];
        $seen = [strtolower($list[0][1]) => true];
        foreach ($cands as [$name, $url, $ca]) {
            $u = self::safeUrl($url);
            if ($u === '' || isset($seen[strtolower($u)])) {
                continue;
            }
            $seen[strtolower($u)] = true;
            $list[] = [$name, $u, $ca, false];
        }
        return $list;
    }

    /**
     * Time one GET per endpoint, all in parallel (connect 4 s, total PROBE_S). No
     * credentials are sent. Any HTTP answer from an upstream = reachable (an API
     * base often answers 401 / 404); 5xx = degraded; the dashboard's own
     * /api/health must answer 200. A TLS certificate the host does not trust still
     * proves the server answered (self-signed relay / proxy).
     */
    private static function probeEndpoints(array $config): array
    {
        $list = self::endpointList($config);
        if (!function_exists('curl_multi_init')) {
            throw new RuntimeException('cURL is not available on this host');
        }
        $mh = curl_multi_init();
        $hs = [];
        foreach ($list as $i => [$name, $url, $ca]) {
            $ch = curl_init($url);
            $got = 0;
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false, CURLOPT_HEADER => false, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => self::PROBE_S, CURLOPT_NOSIGNAL => true,
                CURLOPT_USERAGENT => 'KJ-DailyReport/1.0 (health probe)', CURLOPT_HTTPHEADER => ['Accept: */*'],
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                // Discard the body; stop after 64 KB (a stream endpoint never ends).
                CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$got): int {
                    $got += strlen($chunk);
                    return $got > 65536 ? 0 : strlen($chunk);
                },
            ]);
            if ($ca !== '' && is_file($ca)) {
                curl_setopt($ch, CURLOPT_CAINFO, $ca);
            }
            curl_multi_add_handle($mh, $ch);
            $hs[$i] = $ch;
        }
        $res = [];
        $deadline = microtime(true) + self::PROBE_S + 3;
        do {
            $st = curl_multi_exec($mh, $running);
            while ($info = curl_multi_info_read($mh)) {
                $res[spl_object_id($info['handle'])] = (int) $info['result'];
            }
            if ($running && $st === CURLM_OK) {
                curl_multi_select($mh, 0.5);
            }
        } while ($running && $st === CURLM_OK && microtime(true) < $deadline);
        while ($info = curl_multi_info_read($mh)) {
            $res[spl_object_id($info['handle'])] = (int) $info['result'];
        }
        $certErr = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];
        $out = [];
        foreach ($list as $i => [$name, $url, , $isSelf]) {
            $ch   = $hs[$i];
            $err  = $res[spl_object_id($ch)] ?? 28;   // unfinished at the deadline = timeout
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $ms   = (int) round(1000 * (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME));
            $ttfb = (int) round(1000 * (float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME));
            if ($code > 0 && ($err === 0 || $err === 23)) {
                $ok = $isSelf ? $code === 200 : $code < 500;
                $status = $ok ? 'OK' : ($isSelf ? 'FAIL' : 'WARN');
                $detail = 'HTTP ' . $code . ($ok ? '' : ($code >= 500 ? ' server error' : ' unexpected'));
            } elseif (in_array($err, $certErr, true) && !$isSelf) {
                $status = 'OK';
                $detail = 'answered · TLS certificate not trusted by this host';
            } else {
                $status = 'FAIL';
                $detail = $err === 28 ? 'timeout after ' . self::PROBE_S . ' s' : 'unreachable: ' . curl_strerror($err);
            }
            $out[] = ['name' => $name, 'url' => $url, 'self' => (bool) $isSelf, 'status' => $status, 'code' => $code,
                      'ms' => $ms, 'ttfb_ms' => $ttfb, 'detail' => $detail];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return ['list' => $out, 'at' => date('Y-m-d H:i:s')];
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
                'perf' => self::perfSummary((array) ($h['perf'] ?? [])),
                'storage' => self::storageSummary((array) ($h['storage'] ?? [])),
                'detections' => self::detectSummary((array) ($h['detections'] ?? [])),
                'endpoints' => isset($h['endpoints']['error']) ? ['error' => (string) $h['endpoints']['error']]
                    : array_map(static fn ($e) => ['name' => $e['name'], 'status' => $e['status'], 'code' => $e['code'], 'ms' => $e['ms'], 'detail' => $e['detail']],
                        (array) ($h['endpoints']['list'] ?? [])),
            ],
        ];
    }

    private static function perfSummary(array $p): array
    {
        if (!$p || isset($p['error'])) {
            return ['error' => (string) ($p['error'] ?? 'not measured')];
        }
        return [
            'php' => 'PHP ' . $p['php'] . ' (' . $p['sapi'] . ', ' . $p['os'] . ')' . (($p['opcache'] ?? null) ? ' · OPcache on' : (($p['opcache'] ?? null) === false ? ' · OPcache off' : '')),
            'memory' => 'peak ' . self::bytes((int) ($p['peak_mem'] ?? 0)) . ' of limit ' . $p['memory_limit'],
            'load' => !empty($p['load']) ? implode(' / ', $p['load']) . ' (1 / 5 / 15 min)' . (!empty($p['cpus']) ? ' · ' . $p['cpus'] . ' CPU' : '') : 'not reported by the host',
            'uptime' => isset($p['uptime_s']) ? self::ago((int) $p['uptime_s']) : '',
            'db' => strtoupper((string) $p['db_driver']) . ($p['db_version'] !== '' ? ' ' . $p['db_version'] : '') . ' · ping ' . $p['db_ping_ms'] . ' ms'
                . ($p['db_query_ms'] !== null ? ' · day query ' . $p['db_query_ms'] . ' ms (' . number_format((int) $p['day_rows']) . ' rows)' : ''),
            'build' => isset($p['build_ms']) ? round($p['build_ms'] / 1000, 1) . ' s' : (isset($p['collect_ms']) ? round($p['collect_ms'] / 1000, 1) . ' s (data)' : ''),
        ];
    }

    private static function storageSummary(array $s): array
    {
        if (!$s || isset($s['error'])) {
            return ['error' => (string) ($s['error'] ?? 'not measured')];
        }
        $top = array_slice((array) ($s['folders'] ?? []), 0, 4);
        return [
            'db' => self::bytes((int) $s['db_bytes']) . ' · ' . number_format((int) $s['events']) . ' events (' . $s['events_per_day'] . '/day)'
                . ' · retention ' . ((int) $s['retention_days'] > 0 ? (int) $s['retention_days'] . ' days' : 'off'),
            'files' => self::bytes((int) $s['folders_total']) . ' in storage/ + uploads/' . (!empty($s['partial']) ? ' (partial count)' : ''),
            'top' => implode(' · ', array_map(static fn ($f) => preg_replace('/ — .*$/', '', (string) $f['label']) . ' ' . self::bytes((int) $f['bytes']), $top)),
            'disk' => $s['disk_free'] !== null ? self::bytes((int) $s['disk_free']) . ' free' . ($s['disk_total'] ? ' of ' . self::bytes((int) $s['disk_total'])
                . ' (' . round(100 * (1 - $s['disk_free'] / max(1, $s['disk_total']))) . '% used)' : '') : 'not reported by the host',
            'projected' => self::bytes((int) $s['projected_bytes']) . ' at ' . (int) $s['projection_days'] . ' days',
        ];
    }

    private static function detectSummary(array $d): array
    {
        if (!$d || isset($d['error'])) {
            return ['error' => (string) ($d['error'] ?? 'not available')];
        }
        $mods = [];
        foreach ((array) ($d['byMod'] ?? []) as $m => $n) {
            $mods[] = (self::MOD_LABELS[$m] ?? ucfirst((string) $m)) . ' ' . $n;
        }
        $cams = [];
        foreach (array_slice((array) ($d['byCam'] ?? []), 0, 3, true) as $c => $n) {
            $cams[] = $c . ' ' . $n;
        }
        $ver = [];
        foreach ((array) ($d['verify'] ?? []) as $label => $m) {
            $ver[] = preg_replace('/ \(.*\)$/', '', (string) $label) . ': ' . implode(', ', array_map(static fn ($k, $v) => $k . ' ' . $v, array_keys($m), $m));
        }
        return [
            'total' => (int) ($d['total'] ?? 0), 'cameras' => (int) ($d['cameras'] ?? 0),
            'modules' => implode(' · ', $mods), 'topCams' => implode(' · ', $cams),
            'peak' => isset($d['peakHour']) && $d['peakHour'] !== null ? sprintf('%02d:00–%02d:59 (%d)', $d['peakHour'], $d['peakHour'], (int) ($d['byHour'][$d['peakHour']] ?? 0)) : '',
            'ppe' => isset($d['ppe']) ? $d['ppe']['checks'] . ' checks · ' . $d['ppe']['violations'] . ' non-compliant' : '',
            'verify' => implode(' | ', $ver),
        ];
    }

    /** HTML body (lib/EmailTemplate.php). */
    public static function emailHtml(array $s, string $date, int $attached = 4, array $errors = [], bool $csv = false): string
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
        $opt = static fn (array $rows) => array_values(array_filter($rows, static fn ($r) => $r !== null && (string) $r[1] !== ''));

        $dt = (array) ($h['detections'] ?? []);
        $dHtml = !$dt ? '' : (isset($dt['error']) ? $err((string) $dt['error']) : EmailTemplate::rows($opt([
            ['Detections', $dt['total'] . ' from ' . $dt['cameras'] . ' camera(s)'],
            ['By module', (string) $dt['modules']],
            ['Busiest locations', (string) $dt['topCams']],
            ['Peak hour', (string) $dt['peak']],
            ['PPE checks', (string) $dt['ppe']],
            ['AI-verified / verdicts', mb_substr((string) $dt['verify'], 0, 300)],
        ])));
        $pf = (array) ($h['perf'] ?? []);
        $pHtml = !$pf ? '' : (isset($pf['error']) ? $err((string) $pf['error']) : EmailTemplate::rows($opt([
            ['Runtime', (string) $pf['php']],
            ['Memory', (string) $pf['memory']],
            ['Load average', (string) $pf['load']],
            ['Server uptime', (string) $pf['uptime']],
            ['Database', (string) $pf['db']],
            ['Report build time', (string) $pf['build']],
        ])));
        $sg = (array) ($h['storage'] ?? []);
        $sHtml = !$sg ? '' : (isset($sg['error']) ? $err((string) $sg['error']) : EmailTemplate::rows($opt([
            ['Database', (string) $sg['db']],
            ['Files', (string) $sg['files']],
            ['Largest folders', (string) $sg['top']],
            ['Disk', (string) $sg['disk']],
            ['Projected size', (string) $sg['projected']],
        ])));
        $ep = $h['endpoints'] ?? null;
        $eHtml = '';
        if (is_array($ep) && isset($ep['error'])) {
            $eHtml = $err((string) $ep['error']);
        } elseif (is_array($ep) && $ep) {
            $eHtml = EmailTemplate::rows(array_map(static fn ($e) => [
                (string) $e['name'],
                ($e['status'] === 'OK' ? 'UP' : ($e['status'] === 'WARN' ? 'DEGRADED' : 'DOWN')) . ' · ' . $e['detail'] . ' · ' . (int) $e['ms'] . ' ms',
                self::ST_COLORS[$e['status']] ?? null,
            ], $ep));
        }
        $n = 4;
        $more = '';
        foreach ([['Detection summary', $dHtml], ['Server performance', $pHtml], ['Storage', $sHtml], ['Endpoint availability (now)', $eHtml]] as [$t, $x]) {
            if ($x !== '') {
                $more .= $section(++$n . ' · ' . $t) . $x;
            }
        }

        $html = EmailTemplate::heading('Daily report — ' . $day)
            . EmailTemplate::sub('Previous-day summary · generated ' . date('Y-m-d H:i') . ' MYT')
            . $section('1 · Attendance') . $attHtml
            . $section('2 · Alerts') . $alHtml
            . $section('3 · Tickets') . $tHtml
            . $section('4 · Server health (now)') . EmailTemplate::rows($hRows)
            . $more
            . EmailTemplate::p('<b>' . $attached . ' PDF report' . ($attached === 1 ? '' : 's') . ' attached</b> — attendance, alerts, tickets and server health for ' . htmlspecialchars($day) . '.'
                . ($csv ? ' Plus <b>' . htmlspecialchars(self::csvName($date)) . '</b>: the full attendance sheet (every enrolled person, position, first / last detection time).' : ''))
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
            $camRows[] = [self::camL((string) $c), (string) $n, round(100 * $n / $total) . '%'];
        }
        $body .= '<h2>By location</h2>' . ($camRows ? self::table(['Location', 'Detections', 'Share'], $camRows, count((array) ($d['byCam'] ?? [])), [1, 2]) : '<p class="muted">No detections.</p>');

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
        $body .= $inc ? self::table(['Time', 'Detections', 'Location', 'Module', 'Severity', 'Title', 'Person', 'Status'],
            array_map(static fn ($r) => [
                date('H:i', (int) $r['ts']) . (isset($r['last']) && (int) $r['last'] - (int) $r['ts'] >= 60 ? '–' . date('H:i', (int) $r['last']) : ''),
                (string) ($r['n'] ?? 1), self::camL((string) $r['camera']), self::MOD_LABELS[$r['mod']] ?? ucfirst((string) $r['mod']),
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
                (string) ($t['assignee_name'] ?? '') ?: '—', self::camL((string) (($t['location'] ?? '') ?: ($t['camera'] ?? ''))) ?: '—',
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

        $body .= self::renderHealthExtra($d);

        // One row per location (cameras sharing a location name are merged; no camera ids).
        $locs = [];
        foreach ((array) ($d['cameras'] ?? []) as $c) {
            $l = self::camL((string) $c['name']);
            $locs[$l] ??= ['n' => 0, 'on' => 0, 'off' => 0, 'det' => 0];
            $locs[$l]['n']++;
            $locs[$l]['det'] += (int) $c['detections'];
            if ($c['online'] === true) {
                $locs[$l]['on']++;
            } elseif ($c['online'] === false) {
                $locs[$l]['off']++;
            }
        }
        if ($locs) {
            ksort($locs, SORT_NATURAL | SORT_FLAG_CASE);
            $rows = [];
            foreach ($locs as $l => $x) {
                if ($x['on'] + $x['off'] === 0) {
                    $st = 'Unknown';
                } else {
                    $ok  = $x['off'] === 0;
                    $txt = $x['n'] === 1 ? ($ok ? 'Online' : 'Offline') : ($ok ? 'All ' . $x['n'] . ' online' : $x['on'] . ' of ' . $x['n'] . ' online');
                    $st  = ['html' => '<b style="color:' . ($ok ? '#199468' : ($x['on'] > 0 ? '#D89A16' : '#E23434')) . '">' . self::h($txt) . '</b>'];
                }
                $rows[] = [(string) $l, (string) $x['n'], $st, $x['det'] === 0 ? ['html' => '<b style="color:#D89A16">0</b>'] : (string) $x['det']];
            }
            $body .= '<h2>Camera locations — detections on the report day</h2>' . self::table(['Location', 'Cameras', 'Status', 'Detections'], $rows, null, [1, 3]);
        }
        return self::toPdf(self::page('Server Health Check', $date, $body), 'portrait');
    }

    /** Endpoints, performance, storage and detection-summary sections of the health PDF. */
    private static function renderHealthExtra(array $d): string
    {
        $body = '';
        $chip = static fn (string $st, string $txt) => ['html' => '<span class="chip" style="background:' . (self::ST_COLORS[$st] ?? '#525A78') . '">' . self::h($txt) . '</span>'];
        $na = static fn (string $what, $x) => '<p class="muted">' . self::h($what) . ' unavailable: ' . self::h((string) ($x['error'] ?? 'no data')) . '</p>';

        $ep = (array) ($d['endpoints'] ?? []);
        if ($ep) {
            $body .= '<h2>Endpoint availability</h2>';
            $body .= isset($ep['error']) ? $na('Endpoint checks', $ep) : self::table(['Endpoint', 'URL (no credentials)', 'Status', 'HTTP', 'Latency', 'Detail'],
                array_map(static fn ($e) => [
                    ['html' => '<b>' . self::h((string) $e['name']) . '</b>'], (string) $e['url'],
                    $chip((string) $e['status'], $e['status'] === 'OK' ? 'UP' : ($e['status'] === 'WARN' ? 'DEGRADED' : 'DOWN')),
                    $e['code'] ? (string) $e['code'] : '—', (int) $e['ms'] . ' ms', (string) $e['detail'],
                ], (array) ($ep['list'] ?? [])), null, [3, 4], 'small')
                . '<p class="muted">One GET per endpoint at ' . self::h((string) ($ep['at'] ?? '')) . ', ' . self::PROBE_S . ' s timeout, no credentials sent. '
                . 'An upstream answering any HTTP status counts as reachable; this site\'s /api/health must answer 200.</p>';
        }

        $p = (array) ($d['perf'] ?? []);
        if ($p) {
            $body .= '<h2>Server performance</h2>';
            if (isset($p['error'])) {
                $body .= $na('Performance', $p);
            } else {
                $rows = [
                    ['PHP', 'PHP ' . $p['php'] . ' · ' . $p['sapi'] . ' · ' . $p['os'] . (($p['curl'] ?? true) ? '' : ' · cURL missing')],
                    ['OPcache', $p['opcache'] === null ? 'Not available' : ($p['opcache'] ? 'Enabled' : 'Disabled')],
                    ['Memory', 'Peak ' . self::bytes((int) $p['peak_mem']) . ' (now ' . self::bytes((int) $p['mem_now']) . ') · memory_limit ' . $p['memory_limit']
                        . ' · max_execution_time ' . $p['max_execution_time'] . ' s'],
                    ['Load average', !empty($p['load']) ? implode(' / ', $p['load']) . ' (1 / 5 / 15 min)' . (!empty($p['cpus']) ? ' on ' . $p['cpus'] . ' CPU' : '') : 'Not reported by the host'],
                    ['Server uptime', isset($p['uptime_s']) ? self::ago((int) $p['uptime_s']) : 'Not reported by the host'],
                    ['Database', strtoupper((string) $p['db_driver']) . ($p['db_version'] !== '' ? ' ' . $p['db_version'] : '')],
                    ['DB latency', 'SELECT 1: avg ' . $p['db_ping_ms'] . ' ms, max ' . $p['db_ping_max_ms'] . ' ms'
                        . ($p['db_query_ms'] !== null ? ' · day event count: ' . $p['db_query_ms'] . ' ms (' . number_format((int) $p['day_rows']) . ' rows)' : '')],
                    ['Report build', (isset($p['collect_ms']) ? 'data collected in ' . round($p['collect_ms'] / 1000, 1) . ' s' : '—')
                        . (isset($p['build_ms']) ? ' · total ' . round($p['build_ms'] / 1000, 1) . ' s' : '')],
                ];
                $body .= self::table(['Metric', 'Value'], $rows);
            }
        }

        $s = (array) ($d['storage'] ?? []);
        if ($s) {
            $body .= '<h2>Storage of the system data</h2>';
            if (isset($s['error'])) {
                $body .= $na('Storage', $s);
            } else {
                $used = ($s['disk_free'] !== null && $s['disk_total']) ? round(100 * (1 - $s['disk_free'] / max(1, $s['disk_total']))) . '% used' : '';
                $body .= self::tiles([
                    ['Database', self::bytes((int) $s['db_bytes']), '#3826F2', strtoupper((string) $s['driver'])],
                    ['Files (storage + uploads)', self::bytes((int) $s['folders_total']), '#525A78', !empty($s['partial']) ? 'partial' : ''],
                    ['Disk free', $s['disk_free'] !== null ? self::bytes((int) $s['disk_free']) : '—', '#199468', $used],
                    ['Events stored', number_format((int) $s['events']), '#525A78', $s['events_per_day'] . '/day'],
                ]);
                $body .= '<p class="muted">Oldest event ' . self::h((string) ($s['oldest'] ?: '—')) . ' · retention '
                    . ((int) $s['retention_days'] > 0 ? (int) $s['retention_days'] . ' days' : 'off') . ' · projected '
                    . self::bytes((int) $s['projected_bytes']) . ' at ' . (int) $s['projection_days'] . ' days · raw event log '
                    . self::bytes((int) $s['raw_log_bytes']) . '.</p>';
                $left = '<h2>Folders</h2>' . (($s['folders'] ?? []) ? self::table(['Folder', 'Files', 'Size'],
                    array_map(static fn ($f) => [(string) $f['label'], number_format((int) $f['files']), self::bytes((int) $f['bytes'])], array_slice((array) $s['folders'], 0, 20)),
                    null, [1, 2], 'small') : '<p class="muted">No folders read.</p>');
                $right = '<h2>Largest database tables</h2>' . (($s['tables'] ?? []) ? self::table(['Table', 'Rows (est.)', 'Size'],
                    array_map(static fn ($t) => [(string) $t['name'], number_format((int) $t['rows']), self::bytes((int) $t['bytes'])], (array) $s['tables']),
                    null, [1, 2], 'small') : '<p class="muted">Per-table sizes are reported for MySQL only.</p>');
                $body .= '<table class="layout"><tr><td style="width:56%;padding-right:8px">' . $left . '</td><td style="width:44%;padding-left:8px">' . $right . '</td></tr></table>';
            }
        }

        $x = (array) ($d['detections'] ?? []);
        if ($x) {
            $body .= '<h2>Detection summary (report day)</h2>';
            if (isset($x['error'])) {
                $body .= $na('Detection summary', $x);
            } else {
                if (isset($x['alertsError'])) {
                    $body .= '<p class="muted">Detections unavailable: ' . self::h((string) $x['alertsError']) . '</p>';
                } else {
                    $total = max(1, (int) $x['total']);
                    $sev = (array) ($x['bySev'] ?? []);
                    $body .= self::tiles([
                        ['Detections', (int) $x['total'], '#3826F2'],
                        ['Cameras', (int) $x['cameras'], '#525A78'],
                        ['Critical / high', (int) ($sev['critical'] ?? 0) + (int) ($sev['high'] ?? 0), '#E23434'],
                        ['Recognitions', (int) $x['recognitions'], '#199468'],
                        ['Strangers', (int) $x['strangers'], '#E77320'],
                        ['Peak hour', $x['peakHour'] === null ? '—' : sprintf('%02d:00', $x['peakHour']), '#525A78'],
                    ]);
                    $mods = [];
                    foreach ((array) $x['byMod'] as $m => $n) {
                        $mods[] = [self::MOD_LABELS[$m] ?? ucfirst((string) $m), (string) $n, round(100 * $n / $total) . '%'];
                    }
                    $srcs = [];
                    foreach ((array) $x['bySource'] as $k => $n) {
                        $srcs[] = [(string) $k, (string) $n];
                    }
                    $cams = [];
                    foreach ((array) $x['byCam'] as $c => $n) {
                        $cams[] = [self::camL((string) $c), (string) $n, round(100 * $n / $total) . '%'];
                    }
                    $body .= '<table class="layout"><tr><td style="width:50%;padding-right:8px">'
                        . '<h2>Per module</h2>' . ($mods ? self::table(['Module', 'Count', 'Share'], $mods, null, [1, 2], 'small') : '<p class="muted">None.</p>')
                        . '<h2>Per source</h2>' . ($srcs ? self::table(['Message source', 'Count'], array_slice($srcs, 0, 10), null, [1], 'small') : '<p class="muted">None.</p>')
                        . '</td><td style="width:50%;padding-left:8px">'
                        . '<h2>Per location (top 15)</h2>' . ($cams ? self::table(['Location', 'Count', 'Share'], $cams, (int) ($x['locations'] ?? count($cams)), [1, 2], 'small') : '<p class="muted">None.</p>')
                        . '</td></tr></table>';
                    $hours = (array) ($x['byHour'] ?? []);
                    if (array_sum($hours) > 0) {
                        $max = max(1, max($hours));
                        $cells = $labels = '';
                        for ($i = 0; $i < 24; $i++) {
                            $n = (int) ($hours[$i] ?? 0);
                            $cells .= '<td class="bar"><div class="num">' . ($n ?: '') . '</div><div style="height:' . max(1, (int) round(60 * $n / $max)) . 'px;background:' . ($n ? '#3826F2' : '#E2E5F1') . '"></div></td>';
                            $labels .= '<td class="bl">' . sprintf('%02d', $i) . '</td>';
                        }
                        $body .= '<h2>Per hour</h2><table class="hours"><tr>' . $cells . '</tr><tr>' . $labels . '</tr></table>';
                    }
                }
                $ver = [];
                if (isset($x['ppe'])) {
                    $ver[] = ['PPE checks', $x['ppe']['checks'] . ' checks · ' . $x['ppe']['violations'] . ' non-compliant'
                        . ($x['ppe']['checks'] ? ' · ' . round(100 * ($x['ppe']['checks'] - $x['ppe']['violations']) / $x['ppe']['checks'], 1) . '% compliant' : '')];
                }
                foreach ((array) ($x['verify'] ?? []) as $label => $m) {
                    $ver[] = [(string) $label, implode(' · ', array_map(static fn ($k, $v) => $k . ': ' . $v, array_keys($m), $m))];
                }
                if (isset($x['vaiPull'])) {
                    $v = $x['vaiPull'];
                    $ver[] = ['Vision AI pull', 'last run ' . ($v['last_run'] ? date('Y-m-d H:i', $v['last_run']) : 'never') . ' · last success '
                        . ($v['last_ok'] ? date('Y-m-d H:i', $v['last_ok']) : 'never') . ' · last run stored ' . $v['stored'] . ' of ' . $v['seen']];
                }
                $body .= '<h2>AI-verified vs rejected</h2>' . ($ver ? self::table(['Check', 'Result on the report day'], $ver)
                    : '<p class="muted">No AI checks or zone verdicts recorded on the report day.</p>');
            }
        }
        return $body;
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

    private static function saveState(string $dir, array $st, string $file = self::STATE): void
    {
        $f = $dir . '/' . $file;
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
