<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Core;

/** Site-scoped advisory lock held on the original WordPress database session. */
final class ManualRefreshLock
{
    private bool $released = false;

    /**
     * Remember the connection that owns the lock until PHP shutdown.
     *
     * @param \mysqli $connection Database session used for admission.
     * @param string $sessionId Original server connection ID.
     * @param string $name Advisory lock name.
     */
    private function __construct(
        private \mysqli $connection,
        private string $sessionId,
        private string $name
    ) {
    }

    /**
     * Attempt admission immediately. WordPress may reconnect and replay a wpdb query,
     * so all lock queries stay on this exact mysqli session.
     *
     * @return self|string The owner, refresh_in_progress, or refresh_guard_unavailable.
     */
    public static function acquire(): self|string
    {
        global $wpdb;

        $connection = $wpdb->dbh ?? null;
        if (!$connection instanceof \mysqli || !defined('DB_NAME') || empty($wpdb->options)) {
            return 'refresh_guard_unavailable';
        }

        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Capture the identity of the exact MySQLi session that attempts the lock.
            $sessionId = (string) mysqli_thread_id($connection);
            $name = self::name((string) DB_NAME, $wpdb->options);
            $result = self::query($connection, "SELECT GET_LOCK('$name', 0)");
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Confirm that lock acquisition did not change the server session.
            if ($sessionId === '0' || (string) mysqli_thread_id($connection) !== $sessionId) {
                return 'refresh_guard_unavailable';
            }
        } catch (\Throwable) {
            return 'refresh_guard_unavailable';
        }

        if ($result !== '1') {
            return $result === '0' ? 'refresh_in_progress' : 'refresh_guard_unavailable';
        }

        $lock = new self($connection, $sessionId, $name);
        // Core registered its PHP shutdown callback before loading plugins. LiteSpeed
        // finalizes headers and WordPress flushes output inside that callback.
        register_shutdown_function([$lock, 'release']);
        return $lock;
    }

    /**
     * Check ownership without reconnecting, reacquiring or touching another session.
     *
     * @return bool Whether the original session still owns this lock.
     */
    public function isOwned(): bool
    {
        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Ownership is valid only on the original server session.
            return !$this->released && (string) mysqli_thread_id($this->connection) === $this->sessionId
                && self::query($this->connection, "SELECT IS_USED_LOCK('$this->name')") === $this->sessionId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Release only on the acquiring session. A disconnected session cannot release its replacement.
     *
     * @return void
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;

        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- A replacement session must never release this lock.
            if ((string) mysqli_thread_id($this->connection) === $this->sessionId) {
                self::query($this->connection, "SELECT RELEASE_LOCK('$this->name')");
            }
        } catch (\Throwable) {
            // MySQL/MariaDB releases session locks when the connection terminates.
        }
    }

    /**
     * Derive a server-wide name from the database and the current site's options table.
     *
     * @param string $database WordPress database name.
     * @param string $optionsTable Site-specific options table name.
     * @return string ASCII lock name within MySQL's 64-character limit.
     */
    private static function name(string $database, string $optionsTable): string
    {
        return 'ecw:refresh:' . substr(hash('sha256', $database . "\0" . $optionsTable), 0, 52);
    }

    /**
     * Execute an advisory-lock query with an internally generated ASCII lock name.
     *
     * @param \mysqli $connection Original database session.
     * @param string $query Lock query.
     * @return string|null First column or null on error.
     */
    private static function query(\mysqli $connection, string $query): ?string
    {
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- wpdb can reconnect and replay a query. Advisory locks must stay on the original session.
        $result = mysqli_query($connection, $query);
        if (!$result instanceof \mysqli_result) {
            return null;
        }

        $row = $result->fetch_row();
        $result->free();
        return isset($row[0]) ? (string) $row[0] : null;
    }
}
