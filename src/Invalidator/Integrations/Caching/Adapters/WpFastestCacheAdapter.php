<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching\Adapters;

use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;

/**
 * WP Fastest Cache adapter.
 *
 * Uses the WP Fastest Cache API function wpfc_clear_post_cache_by_id()
 * to clear the cache for a specific post/page ID.
 */
final class WpFastestCacheAdapter implements CacheAdapterInterface
{
    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return 'WP Fastest Cache';
    }

    /**
     * @inheritDoc
     */
    public function getKey(): string
    {
        return 'wp-fastest-cache';
    }

    /**
     * @inheritDoc
     */
    public function isAvailable(): bool
    {
        return function_exists('wpfc_clear_post_cache_by_id');
    }

    /**
     * @inheritDoc
     */
    public function supportsCacheStatusDetection(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function isCacheEnabled(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function registerHooks(): void
    {
        // No-op. We call the API function directly when needed.
    }

    /**
     * Clears the cache for a specific post/page by ID.
     *
     * Note: WP Fastest Cache clears related caches (e.g. tags/categories/home)
     * as part of this call, per their docs.
     *
     * @param int $postId Post/page ID to clear.
     * @return bool True if the clear call was executed.
     */
    public function purgePostId(int $postId): bool
    {
        $postId = absint($postId);
        if ($postId <= 0) {
            return false;
        }

        if (!$this->isAvailable()) {
            return false;
        }

        wpfc_clear_post_cache_by_id($postId);

        return true;
    }

    /**
     * Clears all cache entries.
     *
     * @return bool True if a supported purge-all call was executed.
     */
    public function purgeAll(): bool
    {
        if (function_exists('wpfc_clear_all_cache')) {
            wpfc_clear_all_cache();
            return true;
        }

        return false;
    }
}
