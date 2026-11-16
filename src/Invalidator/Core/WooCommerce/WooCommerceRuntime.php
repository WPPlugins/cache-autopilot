<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core\WooCommerce;

/**
 * WooCommerce runtime detection and core-page helpers.
 */
final class WooCommerceRuntime
{
    private const SHOP_PAGE_OPTION_KEY = 'woocommerce_shop_page_id';

    /**
     * Check whether WooCommerce runtime signals are active.
     *
     * @return bool
     */
    public static function isActive(): bool
    {
        return class_exists('WooCommerce', false) || function_exists('WC') || defined('WC_VERSION');
    }

    /**
     * Resolve the current assignment for a WooCommerce page role.
     *
     * @param string $role WooCommerce page role.
     * @return int|null Positive page ID, zero if unassigned, or null without WooCommerce.
     */
    public static function getPageId(string $role): ?int
    {
        return function_exists('wc_get_page_id') ? max(0, (int) wc_get_page_id($role)) : null;
    }

    /**
     * Resolve the canonical permalink for the WooCommerce Shop page.
     *
     * @return string Absolute URL, or empty string when unavailable.
     */
    public static function getShopPageUrl(): string
    {
        if (!self::isActive()) {
            return '';
        }

        $pageId = (int) get_option(self::SHOP_PAGE_OPTION_KEY, 0);
        if ($pageId <= 0) {
            return '';
        }

        $post = get_post($pageId);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish') {
            return '';
        }

        $url = trim((string) get_permalink($pageId));
        return $url !== '' ? $url : '';
    }
}
