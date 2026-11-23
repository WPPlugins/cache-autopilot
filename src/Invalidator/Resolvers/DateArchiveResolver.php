<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Resolvers;

/**
 * Resolves native WordPress Post date archives for targeted and full refreshes.
 */
final class DateArchiveResolver
{
    /**
     * Whether native date archive targets can be represented without query strings.
     *
     * @return bool
     */
    public static function supportsCurrentPermalinks(): bool
    {
        return trim((string) get_option('permalink_structure', '')) !== '';
    }

    /**
     * Resolve the affected published date hierarchies for a lifecycle change.
     *
     * @param \WP_Post|null $previousPost Post state before the change.
     * @param \WP_Post|null $currentPost  Post state after the change.
     * @param array<string,bool> $levels Enabled year, month, and day levels.
     * @return string[]
     */
    public static function resolveForLifecycle(?\WP_Post $previousPost, ?\WP_Post $currentPost, array $levels = []): array
    {
        if (!self::supportsCurrentPermalinks()) {
            return [];
        }

        $urls = [];
        foreach ([$previousPost, $currentPost] as $post) {
            if (
                !$post instanceof \WP_Post
                || sanitize_key((string) $post->post_type) !== 'post'
                || (string) $post->post_status !== 'publish'
            ) {
                continue;
            }

            $urls = array_merge($urls, self::resolveForDate((string) $post->post_date, $levels));
        }

        return self::normalizeUrls($urls);
    }

    /**
     * Discover every native date archive represented by published Posts.
     *
     * @param array<string,bool> $levels Enabled year, month, and day levels.
     * @return string[]
     */
    public static function discoverPublishedUrls(array $levels = []): array
    {
        if (!self::supportsCurrentPermalinks() || !in_array(true, self::normalizeLevels($levels), true)) {
            return [];
        }

        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->posts) || !method_exists($wpdb, 'get_col')) {
            return [];
        }

        $query = $wpdb->prepare(
            'SELECT DISTINCT DATE(post_date) FROM %i WHERE post_type = %s AND post_status = %s AND post_date <> %s ORDER BY DATE(post_date) ASC',
            $wpdb->posts,
            'post',
            'publish',
            '0000-00-00 00:00:00'
        );
        if (!is_string($query) || $query === '') {
            return [];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Full warmup needs current distinct publication dates. Only the checked prepare() result reaches get_col().
        $dates = $wpdb->get_col($query);
        if (!is_array($dates)) {
            return [];
        }

        $urls = [];
        foreach ($dates as $date) {
            $urls = array_merge($urls, self::resolveForDate((string) $date, $levels));
        }

        return self::normalizeUrls($urls);
    }

    /**
     * Resolve year, month, and day archive URLs from a local WordPress post date.
     *
     * @param string $postDate WordPress post_date value.
     * @param array<string,bool> $levels Enabled year, month, and day levels.
     * @return string[]
     */
    public static function resolveForDate(string $postDate, array $levels = []): array
    {
        if (!self::supportsCurrentPermalinks()) {
            return [];
        }

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($postDate), $matches)) {
            return [];
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        if ($year <= 0 || !checkdate($month, $day, $year)) {
            return [];
        }

        $levels = self::normalizeLevels($levels);
        $urls = [];
        if ($levels['year']) {
            $urls[] = get_year_link($year);
        }
        if ($levels['month']) {
            $urls[] = get_month_link($year, $month);
        }
        if ($levels['day']) {
            $urls[] = get_day_link($year, $month, $day);
        }

        return self::normalizeUrls($urls);
    }

    /**
     * Default absent levels to the legacy all-level behavior.
     *
     * @param array<string,mixed> $levels Captured level choices.
     * @return array<string,bool>
     */
    public static function normalizeLevels(array $levels): array
    {
        return [
            'year' => ($levels['year'] ?? true) === true,
            'month' => ($levels['month'] ?? true) === true,
            'day' => ($levels['day'] ?? true) === true,
        ];
    }

    /**
     * Keep only same-origin, query-free URLs while preserving order.
     *
     * @param array<int,mixed> $urls Candidate URLs.
     * @return string[]
     */
    private static function normalizeUrls(array $urls): array
    {
        $homeParts = wp_parse_url(home_url('/'));
        if (!is_array($homeParts) || empty($homeParts['host'])) {
            return [];
        }

        $normalized = [];
        foreach ($urls as $url) {
            $url = trim((string) $url);
            $parts = $url !== '' ? wp_parse_url($url) : false;
            if (
                !is_array($parts)
                || empty($parts['host'])
                || isset($parts['query'])
                || isset($parts['fragment'])
                || !self::isSameOrigin($homeParts, $parts)
            ) {
                continue;
            }

            $url = esc_url_raw($url);
            if ($url !== '') {
                $normalized[$url] = $url;
            }
        }

        return array_values($normalized);
    }

    /**
     * Compare URL origins, applying default ports when omitted.
     *
     * @param array<string,mixed> $left  Home URL parts.
     * @param array<string,mixed> $right Candidate URL parts.
     * @return bool
     */
    private static function isSameOrigin(array $left, array $right): bool
    {
        $leftScheme = strtolower((string) ($left['scheme'] ?? ''));
        $rightScheme = strtolower((string) ($right['scheme'] ?? ''));
        $leftHost = strtolower((string) ($left['host'] ?? ''));
        $rightHost = strtolower((string) ($right['host'] ?? ''));

        if ($leftScheme === '' || $leftScheme !== $rightScheme || $leftHost === '' || $leftHost !== $rightHost) {
            return false;
        }

        return self::effectivePort($left) === self::effectivePort($right);
    }

    /**
     * Resolve an explicit or scheme-default URL port.
     *
     * @param array<string,mixed> $parts URL parts.
     * @return int
     */
    private static function effectivePort(array $parts): int
    {
        if (isset($parts['port'])) {
            return (int) $parts['port'];
        }

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
    }
}
