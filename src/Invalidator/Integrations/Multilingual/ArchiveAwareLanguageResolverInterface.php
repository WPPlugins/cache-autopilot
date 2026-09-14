<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Multilingual;

/**
 * Optional capability for resolving canonical archives in a target language.
 */
interface ArchiveAwareLanguageResolverInterface
{
    /**
     * Resolve the final localized canonical archive URL.
     *
     * @param string              $archiveUrl Source canonical archive URL.
     * @param string              $lang Target language code.
     * @param array<string,mixed> $context Archive identity.
     * @return string
     */
    public function mapArchiveUrl(string $archiveUrl, string $lang, array $context): string;
}
