<?php

declare(strict_types=1);

namespace VetBoard;

/**
 * Content-Security-Policy. Tells the browser which scripts and styles a page may load, so a script injected
 * into a page cannot run. Inline <script> and <style> blocks must carry this request's nonce.
 *
 * Mode comes from the CSP_MODE setting: "report-only" (default: the browser reports what it would block, and
 * blocks nothing), "enforce" (the browser blocks), or "off".
 */
final class Csp
{
    public const REPORT_PATH = '/csp_report';

    private static ?string $nonce = null;

    /** A fresh random value for this request, for the nonce="" attribute on inline script and style blocks. */
    public static function nonce(): string
    {
        return self::$nonce ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    public static function mode(): string
    {
        $m = strtolower(trim((string) ($_ENV['CSP_MODE'] ?? getenv('CSP_MODE') ?: 'report-only')));

        return in_array($m, ['enforce', 'off'], true) ? $m : 'report-only';
    }

    public static function policy(?string $nonce = null): string
    {
        $n = "'nonce-" . ($nonce ?? self::nonce()) . "'";

        return implode('; ', [
            "default-src 'self'",
            // Our own files, this request's inline blocks, and the three libraries loaded from a CDN (maps, QR codes, charts).
            "script-src 'self' $n https://unpkg.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net",
            "style-src 'self' $n https://fonts.googleapis.com https://unpkg.com https://cdnjs.cloudflare.com",
            // style="" attributes are widespread and low risk; script is what matters.
            "style-src-attr 'unsafe-inline'",
            "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com",
            "img-src 'self' data: blob: https://unpkg.com https://server.arcgisonline.com https://*.tile.openstreetmap.org",
            "connect-src 'self' https://nominatim.openstreetmap.org",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            'report-uri ' . self::REPORT_PATH,
        ]);
    }

    /** Sends the header for the current mode. Safe to call more than once and from the command line. */
    public static function send(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        $mode = self::mode();
        if ($mode === 'off') {
            return;
        }

        header(($mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only') . ': ' . self::policy());
    }

    /** At most $perMinute reports are logged per minute in total, so the endpoint cannot be used to flood the log. */
    public static function allowReport(int $perMinute = 120, ?int $now = null, ?string $file = null): bool
    {
        $file ??= sys_get_temp_dir() . '/cpd_csp_rate';
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return true;
        }

        flock($fh, LOCK_EX);
        [$minute, $count] = array_map('intval', array_pad(explode(' ', (string) stream_get_contents($fh)), 2, '0'));
        $current = intdiv($now ?? time(), 60);
        if ($minute !== $current) {
            $minute = $current;
            $count  = 0;
        }
        $count++;
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $minute . ' ' . $count);
        flock($fh, LOCK_UN);
        fclose($fh);

        return $count <= $perMinute;
    }

    /**
     * One privacy-safe log line for a violation report: what was blocked and where, with query strings
     * (which carry event tokens) removed. Returns null when the report is not usable.
     * @param array<string, mixed> $body decoded report
     */
    public static function describeReport(array $body): ?string
    {
        $r = $body['csp-report'] ?? $body;
        if (!is_array($r) || empty($r['effective-directive'] ?? $r['violated-directive'] ?? '')) {
            return null;
        }

        $clean = static function ($v): string {
            $v = (string) $v;
            $v = preg_replace('~[?#].*$~', '', $v) ?? '';
            $v = preg_replace('~[^\x20-\x7E]~', '', $v) ?? '';

            return substr($v, 0, 120);
        };

        $directive = $clean($r['effective-directive'] ?? $r['violated-directive']);
        $blocked   = $clean($r['blocked-uri'] ?? '');
        $page      = $clean(parse_url((string) ($r['document-uri'] ?? ''), PHP_URL_PATH) ?: '');
        $line      = isset($r['line-number']) ? (int) $r['line-number'] : 0;

        return sprintf('[csp] directive=%s blocked=%s page=%s line=%d', $directive, $blocked === '' ? 'inline' : $blocked, $page, $line);
    }
}
