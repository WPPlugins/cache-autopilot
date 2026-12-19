<?php
declare(strict_types=1);

namespace Ekesto\CacheAutopilot\Support;

/** Validate explicit frontend destinations against the current WordPress home. */
final class ExactFrontendUrl
{
    /**
     * Validate an exact URL before sanitization can change its destination.
     * @param string $url Candidate URL.
     * @param bool $allowSiteRelative Accept paths relative to the WordPress home URL.
     * @return string Validated transport URL or an empty string.
     */
    public static function validate(string $url, bool $allowSiteRelative = false): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]|%(?![a-f0-9]{2})|%(?:2f|5c|25)/i', $url)) {
            return '';
        }
        $homeUrl = get_option('home');
        $homeUrl = is_string($homeUrl) && $homeUrl !== '' ? $homeUrl : home_url('/');
        if ($allowSiteRelative && str_starts_with($url, '/')) {
            if (str_starts_with($url, '//')) {
                return '';
            }
            $url = rtrim($homeUrl, '/') . $url;
        }

        $parts = wp_parse_url($url);
        $home = wp_parse_url($homeUrl);
        if (!is_array($parts) || !is_array($home) || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']))) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || $scheme !== strtolower((string) ($home['scheme'] ?? '')) || $host !== strtolower((string) ($home['host'] ?? ''))
            || ($parts['port'] ?? $defaultPort) !== ($home['port'] ?? $defaultPort)) {
            return '';
        }

        $path = rawurldecode($parts['path'] ?? '/');
        $base = rtrim(rawurldecode($home['path'] ?? '/'), '/');
        if (($path !== $base && !str_starts_with($path, $base . '/'))
            || preg_match('~[\x00-\x20\x7f?#\\\\]|//|(?:^|/)\.{1,2}(?:/|$)~', $path)
            || preg_match('~(?:^|/)(?:wp-admin|wp-json|wp-includes|wp-content|(?:wp-[^/]+|xmlrpc)\.php)(?:/|$)~i', $path)) {
            return '';
        }
        // The REST prefix can be customized. A query-based REST root is already ruled out above.
        $rest = wp_parse_url(rest_url());
        $restPath = is_array($rest) && !isset($rest['query']) ? rtrim((string) ($rest['path'] ?? ''), '/') : '';
        if ($restPath !== '' && ($path === $restPath || str_starts_with($path, $restPath . '/'))) {
            return '';
        }

        return esc_url_raw($url) === $url ? $url : '';
    }
}
