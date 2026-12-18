<?php
/**
 * Front controller for the SenseTime ingest API.
 *
 * Routes (all under /api):
 *   GET  /health                         -> liveness (no auth)
 *   GET  /                               -> capability summary (no auth)
 *   POST /ingest[/{stream}]              -> receive a SenseTime HTTP-Push event   [ingest token]
 *   GET  /events                         -> list events (filters via query)        [read token]
 *   GET  /events/latest[/{stream}]       -> most recent event for a stream         [read token]
 *   GET  /events/{uuid}                  -> one event by uuid                       [read token]
 *   GET  /stats                          -> aggregate counts                        [read token]
 *   GET  /provision                      -> create DB / run migrations              [provision token]
 *   GET  /overview?plant=                -> Overview page payload (30 s cache)      [read token]
 *   GET  /forklift/summary|export        -> forklift zone KPIs, incidents / CSV     [read token]
 *   POST /forklift/review                -> confirm / clear a forklift detection    [signed in]
 *   POST /simulate                       -> generate / remove simulated detections  [signed in + settings, or provision token]
 *   GET  /live/status[?net=0]            -> go2rtc bridge readiness per RTSP stream  [read token]
 *   POST /live/sync                      -> register missing / changed RTSP sources  [signed in, settings]
 *   POST /live/probe {stream}            -> grab one frame through the bridge        [read token]
 *   GET  /live/snapshot?stream=          -> that frame as image/jpeg (15 s cache)    [read token]
 *   POST /live/source {stream, rtsp|remove} -> save a manual RTSP source + register [signed in + settings, or provision token]
 *   GET|POST /cameras[/{did}]            -> SenseStudio device registry (+ bridge registration) [read token]
 *
 * Auth token may be passed as ?token=, X-Ingest-Token / X-Read-Token header,
 * or Authorization: Bearer <token>.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// Warnings go to the error log only — printed into a JSON / CSV body they break the client.
ini_set('display_errors', '0');

$config = require APP_ROOT . '/config/config.php';

// Public-IP access control (Settings → Network access; off by default).
require_once APP_ROOT . '/lib/IpAccess.php';
IpAccess::enforce($config, 'api');

require_once APP_ROOT . '/lib/Response.php';
require_once APP_ROOT . '/lib/Database.php';
require_once APP_ROOT . '/lib/EventStore.php';

Response::cors();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Resolve the route relative to /api ───────────────────────
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri = rawurldecode($uri);
$pos = strpos($uri, '/api');
$route = $pos !== false ? substr($uri, $pos + 4) : $uri;
$route = preg_replace('#^/index\.php#', '', $route) ?? $route;
$route = '/' . trim($route, '/');
$seg = $route === '/' ? [] : explode('/', trim($route, '/'));

// ── Helpers ──────────────────────────────────────────────────
$token = static function (): string {
    if (!empty($_GET['token'])) {
        return (string) $_GET['token'];
    }
    foreach (['HTTP_X_INGEST_TOKEN', 'HTTP_X_READ_TOKEN'] as $h) {
        if (!empty($_SERVER[$h])) {
            return (string) $_SERVER[$h];
        }
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return '';
};

// Server-side admin actions (simulator reset, manual live sources) may also be
// authorised with the provision token, for scripted maintenance without a session.
$provisionAdmin = static function () use ($token, $config): ?array {
    $p = (string) ($config['auth']['provision_token'] ?? '');
    return ($p !== '' && hash_equals($p, $token())) ? ['name' => 'provision', 'username' => 'provision', 'role' => 'admin', '_provision' => true] : null;
};

$requireToken = static function (string $expected) use ($token): void {
    $given = $token();
    if ($expected === '' || !hash_equals($expected, $given)) {
        Response::error('Unauthorized: invalid or missing token.', 401);
    }
};

// Detection source = Vision AI (Settings → Cameras & RTSP → Detection source): a push from
// the SenseStudio box behind ngrok is acknowledged (200, so it does not retry) but not
// stored. A Vision AI push is tagged ?src=vai and always goes through. The SenseStudio
// path itself is untouched — switching the source back to 'sense' restores it.
$sensePushMuted = static function () use ($config): bool {
    return ($config['detection']['source'] ?? 'sense') === 'vai'
        && strtolower(trim((string) ($_GET['src'] ?? ''))) !== 'vai';
};
$senseIgnored = static function (string $where): void {
    $f = APP_ROOT . '/storage/sense_ignored.json';
    $s = is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
    $s['count'] = (int) ($s['count'] ?? 0) + 1;
    $s['last_at'] = date('Y-m-d H:i:s');
    $s['last_route'] = $where;
    @file_put_contents($f, json_encode($s), LOCK_EX);
    Response::ok(['ignored' => true, 'stored' => false,
                  'reason' => 'Detection source is Vision AI — SenseStudio (ngrok) pushes are not stored.']);
};

try {
    if ($route === '/dashboard/image' && $method === 'GET') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/DashboardRelay.php';

        // Signed-in viewers, or token-only dashboard views (the read token).
        $canView = Auth::can('view')
            || (($config['auth']['read_token'] ?? '') !== '' && hash_equals((string) $config['auth']['read_token'], $token()));
        session_write_close();
        if (!$canView) {
            Response::error('Dashboard access required', 403);
        }
        $ref = $_GET['ref'] ?? null;
        $sig = $_GET['sig'] ?? null;
        $image = is_string($ref) && is_string($sig) ? (new DashboardRelay($config))->image($ref, $sig) : null;
        if ($image === null) {
            Response::error('Image unavailable', 404);
        }
        header('Content-Type: ' . $image['mime']);
        header('Cache-Control: private, max-age=300');
        header('X-Content-Type-Options: nosniff');
        echo $image['bytes'];
        exit;
    }

    // POST /alerts/forklift-ppe[?wait=1]  alert image → Claude (CLAUDE_API_KEY2) → ticket  [ingest token]
    // GET  /alerts/forklift-ppe[?limit=]  recent alerts + verdicts                        [read token]
    if ($route === '/alerts/forklift-ppe') {
        require_once APP_ROOT . '/lib/ForkliftAlert.php';
        $fa = new ForkliftAlert(Database::connect($config['storage']), $config);
        if ($method === 'GET') {
            $requireToken($config['auth']['read_token']);
            Response::ok(['alerts' => $fa->recent((int) ($_GET['limit'] ?? 20))]);
        }
        if ($method !== 'POST') {
            Response::error('Use POST (alert) or GET (recent alerts).', 405);
        }
        $requireToken($config['auth']['ingest_token']);
        // Detection source = Vision AI: the SenseStudio (ngrok) FORKLIFT push is not reviewed or stored.
        if ($sensePushMuted()) {
            $senseIgnored('/alerts/forklift-ppe');
        }
        $raw = (string) file_get_contents('php://input');
        $in  = json_decode($raw, true);
        if (!is_array($in)) {
            $in = $_POST;
        }
        if (!$in) {
            Response::error('Send the alert as JSON: {"image_url" or "image_base64", "camera", "time"?, "id"?}.', 400);
        }
        $a = $fa->parse($in);
        if ($a['image'] === null && $a['b64'] === null) {
            Response::error('The alert has no image (image_url / image_base64 / bkImageUrl).', 422);
        }
        // A SenseStudio push also lands in the detection list (unless /ingest already stored it).
        if ($a['sense']) {
            try {
                $store = new EventStore(Database::connect($config['storage']), $config);
                if (!$store->findByUuids([$a['id']])) {
                    $store->store($in, null, $_SERVER['REMOTE_ADDR'] ?? null, 'body');
                }
            } catch (Throwable $e) {
                error_log('[forklift alert] store: ' . $e->getMessage());
            }
        }
        $acc = $fa->accept($a);
        if ($acc['duplicate']) {
            Response::ok(['duplicate' => true, 'alert' => $acc['alert']]);
        }
        @set_time_limit(90);
        if (!empty($_GET['wait'])) {
            Response::ok(['alert' => $fa->process($a)]);
        }
        // Answer the pusher at once (202), then review in the same PHP worker.
        ignore_user_abort(true);
        http_response_code(202);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'accepted' => true, 'alert' => $acc['alert']], JSON_UNESCAPED_SLASHES);
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            @ob_end_flush();
            flush();
        }
        try {
            $fa->process($a);
        } catch (Throwable $e) {
            error_log('[forklift alert] ' . $e->getMessage());
        }
        exit;
    }

    // GET /vai/image?k=<VAI image key>&s=<signature> → the Vision AI event image (signed link
    // stored on VAI events; fetched from VAI on first view, cached a few days). No token: the
    // signature (HMAC with the server's ingest token) is the authorisation, as for <img> tags.
    if ($route === '/vai/image' && $method === 'GET') {
        require_once APP_ROOT . '/lib/VaiEvents.php';
        $k = (string) ($_GET['k'] ?? '');
        $s = (string) ($_GET['s'] ?? '');
        if ($k === '' || strlen($k) > 400 || !hash_equals(VaiEvents::sign($config, $k), $s)) {
            Response::error('Invalid image link.', 403);
        }
        session_write_close();
        @set_time_limit(40);
        $img = VaiEvents::image($config, APP_ROOT . '/storage', $k);
        if ($img === null) {
            Response::error('Image unavailable from Vision AI.', 404);
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($img));
        echo $img;
        exit;
    }

    // Incident-ticket evidence images (lib/TicketEvidence.php) — permanent copies of a ticket's photos.
    //   GET  /evidence/status                      footprint + VAI image cache size     [provision / read token]
    //   POST /evidence/backfill {budget?, reset?, resolved?}  copy open (+resolved) tickets' images [provision token]
    //   GET  /evidence?ticket=INC-…                one ticket's kept images             [signed in (view) / read token]
    //   GET  /evidence/{id}                        one kept image                       [signed in (view) / read token]
    if (($seg[0] ?? '') === 'evidence') {
        require_once APP_ROOT . '/lib/TicketEvidence.php';
        $evPdo = Database::connect($config['storage']);
        $sub   = (string) ($seg[1] ?? '');
        if ($sub === 'backfill' && $method === 'POST') {
            $requireToken($config['auth']['provision_token']);
            session_write_close();
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $budget = max(5.0, min(50.0, (float) ($in['budget'] ?? 45)));
            @set_time_limit((int) $budget + 45);
            Response::ok(TicketEvidence::backfill($evPdo, $config, $budget, !empty($in['reset']), !empty($in['resolved'])));
        }
        if ($sub === 'status' && $method === 'GET') {
            $given = $token();
            $ok = false;
            foreach ([(string) ($config['auth']['provision_token'] ?? ''), (string) ($config['auth']['read_token'] ?? '')] as $t) {
                $ok = $ok || ($t !== '' && hash_equals($t, $given));
            }
            if (!$ok) {
                Response::error('Unauthorized: invalid or missing token.', 401);
            }
            Response::ok(TicketEvidence::status($evPdo));
        }
        if ($method !== 'GET') {
            Response::error('Method not allowed.', 405);
        }
        require_once APP_ROOT . '/lib/Auth.php';
        $canView = Auth::can('view')
            || (($config['auth']['read_token'] ?? '') !== '' && hash_equals((string) $config['auth']['read_token'], $token()));
        session_write_close();
        if (!$canView) {
            Response::error('Dashboard access required', 403);
        }
        if ($sub === '') {
            Response::ok(['evidence' => TicketEvidence::listFor($evPdo, mb_substr(trim((string) ($_GET['ticket'] ?? '')), 0, 40))]);
        }
        $row = ctype_digit($sub) ? TicketEvidence::find($evPdo, (int) $sub) : null;
        if ($row === null || $row['file'] === null) {
            Response::error('Image unavailable', 404);
        }
        header('Content-Type: ' . ((string) $row['mime'] ?: 'image/jpeg'));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (int) filesize($row['file']));
        readfile($row['file']);
        exit;
    }

    // POST /tickets/purge-legacy {apply?, sources?[]} [provision token]
    // Tickets the old AI pipelines opened from the ngrok SenseStudio feed (recorded footage):
    // forklift-PPE alert review (ai_alert), PPE-forklift pipeline (ai_pipeline), AI review
    // queue (ai / score), custom detection (custom_detect). Default = dry run (counts only).
    if ($route === '/tickets/purge-legacy' && $method === 'POST') {
        $requireToken($config['auth']['provision_token']);
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $all = ['ai_alert', 'ai_pipeline', 'ai', 'score', 'custom_detect'];
        $src = array_values(array_intersect($all, (array) ($in['sources'] ?? $all))) ?: $all;
        $pdo = Database::connect($config['storage']);
        $ph  = implode(',', array_fill(0, count($src), '?'));
        $q   = $pdo->prepare("SELECT id, ticket_no, title, source, status, created_at FROM tickets WHERE source IN ($ph) ORDER BY id");
        $q->execute($src);
        $rows = $q->fetchAll();
        $by = [];
        foreach ($rows as $r) {
            $by[$r['source']] = ($by[$r['source']] ?? 0) + 1;
        }
        $out = ['tickets' => count($rows), 'bySource' => (object) $by,
                'sample' => array_map(static fn ($r) => $r['ticket_no'] . ' · ' . $r['created_at'] . ' · ' . mb_substr((string) $r['title'], 0, 80), array_slice($rows, -5))];
        if (!empty($in['apply']) && $rows) {
            $dir = (string) ($config['ai']['storage_dir'] ?? APP_ROOT . '/storage');
            $root = realpath($dir);
            $files = 0;
            foreach (array_chunk(array_map(static fn ($r) => (int) $r['id'], $rows), 200) as $ids) {
                $in2 = implode(',', $ids);
                foreach ($pdo->query("SELECT stored_path FROM ticket_attachments WHERE ticket_id IN ($in2)") as $a) {
                    $f = realpath($dir . '/' . ltrim((string) $a['stored_path'], '/'));
                    if ($f && $root && str_starts_with($f, $root . DIRECTORY_SEPARATOR) && is_file($f) && @unlink($f)) {
                        $files++;
                    }
                }
                $pdo->exec("DELETE FROM ticket_attachments WHERE ticket_id IN ($in2)");
                $pdo->exec("DELETE FROM ticket_messages WHERE ticket_id IN ($in2)");
                $pdo->exec("DELETE FROM tickets WHERE id IN ($in2)");
            }
            $out['deleted'] = count($rows);
            $out['files_removed'] = $files;
        }
        Response::ok($out);
    }

    // GET  /vai/pull            → Vision AI detection pull status (last run, cursors, errors)
    // POST /vai/pull {dry?}     → run one pull now (dry: count only, store nothing)
    // [signed in + settings, or provision token]
    if ($route === '/vai/pull') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/VaiEvents.php';
        if ($provisionAdmin() === null && !Auth::can('settings')) {
            Response::error('Settings permission required.', 403);
        }
        session_write_close();
        if ($method === 'POST') {
            @set_time_limit(120);
            $pin = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            if (!VaiEvents::enabled($config)) {
                Response::error('Vision AI pull is off: set Detection source = Vision AI and the TM One account (vai_tm_*).', 422);
            }
            $ve = new VaiEvents(Database::connect($config['storage']), $config, APP_ROOT . '/storage');
            if (!empty($pin['link_hours'])) {
                // Identify people on recent detections from face matches on the same camera.
                Response::ok(['link' => $ve->linkPeople((int) $pin['link_hours'] * 3600, isset($pin['window']) ? (int) $pin['window'] : null)]);
            }
            if (!empty($pin['reverify_forklift'])) {
                Response::ok(['reverify' => $ve->reverifyForklift((int) $pin['reverify_forklift'], !empty($pin['dry']))]);
            }
            if (!empty($pin['backfill_hours'])) {
                // Add VAI body attributes to events stored before they were kept (PPE checks).
                Response::ok(['backfill' => $ve->backfillAttributes((int) $pin['backfill_hours'])]);
            }
            // {since:'today'|'Y-m-d H:i:s', page_from?} = backfill every event from that time (cursor untouched).
            $since = null;
            if (!empty($pin['since'])) {
                $since = strtotime((string) $pin['since']) ?: null;
                if ($since === null || $since > time()) {
                    Response::error('since must be a past date/time (e.g. "today").', 422);
                }
            }
            $res = $ve->pull(!empty($pin['dry']), !empty($pin['refresh']), $since, (int) ($pin['page_from'] ?? 1));
            Response::ok(['pull' => $res]);
        }
        $st = VaiEvents::state(APP_ROOT . '/storage');
        unset($st['meta']['devices']);
        Response::ok(['enabled' => VaiEvents::enabled($config), 'state' => $st]);
    }

    // POST /vai/event-test {minutes?, size?} → one event-history pull from Vision AI (Studio v3
    // EVENTHANDLER), through the same VAI connection + token cache as the staff pull. Read-only.
    // [signed in + settings, or provision token]
    if ($route === '/vai/event-test' && $method === 'POST') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/SenseApi.php';
        if ($provisionAdmin() === null && !Auth::can('settings')) {
            Response::error('Settings permission required.', 403);
        }
        session_write_close();
        @set_time_limit(40);
        $vin  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $mins = max(5, min(1440, (int) ($vin['minutes'] ?? 60)));
        // Optional: try the same VAI account on another Vision AI host (allow-listed), with its
        // own token cache so the configured connection and the staff pull are untouched.
        $vcfg = $config['vai'] ?? [];
        $vtok = 'vai_token.json';
        if (($vin['host'] ?? '') === 'vai.tmone.com.my') {
            // Its own external account when configured (Settings vai_tm_* / .env VAI_TMONE_*).
            $tm = $config['vai_tmone'] ?? [];
            $tmBase = rtrim((string) (($tm['base'] ?? '') ?: 'https://vai.tmone.com.my'), '/');
            $vaiCa  = (string) ($vcfg['ca_file'] ?? '');
            $vcfg = !empty($tm['account']) && !empty($tm['password'])
                ? ['base' => $tmBase, 'account' => $tm['account'], 'password' => $tm['password']]
                : ['base' => $tmBase] + $vcfg;
            // The internet proxy (same host as the 'vai' connection) keeps its pinned CA file.
            unset($vcfg['ca_file']);
            if ($vaiCa !== '' && parse_url($tmBase, PHP_URL_HOST) === parse_url((string) ($config['vai']['base'] ?? ''), PHP_URL_HOST)) {
                $vcfg['ca_file'] = $vaiCa;
            }
            $vtok = 'vai_tmone_token.json';
        }
        $api  = new SenseApi($vcfg, APP_ROOT . '/storage', $vtok);
        if (!$api->ready()) {
            Response::error('Vision AI API account is not configured (Settings → Cameras & RTSP → Vision AI).', 422);
        }
        $t0  = microtime(true);
        // Department scope: the cameras' deptId from the VAI device list (or {dept} in the body).
        $devs = [];
        $dl = $api->listDevices(1, 100);
        $dlData = $dl['data'] ?? null;
        $dlList = is_array($dlData) ? (array_is_list($dlData) ? $dlData : ($dlData['list'] ?? $dlData['records'] ?? [])) : [];
        foreach ((array) $dlList as $d) {
            if (is_array($d)) {
                $devs[] = ['did' => (string) ($d['did'] ?? $d['deviceId'] ?? ''), 'name' => (string) ($d['deviceName'] ?? $d['name'] ?? ''),
                           'dept' => (string) ($d['deptId'] ?? $d['privilege'] ?? '')];
            }
        }
        $dept = (string) ($vin['dept'] ?? '');
        if ($dept === '') {
            foreach ($devs as $d) {
                if ($d['dept'] !== '') {
                    $dept = $d['dept'];
                    break;
                }
            }
        }
        $q = ['current' => 1, 'size' => max(1, min(50, (int) ($vin['size'] ?? 10))),
              'startDate' => date('Ymd_H:i:s', time() - $mins * 60), 'endDate' => date('Ymd_H:i:s')];
        if (!empty($vin['by_device'])) {
            $q['deviceId'] = array_values(array_filter(array_column($devs, 'did')));
        }
        $res = ($vin['store'] ?? '') === 'realtime'
            ? $api->realTimeEvents(['startDate' => $q['startDate'], 'endDate' => $q['endDate'], 'size' => $q['size'], 'queryType' => 0], $dept !== '' ? $dept : '0')
            : $api->eventHistory($q, $dept);
        $data = $res['data'] ?? null;
        $list = is_array($data) ? (array_is_list($data) ? $data : ($data['list'] ?? $data['records'] ?? $data['data'] ?? [])) : [];
        $host = static fn ($u) => is_string($u) && $u !== '' ? (parse_url($u, PHP_URL_HOST) ?: 'relative path') : null;
        Response::ok(['vai' => [
            'login'   => $api->loginBlocked() ? 'failed' : 'ok',
            // Why the last login failed (from the token cache — no extra request).
            'loginError' => $api->loginBlocked()
                ? (string) ((json_decode((string) @file_get_contents(APP_ROOT . '/storage/' . $vtok), true) ?: [])['failed_msg'] ?? '') : '',
            'ok'      => !empty($res['ok']), 'code' => $res['code'] ?? null, 'msg' => $res['msg'] ?? ($res['error'] ?? null),
            'ms'      => (int) round((microtime(true) - $t0) * 1000), 'minutes' => $mins,
            'dept'    => $dept, 'devices' => array_slice($devs, 0, 14), 'deviceListCode' => $dl['code'] ?? null,
            'total'   => is_array($data) ? ($data['total'] ?? null) : null,
            'count'   => is_array($list) ? count($list) : 0,
            'dataKeys'=> is_array($data) && !array_is_list($data) ? array_slice(array_keys($data), 0, 20) : null,
            'sample'  => array_map(static fn ($e) => is_array($e) ? [
                'uuid' => $e['uuid'] ?? null, 'policyName' => $e['policyName'] ?? null, 'eventType' => $e['eventType'] ?? null,
                'camera' => $e['triggerDeviceName'] ?? ($e['triggerDeviceSerial'] ?? null), 'triggerTime' => $e['triggerTime'] ?? null,
                'person' => $e['triggerPersonCnName'] ?? ($e['triggerPersonEnName'] ?? null),
                'imageHost' => $host($e['bkImageUrl'] ?? ($e['triggerImgUrl'] ?? null)),
                'imagePath' => is_string($e['bkImageUrl'] ?? null) ? substr((string) $e['bkImageUrl'], 0, 60) : null,
                'fields' => array_slice(array_keys($e), 0, 60),
            ] : $e, array_slice(is_array($list) ? $list : [], 0, 3)),
        ]]);
    }

    // POST /strangers/source-probe {src:'vai'|'sense'|'db', size?} [provision token] — read-only:
    // the source's stranger library (PERSON /stranger/pageList, one small page, cached token) or
    // (db) per-camera first face date + unknown-face counts. Used to check where unregistered faces live.
    if ($route === '/strangers/source-probe' && $method === 'POST') {
        $requireToken($config['auth']['provision_token']);
        require_once APP_ROOT . '/lib/SenseApi.php';
        require_once APP_ROOT . '/lib/VaiEvents.php';
        session_write_close();
        @set_time_limit(40);
        $pin  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $src  = (string) ($pin['src'] ?? 'vai');
        if ($src === 'db') {
            $pdo = Database::connect($config['storage']);
            $q = $pdo->query("SELECT stream, MIN(trigger_at) AS first, MAX(trigger_at) AS last, COUNT(*) AS n,
                                     SUM(person_name IS NULL OR person_name = '') AS no_name
                                FROM events WHERE feed_kind = 'face' GROUP BY stream ORDER BY first");
            $q2 = $pdo->query("SELECT msg_source, feed_kind, DATE(MIN(trigger_at)) AS first, COUNT(*) AS n FROM events
                                WHERE trigger_at >= '2026-11-20' GROUP BY msg_source, feed_kind");
            Response::ok(['face_by_stream' => $q->fetchAll(), 'by_source' => $q2->fetchAll()]);
        }
        $api = $src === 'sense' ? new SenseApi($config['sense_api'] ?? [], APP_ROOT . '/storage')
                                : VaiEvents::api($config, APP_ROOT . '/storage');
        if (!$api->ready()) {
            Response::error('API account not configured for ' . $src, 422);
        }
        $body = ['current' => max(1, (int) ($pin['page'] ?? 1)), 'size' => max(1, min(20, (int) ($pin['size'] ?? 10)))];
        foreach (['startTime', 'endTime', 'privilege'] as $k) {
            if (!empty($pin[$k])) {
                $body[$k] = (string) $pin[$k];
            }
        }
        $res = $api->strangerList($body, preg_match('/^\d{1,20}$/', (string) ($pin['dept'] ?? '')) ? (string) $pin['dept'] : '0');
        $list = is_array($res['data'] ?? null) ? $res['data'] : [];
        Response::ok(['src' => $src, 'host' => parse_url((string) (($src === 'sense' ? $config['sense_api']['base'] : $config['vai_tmone']['base']) ?? ''), PHP_URL_HOST),
            'login' => $api->loginBlocked() ? 'failed' : 'ok', 'ok' => !empty($res['ok']), 'code' => $res['code'] ?? null,
            'msg' => $res['msg'] ?? ($res['error'] ?? null), 'count' => count($list),
            'sample' => array_map(static fn ($s) => is_array($s) ? array_intersect_key($s, array_flip(
                ['uuid', 'deviceSource', 'createTs', 'personTag', 'personType', 'description', 'remark', 'imageURI'])) : $s, array_slice($list, 0, 20))]);
    }

    // POST /dashboard/relay-test → one uncached pull from the Foundry relay  [signed in + settings, or provision token]
    if ($route === '/dashboard/relay-test' && $method === 'POST') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/DashboardRelay.php';
        if ($provisionAdmin() === null && !Auth::can('settings')) {
            Response::error('Settings permission required.', 403);
        }
        session_write_close();
        @set_time_limit(30);
        Response::ok(['relay' => (new DashboardRelay($config))->test()]);
    }

    // ── Public routes ────────────────────────────────────────
    if ($method === 'GET' && ($route === '/' || $route === '/health')) {
        if ($route === '/health') {
            Response::ok(['service' => $config['app']['name'], 'time' => date('c')]);
        }
        Response::json([
            'ok'      => true,
            'service' => $config['app']['name'],
            'purpose' => 'Capture SenseTime / MyVisionAI HTTP-Push events (SenseFoundry §6.5) for reuse.',
            'endpoints' => [
                'POST /api/ingest/face/{stream}?token=INGEST_TOKEN' => 'Face-recognition feed push',
                'POST /api/ingest/body/{stream}?token=INGEST_TOKEN' => 'Body-attribution feed push',
                'POST /api/ingest/{stream}?token=INGEST_TOKEN' => 'Receive an event push (feed auto-detected)',
                'GET  /api/events?token=READ_TOKEN'            => 'List events (filters: stream, trigger_image_type, event_type, device_serial, policy_name, uuid, from, to, limit, offset)',
                'GET  /api/events/latest/{stream}?token=READ_TOKEN' => 'Latest event for a stream',
                'GET  /api/events/{uuid}?token=READ_TOKEN'     => 'One event by uuid',
                'GET  /api/stats?token=READ_TOKEN'             => 'Aggregate counts',
            ],
        ]);
    }

    // ── Provision (idempotent; connect() auto-migrates) ──────
    if ($route === '/provision') {
        $requireToken($config['auth']['provision_token']);
        $pdo    = Database::connect($config['storage']);
        $driver = Database::driver();
        $db     = $driver === 'mysql' ? $config['storage']['mysql']['name'] : basename($config['storage']['db_path']);
        Response::ok(['migrated' => true, 'driver' => $driver, 'db' => $db]);
    }

    // ── Ingest attempt log (debugging pushes) ────────────────
    // GET /ingest/log?token=READ_TOKEN → the last N attempts, including ones
    // rejected before storage (bad token, bad body). Answers "is SenseStudio
    // even reaching us?" without digging through web-server logs.
    if ($route === '/ingest/log' && $method === 'GET') {
        $requireToken($config['auth']['read_token']);
        $file  = dirname((string) ($config['storage']['raw_log'] ?? '')) . '/ingest_attempts.log';
        $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $n     = max(1, min(500, (int) ($_GET['limit'] ?? 50)));
        Response::ok([
            'file'     => basename($file),
            'attempts' => array_slice($lines, -$n),
            'total'    => count($lines),
        ]);
    }

    // ── Ingest (webhook receiver) ────────────────────────────
    if (($seg[0] ?? '') === 'ingest') {
        // Record every attempt (even rejected ones) before anything can fail.
        $logAttempt = static function (string $note) use ($config, $route, $method): void {
            $dir = dirname((string) ($config['storage']['raw_log'] ?? ''));
            if ($dir === '' || $dir === '.') {
                return;
            }
            $file = $dir . '/ingest_attempts.log';
            if (is_file($file) && filesize($file) > 262144) {   // keep the tail only
                $keep = array_slice(file($file) ?: [], -300);
                @file_put_contents($file, implode('', $keep));
            }
            @file_put_contents($file, sprintf(
                "%s %s %s %s ua=%s ct=%s %s\n",
                date('Y-m-d H:i:s'),
                $_SERVER['REMOTE_ADDR'] ?? '-',
                $method,
                $route . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . preg_replace('/token=[^&]+/', 'token=***', (string) $_SERVER['QUERY_STRING']) : ''),
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 60),
                substr((string) ($_SERVER['CONTENT_TYPE'] ?? '-'), 0, 40),
                $note
            ), FILE_APPEND);
        };
        $logAttempt('received');

        // SenseStudio HTTP Push is POST (§6.5.1); accept PUT too for safety.
        if ($method !== 'POST' && $method !== 'PUT') {
            Response::error('Ingest requires POST.', 405);
        }

        // Two separate push feeds, one URL each, so SenseStudio policies can be
        // wired independently and the dashboard knows which pipeline fired:
        //   /api/ingest/face/{stream}   face-recognition policies
        //   /api/ingest/body/{stream}   body-attribution policies
        //   /api/ingest/{stream}        legacy/untagged — kind is inferred
        // A trailing segment still works as the token when the push URL field
        // strips query strings: /api/ingest/face/{stream}/{token}.
        $feedKind = null;
        $path     = array_slice($seg, 1);
        if (isset($path[0]) && in_array(strtolower($path[0]), ['face', 'body'], true)) {
            $feedKind = strtolower(array_shift($path));
        } elseif (!empty($_GET['feed']) && in_array(strtolower((string) $_GET['feed']), ['face', 'body'], true)) {
            $feedKind = strtolower((string) $_GET['feed']);
        }
        $stream = $path[0] ?? ($_GET['stream'] ?? $_GET['source'] ?? null);
        if (empty($_GET['token']) && isset($path[1]) && $path[1] !== '') {
            $_GET['token'] = $path[1];
        }
        // A push URL saved with the literal placeholder — /api/ingest/face/{stream}
        // — means "no stream given": fall back to the payload's deviceSerial.
        if (is_string($stream) && preg_match('/^[\{\<%]|[\}\>]$/', trim($stream))) {
            $stream = null;
        }

        $requireToken($config['auth']['ingest_token']);

        $raw = file_get_contents('php://input') ?: '';
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            // Fall back to form-encoded bodies just in case.
            if (!empty($_POST)) {
                $payload = $_POST;
            } else {
                $logAttempt('REJECTED body-not-json len=' . strlen($raw) . ' head=' . substr(str_replace("\n", ' ', $raw), 0, 120));
                Response::error('Body must be valid JSON.', 400);
            }
        }

        if ($sensePushMuted()) {
            $logAttempt('IGNORED detection source = Vision AI (policy=' . (string) ($payload['policyName'] ?? '-') . ')');
            $senseIgnored('/ingest');
        }

        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $rec   = $store->store($payload, $stream !== null ? (string) $stream : null, $_SERVER['REMOTE_ADDR'] ?? null, $feedKind);
        $logAttempt('STORED id=' . $rec['id'] . ' stream=' . $rec['stream'] . ' feed=' . ($rec['feed_kind'] ?? '-')
            . ' policy=' . (string) ($payload['policyName'] ?? '-'));

        $ack = [
            'id'      => $rec['id'],
            'uuid'    => $rec['uuid'],
            'stream'  => $rec['stream'],
            'feed'    => $rec['feed_kind'] ?? '',
            'images'  => $rec['images'],
            'decoded' => $rec['decoded'],
        ];
        // Forklift PPE auto-check (lib/ForkliftAlert.php): a body detection SenseStudio
        // marks as missing a helmet / vest goes to Claude after SenseStudio has its 200.
        // Claude PPE check (lib/PpeAiCheck.php): a person detection from a camera whose PPE
        // rule has the AI check on, with no usable PPE attribute — same after-response pattern.
        require_once APP_ROOT . '/lib/ForkliftAlert.php';
        require_once APP_ROOT . '/lib/PpeAiCheck.php';
        require_once APP_ROOT . '/lib/CleaningAi.php';     // Claude cleaning-activity check (off by default)
        $fkImg  = (string) (($payload['bkImageUrl'] ?? '') ?: ($payload['triggerImgUrl'] ?? ''));
        $fkAuto = ($rec['feed_kind'] ?? '') !== 'face' && $fkImg !== '' && ForkliftAlert::wantsAuto($config, $rec);
        $ppeAi  = PpeAiCheck::wants($config, $rec);
        $clAi   = CleaningAi::wantsAuto($config, $rec);
        if ($fkAuto || $ppeAi || $clAi) {
            ignore_user_abort(true);
            @set_time_limit(90);
            header('Content-Type: application/json');
            echo json_encode(['ok' => true] + $ack, JSON_UNESCAPED_SLASHES);
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } else {
                @ob_end_flush();
                flush();
            }
            if ($fkAuto) {
                try {
                    $fa = new ForkliftAlert(Database::connect($config['storage']), $config);
                    $a  = $fa->parse(['id' => (string) $rec['uuid'], 'camera' => (string) $rec['stream'],
                                      'time' => (string) ($payload['triggerTime'] ?? ''), 'image_url' => $fkImg]);
                    $rate = ForkliftAlert::autoRate($config);
                    if (!$fa->recentlyChecked($a['camera'], $rate) && !$fa->accept($a)['duplicate']) {
                        $fa->process($a, $rate);
                    }
                } catch (Throwable $e) {
                    error_log('[forklift auto] ' . $e->getMessage());
                }
            }
            if ($ppeAi) {
                try {
                    $pc = new PpeAiCheck(Database::connect($config['storage']), $config);
                    if (!$pc->recentlyChecked((string) $rec['stream'], PpeAiCheck::rate($config))) {
                        $pc->process($rec, $ppeAi);
                    }
                } catch (Throwable $e) {
                    error_log('[ppe ai] ' . $e->getMessage());
                }
            }
            if ($clAi) {
                CleaningAi::afterIngest(Database::connect($config['storage']), $config, $rec, $payload);   // never throws
            }
            exit;
        }

        // SenseTime treats any 200 as success.
        Response::ok($ack);
    }

    // ── Purge operational data before a date (provision token only) ─
    // POST /data/purge {before?:'Y-m-d' (default today = keep today), groups?:[detections,tickets,attendance],
    //                   apply?:bool (default false = dry run counts)} → per-table old / kept / deleted.
    // Config (users, profiles, faces, floor plans, settings files) is never touched. Re-call while done=false.
    if ($route === '/data/purge' && $method === 'POST') {
        if ($provisionAdmin() === null) {
            Response::error('Unauthorized: provision token required.', 401);
        }
        require_once APP_ROOT . '/lib/DataPurge.php';
        $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        @set_time_limit(120);
        try {
            $res = (new DataPurge(Database::connect($config['storage']), APP_ROOT))->run(
                (string) ($in['before'] ?? date('Y-m-d')),
                (array) ($in['groups'] ?? ['detections', 'tickets']),
                !empty($in['apply'])
            );
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
        if (!empty($in['apply'])) {
            error_log('[data-purge] ' . json_encode(['cutoff' => $res['cutoff'], 'done' => $res['done'], 'files' => $res['files']]));
        }
        Response::ok($res);
    }

    // ── Purge every stored detection (Settings → Danger zone) ─
    // POST /events/purge {confirm:"PURGE"} → wipes events, attributes and the
    // incident log. Cameras, users, tokens and settings are untouched.
    // Declared before the /events reader so "purge" isn't read as a uuid.
    if ($route === '/events/purge' && $method === 'POST') {
        $requireToken($config['auth']['read_token']);
        $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        if (($in['confirm'] ?? '') !== 'PURGE') {
            Response::error('Send {"confirm":"PURGE"} to wipe all event data.', 400);
        }
        $pdo    = Database::connect($config['storage']);
        $before = (int) $pdo->query('SELECT COUNT(*) FROM events')->fetchColumn();
        // Children first — event_attributes/incident_log reference events.
        foreach (['event_attributes', 'incident_log', 'events'] as $t) {
            try {
                $pdo->exec("DELETE FROM {$t}");
            } catch (Throwable $e) {
                error_log('[purge] ' . $t . ': ' . $e->getMessage());
            }
        }
        require_once APP_ROOT . '/lib/TicketEvidence.php';
        TicketEvidence::sweepOrphans($pdo);   // incident tickets are gone → their evidence images too
        // Drop derived caches so the dashboard doesn't serve stale summaries.
        $raw = (string) ($config['storage']['raw_log'] ?? '');
        if ($raw !== '') {
            foreach (['', '.ai.json', '.reviews.json'] as $suffix) {
                @unlink($raw . $suffix);
            }
        }
        Response::ok(['purged' => $before]);
    }

    // POST /events/purge-legacy {streams?[], apply?} [provision token]
    // Detections that did NOT come from Vision AI (old ngrok SenseStudio pushes, which replayed
    // recorded footage) — with their incident tickets (INC-…) and derived rows. Without
    // `streams` it only reports the breakdown; `apply` deletes the listed streams' rows.
    if ($route === '/events/purge-legacy' && $method === 'POST') {
        $requireToken($config['auth']['provision_token']);
        @set_time_limit(120);
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $pdo = Database::connect($config['storage']);
        $where = "COALESCE(msg_source, '') <> 'vai'";
        $brk = [];
        foreach ($pdo->query("SELECT stream, COUNT(*) n, SUM(CASE WHEN ticket_no IS NOT NULL AND ticket_no <> '' THEN 1 ELSE 0 END) inc,
                                     MIN(received_at) a, MAX(received_at) b FROM events WHERE $where GROUP BY stream ORDER BY n DESC") as $r) {
            $brk[] = ['stream' => $r['stream'], 'events' => (int) $r['n'], 'incidents' => (int) $r['inc'], 'from' => $r['a'], 'to' => $r['b']];
        }
        $out = ['legacy' => $brk];
        $streams = array_values(array_filter(array_map(static fn ($x) => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $x)), (array) ($in['streams'] ?? []))));
        if ($streams && !empty($in['apply'])) {
            $ph = implode(',', array_fill(0, count($streams), '?'));
            $sel = $pdo->prepare("SELECT id, uuid FROM events WHERE $where AND stream IN ($ph) ORDER BY id LIMIT 2000");
            $del = 0;
            $t0 = microtime(true);
            do {
                $sel->execute($streams);
                $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
                if (!$rows) {
                    break;
                }
                $ids = implode(',', array_map(static fn ($r) => (int) $r['id'], $rows));
                foreach (['event_attributes', 'forklift_events', 'ppe_checks', 'behaviour_events', 'restricted_events'] as $t) {
                    try {
                        $pdo->exec("DELETE FROM {$t} WHERE event_id IN ($ids)");
                    } catch (Throwable $e) {
                    }
                }
                $uu = array_values(array_filter(array_map(static fn ($r) => (string) $r['uuid'], $rows)));
                foreach (array_chunk($uu, 500) as $c) {
                    $pdo->prepare('DELETE FROM incident_log WHERE uuid IN (' . implode(',', array_fill(0, count($c), '?')) . ')')->execute($c);
                }
                $pdo->exec("DELETE FROM events WHERE id IN ($ids)");
                $del += count($rows);
            } while (microtime(true) - $t0 < 90);
            $out['deleted'] = $del;
        }
        Response::ok($out);
    }

    // POST /events/attendance-close {apply?} → one-off: close still-open known-employee face matches
    // (attendance, not alerts — DashboardMapper::isAttendanceFace). Dry run by default.
    // [provision token; time-boxed, remove after 2026-12-24]
    if ($route === '/events/attendance-close' && $method === 'POST') {
        $requireToken($config['auth']['provision_token']);
        if (date('Y-m-d') > '2026-12-24') {
            Response::error('Expired one-off route.', 410);
        }
        $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        @set_time_limit(120);
        $store = new EventStore(Database::connect($config['storage']), $config);
        Response::ok($store->closeOpenAttendanceFaces(!empty($in['apply'])));
    }

    // POST /events/delete {id} → remove one stored detection (e.g. a test push).  [provision token]
    if ($route === '/events/delete' && $method === 'POST') {
        $requireToken($config['auth']['provision_token']);
        $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Send {"id": <event id>}.', 400);
        }
        $pdo = Database::connect($config['storage']);
        $q   = $pdo->prepare('SELECT uuid FROM events WHERE id = :id');
        $q->execute(['id' => $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            Response::error('Event not found.', 404);
        }
        $pdo->prepare('DELETE FROM event_attributes WHERE event_id = :id')->execute(['id' => $id]);
        if ((string) ($row['uuid'] ?? '') !== '') {
            $pdo->prepare('DELETE FROM incident_log WHERE uuid = :u')->execute(['u' => (string) $row['uuid']]);
        }
        $pdo->prepare('DELETE FROM events WHERE id = :id')->execute(['id' => $id]);
        Response::ok(['deleted' => $id]);
    }

    // ── Reads ────────────────────────────────────────────────
    if (($seg[0] ?? '') === 'events') {
        $requireToken($config['auth']['read_token']);
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);

        // /events/latest[/{stream}]
        if (($seg[1] ?? '') === 'latest') {
            $stream = $seg[2] ?? ($_GET['stream'] ?? null);
            $rec = $store->latest($stream !== null ? (string) $stream : null);
            Response::ok(['event' => $rec]);
        }

        // POST /events/{uuid}/status  {status: ack|resolved|open, assignee?}
        if (isset($seg[1], $seg[2]) && $seg[2] === 'status') {
            if ($method !== 'POST') {
                Response::error('Status update requires POST.', 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
            $ok = $store->setStatus((string) $seg[1], (string) ($in['status'] ?? ''), $in['assignee'] ?? null);
            if (!$ok) {
                Response::error('Event not found or invalid status.', 404);
            }
            Response::ok(['uuid' => $seg[1], 'status' => $in['status'] ?? null]);
        }

        // ── Incident-ticket operations on one event ──────────
        $uuid = (string) ($seg[1] ?? '');
        $act  = (string) ($seg[2] ?? '');
        $body = static fn (): array => json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
        $attDir = APP_ROOT . '/storage/attachments/' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $uuid);

        // POST /events/{uuid}/ticket — escalate a detection into a ticket
        if ($uuid !== '' && $act === 'ticket' && $method === 'POST') {
            $in = $body();
            $no = $store->ticket($uuid, $in['actor'] ?? null);
            $no === null ? Response::error('Event not found.', 404) : Response::ok(['uuid' => $uuid, 'ticket' => $no]);
        }
        // GET/POST /events/{uuid}/log — change history & communications
        if ($uuid !== '' && $act === 'log') {
            if ($method === 'POST') {
                $in   = $body();
                $kind = in_array($in['kind'] ?? '', ['comment', 'remark', 'system'], true) ? $in['kind'] : 'comment';
                $note = trim((string) ($in['note'] ?? ''));
                // The dashboard editor submits rich text — keep a safe HTML
                // subset, strip event handlers and javascript: URLs.
                $note = strip_tags($note, '<b><strong><i><em><u><s><ul><ol><li><br><p><a><blockquote>');
                $note = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $note) ?? $note;
                $note = preg_replace('/(href\s*=\s*["\']?)\s*javascript:[^"\'>\s]*/i', '$1#', $note) ?? $note;
                if (trim(strip_tags($note)) === '') {
                    Response::error('note is required.', 422);
                }
                $store->addLog($uuid, $kind, $in['actor'] ?? null, null, null, mb_substr($note, 0, 8000));
                if ($kind === 'remark') {
                    $store->setStatus($uuid, 'resolved', $in['actor'] ?? null);
                }
            }
            Response::ok(['uuid' => $uuid, 'log' => $store->getLog($uuid)]);
        }
        // POST /events/{uuid}/severity — incident level escalation / de-escalation
        if ($uuid !== '' && $act === 'severity' && $method === 'POST') {
            $in = $body();
            $ok = $store->setSeverity($uuid, (string) ($in['severity'] ?? ''), $in['actor'] ?? null, $in['note'] ?? null);
            $ok ? Response::ok(['uuid' => $uuid, 'severity' => $in['severity']]) : Response::error('Invalid severity or event.', 422);
        }
        // POST /events/{uuid}/notify — escalation matrix: email / Emergency Response Team
        if ($uuid !== '' && $act === 'notify' && $method === 'POST') {
            $in  = $body();
            $ch  = ($in['channel'] ?? '') === 'tmforce' ? 'tmforce' : 'email';
            $rec = $store->find($uuid);
            if (!$rec) {
                Response::error('Event not found.', 404);
            }
            require_once APP_ROOT . '/lib/DashboardMapper.php';
            require_once APP_ROOT . '/lib/Mailer.php';
            require_once APP_ROOT . '/lib/EmailTemplate.php';
            $inc    = DashboardMapper::incident($rec);
            $tag    = $ch === 'tmforce' ? 'ERT ESCALATION' : 'INCIDENT ESCALATION';
            $note   = trim((string) ($in['note'] ?? ''));
            $ticket = (string) ($inc['ticket'] ?: $inc['id']);
            $sevCol = EmailTemplate::sevColor($inc['sev']);
            $banCol = $ch === 'tmforce' ? EmailTemplate::COLORS['critical'] : EmailTemplate::COLORS['brand'];
            $lead   = $ch === 'tmforce'
                ? 'This incident has been escalated to the Emergency Response Team (ERT) for on-site response.'
                : 'This incident has been escalated by ' . ($in['actor'] ?? 'an operator') . ' and requires attention.';
            $content = EmailTemplate::heading($ticket, $banCol)
                . EmailTemplate::sub($inc['title'])
                . '<div style="margin:0 0 16px;">' . EmailTemplate::chip(strtoupper($inc['sev']), $sevCol) . ' '
                . EmailTemplate::chip(strtoupper($inc['status']), EmailTemplate::COLORS['low']) . '</div>'
                . EmailTemplate::p($lead)
                . ($note !== '' ? EmailTemplate::note($note, 'ESCALATION NOTE · ' . strtoupper((string) ($in['actor'] ?? 'OPERATOR'))) : '')
                . EmailTemplate::image($inc['image'] ?? null, 'Detection frame · ' . $inc['camera'] . ' (' . $inc['device'] . ')')
                . EmailTemplate::rows([
                    ['Ticket', $ticket, $banCol],
                    ['Camera', $inc['camera'] . ($inc['device'] ? ' · ' . $inc['device'] : '')],
                    ['Zone / Policy', $inc['zone']],
                    ['Severity', strtoupper($inc['sev']), $sevCol],
                    ['Status', strtoupper($inc['status'])],
                    ['Detected', $inc['received'] ?: '—'],
                ])
                . EmailTemplate::buttons([
                    ['Open incident ticket', EmailTemplate::host() . '/', true, $banCol],
                    ['Open dashboard', EmailTemplate::host() . '/', false],
                ]);
            $html = EmailTemplate::shell($tag . ' — ' . $inc['title'], $tag, $banCol, $content,
                $ch === 'tmforce' ? 'Routed via the Kian Joo VisionAI escalation matrix (critical/ERT channel).' : '');
            // Escalation-matrix routing (Settings → Notifications), base list fallback.
            $routing = $config['routing'] ?? [];
            $to = $ch === 'tmforce'
                ? array_merge($routing['tmforce'] ?? [], $routing['admin'] ?? [])
                : array_merge($routing['soc'] ?? [], $routing['supervisor'] ?? []);
            $to = Mailer::parseList($to ?: ($config['mail']['to'] ?? []), 100);
            $mailer = new Mailer($config['mail']);
            $mailOk = $mailer->canSend() && $mailer->enabled() && $to !== [];
            $sent   = $mailOk && $mailer->send('[Kian Joo VisionAI] ' . $tag . ' — ' . $ticket, $html, $to);
            // Workstream A: the same escalation also goes to Telegram — default
            // chats plus the escalation-level chats (ERT → L3, email → L1 + L2).
            require_once APP_ROOT . '/lib/Alerting.php';
            require_once APP_ROOT . '/lib/Telegram.php';
            $lvls  = $config['escalation']['levels'] ?? [];
            $chats = array_merge($config['telegram']['chat_ids'] ?? [], $ch === 'tmforce'
                ? ($lvls[2]['chats'] ?? []) : array_merge($lvls[0]['chats'] ?? [], $lvls[1]['chats'] ?? []));
            $chats = array_values(array_unique($chats));
            $tgSent = null;
            if (Telegram::ready($config['telegram'] ?? [], $chats)) {
                $tr = Telegram::send($config['telegram'], Alerting::eventText([
                    'banner' => ($ch === 'tmforce' ? '🚨 ' : '⏫ ') . $tag, 'title' => $inc['title'], 'lead' => $lead,
                    'sev' => $inc['sev'], 'mod' => $inc['mod'], 'camera' => $inc['camera'], 'zone' => $inc['zone'],
                    'ticket' => $ticket, 'time' => $inc['received'] ?? '', 'note' => $note, 'url' => EmailTemplate::host() . '/',
                ]), $inc['image'] ?? null, $chats);
                $tgSent = $tr['ok'];
                Alerting::logSend('telegram', $tr['ok'], 'manual', $uuid, $tr['errors'] ? implode('; ', $tr['errors']) : $tag);
            }
            if ($mailOk) {
                Alerting::logSend('email', $sent, 'manual', $uuid, $tag);
            }
            $store->addLog($uuid, $ch === 'tmforce' ? 'tmforce' : 'notify', $in['actor'] ?? null, null, null,
                ($ch === 'tmforce' ? 'Informed Emergency Response Team' : 'Escalation email sent')
                . ($sent ? '' : ' (email FAILED)')
                . ($tgSent === null ? '' : ($tgSent ? ' · Telegram ✓' : ' · Telegram FAILED'))
                . ($note !== '' ? ' — ' . mb_substr($note, 0, 500) : ''));
            $okAny = $sent || $tgSent === true;
            Response::json(['ok' => $okAny, 'channel' => $ch, 'email' => $sent, 'telegram' => $tgSent], $okAny ? 200 : 502);
        }
        // POST /events/{uuid}/attach — multipart file upload; GET …/attachments — list
        if ($uuid !== '' && $act === 'attach' && $method === 'POST') {
            if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
                Response::error('multipart field "file" required.', 422);
            }
            if ((int) $_FILES['file']['size'] > 10 * 1024 * 1024) {
                Response::error('Max attachment size 10 MB.', 413);
            }
            $name = preg_replace('/[^a-zA-Z0-9._\-]/', '_', basename((string) $_FILES['file']['name']));
            if ($name === '' || preg_match('/\.(php\d?|phtml|phar|cgi|pl|sh)$/i', $name)) {
                Response::error('File type not allowed.', 422);
            }
            if (!is_dir($attDir)) {
                @mkdir($attDir, 0775, true);
            }
            if (!move_uploaded_file($_FILES['file']['tmp_name'], $attDir . '/' . $name)) {
                Response::error('Upload failed.', 500);
            }
            $store->addLog($uuid, 'attachment', $_POST['actor'] ?? null, null, $name, 'Attachment added');
            Response::ok(['uuid' => $uuid, 'file' => $name]);
        }
        if ($uuid !== '' && $act === 'attachments') {
            // Uploader + upload time come from the incident log (kind=attachment).
            $meta = [];
            foreach ($store->getLog($uuid) as $l) {
                if (($l['kind'] ?? '') === 'attachment' && !empty($l['to_val'])) {
                    $meta[$l['to_val']] = ['by' => $l['actor'] ?: '—', 'at' => $l['created_at'] ?: ''];
                }
            }
            $files = [];
            if (is_dir($attDir)) {
                foreach (scandir($attDir) ?: [] as $f) {
                    if ($f !== '.' && $f !== '..' && is_file($attDir . '/' . $f)) {
                        $files[] = ['name' => $f, 'size' => filesize($attDir . '/' . $f),
                                    'by'   => $meta[$f]['by'] ?? '—',
                                    'at'   => $meta[$f]['at'] ?? date('Y-m-d H:i:s', filemtime($attDir . '/' . $f) ?: time()),
                                    'url'  => '/api/events/' . rawurlencode($uuid) . '/attachment?f=' . rawurlencode($f) . '&token=' . rawurlencode($config['auth']['read_token'])];
                    }
                }
            }
            Response::ok(['uuid' => $uuid, 'files' => $files]);
        }
        if ($uuid !== '' && $act === 'attachment') {
            $f = basename((string) ($_GET['f'] ?? ''));
            $path = $attDir . '/' . $f;
            if ($f === '' || !is_file($path)) {
                Response::error('Attachment not found.', 404);
            }
            $mime = function_exists('mime_content_type') ? (mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream';
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($path));
            header('Content-Disposition: inline; filename="' . $f . '"');
            readfile($path);
            exit;
        }

        // /events/{uuid}
        if (isset($seg[1]) && $seg[1] !== '') {
            $rec = $store->find($seg[1]);
            if ($rec === null) {
                Response::error('Event not found.', 404);
            }
            Response::ok(['event' => $rec]);
        }

        // /events (list)
        $events = $store->query([
            'stream'             => $_GET['stream'] ?? null,
            'device_serial'      => $_GET['device_serial'] ?? null,
            'trigger_image_type' => $_GET['trigger_image_type'] ?? null,
            'event_type'         => $_GET['event_type'] ?? null,
            'policy_name'        => $_GET['policy_name'] ?? null,
            'person_id'          => $_GET['person_id'] ?? null,
            'feed_kind'          => $_GET['feed_kind'] ?? null,
            'uuid'               => $_GET['uuid'] ?? null,
            'from'               => $_GET['from'] ?? null,
            'to'                 => $_GET['to'] ?? null,
            'limit'              => $_GET['limit'] ?? 50,
            'offset'             => $_GET['offset'] ?? 0,
        ]);
        Response::ok(['count' => count($events), 'events' => $events]);
    }

    // ── AI layer, ITSM tickets, AI reports (M7/M8/M9/M12) ────
    // Session-resolved RBAC on every route; see lib/AiRoutes.php for the
    // route table. Returns here when the route is not one of its own.
    require APP_ROOT . '/lib/AiRoutes.php';

    // ── Incident episodes + "Needs review" queue: /incidents/{uuid}/group, /review/* ──
    require APP_ROOT . '/lib/IncidentRoutes.php';

    // ── Leave workflow (M6), profile self-service, in-app notifications ──
    // Same session-RBAC conventions; route table in lib/HrRoutes.php.
    require APP_ROOT . '/lib/HrRoutes.php';

    // ── Login ↔ employee link (users.person_id): GET|POST /user-links [admin + users] ──
    require APP_ROOT . '/lib/UserLinkRoutes.php';

    // ── Employee face photos, front / left / right: /faces/* (table in lib/FaceRoutes.php) ──
    require APP_ROOT . '/lib/FaceRoutes.php';

    // ── Floor plans, camera pins, movement playback (M14) ────
    // /floorplans/* and /movement/{path,occupancy,people,thumb,camera};
    // route table + RBAC in lib/FloorplanRoutes.php (/movement/log falls through).
    require APP_ROOT . '/lib/FloorplanRoutes.php';

    // ── Stranger movement (Movement › Strangers): /strangers/* — route table in lib/StrangerRoutes.php ──
    require APP_ROOT . '/lib/StrangerRoutes.php';

    // ── Widget dashboard layout (M3): GET|POST /dashboard/layout ──
    require APP_ROOT . '/lib/DashboardRoutes.php';

    // ── Proof-viewer image enhance (user-initiated only): GET /image/enhance [supervisor+] ──
    require APP_ROOT . '/lib/ImageRoutes.php';

    // ── VisionAI camera monitors (fast-model gate → advanced-model review): /monitors/* ──
    // Admin session (or provision token); /monitors/cron is token-only. Table in lib/MonitorRoutes.php.
    require APP_ROOT . '/lib/MonitorRoutes.php';

    // ── Custom detection (operator cases checked by Claude vision): /custom-detect/* ──
    // Settings perm or provision token; /due + /frame also take the read token. Table in lib/CustomDetectRoutes.php.
    require APP_ROOT . '/lib/CustomDetectRoutes.php';

    // ── Cleaning time by physical button: /cleaning/button*, /cleaning/buttons ──
    // Device presses use the ingest token; table in lib/CleaningButtonRoutes.php.
    require APP_ROOT . '/lib/CleaningButtonRoutes.php';

    // ── Violation playback from the NVR (RTSP playback via the relay): /playback/{info,clip,test} ──
    require APP_ROOT . '/lib/PlaybackRoutes.php';

    // ── Overtime capture + approvals: /overtime/* (session RBAC; table in lib/OvertimeRoutes.php) ──
    require APP_ROOT . '/lib/OvertimeRoutes.php';

    // ── Assistant / agent read API (/api/ai/*) ───────────────
    // Read-only, pre-summarised (lib/AiContext.php). Authorised in
    // lib/AiRoutes.php: admin session (view) or the provision token — the
    // dashboard's read token no longer opens camera/detection data to AI.
    if (($seg[0] ?? '') === 'ai') {
        require_once APP_ROOT . '/lib/Text.php';
        require_once APP_ROOT . '/lib/Attributes.php';
        require_once APP_ROOT . '/lib/DashboardMapper.php';
        require_once APP_ROOT . '/lib/AiContext.php';

        $ctx = new AiContext(new EventStore(Database::connect($config['storage']), $config), $config);
        $act = $seg[1] ?? '';
        $out = match ($act) {
            '', 'help'   => $ctx->help(),
            'summary'    => $ctx->summary((int) ($_GET['hours'] ?? 24)),
            'detections' => $ctx->detections($_GET),
            'incidents'  => $ctx->incidents($_GET),
            'incident'   => $ctx->incident((string) ($_GET['id'] ?? '')),
            'people'     => $ctx->people($_GET),
            'cameras'    => $ctx->cameras(),
            default      => null,
        };
        if ($out === null) {
            Response::error('Unknown endpoint "/ai/' . $act . '". Call /api/ai/help for the list.', 404);
        }
        Response::ok(['endpoint' => '/ai/' . ($act ?: 'help')] + $out);
    }

    // ── Face search by image (POST /api/face/search) ─────────
    // Drop a photo into the assistant → 1:N search against the VisionAI
    // libraries (§6.4.1) → the matched personIds, each enriched with what this
    // dashboard knows about them so the chat can show an openable profile card.
    if ($route === '/face/search') {
        $requireToken($config['auth']['read_token']);
        if ($method !== 'POST') {
            Response::error('POST a multipart form with field "file".', 405);
        }
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            Response::error('multipart field "file" required.', 422);
        }
        if ((int) $_FILES['file']['size'] > 6 * 1024 * 1024) {
            Response::error('Max image size 6 MB.', 413);
        }
        $info = @getimagesize($_FILES['file']['tmp_name']);
        if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            Response::error('Only JPG, PNG or WEBP images can be searched.', 422);
        }

        require_once APP_ROOT . '/lib/Text.php';
        require_once APP_ROOT . '/lib/SenseApi.php';
        $api = new SenseApi($config['sense_api'], APP_ROOT . '/storage');

        // Search both libraries: strangers first (that is where detection
        // personIds live), then the enrolled person list. The engine's default
        // threshold rejects everything below a near-certain match, so pass one
        // explicitly — the UI colour-codes weak scores rather than hiding them.
        $minScore = (float) ($_GET['threshold'] ?? 0.35);
        $minScore = max(0.05, min(0.95, $minScore));
        $hits = [];
        $errs = [];
        foreach (['Passer', 'Target'] as $type) {
            $r = $api->searchFaceByImage($_FILES['file']['tmp_name'], $type, 5, $minScore);
            if (!$r['ok']) {
                $errs[] = $type . ': ' . ($r['error'] ?? $r['msg'] ?? 'search failed');
                continue;
            }
            foreach ((array) ($r['data'] ?? []) as $m) {
                $pid = (string) ($m['personID'] ?? $m['personId'] ?? '');
                if ($pid === '') {
                    continue;
                }
                $score = (float) ($m['score'] ?? 0);
                if (!isset($hits[$pid]) || $score > $hits[$pid]['score']) {
                    // `avatar` is undocumented but returned: the library's own
                    // face image for this person — the best thumbnail we can show.
                    $hits[$pid] = ['personId' => $pid, 'score' => $score,
                                   'avatar'  => (string) ($m['avatar'] ?? ''),
                                   'library' => (string) ($m['targetType'] ?? $type)];
                }
            }
        }
        if (!$hits && $errs) {
            Response::json(['ok' => false, 'error' => 'VisionAI face search failed — ' . implode('; ', $errs)], 502);
        }
        usort($hits, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $hits = array_slice(array_values($hits), 0, 5);

        // Enrich each match from our own record: captures, cameras, photo, profile.
        $store    = new EventStore(Database::connect($config['storage']), $config);
        $profiles = $store->personProfiles();
        $out      = [];
        foreach ($hits as $h) {
            $rows = $store->query(['person_id' => $h['personId'], 'limit' => 200]);
            $pr   = $profiles[$h['personId']] ?? null;
            $cams = [];
            foreach ($rows as $r) {
                $c = strtoupper((string) ($r['stream'] ?: ($r['device_serial'] ?? '')));
                if ($c !== '') {
                    $cams[$c] = true;
                }
            }
            $newest = $rows[0] ?? null;
            $oldest = $rows ? $rows[count($rows) - 1] : null;
            $pct    = $h['score'] <= 1 ? $h['score'] * 100 : $h['score'];
            $out[]  = [
                'personId'   => $h['personId'],
                'score'      => round($pct, 1),
                'library'    => $h['library'] === 'Target' ? 'person list' : 'stranger list',
                'name'       => $pr['name'] ?? null,
                'registered' => (bool) $pr,
                'about'      => $pr['about'] ?? ($pr['notes'] ?? null),
                'photo'      => $pr['photo']
                    ?? ($newest['images']['trigger'] ?? null)
                    ?? ($h['avatar'] !== '' ? $store->fullUrl($h['avatar']) : null),
                'confident'  => $pct >= 75,
                'captures'   => count($rows),
                'cameras'    => array_keys($cams),
                'firstSeen'  => $oldest ? EventStore::at($oldest) : null,
                'lastSeen'   => $newest ? EventStore::at($newest) : null,
                'eventUuid'  => $newest['uuid'] ?? null,
            ];
        }
        Response::ok(['matches' => $out, 'searched' => count($hits),
                      'note' => $out ? null : 'No face in the VisionAI libraries matched this image.',
                      'warnings' => $errs ?: null]);
    }

    // POST /api/assistant is served by lib/AiRoutes.php (Claude + RBAC tools).

    // ── Movement log: camera → camera moves per person ──────
    // GET /movement/log?date=YYYY-MM-DD&q=&unknown=1 → that one calendar day's moves
    // (newest first), KPIs, top routes. One day only — never mixes days; a move needs
    // both sightings on that day (no chaining across midnight). `to` is accepted as a
    // fallback for old clients.
    if ($route === '/movement/log') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Attendance.php';
        $store = new EventStore(Database::connect($config['storage']), $config);
        $att   = new Attendance($store, $config);
        $date  = Attendance::cleanDate((string) ($_GET['date'] ?? ($_GET['to'] ?? date('Y-m-d'))));
        if ($date > date('Y-m-d')) {
            $date = date('Y-m-d');
        }
        $f = ['q' => substr(trim((string) ($_GET['q'] ?? '')), 0, 80), 'unknown' => !empty($_GET['unknown'])];
        $visits = array_values(array_filter($att->movement($date, $date, null, $f),
            static fn (array $v): bool => substr((string) $v['arrive'], 0, 10) === $date));
        // chain per person id (names can repeat), in arrival order
        usort($visits, static fn ($a, $b) => [(string) $a['personId'], $a['arrive']] <=> [(string) $b['personId'], $b['arrive']]);

        $point = static fn (array $v): string => (string) ($v['location'] ?: strtoupper((string) $v['camera']));
        $moves = $routes = $people = $cams = [];
        $prev  = null;
        foreach ($visits as $v) {
            $cams[strtoupper((string) $v['camera'])] = true;
            if ($prev !== null && $prev['personId'] === $v['personId'] && $point($prev) !== $point($v)
                && substr((string) $prev['depart'], 0, 10) === $date) {
                $gap = max(0, (int) round(((strtotime($v['arrive']) ?: 0) - (strtotime($prev['depart']) ?: 0)) / 60));
                $moves[] = [
                    'personId' => $v['personId'], 'name' => $v['name'], 'staffId' => $v['staffId'],
                    'department' => $v['department'],
                    'from' => $point($prev), 'fromCamera' => strtoupper((string) $prev['camera']), 'leftAt' => $prev['depart'],
                    'to' => $point($v), 'toCamera' => strtoupper((string) $v['camera']), 'arrivedAt' => $v['arrive'],
                    'gapMin' => $gap,
                ];
                $people[$v['personId']] = true;
                $rk = $point($prev) . "\x1F" . $point($v);
                $routes[$rk] = ($routes[$rk] ?? 0) + 1;
            }
            $prev = $v;
        }
        usort($moves, static fn ($a, $b) => strcmp($b['arrivedAt'], $a['arrivedAt']));
        arsort($routes);
        $top = [];
        foreach (array_slice($routes, 0, 5, true) as $k => $n) {
            [$a, $b] = explode("\x1F", $k);
            $top[] = ['from' => $a, 'to' => $b, 'n' => $n];
        }
        Response::ok([
            'date' => $date, 'from' => $date, 'to' => $date,
            'kpi' => ['moves' => count($moves), 'people' => count($people), 'cameras' => count($cams),
                      'visits' => count($visits), 'avgGapMin' => $moves ? (int) round(array_sum(array_column($moves, 'gapMin')) / count($moves)) : null],
            'routes' => $top, 'moves' => array_slice($moves, 0, 500), 'truncated' => count($moves) > 500,
        ]);
    }

    // ── Attendance & movement (POC Use Case 1) ───────────────
    // GET /attendance?days=          → per-person entry / latest detection /
    //                                  latest-known location, split Known vs
    //                                  Unknown Personnel
    // GET /attendance/person?person_id=&days=[&date=YYYY-MM-DD] → chronological movement
    //                                  journey across the predefined camera points
    //                                  (date = one calendar day; visits never span midnight)
    // ── Official attendance (shift rules) + reports ──────────
    // GET /attendance/daily?date=&plant=&department=&q=&status=   → register + KPIs + recent recognitions
    // POST /attendance/assign {shift, person_ids[]} → put employees in a work group (shift).
    // shift '' = the default (first) work group.  [signed in + settings, or provision token]
    if ($route === '/attendance/assign' && $method === 'POST') {
        require_once APP_ROOT . '/lib/Auth.php';
        if ($provisionAdmin() === null) {
            if (Auth::user() === null) {
                Response::error('Your sign-in has expired — sign out and sign in again.', 401);
            }
            if (!Auth::can('settings')) {
                Response::error('Forbidden: assigning work groups needs the settings permission.', 403);
            }
        }
        $in    = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $shift = (string) ($in['shift'] ?? '');
        if ($shift !== '' && !in_array($shift, array_column($config['attendance']['shifts'], 'id'), true)) {
            Response::error('Unknown work group.', 422);
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn ($x) => substr(trim((string) $x), 0, 64), (array) ($in['person_ids'] ?? [])))));
        if (!$ids || count($ids) > 2000) {
            Response::error('Send person_ids (1–2000).', 422);
        }
        $pdo = Database::connect($config['storage']);
        $n = 0;
        foreach (array_chunk($ids, 200) as $c) {
            $st = $pdo->prepare('UPDATE person_profiles SET shift = ?, updated_at = ? WHERE person_id IN (' . implode(',', array_fill(0, count($c), '?')) . ')');
            $st->execute(array_merge([$shift, date('Y-m-d H:i:s')], $c));
            $n += $st->rowCount();
        }
        Response::ok(['updated' => $n, 'shift' => $shift]);
    }

    // GET /attendance/export?report=daily|range|movement&date=&from=&to=&person_id=&plant=&department=&q=  → CSV
    if ($route === '/attendance/daily' || $route === '/attendance/export') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Attendance.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $att   = (new Attendance($store, $config))->withOvertime(new Overtime($pdo, $config));   // OT capture
        $f = [];
        foreach (['plant', 'department', 'q', 'status'] as $k) {
            $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
        }

        if ($route === '/attendance/daily') {
            $day = $att->daily((string) ($_GET['date'] ?? ''), $f);
            Response::ok($day + [
                'plants'      => $config['attendance']['plants'],
                'departments' => $config['attendance']['departments'],
                'shifts'      => $config['attendance']['shifts'],
                'enrolled'    => count($store->personProfiles()),
            ]);
        }

        $report = (string) ($_GET['report'] ?? 'daily');
        $date   = Attendance::cleanDate((string) ($_GET['date'] ?? ''));
        $from   = Attendance::cleanDate((string) ($_GET['from'] ?? $date));
        $to     = Attendance::cleanDate((string) ($_GET['to'] ?? $from));
        $hm     = static fn (?string $t) => $t ? substr($t, 11, 5) : '';
        $statusTxt = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'pending' => 'Not yet in', 'off' => 'Off day'];
        $flagTxt   = ['missing_out' => 'Missing clock-out', 'early_out' => 'Early clock-out', 'off_day' => 'Worked on off day'];

        if ($report === 'movement') {
            $head = ['Date', 'Employee', 'Staff ID', 'Department', 'Plant', 'Location', 'Camera', 'Source',
                     'Arrive', 'Depart', 'Dwell (min)', 'Detections', 'Confidence', 'Counts for'];
            $rows = array_map(static fn ($v) => [
                substr($v['arrive'], 0, 10), $v['name'], $v['staffId'], $v['department'], $v['plant'],
                $v['location'], $v['camera'], $v['source'] === 'kiosk' ? 'Kiosk' : 'CCTV',
                $hm($v['arrive']), $hm($v['depart']), $v['dwellMin'], $v['captures'], $v['similarity'],
                $v['role'] === 'movement' ? 'Movement' : 'Attendance + movement',
            ], $att->movement($from, $to, trim((string) ($_GET['person_id'] ?? '')) ?: null, $f));
            $name = "movement-{$from}" . ($to !== $from ? "-to-{$to}" : '');
        } else {
            $list = $report === 'range' ? $att->range($from, $to, $f)
                : array_map(static fn ($r) => ['date' => $date] + $r, $att->daily($date, $f)['rows']);
            $head = ['Date', 'Staff ID', 'Employee', 'Department', 'Plant', 'Shift', 'Clock-in', 'Clock-in location',
                     'Clock-out', 'Clock-out location', 'Hours', 'Status', 'Late (min)', 'Exceptions', 'Plants visited'];
            $rows = array_map(static fn ($r) => [
                $r['date'], $r['staffId'], $r['name'], $r['department'], $r['plant'],
                $r['shift'] . ' ' . $r['shiftStart'] . '–' . $r['shiftEnd'],
                $hm($r['clockIn']), (string) $r['clockInLoc'], $hm($r['clockOut']), (string) $r['clockOutLoc'],
                $r['hours'] ?? '', $statusTxt[$r['status']] ?? $r['status'], $r['lateMin'] ?: '',
                implode('; ', array_map(static fn ($x) => $flagTxt[$x] ?? $x, $r['flags'])),
                implode(' → ', $r['plants']),
            ], $list);
            $name = $report === 'range' ? "attendance-{$from}-to-{$to}" : "attendance-{$date}";
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // BOM so Excel opens UTF-8 names correctly
        fputcsv($out, $head, ',', '"', '\\');
        foreach ($rows as $r) {
            // Neutralise spreadsheet formulas in operator-entered text.
            fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    // ── PPE compliance by area ───────────────────────────────
    // GET /ppe/ai-checks[?limit=]  recent Claude PPE checks (lib/PpeAiCheck.php)  [read token]
    if ($route === '/ppe/ai-checks' && $method === 'GET') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/PpeAiCheck.php';
        $pc = new PpeAiCheck(Database::connect($config['storage']), $config);
        Response::ok(['checks' => $pc->recent((int) ($_GET['limit'] ?? 20)), 'rate_sec' => PpeAiCheck::rate($config)]);
    }

    // GET /ppe/summary?from=&to=&plant=&location=&camera=&item=  → KPIs, trend, breakdowns, violations
    // GET /ppe/export?report=violations|compliance&…             → CSV
    if ($route === '/ppe/summary' || $route === '/ppe/export') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Ppe.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $ppe   = new Ppe($pdo, $config, $store);
        $ppe->catchUp();
        $f = [];
        foreach (['from', 'to', 'plant', 'location', 'camera', 'item'] as $k) {
            $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
        }
        $f['camera'] = strtolower(preg_replace('/[^a-z0-9]+/i', '', $f['camera']));
        if ($f['from'] === '') {
            $f['from'] = date('Y-m-d', time() - 6 * 86400);
        }

        if ($route === '/ppe/summary') {
            $cams = $pdo->query("SELECT DISTINCT stream FROM ppe_checks WHERE stream <> '' ORDER BY stream")->fetchAll(PDO::FETCH_COLUMN);
            // Rule cards: area rules plus each enabled per-camera rule under its camera point.
            $rules = (array) ($config['ppe']['rules'] ?? []);
            foreach ((array) ($config['ppe']['cams'] ?? []) as $k => $c) {
                if (!empty($c['on']) && !empty($c['items'])) {
                    $pt = Ppe::pointOf($config, (string) $k) ?: strtoupper((string) $k);
                    $rules[$pt] = array_values(array_unique(array_merge($rules[$pt] ?? [], $c['items'])));
                }
            }
            Response::ok($ppe->summary($f) + [
                'rules'     => (object) $rules,
                'camRules'  => (object) ($config['ppe']['cams'] ?? []),
                'items'     => Ppe::ITEMS,
                'feasibility' => Ppe::FEASIBILITY,
                'hairHats'  => $config['ppe']['hair_hats'] ?? ['Bonnet'],
                'plants'    => $config['attendance']['plants'],
                'locations' => array_values(array_unique(array_merge(
                    $config['poc']['locations'] ?? [], array_values($config['poc']['cam_locations'] ?? [])))),
                'cameras'   => array_map('strtoupper', $cams),
            ]);
        }

        $report = (string) ($_GET['report'] ?? 'violations') === 'compliance' ? 'compliance' : 'violations';
        $rows   = $report === 'compliance' ? $ppe->exportCompliance($f) : $ppe->exportViolations($f);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ppe-' . $report . '-' . Attendance::cleanDate($f['from'])
            . '-to-' . Attendance::cleanDate($f['to'] ?: $f['from']) . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    // ── Cleaning activity monitoring ─────────────────────────
    // GET  /cleaning/summary?from=&to=&plant=&location=&item=  → sessions, KPIs, violations during cleaning
    // GET  /cleaning/export?report=sessions|violations&…       → CSV
    // POST /cleaning/confirm {schedule_id, date, status: done|not_done, note}  (signed in)
    if ($route === '/cleaning/summary' || $route === '/cleaning/export' || $route === '/cleaning/confirm') {
        require_once APP_ROOT . '/lib/Ppe.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $cl    = new Cleaning($pdo, $config, $store);

        if ($route === '/cleaning/confirm') {
            require_once APP_ROOT . '/lib/Auth.php';
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to confirm cleaning sessions.', 401);
            }
            if ($method !== 'POST') {
                Response::error('POST {schedule_id, date, status, note}.', 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $ok = $cl->confirm((string) ($in['schedule_id'] ?? ''), (string) ($in['date'] ?? ''), (string) ($in['status'] ?? ''),
                trim((string) ($in['note'] ?? '')), (string) ($me['name'] ?? $me['username'] ?? 'operator'));
            $ok ? Response::ok(['confirmed' => true]) : Response::error('Unknown session or status.', 422);
        }

        $requireToken($config['auth']['read_token']);
        $ppe = new Ppe($pdo, $config, $store);
        $ppe->catchUp();
        $f = [];
        foreach (['from', 'to', 'plant', 'location', 'item'] as $k) {
            $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
        }
        if ($f['from'] === '') {
            $f['from'] = date('Y-m-d', time() - 6 * 86400);
        }
        if ($f['to'] === '') {
            $f['to'] = date('Y-m-d', time() + 86400);   // include tomorrow's upcoming sessions
        }

        if ($route === '/cleaning/summary') {
            Response::ok($cl->summary($f, $ppe) + [
                'schedules' => $config['cleaning']['schedules'], 'items' => Ppe::ITEMS,
                'plants'    => $config['attendance']['plants'],
                'locations' => array_values(array_unique(array_merge(
                    $config['poc']['locations'] ?? [], array_values($config['poc']['cam_locations'] ?? [])))),
                'mappedLocations' => array_values(array_unique(array_values($config['poc']['cam_locations'] ?? []))),
            ]);
        }

        $report = (string) ($_GET['report'] ?? 'sessions') === 'violations' ? 'violations' : 'sessions';
        $rows   = $report === 'violations' ? $ppe->exportViolations($f + ['cleaning' => 1]) : $cl->exportSessions($f);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="cleaning-' . $report . '-' . Attendance::cleanDate($f['from'])
            . '-to-' . Attendance::cleanDate($f['to']) . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    // ── Restricted area monitoring ───────────────────────────
    // GET  /restricted/summary?from=&to=&plant=&camera=&zone=&verdict=&status=  → KPIs, trend, zones, incidents
    // GET  /restricted/export?report=incidents|summary&…                       → CSV
    // POST /restricted/review {id, verdict: violation|authorized, note}        → reviewer decision (signed in)
    if ($route === '/restricted/summary' || $route === '/restricted/export' || $route === '/restricted/review') {
        require_once APP_ROOT . '/lib/Restricted.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $ra    = new Restricted($pdo, $config, $store);

        if ($route === '/restricted/review') {
            require_once APP_ROOT . '/lib/Auth.php';
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to review restricted-area entries.', 401);
            }
            if ($method !== 'POST') {
                Response::error('POST {id, verdict, note}.', 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $ok = $ra->review((int) ($in['id'] ?? 0), (string) ($in['verdict'] ?? ''),
                trim((string) ($in['note'] ?? '')), (string) ($me['name'] ?? $me['username'] ?? 'operator'));
            $ok ? Response::ok(['reviewed' => (int) ($in['id'] ?? 0)]) : Response::error('Unknown entry or verdict.', 422);
        }

        $requireToken($config['auth']['read_token']);
        $ra->catchUp();
        $f = [];
        foreach (['from', 'to', 'plant', 'camera', 'zone', 'verdict', 'status'] as $k) {
            $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
        }
        $f['camera'] = strtolower(preg_replace('/[^a-z0-9]+/i', '', $f['camera']));
        if ($f['from'] === '') {
            $f['from'] = date('Y-m-d', time() - 6 * 86400);
        }
        if ($f['status'] !== '' && !in_array($f['status'], ['open', 'ack', 'resolved'], true)) {
            $f['status'] = '';
        }

        if ($route === '/restricted/summary') {
            $zones = [];
            foreach ($config['restricted']['zones'] as $key => $z) {
                $zones[] = ['key' => strtoupper($key), 'name' => $z['name'], 'enabled' => $z['enabled'], 'hours' => $z['hours']];
            }
            Response::ok($ra->summary($f) + [
                'zones' => $zones, 'verdicts' => Restricted::VERDICTS, 'plants' => $config['attendance']['plants'],
            ]);
        }

        $report = (string) ($_GET['report'] ?? 'incidents') === 'summary' ? 'summary' : 'incidents';
        $rows   = $report === 'summary' ? $ra->exportSummary($f) : $ra->exportIncidents($f);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="restricted-' . $report . '-' . Attendance::cleanDate($f['from'])
            . '-to-' . Attendance::cleanDate($f['to'] ?: $f['from']) . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    // ── Forklift monitoring ──────────────────────────────────
    // GET  /forklift/summary?from=&to=&plant=&camera=&zone=&verdict=&status=  → KPIs, trend, zones, incidents
    // GET  /forklift/export?report=incidents|summary&…                       → CSV
    // POST /forklift/review {id, verdict: violation|cleared, note}           → reviewer decision (signed in)
    if ($route === '/forklift/summary' || $route === '/forklift/export' || $route === '/forklift/review') {
        require_once APP_ROOT . '/lib/Forklift.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $fk    = new Forklift($pdo, $config, $store);

        if ($route === '/forklift/review') {
            require_once APP_ROOT . '/lib/Auth.php';
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to review forklift detections.', 401);
            }
            if ($method !== 'POST') {
                Response::error('POST {id, verdict, note}.', 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $ok = $fk->review((int) ($in['id'] ?? 0), (string) ($in['verdict'] ?? ''),
                trim((string) ($in['note'] ?? '')), (string) ($me['name'] ?? $me['username'] ?? 'operator'));
            $ok ? Response::ok(['reviewed' => (int) ($in['id'] ?? 0)]) : Response::error('Unknown detection or verdict.', 422);
        }

        $requireToken($config['auth']['read_token']);
        $fk->catchUp();
        $f = [];
        foreach (['from', 'to', 'plant', 'camera', 'zone', 'verdict', 'status'] as $k) {
            $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
        }
        $f['camera'] = strtolower(preg_replace('/[^a-z0-9]+/i', '', $f['camera']));
        if ($f['from'] === '') {
            $f['from'] = date('Y-m-d', time() - 6 * 86400);
        }
        if ($f['to'] === '') {
            $f['to'] = date('Y-m-d');   // default window: last 7 days up to today
        }
        if ($f['status'] !== '' && !in_array($f['status'], ['open', 'ack', 'resolved'], true)) {
            $f['status'] = '';
        }
        if ($f['verdict'] !== '' && !isset(Forklift::VERDICTS[$f['verdict']])) {
            $f['verdict'] = '';
        }
        $f['kind'] = isset(Forklift::KINDS[(string) ($_GET['kind'] ?? '')]) ? (string) $_GET['kind'] : '';

        if ($route === '/forklift/summary') {
            $zones = [];
            foreach ($config['forklift']['zones'] as $key => $z) {
                $zones[] = ['key' => strtoupper($key), 'name' => $z['name'], 'enabled' => $z['enabled'],
                            'rule' => $z['rule'], 'hours' => $z['hours'], 'note' => $z['note'],
                            'opPpe' => Forklift::operatorPpe($z)];
            }
            Response::ok($fk->summary($f) + [
                'zones' => $zones, 'verdicts' => Forklift::VERDICTS, 'plants' => $config['attendance']['plants'],
                'modelNote' => Forklift::MODEL_NOTE, 'kinds' => Forklift::KINDS, 'safetyNote' => Forklift::SAFETY_NOTE,
                'operatorWindow' => $fk->operatorWindow(),
            ]);
        }

        $report = (string) ($_GET['report'] ?? 'incidents') === 'summary' ? 'summary' : 'incidents';
        $rows   = $report === 'summary' ? $fk->exportSummary($f) : $fk->exportIncidents($f);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="forklift-' . $report . '-' . Attendance::cleanDate($f['from'])
            . '-to-' . Attendance::cleanDate($f['to'] ?: $f['from']) . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    // ── Overview dashboard ───────────────────────────────────
    // GET /overview?plant=  → combined KPIs for the Overview page (30 s cache)
    if ($route === '/overview') {
        require_once APP_ROOT . '/lib/Overview.php';
        $requireToken($config['auth']['read_token']);
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $plant = substr(trim((string) ($_GET['plant'] ?? '')), 0, 80);
        Response::ok((new Overview($pdo, $config, $store))->build($plant));
    }

    // ── Detection simulator (Settings → Detection simulator) ─
    // POST /simulate {action: run|reset, days?}  (signed in, settings permission)
    // run   → a week of realistic SenseStudio pushes through the real ingest path
    //         (demo-* cameras, demo employees, zones, cleaning window)
    // reset → removes every simulated event, employee and config entry
    if ($route === '/simulate') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/Simulator.php';
        $me = Auth::user() ?? $provisionAdmin();
        if ($me === null) {
            Response::error('Sign in to run the detection simulator.', 401);
        }
        if (empty($me['_provision']) && !Auth::can('settings')) {
            Response::error('Forbidden: the simulator needs the settings permission.', 403);
        }
        if ($method !== 'POST') {
            Response::error('POST {action: run|reset, days}.', 405);
        }
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        @set_time_limit(240);
        $sim = new Simulator(Database::connect($config['storage']), $config, APP_ROOT . '/storage/app_settings.json');
        if ((string) ($in['action'] ?? 'run') === 'reset') {
            Response::ok($sim->reset() + ['action' => 'reset']);
        }
        Response::ok($sim->run(max(1, min(14, (int) ($in['days'] ?? 7))), (string) ($me['name'] ?? $me['username'] ?? 'operator')) + ['action' => 'run']);
    }

    // ── Pull staff from a SenseStudio person group ──────────
    // GET  /employees/pull-group[?group_id=&source=]   preview the group's members  (settings permission or provision token)
    // POST /employees/pull-group {group_id?, source?}  create / update employee profiles
    // source=sense (default): the main SenseStudio ($config['sense_api']); a member
    // becomes the profile keyed by its SenseStudio uid — the person_id face
    // detections carry — so attendance and history link up.
    // source=vai: TM Vision AI ($config['vai']); members link by vai_uid / staff id,
    // new ones are keyed "vai-<uid>", face photos are downloaded to /uploads/profiles.
    // Re-pulling updates; an operator-uploaded photo is never replaced. See lib/StaffPull.php.
    if ($route === '/employees/pull-group') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/StaffPull.php';
        if ($provisionAdmin() === null && !Auth::can('settings')) {
            Response::error('Forbidden: pulling staff needs the settings permission.', 403);
        }
        $in     = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: []) : $_GET;
        $source = strtolower((string) ($in['source'] ?? '')) === 'vai' ? 'vai' : 'sense';
        $defGid = $source === 'vai' ? ($config['attendance']['vai_pull_group_id'] ?? '30006') : ($config['attendance']['ss_pull_group_id'] ?? '');
        $gid    = preg_replace('/\D/', '', (string) (($in['group_id'] ?? '') ?: $defGid));
        if ($gid === '') {
            Response::error('group_id is required.', 422);
        }
        $api = $source === 'vai'
            ? new SenseApi($config['vai'] ?? [], APP_ROOT . '/storage', 'vai_token.json')
            : new SenseApi($config['sense_api'] ?? [], APP_ROOT . '/storage');
        if (!$api->ready()) {
            Response::error(($source === 'vai' ? 'Vision AI' : 'SenseStudio') . ' API account is not configured (Settings → Cameras & RTSP).', 422);
        }
        @set_time_limit(300);
        $store = new EventStore(Database::connect($config['storage']), $config);
        $pull  = new StaffPull($api, $source, APP_ROOT);
        $res   = $pull->run($gid, $store, $method === 'POST');
        if ($source === 'vai' && $method === 'POST') {
            // Same bookkeeping as the automatic run (feed.php → StaffPull::maybeAuto):
            // enrol up to 10 staff on the main SenseStudio now, the rest follow
            // every 5 minutes from the feed poll.
            $st = StaffPull::status(APP_ROOT . '/storage');
            $st['last_pull_at'] = time();
            $st['pull'] = StaffPull::pullSummary($res) + ['at' => date('Y-m-d H:i:s'), 'mode' => 'manual'];
            if ($res['ok']) {
                $st['last_push_at'] = time();
                $st['push'] = StaffPull::pushToSense($store, $config, new SenseApi($config['sense_api'] ?? [], APP_ROOT . '/storage'),
                    APP_ROOT, 10, microtime(true) + 60, (array) ($res['photo_changed'] ?? [])) + ['at' => date('Y-m-d H:i:s'), 'mode' => 'manual'];
                $res['push'] = $st['push'];
            }
            StaffPull::saveStatus(APP_ROOT . '/storage', $st);
        }
        if (!$res['ok']) {
            Response::error(($source === 'vai' ? 'Vision AI: ' : 'SenseStudio: ') . ($res['error'] ?? 'member list failed'), 502);
        }
        unset($res['ok'], $res['photo_changed']);
        if ($source === 'vai') {
            $res['auto'] = StaffPull::status(APP_ROOT . '/storage');
        }
        Response::ok($res);
    }

    // ── Employee sync to the SenseStudio person library ─────
    // POST /employees/sync {person_id} | {all:true}  (settings permission)
    if ($route === '/employees/sync') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/Attendance.php';
        require_once APP_ROOT . '/lib/Kiosk.php';
        $viaProvision = $provisionAdmin() !== null;
        if (!$viaProvision && Auth::user() === null) {
            Response::error('Sign in to sync employees.', 401);
        }
        if (!$viaProvision && !Auth::can('settings')) {
            Response::error('Forbidden: syncing employees needs the settings permission.', 403);
        }
        if ($method !== 'POST') {
            Response::error('POST {person_id} or {all:true}.', 405);
        }
        $in    = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $att   = new Attendance($store, $config);
        $api   = new SenseApi($config['sense_api'] ?? [], APP_ROOT . '/storage');
        $kiosk = new Kiosk($pdo, APP_ROOT, (string) ($config['app']['url'] ?? ''));
        $profiles = $store->personProfiles();

        if (!empty($in['all'])) {
            $res = ['synced' => 0, 'failed' => 0, 'errors' => []];
            foreach ($profiles as $p) {
                if (!$p['active'] && $p['ssUid'] === '') {
                    continue;
                }
                $r = $att->sync($p, $api, APP_ROOT, $kiosk);
                $r['ok'] ? $res['synced']++ : $res['failed']++;
                if (!$r['ok']) {
                    $res['errors'][] = $p['name'] . ': ' . $r['error'];
                }
            }
            Response::ok($res + ['profiles' => $store->personProfiles()]);
        }
        $pid = trim((string) ($in['person_id'] ?? ''));
        if (!isset($profiles[$pid])) {
            Response::error('Unknown employee.', 404);
        }
        $r = $att->sync($profiles[$pid], $api, APP_ROOT, $kiosk);
        Response::ok($r + ['profiles' => $store->personProfiles()]);
    }

    if ($route === '/attendance' || $route === '/attendance/person') {
        $requireToken($config['auth']['read_token']);
        $pdo    = Database::connect($config['storage']);
        $store  = new EventStore($pdo, $config);
        $locMap = $config['poc']['cam_locations'] ?? [];
        $days   = max(1, min(90, (int) ($_GET['days'] ?? 1)));

        if ($route === '/attendance/person') {
            $pid = trim((string) ($_GET['person_id'] ?? ''));
            if ($pid === '') {
                Response::error('person_id is required.', 400);
            }
            // date=YYYY-MM-DD → that calendar day only; otherwise the rolling last days × 24 h.
            $jDate = trim((string) ($_GET['date'] ?? ''));
            Response::ok([
                'person_id' => $pid,
                'days'      => $days,
                'journey'   => $store->movementJourney($pid, $locMap, $days, 1000, $jDate !== '' ? $jDate : null),
                'profile'   => $store->personProfiles()[$pid] ?? null,
                'locations' => $config['poc']['locations'] ?? [],
            ]);
        }

        $rows     = $store->attendanceReport($locMap, $days, (int) ($config['poc']['inactivity_min'] ?? 45));
        $profiles = $store->personProfiles();
        $known    = [];
        $unknown  = [];
        foreach ($rows as $r) {
            $pr = $profiles[$r['personId']] ?? null;
            if ($pr !== null) {
                $r['name']    = $pr['name'];
                $r['staffId'] = $pr['staffId'] ?? '';
                $r['photo']   = $pr['photo'] ?? '';
                $known[] = $r;
            } else {
                $unknown[] = $r;   // Unknown Personnel — detected, not enrolled
            }
        }
        Response::ok([
            'days'           => $days,
            'inactivity_min' => (int) ($config['poc']['inactivity_min'] ?? 45),
            'known'          => $known,
            'unknown'        => $unknown,
            'locations'      => $config['poc']['locations'] ?? [],
            'mapped_cams'    => count($locMap),
            'enrolled'       => count($profiles),
            'kiosk_checkins' => (static function () use ($pdo, $days): int {
                try {
                    $q = $pdo->prepare('SELECT COUNT(*) FROM kiosk_checkins WHERE captured_at >= :f');
                    $q->execute(['f' => date('Y-m-d H:i:s', time() - $days * 86400)]);
                    return (int) $q->fetchColumn();
                } catch (Throwable $e) {
                    return 0;
                }
            })(),
        ]);
    }

    // ── Check-in kiosk (browser face attendance; session-gated) ──
    // GET  /kiosk/config   → locations + enrolled face count
    // POST /kiosk/checkin  → {descriptor[128], kiosk, location, attrs{}, snapshot} → match + log
    // POST /kiosk/enrol    → {name, staff_id, descriptors[[128]…], snapshot} (settings permission)
    // GET  /kiosk/snap?f=  → a stored check-in snapshot (signed-in users only)
    if (($seg[0] ?? '') === 'kiosk') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/Kiosk.php';
        $me = Auth::user();
        if ($me === null) {
            Response::error('Sign in to use the check-in kiosk.', 401);
        }
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $kiosk = new Kiosk($pdo, APP_ROOT, (string) ($config['app']['url'] ?? ''));
        $act   = $seg[1] ?? '';

        if ($act === 'snap' && $method === 'GET') {
            $path = $kiosk->snapPath((string) ($_GET['f'] ?? ''));
            if ($path === null) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=86400');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }

        if ($act === 'config' && $method === 'GET') {
            Response::ok([
                'locations' => $config['poc']['locations'] ?? [],
                'enrolled'  => $kiosk->templateCount(),
                'canEnrol'  => Auth::can('settings'),
                'matchDist' => Kiosk::MATCH_DIST,
                'cooldown'  => Kiosk::COOLDOWN_S,
            ]);
        }

        if ($method !== 'POST') {
            Response::error('Not found: ' . $route, 404);
        }
        $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $tag = static fn ($v, int $n) => mb_substr(trim(preg_replace('/[^\p{L}\p{N} _\-\/.—&]/u', '', (string) $v) ?? ''), 0, $n);

        if ($act === 'checkin') {
            $desc = Kiosk::descriptor($in['descriptor'] ?? null);
            if ($desc === null) {
                Response::error('descriptor must be 128 numbers.', 422);
            }
            $res = $kiosk->checkin($desc, $tag($in['kiosk'] ?? 'kiosk', 64) ?: 'kiosk',
                $tag($in['location'] ?? '', 64), is_array($in['attrs'] ?? null) ? $in['attrs'] : [],
                isset($in['snapshot']) ? (string) $in['snapshot'] : null, $_SERVER['REMOTE_ADDR'] ?? null);
            $pr = $store->personProfiles()[$res['person_id']] ?? null;
            Response::ok($res + [
                'known'   => $pr !== null,
                'name'    => $pr['name'] ?? null,
                'staffId' => $pr['staffId'] ?? null,
            ]);
        }

        if ($act === 'enrol') {
            if (!Auth::can('settings')) {
                Response::error('Forbidden: enrolling faces needs the settings permission.', 403);
            }
            $name  = mb_substr(trim((string) ($in['name'] ?? '')), 0, 160);
            $staff = preg_replace('/[^A-Za-z0-9_\-\/]/', '', (string) ($in['staff_id'] ?? ''));
            if ($name === '' || $staff === '') {
                Response::error('Full name and staff ID are required.', 422);
            }
            $descs = [];
            foreach (array_slice(is_array($in['descriptors'] ?? null) ? $in['descriptors'] : [], 0, 5) as $d) {
                if (($d = Kiosk::descriptor($d)) !== null) {
                    $descs[] = $d;
                }
            }
            if (!$descs) {
                Response::error('At least one face sample is required.', 422);
            }
            $profiles = $store->personProfiles();
            $pid  = $kiosk->enrolPersonId($descs, $staff, $profiles);
            // Refuse a face that already belongs to a different enrolled employee.
            $near = $kiosk->nearest($descs[0]);
            if ($near['person_id'] !== null && $near['person_id'] !== $pid && $near['dist'] < 0.4
                && isset($profiles[$near['person_id']])) {
                $other = $profiles[$near['person_id']];
                Response::error('This face is already enrolled as ' . $other['name']
                    . ($other['staffId'] !== '' ? ' (' . $other['staffId'] . ')' : '') . '.', 409);
            }
            $file = isset($in['snapshot']) ? $kiosk->saveSnapshot((string) $in['snapshot']) : null;
            foreach ($descs as $d) {
                $kiosk->addTemplate($pid, $d, 'enrol');
            }
            $old = $profiles[$pid] ?? [];
            $store->savePersonProfile($pid, [
                'name'     => $name,
                'staff_id' => $staff,
                'age'      => (string) ($old['age'] ?? ''),
                'gender'   => (string) ($old['gender'] ?? ''),
                'about'    => (string) ($old['about'] ?? ''),
                'photo'    => $kiosk->snapUrl($file),
            ], (string) $me['name']);
            Response::ok(['person_id' => $pid, 'name' => $name, 'staffId' => $staff,
                          'samples' => count($descs), 'enrolled' => $kiosk->templateCount()]);
        }

        Response::error('Not found: ' . $route, 404);
    }

    // ── People roster + profiles ─────────────────────────────
    // GET  /persons            → unique tracked people (grouped by personId)
    // POST /persons            → create/update a profile {person_id, name, notes, photo_url}
    // POST /persons/delete     → remove a profile {person_id}
    // POST /persons/photo      → multipart {person_id, file} → stored profile picture URL
    if ($route === '/persons' || $route === '/persons/delete' || $route === '/persons/photo') {
        $requireToken($config['auth']['read_token']);

        // Operator-supplied profile picture (attached file or phone camera shot).
        // Stored under /uploads/profiles so it is served straight off the web
        // root — SenseStudio capture URLs expire, an enrolled photo must not.
        if ($route === '/persons/photo') {
            if ($method !== 'POST') {
                Response::error('POST a multipart form with person_id + file.', 405);
            }
            $pid = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($_POST['person_id'] ?? ''));
            if ($pid === '') {
                Response::error('person_id is required.', 400);
            }
            if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
                Response::error('multipart field "file" required.', 422);
            }
            if ((int) $_FILES['file']['size'] > 6 * 1024 * 1024) {
                Response::error('Max image size 6 MB.', 413);
            }
            $info = @getimagesize($_FILES['file']['tmp_name']);
            $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
            $ext  = $exts[$info['mime'] ?? ''] ?? '';
            if (!$info || $ext === '') {
                Response::error('Only JPG, PNG, WEBP or GIF images are accepted.', 422);
            }
            $dir = APP_ROOT . '/uploads/profiles';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                Response::error('Could not create the upload folder.', 500);
            }
            $name = 'p' . $pid . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/' . $name)) {
                Response::error('Upload failed.', 500);
            }
            @chmod($dir . '/' . $name, 0644);
            Response::ok(['person_id' => $pid, 'file' => $name, 'url' => '/uploads/profiles/' . $name]);
        }

        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);

        if ($method === 'POST') {
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $pid = trim((string) ($in['person_id'] ?? ''));
            $staffIn = preg_replace('/[^A-Za-z0-9_\-\/]/', '', (string) ($in['staff_id'] ?? ''));
            // Registering a new employee from the Employees list: no tracked
            // face yet, so the record is keyed on the staff ID.
            if ($pid === '' && !empty($in['new_employee']) && $staffIn !== '') {
                $pid = 'e' . strtolower(preg_replace('/[^A-Za-z0-9]/', '', $staffIn));
            }
            if ($pid === '') {
                Response::error('person_id is required.', 400);
            }
            if ($route !== '/persons/delete' && $staffIn !== '') {
                $existing = $store->personProfiles();
                if (!empty($in['new_employee']) && isset($existing[$pid])) {
                    Response::error('Staff ID ' . $staffIn . ' already belongs to ' . $existing[$pid]['name'] . '.', 409);
                }
                foreach ($existing as $op) {
                    if ($op['personId'] !== $pid && strcasecmp($op['staffId'], $staffIn) === 0) {
                        Response::error('Staff ID ' . $staffIn . ' already belongs to ' . $op['name'] . '.', 409);
                    }
                }
            }
            if ($route === '/persons/delete') {
                require_once APP_ROOT . '/lib/Auth.php';
                if ($provisionAdmin() === null && (Auth::user() === null || !Auth::can('settings'))) {
                    Response::error('Deleting employees needs the settings permission.', 403);
                }
                // An employee pushed to SenseStudio is deactivated there too, so a
                // deleted employee stops being recognised by the cameras.
                $prev  = $store->personProfiles()[$pid] ?? null;
                $ssUid = (string) ($prev['ssUid'] ?? '');
                $ss    = ['uid' => $ssUid ?: null, 'deactivated' => false, 'error' => null];
                if ($ssUid !== '') {
                    require_once APP_ROOT . '/lib/SenseApi.php';
                    $sense = new SenseApi($config['sense_api'] ?? [], APP_ROOT . '/storage');
                    if ($sense->ready()) {
                        $r = $sense->deactivatePerson($ssUid);
                        $ss['deactivated'] = !empty($r['ok']);
                        $ss['error'] = !empty($r['ok']) ? null : (string) ($r['msg'] ?? $r['error'] ?? 'SenseStudio error');
                    } else {
                        $ss['error'] = 'SenseStudio API not configured';
                    }
                }
                // Staff pulled from TM Vision AI (?source=vai) are deactivated there
                // too (v3 POST /PERSON/person/deactivate {uidList, operatePerson}).
                // Own token cache + the SenseApi login-failure hold: one login at most.
                $vaiUid = (string) ($prev['vaiUid'] ?? '');
                $vai    = ['uid' => $vaiUid ?: null, 'deactivated' => false, 'error' => null];
                if ($vaiUid !== '') {
                    require_once APP_ROOT . '/lib/SenseApi.php';
                    $vapi = new SenseApi($config['vai'] ?? [], APP_ROOT . '/storage', 'vai_token.json');
                    if ($vapi->ready()) {
                        $r = $vapi->deactivatePerson($vaiUid);
                        $vai['deactivated'] = !empty($r['ok']);
                        $vai['error'] = !empty($r['ok']) ? null : (string) ($r['msg'] ?? $r['error'] ?? 'Vision AI error');
                    } else {
                        $vai['error'] = 'Vision AI API not configured';
                    }
                    // The automatic group pull must not bring a deleted employee back
                    // (even when the Vision AI deactivation failed).
                    require_once APP_ROOT . '/lib/StaffPull.php';
                    StaffPull::markDeleted(APP_ROOT . '/storage', $vaiUid);
                }
                $store->deletePersonProfile($pid);
                Response::ok(['deleted' => $pid, 'sensestudio' => $ss, 'vai' => $vai]);
            }
            $name = trim((string) ($in['name'] ?? ''));
            if ($name === '') {
                Response::error('name is required.', 400);
            }
            $gender = strtolower(trim((string) ($in['gender'] ?? '')));
            $gender = in_array($gender, ['male', 'female', 'other', ''], true) ? $gender : '';
            $prof = [
                'name'     => $name,
                'staff_id' => $staffIn,
                'age'      => preg_replace('/[^0-9\-]/', '', (string) ($in['age'] ?? '')),
                'gender'   => $gender,
                'about'    => (string) ($in['about'] ?? $in['notes'] ?? ''),
                'photo'    => !empty($in['photo_url']) ? substr((string) $in['photo_url'], 0, 500) : null,
            ];
            // Employee details — only the keys the caller sends are changed.
            $att = $config['attendance'];
            if (array_key_exists('department', $in)) {
                $prof['department'] = in_array($in['department'], $att['departments'], true) ? $in['department'] : '';
            }
            if (array_key_exists('plant', $in)) {
                $prof['plant'] = in_array($in['plant'], $att['plants'], true) ? $in['plant'] : '';
            }
            if (array_key_exists('shift', $in)) {
                $prof['shift'] = in_array($in['shift'], array_column($att['shifts'], 'id'), true) ? $in['shift'] : '';
            }
            if (array_key_exists('active', $in)) {
                $prof['active'] = (bool) $in['active'];
            }
            if (array_key_exists('blacklist', $in)) {
                $prof['blacklist'] = (bool) $in['blacklist'];   // face alert whenever seen
            }
            $ok = $store->savePersonProfile($pid, $prof, substr((string) ($in['actor'] ?? ''), 0, 64) ?: null);
            Response::ok(['saved' => $ok, 'person_id' => $pid, 'profiles' => $store->personProfiles()]);
        }

        $days = max(1, min(90, (int) ($_GET['days'] ?? 7)));
        Response::ok([
            'people'   => $store->personRoster($days, max(1, min(500, (int) ($_GET['limit'] ?? 200)))),
            'profiles' => $store->personProfiles(),
        ]);
    }

    if (($seg[0] ?? '') === 'stats') {
        $requireToken($config['auth']['read_token']);
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        Response::ok(['stats' => $store->stats()]);
    }

    // ── Alert settings (dashboard Alert Rules page) ──────────
    // GET  /alerts → effective settings; POST /alerts → persist overrides
    // to storage/alert_settings.json (merged over .env by config.php).
    if ($route === '/alerts') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/DashboardMapper.php';
        $file = APP_ROOT . '/storage/alert_settings.json';

        if ($method === 'POST') {
            $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $out = [];

            $sev = strtolower((string) ($in['min_severity'] ?? ''));
            if (in_array($sev, ['low', 'medium', 'high', 'critical', 'off'], true)) {
                $out['min_severity'] = $sev;
            }
            if (isset($in['always_mods']) && is_array($in['always_mods'])) {
                $out['always_mods'] = array_values(array_intersect(
                    array_map('strtolower', array_map('strval', $in['always_mods'])),
                    ['fire', 'ppe', 'intr', 'face', 'forklift']
                ));
            }
            if (isset($in['intr_armed'])) {
                $armed = strtolower(trim((string) $in['intr_armed']));
                if ($armed === 'always' || $armed === 'off'
                    || preg_match('/^\d{1,2}:\d{2}\s*-\s*\d{1,2}:\d{2}$/', $armed)) {
                    $out['intr_armed'] = $armed;
                }
            }
            if (isset($in['mods_enabled']) && is_array($in['mods_enabled'])) {
                $me = [];
                foreach (['fire', 'ppe', 'intr', 'face', 'forklift'] as $m) {
                    $me[$m] = array_key_exists($m, $in['mods_enabled']) ? !empty($in['mods_enabled'][$m]) : true;
                }
                $out['mods_enabled'] = $me;
            }
            if (isset($in['mail_to'])) {
                require_once APP_ROOT . '/lib/Mailer.php';
                $out['mail_to'] = Mailer::parseList($in['mail_to'], 20);   // empty list falls back to .env MAIL_TO
            }
            if (isset($in['cooldown_min'])) {
                $out['cooldown_min'] = max(1, min(1440, (int) $in['cooldown_min']));
            }
            if (isset($in['email_enabled'])) {
                $out['email_enabled'] = !empty($in['email_enabled']);
            }

            $cur = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $merged = array_merge($cur, $out);
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);

            // Optional: fire a test email with the freshly saved settings.
            $tested = null;
            if (!empty($in['send_test'])) {
                // Re-load config so the test uses the just-saved overlay.
                $fresh = require APP_ROOT . '/config/config.php';
                require_once APP_ROOT . '/lib/Mailer.php';
                require_once APP_ROOT . '/lib/EmailTemplate.php';
                $mailer  = new Mailer($fresh['mail']);
                $content = EmailTemplate::heading('Alert settings saved')
                    . EmailTemplate::sub('Your alert configuration was updated from the dashboard — this message confirms the email channel is delivering.')
                    . EmailTemplate::rows([
                        ['Minimum severity', (string) ($fresh['alerts']['min_severity'] ?? 'high')],
                        ['Always-alert modules', implode(', ', $fresh['alerts']['always_mods'] ?? []) ?: '—'],
                        ['Intrusion armed window', (string) ($fresh['alerts']['intr_armed'] ?? 'always')],
                        ['Email interval', (int) ($fresh['mail']['cooldown'] ?? 5) . ' min per camera + module'],
                        ['Recipients', implode(', ', $fresh['mail']['to'] ?? [])],
                    ])
                    . EmailTemplate::buttons([['Review Alert Rules', EmailTemplate::host() . '/', true]]);
                $tested = $mailer->ready() && $mailer->send(
                    '[Kian Joo VisionAI] Test alert — settings saved',
                    EmailTemplate::shell('Alert settings saved — email channel confirmed', 'SETTINGS SAVED',
                        EmailTemplate::COLORS['ok'], $content)
                );
            }
            Response::ok(['saved' => true, 'settings' => $merged, 'test_sent' => $tested]);
        }

        // GET → effective (env + overlay) settings for the settings UI.
        Response::ok(['settings' => [
            'email_enabled' => (bool) ($config['alerts']['email_enabled'] ?? true),
            'min_severity'  => $config['alerts']['min_severity'] ?? 'high',
            'always_mods'   => array_values($config['alerts']['always_mods'] ?? []),
            'intr_armed'    => $config['alerts']['intr_armed'] ?? 'always',
            'mods_enabled'  => $config['alerts']['mods_enabled'] ?? ['fire' => true, 'ppe' => true, 'intr' => true, 'face' => true],
            'mail_to'       => $config['mail']['to'] ?? [],
            'cooldown_min'  => (int) ($config['mail']['cooldown'] ?? 5),
            'mail_ready'    => (new Mailer($config['mail']))->ready(),
            'armed_now'     => DashboardMapper::armedNow((string) ($config['alerts']['intr_armed'] ?? 'always')),
        ]]);
    }

    // ── App settings (dashboard Settings page) ───────────────
    // GET /settings → effective config for the UI (secrets masked).
    // POST /settings → persist overrides to storage/app_settings.json;
    // actions: regen_ingest / regen_read (token rotation).
    // ── Network access (public-IP allow / block list) — super admin only ──
    //   GET  /network/access   → settings, your IP, recent blocked attempts
    //   POST /network/access {enabled?, mode?, rules?[{ip, action, note}]}
    if ($route === '/network/access') {
        require_once APP_ROOT . '/lib/Auth.php';
        $pa = $provisionAdmin();
        $me = $pa ?? Auth::user();
        if ($me === null) {
            Response::error('Your sign-in has expired — sign out and sign in again.', 401);
        }
        if ($pa === null && !Auth::isTopAdmin($me)) {
            Response::error('Forbidden: only the super admin can manage network access.', 403);
        }
        $myIp = IpAccess::clientIp();
        if ($method === 'POST') {
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            try {
                IpAccess::save(APP_ROOT, $in, (string) ($me['username'] ?? 'admin'), $pa ? '' : $myIp, $pa !== null);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 422);
            } catch (Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
        }
        $cfg = IpAccess::load(APP_ROOT);
        Response::ok([
            'access'    => $cfg,
            'my_ip'     => $myIp,
            'my_ok'     => IpAccess::allowed(array_merge($cfg, ['enabled' => true]), $myIp),
            'blocked'   => IpAccess::blockedSummary(APP_ROOT, 50),
            'env_off'   => Env::bool('IP_ACCESS_OFF', false),
        ]);
    }

    // POST /cam-detect/apply {dry?, since?, cam?, after?, item?, by?} → re-apply the per-camera detection switches
    // to open / acknowledged detections (resolve + tag CamOff, history entry). Default window: today;
    // `since` (Y-m-d) widens it, `cam` limits it to one camera, `after` resumes a long run from the
    // returned `next`, `item` keeps only PPE alerts for that item, `by` (provision token only) marks the rows. [signed in + settings, or provision token]
    if ($route === '/cam-detect/apply' && $method === 'POST') {
        require_once APP_ROOT . '/lib/Auth.php';
        require_once APP_ROOT . '/lib/CamDetect.php';
        $pa = $provisionAdmin();
        if ($pa === null && !Auth::can('settings')) {
            Response::error('Settings permission required.', 403);
        }
        $actor = (string) (($pa ?? Auth::user() ?? [])['name'] ?? 'Admin');
        session_write_close();
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $pdo = Database::connect($config['storage']);
        @set_time_limit(60);
        $opt = array_intersect_key($in, array_flip(['since', 'cam', 'after', 'item']));
        $opt['by'] = $pa !== null ? (string) ($in['by'] ?? '') : '';
        Response::ok(CamDetect::apply($pdo, $config, new EventStore($pdo, $config), !empty($in['dry']), $actor ?: 'Admin', $opt));
    }

    if ($route === '/settings') {
        $requireToken($config['auth']['read_token']);
        $file = APP_ROOT . '/storage/app_settings.json';
        $mask = static fn (string $s): string => $s === '' ? '' : (strlen($s) > 4 ? str_repeat('•', 8) . substr($s, -4) : '••••');

        if ($method === 'POST') {
            $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            $cur = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $out = [];

            foreach (['sense_api_base' => 512, 'sense_account' => 128, 'vai_api_base' => 512, 'vai_account' => 128, 'vai_tm_base' => 512, 'vai_tm_account' => 128, 'vai_scene_templates' => 400, 'image_base' => 512, 'relay_base' => 512, 'relay_user' => 128, 'live_webrtc_base' => 512, 'fk_alert_cams' => 400, 'live_stream_base' => 512, 'live_bridge_api' => 512, 'live_api_user' => 128, 'anthropic_model' => 128, 'gemini_model' => 128, 'openai_model' => 128,
                      'email_tmforce' => 400, 'email_soc' => 400, 'email_supervisor' => 400, 'email_admin' => 400] as $k => $len) {
                if (array_key_exists($k, $in)) {
                    $out[$k] = substr(trim((string) $in[$k]), 0, $len);
                }
            }
            // Assistant LLM: Claude only now (legacy ids accepted, resolved to Claude in config.php).
            if (isset($in['llm_provider']) && in_array($in['llm_provider'], ['claude', 'weststar', 'anthropic', 'gemini', 'openai'], true)) {
                $out['llm_provider'] = $in['llm_provider'];
            }
            // Secrets: only overwrite when a non-empty value is supplied.
            foreach (['sense_password', 'vai_password', 'vai_tm_password', 'relay_password', 'claude_alert_key', 'anthropic_key', 'live_stream_token', 'live_api_pass',
                      'agent_key', 'gemini_key', 'openai_key'] as $k) {
                if (!empty($in[$k]) && !str_contains((string) $in[$k], '•')) {
                    $out[$k] = trim((string) $in[$k]);
                }
            }
            // AI detection checks master switch (Claude::send gate).
            if (array_key_exists('ai_detection', $in)) {
                $out['ai_detection'] = filter_var($in['ai_detection'], FILTER_VALIDATE_BOOLEAN);
            }
            // AI filters on Vision AI detections: forklift on/off, PPE per item (lib/VaiEvents.php).
            if (array_key_exists('vai_forklift_ai', $in)) {
                $out['vai_forklift_ai'] = filter_var($in['vai_forklift_ai'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('vai_forklift_ppe', $in) && is_array($in['vai_forklift_ppe'])) {
                $out['vai_forklift_ppe'] = array_values(array_intersect(['vest', 'helmet', 'boots'], array_map('strval', $in['vai_forklift_ppe'])));
            }
            if (array_key_exists('vai_ppe_ai_items', $in) && is_array($in['vai_ppe_ai_items'])) {
                $out['vai_ppe_ai_items'] = array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'],
                    array_map('strval', $in['vai_ppe_ai_items'])));
            }
            // Detection source: 'sense' (SenseStudio via ngrok pushes) | 'vai' (Vision AI only).
            if (isset($in['detect_source']) && in_array($in['detect_source'], ['sense', 'vai'], true)) {
                $out['detect_source'] = $in['detect_source'];
            }
            if (array_key_exists('fk_alert_auto', $in)) {
                $out['fk_alert_auto'] = filter_var($in['fk_alert_auto'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($in['fk_alert_rate']) && is_numeric($in['fk_alert_rate'])) {
                $out['fk_alert_rate'] = max(30, min(86400, (int) $in['fk_alert_rate']));
            }
            if (array_key_exists('live_auto_sync', $in)) {
                $out['live_auto_sync'] = filter_var($in['live_auto_sync'], FILTER_VALIDATE_BOOLEAN);
            }
            // Manual RTSP sources for the live bridge: {label → url}. '' removes,
            // a masked value ('•') keeps the stored url, anything else must be a
            // go2rtc source URL.
            if (isset($in['live_rtsp']) && is_array($in['live_rtsp'])) {
                require_once APP_ROOT . '/lib/LiveBridge.php';
                $env = LiveBridge::envSources();
                $map = is_array($cur['live_rtsp'] ?? null) ? $cur['live_rtsp'] : [];
                foreach (array_slice($in['live_rtsp'], 0, 200, true) as $k => $v) {
                    $k = LiveBridge::label(substr((string) $k, 0, 64));
                    $v = trim((string) (is_scalar($v) ? $v : ''));
                    if ($k === '' || str_contains($v, '•')) {
                        continue;
                    }
                    if ($v !== '' && !LiveBridge::validSource($v)) {
                        Response::error('Invalid stream source for "' . $k . '" — use rtsp://user:pass@host:554/path (or another go2rtc source).', 422);
                    }
                    $map = LiveBridge::patchSources($map, $k, $v, $env);
                }
                $out['live_rtsp'] = (object) $map;
            }
            // Cameras hidden from the Live Monitoring grid — list of stream keys.
            if (isset($in['live_hidden'])) {
                $keys = is_array($in['live_hidden']) ? $in['live_hidden'] : explode(',', (string) $in['live_hidden']);
                $keys = array_map(
                    static fn ($s) => strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $s), 0, 64))),
                    $keys
                );
                $out['live_hidden'] = array_values(array_slice(array_unique(array_filter($keys)), 0, 200));
            }
            // POC camera points: {stream key → location name}. Empty values
            // clear the mapping for that camera.
            if (isset($in['cam_locations']) && is_array($in['cam_locations'])) {
                $map = [];
                foreach (array_slice($in['cam_locations'], 0, 200, true) as $k => $v) {
                    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
                    $v = substr(trim((string) $v), 0, 64);
                    if ($k !== '' && $v !== '') {
                        $map[$k] = $v;
                    }
                }
                $out['cam_locations'] = $map;
            }
            if (isset($in['poc_inactivity_min'])) {
                $out['poc_inactivity_min'] = max(5, min(720, (int) $in['poc_inactivity_min']));
            }
            // Attendance rules — config.php validates the shapes again on load.
            foreach (['att_plants', 'att_departments'] as $k) {
                if (isset($in[$k])) {
                    $list = is_array($in[$k]) ? $in[$k] : explode(',', (string) $in[$k]);
                    $out[$k] = array_values(array_slice(array_unique(array_filter(array_map(
                        static fn ($s) => substr(trim((string) $s), 0, 80), $list))), 0, 40));
                }
            }
            if (isset($in['att_shifts']) && is_array($in['att_shifts'])) {
                $out['att_shifts'] = array_values(array_map(static fn ($s) => [
                    'id'           => substr(strtolower(preg_replace('/[^a-z0-9_-]+/i', '', (string) ($s['id'] ?? ''))), 0, 40),
                    'name'         => substr(trim((string) ($s['name'] ?? '')), 0, 40),
                    'start'        => substr((string) ($s['start'] ?? ''), 0, 5),
                    'end'          => substr((string) ($s['end'] ?? ''), 0, 5),
                    'grace'        => (int) ($s['grace'] ?? 10),
                    'absent_after' => (int) ($s['absent_after'] ?? 120),
                    'days'         => array_map('intval', (array) ($s['days'] ?? [])),
                    'ot'           => Overtime::shiftOt($s['ot'] ?? null),
                ], array_slice(array_filter($in['att_shifts'], 'is_array'), 0, 12)));
            }
            if (isset($in['att_cam_roles']) && is_array($in['att_cam_roles'])) {
                $map = [];
                foreach (array_slice($in['att_cam_roles'], 0, 200, true) as $k => $v) {
                    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
                    if ($k !== '' && in_array($v, ['clock_in', 'clock_out', 'both', 'movement'], true)) {
                        $map[$k] = $v;
                    }
                }
                $out['att_cam_roles'] = $map;
            }
            if (isset($in['att_loc_plants']) && is_array($in['att_loc_plants'])) {
                $map = [];
                foreach (array_slice($in['att_loc_plants'], 0, 100, true) as $k => $v) {
                    $k = substr(trim((string) $k), 0, 64);
                    $v = substr(trim((string) $v), 0, 80);
                    if ($k !== '' && $v !== '') {
                        $map[$k] = $v;
                    }
                }
                $out['att_loc_plants'] = $map;
            }
            // PPE area rules: {location → [helmet|vest|goggles|gloves]}; an
            // empty list removes the rule for that location.
            if (isset($in['ppe_rules']) && is_array($in['ppe_rules'])) {
                $rules = [];
                foreach (array_slice($in['ppe_rules'], 0, 100, true) as $loc => $items) {
                    $loc   = substr(trim((string) $loc), 0, 64);
                    $items = array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) $items));
                    if ($loc !== '' && $items) {
                        $rules[$loc] = $items;
                    }
                }
                $out['ppe_rules'] = (object) $rules;
                // New / changed rules: re-check the last 30 days of detections
                // (already-checked events are skipped, so nothing double-counts).
                @unlink(APP_ROOT . '/storage/ppe_cursor.json');
            }
            // Per-camera PPE compliance (Settings → Custom detection → PPE compliance):
            // {stream → {on, items[], ai}} replaces the stored map; a camera left out is removed.
            if (isset($in['ppe_cams']) && is_array($in['ppe_cams'])) {
                $cams = [];
                foreach (array_slice($in['ppe_cams'], 0, 200, true) as $k => $c) {
                    $k = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', substr((string) $k, 0, 64)));
                    if ($k === '' || !is_array($c)) {
                        continue;
                    }
                    $cams[$k] = [
                        'on'    => filter_var($c['on'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'items' => array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) ($c['items'] ?? []))),
                        'ai'    => filter_var($c['ai'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    ];
                }
                $out['ppe_cams'] = (object) $cams;
                // Coverage changed (camera on/off or items, not just the AI toggle): re-check
                // the last 30 days, like an area-rule change (checked events are skipped).
                $cover = static fn (array $m): array => array_map(static fn ($c) => !empty($c['on']) ? (array) ($c['items'] ?? []) : [],
                    array_filter($m, 'is_array'));
                $old = $cover(is_array($cur['ppe_cams'] ?? null) ? $cur['ppe_cams'] : []);
                $new = $cover($cams);
                ksort($old);
                ksort($new);
                if (array_filter($old) != array_filter($new)) {
                    @unlink(APP_ROOT . '/storage/ppe_cursor.json');
                }
            }
            // Per-camera detection switches (Cameras & RTSP → Detections per camera, lib/CamDetect.php):
            // {camKey → {face, ppe, forklift, behaviour, intr, fire, cleaning}} replaces the stored map.
            if (isset($in['cam_detect']) && is_array($in['cam_detect'])) {
                require_once APP_ROOT . '/lib/Auth.php';
                if ($provisionAdmin() === null && !Auth::can('settings')) {
                    Response::error('Settings permission required to change camera detections.', 403);
                }
                $out['cam_detect'] = (object) CamDetect::sanitize($in['cam_detect']);
            }
            require_once APP_ROOT . '/lib/CleaningAi.php';
            $out += CleaningAi::sanitizeSettings($in);      // cl_ai_* (Custom detection → Cleaning activity)
            if (isset($in['ppe_ai_rate']) && is_numeric($in['ppe_ai_rate'])) {
                $out['ppe_ai_rate'] = max(30, min(86400, (int) $in['ppe_ai_rate']));
            }
            // Restricted zones: {stream key → {enabled, name, hours, staff[], depts[]}}.
            if (isset($in['ra_zones']) && is_array($in['ra_zones'])) {
                $zones = [];
                foreach (array_slice($in['ra_zones'], 0, 200, true) as $k => $z) {
                    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
                    if ($k === '' || !is_array($z)) {
                        continue;
                    }
                    $list = static fn ($v, int $n) => array_values(array_slice(array_unique(array_filter(array_map(
                        static fn ($s) => substr(trim((string) $s), 0, $n), is_array($v) ? $v : explode(',', (string) $v)))), 0, 200));
                    $zones[$k] = [
                        'enabled' => !empty($z['enabled']),
                        'name'    => substr(trim((string) ($z['name'] ?? '')), 0, 80),
                        'hours'   => substr(trim((string) ($z['hours'] ?? 'always')), 0, 20),
                        'staff'   => $list($z['staff'] ?? [], 64),
                        'depts'   => $list($z['depts'] ?? [], 80),
                    ];
                }
                $out['ra_zones'] = (object) $zones;
            }
            // Forklift zones: {stream key → {enabled, name, rule: prohibited|restricted, hours, note}}.
            if (isset($in['fk_zones']) && is_array($in['fk_zones'])) {
                $zones = [];
                foreach (array_slice($in['fk_zones'], 0, 200, true) as $k => $z) {
                    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
                    if ($k === '' || !is_array($z)) {
                        continue;
                    }
                    $hours = strtolower(trim((string) ($z['hours'] ?? 'always')));
                    $zones[$k] = [
                        'enabled' => !empty($z['enabled']),
                        'name'    => substr(trim((string) ($z['name'] ?? '')), 0, 80),
                        'rule'    => in_array($z['rule'] ?? '', ['prohibited', 'restricted', 'forklift_only'], true) ? (string) $z['rule'] : 'prohibited',
                        'hours'   => preg_match('/^\d{1,2}:\d{2}\s*-\s*\d{1,2}:\d{2}$/', $hours) ? $hours : 'always',
                        'note'    => substr(trim((string) ($z['note'] ?? '')), 0, 200),
                        'op_ppe'  => array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'],
                            (array) ($z['op_ppe'] ?? ['helmet', 'vest']))),
                    ];
                }
                $out['fk_zones'] = (object) $zones;
            }
            // Workstream B: forklift operator correlation window (s) and hair-net proxy hats.
            if (isset($in['fk_operator_window'])) {
                $out['fk_operator_window'] = max(2, min(120, (int) $in['fk_operator_window']));
            }
            if (isset($in['ppe_hair_hats']) && is_array($in['ppe_hair_hats'])) {
                $out['ppe_hair_hats'] = array_values(array_filter(array_map(static fn ($v) => substr(trim((string) $v), 0, 40),
                    array_slice($in['ppe_hair_hats'], 0, 10))));
            }
            // Cleaning schedules: [{id, name, location, start, end, days[], dates[], items[], enabled}]
            if (isset($in['cleaning_schedules']) && is_array($in['cleaning_schedules'])) {
                $out['cleaning_schedules'] = array_values(array_map(static fn ($c) => [
                    'id'       => substr(strtolower(preg_replace('/[^a-z0-9_-]+/i', '', (string) ($c['id'] ?? ''))), 0, 40),
                    'name'     => substr(trim((string) ($c['name'] ?? '')), 0, 80),
                    'location' => substr(trim((string) ($c['location'] ?? '')), 0, 64),
                    'start'    => substr((string) ($c['start'] ?? ''), 0, 5),
                    'end'      => substr((string) ($c['end'] ?? ''), 0, 5),
                    'days'     => array_map('intval', (array) ($c['days'] ?? [])),
                    'dates'    => array_values(array_filter(array_map('trim', is_array($c['dates'] ?? null) ? $c['dates'] : explode(',', (string) ($c['dates'] ?? ''))))),
                    'items'    => array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) ($c['items'] ?? []))),
                    'enabled'  => ($c['enabled'] ?? true) !== false,
                ], array_slice(array_filter($in['cleaning_schedules'], 'is_array'), 0, 100)));
            }
            if (isset($in['att_kiosk_clock'])) {
                $out['att_kiosk_clock'] = (bool) $in['att_kiosk_clock'];
            }
            if (isset($in['ai_source']) && in_array($in['ai_source'], ['claude', 'weststar', 'anthropic', 'off'], true)) {
                $out['ai_source'] = $in['ai_source'];
            }
            if (isset($in['report_frequency']) && in_array($in['report_frequency'], ['off', 'daily', 'weekly', 'monthly', 'yearly'], true)) {
                $out['report_frequency'] = $in['report_frequency'];
            }
            if (isset($in['report_hour'])) {
                $out['report_hour'] = max(0, min(23, (int) $in['report_hour']));
            }
            if (array_key_exists('daily_report_enabled', $in)) {
                $out['daily_report_enabled'] = filter_var($in['daily_report_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($in['daily_report_hour'])) {
                $out['daily_report_hour'] = max(0, min(23, (int) $in['daily_report_hour']));
            }
            // Camera / detection outage alert (lib/OutageMonitor.php).
            if (array_key_exists('outage_enabled', $in)) {
                $out['outage_enabled'] = filter_var($in['outage_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($in['outage_recipients'])) {
                require_once APP_ROOT . '/lib/Mailer.php';
                $out['outage_recipients'] = Mailer::parseList($in['outage_recipients'], 20);
            }
            foreach (['outage_no_detect_hours' => [0.5, 72], 'outage_remind_hours' => [0, 168]] as $k => [$lo, $hi]) {
                if (isset($in[$k]) && is_numeric($in[$k])) {
                    $out[$k] = round(max($lo, min($hi, (float) $in[$k])), 1);
                }
            }
            if (isset($in['outage_offline_minutes']) && is_numeric($in['outage_offline_minutes'])) {
                $out['outage_offline_minutes'] = max(1, min(1440, (int) $in['outage_offline_minutes']));
            }
            // Incident episodes + human review (lib/IncidentGroups.php, lib/ReviewQueue.php).
            if (isset($in['incident_merge_gap_min'])) {
                $out['incident_merge_gap_min'] = max(1, min(120, (int) $in['incident_merge_gap_min']));
            }
            if (array_key_exists('review_enabled', $in)) {
                $out['review_enabled'] = filter_var($in['review_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            foreach (['review_floor', 'review_score_below'] as $k) {
                if (isset($in[$k]) && is_numeric($in[$k])) {
                    $out[$k] = round(max(0.0, min(1.0, (float) $in[$k])), 2);
                }
            }
            if (isset($in['report_recipients'])) {
                require_once APP_ROOT . '/lib/Mailer.php';
                $out['report_recipients'] = Mailer::parseList($in['report_recipients'], 30);
            }
            // Token rotation. New read token = current page token dies → the UI
            // must reload (index.php injects the fresh one).
            $rotated = [];
            if (!empty($in['regen_ingest'])) {
                $out['ingest_token'] = bin2hex(random_bytes(24));
                $rotated['ingest_token'] = $out['ingest_token'];
            }
            if (!empty($in['regen_read'])) {
                $out['read_token'] = bin2hex(random_bytes(24));
                $rotated['read_token'] = $out['read_token'];
            }
            // Violation playback (NVR RTSP playback) — validated in lib/Playback.php.
            if (isset($in['playback']) && is_array($in['playback'])) {
                [$out['playback'], $pbErr] = Playback::sanitize($in['playback'], is_array($cur['playback'] ?? null) ? $cur['playback'] : []);
                if ($pbErr !== null) {
                    Response::error($pbErr, 422);
                }
            }
            // Workstream C: Settings → Behaviour Rules (beh_* keys).
            $out = array_merge($out, Behaviour::sanitize($in));
            // Stranger movement alerts (stranger_* keys) — lib/Strangers.php.
            require_once APP_ROOT . '/lib/Strangers.php';
            $out = array_merge($out, Strangers::sanitize($in));
            // Overtime capture defaults (ot_* keys, lib/Overtime.php).
            require_once APP_ROOT . '/lib/Overtime.php';
            $out = array_merge($out, Overtime::sanitize($in));

            $merged = array_merge($cur, $out);
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
            Response::ok(['saved' => true, 'rotated' => $rotated ?: null]);
        }

        // GET → effective settings + live endpoint URLs for the UI.
        $host = $config['app']['url'] ?: ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        require_once APP_ROOT . '/lib/Ppe.php';
        Response::ok(['settings' => [
            'sense_api_base'  => $config['sense_api']['base'] ?? '',
            'sense_account'   => $config['sense_api']['account'] ?? '',
            'sense_password'  => $mask((string) ($config['sense_api']['password'] ?? '')),
            'vai_api_base'    => $config['vai']['base'] ?? '',
            'vai_account'     => $config['vai']['account'] ?? '',
            'vai_password'    => $mask((string) ($config['vai']['password'] ?? '')),
            'vai_tm_base'     => $config['vai_tmone']['base'] ?? '',
            'vai_tm_account'  => $config['vai_tmone']['account'] ?? '',
            'vai_tm_password' => $mask((string) ($config['vai_tmone']['password'] ?? '')),
            'vai_pull_group_id' => (string) ($config['attendance']['vai_pull_group_id'] ?? '30006'),
            'vai_auto'        => (static function (): object {
                require_once APP_ROOT . '/lib/StaffPull.php';
                return (object) StaffPull::status(APP_ROOT . '/storage');
            })(),
            'image_base'      => $config['images']['base'] ?? '',
            'detect_source'   => $config['detection']['source'] ?? 'sense',
            'ai_detection'    => (bool) ($config['ai']['detection'] ?? true),
            'vai_forklift_ai' => (bool) ($config['vai_events']['forklift_ai'] ?? true),
            'vai_ppe_ai_items'=> array_values((array) ($config['vai_events']['ppe_ai_items'] ?? [])),
            'vai_forklift_ppe'=> array_values((array) ($config['vai_events']['forklift_ppe'] ?? ['vest', 'helmet', 'boots'])),
            'vai_ai_filter'   => (static function (): object {
                require_once APP_ROOT . '/lib/VaiEvents.php';
                $st = VaiEvents::state(APP_ROOT . '/storage');
                return (object) ['forklift' => (object) ($st['fk_totals'] ?? []), 'ppe' => (object) ($st['ppe_totals'] ?? [])];
            })(),
            'sense_ignored'   => (object) (json_decode((string) @file_get_contents(APP_ROOT . '/storage/sense_ignored.json'), true) ?: []),
            'relay_base'      => $config['dashboard_relay']['base'] ?? '',
            'relay_user'      => $config['dashboard_relay']['user'] ?? '',
            'relay_password'  => $mask((string) ($config['dashboard_relay']['password'] ?? '')),
            'claude_alert_key'=> $mask((string) ($config['ai']['claude_alert_key'] ?? '')),
            'fk_alert_auto'   => (bool) ($config['ai']['forklift_alert']['auto'] ?? true),
            'fk_alert_cams'   => implode(', ', (array) ($config['ai']['forklift_alert']['cams'] ?? [])),
            'fk_alert_rate'   => max(30, (int) (($config['ai']['forklift_alert']['rate_sec'] ?? 0) ?: 300)),
            'live_stream_base'=> $config['live']['stream_base'] ?? '',
            'live_webrtc_base'=> $config['live']['webrtc_base'] ?? '',
            'live_stream_token'=> $mask((string) ($config['live']['stream_token'] ?? '')),
            'live_hidden'     => array_values($config['live']['hidden'] ?? []),
            'live_bridge_api' => $config['live']['api_base'] ?? '',
            'live_api_user'   => $config['live']['api_user'] ?? '',
            'live_api_pass'   => $mask((string) ($config['live']['api_pass'] ?? '')),
            'live_auto_sync'  => (bool) ($config['live']['auto_sync'] ?? true),
            'live_rtsp'       => (object) array_map(static fn ($u) => LiveBridge::mask((string) $u), $config['live']['rtsp'] ?? []),
            'ai_source'       => $config['ai']['source'] ?? 'weststar',
            'ai_base'         => $config['ai']['base'] ?? '',
            'anthropic_key'   => $mask((string) ($config['ai']['anthropic_key'] ?? '')),
            'anthropic_model' => $config['ai']['anthropic_model'] ?? 'claude-opus-4-8',
            // Assistant LLM — one active provider, keys masked on read.
            'llm_provider'    => $config['ai']['provider'] ?? 'weststar',
            'agent_key'       => $mask((string) ($config['ai']['agent_key'] ?? '')),
            'gemini_key'      => $mask((string) ($config['ai']['gemini_key'] ?? '')),
            'gemini_model'    => $config['ai']['gemini_model'] ?? '',
            'openai_key'      => $mask((string) ($config['ai']['openai_key'] ?? '')),
            'openai_model'    => $config['ai']['openai_model'] ?? 'gpt-4o-mini',
            'email_tmforce'    => implode(', ', $config['routing']['tmforce'] ?? []),
            'email_soc'        => implode(', ', $config['routing']['soc'] ?? []),
            'email_supervisor' => implode(', ', $config['routing']['supervisor'] ?? []),
            'email_admin'      => implode(', ', $config['routing']['admin'] ?? []),
            'report_frequency'  => $config['reports']['frequency'] ?? 'off',
            'report_hour'       => $config['reports']['hour'] ?? 8,
            'report_recipients' => $config['reports']['recipients'] ?? [],
            'daily_report_enabled' => (bool) ($config['reports']['daily_enabled'] ?? true),
            'daily_report_hour'    => (int) ($config['reports']['daily_hour'] ?? 8),
            'daily_report_status'  => (object) (static function () use ($config): array {
                require_once APP_ROOT . '/lib/DailyReport.php';
                return DailyReport::status($config);
            })(),
            // Camera / detection outage alert
            'outage_enabled'         => (bool) ($config['outage']['enabled'] ?? true),
            'outage_recipients'      => $config['outage']['recipients'] ?? [],
            'outage_no_detect_hours' => $config['outage']['no_detect_hours'] ?? 2,
            'outage_offline_minutes' => $config['outage']['offline_minutes'] ?? 10,
            'outage_remind_hours'    => $config['outage']['remind_hours'] ?? 6,
            'outage_status'          => (static function () use ($config): array {
                require_once APP_ROOT . '/lib/OutageMonitor.php';
                return OutageMonitor::status($config);
            })(),
            // Incident episodes + human review
            'incident_merge_gap_min' => $config['incidents']['merge_gap_min'] ?? 10,
            'review_enabled'         => ($config['review']['enabled'] ?? true) !== false,
            'review_floor'           => $config['review']['floor'] ?? 0.35,
            'review_score_below'     => $config['review']['score_below'] ?? 0,
            'ai_pipeline_min_confidence' => $config['ai']['pipeline']['min_confidence'] ?? 0.6,   // read-only here
            // POC camera points (Use Case 1: attendance + movement tracking)
            'cam_locations'      => (object) ($config['poc']['cam_locations'] ?? []),
            'poc_inactivity_min' => $config['poc']['inactivity_min'] ?? 45,
            'poc_locations'      => $config['poc']['locations'] ?? [],
            // Attendance rules
            'att_plants'         => $config['attendance']['plants'],
            'att_departments'    => $config['attendance']['departments'],
            'att_shifts'         => $config['attendance']['shifts'],
            'att_cam_roles'      => (object) $config['attendance']['cam_roles'],
            'att_loc_plants'     => (object) $config['attendance']['loc_plants'],
            'att_kiosk_clock'    => $config['attendance']['kiosk_clock'],
            'att_ot'             => $config['attendance']['ot'],   // OT defaults (ot_* keys)
            'ppe_rules'          => (object) ($config['ppe']['rules'] ?? []),
            'ppe_cams'           => (object) ($config['ppe']['cams'] ?? []),
            // Per-camera detection switches + what they suppressed today (lib/CamDetect.php).
            'cam_detect'         => (object) ($config['cam_detect'] ?? []),
            'cam_detect_modules' => CamDetect::MODULES,
            'cam_detect_today'   => (object) (static function () use ($config): array {
                try {
                    return CamDetect::todayCounts(Database::connect($config['storage']));
                } catch (Throwable $e) {
                    return [];
                }
            })(),
            'ppe_ai_rate'        => (int) ($config['ppe']['ai_rate'] ?? 300),
            ...(static function () use ($config): array {     // cl_ai_* (Custom detection → Cleaning activity)
                require_once APP_ROOT . '/lib/CleaningAi.php';
                return CleaningAi::settingsOut($config);
            })(),
            'ppe_items'          => Ppe::ITEMS,
            // Pickable cameras for the per-camera checks (fleet + live + recent pushes).
            'camera_choices'     => Ppe::cameraChoices($config, (static function () use ($config): ?PDO {
                try {
                    return Database::connect($config['storage']);
                } catch (Throwable $e) {
                    return null;
                }
            })()),
            'ra_zones'           => (object) ($config['restricted']['zones'] ?? []),
            'fk_zones'           => (object) ($config['forklift']['zones'] ?? []),
            'fk_operator_window' => (int) ($config['forklift']['operator_window'] ?? 10),
            'ppe_hair_hats'      => $config['ppe']['hair_hats'] ?? ['Bonnet'],
            'cleaning_schedules' => $config['cleaning']['schedules'] ?? [],
            'behaviour'          => $config['behaviour'] ?? Behaviour::DEFAULTS,   // Workstream C
            'playback'           => Playback::publicSettings($config['playback'] ?? []),
            'strangers'          => $config['strangers'] ?? ['alert_enabled' => false],   // Movement › Strangers (stranger_* keys)
            'endpoints' => [
                // One push URL per SenseStudio feed. No {stream} placeholder —
                // SenseStudio posts the URL verbatim, so the camera is taken
                // from the payload's deviceSerial instead.
                'push_face' => $host . '/api/ingest/face?token=' . ($config['auth']['ingest_token'] ?? ''),
                'push_body' => $host . '/api/ingest/body?token=' . ($config['auth']['ingest_token'] ?? ''),
                'push'   => $host . '/api/ingest?token=' . ($config['auth']['ingest_token'] ?? ''),
                'events' => $host . '/api/events?token=' . ($config['auth']['read_token'] ?? ''),
                'feed'   => $host . '/feed.php?token=' . ($config['auth']['read_token'] ?? ''),
                'health' => $host . '/api/health',
            ],
        ]]);
    }

    // ── Forecast (prediction dashboard data) ─────────────────
    if ($route === '/forecast') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Insights.php';
        $pdo  = Database::connect($config['storage']);
        $days = max(2, min(90, (int) ($_GET['days'] ?? 14)));
        $agg  = Insights::aggregate($pdo, $days);
        $fc   = Insights::forecast($agg);
        // The Claude narrative is AI output over detection data: admin tier only.
        require_once APP_ROOT . '/lib/AiGuard.php';
        $aiP  = AiGuard::principal($pdo, $provisionAdmin());
        $llm  = ($aiP && AiGuard::atLeast($aiP, 'admin')) ? Insights::llmForecast($config, $agg, $fc) : null;
        Response::ok(['agg' => $agg, 'forecast' => $fc, 'ai' => $llm]);
    }

    // ── Reports: manual run + cron entrypoint ────────────────
    if ($route === '/report/run') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Insights.php';
        $pdo  = Database::connect($config['storage']);
        $sent = Reporter::send($config, $pdo);
        Response::json(['ok' => $sent, 'to' => $config['reports']['recipients'] ?? [],
                        'error' => $sent ? null : 'Send failed — check SMTP config / error_log'], $sent ? 200 : 502);
    }
    if ($route === '/report/incidents') {
        $requireToken($config['auth']['read_token']);
        require_once APP_ROOT . '/lib/Insights.php';
        $pdo    = Database::connect($config['storage']);
        $period = in_array($_GET['period'] ?? '', ['daily', 'weekly', 'monthly'], true) ? $_GET['period'] : 'weekly';
        $sent   = Reporter::incidents($config, $pdo, $period);
        Response::json(['ok' => $sent, 'period' => $period,
                        'error' => $sent ? null : 'Send failed — check SMTP / recipients'], $sent ? 200 : 502);
    }
    // ── Workstream A: Telegram channel, escalation workflow, condition rules ──
    //   GET|POST /notify/settings          channel + escalation + condition config  [read token; POST signed in + settings]
    //   POST     /alerts/telegram-test     send a Telegram test message             [signed in + settings]
    //   POST     /alerts/email-test        send a test email (base or given list)   [signed in + settings]
    //   POST     /escalation/run {dry_run} run the unattended-alert check now       [signed in + settings]
    //   /report/cron                       also runs the escalation check (then falls through)
    if (in_array($route, ['/notify/settings', '/alerts/telegram-test', '/alerts/email-test', '/escalation/run', '/report/cron'], true)) {
        require_once APP_ROOT . '/lib/NotifySettings.php';
        require_once APP_ROOT . '/lib/Alerting.php';
        require_once APP_ROOT . '/lib/Telegram.php';
        require_once APP_ROOT . '/lib/Escalation.php';
        $wsaIn = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: []) : [];
        $wsaNeedSettings = static function (string $what): array {
            require_once APP_ROOT . '/lib/Auth.php';
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to ' . $what . '.', 401);
            }
            if (!Auth::can('settings')) {
                Response::error('Forbidden: ' . $what . ' needs the settings permission.', 403);
            }
            return $me;
        };

        if ($route === '/report/cron') {
            $requireToken($config['auth']['provision_token']);
            try {
                Escalation::run(Database::connect($config['storage']), $config, false);
            } catch (Throwable $e) {
                error_log('[escalation] cron: ' . $e->getMessage());
            }
            // ITSM ticket SLA sweep: persist breach flags + send breach e-mails (once each).
            try {
                require_once APP_ROOT . '/lib/Tickets.php';
                (new Tickets(Database::connect($config['storage']), (string) ($config['ai']['storage_dir'] ?? (APP_ROOT . '/storage'))))->sweepBreaches();
            } catch (Throwable $e) {
                error_log('[tickets] cron sweep: ' . $e->getMessage());
            }
            // falls through to the report cron block below
        }

        if ($route === '/notify/settings') {
            $requireToken($config['auth']['read_token']);
            if ($method === 'POST') {
                $wsaNeedSettings('change notification settings');
                try {
                    NotifySettings::save($wsaIn);
                } catch (InvalidArgumentException $e) {
                    Response::error($e->getMessage(), 422);
                } catch (Throwable $e) {
                    Response::error($e->getMessage(), 500);
                }
            }
            $eff  = NotifySettings::load();
            $mail = $config['mail'] ?? [];
            $mst  = (new Mailer($mail))->status();
            $pdo  = Database::connect($config['storage']);
            Response::ok([
                'saved'    => $method === 'POST',
                'settings' => NotifySettings::publicView($eff),
                'channels' => [
                    'email' => [
                        'configured' => (string) ($mail['host'] ?? '') !== '' && (string) ($mail['username'] ?? '') !== '',
                        'enabled'    => ($config['alerts']['email_enabled'] ?? true) !== false && ($mail['enabled'] ?? true) !== false,
                        'recipients' => count($mail['to'] ?? []),
                        'ready'      => $mst === '' && ($config['alerts']['email_enabled'] ?? true) !== false,
                        'status'     => $mst === '' ? 'ready' : $mst,
                    ],
                    'telegram' => [
                        'configured' => $eff['telegram']['bot_token'] !== '',
                        'enabled'    => (bool) $eff['telegram']['enabled'],
                        'chats'      => count($eff['telegram']['chat_ids']),
                        'ready'      => Telegram::ready($eff['telegram']),
                    ],
                ],
                'stats'      => Alerting::sendStats(),
                'recent'     => Alerting::recent(15),
                'escalation' => ['last' => Escalation::lastRun($config), 'open_by_level' => Escalation::openByLevel($pdo)],
                'cameras'    => array_keys($config['poc']['cam_locations'] ?? []),
            ]);
        }

        if ($route === '/alerts/telegram-test') {
            $requireToken($config['auth']['read_token']);
            if ($method !== 'POST') {
                Response::error('POST {chat_id?}.', 405);
            }
            $wsaNeedSettings('send a Telegram test');
            $tg = NotifySettings::load()['telegram'];
            if ($tg['bot_token'] === '') {
                Response::error('No bot token saved — create a bot with @BotFather and paste its token first.', 422);
            }
            $chats = NotifySettings::chatList($wsaIn['chat_id'] ?? '') ?: $tg['chat_ids'];
            if (!$chats) {
                Response::error('No chat ID — add the bot to your group, then enter the group chat ID (e.g. -1001234567890).', 422);
            }
            $who = Telegram::whoami($tg);
            if (empty($who['ok'])) {
                Alerting::logSend('telegram', false, 'test', null, 'getMe: ' . ($who['error'] ?? ''));
                Response::error('Telegram rejected the bot token: ' . ($who['error'] ?? 'unknown error'), 502);
            }
            require_once APP_ROOT . '/lib/EmailTemplate.php';
            $esc = $config['escalation'] ?? [];
            $r = Telegram::send(['send_photo' => false] + $tg, Alerting::eventText([
                'banner' => '✅ TEST MESSAGE', 'title' => 'Kian Joo VisionAI — Telegram channel is working',
                'lead' => 'Detection alerts (severity ≥ ' . ($config['alerts']['min_severity'] ?? 'high') . ') and unattended-alert escalations'
                    . (!empty($esc['enabled']) ? ' (every ' . (int) ($esc['unattended_min'] ?? 5) . ' min, L1–L3)' : '') . ' will arrive here.',
                'time' => date('Y-m-d H:i:s'), 'url' => EmailTemplate::host() . '/',
            ]), null, $chats);
            Alerting::logSend('telegram', $r['ok'], 'test', null, $r['errors'] ? implode('; ', $r['errors']) : 'test message');
            Response::json(['ok' => $r['ok'], 'bot' => $who['username'] ?? '', 'sent' => $r['sent'], 'failed' => $r['failed'],
                            'errors' => $r['errors']], $r['ok'] ? 200 : 502);
        }

        if ($route === '/alerts/email-test') {
            $requireToken($config['auth']['read_token']);
            if ($method !== 'POST') {
                Response::error('POST {to?}.', 405);
            }
            $wsaNeedSettings('send a test email');
            // Same code path as POST /mail/test (lib/MailSettings.php).
            require_once APP_ROOT . '/lib/MailSettings.php';
            $r = MailSettings::test($config, $wsaIn['to'] ?? null, 'Settings › Notifications');
            $code = $r['code'];
            unset($r['code']);
            Response::json($r + ['error' => null], $code);
        }

        if ($route === '/escalation/run') {
            $requireToken($config['auth']['read_token']);
            if ($method !== 'POST') {
                Response::error('POST {dry_run}.', 405);
            }
            $wsaNeedSettings('run the escalation check');
            $dry = filter_var($wsaIn['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
            @set_time_limit(120);
            $res = Escalation::run(Database::connect($config['storage']), $config, $dry);
            Response::ok($res);
        }
    }

    // ── Workstream C: Line 5 behavioural analytics + detection heatmap ──
    //   GET  /behaviour/summary?from=&to=&day=&camera=&kind=&verdict=  KPIs, trend, hourly timeline, exceptions [read token]
    //   GET  /behaviour/export?report=exceptions|trend&…               CSV                                      [read token]
    //   POST /behaviour/review {id, verdict: confirmed|false_alarm, note}                                       [signed in]
    //   POST /behaviour/rescan {days}   re-derive dwell / group / cleaning-proxy events                         [signed in + settings]
    //   GET  /behaviour/heatmap?days=7|30|90&module=&sev=&pick=cam|dow&row=&hour=  incident heatmap             [read token]
    //   /report/cron                     also runs the behaviour scan (then falls through)
    if (in_array($route, ['/behaviour/summary', '/behaviour/export', '/behaviour/review', '/behaviour/rescan', '/behaviour/heatmap', '/report/cron'], true)) {
        require_once APP_ROOT . '/lib/Behaviour.php';
        $pdo   = Database::connect($config['storage']);
        $store = new EventStore($pdo, $config);
        $beh   = new Behaviour($pdo, $config, $store);

        if ($route === '/report/cron') {
            $requireToken($config['auth']['provision_token']);
            $beh->maybeScan(0);   // falls through to the report sender below
        } elseif ($route === '/behaviour/review' || $route === '/behaviour/rescan') {
            require_once APP_ROOT . '/lib/Auth.php';
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to review behaviour events.', 401);
            }
            if ($method !== 'POST') {
                Response::error('POST only.', 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
            if ($route === '/behaviour/rescan') {
                if (!Auth::can('settings')) {
                    Response::error('Forbidden: re-scanning needs the settings permission.', 403);
                }
                @set_time_limit(120);
                Response::ok(['created' => $beh->rescan((int) ($in['days'] ?? 7))]);
            }
            $ok = $beh->review((int) ($in['id'] ?? 0), (string) ($in['verdict'] ?? ''),
                trim((string) ($in['note'] ?? '')), (string) ($me['name'] ?? $me['username'] ?? 'operator'));
            $ok ? Response::ok(['reviewed' => (int) ($in['id'] ?? 0)]) : Response::error('Unknown event or verdict.', 422);
        } else {
            $requireToken($config['auth']['read_token']);
            if ($route === '/behaviour/heatmap') {
                $pick = null;
                if (in_array($_GET['pick'] ?? '', ['cam', 'dow'], true) && isset($_GET['hour'])) {
                    $pick = ['type' => (string) $_GET['pick'], 'row' => strtolower(substr(preg_replace('/[^a-z0-9_.-]+/i', '', (string) ($_GET['row'] ?? '')), 0, 64)),
                             'hour' => max(0, min(23, (int) $_GET['hour']))];
                }
                $mod = preg_replace('/[^a-z]+/', '', (string) ($_GET['module'] ?? ''));
                $sev = in_array($_GET['sev'] ?? '', ['low', 'medium', 'high', 'critical'], true) ? (string) $_GET['sev'] : '';
                Response::ok($beh->heatmap((int) ($_GET['days'] ?? 7), $mod, $sev, $pick));
            }
            $beh->maybeScan(30);
            $f = [];
            foreach (['from', 'to', 'day', 'camera', 'kind', 'verdict', 'plant'] as $k) {
                $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, 80);
            }
            $f['camera'] = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', $f['camera']));
            $f['kind']    = isset(Behaviour::KINDS[$f['kind']]) ? $f['kind'] : '';
            $f['verdict'] = isset(Behaviour::VERDICTS[$f['verdict']]) ? $f['verdict'] : '';
            if ($f['from'] === '') {
                $f['from'] = date('Y-m-d', time() - 6 * 86400);
            }
            if ($f['to'] === '') {
                $f['to'] = date('Y-m-d');
            }
            if ($route === '/behaviour/summary') {
                Response::ok($beh->summary($f) + ['cleaningPpeNote' => 'PPE during cleaning (criterion 28) is on the Cleaning Monitoring page.']);
            }
            $report = (string) ($_GET['report'] ?? 'exceptions') === 'trend' ? 'trend' : 'exceptions';
            $rows   = $beh->export($f, $report);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="behaviour-' . $report . '-' . Attendance::cleanDate($f['from'])
                . '-to-' . Attendance::cleanDate($f['to']) . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $r) {
                fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
            }
            fclose($out);
            exit;
        }
    }

    // ── Workstream D: AI performance, POC scorecard, integration API, infrastructure ──
    //   GET  /aiperf/summary?from=&to=&module=&camera=&plant=   precision / recall / F1 per module, camera, day/night [read token]
    //   GET  /aiperf/export | /aiperf/training                   metrics CSV | FP / FN retraining dataset CSV       [read token]
    //   POST /aiperf/missed {module, camera, time, note}         log a missed detection (FN)                        [signed in]
    //   POST /aiperf/missed {delete: id}                         remove one                                          [signed in, settings]
    //   POST /aiperf/verify {uuid, verdict: correct|wrong}       sampling review → incident_log review entry        [signed in]
    //   GET|POST /aiperf/thresholds                              face similarity / PPE confidence cut-offs          [read token | settings]
    //   GET|POST /poc/scorecard, GET /poc/export?sheet=, GET /poc/doc?name=                                        [read token | settings]
    //   GET  /integration[/attendance|events|persons|movement|ppe]   enterprise read API                            [integration API key]
    //   GET|POST /integration/config, POST /integration/test     key rotation, webhooks, delivery log              [settings]
    //   GET|POST /retention                                      retention days, storage estimate, purge now        [read token | settings]
    //   POST /live/nettest {stream?}                             network / stream load test                         [signed in, settings]
    //   /report/cron                                             also runs the daily retention purge (falls through)
    if ($route === '/report/cron' || in_array($seg[0] ?? '', ['aiperf', 'poc', 'integration', 'retention'], true) || $route === '/live/nettest') {
        require_once APP_ROOT . '/lib/WsdSettings.php';
        $wsdIn  = static fn (): array => json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $wsdCsv = static function (string $name, array $rows): void {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $r) {
                fputcsv($out, array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $r), ',', '"', '\\');
            }
            fclose($out);
            exit;
        };
        // Signed-in user (optionally with the settings permission).
        $wsdUser = static function (bool $settings, string $what) use ($provisionAdmin): array {
            require_once APP_ROOT . '/lib/Auth.php';
            if (($pa = $provisionAdmin()) !== null) {
                return $pa;
            }
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to ' . $what . '.', 401);
            }
            if ($settings && !Auth::can('settings')) {
                Response::error('Forbidden: ' . $what . ' needs the settings permission.', 403);
            }
            return $me;
        };
        $wsdActor = static fn (array $me): string => (string) ($me['name'] ?? $me['username'] ?? 'operator');
        $wsdDir = WsdSettings::dirOf($config);

        // Cron: daily retention purge, then fall through to the report sender.
        if ($route === '/report/cron') {
            $requireToken($config['auth']['provision_token']);
            require_once APP_ROOT . '/lib/Retention.php';
            Retention::maybeRun(Database::connect($config['storage']), $config, 6 * 3600);
        }

        // ── AI performance ──
        if (($seg[0] ?? '') === 'aiperf') {
            require_once APP_ROOT . '/lib/AiMetrics.php';
            $pdo   = Database::connect($config['storage']);
            $store = new EventStore($pdo, $config);
            $ai    = new AiMetrics($pdo, $config, $store);
            $f = [];
            foreach (['from' => 10, 'to' => 10, 'module' => 20, 'camera' => 64, 'plant' => 80] as $k => $n) {
                $f[$k] = substr(trim((string) ($_GET[$k] ?? '')), 0, $n);
            }
            $act = $seg[1] ?? '';
            if ($act === 'summary' && $method === 'GET') {
                $requireToken($config['auth']['read_token']);
                Response::ok($ai->summary($f));
            }
            if (($act === 'export' || $act === 'training') && $method === 'GET') {
                $requireToken($config['auth']['read_token']);
                $f['include_tp'] = !empty($_GET['include_tp']);
                $wsdCsv(($act === 'export' ? 'ai-performance-' : 'training-samples-') . date('Ymd'),
                    $act === 'export' ? $ai->exportRows($f) : $ai->trainingRows($f));
            }
            if ($act === 'missed' && $method === 'POST') {
                $in = $wsdIn();
                if (!empty($in['delete'])) {
                    $wsdUser(true, 'remove missed detections');
                    $ai->deleteMissed((string) $in['delete']) ? Response::ok(['deleted' => true]) : Response::error('Not found.', 404);
                }
                $me = $wsdUser(false, 'log missed detections');
                try {
                    Response::ok(['missed' => $ai->addMissed($in, $wsdActor($me))]);
                } catch (InvalidArgumentException $e) {
                    Response::error($e->getMessage(), 422);
                }
            }
            if ($act === 'verify' && $method === 'POST') {
                $me = $wsdUser(false, 'verify detections');
                $in = $wsdIn();
                $ai->verify((string) ($in['uuid'] ?? ''), (string) ($in['verdict'] ?? ''), $wsdActor($me), substr(trim((string) ($in['note'] ?? '')), 0, 300))
                    ? Response::ok(['uuid' => $in['uuid'], 'verdict' => $in['verdict']])
                    : Response::error('Unknown event or verdict (correct | wrong).', 422);
            }
            if ($act === 'thresholds') {
                if ($method === 'POST') {
                    $wsdUser(true, 'change model thresholds');
                    $in = $wsdIn();
                    $patch = array_intersect_key($in, array_flip(['face_min_similarity', 'ppe_min_conf']));
                    $s = WsdSettings::save($patch, $wsdDir);
                    Response::ok(['face_min_similarity' => $s['face_min_similarity'], 'ppe_min_conf' => $s['ppe_min_conf']]);
                }
                $requireToken($config['auth']['read_token']);
                $s = WsdSettings::of($config);
                Response::ok(['face_min_similarity' => $s['face_min_similarity'], 'ppe_min_conf' => $s['ppe_min_conf']]);
            }
            Response::error('Unknown AI performance endpoint.', 404);
        }

        // ── POC scorecard ──
        if (($seg[0] ?? '') === 'poc') {
            require_once APP_ROOT . '/lib/PocScorecard.php';
            $sc  = new PocScorecard($wsdDir);
            $act = $seg[1] ?? '';
            if ($act === 'scorecard' && $method === 'POST') {
                $me = $wsdUser(true, 'edit the POC scorecard');
                $saved = $sc->save($wsdIn(), $wsdActor($me));
                Response::ok(['saved' => true, 'computed' => $sc->compute($saved), 'updated_at' => $saved['updated_at']]);
            }
            if ($act === 'scorecard' || $act === 'export') {
                $requireToken($config['auth']['read_token']);
                $pdo   = Database::connect($config['storage']);
                $store = new EventStore($pdo, $config);
                $saved = $sc->load();
                $live  = PocScorecard::live($pdo, $config, $store, max(1, min(30, (int) ($_GET['days'] ?? 7))));
                if ($act === 'export') {
                    $sheet = in_array($_GET['sheet'] ?? '', ['criteria', 'tests'], true) ? (string) $_GET['sheet'] : 'all';
                    $wsdCsv('poc-scorecard-' . $sheet . '-' . date('Ymd'), $sc->csvRows($saved, $live, $sheet));
                }
                Response::ok([
                    'saved' => $saved, 'computed' => $sc->compute($saved), 'live' => $live,
                    'tests' => array_map(static fn ($t) => ['id' => $t[0], 'area' => $t[1], 'case' => $t[2], 'expected' => $t[3], 'criteria' => $t[4]], PocScorecard::TESTS),
                    'statuses' => PocScorecard::STATUSES, 'results' => PocScorecard::RESULTS,
                    'groups' => array_map(static fn ($k, $g) => ['key' => $k, 'label' => $g[0], 'ranges' => array_slice($g, 1)], array_keys(PocScorecard::GROUPS), PocScorecard::GROUPS),
                    'bands' => PocScorecard::BANDS,
                    'docs' => [['name' => 'testplan', 'file' => 'docs/POC_TEST_PLAN.md'], ['name' => 'architecture', 'file' => 'docs/ARCHITECTURE_AND_INFRASTRUCTURE.md'],
                               ['name' => 'integration', 'file' => 'docs/INTEGRATION_API.md']],
                ]);
            }
            if ($act === 'doc') {
                $requireToken($config['auth']['read_token']);
                $files = ['testplan' => 'POC_TEST_PLAN.md', 'architecture' => 'ARCHITECTURE_AND_INFRASTRUCTURE.md', 'integration' => 'INTEGRATION_API.md'];
                $name = (string) ($_GET['name'] ?? '');
                $path = isset($files[$name]) ? APP_ROOT . '/docs/' . $files[$name] : '';
                if ($path === '' || !is_file($path)) {
                    Response::error('Unknown document.', 404);
                }
                Response::ok(['name' => $name, 'file' => 'docs/' . $files[$name], 'markdown' => (string) file_get_contents($path)]);
            }
            Response::error('Unknown POC endpoint.', 404);
        }

        // ── Integration API ──
        if (($seg[0] ?? '') === 'integration') {
            require_once APP_ROOT . '/lib/Integration.php';
            $act  = $seg[1] ?? '';
            $host = $config['app']['url'] ?: ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            if ($act === 'config' || $act === 'test') {
                // Integration API key, webhooks: admin only — a signed-in manager / supervisor is refused.
                require_once APP_ROOT . '/lib/Auth.php';
                if ($provisionAdmin() === null && ($meI = Auth::user()) !== null && !Auth::isTopAdmin($meI)) {
                    Response::error('Only an admin can view or change the integration settings.', 403);
                }
                if ($method === 'GET') {
                    $requireToken($config['auth']['read_token']);
                    Response::ok(['settings' => WsdSettings::forUi(WsdSettings::of($config)), 'events' => WsdSettings::WEBHOOK_EVENTS,
                                  'catalogue' => Integration::catalogue($host), 'log' => Integration::readLog($config, 50)]);
                }
                $wsdUser(true, 'manage integrations');
                $in  = $wsdIn();
                $cur = WsdSettings::of($config);
                if ($act === 'test') {
                    $hook = null;
                    foreach ($cur['webhooks'] as $h) {
                        if ($h['id'] === (string) ($in['id'] ?? '')) {
                            $hook = $h;
                        }
                    }
                    if ($hook === null) {
                        Response::error('Save the webhook first, then send a test.', 404);
                    }
                    $r = Integration::send($config, $hook, 'test', ['type' => 'test', 'message' => 'Test delivery from Kian Joo VisionAI', 'event' => null], 5.0);
                    Response::json(['ok' => $r['ok'], 'code' => $r['code'], 'error' => $r['error'], 'ms' => $r['ms']], 200);
                }
                $patch = [];
                $newKey = null;
                if (!empty($in['regen_key'])) {
                    $newKey = 'kjv_' . bin2hex(random_bytes(24));
                    $patch['integration_key'] = $newKey;
                }
                if (!empty($in['revoke_key'])) {
                    $patch['integration_key'] = '';
                }
                if (isset($in['webhooks']) && is_array($in['webhooks'])) {
                    $old = [];
                    foreach ($cur['webhooks'] as $h) {
                        $old[$h['id']] = $h;
                    }
                    $list = [];
                    foreach (array_slice($in['webhooks'], 0, 10) as $h) {
                        if (!is_array($h)) {
                            continue;
                        }
                        $id  = preg_replace('/[^a-z0-9]/i', '', (string) ($h['id'] ?? '')) ?: bin2hex(random_bytes(5));
                        $prev = $old[$id] ?? null;
                        $url = trim((string) ($h['url'] ?? ''));
                        if (str_contains($url, '•') && $prev) {
                            $url = $prev['url'];
                        }
                        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL) || ($url !== '' && !preg_match('~^https?://~i', $url))) {
                            Response::error('Webhook URL must be an http(s) URL.', 422);
                        }
                        $secret = (string) ($h['secret'] ?? '');
                        if ($secret === '' || str_contains($secret, '•')) {
                            $secret = $prev['secret'] ?? bin2hex(random_bytes(16));
                        }
                        $list[] = ['id' => $id, 'url' => $url, 'secret' => $secret, 'events' => (array) ($h['events'] ?? []), 'enabled' => ($h['enabled'] ?? true) !== false];
                    }
                    $patch['webhooks'] = $list;
                }
                $s = WsdSettings::save($patch, $wsdDir);
                // The full key is returned exactly once, on rotation.
                Response::ok(['settings' => WsdSettings::forUi($s), 'new_key' => $newKey]);
            }
            if ($method !== 'GET') {
                Response::error('The integration API is read-only (GET).', 405);
            }
            if ($err = Integration::authError($config)) {
                Response::error($err[0], $err[1]);
            }
            $pdo = Database::connect($config['storage']);
            $int = new Integration($pdo, $config, new EventStore($pdo, $config));
            try {
                $out = match ($act) {
                    ''           => ['version' => Integration::VERSION, 'endpoints' => array_map(static fn ($c) => ['method' => $c[0], 'url' => $c[1], 'params' => $c[2], 'purpose' => $c[3]], Integration::catalogue($host)),
                                     'plants' => array_values($config['attendance']['plants'] ?? [])],
                    'attendance' => $int->attendance($_GET),
                    'events'     => $int->events($_GET),
                    'persons'    => $int->persons($_GET),
                    'movement'   => $int->movement($_GET),
                    'ppe'        => $int->ppe($_GET),
                    default      => null,
                };
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 422);
            }
            if ($out === null) {
                Response::error('Unknown endpoint. GET /api/integration lists them.', 404);
            }
            Response::ok($out);
        }

        // ── Data retention ──
        if (($seg[0] ?? '') === 'retention') {
            require_once APP_ROOT . '/lib/Retention.php';
            $pdo = Database::connect($config['storage']);
            if ($method === 'POST') {
                $me = $wsdUser(true, 'change data retention');
                $in = $wsdIn();
                if (isset($in['retention_days'])) {
                    $config['wsd'] = WsdSettings::save(['retention_days' => (int) $in['retention_days']], $wsdDir);
                }
                $ret = new Retention($pdo, $config);
                $purge = !empty($in['purge_now']) ? $ret->purge(!empty($in['dry_run']), $wsdActor($me)) : null;
                Response::ok(['storage' => $ret->storage(), 'purge' => $purge]);
            }
            $requireToken($config['auth']['read_token']);
            $ret = new Retention($pdo, $config);
            Response::ok(['storage' => $ret->storage(), 'due' => $ret->purge(true)]);
        }

        // ── Network / stream load test ──
        if ($route === '/live/nettest') {
            if ($method !== 'POST') {
                Response::error('POST {stream?}.', 405);
            }
            $wsdUser(true, 'run the network test');
            require_once APP_ROOT . '/lib/NetTest.php';
            @set_time_limit(90);
            $in = $wsdIn();
            $only = isset($in['stream']) && $in['stream'] !== '' ? substr((string) $in['stream'], 0, 64) : null;
            $res = (new NetTest($config, $only !== null ? 20 : 50))->run($only);
            if ($only === null) {
                @file_put_contents($wsdDir . '/nettest_last.json', json_encode(array_diff_key($res, ['thresholds' => 1]), JSON_UNESCAPED_SLASHES), LOCK_EX);
            }
            Response::ok($res);
        }
    }

    // POST /report/daily {date?, dry?, to?[], poc?}  → build (dry) or send the daily report (poc: the POC KPI report) now
    //      [provision token, or signed in + settings]
    // GET  /report/daily/pdf?kind=attendance|alerts|tickets|health&date=  → one PDF inline [read token]
    if ($route === '/report/daily' || $route === '/report/daily/pdf') {
        require_once APP_ROOT . '/lib/DailyReport.php';
        @set_time_limit(180);
        $pdo  = Database::connect($config['storage']);
        $date = (string) ($_GET['date'] ?? '');
        if ($route === '/report/daily/pdf') {
            $requireToken($config['auth']['read_token']);
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d', strtotime('-1 day'));
            $kind = (string) ($_GET['kind'] ?? '');
            $pdf  = DailyReport::pdf($config, $pdo, $kind, $date);
            if ($pdf === null) {
                Response::error('Unknown report or it could not be built.', 404);
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . DailyReport::fileName($kind, $date) . '"');
            header('Cache-Control: no-store');
            echo $pdf;
            exit;
        }
        if ($method !== 'POST') {
            Response::error('POST {date?, dry?, to?}.', 405);
        }
        require_once APP_ROOT . '/lib/Auth.php';
        if ($provisionAdmin() === null) {
            if (Auth::user() === null) {
                Response::error('Your sign-in has expired — sign out and sign in again.', 401);
            }
            if (!Auth::can('settings')) {
                Response::error('Forbidden: sending reports needs the settings permission.', 403);
            }
        }
        $in   = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $date = (string) ($in['date'] ?? '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d', strtotime('-1 day'));
        $to   = !empty($in['to']) ? Mailer::parseList($in['to'], 10) : null;
        $poc = !empty($in['poc']);   // POC KPI report (default recipients: reports.poc_recipients)
        $rep = $poc ? DailyReport::sendPoc($config, $pdo, $date, $to ?: null, !empty($in['dry']))
                    : DailyReport::send($config, $pdo, $date, $to ?: null, !empty($in['dry']));
        if (!$to) {   // sent to the configured recipients → the scheduler / catch-up won't send this day again
            DailyReport::recordManual($config, $rep, $poc);
        }
        Response::ok(['report' => $rep]);
    }

    // Camera / detection outage alert (lib/OutageMonitor.php).
    //   GET  /outage/status          state + settings                            [read / provision token]
    //   POST /outage/check {dry?}    one check now; sends only the due mail     [signed in + settings, or provision token]
    if ($route === '/outage/status' || $route === '/outage/check') {
        require_once APP_ROOT . '/lib/OutageMonitor.php';
        if ($route === '/outage/status') {
            $given = $token();
            $ok = false;
            foreach ([(string) ($config['auth']['provision_token'] ?? ''), (string) ($config['auth']['read_token'] ?? '')] as $t) {
                $ok = $ok || ($t !== '' && hash_equals($t, $given));
            }
            if (!$ok) {
                Response::error('Unauthorized: invalid or missing token.', 401);
            }
            Response::ok(['status' => OutageMonitor::status($config), 'settings' => OutageMonitor::opts($config)]);
        }
        if ($method !== 'POST') {
            Response::error('Method not allowed.', 405);
        }
        require_once APP_ROOT . '/lib/Auth.php';
        if ($provisionAdmin() === null) {
            if (Auth::user() === null) {
                Response::error('Your sign-in has expired — sign out and sign in again.', 401);
            }
            if (!Auth::can('settings')) {
                Response::error('Forbidden: needs the settings permission.', 403);
            }
        }
        session_write_close();
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
        $res = OutageMonitor::check($config, Database::connect($config['storage']), !empty($in['dry']));
        Response::ok(['result' => $res, 'status' => OutageMonitor::status($config)]);
    }

    if ($route === '/report/cron') {
        $requireToken($config['auth']['provision_token']);
        require_once APP_ROOT . '/lib/Insights.php';
        $pdo  = Database::connect($config['storage']);
        $sent = Reporter::maybeSend($config, $pdo);
        // Vision AI pull + daily report (+ catch-up); escalation / behaviour / retention ran above.
        require_once APP_ROOT . '/lib/CronJobs.php';
        $more = CronJobs::run($config, $pdo, 'report_cron', ['report', 'behaviour', 'escalation', 'retention']);
        Response::ok(['sent' => $sent] + $more);
    }

    // ── User & role management (session + `users` permission) ──
    if ($route === '/users' || strpos($route, '/users/') === 0 || $route === '/roles') {
        require_once APP_ROOT . '/lib/Auth.php';
        $paU = $provisionAdmin();   // provision token = system admin (account set-up without a browser)
        if ($paU === null && Auth::user() === null) {
            // The page can still show the cached sign-in while the server session has expired (12 h).
            Response::error('Your sign-in has expired — sign out and sign in again.', 401);
        }
        if ($paU === null && !Auth::can('users')) {
            Response::error('Forbidden: user-management permission required.', 403);
        }
        $pdo = Database::connect($config['storage']);
        Auth::ensureSeedAdmin($pdo);
        $me  = $paU !== null ? $paU + ['id' => 0] : Auth::user();
        $in  = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
        // Accounts (create / edit / password / active / delete) are configured by the admin only;
        // managers keep read access (user lists elsewhere in the app).
        if ($method === 'POST' && $route !== '/roles' && !Auth::isTopAdmin($me)) {
            Response::error('Only an admin can manage user accounts.', 403);
        }

        if ($route === '/roles') {
            if ($method === 'POST') {
                if (!Auth::isTopAdmin($me)) {
                    Response::error('Only an admin can change roles and permissions.', 403);
                }
                // {action: save|delete, name, desc?, perms?{}}
                $name = strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) ($in['name'] ?? '')));
                if ($name === '') {
                    Response::error('Role name required (a-z, 0-9, - _).', 422);
                }
                $roles = Auth::roles();
                if (($in['action'] ?? 'save') === 'delete') {
                    if ($name === 'admin') {
                        Response::error('The admin role cannot be deleted.', 422);
                    }
                    $c = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = :r');
                    $c->execute(['r' => $name]);
                    if ((int) $c->fetchColumn() > 0) {
                        Response::error('Role is assigned to users — reassign them first.', 422);
                    }
                    unset($roles[$name]);
                } else {
                    $perms = [];
                    foreach (array_keys(Auth::PERMS) as $p) {
                        $perms[$p] = !empty(($in['perms'] ?? [])[$p]);
                    }
                    $roles[$name] = ['desc' => mb_substr((string) ($in['desc'] ?? ''), 0, 160), 'perms' => $perms];
                }
                Auth::saveRoles($roles);
            }
            // GET (and post-write refresh): roles + per-role user counts
            $counts = [];
            foreach ($pdo->query('SELECT role, COUNT(*) c FROM users GROUP BY role') as $r) {
                $counts[$r['role']] = (int) $r['c'];
            }
            $out = [];
            foreach (Auth::roles() as $name => $def) {
                $out[] = ['name' => $name, 'desc' => $def['desc'], 'perms' => $def['perms'],
                          'users' => $counts[$name] ?? 0,
                          'builtin' => isset(Auth::DEFAULT_ROLES[$name])];
            }
            Response::ok(['roles' => $out, 'permLabels' => Auth::PERMS]);
        }

        // POST /users/{id} — update / delete / reset password / toggle active
        if (isset($seg[1]) && $seg[1] !== '' && $method === 'POST') {
            $uid = (int) $seg[1];
            $cur = $pdo->prepare('SELECT * FROM users WHERE id = :id');
            $cur->execute(['id' => $uid]);
            $u = $cur->fetch();
            if (!$u) {
                Response::error('User not found.', 404);
            }
            // A manager (users permission, not admin) cannot touch admin accounts or hand out admin.
            if (!Auth::isTopAdmin($me) && (in_array(strtolower((string) $u['role']), ['admin', 'superadmin'], true)
                    || in_array(strtolower((string) ($in['role'] ?? '')), ['admin', 'superadmin'], true))) {
                Response::error('Only an admin can change admin accounts or give the admin role.', 403);
            }
            if (($in['action'] ?? 'update') === 'delete') {
                if ((int) $u['id'] === (int) $me['id']) {
                    Response::error('You cannot delete your own account.', 422);
                }
                $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $uid]);
                Response::ok(['deleted' => $uid]);
            }
            $sets = [];
            $p = ['id' => $uid];
            foreach (['display_name', 'email'] as $k) {
                if (array_key_exists($k, $in)) {
                    $sets[] = "$k = :$k";
                    $p[$k] = mb_substr(trim((string) $in[$k]), 0, 150);
                }
            }
            if (!empty($in['role']) && isset(Auth::roles()[$in['role']])) {
                // Only the admin may change anyone's role (managers can still edit names, passwords, status).
                if ($in['role'] !== $u['role'] && !Auth::isTopAdmin($me)) {
                    Response::error("Only an admin can change a user's role.", 403);
                }
                if ((int) $u['id'] === (int) $me['id'] && $u['role'] === 'admin' && $in['role'] !== 'admin') {
                    Response::error('You cannot remove your own admin role.', 422);
                }
                $sets[] = 'role = :role';
                $p['role'] = $in['role'];
            }
            if (array_key_exists('active', $in)) {
                if ((int) $u['id'] === (int) $me['id'] && empty($in['active'])) {
                    Response::error('You cannot deactivate your own account.', 422);
                }
                $sets[] = 'active = :active';
                $p['active'] = !empty($in['active']) ? 1 : 0;
            }
            if (!empty($in['password'])) {
                if (strlen((string) $in['password']) < 8) {
                    Response::error('Password must be at least 8 characters.', 422);
                }
                $sets[] = 'password_hash = :ph';
                $p['ph'] = password_hash((string) $in['password'], PASSWORD_DEFAULT);
            }
            if ($sets) {
                $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($p);
            }
        }

        // POST /users — create
        if ($route === '/users' && $method === 'POST') {
            $username = strtolower(preg_replace('/[^a-z0-9._\-]/i', '', (string) ($in['username'] ?? '')));
            $password = (string) ($in['password'] ?? '');
            if ($username === '' || strlen($password) < 8) {
                Response::error('Username and a password of 8+ characters are required.', 422);
            }
            $role = isset(Auth::roles()[$in['role'] ?? '']) ? $in['role'] : 'operator';
            if (!Auth::isTopAdmin($me)) {
                $role = 'user';   // only the admin assigns roles — non-admins create employee (staff app) logins
            }
            if (!Auth::isTopAdmin($me) && in_array(strtolower((string) $role), ['admin', 'superadmin'], true)) {
                Response::error('Only an admin can create admin accounts.', 403);
            }
            try {
                $pdo->prepare('INSERT INTO users (username, display_name, email, password_hash, role, active, created_at)
                               VALUES (:u, :d, :e, :p, :r, 1, :now)')
                    ->execute(['u' => $username,
                               'd' => mb_substr(trim((string) ($in['display_name'] ?? $username)), 0, 120),
                               'e' => mb_substr(trim((string) ($in['email'] ?? '')), 0, 190),
                               'p' => password_hash($password, PASSWORD_DEFAULT), 'r' => $role,
                               'now' => date('Y-m-d H:i:s')]);
            } catch (Throwable $e) {
                Response::error('Username already exists.', 422);
            }
        }

        // GET /users (also the refresh response after any write above)
        $rows = $pdo->query('SELECT id, username, display_name, email, role, active, last_login_at, created_at
                             FROM users ORDER BY id ASC')->fetchAll();
        Response::ok(['users' => array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'username' => $r['username'], 'name' => $r['display_name'] ?: $r['username'],
            'email' => $r['email'] ?: '', 'role' => $r['role'], 'active' => (int) $r['active'] === 1,
            'lastLogin' => $r['last_login_at'] ?: '—', 'created' => $r['created_at'] ?: '',
            'isMe' => (int) $r['id'] === (int) $me['id'],
        ], $rows)]);
    }

    // ── System email (Settings › System email) — admin / superadmin ──
    //   GET  /mail/settings   effective SMTP + recipients (password never returned)
    //   POST /mail/settings   {enabled?, host?, port?, scheme?, username?, password?,
    //                          from_address?, from_name?, to?, cooldown_min?} → same shape
    //   POST /mail/test {to?} test e-mail with the effective config (shared with /alerts/email-test)
    // Overrides persist to storage/alert_settings.json (mail_* keys), merged by config.php.
    if ($route === '/mail/settings' || $route === '/mail/test') {
        require_once APP_ROOT . '/lib/AiGuard.php';
        require_once APP_ROOT . '/lib/MailSettings.php';
        // Provision token = scripted admin (e.g. pausing all e-mail without a browser session).
        $mp = AiGuard::require(Database::connect($config['storage']), $provisionAdmin());
        AiGuard::demand($mp, 'admin', 'settings');
        if (!in_array(strtolower((string) ($mp['role'] ?? '')), ['admin', 'superadmin'], true)) {
            Response::error('Only an admin can view or change the system e-mail server.', 403);
        }
        $in = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: []) : [];

        if ($route === '/mail/test') {
            if ($method !== 'POST') {
                Response::error('POST {to?}.', 405);
            }
            $r = MailSettings::test($config, $in['to'] ?? null);
            $code = $r['code'];
            unset($r['code']);
            Response::json($r, $code);
        }
        $extra = [];
        if ($method === 'POST') {
            try {
                $extra['ignored'] = MailSettings::save($in);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 422);
            } catch (Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
            $extra['saved'] = true;
            $config = require APP_ROOT . '/config/config.php';   // re-merge the fresh overlay
        } elseif ($method !== 'GET') {
            Response::error('GET or POST.', 405);
        }
        Response::ok(['settings' => MailSettings::view($config)] + $extra);
    }

    // ── Mail test (provision token): verify SMTP alerts end-to-end ──
    //   GET /mailtest?token=PROVISION[&to=a@b.com]  — `to` overrides the default list,
    //   so SMTP can be verified even when MAIL_TO / Alert Rules mail_to are empty.
    if ($route === '/mailtest') {
        $requireToken($config['auth']['provision_token']);
        require_once APP_ROOT . '/lib/Mailer.php';
        $mtTo = null;
        if (isset($_GET['to']) && trim((string) $_GET['to']) !== '') {
            $mtTo = trim((string) $_GET['to']);
            if (strlen($mtTo) > 254 || !filter_var($mtTo, FILTER_VALIDATE_EMAIL)) {
                Response::error('`to` is not a valid e-mail address.', 422);
            }
            $mtTo = [$mtTo];
        }
        $mailer = new Mailer($config['mail']);
        if (!$mailer->canSend()) {
            Response::error('Mailer not configured (MAIL_HOST / MAIL_USERNAME).', 422);
        }
        if ($mtTo === null && !$mailer->ready()) {
            Response::json(['ok' => false, 'error' => 'No default recipients (MAIL_TO / Alert Rules mail_to are empty) — pass &to=you@example.com.',
                            'log_tail' => $mailer->logTail(3)], 422);
        }
        $rcpt = $mtTo ?? ($config['mail']['to'] ?? []);
        require_once APP_ROOT . '/lib/EmailTemplate.php';
        $content = EmailTemplate::heading('Email channel is working')
            . EmailTemplate::sub('This is a test notification from the Kian Joo VisionAI — no action is required.')
            . EmailTemplate::p('Detection alerts are currently configured as follows:')
            . EmailTemplate::rows([
                ['Minimum severity', (string) ($config['alerts']['min_severity'] ?? 'high')],
                ['Always-alert modules', implode(', ', $config['alerts']['always_mods'] ?? []) ?: '—'],
                ['Intrusion armed window', (string) ($config['alerts']['intr_armed'] ?? 'always')],
                ['Email interval', (int) ($config['mail']['cooldown'] ?? 5) . ' min per camera + module'],
                ['Default recipients', implode(', ', $config['mail']['to'] ?? []) ?: '— (none)'],
                ['Ticket e-mails', ($config['escalation']['tickets_email'] ?? true) !== false ? 'on' : 'off'],
            ])
            . EmailTemplate::buttons([['Open dashboard', EmailTemplate::host() . '/', true]]);
        $sent = $mailer->send('[Kian Joo VisionAI] Test alert — email channel OK',
            EmailTemplate::shell('Email channel test — configuration summary', 'EMAIL CHANNEL TEST',
                EmailTemplate::COLORS['ok'], $content), $rcpt);
        Response::json(['ok' => $sent, 'to' => $rcpt, 'default_to' => $config['mail']['to'] ?? [],
                        'error' => $sent ? null : ('SMTP send failed — ' . ($mailer->lastError ?: 'see log_tail')),
                        'log_tail' => $mailer->logTail(3)], $sent ? 200 : 502);
    }

    // ── Live video bridge (go2rtc) ───────────────────────────
    // Registers the fleet's / manual RTSP sources on the go2rtc bridge so the
    // dashboard's <video> tiles can play them, and reports readiness.
    if (($seg[0] ?? '') === 'live') {
        require_once APP_ROOT . '/lib/LiveBridge.php';
        if ($provisionAdmin() === null) {
            $requireToken($config['auth']['read_token']);
        }
        $lb  = new LiveBridge($config['live']);
        $sub = (string) ($seg[1] ?? '');
        $in  = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST) : [];
        $needSettings = static function (string $what) use ($provisionAdmin): array {
            require_once APP_ROOT . '/lib/Auth.php';
            if (($pa = $provisionAdmin()) !== null) {
                return $pa;
            }
            $me = Auth::user();
            if ($me === null) {
                Response::error('Sign in to ' . $what . '.', 401);
            }
            if (!Auth::can('settings')) {
                Response::error('Forbidden: ' . $what . ' needs the settings permission.', 403);
            }
            return $me;
        };
        $streamName = static function ($v): string {
            $v = trim((string) (is_scalar($v) ? $v : ''));
            return preg_match('/^[a-z0-9_.-]{1,64}$/i', $v) ? $v : '';
        };

        // GET /live/status[?net=0]
        if ($sub === 'status' && $method === 'GET') {
            $net = !in_array((string) ($_GET['net'] ?? '1'), ['0', 'false', 'no'], true);
            Response::json($lb->status($config, $net));
        }

        // POST /live/sync → register missing + mismatched sources
        if ($sub === 'sync' && $method === 'POST') {
            $me = $needSettings('sync the live bridge');
            @set_time_limit(120);
            $res = $lb->sync($config, (string) ($me['name'] ?? $me['username'] ?? 'operator'));
            Response::json($res + ['status' => $lb->status($config, true)]);
        }

        // POST /live/probe {stream} → one frame through the bridge
        if ($sub === 'probe' && $method === 'POST') {
            $name = $streamName($in['stream'] ?? '');
            if ($name === '') {
                Response::error('stream is required.', 422);
            }
            if (!$lb->configured()) {
                // No go2rtc bridge: live video goes through the built-in relay, so
                // probe the camera directly — connect and wait for one keyframe.
                $src = (string) (LiveBridge::desired($config, [])[$name]['src'] ?? '');
                if (!preg_match('~^rtsp://~i', $src)) {
                    Response::ok(['stream' => $name, 'ready' => false, 'ms' => 0, 'bytes' => 0,
                                  'error' => $src === '' ? 'Unknown stream' : 'Only rtsp:// sources can be probed', 'snapshot' => null]);
                }
                require_once APP_ROOT . '/lib/RtspRelay.php';
                @set_time_limit(30);
                $t0    = microtime(true);
                $bytes = 0;
                $r     = (new RtspRelay($src))->run(function (string $au) use (&$bytes): bool {
                    $bytes = strlen($au);
                    return false;
                }, 12, 8);
                $ready = $bytes > 0;
                Response::ok(['stream' => $name, 'ready' => $ready, 'ms' => (int) round((microtime(true) - $t0) * 1000),
                              'bytes' => $bytes, 'error' => $ready ? null : (string) ($r['error'] ?? 'No video received'),
                              'snapshot' => null]);
            }
            @set_time_limit(30);
            $p = $lb->probe($name, 10);
            if ($p['ok']) {
                $dir = LiveBridge::snapDir($config);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                @file_put_contents($dir . '/' . $name . '.jpg', $p['image'], LOCK_EX);
            }
            Response::ok([
                'stream'   => $name,
                'ready'    => $p['ok'],
                'ms'       => $p['ms'],
                'bytes'    => $p['bytes'],
                'error'    => $p['error'],
                'snapshot' => $p['ok'] ? '/api/live/snapshot?stream=' . rawurlencode($name) . '&t=' . time() : null,
            ]);
        }

        // GET /live/snapshot?stream= → image/jpeg (cached ≤ 15 s, else probed)
        if ($sub === 'snapshot' && $method === 'GET') {
            $name = $streamName($_GET['stream'] ?? '');
            if ($name === '') {
                Response::error('stream is required.', 422);
            }
            $file = LiveBridge::snapDir($config) . '/' . $name . '.jpg';
            $img  = null;
            if (is_file($file) && time() - (int) filemtime($file) < 15) {
                $img = (string) file_get_contents($file);
            } elseif ($lb->configured()) {
                @set_time_limit(30);
                $p = $lb->probe($name, 10);
                if ($p['ok']) {
                    $img = (string) $p['image'];
                    if (!is_dir(dirname($file))) {
                        @mkdir(dirname($file), 0775, true);
                    }
                    @file_put_contents($file, $img, LOCK_EX);
                }
            }
            if ($img === null || $img === '') {
                Response::error('No frame available for ' . $name . '.', 404);
            }
            http_response_code(200);
            header('Content-Type: image/jpeg');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($img));
            echo $img;
            exit;
        }

        // GET /live/relay?stream= → live H.264 frames straight from the camera's
        // RTSP feed (no bridge, no transcoding), as length-prefixed records the
        // dashboard plays through Media Source Extensions. One RTSP session per
        // viewer; the connection ends after a few minutes and the player
        // reconnects, which keeps shared-hosting execution limits happy.
        // POST /live/whep?stream= (body: SDP offer) → MediaMTX WebRTC answer.
        // Only the signalling passes through here (the page is https, MediaMTX is
        // http, and the camera login stays server-side); media flows camera→browser.
        if ($sub === 'whep' && $method === 'POST') {
            $name = $streamName($_GET['stream'] ?? '');
            $w    = $name !== '' ? LiveBridge::webrtcFor($config, $name, LiveBridge::fleetRows($config, false)) : null;
            if ($w === null) {
                Response::error('No WebRTC source for this stream.', 404);
            }
            $offer = (string) file_get_contents('php://input');
            if ($offer === '' || strlen($offer) > 64 * 1024 || strpos($offer, 'v=0') !== 0) {
                Response::error('Send the SDP offer as the request body.', 422);
            }
            session_write_close();
            $ch = curl_init($w['url']);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $offer,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/sdp'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 10,
            ]);
            if ($w['user'] !== '') {
                curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
                curl_setopt($ch, CURLOPT_USERPWD, $w['user'] . ':' . $w['pass']);
            }
            $answer = curl_exec($ch);
            $code   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $cerr   = curl_error($ch);
            if (!is_string($answer) || $code !== 201) {
                $msg = is_string($answer) ? (string) (json_decode($answer, true)['error'] ?? '') : '';
                Response::error('WebRTC: ' . ($msg ?: ($code ? 'HTTP ' . $code : ($cerr ?: 'no answer'))), $code === 400 ? 415 : 502);
            }
            http_response_code(201);
            header('Content-Type: application/sdp');
            header('Cache-Control: no-store');
            echo $answer;
            exit;
        }

        if ($sub === 'relay' && $method === 'GET') {
            require_once APP_ROOT . '/lib/RtspRelay.php';
            $name = $streamName($_GET['stream'] ?? '');
            $want = $name !== '' ? (LiveBridge::desired($config, LiveBridge::fleetRows($config, false))[$name] ?? null) : null;
            $src  = is_array($want) ? (string) $want['src'] : '';
            if ($src === '' || !preg_match('~^rtsp://~i', $src)) {
                Response::error('No RTSP source for this stream.', 404);
            }
            require_once APP_ROOT . '/lib/RelayHub.php';
            @set_time_limit(0);
            @ini_set('zlib.output_compression', '0');
            @ini_set('output_buffering', '0');
            @ini_set('implicit_flush', '1');
            // Keep running after a viewer leaves: this request may be the one
            // pulling the camera for everyone else (see RelayHub).
            ignore_user_abort(true);
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            // Headers wait for the first frame, so a camera refusal can still
            // be answered as a JSON error instead of an empty 200.
            $started = false;
            $hub = new RelayHub(LiveBridge::storageDir($config), $name, $src);
            if (!$hub->hasCapacity()) {
                // Too many open streams: refuse rather than tie up every PHP
                // worker; the player falls back to camera snapshots.
                Response::error('Live relay busy — showing snapshots.', 503);
            }
            $err = $hub->serve(static function (string $rec) use (&$started): bool {
                if (connection_aborted()) {
                    return false;
                }
                if (!$started) {
                    $started = true;
                    http_response_code(200);
                    header('Content-Type: application/octet-stream');
                    header('Cache-Control: no-cache, no-store, no-transform');
                    header('X-Accel-Buffering: no');
                    header('X-LiteSpeed-Cache-Control: no-cache');
                    header('Content-Encoding: identity');
                }
                echo $rec;
                @flush();
                return !connection_aborted();
            }, max(30, min(180, (int) ($_GET['max'] ?? 75))));
            if (!$started) {
                Response::error('Live relay: ' . ($err !== '' ? $err : 'no video from camera'), 502);
            }
            exit;
        }

        // GET /live/still?stream= → the camera's current JPEG over HTTP (no
        // bridge needed). Cached ~1 s so several viewers cost one camera hit.
        if ($sub === 'still' && $method === 'GET') {
            $name = $streamName($_GET['stream'] ?? '');
            $want = $name !== '' ? (LiveBridge::desired($config, LiveBridge::fleetRows($config, false))[$name] ?? null) : null;
            $src  = is_array($want) ? (string) $want['src'] : '';
            if ($src === '' || LiveBridge::stillUrl($src) === null) {
                Response::error('No snapshot source for this stream.', 404);
            }
            $dir  = LiveBridge::snapDir($config);
            $file = $dir . '/still_' . $name . '.jpg';
            clearstatcache(true, $file);
            $img = null;
            if (is_file($file) && microtime(true) - (float) filemtime($file) < 1.0) {
                $img = (string) file_get_contents($file);
            } else {
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                // One camera fetch at a time per stream; others reuse the last frame.
                $lock = @fopen($file . '.lock', 'c');
                if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
                    $img = LiveBridge::fetchStill($src, 5);
                    if ($img !== null) {
                        @file_put_contents($file . '.tmp', $img);
                        @rename($file . '.tmp', $file);
                    }
                    flock($lock, LOCK_UN);
                }
                if ($lock) {
                    fclose($lock);
                }
                if ($img === null && is_file($file) && time() - (int) filemtime($file) < 30) {
                    $img = (string) file_get_contents($file);
                }
            }
            if ($img === null || $img === '') {
                Response::error('Camera snapshot unavailable for ' . $name . '.', 502);
            }
            http_response_code(200);
            header('Content-Type: image/jpeg');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($img));
            echo $img;
            exit;
        }

        // POST /live/source {stream, rtsp} | {stream, remove:true}
        if ($sub === 'source' && $method === 'POST') {
            $needSettings('change live sources');
            $name   = LiveBridge::label(substr((string) (is_scalar($in['stream'] ?? null) ? $in['stream'] : ''), 0, 64));
            $remove = !empty($in['remove']);
            $url    = $remove ? '' : trim((string) (is_scalar($in['rtsp'] ?? null) ? $in['rtsp'] : ''));
            if ($name === '') {
                Response::error('stream label is required (letters and digits).', 422);
            }
            if (!$remove && !LiveBridge::validSource($url)) {
                Response::error('Invalid stream source — use rtsp://user:pass@host:554/path (or another go2rtc source).', 422);
            }
            $file = APP_ROOT . '/storage/app_settings.json';
            $cur  = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $map  = LiveBridge::patchSources(is_array($cur['live_rtsp'] ?? null) ? $cur['live_rtsp'] : [], $name, $url, LiveBridge::envSources());
            $cur['live_rtsp'] = (object) $map;
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, json_encode($cur, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);

            $bridge = ['ok' => false, 'error' => 'Live bridge not configured'];
            if (!$remove && LiveBridge::isDirect($url)) {
                // HLS playlist: the browser plays it directly, nothing to register.
                $bridge = ['ok' => true, 'error' => '', 'direct' => true];
            } elseif ($lb->configured()) {
                if ($remove) {
                    // A fleet camera with the same label falls back to its own RTSP url.
                    $cfg = $config;
                    $cfg['live']['rtsp'] = LiveBridge::mergeSources(LiveBridge::envSources(), $map);
                    $want = LiveBridge::desired($cfg, LiveBridge::fleetRows($cfg, false))[$name]['src'] ?? '';
                    $bridge = $want !== '' ? $lb->register($name, $want) : $lb->remove($name);
                } else {
                    $bridge = $lb->register($name, $url);
                }
            }
            Response::ok(['saved' => true, 'stream' => $name, 'bridge' => ['ok' => $bridge['ok'], 'error' => $bridge['error'], 'direct' => !empty($bridge['direct'])]]);
        }

        Response::error('Not found: ' . $route, 404);
    }

    // ── Cameras (SenseStudio device registry) ────────────────
    if (($seg[0] ?? '') === 'cameras') {
        require_once APP_ROOT . '/lib/SenseApi.php';
        require_once APP_ROOT . '/lib/LiveBridge.php';
        $sense = new SenseApi($config['sense_api'], dirname($config['storage']['raw_log']));
        $did = (string) ($seg[1] ?? '');
        // After a successful create / update with an RTSP url: register it on the
        // go2rtc bridge under the camera's stream label. Never fails the request.
        $bridgeHook = static function (string $label, string $rtsp) use ($config): array {
            @unlink(LiveBridge::camsCacheFile($config));   // fleet changed → refresh on next feed
            $lb = new LiveBridge($config['live']);
            if (!$lb->configured()) {
                return ['ok' => false, 'name' => $label, 'error' => 'Live bridge not configured'];
            }
            if ($label === '') {
                return ['ok' => false, 'name' => '', 'error' => 'Stream label unknown — use Settings › Live Video › Register all'];
            }
            if (isset($config['live']['rtsp'][$label])) {
                return ['ok' => true, 'name' => $label, 'error' => '', 'skipped' => 'manual source overrides this camera'];
            }
            if (!LiveBridge::validSource($rtsp)) {
                return ['ok' => false, 'name' => $label, 'error' => 'Unsupported stream source'];
            }
            try {
                $r = $lb->register($label, $rtsp);
            } catch (Throwable $e) {
                $r = ['ok' => false, 'error' => $e->getMessage()];
            }
            return ['ok' => $r['ok'], 'name' => $label, 'error' => $r['error']];
        };

        // SenseStudio is pull-only: devices are created / edited in SenseStudio itself.
        if ($method === 'POST') {
            Response::error('SenseStudio is read-only from this dashboard: make this change in SenseStudio.', 403);
        }

        // POST /cameras/{did} — update a device's config via SenseStudio (§3.3.3)
        if ($did !== '' && $method === 'POST') {
            $requireToken($config['auth']['read_token']);
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
            $res = $sense->updateDevice($did, [
                'name'   => $in['name']   ?? null,
                'rtsp'   => $in['rtsp']   ?? null,
                'tag'    => $in['tag']    ?? null,
                'desc'   => $in['desc']   ?? null,
                'fps'    => $in['fps']    ?? null,
                'sts'    => $in['sts']    ?? null,
                'serial' => $in['serial'] ?? null,
            ]);
            $rtsp = trim((string) ($in['rtsp'] ?? ''));
            if (!empty($res['ok']) && $rtsp !== '') {
                // Stream label: the new serial if given, else the cached fleet row, else a fresh device list.
                $serial = trim((string) ($in['serial'] ?? ''));
                if ($serial === '') {
                    $rows = LiveBridge::fleetRows($config, false);
                    if (!array_filter($rows, static fn ($r) => ($r['did'] ?? '') === $did)) {
                        $l = $sense->listDevices(1, 100);
                        $rows = !empty($l['ok']) && is_array($l['data'] ?? null) ? LiveBridge::mapDevices($l['data'], $config['live']['rtsp'] ?? []) : [];
                    }
                    foreach ($rows as $r) {
                        if (($r['did'] ?? '') === $did) {
                            $serial = (string) ($r['serial'] ?? '');
                            break;
                        }
                    }
                }
                $label = LiveBridge::streamFor($serial, $rtsp, $config['live']['rtsp'] ?? []);
                $res['bridge'] = $bridgeHook($label, $rtsp);
            }
            Response::json($res, $res['ok'] ? 200 : 502);
        }

        // POST /cameras — onboard a camera to SenseStudio (§3.3.1)
        if ($method === 'POST') {
            $requireToken($config['auth']['read_token']);
            $in = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
            if (empty($in['rtsp']) || empty($in['name'])) {
                Response::error('name and rtsp are required.', 422);
            }
            // Serial decided here (same format SenseApi would generate) so the
            // stream label is known for the bridge registration.
            $serial = trim((string) ($in['serial'] ?? ''));
            if ($serial === '') {
                $serial = 'CAM-' . substr(md5((string) microtime(true)), 0, 6);
            }
            $res = $sense->createDevice([
                'name'   => $in['name'],
                'serial' => $serial,
                'rtsp'   => $in['rtsp'],
                'fps'    => $in['fps'] ?? '25',
                'tag'    => $in['tag'] ?? 'tm-next-series',
                'desc'   => $in['desc'] ?? null,
            ]);
            if (!empty($res['ok'])) {
                $rtsp = trim((string) $in['rtsp']);
                $res['serial'] = $serial;
                $res['bridge'] = $bridgeHook(LiveBridge::streamFor($serial, $rtsp, $config['live']['rtsp'] ?? []), $rtsp);
            }
            Response::json($res, $res['ok'] ? 200 : 502);
        }

        // GET /cameras — list SenseStudio devices
        $requireToken($config['auth']['read_token']);
        $res = $sense->listDevices(1, 100);
        Response::json($res, $res['ok'] ? 200 : 502);
    }

    Response::error('Not found: ' . $route, 404);
} catch (Throwable $e) {
    error_log('[ingest-api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $msg = $config['app']['debug'] ? $e->getMessage() : 'Internal error.';
    Response::error($msg, 500);
}
