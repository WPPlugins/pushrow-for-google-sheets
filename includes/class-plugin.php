<?php
/**
 * Main Plugin class — singleton that bootstraps all components.
 *
 * @package Pushrow
 */

namespace Pushrow;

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

        // Register data providers.
        $this->register_providers();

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
    }

    /**
     * Check if the plugin needs to run upgrade routines.
     */
    private function maybe_upgrade(): void {
        $db_version = get_option( 'pushrow_version', '0.0.0' );

        if ( version_compare( $db_version, PUSHROW_VERSION, '<' ) ) {
            // Ensure tables exist.
            Job_Repository::create_table();
            Sync_Logger::create_table();

            // Migrate profiles if they still exist.
            Activator::activate();

            update_option( 'pushrow_version', PUSHROW_VERSION );
        }
    }

    /**
     * Register all available data providers (Lite: Posts, Users only).
     */
    private function register_providers(): void {
        // Posts & Pages — always available.
        $this->sync_engine->register_provider( new Providers\Posts_Provider() );

        // Users — always available.
        $this->sync_engine->register_provider( new Providers\Users_Provider() );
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
