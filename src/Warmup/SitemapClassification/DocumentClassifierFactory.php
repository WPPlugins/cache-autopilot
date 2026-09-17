<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\SitemapClassification;

use Ekesto\CacheWarmup\SitemapClassification\Adapters\CoreDocumentClassifier;
use Ekesto\CacheWarmup\SitemapClassification\Adapters\YoastDocumentClassifier;

/**
 * Selects the first sitemap document classifier with a reliable result.
 */
final class DocumentClassifierFactory
{
    /**
     * Classify a sitemap document using supported provider adapters.
     *
     * @param string $documentUrl Resolved sitemap document URL.
     * @return array{result:string,post_type:string|null} Classification result.
     */
    public static function classify(string $documentUrl): array
    {
        $classifiers = [
            new CoreDocumentClassifier(),
            new YoastDocumentClassifier(),
        ];

        foreach ($classifiers as $classifier) {
            $classification = $classifier->classify($documentUrl);
            if ($classification['result'] !== DocumentClassifierInterface::RESULT_UNKNOWN) {
                return $classification;
            }
        }

        return self::unknown();
    }

    /**
     * Return a normalized unknown classification.
     *
     * @return array{result:string,post_type:null} Unknown classification.
     */
    private static function unknown(): array
    {
        return [
            'result' => DocumentClassifierInterface::RESULT_UNKNOWN,
            'post_type' => null,
        ];
    }
}
