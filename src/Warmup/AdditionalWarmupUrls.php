<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup;

use Ekesto\CacheAutopilot\Support\ExactFrontendUrl;

/** Shared URL admission for the supplemental full warmup inventory. */
final class AdditionalWarmupUrls
{
    /**
     * Resolve a URL candidate against the current site and canonicalize it for ECW.
     *
     * @param string $candidate Absolute or site-relative URL.
     * @return string Canonical URL or an empty string for invalid input.
     */
    public static function canonicalize(string $candidate): string
    {
        $absolute = ExactFrontendUrl::validate($candidate, true);
        return $absolute === '' ? '' : Sitemap::canonicalizeUrl($absolute);
    }

    /**
     * Recheck current origin and blog ownership and reject known non-page route types.
     *
     * @param string $url Canonical supplemental URL.
     * @return bool Whether the current site can warm this kind of route.
     */
    public static function isCurrentSiteFrontendUrl(string $url): bool
    {
        if (ExactFrontendUrl::validate($url) === '') {
            return false;
        }

        $parts = wp_parse_url($url);
        $path = rawurldecode($parts['path'] ?? '/');
        $file = untrailingslashit($path);
        $mimeType = wp_check_filetype($file)['type'];
        if (preg_match('~(?:^|/)(?:feed|trackback)(?:/|$)|\.(?:xml|json|php|txt)(?:/|$)~i', $path)
            || ($mimeType && $mimeType !== 'text/html')) {
            return false;
        }

        if (!is_multisite()) {
            return true;
        }

        $site = get_site_by_path($parts['host'], $path);
        return $site instanceof \WP_Site && (int) $site->blog_id === get_current_blog_id();
    }
}
