<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms;

use Ekesto\CacheInvalidator\Integrations\Forms\Adapters\FluentFormsState;
use Ekesto\CacheInvalidator\Support\Debug;
use FluentForm\App\Models\Submission;
use Throwable;

/** Own the eligibility checks for Fluent Forms pretty URL targets and their deferred work. */
final class FluentFormsStandalone
{
    public const URLS_CONTEXT = 'fluent_forms_standalone_urls';
    public const PURGE_ONLY_CONTEXT = 'fluent_forms_purge_only_urls';

    /**
     * Split exact URL operations into current warmable and purge-only targets.
     *
     * @param int $formId Fluent Forms row ID.
     * @param array<string,mixed> $before Previous persisted state.
     * @param array<string,mixed> $after Current persisted state.
     * @return array{warm:array<string,int>,purge_only:string[]}
     */
    public static function targets(int $formId, array $before, array $after): array
    {
        $old = self::ownedUrl($formId, $before);
        $current = self::ownedUrl($formId, $after);

        $purgeOnly = [];
        if ($old !== '' && self::urlKey($old) !== self::urlKey($current)) {
            $purgeOnly[] = $old;
        }

        $warm = [];
        if ($current !== '') {
            if (!empty($after['pretty_rewrite_owned']) && self::allowsGuest($formId, $after)) {
                $warm[$current] = $formId;
            } else {
                $purgeOnly[] = $current;
            }
        }

        return ['warm' => $warm, 'purge_only' => $purgeOnly];
    }

    /**
     * Revalidate a queued candidate against fresh publication, ownership and restrictions.
     *
     * @param string $url Exact pretty URL, or its ECW-canonical equivalent.
     * @param int $formId Form that supplied the candidate.
     * @param bool $fullDiscovery Whether shared cache eligibility must survive dynamic state changes.
     * @return bool
     */
    public static function isWarmable(string $url, int $formId, bool $fullDiscovery = false): bool
    {
        if ($formId <= 0 || !self::isPrettyUrl($url)) {
            return false;
        }

        try {
            $state = FluentFormsState::readRoute($formId);
            $current = self::ownedUrl($formId, $state);
            return $current !== '' && !empty($state['pretty_rewrite_owned'])
                && self::urlKey($current) === self::urlKey($url)
                && (!$fullDiscovery || self::allowsSharedGuestCache($state))
                && self::allowsGuest($formId, $state);
        } catch (Throwable $error) {
            Debug::warn('Fluent Forms warmup eligibility could not be checked', [
                'form_id' => $formId,
                'exception' => get_class($error),
            ]);
            return false;
        }
    }

    /**
     * Return deterministic public form routes eligible for automatic full warmup.
     *
     * @param callable():void|null $checkpoint Preparation lease checkpoint.
     * @return iterable<string,int> Pretty URL to form ID.
     */
    public static function fullWarmupRoutes(?callable $checkpoint): iterable
    {
        foreach (FluentFormsState::standaloneRoutes($checkpoint) as $id => $state) {
            $url = self::ownedUrl($id, $state);
            if ($url !== '' && !empty($state['pretty_rewrite_owned']) && self::allowsSharedGuestCache($state)
                && self::allowsGuest($id, $state)) {
                yield $url => $id;
            }
        }
    }

    /**
     * Require stable eligibility unless cache expiry can be tied to the restriction.
     *
     * @param array<string,mixed> $state Current persisted route state.
     * @return bool Whether automatic shared guest warmup is appropriate.
     */
    private static function allowsSharedGuestCache(array $state): bool
    {
        return !filter_var($state['schedule']['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && !filter_var($state['entry_limit']['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Filter captured emissions without running extension filters again or altering the purge job.
     *
     * @param string[] $urls Candidate emission URLs.
     * @param array<string,mixed> $context Captured context, updated with the retained route map.
     * @return string[]
     */
    public static function filterEmission(array $urls, array &$context): array
    {
        $standalone = [];
        foreach (self::normalizeMap($context[self::URLS_CONTEXT] ?? []) as $url => $formId) {
            if (self::isPrettyUrl($url)) {
                $standalone[self::urlKey($url)] = $formId;
            }
        }
        $blocked = [];
        $purgeOnly = $context[self::PURGE_ONLY_CONTEXT] ?? [];
        foreach (is_array($purgeOnly) ? $purgeOnly : [] as $url) {
            if (is_string($url) && self::isPrettyUrl($url)) {
                $blocked[self::urlKey($url)] = true;
            }
        }

        unset($context[self::PURGE_ONLY_CONTEXT], $context[self::URLS_CONTEXT]);
        $retained = [];
        $eligible = [];
        foreach ($urls as $url) {
            // Match extension-added relative or query variants against the same route.
            $absolute = str_starts_with($url, '/') && !str_starts_with($url, '//') ? home_url($url) : $url;
            $key = self::urlKey($absolute);
            if (isset($blocked[$key])) {
                continue;
            }
            if (isset($standalone[$key])) {
                if (!self::isPrettyUrl($url)) {
                    continue;
                }
                $formId = $standalone[$key];
                $eligible[$key] ??= self::isWarmable($url, $formId);
                if (!$eligible[$key]) {
                    continue;
                }
                $context[self::URLS_CONTEXT][$url] = $formId;
            }
            $retained[] = $url;
        }

        return $retained;
    }

    /**
     * Accept only URL-keyed positive form IDs as optional transport metadata.
     *
     * @param mixed $value Stored or incoming URL map.
     * @return array<string,int>
     */
    public static function normalizeMap($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_filter($value, static fn($id, $url): bool => is_string($url) && $url !== ''
            && is_int($id) && $id > 0, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Verify that the snapshot represents a published, routed URL owned by this form.
     *
     * @param int $id Fluent Forms row ID.
     * @param array<string,mixed> $state Persisted route state.
     * @return string
     */
    private static function ownedUrl(int $id, array $state): string
    {
        $url = $state['pretty_url'] ?? '';
        return $id > 0 && ($state['status'] ?? '') === 'published'
            && ($state['pretty_owner'] ?? 0) === $id && !empty($state['pretty_enabled'])
            && !empty($state['pretty_rewrite_registered']) && is_string($url) && self::isPrettyUrl($url)
            ? $url
            : '';
    }

    /**
     * Check the native guest restrictions that can suppress form output.
     *
     * @param int $id Fluent Forms row ID.
     * @param array<string,mixed> $state Persisted route restrictions.
     * @return bool
     */
    private static function allowsGuest(int $id, array $state): bool
    {
        if (!empty($state['access_key_required']) || !empty($state['require_login'])) {
            return false;
        }

        $schedule = $state['schedule'] ?? [];
        if (filter_var($schedule['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $now = time();
            $start = strtotime((string) ($schedule['start'] ?? ''));
            $end = strtotime((string) ($schedule['end'] ?? ''));
            $days = $schedule['selectedDays'] ?? [];
            if ($now < $start || $now >= $end) {
                return false;
            }
            if (is_array($days) && $days !== []) {
                // Fluent Forms uses the PHP timezone and English weekday names.
                $weekday = (new \DateTimeImmutable('@' . $now))
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                    ->format('l');
                if (!in_array($weekday, $days, true)) {
                    return false;
                }
            }
        }

        $limit = $state['entry_limit'] ?? [];
        $period = $limit['period'] ?? '';
        $maximum = (int) ($limit['numberOfEntries'] ?? 0);
        if (!filter_var($limit['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || $maximum === 0 || $period === '' || $period === 'per_user_id') {
            return true;
        }
        if ($period === 'per_user_ip') {
            // Shared warmup cannot establish eligibility for the eventual visitor's IP.
            return false;
        }

        try {
            $query = Submission::where('form_id', $id)->where('status', '!=', 'trashed');
            $window = match ($period) {
                'day' => 'DATE(created_at) = CURDATE()',
                'week' => 'YEARWEEK(created_at, 1) = YEARWEEK(CURDATE(), 1)',
                'month' => 'YEAR(created_at) = YEAR(NOW()) AND MONTH(created_at) = MONTH(NOW())',
                'year' => 'YEAR(created_at) = YEAR(NOW())',
                default => '',
            };
            return ($window === '' ? $query : $query->whereRaw($window))->count() < $maximum;
        } catch (Throwable $error) {
            Debug::warn('Fluent Forms guest entry limit could not be checked', [
                'form_id' => $id,
                'exception' => get_class($error),
            ]);
            return false;
        }
    }

    /**
     * Verify an absolute, query-free standalone URL on the native WordPress origin.
     *
     * @param string $url URL to validate.
     * @return bool
     */
    private static function isPrettyUrl(string $url): bool
    {
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !is_array($home) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || empty($parts['path'])) {
            return false;
        }
        $path = '/' . ltrim((string) $parts['path'], '/');
        $base = rtrim((string) ($home['path'] ?? ''), '/');
        return self::origin($parts) !== '' && self::origin($parts) === self::origin($home)
            && str_starts_with($path, $base . '/') && rtrim($path, '/') !== $base;
    }

    /**
     * Compare routes while retaining the transport URL's original slash form.
     *
     * @param string $url Absolute URL.
     * @return string
     */
    private static function urlKey(string $url): string
    {
        $parts = $url === '' ? false : wp_parse_url($url);
        return is_array($parts) && self::origin($parts) !== ''
            ? self::origin($parts) . rtrim((string) ($parts['path'] ?? ''), '/')
            : '';
    }

    /**
     * Normalize the scheme, host and effective port.
     *
     * @param array<string,mixed> $parts Parsed URL.
     * @return string
     */
    private static function origin(array $parts): string
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . $host . ':' . $port;
    }
}
