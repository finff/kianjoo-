<?php
/**
 * Custom detection routes (lib/CustomDetect.php), included from api/index.php
 * inside its try {} (shares $route, $seg, $method, $config, $token,
 * $provisionAdmin, $requireToken). Lives in lib/ so it is never directly
 * web-reachable.
 *
 *   GET  /custom-detect/cases               cases + run stats, streams, usage, pricing_note       [settings | provision]
 *   POST /custom-detect/cases {case}        create (empty id) / update                            [settings | provision]
 *   POST /custom-detect/cases/{id}/delete                                                         [settings | provision]
 *   POST /custom-detect/cases/{id}/test {stream, image_base64?, create?}  evaluate one case now   [settings | provision]
 *   GET  /custom-detect/runs?case_id=&limit=50                                                    [settings | provision]
 *   GET  /custom-detect/due                 streams with due cases, poll_sec                      [read token | signed in]
 *   POST /custom-detect/frame?stream=       raw image/jpeg or {image_base64}, ≤ 3 MB              [read token | signed in]
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(404);
    exit;
}

if (($seg[0] ?? '') !== 'custom-detect') {
    return;   // not ours — fall through to the rest of api/index.php
}

require_once APP_ROOT . '/lib/Auth.php';
require_once APP_ROOT . '/lib/CustomDetect.php';

$cdA = (string) ($seg[1] ?? '');
$cdB = (string) ($seg[2] ?? '');
$cdC = (string) ($seg[3] ?? '');

// Image bytes from a raw image body or JSON {image_base64}. Returns [bytes, mime] or an error response.
$cdImage = static function (?string $b64 = null): ?array {
    if ($b64 === null) {
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > CustomDetect::MAX_FRAME_BYTES * 1.4) {
            Response::error('Frame too large (max 3 MB).', 413);
        }
        $raw = (string) file_get_contents('php://input');
        $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($type, 'json') || ($raw !== '' && $raw[0] === '{')) {
            $j = json_decode($raw, true);
            $b64 = is_array($j) ? (string) ($j['image_base64'] ?? '') : '';
        } else {
            $bytes = $raw;
        }
    }
    if ($b64 !== null) {
        if ($b64 === '') {
            return null;
        }
        // Plain base64 or a data: URL; whitespace / line breaks tolerated.
        $bytes = base64_decode((string) preg_replace(['#^data:[^,]*,#', '#\s+#'], '', $b64), true);
        if ($bytes === false) {
            Response::error('image_base64 is not valid base64.', 400);
        }
    }
    if (!isset($bytes) || $bytes === '') {
        return null;
    }
    if (strlen($bytes) > CustomDetect::MAX_FRAME_BYTES) {
        Response::error('Frame too large (max 3 MB).', 413);
    }
    require_once APP_ROOT . '/lib/ImageTool.php';
    $mime = ImageTool::mimeOf($bytes);
    if ($mime === null) {
        Response::error('The frame is not a JPEG / PNG / WebP image.', 415);
    }
    return [$bytes, $mime];
};

$cdKnownStream = static function (string $stream) use ($config): bool {
    return $stream !== '' && isset(LiveBridge::desired($config, LiveBridge::fleetRows($config, false))[$stream]);
};

// ── browser frame grabber: read token or any signed-in session ──
if ($cdA === 'due' || $cdA === 'frame') {
    $read = (string) ($config['auth']['read_token'] ?? '');
    $ok = ($read !== '' && hash_equals($read, $token())) || Auth::user() !== null;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();   // a frame evaluation takes seconds; never block the feed polls
    }
    if (!$ok) {
        Response::error('Unauthorized: invalid or missing token.', 401);
    }
    $cd = new CustomDetect(Database::connect($config['storage']), $config);

    if ($cdA === 'due' && $method === 'GET') {
        Response::ok(['streams' => $cd->dueStreams(), 'poll_sec' => CustomDetect::POLL_SEC]);
    }
    if ($cdA === 'frame' && $method === 'POST') {
        $stream = LiveBridge::label(substr((string) ($_GET['stream'] ?? ''), 0, 64));
        if ($stream === '') {
            Response::error('Missing ?stream=.', 400);
        }
        // Nothing due → answer before reading / decoding the frame.
        if (!$cd->due($stream)) {
            Response::ok(['ran' => [], 'next_due_in' => $cd->nextDueIn($stream)]);
        }
        $img = $cdImage();
        if ($img === null) {
            Response::error('Send the frame as image/jpeg or {"image_base64": "…"}.', 400);
        }
        @set_time_limit(90);
        @ignore_user_abort(true);
        Response::ok($cd->onFrame($stream, $img[0], $img[1], 'browser'));
    }
    Response::error('Unknown custom-detect route.', 404);
}

// ── settings routes: signed in with the settings permission, or the provision token ──
if ($provisionAdmin() === null && !Auth::can('settings')) {
    Response::error('Settings permission required.', 403);
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$cdPdo = Database::connect($config['storage']);
$cd = new CustomDetect($cdPdo, $config);
$cdBody = static function (): array {
    $j = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($j) ? $j : $_POST;
};

if ($cdA === 'cases' && $cdB === '') {
    if ($method === 'GET') {
        Response::ok([
            'cases'        => $cd->casesView(),
            'streams'      => CustomDetect::streams($config),
            'usage'        => $cd->usage(),
            'pricing'      => CustomDetect::PRICING,
            'pricing_note' => CustomDetect::PRICING_NOTE,
            'ai_ready'     => (string) (($config['ai']['claude_alert_key'] ?? '') ?: ($config['ai']['claude_key'] ?? '')) !== ''
                              && ($config['ai']['source'] ?? 'claude') !== 'off',
        ]);
    }
    if ($method === 'POST') {
        $in = $cdBody();
        $case = is_array($in['case'] ?? null) ? $in['case'] : $in;
        try {
            $saved = CustomDetect::saveCase($case, $config);
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
        Response::ok(['case' => $saved]);
    }
    Response::error('Use GET or POST.', 405);
}

if ($cdA === 'cases' && $cdB !== '' && $method === 'POST') {
    $id = preg_replace('/[^a-z0-9]/', '', strtolower($cdB)) ?? '';
    if ($cdC === 'delete') {
        Response::ok(['deleted' => CustomDetect::deleteCase($id, $config)]);
    }
    if ($cdC === 'test') {
        $case = CustomDetect::findCase($config, $id);
        if ($case === null) {
            Response::error('Unknown custom detection.', 404);
        }
        $in = $cdBody();
        $stream = LiveBridge::label(substr((string) ($in['stream'] ?? ($case['streams'][0] ?? '')), 0, 64));
        $img = !empty($in['image_base64']) ? $cdImage((string) $in['image_base64']) : null;
        // With an uploaded frame the stream only labels the run; without one we need a known camera.
        if ($stream === '' || ($img === null && !$cdKnownStream($stream))) {
            Response::error($stream === '' ? 'Pick a camera stream.' : 'Unknown camera stream.', 404);
        }
        if ($img === null && in_array($stream, LiveBridge::stillSources($config, LiveBridge::fleetRows($config, false)), true)) {
            $src = (string) (LiveBridge::desired($config, LiveBridge::fleetRows($config, false))[$stream]['src'] ?? '');
            $bytes = LiveBridge::fetchStill($src, 6);
            require_once APP_ROOT . '/lib/ImageTool.php';
            $mime = $bytes !== null ? ImageTool::mimeOf($bytes) : null;
            $img = $mime !== null ? [$bytes, $mime] : null;
        }
        if ($img === null) {
            Response::error('No frame — open the camera on the live wall and use Test from there or provide an image', 422);
        }
        @set_time_limit(90);
        $res = $cd->evaluate($stream, $img[0], $img[1], 'test', [$id], ['create' => !empty($in['create'])]);
        if (!$res['ok']) {
            Response::error((string) ($res['error'] ?? 'Evaluation failed'), 502);
        }
        $r = $res['results'][0] ?? null;
        if ($r === null) {
            Response::error('No verdict returned.', 502);
        }
        $out = ['result' => [
            'detected' => $r['detected'], 'confidence' => $r['confidence'], 'reason' => $r['reason'], 'params' => $r['params'],
            'positive' => $r['positive'] ?? false, 'model' => $res['model'] ?? null, 'ms' => $res['ms'] ?? null,
            'in_tokens' => $res['in_tokens'] ?? null, 'out_tokens' => $res['out_tokens'] ?? null,
            'cost' => round(CustomDetect::cost((string) ($res['model'] ?? ''), (int) ($res['in_tokens'] ?? 0), (int) ($res['out_tokens'] ?? 0)), 5),
        ]];
        if (!empty($r['event_id'])) {
            $out['event_id'] = $r['event_id'];
        }
        if (!empty($r['ticket_id'])) {
            $out['ticket_id'] = $r['ticket_id'];
        }
        Response::ok($out);
    }
}

if ($cdA === 'runs' && $method === 'GET') {
    $cid = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($_GET['case_id'] ?? ''))) ?: null;
    Response::ok(['runs' => $cd->runs($cid, (int) ($_GET['limit'] ?? 50))]);
}

Response::error('Unknown custom-detect route.', 404);
