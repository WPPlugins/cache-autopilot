<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Structural\Providers\WordPress;

use Ekesto\CacheInvalidator\BlockReferenceScanner;
use Ekesto\CacheInvalidator\ContentVisibility;
use Ekesto\CacheInvalidator\Core\EmissionHelper;
use Ekesto\CacheInvalidator\Integrations\Multilingual\PatternRenderLanguageResolverInterface;
use Ekesto\CacheInvalidator\Support\Debug;
use Ekesto\CacheInvalidator\Integrations\Multilingual\Internal\ObjectSiblingResolver;
use Ekesto\CacheInvalidator\Integrations\Structural\Core\CoreStructuralEntityClassifier;
use Ekesto\CacheInvalidator\Integrations\Structural\Providers\Contracts\StructuralContainerProviderInterface;
use Ekesto\CacheInvalidator\Integrations\Structural\Core\StructuralContainerReference;
use Ekesto\CacheInvalidator\Integrations\Structural\Core\StructuralContainerResolution;

/**
 * Structural provider for synced pattern entities.
 */
final class SyncedPatternProvider implements StructuralContainerProviderInterface
{
    private const MAX_DIAGNOSTIC_ROWS = 12;

    private int $diagnosticRows = 0;

    /** @var array<string,array{candidates:int[],locations:array,scan_gap:bool}> */
    private array $localizedScans = [];

    /**
     * Return the provider key.
     *
     * @return string
     */
    public function key(): string
    {
        return 'wp_block_pattern';
    }

    /**
     * Return structural post types classified by this provider.
     *
     * @return string[]
     */
    public function structuralPostTypes(): array
    {
        return ['wp_block'];
    }

    /**
     * Determine whether this provider owns the provided post.
     *
     * @param \WP_Post $post Post object.
     * @return bool
     */
    public function supports(\WP_Post $post): bool
    {
        return CoreStructuralEntityClassifier::isSyncedPattern($post);
    }

    /**
     * Resolve one provider-owned usage step.
     *
     * @param int $postId Structural entity ID.
     * @param PatternRenderLanguageResolverInterface|null $languageResolver Optional render-aware integration.
     * @param string|null $renderLanguage Language inherited from a nested dependency.
     * @param string[]|null $consumerPostTypes Limit discovery to published native pattern references in these public types and wp_block.
     * @return StructuralContainerResolution
     */
    public function resolveUsage(
        int $postId,
        ?PatternRenderLanguageResolverInterface $languageResolver = null,
        ?string $renderLanguage = null,
        ?array $consumerPostTypes = null
    ): StructuralContainerResolution {
        $post = get_post($postId);
        if (!$post instanceof \WP_Post || !$this->supports($post)
            || ($consumerPostTypes !== null && ($post->post_status !== 'publish' || $post->post_password !== ''))) {
            return new StructuralContainerResolution([], [], false, false, false);
        }

        if ($languageResolver !== null) {
            return $this->resolveLocalizedUsage($post, $languageResolver, $renderLanguage, $consumerPostTypes);
        }

        [$directScanPostTypes, $structuralScanPostTypes] = $this->resolveScanPostTypes($consumerPostTypes);
        $patternIds = ObjectSiblingResolver::expandObjectIds($postId, 'wp_block');
        if (empty($patternIds) || (empty($directScanPostTypes) && empty($structuralScanPostTypes))) {
            return new StructuralContainerResolution([], [], false, false, false);
        }

        $needles = $this->buildRefNeedles($patternIds);
        $publishedOnly = $consumerPostTypes !== null;
        $directCandidates = $publishedOnly ? [] : BlockReferenceScanner::findCandidatePostIdsByContentNeedles($directScanPostTypes, $needles, true);
        $structuralCandidates = BlockReferenceScanner::findCandidatePostIdsByContentNeedles(
            $publishedOnly ? array_merge($directScanPostTypes, $structuralScanPostTypes) : $structuralScanPostTypes,
            $needles,
            true,
            $publishedOnly
        );
        $adapterCandidates = $consumerPostTypes === null
            ? BlockReferenceScanner::collectBuilderContainerIds($post, array_merge($directScanPostTypes, $structuralScanPostTypes), true)
            : [];

        $directTargetIds = [];
        $structuralReferences = [];
        $hasReferences = false;
        $uncertainDueToContext = false;
        $uncertainDueToScanGap = (bool) ($directCandidates['scan_gap'] ?? false)
            || (bool) ($structuralCandidates['scan_gap'] ?? false)
            || (bool) ($adapterCandidates['scan_gap'] ?? false);

        foreach ((array) ($directCandidates['post_ids'] ?? []) as $candidateId) {
            $candidate = get_post((int) $candidateId);
            if (!$candidate instanceof \WP_Post || !ContentVisibility::hasValidResolutionStatus($candidate)) {
                continue;
            }

            if (!$this->postReferencesPattern($candidate, $patternIds)) {
                continue;
            }

            $hasReferences = true;
            if (ContentVisibility::shouldTreatAsStructuralReference($candidate)) {
                continue;
            }

            if (ContentVisibility::hasStructuralReferenceUncertainty($candidate)) {
                $uncertainDueToContext = true;
                continue;
            }

            if (ContentVisibility::canEmitPreciseTarget($candidate)) {
                $directTargetIds[] = (int) $candidate->ID;
                continue;
            }

            $uncertainDueToContext = true;
        }

        foreach ((array) ($structuralCandidates['post_ids'] ?? []) as $candidateId) {
            $candidate = get_post((int) $candidateId);
            if (!$candidate instanceof \WP_Post) {
                $uncertainDueToScanGap = $uncertainDueToScanGap || $publishedOnly;
                continue;
            }
            if (!ContentVisibility::hasValidResolutionStatus($candidate)
                || ($publishedOnly && !$this->isPublishedPatternConsumer($candidate))) {
                continue;
            }

            if (!$this->postReferencesPattern($candidate, $patternIds)) {
                continue;
            }

            $hasReferences = true;
            if (ContentVisibility::shouldTreatAsStructuralReference($candidate)) {
                if ($publishedOnly && $candidate->post_type !== 'wp_block') {
                    continue;
                }
                $structuralReferences[] = new StructuralContainerReference((int) $candidate->ID, (string) $candidate->post_type);
                continue;
            }

            if (ContentVisibility::hasStructuralReferenceUncertainty($candidate)) {
                $uncertainDueToContext = true;
                continue;
            }

            if (ContentVisibility::canEmitPreciseTarget($candidate)) {
                $directTargetIds[] = (int) $candidate->ID;
                continue;
            }

            $uncertainDueToContext = true;
        }

        $builderNeedles = $this->buildRefTextNeedles($patternIds);
        $builderLocationsByPostId = isset($adapterCandidates['storage_locations_by_post_id']) && is_array($adapterCandidates['storage_locations_by_post_id'])
            ? $adapterCandidates['storage_locations_by_post_id']
            : [];
        foreach ((array) ($adapterCandidates['post_ids'] ?? []) as $candidateId) {
            $candidate = get_post((int) $candidateId);
            if (!$candidate instanceof \WP_Post || !ContentVisibility::hasValidResolutionStatus($candidate)) {
                continue;
            }

            $storageLocations = isset($builderLocationsByPostId[(int) $candidate->ID]) && is_array($builderLocationsByPostId[(int) $candidate->ID])
                ? $builderLocationsByPostId[(int) $candidate->ID]
                : [];
            if (!BlockReferenceScanner::postContainsNeedlesInDeclaredLocations($candidate, $storageLocations, $builderNeedles)) {
                continue;
            }

            $hasReferences = true;
            if (ContentVisibility::shouldTreatAsStructuralReference($candidate)) {
                $structuralReferences[] = new StructuralContainerReference((int) $candidate->ID, (string) $candidate->post_type);
                continue;
            }

            if (ContentVisibility::hasStructuralReferenceUncertainty($candidate)) {
                $uncertainDueToContext = true;
                continue;
            }

            if (ContentVisibility::canEmitPreciseTarget($candidate)) {
                $directTargetIds[] = (int) $candidate->ID;
                continue;
            }

            $uncertainDueToContext = true;
        }

        Debug::verbose(sprintf(
            'pattern provider: post_id=%d direct=%d structural=%d uncertain_context=%s uncertain_scan_gap=%s',
            $postId,
            count($directTargetIds),
            count($structuralReferences),
            $uncertainDueToContext ? 'yes' : 'no',
            $uncertainDueToScanGap ? 'yes' : 'no'
        ));

        return new StructuralContainerResolution(
            $directTargetIds,
            $structuralReferences,
            $hasReferences,
            $uncertainDueToContext,
            $uncertainDueToScanGap
        );
    }

    /**
     * Verify the actual dependency before testing target eligibility.
     *
     * @param \WP_Post $pattern Physical pattern whose content changed.
     * @param PatternRenderLanguageResolverInterface $resolver Render-aware multilingual integration.
     * @param string|null $renderLanguage Language inherited from a nested reference.
     * @param string[]|null $consumerPostTypes Optional published native consumer scope.
     * @return StructuralContainerResolution
     */
    private function resolveLocalizedUsage(
        \WP_Post $pattern,
        PatternRenderLanguageResolverInterface $resolver,
        ?string $renderLanguage,
        ?array $consumerPostTypes
    ): StructuralContainerResolution {
        $patternId = (int) $pattern->ID;
        $patternIds = $resolver->getPatternSiblingIds($patternId);
        if ($patternIds === null) {
            return new StructuralContainerResolution([], [], false, false, true, [], 'pattern_siblings_unavailable');
        }

        $scanKey = $patternId . ':' . ($consumerPostTypes === null ? '*' : implode(',', $consumerPostTypes));
        $scan = $this->localizedScans[$scanKey] ??= $this->scanLocalizedCandidates($pattern, $patternIds, $consumerPostTypes);
        $targets = [];
        $references = [];
        $reason = '';
        $scanGap = $scan['scan_gap'];
        foreach ($scan['candidates'] as $id) {
            $candidate = get_post($id);
            if (!$candidate instanceof \WP_Post) {
                $scanGap = true;
                continue;
            }
            if (!ContentVisibility::hasValidResolutionStatus($candidate)
                || ($consumerPostTypes !== null && !$this->isPublishedPatternConsumer($candidate))) {
                continue;
            }

            $storedRefs = [];
            BlockReferenceScanner::postContainsMatchingBlock(
                $candidate,
                static function (array $block) use ($patternIds, &$storedRefs): bool {
                    $ref = self::readPatternRef($block);
                    if (in_array($ref, $patternIds, true)) {
                        $storedRefs[$ref] = $ref;
                    }
                    return false;
                }
            );
            $opaqueRefs = [];
            $locations = $scan['locations'][$id] ?? [];
            foreach ($locations !== [] ? $patternIds : [] as $ref) {
                $needles = ['"ref":' . $ref . '}', '"ref":' . $ref . ','];
                $uncheckedLocations = isset($storedRefs[$ref])
                    ? array_filter($locations, static fn(array $location): bool => $location['type'] !== 'post_content')
                    : $locations;
                if (BlockReferenceScanner::postContainsNeedlesInDeclaredLocations($candidate, $uncheckedLocations, $needles)) {
                    $opaqueRefs[$ref] = $ref;
                }
            }
            if ($storedRefs === [] && $opaqueRefs === []) {
                continue;
            }

            $isContainer = ContentVisibility::shouldTreatAsStructuralReference($candidate);
            $unknownContainer = ContentVisibility::hasStructuralReferenceUncertainty($candidate);
            // These ordinary posts cannot have a public singular cache entry.
            if (!$isContainer && !$unknownContainer && in_array($candidate->post_status, ['draft', 'pending', 'future', 'private'], true)) {
                $this->logCandidate($candidate, $patternId, null, $storedRefs + $opaqueRefs, [], 'nonpublic');
                continue;
            }
            if ($candidate->post_type === 'wp_block'
                && ($candidate->post_status !== 'publish' || $candidate->post_password !== '')) {
                continue;
            }

            $sharedContainer = $isContainer || $unknownContainer;
            $languages = $sharedContainer && $renderLanguage !== null
                ? [$renderLanguage]
                : $resolver->getPatternRenderLanguages($sharedContainer ? null : $candidate);
            $unknownLanguage = $languages === null;
            $languages ??= $renderLanguage !== null ? [$renderLanguage] : $resolver->getPatternRenderLanguages();
            if ($languages === null) {
                $reason = $reason ?: 'pattern_render_language_unavailable';
                $this->logCandidate($candidate, $patternId, null, $storedRefs + $opaqueRefs, [], $reason);
                continue;
            }
            if ($renderLanguage !== null) {
                $languages = array_intersect($languages, [$renderLanguage]);
            }

            foreach ($languages as $language) {
                $effective = [];
                foreach ($storedRefs + $opaqueRefs as $ref) {
                    $effective[$ref] = $resolver->resolvePatternReference($ref, $language);
                }
                $isMatch = in_array($patternId, $effective, true);
                $parsedMatch = in_array($patternId, array_intersect_key($effective, $storedRefs), true);
                $decision = 'different_effective_ref';
                if (!$parsedMatch && in_array(null, $effective, true)) {
                    $decision = 'pattern_effective_ref_unavailable';
                } elseif ($isMatch) {
                    if ($unknownLanguage) {
                        $decision = 'pattern_render_language_unavailable';
                    } elseif (!$parsedMatch) {
                        $decision = 'pattern_builder_scope_unverified';
                    } elseif ($isContainer || $unknownContainer) {
                        if ($candidate->post_type === 'wp_block') {
                            $references[] = new StructuralContainerReference($id, 'wp_block', $language);
                            $decision = 'nested';
                        } else {
                            $decision = 'pattern_container_scope_unverified';
                        }
                    } else {
                        $url = $resolver->withPatternLanguage($language, static function () use ($candidate, $resolver, $language): string {
                            $url = ContentVisibility::resolvePreciseUrlForPost($candidate);
                            return $url !== '' ? $resolver->mapPermalink($url, $language) : '';
                        });
                        if ($url === '' || !preg_match('#^https?://[^/]+#i', $url)) {
                            $decision = 'pattern_public_permalink_unavailable';
                        } else {
                            $targets[] = ['post_id' => $id, 'language' => $language, 'url' => $url];
                            $decision = 'accepted';
                        }
                    }
                }

                if (str_starts_with($decision, 'pattern_')) {
                    $reason = $reason ?: $decision;
                }
                $this->logCandidate($candidate, $patternId, $language, $storedRefs + $opaqueRefs, $effective, $decision);
            }
        }

        return new StructuralContainerResolution(
            array_column($targets, 'post_id'),
            $references,
            $reason !== '',
            $reason !== '',
            $scanGap,
            [],
            $reason ?: ($scanGap ? 'pattern_candidate_scan_incomplete' : ''),
            $targets
        );
    }

    /**
     * Scan once per physical pattern, even when a parent is used in multiple languages.
     *
     * @param \WP_Post $pattern Physical pattern.
     * @param int[] $patternIds Sibling IDs.
     * @param string[]|null $consumerPostTypes Optional published native consumer scope.
     * @return array{candidates:int[],locations:array,scan_gap:bool}
     */
    private function scanLocalizedCandidates(\WP_Post $pattern, array $patternIds, ?array $consumerPostTypes): array
    {
        $postTypes = array_merge(...$this->resolveScanPostTypes($consumerPostTypes));
        $content = BlockReferenceScanner::findCandidatePostIdsByContentNeedles(
            $postTypes,
            $this->buildRefNeedles($patternIds),
            true,
            $consumerPostTypes !== null
        );
        $builder = $consumerPostTypes === null ? BlockReferenceScanner::collectBuilderContainerIds($pattern, $postTypes, true) : [];

        return [
            'candidates' => ContentVisibility::normalizePostIds(array_merge($content['post_ids'], $builder['post_ids'] ?? [])),
            'locations' => $builder['storage_locations_by_post_id'] ?? [],
            'scan_gap' => $postTypes === [] || $content['scan_gap'] || ($builder['scan_gap'] ?? false),
        ];
    }

    /**
     * Log a bounded sample for one structural resolution.
     *
     * @param \WP_Post $candidate Potential consumer.
     * @param int $patternId Physical pattern being resolved.
     * @param string|null $language Frontend render language.
     * @param int[] $storedRefs Stored references.
     * @param array<int,int|null> $effective Effective IDs by stored ID.
     * @param string $decision Resolution outcome.
     * @return void
     */
    private function logCandidate(\WP_Post $candidate, int $patternId, ?string $language, array $storedRefs, array $effective, string $decision): void
    {
        if ($this->diagnosticRows >= self::MAX_DIAGNOSTIC_ROWS || !Debug::verboseEnabled()) {
            return;
        }
        ++$this->diagnosticRows;
        Debug::verbose('synced_pattern_candidate', [
            'correlation_id' => EmissionHelper::getOrCreateRequestCorrelationId(),
            'pattern_id' => $patternId,
            'candidate_id' => (int) $candidate->ID,
            'candidate_status' => $candidate->post_status,
            'render_language' => $language,
            'stored_refs' => array_slice(array_values($storedRefs), 0, 8),
            'effective_refs' => array_slice($effective, 0, 8, true),
            'decision' => $decision,
        ]);
    }

    /**
     * Resolve direct and structural scan post types.
     *
     * @param string[]|null $consumerPostTypes Optional published native consumer scope.
     * @return array{0:string[],1:string[]}
     */
    private function resolveScanPostTypes(?array $consumerPostTypes): array
    {
        $default = array_merge(
            ContentVisibility::getViewablePublicPostTypes(),
            ContentVisibility::structuralPostTypes()
        );

        /**
         * Filter post types scanned for synced-pattern references.
         *
         * @param string[] $default Default scan post types.
         */
        $scanPostTypes = (array) apply_filters('ekesto_ci_pattern_scan_post_types', $default);
        $scanPostTypes = ContentVisibility::normalizePostTypes($scanPostTypes);

        if ($consumerPostTypes !== null) {
            $direct = array_filter(array_intersect($scanPostTypes, $consumerPostTypes), [ContentVisibility::class, 'isViewablePublicPostType']);
            return [array_values($direct), ['wp_block']];
        }

        $direct = [];
        $structural = [];

        foreach ($scanPostTypes as $postType) {
            if (ContentVisibility::isViewablePublicPostType($postType)) {
                $direct[] = $postType;
                continue;
            }

            $structural[] = $postType;
        }

        $structural = array_merge($structural, ContentVisibility::structuralPostTypes());

        return [
            ContentVisibility::normalizePostTypes($direct),
            ContentVisibility::normalizePostTypes($structural),
        ];
    }

    /**
     * Check whether a native pattern reference can affect published content.
     *
     * @param \WP_Post $post Candidate page or parent pattern.
     * @return bool
     */
    private function isPublishedPatternConsumer(\WP_Post $post): bool
    {
        if ($post->post_status !== 'publish' || $post->post_password !== '') {
            return false;
        }

        return $post->post_type === 'wp_block' ? $this->supports($post) : ContentVisibility::isPubliclyViewablePost($post);
    }

    /**
     * Build post_content LIKE candidates allowing JSON whitespace before exact block verification.
     *
     * @param int[] $refIds Reference IDs.
     * @return string[]
     */
    private function buildRefNeedles(array $refIds): array
    {
        return array_values(array_map(
            static fn(int $refId): string => '%"ref"%:%' . $refId . '%',
            ContentVisibility::normalizePostIds($refIds)
        ));
    }

    /**
     * Build raw text needles for declared builder storage locations.
     *
     * @param int[] $refIds Reference IDs.
     * @return string[]
     */
    private function buildRefTextNeedles(array $refIds): array
    {
        return array_values(array_map(
            static fn(int $refId): string => '"ref":' . $refId,
            ContentVisibility::normalizePostIds($refIds)
        ));
    }

    /**
     * Check whether a post references the pattern through parsed blocks.
     *
     * @param \WP_Post $post Post object.
     * @param int[]    $patternIds Pattern IDs.
     * @return bool
     */
    private function postReferencesPattern(\WP_Post $post, array $patternIds): bool
    {
        $patternIds = ContentVisibility::normalizePostIds($patternIds);
        if (empty($patternIds)) {
            return false;
        }

        return BlockReferenceScanner::postContainsMatchingBlock(
            $post,
            static fn(array $block): bool => in_array(self::readPatternRef($block), $patternIds, true)
        );
    }

    /**
     * Read the stored numeric ID from a parsed reusable block.
     *
     * @param array<string,mixed> $block Parsed block.
     * @return int
     */
    private static function readPatternRef(array $block): int
    {
        $attrs = $block['attrs'] ?? null;
        return ($block['blockName'] ?? '') === 'core/block' && is_array($attrs)
            ? absint($attrs['ref'] ?? 0)
            : 0;
    }
}
