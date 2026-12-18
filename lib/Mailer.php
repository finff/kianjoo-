<?php
/**
 * Minimal SMTPS mailer (no Composer). Speaks SMTP over an implicit-TLS socket
 * (port 465) with AUTH LOGIN — enough for cPanel mail. Best-effort: failures
 * are logged, never fatal to the ingest path.
 *
 *   canSend()  SMTP host + username set — enough for send() with explicit recipients
 *   enabled()  system email switch (cfg.enabled, Settings › System email); false
 *              turns every send() into a logged no-op
 *   ready()    canSend() AND enabled() AND a non-empty default recipient list
 *              (cfg.to) — for callers that rely on the default list
 *   status()   '' when ready, else why not (disabled / not configured / no recipients configured)
 *   parseList() comma / semicolon / whitespace separated string or array → valid, deduped e-mails
 *
 * Schemes: smtps (implicit TLS, 465), starttls|tls (587), smtp (plain).
 * A rejected RCPT is logged and skipped; the send fails only when no
 * recipient was accepted ($rejected lists the refused ones).
 *
 * Every send() appends one line to storage/mail.log (or cfg.log):
 *   ts \t ok|fail \t subject \t recipients \t reason
 * The password is never logged. The file rotates to mail.log.1 past ~500 KB.
 * deliver() is the SMTP transport — tests subclass Mailer and override it.
 *
 * Attachments: send($subject, $html, $to, [['name'=>..., 'bytes'=>..., 'mime'=>...], ...])
 * turns the message into multipart/mixed (HTML part + base64 attachments, see
 * mimeBody()). Without attachments the message is byte-for-byte what it was.
 * The attachments ride in $this->attachments so deliver()'s signature (and any
 * test subclass overriding it) stays unchanged.
 */

declare(strict_types=1);

class Mailer
{
    public const LOG_MAX_BYTES = 512000;

    protected array $cfg;
    /** Reason of the last failed send ('' after a success). */
    public string $lastError = '';
    /** Recipients refused at RCPT TO by the last send (partial delivery). */
    public array $rejected = [];
    /** Attachments of the send() in progress (read by deliver()). */
    protected array $attachments = [];

    /** Total attachment size accepted per message (bytes, before base64). */
    public const MAX_ATTACH_BYTES = 20971520;

    public function __construct(array $mailCfg)
    {
        $this->cfg = $mailCfg + ['host' => '', 'username' => '', 'password' => '', 'port' => 465, 'scheme' => 'smtps',
                                 'from' => '', 'from_name' => 'Kian Joo VisionAI', 'to' => [], 'enabled' => true];
        $this->cfg['to'] = self::parseList($this->cfg['to']);
    }

    /**
     * @param string|array|null $v  "a@x.com, b@y.com; c@z.com" or a list (items may hold several)
     * @return string[] valid addresses, case-insensitively deduped, at most $max
     */
    public static function parseList($v, int $max = 50): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [$v] as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            foreach (preg_split('/[\s,;]+/', (string) $item, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $e) {
                $e = trim($e, " \t<>\"'");
                if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
                    $out[strtolower($e)] ??= $e;
                }
            }
        }
        return array_slice(array_values($out), 0, max(1, $max));
    }

    public function enabled(): bool
    {
        return ($this->cfg['enabled'] ?? true) !== false;
    }

    /** SMTP transport configured (host + username) — explicit-recipient sends work. */
    public function canSend(): bool
    {
        return (string) $this->cfg['host'] !== '' && (string) $this->cfg['username'] !== '';
    }

    /** Fully configured, switched on, incl. the default recipient list. */
    public function ready(): bool
    {
        return $this->status() === '';
    }

    public function status(): string
    {
        if (!$this->enabled()) {
            return 'disabled';
        }
        if (!$this->canSend()) {
            return 'not configured';
        }
        return $this->cfg['to'] === [] ? 'no recipients configured' : '';
    }

    /**
     * @param string[]|null $to explicit recipients; null/[] = the default list (cfg.to)
     * @param array<int, array{name:string, bytes:string, mime?:string}> $attachments optional files
     */
    public function send(string $subject, string $html, ?array $to = null, array $attachments = []): bool
    {
        $rcpt = self::parseList($to ?: $this->cfg['to'], 100);
        $this->rejected = [];
        $this->attachments = self::cleanAttachments($attachments);
        $nAtt = count($this->attachments);
        $size = array_sum(array_map(static fn ($a) => strlen($a['bytes']), $this->attachments));
        if (!$this->enabled()) {
            $err = 'skipped: mail paused (System e-mail is off in Settings)';
        } elseif (!$this->canSend()) {
            $err = 'not configured (MAIL_HOST / MAIL_USERNAME)';
        } elseif (!$rcpt) {
            $err = 'no recipients';
        } elseif ($size > self::MAX_ATTACH_BYTES) {
            $err = 'attachments too large (' . round($size / 1048576, 1) . ' MB)';
        } else {
            try {
                $err = $this->deliver($subject, $html, $rcpt);
            } catch (Throwable $e) {
                $err = 'exception: ' . $e->getMessage();
            }
        }
        $this->attachments = [];
        $this->lastError = (string) $err;
        $this->log($subject . ($nAtt > 0 ? ' [+' . $nAtt . ' attachment(s)]' : ''), $rcpt, $err ?? ($this->rejected ? 'partial: rejected ' . implode(',', $this->rejected) : null), $err === null);
        if ($err !== null) {
            error_log('[mailer] ' . $err);
        }
        return $err === null;
    }

    /**
     * SMTP transport. @param string[] $to validated recipients
     * @return string|null null on success, else the failure reason
     */
    protected function deliver(string $subject, string $html, array $to): ?string
    {
        $host = $this->cfg['host'];
        $port = (int) $this->cfg['port'];
        $scheme = strtolower((string) $this->cfg['scheme']);
        $startTls = in_array($scheme, ['starttls', 'tls'], true);
        $remote = ($scheme === 'smtps' || $scheme === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;

        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'SNI_enabled' => true]]);
        $fp = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return "connect failed: $errno $errstr";
        }
        stream_set_timeout($fp, 12);

        $read = static function () use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 1024)) !== false) {
                $out .= $line;
                if (strlen($line) < 4 || $line[3] !== '-') {
                    break;
                }
            }
            return $out;
        };
        $fail = null;
        // $label is what gets reported — never the base64 credentials themselves.
        $cmd = static function (string $c, array $okCodes, ?string $label = null) use ($fp, $read, &$fail): bool {
            fwrite($fp, $c . "\r\n");
            $resp = $read();
            $code = (int) substr($resp, 0, 3);
            if (!in_array($code, $okCodes, true)) {
                $fail = "'" . ($label ?? $c) . "' → " . trim(substr($resp, 0, 200));
                return false;
            }
            return true;
        };

        // EHLO/Message-ID identify with the sending domain (from MAIL_FROM_ADDRESS),
        // not a hardcoded site — falls back to the SMTP host if "from" has no @.
        $heloDomain = strstr($this->cfg['from'] ?? '', '@') !== false
            ? ltrim(strstr((string) $this->cfg['from'], '@'), '@') : $host;

        try {
            $read(); // banner
            if (!$cmd('EHLO ' . $heloDomain, [250])) {
                return $fail;
            }
            if ($startTls) {
                if (!$cmd('STARTTLS', [220])) {
                    return $fail;
                }
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return 'STARTTLS handshake failed';
                }
                if (!$cmd('EHLO ' . $heloDomain, [250])) {
                    return $fail;
                }
            }
            if (!$cmd('AUTH LOGIN', [334])
                || !$cmd(base64_encode($this->cfg['username']), [334], 'AUTH username')
                || !$cmd(base64_encode($this->cfg['password']), [235], 'AUTH password')) {
                return $fail;
            }
            if (!$cmd('MAIL FROM:<' . $this->cfg['from'] . '>', [250])) {
                return $fail;
            }
            // One bad recipient must not sink the rest: skip it, fail only on zero accepted.
            $accepted = [];
            foreach ($to as $rcpt) {
                if ($cmd('RCPT TO:<' . $rcpt . '>', [250, 251])) {
                    $accepted[] = $rcpt;
                } else {
                    $this->rejected[] = $rcpt;
                    error_log('[mailer] recipient rejected: ' . $fail);
                }
            }
            if (!$accepted) {
                return 'no recipient accepted — last: ' . $fail;
            }
            $to = $accepted;
            if (!$cmd('DATA', [354])) {
                return $fail;
            }

            $mime = self::mimeBody($html, $this->attachments);
            $headers = [
                'From: ' . mb_encode_mimeheader($this->cfg['from_name']) . ' <' . $this->cfg['from'] . '>',
                'To: ' . implode(', ', $to),
                'Subject: ' . mb_encode_mimeheader(str_replace(["\r", "\n"], ' ', $subject)),
                'MIME-Version: 1.0',
                'Content-Type: ' . $mime['content_type'],
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $heloDomain . '>',
            ];
            // Dot-stuff body lines per RFC 5321.
            $body = preg_replace('/^\./m', '..', $mime['body']);
            fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");
            $resp = $read();
            $ok = (int) substr($resp, 0, 3) === 250;
            $cmd('QUIT', [221]);
            return $ok ? null : 'DATA rejected → ' . trim(substr($resp, 0, 200));
        } finally {
            fclose($fp);
        }
    }

    /** Valid attachments only: non-empty bytes, safe file name, a MIME type. */
    private static function cleanAttachments(array $list): array
    {
        $out = [];
        foreach ($list as $a) {
            if (!is_array($a) || !isset($a['bytes']) || !is_string($a['bytes']) || $a['bytes'] === '') {
                continue;
            }
            $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) ($a['name'] ?? 'attachment')) ?: 'attachment';
            $name = trim(mb_substr($name, 0, 120)) ?: 'attachment';
            $type = strtolower(trim((string) ($a['mime'] ?? '')));
            $out[] = ['name' => $name, 'bytes' => $a['bytes'],
                      'mime' => preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $type) ? $type : 'application/octet-stream'];
        }
        return $out;
    }

    /**
     * Message body + its Content-Type header value. No attachments → the plain
     * HTML body exactly as before; with attachments → multipart/mixed with the
     * HTML part (base64) followed by each file (base64, 76-char CRLF lines).
     *
     * @param array<int, array{name:string, bytes:string, mime?:string}> $attachments
     * @return array{content_type:string, body:string}
     */
    public static function mimeBody(string $html, array $attachments = [], ?string $boundary = null): array
    {
        $attachments = self::cleanAttachments($attachments);
        if (!$attachments) {
            return ['content_type' => 'text/html; charset=UTF-8', 'body' => $html];
        }
        $b = $boundary ?? ('=_KJ_' . bin2hex(random_bytes(12)));
        $crlf = "\r\n";
        $out = 'This is a multi-part message in MIME format.' . $crlf . $crlf
            . '--' . $b . $crlf
            . 'Content-Type: text/html; charset=UTF-8' . $crlf
            . 'Content-Transfer-Encoding: base64' . $crlf . $crlf
            . rtrim(chunk_split(base64_encode($html), 76, $crlf)) . $crlf;
        foreach ($attachments as $a) {
            $out .= '--' . $b . $crlf
                . 'Content-Type: ' . $a['mime'] . '; name="' . $a['name'] . '"' . $crlf
                . 'Content-Transfer-Encoding: base64' . $crlf
                . 'Content-Disposition: attachment; filename="' . $a['name'] . '"' . $crlf . $crlf
                . rtrim(chunk_split(base64_encode($a['bytes']), 76, $crlf)) . $crlf;
        }
        $out .= '--' . $b . '--' . $crlf;
        return ['content_type' => 'multipart/mixed; boundary="' . $b . '"', 'body' => $out];
    }

    public function logFile(): string
    {
        return (string) ($this->cfg['log'] ?? (dirname(__DIR__) . '/storage/mail.log'));
    }

    /** Last $n lines of the mail log (diagnostics, e.g. /mailtest). */
    public function logTail(int $n = 3): array
    {
        $lines = @file($this->logFile(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_slice($lines, -$n);
    }

    private function log(string $subject, array $to, ?string $err, ?bool $ok = null): void
    {
        try {
            $f = $this->logFile();
            clearstatcache(true, $f);   // long-lived workers: appends don't refresh PHP's stat cache
            if (is_file($f) && (int) @filesize($f) > self::LOG_MAX_BYTES) {
                @rename($f, $f . '.1');
            }
            $clean = static fn (string $s): string => str_replace(["\t", "\r", "\n"], ' ', $s);
            @file_put_contents($f, implode("\t", [
                date('Y-m-d H:i:s'), ($ok ?? $err === null) ? 'ok' : 'fail', $clean(mb_substr($subject, 0, 160)),
                $clean(implode(',', $to) ?: '-'), $clean($err ?? ''),
            ]) . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable $e) {
            // logging must never break a send
        }
    }
}
