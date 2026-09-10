<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching\Adapters;

use Ekesto\CacheInvalidator\Integrations\Caching\AdapterSignalGuard;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterUrlNormalizer;
use Ekesto\CacheInvalidator\Integrations\Caching\UrlPurgeCapableAdapterInterface;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * WP-Optimize adapter using its public page-cache APIs.
 *
 * URL purges remove all variants at the requested path, but not descendants.
 * WP-Optimize retains ownership of its optional preload-after-purge behavior.
 */
final class WpOptimizeAdapter implements CacheAdapterInterface, UrlPurgeCapableAdapterInterface
{
    /**
     * Returns the adapter label.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'WP-Optimize';
    }

    /**
     * Returns the adapter key.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'wp-optimize';
    }

    /**
     * Checks that the page-cache API and its dependencies are available.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return class_exists('WPO_Page_Cache')
            && is_callable(['WPO_Page_Cache', 'delete_cache_by_url'])
            && is_callable(['WPO_Page_Cache', 'instance'])
            && method_exists('WPO_Page_Cache', 'purge')
            && method_exists('WPO_Page_Cache', 'is_enabled')
            && defined('WPO_CACHE_FILES_DIR')
            && WPO_CACHE_FILES_DIR !== ''
            && function_exists('wpo_delete_files')
            && function_exists('wpo_get_url_path');
    }

    /**
     * Returns whether native cache-status detection is supported.
     *
     * @return bool
     */
    public function supportsCacheStatusDetection(): bool
    {
        return true;
    }

    /**
     * Reads WP-Optimize's enabled state using its native context-aware check.
     *
     * @return bool
     */
    public function isCacheEnabled(): bool
    {
        return $this->isAvailable() && (bool) \WPO_Page_Cache::instance()->is_enabled();
    }

    /**
     * Registers no listeners because the URL purge signal precedes deletion.
     *
     * @return void
     */
    public function registerHooks(): void
    {
    }

    /**
     * Purges a post through its permalink without native post-purge expansion.
     *
     * @param int $postId Post ID.
     * @return bool True when the native purge succeeds.
     */
    public function purgePostId(int $postId): bool
    {
        $postId = absint($postId);
        if ($postId <= 0) {
            return false;
        }

        $url = get_permalink($postId);
        return is_string($url) && $url !== '' && $this->purgeUrl($url);
    }

    /**
     * Purges all cached variants at one path, preserving child directories.
     *
     * Queries reach the native API unchanged; WP-Optimize ignores them when
     * choosing the cache directory. No whole-cache fallback is performed.
     *
     * @param string $url Absolute frontend URL.
     * @return bool True when the native purge succeeds, including cache misses.
     */
    public function purgeUrl(string $url): bool
    {
        $url = trim($url);
        if (!$this->isAvailable() || $url === '' || CacheAdapterUrlNormalizer::normalize($url) === '') {
            return false;
        }

        try {
            return (bool) AdapterSignalGuard::runWithSuppressedSignals(static function () use ($url): bool {
                return (bool) \WPO_Page_Cache::delete_cache_by_url($url, false);
            });
        } catch (\Throwable $error) {
            Debug::warn('wp_optimize_url_purge_exception', ['url' => $url, 'error' => $error->getMessage()]);
            return false;
        }
    }

    /**
     * Purges the page cache for an explicitly global invalidation.
     *
     * @return bool True when the native purge succeeds.
     */
    public function purgeAll(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            return (bool) AdapterSignalGuard::runWithSuppressedSignals(static function (): bool {
                return (bool) \WPO_Page_Cache::instance()->purge();
            });
        } catch (\Throwable $error) {
            Debug::warn('wp_optimize_full_purge_exception', ['error' => $error->getMessage()]);
            return false;
        }
    }
}
