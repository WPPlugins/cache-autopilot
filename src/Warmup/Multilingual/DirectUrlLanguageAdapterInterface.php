<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Multilingual;

/**
 * Marks adapters that resolve URL language without reverse-resolving a post ID.
 */
interface DirectUrlLanguageAdapterInterface extends LanguageAdapterInterface
{
}
