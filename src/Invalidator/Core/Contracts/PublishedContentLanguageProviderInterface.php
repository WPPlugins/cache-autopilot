<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\Contracts;

/** Optional multilingual policy for bulk content discovery; explicit targets are preserved. */
interface PublishedContentLanguageProviderInterface
{
    /**
     * Restrict discovered IDs to the effective content language when fanout is disabled.
     *
     * @param int[] $postIds Published IDs discovered without language filtering.
     * @param string|null $language Trigger language, or null for current/default language.
     * @return int[]
     */
    public function filterPublishedContentIds(array $postIds, ?string $language): array;
}
