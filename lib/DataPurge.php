<?php
/**
 * DataPurge — deletes operational (non-configuration) records older than a cutoff
 * date, keeping everything from that date onward (default: keep today).
 *
 * Groups:
 *   detections  events (+ attributes, attachments dir), incident log, per-module
 *               event tables, AI checks / reviews / reports, strangers, notifications
 *   tickets     tickets + messages + attachments (rows and files)
 *   attendance  kiosk check-ins, overtime records, leave requests (+ attachments)
 *
 * Never touched: users, roles, person_profiles, face_templates, floorplans,
 * floorplan_cameras, user_dashboards, leave_types, leave_balances, cleaning_buttons,
 * and every storage/*.json settings file.
 *
 * Used by POST /api/data/purge (provision token only). Dry run by default.
 */
declare(strict_types=1);

final class DataPurge
{
    private const BATCH = 2000;

    /** group => [table => time column] (rows with column < cutoff are deleted). */
    private const SIMPLE = [
        'detections' => [
            'incident_log'             => 'created_at',
            'behaviour_events'         => 'started_at',
            'forklift_events'          => 'detected_at',
            'restricted_events'        => 'detected_at',
            'ppe_checks'               => 'checked_at',
            'ppe_ai_checks'            => 'created_at',
            'forklift_alerts'          => 'created_at',
            'cleaning_ai_checks'       => 'checked_at',
            'cleaning_log'             => 'session_date',
            'cleaning_button_sessions' => 'started_at',
            'custom_detect_runs'       => 'ran_at',
            'review_queue'             => 'created_at',
            'ai_reviews'               => 'created_at',
            'ai_person_state'          => 'updated_at',
            'ai_reports'               => 'created_at',
            'stranger_aliases'         => 'created_at',
            'stranger_profiles'        => 'updated_at',
            'notifications'            => 'created_at',
        ],
        'attendance' => [
            'kiosk_checkins'    => 'captured_at',
            'ot_records'        => 'work_date',
            'leave_attachments' => 'created_at',
            'leaves'            => 'created_at',
        ],
    ];

    private PDO $pdo;
    private string $root;
    private bool $mysql;
    private float $deadline;

    public function __construct(PDO $pdo, string $appRoot, float $budgetSec = 45.0)
    {
        $this->pdo      = $pdo;
        $this->root     = rtrim($appRoot, '/\\');
        $this->mysql    = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->deadline = microtime(true) + $budgetSec;
    }

    /**
     * @param string   $before 'Y-m-d' — rows strictly before this day's 00:00 go.
     * @param string[] $groups subset of detections|tickets|attendance
     * @return array{cutoff:string,dry:bool,done:bool,tables:array,files:int}
     */
    public function run(string $before, array $groups, bool $apply): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $before)) {
            throw new InvalidArgumentException('before must be Y-m-d');
        }
        if ($before > date('Y-m-d')) {
            throw new InvalidArgumentException('before cannot be in the future');
        }
        $cut    = $before . ' 00:00:00';
        $groups = array_values(array_intersect(['detections', 'tickets', 'attendance'], $groups));
        $out    = ['cutoff' => $cut, 'dry' => !$apply, 'done' => true, 'tables' => [], 'files' => 0];

        if (in_array('detections', $groups, true)) {
            $this->events($cut, $apply, $out);
        }
        if (in_array('tickets', $groups, true)) {
            $this->tickets($cut, $apply, $out);
        }
        foreach ($groups as $g) {
            foreach (self::SIMPLE[$g] ?? [] as $t => $col) {
                $this->simple($t, $col, $cut, $apply, $out);
            }
        }
        // Ticket evidence images (lib/TicketEvidence.php) go only with their ticket: rows + files
        // whose INC / TKT number no longer exists; evidence of surviving tickets is never touched.
        if ($apply && array_intersect(['detections', 'tickets'], $groups)) {
            require_once __DIR__ . '/TicketEvidence.php';
            $out['evidence_files'] = TicketEvidence::sweepOrphans($this->pdo);
            $out['files'] += $out['evidence_files'];
        }
        if ($apply && in_array('detections', $groups, true)) {
            $out['files'] += $this->eventDirs($cut);
            foreach (glob($this->root . '/storage/overview_*.json') ?: [] as $f) {
                @unlink($f);   // derived dashboard caches — rebuilt on next load
            }
        }
        return $out;
    }

    private function timeUp(): bool
    {
        return microtime(true) > $this->deadline;
    }

    private function exists(string $t): bool
    {
        try {
            $this->pdo->query("SELECT 1 FROM {$t} LIMIT 1");
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function count(string $sql, array $p = []): int
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($p);
        return (int) $q->fetchColumn();
    }

    private function simple(string $t, string $col, string $cut, bool $apply, array &$out): void
    {
        if (!$this->exists($t)) {
            return;
        }
        // Date-only columns compare against the day itself.
        $c   = in_array($col, ['session_date', 'work_date'], true) ? substr($cut, 0, 10) : $cut;
        $old = $this->count("SELECT COUNT(*) FROM {$t} WHERE {$col} < :c", ['c' => $c]);
        $row = ['old' => $old, 'kept' => $this->count("SELECT COUNT(*) FROM {$t}") - $old, 'deleted' => 0];
        if ($apply && $old > 0) {
            if ($this->mysql) {
                $del = $this->pdo->prepare("DELETE FROM {$t} WHERE {$col} < :c LIMIT " . self::BATCH);
                do {
                    $del->execute(['c' => $c]);
                    $n = $del->rowCount();
                    $row['deleted'] += $n;
                } while ($n > 0 && !$this->timeUp());
            } else {
                $del = $this->pdo->prepare("DELETE FROM {$t} WHERE {$col} < :c");
                $del->execute(['c' => $c]);
                $row['deleted'] = $del->rowCount();
            }
            if ($row['deleted'] < $old) {
                $out['done'] = false;
            }
        }
        $out['tables'][$t] = $row;
    }

    /** events by received_at, with their event_attributes rows. */
    private function events(string $cut, bool $apply, array &$out): void
    {
        if (!$this->exists('events')) {
            return;
        }
        $old  = $this->count('SELECT COUNT(*) FROM events WHERE received_at < :c', ['c' => $cut]);
        $row  = ['old' => $old, 'kept' => $this->count('SELECT COUNT(*) FROM events') - $old, 'deleted' => 0];
        $attr = $this->exists('event_attributes');
        $arow = null;
        if ($attr) {
            $ao   = $this->count('SELECT COUNT(*) FROM event_attributes a JOIN events e ON e.id = a.event_id WHERE e.received_at < :c', ['c' => $cut]);
            $arow = ['old' => $ao, 'kept' => $this->count('SELECT COUNT(*) FROM event_attributes') - $ao, 'deleted' => 0];
        }
        if ($apply && $old > 0) {
            $sel = $this->pdo->prepare('SELECT id FROM events WHERE received_at < :c ORDER BY id LIMIT ' . self::BATCH);
            while (!$this->timeUp()) {
                $sel->execute(['c' => $cut]);
                $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN));
                if (!$ids) {
                    break;
                }
                $in = implode(',', $ids);   // ints only
                if ($attr) {
                    $arow['deleted'] += $this->pdo->exec("DELETE FROM event_attributes WHERE event_id IN ({$in})");
                }
                $row['deleted'] += $this->pdo->exec("DELETE FROM events WHERE id IN ({$in})");
            }
            if ($row['deleted'] < $old) {
                $out['done'] = false;
            }
        }
        $out['tables']['events'] = $row;
        if ($arow !== null) {
            $out['tables']['event_attributes'] = $arow;
        }
    }

    /** tickets by created_at, with messages and attachments (rows + files). */
    private function tickets(string $cut, bool $apply, array &$out): void
    {
        if (!$this->exists('tickets')) {
            return;
        }
        $old = $this->count('SELECT COUNT(*) FROM tickets WHERE created_at < :c', ['c' => $cut]);
        $row = ['old' => $old, 'kept' => $this->count('SELECT COUNT(*) FROM tickets') - $old, 'deleted' => 0];
        $kids = [];
        foreach (['ticket_messages', 'ticket_attachments'] as $k) {
            if ($this->exists($k)) {
                $ko = $this->count("SELECT COUNT(*) FROM {$k} c JOIN tickets t ON t.id = c.ticket_id WHERE t.created_at < :c", ['c' => $cut]);
                $kids[$k] = ['old' => $ko, 'kept' => $this->count("SELECT COUNT(*) FROM {$k}") - $ko, 'deleted' => 0];
            }
        }
        if ($apply && $old > 0) {
            $sel = $this->pdo->prepare('SELECT id FROM tickets WHERE created_at < :c ORDER BY id LIMIT 500');
            while (!$this->timeUp()) {
                $sel->execute(['c' => $cut]);
                $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN));
                if (!$ids) {
                    break;
                }
                $in = implode(',', $ids);
                if (isset($kids['ticket_attachments'])) {
                    foreach ($this->pdo->query("SELECT stored_path FROM ticket_attachments WHERE ticket_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN) as $p) {
                        $out['files'] += $this->unlinkStored((string) $p);
                    }
                    $kids['ticket_attachments']['deleted'] += $this->pdo->exec("DELETE FROM ticket_attachments WHERE ticket_id IN ({$in})");
                }
                if (isset($kids['ticket_messages'])) {
                    $kids['ticket_messages']['deleted'] += $this->pdo->exec("DELETE FROM ticket_messages WHERE ticket_id IN ({$in})");
                }
                $row['deleted'] += $this->pdo->exec("DELETE FROM tickets WHERE id IN ({$in})");
            }
            if ($row['deleted'] < $old) {
                $out['done'] = false;
            }
        }
        $out['tables']['tickets'] = $row;
        foreach ($kids as $k => $r) {
            $out['tables'][$k] = $r;
        }
    }

    /** Deletes a stored file only when it resolves inside storage/. */
    private function unlinkStored(string $p): int
    {
        if ($p === '') {
            return 0;
        }
        $full = is_file($p) ? $p : $this->root . '/' . ltrim($p, '/\\');
        $real = realpath($full);
        $base = realpath($this->root . '/storage');
        if ($real === false || $base === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            return 0;
        }
        return @unlink($real) ? 1 : 0;
    }

    /** storage/attachments/<uuid>/ dirs last written before the cutoff whose event is gone. */
    private function eventDirs(string $cut): int
    {
        $base = $this->root . '/storage/attachments';
        if (!is_dir($base)) {
            return 0;
        }
        $ts   = strtotime($cut);
        $chk  = $this->pdo->prepare('SELECT 1 FROM events WHERE uuid = :u LIMIT 1');
        $n    = 0;
        foreach (scandir($base) ?: [] as $d) {
            $path = $base . '/' . $d;
            if ($d === '.' || $d === '..' || !is_dir($path) || @filemtime($path) >= $ts) {
                continue;
            }
            if ($this->timeUp()) {
                break;
            }
            $chk->execute(['u' => $d]);
            if ($chk->fetchColumn()) {
                continue;
            }
            foreach (scandir($path) ?: [] as $f) {
                if ($f !== '.' && $f !== '..' && is_file($path . '/' . $f) && @unlink($path . '/' . $f)) {
                    $n++;
                }
            }
            @rmdir($path);
        }
        return $n;
    }
}
