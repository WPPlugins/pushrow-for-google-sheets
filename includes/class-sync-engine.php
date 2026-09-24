<?php
/**
 * Sync Engine.
 *
 * Holds the registered data providers, exports WordPress data to Google
 * Sheets and runs sync jobs. Directions other than WordPress → Sheet are run
 * by runners that PushRow Pro registers (see register_runner()), so this file
 * has no import code of its own.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Sync_Engine {

    /** @var Google_Sheets_Client */
    private $client;

    /** @var Providers\Data_Provider[] Registered providers keyed by ID. */
    private $providers = [];

    /** @var callable[] Job runners keyed by direction, for every direction except export. */
    private $runners = [];

    /** @var Sync_Logger */
    private $logger;

    /** @var callable|null Deferred callback that registers providers. */
    private $registrar = null;

    /** @var bool Whether the deferred registrar has run. */
    private $registered = false;

    public function __construct( Google_Sheets_Client $client ) {
        $this->client = $client;
        $this->logger = new Sync_Logger();
    }

    /**
     * Defer provider registration until something actually asks for one.
     *
     * Building every provider eagerly meant dozens of objects — several of
     * which probe the database in is_available() — were constructed on every
     * single page load, including front-end requests that never sync anything.
     *
     * @param callable $registrar Receives this engine and registers into it.
     */
    public function set_registrar( callable $registrar ): void {
        $this->registrar = $registrar;
    }

    /**
     * Run the deferred registrar exactly once.
     */
    private function ensure_registered(): void {
        if ( $this->registered ) {
            return;
        }

        // Set before invoking so a provider that reaches back into the engine
        // during registration cannot recurse.
        $this->registered = true;

        if ( is_callable( $this->registrar ) ) {
            call_user_func( $this->registrar, $this );
        }
    }

    // ─── Provider Management ─────────────────────────────────────────

    /**
     * Register a data provider.
     */
    public function register_provider( Providers\Data_Provider $provider ): void {
        if ( $provider->is_available() ) {
            $this->providers[ $provider->get_id() ] = $provider;
        }
    }

    /**
     * Get all registered providers.
     *
     * @return Providers\Data_Provider[]
     */
    public function get_providers(): array {
        $this->ensure_registered();

        return $this->providers;
    }

    /**
     * Get a specific provider by ID.
     *
     * @param string $id
     * @return Providers\Data_Provider|null
     */
    public function get_provider( string $id ): ?Providers\Data_Provider {
        $this->ensure_registered();

        return $this->providers[ $id ] ?? null;
    }

    // ─── Runners ─────────────────────────────────────────────────────

    /**
     * Register the runner for a job direction other than export.
     *
     * PushRow Pro registers its Sheet → WordPress import here. A runner gets
     * the job, its sync profile, the row limit (0 for a full run) and whether
     * cron started the run, and returns the same result array as export().
     *
     * @param string   $direction A Job::DIR_* constant.
     * @param callable $runner    function( Job $job, array $profile, int $row_limit, bool $is_cron ): array
     */
    public function register_runner( string $direction, callable $runner ): void {
        $this->runners[ $direction ] = $runner;
    }

    /**
     * Whether jobs in this direction can run on this site.
     */
    public function supports_direction( string $direction ): bool {
        return Job::DIR_WP_TO_SHEET === $direction || isset( $this->runners[ $direction ] );
    }

    // ─── Export ──────────────────────────────────────────────────────

    /**
     * Export data to a Google Sheet.
     *
     * @param array $profile Sync profile configuration.
     * @return array {
     *     @type bool   $success
     *     @type string $message
     *     @type int    $rows_exported
     *     @type string $spreadsheet_url
     * }
     */
    public function export( array $profile ): array {
        $start_time = microtime( true );

        try {
            $provider = $this->get_provider( $profile['provider_id'] );
            if ( ! $provider ) {
                throw new \Exception( sprintf( 'Provider "%s" not found.', $profile['provider_id'] ) );
            }

            if ( ! $this->client->is_connected() ) {
                throw new \Exception( 'Google Sheets is not connected. Please authenticate first.' );
            }

            // Fetch data from provider.
            $data = $provider->get_data( [
                'fields'   => $profile['fields'] ?? [],
                'per_page' => $profile['per_page'] ?? 1000,
                'page'     => 1,
                'filters'  => $profile['filters'] ?? [],
            ] );

            $spreadsheet_id = $profile['spreadsheet_id'] ?? null;
            $sheet_title    = $profile['sheet_title'] ?? $provider->get_label();

            // Create new spreadsheet if none specified.
            if ( empty( $spreadsheet_id ) ) {
                $spreadsheet_id = $this->client->create_spreadsheet(
                    sprintf( 'PushRow - %s - %s', $provider->get_label(), wp_date( 'Y-m-d' ) )
                );
            }

            // Determine the target range.
            $range = $sheet_title . '!A1';

            // Clear existing data if configured.
            if ( ! empty( $profile['clear_before_export'] ) ) {
                try {
                    $this->client->clear_values( $spreadsheet_id, $sheet_title );
                } catch ( \Exception $e ) {
                    // Sheet may not exist yet — that's OK.
                }
            }

            // Prepare data: headers + rows.
            $all_rows = array_merge( [ $data['headers'] ], $data['rows'] );

            // Write to sheet.
            $col_letter   = Google_Sheets_Client::column_letter( count( $data['headers'] ) - 1 );
            $write_range  = sprintf( '%s!A1:%s%d', $sheet_title, $col_letter, count( $all_rows ) );
            $cells_written = $this->client->update_values( $spreadsheet_id, $write_range, $all_rows );

            // Format header row.
            try {
                $tabs     = $this->client->get_sheet_tabs( $spreadsheet_id );
                $sheet_id = 0;
                foreach ( $tabs as $tab ) {
                    if ( $tab['title'] === $sheet_title ) {
                        $sheet_id = $tab['id'];
                        break;
                    }
                }
                $this->client->format_header_row( $spreadsheet_id, $sheet_id, count( $data['headers'] ) );
            } catch ( \Exception $e ) {
                // Non-critical — formatting failure shouldn't stop export.
            }

            // Handle pagination for large datasets.
            $total_rows = count( $data['rows'] );
            if ( $data['total'] > $total_rows ) {
                $page = 2;
                while ( $total_rows < $data['total'] ) {
                    $more_data = $provider->get_data( [
                        'fields'   => $profile['fields'] ?? [],
                        'per_page' => $profile['per_page'] ?? 1000,
                        'page'     => $page,
                        'filters'  => $profile['filters'] ?? [],
                    ] );

                    if ( empty( $more_data['rows'] ) ) {
                        break;
                    }

                    $append_range = $sheet_title . '!A:' . $col_letter;
                    $this->client->append_rows( $spreadsheet_id, $append_range, $more_data['rows'] );

                    $total_rows += count( $more_data['rows'] );
                    $page++;
                }
            }

            $elapsed = round( microtime( true ) - $start_time, 2 );

            // Log success.
            $this->logger->log( [
                'type'           => 'export',
                'job_id'         => $profile['job_id'] ?? 0,
                'provider_id'    => $profile['provider_id'],
                'spreadsheet_id' => $spreadsheet_id,
                'rows'           => $total_rows,
                'status'         => 'success',
                'duration'       => $elapsed,
                'message'        => sprintf(
                    'Export completed: %d rows from "%s" to sheet "%s" in %ss.',
                    $total_rows,
                    $provider->get_label(),
                    $sheet_title,
                    $elapsed
                ),
            ] );

            return [
                'success'         => true,
                'message'         => sprintf( 'Successfully exported %d rows in %ss.', $total_rows, $elapsed ),
                'rows_exported'   => $total_rows,
                'spreadsheet_id'  => $spreadsheet_id,
                'spreadsheet_url' => sprintf( 'https://docs.google.com/spreadsheets/d/%s', $spreadsheet_id ),
            ];

        } catch ( \Exception $e ) {
            $error_context = sprintf(
                'Export failed for provider "%s" (job #%d). Spreadsheet: %s, Sheet: "%s". Error: %s',
                $profile['provider_id'] ?? 'unknown',
                $profile['job_id'] ?? 0,
                $profile['spreadsheet_id'] ?? 'none',
                $profile['sheet_title'] ?? 'N/A',
                $e->getMessage()
            );

            $this->logger->log( [
                'type'           => 'export',
                'job_id'         => $profile['job_id'] ?? 0,
                'provider_id'    => $profile['provider_id'] ?? 'unknown',
                'spreadsheet_id' => $profile['spreadsheet_id'] ?? '',
                'status'         => 'error',
                'message'        => $error_context,
            ] );

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    // ─── Job-based Sync ────────────────────────────────────────────

    /**
     * Run a sync job: export() for WordPress → Sheet, the registered runner
     * for any other direction.
     *
     * @param Job  $job
     * @param int  $row_limit 0 = no limit (full sync), >0 = test run with N rows.
     * @param bool $is_cron   Whether a scheduled event started the run.
     * @return array
     */
    public function run_job( Job $job, int $row_limit = 0, bool $is_cron = false ): array {
        $profile = $job->to_sync_profile();

        if ( $row_limit > 0 ) {
            $profile['per_page'] = $row_limit;
            $profile['test_run'] = true;
        }

        if ( $job->is_export() ) {
            $result = $this->export( $profile );
        } elseif ( isset( $this->runners[ $job->get_direction() ] ) ) {
            $result = call_user_func( $this->runners[ $job->get_direction() ], $job, $profile, $row_limit, $is_cron );
        } else {
            $result = [
                'success' => false,
                'message' => __( 'This job imports from Google Sheets into WordPress, which needs PushRow Pro.', 'pushrow-for-google-sheets' ),
            ];
        }

        // Update job's last run info.
        if ( $job->get_id() > 0 ) {
            $repo = new Job_Repository();
            $repo->update_last_run(
                $job->get_id(),
                $result['success'] ? 'success' : 'error',
                $result['message'] ?? '',
                $result['rows_exported'] ?? $result['rows_imported'] ?? 0
            );
        }

        return $result;
    }

    /**
     * Get the Google Sheets client.
     */
    public function client(): Google_Sheets_Client {
        return $this->client;
    }

    /**
     * Get the logger instance.
     */
    public function logger(): Sync_Logger {
        return $this->logger;
    }
}
