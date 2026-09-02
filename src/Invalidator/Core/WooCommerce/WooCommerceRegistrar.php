<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\WooCommerce;

use Ekesto\CacheInvalidator\Core\InvalidationEngine;
use Ekesto\CacheInvalidator\Core\Relationships\RelationshipProviderRegistry;

/**
 * Registers edition-independent WooCommerce integration services.
 */
final class WooCommerceRegistrar
{
    /**
     * Register WooCommerce providers and variation lifecycle hooks.
     *
     * @return void
     */
    public static function registerHooks(): void
    {
        WooCommerceIntegrationRegistry::setProvider(new DefaultWooCommerceIntegration());
        RelationshipProviderRegistry::setProvider(new WooCommerceRelationshipProvider());

        add_action('woocommerce_new_product_variation', [self::class, 'handleProductVariationChange'], 10, 2);
        add_action('woocommerce_update_product_variation', [self::class, 'handleProductVariationChange'], 10, 2);
        add_action('woocommerce_trash_product_variation', [self::class, 'handleProductVariationChange'], 10, 1);
        add_action('woocommerce_before_delete_product_variation', [self::class, 'handleProductVariationChange'], 10, 1);
    }

    /**
     * Forward WooCommerce variation changes through the shared engine entrypoint.
     *
     * @param int   $variationId Variation post ID.
     * @param mixed $variation   WooCommerce variation object when provided.
     * @return void
     */
    public static function handleProductVariationChange(int $variationId, $variation = null): void
    {
        InvalidationEngine::handleWooCommerceProductVariationChange($variationId, $variation);
    }
}
