<?php
declare(strict_types=1);

namespace Ekesto\CacheAutopilot;

/** Explicit response state; shutdown entry alone does not mean a response finished. */
final class HttpResponseLifecycle
{
    private static bool $finished = false;

    /**
     * Report whether this process explicitly handed off its HTTP response.
     *
     * @return bool Result.
     */
    public static function isFinished(): bool
    {
        return self::$finished;
    }

    /**
     * Finish only from the callback appended after WordPress shutdown.
     *
     * @return bool Result.
     */
    public static function finish(): bool
    {
        if (self::$finished) {
            return true;
        }
        if (PHP_SAPI === 'litespeed' && function_exists('litespeed_finish_request')) {
            self::$finished = (bool) litespeed_finish_request();
        } elseif (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
            self::$finished = (bool) fastcgi_finish_request();
        }
        return self::$finished;
    }
}
