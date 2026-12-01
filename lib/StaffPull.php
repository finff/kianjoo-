<?php
/**
 * Pull staff from a SenseStudio person group into the dashboard's employee
 * profiles (/api/employees/pull-group, and automatically from feed.php).
 *
 * Two sources:
 *  - 'sense' (default): the main SenseStudio connection ($config['sense_api'],
 *    the server detections come from). A member becomes the profile keyed by
 *    its SenseStudio uid — the person_id face detections carry — and ss_uid is
 *    set. The photo is the enrolled imageURI (served via images.base).
 *  - 'vai': TM Vision AI ($config['vai'], through its self-signed proxy).
 *    Its uids overlap the main server's person ids, so they never become a
 *    profile key or ss_uid: a member updates the profile already linked to it
 *    (vai_uid), else the profile with the same staff id, else a new profile
 *    keyed "vai-<uid>". The face photo is downloaded server-side to
 *    /uploads/profiles/vai-<uid>.jpg (browsers can't load the proxy's images);
 *    storage/vai_photos.json remembers which imageURI each file came from so
 *    an unchanged photo is not downloaded again.
 *
 * An operator-uploaded photo (/uploads/…, not a vai- file) is never replaced.
 * Nothing is ever deleted by a pull.
 *
 * Face matching: detections still come from the main SenseStudio, so VAI staff
 * with no ss_uid are enrolled there through the normal employee sync
 * (Attendance::sync → group attendance.ss_group_id) by pushToSense().
 * maybeAuto() runs pull (hourly) + push (≤ 10 per run, every 5 min while some
 * are pending) piggy-backed on the feed poll; storage/vai_pull_status.json
 * records the last run for the Settings card.
 */

declare(strict_types=1);

require_once __DIR__ . '/SenseApi.php';
require_once __DIR__ . '/ImageTool.php';

final class StaffPull
{
    public const STATUS_FILE   = 'vai_pull_status.json';
    private const PHOTO_INDEX  = 'vai_photos.json';
    private const PULL_EVERY   = 3600;    // automatic group pull: at most hourly
    private const PUSH_EVERY   = 300;     // enrol backlog: every 5 min while pending
    private const PUSH_MAX     = 10;      // enrolments per run (keeps the poll short)
    private const FAIL_BACKOFF = 86400;   // a failed enrolment is retried after a day (or when the photo changes)

    private string $stateDir;

    public function __construct(
        private SenseApi $api,
        private string $source,     // 'sense' | 'vai'
        private string $appRoot,    // uploads/profiles lives under this root
        ?string $stateDir = null,   // storage dir (photo index); default {appRoot}/storage
    ) {
        $this->stateDir = rtrim($stateDir ?? ($appRoot . '/storage'), '/\\');
    }

    /**
     * Every member of the group: [uid => {uid,name,staff_id,photo,desc}].
     *
     * @return array{ok:bool,error?:string,members?:array<string,array>}
     */
    public function members(string $gid): array
    {
        $members = [];
        for ($page = 1; $page <= 20; $page++) {
            $r = $this->api->listGroupMembers($gid, $page, 200);
            if (!$r['ok']) {
                return ['ok' => false, 'error' => (string) ($r['msg'] ?? $r['error'] ?? 'member list failed')];
            }
            $d    = $r['data'] ?? [];
            $list = $d['list'] ?? $d['records'] ?? (is_array($d) && array_is_list($d) ? $d : []);
            foreach ((array) $list as $m) {
                $m   = (array) $m;
                $uid = (string) ($m['uid'] ?? $m['personId'] ?? '');
                if ($uid === '') {
                    continue;
                }
                $members[$uid] = [
                    'uid'      => $uid,
                    'name'     => trim((string) (($m['cnName'] ?? '') ?: ($m['enName'] ?? '') ?: ('Person ' . $uid))),
                    'staff_id' => trim((string) ($m['idNumber'] ?? '')),
                    'photo'    => (string) (($m['imageURI'] ?? '') ?: ($m['imageUrl'] ?? '')),
                    'desc'     => (string) ($m['desc'] ?? ''),
                    'sts'      => (string) ($m['sts'] ?? '0'),
                ];
            }
            $total = (int) ($d['total'] ?? 0);
            if (count((array) $list) < 200 || ($total && count($members) >= $total)) {
                break;
            }
        }
        return ['ok' => true, 'members' => $members];
    }

    /**
     * Preview ($write = false: no DB writes, no downloads) or import the group.
     * $deadline (unix time): photo downloads past it are deferred to the next run.
     *
     * @return array{ok:bool,error?:string}&array<string,mixed>
     */
    public function run(string $gid, EventStore $store, bool $write, ?float $deadline = null): array
    {
        $got = $this->members($gid);
        if (!$got['ok']) {
            return $got;
        }
        $members = $got['members'];
        return $this->source === 'vai'
            ? $this->runVai($gid, $members, $store, $write, $deadline)
            : $this->runSense($gid, $members, $store, $write);
    }

    // ── main SenseStudio (unchanged behaviour) ───────────────

    private function runSense(string $gid, array $members, EventStore $store, bool $write): array
    {
        if (!$write) {
            return ['ok' => true, 'source' => 'sense', 'group_id' => $gid, 'count' => count($members), 'members' => array_values($members)];
        }
        $prof  = $store->personProfiles();
        $byUid = [];
        foreach ($prof as $pid => $p) {
            if (($p['ssUid'] ?? '') !== '') {
                $byUid[(string) $p['ssUid']] = (string) $pid;
            }
        }
        $res = ['ok' => true, 'source' => 'sense', 'group_id' => $gid, 'created' => 0, 'updated' => 0, 'people' => []];
        foreach ($members as $uid => $m) {
            $pid  = $byUid[$uid] ?? (string) $uid;
            $old  = $prof[$pid] ?? null;
            // Keep an operator-uploaded photo (/uploads/…); otherwise use the enrolled face.
            $keep = $old && str_contains((string) ($old['photo'] ?? ''), '/uploads/');
            $store->savePersonProfile($pid, [
                'name'     => $m['name'],
                'staff_id' => $m['staff_id'] !== '' ? $m['staff_id'] : (string) ($old['staffId'] ?? ''),
                'age'      => (string) ($old['age'] ?? ''),
                'gender'   => (string) ($old['gender'] ?? ''),
                'about'    => (string) ($old['about'] ?? $old['notes'] ?? ''),
                'photo'    => $keep || $m['photo'] === '' ? null : $m['photo'],
            ] + ($old ? [] : ['active' => true]), 'SenseStudio group ' . $gid);
            $store->setSyncState($pid, (string) $uid, 'synced', null);
            $old ? $res['updated']++ : $res['created']++;
            $res['people'][] = ['person_id' => $pid, 'name' => $m['name'], 'staff_id' => $m['staff_id'], 'new' => !$old];
        }
        return $res + ['count' => count($members)];
    }

    // ── TM Vision AI ─────────────────────────────────────────

    private function runVai(string $gid, array $members, EventStore $store, bool $write, ?float $deadline): array
    {
        $prof    = $store->personProfiles();
        $byVai   = [];
        $byStaff = [];
        foreach ($prof as $pid => $p) {
            if (($p['vaiUid'] ?? '') !== '') {
                $byVai[(string) $p['vaiUid']] = (string) $pid;
            }
            $sid = strtolower(trim((string) ($p['staffId'] ?? '')));
            if ($sid !== '' && !isset($byStaff[$sid])) {
                $byStaff[$sid] = (string) $pid;
            }
        }
        $index   = $this->photoIndex();
        $deleted = array_flip(self::deletedUids($this->stateDir));
        $res = ['ok' => true, 'source' => 'vai', 'group_id' => $gid, 'count' => count($members), 'preview' => !$write,
                'created' => 0, 'updated' => 0, 'photos_saved' => 0, 'photos_failed' => 0, 'photos_kept' => 0,
                'photos_unchanged' => 0, 'photos_deferred' => 0, 'skipped' => 0, 'people' => [], 'errors' => [], 'photo_changed' => []];
        $claimed = [];
        foreach ($members as $uid => $m) {
            $uid = (string) $uid;
            // Deactivated on VAI, or deleted from the dashboard: never (re)created.
            if ($m['sts'] !== '0' || isset($deleted[$uid])) {
                $res['skipped']++;
                continue;
            }
            // 1) already linked  2) same staff id (not linked to another VAI person)  3) new vai-<uid>
            $pid = $byVai[$uid] ?? null;
            if ($pid === null && $m['staff_id'] !== '') {
                $cand = $byStaff[strtolower($m['staff_id'])] ?? null;
                if ($cand !== null && ($prof[$cand]['vaiUid'] ?? '') === '') {
                    $pid = $cand;
                }
            }
            if ($pid === null || isset($claimed[$pid])) {
                $pid = 'vai-' . self::safeId($uid);
            }
            $claimed[$pid] = true;
            $old = $prof[$pid] ?? null;

            $oldPhoto = (string) ($old['photo'] ?? '');
            $keep     = str_contains($oldPhoto, '/uploads/') && !str_contains($oldPhoto, '/uploads/profiles/vai-');
            $photo    = null;
            $photoOut = $keep ? 'kept' : ($m['photo'] === '' ? 'none' : 'download');
            if ($keep) {
                $res['photos_kept']++;
            } elseif ($write && $m['photo'] !== '') {
                $mine = preg_match('#/uploads/profiles/(vai-[A-Za-z0-9_\-]+\.(?:jpg|png|webp))$#', $oldPhoto, $mm)
                    && is_file($this->appRoot . '/uploads/profiles/' . $mm[1]);
                if ($mine && ($index[$uid] ?? null) === $m['photo']) {
                    $photoOut = $oldPhoto;          // same VAI image, already stored
                    $res['photos_unchanged']++;
                } elseif ($deadline !== null && microtime(true) >= $deadline) {
                    $photoOut = 'deferred';         // next run fetches it
                    $res['photos_deferred']++;
                } else {
                    $saved = $this->savePhoto($uid, $m['photo']);
                    if ($saved['ok']) {
                        $photo    = $saved['url'];
                        $photoOut = $photo;
                        $index[$uid] = $m['photo'];
                        $res['photos_saved']++;
                        if ($saved['changed']) {
                            $res['photo_changed'][] = $pid;
                        }
                    } else {
                        $photoOut = null;
                        $res['photos_failed']++;
                        $res['errors'][] = $m['name'] . ' (' . $uid . '): ' . $saved['error'];
                    }
                }
            }

            // A profile the pull created (vai-…) follows VAI's name; an operator's
            // profile matched by staff id keeps its own name.
            $name = (str_starts_with($pid, 'vai-') || !$old || trim((string) $old['name']) === '') ? $m['name'] : (string) $old['name'];
            if ($write) {
                $store->savePersonProfile($pid, [
                    'name'     => $name,
                    'staff_id' => $m['staff_id'] !== '' ? $m['staff_id'] : (string) ($old['staffId'] ?? ''),
                    'age'      => (string) ($old['age'] ?? ''),
                    'gender'   => (string) ($old['gender'] ?? ''),
                    'about'    => (string) ($old['about'] ?? $old['notes'] ?? ''),
                    'photo'    => $photo,
                ] + ($old ? [] : ['active' => true, 'department' => '']), 'Vision AI group ' . $gid);
                $store->setVaiUid($pid, $uid);
            }
            $old ? $res['updated']++ : $res['created']++;
            $res['people'][] = ['person_id' => $pid, 'name' => $name, 'staff_id' => $m['staff_id'],
                                'vai_uid' => $uid, 'new' => !$old, 'photo' => $photoOut];
        }
        if ($write) {
            $this->savePhotoIndex($index);
        }
        $res['errors'] = array_slice($res['errors'], 0, 20);
        return $res;
    }

    /**
     * Download a VAI face image and store it as uploads/profiles/vai-<uid>.<ext>.
     *
     * @return array{ok:bool,url?:string,changed?:bool,error?:string}
     */
    private function savePhoto(string $uid, string $imageUri): array
    {
        $bytes = $this->api->downloadImage($imageUri);
        if ($bytes === null) {
            return ['ok' => false, 'error' => 'image download failed'];
        }
        if (strlen($bytes) > 8 * 1024 * 1024) {
            return ['ok' => false, 'error' => 'image too large'];
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][ImageTool::mimeOf($bytes) ?? ''] ?? null;
        if ($ext === null) {
            return ['ok' => false, 'error' => 'not a JPG/PNG/WEBP image'];
        }
        $dir = rtrim($this->appRoot, '/\\') . '/uploads/profiles';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'could not create uploads/profiles'];
        }
        $name    = 'vai-' . self::safeId($uid) . '.' . $ext;
        $path    = $dir . '/' . $name;
        $changed = !is_file($path) || md5_file($path) !== md5($bytes);
        if ($changed) {
            if (@file_put_contents($path, $bytes, LOCK_EX) === false) {
                return ['ok' => false, 'error' => 'could not write ' . $name];
            }
            @chmod($path, 0644);
        }
        return ['ok' => true, 'url' => '/uploads/profiles/' . $name, 'changed' => $changed];
    }

    private function photoIndex(): array
    {
        $f = $this->stateDir . '/' . self::PHOTO_INDEX;
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($j) ? $j : [];
    }

    private function savePhotoIndex(array $index): void
    {
        @file_put_contents($this->stateDir . '/' . self::PHOTO_INDEX, json_encode($index, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** VAI uids of employees deleted from the dashboard (storage/vai_deleted.json) — a pull skips them. */
    public static function deletedUids(string $stateDir): array
    {
        $f = rtrim($stateDir, '/\\') . '/vai_deleted.json';
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($j) ? array_values(array_map('strval', $j)) : [];
    }

    public static function markDeleted(string $stateDir, string $uid): void
    {
        $list = self::deletedUids($stateDir);
        if ($uid !== '' && !in_array($uid, $list, true)) {
            $list[] = $uid;
            @file_put_contents(rtrim($stateDir, '/\\') . '/vai_deleted.json', json_encode($list), LOCK_EX);
        }
    }

    private static function safeId(string $uid): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $uid) ?: md5($uid), 0, 56);
    }

    // ── enrol VAI staff on the main SenseStudio (face matching) ─────────

    /**
     * Enrol VAI-linked employees that have no main-SenseStudio uid yet, through
     * the normal employee sync (Attendance::sync: upload face → create person →
     * add to attendance.ss_group_id). Failures are recorded by that sync
     * ("Sync failed" + reason) and retried after FAIL_BACKOFF, or sooner when
     * the pull stored a new photo ($photoChanged person ids). A login failure
     * stops the run and leaves the profiles' sync state as it was.
     *
     * @return array{pushed:int,failed:int,backoff:int,pending:int,errors:list<string>,error?:string}
     */
    public static function pushToSense(EventStore $store, array $config, SenseApi $sense, string $appRoot,
                                       int $max, float $deadline, array $photoChanged = []): array
    {
        require_once __DIR__ . '/Attendance.php';
        $out = ['pushed' => 0, 'failed' => 0, 'backoff' => 0, 'pending' => 0, 'errors' => []];
        if (!$sense->ready()) {
            $out['error'] = 'SenseStudio API not configured';
            return $out;
        }
        $changed = array_flip(array_map('strval', $photoChanged));
        $todo = [];
        foreach ($store->personProfiles() as $pid => $p) {
            if ($p['vaiUid'] === '' || $p['ssUid'] !== '' || !$p['active'] || (string) $p['photo'] === '' || trim($p['staffId']) === '') {
                continue;
            }
            $failedAt = strtotime((string) $p['ssSynced']) ?: 0;
            if ($p['ssSync'] === 'failed' && !isset($changed[(string) $pid]) && time() - $failedAt < self::FAIL_BACKOFF) {
                $out['backoff']++;
                continue;
            }
            $todo[] = $p;
        }
        $att = new Attendance($store, $config);
        foreach ($todo as $i => $p) {
            if ($out['pushed'] + $out['failed'] >= $max || microtime(true) >= $deadline) {
                $out['pending'] = count($todo) - $i;
                break;
            }
            $r = $att->sync($p, $sense, $appRoot, null);
            if ($sense->loginBlocked()) {
                // Not this employee's fault — put the state back and stop.
                $store->setSyncState((string) $p['personId'], null, $p['ssSync'], $p['ssError'] !== '' ? $p['ssError'] : null);
                $out['pending'] = count($todo) - $i;
                $out['error']   = 'SenseStudio login failed — enrolment paused';
                break;
            }
            if (!empty($r['ok'])) {
                $out['pushed']++;
            } else {
                $out['failed']++;
                $out['errors'][] = $p['name'] . ': ' . ($r['error'] ?? 'error');
            }
        }
        $out['errors'] = array_slice($out['errors'], 0, 10);
        return $out;
    }

    // ── automatic run (feed.php piggy-back) + status ────────

    public static function status(string $stateDir): array
    {
        $f = rtrim($stateDir, '/\\') . '/' . self::STATUS_FILE;
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($j) ? $j : [];
    }

    public static function saveStatus(string $stateDir, array $status): void
    {
        @file_put_contents(rtrim($stateDir, '/\\') . '/' . self::STATUS_FILE,
            json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** Counts worth keeping from a pull result (no per-person list). */
    public static function pullSummary(array $r): array
    {
        if (empty($r['ok'])) {
            return ['error' => (string) ($r['error'] ?? 'pull failed')];
        }
        return array_intersect_key($r, array_flip(['group_id', 'count', 'created', 'updated', 'photos_saved', 'photos_failed',
            'photos_kept', 'photos_unchanged', 'photos_deferred', 'skipped'])) + ['errors' => array_slice((array) ($r['errors'] ?? []), 0, 5)];
    }

    /**
     * Pull group attendance.vai_pull_group_id (hourly) and enrol the backlog on
     * the main SenseStudio (every 5 min while pending). Cheap no-op when nothing
     * is due or Vision AI is not configured. Never deletes anything.
     */
    public static function maybeAuto(PDO $pdo, array $config, string $appRoot, int $budgetSec = 10, ?string $stateDir = null): ?array
    {
        $vai = $config['vai'] ?? [];
        if (($vai['base'] ?? '') === '' || ($vai['account'] ?? '') === '' || ($vai['password'] ?? '') === '') {
            return null;
        }
        $stateDir = rtrim($stateDir ?? ($appRoot . '/storage'), '/\\');
        $st  = self::status($stateDir);
        $now = time();
        $pullDue = $now - (int) ($st['last_pull_at'] ?? 0) >= self::PULL_EVERY;
        $pushDue = (int) ($st['push']['pending'] ?? 0) > 0 && $now - (int) ($st['last_push_at'] ?? 0) >= self::PUSH_EVERY;
        if (!$pullDue && !$pushDue) {
            return null;
        }
        $lock = @fopen($stateDir . '/vai_pull.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;   // another poll is already running it
        }
        try {
            $st = self::status($stateDir);   // re-read under the lock
            $t0 = microtime(true);
            require_once __DIR__ . '/EventStore.php';
            $store   = new EventStore($pdo, $config);
            $changed = [];
            if ($pullDue && $now - (int) ($st['last_pull_at'] ?? 0) >= self::PULL_EVERY) {
                // Stamp first: a crash or timeout must not turn into a retry on every poll.
                $st['last_pull_at'] = $now;
                self::saveStatus($stateDir, $st);
                $gid  = preg_replace('/\D/', '', (string) ($config['attendance']['vai_pull_group_id'] ?? '30006')) ?: '30006';
                $api  = new SenseApi($vai, $stateDir, 'vai_token.json');
                $pull = new self($api, 'vai', $appRoot, $stateDir);
                $r    = $pull->run($gid, $store, true, $t0 + $budgetSec);
                $changed = (array) ($r['photo_changed'] ?? []);
                $st['pull'] = self::pullSummary($r) + ['at' => date('Y-m-d H:i:s'), 'mode' => 'auto'];
                $pushDue = $pushDue || !empty($r['ok']);
            }
            if ($pushDue) {
                $st['last_push_at'] = time();
                self::saveStatus($stateDir, $st);
                $sense = new SenseApi($config['sense_api'] ?? [], $stateDir);
                $st['push'] = self::pushToSense($store, $config, $sense, $appRoot, self::PUSH_MAX,
                    microtime(true) + max(8, $budgetSec), $changed) + ['at' => date('Y-m-d H:i:s'), 'mode' => 'auto'];
            }
            self::saveStatus($stateDir, $st);
            return $st;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
