<?php
/**
 * Job Repository.
 *
 * Handles all database operations for sync jobs using the
 * wp_pushrow_pro_jobs custom table.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Job_Repository {

    /**
     * Autoloaded option caching whether any realtime/scheduled jobs exist.
     *
     * Realtime_Sync and Scheduler both ran a SELECT on every single request —
     * including front-end page views — just to discover there was nothing to
     * hook. These flags answer that question without touching the jobs table.
     */
    const OPTION_FLAGS = 'pushrow_pro_job_flags';

    /**
     * Get the full table name (with WP prefix).
     *
     * @return string
     */
    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'pushrow_pro_jobs';
    }

    /**
     * Whether any active job has real-time sync enabled.
     */
    public function has_realtime_jobs(): bool {
        return (bool) $this->get_flag( 'realtime' );
    }

    /**
     * Whether any active job runs on a schedule.
     */
    public function has_scheduled_jobs(): bool {
        return (bool) $this->get_flag( 'scheduled' );
    }

    /**
     * Read a cached flag, computing the full set on a cache miss.
     *
     * @param string $key
     * @return bool
     */
    private function get_flag( string $key ): bool {
        $flags = get_option( self::OPTION_FLAGS, null );

        if ( ! is_array( $flags ) || ! array_key_exists( $key, $flags ) ) {
            $flags = $this->refresh_flags();
        }

        return ! empty( $flags[ $key ] );
    }

    /**
     * Drop the cached flags so the next read recomputes them.
     *
     * Called whenever a job is written or removed so the cache cannot drift.
     */
    public function invalidate_flags(): void {
        delete_option( self::OPTION_FLAGS );
    }

    /**
     * Recompute and store the realtime/scheduled flags.
     *
     * @return array{realtime: bool, scheduled: bool}
     */
    public function refresh_flags(): array {
        global $wpdb;

        $table = self::table_name();

        $realtime = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status = %s AND direction = %s AND spreadsheet_id != '' AND realtime_enabled = 1",
                Job::STATUS_ACTIVE,
                Job::DIR_WP_TO_SHEET
            )
        );

        $scheduled = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status = %s AND schedule_interval != %s",
                Job::STATUS_ACTIVE,
                'none'
            )
        );

        $flags = [
            'realtime'  => $realtime > 0,
            'scheduled' => $scheduled > 0,
        ];

        update_option( self::OPTION_FLAGS, $flags, true );

        return $flags;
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
            target_id VARCHAR(100) NOT NULL DEFAULT '',
            target_settings LONGTEXT,
            webhook_secret VARCHAR(64) NOT NULL DEFAULT '',
            last_run_at DATETIME DEFAULT NULL,
            last_run_status VARCHAR(20) NOT NULL DEFAULT '',
            last_run_message TEXT,
            rows_synced INT(11) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY direction (direction),
            KEY status (status),
            KEY provider_id (provider_id),
            KEY target_id (target_id)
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

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE id = %d",
                self::table_name(),
                $id
            ),
            ARRAY_A
        );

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

        $table   = self::table_name();
        $where   = [];
        $values  = [];

        if ( ! empty( $args['direction'] ) ) {
            $where[]  = 'direction = %s';
            $values[] = $args['direction'];
        }

        if ( ! empty( $args['status'] ) ) {
            $where[]  = 'status = %s';
            $values[] = $args['status'];
        }

        if ( ! empty( $args['provider_id'] ) ) {
            $where[]  = 'provider_id = %s';
            $values[] = $args['provider_id'];
        }

        $where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

        $allowed_orderby = [ 'id', 'name', 'direction', 'status', 'last_run_at', 'created_at', 'updated_at' ];
        $orderby         = in_array( $args['orderby'] ?? '', $allowed_orderby, true )
            ? $args['orderby']
            : 'created_at';
        $order           = 'ASC' === strtoupper( $args['order'] ?? '' ) ? 'ASC' : 'DESC';
        $limit           = max( 1, (int) ( $args['limit'] ?? 100 ) );
        $offset          = max( 0, (int) ( $args['offset'] ?? 0 ) );

        // Build the query. We can't use %i for the WHERE since it's already built.
        $query = "SELECT * FROM {$table} {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $values[] = $limit;
        $values[] = $offset;

        if ( ! empty( $values ) ) {
            $query = $wpdb->prepare( $query, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }

        $rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return array_map( [ Job::class, 'from_row' ], $rows ?: [] );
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
            'target_id'          => $job->get_target_id(),
            'target_settings'    => wp_json_encode( $job->get_target_settings() ),
            'webhook_secret'     => $job->get_webhook_secret(),
            'updated_at'         => $now,
        ];

        $format = [ '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ];

        if ( $job->get_id() > 0 ) {
            // Update.
            $wpdb->update(
                self::table_name(),
                $data,
                [ 'id' => $job->get_id() ],
                $format,
                [ '%d' ]
            );
        } else {
            // Insert.
            $data['created_at'] = $now;
            $format[]           = '%s';

            $wpdb->insert( self::table_name(), $data, $format );
            $job->set_id( (int) $wpdb->insert_id );
        }

        $this->invalidate_flags();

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

        $deleted = $wpdb->delete(
            self::table_name(),
            [ 'id' => $id ],
            [ '%d' ]
        );

        $this->invalidate_flags();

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

        $table  = self::table_name();
        $where  = [];
        $values = [];

        if ( ! empty( $args['direction'] ) ) {
            $where[]  = 'direction = %s';
            $values[] = $args['direction'];
        }

        if ( ! empty( $args['status'] ) ) {
            $where[]  = 'status = %s';
            $values[] = $args['status'];
        }

        if ( ! empty( $args['provider_id'] ) ) {
            $where[]  = 'provider_id = %s';
            $values[] = $args['provider_id'];
        }

        $where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

        $query = "SELECT COUNT(*) FROM {$table} {$where_sql}";

        if ( ! empty( $values ) ) {
            $query = $wpdb->prepare( $query, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }

        return (int) $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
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

        return false !== $updated;
    }

    /**
     * Get jobs that have active schedules.
     *
     * @return Job[]
     */
    public function find_scheduled(): array {
        global $wpdb;

        $table = self::table_name();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE schedule_interval != %s AND status = %s ORDER BY name ASC",
                'none',
                Job::STATUS_ACTIVE
            ),
            ARRAY_A
        );

        return array_map( [ Job::class, 'from_row' ], $rows ?: [] );
    }

    /**
     * Get all active jobs for real-time sync (with non-empty field_mapping).
     *
     * @return Job[]
     */
    public function find_realtime_active(): array {
        global $wpdb;

        $table = self::table_name();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = %s AND direction = %s AND spreadsheet_id != '' AND realtime_enabled = 1",
                Job::STATUS_ACTIVE,
                Job::DIR_WP_TO_SHEET
            ),
            ARRAY_A
        );

        return array_map( [ Job::class, 'from_row' ], $rows ?: [] );
    }

    /**
     * Find an active import job by its webhook secret.
     *
     * The job is looked up by ID only; the secret is compared in PHP with
     * hash_equals() so the check runs in constant time. Comparing the secret
     * inside the SQL WHERE clause leaks match progress through query timing.
     *
     * @param int    $job_id
     * @param string $secret
     * @return Job|null
     */
    public function find_by_webhook( int $job_id, string $secret ): ?Job {
        global $wpdb;

        $table = self::table_name();
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d AND status = %s AND direction = %s LIMIT 1",
                $job_id,
                Job::STATUS_ACTIVE,
                Job::DIR_SHEET_TO_WP
            ),
            ARRAY_A
        );

        if ( ! $row ) {
            return null;
        }

        $stored = (string) ( $row['webhook_secret'] ?? '' );

        // A job with no secret configured must never accept pushes.
        if ( '' === $stored || ! hash_equals( $stored, $secret ) ) {
            return null;
        }

        return Job::from_row( $row );
    }

    /**
     * Drop the jobs table. Called during uninstall.
     */
    public static function drop_table(): void {
        global $wpdb;
        $table = self::table_name();
        $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }
}
