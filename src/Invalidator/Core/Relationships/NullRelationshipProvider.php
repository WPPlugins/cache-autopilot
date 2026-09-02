<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\Relationships;

use Ekesto\CacheInvalidator\Core\Contracts\RelationshipProviderInterface;

/**
 * Pre-registration fallback relationship provider.
 *
 * Performs no relationship propagation until the core WooCommerce registrar (and,
 * when available, the premium generic registrar) installs an active provider.
 */
final class NullRelationshipProvider implements RelationshipProviderInterface
{
    /**
     * @return string[]
     */
    public function resolveAffectedHosts(string $triggerPostType): array
    {
        return [];
    }

    /**
     * @return array<int,array{0:string,1:string}>
     */
    public function resolveRelationshipEdges(string $triggerPostType): array
    {
        return [];
    }

    /**
     * @return int[]
     */
    public function findHostPostIds(string $hostPostType, string $relatedPostType, int $relatedId): array
    {
        return [];
    }
}
