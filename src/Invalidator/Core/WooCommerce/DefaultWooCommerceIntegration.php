<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\WooCommerce;

/**
 * Default WooCommerce integration available in every edition.
 */
final class DefaultWooCommerceIntegration implements WooCommerceIntegrationInterface
{
    /**
     * Determine whether WooCommerce runtime services are available.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return WooCommerceRuntime::isActive();
    }

    /**
     * Resolve the canonical permalink for the WooCommerce Shop page.
     *
     * @return string Absolute URL, or empty string when unavailable.
     */
    public function getShopPageUrl(): string
    {
        return WooCommerceRuntime::getShopPageUrl();
    }

    /**
     * Resolve canonical baseline targets for a WooCommerce product update.
     *
     * @param \WP_Post $post Triggering post.
     * @return array{post_ids:int[],urls:string[],trusted_urls:string[]}
     */
    public function resolveProductBaseline(\WP_Post $post): array
    {
        return WooCommerceResolver::resolve($post);
    }

    /**
     * Return WooCommerce-specific taxonomy allowlist for archive resolution.
     *
     * @param string $postType Post type slug.
     * @return string[]|null
     */
    public function getAllowedTaxonomiesForPostType(string $postType): ?array
    {
        $postType = sanitize_key($postType);
        if (!$this->isAvailable() || $postType !== 'product') {
            return null;
        }

        return ['product_cat', 'product_tag'];
    }

    /**
     * Resolve the parent product ID for a WooCommerce product variation change.
     *
     * @param int   $variationId Variation post ID.
     * @param mixed $variation   WooCommerce variation object when provided.
     * @return int Parent product ID, or 0 when unavailable.
     */
    public function resolveProductVariationParentId(int $variationId, $variation = null): int
    {
        $variationId = absint($variationId);
        $parentId = 0;

        if (is_object($variation) && is_callable([$variation, 'get_parent_id'])) {
            $parentId = absint($variation->get_parent_id());
        }

        if ($parentId <= 0 && $variationId > 0) {
            $post = get_post($variationId);
            if ($post instanceof \WP_Post) {
                $parentId = absint($post->post_parent);
            }
        }

        return $parentId;
    }
}
