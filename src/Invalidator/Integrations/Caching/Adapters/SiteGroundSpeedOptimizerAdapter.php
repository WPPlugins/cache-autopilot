<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching\Adapters;

use Ekesto\CacheInvalidator\Integrations\Caching\AdapterSignalGuard;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterUrlNormalizer;
use Ekesto\CacheInvalidator\Integrations\Caching\UrlPurgeCapableAdapterInterface;

/**
 * SiteGround Speed Optimizer adapter.
 *
 * Uses the documented public purge APIs. Speed Optimizer's URL purge can also
 * remove Dynamic Cache entries below the supplied path; this adapter preserves
 * that upstream behavior so its real purge scope can be tested.
 */
final class SiteGroundSpeedOptimizerAdapter implements CacheAdapterInterface, UrlPurgeCapableAdapterInterface
{
    /**
     * Returns a human-readable adapter label.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'SiteGround Speed Optimizer';
    }

    /**
     * Returns a unique adapter key.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'siteground-speed-optimizer';
    }

    /**
     * Returns whether Speed Optimizer's public purge APIs are available.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return function_exists('sg_cachepress_purge_cache')
            && function_exists('sg_cachepress_purge_everything');
    }

    /**
     * Returns whether Speed Optimizer supports reliable runtime cache-status detection.
     *
     * Speed Optimizer's public helper owns the final enabled-layer check. Treat
     * its external status as unknown so a stale or host-managed option cannot
     * prevent a real purge/warmup compatibility test.
     *
     * @return bool
     */
    public function supportsCacheStatusDetection(): bool
    {
        return false;
    }

    /**
     * Returns the permissive value required when status detection is unsupported.
     *
     * @return bool
     */
    public function isCacheEnabled(): bool
    {
        return true;
    }

    /**
     * Registers adapter-specific hooks.
     *
     * Speed Optimizer emits the same hook for requested and completed purges,
     * sometimes more than once, so it is not a reliable completion signal.
     *
     * @return void
     */
    public function registerHooks(): void
    {
    }

    /**
     * Purges cache for a specific post ID through its permalink URL.
     *
     * @param int $postId Post/page ID to purge.
     * @return bool True when the public purge API was executed.
     */
    public function purgePostId(int $postId): bool
    {
        $postId = absint($postId);
        if ($postId <= 0) {
            return false;
        }

        $url = get_permalink($postId);
        if (!is_string($url) || $url === '') {
            return false;
        }

        return $this->purgeUrl($url);
    }

    /**
     * Purges cache for a specific absolute frontend URL.
     *
     * The original URL is intentionally passed through after same-origin
     * validation so trailing-slash and query-string purge behavior remains
     * observable during compatibility testing.
     *
     * @param string $url Absolute URL.
     * @return bool True when the public purge API was executed.
     */
    public function purgeUrl(string $url): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $url = trim($url);
        if ($url === '' || CacheAdapterUrlNormalizer::normalize($url) === '') {
            return false;
        }

        AdapterSignalGuard::runWithSuppressedSignals(static function () use ($url): void {
            sg_cachepress_purge_cache($url);
        });

        return true;
    }

    /**
     * Purges all cache entries through Speed Optimizer's public API.
     *
     * @return bool True when the public purge API was executed.
     */
    public function purgeAll(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        AdapterSignalGuard::runWithSuppressedSignals(static function (): void {
            sg_cachepress_purge_everything();
        });

        return true;
    }
}
