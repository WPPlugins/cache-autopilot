<?php
declare(strict_types=1);

namespace Ekesto\CacheAutopilot;

use Ekesto\CacheInvalidator\Integrations\Caching\AdapterManager;

/**
 * Shows setup recommendations for the site's operational cache adapter.
 */
final class CachePluginSetup
{
    private const DOCS_URL = 'https://wpcacheautopilot.com/docs/troubleshooting/';
    private const DISMISS_ACTION = 'ekesto_ca_dismiss_cache_plugin_setup';
    private const OPTION_PREFIX = 'ekesto_ca_cache_plugin_setup_dismissed_';

    // These adapter keys match the verified documentation anchors.
    private const DOCUMENTED_ADAPTERS = [
        'litespeed-cache',
        'wp-rocket',
        'flyingpress',
        'cache-enabler',
        'breeze',
        'wp-optimize',
        'speedycache',
        'wp-fastest-cache',
        'siteground-speed-optimizer',
    ];

    /**
     * Register the site admin notice and authenticated dismissal endpoint.
     * @return void
     */
    public static function registerHooks(): void
    {
        add_action('admin_notices', [self::class, 'renderNotice']);
        add_action('admin_post_' . self::DISMISS_ACTION, [self::class, 'handleDismissal']);
    }

    /**
     * Return the current recommendation URL for either settings header.
     * @return string|null
     */
    public static function getDocumentationUrl(): ?string
    {
        return self::getRecommendation()['url'] ?? null;
    }

    /**
     * Return the current recommendation link and tooltip for either settings header.
     * @return array{url:string,title:string}|null
     */
    public static function getDocumentationLink(): ?array
    {
        $recommendation = self::getRecommendation();
        if ($recommendation === null) {
            return null;
        }

        return [
            'url' => $recommendation['url'],
            'title' => sprintf(
                /* translators: %s: Cache plugin name. */
                __('View %s setup recommendations', 'cache-autopilot'),
                $recommendation['label']
            ),
        ];
    }

    /**
     * Render the informational notice until the site dismisses this adapter.
     * @return void
     */
    public static function renderNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $recommendation = self::getRecommendation();
        if ($recommendation === null || get_option(self::OPTION_PREFIX . $recommendation['key']) === '1') {
            return;
        }

        $label = $recommendation['label'];
        ?>
        <div class="notice notice-info ekesto-cache-autopilot-notice">
            <p><strong><?php echo esc_html(sprintf(
                /* translators: %s: Cache plugin name. */
                __('Cache Autopilot + %s', 'cache-autopilot'),
                $label
            )); ?></strong></p>
            <p><?php echo esc_html(sprintf(
                /* translators: %s: Cache plugin name. */
                __('Cache Autopilot works alongside %s. Some cache, purge and preload settings can affect how targeted refreshes behave. Review the recommended setup for your site.', 'cache-autopilot'),
                $label
            )); ?></p>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::DISMISS_ACTION); ?>">
                <input type="hidden" name="adapter" value="<?php echo esc_attr($recommendation['key']); ?>">
                <?php wp_nonce_field(self::dismissNonceAction($recommendation['key'])); ?>
                <p class="ekesto-cache-autopilot-notice__actions">
                    <a class="button button-secondary ekesto-cache-autopilot-notice__external-link" href="<?php echo esc_url($recommendation['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html(sprintf(
                        /* translators: %s: Cache plugin name. */
                        __('Review %s recommendations', 'cache-autopilot'),
                        $label
                    )); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'cache-autopilot'); ?></span><small class="wp-exclude-emoji" aria-hidden="true">↗</small></a>
                    <button type="submit" class="button-link"><?php esc_html_e('Dismiss', 'cache-autopilot'); ?></button>
                </p>
            </form>
        </div>
        <?php
    }

    /**
     * Persist an explicit dismissal for the submitted site and adapter.
     * @return void
     */
    public static function handleDismissal(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to dismiss this notice.', 'cache-autopilot'), '', ['response' => 403]);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The unslashed method must match the exact POST literal below.
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? wp_unslash($_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'POST') {
            wp_die(esc_html__('Invalid dismissal request.', 'cache-autopilot'), '', ['response' => 405]);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The allowlisted adapter is needed to verify its nonce below.
        $adapter = isset($_POST['adapter']) && is_string($_POST['adapter']) ? sanitize_key(wp_unslash($_POST['adapter'])) : '';
        if (!in_array($adapter, self::DOCUMENTED_ADAPTERS, true)) {
            wp_die(esc_html__('Invalid cache adapter.', 'cache-autopilot'), '', ['response' => 400]);
        }

        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, self::dismissNonceAction($adapter))) {
            wp_die(esc_html__('Invalid dismissal request.', 'cache-autopilot'), '', ['response' => 403]);
        }

        // Independent options keep simultaneous dismissals from overwriting each other.
        $option = self::OPTION_PREFIX . $adapter;
        if (!update_option($option, '1', false) && get_option($option) !== '1') {
            wp_die(esc_html__('Could not save the notice dismissal.', 'cache-autopilot'), '', ['response' => 500]);
        }

        wp_safe_redirect(wp_get_referer() ?: admin_url(), 303);
        exit;
    }

    /**
     * Remove saved dismissals with the other site options on uninstall.
     * @return void
     */
    public static function deleteSiteOptions(): void
    {
        foreach (self::DOCUMENTED_ADAPTERS as $adapter) {
            delete_option(self::OPTION_PREFIX . $adapter);
        }
    }

    /**
     * Resolve the documentation URL and notice copy from the operational adapter.
     * @return array{key:string,label:string,url:string}|null
     */
    private static function getRecommendation(): ?array
    {
        if (!did_action('plugins_loaded')) {
            return null;
        }

        $adapter = AdapterManager::getOperationalAdapter();
        if ($adapter === null) {
            return null;
        }

        $key = $adapter->getKey();
        if (!in_array($key, self::DOCUMENTED_ADAPTERS, true)) {
            return null;
        }

        return ['key' => $key, 'label' => $adapter->getLabel(), 'url' => self::DOCS_URL . '#' . $key];
    }

    /**
     * Bind dismissal to the adapter shown and the site that rendered the form.
     * @param string $adapter Known cache adapter key.
     * @return string
     */
    private static function dismissNonceAction(string $adapter): string
    {
        return self::DISMISS_ACTION . ':' . get_current_blog_id() . ':' . $adapter;
    }
}
