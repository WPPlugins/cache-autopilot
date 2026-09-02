<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\WooCommerce;

/**
 * Resolves deterministic zero-configuration WooCommerce baseline targets.
 */
final class WooCommerceResolver
{
    /**
     * Resolve canonical baseline targets for a WooCommerce product update.
     *
     * @param \WP_Post $post Triggering post.
     * @return array{post_ids:int[],urls:string[],trusted_urls:string[]}
     */
    public static function resolve(\WP_Post $post): array
    {
        $empty = self::emptyResult();

        if (!WooCommerceRuntime::isActive()) {
            return $empty;
        }

        $postId = absint($post->ID);
        if ($postId <= 0) {
            return $empty;
        }

        if (sanitize_key((string) $post->post_type) !== 'product') {
            return $empty;
        }

        if ((string) $post->post_status !== 'publish') {
            return $empty;
        }

        $productUrl = trim((string) get_permalink($postId));
        if ($productUrl === '') {
            return $empty;
        }

        $urls = [$productUrl];
        $shopUrl = WooCommerceRuntime::getShopPageUrl();
        if ($shopUrl !== '') {
            $urls[] = $shopUrl;
        }

        $urls = self::normalizeUrls($urls);

        return [
            'post_ids' => [$postId],
            'urls' => $urls,
            'trusted_urls' => $urls,
        ];
    }

    /**
     * Return an empty resolver result with the full contract shape.
     *
     * @return array{post_ids:int[],urls:string[],trusted_urls:string[]}
     */
    private static function emptyResult(): array
    {
        return [
            'post_ids' => [],
            'urls' => [],
            'trusted_urls' => [],
        ];
    }

    /**
     * Normalize URL values.
     *
     * @param array<int,mixed> $urls Raw URLs.
     * @return string[]
     */
    private static function normalizeUrls(array $urls): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn($url): string => trim((string) $url),
            $urls
        ))));
    }
}
