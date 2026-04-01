<?php
/**
 * Sync Logger.
 *
 * Logs all sync operations (export, import, errors) to a custom
 * database table for audit trail and debugging.
 *
 * @package Pushrow
 */

namespace Pushrow;

defined( 'ABSPATH' ) || exit;

class Sync_Logger {

    const TABLE_NAME = 'pushrow_logs';

    /**
     * Log a sync event.
     *
     * @param array $data {
     *     @type string $type           export|import|sync_single|error
     *     @type int    $job_id         Associated job ID (0 if not job-based).
     *     @type string $provider_id    Provider identifier.
     *     @type string $spreadsheet_id Google Spreadsheet ID.
     *     @type int    $rows           Number of rows processed.
     *     @type int    $errors         Number of errors.
     *     @type string $status         success|error
     *     @type string $message        Human-readable message.
     *     @type float  $duration       Duration in seconds.
     * }
     */
    public function log( array $data ): void {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE_NAME;

        $wpdb->insert( $table, [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            'type'           => $data['type'] ?? 'unknown',
            'job_id'         => $data['job_id'] ?? 0,
            'provider_id'    => $data['provider_id'] ?? '',
            'spreadsheet_id' => $data['spreadsheet_id'] ?? '',
            'rows_processed' => $data['rows'] ?? 0,
            'errors'         => $data['errors'] ?? 0,
            'status'         => $data['status'] ?? 'unknown',
            'message'        => $data['message'] ?? '',
            'duration'       => $data['duration'] ?? 0,
            'user_id'        => get_current_user_id(),
            'created_at'     => current_time( 'mysql' ),
        ], [
            '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%f', '%d', '%s',
        ] );
    }

    /**
     * Get recent log entries with optional filters.
     *
     * @param int    $limit
     * @param string $type   Optional filter by type.
     * @param array  $args   Optional filters: job_id, status, date_from, date_to.
     * @return array
     */
    public function get_logs( int $limit = 50, string $type = '', array $args = [] ): array {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE_NAME;

        // Sanitize arguments.
        $limit     = max( 1, absint( $limit ) );
        $type      = sanitize_text_field( $type );
        $job_id    = ! empty( $args['job_id'] ) ? absint( $args['job_id'] ) : 0;
        $status    = ! empty( $args['status'] ) ? sanitize_text_field( $args['status'] ) : '';
        $date_from = ! empty( $args['date_from'] ) ? sanitize_text_field( $args['date_from'] ) : '';
        $date_to   = ! empty( $args['date_to'] ) ? sanitize_text_field( $args['date_to'] ) : '';

        // Check object cache.
        $cache_key = 'logs_' . md5( wp_json_encode( compact( 'limit', 'type', 'job_id', 'status', 'date_from', 'date_to' ) ) );
        $cached    = wp_cache_get( $cache_key, 'pushrow_logs' );
        if ( false !== $cached ) {
            return $cached;
        }

        $where  = [];
        $values = [];

        if ( $type ) {
            $where[]  = 'type = %s';
            $values[] = $type;
        }

        if ( $job_id ) {
            $where[]  = 'job_id = %d';
            $values[] = $job_id;
        }

        if ( $status ) {
            $where[]  = 'status = %s';
            $values[] = $status;
        }

        if ( $date_from ) {
            $where[]  = 'created_at >= %s';
            $values[] = $date_from;
        }

        if ( $date_to ) {
            $where[]  = 'created_at <= %s';
            $values[] = $date_to;
        }

        // Table name is safe: built from $wpdb->prefix + constant.
        $sql = "SELECT * FROM `{$table}`"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! empty( $where ) ) {
            $sql .= ' WHERE ' . implode( ' AND ', $where );
        }
        $sql .= ' ORDER BY created_at DESC LIMIT %d';
        $values[] = $limit;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $prepared_sql = $wpdb->prepare( $sql, ...$values );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
        $result = $wpdb->get_results( $prepared_sql, ARRAY_A ) ?: [];
        wp_cache_set( $cache_key, $result, 'pushrow_logs' );

        return $result;
    }

    /**
     * Get logs for a specific job.
     *
     * @param int $job_id
     * @param int $limit
     * @return array
     */
    public function get_logs_for_job( int $job_id, int $limit = 30 ): array {
        return $this->get_logs( $limit, '', [ 'job_id' => $job_id ] );
    }

    /**
     * Clean up old log entries beyond retention limit.
     *
     * Keeps the most recent N entries per job, plus N entries for non-job logs.
     *
     * @param int $keep_per_job Max logs to retain per job (default 30).
     */
    public function cleanup( int $keep_per_job = 30 ): void {
        global $wpdb;

        $table        = $wpdb->prefix . self::TABLE_NAME;
        $keep_per_job = max( 1, absint( $keep_per_job ) );

        // Get distinct job_ids that have logs.
        $cache_key = 'cleanup_job_ids';
        $job_ids   = wp_cache_get( $cache_key, 'pushrow_logs' );
        if ( false === $job_ids ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $job_ids = $wpdb->get_col(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT DISTINCT job_id FROM `{$table}`"
            );
            wp_cache_set( $cache_key, $job_ids, 'pushrow_logs' );
        }

        foreach ( $job_ids as $job_id ) {
            $job_id = (int) $job_id;

            // Count logs for this job.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $count = (int) $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT COUNT(*) FROM `{$table}` WHERE job_id = %d",
                    $job_id
                )
            );

            if ( $count <= $keep_per_job ) {
                continue;
            }

            // Find the cutoff ID — keep the newest $keep_per_job entries.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $cutoff_id = (int) $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT id FROM `{$table}` WHERE job_id = %d ORDER BY id DESC LIMIT 1 OFFSET %d",
                    $job_id,
                    $keep_per_job - 1
                )
            );

            if ( $cutoff_id > 0 ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query(
                    $wpdb->prepare(
                        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        "DELETE FROM `{$table}` WHERE job_id = %d AND id < %d",
                        $job_id,
                        $cutoff_id
                    )
                );
            }
        }
    }

    /**
     * Clear all logs.
     */
    public function clear(): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;
        $wpdb->query( "TRUNCATE TABLE `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Create the logs table.
     */
    public static function create_table(): void {
        global $wpdb;

        $table   = $wpdb->prefix . self::TABLE_NAME;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            type VARCHAR(50) NOT NULL DEFAULT '',
            job_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            provider_id VARCHAR(100) NOT NULL DEFAULT '',
            spreadsheet_id VARCHAR(255) NOT NULL DEFAULT '',
            rows_processed INT(11) NOT NULL DEFAULT 0,
            errors INT(11) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT '',
            message TEXT,
            duration DECIMAL(10,2) NOT NULL DEFAULT 0,
            user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY type (type),
            KEY job_id (job_id),
            KEY status (status),
            KEY created_at (created_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }
}
