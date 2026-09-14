<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Integrations;

use Ekesto\CacheInvalidator\Resolvers\ArchivePaginationResolver;
use Ekesto\CacheInvalidator\Resolvers\ArchivePaginationUrlGenerator;
use Ekesto\CacheWarmup\Debug;

/**
 * Read-only bridge from warmup planning to Invalidator archive pagination authority.
 */
final class InvalidatorArchivePaginationBridge
{
    /** @return array<string,array<string,mixed>> */
    public static function captureSettings(): array
    {
        try {
            return class_exists(ArchivePaginationResolver::class)
                ? ArchivePaginationResolver::captureSettings()
                : [];
        } catch (\Throwable $throwable) {
            Debug::verbose('archive pagination settings bridge disabled', [
                'error' => $throwable->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * @param array<string,array<string,mixed>> $snapshot
     * @return string[]
     */
    public static function resolveUrls(array $snapshot): array
    {
        try {
            return class_exists(ArchivePaginationResolver::class)
                ? ArchivePaginationResolver::resolveFullWarmupUrls($snapshot)
                : [];
        } catch (\Throwable $throwable) {
            Debug::verbose('archive pagination discovery failed closed', [
                'error' => $throwable->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Resolve pagination URLs with their generation-owned archive identity and page number.
     *
     * @param array<string,array<string,mixed>> $snapshot
     * @return array{urls:array<int,string>,context:array<string,array{archive_url:string,page:int}>}
     */
    public static function resolveTargets(array $snapshot): array
    {
        $urls = self::resolveUrls($snapshot);

        return [
            'urls' => $urls,
            'context' => class_exists(ArchivePaginationUrlGenerator::class)
                ? ArchivePaginationUrlGenerator::getGeneratedContext($urls)
                : [],
        ];
    }
}
