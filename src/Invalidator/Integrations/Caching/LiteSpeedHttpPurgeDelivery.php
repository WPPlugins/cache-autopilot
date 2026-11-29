<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Caching;

use Ekesto\CacheInvalidator\Core\EmissionHelper;
use Ekesto\CacheInvalidator\Core\PurgeCoordinator;
use Ekesto\CacheInvalidator\Core\Lifecycle;
use Ekesto\CacheInvalidator\Integrations\Caching\Adapters\LiteSpeedCacheAdapter;
use Ekesto\CacheInvalidator\Integrations\Multilingual\LanguageResolverFactory;
use Ekesto\CacheInvalidator\Settings;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Delivers LiteSpeed purge instructions through a completed HTTP response.
 */
final class LiteSpeedHttpPurgeDelivery
{
    /** Internal REST route receiving synchronous LiteSpeed purge requests. */
    private const REST_ROUTE = '/internal/litespeed-purge';

    /** Prefix for one-time, non-autoloaded purge claims. */
    private const CLAIM_OPTION_PREFIX = 'ekesto_eci_litespeed_purge_';

    /** Maximum age of one purge claim in seconds. */
    private const CLAIM_TTL_SECONDS = 120;

    /** Maximum duration of the blocking internal HTTP request. */
    private const DISPATCH_TIMEOUT_SECONDS = 20;

    /** @var array<int,array<string,mixed>> Authorized claims keyed by REST request object ID. */
    private static array $authorizedClaims = [];

    /** Whether the current request is executing an authorized bridge operation. */
    private static bool $handlingRequest = false;

    /** @var array<string,string> Origin job IDs and preparation tokens. */
    private static array $originJobs = [];
    private static ?float $coordinatorStarted = null;

    /**
     * Register the internal REST route.
     *
     * @return void
     */
    public static function registerHooks(): void
    {
        LiteSpeedPurgeResponseGuard::install();
        add_action('rest_api_init', [self::class, 'registerRestEndpoint']);
        add_action('shutdown', [self::class, 'registerOriginCompletion'], PHP_INT_MAX);
        add_action(LiteSpeedPurgeJobStore::RECOVERY_HOOK, [self::class, 'recover']);
        add_action(LiteSpeedPurgeJobStore::CLAIM_CLEANUP_HOOK, [LiteSpeedPurgeJobStore::class, 'cleanupClaim']);
    }

    /**
     * Capture the native operation and defer its warmup intent until delivery.
     *
     * @param array<string,mixed> $context Invalidation context.
     * @return void
     */
    public static function observeNativeFullPurge(array $context): void
    {
        LiteSpeedNativeFullPurge::capture(EmissionHelper::preparePayload([], $context)['context']);
    }

    /**
     * Verify a separate response carrying the original queued instruction.
     *
     * @param array<string,string> $fields Expected native fields keyed by option.
     * @return bool Whether the correlated carrier response completed.
     */
    public static function deliverNativeFullQueue(array $fields): bool
    {
        try {
            $result = self::dispatch('native_full_queue', ['fields' => $fields]);
            return !empty($result['confirmed']) && !empty($result['finalized'])
                && !LiteSpeedNativeFullPurge::queueHasFullInstruction();
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * Release an owned native instruction after the originating request ends.
     *
     * @param array<string,mixed> $job Native job.
     * @param array<string,mixed> $emission Bridge payload, when safe to emit.
     * @param bool $responseFinished Whether the origin explicitly finished.
     * @return void
     */
    public static function releaseNativeFullJob(array $job, array $emission, bool $responseFinished): void
    {
        if (!LiteSpeedPurgeJobStore::readyNativeFull($job, $emission, $responseFinished)) {
            Debug::error('litespeed_native_full_purge_release_failed', [
                'job_id' => $job['id'], 'correlation_id' => $job['plan']['native_full_correlation_id'] ?? '',
            ]);
            return;
        }
        if ($responseFinished && !self::isUnsafeExecutionContext() && self::hasHeadroom(microtime(true))) {
            self::coordinate($job['id']);
        } else {
            self::wake($job['id']);
        }
    }

    /**
     * Dispatch after confirmed queue delivery when the origin cannot finish explicitly.
     *
     * @param array<string,mixed> $context Captured bridge context.
     * @return bool Whether the handoff worker accepted the intent.
     */
    public static function dispatchNativeFullEmission(array $context): bool
    {
        return !empty(self::dispatch('native_full_emit', ['context' => $context])['confirmed']);
    }

    /**
     * Register the internal LiteSpeed purge endpoint.
     *
     * @return void
     */
    public static function registerRestEndpoint(): void
    {
        register_rest_route(Settings::REST_NAMESPACE, self::REST_ROUTE, [
            'methods' => 'POST',
            'callback' => [self::class, 'handleRequest'],
            'permission_callback' => [self::class, 'authorizeRequest'],
            'args' => [
                'claim_id' => [
                    'type' => 'string',
                    'required' => true,
                ],
                'token' => [
                    'type' => 'string',
                    'required' => true,
                ],
            ],
        ]);
    }

    /**
     * Determine whether this adapter must purge through a real HTTP response.
     *
     * @param CacheAdapterInterface $adapter Active cache adapter.
     * @param bool                  $requireReceipt Caller must obtain a confirmed receipt.
     * @return bool
     */
    public static function requiresHttpDelivery(CacheAdapterInterface $adapter, bool $requireReceipt = false): bool
    {
        return !self::$handlingRequest
            && $adapter instanceof LiteSpeedCacheAdapter
            && ($requireReceipt || self::isUnsafeExecutionContext()
                || \Ekesto\CacheAutopilot\HttpResponseLifecycle::isFinished());
    }

    /**
     * Deliver one resolved targeted purge operation.
     *
     * @param int[]    $postIds Post IDs to purge.
     * @param string[] $urls Resolved URLs to purge.
     * @param string[] $fanoutLanguages Pre-resolved language codes.
     * @return array<string,mixed> Delivery result.
     */
    public static function deliverTargets(array $postIds, array $urls, array $fanoutLanguages): array
    {
        $postIds = self::normalizePostIds($postIds);
        $urls = self::normalizeUrls($urls);
        $plan = PurgeCoordinator::planResolvedTargets($postIds, $urls, LanguageResolverFactory::create(), self::normalizeStrings($fanoutLanguages));
        return self::executePrepared($plan);
    }

    /**
     * Deliver one post-ID-only purge operation.
     *
     * @param int[]    $postIds Post IDs to purge.
     * @param string[] $fanoutLanguages Pre-resolved language codes.
     * @return array<string,mixed> Delivery result.
     */
    public static function deliverPostIds(array $postIds, array $fanoutLanguages): array
    {
        return self::deliverTargets($postIds, [], $fanoutLanguages);
    }

    /**
     * Deliver one full LiteSpeed purge operation.
     *
     * @return bool True only after the bridge response completes successfully.
     */
    public static function deliverFullPurge(): bool
    {
        $result = self::dispatch('full', []);
        return !empty($result['confirmed']) && !empty($result['full_purge_executed']);
    }

    /**
     * Authenticate and consume one internal purge claim.
     *
     * @param \WP_REST_Request $request Incoming REST request.
     * @return true|\WP_Error
     */
    public static function authorizeRequest(\WP_REST_Request $request)
    {
        $claimId = $request->get_param('claim_id');
        $token = $request->get_param('token');

        if (
            !is_string($claimId)
            || !is_string($token)
            || !preg_match('/^[a-f0-9]{32}$/', $claimId)
            || !preg_match('/^[a-f0-9]{64}$/', $token)
        ) {
            return self::deniedResponse();
        }

        $claim = self::consumeClaim($claimId, $token);
        if ($claim === null || self::isUnsafeExecutionContext()) {
            return self::deniedResponse();
        }

        $adapter = AdapterManager::getOperationalAdapter();
        if (!$adapter instanceof LiteSpeedCacheAdapter) {
            return self::deniedResponse();
        }

        self::$authorizedClaims[spl_object_id($request)] = $claim;
        return true;
    }

    /**
     * Execute one authorized LiteSpeed purge operation.
     *
     * @param \WP_REST_Request $request Authorized REST request.
     * @return \WP_REST_Response|\WP_Error
     */
    public static function handleRequest(\WP_REST_Request $request)
    {
        $requestId = spl_object_id($request);
        $claim = self::$authorizedClaims[$requestId] ?? null;
        unset(self::$authorizedClaims[$requestId]);

        if (!is_array($claim)) {
            return self::deniedResponse();
        }

        $adapter = AdapterManager::getOperationalAdapter();
        if (!$adapter instanceof LiteSpeedCacheAdapter) {
            return new \WP_Error(
                'eci_litespeed_bridge_adapter_unavailable',
                __('LiteSpeed Cache is not available for internal purge delivery.', 'cache-autopilot'),
                ['status' => 409]
            );
        }

        self::$handlingRequest = true;
        try {
            $operation = (string) ($claim['operation'] ?? '');
            $correlationId = (string) ($claim['correlation_id'] ?? '');

            if ($operation === 'native_full_queue') {
                $receipt = [
                    'confirmed' => true,
                    'operation' => $operation,
                    'correlation_id' => $correlationId,
                ];
                if (!LiteSpeedPurgeResponseGuard::armNativeFullQueue($receipt, $claim['fields'] ?? [])) {
                    return new \WP_Error('eci_litespeed_native_queue_missing', __('The native purge instruction was not staged on this response.', 'cache-autopilot'), ['status' => 409]);
                }
                $receipt['confirmed'] = false;
                return self::successResponse($receipt);
            }

            if ($operation === 'native_full_owned') {
                $job = LiteSpeedPurgeJobStore::load((string) ($claim['job_id'] ?? ''));
                if ($job === null || $job['state'] !== 'delivering' || !$job['origin_ready']
                    || ($claim['plan_hash'] ?? '') !== $job['plan_hash'] || ($claim['attempt'] ?? '') !== ($job['attempt'] ?? null)
                    || !isset($job['plan']['native_full_fields'])
                    || !LiteSpeedPurgeJobStore::owns($job['id'], (string) ($claim['owner'] ?? ''))) {
                    return self::deniedResponse();
                }
                $receipt = ['confirmed' => true, 'operation' => $operation, 'correlation_id' => $correlationId];
                if (!LiteSpeedPurgeResponseGuard::stageOwnedNativeFull($receipt, $job, (string) $claim['owner'])) {
                    $receipt['confirmed'] = false;
                    $receipt['failure_reason'] = 'native_full_carrier_conflict';
                    $response = self::successResponse($receipt);
                    $response->set_status(409);
                    return $response;
                }
                $receipt['confirmed'] = false;
                return self::successResponse($receipt);
            }

            if ($operation === 'native_full_emit') {
                $context = $claim['context'] ?? null;
                if (!is_array($context) || ($context['source'] ?? '') !== 'litespeed'
                    || ($context['resolution'] ?? '') !== 'GLOBAL_INVALIDATION') {
                    return self::deniedResponse();
                }
                if (LiteSpeedNativeFullPurge::workerCarriesFullPurge() || LiteSpeedNativeFullPurge::queueHasFullInstruction()) {
                    return new \WP_Error('eci_litespeed_native_emit_is_carrier', __('This response carries another native full purge.', 'cache-autopilot'), ['status' => 409]);
                }
                LiteSpeedNativeFullPurge::emit($context);
                return self::successResponse(['confirmed' => true, 'operation' => $operation, 'correlation_id' => $correlationId]);
            }

            if ($operation === 'continue') {
                $job = LiteSpeedPurgeJobStore::load((string) ($claim['job_id'] ?? ''));
                if ($job === null || ($claim['plan_hash'] ?? '') !== $job['plan_hash']) {
                    return self::deniedResponse();
                }
                LiteSpeedPurgeJobStore::releaseWake($job['id'], (string) ($claim['wake_token'] ?? ''));
                self::coordinate($job['id']);
                return self::successResponse(['confirmed' => true, 'operation' => 'continue', 'correlation_id' => $correlationId]);
            }

            if ($operation === 'batch') {
                return self::handleBatch($claim, $adapter);
            }

            if ($operation === 'full') {
                $executed = $adapter->purgeAll();
                if (!$executed) {
                    return new \WP_Error(
                        'eci_litespeed_bridge_full_purge_failed',
                        __('LiteSpeed full purge dispatch failed.', 'cache-autopilot'),
                        ['status' => 502]
                    );
                }

                return self::successResponse([
                    'confirmed' => true,
                    'operation' => 'full',
                    'correlation_id' => $correlationId,
                    'full_purge_executed' => true,
                ]);
            }

            if ($operation !== 'targets') {
                return self::deniedResponse();
            }

            $resolver = LanguageResolverFactory::create();
            $plan = PurgeCoordinator::planResolvedTargets(
                self::normalizePostIds((array) ($claim['post_ids'] ?? [])),
                self::normalizeUrls((array) ($claim['urls'] ?? [])),
                $resolver,
                self::normalizeStrings((array) ($claim['fanout_languages'] ?? []))
            );
            $result = self::executePrepared($plan);

            return self::successResponse([
                'confirmed' => !empty($result['confirmed']),
                'operation' => 'targets',
                'correlation_id' => $correlationId,
                'result' => $result,
            ]);
        } catch (\Throwable $error) {
            Debug::error('LiteSpeed HTTP purge bridge execution failed', [
                'reason' => 'execution_exception',
                'operation' => (string) ($claim['operation'] ?? ''),
                'correlation_id' => (string) ($claim['correlation_id'] ?? ''),
            ]);

            return new \WP_Error(
                'eci_litespeed_bridge_execution_failed',
                __('LiteSpeed internal purge delivery failed.', 'cache-autopilot'),
                ['status' => 500]
            );
        } finally {
            self::$handlingRequest = false;
        }
    }

    /**
     * Whether targeted work uses immutable plans in every execution context.
     *
     * @param CacheAdapterInterface $adapter Adapter.
     * @return bool Result.
     */
    public static function supportsPreparedDelivery(CacheAdapterInterface $adapter): bool
    {
        return $adapter instanceof LiteSpeedCacheAdapter;
    }

    /**
     * Persist one complete payload before any purge or warmup can run.
     *
     * @param array<string,mixed> $plan Plan.
     * @param array<string,mixed> $emission Emission.
     * @return bool Result.
     */
    public static function submitPrepared(array $plan, array $emission): bool
    {
        if (self::isUpgradeRequest()) {
            return false;
        }
        // Work raised by a post-response listener has already crossed the origin boundary.
        $background = self::isUnsafeExecutionContext() || \Ekesto\CacheAutopilot\HttpResponseLifecycle::isFinished();
        try {
            $job = LiteSpeedPurgeJobStore::create($plan, $emission, $background);
        } catch (\Throwable $error) {
            $job = null;
        }
        if ($job === null) {
            self::logFailure('job_persistence_failed', 'batch', '');
            return false;
        }
        self::logJob('planned', $job);
        if ($background) {
            self::coordinate($job['id']);
        } else {
            self::$originJobs[$job['id']] = $job['preparation_token'];
        }
        return true;
    }

    /**
     * Synchronous compatibility entry; targeted consumers must use submitPrepared for deferred emission.
     *
     * @param array<string,mixed> $plan Plan.
     * @return array<string,mixed> Result.
     */
    public static function executePrepared(array $plan): array
    {
        try {
            $job = LiteSpeedPurgeJobStore::create($plan, [], true);
        } catch (\Throwable $error) {
            $job = null;
        }
        if ($job === null) {
            return ['confirmed' => false];
        }
        self::coordinate($job['id']);
        $stored = LiteSpeedPurgeJobStore::load($job['id']);
        $confirmed = $stored !== null && $stored['state'] === 'completed';
        return [
            'confirmed' => $confirmed,
            'post_urls' => $confirmed ? (array) ($plan['post_urls'] ?? []) : [],
            'purged_urls_directly' => $confirmed ? (array) ($plan['url_targets'] ?? []) : [],
            'purge_skipped_urls' => $confirmed ? [] : (array) ($plan['url_targets'] ?? []),
        ];
    }

    /**
     * Append after WP shutdown (including wp_cache_close) and existing PHP shutdown callbacks.
     *
     * @return void No return value.
     */
    public static function registerOriginCompletion(): void
    {
        if (self::$originJobs === []) {
            return;
        }
        register_shutdown_function([self::class, 'completeOrigin']);
    }

    /**
     * Finish the editor response before sequential delivery; no native work was staged here.
     *
     * @return void No return value.
     */
    public static function completeOrigin(): void
    {
        if (self::$originJobs === []) {
            return;
        }
        // A full purge elsewhere in the request cannot establish coverage of these plans.
        $cancel = self::isUpgradeRequest();
        $finished = !$cancel && \Ekesto\CacheAutopilot\HttpResponseLifecycle::finish();
        $jobs = self::$originJobs;
        self::$originJobs = [];
        foreach ($jobs as $id => $preparationToken) {
            if ($cancel) {
                LiteSpeedPurgeJobStore::cancelPrepared($id, $preparationToken);
                continue;
            }
            if (!LiteSpeedPurgeJobStore::markReady($id, $preparationToken, $finished)) {
                continue;
            }
            $readyJob = LiteSpeedPurgeJobStore::load($id);
            if ($readyJob !== null) {
                self::logJob($finished ? 'origin_response_finished' : 'origin_shutdown_completed', $readyJob);
            }
            if ($finished) {
                self::coordinate($id);
            } else {
                self::wake($id);
            }
        }
    }

    /**
     * Bounded recovery only; an uncertain emission claim is never replayed.
     *
     * @param string $id Id.
     * @return void No return value.
     */
    public static function recover(string $id): void
    {
        $job = LiteSpeedPurgeJobStore::load($id);
        if ($job === null) {
            return;
        }
        if (in_array($job['state'], ['completed', 'failed', 'cancelled'], true)) {
            LiteSpeedPurgeJobStore::deleteTerminal($id);
            return;
        }
        $next = !empty($job['origin_ready']) && $job['state'] !== 'emitting' ? LiteSpeedPurgeJobStore::nextReady() : null;
        if ($next !== null && $next !== $id) {
            self::wake($next);
            LiteSpeedPurgeJobStore::scheduleRecovery($id);
            return;
        }
        $token = LiteSpeedPurgeJobStore::acquire($id);
        if ($token === null) {
            LiteSpeedPurgeJobStore::scheduleAfterLease($id);
            return;
        }
        try {
            $job = LiteSpeedPurgeJobStore::load($id);
            if ($job === null) {
                return;
            }
            if (isset($job['plan']['native_full_fields']) && $job['state'] === 'delivering') {
                self::failJob($job, $token, 'native_full_delivery_uncertain');
                return;
            }
            if ($job['state'] === 'emitting' || empty($job['origin_ready']) || (int) $job['recoveries'] >= 2) {
                self::failJob($job, $token, $job['state'] === 'emitting' ? 'emission_uncertain' : (empty($job['origin_ready']) ? 'origin_completion_unobserved' : 'recovery_exhausted'));
                return;
            }
            ++$job['recoveries'];
            if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                return;
            }
        } finally {
            LiteSpeedPurgeJobStore::release($id, $token);
        }
        self::coordinate($id);
    }

    /**
     * One site lease, sequential fresh responses, cooperative ten-second slice.
     *
     * @param string $id Id.
     * @return void No return value.
     */
    public static function coordinate(string $id): void
    {
        if (self::isUpgradeRequest() && (!\Ekesto\CacheAutopilot\HttpResponseLifecycle::isFinished()
            || !isset(LiteSpeedPurgeJobStore::load($id)['plan']['native_full_fields']))) {
            return;
        }
        $next = LiteSpeedPurgeJobStore::nextReady();
        if ($next !== null && $next !== $id) {
            self::wake($next);
            return;
        }
        $token = LiteSpeedPurgeJobStore::acquire($id);
        if ($token === null) {
            return;
        }
        $started = self::$coordinatorStarted ??= microtime(true);
        $continuation = false;
        try {
            $job = LiteSpeedPurgeJobStore::load($id);
            if ($job === null || empty($job['origin_ready']) || !in_array($job['state'], ['pending', 'delivering'], true)) {
                return;
            }
            $adapter = AdapterManager::getOperationalAdapter();
            if (!$adapter instanceof LiteSpeedCacheAdapter) {
                self::failJob($job, $token, 'adapter_unavailable');
                return;
            }
            $operations = $job['plan']['operations'];
            $total = count($operations);
            $cursorAtSliceStart = $job['cursor'];
            $job['delivery_started_at'] = $job['delivery_started_at'] ?? microtime(true);
            $job['coordinator_pid'] = getmypid();
            $job['delivery_mode'] = \Ekesto\CacheAutopilot\HttpResponseLifecycle::isFinished() ? 'post_response' : (self::isUnsafeExecutionContext() ? 'background' : 'worker');
            $job['initial_coordinator_pid'] = $job['initial_coordinator_pid'] ?? getmypid();
            $job['initial_delivery_mode'] = $job['initial_delivery_mode'] ?? $job['delivery_mode'];
            self::logJob('slice_started', $job);
            $nativeFull = isset($job['plan']['native_full_fields']);
            if ($nativeFull) {
                if ($job['state'] !== 'pending' || !self::deliverOwnedNativeFull($job, $token)) {
                    return;
                }
            }
            while ($job['cursor'] < $total) {
                if (microtime(true) - $started >= 10 || !self::hasHeadroom($started)) {
                    $job['continuation_reason'] = microtime(true) - $started >= 10 ? 'slice_budget' : 'execution_headroom';
                    if ($job['cursor'] === $cursorAtSliceStart && ++$job['recoveries'] >= 2) {
                        self::failJob($job, $token, 'nonprogress_continuation_exhausted');
                        return;
                    }
                    if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                        return;
                    }
                    self::logJob('continuation', $job, ['reason' => $job['continuation_reason']]);
                    $continuation = true;
                    break;
                }
                $limit = min($total - $job['cursor'], (int) ($job['next_limit'] ?? $total));
                $job['attempt'] = bin2hex(random_bytes(16));
                $job['state'] = 'delivering';
                if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                    return;
                }
                $receipt = self::dispatch('batch', [
                    'job_id' => $id,
                    'plan_hash' => $job['plan_hash'],
                    'cursor' => $job['cursor'],
                    'max_operations' => $limit,
                    'owner' => $token,
                    'attempt' => $job['attempt'],
                    'hard_bytes' => $job['hard_bytes'],
                    'soft_bytes' => $job['soft_bytes'],
                ]);
                if (!LiteSpeedPurgeJobStore::owns($id, $token)) {
                    return;
                }
                $receiptValid = self::matchesReceipt($receipt, $job, $limit);
                if (!$receiptValid || empty($receipt['confirmed'])) {
                    $reason = $receiptValid ? self::failureReason($receipt) : 'transport_failure';
                    if ($reason === 'header_overflow' && (int) $receipt['count'] > 1) {
                        $job['next_limit'] = max(1, intdiv((int) $receipt['count'], 2));
                    } elseif ($reason === 'transport_failure' && (int) $job['transport_retries'] === 0) {
                        ++$job['transport_retries'];
                        $job['hard_bytes'] = max(1, intdiv($job['hard_bytes'], 2));
                        $job['soft_bytes'] = max(1, min($job['soft_bytes'], $job['hard_bytes'] - min(1024, (int) ceil($job['hard_bytes'] / 12))));
                        $job['next_limit'] = max(1, intdiv($limit, 2));
                    } else {
                        self::failJob($job, $token, $reason === 'header_overflow' ? 'singleton_overflow' : $reason);
                        return;
                    }
                    self::logJob('retry', $job, ['reason' => $reason, 'count' => $receiptValid ? $receipt['count'] : 0]);
                    if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                        return;
                    }
                    continue;
                }
                $job['cursor'] += $receipt['count'];
                ++$job['batch'];
                $job['recoveries'] = 0;
                unset($job['next_limit']);
                if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                    return;
                }
                self::logJob('batch_confirmed', $job, ['count' => $receipt['count'], 'final_bytes' => $receipt['final_bytes'], 'http_status' => $receipt['http_status'] ?? 0, 'duration_ms' => $receipt['duration_ms'] ?? 0]);
            }
            if (!$continuation && $job['cursor'] === $total) {
                // Persist before crossing ECI. A crash here is uncertain and never automatically emits again.
                $job['state'] = 'emitting';
                if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                    return;
                }
                $job['eci_emission_followed'] = false;
                $job['eci_emission_suppressed'] = false;
                if ($job['emission'] !== []) {
                    $context = $job['emission']['context'];
                    $context['purged_urls_directly'] = (array) ($job['plan']['url_targets'] ?? []);
                    $context['purge_skipped_urls'] = [];
                    $context['litespeed_http_delivery_confirmed'] = true;
                    $context['litespeed_delivery_mode'] = $job['delivery_mode'];
                    $beforeDispatch = static fn() => self::logJob('eci_emission_started', $job);
                    if ($nativeFull) {
                        $beforeDispatch();
                        if (self::isUnsafeExecutionContext() || LiteSpeedNativeFullPurge::workerCarriesFullPurge()) {
                            if (!self::dispatchNativeFullEmission($context)) {
                                self::failJob($job, $token, 'native_full_emission_dispatch_failed');
                                return;
                            }
                        } else {
                            LiteSpeedNativeFullPurge::emit($context);
                        }
                        $job['eci_emission_followed'] = true;
                    } else {
                        $job['eci_emission_followed'] = EmissionHelper::dispatchPrepared(
                            $job['emission']['urls'],
                            $context,
                            true,
                            $beforeDispatch
                        );
                    }
                    $job['eci_emission_suppressed'] = !$job['eci_emission_followed'];
                    self::logJob($job['eci_emission_followed'] ? 'eci_emitted' : 'eci_emission_suppressed', $job);
                }
                $job['state'] = 'completed';
                $job['delivery_duration_ms'] = round((microtime(true) - $job['delivery_started_at']) * 1000);
                if (LiteSpeedPurgeJobStore::finish($job, $token)) {
                    self::logJob('completed', $job);
                } else {
                    self::logJob('emission_uncertain', $job);
                }
            }
        } catch (\Throwable $error) {
            // No exception messages: third-party errors can contain URLs or tokens.
            self::logFailure('coordinator_exception', 'batch', '');
        } finally {
            LiteSpeedPurgeJobStore::release($id, $token);
            if ($continuation) {
                self::wake($id);
            } else {
                $next = LiteSpeedPurgeJobStore::nextReady();
                if ($next !== null && $next !== $id) {
                    self::wake($next);
                }
            }
        }
    }

    /**
     * Deliver the captured fields once, retrying only a carrier that refused to stage them.
     *
     * @param array<string,mixed> $job Current native job.
     * @param string $token Fenced lease.
     * @return bool Whether an owned response completed with the captured fields.
     */
    private static function deliverOwnedNativeFull(array &$job, string $token): bool
    {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $job['state'] = 'delivering';
            $job['attempt'] = bin2hex(random_bytes(16));
            if (!LiteSpeedPurgeJobStore::save($job, $token)) {
                return false;
            }
            $receipt = self::dispatch('native_full_owned', [
                'job_id' => $job['id'], 'plan_hash' => $job['plan_hash'],
                'owner' => $token, 'attempt' => $job['attempt'],
            ]);
            if (!LiteSpeedPurgeJobStore::owns($job['id'], $token)) {
                return false;
            }
            if (($receipt['confirmed'] ?? false) === true && ($receipt['finalized'] ?? false) === true
                && is_int($receipt['final_bytes'] ?? null) && $receipt['final_bytes'] > 0
                && $receipt['final_bytes'] <= LiteSpeedPurgeResponseGuard::HARD_BYTES) {
                return true;
            }
            if (($receipt['failure_reason'] ?? '') !== 'native_full_carrier_conflict') {
                break;
            }
        }
        $reason = ($receipt['failure_reason'] ?? '') === 'native_full_carrier_conflict'
            ? 'native_full_carrier_conflict' : 'native_full_delivery_unconfirmed';
        self::failJob($job, $token, $reason);
        Debug::error('litespeed_native_full_purge_delivery_unconfirmed', [
            'job_id' => $job['id'], 'correlation_id' => $job['plan']['native_full_correlation_id'] ?? '', 'reason' => $reason,
        ]);
        return false;
    }

    /**
     * Verify final guard identity and bounds before accepting any cursor movement.
     *
     * @param array<string,mixed> $receipt Receipt.
     * @param array<string,mixed> $job Job.
     * @param int $limit Limit.
     * @return bool Result.
     */
    private static function matchesReceipt(array $receipt, array $job, int $limit): bool
    {
        return ($receipt['job_id'] ?? '') === $job['id']
            && is_bool($receipt['confirmed'] ?? null)
            && ($receipt['plan_hash'] ?? '') === $job['plan_hash']
            && ($receipt['attempt'] ?? '') === ($job['attempt'] ?? null)
            && ($receipt['cursor'] ?? null) === $job['cursor']
            && is_int($receipt['count'] ?? null) && $receipt['count'] >= 0 && $receipt['count'] <= $limit
            && is_int($receipt['final_bytes'] ?? null)
            && (empty($receipt['confirmed']) || ($receipt['count'] > 0 && !empty($receipt['finalized']) && $receipt['final_bytes'] > 0 && $receipt['final_bytes'] <= $job['hard_bytes']));
    }

    /**
     * Never pass arbitrary response text into support logs.
     *
     * @param array<string,mixed> $receipt Receipt.
     * @return string Result.
     */
    private static function failureReason(array $receipt): string
    {
        $reason = $receipt['failure_reason'] ?? null;
        return is_string($reason) && in_array($reason, [
            'header_overflow', 'missing_purge_header', 'finalization_unobserved', 'premature_output',
            'guard_or_ownership_unavailable', 'native_operation_failed', 'native_operation_exception',
            'language_resolver_unavailable', 'ownership_or_output_lost', 'ownership_lost_at_response',
        ], true) ? $reason : 'invalid_failure_receipt';
    }

    /**
     * Execute complete operations only. The outer guard issues the final receipt after LiteSpeed finalization.
     *
     * @param array<string,mixed> $claim Claim.
     * @param LiteSpeedCacheAdapter $adapter Adapter.
     * @return \WP_REST_Response Result.
     */
    private static function handleBatch(array $claim, LiteSpeedCacheAdapter $adapter): \WP_REST_Response
    {
        $job = LiteSpeedPurgeJobStore::load((string) ($claim['job_id'] ?? ''));
        $receipt = [
            'confirmed' => false, 'operation' => 'batch',
            'correlation_id' => (string) $claim['correlation_id'],
            'job_id' => (string) ($claim['job_id'] ?? ''),
            'plan_hash' => (string) ($claim['plan_hash'] ?? ''),
            'attempt' => (string) ($claim['attempt'] ?? ''),
            'cursor' => $claim['cursor'] ?? null, 'count' => 0, 'final_bytes' => 0, 'finalized' => false,
        ];
        if ($job === null || $job['state'] !== 'delivering' || empty($job['origin_ready'])
            || ($claim['cursor'] ?? null) !== $job['cursor'] || ($claim['plan_hash'] ?? '') !== $job['plan_hash']
            || ($claim['attempt'] ?? '') !== ($job['attempt'] ?? null)
            || !LiteSpeedPurgeJobStore::owns($job['id'], (string) ($claim['owner'] ?? ''))
            || !is_int($claim['max_operations'] ?? null) || $claim['max_operations'] < 1
            || ($claim['hard_bytes'] ?? null) !== $job['hard_bytes'] || ($claim['soft_bytes'] ?? null) !== $job['soft_bytes']
            || !LiteSpeedPurgeResponseGuard::arm($job['hard_bytes'])) {
            $receipt['failure_reason'] = 'guard_or_ownership_unavailable';
            return self::successResponse($receipt);
        }
        $resolver = LanguageResolverFactory::create();
        LiteSpeedPurgeResponseGuard::setOwnership($job['id'], $claim['owner'], $claim['attempt']);
        $previous = $resolver instanceof \Ekesto\CacheInvalidator\Integrations\Multilingual\CurrentLanguageResolverInterface ? $resolver->getCurrentLanguage() : null;
        $started = microtime(true);
        try {
            $total = count($job['plan']['operations']);
            for ($index = $job['cursor']; $index < $total && $receipt['count'] < $claim['max_operations']; ++$index) {
                if (LiteSpeedPurgeResponseGuard::isClosed() || !LiteSpeedPurgeJobStore::owns($job['id'], $claim['owner'])) {
                    $receipt['failure_reason'] = 'ownership_or_output_lost';
                    break;
                }
                $operation = $job['plan']['operations'][$index];
                $language = $operation['language'];
                if ($language !== null && $resolver === null) {
                    $receipt['failure_reason'] = 'language_resolver_unavailable';
                    break;
                }
                if ($resolver !== null) {
                    $resolver->switchLanguage($language);
                }
                $executed = $operation['kind'] === 'post'
                    ? (in_array(get_post_status($operation['post_id']), ['publish', 'trash', 'private', 'draft'], true) && $adapter->purgePostId($operation['post_id']))
                    : $adapter->purgeUrl($operation['url']);
                ++$receipt['count'];
                if (!$executed) {
                    $receipt['failure_reason'] = 'native_operation_failed';
                    break;
                }
                // Native hooks have already expanded this complete operation. Never trim their tag arrays.
                $bytes = LiteSpeedPurgeResponseGuard::measure(headers_list())['bytes'];
                if ($bytes >= $job['soft_bytes'] || microtime(true) - $started >= 1) {
                    break;
                }
            }
            if (!isset($receipt['failure_reason']) && $receipt['count'] > 0) {
                $receipt['confirmed'] = true;
            }
        } catch (\Throwable $error) {
            $receipt['failure_reason'] = 'native_operation_exception';
        } finally {
            if ($resolver !== null) {
                $resolver->switchLanguage($previous);
            }
        }
        LiteSpeedPurgeResponseGuard::setReceipt($receipt);
        // Never publish a provisional confirmation: only the outside output buffer can set it.
        $provisional = $receipt;
        $provisional['confirmed'] = false;
        $provisional['failure_reason'] = 'awaiting_final_response';
        return self::successResponse($provisional);
    }

    /**
     * Nonblocking wakeup; recovery cron is persisted independently of this request.
     *
     * @param string $id Id.
     * @return void No return value.
     */
    private static function wake(string $id): void
    {
        $job = LiteSpeedPurgeJobStore::load($id);
        if ($job === null || empty($job['origin_ready']) || !in_array($job['state'], ['pending', 'delivering'], true)) {
            return;
        }
        $wakeToken = LiteSpeedPurgeJobStore::acquireWake($id);
        if ($wakeToken === null) {
            return;
        }
        $result = self::dispatch('continue', ['job_id' => $id, 'plan_hash' => $job['plan_hash'], 'wake_token' => $wakeToken], false);
        if (empty($result['dispatched'])) {
            LiteSpeedPurgeJobStore::releaseWake($id, $wakeToken);
        }
    }

    /**
     * Mark terminal without emitting or escalating to a full purge.
     *
     * @param array<string,mixed> $job Job.
     * @param string $token Token.
     * @param string $reason Reason.
     * @return void No return value.
     */
    private static function failJob(array $job, string $token, string $reason): void
    {
        $job['state'] = 'failed';
        $job['failure_reason'] = $reason;
        // An uncertain emitting claim is a terminal failure, never an invitation to repeat ECI.
        LiteSpeedPurgeJobStore::finish($job, $token);
        self::logJob('failed', $job, ['reason' => $reason]);
    }

    /**
     * Counters only: no URLs, raw headers, ownership tokens or native tags.
     *
     * @param string $event Event.
     * @param array<string,mixed> $job Job.
     * @param array<string,mixed> $extra Extra.
     * @return void No return value.
     */
    private static function logJob(string $event, array $job, array $extra = []): void
    {
        Debug::log('litespeed_purge_job_' . $event, array_merge([
            'job_id' => $job['id'], 'correlation_id' => (string) ($job['emission']['context']['correlation_id'] ?? $job['plan']['native_full_correlation_id'] ?? ''),
            'cursor' => $job['cursor'], 'total' => count($job['plan']['operations']),
            'batch' => $job['batch'], 'soft_bytes' => $job['soft_bytes'], 'hard_bytes' => $job['hard_bytes'],
            'pid' => getmypid(), 'delivery_mode' => (string) ($job['delivery_mode'] ?? 'preparing'),
            'origin_response_finished' => !empty($job['origin_response_finished']),
            'remaining' => count($job['plan']['operations']) - $job['cursor'],
            'post_operations' => (int) ($job['post_operations'] ?? 0), 'url_operations' => (int) ($job['url_operations'] ?? 0),
            'delivery_duration_ms' => $job['delivery_duration_ms'] ?? 0,
            'eci_emission_followed' => !empty($job['eci_emission_followed']),
            'eci_emission_suppressed' => !empty($job['eci_emission_suppressed']),
        ], $extra));
    }

    /**
     * Avoid continuing near PHP time/memory exhaustion.
     *
     * @param float $started Started.
     * @return bool Result.
     */
    private static function hasHeadroom(float $started): bool
    {
        $max = (int) ini_get('max_execution_time');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP supplies a numeric timestamp, checked for type and range before use.
        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $requestStart = is_numeric($requestTime) ? (float) $requestTime : $started;
        if (!is_finite($requestStart) || $requestStart <= 0) {
            $requestStart = $started;
        }
        if ($max > 0 && microtime(true) - $requestStart + self::DISPATCH_TIMEOUT_SECONDS + 2 >= $max) {
            return false;
        }
        $memory = trim((string) ini_get('memory_limit'));
        if ($memory === '' || $memory === '-1') {
            return true;
        }
        $units = ['g' => 1073741824, 'm' => 1048576, 'k' => 1024];
        $limit = (int) $memory * ($units[strtolower(substr($memory, -1))] ?? 1);
        return $limit <= 0 || memory_get_usage(true) + 8 * 1048576 < $limit;
    }

    /**
     * Deferred operational work must not run during maintenance/install/update requests.
     *
     * @return bool Result.
     */
    private static function isUpgradeRequest(): bool
    {
        return (defined('ABSPATH') && class_exists(Lifecycle::class) && Lifecycle::isSensitiveRequest())
            || (defined('WP_INSTALLING') && WP_INSTALLING) || (function_exists('wp_is_maintenance_mode') && wp_is_maintenance_mode())
            || (function_exists('current_filter') && in_array(current_filter(), ['upgrader_process_complete', 'upgrader_pre_install', 'upgrader_post_install'], true));
    }

    /**
     * Persist and dispatch one internal purge operation.
     *
     * @param string              $operation Operation type.
     * @param array<string,mixed> $payload Operation payload.
     * @param bool $blocking Whether to wait for and validate the completed response.
     * @return array<string,mixed> Validated response payload.
     */
    private static function dispatch(string $operation, array $payload, bool $blocking = true): array
    {
        try {
            $claimId = bin2hex(random_bytes(16));
            $token = bin2hex(random_bytes(32));
        } catch (\Throwable $error) {
            self::logFailure('token_generation_failed', $operation, '');
            return ['confirmed' => false];
        }

        $correlationId = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : md5(uniqid('eci-litespeed-', true));
        $claim = array_merge($payload, [
            'operation' => $operation,
            'correlation_id' => $correlationId,
            'token_hash' => self::hashToken($token),
            'expires_at' => time() + self::CLAIM_TTL_SECONDS,
        ]);
        $optionName = self::claimOptionName($claimId);

        if (!add_option($optionName, $claim, '', false)) {
            self::logFailure('claim_persistence_failed', $operation, $correlationId);
            return ['confirmed' => false];
        }

        $httpStarted = microtime(true);
        $response = wp_remote_post(
            rest_url(Settings::REST_NAMESPACE . self::REST_ROUTE),
            [
                'timeout' => self::DISPATCH_TIMEOUT_SECONDS,
                'blocking' => $blocking,
                'redirection' => 0,
                'sslverify' => true,
                'headers' => [
                    'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                ],
                'body' => [
                    'claim_id' => $claimId,
                    'token' => $token,
                ],
                'user-agent' => 'Ekesto-Cache-Autopilot/litespeed-purge',
            ]
        );

        if (!$blocking && !is_wp_error($response)) {
            // Keep the one-time claim until the worker consumes it; recovery removes expired claims.
            LiteSpeedPurgeJobStore::scheduleClaimCleanup($optionName);
            return ['confirmed' => false, 'dispatched' => true];
        }
        delete_option($optionName);

        if (is_wp_error($response)) {
            self::logFailure('transport_error', $operation, $correlationId);
            return ['confirmed' => false];
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($operation === 'batch' && is_array($decoded) && ($decoded['operation'] ?? '') === $operation
            && hash_equals($correlationId, (string) ($decoded['correlation_id'] ?? ''))
            && (($status >= 200 && $status < 300) || ($status === 422 && empty($decoded['confirmed'])))) {
            $decoded['http_status'] = $status;
            $decoded['duration_ms'] = round((microtime(true) - $httpStarted) * 1000);
            return $decoded;
        }
        if ($status < 200 || $status >= 300) {
            if ($operation === 'native_full_owned' && $status === 409 && is_array($decoded)
                && ($decoded['operation'] ?? '') === $operation && ($decoded['confirmed'] ?? null) === false
                && ($decoded['failure_reason'] ?? '') === 'native_full_carrier_conflict'
                && hash_equals($correlationId, (string) ($decoded['correlation_id'] ?? ''))) {
                return ['confirmed' => false, 'failure_reason' => 'native_full_carrier_conflict'];
            }
            self::logFailure('non_2xx_response', $operation, $correlationId, (string) $status);
            return ['confirmed' => false];
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (
            !is_array($decoded)
            || empty($decoded['confirmed'])
            || (string) ($decoded['operation'] ?? '') !== $operation
            || !hash_equals($correlationId, (string) ($decoded['correlation_id'] ?? ''))
        ) {
            self::logFailure('invalid_response', $operation, $correlationId);
            return ['confirmed' => false];
        }

        Debug::log('LiteSpeed HTTP purge delivery completed', [
            'operation' => $operation,
            'correlation_id' => $correlationId,
            'status' => $status,
        ]);

        return $decoded;
    }

    /**
     * Atomically consume one stored claim.
     *
     * @param string $claimId Claim identifier.
     * @param string $token Raw bearer token.
     * @return array<string,mixed>|null
     */
    private static function consumeClaim(string $claimId, string $token): ?array
    {
        global $wpdb;

        $optionName = self::claimOptionName($claimId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time internal claims require authoritative compare-and-delete semantics.
        $storedValue = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s LIMIT 1",
            $optionName
        ));
        if (!is_string($storedValue)) {
            return null;
        }

        $claim = maybe_unserialize($storedValue);
        if (!is_array($claim)) {
            return null;
        }

        if ((int) ($claim['expires_at'] ?? 0) <= time()) {
            delete_option($optionName);
            return null;
        }

        if (
            !is_string($claim['token_hash'] ?? null)
            || !hash_equals($claim['token_hash'], self::hashToken($token))
        ) {
            return null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic deletion prevents replay of an authorized internal request.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND BINARY option_value = %s",
            $optionName,
            $storedValue
        ));

        if ($deleted === 1) {
            wp_cache_delete($optionName, 'options');
        }

        return $deleted === 1 ? $claim : null;
    }

    /**
     * Determine whether the current request cannot reliably deliver LiteSpeed response headers.
     *
     * @return bool
     */
    private static function isUnsafeExecutionContext(): bool
    {
        $doingCron = function_exists('wp_doing_cron')
            ? wp_doing_cron()
            : (defined('DOING_CRON') && (bool) constant('DOING_CRON'));

        return $doingCron || (defined('LITESPEED_CLI') && (bool) constant('LITESPEED_CLI'));
    }

    /**
     * Build one claim option name.
     *
     * @param string $claimId Claim identifier.
     * @return string
     */
    private static function claimOptionName(string $claimId): string
    {
        return self::CLAIM_OPTION_PREFIX . $claimId;
    }

    /**
     * Hash one bearer token.
     *
     * @param string $token Raw bearer token.
     * @return string
     */
    private static function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, wp_salt('auth'));
    }

    /**
     * Build a no-cache success response.
     *
     * @param array<string,mixed> $payload Response payload.
     * @return \WP_REST_Response
     */
    private static function successResponse(array $payload): \WP_REST_Response
    {
        $response = new \WP_REST_Response($payload, 200);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    /**
     * Build a generic authorization failure.
     *
     * @return \WP_Error
     */
    private static function deniedResponse(): \WP_Error
    {
        return new \WP_Error(
            'eci_litespeed_bridge_denied',
            __('Invalid internal purge request.', 'cache-autopilot'),
            ['status' => 403]
        );
    }

    /**
     * Normalize positive post IDs.
     *
     * @param array<int,mixed> $postIds Raw post IDs.
     * @return int[]
     */
    private static function normalizePostIds(array $postIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('absint', $postIds),
            static fn(int $postId): bool => $postId > 0
        )));
    }

    /**
     * Normalize non-empty strings.
     *
     * @param array<int,mixed> $values Raw strings.
     * @return string[]
     */
    private static function normalizeStrings(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn($value): string => trim((string) $value),
            $values
        ))));
    }

    /**
     * Normalize URL strings.
     *
     * @param array<int,mixed> $urls Raw URLs.
     * @return string[]
     */
    private static function normalizeUrls(array $urls): array
    {
        return self::normalizeStrings($urls);
    }

    /**
     * Log one bridge failure without exposing claim secrets.
     *
     * @param string $reason Failure reason.
     * @param string $operation Operation type.
     * @param string $correlationId Correlation identifier.
     * @param string $detail Optional safe detail.
     * @return void
     */
    private static function logFailure(
        string $reason,
        string $operation,
        string $correlationId,
        string $detail = ''
    ): void {
        Debug::error('LiteSpeed HTTP purge delivery failed', [
            'reason' => $reason,
            'operation' => $operation,
            'correlation_id' => $correlationId,
            'detail' => $detail,
        ]);
    }
}
