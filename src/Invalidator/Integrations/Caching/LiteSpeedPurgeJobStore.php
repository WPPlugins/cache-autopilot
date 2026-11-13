<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching;

/** Durable per-job state with authoritative compare-and-swap and a fenced site lease. */
final class LiteSpeedPurgeJobStore
{
    public const PREFIX = 'ekesto_eci_litespeed_job_';
    private const READY_PREFIX = 'ekesto_eci_litespeed_ready_';
    private const WAKE_PREFIX = 'ekesto_eci_litespeed_wake_';
    public const RECOVERY_HOOK = 'ekesto_eci_litespeed_recovery';
    public const CLAIM_CLEANUP_HOOK = 'ekesto_eci_litespeed_claim_cleanup';
    private const LEASE = 'ekesto_eci_litespeed_delivery_lease';
    public const LEASE_SECONDS = 120;

    /**
     * Persist an immutable plan and its recovery event before accepting ownership.
     *
     * @param array<string,mixed> $plan Plan.
     * @param array<string,mixed> $emission Emission.
     * @param bool $ready Ready.
     * @return array<string,mixed>|null Result.
     */
    public static function create(array $plan, array $emission, bool $ready): ?array
    {
        if (!is_array($plan['operations'] ?? null) || !self::isSerializable($plan) || !self::isSerializable($emission)) {
            return null;
        }
        $budgets = LiteSpeedPurgeResponseGuard::budgets();
        $job = [
            'schema' => isset($plan['native_full_fields']) ? 2 : 1,
            'id' => bin2hex(random_bytes(16)),
            'preparation_token' => bin2hex(random_bytes(16)),
            'plan_hash' => hash('sha256', serialize($plan)),
            'plan' => $plan,
            'emission' => $emission,
            'origin_ready' => $ready,
            'state' => 'pending',
            'cursor' => 0,
            'batch' => 0,
            'soft_bytes' => $budgets['soft'],
            'hard_bytes' => $budgets['hard'],
            'transport_retries' => 0,
            'recoveries' => 0,
            'created_at' => microtime(true),
            'origin_pid' => getmypid(),
            'post_operations' => count(array_filter($plan['operations'] ?? [], static fn($operation): bool => is_array($operation) && ($operation['kind'] ?? '') === 'post')),
            'url_operations' => count(array_filter($plan['operations'] ?? [], static fn($operation): bool => is_array($operation) && ($operation['kind'] ?? '') === 'url')),
            'updated_at' => time(),
        ];
        if (!self::validJob($job, $job['id'])) {
            return null;
        }
        if (!add_option(self::PREFIX . $job['id'], $job, '', false)) {
            return null;
        }
        if (!self::scheduleRecovery($job['id'])) {
            delete_option(self::PREFIX . $job['id']);
            return null;
        }
        if ($ready) {
            add_option(self::READY_PREFIX . $job['id'], $job['id'], '', false);
        }
        return $job;
    }

    /**
     * Read and validate a job directly from the authoritative options row.
     *
     * @param string $id Id.
     * @return array<string,mixed>|null Result.
     */
    public static function load(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $raw = self::readRaw(self::PREFIX . $id);
        $job = $raw === null ? null : maybe_unserialize($raw);
        return self::validJob($job, $id) ? $job : null;
    }

    /**
     * Record observed origin completion using its preparation identity.
     *
     * @param string $id Id.
     * @param string $preparationToken Preparation token.
     * @param bool $responseFinished Response finished.
     * @return bool Result.
     */
    public static function markReady(string $id, string $preparationToken, bool $responseFinished = false): bool
    {
        $job = self::load($id);
        if ($job === null || !hash_equals((string) $job['preparation_token'], $preparationToken) || $job['state'] !== 'pending') {
            return false;
        }
        $job['origin_ready'] = true;
        $job['origin_response_finished'] = $responseFinished;
        $job['origin_shutdown_completed_at'] = microtime(true);
        $saved = self::replaceJob($job);
        if ($saved) {
            add_option(self::READY_PREFIX . $id, $id, '', false);
        }
        return $saved;
    }

    /**
     * Replace an owned native plan while its origin is still building the purge.
     *
     * @param array<string,mixed> $job Job held by the origin.
     * @param array<string,mixed> $plan Final native fields.
     * @return array<string,mixed>|null Updated job.
     */
    public static function replaceNativeFullPlan(array $job, array $plan): ?array
    {
        $stored = self::load($job['id']);
        if ($stored === null || $stored['plan_hash'] !== $job['plan_hash']) {
            return null;
        }
        $updated = $stored;
        $updated['plan'] = $plan;
        $updated['plan_hash'] = hash('sha256', serialize($plan));
        return self::updatePreparingNativeFull($stored, $updated, $job['preparation_token']) ? $updated : null;
    }

    /**
     * Attach the native notification and make the captured fields deliverable.
     *
     * @param array<string,mixed> $job Job held by the origin.
     * @param array<string,mixed> $emission Captured bridge payload.
     * @param bool $responseFinished Whether the origin finished its response explicitly.
     * @return bool Whether the job became ready.
     */
    public static function readyNativeFull(array $job, array $emission, bool $responseFinished): bool
    {
        $stored = self::load($job['id']);
        if ($stored === null || $stored['plan_hash'] !== $job['plan_hash']) {
            return false;
        }
        $updated = $stored;
        $updated['emission'] = $emission;
        $updated['origin_ready'] = true;
        $updated['origin_response_finished'] = $responseFinished;
        $updated['origin_shutdown_completed_at'] = microtime(true);
        if (!self::updatePreparingNativeFull($stored, $updated, $job['preparation_token'])) {
            return false;
        }
        add_option(self::READY_PREFIX . $job['id'], $job['id'], '', false);
        return true;
    }

    /**
     * Allow mutation only while the preparation token owns an unready native job.
     *
     * @param array<string,mixed> $stored Authoritative snapshot.
     * @param array<string,mixed> $updated Proposed job.
     * @param string $token Origin preparation token.
     * @return bool Whether the snapshot was replaced.
     */
    private static function updatePreparingNativeFull(array $stored, array $updated, string $token): bool
    {
        return isset($stored['plan']['native_full_fields'], $updated['plan']['native_full_fields'])
            && $stored['state'] === 'pending' && !$stored['origin_ready']
            && hash_equals($stored['preparation_token'], $token) && self::validJob($updated, $stored['id'])
            && self::compareAndSwap(self::PREFIX . $stored['id'], serialize($stored), serialize($updated));
    }

    /**
     * A token is also the generation: a reclaimed lease fences the former worker.
     *
     * @param string $id Id.
     * @return string|null Result.
     */
    public static function acquire(string $id): ?string
    {
        $token = bin2hex(random_bytes(32));
        $lease = ['job' => $id, 'token' => $token, 'expires' => time() + self::LEASE_SECONDS];
        if (self::insertOwnedOption(self::LEASE, $lease)) {
            return $token;
        }
        $old = self::readRaw(self::LEASE);
        $value = $old === null ? null : maybe_unserialize($old);
        if (is_array($value) && (int) ($value['expires'] ?? 0) <= time() && self::compareAndSwap(self::LEASE, $old, serialize($lease))) {
            return $token;
        }
        return null;
    }

    /**
     * Check the authoritative live lease generation for this job.
     *
     * @param string $id Id.
     * @param string $token Token.
     * @return bool Result.
     */
    public static function owns(string $id, string $token): bool
    {
        $raw = self::readRaw(self::LEASE);
        $lease = $raw === null ? null : maybe_unserialize($raw);
        return is_array($lease) && ($lease['job'] ?? '') === $id
            && is_int($lease['expires'] ?? null) && $lease['expires'] > time()
            && is_string($lease['token'] ?? null) && hash_equals($lease['token'], $token);
    }

    /**
     * Renew owned execution and atomically fence the job update.
     *
     * @param array<string,mixed> $job Job.
     * @param string $token Token.
     * @return bool Result.
     */
    public static function save(array $job, string $token): bool
    {
        if (!is_string($job['id'] ?? null) || !self::validJob($job, $job['id'])) {
            return false;
        }
        if (!self::owns($job['id'], $token)) {
            return false;
        }
        // Renew before the next bounded HTTP operation; a stale owner cannot renew a successor.
        $raw = self::readRaw(self::LEASE);
        $lease = $raw === null ? null : maybe_unserialize($raw);
        if (!is_array($lease) || !hash_equals((string) ($lease['token'] ?? ''), $token)) {
            return false;
        }
        $lease['expires'] = time() + self::LEASE_SECONDS;
        return self::compareAndSwap(self::LEASE, $raw, serialize($lease)) && self::replaceJob($job, serialize($lease));
    }

    /**
     * Delete only the lease generation owned by this request.
     *
     * @param string $id Id.
     * @param string $token Token.
     * @return void No return value.
     */
    public static function release(string $id, string $token): void
    {
        global $wpdb;
        $raw = self::readRaw(self::LEASE);
        $lease = $raw === null ? null : maybe_unserialize($raw);
        if (!is_array($lease) || ($lease['job'] ?? '') !== $id || !hash_equals((string) ($lease['token'] ?? ''), $token)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-owned compare-and-delete.
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND BINARY option_value = %s", self::LEASE, $raw));
        wp_cache_delete(self::LEASE, 'options');
    }

    /**
     * Schedule recovery.
     *
     * @param string $id Id.
     * @return bool Whether a recovery event is already present or was persisted.
     */
    public static function scheduleRecovery(string $id): bool
    {
        if (wp_next_scheduled(self::RECOVERY_HOOK, [$id])) {
            return true;
        }
        return wp_schedule_single_event(time() + self::LEASE_SECONDS, self::RECOVERY_HOOK, [$id]) === true;
    }

    /**
     * A recovery blocked by a live lease waits for that actual generation's expiry.
     *
     * @param string $id Id.
     * @return void No return value.
     */
    public static function scheduleAfterLease(string $id): void
    {
        $raw = self::readRaw(self::LEASE);
        $lease = $raw === null ? null : maybe_unserialize($raw);
        $when = is_array($lease) ? max(time() + 5, (int) ($lease['expires'] ?? 0) + 1) : time() + 5;
        if (!wp_next_scheduled(self::RECOVERY_HOOK, [$id])) {
            wp_schedule_single_event($when, self::RECOVERY_HOOK, [$id]);
        }
    }

    /**
     * Finish.
     *
     * @param array<string,mixed> $job Job.
     * @param string $token Token.
     * @return bool Result.
     */
    public static function finish(array $job, string $token): bool
    {
        $saved = self::save($job, $token);
        if ($saved) {
            wp_clear_scheduled_hook(self::RECOVERY_HOOK, [$job['id']]);
            delete_option(self::READY_PREFIX . $job['id']);
            delete_option(self::WAKE_PREFIX . $job['id']);
            wp_schedule_single_event(time() + DAY_IN_SECONDS, self::RECOVERY_HOOK, [$job['id']]);
        }
        return $saved;
    }

    /**
     * Cancel only a still-preparing job owned by this origin request.
     *
     * @param string $id Id.
     * @param string $preparationToken Preparation token.
     * @return void No return value.
     */
    public static function cancelPrepared(string $id, string $preparationToken): void
    {
        $job = self::load($id);
        if ($job === null || $job['state'] !== 'pending' || !empty($job['origin_ready']) || !hash_equals($job['preparation_token'], $preparationToken)) {
            return;
        }
        $job['state'] = 'cancelled';
        if (self::replaceJob($job)) {
            wp_clear_scheduled_hook(self::RECOVERY_HOOK, [$id]);
            wp_schedule_single_event(time() + DAY_IN_SECONDS, self::RECOVERY_HOOK, [$id]);
        }
    }

    /**
     * Terminal payloads remain inspectable for one day, then are removed.
     *
     * @param string $id Id.
     * @return void No return value.
     */
    public static function deleteTerminal(string $id): void
    {
        $job = self::load($id);
        if ($job !== null && in_array($job['state'], ['completed', 'failed', 'cancelled'], true)) {
            delete_option(self::PREFIX . $id);
            delete_option(self::READY_PREFIX . $id);
        }
    }

    /**
     * Schedule claim cleanup.
     *
     * @param string $name Name.
     * @return void No return value.
     */
    public static function scheduleClaimCleanup(string $name): void
    {
        wp_schedule_single_event(time() + self::LEASE_SECONDS, self::CLAIM_CLEANUP_HOOK, [$name]);
    }

    /**
     * Reserve one bounded worker wakeup, separately from the delivery lease.
     *
     * @param string $id Id.
     * @return string|null Result.
     */
    public static function acquireWake(string $id): ?string
    {
        $token = bin2hex(random_bytes(16));
        $value = ['token' => $token, 'expires' => time() + self::LEASE_SECONDS];
        $name = self::WAKE_PREFIX . $id;
        if (self::insertOwnedOption($name, $value)) {
            return $token;
        }
        $raw = self::readRaw($name);
        $old = $raw === null ? null : maybe_unserialize($raw);
        return is_array($old) && (int) ($old['expires'] ?? 0) <= time() && self::compareAndSwap($name, $raw, serialize($value)) ? $token : null;
    }

    /**
     * Delete only the wake generation owned by this worker.
     *
     * @param string $id Id.
     * @param string $token Token.
     * @return void No return value.
     */
    public static function releaseWake(string $id, string $token): void
    {
        global $wpdb;
        $name = self::WAKE_PREFIX . $id;
        $raw = self::readRaw($name);
        $value = $raw === null ? null : maybe_unserialize($raw);
        if (!is_array($value) || !hash_equals((string) ($value['token'] ?? ''), $token)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-owned compare-and-delete.
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND BINARY option_value = %s", $name, $raw));
        wp_cache_delete($name, 'options');
    }

    /**
     * Remove an expired one-time claim without touching other transport state.
     *
     * @param string $name Name.
     * @return void No return value.
     */
    public static function cleanupClaim(string $name): void
    {
        if (!preg_match('/^ekesto_eci_litespeed_purge_[a-f0-9]{32}$/', $name)) {
            return;
        }
        $raw = self::readRaw($name);
        $claim = $raw === null ? null : maybe_unserialize($raw);
        if (is_array($claim) && (int) ($claim['expires_at'] ?? 0) <= time()) {
            delete_option($name);
        }
    }

    /**
     * Find only this transport's pending jobs; no shared read-modify-write queue.
     *
     * @return string|null Result.
     */
    public static function nextReady(): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative transport wakeup after lease release.
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM `{$wpdb->options}` WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 50", $wpdb->esc_like(self::READY_PREFIX) . '%'));
        foreach ($names as $name) {
            $job = self::load(substr($name, strlen(self::READY_PREFIX)));
            if ($job !== null && $job['origin_ready'] && in_array($job['state'], ['pending', 'delivering'], true)) {
                return (string) $job['id'];
            }
            delete_option($name);
        }
        return null;
    }

    /**
     * Invalidate leases and clear transport state on deactivation or uninstall.
     *
     * @return void No return value.
     */
    public static function cleanup(): void
    {
        wp_unschedule_hook(self::RECOVERY_HOOK);
        wp_unschedule_hook(self::CLAIM_CLEANUP_HOOK);
        // Deactivation also invalidates in-flight ownership and removes jobs whose recovery hooks were cleared.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lifecycle teardown removes only plugin-owned transport rows.
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM `{$wpdb->options}` WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name = %s", $wpdb->esc_like(self::PREFIX) . '%', $wpdb->esc_like(self::READY_PREFIX) . '%', $wpdb->esc_like(self::WAKE_PREFIX) . '%', $wpdb->esc_like('ekesto_eci_litespeed_purge_') . '%', self::LEASE));
        foreach ($names as $name) {
            delete_option($name);
        }
    }

    /**
     * Advance mutable job state while preserving its immutable plan and payload.
     *
     * @param array<string,mixed> $job Job.
     * @param string|null $lease Lease.
     * @return bool Result.
     */
    private static function replaceJob(array $job, ?string $lease = null): bool
    {
        $name = self::PREFIX . $job['id'];
        $raw = self::readRaw($name);
        $old = $raw === null ? null : maybe_unserialize($raw);
        if (!is_array($old) || ($old['plan_hash'] ?? '') !== $job['plan_hash']
            || !hash_equals($job['plan_hash'], hash('sha256', serialize($job['plan'])))
            || serialize($old['emission'] ?? null) !== serialize($job['emission'])
            || ($old['cursor'] ?? 0) > $job['cursor']
            || (in_array($old['state'] ?? '', ['completed', 'failed', 'cancelled', 'emitting'], true) && $old['state'] !== $job['state'] && !($old['state'] === 'emitting' && in_array($job['state'], ['completed', 'failed'], true)))) {
            return false;
        }
        $job['updated_at'] = time();
        if ($lease !== null) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fence the cursor update and lease generation in the same SQL statement.
            $changed = $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` AS job INNER JOIN `{$wpdb->options}` AS lease ON lease.option_name = %s SET job.option_value = %s WHERE job.option_name = %s AND BINARY job.option_value = %s AND BINARY lease.option_value = %s", self::LEASE, serialize($job), $name, $raw, $lease));
            if ($changed === 1) {
                wp_cache_delete($name, 'options');
                return true;
            }
            return $raw === serialize($job) && self::readRaw(self::LEASE) === $lease;
        }
        return self::compareAndSwap($name, $raw, serialize($job));
    }

    /**
     * Validate deferred state before trusting its schema, cursor, operations or emission.
     *
     * @param mixed $job Job.
     * @param string $id Id.
     * @return bool Result.
     */
    private static function validJob($job, string $id): bool
    {
        if (!is_array($job) || ($job['schema'] ?? null) !== (isset($job['plan']['native_full_fields']) ? 2 : 1) || ($job['id'] ?? '') !== $id
            || !is_string($job['preparation_token'] ?? null) || !preg_match('/^[a-f0-9]{32}$/', $job['preparation_token'])
            || !is_array($job['plan'] ?? null) || !is_array($job['plan']['operations'] ?? null)
            || array_values($job['plan']['operations']) !== $job['plan']['operations']
            || !is_string($job['plan_hash'] ?? null) || !hash_equals($job['plan_hash'], hash('sha256', serialize($job['plan'])))
            || !is_array($job['emission'] ?? null) || !is_bool($job['origin_ready'] ?? null)
            || !in_array($job['state'] ?? '', ['pending', 'delivering', 'emitting', 'completed', 'failed', 'cancelled'], true)) {
            return false;
        }
        foreach (['cursor', 'batch', 'hard_bytes', 'soft_bytes', 'transport_retries', 'recoveries', 'updated_at'] as $key) {
            if (!is_int($job[$key] ?? null) || $job[$key] < 0) {
                return false;
            }
        }
        if ($job['cursor'] > count($job['plan']['operations']) || $job['hard_bytes'] < 1 || $job['hard_bytes'] > LiteSpeedPurgeResponseGuard::HARD_BYTES
            || $job['soft_bytes'] < 1 || $job['soft_bytes'] > $job['hard_bytes'] || !self::isSerializable($job)) {
            return false;
        }
        if ($job['emission'] !== [] && (!is_array($job['emission']['urls'] ?? null) || !is_array($job['emission']['context'] ?? null))) {
            return false;
        }
        if (array_key_exists('native_full_fields', $job['plan'])
            && ($job['plan']['operations'] !== [] || !is_array($job['plan']['native_full_fields'])
                || !LiteSpeedNativeFullPurge::validOwnedFields($job['plan']['native_full_fields']))) {
            return false;
        }
        foreach ($job['plan']['operations'] as $operation) {
            if (!is_array($operation) || !array_key_exists('language', $operation) || ($operation['language'] !== null && !is_string($operation['language']))) {
                return false;
            }
            if (($operation['kind'] ?? '') === 'post') {
                if (!is_int($operation['post_id'] ?? null) || $operation['post_id'] <= 0) {
                    return false;
                }
            } elseif (($operation['kind'] ?? '') !== 'url' || !is_string($operation['url'] ?? null) || $operation['url'] === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Bypass closed or stale object caches when reading transport state.
     *
     * @param string $name Name.
     * @return string|null Result.
     */
    private static function readRaw(string $name): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases/cursors must bypass possibly closed or stale object caches.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name));
        return is_string($raw) ? $raw : null;
    }

    /**
     * Acquire a unique row without cached option reads or WordPress's upsert.
     *
     * @param string $name Lease or wake option name.
     * @param array<string,mixed> $value New ownership generation.
     * @return bool Whether this request inserted the row.
     */
    private static function insertOwnedOption(string $name, array $value): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE cannot replace a concurrent owner; option API upsert can.
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, serialize($value)));
        if ($inserted === 1) {
            wp_cache_delete($name, 'options');
            wp_cache_delete('notoptions', 'options');
            return true;
        }
        return false;
    }

    /**
     * Replace exactly the observed serialized generation.
     *
     * @param string $name Name.
     * @param string $old Old.
     * @param string $new New.
     * @return bool Result.
     */
    private static function compareAndSwap(string $name, string $old, string $new): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic ownership/state transition.
        $changed = $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $new, $name, $old));
        if ($changed === 1) {
            wp_cache_delete($name, 'options');
            return true;
        }
        return $old === $new && self::readRaw($name) === $old;
    }

    /**
     * Reject object/resource payloads and excessive or cyclic nesting.
     *
     * @param mixed $value Value.
     * @param int $depth Depth.
     * @return bool Result.
     */
    private static function isSerializable($value, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isSerializable($item, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        return $value === null || is_scalar($value);
    }
}
