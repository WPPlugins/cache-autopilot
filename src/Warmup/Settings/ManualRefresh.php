<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Settings;

use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheWarmup\Settings;

/** Shared presentation contract for the manual refresh request. */
final class ManualRefresh
{
    public const REST_ROUTE = '/run-full';
    public const ADMIN_POST_ACTION = 'ekesto_cache_warmup_run_full';
    public const TOOLBAR_SOURCE = 'admin_bar';
    public const SETTINGS_SOURCE = 'settings_general';
    public const REQUESTED = 'refresh_requested';
    public const UNKNOWN = 'refresh_outcome_unknown';

    private const DOCS = 'https://wpcacheautopilot.com/docs/troubleshooting/';

    /**
     * Return an allowlisted, translated message and recovery actions for each known result.
     *
     * @return array<string,array{message:string,status:int,docs?:string,action?:string,uncertain?:bool}>
     */
    public static function notices(): array
    {
        $unknown = [
            'message' => __('Check the log before retrying.', 'cache-autopilot'),
            'status' => 500,
            'docs' => 'refresh-outcome-unknown',
            'action' => 'log',
            'uncertain' => true,
        ];

        return [
            self::REQUESTED => ['message' => __('Full cache refresh requested', 'cache-autopilot'), 'status' => 200],
            'refresh_maintenance' => ['message' => __('Maintenance in progress.', 'cache-autopilot'), 'status' => 503, 'docs' => 'refresh-unavailable', 'action' => 'retry'],
            'refresh_in_progress' => ['message' => __('A refresh request is already running.', 'cache-autopilot'), 'status' => 409],
            'warmup_paused' => ['message' => __('Cache Warmup is paused.', 'cache-autopilot'), 'status' => 409, 'action' => 'warmupSettings'],
            'eci_disabled' => ['message' => __('Cache Invalidator is disabled.', 'cache-autopilot'), 'status' => 409, 'action' => 'invalidatorSettings'],
            'eci_unavailable' => ['message' => __('Cache Invalidator unavailable.', 'cache-autopilot'), 'status' => 409, 'docs' => 'refresh-invalidator-unavailable'],
            'cache_adapter_unavailable' => ['message' => __('No supported cache plugin detected.', 'cache-autopilot'), 'status' => 409, 'docs' => 'cache-adapter-not-detected'],
            'cache_adapter_disabled' => ['message' => __('Page caching is disabled.', 'cache-autopilot'), 'status' => 409, 'docs' => 'cache-adapter-not-detected'],
            'refresh_guard_unavailable' => ['message' => __('Refresh is unavailable.', 'cache-autopilot'), 'status' => 503, 'docs' => 'refresh-unavailable'],
            'rest_no_route' => ['message' => __('Refresh is unavailable.', 'cache-autopilot'), 'status' => 404, 'docs' => 'refresh-unavailable'],
            'rest_cookie_invalid_nonce' => ['message' => __('Your session expired or changed.', 'cache-autopilot'), 'status' => 403, 'docs' => 'refresh-session-error'],
            'rest_forbidden' => ['message' => __('Access denied.', 'cache-autopilot'), 'status' => 403, 'docs' => 'refresh-session-error'],
            'refresh_execution_failed' => $unknown,
            'refresh_handoff_missing' => $unknown,
            self::UNKNOWN => $unknown,
        ];
    }

    /**
     * Build the read-only confirmation URL used by the toolbar fallback.
     *
     * @return string Confirmation URL.
     */
    public static function confirmationUrl(): string
    {
        return add_query_arg('action', self::ADMIN_POST_ACTION, admin_url('admin-post.php'));
    }

    /**
     * Pass the two trusted clients a site-specific endpoint, nonce and translated feedback.
     *
     * @return array<string,mixed> Client configuration.
     */
    public static function clientConfig(): array
    {
        return [
            'url' => rest_url(Settings::REST_NAMESPACE . self::REST_ROUTE),
            'nonce' => wp_create_nonce('wp_rest'),
            'requesting' => __('Requesting full cache refresh…', 'cache-autopilot'),
            'failed' => __('Refresh request failed', 'cache-autopilot'),
            'unknown' => __('Refresh outcome unknown', 'cache-autopilot'),
            'notices' => self::notices(),
            'warmup' => [
                'active' => __('Warmup: Active', 'cache-autopilot'),
                'paused' => __('Warmup: Paused', 'cache-autopilot'),
                'pause' => __('Pause automatic warmup', 'cache-autopilot'),
                'enable' => __('Enable automatic warmup', 'cache-autopilot'),
            ],
            'docs' => self::DOCS,
            'links' => [
                'log' => AdminPage::settingsPageUrl(['tab' => 'logging']) . '#logging',
                'warmupSettings' => AdminPage::settingsPageUrl(['tab' => 'warmup']) . '#warmup',
                'invalidatorSettings' => class_exists(InvalidatorRuntime::class)
                    ? InvalidatorRuntime::settingsPageUrl() : '',
            ],
        ];
    }
}
