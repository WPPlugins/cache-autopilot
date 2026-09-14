<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Resolvers;

/**
 * Generates bounded pretty-permalink pagination URLs for canonical archives.
 */
final class ArchivePaginationUrlGenerator
{
    /** @var array<string,array{archive_url:string,page:int}> */
    private static array $generatedContext = [];

    /**
     * Generate additional archive pages, beginning with page 2.
     *
     * @param string   $archiveUrl Canonical archive URL.
     * @param int|null $depth Additional page count.
     * @return string[]
     */
    public static function generate(string $archiveUrl, ?int $depth): array
    {
        return self::generateInternal($archiveUrl, $depth, false);
    }

    /**
     * Generate pagination for a canonical archive already approved by a language resolver.
     *
     * Language-domain archives may intentionally use a different origin than home_url().
     *
     * @param string   $archiveUrl Final localized canonical archive URL.
     * @param int|null $depth Additional page count.
     * @return string[]
     */
    public static function generateLocalized(string $archiveUrl, ?int $depth): array
    {
        return self::generateInternal($archiveUrl, $depth, true);
    }

    /**
     * @return string[]
     */
    private static function generateInternal(string $archiveUrl, ?int $depth, bool $allowLocalizedOrigin): array
    {
        if ($depth === null || $depth < 1 || trim((string) get_option('permalink_structure', '')) === '') {
            return [];
        }

        global $wp_rewrite;
        $paginationBase = is_object($wp_rewrite) && isset($wp_rewrite->pagination_base)
            ? trim((string) $wp_rewrite->pagination_base, '/')
            : '';
        if ($paginationBase === '') {
            return [];
        }

        $archiveUrl = trim($archiveUrl);
        $homeParts = wp_parse_url(home_url('/'));
        $archiveParts = $archiveUrl !== '' ? wp_parse_url($archiveUrl) : false;
        if (
            !is_array($homeParts)
            || !is_array($archiveParts)
            || empty($homeParts['host'])
            || empty($archiveParts['host'])
            || isset($archiveParts['query'])
            || isset($archiveParts['fragment'])
            || (!$allowLocalizedOrigin && !self::isSameOrigin($homeParts, $archiveParts))
        ) {
            return [];
        }

        $depth = min(10, $depth);
        $baseUrl = trailingslashit($archiveUrl);
        $urls = [];
        for ($page = 2; $page <= $depth + 1; $page++) {
            $url = user_trailingslashit($baseUrl . $paginationBase . '/' . $page, 'paged');
            $url = esc_url_raw($url);
            if ($url !== '') {
                $urls[$url] = $url;
                self::$generatedContext[$url] = [
                    'archive_url' => $archiveUrl,
                    'page' => $page,
                ];
            }
        }

        return array_values($urls);
    }

    /**
     * Return generation-owned archive identity and page metadata for pagination URLs.
     *
     * @param array<int,string> $urls Generated pagination URLs.
     * @return array<string,array{archive_url:string,page:int}>
     */
    public static function getGeneratedContext(array $urls): array
    {
        $context = [];
        foreach ($urls as $url) {
            $url = (string) $url;
            if (isset(self::$generatedContext[$url])) {
                $context[$url] = self::$generatedContext[$url];
            }
        }

        return $context;
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private static function isSameOrigin(array $left, array $right): bool
    {
        $leftScheme = strtolower((string) ($left['scheme'] ?? ''));
        $rightScheme = strtolower((string) ($right['scheme'] ?? ''));
        $leftHost = strtolower((string) ($left['host'] ?? ''));
        $rightHost = strtolower((string) ($right['host'] ?? ''));

        return $leftScheme !== ''
            && $leftScheme === $rightScheme
            && $leftHost !== ''
            && $leftHost === $rightHost
            && self::effectivePort($left) === self::effectivePort($right);
    }

    /** @param array<string,mixed> $parts */
    private static function effectivePort(array $parts): int
    {
        if (isset($parts['port'])) {
            return (int) $parts['port'];
        }

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
    }
}
