<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms;

use Ekesto\CacheInvalidator\BlockReferenceScanner;
use Ekesto\CacheInvalidator\ContentVisibility;
use Ekesto\CacheInvalidator\Core\PurgeCoordinator;
use Ekesto\CacheInvalidator\Integrations\Builders\BuilderDetector;
use Ekesto\CacheInvalidator\Integrations\Forms\Adapters\ContactForm7Adapter;
use Ekesto\CacheInvalidator\Integrations\Forms\Adapters\FluentFormsAdapter;
use Ekesto\CacheInvalidator\Integrations\Forms\Adapters\WPFormsAdapter;
use Ekesto\CacheInvalidator\Integrations\Structural\Core\CoreStructuralEntityClassifier;
use Ekesto\CacheInvalidator\Integrations\Structural\Core\StructuralContainerResolver;
use Ekesto\CacheInvalidator\Core\Config;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Resolves posts that embed a changed form.
 */
final class FormsUsageResolver
{
    private BuilderDetector $builderDetector;

    /**
     * Build resolver with dependencies.
     *
     * @param BuilderDetector|null $builderDetector Builder detector dependency.
     */
    public function __construct(?BuilderDetector $builderDetector = null)
    {
        $this->builderDetector = $builderDetector ?? new BuilderDetector();
    }

    /**
     * Resolve posts referencing a form ID for one adapter.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string|int           $formId Form ID value.
     * @param array<string,mixed>  $context Event context.
     * @return FormsResolutionResult
     */
    public function resolveReferencedPostIds(FormAdapterInterface $adapter, $formId, array $context = []): FormsResolutionResult
    {
        Debug::verbose(sprintf(
            'forms resolver: start adapter=%s form_id=%s',
            $adapter->key(),
            (string) $formId
        ));

        $targetIdentifiers = $this->resolveTargetIdentifiers($adapter, $formId, $context);
        if (empty($targetIdentifiers)) {
            Debug::verbose(sprintf(
                'forms resolver: skipped adapter=%s reason=empty_form_id',
                $adapter->key()
            ));
            return new FormsResolutionResult([], true, true, false, 0, 0, [], []);
        }
        $targetFormId = $targetIdentifiers[0];

        $scanPostTypes = $this->getScanPostTypes();
        if (empty($scanPostTypes)) {
            Debug::verbose(sprintf(
                'forms resolver: skipped adapter=%s reason=no_scan_post_types',
                $adapter->key()
            ));
            return new FormsResolutionResult([], true, true, false, 0, 0, [], $targetIdentifiers);
        }

        $needles = array_values(array_unique(array_filter(array_map(
            static fn($needle): string => trim((string) $needle),
            $adapter->candidateNeedles()
        ))));
        if ($needles === []) {
            return new FormsResolutionResult([], false, false, false, 0, 0, [], $targetIdentifiers);
        }

        $fluentForms = $adapter instanceof FluentFormsAdapter;
        $candidateSummary = $this->collectCandidatePostIds(
            $adapter,
            $scanPostTypes,
            $needles,
            $targetIdentifiers
        );
        $candidateIds = $candidateSummary['post_ids'];
        $scanGap = (bool) ($candidateSummary['scan_gap'] ?? false);

        $matchedPostIds = [];
        $uncertainDueToMetaTooLarge = false;
        $fieldsScanned = [];
        $candidatesScanned = 0;
        $builderKeys = [];
        $builderConfidence = [];

        foreach ($candidateIds as $postId) {
            $post = get_post($postId);
            if (!$post instanceof \WP_Post) {
                $scanGap = $scanGap || $fluentForms;
                continue;
            }
            if ($post->post_status !== 'publish' || $post->post_type === 'wp_block') {
                continue;
            }
            if ($fluentForms && (!ContentVisibility::isViewablePublicPostType($post->post_type)
                || !ContentVisibility::isPubliclyViewablePost($post))) {
                continue;
            }

            $candidatesScanned++;

            $profile = $this->builderDetector->detectForPost($post);
            $builderKeys[] = $profile->builderKey();
            $builderConfidence[] = $profile->confidence();
            $scanSummary = BlockReferenceScanner::collectCandidateScanTexts(
                $post,
                $profile,
                Config::FORMS_MAX_META_FIELD_BYTES
            );
            $fields = is_array($scanSummary['fields_scanned'] ?? null) ? $scanSummary['fields_scanned'] : [];
            $fieldsScanned = array_merge($fieldsScanned, $fields);
            $uncertainDueToMetaTooLarge = $uncertainDueToMetaTooLarge || (bool) ($scanSummary['meta_too_large'] ?? false);
            $scanTexts = is_array($scanSummary['scan_texts'] ?? null) ? $scanSummary['scan_texts'] : [];

            foreach ($scanTexts as $scanText) {
                $field = (string) ($scanText['field'] ?? '');
                $text = (string) ($scanText['text'] ?? '');
                $matchedToken = FormsReferenceMatcher::findMatchingFormId($adapter, $text, $targetIdentifiers);
                if ($matchedToken !== null) {
                    Debug::verbose(sprintf(
                        'forms resolver match: adapter=%s form_id=%s post_id=%d field=%s match_token=%s',
                        $adapter->key(),
                        $targetFormId,
                        (int) $post->ID,
                        $field,
                        $matchedToken
                    ));
                    $matchedPostIds[] = (int) $post->ID;
                    break;
                }
            }
        }

        try {
            $patternUsage = $this->resolvePatternConsumers($adapter, $targetIdentifiers, $scanPostTypes, $needles);
        } catch (\Throwable) {
            Debug::warn('Forms synced-pattern resolution failed', ['adapter' => $adapter->key(), 'form_id' => $targetFormId]);
            $patternUsage = ['post_ids' => [], 'exact_targets' => [], 'scan_gap' => true, 'uncertain' => false];
        }
        $scanGap = $scanGap || $patternUsage['scan_gap'];
        $result = new FormsResolutionResult(
            array_merge($matchedPostIds, $patternUsage['post_ids']),
            $scanGap || $uncertainDueToMetaTooLarge || $patternUsage['uncertain'],
            $scanGap,
            $uncertainDueToMetaTooLarge,
            (int) ($candidateSummary['candidates_total'] ?? 0),
            $candidatesScanned,
            $fieldsScanned,
            $targetIdentifiers,
            $patternUsage['exact_targets']
        );
        $builderCounts = array_count_values(array_filter(array_map('strval', $builderKeys)));
        $confidenceCounts = array_count_values(array_filter(array_map('strval', $builderConfidence)));

        Debug::verbose(sprintf(
            'forms resolver: done adapter=%s form_id=%s matches=%d uncertain=%s scan_gap=%s meta_too_large=%s targets=%d scanned=%d/%d',
            $adapter->key(),
            $targetFormId,
            count($result->postIds()),
            $result->uncertain() ? 'yes' : 'no',
            $scanGap ? 'yes' : 'no',
            $uncertainDueToMetaTooLarge ? 'yes' : 'no',
            count($targetIdentifiers),
            $candidatesScanned,
            (int) ($candidateSummary['candidates_total'] ?? 0)
        ), [
            'builders' => $builderCounts,
            'confidence' => $confidenceCounts,
            'target_identifiers' => $targetIdentifiers,
        ]);

        return $result;
    }

    /**
     * Verify form-bearing patterns, then resolve their public consumers in one structural traversal.
     *
     * @param FormAdapterInterface $adapter Adapter whose references are being matched.
     * @param string[] $targetIdentifiers IDs and aliases for the changed form.
     * @param string[] $scanPostTypes Public consumer scan scope.
     * @param string[] $needles Adapter content prefilter needles.
     * @return array{post_ids:int[],exact_targets:array<int,array{post_id:int,language:string,url:string}>,scan_gap:bool,uncertain:bool}
     */
    private function resolvePatternConsumers(
        FormAdapterInterface $adapter,
        array $targetIdentifiers,
        array $scanPostTypes,
        array $needles
    ): array {
        $candidates = $this->collectBaseCandidatePostIds(['wp_block'], $needles, true, Config::FORMS_MAX_CANDIDATES + 1);
        $ids = $candidates['post_ids'];
        if ($candidates['scan_gap'] || count($ids) > Config::FORMS_MAX_CANDIDATES) {
            return ['post_ids' => [], 'exact_targets' => [], 'scan_gap' => true, 'uncertain' => false];
        }

        $scanGap = false;
        $patterns = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post instanceof \WP_Post) {
                $scanGap = true;
                continue;
            }
            if ($post->post_type === 'wp_block' && $post->post_status === 'publish' && $post->post_password === ''
                && FormsReferenceMatcher::containsTargetFormIds($adapter, $post->post_content, $targetIdentifiers)
                && CoreStructuralEntityClassifier::isSyncedPattern($post)) {
                $patterns[] = $post;
            }
        }

        if ($patterns === [] || $scanGap) {
            return ['post_ids' => [], 'exact_targets' => [], 'scan_gap' => $scanGap, 'uncertain' => false];
        }

        $usage = (new StructuralContainerResolver())->resolveSyncedPatternConsumers($patterns, $scanPostTypes);
        if ($usage['uncertain']) {
            return [
                'post_ids' => [],
                'exact_targets' => [],
                'scan_gap' => $usage['uncertain_due_to_scan_gap'],
                'uncertain' => $usage['uncertain_due_to_context'],
            ];
        }

        $exact = PurgeCoordinator::validateExactPatternTargets($usage['exact_post_targets'] ?? []);

        return [
            'post_ids' => isset($usage['exact_post_targets']) ? [] : ($usage['post_ids'] ?? []),
            'exact_targets' => $exact ?? [],
            'scan_gap' => false,
            'uncertain' => $exact === null,
        ];
    }

    /**
     * Resolve normalized target identifiers for one changed form.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string|int           $formId Changed form identifier.
     * @param array<string,mixed>  $context Event context.
     * @return string[]
     */
    private function resolveTargetIdentifiers(FormAdapterInterface $adapter, $formId, array $context): array
    {
        $base = FormsReferenceMatcher::normalizeFormId((string) $formId);
        if ($base === '') {
            return [];
        }

        $targets = [$base];

        if ($adapter instanceof FormIdentifierAliasProviderInterface) {
            $aliases = $adapter->expandTargetIdentifiers($base, $context);
            if (is_array($aliases)) {
                $targets = array_merge($targets, $aliases);
            }
        }

        $fluentForms = $adapter instanceof FluentFormsAdapter;
        return array_values(array_unique(array_filter(array_map(
            static fn($id): string => FormsReferenceMatcher::normalizeIdentifier((string) $id, $fluentForms),
            $targets
        ))));
    }

    /**
     * Return post types scanned for form references.
     *
     * @return string[]
     */
    private function getScanPostTypes(): array
    {
        $publicPostTypes = get_post_types(['public' => true], 'names');
        if (!is_array($publicPostTypes)) {
            return [];
        }

        $default = array_values(array_unique(array_filter(array_map(
            static fn($postType): string => sanitize_key((string) $postType),
            $publicPostTypes
        ))));

        /**
         * Filter post types scanned for forms references.
         *
         * @param string[] $default Default public post types.
         */
        $scanPostTypes = (array) apply_filters('ekesto_ci_forms_scan_post_types', $default);

        return array_values(array_unique(array_filter(array_map(
            static fn($postType): string => sanitize_key((string) $postType),
            $scanPostTypes
        ))));
    }

    /**
     * Collect candidate IDs via content and builder metadata prefilters.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string[]             $scanPostTypes Post types to scan.
     * @param string[]             $needles Adapter content prefilter needles.
     * @param string[]             $targetIdentifiers IDs and aliases for native form hints.
     * @return array{post_ids:int[],scan_gap:bool,candidates_total:int}
     */
    private function collectCandidatePostIds(
        FormAdapterInterface $adapter,
        array $scanPostTypes,
        array $needles,
        array $targetIdentifiers
    ): array
    {
        $baseCandidates = $this->collectBaseCandidatePostIds($scanPostTypes, $needles, $adapter instanceof FluentFormsAdapter);
        $builderCandidates = [];
        if (count($baseCandidates['post_ids']) <= Config::FORMS_MAX_CANDIDATES) {
            $nativePostType = match (true) {
                $adapter instanceof ContactForm7Adapter => 'wpcf7_contact_form',
                $adapter instanceof WPFormsAdapter => 'wpforms',
                default => null,
            };
            $builderCandidates = BuilderFormUsageScanner::findCandidatePostIds(
                $scanPostTypes,
                $needles,
                Config::FORMS_MAX_CANDIDATES + 1,
                $nativePostType === null ? null : static fn(): ?\WP_Post => self::resolveNativeFormPost($targetIdentifiers, $nativePostType)
            );
        }

        $merged = array_values(array_unique(array_filter(array_map(
            'absint',
            array_merge(
                $baseCandidates['post_ids'] ?? [],
                $builderCandidates['post_ids'] ?? []
            )
        ))));

        $candidatesTotal = count($merged);
        $scanGap = (bool) ($baseCandidates['scan_gap'] ?? false)
            || (bool) ($builderCandidates['scan_gap'] ?? false);

        if ($candidatesTotal > Config::FORMS_MAX_CANDIDATES) {
            $merged = array_slice($merged, 0, Config::FORMS_MAX_CANDIDATES);
            $scanGap = true;
        }

        Debug::verbose(sprintf(
            'forms resolver candidates: adapter=%s total=%d selected=%d capped=%s scan_gap=%s',
            $adapter->key(),
            $candidatesTotal,
            count($merged),
            $candidatesTotal > Config::FORMS_MAX_CANDIDATES ? 'yes' : 'no',
            $scanGap ? 'yes' : 'no'
        ));

        return [
            'post_ids' => $merged,
            'scan_gap' => $scanGap,
            'candidates_total' => $candidatesTotal,
        ];
    }

    /**
     * Allow an entity-dependent builder hint to inspect a verified native form post.
     *
     * @param string[] $targetIdentifiers Resolved target identifiers.
     * @param string $nativePostType The form adapter's native post type.
     * @return \WP_Post|null
     */
    private static function resolveNativeFormPost(array $targetIdentifiers, string $nativePostType): ?\WP_Post
    {
        foreach ($targetIdentifiers as $identifier) {
            if (!ctype_digit($identifier) || (int) $identifier <= 0) {
                continue;
            }

            $post = get_post(absint($identifier));
            if ($post instanceof \WP_Post && $post->post_type === $nativePostType) {
                return $post;
            }
        }

        return null;
    }

    /**
     * Collect base candidates from post_content LIKE prefiltering only.
     *
     * @param string[] $scanPostTypes Post types to scan.
     * @param string[] $needles Candidate needles.
     * @param bool $checkQueryError Treat an empty result from a failed query as uncertain.
     * @param int|null $limit Optional ordered limit for a capped scan.
     * @return array{post_ids:int[],scan_gap:bool}
     */
    private function collectBaseCandidatePostIds(array $scanPostTypes, array $needles, bool $checkQueryError, ?int $limit = null): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholder lists are count-derived from fixed %s templates and all values are bound through $wpdb->prepare(); form usage scans must use live post content.
        $postTypePlaceholders = implode(',', array_fill(0, count($scanPostTypes), '%s'));

        $contentLikeSql = [];
        $contentParams = [];
        foreach ($needles as $needle) {
            $contentLikeSql[] = 'p.post_content LIKE %s';
            $contentParams[] = '%' . $wpdb->esc_like($needle) . '%';
        }

        $contentSql = sprintf('(%s)', implode(' OR ', $contentLikeSql));
        $limitSql = $limit === null ? '' : 'ORDER BY p.ID ASC LIMIT %d';
        $params = array_merge($scanPostTypes, $contentParams);
        if ($limit !== null) {
            $params[] = $limit;
        }

        $contentMatches = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.ID
                 FROM {$wpdb->posts} p
                 WHERE p.post_type IN ($postTypePlaceholders)
                   AND p.post_status = 'publish'
                   AND $contentSql
                 $limitSql",
                ...$params
            )
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (!is_array($contentMatches) || ($checkQueryError && (string) ($wpdb->last_error ?? '') !== '')) {
            return [
                'post_ids' => [],
                'scan_gap' => true,
            ];
        }

        return [
            'post_ids' => array_values(array_unique(array_filter(array_map('absint', $contentMatches)))),
            'scan_gap' => false,
        ];
    }
}
