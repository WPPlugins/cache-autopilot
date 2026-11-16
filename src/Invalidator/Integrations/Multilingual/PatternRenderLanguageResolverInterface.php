<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Multilingual;

/**
 * Optional language capabilities needed to verify synced-pattern dependencies.
 */
interface PatternRenderLanguageResolverInterface extends LanguageResolverInterface
{
    /**
     * Return the physical IDs whose stored refs might render this pattern.
     *
     * @param int $patternId Changed pattern.
     * @return int[]|null Null when discovery coverage cannot be established.
     */
    public function getPatternSiblingIds(int $patternId): ?array;

    /**
     * Return possible frontend render languages, independently of the save language.
     *
     * @param \WP_Post|null $consumer Public post, or null for a shared container.
     * @return string[]|null Null when the language scope is unknown.
     */
    public function getPatternRenderLanguages(?\WP_Post $consumer = null): ?array;

    /**
     * Resolve the effective pattern ID using frontend fallback semantics.
     *
     * @param int $storedId Stored block ref.
     * @param string $language Frontend render language.
     * @return int|null Effective ID, or null if it cannot be resolved.
     */
    public function resolvePatternReference(int $storedId, string $language): ?int;

    /**
     * Run an operation in the specified language and restore the previous scope.
     *
     * @template TResult
     * @param string $language Frontend render language.
     * @param callable():TResult $operation Operation.
     * @return TResult
     */
    public function withPatternLanguage(string $language, callable $operation);
}
