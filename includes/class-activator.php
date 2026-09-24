<?php
/**
 * Plugin Activator.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Activator {

    /**
     * Run activation tasks.
     */
    public static function activate(): void {
        // Create database tables.
        Sync_Logger::create_table();
        Job_Repository::create_table();

        // Create CF7 submissions table.
        self::create_cf7_table();

        // Migrate legacy profiles to jobs (if upgrading).
        self::migrate_profiles_to_jobs();

        // Store plugin version for upgrade routines.
        update_option( 'pushrow_pro_version', PUSHROW_PRO_VERSION );
        update_option( 'pushrow_pro_activated_at', current_time( 'mysql' ) );

        /**
         * Fires after the core tables and options are in place, on activation
         * and after an update. PushRow Pro creates its own tables here.
         */
        do_action( 'pushrow_pro_activated' );

        // Flush rewrite rules for REST API.
        flush_rewrite_rules();
    }

    /**
     * Migrate legacy sync profiles (stored in wp_options) to the new jobs table.
     */
    private static function migrate_profiles_to_jobs(): void {
        $profiles = get_option( 'pushrow_pro_profiles', [] );
        if ( empty( $profiles ) || ! is_array( $profiles ) ) {
            return;
        }

        $repo = new Job_Repository();

        foreach ( $profiles as $profile ) {
            $sync_mode = $profile['sync_mode'] ?? 'export';
            $direction = ( 'import' === $sync_mode ) ? Job::DIR_SHEET_TO_WP : Job::DIR_WP_TO_SHEET;

            $field_mapping = [];
            if ( ! empty( $profile['fields'] ) && is_array( $profile['fields'] ) ) {
                foreach ( $profile['fields'] as $index => $field_key ) {
                    $field_mapping[] = [
                        'wp_field'     => $field_key,
                        'sheet_column' => $index,
                    ];
                }
            }

            $job = Job::from_row( [
                'name'              => $profile['name'] ?? 'Migrated Profile',
                'direction'         => $direction,
                'provider_id'       => $profile['provider_id'] ?? '',
                'spreadsheet_id'    => $profile['spreadsheet_id'] ?? '',
                'sheet_tab_name'    => $profile['sheet_title'] ?? 'Sheet1',
                'field_mapping'     => wp_json_encode( $field_mapping ),
                'schedule_interval' => $profile['schedule_interval'] ?? 'none',
                'status'            => Job::STATUS_ACTIVE,
                'clear_before_sync' => ! empty( $profile['clear_before_export'] ) ? 1 : 0,
            ] );

            $repo->save( $job );
        }

        delete_option( 'pushrow_pro_profiles' );
    }

    /**
     * Create the CF7 submissions storage table.
     */
    private static function create_cf7_table(): void {
        global $wpdb;

        $table   = $wpdb->prefix . 'pushrow_pro_cf7_submissions';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            form_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            form_title VARCHAR(255) NOT NULL DEFAULT '',
            form_data LONGTEXT,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            page_url TEXT,
            user_agent TEXT,
            submitted_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY form_id (form_id),
            KEY submitted_at (submitted_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }
}
