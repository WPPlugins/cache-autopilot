<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms;

use Ekesto\CacheInvalidator\BuilderUsageHint;
use Ekesto\CacheInvalidator\ContentVisibility;
use Ekesto\CacheInvalidator\Integrations\Builders\BuildersRegistry;
use Ekesto\CacheInvalidator\Integrations\Builders\EntityIndependentUsageHintProviderInterface;
use Ekesto\CacheInvalidator\Integrations\Builders\UsageContainerCapableInterface;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Prefilters published form candidates in builder-declared metadata.
 */
final class BuilderFormUsageScanner
{
    /**
     * Find bounded candidate IDs, leaving reference verification to FormsUsageResolver.
     *
     * @param string[] $postTypes Resolver-owned post type scope.
     * @param string[] $needles Form adapter's content needles.
     * @param int $limit Maximum number of IDs to return, including an overflow sentinel.
     * @param (callable():?\WP_Post)|null $resolveNativeForm Optional lookup for hints that require a native form post.
     * @return array{post_ids:int[],scan_gap:bool}
     */
    public static function findCandidatePostIds(array $postTypes, array $needles, int $limit, ?callable $resolveNativeForm): array
    {
        global $wpdb;

        $scopes = [];
        $scanGap = false;
        $nativeForm = null;
        foreach ((new BuildersRegistry())->all() as $builder) {
            // Content-only builders are covered by the ordinary post_content scan.
            if (!$builder instanceof UsageContainerCapableInterface || $builder->additionalFieldsToScan() === []) {
                continue;
            }

            try {
                if ($builder instanceof EntityIndependentUsageHintProviderInterface) {
                    $hints = $builder->usageHints();
                } else {
                    if ($resolveNativeForm !== null) {
                        $nativeForm = $resolveNativeForm();
                        $resolveNativeForm = null;
                    }
                    $hints = $nativeForm instanceof \WP_Post ? $builder->getUsageContainerIds($nativeForm) : [];
                }
            } catch (\Throwable) {
                Debug::warn('Forms builder usage hint failed', ['builder' => $builder->key()]);
                $scanGap = true;
                continue;
            }

            foreach ($hints as $hint) {
                if (!$hint instanceof BuilderUsageHint) {
                    $scanGap = true;
                    continue;
                }

                $types = array_values(array_intersect($hint->postTypes(), $postTypes));
                if ($types === []) {
                    continue;
                }
                $scopeKey = implode(',', $types);
                foreach ($hint->storageLocations() as $location) {
                    if ($location['type'] === 'post_meta') {
                        $scopes[$scopeKey]['types'] = $types;
                        $scopes[$scopeKey]['keys'][$location['key']] = $location['key'];
                    }
                }
            }
        }

        if ($scopes === []) {
            return ['post_ids' => [], 'scan_gap' => $scanGap];
        }

        // Block names can contain a slash escaped by JSON. The prefix is enough
        // for SQL discovery, and the adapter verifies the complete reference.
        $prefixes = array_unique(array_map(static fn(string $needle): string => explode('/', $needle, 2)[0], $needles));
        $patterns = array_map(static fn(string $prefix): string => '%' . $wpdb->esc_like(strtolower($prefix)) . '%', $prefixes);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared placeholders bind the declared post types, meta keys, needles, and ID limit. Discovery reads current builder storage.
        $scopeClauses = [];
        $params = [];
        foreach ($scopes as $scope) {
            $types = implode(',', array_fill(0, count($scope['types']), '%s'));
            $keys = implode(',', array_fill(0, count($scope['keys']), '%s'));
            $scopeClauses[] = "(p.post_type IN ($types) AND pm.meta_key IN ($keys))";
            $params = array_merge($params, $scope['types'], array_values($scope['keys']));
        }
        $scopeSql = implode(' OR ', $scopeClauses);
        $needleSql = implode(' OR ', array_fill(0, count($patterns), 'LOWER(pm.meta_value) LIKE %s'));
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE p.post_status = 'publish'
               AND ($scopeSql)
               AND ($needleSql)
             ORDER BY p.ID ASC
             LIMIT %d",
            ...array_merge($params, array_values($patterns), [$limit])
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (!is_array($ids) || (string) ($wpdb->last_error ?? '') !== '') {
            return ['post_ids' => [], 'scan_gap' => true];
        }

        return ['post_ids' => ContentVisibility::normalizePostIds($ids), 'scan_gap' => $scanGap];
    }
}
