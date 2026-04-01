<?php
/**
 * REST API Controller (Lite).
 *
 * @package Pushrow\Admin
 */

namespace Pushrow\Admin;

use Pushrow\Google_Sheets_Client;
use Pushrow\Sync_Engine;
use Pushrow\Job;
use Pushrow\Job_Repository;

defined( 'ABSPATH' ) || exit;

class Rest_API {

    const NAMESPACE = 'pushrow/v1';

    private $client;
    private $engine;
    private $field_mapper;
    private $job_repo;

    public function __construct(
        Google_Sheets_Client $client,
        Sync_Engine $engine,
        \Pushrow\Field_Mapper $field_mapper = null,
        Job_Repository $job_repo = null
    ) {
        $this->client       = $client;
        $this->engine       = $engine;
        $this->field_mapper = $field_mapper;
        $this->job_repo     = $job_repo ?: new Job_Repository();
    }

    public function init(): void {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function admin_permission(): bool {
        return current_user_can( 'manage_options' );
    }

    public function register_routes(): void {
        // -- Auth --
        register_rest_route( self::NAMESPACE, '/auth/status', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_auth_status' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/credentials', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'save_credentials' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/url', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_auth_url' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/callback', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'handle_auth_callback' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( self::NAMESPACE, '/auth/disconnect', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'disconnect' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/account', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_account_info' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Providers --
        register_rest_route( self::NAMESPACE, '/providers', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_providers' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/providers/(?P<id>[a-z_]+)/fields', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_provider_fields' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/providers/(?P<id>[a-z_]+)/filters', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_provider_filters' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Spreadsheets --
        register_rest_route( self::NAMESPACE, '/spreadsheets', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'list_spreadsheets' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/(?P<id>[a-zA-Z0-9_-]+)/tabs', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_sheet_tabs' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/sheets/(?P<spreadsheet_id>[a-zA-Z0-9_-]+)/headers/(?P<tab>[^/]+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_sheet_headers' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/create', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'create_spreadsheet' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/(?P<id>[a-zA-Z0-9_-]+)/tabs', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'create_tab' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Jobs CRUD --
        register_rest_route( self::NAMESPACE, '/jobs', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_jobs' ],
                'permission_callback' => [ $this, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create_job' ],
                'permission_callback' => [ $this, 'admin_permission' ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_job' ],
                'permission_callback' => [ $this, 'admin_permission' ],
            ],
            [
                'methods'             => 'PUT,PATCH',
                'callback'            => [ $this, 'update_job' ],
                'permission_callback' => [ $this, 'admin_permission' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete_job' ],
                'permission_callback' => [ $this, 'admin_permission' ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/run', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'run_job' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/test-run', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'test_run_job' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/duplicate', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'duplicate_job' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/pause', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'pause_job' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/resume', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'resume_job' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Legacy Sync --
        register_rest_route( self::NAMESPACE, '/export', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'run_export' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/import', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'run_import' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Logs --
        register_rest_route( self::NAMESPACE, '/logs', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_logs' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/logs/clear', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'clear_logs' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Field Mapper --
        register_rest_route( self::NAMESPACE, '/field-mapper/auto-map', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'auto_map_fields' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/field-mapper/validate', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'validate_mapping' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Scheduler (Lite stubs) --
        register_rest_route( self::NAMESPACE, '/scheduler/intervals', [
            'methods'             => 'GET',
            'callback'            => function () {
                $schedules = wp_get_schedules();
                $intervals = [];
                foreach ( $schedules as $key => $schedule ) {
                    $intervals[] = [ 'value' => $key, 'label' => $schedule['display'] ];
                }
                return rest_ensure_response( $intervals );
            },
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Provider Triggers (Lite stub) --
        register_rest_route( self::NAMESPACE, '/providers/(?P<id>[a-z_]+)/triggers', [
            'methods'             => 'GET',
            'callback'            => function () {
                return rest_ensure_response( [] );
            },
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        // -- Debug --
        register_rest_route( self::NAMESPACE, '/debug-report', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_debug_report' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );
    }

    // --- Auth Handlers ---

    public function get_auth_status(): \WP_REST_Response {
        $creds = $this->client->get_credentials();

        return new \WP_REST_Response( [
            'has_credentials' => $this->client->has_credentials(),
            'is_connected'    => $this->client->is_connected(),
            'redirect_uri'    => $this->client->get_redirect_uri(),
            'client_id'       => ! empty( $creds['client_id'] ) ? $creds['client_id'] : '',
        ] );
    }

    public function save_credentials( \WP_REST_Request $request ): \WP_REST_Response {
        $client_id     = sanitize_text_field( $request->get_param( 'client_id' ) );
        $client_secret = sanitize_text_field( $request->get_param( 'client_secret' ) );

        if ( empty( $client_id ) ) {
            return new \WP_REST_Response( [
                'success' => false,
                'message' => 'Client ID is required.',
            ], 400 );
        }

        if ( empty( $client_secret ) ) {
            $existing = $this->client->get_credentials();
            if ( ! empty( $existing['client_secret'] ) ) {
                $client_secret = $existing['client_secret'];
            } else {
                return new \WP_REST_Response( [
                    'success' => false,
                    'message' => 'Client Secret is required.',
                ], 400 );
            }
        }

        $this->client->save_credentials( $client_id, $client_secret );

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'Credentials saved successfully.',
        ] );
    }

    public function get_auth_url(): \WP_REST_Response {
        try {
            $url = $this->client->get_auth_url();
            return new \WP_REST_Response( [ 'url' => $url ] );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [
                'success' => false,
                'message' => $e->getMessage(),
            ], 400 );
        }
    }

    public function handle_auth_callback( \WP_REST_Request $request ): \WP_REST_Response {
        $code = $request->get_param( 'code' );

        if ( empty( $code ) ) {
            $error = $request->get_param( 'error' );
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-for-google-sheets&auth=error&message=' . urlencode( $error ?? 'Unknown error' ) ) );
            exit;
        }

        try {
            $this->client->handle_auth_callback( $code );
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-for-google-sheets&auth=success' ) );
        } catch ( \Exception $e ) {
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-for-google-sheets&auth=error&message=' . urlencode( $e->getMessage() ) ) );
        }
        exit;
    }

    public function disconnect(): \WP_REST_Response {
        try {
            $this->client->disconnect();
        } catch ( \Exception $e ) {
            // Even if revocation fails, the local token was deleted.
        }

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'Disconnected from Google Sheets.',
        ] );
    }

    public function get_account_info(): \WP_REST_Response {
        $email = $this->client->get_connected_email();
        return new \WP_REST_Response( [
            'email'        => $email,
            'is_connected' => $this->client->is_connected(),
        ] );
    }

    // --- Provider Handlers ---

    public function get_providers(): \WP_REST_Response {
        $providers = [];
        foreach ( $this->engine->get_providers() as $provider ) {
            $providers[] = [
                'id'          => $provider->get_id(),
                'label'       => $provider->get_label(),
                'description' => $provider->get_description(),
                'icon'        => $provider->get_icon(),
            ];
        }

        return new \WP_REST_Response( $providers );
    }

    public function get_provider_fields( \WP_REST_Request $request ): \WP_REST_Response {
        $provider = $this->engine->get_provider( $request->get_param( 'id' ) );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        $fields  = $provider->get_fields();
        $form_id = $request->get_param( 'form_id' );

        if ( ! empty( $form_id ) ) {
            $form_label = null;
            foreach ( $provider->get_filters() as $filter ) {
                if ( 'form_id' === $filter['key'] ) {
                    foreach ( $filter['options'] as $option ) {
                        if ( (string) $option['value'] === (string) $form_id ) {
                            $form_label = $option['label'];
                            break 2;
                        }
                    }
                }
            }

            if ( $form_label ) {
                $target_group = sprintf( 'Form: %s', $form_label );
                $fields = array_values( array_filter( $fields, function ( $f ) use ( $target_group ) {
                    $group = $f['group'] ?? '';
                    return 'System' === $group || $target_group === $group;
                } ) );
            }
        }

        return new \WP_REST_Response( $fields );
    }

    public function get_provider_filters( \WP_REST_Request $request ): \WP_REST_Response {
        $provider = $this->engine->get_provider( $request->get_param( 'id' ) );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        return new \WP_REST_Response( $provider->get_filters() );
    }

    // --- Spreadsheet Handlers ---

    public function list_spreadsheets(): \WP_REST_Response {
        try {
            $cached = get_transient( 'pushrow_spreadsheet_list' );
            if ( false !== $cached ) {
                return new \WP_REST_Response( $cached );
            }

            $sheets = $this->client->list_spreadsheets();
            set_transient( 'pushrow_spreadsheet_list', $sheets, 5 * MINUTE_IN_SECONDS );

            return new \WP_REST_Response( $sheets );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    public function get_sheet_tabs( \WP_REST_Request $request ): \WP_REST_Response {
        try {
            $tabs = $this->client->get_sheet_tabs( $request->get_param( 'id' ) );
            return new \WP_REST_Response( $tabs );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    public function create_spreadsheet( \WP_REST_Request $request ): \WP_REST_Response {
        try {
            $title = sanitize_text_field( $request->get_param( 'title' ) );
            if ( empty( $title ) ) {
                return new \WP_REST_Response( [ 'message' => 'Title is required.' ], 400 );
            }

            $spreadsheet_id = $this->client->create_spreadsheet( $title );

            delete_transient( 'pushrow_spreadsheet_list' );

            return new \WP_REST_Response( [
                'success' => true,
                'id'      => $spreadsheet_id,
                'name'    => $title,
            ] );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    public function create_tab( \WP_REST_Request $request ): \WP_REST_Response {
        try {
            $spreadsheet_id = sanitize_text_field( $request->get_param( 'id' ) );
            $title          = sanitize_text_field( $request->get_param( 'title' ) );

            if ( empty( $title ) ) {
                return new \WP_REST_Response( [ 'message' => 'Tab name is required.' ], 400 );
            }

            $tab_id = $this->client->add_sheet_tab( $spreadsheet_id, $title );

            return new \WP_REST_Response( [
                'success' => true,
                'tab_id'  => $tab_id,
                'title'   => $title,
            ] );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    public function get_sheet_headers( \WP_REST_Request $request ): \WP_REST_Response {
        try {
            $spreadsheet_id = sanitize_text_field( $request->get_param( 'spreadsheet_id' ) );
            $tab            = sanitize_text_field( $request->get_param( 'tab' ) );
            $range          = $tab . '!1:1';

            $values  = $this->client->get_values( $spreadsheet_id, $range );
            $headers = ! empty( $values[0] ) ? $values[0] : [];

            return new \WP_REST_Response( [
                'headers' => $headers,
                'count'   => count( $headers ),
            ] );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    // --- Jobs CRUD ---

    public function get_jobs( \WP_REST_Request $request ): \WP_REST_Response {
        $args = [
            'direction'   => sanitize_text_field( $request->get_param( 'direction' ) ?: '' ),
            'status'      => sanitize_text_field( $request->get_param( 'status' ) ?: '' ),
            'provider_id' => sanitize_text_field( $request->get_param( 'provider_id' ) ?: '' ),
            'orderby'     => sanitize_text_field( $request->get_param( 'orderby' ) ?: 'created_at' ),
            'order'       => sanitize_text_field( $request->get_param( 'order' ) ?: 'DESC' ),
        ];

        $jobs = $this->job_repo->find_all( $args );
        $data = [];

        foreach ( $jobs as $job ) {
            $item = $job->to_array();
            $item['direction_label'] = $job->get_direction_label();
            $item['next_run']        = null;
            $data[] = $item;
        }

        return new \WP_REST_Response( $data );
    }

    public function get_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $data                    = $job->to_array();
        $data['next_run']        = null;
        $data['direction_label'] = $job->get_direction_label();

        return new \WP_REST_Response( $data );
    }

    public function create_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->build_job_from_request( $request );

        // Force Lite restrictions.
        $job->set_schedule_interval( 'none' );
        $job->set_realtime_enabled( false );
        $job->set_realtime_triggers( [] );

        $errors = $job->validate();
        if ( ! empty( $errors ) ) {
            return new \WP_REST_Response( [
                'success' => false,
                'errors'  => $errors,
            ], 400 );
        }

        $job = $this->job_repo->save( $job );

        return new \WP_REST_Response( [
            'success' => true,
            'job'     => $job->to_array(),
        ], 201 );
    }

    public function update_job( \WP_REST_Request $request ): \WP_REST_Response {
        $id  = (int) $request->get_param( 'id' );
        $job = $this->job_repo->find( $id );

        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $updated = $this->build_job_from_request( $request, $job );

        // Force Lite restrictions.
        $updated->set_schedule_interval( 'none' );
        $updated->set_realtime_enabled( false );
        $updated->set_realtime_triggers( [] );

        $errors = $updated->validate();
        if ( ! empty( $errors ) ) {
            return new \WP_REST_Response( [
                'success' => false,
                'errors'  => $errors,
            ], 400 );
        }

        $this->job_repo->save( $updated );

        return new \WP_REST_Response( [
            'success' => true,
            'job'     => $updated->to_array(),
        ] );
    }

    public function delete_job( \WP_REST_Request $request ): \WP_REST_Response {
        $id = (int) $request->get_param( 'id' );
        $this->job_repo->delete( $id );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    public function run_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $result = $this->engine->run_job( $job );
        $status = $result['success'] ? 200 : 400;

        return new \WP_REST_Response( $result, $status );
    }

    public function test_run_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $limit  = (int) ( $request->get_param( 'limit' ) ?: 10 );
        $result = $this->engine->run_job( $job, $limit );

        return new \WP_REST_Response( array_merge( $result, [ 'test_run' => true, 'limit' => $limit ] ) );
    }

    public function duplicate_job( \WP_REST_Request $request ): \WP_REST_Response {
        $copy = $this->job_repo->duplicate( (int) $request->get_param( 'id' ) );
        if ( ! $copy ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        return new \WP_REST_Response( [
            'success' => true,
            'job'     => $copy->to_array(),
        ], 201 );
    }

    public function pause_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $job->set_status( Job::STATUS_PAUSED );
        $this->job_repo->save( $job );

        return new \WP_REST_Response( [ 'success' => true, 'status' => 'paused' ] );
    }

    public function resume_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $job->set_status( Job::STATUS_ACTIVE );
        $this->job_repo->save( $job );

        return new \WP_REST_Response( [ 'success' => true, 'status' => 'active' ] );
    }

    /**
     * Build a Job object from a REST request.
     */
    private function build_job_from_request( \WP_REST_Request $request, Job $existing = null ): Job {
        $job = $existing ?: new Job();

        $params = $request->get_json_params();
        if ( empty( $params ) ) {
            $params = $request->get_params();
        }

        if ( isset( $params['name'] ) ) {
            $job->set_name( sanitize_text_field( $params['name'] ) );
        }
        if ( isset( $params['direction'] ) ) {
            $job->set_direction( sanitize_text_field( $params['direction'] ) );
        }
        if ( isset( $params['provider_id'] ) ) {
            $job->set_provider_id( sanitize_text_field( $params['provider_id'] ) );
        }
        if ( isset( $params['spreadsheet_id'] ) ) {
            $job->set_spreadsheet_id( sanitize_text_field( $params['spreadsheet_id'] ) );
        }
        if ( isset( $params['spreadsheet_name'] ) ) {
            $job->set_spreadsheet_name( sanitize_text_field( $params['spreadsheet_name'] ) );
        }
        if ( isset( $params['sheet_tab_id'] ) ) {
            $job->set_sheet_tab_id( (int) $params['sheet_tab_id'] );
        }
        if ( isset( $params['sheet_tab_name'] ) ) {
            $job->set_sheet_tab_name( sanitize_text_field( $params['sheet_tab_name'] ) );
        }
        if ( isset( $params['field_mapping'] ) ) {
            $job->set_field_mapping( is_array( $params['field_mapping'] ) ? $params['field_mapping'] : [] );
        }
        if ( isset( $params['unique_key'] ) ) {
            $job->set_unique_key( sanitize_text_field( $params['unique_key'] ) );
        }
        if ( isset( $params['sync_behavior'] ) ) {
            $job->set_sync_behavior( sanitize_text_field( $params['sync_behavior'] ) );
        }
        if ( isset( $params['chunk_size'] ) ) {
            $job->set_chunk_size( (int) $params['chunk_size'] );
        }
        if ( isset( $params['status'] ) ) {
            $job->set_status( sanitize_text_field( $params['status'] ) );
        }
        if ( isset( $params['clear_before_sync'] ) ) {
            $job->set_clear_before_sync( (bool) $params['clear_before_sync'] );
        }
        if ( isset( $params['filters'] ) ) {
            $job->set_filters( is_array( $params['filters'] ) ? $params['filters'] : [] );
        }

        return $job;
    }

    // --- Legacy Sync Handlers ---

    public function run_export( \WP_REST_Request $request ): \WP_REST_Response {
        $profile = [
            'provider_id'         => sanitize_text_field( $request->get_param( 'provider_id' ) ),
            'spreadsheet_id'      => sanitize_text_field( $request->get_param( 'spreadsheet_id' ) ),
            'sheet_title'         => sanitize_text_field( $request->get_param( 'sheet_title' ) ),
            'fields'              => $request->get_param( 'fields' ) ?: [],
            'filters'             => $request->get_param( 'filters' ) ?: [],
            'per_page'            => (int) ( $request->get_param( 'per_page' ) ?: 1000 ),
            'clear_before_export' => (bool) $request->get_param( 'clear_before_export' ),
        ];

        $result = $this->engine->export( $profile );
        return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
    }

    public function run_import( \WP_REST_Request $request ): \WP_REST_Response {
        $profile = [
            'provider_id'    => sanitize_text_field( $request->get_param( 'provider_id' ) ),
            'spreadsheet_id' => sanitize_text_field( $request->get_param( 'spreadsheet_id' ) ),
            'sheet_title'    => sanitize_text_field( $request->get_param( 'sheet_title' ) ),
            'field_map'      => $request->get_param( 'field_map' ) ?: [],
        ];

        $result = $this->engine->import( $profile );
        return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
    }

    // --- Log Handlers ---

    public function get_logs( \WP_REST_Request $request ): \WP_REST_Response {
        $limit = (int) ( $request->get_param( 'limit' ) ?: 50 );
        $type  = sanitize_text_field( $request->get_param( 'type' ) ?: '' );
        $args  = [
            'job_id'    => (int) $request->get_param( 'job_id' ),
            'status'    => sanitize_text_field( $request->get_param( 'status' ) ?: '' ),
            'date_from' => sanitize_text_field( $request->get_param( 'date_from' ) ?: '' ),
            'date_to'   => sanitize_text_field( $request->get_param( 'date_to' ) ?: '' ),
        ];

        $logs = $this->engine->logger()->get_logs( $limit, $type, $args );

        return new \WP_REST_Response( $logs );
    }

    public function clear_logs(): \WP_REST_Response {
        $this->engine->logger()->clear();
        return new \WP_REST_Response( [ 'success' => true ] );
    }

    // --- Field Mapper Handlers ---

    public function auto_map_fields( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->field_mapper ) {
            return new \WP_REST_Response( [ 'success' => false ], 400 );
        }

        $provider_id = sanitize_text_field( $request->get_param( 'provider_id' ) );
        $headers     = $request->get_param( 'headers' ) ?: [];

        $provider = $this->engine->get_provider( $provider_id );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        $mapping = $this->field_mapper->auto_map( $headers, $provider );

        return new \WP_REST_Response( [
            'success' => true,
            'mapping' => $mapping,
        ] );
    }

    public function validate_mapping( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->field_mapper ) {
            return new \WP_REST_Response( [ 'success' => false ], 400 );
        }

        $provider_id = sanitize_text_field( $request->get_param( 'provider_id' ) );
        $mapping     = $request->get_param( 'mapping' ) ?: [];
        $direction   = sanitize_text_field( $request->get_param( 'direction' ) ?: 'import' );

        $provider = $this->engine->get_provider( $provider_id );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        $result = $this->field_mapper->validate_mapping( $mapping, $provider, $direction );

        return new \WP_REST_Response( $result );
    }

    // --- Debug Report ---

    public function get_debug_report(): \WP_REST_Response {
        global $wpdb;

        $job_count = $this->job_repo->count();
        $active    = $this->job_repo->count( [ 'status' => 'active' ] );

        return new \WP_REST_Response( [
            'php_version'      => PHP_VERSION,
            'wp_version'       => get_bloginfo( 'version' ),
            'plugin_version'   => PUSHROW_VERSION,
            'is_lite'          => true,
            'is_connected'     => $this->client->is_connected(),
            'connected_email'  => $this->client->get_connected_email(),
            'total_jobs'       => $job_count,
            'active_jobs'      => $active,
            'max_jobs'         => -1,
            'db_prefix'        => $wpdb->prefix,
            'memory_limit'     => ini_get( 'memory_limit' ),
            'max_execution'    => ini_get( 'max_execution_time' ),
        ] );
    }
}
