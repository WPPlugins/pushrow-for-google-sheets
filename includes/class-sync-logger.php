<?php
/**
 * Sync Logger.
 *
 * Logs all sync operations (export, import, errors) to a custom
 * database table for audit trail and debugging.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Sync_Logger {

    const TABLE_NAME = 'pushrow_pro_logs';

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
     *     @type string $message        Human-readable summary message.
     *     @type array  $error_details  Individual row-level error messages.
     *     @type float  $duration       Duration in seconds.
     * }
     */
    public function log( array $data ): void {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE_NAME;

        // Encode error_details array as JSON for storage.
        $error_details = '';
        if ( ! empty( $data['error_details'] ) && is_array( $data['error_details'] ) ) {
            $error_details = wp_json_encode( $data['error_details'] );
        }

        $wpdb->insert( $table, [
            'type'           => $data['type'] ?? 'unknown',
            'job_id'         => $data['job_id'] ?? 0,
            'provider_id'    => $data['provider_id'] ?? '',
            'spreadsheet_id' => $data['spreadsheet_id'] ?? '',
            'rows_processed' => $data['rows'] ?? 0,
            'errors'         => $data['errors'] ?? 0,
            'status'         => $data['status'] ?? 'unknown',
            'message'        => $data['message'] ?? '',
            'error_details'  => $error_details,
            'duration'       => $data['duration'] ?? 0,
            'user_id'        => get_current_user_id(),
            'created_at'     => current_time( 'mysql' ),
        ], [
            '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%f', '%d', '%s',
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

        $table  = $wpdb->prefix . self::TABLE_NAME;
        $where  = [];
        $values = [];

        if ( $type ) {
            $where[]  = 'type = %s';
            $values[] = $type;
        }

        if ( ! empty( $args['job_id'] ) ) {
            $where[]  = 'job_id = %d';
            $values[] = (int) $args['job_id'];
        }

        if ( ! empty( $args['status'] ) ) {
            $where[]  = 'status = %s';
            $values[] = $args['status'];
        }

        if ( ! empty( $args['date_from'] ) ) {
            $where[]  = 'created_at >= %s';
            $values[] = $args['date_from'];
        }

        if ( ! empty( $args['date_to'] ) ) {
            $where[]  = 'created_at <= %s';
            $values[] = $args['date_to'];
        }

        $sql = "SELECT * FROM {$table}";
        if ( ! empty( $where ) ) {
            $sql .= ' WHERE ' . implode( ' AND ', $where );
        }
        $sql .= ' ORDER BY created_at DESC LIMIT %d';
        $values[] = $limit;

        $rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$values ), ARRAY_A ) ?: [];

        // Decode error_details JSON for each row.
        foreach ( $rows as &$row ) {
            if ( ! empty( $row['error_details'] ) ) {
                $decoded = json_decode( $row['error_details'], true );
                $row['error_details'] = is_array( $decoded ) ? $decoded : [];
            } else {
                $row['error_details'] = [];
            }
        }

        return $rows;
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
        $keep_per_job = max( 1, $keep_per_job );

        // Only jobs that actually exceed the retention limit are touched. The
        // previous version ran a COUNT plus an OFFSET lookup for every job id
        // in the table on every daily cron run.
        $over_limit = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT job_id FROM {$table} GROUP BY job_id HAVING COUNT(*) > %d",
                $keep_per_job
            )
        );

        foreach ( $over_limit ?: [] as $job_id ) {
            $job_id = (int) $job_id;

            // Find the cutoff ID — keep the newest $keep_per_job entries.
            $cutoff_id = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE job_id = %d ORDER BY id DESC LIMIT 1 OFFSET %d",
                    $job_id,
                    $keep_per_job - 1
                )
            );

            if ( $cutoff_id > 0 ) {
                $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$table} WHERE job_id = %d AND id < %d",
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
        $wpdb->query( "TRUNCATE TABLE {$table}" );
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
            error_details LONGTEXT,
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
