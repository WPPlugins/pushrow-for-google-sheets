<?php
/**
 * Job Repository.
 *
 * Handles all database operations for sync jobs using the
 * wp_pushrow_jobs custom table.
 *
 * @package Pushrow
 */

namespace Pushrow;

defined( 'ABSPATH' ) || exit;

class Job_Repository {

    /**
     * Get the full table name (with WP prefix).
     *
     * @return string
     */
    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'pushrow_jobs';
    }

    /**
     * Create the jobs table. Called during plugin activation.
     */
    public static function create_table(): void {
        global $wpdb;

        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(255) NOT NULL DEFAULT '',
            direction VARCHAR(20) NOT NULL DEFAULT 'wp_to_sheet',
            provider_id VARCHAR(100) NOT NULL DEFAULT '',
            spreadsheet_id VARCHAR(255) NOT NULL DEFAULT '',
            spreadsheet_name VARCHAR(255) NOT NULL DEFAULT '',
            sheet_tab_id INT(11) NOT NULL DEFAULT 0,
            sheet_tab_name VARCHAR(255) NOT NULL DEFAULT 'Sheet1',
            field_mapping LONGTEXT,
            filters LONGTEXT,
            unique_key VARCHAR(100) NOT NULL DEFAULT '',
            sync_behavior VARCHAR(50) NOT NULL DEFAULT 'create_update',
            schedule_interval VARCHAR(50) NOT NULL DEFAULT 'none',
            chunk_size INT(11) NOT NULL DEFAULT 100,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            clear_before_sync TINYINT(1) NOT NULL DEFAULT 0,
            realtime_enabled TINYINT(1) NOT NULL DEFAULT 0,
            realtime_triggers LONGTEXT,
            last_run_at DATETIME DEFAULT NULL,
            last_run_status VARCHAR(20) NOT NULL DEFAULT '',
            last_run_message TEXT,
            rows_synced INT(11) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY direction (direction),
            KEY status (status),
            KEY provider_id (provider_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Find a job by ID.
     *
     * @param int $id
     * @return Job|null
     */
    public function find( int $id ): ?Job {
        global $wpdb;

        $id = absint( $id );

        // Check object cache.
        $cache_key = 'job_' . $id;
        $cached    = wp_cache_get( $cache_key, 'pushrow_jobs' );
        if ( false !== $cached ) {
            return $cached ? Job::from_row( $cached ) : null;
        }

        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $row = $wpdb->get_row(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `{$table}` WHERE id = %d",
                $id
            ),
            ARRAY_A
        );

        wp_cache_set( $cache_key, $row, 'pushrow_jobs' );

        return $row ? Job::from_row( $row ) : null;
    }

    /**
     * Find all jobs, optionally filtered.
     *
     * @param array $args {
     *     @type string $direction  Filter by direction.
     *     @type string $status     Filter by status.
     *     @type string $provider_id Filter by provider.
     *     @type string $orderby    Column to sort by. Default 'created_at'.
     *     @type string $order      ASC or DESC. Default 'DESC'.
     *     @type int    $limit      Max results. Default 100.
     *     @type int    $offset     Offset. Default 0.
     * }
     * @return Job[]
     */
    public function find_all( array $args = [] ): array {
        global $wpdb;

        $table = self::table_name();

        // Sanitize filter arguments.
        $direction   = ! empty( $args['direction'] ) ? sanitize_text_field( $args['direction'] ) : '';
        $status      = ! empty( $args['status'] ) ? sanitize_text_field( $args['status'] ) : '';
        $provider_id = ! empty( $args['provider_id'] ) ? sanitize_text_field( $args['provider_id'] ) : '';

        $allowed_orderby = [ 'id', 'name', 'direction', 'status', 'last_run_at', 'created_at', 'updated_at' ];
        $orderby         = in_array( $args['orderby'] ?? '', $allowed_orderby, true )
            ? sanitize_key( $args['orderby'] )
            : 'created_at';
        $order  = 'ASC' === strtoupper( $args['order'] ?? '' ) ? 'ASC' : 'DESC';
        $limit  = max( 1, absint( $args['limit'] ?? 100 ) );
        $offset = max( 0, absint( $args['offset'] ?? 0 ) );

        // Check object cache.
        $cache_key = 'find_all_' . md5( wp_json_encode( compact( 'direction', 'status', 'provider_id', 'orderby', 'order', 'limit', 'offset' ) ) );
        $cached    = wp_cache_get( $cache_key, 'pushrow_jobs' );
        if ( false !== $cached ) {
            return $cached;
        }

        $where  = [];
        $values = [];

        if ( $direction ) {
            $where[]  = 'direction = %s';
            $values[] = $direction;
        }

        if ( $status ) {
            $where[]  = 'status = %s';
            $values[] = $status;
        }

        if ( $provider_id ) {
            $where[]  = 'provider_id = %s';
            $values[] = $provider_id;
        }

        $where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';
        $values[]  = $limit;
        $values[]  = $offset;

        $allowed_orderby = array( 'id', 'created_at', 'status' );
        $orderby         = in_array( $orderby, $allowed_orderby, true ) ? $orderby : 'id';
        $order           = ( 'DESC' === strtoupper( $order ) ) ? 'DESC' : 'ASC';

        $where_parts = array();
        $values      = array();

        if ( ! empty( $search ) ) {
            $where_parts[] = 'name LIKE %s';
            $values[]      = '%' . $wpdb->esc_like( $search ) . '%';
        }

        if ( ! empty( $status ) ) {
            $where_parts[] = 'status = %s';
            $values[]      = $status;
        }

        $where_sql = '';
        if ( $where_parts ) {
            $where_sql = 'WHERE ' . implode( ' AND ', $where_parts );
        }

        $values[] = (int) $limit;
        $values[] = (int) $offset;

        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $wpdb->prepare(
            "SELECT * FROM {$table} {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
            ...$values
        );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results( $sql, ARRAY_A );

        $result = array_map( [ Job::class, 'from_row' ], $rows ?: [] );
        wp_cache_set( $cache_key, $result, 'pushrow_jobs' );

        return $result;
    }

    /**
     * Save a job (insert or update).
     *
     * @param Job $job
     * @return Job The saved job (with ID set on insert).
     */
    public function save( Job $job ): Job {
        global $wpdb;

        $now  = current_time( 'mysql' );
        $data = [
            'name'              => $job->get_name(),
            'direction'         => $job->get_direction(),
            'provider_id'       => $job->get_provider_id(),
            'spreadsheet_id'    => $job->get_spreadsheet_id(),
            'spreadsheet_name'  => $job->get_spreadsheet_name(),
            'sheet_tab_id'      => $job->get_sheet_tab_id(),
            'sheet_tab_name'    => $job->get_sheet_tab_name(),
            'field_mapping'     => wp_json_encode( $job->get_field_mapping() ),
            'filters'           => wp_json_encode( $job->get_filters() ),
            'unique_key'        => $job->get_unique_key(),
            'sync_behavior'     => $job->get_sync_behavior(),
            'schedule_interval' => $job->get_schedule_interval(),
            'chunk_size'        => $job->get_chunk_size(),
            'status'            => $job->get_status(),
            'clear_before_sync'  => $job->get_clear_before_sync() ? 1 : 0,
            'realtime_enabled'   => $job->get_realtime_enabled() ? 1 : 0,
            'realtime_triggers'  => wp_json_encode( $job->get_realtime_triggers() ),
            'updated_at'         => $now,
        ];

        $format = [ '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s' ];

        if ( $job->get_id() > 0 ) {
            // Update.
            $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                self::table_name(),
                $data,
                [ 'id' => $job->get_id() ],
                $format,
                [ '%d' ]
            );
            wp_cache_delete( 'job_' . $job->get_id(), 'pushrow_jobs' );
        } else {
            // Insert.
            $data['created_at'] = $now;
            $format[]           = '%s';

            $wpdb->insert( self::table_name(), $data, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $job->set_id( (int) $wpdb->insert_id );
        }

        // Invalidate list caches.
        wp_cache_delete( 'find_scheduled', 'pushrow_jobs' );
        wp_cache_delete( 'find_realtime_active', 'pushrow_jobs' );

        return $job;
    }

    /**
     * Delete a job by ID.
     *
     * @param int $id
     * @return bool
     */
    public function delete( int $id ): bool {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->delete(
            self::table_name(),
            [ 'id' => $id ],
            [ '%d' ]
        );

        // Invalidate caches.
        wp_cache_delete( 'job_' . $id, 'pushrow_jobs' );
        wp_cache_delete( 'find_scheduled', 'pushrow_jobs' );
        wp_cache_delete( 'find_realtime_active', 'pushrow_jobs' );

        return false !== $deleted;
    }

    /**
     * Duplicate a job.
     *
     * @param int $id Source job ID.
     * @return Job|null The duplicated job, or null if source not found.
     */
    public function duplicate( int $id ): ?Job {
        $source = $this->find( $id );
        if ( ! $source ) {
            return null;
        }

        $copy = Job::from_row( $source->to_array() );
        $copy->set_id( 0 );
        $copy->set_name( $source->get_name() . ' (Copy)' );
        $copy->set_status( Job::STATUS_DRAFT );

        return $this->save( $copy );
    }

    /**
     * Count jobs, optionally filtered.
     *
     * @param array $args Same filters as find_all().
     * @return int
     */
    public function count( array $args = [] ): int {
        global $wpdb;

        $table = self::table_name();

        // Sanitize filter arguments.
        $direction   = ! empty( $args['direction'] ) ? sanitize_text_field( $args['direction'] ) : '';
        $status      = ! empty( $args['status'] ) ? sanitize_text_field( $args['status'] ) : '';
        $provider_id = ! empty( $args['provider_id'] ) ? sanitize_text_field( $args['provider_id'] ) : '';

        // Check object cache.
        $cache_key = 'count_' . md5( wp_json_encode( compact( 'direction', 'status', 'provider_id' ) ) );
        $cached    = wp_cache_get( $cache_key, 'pushrow_jobs' );
        if ( false !== $cached ) {
            return (int) $cached;
        }

        $where  = [];
        $values = [];

        if ( $direction ) {
            $where[]  = 'direction = %s';
            $values[] = $direction;
        }

        if ( $status ) {
            $where[]  = 'status = %s';
            $values[] = $status;
        }

        if ( $provider_id ) {
            $where[]  = 'provider_id = %s';
            $values[] = $provider_id;
        }

        $where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

        // Table name is safe: built from $wpdb->prefix + hardcoded string.
        // Placeholder count varies at runtime because $where_sql contains conditional %s placeholders.
        if ( ! empty( $values ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $result = (int) $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                    "SELECT COUNT(*) FROM `{$table}` {$where_sql}",
                    ...$values
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $result = (int) $wpdb->get_var(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT COUNT(*) FROM `{$table}`"
            );
        }

        wp_cache_set( $cache_key, $result, 'pushrow_jobs' );

        return $result;
    }

    /**
     * Update the last run info for a job.
     *
     * @param int    $id
     * @param string $status  success|error|running
     * @param string $message
     * @param int    $rows
     * @return bool
     */
    public function update_last_run( int $id, string $status, string $message = '', int $rows = 0 ): bool {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $updated = $wpdb->update(
            self::table_name(),
            [
                'last_run_at'      => current_time( 'mysql' ),
                'last_run_status'  => $status,
                'last_run_message' => $message,
                'rows_synced'      => $rows,
                'updated_at'       => current_time( 'mysql' ),
            ],
            [ 'id' => $id ],
            [ '%s', '%s', '%s', '%d', '%s' ],
            [ '%d' ]
        );

        // Invalidate caches.
        wp_cache_delete( 'job_' . $id, 'pushrow_jobs' );

        return false !== $updated;
    }

    /**
     * Get jobs that have active schedules.
     *
     * @return Job[]
     */
    public function find_scheduled(): array {
        global $wpdb;

        // Check object cache.
        $cache_key = 'find_scheduled';
        $cached    = wp_cache_get( $cache_key, 'pushrow_jobs' );
        if ( false !== $cached ) {
            return $cached;
        }

        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `{$table}` WHERE schedule_interval != %s AND status = %s ORDER BY name ASC",
                'none',
                Job::STATUS_ACTIVE
            ),
            ARRAY_A
        );

        $result = array_map( [ Job::class, 'from_row' ], $rows ?: [] );
        wp_cache_set( $cache_key, $result, 'pushrow_jobs' );

        return $result;
    }

    /**
     * Get all active jobs for real-time sync (with non-empty field_mapping).
     *
     * @return Job[]
     */
    public function find_realtime_active(): array {
        global $wpdb;

        // Check object cache.
        $cache_key = 'find_realtime_active';
        $cached    = wp_cache_get( $cache_key, 'pushrow_jobs' );
        if ( false !== $cached ) {
            return $cached;
        }

        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `{$table}` WHERE status = %s AND direction = %s AND spreadsheet_id != '' AND realtime_enabled = 1",
                Job::STATUS_ACTIVE,
                Job::DIR_WP_TO_SHEET
            ),
            ARRAY_A
        );

        $result = array_map( [ Job::class, 'from_row' ], $rows ?: [] );
        wp_cache_set( $cache_key, $result, 'pushrow_jobs' );

        return $result;
    }

    /**
     * Drop the jobs table. Called during uninstall.
     */
    public static function drop_table(): void {
        global $wpdb;
        $table = self::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
    }
}
