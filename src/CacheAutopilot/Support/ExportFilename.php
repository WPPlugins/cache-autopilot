<?php
declare(strict_types=1);

namespace Ekesto\CacheAutopilot\Support;

/**
 * Names support downloads consistently across both engines.
 */
final class ExportFilename
{
    /**
     * Build a filename from the public site hostname and the export time.
     *
     * @param string $export    Export identifier supplied by the caller, such as warmup-log.
     * @param string $extension File extension supplied by the caller, without a leading dot.
     * @return string ASCII filename suitable for a download header.
     */
    public static function build(string $export, string $extension): string
    {
        $host = strtolower(rtrim((string) wp_parse_url(home_url(), PHP_URL_HOST), '.'));
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $lastDot = strrpos($host, '.');
            if ($lastDot !== false) {
                $host = substr($host, 0, $lastDot);
            }
            if (str_starts_with($host, 'www.')) {
                $host = substr($host, 4);
            }
        }

        $site = trim(preg_replace('/[^a-z0-9-]+/', '-', $host) ?? '', '-') ?: 'site';
        $timestamp = time();

        return $site . '-cache-autopilot-' . $export . '-' . gmdate('Y-m-d', $timestamp) . '-' . $timestamp . '.' . $extension;
    }
}
