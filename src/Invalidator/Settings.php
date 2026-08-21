<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator;

/**
 * Shared settings constants.
 *
 * Public methods were intentionally removed as part of the v3 architecture break.
 */
final class Settings
{
    /** Settings option name. */
    public const OPTION_NAME = 'ekesto_cache_invalidator';

    /** Settings group for register_setting. */
    public const SETTINGS_GROUP = 'ekesto_cache_invalidator';

    /** REST API namespace. */
    public const REST_NAMESPACE = 'ekesto-cache-invalidator/v1';

    /** REST settings route path. */
    public const REST_SETTINGS_ROUTE = '/settings';

    /** Settings page slug. */
    public const SETTINGS_PAGE_SLUG = 'cache-autopilot-invalidator';

    /** Settings page screen hook. */
    public const SETTINGS_PAGE_HOOK = 'settings_page_cache-autopilot-invalidator';

    /** React root element id. */
    public const ROOT_ELEMENT_ID = 'ekesto-cache-invalidator-root';

    /** Localized JS object name. */
    public const JS_BOOT_OBJECT = 'EkestoCacheInvalidator';

    /** Admin script handle. */
    public const SCRIPT_HANDLE = 'ekesto-cache-invalidator-settings';

    /** Admin style handle. */
    public const STYLE_HANDLE = 'ekesto-cache-invalidator-settings';

    /**
     * Default global invalidation toggles.
     *
     * These control presentation-layer trigger behavior.
     */
    public const DEFAULT_GLOBAL_INVALIDATION = [
        'plugin_enabled' => true,
        'menus_enabled' => true,
        'customizer_enabled' => true,
        'widgets_enabled' => true,
        'navigation_enabled' => true,
        'synced_patterns_enabled' => true,
        'reading_settings_enabled' => true,
        'permalink_settings_enabled' => true,
        'comments_enabled' => true,
        'switch_theme_enabled' => true,
        'core_update' => false,
        'plugin_update' => false,
        'theme_update' => false,
        'forms_enabled' => true,
        'multilingual_fanout_post_triggers_enabled' => false,
        'multilingual_fanout_non_post_triggers_enabled' => true,
        'pattern_global_fallback_enabled' => true,
        'widget_global_fallback_enabled' => true,
        'forms_global_fallback_enabled' => true,
    ];

    /**
     * Default timed invalidation settings.
     *
     * Rules run daily in site timezone and purge targets based on target mode:
     * selected page IDs and/or additional post-type targets, all published pages
     * (plus optional additional post-type targets), selected configured post
     * types, or a full cache purge.
     *
     * Rule shape:
     * - id (string)
     * - time (HH:MM)
     * - target_mode (selected|all|configured_post_types|full_flush)
     * - page_ids (int[])
     * - additional_post_types (string[])
     * - configured_post_types (string[])
     * - enabled (bool)
     */
    public const DEFAULT_TIMED_INVALIDATION = [
        'enabled' => false,
        'rules' => [],
    ];
}
