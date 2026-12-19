<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching\Adapters;

use Ekesto\CacheAutopilot\AccessControl;
use Ekesto\CacheInvalidator\Core\EmissionHelper;
use Ekesto\CacheInvalidator\Core\GlobalInvalidationExecutor;
use Ekesto\CacheInvalidator\Core\Lifecycle;
use Ekesto\CacheInvalidator\Integrations\Caching\AdapterSignalGuard;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterUrlNormalizer;
use Ekesto\CacheInvalidator\Integrations\Caching\UrlPurgeCapableAdapterInterface;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Breeze adapter.
 *
 * Uses Breeze public purge APIs for URL and full cache purge.
 */
final class BreezeAdapter implements CacheAdapterInterface, UrlPurgeCapableAdapterInterface
{
    private const POST_PURGE_ACTION = 'post_action_clear-breeze-cache';

    /** @var int Number of Breeze REST purge callbacks currently executing. */
    private int $restPurgeDepth = 0;

    /** @var array{site_id:int,network:bool,directory:?array{int,int}}|null Toolbar purge that reached Breeze's native shutdown branch. */
    private ?array $toolbarPurge = null;

    /** @var array{site_id:int,post_id:int,post_type:string,permalink:string,url:string}|null Validated post purge. */
    private ?array $manualPostPurge = null;

    /**
     * Returns a human-readable adapter label.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'Breeze';
    }

    /**
     * Returns a unique adapter key.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'breeze';
    }

    /**
     * Returns whether Breeze purge APIs are available.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('BREEZE_VERSION');
    }

    /**
     * Returns whether Breeze supports runtime cache-status detection.
     *
     * @return bool
     */
    public function supportsCacheStatusDetection(): bool
    {
        return false;
    }

    /**
     * Returns whether Breeze cache should be treated as enabled.
     *
     * @return bool
     */
    public function isCacheEnabled(): bool
    {
        return true;
    }

    /**
     * Registers Breeze completion observers without replacing its purge calls.
     * @return void
     */
    public function registerHooks(): void
    {
        add_filter('rest_endpoints', [$this, 'observeRestPurgeEndpoint']);
        add_action('check_admin_referer', [$this, 'observeNativeAdminNonce'], 10, 2);
        add_filter('wp_redirect', [$this, 'observePostPurgeRedirect']);
        add_action('shutdown', function (): void {
            $purge = $this->toolbarPurge;
            $this->toolbarPurge = null;
            if ($purge !== null) {
                // Breeze's nonce check proves branch entry. Verify the page-cache
                // directory before treating its shutdown purge as complete.
                $this->emitCompletedFullPurge($purge['site_id'], $purge['network'], $purge['directory']);
            }
        }, 20, 0);
        add_action('breeze_clear_all_cache', function (): void {
            $siteId = get_current_blog_id();
            if ($this->restPurgeDepth > 0 || ($this->toolbarPurge['site_id'] ?? null) === $siteId
                || doing_action(self::POST_PURGE_ACTION)) {
                return;
            }

            // Run after Breeze's priority-10 purge and before its priority-999 preloader.
            $this->emitCompletedFullPurge($siteId, is_network_admin());
        }, 20, 0);
    }

    /**
     * Observe the original Breeze REST callback after WordPress authorizes and invokes it.
     * @param array<string,array<array-key,mixed>> $endpoints REST endpoint registrations.
     * @return array<string,array<array-key,mixed>>
     */
    public function observeRestPurgeEndpoint(array $endpoints): array
    {
        $route = '/breeze/v1/clear-all-cache';
        foreach ($endpoints[$route] ?? [] as $index => $handler) {
            $callback = $handler['callback'] ?? null;
            if (!is_array($callback) || !(($callback[0] ?? null) instanceof \Breeze_Api_Handler)
                || ($callback[1] ?? null) !== 'breeze_clear_cache') {
                continue;
            }

            $endpoints[$route][$index]['callback'] = function (\WP_REST_Request $request) use ($callback) {
                $siteId = get_current_blog_id();
                ++$this->restPurgeDepth;
                try {
                    $response = $callback($request);
                } finally {
                    --$this->restPurgeDepth;
                }

                if ($response instanceof \WP_REST_Response && $response->get_status() === 200) {
                    $this->emitCompletedFullPurge($siteId, is_network_admin());
                }

                return $response;
            };
        }

        return $endpoints;
    }

    /**
     * Observe Breeze reaching its native manual purge branch with a valid nonce.
     * @param string $action Nonce action passed to WordPress.
     * @param int|false $valid WordPress nonce verification result.
     * @return void
     */
    public function observeNativeAdminNonce(string $action, $valid): void
    {
        $isToolbar = $action === 'breeze_purge_cache' && doing_action('shutdown');
        $isPost = str_starts_with($action, 'clear-cache-post_') && doing_action(self::POST_PURGE_ACTION);
        if ((!$isToolbar && !$isPost) || !$valid || !is_admin() || !$this->canHandoff()) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- WordPress verified the nonce before firing this hook.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the exact GET nonce with the nonce WordPress verified from REQUEST.
        $getNonce = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce']) ? wp_unslash($_GET['_wpnonce']) : null;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalizing the verified nonce could conceal a GET and REQUEST mismatch.
        $requestNonce = isset($_REQUEST['_wpnonce']) && is_string($_REQUEST['_wpnonce']) ? wp_unslash($_REQUEST['_wpnonce']) : null;
        if ($getNonce === null || $getNonce !== $requestNonce) {
            return;
        }

        if ($isToolbar) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The toolbar flag is recognized only as the exact string '1'.
            $flag = isset($_GET['breeze_purge']) && is_string($_GET['breeze_purge']) ? wp_unslash($_GET['breeze_purge']) : '';
            if ($this->toolbarPurge === null && $flag === '1' && AccessControl::userCanManage()) {
                $siteId = get_current_blog_id();
                $network = is_network_admin();
                $this->toolbarPurge = [
                    'site_id' => $siteId,
                    'network' => $network,
                    'directory' => $this->cacheDirectoryIdentity($this->fullCachePath($siteId, $network)),
                ];
            }
            return;
        }

        $postId = isset($_GET['post']) && is_string($_GET['post']) ? intval(wp_unslash($_GET['post'])) : 0;
        if ($postId > 0 && $action === 'clear-cache-post_' . $postId) {
            $this->handleManualPostIntent();
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Validate and capture one manual post purge for the success redirect.
     * @return void
     */
    public function handleManualPostIntent(): void
    {
        if (!is_admin() || !doing_action(self::POST_PURGE_ACTION) || !$this->canHandoff()) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Validate capability and nonce before capturing the target.
        $postId = isset($_GET['post']) && is_string($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
        if ($postId === 0 || !current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, 'clear-cache-post_' . $postId)) {
            return;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $permalink = get_permalink($postId);
        $url = CacheAdapterUrlNormalizer::normalize($permalink);
        if ($url === '' || !is_string($permalink)) {
            return;
        }

        $postType = get_post_type($postId);
        $this->manualPostPurge = [
            'site_id' => get_current_blog_id(),
            'post_id' => $postId,
            'post_type' => is_string($postType) ? sanitize_key($postType) : '',
            'permalink' => $permalink,
            'url' => $url,
        ];
    }

    /**
     * Observe Breeze's success redirect before the post handler exits.
     * @param string|false $location Original redirect location.
     * @return string|false
     */
    public function observePostPurgeRedirect($location)
    {
        $purge = $this->manualPostPurge;
        if ($purge === null || !is_string($location) || !doing_action(self::POST_PURGE_ACTION)
            || $purge['site_id'] !== get_current_blog_id()) {
            return $location;
        }

        $query = wp_parse_url($location, PHP_URL_QUERY);
        parse_str(is_string($query) ? $query : '', $args);
        if (($args['breeze_post_cache'] ?? null) !== 'cleared') {
            return $location;
        }
        $this->manualPostPurge = null;

        $urls = [$purge['url']];
        if (!$this->canHandoff() || !$this->isPostHtmlCleared($purge['site_id'], $purge['permalink'])
            || !AdapterSignalGuard::shouldProcessSignal('breeze', 'post_clear:' . $purge['site_id'], 'targeted', $urls)) {
            return $location;
        }

        EmissionHelper::emit($urls, [
            'trigger_class' => 'cache_adapter',
            'trigger_event' => 'breeze_manual_post_purge',
            'trigger_post_id' => $purge['post_id'],
            'trigger_post_type' => $purge['post_type'],
            'reason' => 'cache_plugin_manual_intent',
            'source' => 'breeze',
            'trusted_source' => 'cache_adapter_single_target',
            'resolution' => 'TARGETED',
            'intent' => 'TARGETED',
        ]);

        return $location;
    }

    /**
     * Check the native post cache keys for the current site.
     * @param int $siteId Site whose post was purged.
     * @param string $permalink Raw permalink Breeze used for the cache key.
     * @return bool
     */
    private function isPostHtmlCleared(int $siteId, string $permalink): bool
    {
        if (!function_exists('breeze_get_cache_base_path')) {
            return false;
        }

        $base = rtrim(\breeze_get_cache_base_path(false, $siteId), '/\\');
        if ($base === '' || $base !== rtrim(\breeze_get_cache_base_path(), '/\\')) {
            return false;
        }

        $keys = [$permalink];
        if (function_exists('breeze_purge_local_cache_for_urls')) {
            // Newer Breeze purges slash and percent-encoding variants. Older versions
            // hash just the permalink itself. Use the same raw keys as the native purge.
            if (!str_contains($permalink, '?')) {
                $keys[] = trailingslashit($permalink);
                $keys[] = untrailingslashit($permalink);
            }
            foreach ($keys as $key) {
                [$path, $query] = array_pad(explode('?', $key, 2), 2, null);
                foreach (['strtolower', 'strtoupper'] as $hexCase) {
                    $encoded = preg_replace_callback(
                        '/%[0-9A-Fa-f]{2}|[\x80-\xFF]/',
                        static fn(array $match): string => $hexCase($match[0][0] === '%' ? $match[0] : '%' . bin2hex($match[0])),
                        $path
                    );
                    $keys[] = $encoded . ($query === null ? '' : '?' . $query);
                }
            }
        }
        foreach (array_unique($keys) as $key) {
            if (!$this->isCachePathAbsent($base . '/' . hash('sha256', $key))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dispatch one canonical global handoff for the site whose HTML cache was cleared.
     * @param int $siteId Site that initiated the purge.
     * @param bool $network Whether Breeze cleared the network cache root.
     * @param array{int,int}|null $originalDirectory Known directory identity before the toolbar clear.
     * @return void
     */
    private function emitCompletedFullPurge(int $siteId, bool $network, ?array $originalDirectory = null): void
    {
        if ($siteId !== get_current_blog_id() || !$this->canHandoff()) {
            return;
        }

        $path = $this->fullCachePath($siteId, $network);
        if ($path === '') {
            return;
        }
        if (!$this->isCachePathAbsent($path)) {
            // A synchronous Breeze preload can recreate the root before shutdown returns.
            $currentDirectory = $originalDirectory === null ? null : $this->cacheDirectoryIdentity($path);
            if ($currentDirectory === null || $currentDirectory === $originalDirectory) {
                return;
            }
        }
        if (!AdapterSignalGuard::shouldProcessSignal('breeze', 'full_clear:' . $siteId, 'global_invalidation')) {
            return;
        }

        Debug::log('cache_plugin_clear_detected', ['source' => 'breeze', 'hook' => current_filter()]);
        GlobalInvalidationExecutor::markGlobalInvalidationRun();
        EmissionHelper::emit([], [
            'trigger_class' => 'system',
            'trigger_event' => 'cache_plugin_cleared',
            'trigger_post_id' => 0,
            'trigger_post_type' => '',
            'reason' => 'cache_plugin_clear',
            'resolution' => 'GLOBAL_INVALIDATION',
            'intent' => 'GLOBAL_INVALIDATION',
            'source' => 'breeze',
        ]);
    }

    /**
     * Get Breeze's HTML directory for the site or network scope.
     * @param int $siteId Site whose cache was cleared.
     * @param bool $network Whether the native path targets the network.
     * @return string Directory path or an empty string when unavailable.
     */
    private function fullCachePath(int $siteId, bool $network): string
    {
        return function_exists('breeze_get_cache_base_path')
            ? rtrim(\breeze_get_cache_base_path($network, $siteId), '/\\')
            : '';
    }

    /**
     * Record a local directory's identity to detect replacement by Breeze preload.
     * @param string $path Breeze cache directory path.
     * @return array{int,int}|null Device and inode, when available.
     */
    private function cacheDirectoryIdentity(string $path): ?array
    {
        if ($path === '') {
            return null;
        }
        clearstatcache(true, $path);
        if (!is_dir($path) || is_link($path)) {
            return null;
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A concurrent purge can remove the directory before stat().
        $stat = @stat($path);
        return $stat !== false && $stat['ino'] > 0 ? [$stat['dev'], $stat['ino']] : null;
    }

    /**
     * Read the disk state again after Breeze's synchronous HTML deletion attempt.
     * @param string $path Breeze cache directory or cache key path.
     * @return bool
     */
    private function isCachePathAbsent(string $path): bool
    {
        clearstatcache(true, $path);
        return !file_exists($path) && !is_link($path);
    }

    /**
     * Check whether inbound Breeze completion can run in the current request.
     * @return bool
     */
    private function canHandoff(): bool
    {
        return $this->isAvailable() && !AdapterSignalGuard::isSuppressed() && !Lifecycle::isSensitiveRequest();
    }

    /**
     * Purges cache for a specific post ID by resolving and purging its permalink URL.
     *
     * @param int $postId Post/page ID to purge.
     * @return bool True when purge call was executed.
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

        $url = trim($url);
        if ($url === '') {
            return false;
        }

        return $this->purgeUrl($url);
    }

    /**
     * Purges cache for a specific absolute URL.
     *
     * @param string $url Absolute URL.
     * @return bool True when purge call was executed.
     */
    public function purgeUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }

        if (!$this->isAvailable()) {
            return false;
        }

        $hasLocalUrlPurge = function_exists('breeze_varnish_purge_cache');
        $hasCloudflareUrlPurge = class_exists('Breeze_CloudFlare_Helper')
            && method_exists('Breeze_CloudFlare_Helper', 'purge_cloudflare_cache_urls');

        if (!$hasLocalUrlPurge && !$hasCloudflareUrlPurge) {
            return false;
        }

        AdapterSignalGuard::runWithSuppressedSignals(static function () use (
            $url,
            $hasLocalUrlPurge,
            $hasCloudflareUrlPurge
        ): void {
            if ($hasLocalUrlPurge) {
                \breeze_varnish_purge_cache($url);
            }

            if ($hasCloudflareUrlPurge) {
                \Breeze_CloudFlare_Helper::purge_cloudflare_cache_urls([$url]);
            }
        });

        return true;
    }

    /**
     * Purges all cache entries for the active site.
     *
     * @return bool True when purge call was executed.
     */
    public function purgeAll(): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        AdapterSignalGuard::runWithSuppressedSignals(static function (): void {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External Breeze cache plugin hook required for adapter interoperability.
            do_action('breeze_clear_all_cache');
        });

        return true;
    }
}
