<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security;

/** Shared absolute HTTP(S) and same-origin policy for browser-facing URLs. */
final class SafeWebUrl
{
    private function __construct()
    {
    }

    public static function isSafe(string $url): bool
    {
        return null !== self::origin($url);
    }

    public static function isSameOrigin(string $candidate, string $base): bool
    {
        $candidateOrigin = self::origin($candidate);
        $baseOrigin = self::origin($base);

        return null !== $candidateOrigin && $candidateOrigin === $baseOrigin;
    }

    /** @return array{scheme:string,host:string,port:int}|null */
    private static function origin(string $url): ?array
    {
        if ('' === $url || $url !== trim($url) || false !== strpos($url, "\0")) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure PHP policy runs outside WordPress too.
        $parts = parse_url($url);
        if (
            ! is_array($parts)
            || ! is_string($parts['scheme'] ?? null)
            || ! is_string($parts['host'] ?? null)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (! in_array($scheme, [ 'http', 'https' ], true) || '' === $host) {
            return null;
        }
        $port = $parts['port'] ?? ('https' === $scheme ? 443 : 80);

        return 0 < $port ? [ 'scheme' => $scheme, 'host' => $host, 'port' => $port ] : null;
    }
}
