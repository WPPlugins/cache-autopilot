<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\WooCommerce;

use Ekesto\CacheInvalidator\Core\Contracts\RelationshipProviderInterface;
use Ekesto\CacheInvalidator\Core\Relationships\RelationshipGraph;
use Ekesto\CacheInvalidator\InvalidatorRuntime;

/**
 * Resolves only deterministic native WooCommerce relationships.
 */
final class WooCommerceRelationshipProvider implements RelationshipProviderInterface
{
    private const KIND_META_SERIALIZED = 'meta_serialized';
    private const KIND_POST_PARENT = 'post_parent';
    private const KIND_OPTION_ID = 'option_id';
    private const PRODUCT_LINK_META_KEYS = ['_upsell_ids', '_children'];
    private const CORE_PAGE_OPTION_KEYS = [
        'woocommerce_shop_page_id',
        'woocommerce_cart_page_id',
        'woocommerce_checkout_page_id',
        'woocommerce_myaccount_page_id',
        'woocommerce_terms_page_id',
    ];

    /**
     * Resolve configured WooCommerce host post types affected by a trigger post type.
     *
     * @param string $triggerPostType Trigger post type.
     * @return string[]
     */
    public function resolveAffectedHosts(string $triggerPostType): array
    {
        if (!WooCommerceRuntime::isActive()) {
            return [];
        }

        $triggerPostType = sanitize_key($triggerPostType);
        if ($triggerPostType === '') {
            return [];
        }

        $graph = RelationshipGraph::build();
        $configuredLookup = array_fill_keys($graph['configured'], true);
        $hosts = [];

        foreach (self::nativeHostsForTrigger($triggerPostType) as $hostPostType) {
            if (isset($configuredLookup[$hostPostType])) {
                $hosts[] = $hostPostType;
            }
        }

        return $hosts;
    }

    /**
     * Resolve one-hop native WooCommerce propagation edges.
     *
     * @param string $triggerPostType Trigger post type.
     * @return array<int,array{0:string,1:string}>
     */
    public function resolveRelationshipEdges(string $triggerPostType): array
    {
        $triggerPostType = sanitize_key($triggerPostType);
        if ($triggerPostType === '') {
            return [];
        }

        return array_map(
            static fn(string $hostPostType): array => [$triggerPostType, $hostPostType],
            $this->resolveAffectedHosts($triggerPostType)
        );
    }

    /**
     * Find WooCommerce host posts that reference the changed related post.
     *
     * @param string $hostPostType    Host post type.
     * @param string $relatedPostType Related post type.
     * @param int    $relatedId       Related post ID.
     * @return int[]
     */
    public function findHostPostIds(string $hostPostType, string $relatedPostType, int $relatedId): array
    {
        $hostPostType = sanitize_key($hostPostType);
        $relatedPostType = sanitize_key($relatedPostType);
        $relatedId = absint($relatedId);

        if (!WooCommerceRuntime::isActive() || $relatedId <= 0) {
            return [];
        }

        if ($hostPostType === 'product' && $relatedPostType === 'product') {
            if (self::shouldSkipProductToProductResolution()) {
                return [];
            }

            $allIds = [];
            foreach (self::PRODUCT_LINK_META_KEYS as $metaKey) {
                $allIds = array_merge($allIds, self::querySerializedProductLinks($metaKey, $relatedId));
            }

            return self::normalizeIds($allIds);
        }

        if ($hostPostType === 'product' && $relatedPostType === 'product_variation') {
            return self::queryVariationParent($relatedId);
        }

        if ($hostPostType === 'page' && $relatedPostType === 'page') {
            return self::resolveCorePageOptionMatches($relatedId);
        }

        return [];
    }

    /**
     * Build native WooCommerce definitions for the premium generic provider.
     *
     * @param string $hostPostType Host post type.
     * @param string $relatedPostType Related post type.
     * @return array<int,array<string,mixed>>
     */
    public static function getDefaultDefinitions(string $hostPostType, string $relatedPostType): array
    {
        if ($hostPostType === 'product' && $relatedPostType === 'product_variation') {
            return [['kind' => self::KIND_POST_PARENT]];
        }

        if ($hostPostType === 'product' && $relatedPostType === 'product') {
            return array_map(
                static fn(string $metaKey): array => [
                    'kind' => self::KIND_META_SERIALIZED,
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Relationship definition field, not a query argument.
                    'meta_key' => $metaKey,
                ],
                self::PRODUCT_LINK_META_KEYS
            );
        }

        if ($hostPostType === 'page' && $relatedPostType === 'page') {
            return array_map(
                static fn(string $optionKey): array => [
                    'kind' => self::KIND_OPTION_ID,
                    'option_key' => $optionKey,
                ],
                self::CORE_PAGE_OPTION_KEYS
            );
        }

        return [];
    }

    /**
     * Determine whether product-wide singular expansion makes native links redundant.
     *
     * @return bool
     */
    public static function shouldSkipProductToProductResolution(): bool
    {
        $config = InvalidatorRuntime::settingsRepository()->getPostTypeConfig('product');
        if ($config === null || !($config['enabled'] ?? true)) {
            return false;
        }

        $expandPostTypes = is_array($config['expand_post_types'] ?? null)
            ? $config['expand_post_types']
            : [];

        foreach ($expandPostTypes as $expandPostType) {
            if (!is_scalar($expandPostType)) {
                continue;
            }

            if (sanitize_key((string) $expandPostType) === 'product') {
                return true;
            }
        }

        return false;
    }

    /**
     * Return fixed native host types supported for a trigger type.
     *
     * @param string $triggerPostType Trigger post type.
     * @return string[]
     */
    private static function nativeHostsForTrigger(string $triggerPostType): array
    {
        if ($triggerPostType === 'product' || $triggerPostType === 'product_variation') {
            return ['product'];
        }

        if ($triggerPostType === 'page') {
            return ['page'];
        }

        return [];
    }

    /**
     * Query published products whose serialized native link metadata contains an ID.
     *
     * @param string $metaKey Native WooCommerce meta key.
     * @param int    $relatedId Related product ID.
     * @return int[]
     */
    private static function querySerializedProductLinks(string $metaKey, int $relatedId): array
    {
        global $wpdb;

        $patterns = [
            '%"' . $relatedId . '"%',
            '%i:' . $relatedId . ';%',
        ];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Invalidation must read current native WooCommerce relationship metadata.
        $results = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT p.ID
                 FROM %i p
                 INNER JOIN %i pm ON p.ID = pm.post_id
                 WHERE p.post_type = 'product'
                   AND p.post_status = 'publish'
                   AND pm.meta_key = %s
                   AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)",
                $wpdb->posts,
                $wpdb->postmeta,
                $metaKey,
                $patterns[0],
                $patterns[1]
            )
        );

        return is_array($results) ? self::normalizeIds($results) : [];
    }

    /**
     * Query the published parent product for one variation.
     *
     * @param int $variationId Variation post ID.
     * @return int[]
     */
    private static function queryVariationParent(int $variationId): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Invalidation must read current variation-parent state.
        $results = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT parent.ID
                 FROM %i parent
                 INNER JOIN %i variation ON variation.post_parent = parent.ID
                 WHERE parent.post_type = 'product'
                   AND parent.post_status = 'publish'
                   AND variation.ID = %d
                   AND variation.post_type = 'product_variation'",
                $wpdb->posts,
                $wpdb->posts,
                $variationId
            )
        );

        return is_array($results) ? self::normalizeIds($results) : [];
    }

    /**
     * Resolve published WooCommerce core pages matching one page ID.
     *
     * @param int $relatedId Related page ID.
     * @return int[]
     */
    private static function resolveCorePageOptionMatches(int $relatedId): array
    {
        foreach (self::CORE_PAGE_OPTION_KEYS as $optionKey) {
            if ((int) get_option($optionKey, 0) !== $relatedId) {
                continue;
            }

            $post = get_post($relatedId);
            if ($post instanceof \WP_Post && $post->post_type === 'page' && $post->post_status === 'publish') {
                return [$relatedId];
            }
        }

        return [];
    }

    /**
     * Normalize positive post IDs.
     *
     * @param array<int,mixed> $postIds Raw post IDs.
     * @return int[]
     */
    private static function normalizeIds(array $postIds): array
    {
        return array_values(array_unique(array_filter(array_map(
            'absint',
            $postIds
        ), static fn(int $postId): bool => $postId > 0)));
    }
}
