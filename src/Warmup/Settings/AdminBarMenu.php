<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Settings;

use Ekesto\CacheAutopilot\PluginMetadata;
use Ekesto\CacheWarmup\Settings;
use Ekesto\CacheWarmup\Settings\Actions\AdminBarAction;
use Ekesto\CacheWarmup\Support\Access;
use Ekesto\CacheWarmup\WarmupRuntime;

/**
 * WordPress admin bar operational controls for Cache Warmup.
 */
final class AdminBarMenu
{
    private const ROOT_NODE_ID = 'ekesto-cache-warmup';
    private const STATE_NODE_ID = 'ekesto-cache-warmup-state';
    private const TOGGLE_NODE_ID = 'ekesto-cache-warmup-toggle';
    private const RUN_FULL_NODE_ID = 'ekesto-cache-warmup-run-full';
    private const OPEN_SETTINGS_NODE_ID = 'ekesto-cache-warmup-open-settings';

    /**
     * Register the admin bar menu and submenu actions.
     *
     * @param \WP_Admin_Bar $adminBar WordPress admin bar instance.
     * @return void
     */
    public static function registerMenu(\WP_Admin_Bar $adminBar): void
    {
        if (!self::shouldRender()) {
            return;
        }

        $isEnabled = Repository::isEnabled('general.enabled');
        $settingsUrl = self::settingsUrl();
        $loggingUrl = self::loggingUrl();

        $adminBar->add_node([
            'id' => self::ROOT_NODE_ID,
            'title' => self::rootLabelHtml($isEnabled),
            'href' => $settingsUrl,
            'meta' => ['html' => '<span class="ecw-adminbar-refresh-badge" aria-hidden="true" hidden></span>'
                . '<span class="screen-reader-text" data-refresh-announcement aria-live="polite" aria-atomic="true"></span>'],
        ]);

        $adminBar->add_node([
            'id' => self::STATE_NODE_ID,
            'parent' => self::ROOT_NODE_ID,
            'title' => $isEnabled
                ? esc_html__('Warmup: Active', 'cache-autopilot')
                : esc_html__('Warmup: Paused', 'cache-autopilot'),
            'meta' => ['class' => 'ecw-adminbar-state-row'],
        ]);

        $adminBar->add_node([
            'id' => self::TOGGLE_NODE_ID,
            'parent' => self::ROOT_NODE_ID,
            'title' => $isEnabled
                ? esc_html__('Pause automatic warmup', 'cache-autopilot')
                : esc_html__('Enable automatic warmup', 'cache-autopilot'),
            'href' => self::toggleUrl(!$isEnabled),
            'meta' => [
                'target' => '_blank',
                'rel' => 'noopener noreferrer',
                'html' => '<p class="ab-item ecw-adminbar-toggle-notice" data-toggle-notice hidden></p>',
            ],
        ]);

        $adminBar->add_node([
            'id' => self::RUN_FULL_NODE_ID,
            'parent' => self::ROOT_NODE_ID,
            'title' => esc_html__('Trigger full cache refresh', 'cache-autopilot'),
            'href' => ManualRefresh::confirmationUrl(),
            'meta' => [
                'class' => $isEnabled ? '' : 'ecw-adminbar-hidden',
                'target' => '_blank',
                'rel' => 'noopener noreferrer',
                'html' => self::refreshNoticeHtml(),
            ],
        ]);

        $adminBar->add_node([
            'id' => self::OPEN_SETTINGS_NODE_ID,
            'parent' => self::ROOT_NODE_ID,
            'title' => esc_html__('Show log', 'cache-autopilot'),
            'href' => $loggingUrl,
        ]);
    }

    /**
     * Register the admin bar menu from the late render hook.
     *
     * @return void
     */
    public static function registerMenuBeforeRender(): void
    {
        global $wp_admin_bar;

        if (!$wp_admin_bar instanceof \WP_Admin_Bar) {
            return;
        }

        self::registerMenu($wp_admin_bar);
    }

    /**
     * Enqueue toolbar styles on frontend requests where the menu can render.
     *
     * @return void
     */
    public static function enqueueFrontendStyles(): void
    {
        if (!self::shouldRender()) {
            return;
        }

        AdminPage::enqueueGlobalAdminStyles();
        self::enqueueRefreshScript();
    }

    /**
     * Load the toolbar controller where its controls can be used, including when paused.
     *
     * @return void
     */
    public static function enqueueRefreshScript(): void
    {
        if (!self::shouldRender()) {
            return;
        }

        $script = 'build/js/admin-bar-refresh.js';
        $metadata = 'build/js/admin-bar-refresh.asset.php';
        if (!is_file(WarmupRuntime::path() . $script) || !is_file(WarmupRuntime::path() . $metadata)) {
            return;
        }

        $asset = require WarmupRuntime::path() . $metadata;
        $handle = 'ekesto-cache-warmup-admin-bar-refresh';
        wp_enqueue_script($handle, WarmupRuntime::url() . $script, [], $asset['version'] ?? PluginMetadata::VERSION, true);
        $config = ManualRefresh::clientConfig() + [
            'toggleUrl' => rest_url(Settings::REST_NAMESPACE . Settings::REST_ENABLED_ROUTE),
            'enabling' => __('Enabling automatic warmup…', 'cache-autopilot'),
            'pausing' => __('Pausing automatic warmup…', 'cache-autopilot'),
            'toggleUnknown' => __('Could not confirm the warmup setting.', 'cache-autopilot'),
            'settingsSaving' => __('Try again when the save finishes.', 'cache-autopilot'),
        ];
        wp_add_inline_script($handle, 'window.EkestoCacheWarmupRefresh = ' . wp_json_encode($config) . ';', 'before');
    }

    /**
     * Determine whether the current request should render admin bar controls.
     *
     * @return bool True when toolbar controls should be rendered.
     */
    private static function shouldRender(): bool
    {
        return is_admin_bar_showing() && Access::userCanManage();
    }

    /**
     * Build the settings page URL.
     *
     * @return string Settings page URL.
     */
    private static function settingsUrl(): string
    {
        return AdminPage::settingsPageUrl();
    }

    /**
     * Build the logging tab URL.
     *
     * @return string Logging tab URL.
     */
    private static function loggingUrl(): string
    {
        return AdminPage::settingsPageUrl(['tab' => 'logging']) . '#logging';
    }

    /**
     * Build the read-only confirmation URL for the warmup toggle.
     *
     * @param bool $enabled Target enabled state to persist.
     * @return string Confirmation URL.
     */
    private static function toggleUrl(bool $enabled): string
    {
        return add_query_arg(
            [
                'action' => AdminBarAction::TOGGLE_ACTION,
                'enabled' => $enabled ? '1' : '0',
            ],
            admin_url('admin-post.php')
        );
    }

    /**
     * Render a notification and recovery controls as siblings of the toolbar action link.
     *
     * @return string Notice markup.
     */
    private static function refreshNoticeHtml(): string
    {
        return '<section class="ab-item ecw-adminbar-refresh-notice" tabindex="-1" hidden>'
            . '<div class="ecw-adminbar-refresh-heading"><span data-refresh-heading></span>'
            . '<span class="ecw-adminbar-refresh-icon" aria-hidden="true"></span></div>'
            . '<p data-refresh-description hidden></p>'
            . '<div class="ecw-adminbar-refresh-actions" hidden>'
            . '<button type="button" data-refresh-retry hidden>' . esc_html__('Retry', 'cache-autopilot') . '</button>'
            . '<a data-refresh-log target="_blank" rel="noopener noreferrer" hidden>' . esc_html__('Show log', 'cache-autopilot') . '</a>'
            . '<a data-refresh-settings target="_blank" rel="noopener noreferrer" hidden>' . esc_html__('Open settings', 'cache-autopilot') . '</a>'
            . '<a data-refresh-docs target="_blank" rel="noopener noreferrer" hidden>' . esc_html__('Troubleshoot', 'cache-autopilot') . '</a>'
            . '<button type="button" data-refresh-dismiss aria-label="' . esc_attr__('Dismiss refresh notice', 'cache-autopilot') . '">×</button>'
            . '</div></section>';
    }

    /**
     * Build icon-only label HTML with screen-reader text and optional paused indicator.
     *
     * @param bool $isEnabled Whether warmup is currently enabled.
     * @return string HTML used as admin bar root title.
     */
    private static function rootLabelHtml(bool $isEnabled): string
    {
        $screenReader = esc_html__('Cache Warmup settings', 'cache-autopilot');
        $pausedBadge = $isEnabled
            ? ''
            : '<span class="ecw-adminbar-pause-indicator" aria-hidden="true"></span>';

        return sprintf(
            '<span class="screen-reader-text">%1$s</span><span class="ecw-adminbar-icon-wrap" aria-hidden="true">%2$s</span>',
            $screenReader,
            $pausedBadge
        );
    }
}
