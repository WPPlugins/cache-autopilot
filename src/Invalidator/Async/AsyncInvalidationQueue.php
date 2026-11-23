<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Async;

use Ekesto\CacheInvalidator\InvalidatorRuntime;
use Ekesto\CacheInvalidator\Resolvers\ArchivePaginationUrlGenerator;
use Ekesto\CacheInvalidator\Support\Debug;

/**
 * Option-based async invalidation queue with deduplication.
 *
 * Stores pending invalidation jobs in a single site option.
 * Jobs are deduplicated by a deterministic key to prevent scheduling storms.
 */
final class AsyncInvalidationQueue
{
    private const OPTION_KEY = 'ekesto_eci_async_queue';
    public const CRON_HOOK = 'ekesto_eci_process_queue';
    private const OVERFLOW_DEDUPE_KEY = 'queue_overflow:global';
    private const CLAIMED_KEY_PREFIX = 'claimed:';
    private const MUTATION_ATTEMPTS = 8;

    /** Maximum queue size before escalating to deterministic global fallback. */
    private const MAX_QUEUE_SIZE = 200;

    /**
     * Enqueue an async invalidation job.
     *
     * Job data keys:
     * - trigger_class (string): post|presentation|async
     * - trigger_kind (string): post|taxonomy_assign|taxonomy_term|template_archive|queue_overflow
     * - trigger_post_id (int), trigger_post_type (string) — for post triggers
     * - template_slug (string) — for template archive triggers
     * - taxonomy (string), term_id (int), object_id (int) — for taxonomy triggers
     * - reason (string): invalidation reason
     * - immediate_target_page_ids (int[]): immediate configured target page IDs
     * - exact_post_targets (array, optional): verified synced-pattern post IDs, languages and URLs
     * - immediate_target_urls (string[]): immediate URL targets (e.g. archives)
     * - immediate_trusted_urls (string[]): trusted immediate URL targets
     * - immediate_pagination_urls (string[]): generated archive pagination targets
     * - archive_pagination_targets (array[]): canonical archive identities for deferred multilingual pagination
     * - trigger_language (string|null)
     *
     * @param array<string,mixed> $job
     * @return void
     */
    public static function enqueue(array $job): void
    {
        $paginationUrls = is_array($job['immediate_pagination_urls'] ?? null)
            ? $job['immediate_pagination_urls']
            : [];
        $providedPaginationContext = is_array($job['immediate_pagination_context'] ?? null)
            ? $job['immediate_pagination_context']
            : [];
        $job['immediate_pagination_context'] = $providedPaginationContext
            + ArchivePaginationUrlGenerator::getGeneratedContext($paginationUrls);

        Debug::log('async_enqueue_called', [
            'job' => $job,
            'scheduling_decision' => self::getSchedulingDecision(),
        ]);

        $schedulingDecision = self::getSchedulingDecision();
        if (empty($schedulingDecision['should_schedule'])) {
            return;
        }

        $key = self::buildDedupeKey($job);
        self::mutateQueue(static function (array $queue) use ($key, $job): array {
            $existing = $queue['items'][$key] ?? null;
            $generation = max(time(), $queue['version'] + 1, (int) ($existing['created_at'] ?? 0) + 1);
            $queue['version'] = $generation;
            $queue['items'][$key] = $existing === null ? $job : self::mergeJobs($existing, $job);
            $queue['items'][$key]['created_at'] = $generation;

            return count($queue['items']) > self::MAX_QUEUE_SIZE
                ? self::escalateOverflowToGlobalFallback($queue)
                : $queue;
        });
    }

    /**
     * Coalesce jobs that are still waiting to be claimed by a worker.
     *
     * @param array<string,mixed> $existing Waiting job.
     * @param array<string,mixed> $job New work to merge.
     * @return array<string,mixed>
     */
    private static function mergeJobs(array $existing, array $job): array
    {
        $merged = $existing;
        $mergedIds = array_values(array_unique(array_merge(
            is_array($existing['immediate_target_page_ids'] ?? null) ? $existing['immediate_target_page_ids'] : [],
            is_array($job['immediate_target_page_ids'] ?? null) ? $job['immediate_target_page_ids'] : []
        )));
        $merged['immediate_target_page_ids'] = $mergedIds;

        if (isset($job['exact_post_targets']) && is_array($job['exact_post_targets'])) {
            $existingTargets = $existing['exact_post_targets'] ?? [];
            $merged['exact_post_targets'] = array_values(array_unique(
                array_merge(is_array($existingTargets) ? $existingTargets : [], $job['exact_post_targets']),
                SORT_REGULAR
            ));
        }

        $mergedUrls = array_values(array_unique(array_merge(
            is_array($existing['immediate_target_urls'] ?? null) ? $existing['immediate_target_urls'] : [],
            is_array($job['immediate_target_urls'] ?? null) ? $job['immediate_target_urls'] : []
        )));
        $merged['immediate_target_urls'] = $mergedUrls;

        $mergedTrustedUrls = array_values(array_unique(array_merge(
            is_array($existing['immediate_trusted_urls'] ?? null) ? $existing['immediate_trusted_urls'] : [],
            is_array($job['immediate_trusted_urls'] ?? null) ? $job['immediate_trusted_urls'] : []
        )));
        $merged['immediate_trusted_urls'] = $mergedTrustedUrls;

        $mergedPaginationUrls = array_values(array_unique(array_merge(
            is_array($existing['immediate_pagination_urls'] ?? null) ? $existing['immediate_pagination_urls'] : [],
            is_array($job['immediate_pagination_urls'] ?? null) ? $job['immediate_pagination_urls'] : []
        )));
        $normalUrls = array_merge(
            array_diff(
                is_array($existing['immediate_target_urls'] ?? null) ? $existing['immediate_target_urls'] : [],
                is_array($existing['immediate_pagination_urls'] ?? null) ? $existing['immediate_pagination_urls'] : []
            ),
            array_diff(
                is_array($job['immediate_target_urls'] ?? null) ? $job['immediate_target_urls'] : [],
                is_array($job['immediate_pagination_urls'] ?? null) ? $job['immediate_pagination_urls'] : []
            )
        );
        $merged['immediate_pagination_urls'] = array_values(array_diff($mergedPaginationUrls, $normalUrls));
        $paginationLookup = array_fill_keys($merged['immediate_pagination_urls'], true);
        $existingPaginationContext = is_array($existing['immediate_pagination_context'] ?? null)
            ? $existing['immediate_pagination_context']
            : [];
        $merged['immediate_pagination_context'] = array_intersect_key(
            $existingPaginationContext + $job['immediate_pagination_context'],
            $paginationLookup
        );
        $merged['archive_pagination_targets'] = array_values(array_unique(array_merge(
            is_array($existing['archive_pagination_targets'] ?? null) ? $existing['archive_pagination_targets'] : [],
            is_array($job['archive_pagination_targets'] ?? null) ? $job['archive_pagination_targets'] : []
        ), SORT_REGULAR));
        return $merged;
    }

    /**
     * Snapshot the queue, optionally sealing the worker's entries against later merges.
     *
     * @param bool $claim Whether a worker is about to process this snapshot.
     * @return array{items:array<int,array<string,mixed>>,keys:string[],created_map:array<string,int>}
     */
    public static function drain(bool $claim = false): array
    {
        $queue = $claim ? self::mutateQueue([self::class, 'claimItems']) : self::getQueue();
        $items = $queue['items'] ?? [];
        $keys = array_keys($items);
        $createdMap = [];

        foreach ($items as $key => $item) {
            $createdMap[$key] = (int) ($item['created_at'] ?? 0);
        }

        return [
            'items' => array_values($items),
            'keys' => $keys,
            'created_map' => $createdMap,
        ];
    }

    /**
     * Give the snapshot stable keys while leaving its jobs durable for retries.
     *
     * @param array<string,mixed> $queue Current queue.
     * @return array<string,mixed>
     */
    private static function claimItems(array $queue): array
    {
        $items = [];
        $generation = $queue['version'] + 1;
        foreach ($queue['items'] as $key => $item) {
            if (!str_starts_with((string) $key, self::CLAIMED_KEY_PREFIX)) {
                $key = self::CLAIMED_KEY_PREFIX . $generation . ':' . $key;
                $queue['version'] = $generation;
            }
            $items[$key] = $item;
        }
        $queue['items'] = $items;
        return $queue;
    }

    /**
     * Acknowledge only the exact keys and generations in the completed snapshot.
     *
     * @param string[]          $processedKeys Keys completed by the worker.
     * @param array<string,int> $createdMap Versions read by the worker.
     * @return void
     */
    public static function removeProcessed(array $processedKeys, array $createdMap = []): void
    {
        $queue = self::mutateQueue(static function (array $queue) use ($processedKeys, $createdMap): array {
            foreach ($processedKeys as $key) {
                if (!isset($queue['items'][$key])) {
                    continue;
                }

                $currentCreated = (int) ($queue['items'][$key]['created_at'] ?? 0);
                if ($currentCreated === (int) ($createdMap[$key] ?? 0)) {
                    unset($queue['items'][$key]);
                    $queue['version'] = max($queue['version'], $currentCreated);
                }
            }

            $queue['scheduled'] = false;
            $queue['scheduled_at'] = null;
            ++$queue['version'];
            return $queue;
        });

        if (!empty($queue['items']) && array_filter(
            $processedKeys,
            static fn(string $key): bool => str_starts_with($key, self::CLAIMED_KEY_PREFIX)
        )) {
            self::schedulePendingWork();
        }
    }

    /**
     * Schedule newly queued work when async scheduling is available.
     *
     * @param int $delay Delay in seconds.
     * @return void
     */
    public static function schedule(int $delay): void
    {
        if (!empty(self::getSchedulingDecision()['should_schedule'])) {
            self::schedulePendingWork($delay);
        }
    }

    /**
     * Arrange another drain for durable work, including after async admission is turned off.
     *
     * @param int|null $delay Delay in seconds, or null to read the configured delay.
     * @return void
     */
    public static function schedulePendingWork(?int $delay = null): void
    {
        if (!self::hasPendingItems()) {
            return;
        }
        $delay ??= (int) self::getSchedulingDecision()['delay_seconds'];

        // A producer or a cron runner may have changed the schedule in another request.
        wp_cache_delete('cron', 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        $next = wp_next_scheduled(self::CRON_HOOK);
        if ($next === false) {
            $result = wp_schedule_single_event(time() + max(1, $delay), self::CRON_HOOK, [], true);
            if (is_wp_error($result)) {
                Debug::log('async_schedule_failed', [
                    'hook' => self::CRON_HOOK,
                    'error_code' => $result->get_error_code(),
                    'error_message' => $result->get_error_message(),
                ]);
                return;
            }

            $next = wp_next_scheduled(self::CRON_HOOK);
            if ($next === false) {
                Debug::log('async_schedule_missing_after_insert', ['hook' => self::CRON_HOOK]);
                return;
            }
        }

        self::mutateQueue(static function (array $queue) use ($next): array {
            $queue['scheduled'] = true;
            $queue['scheduled_at'] = (int) $next;
            return $queue;
        });
    }

    /**
     * Check if the queue has pending items.
     *
     * @return bool
     */
    public static function hasPendingItems(): bool
    {
        $queue = self::getQueue();
        return !empty($queue['items']);
    }

    /**
     * Build a deterministic deduplication key for a job.
     *
     * @param array<string,mixed> $job
     * @return string
     */
    private static function buildDedupeKey(array $job): string
    {
        $triggerKind = sanitize_key((string) ($job['trigger_kind'] ?? 'post'));
        $reason = sanitize_key((string) ($job['reason'] ?? ''));

        if ($triggerKind === 'taxonomy_assign') {
            $taxonomy = sanitize_key((string) ($job['taxonomy'] ?? ''));
            $objectId = (int) ($job['object_id'] ?? 0);
            return sprintf('taxonomy_assign:%s|object:%d|%s', $taxonomy, $objectId, $reason);
        }

        if ($triggerKind === 'taxonomy_term') {
            $taxonomy = sanitize_key((string) ($job['taxonomy'] ?? ''));
            $termId = (int) ($job['term_id'] ?? 0);
            return sprintf('taxonomy_term:%s:%d|%s', $taxonomy, $termId, $reason);
        }

        if ($triggerKind === 'template_archive') {
            $triggerPostId = (int) ($job['trigger_post_id'] ?? 0);
            $templateSlug = sanitize_key((string) ($job['template_slug'] ?? ''));
            $urls = is_array($job['immediate_target_urls'] ?? null) ? $job['immediate_target_urls'] : [];
            $normalizedUrls = array_values(array_unique(array_filter(array_map(
                static fn($url): string => trim((string) $url),
                $urls
            ))));
            sort($normalizedUrls, SORT_STRING);
            $urlHash = md5(implode("\n", $normalizedUrls));
            return sprintf('template_archive:%d:%s:%s|%s', $triggerPostId, $templateSlug, $urlHash, $reason);
        }

        if ($triggerKind === 'queue_overflow') {
            return self::OVERFLOW_DEDUPE_KEY;
        }

        $triggerPostId = (int) ($job['trigger_post_id'] ?? 0);
        $triggerPostType = sanitize_key((string) ($job['trigger_post_type'] ?? ''));
        $key = sprintf('post:%s:%d|%s', $triggerPostType, $triggerPostId, $reason);
        // A legacy job can contain dependencies that were never verified. Let it drain separately.
        return array_key_exists('exact_post_targets', $job) ? $key . '|exact' : $key;
    }

    /**
     * Read the current queue and capture the exact row for a conditional write.
     *
     * @param string|null $raw Serialized value, null when absent.
     * @return array{items:array<string,array<string,mixed>>,scheduled:bool,scheduled_at:int|null,version:int}
     */
    private static function getQueue(?string &$raw = null): array
    {
        global $wpdb;
        if ($wpdb instanceof \wpdb) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue mutations require the authoritative value from the database.
            $value = $wpdb->get_var($wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s',
                $wpdb->options,
                self::OPTION_KEY
            ));
            $raw = is_string($value) ? $value : null;
            $queue = $raw === null ? [] : @unserialize($raw, ['allowed_classes' => false]);
        } else {
            $queue = get_option(self::OPTION_KEY, []);
        }
        if (!is_array($queue)) {
            $queue = [];
        }

        return [
            'items' => is_array($queue['items'] ?? null) ? array_filter($queue['items'], 'is_array') : [],
            'scheduled' => (bool) ($queue['scheduled'] ?? false),
            'scheduled_at' => isset($queue['scheduled_at']) ? (int) $queue['scheduled_at'] : null,
            'version' => (int) ($queue['version'] ?? 0),
        ];
    }

    /**
     * Apply a queue mutation only if the row still matches the value we read.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $mutate Replayable mutation.
     * @return array<string,mixed>|null Saved queue, or null if persistence failed.
     */
    private static function mutateQueue(callable $mutate): ?array
    {
        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            // Standalone fixtures provide the Options API in memory.
            $queue = $mutate(self::getQueue());
            update_option(self::OPTION_KEY, $queue, false);
            return $queue;
        }

        for ($attempt = 0; $attempt < self::MUTATION_ATTEMPTS; ++$attempt) {
            $queue = $mutate(self::getQueue($raw));
            $replacement = serialize($queue);
            if ($raw === $replacement) {
                return $queue;
            }

            if ($raw === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique option key prevents overwriting a concurrent insert.
                $changed = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                    $wpdb->options,
                    self::OPTION_KEY,
                    $replacement
                ));
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The binary comparison protects concurrent producer and worker updates.
                $changed = $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = %s",
                    $wpdb->options,
                    $replacement,
                    self::OPTION_KEY,
                    $raw
                ));
            }
            if ($changed === 1) {
                wp_cache_delete(self::OPTION_KEY, 'options');
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('notoptions', 'options');
                return $queue;
            }
            if ($changed === false) {
                break;
            }
        }

        Debug::error('Async invalidation queue mutation could not be saved');
        return null;
    }

    /**
     * Single scheduling authority for enqueue/schedule entry points.
     *
     * @return array{should_schedule:bool,async_mode:string,execution_mode:string,reason:string,delay_seconds:int}
     */
    private static function getSchedulingDecision(): array
    {
        $repository = InvalidatorRuntime::settingsRepository();
        $decision = $repository->getAsyncSchedulingDecision();

        if (!$repository->isInvalidationEnabled()) {
            $decision['should_schedule'] = false;
            $decision['execution_mode'] = 'sync';
            $decision['reason'] = 'async_disabled';
        }

        return $decision;
    }

    /**
     * Replace queue contents with a deterministic overflow escalation job.
     *
     * @param array<string,mixed> $queue
     * @return array<string,mixed>
     */
    private static function escalateOverflowToGlobalFallback(array $queue): array
    {
        $pendingItems = count((array) ($queue['items'] ?? []));
        $queue['items'] = [
            self::OVERFLOW_DEDUPE_KEY => [
                'trigger_kind' => 'queue_overflow',
                'reason' => 'queue_overflow',
                'created_at' => $queue['version'],
                'pending_items' => $pendingItems,
            ],
        ];

        Debug::log('Async queue overflow escalation', [
            'pending_items' => $pendingItems,
            'fallback' => 'global_invalidation',
        ]);

        return $queue;
    }
}
