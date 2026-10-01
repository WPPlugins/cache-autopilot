<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\Multilingual;

use Ekesto\CacheInvalidator\Core\Contracts\MultilingualProviderInterface;
use Ekesto\CacheInvalidator\Core\Contracts\PublishedContentLanguageProviderInterface;

/**
 * Lite-safe holder for the active multilingual provider.
 *
 * Defaults to {@see NullMultilingualProvider}. The premium build swaps in a real
 * provider via {@see self::setProvider()} from a strippable Pro registrar. This
 * holder never references the premium namespace.
 */
final class MultilingualProviderRegistry
{
    /** @var MultilingualProviderInterface|null */
    private static ?MultilingualProviderInterface $provider = null;

    /**
     * Register the active multilingual provider.
     *
     * @param MultilingualProviderInterface $provider
     * @return void
     */
    public static function setProvider(MultilingualProviderInterface $provider): void
    {
        self::$provider = $provider;
    }

    /**
     * Return the active provider, falling back to the Lite-safe no-op default.
     *
     * @return MultilingualProviderInterface
     */
    public static function current(): MultilingualProviderInterface
    {
        if (self::$provider === null) {
            self::$provider = new NullMultilingualProvider();
        }

        return self::$provider;
    }
    /**
     * Apply optional language policy to bulk discovery without changing explicit targets.
     *
     * @param int[] $postIds Discovered published IDs.
     * @param string|null $language Trigger language, or current/default when absent.
     * @return int[]
     */
    public static function filterPublishedContentIds(array $postIds, ?string $language = null): array
    {
        $provider = self::current();
        return $provider instanceof PublishedContentLanguageProviderInterface
            ? $provider->filterPublishedContentIds($postIds, $language)
            : $postIds;
    }

}
