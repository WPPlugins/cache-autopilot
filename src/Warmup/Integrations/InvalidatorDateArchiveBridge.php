<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Integrations;

use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheInvalidator\Resolvers\DateArchiveResolver;
use Ekesto\CacheWarmup\Debug;

/**
 * Read-only bridge from full-warm planning to Invalidator date archive authority.
 */
final class InvalidatorDateArchiveBridge
{
    /**
     * Whether a new full-run intent should include date archive discovery.
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        try {
            if (
                !class_exists(InvalidatorRuntime::class)
                || !class_exists(DateArchiveResolver::class)
                || !method_exists(InvalidatorRuntime::class, 'settingsRepository')
                || !DateArchiveResolver::supportsCurrentPermalinks()
            ) {
                return false;
            }

            $config = InvalidatorRuntime::settingsRepository()->getPostTypeConfig('post');
            return is_array($config)
                && !empty($config['enabled'])
                && !empty($config['date_archives_enabled']);
        } catch (\Throwable $throwable) {
            Debug::verbose('date archive bridge disabled', [
                'error' => $throwable->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Resolve full-warm date archive URLs from the captured enabled intent.
     *
     * The resolver rechecks permalink support at execution time, but the stored
     * setting is intentionally not reread because the full-run snapshot is immutable.
     *
     * @return string[]
     */
    public static function resolveUrls(): array
    {
        try {
            if (!class_exists(DateArchiveResolver::class)) {
                return [];
            }

            return DateArchiveResolver::discoverPublishedUrls();
        } catch (\Throwable $throwable) {
            Debug::verbose('date archive discovery failed closed', [
                'error' => $throwable->getMessage(),
            ]);
            return [];
        }
    }
}
