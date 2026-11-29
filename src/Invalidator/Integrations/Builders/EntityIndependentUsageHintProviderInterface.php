<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Builders;

use Ekesto\CacheInvalidator\BuilderUsageHint;

/**
 * Optional capability for builder storage that can be discovered without a changed post.
 */
interface EntityIndependentUsageHintProviderInterface extends UsageContainerCapableInterface
{
    /**
     * Declare the same candidate scope and storage for every changed entity.
     *
     * @return BuilderUsageHint[]
     */
    public function usageHints(): array;
}
