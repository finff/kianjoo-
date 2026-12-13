<?php
/**
 * The server-side automations that must run with no dashboard open, in one place
 * so every cron entry point runs the same set:
 *
 *   bin/ai_worker.php            (cPanel CLI cron, every minute)
 *   GET /api/pipeline/run        (cPanel curl cron, provision token)
 *   GET /api/report/cron         (provision token)
 *
 * Jobs: Vision AI detection pull, scheduled Insights report e-mail, behaviour
 * scan, unattended-alert escalation, daily retention purge, daily report (+ POC
 * KPI report, with catch-up of missed days), camera / detection outage alert
 * (lib/OutageMonitor.php). Each one self-throttles and locks,
 * so calling run() every minute from several entry points is safe; feed.php
 * (the dashboard poll) still triggers the same jobs as before.
 *
 * Every run stamps storage/cron_heartbeat.json {<via>: ISO time} — shown in
 * GET /api/settings → daily_report_status.cron — so a dead cron is visible.
 */

declare(strict_types=1);

final class CronJobs
{
    /**
     * @param string $via entry point label for the heartbeat (cli | pipeline | report_cron)
     * @param string[] $skip job keys the caller already runs itself
     * @return array{vai_events:mixed, automations:array<string,mixed>}
     */
    public static function run(array $config, PDO $pdo, string $via, array $skip = []): array
    {
        $root = dirname(__DIR__);
        self::beat($config, $via);
        $vai = null;
        if (!in_array('vai', $skip, true)) {
            try {
                require_once $root . '/lib/VaiEvents.php';
                $vai = VaiEvents::maybePull($pdo, $config, $root . '/storage');
            } catch (Throwable $e) {
                error_log('[cron] vai events: ' . $e->getMessage());
            }
        }
        $jobs = [
            'report'       => static function () use ($config, $pdo, $root) { require_once $root . '/lib/Insights.php'; return Reporter::maybeSend($config, $pdo); },
            'behaviour'    => static function () use ($config, $pdo, $root) { require_once $root . '/lib/Behaviour.php'; require_once $root . '/lib/EventStore.php';
                                  return (new Behaviour($pdo, $config, new EventStore($pdo, $config)))->maybeScan(60); },
            'escalation'   => static function () use ($config, $pdo, $root) { require_once $root . '/lib/Escalation.php'; return Escalation::maybeRun($config, $pdo, 60); },
            'retention'    => static function () use ($config, $pdo, $root) { require_once $root . '/lib/Retention.php'; return Retention::maybeRun($pdo, $config, 86400, 1500); },
            'daily_report' => static function () use ($config, $pdo, $root) { require_once $root . '/lib/DailyReport.php'; $r = DailyReport::maybeSend($config, $pdo);
                                  return $r === null ? null : (!empty($r['ok']) ? 'sent ' . ($r['date'] ?? '') : 'error'); },
            'outage'       => static function () use ($config, $pdo, $root) { require_once $root . '/lib/OutageMonitor.php'; $r = OutageMonitor::maybeCheck($config, $pdo);
                                  return $r === null ? null : (($r['action'] ?? null) ? $r['action'] . (!empty($r['mail']['ok']) ? ' sent' : ' failed') : (!empty($r['active']) ? 'active' : 'ok')); },
        ];
        $auto = [];
        foreach ($jobs as $k => $fn) {
            if (in_array($k, $skip, true)) {
                continue;
            }
            try {
                $r = $fn();
                $auto[$k] = is_scalar($r) || $r === null ? $r : 'ran';
            } catch (Throwable $e) {
                $auto[$k] = 'error: ' . mb_substr($e->getMessage(), 0, 120);
                error_log('[cron] ' . $k . ': ' . $e->getMessage());
            }
        }
        return ['vai_events' => $vai, 'automations' => $auto];
    }

    /** Stamp storage/cron_heartbeat.json[$via] = now (best effort). */
    private static function beat(array $config, string $via): void
    {
        $raw = (string) ($config['storage']['raw_log'] ?? '');
        $f   = ($raw !== '' ? dirname($raw) : dirname(__DIR__) . '/storage') . '/cron_heartbeat.json';
        $st  = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        $st  = is_array($st) ? $st : [];
        $st[$via] = date('c');
        @file_put_contents($f, json_encode($st, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
