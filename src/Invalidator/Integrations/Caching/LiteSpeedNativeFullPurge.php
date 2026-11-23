<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching;

use Ekesto\CacheAutopilot\HttpResponseLifecycle;
use Ekesto\CacheInvalidator\Core\EmissionHelper;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Hands native full-purge signals off after the response carrying the purge.
 */
final class LiteSpeedNativeFullPurge
{
    private const FIELDS = [
        'litespeed.purge.queue' => 'x-litespeed-purge',
        'litespeed.purge.queue2' => 'x-litespeed-purge2',
    ];

    /** @var array<string,string> Full instructions written by this request. */
    private static array $queued = [];
    /** @var array<string,mixed>|null */
    private static ?array $context = null;
    private static bool $workerHasFullHeader = false;
    private static bool $completed = false;
    /** @var array<string,mixed>|null Owned job staged before the native queue write. */
    private static ?array $owned = null;
    private static bool $ambiguousQueueWrite = false;

    /**
     * Observe the queue before LiteSpeed builds a response or emits a notification.
     *
     * @return void
     */
    public static function registerHooks(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw URI before wp_magic_quotes(); used only to identify the worker request for queue protection.
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $path = explode('?', $uri, 2)[0];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw route before wp_magic_quotes(); ImmediateKick separately authenticates and consumes the claim.
        $route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
        $warmupRequest = (defined('DOING_CRON') && DOING_CRON)
            || str_ends_with(rtrim($path, '/'), '/internal/immediate-kick')
            || str_ends_with(rtrim($route, '/'), '/internal/immediate-kick');

        add_filter('pre_update_option', [self::class, 'observeQueueWrite'], PHP_INT_MAX, 3);
        foreach (array_keys(self::FIELDS) as $option) {
            if ($warmupRequest) {
                add_action('update_option_' . $option, [self::class, 'observeQueueDrain'], 10, 3);
                // LiteSpeed reads at plugin load and resets the row to -1 if it found work.
                add_filter('option_' . $option, [self::class, 'hideFullInstructionFromWorker'], 10, 2);
            }
        }
        if ($warmupRequest) {
            add_action('plugins_loaded', [self::class, 'rememberWorkerHeader'], PHP_INT_MAX);
        }
        add_action('shutdown', [self::class, 'registerCompletion'], PHP_INT_MAX);
    }

    /**
     * Record the native drain even if another plugin later removes its header.
     *
     * @param mixed $oldValue Previous value.
     * @param mixed $value New value.
     * @param string $option Queue option.
     * @return void
     */
    public static function observeQueueDrain($oldValue, $value, string $option): void
    {
        if (!did_action('after_setup_theme') && $value === '-1' && isset(self::FIELDS[$option])
            && self::isFullInstruction($oldValue, self::FIELDS[$option])
            && self::matchesFields([$option => $oldValue], headers_list())) {
            self::$workerHasFullHeader = true;
        }
    }

    /**
     * Check for a full instruction remaining in either native queue slot.
     *
     * @return bool Whether a full instruction could still be replayed.
     */
    public static function queueHasFullInstruction(): bool
    {
        global $wpdb;
        foreach (self::FIELDS as $option => $field) {
            $value = self::readQueueSlot($option);
            if ($wpdb->last_error !== '' || self::isFullInstruction($value, $field)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read a native queue slot without using a potentially stale option cache.
     *
     * @param string $option Native option name.
     * @return mixed Committed value. The caller checks wpdb for errors.
     */
    private static function readQueueSlot(string $option)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The CLI origin may have a stale option cache after the carrier response.
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s LIMIT 1", $option));
    }

    /**
     * Determine whether earlier work exists before the CLI command starts.
     *
     * @return bool Whether the command can capture its own intent and fields.
     */
    public static function canObserveCliCommand(): bool
    {
        return self::$context === null && self::$queued === [] && self::$owned === null && !self::$ambiguousQueueWrite;
    }

    /**
     * Capture only unambiguous full fields published by the command.
     *
     * @return array<string,string> Expected fields, or an empty array when unconfirmed.
     */
    public static function cliCarrierFields(): array
    {
        return self::$context !== null && self::$owned === null && !self::$ambiguousQueueWrite
            && self::validOwnedFields(self::$queued) && self::cliQueueMatches(self::$queued) ? self::$queued : [];
    }

    /**
     * Check that both committed slots contain just the expected fields.
     *
     * @param array<string,string> $expected Expected fields, with missing slots required to be clear.
     * @return bool Whether the queue matches.
     */
    public static function cliQueueMatches(array $expected = []): bool
    {
        global $wpdb;
        foreach (array_keys(self::FIELDS) as $option) {
            $value = self::readQueueSlot($option);
            if ($wpdb->last_error !== '' || (isset($expected[$option])
                ? $value !== $expected[$option]
                : !in_array($value, [null, '', '-1'], true))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Record even an identical queue write, which may skip updated_option.
     *
     * @param mixed $value New value.
     * @param string $option Queue option.
     * @param mixed $oldValue Previous value.
     * @return mixed Previous value when captured, otherwise the native value.
     */
    public static function observeQueueWrite($value, string $option, $oldValue)
    {
        $cliCommand = isset(self::FIELDS[$option]) && defined('WP_CLI') && WP_CLI
            && LiteSpeedCliFullPurgeReceipt::isScoped();
        if ($cliCommand) {
            LiteSpeedCliFullPurgeReceipt::observeQueueWrite();
            if (!self::isNativeGlobalWrite($option) || AdapterSignalGuard::isSuppressed()
                || (!isset(self::$queued[$option]) && !in_array($oldValue, [false, null, '', '-1'], true))) {
                self::$ambiguousQueueWrite = true;
            }
        }
        if (isset(self::FIELDS[$option]) && !LiteSpeedPurgeResponseGuard::isActive() && $value !== '-1') {
            if (self::isFullInstruction($value, self::FIELDS[$option])) {
                // LiteSpeed CLI cron queues the primary purge field even while headers_sent() is false.
                $needsCarrier = !$cliCommand && (headers_sent()
                    || ($option === 'litespeed.purge.queue' && defined('LITESPEED_CLI') && wp_doing_cron()));
                if ($needsCarrier && (self::$owned !== null || !self::hasFullHeader(headers_list()))
                    && !AdapterSignalGuard::isSuppressed() && self::isNativeGlobalWrite($option)
                    && self::hasSupportedNativeQueues() && self::takeOwnership($option, $value)) {
                    return $oldValue;
                }
                // A single receipt cannot account for multiple publications to the same slot.
                if (isset(self::$queued[$option]) && (self::$queued[$option] !== $value || $oldValue !== $value)) {
                    self::$ambiguousQueueWrite = true;
                }
                self::$queued[$option] = $value;
            } elseif (self::$owned === null) {
                self::$ambiguousQueueWrite = self::$ambiguousQueueWrite || isset(self::$queued[$option]);
                unset(self::$queued[$option]);
            }
        }
        return $value;
    }

    /**
     * Verify the native queue mapping before intercepting a LiteSpeed write.
     *
     * @return bool Whether the installed API identifies the supported slots.
     */
    private static function hasSupportedNativeQueues(): bool
    {
        return is_callable(['\\LiteSpeed\\Purge', 'name'])
            && defined('LiteSpeed\\Purge::DB_QUEUE') && defined('LiteSpeed\\Purge::DB_QUEUE2')
            && [
                \LiteSpeed\Purge::name(\LiteSpeed\Purge::DB_QUEUE),
                \LiteSpeed\Purge::name(\LiteSpeed\Purge::DB_QUEUE2),
            ] === array_keys(self::FIELDS);
    }

    /**
     * Identify the native full-purge call or a later serialization of its accumulated tags.
     *
     * @param string $option Native queue option.
     * @return bool Whether the queue write comes from LiteSpeed's full purge.
     */
    private static function isNativeGlobalWrite(string $option): bool
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Native caller frames establish queue ownership; arguments are omitted.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? '') === 'LiteSpeed\\Purge') {
                $function = $frame['function'] ?? '';
                if (in_array($function, ['_purge_all_lscache', '_purge_all'], true)
                    || ($function === '_add' && isset(self::$owned['plan']['native_full_fields'][$option]))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Persist the native fields before preventing their publication to the shared slot.
     *
     * @param string $option Native queue option.
     * @param string $field Serialized native instruction.
     * @return bool Whether the instruction is safely owned.
     */
    private static function takeOwnership(string $option, string $field): bool
    {
        try {
            $plan = self::$owned['plan'] ?? [
                'operations' => [],
                'native_full_fields' => [],
                'native_full_correlation_id' => EmissionHelper::getOrCreateRequestCorrelationId(),
            ];
            $plan['native_full_fields'][$option] = $field;
            if (!self::validOwnedFields($plan['native_full_fields'])) {
                return false;
            }
            if (self::$owned === null) {
                self::$owned = LiteSpeedPurgeJobStore::create($plan, [], false);
            } elseif (self::$owned['plan'] !== $plan) {
                self::$owned = LiteSpeedPurgeJobStore::replaceNativeFullPlan(self::$owned, $plan) ?? self::$owned;
            }
            return (self::$owned['plan'] ?? null) === $plan;
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * Keep full instructions in the native queue when a warmup worker boots.
     *
     * @param mixed $value Native value.
     * @param string $option Queue option.
     * @return mixed Value seen in this worker only.
     */
    public static function hideFullInstructionFromWorker($value, string $option)
    {
        // Restrict the masked read to LiteSpeed's bootstrap. Cron tasks can still
        // inspect and update the real option in this request.
        return !did_action('plugins_loaded') && isset(self::FIELDS[$option])
            && self::isFullInstruction($value, self::FIELDS[$option]) ? '-1' : $value;
    }

    /**
     * Cover plugin load order where LiteSpeed drained before our filters ran.
     *
     * @return bool Whether this worker must finish its response first.
     */
    public static function workerCarriesFullPurge(): bool
    {
        self::rememberWorkerHeader();
        return self::$workerHasFullHeader && !HttpResponseLifecycle::isFinished();
    }

    /**
     * Remember a full purge staged before LiteSpeed's normal finalization.
     *
     * @return void
     */
    public static function rememberWorkerHeader(): void
    {
        self::$workerHasFullHeader = self::$workerHasFullHeader || self::hasFullHeader(headers_list());
    }

    /**
     * Capture one logical native full purge per PHP response.
     *
     * @param array<string,mixed> $context Canonical bridge context.
     * @return void
     */
    public static function capture(array $context): void
    {
        self::$context ??= $context;
    }

    /**
     * Append completion after WordPress shutdown and already registered PHP callbacks.
     *
     * @return void
     */
    public static function registerCompletion(): void
    {
        if (self::$context !== null || self::$owned !== null) {
            register_shutdown_function([self::class, 'complete']);
        }
    }

    /**
     * Resolve the delivery boundary before dispatching the captured invalidation.
     *
     * @return void
     */
    public static function complete(): void
    {
        $context = self::$context;
        if (($context === null && self::$owned === null) || self::$completed) {
            return;
        }
        self::$completed = true;
        if (self::$owned !== null) {
            $originHasFullHeader = self::hasFullHeader(headers_list());
            try {
                $finished = HttpResponseLifecycle::finish();
                // Confirm escaped fields before the owned carrier can drain the shared queue at bootstrap.
                $emission = $context !== null && !self::$ambiguousQueueWrite
                    && ($finished || (!$originHasFullHeader && !self::hasFullHeader(headers_list())))
                    && (self::$queued === [] || LiteSpeedHttpPurgeDelivery::deliverNativeFullQueue(self::$queued))
                    ? ['urls' => [], 'context' => $context] : [];
                if ($context !== null && $emission === []) {
                    Debug::error('litespeed_native_full_purge_delivery_unconfirmed', [
                        'job_id' => self::$owned['id'], 'correlation_id' => $context['correlation_id'] ?? '',
                    ]);
                }
                LiteSpeedHttpPurgeDelivery::releaseNativeFullJob(self::$owned, $emission, $finished);
            } catch (\Throwable $error) {
                Debug::error('litespeed_native_full_purge_delivery_unconfirmed', [
                    'job_id' => self::$owned['id'], 'correlation_id' => $context['correlation_id'] ?? '',
                ]);
            }
            return;
        }
        $queued = self::$queued;
        $originHadFullHeader = self::hasFullHeader(headers_list());
        $details = ['correlation_id' => $context['correlation_id'] ?? '', 'queued_fields' => array_keys($queued)];
        $cliCommand = defined('WP_CLI') && WP_CLI && LiteSpeedCliFullPurgeReceipt::isScoped();

        // Any duplicate on the origin must finish before the carrier can release ECW.
        $originFinished = false;
        try {
            if ($cliCommand) {
                $delivered = LiteSpeedCliFullPurgeReceipt::consume() && !self::$ambiguousQueueWrite
                    && !$originHadFullHeader && self::cliQueueMatches();
            } else {
                $originFinished = HttpResponseLifecycle::finish();
                $originHasFullHeader = self::hasFullHeader(headers_list());
                $delivered = $queued !== []
                    ? LiteSpeedHttpPurgeDelivery::deliverNativeFullQueue($queued)
                        && ($originFinished || (!$originHadFullHeader && !$originHasFullHeader))
                    : $originFinished && $originHasFullHeader && !self::queueHasFullInstruction();
            }
        } catch (\Throwable $error) {
            $delivered = false;
        }

        if (!$delivered) {
            Debug::error('litespeed_native_full_purge_delivery_unconfirmed', $details + ($cliCommand ? ['delivery' => 'native_cli_receipt'] : []) + [
                'origin_response_finished' => $originFinished,
                'origin_full_header_present' => $originHadFullHeader,
            ]);
            return;
        }

        if (!$originFinished || wp_doing_cron()) {
            try {
                $dispatched = LiteSpeedHttpPurgeDelivery::dispatchNativeFullEmission($context);
            } catch (\Throwable $error) {
                $dispatched = false;
            }
            if (!$dispatched) {
                Debug::error('litespeed_native_full_purge_emission_dispatch_failed', $details);
                return;
            }
        } else {
            self::emit($context);
        }
        self::$context = null;
    }

    /**
     * Dispatch the stable bridge after its delivery boundary.
     *
     * @param array<string,mixed> $context Captured canonical context.
     * @return void
     */
    public static function emit(array $context): void
    {
        Debug::log('litespeed_native_full_purge_response_completed', ['correlation_id' => $context['correlation_id'] ?? '']);
        EmissionHelper::emitPrepared([], $context, true);
    }

    /**
     * Detect a staged public full purge for the current site.
     *
     * @param string[] $headers Current response fields.
     * @return bool Whether a public site-wide instruction is present.
     */
    public static function hasFullHeader(array $headers): bool
    {
        foreach ($headers as $line) {
            $name = strtolower(explode(':', $line, 2)[0]);
            if (in_array($name, self::FIELDS, true) && self::isFullInstruction($line, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verify all queued full instructions against the carrier's PHP headers.
     *
     * @param array<string,string> $fields Expected native fields keyed by option.
     * @param string[] $headers Carrier response fields.
     * @return bool Whether every expected field is staged.
     */
    public static function matchesFields(array $fields, array $headers): bool
    {
        if ($fields === []) {
            return false;
        }
        $staged = array_map([self::class, 'normalizeField'], $headers);
        foreach ($fields as $option => $line) {
            if (!isset(self::FIELDS[$option]) || !self::isFullInstruction($line, self::FIELDS[$option])
                || !in_array(self::normalizeField($line), $staged, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validate the original fields before persisting them or writing PHP headers.
     *
     * @param array<string,mixed> $fields Native option names and serialized fields.
     * @return bool Whether the entire instruction is safe to carry.
     */
    public static function validOwnedFields(array $fields): bool
    {
        foreach ($fields as $option => $field) {
            if (!isset(self::FIELDS[$option]) || !is_string($field)
                || !preg_match('/^[\x20-\x7e]+$/D', $field)
                || !self::isFullInstruction($field, self::FIELDS[$option])) {
                return false;
            }
        }
        return $fields !== []
            && LiteSpeedPurgeResponseGuard::measure(array_values($fields))['bytes'] <= LiteSpeedPurgeResponseGuard::HARD_BYTES;
    }

    /**
     * Recognize LiteSpeed's public wildcard or its native current-site tag.
     *
     * @param mixed $value Header or queue value.
     * @param string $field Expected field name.
     * @return bool Whether the instruction covers the current site's public cache.
     */
    private static function isFullInstruction($value, string $field): bool
    {
        if (!is_string($value) || strpbrk($value, "\r\n") !== false
            || !str_starts_with(self::normalizeField($value), $field . ':')) {
            return false;
        }
        $public = explode(';', explode(':', $value, 2)[1], 2)[0];
        $tags = array_map('trim', explode(',', $public));
        if (strtolower($tags[0]) === 'private') {
            return false;
        }
        $siteTag = defined('LSWCP_TAG_PREFIX') ? LSWCP_TAG_PREFIX . (is_multisite() ? get_current_blog_id() : '') . '_' : '';
        return in_array('*', $tags, true) || in_array('tag=*', $tags, true)
            || ($siteTag !== '' && (in_array($siteTag, $tags, true) || in_array('tag=' . $siteTag, $tags, true)));
    }

    /**
     * Ignore capitalization of field names and optional whitespace after the colon.
     *
     * @param string $line Complete response field.
     * @return string Normalized field.
     */
    private static function normalizeField(string $line): string
    {
        [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
        return strtolower($name) . ':' . trim($value);
    }
}
