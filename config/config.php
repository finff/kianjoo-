<?php
/**
 * Central bootstrap: loads .env, defines paths, sets error handling.
 * Returns an associative config array.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/lib/Env.php';
require_once APP_ROOT . '/lib/LiveBridge.php';

Env::load(APP_ROOT . '/.env');

$debug = Env::bool('APP_DEBUG', false);

// Never leak errors to the HTTP client in production; always log them.
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');

date_default_timezone_set(Env::get('APP_TZ', 'Asia/Kuala_Lumpur'));

// Public base URL — set APP_URL in .env for CLI/cron contexts (no
// $_SERVER['HTTP_HOST'] there); otherwise auto-detected from the request so
// moving domains never needs a code change.
$appUrl = rtrim((string) Env::get('APP_URL', ''), '/');
if ($appUrl === '' && !empty($_SERVER['HTTP_HOST'])) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $appUrl = $scheme . '://' . $_SERVER['HTTP_HOST'];
}
if ($appUrl !== '') {
    require_once APP_ROOT . '/lib/EmailTemplate.php';
    EmailTemplate::setHost($appUrl);
}

$config = [
    'app' => [
        'name'  => Env::get('APP_NAME', 'SenseTime Ingest'),
        'env'   => Env::get('APP_ENV', 'production'),
        'debug' => $debug,
        'tz'    => Env::get('APP_TZ', 'Asia/Kuala_Lumpur'),
        'url'   => $appUrl,
    ],
    'auth' => [
        'ingest_token'    => Env::get('INGEST_TOKEN', ''),
        // If READ_TOKEN is blank, reads reuse the ingest token.
        'read_token'      => Env::get('READ_TOKEN', '') !== '' ? Env::get('READ_TOKEN') : Env::get('INGEST_TOKEN', ''),
        'provision_token' => Env::get('PROVISION_TOKEN', ''),
    ],
    'storage' => [
        // DB_CONNECTION is the Laravel-style key; DB_DRIVER kept for back-compat.
        'driver'     => Env::get('DB_CONNECTION', Env::get('DB_DRIVER', 'mysql')),
        'db_path'    => APP_ROOT . '/' . ltrim(Env::get('DB_PATH', 'storage/events.sqlite'), '/'),
        'mysql'      => [
            'host' => Env::get('DB_HOST', 'localhost'),
            'port' => (int) Env::get('DB_PORT', '3306'),
            'name' => Env::get('DB_DATABASE', ''),
            'user' => Env::get('DB_USERNAME', ''),
            'pass' => Env::get('DB_PASSWORD', ''),
        ],
        'raw_log'    => APP_ROOT . '/' . ltrim(Env::get('RAW_LOG', 'storage/events.jsonl'), '/'),
        'max_events' => (int) Env::get('MAX_EVENTS', '0'),
    ],
    'images' => [
        // Prepended to relative /images/... URLs so responses carry viewable links.
        'base' => rtrim(Env::get('SENSE_IMAGE_BASE', ''), '/'),
    ],
    'dashboard_relay' => [
        'base' => rtrim(Env::get('DASHBOARD_RELAY_BASE', 'https://175.140.166.217:8444'), '/'),
        'user' => Env::get('DASHBOARD_RELAY_USER', ''),
        'password' => Env::get('DASHBOARD_RELAY_PASSWORD', ''),
        // The relay's self-signed certificate ships in config/certs.
        'ca_file' => Env::get('DASHBOARD_RELAY_CA_FILE', '') ?: APP_ROOT . '/config/certs/foundry-relay.pem',
        'image_field' => Env::get('DASHBOARD_RELAY_IMAGE_FIELD', 'imageUrl'),
    ],
    'ai' => [
        // Weststar AI SenseTime middleware (LLM review + analytics).
        'base'    => rtrim(Env::get('WESTAR_AI_BASE', ''), '/'),
        'forward' => Env::bool('FORWARD_WESTAR_AI', false),
    ],
    'sense_api' => [
        // SenseStudio external API account (login at {base}/GUNS/mgr/login).
        'base'     => rtrim(Env::get('SENSE_API_BASE', ''), '/'),
        'account'  => Env::get('SENSE_API_ACCOUNT', ''),
        'password' => Env::get('SENSE_API_PASSWORD', ''),
    ],
    'vai' => [
        // TM Vision AI (SenseStudio v3) reached through its internet proxy — a second,
        // read-mostly connection used to pull the staff list (/api/employees/pull-group
        // ?source=vai). Separate from sense_api, which detections still come from.
        'base'     => rtrim(Env::get('VAI_API_BASE', ''), '/'),
        'account'  => Env::get('VAI_API_ACCOUNT', ''),
        'password' => Env::get('VAI_API_PASSWORD', ''),
        'ca_file'  => Env::get('VAI_API_CA_FILE', ''),
    ],
    'vai_tmone' => [
        // TM One Vision AI — detections (KianJooForklist etc.) are read from its event history.
        'base'     => rtrim(Env::get('VAI_TMONE_BASE', 'https://vai.tmone.com.my'), '/'),
        'account'  => Env::get('VAI_TMONE_ACCOUNT', ''),
        'password' => Env::get('VAI_TMONE_SECRET', ''),
    ],
    'live' => [
        // Monitored RTSP sources keyed by stream label + optional go2rtc base.
        'rtsp'         => LiveBridge::envSources(),
        // PUBLIC go2rtc base the browser loads /api/stream.mp4 from.
        'stream_base'  => rtrim(Env::get('LIVE_STREAM_BASE', ''), '/'),
        // Stream keys hidden from the Live Monitoring grid (Cameras page toggle).
        'hidden'       => [],
        // Token for a gated go2rtc bridge (appended to the player URL as ?token=).
        'stream_token' => Env::get('LIVE_STREAM_TOKEN', ''),
        // Optional internal URL for server→bridge REST calls (e.g. http://127.0.0.1:1984);
        // blank = use stream_base. Basic auth = go2rtc api.username/password.
        'api_base'     => rtrim(Env::get('LIVE_BRIDGE_API', ''), '/'),
        'api_user'     => Env::get('LIVE_BRIDGE_USER', ''),
        'api_pass'     => Env::get('LIVE_BRIDGE_PASS', ''),
        // Register fleet RTSP sources on the bridge automatically (every 5 min on fleet refresh).
        'auto_sync'    => Env::bool('LIVE_AUTO_SYNC', true),
        // MediaMTX WebRTC base (e.g. http://175.140.166.217:8889): RTSP sources on the
        // same host play over WebRTC at {base}/{rtsp path}, with the RTSP login.
        'webrtc_base'  => rtrim(Env::get('LIVE_WEBRTC_BASE', ''), '/'),
    ],
    'alerts' => [
        // Minimum incident severity that triggers an email: low|medium|high|critical|off.
        'min_severity' => strtolower(Env::get('ALERT_MIN_SEVERITY', 'high')),
        // Modules that always email regardless of severity (comma list of fire,ppe,intr,face).
        'always_mods'  => array_filter(array_map('trim', explode(',', strtolower(Env::get('ALERT_ALWAYS_MODS', 'fire'))))),
        // Intrusion armed window, e.g. "22:00-06:00" (emails only inside it), "always", or "off".
        'intr_armed'   => strtolower(trim(Env::get('INTRUSION_ARMED', 'always'))),
    ],
    'mail' => [
        'host'     => Env::get('MAIL_HOST', ''),
        'port'     => (int) Env::get('MAIL_PORT', '465'),
        'scheme'   => Env::get('MAIL_SCHEME', 'smtps'),
        'username' => Env::get('MAIL_USERNAME', ''),
        'password' => Env::get('MAIL_PASSWORD', ''),
        'from'     => Env::get('MAIL_FROM_ADDRESS', ''),
        'from_name'=> Env::get('MAIL_FROM_NAME', 'Kian Joo VisionAI'),
        'to'       => Env::get('MAIL_TO', ''),   // parsed into a validated list by MailSettings::apply()
        'cooldown' => max(1, (int) Env::get('MAIL_COOLDOWN_MIN', '5')),
        // System email switch: false = every alert / report / ticket email is a no-op.
        'enabled'  => Env::bool('MAIL_ENABLED', true),
    ],
    'forward' => [
        'firebase_base' => rtrim(Env::get('FORWARD_FIREBASE_BASE', ''), '/'),
    ],
];

// Runtime alert-settings overlay, edited from the dashboard's Alert Rules page
// (POST /api/alerts) and Settings › System email (POST /api/mail/settings) →
// storage/alert_settings.json. Overrides the .env defaults; the mail_* keys
// (host, port, scheme, username, password, from, enabled) + mail_to /
// cooldown_min are merged by MailSettings::apply() (records mail.source).
require_once APP_ROOT . '/lib/MailSettings.php';
$overlayFile = APP_ROOT . '/storage/alert_settings.json';
$o = is_file($overlayFile) ? json_decode((string) file_get_contents($overlayFile), true) : null;
$o = is_array($o) ? $o : [];
foreach (['min_severity', 'always_mods', 'intr_armed', 'mods_enabled', 'email_enabled'] as $k) {
    if (array_key_exists($k, $o)) {
        $config['alerts'][$k] = $o[$k];
    }
}
$config['mail'] = MailSettings::apply($config['mail'], $o);

// App-settings overlay, edited from the dashboard's Settings page
// (POST /api/settings → storage/app_settings.json). SenseTime API config,
// AI source (weststar-ai vs Anthropic), rotated tokens, auto-report schedule.
$appFile = APP_ROOT . '/storage/app_settings.json';
$app = is_file($appFile) ? (json_decode((string) file_get_contents($appFile), true) ?: []) : [];
if ($app) {
    if (!empty($app['sense_api_base'])) {
        $config['sense_api']['base'] = rtrim((string) $app['sense_api_base'], '/');
    }
    if (!empty($app['sense_account'])) {
        $config['sense_api']['account'] = (string) $app['sense_account'];
    }
    if (!empty($app['sense_password'])) {
        $config['sense_api']['password'] = (string) $app['sense_password'];
    }
    // Vision AI connection (Settings → Cameras & RTSP → Vision AI).
    if (!empty($app['vai_api_base'])) {
        $config['vai']['base'] = rtrim((string) $app['vai_api_base'], '/');
    }
    if (!empty($app['vai_account'])) {
        $config['vai']['account'] = (string) $app['vai_account'];
    }
    if (!empty($app['vai_password'])) {
        $config['vai']['password'] = (string) $app['vai_password'];
    }
    // TM One Vision AI (vai.tmone.com.my): where the detection policies run. Separate
    // connection (own token cache) for the event-history pull — the staff pull keeps using 'vai'.
    // Optional: which VAI scene templates to pull (ids, comma-separated); blank = every "KianJoo…" template.
    $config['vai_events']['templates'] = (string) ($app['vai_scene_templates'] ?? '');
    // Seconds either side within which a face match on the same camera names the person on a
    // PPE / forklift detection (lib/VaiEvents.php linkPeople).
    $config['vai_events']['person_window'] = max(5, min(300, (int) ($app['vai_person_window'] ?? 30)));
    // Forklift AI filter: keep a VAI forklift detection only when the AI confirms the person is on /
    // operating a forklift (lib/VaiEvents.php). On by default; vai_forklift_ai = false turns it off.
    $config['vai_events']['forklift_ai'] = !in_array($app['vai_forklift_ai'] ?? true, [false, 0, '0', 'false', 'off'], true);
    $config['vai_events']['forklift_min_conf'] = max(0.3, min(0.95, (float) ($app['vai_forklift_min_conf'] ?? 0.6)));
    // Driver PPE checked by the forklift AI filter ("Driving forklift without PPE"): vest / helmet / boots.
    $config['vai_events']['forklift_ppe'] = array_values(array_intersect(['vest', 'helmet', 'boots'],
        array_map('strval', (array) ($app['vai_forklift_ppe'] ?? ['vest', 'helmet', 'boots']))));
    // PPE AI filter: PPE items (gloves, helmet, …) for which a VAI "missing" verdict is double-checked
    // by the AI before it counts as a violation (lib/VaiEvents.php). Off for every item by default.
    $config['vai_events']['ppe_ai_items'] = array_values(array_intersect(
        ['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], array_map('strval', (array) ($app['vai_ppe_ai_items'] ?? []))));
    $config['vai_events']['ppe_min_conf'] = max(0.3, min(0.95, (float) ($app['vai_ppe_min_conf'] ?? 0.6)));
    foreach (['vai_tm_base' => 'base', 'vai_tm_account' => 'account', 'vai_tm_password' => 'password'] as $k => $f) {
        if (!empty($app[$k])) {
            $config['vai_tmone'][$f] = $f === 'base' ? rtrim((string) $app[$k], '/') : (string) $app[$k];
        }
    }
    if (!empty($app['image_base'])) {
        $config['images']['base'] = rtrim((string) $app['image_base'], '/');
    }
    // Foundry relay (Settings → Cameras & RTSP → Detection source).
    if (!empty($app['relay_base'])) {
        $config['dashboard_relay']['base'] = rtrim((string) $app['relay_base'], '/');
    }
    if (!empty($app['relay_user'])) {
        $config['dashboard_relay']['user'] = (string) $app['relay_user'];
    }
    if (!empty($app['relay_password'])) {
        $config['dashboard_relay']['password'] = (string) $app['relay_password'];
    }
    // Detection source (Settings → Cameras & RTSP → Detection source):
    //   'sense' — the SenseStudio box behind sensestudio.ngrok.io pushes to /api/ingest (original setup)
    //   'vai'   — Vision AI only: pushes from that SenseStudio are acknowledged but NOT stored;
    //             detections come from Vision AI (relay pull, or a push tagged ?src=vai).
    // The SenseStudio code path is kept — switching back to 'sense' restores it.
    $config['detection']['source'] = in_array($app['detect_source'] ?? Env::get('DETECT_SOURCE', 'sense'), ['sense', 'vai'], true)
        ? (string) ($app['detect_source'] ?? Env::get('DETECT_SOURCE', 'sense')) : 'sense';
    if (isset($app['live_stream_base'])) {
        $config['live']['stream_base'] = rtrim((string) $app['live_stream_base'], '/');
    }
    if (isset($app['live_stream_token'])) {
        $config['live']['stream_token'] = (string) $app['live_stream_token'];
    }
    if (isset($app['live_webrtc_base'])) {
        $config['live']['webrtc_base'] = rtrim((string) $app['live_webrtc_base'], '/');
    }
    if (isset($app['live_bridge_api'])) {
        $config['live']['api_base'] = rtrim((string) $app['live_bridge_api'], '/');
    }
    if (isset($app['live_api_user'])) {
        $config['live']['api_user'] = (string) $app['live_api_user'];
    }
    if (!empty($app['live_api_pass'])) {
        $config['live']['api_pass'] = (string) $app['live_api_pass'];
    }
    if (isset($app['live_auto_sync'])) {
        $config['live']['auto_sync'] = (bool) $app['live_auto_sync'];
    }
    if (isset($app['live_hidden']) && is_array($app['live_hidden'])) {
        $config['live']['hidden'] = array_values(array_filter(array_map(
            static fn ($s) => strtolower(trim((string) $s)),
            $app['live_hidden']
        )));
    }
    if (!empty($app['ingest_token'])) {
        $config['auth']['ingest_token'] = (string) $app['ingest_token'];
    }
    if (!empty($app['read_token'])) {
        $config['auth']['read_token'] = (string) $app['read_token'];
    }
}
// Manual RTSP sources: Settings › Live Video entries (label → url) merged over
// RTSP_STREAMS; a '' value hides an .env entry.
$config['live']['rtsp'] = LiveBridge::mergeSources(
    $config['live']['rtsp'],
    is_array($app['live_rtsp'] ?? null) ? $app['live_rtsp'] : []
);
// Violation playback from the customer's NVR over RTSP (Settings › Cameras &
// RTSP › Violation playback → app_settings.json "playback"); off by default.
require_once APP_ROOT . '/lib/Playback.php';
$config['playback'] = Playback::configFrom($app);
// The Vision AI proxy (175.140.166.217) serves a self-signed certificate — the
// same one the Foundry relay ships in config/certs.
if (($config['vai']['ca_file'] ?? '') === ''
    && parse_url((string) $config['vai']['base'], PHP_URL_HOST) === '175.140.166.217') {
    $config['vai']['ca_file'] = APP_ROOT . '/config/certs/foundry-relay.pem';
}
// AI layer (M8): every AI feature goes through lib/Claude.php — the old
// 'weststar' middleware path is retired ("weststar ai replace with claude").
// source: 'claude' (default) or 'off'. Legacy values 'weststar' / 'anthropic'
// saved by the old Settings page resolve to 'claude'.
$config['ai']['source'] = (($app['ai_source'] ?? Env::get('AI_SOURCE', 'claude')) === 'off') ? 'off' : 'claude';
// AI detection checks (Settings → AI): master switch for every detection feature that sends
// frames / detections to the AI (forklift PPE, cleaning, PPE per camera, custom detection,
// camera monitors, PPE-forklift pipeline). Enforced in Claude::send(). Assistant/reports unaffected.
// AI detection is removed from the product: OFF unless the server .env explicitly sets
// AI_DETECTION=1 (the old Settings switch no longer turns it on). Code is kept.
$config['ai']['detection'] = in_array(Env::get('AI_DETECTION', '0'), ['1', 'true', 'on'], true);
if (!defined('KJ_AI_DETECTION')) {
    define('KJ_AI_DETECTION', $config['ai']['detection']);
}
// Server-side only — never exposed to the browser.
$config['ai']['claude_key'] = (string) (Env::get('CLAUDE_API_KEY', '') ?: Env::get('ANTHROPIC_API_KEY', '') ?: ($app['anthropic_key'] ?? ''));
// Second key for the alert-detection review (lib/ForkliftAlert.php); falls back to the main key.
$config['ai']['claude_alert_key'] = (string) (Env::get('CLAUDE_API_KEY2', '') ?: ($app['claude_alert_key'] ?? ''));
// Auto-check body-attribute pushes that lack a helmet / vest (Settings → Forklift PPE check).
$config['ai']['forklift_alert'] = [
    'auto'     => array_key_exists('fk_alert_auto', $app) ? (bool) $app['fk_alert_auto'] : true,
    'cams'     => array_values(array_filter(array_map('trim', explode(',', (string) ($app['fk_alert_cams'] ?? ''))))),
    'rate_sec' => (int) ($app['fk_alert_rate'] ?? 300),
];
// AI-detected cleaning activity on chosen cameras (lib/CleaningAi.php; Settings keys cl_ai_*), off by default.
// Camera labels are normalised and limits clamped again in CleaningAi::opt().
$config['ai']['cleaning_ai'] = [
    'auto'     => !empty($app['cl_ai_auto']),
    'cams'     => array_values(array_filter(array_map('trim', explode(',', (string) ($app['cl_ai_cams'] ?? ''))))),
    'rate_sec' => (int) ($app['cl_ai_rate'] ?? 120),
    'min_conf' => (float) ($app['cl_ai_min_conf'] ?? 0.6),
];
$config['ai']['anthropic_key']   = $config['ai']['claude_key'];          // legacy alias (settings page reads it masked)
$config['ai']['anthropic_model'] = 'claude-sonnet-5-5';                   // informational; routing lives in Claude::ROUTES
$config['ai']['provider']        = 'claude';
// Retired Weststar AI middleware: no forwarding, no remote reviews/analytics.
$config['ai']['base']    = '';
$config['ai']['forward'] = false;
$config['ai']['agent_base'] = '';
$config['ai']['agent_id']   = '';
$config['ai']['agent_key']  = '';
// M9 PPE-forklift pipeline (lib/PpeForkliftPipeline.php).
$config['ai']['pipeline'] = [
    'enabled'        => !in_array($app['ai_pipeline_enabled'] ?? Env::get('AI_PIPELINE_ENABLED', '1'), ['0', 0, false, 'false', 'off'], true),
    'rate_sec'       => max(60, (int) ($app['ai_pipeline_rate_sec'] ?? Env::get('AI_PIPELINE_RATE_SEC', '60'))),
    'gap_sec'        => max(60, (int) ($app['ai_pipeline_gap_sec'] ?? Env::get('AI_PIPELINE_GAP_SEC', '600'))),
    'max_reviews'    => max(1, min(30, (int) ($app['ai_pipeline_max_reviews'] ?? Env::get('AI_PIPELINE_MAX_REVIEWS', '6')))),
    'max_age_sec'    => max(300, (int) Env::get('AI_PIPELINE_MAX_AGE_SEC', '1800')),
    'min_confidence' => (float) ($app['ai_pipeline_min_confidence'] ?? Env::get('AI_PIPELINE_MIN_CONFIDENCE', '0.6')),
    'zone_only'      => null,   // auto: only forklift-zone cameras when zones are configured
];
// Incident episodes (lib/IncidentGroups.php): repeated detections of the same
// violation (module/policy + camera + person) with gaps ≤ merge_gap_min collapse
// into one incident — one row, one alert. Settings → Tickets & SLA.
$config['incidents'] = [
    'merge_gap_min' => max(1, min(120, (int) ($app['incident_merge_gap_min'] ?? 10))),
];
// "Needs review" queue (lib/ReviewQueue.php): a Claude violation with confidence in
// [floor, ai.pipeline.min_confidence) waits for a supervisor instead of being dropped;
// score_below > 0 also queues a new detection episode whose own detection score
// (person confidence / face similarity) is below it. 0 = off.
$config['review'] = [
    'enabled'     => !in_array($app['review_enabled'] ?? true, ['0', 0, false, 'false', 'off'], true),
    'floor'       => max(0.0, min(1.0, (float) ($app['review_floor'] ?? 0.35))),
    'score_below' => max(0.0, min(1.0, (float) ($app['review_score_below'] ?? 0))),
];
$config['ai']['storage_dir'] = APP_ROOT . '/storage';
// VisionAI camera monitors (lib/MonitorScanner.php): env MONITOR_* defaults,
// app_settings monitor_settings (global scan settings) + cam_monitors (per camera) override.
require_once APP_ROOT . '/lib/Monitors.php';
$config['monitor'] = Monitors::configFrom($app);
// Custom detection cases (Settings → Custom detection; lib/CustomDetect.php), app_settings custom_detections.
require_once APP_ROOT . '/lib/CustomDetect.php';
$config['custom_detect'] = CustomDetect::configFrom($app);
$config['ai']['gemini_key']   = '';   // retired provider (Claude only)
$config['ai']['gemini_model'] = '';
$config['ai']['openai_key']   = '';   // retired provider (Claude only)
$config['ai']['openai_model'] = '';
// Notification routing (escalation-matrix targets), Settings-page managed.
// Each accepts a comma list; empty falls back to the base MAIL_TO recipients.
// Comma / semicolon / whitespace separated, validated + deduped (Mailer::parseList).
$emails = static fn ($v): array => Mailer::parseList($v, 30);
$config['routing'] = [
    'tmforce'    => $emails($app['email_tmforce'] ?? Env::get('EMAIL_TMFORCE', '')),
    'soc'        => $emails($app['email_soc'] ?? Env::get('EMAIL_SOC', '')),
    'supervisor' => $emails($app['email_supervisor'] ?? Env::get('EMAIL_SUPERVISOR', '')),
    'admin'      => $emails($app['email_admin'] ?? Env::get('EMAIL_ADMIN', '')),
];

// POC (Kian Joo Vision AI): camera stream → named camera point, the agreed
// location list, and the inactivity interval after which a person's last
// detection is shown as "latest known location" instead of on-site. Managed
// from Settings → POC Camera Points (stored in app_settings.json).
$camLoc = [];
foreach ((is_array($app['cam_locations'] ?? null) ? $app['cam_locations'] : []) as $k => $v) {
    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
    $v = substr(trim((string) $v), 0, 64);
    if ($k !== '' && $v !== '') {
        $camLoc[$k] = $v;
    }
}
// Camera points = the cameras that actually stream (Settings → Live Video).
// Each live camera is its own point (its mapped location, else its device
// name) and is linked to it automatically, so cleaning / PPE / attendance can
// match its detections. With no live cameras the original POC points apply.
$pocLocations = [
    'Plant 1 Guard Post', 'Plant 2 Guard Post', 'Lobby Entrance',
    '8 Color Entrance', 'Conventional Entrance', 'Line 5', 'Waste Area — Spot 9',
];
$liveCams = array_map('strval', array_keys($config['live']['rtsp'] ?? []));
if ($liveCams) {
    $names = [];
    foreach (LiveBridge::fleetRows($config, false) as $r) {
        $k = strtolower((string) ($r['stream'] ?? ''));
        if ($k !== '' && trim((string) ($r['name'] ?? '')) !== '') {
            $names[$k] = trim((string) $r['name']);
        }
    }
    $pocLocations = [];
    foreach ($liveCams as $k) {
        $lk = strtolower($k);
        if (!isset($camLoc[$lk]) || $camLoc[$lk] === '') {
            $camLoc[$lk] = $names[$lk] ?? strtoupper($k);
        }
        $pocLocations[] = $camLoc[$lk];
    }
    $pocLocations = array_values(array_unique($pocLocations));
}
$config['poc'] = [
    'cam_locations'  => $camLoc,
    'inactivity_min' => max(5, min(720, (int) ($app['poc_inactivity_min'] ?? 45))),
    'locations'      => $pocLocations,
];

// Attendance rules (Settings → Attendance, stored in app_settings.json).
// Official attendance is computed from detections at clock cameras under
// these shift rules — not from every camera sighting.
$attList = static function ($v, array $def, int $max = 40): array {
    $v = is_array($v) ? $v : [];
    $v = array_values(array_unique(array_filter(array_map(
        static fn ($s) => substr(trim((string) $s), 0, 80), $v))));
    return $v ? array_slice($v, 0, $max) : $def;
};
// Overtime capture rules (lib/Overtime.php): global defaults (ot_* keys) + per-shift overrides.
require_once APP_ROOT . '/lib/Overtime.php';
$attShifts = [];
foreach ((is_array($app['att_shifts'] ?? null) ? $app['att_shifts'] : []) as $s) {
    $id = strtolower(preg_replace('/[^a-z0-9_-]+/i', '', (string) ($s['id'] ?? '')));
    if ($id === '' || !preg_match('/^\d{2}:\d{2}$/', (string) ($s['start'] ?? ''))
        || !preg_match('/^\d{2}:\d{2}$/', (string) ($s['end'] ?? ''))) {
        continue;
    }
    $days = array_values(array_unique(array_filter(array_map('intval', (array) ($s['days'] ?? [])),
        static fn ($d) => $d >= 1 && $d <= 7)));
    sort($days);
    $attShifts[] = [
        'id'           => substr($id, 0, 40),
        'name'         => substr(trim((string) ($s['name'] ?? $id)), 0, 40) ?: $id,
        'start'        => (string) $s['start'],
        'end'          => (string) $s['end'],
        'grace'        => max(0, min(240, (int) ($s['grace'] ?? 10))),
        'absent_after' => max(15, min(720, (int) ($s['absent_after'] ?? 120))),
        'days'         => $days ?: [1, 2, 3, 4, 5],
        'ot'           => Overtime::shiftOt($s['ot'] ?? null),   // per-shift OT overrides (blank = default)
    ];
}
$roles = [];
foreach ((is_array($app['att_cam_roles'] ?? null) ? $app['att_cam_roles'] : []) as $k => $v) {
    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
    if ($k !== '' && in_array($v, ['clock_in', 'clock_out', 'both', 'movement'], true)) {
        $roles[$k] = $v;
    }
}
$locPlants = [];
foreach ((is_array($app['att_loc_plants'] ?? null) ? $app['att_loc_plants'] : []) as $k => $v) {
    $k = substr(trim((string) $k), 0, 64);
    $v = substr(trim((string) $v), 0, 80);
    if ($k !== '' && $v !== '') {
        $locPlants[$k] = $v;
    }
}
$config['attendance'] = [
    'plants'       => $attList($app['att_plants'] ?? null, ['Plant 1', 'Plant 2']),
    'departments'  => $attList($app['att_departments'] ?? null, ['Production', 'Warehouse', 'Quality', 'Maintenance', 'Admin']),
    'shifts'       => $attShifts ?: [[
        'id' => 'day', 'name' => 'Day shift', 'start' => '08:00', 'end' => '18:00',
        'grace' => 10, 'absent_after' => 120, 'days' => [1, 2, 3, 4, 5], 'ot' => [],
    ]],
    'ot'           => Overtime::configFrom($app),   // OT defaults: min 30 · round 15 · cap 6 h · rest day full · early off
    'cam_roles'    => $roles,          // stream key → clock_in | clock_out | both | movement
    'loc_plants'   => $locPlants,      // location name → plant
    'kiosk_clock'  => ($app['att_kiosk_clock'] ?? true) !== false,
    'dedupe_s'     => 60,
    'ss_group_prefix' => 'Kian Joo',
    // Every employee pushed from the dashboard goes into this SenseStudio
    // person group (88 = "Kianjoo"). Empty = old per-plant groups.
    'ss_group_id'     => (string) Env::get('SENSE_PERSON_GROUP_ID', '88'),
    // SenseStudio person group the staff list is pulled from (/api/employees/pull-group).
    'ss_pull_group_id' => (string) Env::get('SENSE_PULL_GROUP_ID', '30006'),
    // Vision AI person group the staff list is pulled from (?source=vai; 30006 = "Kianjoo").
    'vai_pull_group_id' => (string) Env::get('VAI_PULL_GROUP_ID', '30006'),
];

// PPE area rules (Settings → PPE Area Rules): camera point → required PPE.
// Defaults are the POC requirements for Line 5 and Waste Area Spot 9.
$ppeRules = [];
if (is_array($app['ppe_rules'] ?? null)) {
    foreach ($app['ppe_rules'] as $loc => $items) {
        $loc   = substr(trim((string) $loc), 0, 64);
        $items = array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) $items));
        if ($loc !== '' && $items) {
            $ppeRules[$loc] = $items;
        }
    }
} else {
    $ppeRules = ['Line 5' => ['gloves', 'goggles'], 'Waste Area — Spot 9' => ['helmet', 'vest']];
}
$config['ppe'] = ['rules' => $ppeRules];
// Workstream B: HatsType values that count as hair covered for the hair-net
// proxy (Settings → PPE Area Rules). Default: Bonnet.
$hairHats = array_values(array_filter(array_map(static fn ($v) => substr(trim((string) $v), 0, 40),
    is_array($app['ppe_hair_hats'] ?? null) ? $app['ppe_hair_hats'] : ['Bonnet'])));
$config['ppe']['hair_hats'] = $hairHats ?: ['Bonnet'];
// Per-camera PPE compliance (Settings → Custom detection → PPE compliance),
// app_settings ppe_cams: {stream label → {on, items[], ai}}. `ai` = Claude
// vision check when SenseStudio sends no usable PPE attribute (lib/PpeAiCheck.php),
// at most one per camera every ppe_ai_rate seconds (default 300).
$ppeCams = [];
foreach ((is_array($app['ppe_cams'] ?? null) ? $app['ppe_cams'] : []) as $k => $c) {
    $k = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', substr((string) $k, 0, 64)));
    if ($k === '' || !is_array($c)) {
        continue;
    }
    $ppeCams[$k] = [
        'on'    => !empty($c['on']),
        'items' => array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) ($c['items'] ?? []))),
        'ai'    => !empty($c['ai']),
    ];
}
$config['ppe']['cams']    = $ppeCams;
$config['ppe']['ai_rate'] = max(30, (int) ($app['ppe_ai_rate'] ?? 300));
// A SenseStudio camera is pushed as its serial ("cam01") but streams live under
// its bridge label ("hcpkjcam1"): both keys name the same camera for PPE rules.
$ppeAlias = [];
foreach (LiveBridge::fleetRows($config, false) as $r) {
    $ser = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) ($r['serial'] ?? '')));
    $liv = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) ($r['stream'] ?? '')));
    if ($ser !== '' && $liv !== '' && $ser !== $liv) {
        $ppeAlias[$ser] = $liv;
        $ppeAlias[$liv] = $ser;
    }
}
$config['ppe']['aliases'] = $ppeAlias;
// Per-camera detection switches (Settings → Cameras & RTSP → Detections per camera):
// {camKey → {face, ppe, forklift, behaviour, intr, fire, cleaning}}, absent = on. lib/CamDetect.php.
require_once APP_ROOT . '/lib/CamDetect.php';
$config['cam_detect'] = CamDetect::sanitize($app['cam_detect'] ?? []);

// Restricted zones (Settings → Restricted Zones): camera stream key → zone
// name, restricted hours ("always" or "HH:MM-HH:MM") and the staff IDs /
// departments allowed in. Boundaries themselves are drawn in SenseStudio.
$raZones = [];
foreach ((is_array($app['ra_zones'] ?? null) ? $app['ra_zones'] : []) as $k => $z) {
    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
    if ($k === '' || !is_array($z)) {
        continue;
    }
    $hours = strtolower(trim((string) ($z['hours'] ?? 'always')));
    $raZones[$k] = [
        'enabled' => !empty($z['enabled']),
        'name'    => substr(trim((string) ($z['name'] ?? '')), 0, 80) ?: strtoupper($k),
        'hours'   => preg_match('/^\d{1,2}:\d{2}\s*-\s*\d{1,2}:\d{2}$/', $hours) ? $hours : 'always',
        'staff'   => array_values(array_filter(array_map(static fn ($s) => substr(trim((string) $s), 0, 64), (array) ($z['staff'] ?? [])))),
        'depts'   => array_values(array_filter(array_map(static fn ($s) => substr(trim((string) $s), 0, 80), (array) ($z['depts'] ?? [])))),
    ];
}
$config['restricted'] = ['zones' => $raZones];

// Forklift zones (Settings → Forklift Zones): camera stream key → zone name,
// rule ("prohibited" = no forklifts inside the hours, "restricted" = forklifts
// only allowed outside the hours) and hours ("always" or "HH:MM-HH:MM").
$fkZones = [];
foreach ((is_array($app['fk_zones'] ?? null) ? $app['fk_zones'] : []) as $k => $z) {
    $k = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '', substr(trim((string) $k), 0, 64)));
    if ($k === '' || !is_array($z)) {
        continue;
    }
    $hours = strtolower(trim((string) ($z['hours'] ?? 'always')));
    $fkZones[$k] = [
        'enabled' => !empty($z['enabled']),
        'name'    => substr(trim((string) ($z['name'] ?? '')), 0, 80) ?: strtoupper($k),
        'rule'    => in_array($z['rule'] ?? '', ['prohibited', 'restricted', 'forklift_only'], true) ? (string) $z['rule'] : 'prohibited',
        'hours'   => preg_match('/^\d{1,2}:\d{2}\s*-\s*\d{1,2}:\d{2}$/', $hours) ? $hours : 'always',
        'note'    => substr(trim((string) ($z['note'] ?? '')), 0, 200),
        // Workstream B: PPE the forklift operator / nearby crew must wear.
        'op_ppe'  => array_key_exists('op_ppe', $z)
            ? array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) $z['op_ppe']))
            : ['helmet', 'vest'],
    ];
}
$config['forklift'] = ['zones' => $fkZones,
    // Workstream B: ±seconds around a forklift detection in which a person on the same camera is its operator / crew.
    'operator_window' => max(2, min(120, (int) ($app['fk_operator_window'] ?? 10)))];

// Cleaning schedules (Cleaning Activity page): when cleaning is expected at
// an area and the PPE required during it. A schedule is a time window, not
// proof that cleaning happened — see lib/Cleaning.php.
$clean = [];
foreach ((is_array($app['cleaning_schedules'] ?? null) ? $app['cleaning_schedules'] : []) as $s) {
    if (!is_array($s)) {
        continue;
    }
    $id = substr(strtolower(preg_replace('/[^a-z0-9_-]+/i', '', (string) ($s['id'] ?? ''))), 0, 40);
    if ($id === '' || trim((string) ($s['location'] ?? '')) === ''
        || !preg_match('/^\d{2}:\d{2}$/', (string) ($s['start'] ?? '')) || !preg_match('/^\d{2}:\d{2}$/', (string) ($s['end'] ?? ''))) {
        continue;
    }
    $days  = array_values(array_unique(array_filter(array_map('intval', (array) ($s['days'] ?? [])), static fn ($d) => $d >= 1 && $d <= 7)));
    $dates = array_values(array_filter((array) ($s['dates'] ?? []), static fn ($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)));
    $items = array_values(array_intersect(['helmet', 'vest', 'goggles', 'gloves', 'boots', 'hairnet', 'ear'], (array) ($s['items'] ?? [])));
    sort($days);
    $clean[] = [
        'id'       => $id,
        'name'     => substr(trim((string) ($s['name'] ?? '')), 0, 80) ?: 'Cleaning',
        'location' => substr(trim((string) $s['location']), 0, 64),
        'start'    => (string) $s['start'],
        'end'      => (string) $s['end'],
        'days'     => $days,
        'dates'    => $dates,
        'items'    => $items ?: ['gloves'],
        'enabled'  => ($s['enabled'] ?? true) !== false,
    ];
}
$config['cleaning'] = ['schedules' => $clean];

// Workstream C — behaviour analytics (Settings → Behaviour Rules, keys beh_*):
// monitored cameras / locations (default: the "Line 5" camera point), group
// size + dwell for chit-chat, idle threshold, presence gap, cleaning PPE proxy.
require_once dirname(__DIR__) . '/lib/Behaviour.php';
$config['behaviour'] = Behaviour::configFrom($app);

// Stranger movement (Movement › Strangers, keys stranger_*): optional alert when
// an unregistered face is seen in a restricted zone or on ≥ N cameras within
// M minutes (default OFF), one alert per stranger per episode.
require_once dirname(__DIR__) . '/lib/Strangers.php';
$config['strangers'] = Strangers::configFrom($app);

// Auto reports: off | daily | weekly | monthly | yearly, sent at `hour` (0-23).
$config['reports'] = [
    'frequency'  => in_array($app['report_frequency'] ?? '', ['off', 'daily', 'weekly', 'monthly', 'yearly'], true)
        ? $app['report_frequency'] : 'off',
    'hour'       => max(0, min(23, (int) ($app['report_hour'] ?? 8))),
    'recipients' => Mailer::parseList($app['report_recipients'] ?? [], 30) ?: ($config['mail']['to'] ?? []),
    // POC KPI report (lib/DailyReport.php sendPoc): a separate e-mail in the same daily run,
    // ONLY to these addresses (app setting poc_report_recipients, default azri).
    'poc_recipients' => Mailer::parseList($app['poc_report_recipients'] ?? [], 10) ?: ['azri@weststar-engineering.com'],
    'poc_enabled'    => !in_array($app['poc_report_enabled'] ?? true, [false, 0, '0', 'false', 'off'], true),
    // Daily report (lib/DailyReport.php): previous day's attendance / alerts / tickets / server
    // health as 4 PDFs + attendance CSV + summary, e-mailed to the recipients above. On by default, 08:00.
    'daily_enabled' => !in_array($app['daily_report_enabled'] ?? true, [false, 0, '0', 'false', 'off'], true),
    'daily_hour'    => max(0, min(23, (int) ($app['daily_report_hour'] ?? 8))),
];

// Camera / detection outage alert (lib/OutageMonitor.php, Settings → Alert rules, outage_* keys):
// e-mail when no detection arrived for N hours or every camera is offline for M minutes.
$config['outage'] = [
    'enabled'         => !in_array($app['outage_enabled'] ?? true, [false, 0, '0', 'false', 'off'], true),
    'recipients'      => Mailer::parseList($app['outage_recipients'] ?? [], 20) ?: ['azri@weststar-engineering.com', 'Teojs@kianjoocan.com.my'],
    'no_detect_hours' => max(0.5, min(72.0, (float) ($app['outage_no_detect_hours'] ?? 2))),
    'offline_minutes' => max(1, min(1440, (int) ($app['outage_offline_minutes'] ?? 10))),
    'remind_hours'    => max(0.0, min(168.0, (float) ($app['outage_remind_hours'] ?? 6))),
];

// Workstream A: Telegram channel, unattended-alert escalation workflow and
// predefined alert conditions (Settings → Notifications / Alert Rules →
// storage/notify_settings.json, .env TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID).
require_once APP_ROOT . '/lib/NotifySettings.php';
$__wsa = NotifySettings::load(APP_ROOT . '/storage/notify_settings.json');
$config['telegram']             = $__wsa['telegram'];
$config['escalation']           = $__wsa['escalation'];
$config['alerts']['conditions'] = $__wsa['conditions'];
unset($__wsa);

// Workstream D: AI thresholds, integration API / webhooks and data retention
// (Settings → Models / Integrations / Data Retention → storage/wsd_settings.json).
require_once APP_ROOT . '/lib/WsdSettings.php';
$config['wsd'] = WsdSettings::load(APP_ROOT . '/storage');

return $config;
