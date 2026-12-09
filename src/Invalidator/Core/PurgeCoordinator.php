<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core;

use Ekesto\CacheInvalidator\ContentVisibility;
use Ekesto\CacheInvalidator\Integrations\Caching\CacheAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Caching\LiteSpeedHttpPurgeDelivery;
use Ekesto\CacheInvalidator\Integrations\Caching\UrlPurgeCapableAdapterInterface;
use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheInvalidator\Integrations\Multilingual\FanoutPolicy;
use Ekesto\CacheInvalidator\Integrations\Multilingual\ArchiveAwareLanguageResolverInterface;
use Ekesto\CacheInvalidator\Integrations\Multilingual\LanguageResolverInterface;
use Ekesto\CacheInvalidator\Integrations\Multilingual\PatternRenderLanguageResolverInterface;
use Ekesto\CacheInvalidator\Integrations\Multilingual\ResolverMetadataInterface;
use Ekesto\CacheInvalidator\Resolvers\LocalizedArchivePaginationResolver;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Coordinates purging ID and URL targets with adapter capability awareness.
 */
final class PurgeCoordinator
{
    /**
     * Purges post ID targets and URL targets, then returns a normalized result.
     *
     * @param int[]                           $postIds Post IDs to purge.
     * @param string[]                        $urls Absolute URLs to purge (if supported).
     * @param CacheAdapterInterface           $adapter Active adapter.
     * @param LanguageResolverInterface|null  $resolver Language resolver.
     * @param string|null                     $triggerLanguage Trigger language code.
     * @param array<string,mixed>             $triggerContext Trigger context.
     * @return array<string,mixed> Result payload.
     */
    public static function purgeTargets(
        array $postIds,
        array $urls,
        CacheAdapterInterface $adapter,
        ?LanguageResolverInterface $resolver,
        ?string $triggerLanguage,
        array $triggerContext
    ): array {
        if (LiteSpeedHttpPurgeDelivery::supportsPreparedDelivery($adapter)) {
            $plan = self::prepareTargets($postIds, $urls, $adapter, $resolver, $triggerLanguage, $triggerContext);
            $execution = self::executePrepared($plan);
            $confirmed = !empty($execution['confirmed']);
            return array_merge($plan, $execution, [
                'delivery_pending' => false,
                'emitted_urls' => $confirmed ? $plan['candidate_emission_urls'] : [],
                'candidate_emission_urls' => $confirmed ? $plan['candidate_emission_urls'] : [],
                'litespeed_http_delivery_confirmed' => $confirmed,
            ]);
        }
        return self::resolveTargets($postIds, $urls, $adapter, $resolver, $triggerLanguage, $triggerContext, false);
    }

    /**
     * Prepare targeted delivery; other adapters retain their immediate purge behavior.
     *
     * @param int[] $postIds Post ids.
     * @param string[] $urls Urls.
     * @param CacheAdapterInterface $adapter Adapter.
     * @param LanguageResolverInterface|null $resolver Resolver.
     * @param string|null $triggerLanguage Trigger language.
     * @param array<string,mixed> $triggerContext Trigger context.
     * @param string[] $purgeOnlyUrls Exact retired URLs to purge without fanout or warmup.
     * @param string[] $exactUrls Current URLs to purge and emit without language expansion.
     * @param bool $publicPostSelection Preserve and validate explicitly selected public content.
     * @return array<string,mixed> Result.
     */
    public static function prepareTargets(
        array $postIds,
        array $urls,
        CacheAdapterInterface $adapter,
        ?LanguageResolverInterface $resolver,
        ?string $triggerLanguage,
        array $triggerContext,
        array $purgeOnlyUrls = [],
        array $exactUrls = [],
        bool $publicPostSelection = false
    ): array {
        return self::resolveTargets($postIds, $urls, $adapter, $resolver, $triggerLanguage, $triggerContext, true, $purgeOnlyUrls, $exactUrls, $publicPostSelection);
    }

    /**
     * Resolve targets.
     *
     * @param int[] $postIds Post ids.
     * @param string[] $urls Urls.
     * @param CacheAdapterInterface $adapter Adapter.
     * @param LanguageResolverInterface|null $resolver Resolver.
     * @param string|null $triggerLanguage Trigger language.
     * @param array<string,mixed> $triggerContext Trigger context.
     * @param bool $prepare Prepare.
     * @param string[] $purgeOnlyUrls Exact retired URLs to purge without fanout or warmup.
     * @param string[] $exactUrls Current URLs to purge and emit without language expansion.
     * @param bool $publicPostSelection Preserve and validate explicitly selected public content.
     * @return array<string,mixed> Result.
     */
    private static function resolveTargets(
        array $postIds,
        array $urls,
        CacheAdapterInterface $adapter,
        ?LanguageResolverInterface $resolver,
        ?string $triggerLanguage,
        array $triggerContext,
        bool $prepare,
        array $purgeOnlyUrls = [],
        array $exactUrls = [],
        bool $publicPostSelection = false
    ): array {
        $postIds = array_values(array_unique(array_filter(array_map('absint', $postIds), static fn(int $id): bool => $id > 0)));
        $urls = array_values(array_unique(array_filter(array_map(static fn($url): string => trim((string) $url), $urls))));

        // These inputs belong to post-save preparation, outside the public filter context.
        $configuredTargets = $triggerContext['_configured_post_targets'] ?? null;
        $singularFallback = $triggerContext['_singular_self_fallback'] ?? '';
        unset($triggerContext['_configured_post_targets'], $triggerContext['_singular_self_fallback']);
        $fanoutContext = self::buildFanoutContext($triggerContext);
        // Published post IDs are content targets even for taxonomy or deferred triggers.
        if ($postIds !== [] && !in_array(strtolower((string) ($fanoutContext['intent'] ?? '')), ['global', 'global_invalidation'], true)) {
            $fanoutContext['intent'] = 'content';
        }
        $normalizedTriggerLanguage = is_string($triggerLanguage) ? trim($triggerLanguage) : '';
        if ($normalizedTriggerLanguage !== '') {
            $fanoutContext['trigger_language'] = $normalizedTriggerLanguage;
        }
        $fanoutContext['resolver_available'] = $resolver !== null;
        $fanoutContext['trigger_language_available'] = $normalizedTriggerLanguage !== '';
        if ($resolver instanceof ResolverMetadataInterface) {
            $fanoutContext['resolver_key'] = $resolver->getResolverKey();
        }

        $effectiveTriggerLanguage = $normalizedTriggerLanguage !== '' ? $normalizedTriggerLanguage : null;
        $targetMode = FanoutPolicy::resolveMode($fanoutContext, true);
        $preserveResolvedPostIds = $targetMode === FanoutPolicy::MODE_RESOLVED_TARGETS
            || ($publicPostSelection && $targetMode === FanoutPolicy::MODE_SAME_LANGUAGE);
        $fanoutMode = $preserveResolvedPostIds ? FanoutPolicy::MODE_SAME_LANGUAGE : $targetMode;
        $fanoutLanguages = FanoutPolicy::resolveTargetLanguages($resolver, $effectiveTriggerLanguage, $fanoutContext, $fanoutMode);
        $configuredResult = [];
        if (
            $configuredTargets !== null
            && $targetMode === FanoutPolicy::MODE_RESOLVED_TARGETS
            && ($fanoutContext['resolver_key'] ?? '') === 'wpml'
            && $resolver !== null && $resolver->isActive()
            && $effectiveTriggerLanguage !== null
        ) {
            $localizedIds = self::localizeConfiguredPages($configuredTargets['ids'], $resolver, $effectiveTriggerLanguage);
            $configuredOnlyIds = array_diff($configuredTargets['ids'], $configuredTargets['independent_ids']);
            $postIds = TrustDecider::normalizePostIds(array_merge(array_diff($postIds, $configuredOnlyIds), $localizedIds));
            $configuredResult['localized_configured_post_ids'] = $localizedIds;
        }

        $paginationUrls = [];
        $paginationContext = [];
        $localizedPagination = false;
        $paginationTargets = is_array($triggerContext['archive_pagination_targets'] ?? null)
            ? $triggerContext['archive_pagination_targets']
            : [];
        $sourcePaginationUrls = is_array($triggerContext['archive_pagination_urls'] ?? null)
            ? $triggerContext['archive_pagination_urls']
            : [];

        if ($resolver instanceof ArchiveAwareLanguageResolverInterface && $paginationTargets !== []) {
            $localizedPagination = true;
            $normalUrls = array_values(array_diff($urls, $sourcePaginationUrls));
            $expandedUrls = FanoutPolicy::expandUrls($normalUrls, $resolver, $fanoutLanguages);
            $pagination = LocalizedArchivePaginationResolver::resolve(
                $paginationTargets,
                $resolver,
                $fanoutLanguages
            );
            $paginationUrls = array_values(array_diff($pagination['urls'], $expandedUrls));
            $paginationContext = array_intersect_key(
                $pagination['context'],
                array_fill_keys($paginationUrls, true)
            );
            $expandedUrls = array_values(array_unique(array_merge($expandedUrls, $paginationUrls)));
        } else {
            $expandedUrls = FanoutPolicy::expandUrls($urls, $resolver, $fanoutLanguages);
        }

        if (
            ($fanoutContext['trigger_kind'] ?? '') === 'template_archive'
            && $fanoutMode === FanoutPolicy::MODE_ALL_LANGUAGES
            && !empty($fanoutLanguages)
            && !empty($urls)
            && count($expandedUrls) <= count($urls)
        ) {
            Debug::log('multilingual_url_fanout_unexpanded', [
                'trigger_kind' => 'template_archive',
                'trigger_class' => sanitize_key((string) ($fanoutContext['trigger_class'] ?? '')),
                'canonical_url_count' => count($urls),
                'expanded_url_count' => count($expandedUrls),
                'fanout_mode' => $fanoutMode,
                'fanout_languages' => $fanoutLanguages,
                'trigger_post_id' => (int) ($fanoutContext['trigger_post_id'] ?? 0),
                'trigger_post_type' => sanitize_key((string) ($fanoutContext['trigger_post_type'] ?? '')),
            ]);
        }

        if ($exactUrls !== []) {
            $expandedUrls = array_values(array_unique(array_merge($expandedUrls, $exactUrls)));
        }
        $purgeUrls = $expandedUrls;
        if (is_string($singularFallback) && $singularFallback !== '') {
            $fallbackPurgeUrls = FanoutPolicy::expandUrls([$singularFallback], $resolver, $fanoutLanguages);
            $purgeUrls = array_values(array_unique(array_merge($purgeUrls, $fallbackPurgeUrls)));
            if (ContentVisibility::isPublicCacheTargetUrl($singularFallback)) {
                $eligibleFallbackUrls = array_filter($fallbackPurgeUrls, [ContentVisibility::class, 'isPublicCacheTargetUrl']);
                $expandedUrls = array_values(array_unique(array_merge($expandedUrls, $eligibleFallbackUrls)));
            }
        }
        if ($purgeOnlyUrls !== []) {
            $purgeUrls = array_values(array_unique(array_merge($purgeUrls, $purgeOnlyUrls)));
        }
        if ($prepare && LiteSpeedHttpPurgeDelivery::supportsPreparedDelivery($adapter)) {
            $plan = self::prepareResolvedTargets($postIds, $purgeUrls, $adapter, $resolver, $fanoutLanguages, $preserveResolvedPostIds, $publicPostSelection);
            return array_merge($plan, [
                'candidate_emission_urls' => array_values(array_unique(array_merge($plan['post_urls'], $expandedUrls))),
                'fanout_mode' => $fanoutMode,
                'fanout_languages' => $fanoutLanguages,
                'preserve_resolved_post_ids' => $preserveResolvedPostIds,
                'pagination_urls' => $paginationUrls,
                'pagination_context' => $paginationContext,
                'localized_pagination' => $localizedPagination,
            ], $configuredResult);
        }
        $deliveryRequired = LiteSpeedHttpPurgeDelivery::requiresHttpDelivery($adapter);
        $execution = $deliveryRequired && !$preserveResolvedPostIds
            ? LiteSpeedHttpPurgeDelivery::deliverTargets($postIds, $purgeUrls, $fanoutLanguages)
            : self::executeResolvedTargets($postIds, $purgeUrls, $adapter, $resolver, $fanoutLanguages, $preserveResolvedPostIds, $publicPostSelection);

        $deliveryConfirmed = !$deliveryRequired || !empty($execution['confirmed']);
        $postUrls = is_array($execution['post_urls'] ?? null) ? $execution['post_urls'] : [];
        $purgedUrlsDirectly = is_array($execution['purged_urls_directly'] ?? null)
            ? $execution['purged_urls_directly']
            : [];
        $purgeSkippedUrls = is_array($execution['purge_skipped_urls'] ?? null)
            ? $execution['purge_skipped_urls']
            : [];
        $emittedUrls = $deliveryConfirmed
            ? array_values(array_unique(array_filter(array_merge($postUrls, $expandedUrls))))
            : [];

        return [
            'post_ids' => $postIds,
            'post_urls' => array_values(array_unique(array_filter($postUrls))),
            'url_targets' => $expandedUrls,
            'purged_urls_directly' => array_values(array_unique(array_filter($purgedUrlsDirectly))),
            'purge_skipped_urls' => array_values(array_unique(array_filter($purgeSkippedUrls))),
            'emitted_urls' => $emittedUrls,
            'candidate_emission_urls' => $emittedUrls,
            'fanout_mode' => $fanoutMode,
            'fanout_languages' => $fanoutLanguages,
            'preserve_resolved_post_ids' => $preserveResolvedPostIds,
            'pagination_urls' => $paginationUrls,
            'pagination_context' => $paginationContext,
            'localized_pagination' => $localizedPagination,
            'litespeed_http_delivery_required' => $deliveryRequired,
            'litespeed_http_delivery_confirmed' => $deliveryConfirmed,
        ] + $configuredResult;
    }

    /**
     * Resolve selected page groups to existing pages in the trigger language.
     *
     * @param int[] $pageIds Configured page IDs.
     * @param LanguageResolverInterface $resolver Active WPML resolver.
     * @param string $language Trigger language.
     * @return int[]
     */
    private static function localizeConfiguredPages(array $pageIds, LanguageResolverInterface $resolver, string $language): array
    {
        $localized = [];
        foreach ($pageIds as $pageId) {
            $translatedId = $resolver->mapObjectId($pageId, 'page', $language);
            if ($translatedId !== null && get_post_type($translatedId) === 'page'
                && $resolver->getTriggerLanguage($translatedId) === $language) {
                $localized[] = $translatedId;
            }
        }

        return TrustDecider::normalizePostIds($localized);
    }

    /**
     * Prepare supplemental already-resolved async targets without another fanout pass.
     *
     * @param int[] $postIds Post ids.
     * @param string[] $urls Urls.
     * @param CacheAdapterInterface $adapter Adapter.
     * @param LanguageResolverInterface|null $resolver Resolver.
     * @param string[] $languages Languages.
     * @param bool $preserveResolvedPostIds Keep each resolved post in its own language.
     * @param bool $publicPostSelection Restrict delivery to valid public post targets.
     * @return array<string,mixed> Result.
     */
    public static function prepareResolvedTargets(
        array $postIds,
        array $urls,
        CacheAdapterInterface $adapter,
        ?LanguageResolverInterface $resolver,
        array $languages,
        bool $preserveResolvedPostIds = false,
        bool $publicPostSelection = false
    ): array {
        if (!LiteSpeedHttpPurgeDelivery::supportsPreparedDelivery($adapter)) {
            $result = self::executeResolvedTargets($postIds, $urls, $adapter, $resolver, $languages, $preserveResolvedPostIds, $publicPostSelection);
            $result['candidate_emission_urls'] = array_values(array_unique(array_merge($result['post_urls'], $urls)));
            return $result;
        }
        return self::planResolvedTargets($postIds, $urls, $resolver, $languages, $preserveResolvedPostIds, $publicPostSelection);
    }

    /**
     * Pure immutable planning seam, also used by the legacy HTTP entrypoint.
     *
     * @param int[] $postIds Post ids.
     * @param string[] $urls Urls.
     * @param LanguageResolverInterface|null $resolver Resolver.
     * @param string[] $languages Languages.
     * @param bool $preserveResolvedPostIds Keep each resolved post in its own language.
     * @param bool $publicPostSelection Restrict delivery to valid public post targets.
     * @return array<string,mixed> Result.
     */
    public static function planResolvedTargets(
        array $postIds,
        array $urls,
        ?LanguageResolverInterface $resolver,
        array $languages,
        bool $preserveResolvedPostIds = false,
        bool $publicPostSelection = false
    ): array {
        $posts = InvalidationEngine::preparePostTargets($postIds, $resolver, $languages, $preserveResolvedPostIds, $publicPostSelection);
        $operations = $posts['operations'];
        foreach ($urls as $url) {
            $operations[] = ['kind' => 'url', 'url' => $url, 'language' => null];
        }
        return [
            'delivery_pending' => true,
            'operations' => $operations,
            'post_ids' => $postIds,
            'post_urls' => $posts['post_urls'],
            'url_targets' => $urls,
            'candidate_emission_urls' => array_values(array_unique(array_merge($posts['post_urls'], $urls))),
            'emitted_urls' => [],
            'purged_urls_directly' => [],
            'purge_skipped_urls' => [],
            'litespeed_http_delivery_required' => true,
            'litespeed_http_delivery_confirmed' => false,
        ];
    }

    /**
     * Prepare verified synced-pattern targets without expanding their IDs or URLs.
     *
     * @param array<int,array{post_id:int,language:string,url:string}> $targets Verified public consumers.
     * @param CacheAdapterInterface $adapter Active cache adapter.
     * @param PatternRenderLanguageResolverInterface $resolver Pattern language resolver.
     * @return array<string,mixed> Standard purge plan and emission URLs.
     */
    public static function prepareExactPatternTargets(
        array $targets,
        CacheAdapterInterface $adapter,
        PatternRenderLanguageResolverInterface $resolver
    ): array {
        $prepared = LiteSpeedHttpPurgeDelivery::supportsPreparedDelivery($adapter);
        $operations = [];
        $postUrls = [];
        $languages = [];
        $purgeResults = [];
        foreach ($targets as $target) {
            $id = $target['post_id'];
            $language = $target['language'];
            $key = $id . ':' . $language;
            if (!array_key_exists($key, $purgeResults)) {
                if ($prepared) {
                    $operations[] = ['kind' => 'post', 'post_id' => $id, 'language' => $language];
                }
                $purgeResults[$key] = $prepared || $resolver->withPatternLanguage(
                    $language,
                    static fn(): bool => $adapter->purgePostId($id)
                );
            }
            if ($purgeResults[$key]) {
                $postUrls[] = $target['url'];
                $languages[] = $language;
            }
        }
        $postUrls = array_values(array_unique($postUrls));

        return [
            'delivery_pending' => $prepared,
            'operations' => $operations,
            'url_targets' => [],
            'post_urls' => $postUrls,
            'candidate_emission_urls' => $postUrls,
            'fanout_mode' => FanoutPolicy::MODE_SAME_LANGUAGE,
            'fanout_languages' => [],
            'exact_target_languages' => array_values(array_unique($languages)),
        ];
    }

    /**
     * Validate and deduplicate exact targets, including queued data from earlier requests.
     *
     * @param mixed $targets Serialized or newly resolved targets.
     * @return array<int,array{post_id:int,language:string,url:string}>|null Null for an invalid payload.
     */
    public static function validateExactPatternTargets($targets): ?array
    {
        if (!is_array($targets)) {
            return null;
        }
        $unique = [];
        foreach ($targets as $target) {
            if (!is_array($target)) {
                return null;
            }
            $id = $target['post_id'] ?? null;
            $language = $target['language'] ?? null;
            $url = $target['url'] ?? null;
            $parts = is_string($url) ? wp_parse_url($url) : false;
            if (!is_int($id) || $id <= 0 || !is_string($language) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $language)
                || !is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                return null;
            }
            $unique[$id . ':' . $language . ':' . $url] = ['post_id' => $id, 'language' => $language, 'url' => $url];
        }

        return array_values($unique);
    }

    /**
     * Durable handoff is distinct from delivery confirmation and warmup emission.
     *
     * @param array<string,mixed> $plan Plan.
     * @param string[] $urls Urls.
     * @param array<string,mixed> $context Context.
     * @param bool $purgeOnly Submit operations without preparing or emitting a warmup payload.
     * @return bool Result.
     */
    public static function submitPrepared(array $plan, array $urls, array $context, bool $purgeOnly = false): bool
    {
        if (empty($plan['delivery_pending'])) {
            if (!$purgeOnly) {
                EmissionHelper::emit($urls, $context);
            }
            return true;
        }
        try {
            return LiteSpeedHttpPurgeDelivery::submitPrepared($plan, $purgeOnly ? [] : EmissionHelper::preparePayload($urls, $context));
        } catch (\Throwable $error) {
            Debug::error('LiteSpeed targeted delivery preparation failed', ['reason' => 'payload_preparation_exception']);
            return false;
        }
    }

    /**
     * Synchronous compatibility boundary for callers requiring delivery results immediately.
     *
     * @param array<string,mixed> $plan Plan.
     * @return array<string,mixed> Result.
     */
    public static function executePrepared(array $plan): array
    {
        return empty($plan['delivery_pending']) ? $plan : LiteSpeedHttpPurgeDelivery::executePrepared($plan);
    }

    /**
     * Combine one async processor pass into one final delivery and emission.
     *
     * @param array<int,array<string,mixed>> $plans Plans.
     * @return array<string,mixed> Result.
     */
    public static function combinePrepared(array $plans): array
    {
        $combined = ['operations' => [], 'url_targets' => [], 'delivery_pending' => false];
        foreach ($plans as $plan) {
            if (!empty($plan['delivery_pending'])) {
                $combined['delivery_pending'] = true;
                $combined['operations'] = array_merge($combined['operations'], $plan['operations']);
                $combined['url_targets'] = array_merge($combined['url_targets'], $plan['url_targets']);
            }
        }
        $combined['url_targets'] = array_values(array_unique($combined['url_targets']));
        return $combined;
    }

    /**
     * Execute already-resolved post ID and URL targets in the current request.
     *
     * @param int[]                           $postIds Post IDs to purge.
     * @param string[]                        $urls Resolved URLs to purge.
     * @param CacheAdapterInterface           $adapter Active adapter.
     * @param LanguageResolverInterface|null  $resolver Language resolver.
     * @param string[]                        $fanoutLanguages Pre-resolved language codes.
     * @param bool                            $preserveResolvedPostIds Keep each resolved post in its own language.
     * @param bool                            $publicPostSelection Restrict delivery to valid public post targets.
     * @return array<string,mixed> Execution result.
     */
    public static function executeResolvedTargets(
        array $postIds,
        array $urls,
        CacheAdapterInterface $adapter,
        ?LanguageResolverInterface $resolver,
        array $fanoutLanguages,
        bool $preserveResolvedPostIds = false,
        bool $publicPostSelection = false
    ): array {
        if (LiteSpeedHttpPurgeDelivery::supportsPreparedDelivery($adapter)) {
            return self::executePrepared(self::planResolvedTargets($postIds, $urls, $resolver, $fanoutLanguages, $preserveResolvedPostIds, $publicPostSelection));
        }
        $postUrls = $postIds === []
            ? []
            : InvalidationEngine::purgePostIds($postIds, $adapter, $resolver, $fanoutLanguages, $preserveResolvedPostIds, $publicPostSelection);
        $purgedUrlsDirectly = [];
        $purgeSkippedUrls = [];

        if ($urls !== []) {
            if ($adapter instanceof UrlPurgeCapableAdapterInterface) {
                foreach ($urls as $url) {
                    if ($adapter->purgeUrl($url)) {
                        $purgedUrlsDirectly[] = $url;
                    } else {
                        $purgeSkippedUrls[] = $url;
                    }
                }
            } else {
                $purgeSkippedUrls = $urls;
            }
        }

        return [
            'confirmed' => true,
            'post_urls' => array_values(array_unique(array_filter($postUrls))),
            'purged_urls_directly' => array_values(array_unique(array_filter($purgedUrlsDirectly))),
            'purge_skipped_urls' => array_values(array_unique(array_filter($purgeSkippedUrls))),
        ];
    }

    /**
     * Build normalized fanout context with settings defaults.
     *
     * @param array<string,mixed> $triggerContext Trigger context.
     * @return array<string,mixed>
     */
    private static function buildFanoutContext(array $triggerContext): array
    {
        $context = $triggerContext;
        if (($context['trigger_kind'] ?? '') === 'custom_trigger') {
            unset($context['custom_trigger_label']);
        }

        $context['trigger_class'] = sanitize_key((string) ($context['trigger_class'] ?? ''));
        $context['trigger_kind'] = sanitize_key((string) ($context['trigger_kind'] ?? ''));
        $context['trigger_post_type'] = sanitize_key((string) ($context['trigger_post_type'] ?? ''));
        $context['trigger_post_id'] = absint($context['trigger_post_id'] ?? 0);

        $global = InvalidatorRuntime::settingsRepository()->getGlobalInvalidation();
        $context['multilingual_fanout_post_triggers_enabled'] = (bool) (
            $context['multilingual_fanout_post_triggers_enabled']
            ?? $global['multilingual_fanout_post_triggers_enabled']
            ?? false
        );
        $context['multilingual_fanout_non_post_triggers_enabled'] = (bool) (
            $context['multilingual_fanout_non_post_triggers_enabled']
            ?? $global['multilingual_fanout_non_post_triggers_enabled']
            ?? true
        );

        return $context;
    }
}
