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
     * Capture Posts date archive levels for an immutable full-run intent.
     *
     * @return array<string,bool>
     */
    public static function captureLevels(): array
    {
        $config = InvalidatorRuntime::settingsRepository()->getPostTypeConfig('post');
        $config = is_array($config) ? $config : [];

        return DateArchiveResolver::normalizeLevels([
            'year' => $config['date_archive_year_enabled'] ?? true,
            'month' => $config['date_archive_month_enabled'] ?? true,
            'day' => $config['date_archive_day_enabled'] ?? true,
        ]);
    }

    /**
     * Resolve full-warm date archive URLs from the captured enabled intent.
     *
     * The resolver rechecks permalink support at execution time, but the stored
     * setting is intentionally not reread because the full-run snapshot is immutable.
     *
     * @param array<string,bool> $levels Captured level choices.
     * @return string[]
     */
    public static function resolveUrls(array $levels = []): array
    {
        try {
            if (!class_exists(DateArchiveResolver::class)) {
                return [];
            }

            return DateArchiveResolver::discoverPublishedUrls($levels);
        } catch (\Throwable $throwable) {
            Debug::verbose('date archive discovery failed closed', [
                'error' => $throwable->getMessage(),
            ]);
            return [];
        }
    }
}
