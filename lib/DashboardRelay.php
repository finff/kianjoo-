<?php
/**
 * Foundry relay (External Studio relay on the KJ side): the main source of the
 * dashboard's recent detections, pulled with GET /api/v1/events?limit=50 and
 * Basic Auth. SenseStudio's HTTP push to /api/ingest keeps filling the local
 * store, which still owns triage / ticket state — a relay row with a local
 * twin (same UUID) shows the local record; relay-only rows are read-only.
 *
 * Results are cached for a few seconds (feed + overview share one pull) and a
 * failed pull is remembered briefly, so a down relay never stalls the pages:
 * callers get null and fall back to the local store.
 */

declare(strict_types=1);

require_once __DIR__ . '/EventStore.php';

final class DashboardRelay
{
    private const IMAGE_FIELDS = [
        'trigger' => 'trigger_img_url',
        'background' => 'bk_image_url',
        'match' => 'match_image_url',
    ];
    private const CACHE_OK_S   = 10;
    private const CACHE_FAIL_S = 30;

    private array $relay;
    private string $cacheFile;

    public function __construct(array $config)
    {
        $this->relay = $config['dashboard_relay'] ?? [];
        $dir = dirname((string) ($config['storage']['raw_log'] ?? (dirname(__DIR__) . '/storage/x')));
        $this->cacheFile = $dir . '/relay_events.json';
    }

    public function configured(): bool
    {
        return str_starts_with((string) ($this->relay['base'] ?? ''), 'https://')
            && ($this->relay['user'] ?? '') !== '' && ($this->relay['password'] ?? '') !== '';
    }

    /**
     * Use relay rows for the recent window and overlay local incident state by UUID.
     * A null result lets callers use their normal local query on relay failure.
     */
    public function events(EventStore $store): ?array
    {
        $rows = $this->rows();
        if ($rows === null) {
            return null;
        }
        $local = $store->findByUuids(array_keys($rows));
        $events = [];
        foreach ($rows as $uuid => $row) {
            $event = $local[$uuid] ?? $this->remoteEvent($row);
            foreach (self::IMAGE_FIELDS as $key => $column) {
                $ref = ($row[$column] ?? '') ?: ($row['images'][$key] ?? null);
                $event['images'][$key] = $this->imageUrl($ref) ?? ($event['images'][$key] ?? null);
            }
            $events[] = $event;
        }
        return $events;
    }

    /** Normalised relay rows keyed by UUID (cached), or null when the relay is unusable. */
    private function rows(): ?array
    {
        if (!$this->configured()) {
            return null;
        }
        $c = is_file($this->cacheFile) ? json_decode((string) @file_get_contents($this->cacheFile), true) : null;
        if (is_array($c) && isset($c['at'])) {
            $age = time() - (int) $c['at'];
            if (!empty($c['ok']) && $age < self::CACHE_OK_S && is_array($c['rows'] ?? null)) {
                return $c['rows'];
            }
            if (empty($c['ok']) && $age < self::CACHE_FAIL_S) {
                return null;
            }
        }
        $r = $this->request('/api/v1/events?limit=50', null, 4 * 1024 * 1024, 4);
        $rows = $r['body'] === null ? null : self::parse($r['body']);
        @file_put_contents($this->cacheFile, json_encode(['at' => time(), 'ok' => $rows !== null, 'rows' => $rows ?? []], JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $rows;
    }

    /** Relay JSON → [uuid => row with local column names]; null when it is not an event list. */
    public static function parse(string $body): ?array
    {
        $p = json_decode($body, true);
        if (!is_array($p) || (isset($p['ok']) && $p['ok'] !== true) || (isset($p['success']) && $p['success'] === false)) {
            return null;
        }
        $list = $p['events'] ?? $p['data']['list'] ?? $p['data']['records'] ?? $p['data']['events'] ?? $p['data'] ?? $p['list'] ?? $p['records'] ?? $p;
        if (!is_array($list) || ($list && array_values($list) !== $list)) {
            return null;
        }
        $out = [];
        foreach (array_slice($list, 0, 50) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row  = self::normRow($row);
            $uuid = trim((string) ($row['uuid'] ?? ''));
            if ($uuid !== '') {
                $out[$uuid] ??= $row;
            }
        }
        return ($list && !$out) ? null : $out;
    }

    /** camelCase / SenseStudio names → the local events columns (snake_case wins when both exist). */
    private static function normRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_string($k) && preg_match('/[A-Z]/', $k)) {
                $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $k));
                $row[$snake] ??= $v;
            }
        }
        $alias = [
            'uuid'            => ['trigger_event_id', 'event_id', 'id'],
            'trigger_img_url' => ['trigger_image_url', 'trigger_img', 'capture_url', 'image_url'],
            'bk_image_url'    => ['bk_img_url', 'background_image_url', 'scene_image_url'],
            'match_image_url' => ['match_img_url', 'target_image_url'],
            'received_at'     => ['created_at', 'receive_time'],
        ];
        foreach ($alias as $to => $from) {
            if (!isset($row[$to]) || $row[$to] === '' || $row[$to] === null) {
                foreach ($from as $f) {
                    if (isset($row[$f]) && is_scalar($row[$f]) && (string) $row[$f] !== '') {
                        $row[$to] = (string) $row[$f];
                        break;
                    }
                }
            }
        }
        if (empty($row['stream'])) {
            $src = (string) ($row['device_serial'] ?? $row['device_name'] ?? '');
            if ($src !== '') {
                $row['stream'] = EventStore::streamLabel($src);
            }
        }
        return $row;
    }

    private function remoteEvent(array $row): array
    {
        $event = ['uuid' => 'relay-' . hash('sha256', (string) $row['uuid']), 'relay_only' => true];
        foreach (['stream', 'device_serial', 'device_name', 'policy_name', 'policy_desc', 'assignee',
            'trigger_image_type', 'event_type', 'trigger_time', 'received_at', 'person_name',
            'person_id', 'similarity', 'feed_kind', 'alert_level', 'status'] as $key) {
            $event[$key] = is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
        }
        foreach (['attributes', 'detect', 'decoded'] as $key) {
            $event[$key] = is_array($row[$key] ?? null) ? $row[$key] : [];
        }
        $event['received_at'] = $event['received_at'] ?: $event['trigger_time'];
        return $event;
    }

    private function imageUrl($ref): ?string
    {
        if (($this->relay['password'] ?? '') === '' || !is_string($ref) || $ref === '' || strlen($ref) > 2048
            || preg_match('/[\x00-\x20\x7f]/', $ref) || str_starts_with(ltrim($ref, '/'), 'uploads/')) {
            return null;
        }
        return '/api/dashboard/image?' . http_build_query([
            'ref' => $ref,
            'sig' => $this->sign($ref),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function image(string $ref, string $sig): ?array
    {
        if ($this->imageUrl($ref) === null || !hash_equals($this->sign($ref), $sig)) {
            return null;
        }

        $body = $this->request('/external/UTILITY/files/downloadImage', [
            (($this->relay['image_field'] ?? '') ?: 'imageUrl') => $ref,
        ], 12 * 1024 * 1024, 15)['body'];
        if ($body === null) {
            return null;
        }
        if (str_starts_with(ltrim($body), '{')) {
            $data = json_decode($body, true)['data'] ?? null;
            $encoded = is_array($data) ? ($data['imageContent'] ?? null) : $data;
            $body = is_string($encoded) ? base64_decode($encoded, true) : false;
        }
        $mime = $body === false || $body === '' ? null : (@getimagesizefromstring($body)['mime'] ?? null);
        return in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'], true)
            ? ['mime' => $mime, 'bytes' => $body]
            : null;
    }

    /** Settings → "Test relay": one uncached pull, reported in plain terms. */
    public function test(): array
    {
        if (!str_starts_with((string) ($this->relay['base'] ?? ''), 'https://')) {
            return ['ok' => false, 'error' => 'Set the relay URL (https://…) first.'];
        }
        $t0 = microtime(true);
        $r  = $this->request('/api/v1/events?limit=5', null, 4 * 1024 * 1024, 10);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if ($r['body'] === null) {
            $err = $r['status'] === 401 ? ($this->configured() ? 'Relay rejected the user / password (401)' : 'Relay reachable — enter the user and password (401)')
                : ($r['status'] ? 'Relay answered HTTP ' . $r['status'] : ($r['error'] ?: 'No response'));
            return ['ok' => false, 'ms' => $ms, 'status' => $r['status'], 'error' => $err];
        }
        $rows = self::parse($r['body']);
        if ($rows === null) {
            return ['ok' => false, 'ms' => $ms, 'status' => $r['status'], 'error' => 'Relay answered, but not with a list of detections',
                    'sample' => mb_substr($r['body'], 0, 300)];
        }
        @unlink($this->cacheFile);
        $first = $rows ? reset($rows) : [];
        return ['ok' => true, 'ms' => $ms, 'status' => $r['status'], 'count' => count($rows),
                'latest' => $first ? (string) ($first['trigger_time'] ?? $first['received_at'] ?? '') : '',
                'camera' => $first ? (string) ($first['device_name'] ?? $first['stream'] ?? '') : '',
                'fields' => $first ? array_slice(array_keys($first), 0, 40) : []];
    }

    private function sign(string $ref): string
    {
        return hash_hmac('sha256', 'dashboard-image:' . $ref, (string) $this->relay['password']);
    }

    /** @return array{body:?string, status:int, error:string} body is null unless 2xx. */
    private function request(string $path, ?array $json, int $maxBytes, int $timeout): array
    {
        if (!str_starts_with((string) ($this->relay['base'] ?? ''), 'https://') || !function_exists('curl_init')) {
            return ['body' => null, 'status' => 0, 'error' => 'not configured'];
        }

        $body = '';
        $ch = curl_init(rtrim((string) $this->relay['base'], '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => (string) $this->relay['user'],
            CURLOPT_PASSWORD => (string) $this->relay['password'],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!empty($this->relay['ca_file']) && is_file((string) $this->relay['ca_file'])) {
            curl_setopt($ch, CURLOPT_CAINFO, (string) $this->relay['ca_file']);
        }
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $ok === false ? curl_error($ch) : '';
        if ($ok !== true || $status < 200 || $status >= 300) {
            error_log('[dashboard relay] ' . $path . ': ' . ($err ?: $status));
            return ['body' => null, 'status' => $status, 'error' => $err];
        }
        return ['body' => $body, 'status' => $status, 'error' => ''];
    }
}
