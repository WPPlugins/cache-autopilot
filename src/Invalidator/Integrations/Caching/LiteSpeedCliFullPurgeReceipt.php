<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching;

use Ekesto\CacheInvalidator\Core\Lifecycle;
use WP_CLI;
use WP_HTTP_Requests_Response;

/**
 * Confirms the HTTP response from the single-site native LiteSpeed CLI full purge.
 */
final class LiteSpeedCliFullPurgeReceipt
{
    private const COMMAND = 'litespeed-purge all';
    private const CHALLENGE_HEADER = 'X-CA-LS-CLI-Purge-Challenge';
    private const CHALLENGE_SERVER_KEY = 'HTTP_X_CA_LS_CLI_PURGE_CHALLENGE';
    private const RECEIPT_HEADER = 'X-CA-LS-CLI-Purge-Receipt';
    private const FIELDS = ['x-litespeed-purge', 'x-litespeed-purge2'];
    private const TTL = 60;
    // WordPress handles the native, actionless AJAX GET as a bad request after bootstrap.
    private const CARRIER_STATUS = 400;

    private static bool $scoped = false;
    private static bool $commandReturned = false;
    private static string $endpoint = '';
    private static string $challenge = '';
    private static int $expiresAt = 0;
    private static bool $attempted = false;
    // Null means the original transport result has not been seen.
    private static ?bool $verified = null;

    /**
     * Register during plugins_loaded, before LiteSpeed opens its AJAX buffer.
     *
     * @return void
     */
    public static function registerHooks(): void
    {
        if (!defined('LSCWP_V')) {
            return;
        }
        if (defined('WP_CLI') && WP_CLI && is_callable([WP_CLI::class, 'add_hook'])) {
            WP_CLI::add_hook('before_invoke:' . self::COMMAND, [self::class, 'arm']);
            WP_CLI::add_hook('after_invoke:' . self::COMMAND, [self::class, 'recordReturn']);
        } elseif (defined('DOING_AJAX') && DOING_AJAX && isset($_SERVER[self::CHALLENGE_SERVER_KEY])) {
            self::receive();
        }
    }

    /**
     * Scope transport observation to one invocation of the supported command.
     *
     * @return void
     */
    public static function arm(): void
    {
        if (is_multisite() || wp_doing_cron()) {
            return;
        }
        if (self::$scoped) {
            self::$verified = false;
            return;
        }
        self::$scoped = true;
        if (!LiteSpeedNativeFullPurge::canObserveCliCommand() || !self::canSign()) {
            return;
        }
        self::$endpoint = self::endpoint();
        if (self::$endpoint === '') {
            return;
        }
        add_filter('http_request_args', [self::class, 'markCarrier'], PHP_INT_MAX, 2);
        add_action('requests-requests.before_redirect', [self::class, 'stripOnRedirect'], PHP_INT_MAX, 2);
        add_action('http_api_debug', [self::class, 'observeResponse'], PHP_INT_MAX, 5);
    }

    /**
     * Report whether ECI must await the native carrier's receipt.
     *
     * @return bool Whether the supported command was invoked.
     */
    public static function isScoped(): bool
    {
        return self::$scoped;
    }

    /**
     * Discard delivery evidence if the origin writes the queue after marking.
     *
     * @return void
     */
    public static function observeQueueWrite(): void
    {
        if (self::$challenge !== '') {
            self::$verified = false;
        }
    }

    /**
     * Mark only LiteSpeed's blocking HTTPS command carrier.
     *
     * @param array<string,mixed> $args Parsed HTTP request arguments.
     * @param string $url Request URL.
     * @return array<string,mixed> Request arguments.
     */
    public static function markCarrier(array $args, string $url): array
    {
        if ($url !== self::$endpoint) {
            return $args;
        }
        $carrier = self::nativeCarrier();
        if ($carrier === 'shutdown') {
            // LiteSpeed can kick again from CLI shutdown using a stale option cache.
            // If the fresh queue has work, only the unobserved response could carry it.
            if (self::$challenge !== '' && !LiteSpeedNativeFullPurge::cliQueueMatches()) {
                self::$verified = false;
            }
            return $args;
        }
        if ($carrier !== 'command') {
            return $args;
        }
        if (self::$attempted) {
            self::$verified = false;
            return $args;
        }
        self::$attempted = true;
        if (($args['method'] ?? '') !== 'GET' || empty($args['blocking']) || empty($args['sslverify'])
            || !is_array($args['headers'] ?? null)
            || array_key_exists(strtolower(self::CHALLENGE_HEADER), array_change_key_case($args['headers']))) {
            return $args;
        }

        try {
            $fields = LiteSpeedNativeFullPurge::cliCarrierFields();
            if ($fields === []) {
                return $args;
            }
            $digests = self::digests(array_values($fields));
            if ($digests === null) {
                return $args;
            }
            self::$expiresAt = time() + self::TTL;
            $claim = implode('.', [bin2hex(random_bytes(16)), (string) self::$expiresAt, ...$digests]);
            self::$challenge = $claim . '.' . self::sign('request', $url, $claim);
            $args['headers'][self::CHALLENGE_HEADER] = self::$challenge;
        } catch (\Throwable $error) {
            // Leave the native request intact if receipt preparation failed.
        }
        return $args;
    }

    /**
     * Remove our marker before a follow-up request on any redirect.
     *
     * @param string $location Redirect URL.
     * @param array<string,mixed> $headers Headers for the redirect.
     * @return void
     */
    public static function stripOnRedirect(string $location, array &$headers): void
    {
        if (self::$challenge !== '' && ($headers[self::CHALLENGE_HEADER] ?? null) === self::$challenge) {
            unset($headers[self::CHALLENGE_HEADER]);
            self::$verified = false;
        }
    }

    /**
     * Validate the signed receipt returned by the original transport.
     *
     * @param mixed $response HTTP response or WP_Error.
     * @param string $context HTTP API debug context.
     * @param string $transport HTTP transport name.
     * @param array<string,mixed> $args Parsed HTTP request arguments.
     * @param string $url Request URL.
     * @return void
     */
    public static function observeResponse($response, string $context, string $transport, array $args, string $url): void
    {
        if ($context !== 'response' || $url !== self::$endpoint || self::$challenge === ''
            || ($args['headers'][self::CHALLENGE_HEADER] ?? null) !== self::$challenge) {
            return;
        }
        $firstResult = self::$verified === null;
        self::$verified = false;
        if (!$firstResult || time() >= self::$expiresAt || !is_array($response)
            || (int) wp_remote_retrieve_response_code($response) !== self::CARRIER_STATUS) {
            return;
        }
        $wrapped = $response['http_response'] ?? null;
        $actual = $wrapped instanceof WP_HTTP_Requests_Response ? $wrapped->get_response_object() : null;
        $receipt = wp_remote_retrieve_header($response, self::RECEIPT_HEADER);
        self::$verified = ($actual->history ?? null) === [] && ($actual->url ?? null) === $url
            && is_string($receipt) && hash_equals(self::sign('response', $url, self::$challenge), $receipt);
    }

    /**
     * Record that WP-CLI returned normally from the native command.
     *
     * @return void
     */
    public static function recordReturn(): void
    {
        self::$commandReturned = true;
    }

    /**
     * Consume one unexpired receipt in its original CLI process.
     *
     * @return bool Whether the command and the authenticated response completed.
     */
    public static function consume(): bool
    {
        $confirmed = self::$challenge !== '' && self::$commandReturned && self::$verified === true
            && time() < self::$expiresAt;
        self::$challenge = '';
        self::$verified = false;
        return $confirmed;
    }

    /**
     * Observe final PHP output only on an authenticated native carrier request.
     *
     * @return void
     */
    private static function receive(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Before wp_magic_quotes(); the raw signed header must pass the full format and signature checks.
        $challenge = $_SERVER[self::CHALLENGE_SERVER_KEY] ?? null;
        if (!is_string($challenge) || strlen($challenge) > 240
            || !preg_match('/\A([a-f0-9]{32})\.([0-9]{10})\.([a-f0-9]{64}|-)\.([a-f0-9]{64}|-)\.([a-f0-9]{64})\z/', $challenge, $parts)
            || ($parts[3] === '-' && $parts[4] === '-') || is_multisite() || wp_doing_cron()
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Before wp_magic_quotes(); accept only the exact native GET method.
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || headers_sent() || !self::canSign()) {
            return;
        }
        $expiry = (int) $parts[2];
        $url = self::endpoint();
        $claim = substr($challenge, 0, -65);
        if ($expiry <= time() || $expiry > time() + self::TTL || $url === ''
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Before wp_magic_quotes(); compare the raw URI exactly to the configured carrier path.
            || ($_SERVER['REQUEST_URI'] ?? '') !== wp_parse_url($url, PHP_URL_PATH)
            || !hash_equals(self::sign('request', $url, $claim), $parts[5])) {
            return;
        }

        $shutdown = false;
        $finalized = false;
        $observed = false;
        $expected = [$parts[3], $parts[4]];
        $receipt = self::sign('response', $url, $challenge);

        // The outer buffer only adds a receipt header. LiteSpeed retains ownership
        // of the purge fields, status and body, even when confirmation fails.
        if (!ob_start(static function (string $body, int $phase) use (&$shutdown, &$finalized, &$observed, $expected, $expiry, $receipt): string {
            if (!$observed && $shutdown && $finalized && !headers_sent() && time() < $expiry
                && ($phase & PHP_OUTPUT_HANDLER_FINAL) && !($phase & PHP_OUTPUT_HANDLER_CLEAN)
                && http_response_code() === self::CARRIER_STATUS && self::digests(headers_list()) === $expected) {
                header(self::RECEIPT_HEADER . ': ' . $receipt);
            }
            $observed = true;
            return $body;
        })) {
            return;
        }
        add_action('shutdown', static function () use (&$shutdown): void {
            $shutdown = true;
        }, -PHP_INT_MAX);
        add_filter('litespeed_buffer_after', static function (string $body) use (&$finalized): string {
            $finalized = defined('LITESPEED_DID_send_headers') && LITESPEED_DID_send_headers;
            return $body;
        }, PHP_INT_MAX);
    }

    /**
     * Identify the native kick call site behind the HTTP API.
     *
     * @return string Command, shutdown, or empty for an unrelated request.
     */
    private static function nativeCarrier(): string
    {
        $kick = false;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Distinguish the native command carrier from its shutdown retry without collecting arguments.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24) as $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'] ?? '';
            if ($class === 'LiteSpeed\Core' && $method === 'kick_purge_queue') {
                $kick = true;
            } elseif ($kick && $class === 'LiteSpeed\CLI\Purge' && $method === 'kick_or_fail') {
                return 'command';
            } elseif ($kick && $class === 'LiteSpeed\Core' && $method === 'send_headers') {
                return 'shutdown';
            }
        }
        return '';
    }

    /**
     * Fingerprint both purge slots, rejecting duplicate or oversized fields.
     *
     * @param string[] $headers Serialized HTTP fields.
     * @return string[]|null Ordered digests, or null for ambiguous evidence.
     */
    private static function digests(array $headers): ?array
    {
        if (LiteSpeedPurgeResponseGuard::measure($headers)['bytes'] > LiteSpeedPurgeResponseGuard::HARD_BYTES) {
            return null;
        }
        $digests = array_fill_keys(self::FIELDS, '-');
        foreach ($headers as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
            $name = strtolower($name);
            if (!isset($digests[$name])) {
                continue;
            }
            if ($digests[$name] !== '-' || $value === '' || strpbrk($value, "\r\n") !== false) {
                return null;
            }
            $digests[$name] = hash('sha256', $name . ':' . trim($value));
        }
        return array_values($digests);
    }

    /**
     * Use the configured, direct HTTPS AJAX endpoint in both processes.
     *
     * @return string Endpoint, or empty when unsupported.
     */
    private static function endpoint(): string
    {
        $url = admin_url('admin-ajax.php');
        return wp_parse_url($url, PHP_URL_SCHEME) === 'https' ? $url : '';
    }

    /**
     * Require a configured shared secret and skip maintenance-sensitive requests.
     *
     * @return bool Whether the request can use the receipt protocol.
     */
    private static function canSign(): bool
    {
        return defined('AUTH_KEY') && is_string(AUTH_KEY) && strlen(AUTH_KEY) >= 32 && !Lifecycle::isSensitiveRequest();
    }

    /**
     * Bind the signature to its purpose, endpoint, challenge and response status.
     *
     * @param string $purpose Request or response signature purpose.
     * @param string $url Configured carrier endpoint.
     * @param string $message Claim or authenticated challenge.
     * @return string HMAC digest.
     */
    private static function sign(string $purpose, string $url, string $message): string
    {
        $status = $purpose === 'response' ? self::CARRIER_STATUS : 0;
        return hash_hmac('sha256', "ca-ls-cli-full-purge/{$purpose}\n{$url}\n{$status}\n{$message}", AUTH_KEY);
    }
}
