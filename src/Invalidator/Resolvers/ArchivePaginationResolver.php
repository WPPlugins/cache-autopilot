<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Resolvers;

use Ekesto\CacheInvalidator\ArchiveDefaultsProvider;
use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheInvalidator\Integrations\Multilingual\LanguageResolverFactory;
use Ekesto\CacheInvalidator\Taxonomy\TaxonomyPolicy;

/**
 * Resolves configured archive pagination depth and full-warm targets.
 */
final class ArchivePaginationResolver
{
    /**
     * Return the effective shared depth for a taxonomy archive.
     */
    public static function getTaxonomyDepth(string $taxonomy): ?int
    {
        $taxonomy = sanitize_key($taxonomy);
        if ($taxonomy === '' || !taxonomy_exists($taxonomy)) {
            return null;
        }

        $repository = InvalidatorRuntime::settingsRepository();
        $depth = null;
        foreach ($repository->getConfiguredPostTypes() as $postType) {
            $postType = sanitize_key((string) $postType);
            $config = $repository->getPostTypeConfig($postType);
            if (
                $postType === ''
                || !is_array($config)
                || empty($config['enabled'])
                || empty($config['taxonomy_archives_enabled'])
                || !is_object_in_taxonomy($postType, $taxonomy)
                || !TaxonomyPolicy::isTaxonomyEnabledForPostType($postType, $taxonomy)
            ) {
                continue;
            }

            $configuredDepth = self::normalizeDepth($config['taxonomy_archive_pagination_depth'] ?? null);
            if ($configuredDepth !== null) {
                $depth = max($depth ?? 0, $configuredDepth);
            }
        }

        return $depth;
    }

    /**
     * Capture immutable settings needed to build full-warm pagination targets.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function captureSettings(): array
    {
        $repository = InvalidatorRuntime::settingsRepository();
        $snapshot = [];
        foreach ($repository->getConfiguredPostTypes() as $postType) {
            $postType = sanitize_key((string) $postType);
            $config = $repository->getPostTypeConfig($postType);
            if ($postType === '' || !is_array($config) || empty($config['enabled'])) {
                continue;
            }

            $snapshot[$postType] = [
                'archives_enabled' => !empty($config['archives_enabled']),
                'post_type_archive_pagination_depth' => self::normalizeDepth(
                    $config['post_type_archive_pagination_depth'] ?? null
                ),
                'taxonomy_archives_enabled' => !empty($config['taxonomy_archives_enabled']),
                'taxonomy_archive_pagination_depth' => self::normalizeDepth(
                    $config['taxonomy_archive_pagination_depth'] ?? null
                ),
                'date_archives_enabled' => $postType === 'post' && !empty($config['date_archives_enabled']),
                'date_archive_levels' => [
                    'year' => $config['date_archive_year_enabled'] ?? true,
                    'month' => $config['date_archive_month_enabled'] ?? true,
                    'day' => $config['date_archive_day_enabled'] ?? true,
                ],
                'date_archive_pagination_depth' => $postType === 'post'
                    ? self::normalizeDepth($config['date_archive_pagination_depth'] ?? null)
                    : null,
                'tags_enabled' => !empty($config['tags_enabled']),
            ];
        }

        ksort($snapshot, SORT_STRING);
        return $snapshot;
    }

    /**
     * Resolve pagination URLs from a captured full-run settings snapshot.
     *
     * @param array<string,array<string,mixed>> $snapshot
     * @return string[]
     */
    public static function resolveFullWarmupUrls(array $snapshot): array
    {
        $targets = [];
        $taxonomyDepths = [];

        foreach ($snapshot as $postType => $config) {
            $postType = sanitize_key((string) $postType);
            if ($postType === '' || !is_array($config)) {
                continue;
            }

            $postTypeDepth = self::normalizeDepth($config['post_type_archive_pagination_depth'] ?? null);
            if (!empty($config['archives_enabled']) && $postTypeDepth !== null) {
                foreach (ArchiveResolver::resolvePostTypeArchiveUrls([$postType]) as $archiveUrl) {
                    $targets[] = [
                        'kind' => 'post_type',
                        'archive_url' => $archiveUrl,
                        'depth' => $postTypeDepth,
                        'post_type' => $postType,
                    ];
                }
            }

            $taxonomyDepth = self::normalizeDepth($config['taxonomy_archive_pagination_depth'] ?? null);
            if (!empty($config['taxonomy_archives_enabled']) && $taxonomyDepth !== null) {
                $taxonomies = get_object_taxonomies($postType, 'objects');
                $taxonomies = is_array($taxonomies) ? $taxonomies : [];
                $allowedTaxonomies = ArchiveDefaultsProvider::getAllowedTaxonomiesForPostType($postType);
                $allowedLookup = is_array($allowedTaxonomies)
                    ? array_fill_keys(array_map('sanitize_key', $allowedTaxonomies), true)
                    : null;
                foreach ($taxonomies as $taxonomy => $taxonomyObject) {
                    $taxonomy = sanitize_key((string) $taxonomy);
                    if (
                        $taxonomy === ''
                        || !is_object($taxonomyObject)
                        || empty($taxonomyObject->publicly_queryable)
                        || (is_array($allowedLookup) && !isset($allowedLookup[$taxonomy]))
                        || ($taxonomy === 'post_tag' && empty($config['tags_enabled']))
                    ) {
                        continue;
                    }
                    $taxonomyDepths[$taxonomy] = max((int) ($taxonomyDepths[$taxonomy] ?? 0), $taxonomyDepth);
                }
            }

            $dateDepth = self::normalizeDepth($config['date_archive_pagination_depth'] ?? null);
            if ($postType === 'post' && !empty($config['date_archives_enabled']) && $dateDepth !== null) {
                $levels = is_array($config['date_archive_levels'] ?? null)
                    ? $config['date_archive_levels']
                    : [];
                foreach (DateArchiveResolver::discoverPublishedUrls($levels) as $archiveUrl) {
                    $targets[] = [
                        'kind' => 'date',
                        'archive_url' => $archiveUrl,
                        'depth' => $dateDepth,
                    ];
                }
            }
        }

        foreach ($taxonomyDepths as $taxonomy => $depth) {
            $terms = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => true,
            ]);
            if (!is_array($terms) || is_wp_error($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                if (!$term instanceof \WP_Term) {
                    continue;
                }
                $archiveUrl = get_term_link($term, $taxonomy);
                if (!is_string($archiveUrl) || $archiveUrl === '' || is_wp_error($archiveUrl)) {
                    continue;
                }
                $targets[] = [
                    'kind' => 'taxonomy',
                    'archive_url' => $archiveUrl,
                    'depth' => $depth,
                    'taxonomy' => $taxonomy,
                    'term_id' => (int) $term->term_id,
                ];
            }
        }

        $resolver = LanguageResolverFactory::create();
        $languages = $resolver !== null
            ? $resolver->resolveTargetLanguages([
                'fanout_mode' => \Ekesto\CacheInvalidator\Integrations\Multilingual\FanoutPolicy::MODE_ALL_LANGUAGES,
                'trigger_language' => $resolver->getDefaultLanguage(),
            ])
            : [];
        $resolved = LocalizedArchivePaginationResolver::resolve($targets, $resolver, $languages);

        return $resolved['urls'];
    }

    private static function normalizeDepth($value): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return null;
        }

        $depth = (int) $value;
        return $depth >= 1 && $depth <= 10 ? $depth : null;
    }
}
