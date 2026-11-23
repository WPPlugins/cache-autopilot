<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Settings\Actions;

use Ekesto\CacheAutopilot\Support\ExportFilename;
use Ekesto\CacheWarmup\Logger;
use Ekesto\CacheWarmup\Support\Access;

/**
 * Download retained Warmup runs without decorating or truncating their stored details.
 */
final class LogExportAction
{
    public const ACTION = 'ekesto_cache_warmup_export_log';

    private const COLUMNS = [
        'id', 'run_id', 'site_id', 'trigger_key', 'mode', 'status',
        'started_at', 'updated_at', 'finished_at', 'total_urls', 'warmed_urls',
        'failed_urls', 'message', 'details',
    ];

    private const BATCH_ROWS = 100;
    private const BATCH_BYTES = 1024 * 1024;

    /**
     * Validate the download request and serve a private CSV attachment.
     *
     * @return void
     */
    public static function handleAdminPost(): void
    {
        global $wpdb;

        if (!Access::userCanManage()) {
            wp_die(esc_html__('Not allowed.', 'cache-autopilot'), '', ['response' => 403]);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The unslashed method must match the exact POST literal below.
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? wp_unslash($_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'POST') {
            wp_die(esc_html__('Use the support panel to download the Warmup Log.', 'cache-autopilot'), '', ['response' => 405]);
        }
        check_admin_referer(self::ACTION);

        $mode = isset($_POST['log_scope']) && is_string($_POST['log_scope'])
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the exact last and all values are accepted below.
            ? wp_unslash($_POST['log_scope'])
            : '';
        $limit = null;
        if ($mode === 'last') {
            $rawLimit = isset($_POST['log_limit']) && is_string($_POST['log_limit'])
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Digits and a positive in-range integer are required below.
                ? wp_unslash($_POST['log_limit'])
                : '';
            $limit = ctype_digit($rawLimit)
                ? filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($limit === false) {
                wp_die(esc_html__('Enter a positive whole number of rows.', 'cache-autopilot'), '', ['response' => 400]);
            }
        } elseif ($mode !== 'all') {
            wp_die(esc_html__('Select which log rows to export.', 'cache-autopilot'), '', ['response' => 400]);
        }

        nocache_headers();
        if (defined('LSCWP_V')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache third-party control hook.
            do_action('litespeed_control_set_nocache', 'Cache Autopilot Warmup Log export');
        }

        // Complete the file before sending download headers so a failed query cannot produce a partial attachment.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tmpfile -- Private temporary stream removed when closed.
        $file = tmpfile();
        if ($file === false) {
            self::failExport();
        }

        $previousSuppressErrors = $wpdb->suppress_errors(true);
        try {
            $written = self::writeCsv($file, $limit);
        } finally {
            $wpdb->suppress_errors($previousSuppressErrors);
        }
        $length = ftell($file);
        if (!$written || $length === false || !rewind($file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($file);
            self::failExport();
        }

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . ExportFilename::build('warmup-log', 'csv') . '"');
        header('Content-Length: ' . $length);
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru -- Stream the completed attachment.
        fpassthru($file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($file);
        exit;
    }

    /**
     * Report a failed export before sending an attachment.
     *
     * @return never
     */
    private static function failExport(): void
    {
        wp_die(esc_html__('Could not export the Warmup Log. Please try again, or request fewer rows.', 'cache-autopilot'), '', [
            'response' => 500,
            'back_link' => true,
        ]);
        exit;
    }

    /**
     * Write complete stored runs newest first, using the primary key as a cursor.
     *
     * @param resource $file  Private temporary stream.
     * @param int|null $limit Maximum number of runs, or null for all retained rows.
     * @return bool Whether the file was written successfully.
     */
    private static function writeCsv($file, ?int $limit): bool
    {
        global $wpdb;

        $table = Logger::getTableName();
        if ($table === '' || fputcsv($file, self::COLUMNS, ',', '"', '') === false) {
            return false;
        }

        $cursor = null;
        $written = 0;
        while ($limit === null || $written < $limit) {
            $batchLimit = $limit === null ? self::BATCH_ROWS : min(self::BATCH_ROWS, $limit - $written);
            // Probe the text sizes before fetching the payload. A large run gets a batch to itself.
            if ($cursor === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current payload sizes from the plugin's log table for this export batch.
                $candidates = $wpdb->get_results($wpdb->prepare(
                    'SELECT id, COALESCE(OCTET_LENGTH(message), 0) + COALESCE(OCTET_LENGTH(details), 0) AS payload_bytes FROM %i ORDER BY id DESC LIMIT %d',
                    $table,
                    $batchLimit
                ), ARRAY_A);
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current payload sizes below this export's cursor.
                $candidates = $wpdb->get_results($wpdb->prepare(
                    'SELECT id, COALESCE(OCTET_LENGTH(message), 0) + COALESCE(OCTET_LENGTH(details), 0) AS payload_bytes FROM %i WHERE id < %d ORDER BY id DESC LIMIT %d',
                    $table,
                    $cursor,
                    $batchLimit
                ), ARRAY_A);
            }
            if ($wpdb->last_error !== '' || !is_array($candidates)) {
                return false;
            }
            if ($candidates === []) {
                return true;
            }

            $firstId = (int) $candidates[0]['id'];
            $lastId = $firstId;
            $bytes = (int) $candidates[0]['payload_bytes'];
            foreach (array_slice($candidates, 1) as $candidate) {
                $bytes += (int) $candidate['payload_bytes'];
                if ($bytes > self::BATCH_BYTES) {
                    break;
                }
                $lastId = (int) $candidate['id'];
            }
            $cursor = $lastId;

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded range from the plugin-owned log table.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, run_id, site_id, trigger_key, mode, status, started_at, updated_at, finished_at, total_urls, warmed_urls, failed_urls, message, details
                 FROM %i WHERE id BETWEEN %d AND %d ORDER BY id DESC',
                $table,
                $lastId,
                $firstId
            ), ARRAY_N);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                return false;
            }

            foreach ($rows as $row) {
                if (fputcsv($file, array_map([self::class, 'csvCell'], $row), ',', '"', '') === false) {
                    return false;
                }
                ++$written;
            }
            unset($rows);
        }

        return true;
    }

    /**
     * Prevent spreadsheet formula execution when opening a CSV cell.
     *
     * @param string|int|null $value Stored database value.
     * @return string Spreadsheet-safe cell contents.
     */
    private static function csvCell($value): string
    {
        $cell = (string) $value;
        if (preg_match('/^(?:[\x00-\x20]*[=+\-@]|[\r\n\t])/', $cell) === 1
            || preg_match('/^[\x00-\x20]*[＝＋－＠]/u', $cell) === 1
        ) {
            return "'" . $cell;
        }

        return $cell;
    }
}
