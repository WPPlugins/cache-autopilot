<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Settings\Actions;

use Ekesto\CacheWarmup\Settings\AdminPage;
use Ekesto\CacheWarmup\Settings\ManualRefresh;
use Ekesto\CacheWarmup\Settings\Repository;
use Ekesto\CacheWarmup\Support\Access;
use Ekesto\CacheWarmup\Triggers;

/**
 * Handles nonce-protected admin bar actions.
 */
final class AdminBarAction
{
    public const TOGGLE_ACTION = 'ekesto_cache_warmup_toggle_enabled';

    private const CONFIRMATION_HTML = [
        'p' => [],
        'form' => ['method' => true, 'action' => true],
        'input' => ['type' => true, 'name' => true, 'value' => true],
        'button' => ['type' => true, 'class' => true],
        'a' => ['href' => true],
    ];

    /**
     * Handle admin-post request for toggling warmup enabled/paused state.
     *
     * @return void
     */
    public static function handleToggleEnabled(): void
    {
        if (!Access::userCanManage()) {
            wp_die(esc_html__('Not allowed.', 'cache-autopilot'), '', ['response' => 403]);
        }

        nocache_headers();
        do_action('litespeed_control_set_nocache', 'Cache Warmup toolbar toggle');
        $method = self::requestMethod();
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            wp_die(esc_html__('Method not allowed.', 'cache-autopilot'), '', ['response' => 405]);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the exact token below. GET and HEAD only render; POST verifies the nonce before writing.
        $target = $method === 'POST'
            ? (isset($_POST['enabled']) && is_string($_POST['enabled']) ? wp_unslash($_POST['enabled']) : '')
            : (isset($_GET['enabled']) && is_string($_GET['enabled']) ? wp_unslash($_GET['enabled']) : '');
        // phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if (!in_array($target, ['0', '1'], true)) {
            wp_die(esc_html__('Choose whether to pause or enable warmup.', 'cache-autopilot'), '', ['response' => 400]);
        }

        $enabled = $target === '1';
        if ($method === 'POST') {
            $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
                ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
            if (!wp_verify_nonce($nonce, self::TOGGLE_ACTION)) {
                wp_die(esc_html__('Your session expired or changed.', 'cache-autopilot'), '', ['response' => 403]);
            }

            Repository::setGeneralEnabled($enabled);
            if (Repository::isEnabled('general.enabled') !== $enabled) {
                wp_die(esc_html__('Could not save the warmup setting.', 'cache-autopilot'), '', ['response' => 409]);
            }

            wp_safe_redirect(AdminPage::settingsPageUrl(['tab' => 'warmup']) . '#warmup', 303);
            exit;
        }

        $title = $enabled ? __('Enable automatic warmup', 'cache-autopilot') : __('Pause automatic warmup', 'cache-autopilot');
        $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::TOGGLE_ACTION) . '">'
            . '<input type="hidden" name="enabled" value="' . esc_attr($target) . '">'
            . wp_nonce_field(self::TOGGLE_ACTION, '_wpnonce', false, false)
            . '<p><button type="submit" class="button button-primary">' . esc_html($title) . '</button></p></form>';
        wp_die(wp_kses($form, self::CONFIRMATION_HTML), esc_html($title), ['response' => 200]);
    }

    /**
     * Render the read-only confirmation, or submit a nonce-protected POST.
     *
     * @return void
     */
    public static function handleRunFullWarmup(): void
    {
        if (!Access::userCanManage()) {
            wp_die(esc_html__('Not allowed.', 'cache-autopilot'), '', ['response' => 403]);
        }

        nocache_headers();
        do_action('litespeed_control_set_nocache', 'Cache Warmup manual refresh');
        $method = self::requestMethod();
        if ($method === 'POST') {
            $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
                ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
            if (!wp_verify_nonce($nonce, ManualRefresh::ADMIN_POST_ACTION)) {
                wp_die(esc_html__('Your session expired or changed.', 'cache-autopilot'), '', ['response' => 403]);
            }

            $result = Triggers::requestManualFullRefresh('manual:admin_bar');
            wp_safe_redirect(add_query_arg([
                'result' => $result,
                'result_nonce' => wp_create_nonce(ManualRefresh::ADMIN_POST_ACTION . ':' . $result),
            ], ManualRefresh::confirmationUrl()), 303);
            exit;
        }

        if (!in_array($method, ['GET', 'HEAD'], true)) {
            wp_die(esc_html__('Method not allowed.', 'cache-autopilot'), '', ['response' => 405]);
        }

        self::renderConfirmation();
    }

    /**
     * Read the exact HTTP method for the handlers' strict allowlists.
     *
     * @return string
     */
    private static function requestMethod(): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handlers compare exact method tokens and reject anything else.
        return isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? wp_unslash($_SERVER['REQUEST_METHOD']) : '';
    }

    /**
     * Render the fallback form or the result of a previous submission.
     *
     * @return void
     */
    private static function renderConfirmation(): void
    {
        $title = __('Trigger full cache refresh', 'cache-autopilot');
        $notices = ManualRefresh::notices();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- A result is displayed only after verifying its separate nonce below.
        $result = isset($_GET['result']) && is_string($_GET['result']) ? sanitize_key(wp_unslash($_GET['result'])) : '';
        $nonce = isset($_GET['result_nonce']) && is_string($_GET['result_nonce'])
            ? sanitize_text_field(wp_unslash($_GET['result_nonce'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (isset($notices[$result]) && wp_verify_nonce($nonce, ManualRefresh::ADMIN_POST_ACTION . ':' . $result)) {
            $notice = $notices[$result];
            $message = '<p>' . esc_html($notice['message']) . '</p>';
            if (!empty($notice['uncertain'])) {
                $message .= '<p><a href="' . esc_url(AdminPage::settingsPageUrl(['tab' => 'logging']) . '#logging') . '">'
                    . esc_html__('Show log', 'cache-autopilot') . '</a></p>';
            }
            wp_die(wp_kses($message, self::CONFIRMATION_HTML), esc_html($title), ['response' => 200]);
            return;
        }

        $form = '<p>' . esc_html__('Purge the site cache and request a full warmup.', 'cache-autopilot') . '</p>'
            . '<form method="post" action="' . esc_url(ManualRefresh::confirmationUrl()) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(ManualRefresh::ADMIN_POST_ACTION) . '">'
            . wp_nonce_field(ManualRefresh::ADMIN_POST_ACTION, '_wpnonce', false, false)
            . '<p><button type="submit" class="button button-primary">' . esc_html($title) . '</button></p></form>';
        wp_die(wp_kses($form, self::CONFIRMATION_HTML), esc_html($title), ['response' => 200]);
    }
}
