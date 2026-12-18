<?php
declare(strict_types=1);

namespace Ekesto\CacheAutopilot;

/** Carries the canonical listener's answer back through the existing action in this request. */
final class ManualRefreshResult
{
    /** @var array<string,string> Results for callers currently waiting on the action. */
    private static array $results = [];

    /**
     * Run a dispatch and return the result for this call.
     *
     * @param string $correlationId Server-generated trigger correlation ID.
     * @param callable $dispatch Action dispatch.
     * @return string Result code.
     */
    public static function capture(string $correlationId, callable $dispatch): string
    {
        self::$results[$correlationId] = 'refresh_outcome_unknown';
        try {
            $dispatch();
            return self::$results[$correlationId];
        } finally {
            unset(self::$results[$correlationId]);
        }
    }

    /**
     * Report the result only when the caller is awaiting this action.
     *
     * @param mixed $correlationId Trigger correlation ID.
     * @param string $result Result code.
     * @return void
     */
    public static function report(mixed $correlationId, string $result): void
    {
        if (is_string($correlationId) && isset(self::$results[$correlationId])) {
            self::$results[$correlationId] = $result;
        }
    }
}
