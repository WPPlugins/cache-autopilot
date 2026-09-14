<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Resolvers;

use Ekesto\CacheInvalidator\Integrations\Multilingual\ArchiveAwareLanguageResolverInterface;
use Ekesto\CacheInvalidator\Integrations\Multilingual\LanguageResolverInterface;

/**
 * Generates pagination only after canonical archives reach their final language URL.
 */
final class LocalizedArchivePaginationResolver
{
    /**
     * @param array<int,array<string,mixed>> $targets Canonical archive targets.
     * @param LanguageResolverInterface|null $resolver Active language resolver.
     * @param string[]                       $languages Target languages.
     * @return array{urls:string[],context:array<string,array{archive_url:string,page:int}>}
     */
    public static function resolve(array $targets, ?LanguageResolverInterface $resolver, array $languages): array
    {
        $urls = [];
        $context = [];
        $archiveAware = $resolver instanceof ArchiveAwareLanguageResolverInterface;

        foreach ($targets as $target) {
            if (!is_array($target)) {
                continue;
            }

            $archiveUrl = trim((string) ($target['archive_url'] ?? ''));
            $depth = $target['depth'] ?? null;
            if ($archiveUrl === '' || !is_int($depth)) {
                continue;
            }

            $canonicalArchives = [$archiveUrl];
            if ($archiveAware) {
                foreach ($languages as $language) {
                    $language = trim((string) $language);
                    if ($language === '') {
                        continue;
                    }
                    $localized = trim($resolver->mapArchiveUrl($archiveUrl, $language, $target));
                    if ($localized !== '') {
                        $canonicalArchives[] = $localized;
                    }
                }
            }

            foreach (array_values(array_unique($canonicalArchives)) as $canonicalArchive) {
                $generated = $archiveAware
                    ? ArchivePaginationUrlGenerator::generateLocalized($canonicalArchive, $depth)
                    : ArchivePaginationUrlGenerator::generate($canonicalArchive, $depth);
                $urls = array_merge($urls, $generated);
                $context += ArchivePaginationUrlGenerator::getGeneratedContext($generated);
            }
        }

        $urls = array_values(array_unique(array_filter($urls)));
        return [
            'urls' => $urls,
            'context' => array_intersect_key($context, array_fill_keys($urls, true)),
        ];
    }
}
