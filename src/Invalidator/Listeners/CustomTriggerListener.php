<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Listeners;

use Ekesto\CacheInvalidator\ContentVisibility;
use Ekesto\CacheInvalidator\Core\GlobalInvalidationExecutor;
use Ekesto\CacheInvalidator\Core\Lifecycle;
use Ekesto\CacheInvalidator\Integrations\Caching\AdapterManager;
use Ekesto\CacheInvalidator\Integrations\Caching\LiteSpeedPurgeResponseGuard;
use Ekesto\CacheInvalidator\Integrations\Multilingual\CurrentLanguageResolverInterface;
use Ekesto\CacheInvalidator\Integrations\Multilingual\LanguageResolverFactory;
use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheInvalidator\Resolvers\PageTargetResolver;
use Ekesto\CacheInvalidator\Selectors\SelectorResolver;
use Ekesto\CacheInvalidator\Support\Debug;

/** Resolve developer-selected targets when their WordPress action fires. */
final class CustomTriggerListener
{
    private const FILTER = 'ekesto_ci_custom_triggers';
    private const REASON = 'custom_trigger';
    private const MAX_DEPTH = 8;

    private static bool $registered = false;
    /** @var string[] Active invocation keys, including nested distinct events. */
    private static array $active = [];

    /**
     * Schedule registration after plugin and theme code has loaded.
     * @return void
     */
    public static function registerHooks(): void
    {
        add_action('after_setup_theme', [self::class, 'registerTriggers'], 0);
    }

    /**
     * Read the registry once and subscribe to the literal action names.
     * @return void
     */
    public static function registerTriggers(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        /** @var mixed $triggers Hook names mapped to callable resolvers and optional display labels. */
        $triggers = apply_filters(self::FILTER, []);
        if (!is_array($triggers)) {
            return;
        }

        foreach ($triggers as $hook => $definition) {
            $hook = (string) $hook;
            if (trim($hook) === '' || preg_match('/[\x00-\x1f\x7f]/', $hook)
                || in_array($hook, ['all', self::FILTER, 'ekesto_ci_invalidation_urls', 'ekesto_eci_process_queue'], true)
                || !is_array($definition) || !is_callable($definition['resolve'] ?? null)) {
                continue;
            }

            $resolve = $definition['resolve'];
            $label = is_string($definition['label'] ?? null) ? sanitize_text_field($definition['label']) : '';
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Intentionally subscribes to developer-supplied WordPress actions.
            add_action($hook, static function (...$args) use ($hook, $resolve, $label): void {
                self::handle($hook, $resolve, $label, $args);
            }, 10, PHP_INT_MAX);
        }
    }

    /**
     * Resolve and deliver one action without entering native post discovery.
     * @param string $hook Literal WordPress action name.
     * @param callable $resolve Developer resolver.
     * @param string $label Optional Warmup Log label.
     * @param array<int|string,mixed> $args Arguments supplied by WordPress.
     * @return void
     */
    private static function handle(string $hook, callable $resolve, string $label, array $args): void
    {
        if (count(self::$active) >= self::MAX_DEPTH) {
            Debug::log('custom_trigger_depth_limit', ['hook' => $hook]);
            return;
        }

        $budget = 64;
        $signature = self::argumentSignature($args, $budget);
        $invocation = $hook . ':' . ($signature ?? '');
        if ($signature !== null && in_array($invocation, self::$active, true)) {
            Debug::log('custom_trigger_reentrant', ['hook' => $hook]);
            return;
        }

        self::$active[] = $invocation;
        try {
            if (Lifecycle::isSensitiveRequest() || LiteSpeedPurgeResponseGuard::isActive()
                || !InvalidatorRuntime::settingsRepository()->isInvalidationEnabled()) {
                return;
            }
            $adapter = AdapterManager::getOperationalAdapter();
            if ($adapter === null) {
                return;
            }

            $selection = $resolve(...$args);
            if (!is_array($selection)) {
                return;
            }
            $selectors = self::normalizeSelectors($selection);
            $context = [
                'trigger_class' => self::REASON,
                'trigger_kind' => self::REASON,
                'trigger_event' => self::REASON,
                'custom_trigger_label' => $label,
            ];

            if ($selectors['intent'] === SelectorResolver::INTENT_GLOBAL) {
                Debug::log('custom_trigger_global', ['hook' => $hook]);
                $context['global_trigger_hook'] = $hook;
                $context['custom_trigger_invocation'] = $signature ?? '';
                GlobalInvalidationExecutor::executeGlobalInvalidation(
                    $adapter, LanguageResolverFactory::create(), null, self::REASON, $context
                );
                return;
            }

            $urls = self::exactUrls($selection);
            if (!$selectors['has_selectors'] && $urls === []) {
                Debug::log('custom_trigger_no_targets', ['hook' => $hook]);
                return;
            }
            $resolver = LanguageResolverFactory::create();
            $language = $resolver instanceof CurrentLanguageResolverInterface ? $resolver->getCurrentLanguage() : null;
            $postTypes = array_filter($selectors['post_types'], [ContentVisibility::class, 'isViewablePublicPostType']);
            $postIds = array_values(array_unique(array_merge(
                $selectors['post_ids'],
                PageTargetResolver::getPublishedPostIdsByPostTypes($postTypes, $language)
            )));
            $postIds = array_values(array_filter($postIds, static function (int $postId): bool {
                $post = get_post($postId);
                return $post instanceof \WP_Post && ContentVisibility::resolvePublicCacheTargetUrl($post) !== '';
            }));
            if ($postIds === [] && $urls === []) {
                Debug::log('custom_trigger_no_targets', ['hook' => $hook]);
                return;
            }

            Debug::log('custom_trigger_targeted', ['hook' => $hook, 'post_count' => count($postIds), 'url_count' => count($urls)]);
            GlobalInvalidationExecutor::executeGlobalTargeted(
                $adapter, $resolver, $language, $postIds, [], self::REASON, $context,
                exactUrls: $urls, publicPostSelection: true
            );
        } catch (\Throwable $error) {
            Debug::log('custom_trigger_failed', ['hook' => $hook, 'exception' => get_class($error)]);
        } finally {
            array_pop(self::$active);
        }
    }

    /**
     * Accept literal selector types before invoking the legacy normalizer.
     * @param array<int|string,mixed> $selection Resolver output.
     * @return array{intent:string,post_ids:int[],post_types:string[],has_selectors:bool}
     */
    private static function normalizeSelectors(array $selection): array
    {
        $selectors = array_filter($selection, static function ($selector): bool {
            if (!is_array($selector)) {
                return false;
            }
            $value = $selector['value'] ?? null;
            return match ($selector['type'] ?? null) {
                SelectorResolver::TYPE_ALL => true,
                SelectorResolver::TYPE_POST_ID => is_int($value) && $value > 0,
                SelectorResolver::TYPE_POST_TYPE => is_string($value),
                default => false,
            };
        });
        return SelectorResolver::resolve(array_values($selectors));
    }

    /**
     * Resolve exact URLs only on this selector surface.
     * @param array<int|string,mixed> $selection Resolver output.
     * @return string[]
     */
    private static function exactUrls(array $selection): array
    {
        $urls = [];
        foreach ($selection as $selector) {
            if (!is_array($selector) || ($selector['type'] ?? null) !== 'url' || !is_string($selector['value'] ?? null)) {
                continue;
            }
            $url = self::validateExactUrl($selector['value']);
            if ($url !== '') {
                $urls[] = $url;
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * Validate an exact URL before sanitization can change its destination.
     * @param string $url Candidate URL.
     * @return string Validated transport URL or an empty string.
     */
    private static function validateExactUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]|%(?![a-f0-9]{2})|%(?:2f|5c|25)/i', $url)) {
            return '';
        }
        $parts = wp_parse_url($url);
        $homeUrl = get_option('home');
        $home = wp_parse_url(is_string($homeUrl) && $homeUrl !== '' ? $homeUrl : home_url('/'));
        if (!is_array($parts) || !is_array($home) || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']))) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || $scheme !== strtolower((string) ($home['scheme'] ?? '')) || $host !== strtolower((string) ($home['host'] ?? ''))
            || ($parts['port'] ?? $defaultPort) !== ($home['port'] ?? $defaultPort)) {
            return '';
        }

        $path = rawurldecode($parts['path'] ?? '/');
        $base = rtrim(rawurldecode($home['path'] ?? '/'), '/');
        if (($path !== $base && !str_starts_with($path, $base . '/'))
            || preg_match('~[\x00-\x20\x7f?#\\\\]|//|(?:^|/)\.{1,2}(?:/|$)~', $path)
            || preg_match('~(?:^|/)(?:wp-admin|wp-json|wp-includes|wp-content|(?:wp-[^/]+|xmlrpc)\.php)(?:/|$)~i', $path)) {
            return '';
        }
        // The REST prefix can be customized. A query-based REST root is already ruled out above.
        $rest = wp_parse_url(rest_url());
        $restPath = is_array($rest) && !isset($rest['query']) ? rtrim((string) ($rest['path'] ?? ''), '/') : '';
        if ($restPath !== '' && ($path === $restPath || str_starts_with($path, $restPath . '/'))) {
            return '';
        }

        return esc_url_raw($url) === $url ? $url : '';
    }

    /**
     * Compare ordinary argument values and object identities without invoking developer code.
     * Large or recursive inputs use the independent hard depth limit.
     * @param mixed $value Argument or nested array member.
     * @param int $budget Remaining nodes.
     * @return string|null Comparison signature, when bounded.
     */
    private static function argumentSignature($value, int &$budget): ?string
    {
        if (--$budget < 0) {
            return null;
        }
        if (is_object($value)) {
            return 'object:' . spl_object_id($value);
        }
        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            return 'resource:' . (int) $value;
        }
        if (!is_array($value)) {
            return hash('sha256', serialize($value));
        }

        $members = [];
        foreach ($value as $key => $member) {
            $signature = self::argumentSignature($member, $budget);
            if ($signature === null) {
                return null;
            }
            $members[$key] = $signature;
        }
        return hash('sha256', serialize($members));
    }
}
