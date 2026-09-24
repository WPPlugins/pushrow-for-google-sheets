<?php
/**
 * Main Plugin class — singleton that boots the core services.
 *
 * This is the free plugin: Google connection, WordPress → Sheet exports,
 * posts, pages, users and Contact Form 7. PushRow Pro (pro/) adds its
 * features through the hooks fired here and in the other core classes; core
 * code never refers to a Pro class.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Plugin {

    /** @var Plugin|null */
    private static $instance = null;

    /** @var Google_Sheets_Client */
    private $sheets_client;

    /** @var Admin\Admin_Menu */
    private $admin_menu;

    /** @var Admin\Rest_API */
    private $rest_api;

    /** @var Sync_Engine */
    private $sync_engine;

    /** @var Job_Repository */
    private $job_repo;

    /** @var Field_Mapper */
    private $field_mapper;

    /**
     * Get singleton instance.
     */
    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Initialize all plugin components.
     */
    public function init(): void {
        // Run upgrade check.
        $this->maybe_upgrade();

        $this->sheets_client = new Google_Sheets_Client();
        $this->sync_engine   = new Sync_Engine( $this->sheets_client );
        $this->job_repo      = new Job_Repository();
        $this->field_mapper  = new Field_Mapper();

        // Providers are registered on first use rather than on every page
        // load — see Sync_Engine::set_registrar().
        $this->sync_engine->set_registrar( function () {
            $this->register_providers();
        } );

        // Daily log retention.
        add_action( 'pushrow_pro_daily_cleanup', [ $this, 'run_daily_cleanup' ] );
        if ( ! wp_next_scheduled( 'pushrow_pro_daily_cleanup' ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'pushrow_pro_daily_cleanup' );
        }

        if ( is_admin() ) {
            $this->admin_menu = new Admin\Admin_Menu();
            $this->admin_menu->init();
        }

        $this->rest_api = new Admin\Rest_API(
            $this->sheets_client,
            $this->sync_engine,
            $this->field_mapper,
            $this->job_repo
        );
        $this->rest_api->init();

        /**
         * Fires once the core services exist. PushRow Pro boots here, and so
         * can any add-on that needs the engine, the job store or the client.
         *
         * @param Plugin $plugin This instance; use its getters for the services.
         */
        do_action( 'pushrow_pro_loaded', $this );
    }

    /**
     * Keep the newest 30 log entries per job. Runs daily.
     */
    public function run_daily_cleanup(): void {
        $this->sync_engine->logger()->cleanup( 30 );
    }

    /**
     * Migrate data from the old SyncSheets plugin if upgrading.
     *
     * Renames database tables, options, post meta keys, transients,
     * and cron hooks from the syncsheets_ prefix to pushrow_pro_.
     */
    private function maybe_migrate_from_syncsheets(): void {
        if ( get_option( 'pushrow_pro_migrated_from_syncsheets' ) ) {
            return;
        }

        $old_version = get_option( 'syncsheets_version' );
        if ( ! $old_version ) {
            // Record the "nothing to migrate" outcome as an autoloaded option
            // so this check short-circuits on the very next request instead of
            // probing two missing options on every page load forever.
            update_option( 'pushrow_pro_migrated_from_syncsheets', true, true );
            return; // Fresh install, no migration needed.
        }

        global $wpdb;

        // 1. Rename database tables.
        $tables = [
            'syncsheets_jobs'                  => 'pushrow_pro_jobs',
            'syncsheets_logs'                  => 'pushrow_pro_logs',
            'syncsheets_cf7_submissions'       => 'pushrow_pro_cf7_submissions',
            'syncsheets_elementor_submissions' => 'pushrow_pro_elementor_submissions',
            'syncsheets_nf_submissions'        => 'pushrow_pro_nf_submissions',
        ];
        foreach ( $tables as $old => $new ) {
            $old_table = $wpdb->prefix . $old;
            $new_table = $wpdb->prefix . $new;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) === $old_table ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query( "RENAME TABLE `{$old_table}` TO `{$new_table}`" );
            }
        }

        // 2. Rename known wp_options.
        $options = [
            'syncsheets_version'             => 'pushrow_pro_version',
            'syncsheets_activated_at'        => 'pushrow_pro_activated_at',
            'syncsheets_profiles'            => 'pushrow_pro_profiles',
            'syncsheets_google_credentials'  => 'pushrow_pro_google_credentials',
            'syncsheets_google_access_token' => 'pushrow_pro_google_access_token',
            'syncsheets_bulk_queue'          => 'pushrow_pro_bulk_queue',
            'syncsheets_bulk_status'         => 'pushrow_pro_bulk_status',
        ];
        foreach ( $options as $old => $new ) {
            $val = get_option( $old );
            if ( false !== $val ) {
                update_option( $new, $val );
                delete_option( $old );
            }
        }

        // 3. Rename wildcard options (bulk status per job, sync state).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wildcard_options = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'syncsheets\_bulk\_status\_job\_%'
                OR option_name LIKE 'syncsheets\_state\_%'
                OR option_name LIKE 'syncsheets\_sync\_state\_%'"
        );
        foreach ( $wildcard_options as $opt ) {
            $new_name = str_replace( 'syncsheets_', 'pushrow_pro_', $opt->option_name );
            update_option( $new_name, maybe_unserialize( $opt->option_value ) );
            delete_option( $opt->option_name );
        }

        // 4. Rename post meta keys.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            "UPDATE {$wpdb->postmeta} SET meta_key = '_pushrow_pro_existing_id' WHERE meta_key = '_syncsheets_existing_id'"
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            "UPDATE {$wpdb->postmeta} SET meta_key = '_pushrow_pro_source_url' WHERE meta_key = '_syncsheets_source_url'"
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            "UPDATE {$wpdb->postmeta} SET meta_key = '_pushrow_pro_settings' WHERE meta_key = '_syncsheets_settings'"
        );

        // 5. Rename transients.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            "UPDATE {$wpdb->options}
             SET option_name = REPLACE(option_name, 'syncsheets_', 'pushrow_pro_')
             WHERE option_name LIKE '\_transient\_syncsheets\_%'
                OR option_name LIKE '\_transient\_timeout\_syncsheets\_%'"
        );

        // 6. Reschedule cron hooks.
        $crons    = _get_cron_array();
        $modified = false;
        if ( $crons ) {
            foreach ( $crons as $timestamp => $hooks ) {
                foreach ( $hooks as $hook => $events ) {
                    if ( strpos( $hook, 'syncsheets_' ) === 0 ) {
                        $new_hook = str_replace( 'syncsheets_', 'pushrow_pro_', $hook );
                        $crons[ $timestamp ][ $new_hook ] = $events;
                        unset( $crons[ $timestamp ][ $hook ] );
                        $modified = true;
                    }
                }
            }
            if ( $modified ) {
                _set_cron_array( $crons );
            }
        }

        // 7. Mark migration complete.
        update_option( 'pushrow_pro_migrated_from_syncsheets', true );
    }

    /**
     * Carry over what the old free plugin (0.0.2, prefix pushrow_) stored.
     *
     * The free plugin is now built from this codebase, so an update from 0.0.2
     * lands here with the old data under different names. Copies the Google
     * credentials and token, the jobs, and the Contact Form 7 form settings,
     * and never overwrites anything this site already has. The old rows stay
     * where they are.
     */
    private function maybe_migrate_from_free_plugin(): void {
        if ( get_option( 'pushrow_pro_migrated_from_free' ) ) {
            return;
        }

        if ( ! get_option( 'pushrow_version' ) ) {
            // Nothing from the old free plugin; remember that so this stays one lookup.
            update_option( 'pushrow_pro_migrated_from_free', true, true );
            return;
        }

        global $wpdb;

        // 1. Google credentials and access token (same format and encryption).
        $options = [
            'pushrow_google_credentials'  => 'pushrow_pro_google_credentials',
            'pushrow_google_access_token' => 'pushrow_pro_google_access_token',
        ];
        foreach ( $options as $old => $new ) {
            $value = get_option( $old );
            if ( false !== $value && false === get_option( $new ) ) {
                update_option( $new, $value );
            }
        }

        // 2. Jobs, into an empty jobs table. The old table has a subset of the columns.
        Job_Repository::create_table();
        $old_table = $wpdb->prefix . 'pushrow_jobs';
        $new_table = Job_Repository::table_name();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix and constants.
        if (
            $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) === $old_table
            && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new_table}`" )
        ) {
            $columns = array_intersect(
                (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$old_table}`" ),
                (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$new_table}`" )
            );
            if ( $columns ) {
                $list = '`' . implode( '`, `', $columns ) . '`';
                $wpdb->query( "INSERT INTO `{$new_table}` ({$list}) SELECT {$list} FROM `{$old_table}`" );
            }
        }

        // 3. Contact Form 7 form settings, for forms without settings under the new key.
        $wpdb->query(
            "UPDATE {$wpdb->postmeta} AS old_meta
             LEFT JOIN {$wpdb->postmeta} AS new_meta
                ON new_meta.post_id = old_meta.post_id AND new_meta.meta_key = '_pushrow_pro_settings'
             SET old_meta.meta_key = '_pushrow_pro_settings'
             WHERE old_meta.meta_key = '_pushrow_settings' AND new_meta.meta_id IS NULL"
        );
        // phpcs:enable

        update_option( 'pushrow_pro_migrated_from_free', true, true );
    }

    /**
     * Check if the plugin needs to run upgrade routines.
     */
    private function maybe_upgrade(): void {
        // Migrate from old SyncSheets branding if needed.
        $this->maybe_migrate_from_syncsheets();

        // Bring over the old free plugin's settings, jobs and form settings.
        $this->maybe_migrate_from_free_plugin();

        $db_version = get_option( 'pushrow_pro_version', '0.0.0' );

        if ( version_compare( $db_version, PUSHROW_PRO_VERSION, '<' ) ) {
            // Ensure tables exist.
            Job_Repository::create_table();
            Sync_Logger::create_table();

            // Migrate profiles if they still exist.
            Activator::activate();

            update_option( 'pushrow_pro_version', PUSHROW_PRO_VERSION );
        }
    }

    /**
     * Register the data providers that come with the free plugin.
     */
    private function register_providers(): void {
        // Posts & Pages — always available.
        $this->sync_engine->register_provider( new Providers\Posts_Provider() );

        // Users — always available.
        $this->sync_engine->register_provider( new Providers\Users_Provider() );

        // Contact Form 7.
        $cf7_provider = new Providers\CF7_Provider();
        if ( $cf7_provider->is_available() ) {
            $this->sync_engine->register_provider( $cf7_provider );
        }

        /**
         * Register more data providers. PushRow Pro adds WooCommerce, the other
         * form plugins, Easy Digital Downloads, LearnDash, Amelia, custom post
         * types and database tables here.
         *
         * @param Sync_Engine $sync_engine The sync engine instance.
         */
        do_action( 'pushrow_pro_register_providers', $this->sync_engine );
    }

    /**
     * Getters.
     */
    public function sheets_client(): Google_Sheets_Client {
        return $this->sheets_client;
    }

    public function sync_engine(): Sync_Engine {
        return $this->sync_engine;
    }

    public function job_repo(): Job_Repository {
        return $this->job_repo;
    }

    public function field_mapper(): Field_Mapper {
        return $this->field_mapper;
    }
}
