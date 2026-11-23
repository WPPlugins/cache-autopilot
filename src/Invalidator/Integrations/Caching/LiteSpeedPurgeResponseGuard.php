<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching;

/**
 * Whole-response guard. It never rolls back or trims an individual purge operation.
 * Installed outside LiteSpeed's buffer, only on the internal bridge route.
 */
final class LiteSpeedPurgeResponseGuard
{
    public const HARD_BYTES = 12288;
    public const SOFT_BYTES = 11264;
    private const QUEUES = ['litespeed.purge.queue', 'litespeed.purge.queue2'];
    private static bool $installed = false;
    private static bool $active = false;
    private static bool $closed = false;
    private static bool $finalized = false;
    private static bool $rejected = false;
    private static bool $bodyWritten = false;
    private static bool $shutdownStarted = false;
    private static ?array $receipt = null;
    private static int $hardBytes = self::HARD_BYTES;
    private static ?array $ownership = null;
    /** @var array<string,string> Native queue fields expected on this carrier. */
    private static array $nativeFullFields = [];
    private static bool $ownedNativeFull = false;

    /**
     * Called at plugins_loaded, before LiteSpeed starts its after_setup_theme buffer.
     *
     * @return void No return value.
     */
    public static function install(): void
    {
        if (self::$installed || headers_sent()) {
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Before wp_magic_quotes(); inspect the raw URI only to install the outer buffer.
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw route hint before wp_magic_quotes(); the REST permission callback authenticates the purge claim.
        $route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
        if (strpos($uri, '/internal/litespeed-purge') === false && strpos($route, '/internal/litespeed-purge') === false) {
            return;
        }
        self::$installed = ob_start([self::class, 'filterOutput']);
        add_filter('litespeed_buffer_after', [self::class, 'markFinalized'], PHP_INT_MAX);
        // Global pre_update_option runs after the option-specific filter. Scope is authenticated batches only.
        add_filter('pre_update_option', [self::class, 'protectNativeQueue'], PHP_INT_MAX, 3);
        add_action('shutdown', [self::class, 'markShutdown'], -PHP_INT_MAX);
    }

    /**
     * Calculate the internal ceiling and finalization margin; filters may only lower it.
     *
     * @return array<string,mixed> Result.
     */
    public static function budgets(): array
    {
        $filtered = apply_filters('ekesto_ci_litespeed_purge_response_bytes', self::HARD_BYTES);
        $hard = max(1, min(self::HARD_BYTES, is_numeric($filtered) ? (int) $filtered : self::HARD_BYTES));
        return ['hard' => $hard, 'soft' => max(1, $hard - min(1024, (int) ceil($hard / 12)))];
    }

    /**
     * Enable protection only on a compatible, untouched authenticated response.
     *
     * @param int $hardBytes Hard bytes.
     * @return bool Result.
     */
    public static function arm(int $hardBytes): bool
    {
        if (!self::$installed || self::$closed || headers_sent() || self::measure(headers_list())['bytes'] !== 0) {
            return false;
        }
        if (!defined('LITESPEED_ON') || !LITESPEED_ON || defined('LITESPEED_DID_send_headers')) {
            return false;
        }
        if (!class_exists('\LiteSpeed\Purge') || !is_callable(['\LiteSpeed\Purge', 'name'])
            || !defined('\LiteSpeed\Purge::DB_QUEUE') || !defined('\LiteSpeed\Purge::DB_QUEUE2')
            || [\LiteSpeed\Purge::name(\LiteSpeed\Purge::DB_QUEUE), \LiteSpeed\Purge::name(\LiteSpeed\Purge::DB_QUEUE2)] !== self::QUEUES) {
            return false;
        }
        self::$hardBytes = max(1, min(self::HARD_BYTES, $hardBytes));
        self::$active = true;
        return true;
    }

    /**
     * Guard the receipt for a purge staged by LiteSpeed's queue drain at bootstrap.
     *
     * @param array<string,mixed> $receipt Correlated response receipt.
     * @param mixed $fields Expected native queue fields.
     * @return bool Whether the carrier can verify the instruction at output.
     */
    public static function armNativeFullQueue(array $receipt, $fields): bool
    {
        if (!self::$installed || self::$closed || self::$active || headers_sent()
            || !is_array($fields) || !LiteSpeedNativeFullPurge::matchesFields($fields, headers_list())
            || LiteSpeedNativeFullPurge::queueHasFullInstruction()) {
            return false;
        }
        self::$receipt = $receipt;
        self::$nativeFullFields = $fields;
        return true;
    }

    /**
     * Stage exactly the instruction captured from the native queue write.
     *
     * @param array<string,mixed> $receipt Correlated HTTP receipt.
     * @param array<string,mixed> $job Authorized native job.
     * @param string $owner Current delivery lease.
     * @return bool Whether the instruction was staged.
     */
    public static function stageOwnedNativeFull(array $receipt, array $job, string $owner): bool
    {
        $fields = $job['plan']['native_full_fields'];
        if (!self::$installed || self::$closed || self::$active || self::$nativeFullFields !== []
            || headers_sent()
            || self::measure(headers_list())['bytes'] !== 0 || !LiteSpeedNativeFullPurge::validOwnedFields($fields)) {
            return false;
        }
        self::$ownedNativeFull = true;
        self::$nativeFullFields = $fields;
        self::$receipt = $receipt + ['cursor' => $job['cursor']];
        self::setOwnership($job['id'], $owner, $job['attempt']);
        foreach ($fields as $field) {
            header($field);
        }
        return true;
    }

    /**
     * Keep native signal suppression enabled through the entire guarded request.
     *
     * @return bool Result.
     */
    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * Report whether further native operations can safely reach this response.
     *
     * @return bool Result.
     */
    public static function isClosed(): bool
    {
        return self::$closed;
    }

    /**
     * Stage operation results for the final output-boundary decision.
     *
     * @param array<string,mixed> $receipt Receipt.
     * @return void No return value.
     */
    public static function setReceipt(array $receipt): void
    {
        self::$receipt = $receipt;
    }

    /**
     * Ownership is checked again at the actual response boundary, never exposed in JSON.
     *
     * @param string $jobId Job id.
     * @param string $owner Owner.
     * @param string $attempt Attempt.
     * @return void No return value.
     */
    public static function setOwnership(string $jobId, string $owner, string $attempt): void
    {
        self::$ownership = [$jobId, $owner, $attempt];
    }

    /**
     * Observe LiteSpeed's public post-finalization buffer callback.
     *
     * @param string $buffer Buffer.
     * @return string Result.
     */
    public static function markFinalized(string $buffer): string
    {
        if ((self::$active || self::$nativeFullFields !== []) && defined('LITESPEED_DID_send_headers') && LITESPEED_DID_send_headers) {
            self::$finalized = true;
        }
        return $buffer;
    }

    /**
     * A forced buffer close before WP shutdown cannot issue a successful receipt.
     *
     * @return void No return value.
     */
    public static function markShutdown(): void
    {
        self::$shutdownStarted = true;
    }

    /**
     * Preserve existing values; never clear or overwrite another request's native work.
     *
     * @param mixed $value Value.
     * @param string $option Option.
     * @param mixed $oldValue Old value.
     * @return mixed Result.
     */
    public static function protectNativeQueue($value, string $option, $oldValue)
    {
        return self::$active && in_array($option, self::QUEUES, true) ? $oldValue : $value;
    }

    /**
     * Count the actual serialized fields, including private sections, duplicates and CRLF.
     *
     * @param string[] $headers Headers.
     * @return array<string,mixed> Result.
     */
    public static function measure(array $headers): array
    {
        $bytes = 0;
        $fields = 0;
        foreach ($headers as $header) {
            if (preg_match('/^X-LiteSpeed-Purge(?:2)?:/i', (string) $header)) {
                $bytes += strlen((string) $header) + 2;
                ++$fields;
            }
        }
        return ['bytes' => $bytes, 'fields' => $fields];
    }

    /**
     * Pure final decision, also exercised by HTTP and standalone fixtures.
     *
     * @param array<string,mixed>|null $receipt Receipt.
     * @param string[] $headers Headers.
     * @param bool $finalized Finalized.
     * @param int $hardBytes Hard bytes.
     * @return array<string,mixed> Result.
     */
    public static function finalizeReceipt(?array $receipt, array $headers, bool $finalized, int $hardBytes): array
    {
        $measurement = self::measure($headers);
        $receipt = $receipt ?? ['confirmed' => false, 'failure_reason' => 'premature_output'];
        $receipt['final_bytes'] = $measurement['bytes'];
        $receipt['finalized'] = $finalized;
        if (empty($receipt['confirmed']) && isset($receipt['failure_reason'])) {
            return $receipt;
        }
        if (!$finalized || $measurement['bytes'] === 0) {
            $receipt['confirmed'] = false;
            $receipt['failure_reason'] = $finalized ? 'missing_purge_header' : 'finalization_unobserved';
        } elseif ($measurement['bytes'] > $hardBytes) {
            $receipt['confirmed'] = false;
            $receipt['failure_reason'] = 'header_overflow';
        }
        return $receipt;
    }

    /**
     * Issue the final correlated receipt and strip every purge field on rejection.
     *
     * @param string $buffer Buffer.
     * @param int $phase Phase.
     * @return string Result.
     */
    public static function filterOutput(string $buffer, int $phase): string
    {
        $nativeFull = self::$nativeFullFields !== [];
        if (!self::$active && !$nativeFull) {
            if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
                self::$closed = true;
            }
            return $buffer;
        }
        self::$closed = true;
        if (self::$bodyWritten) {
            return '';
        }
        $headers = headers_list();
        $receipt = self::finalizeReceipt(self::$receipt, $headers, self::$finalized, self::$hardBytes);
        if ($nativeFull && !LiteSpeedNativeFullPurge::matchesFields(self::$nativeFullFields, $headers)) {
            $receipt['confirmed'] = false;
            $receipt['failure_reason'] = 'native_full_header_changed';
        } elseif ($nativeFull && !self::$ownedNativeFull && LiteSpeedNativeFullPurge::queueHasFullInstruction()) {
            $receipt['confirmed'] = false;
            $receipt['failure_reason'] = 'native_full_queue_still_pending';
        }
        if (self::$ownership !== null) {
            [$id, $owner, $attempt] = self::$ownership;
            try {
                $job = LiteSpeedPurgeJobStore::load($id);
                $owned = $job !== null && LiteSpeedPurgeJobStore::owns($id, $owner) && ($job['attempt'] ?? '') === $attempt
                    && $job['state'] === 'delivering' && $job['cursor'] === ($receipt['cursor'] ?? null);
            } catch (\Throwable $error) {
                $owned = false;
            }
            if (!$owned) {
                $receipt['confirmed'] = false;
                $receipt['failure_reason'] = 'ownership_lost_at_response';
            }
        }
        if (headers_sent() || !($phase & PHP_OUTPUT_HANDLER_FINAL) || !self::$shutdownStarted) {
            $receipt['confirmed'] = false;
            $receipt['failure_reason'] = 'premature_output';
            self::$rejected = true;
        }
        if (self::$rejected) {
            $receipt['confirmed'] = false;
        }
        self::$bodyWritten = true;
        if (headers_sent()) {
            return (string) wp_json_encode($receipt);
        }
        if (empty($receipt['confirmed'])) {
            if (!$nativeFull || self::$ownedNativeFull) {
                // Only discard fields produced by our guarded batch.
                header_remove('X-LiteSpeed-Purge');
                header_remove('X-LiteSpeed-Purge2');
            }
            status_header(422);
        }
        header_remove('Content-Length');
        header('Content-Type: application/json; charset=UTF-8');
        return (string) wp_json_encode($receipt);
    }
}
