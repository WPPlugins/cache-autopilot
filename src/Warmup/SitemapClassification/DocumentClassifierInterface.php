<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\SitemapClassification;

/**
 * Classifies one resolved sitemap document for snapshot post-type counting.
 */
interface DocumentClassifierInterface
{
    public const RESULT_POST_TYPE = 'post_type';
    public const RESULT_EXCLUDE = 'exclude';
    public const RESULT_UNKNOWN = 'unknown';

    /**
     * Classify a sitemap document URL.
     *
     * @param string $documentUrl Resolved sitemap document URL.
     * @return array{result:string,post_type:string|null} Classification result.
     */
    public function classify(string $documentUrl): array;
}
