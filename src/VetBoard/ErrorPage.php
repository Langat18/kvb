<?php

declare(strict_types=1);

namespace VetBoard;

/**
 * Stops a request with a proper page and the right HTTP status, instead of a bare line of text from die().
 */
final class ErrorPage
{
    /**
     * The status for a message when the caller did not choose one.
     */
    public static function statusFor(string $message): int
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, 'security token'), str_contains($m, 'access denied') => 403,
            str_contains($m, 'not found'), str_contains($m, 'unknown'), str_contains($m, 'expired') => 404,
            default => 400,
        };
    }

    /** A same-site address to offer as "Go back", or null. Never an outside address. */
    public static function backLink(?string $referer, string $host): ?string
    {
        if ($referer === null || $referer === '') {
            return null;
        }

        $parts = parse_url($referer);
        if ($parts === false || ($parts['host'] ?? '') !== $host) {
            return null;
        }

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** The page text. $html is for the few messages that carry one of our own links; never pass user input there. */
    public static function render(string $message, int $status, ?string $back, bool $html = false): string
    {
        $title = match ($status) {
            403     => 'Not allowed',
            404     => 'Not found',
            default => 'Something is not right',
        };
        $text = $html ? $message : htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        if (!$html && stripos($message, 'security token') !== false) {
            $text = 'Your page had expired or was opened in another tab. Please go back, refresh the page and try again.';
        }

        $backHtml = $back !== null
            ? '<a class="btn" href="' . htmlspecialchars($back, ENT_QUOTES, 'UTF-8') . '">Go back</a> '
            : '';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $title . '</title>'
            . '<style nonce="' . Csp::nonce() . '">body{font-family:system-ui,sans-serif;background:#f4f6f8;color:#1f2933;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center}'
            . '.box{background:#fff;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,.08);padding:2rem 2.25rem;max-width:30rem;margin:1rem}'
            . 'h1{font-size:1.25rem;margin:0 0 .75rem}p{line-height:1.5;margin:0 0 1.25rem}'
            . '.btn,.home{display:inline-block;padding:.5rem 1rem;border-radius:6px;text-decoration:none;border:1px solid #2f6f4f;color:#2f6f4f}'
            . '.btn{background:#2f6f4f;color:#fff}</style></head><body><div class="box">'
            . '<h1>' . $title . '</h1><p>' . $text . '</p>'
            . $backHtml . '<a class="home" href="/">Home</a></div></body></html>';
    }

    /** Ends the request. A status already set by the caller is kept. */
    public static function stop(string $message, ?int $status = null, bool $html = false): never
    {
        $current = http_response_code();
        $status  = $status ?? (is_int($current) && $current >= 400 ? $current : self::statusFor($message));

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
            Csp::send();
        }

        echo self::render(
            $message,
            $status,
            self::backLink($_SERVER['HTTP_REFERER'] ?? null, $_SERVER['HTTP_HOST'] ?? ''),
            $html
        );
        exit;
    }
}
