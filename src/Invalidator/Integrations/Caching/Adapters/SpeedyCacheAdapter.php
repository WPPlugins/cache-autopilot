<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching\Adapters;

use Ekesto\CacheInvalidator\Integrations\Caching\AdapterSignalGuard;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterUrlNormalizer;
use Ekesto\CacheInvalidator\Integrations\Caching\UrlPurgeCapableAdapterInterface;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * SpeedyCache adapter.
 *
 * Uses SpeedyCache's URL primitive for local page-cache variants. Unsafe path
 * forms fail closed because the upstream implementation maps paths with glob().
 */
final class SpeedyCacheAdapter implements CacheAdapterInterface, UrlPurgeCapableAdapterInterface
{
    /**
     * Returns the adapter label.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'SpeedyCache';
    }

    /**
     * Returns the adapter key.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'speedycache';
    }

    /**
     * Checks that SpeedyCache's local URL and full-cache APIs are available.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('SPEEDYCACHE_VERSION')
            && class_exists('SpeedyCache\\Delete')
            && is_callable(['SpeedyCache\\Delete', 'url'])
            && is_callable(['SpeedyCache\\Delete', 'all_cache']);
    }

    /**
     * Returns whether SpeedyCache exposes a reliable page-cache status option.
     *
     * @return bool
     */
    public function supportsCacheStatusDetection(): bool
    {
        return true;
    }

    /**
     * Returns whether SpeedyCache page caching is enabled in saved settings.
     *
     * @return bool
     */
    public function isCacheEnabled(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $options = get_option('speedycache_options', []);

        return is_array($options) && !empty($options['status']);
    }

    /**
     * Registers no hooks because SpeedyCache exposes no reliable purge-completion signal.
     *
     * @return void
     */
    public function registerHooks(): void
    {
    }

    /**
     * Purges a post through its permalink without SpeedyCache preload side effects.
     *
     * @param int $postId Post ID.
     * @return bool True when the URL purge call was executed.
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
     * Purges all local SpeedyCache variants for one safe same-origin path.
     *
     * SpeedyCache ignores the query when mapping its cache files. The original
     * URL is passed through so the upstream API retains ownership of that rule.
     *
     * @param string $url Absolute frontend URL.
     * @return bool True when the URL purge call was executed.
     */
    public function purgeUrl(string $url): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $url = trim($url);
        if (!$this->isSafePurgeUrl($url)) {
            return false;
        }

        try {
            AdapterSignalGuard::runWithSuppressedSignals(static function () use ($url): void {
                \SpeedyCache\Delete::url($url);
            });
        } catch (\Throwable $error) {
            Debug::warn('speedycache_url_purge_exception', ['url' => $url, 'error' => $error->getMessage()]);
            return false;
        }

        return true;
    }

    /**
     * Purges all local SpeedyCache page-cache entries for the active site.
     *
     * @return bool True when the full-cache call was executed.
     */
    public function purgeAll(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            AdapterSignalGuard::runWithSuppressedSignals(static function (): void {
                \SpeedyCache\Delete::all_cache();
            });
        } catch (\Throwable $error) {
            Debug::warn('speedycache_full_purge_exception', ['error' => $error->getMessage()]);
            return false;
        }

        return true;
    }

    /**
     * Validates URL forms that cannot broaden SpeedyCache's glob-based path lookup.
     *
     * Encoded paths are rejected until their mapping against SpeedyCache's decoded
     * cache-writer paths is verified. Queries are allowed because they do not form
     * part of SpeedyCache's cache path.
     *
     * @param string $url Candidate URL.
     * @return bool
     */
    private function isSafePurgeUrl(string $url): bool
    {
        $normalized = CacheAdapterUrlNormalizer::normalize($url);
        if ($normalized === '') {
            return false;
        }

        $parts = wp_parse_url($normalized);
        if (!is_array($parts)) {
            return false;
        }

        $homeParts = wp_parse_url((string) home_url('/'));
        if (!is_array($homeParts)) {
            return false;
        }

        $host = isset($parts['host']) ? strtolower(rtrim((string) $parts['host'], '.')) : '';
        $homeHost = isset($homeParts['host']) ? strtolower(rtrim((string) $homeParts['host'], '.')) : '';
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $homePort = isset($homeParts['port']) ? (int) $homeParts['port'] : null;
        if ($host === '' || $host !== $homeHost || $port !== $homePort) {
            return false;
        }

        $path = isset($parts['path']) ? (string) $parts['path'] : '/';
        if (strpos($path, '%') !== false || strpbrk($path, '*?[\\') !== false) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
