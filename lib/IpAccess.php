<?php
/**
 * IpAccess — public-IP access control for the dashboard (Settings → Network access).
 *
 * Off by default. When a super admin switches it on:
 *   mode "blocklist"  everyone may connect except IPs / ranges on the block list
 *   mode "allowlist"  only IPs / ranges on the allow list may connect
 * A block rule always wins over an allow rule. Rules are single IPs or CIDR ranges (IPv4 / IPv6).
 *
 * Always let through (so integrations and recovery keep working):
 *   - CLI (cron workers), loopback and the server's own address
 *   - machine requests carrying the ingest / provision token or the Enterprise API key
 *     (SenseStudio push, Vision AI cron pull, scripted admin)
 *   - GET /api/health (liveness probe — no data)
 *
 * Recovery if locked out: call any API route with the provision token, set IP_ACCESS_OFF=1 in
 * the server's .env, or delete storage/ip_access.json.
 *
 * Settings live in storage/ip_access.json; blocked attempts are logged to storage/ip_access_blocked.log.
 */
declare(strict_types=1);

final class IpAccess
{
    private const FILE      = 'ip_access.json';
    private const LOG       = 'ip_access_blocked.log';
    private const LOG_MAX   = 512 * 1024;
    private const MAX_RULES = 500;

    /** Current settings with defaults. */
    public static function load(string $root): array
    {
        $f = rtrim($root, '/\\') . '/storage/' . self::FILE;
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        $d = is_array($d) ? $d : [];
        return [
            'enabled'    => !empty($d['enabled']),
            'mode'       => ($d['mode'] ?? '') === 'allowlist' ? 'allowlist' : 'blocklist',
            'rules'      => array_values(array_filter((array) ($d['rules'] ?? []), 'is_array')),
            'updated_by' => (string) ($d['updated_by'] ?? ''),
            'updated_at' => (string) ($d['updated_at'] ?? ''),
        ];
    }

    /**
     * Validates and stores new settings. Refuses a change that would lock out the person saving it
     * (unless $force — used by the provision token, which bypasses the filter anyway).
     *
     * @param array{enabled?:mixed,mode?:string,rules?:array} $in
     */
    public static function save(string $root, array $in, string $by, string $myIp, bool $force = false): array
    {
        $cur   = self::load($root);
        $rules = [];
        $seen  = [];
        foreach ((array) ($in['rules'] ?? $cur['rules']) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $ip = self::normalise((string) ($r['ip'] ?? ''));
            if ($ip === null) {
                throw new InvalidArgumentException('Not a valid IP address or CIDR range: ' . substr((string) ($r['ip'] ?? ''), 0, 60));
            }
            $act = ($r['action'] ?? '') === 'allow' ? 'allow' : 'block';
            if (isset($seen[$act . '|' . $ip])) {
                continue;
            }
            $seen[$act . '|' . $ip] = true;
            $rules[] = [
                'ip'       => $ip,
                'action'   => $act,
                'note'     => mb_substr(trim(strip_tags((string) ($r['note'] ?? ''))), 0, 120),
                'added_by' => mb_substr((string) ($r['added_by'] ?? $by), 0, 64),
                'added_at' => (string) ($r['added_at'] ?? date('c')),
            ];
        }
        if (count($rules) > self::MAX_RULES) {
            throw new InvalidArgumentException('At most ' . self::MAX_RULES . ' rules.');
        }
        $new = [
            'enabled'    => array_key_exists('enabled', $in) ? filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) : $cur['enabled'],
            'mode'       => array_key_exists('mode', $in) ? (($in['mode'] === 'allowlist') ? 'allowlist' : 'blocklist') : $cur['mode'],
            'rules'      => $rules,
            'updated_by' => $by,
            'updated_at' => date('c'),
        ];
        if (!$force && $new['enabled'] && $myIp !== '' && !self::allowed($new, $myIp)) {
            throw new InvalidArgumentException('These rules would block your own connection (' . $myIp . '). Add an allow rule for it first.');
        }
        $f = rtrim($root, '/\\') . '/storage/' . self::FILE;
        if (file_put_contents($f, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('Could not write storage/' . self::FILE);
        }
        return $new;
    }

    /** The connecting client's IP. REMOTE_ADDR only — forwarded headers are client-controlled. */
    public static function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /** True when $ip may connect under $cfg (ignores the exemptions in enforce()). */
    public static function allowed(array $cfg, string $ip): bool
    {
        if (empty($cfg['enabled'])) {
            return true;
        }
        $allowHit = false;
        foreach ((array) ($cfg['rules'] ?? []) as $r) {
            if (!self::match($ip, (string) ($r['ip'] ?? ''))) {
                continue;
            }
            if (($r['action'] ?? '') === 'block') {
                return false;
            }
            $allowHit = true;
        }
        return ($cfg['mode'] ?? 'blocklist') === 'allowlist' ? $allowHit : true;
    }

    /** Single IP or CIDR → canonical string, or null when invalid. */
    public static function normalise(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        if (strpos($s, '/') === false) {
            $b = @inet_pton($s);
            return $b === false ? null : (string) inet_ntop($b);
        }
        [$net, $bits] = explode('/', $s, 2);
        $b = @inet_pton(trim($net));
        if ($b === false || !ctype_digit(trim($bits))) {
            return null;
        }
        $bits = (int) trim($bits);
        $max  = strlen($b) * 8;
        if ($bits < 0 || $bits > $max) {
            return null;
        }
        return inet_ntop(self::mask($b, $bits)) . '/' . $bits;
    }

    /** Does $ip fall inside $rule (IP or CIDR)? */
    public static function match(string $ip, string $rule): bool
    {
        $a = @inet_pton($ip);
        if ($a === false || $rule === '') {
            return false;
        }
        if (strpos($rule, '/') === false) {
            $b = @inet_pton($rule);
            return $b !== false && $a === $b;
        }
        [$net, $bits] = explode('/', $rule, 2);
        $b = @inet_pton($net);
        if ($b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        return self::mask($a, (int) $bits) === self::mask($b, (int) $bits);
    }

    private static function mask(string $bin, int $bits): string
    {
        $out = '';
        for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
            $take = max(0, min(8, $bits - $i * 8));
            $m    = $take === 0 ? 0 : (0xFF << (8 - $take)) & 0xFF;
            $out .= chr(ord($bin[$i]) & $m);
        }
        return $out;
    }

    /** Machine / recovery traffic that is never filtered. */
    private static function exempt(array $config, string $ip): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        if ($ip === '127.0.0.1' || $ip === '::1' || ($ip !== '' && $ip === (string) ($_SERVER['SERVER_ADDR'] ?? ''))) {
            return true;
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        if (preg_match('#/api/health/?$#', $path)) {
            return true;
        }
        $given = [];
        foreach (['HTTP_X_INGEST_TOKEN', 'HTTP_X_READ_TOKEN', 'HTTP_X_API_KEY'] as $h) {
            if (!empty($_SERVER[$h])) {
                $given[] = trim((string) $_SERVER[$h]);
            }
        }
        foreach (['token', 'api_key'] as $q) {
            if (!empty($_GET[$q]) && is_string($_GET[$q])) {
                $given[] = $_GET[$q];
            }
        }
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (stripos($auth, 'Bearer ') === 0) {
            $given[] = trim(substr($auth, 7));
        }
        if (!$given) {
            return false;
        }
        // Read token deliberately not exempt — it is embedded in the dashboard page.
        $keys = [(string) ($config['auth']['ingest_token'] ?? ''), (string) ($config['auth']['provision_token'] ?? '')];
        try {
            if (class_exists('WsdSettings') || is_file(__DIR__ . '/WsdSettings.php')) {
                require_once __DIR__ . '/WsdSettings.php';
                $keys[] = (string) (WsdSettings::of($config)['integration_key'] ?? '');
            }
        } catch (Throwable $e) {
            // no integration key configured
        }
        foreach ($given as $g) {
            foreach ($keys as $k) {
                if ($k !== '' && hash_equals($k, $g)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Called at the top of every web entry point. Exits with 403 when the client is not allowed.
     * @param string $kind 'page' (HTML) or 'api' (JSON)
     */
    public static function enforce(array $config, string $kind = 'page'): void
    {
        if (class_exists('Env') && Env::bool('IP_ACCESS_OFF', false)) {
            return;   // emergency switch in .env
        }
        $root = dirname(__DIR__);
        $cfg  = self::load($root);
        if (!$cfg['enabled']) {
            return;
        }
        $ip = self::clientIp();
        if (self::allowed($cfg, $ip) || self::exempt($config, $ip)) {
            return;
        }
        self::logBlocked($root, $ip);
        http_response_code(403);
        header('Cache-Control: no-store');
        if ($kind === 'api') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Access from your network (' . $ip . ') is not allowed.']);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>Access restricted</title><body style="font-family:system-ui,sans-serif;background:#f8fafc;color:#1f2937;display:grid;place-items:center;min-height:100vh;margin:0">'
                . '<div style="max-width:420px;padding:24px;text-align:center"><h1 style="font-size:20px">Access restricted</h1>'
                . '<p>This system is not available from your network (' . htmlspecialchars($ip, ENT_QUOTES) . ').</p>'
                . '<p style="color:#6b7280;font-size:14px">Ask the system administrator to allow your IP address.</p></div></body>';
        }
        exit;
    }

    private static function logBlocked(string $root, string $ip): void
    {
        $f = $root . '/storage/' . self::LOG;
        if (is_file($f) && @filesize($f) > self::LOG_MAX) {
            @rename($f, $f . '.1');
        }
        $line = json_encode([
            't'    => date('c'),
            'ip'   => $ip,
            'path' => substr((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), 0, 120),
            'ua'   => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160),
        ], JSON_UNESCAPED_SLASHES);
        @file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Recent blocked attempts grouped by IP (newest first). */
    public static function blockedSummary(string $root, int $limit = 50): array
    {
        $f = $root . '/storage/' . self::LOG;
        if (!is_file($f)) {
            return [];
        }
        $size = (int) filesize($f);
        $fh   = @fopen($f, 'rb');
        if (!$fh) {
            return [];
        }
        if ($size > 200000) {
            fseek($fh, $size - 200000);
            fgets($fh);   // drop partial line
        }
        $by = [];
        while (($l = fgets($fh)) !== false) {
            $r = json_decode($l, true);
            if (!is_array($r) || empty($r['ip'])) {
                continue;
            }
            $k = (string) $r['ip'];
            $by[$k] = ['ip' => $k, 'count' => ($by[$k]['count'] ?? 0) + 1, 'last' => (string) ($r['t'] ?? ''),
                'path' => (string) ($r['path'] ?? ''), 'ua' => (string) ($r['ua'] ?? ''), 'first' => $by[$k]['first'] ?? (string) ($r['t'] ?? '')];
        }
        fclose($fh);
        usort($by, static fn ($a, $b) => strcmp($b['last'], $a['last']));
        return array_slice(array_values($by), 0, $limit);
    }
}
