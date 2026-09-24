<?php
/**
 * REST API Controller for the free plugin's routes.
 *
 * Covers the Google connection, data providers, spreadsheets, jobs, logs and
 * field mapping. PushRow Pro registers its own routes (import targets,
 * schedules, bulk runs, Sheet push) on the same namespace, and extends job
 * saving and job responses through the pushrow_pro_rest_* hooks below.
 *
 * @package PushRowPro\Admin
 */

namespace PushRowPro\Admin;

use PushRowPro\Edition;
use PushRowPro\Field_Mapper;
use PushRowPro\Google_Sheets_Client;
use PushRowPro\Job;
use PushRowPro\Job_Repository;
use PushRowPro\Providers\Posts_Provider;
use PushRowPro\Sync_Engine;

defined( 'ABSPATH' ) || exit;

class Rest_API {

    const NAMESPACE = 'pushrow/v1';

    /** Upper bound on rows returned by the logs endpoint. */
    const MAX_LOG_LIMIT = 500;

    /** Upper bound on rows processed by a test run. */
    const MAX_TEST_ROWS = 100;

    private $client;
    private $engine;
    private $field_mapper;
    private $job_repo;

    public function __construct(
        Google_Sheets_Client $client,
        Sync_Engine $engine,
        Field_Mapper $field_mapper = null,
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

    public static function admin_permission(): bool {
        return current_user_can( 'manage_options' );
    }

    /**
     * Recursively sanitize an arbitrary array of scalars from a request.
     *
     * Job configuration arrives as nested arrays (field mappings, filters,
     * target settings) that are persisted and later fed into queries and the
     * admin UI, so every leaf is normalised rather than trusted as-is.
     *
     * @param mixed $value
     * @param int   $depth Guard against deeply nested payloads.
     * @return mixed
     */
    public static function sanitize_deep( $value, int $depth = 0 ) {
        if ( $depth > 5 ) {
            return '';
        }

        if ( is_array( $value ) ) {
            $clean = [];
            foreach ( $value as $key => $item ) {
                $clean_key           = is_int( $key ) ? $key : sanitize_text_field( (string) $key );
                $clean[ $clean_key ] = self::sanitize_deep( $item, $depth + 1 );
            }
            return $clean;
        }

        if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
            return $value;
        }

        if ( null === $value ) {
            return '';
        }

        if ( ! is_scalar( $value ) ) {
            return '';
        }

        return sanitize_textarea_field( (string) $value );
    }

    /**
     * Sanitize an array parameter from the request.
     *
     * @param \WP_REST_Request $request
     * @param string           $key
     * @return array
     */
    public static function array_param( \WP_REST_Request $request, string $key ): array {
        $value = $request->get_param( $key );

        return is_array( $value ) ? self::sanitize_deep( $value ) : [];
    }

    public function register_routes(): void {
        // ── Auth ──
        register_rest_route( self::NAMESPACE, '/auth/status', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_auth_status' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/credentials', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'save_credentials' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/url', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_auth_url' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/callback', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'handle_auth_callback' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( self::NAMESPACE, '/auth/disconnect', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'disconnect' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/auth/account', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_account_info' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Providers ──
        register_rest_route( self::NAMESPACE, '/providers', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_providers' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/providers/(?P<id>[a-z_]+)/fields', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_provider_fields' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/providers/(?P<id>[a-z_]+)/filters', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_provider_filters' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Spreadsheets ──
        register_rest_route( self::NAMESPACE, '/spreadsheets', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'list_spreadsheets' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/(?P<id>[a-zA-Z0-9_-]+)/tabs', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_sheet_tabs' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/sheets/(?P<spreadsheet_id>[a-zA-Z0-9_-]+)/headers/(?P<tab>[^/]+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_sheet_headers' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/create', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'create_spreadsheet' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/spreadsheets/(?P<id>[a-zA-Z0-9_-]+)/tabs', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'create_tab' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Jobs CRUD ──
        register_rest_route( self::NAMESPACE, '/jobs', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_jobs' ],
                'permission_callback' => [ self::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create_job' ],
                'permission_callback' => [ self::class, 'admin_permission' ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_job' ],
                'permission_callback' => [ self::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'PUT,PATCH',
                'callback'            => [ $this, 'update_job' ],
                'permission_callback' => [ self::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete_job' ],
                'permission_callback' => [ self::class, 'admin_permission' ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/run', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'run_job' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/test-run', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'test_run_job' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/duplicate', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'duplicate_job' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/pause', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'pause_job' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/jobs/(?P<id>\d+)/resume', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'resume_job' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Legacy Sync (keep for backward compat) ──
        register_rest_route( self::NAMESPACE, '/export', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'run_export' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Logs ──
        register_rest_route( self::NAMESPACE, '/logs', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_logs' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
            'args'                => [
                'limit' => [
                    'type'              => 'integer',
                    'default'           => 50,
                    'minimum'           => 1,
                    'maximum'           => self::MAX_LOG_LIMIT,
                    'sanitize_callback' => 'absint',
                ],
                'job_id' => [
                    'type'              => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'status' => [
                    'type' => 'string',
                    'enum' => [ '', 'success', 'error', 'partial', 'cancelled' ],
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/logs/clear', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'clear_logs' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Field Mapper ──
        register_rest_route( self::NAMESPACE, '/field-mapper/auto-map', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'auto_map_fields' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        register_rest_route( self::NAMESPACE, '/field-mapper/validate', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'validate_mapping' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );

        // ── Debug ──
        register_rest_route( self::NAMESPACE, '/debug-report', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_debug_report' ],
            'permission_callback' => [ self::class, 'admin_permission' ],
        ] );
    }

    // ─── Auth Handlers ───────────────────────────────────────────────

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

        // If secret is empty, keep the existing one (allows updating just the client ID).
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
        $code  = $request->get_param( 'code' );
        $state = (string) $request->get_param( 'state' );

        // This endpoint is public by necessity — Google redirects the browser
        // here without our REST nonce. The single-use `state` token issued in
        // get_auth_url() is what authenticates the callback, so it is checked
        // before the code is exchanged for tokens.
        if ( ! $this->client->verify_oauth_state( $state ) ) {
            wp_safe_redirect( admin_url(
                'admin.php?page=pushrow-pro&auth=error&message=' . rawurlencode(
                    __( 'Authorization could not be verified. Please start the connection again from Settings.', 'pushrow-for-google-sheets' )
                )
            ) );
            exit;
        }

        if ( empty( $code ) ) {
            $error = $request->get_param( 'error' );
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-pro&auth=error&message=' . rawurlencode( $error ?: 'Unknown error' ) ) );
            exit;
        }

        try {
            $this->client->handle_auth_callback( $code );
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-pro&auth=success' ) );
        } catch ( \Exception $e ) {
            wp_safe_redirect( admin_url( 'admin.php?page=pushrow-pro&auth=error&message=' . rawurlencode( $e->getMessage() ) ) );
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

    // ─── Provider Handlers ───────────────────────────────────────────

    public function get_providers(): \WP_REST_Response {
        $providers = [];
        foreach ( $this->engine->get_providers() as $provider ) {
            $entry = [
                'id'          => $provider->get_id(),
                'label'       => $provider->get_label(),
                'description' => $provider->get_description(),
                'icon'        => $provider->get_icon(),
            ];

            // For posts provider, include available post types so the UI can show
            // individual cards for Posts, Pages and, in Pro, custom post types.
            if ( 'posts' === $provider->get_id() ) {
                $pt_list = [];
                foreach ( Posts_Provider::allowed_post_types() as $name ) {
                    $pt = get_post_type_object( $name );
                    // Skip attachment and product (handled by WC Products provider).
                    if ( ! $pt || in_array( $pt->name, [ 'attachment', 'product' ], true ) ) {
                        continue;
                    }
                    $icon = 'dashicons-admin-post';
                    if ( 'page' === $pt->name ) {
                        $icon = 'dashicons-admin-page';
                    } elseif ( ! in_array( $pt->name, [ 'post', 'page' ], true ) ) {
                        $menu_icon = $pt->menu_icon;
                        $icon      = ( $menu_icon && strpos( $menu_icon, 'dashicons-' ) === 0 )
                            ? $menu_icon
                            : 'dashicons-admin-generic';
                    }
                    $pt_list[] = [
                        'value'       => $pt->name,
                        'label'       => $pt->label,
                        'icon'        => $icon,
                        'description' => $pt->description ?: sprintf(
                            __( 'Sync %s with Google Sheets.', 'pushrow-for-google-sheets' ),
                            $pt->label
                        ),
                    ];
                }
                $entry['post_types'] = $pt_list;
            }

            $providers[] = $entry;
        }
        return new \WP_REST_Response( $providers );
    }

    public function get_provider_fields( \WP_REST_Request $request ): \WP_REST_Response {
        $provider = $this->engine->get_provider( $request->get_param( 'id' ) );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        /**
         * Short-circuits the field list for a provider whose fields depend on
         * the request, such as a database table's columns in PushRow Pro.
         *
         * @param array|null                  $fields   Null to use the provider's fields.
         * @param \PushRowPro\Providers\Data_Provider $provider
         * @param \WP_REST_Request            $request
         */
        $custom = apply_filters( 'pushrow_pro_rest_provider_fields', null, $provider, $request );
        if ( is_array( $custom ) ) {
            return new \WP_REST_Response( $custom );
        }

        $fields  = $provider->get_fields();
        $form_id = $request->get_param( 'form_id' );

        if ( ! empty( $form_id ) ) {
            // Resolve form name from the provider's filter options.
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

    // ─── Spreadsheet Handlers ────────────────────────────────────────

    public function list_spreadsheets(): \WP_REST_Response {
        try {
            // Check transient cache first.
            $cached = get_transient( 'pushrow_pro_spreadsheet_list' );
            if ( false !== $cached ) {
                return new \WP_REST_Response( $cached );
            }

            $sheets = $this->client->list_spreadsheets();
            set_transient( 'pushrow_pro_spreadsheet_list', $sheets, 5 * MINUTE_IN_SECONDS );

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

            // Clear cache so the new spreadsheet shows in the list.
            delete_transient( 'pushrow_pro_spreadsheet_list' );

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

            $values = $this->client->get_values( $spreadsheet_id, $range );
            $headers = ! empty( $values[0] ) ? $values[0] : [];

            return new \WP_REST_Response( [
                'headers' => $headers,
                'count'   => count( $headers ),
            ] );
        } catch ( \Exception $e ) {
            return new \WP_REST_Response( [ 'message' => $e->getMessage() ], 400 );
        }
    }

    // ─── Jobs CRUD ───────────────────────────────────────────────────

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
            $data[] = $this->job_data( $job );
        }

        return new \WP_REST_Response( $data );
    }

    public function get_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        return new \WP_REST_Response( $this->job_data( $job ) );
    }

    /**
     * A job as the admin app receives it.
     */
    private function job_data( Job $job ): array {
        $data                    = $job->to_array();
        $data['direction_label'] = $job->get_direction_label();
        $data['next_run']        = null;

        /**
         * Filters a job's REST data. PushRow Pro fills in the next scheduled run.
         *
         * @param array $data
         * @param Job   $job
         */
        return (array) apply_filters( 'pushrow_pro_rest_job', $data, $job );
    }

    public function create_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->build_job_from_request( $request );

        $errors = $this->validate_job( $job, true );
        if ( ! empty( $errors ) ) {
            return new \WP_REST_Response( [
                'success' => false,
                'errors'  => $errors,
            ], 400 );
        }

        $job = $this->job_repo->save( $job );

        /** This action is documented in includes/admin/class-rest-api.php */
        do_action( 'pushrow_pro_job_saved', $job, 'create' );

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

        $direction = $job->get_direction();
        $updated   = $this->build_job_from_request( $request, $job );

        $errors = $this->validate_job( $updated, $updated->get_direction() !== $direction );
        if ( ! empty( $errors ) ) {
            return new \WP_REST_Response( [
                'success' => false,
                'errors'  => $errors,
            ], 400 );
        }

        $this->job_repo->save( $updated );

        /** This action is documented in includes/admin/class-rest-api.php */
        do_action( 'pushrow_pro_job_saved', $updated, 'update' );

        return new \WP_REST_Response( [
            'success' => true,
            'job'     => $updated->to_array(),
        ] );
    }

    public function delete_job( \WP_REST_Request $request ): \WP_REST_Response {
        $id = (int) $request->get_param( 'id' );

        $this->job_repo->delete( $id );

        /**
         * Fires after a job is deleted. PushRow Pro removes its schedule here.
         *
         * @param int $id Job ID.
         */
        do_action( 'pushrow_pro_job_deleted', $id );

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

        // A "test run" must stay small — it is not an alternate full-sync path.
        $limit  = min( self::MAX_TEST_ROWS, max( 1, (int) ( $request->get_param( 'limit' ) ?: 10 ) ) );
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

        /** This action is documented in includes/admin/class-rest-api.php */
        do_action( 'pushrow_pro_job_saved', $job, 'pause' );

        return new \WP_REST_Response( [ 'success' => true, 'status' => 'paused' ] );
    }

    public function resume_job( \WP_REST_Request $request ): \WP_REST_Response {
        $job = $this->job_repo->find( (int) $request->get_param( 'id' ) );
        if ( ! $job ) {
            return new \WP_REST_Response( [ 'message' => 'Job not found.' ], 404 );
        }

        $job->set_status( Job::STATUS_ACTIVE );
        $this->job_repo->save( $job );

        /**
         * Fires after a job is created, updated, paused or resumed. PushRow Pro
         * keeps the job's schedule in step here.
         *
         * @param Job    $job
         * @param string $context create, update, pause or resume.
         */
        do_action( 'pushrow_pro_job_saved', $job, 'resume' );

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
            $job->set_field_mapping( is_array( $params['field_mapping'] ) ? self::sanitize_deep( $params['field_mapping'] ) : [] );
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
            $job->set_filters( is_array( $params['filters'] ) ? self::sanitize_deep( $params['filters'] ) : [] );
        }

        /**
         * Fires after the core fields are read from a job request, so an
         * extension can read its own. PushRow Pro reads the schedule, real-time,
         * import target and webhook fields here.
         *
         * @param Job   $job    The job being built (new, or the stored job being updated).
         * @param array $params The request's parameters.
         */
        do_action( 'pushrow_pro_rest_build_job', $job, $params );

        return $job;
    }

    /**
     * Validate a job before it is saved.
     *
     * @param Job  $job
     * @param bool $check_direction Also confirm this site can run the job's
     *                              direction: for new jobs and changed directions.
     * @return string[] Error messages.
     */
    private function validate_job( Job $job, bool $check_direction ): array {
        $direction = $job->get_direction();

        // A known direction this site can't run gets that answer, not field errors.
        if ( $check_direction && Job::DIR_SHEET_TO_WP === $direction && ! $this->engine->supports_direction( $direction ) ) {
            return [ __( 'Importing from Google Sheets into WordPress needs PushRow Pro.', 'pushrow-for-google-sheets' ) ];
        }

        return $job->validate();
    }

    // ─── Legacy Sync Handlers ────────────────────────────────────────

    public function run_export( \WP_REST_Request $request ): \WP_REST_Response {
        $profile = [
            'provider_id'         => sanitize_text_field( $request->get_param( 'provider_id' ) ),
            'spreadsheet_id'      => sanitize_text_field( $request->get_param( 'spreadsheet_id' ) ),
            'sheet_title'         => sanitize_text_field( $request->get_param( 'sheet_title' ) ),
            'fields'              => self::array_param( $request, 'fields' ),
            'filters'             => self::array_param( $request, 'filters' ),
            'per_page'            => min( 5000, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 1000 ) ) ),
            'clear_before_export' => (bool) $request->get_param( 'clear_before_export' ),
        ];

        $result = $this->engine->export( $profile );
        return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
    }

    // ─── Log Handlers ────────────────────────────────────────────────

    public function get_logs( \WP_REST_Request $request ): \WP_REST_Response {
        // Clamped so a hand-crafted request cannot ask for the whole table.
        $limit = min( self::MAX_LOG_LIMIT, max( 1, (int) ( $request->get_param( 'limit' ) ?: 50 ) ) );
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

    // ─── Field Mapper Handlers ───────────────────────────────────────

    public function auto_map_fields( \WP_REST_Request $request ): \WP_REST_Response {
        if ( ! $this->field_mapper ) {
            return new \WP_REST_Response( [ 'success' => false ], 400 );
        }

        $provider_id = sanitize_text_field( $request->get_param( 'provider_id' ) );
        $headers     = self::array_param( $request, 'headers' );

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
        $mapping     = self::array_param( $request, 'mapping' );
        $direction   = sanitize_text_field( $request->get_param( 'direction' ) ?: 'import' );

        $provider = $this->engine->get_provider( $provider_id );
        if ( ! $provider ) {
            return new \WP_REST_Response( [ 'message' => 'Provider not found.' ], 404 );
        }

        $result = $this->field_mapper->validate_mapping( $mapping, $provider, $direction );

        return new \WP_REST_Response( $result );
    }

    // ─── Debug Report ────────────────────────────────────────────────

    public function get_debug_report(): \WP_REST_Response {
        global $wpdb;

        $job_count = $this->job_repo->count();
        $active    = $this->job_repo->count( [ 'status' => 'active' ] );

        return new \WP_REST_Response( [
            'php_version'      => PHP_VERSION,
            'wp_version'       => get_bloginfo( 'version' ),
            'plugin_version'   => PUSHROW_PRO_VERSION,
            'edition'          => Edition::name(),
            'is_connected'     => $this->client->is_connected(),
            'connected_email'  => $this->client->get_connected_email(),
            'total_jobs'       => $job_count,
            'active_jobs'      => $active,
            'db_prefix'        => $wpdb->prefix,
            'memory_limit'     => ini_get( 'memory_limit' ),
            'max_execution'    => ini_get( 'max_execution_time' ),
            'action_scheduler' => function_exists( 'as_schedule_recurring_action' ),
            'woocommerce'      => class_exists( 'WooCommerce' ),
            'acf'              => class_exists( 'ACF' ),
        ] );
    }
}
