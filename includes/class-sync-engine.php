<?php
/**
 * Sync Engine.
 *
 * Orchestrates all sync operations: manual export, import from sheets,
 * and manages sync profiles.
 *
 * @package Pushrow
 */

namespace Pushrow;

defined( 'ABSPATH' ) || exit;

class Sync_Engine {

    /** @var Google_Sheets_Client */
    private $client;

    /** @var Providers\Data_Provider[] Registered providers keyed by ID. */
    private $providers = [];

    /** @var Sync_Logger */
    private $logger;

    public function __construct( Google_Sheets_Client $client ) {
        $this->client = $client;
        $this->logger = new Sync_Logger();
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
        return $this->providers;
    }

    /**
     * Get a specific provider by ID.
     *
     * @param string $id
     * @return Providers\Data_Provider|null
     */
    public function get_provider( string $id ): ?Providers\Data_Provider {
        return $this->providers[ $id ] ?? null;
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
                    sprintf( 'Pushrow - %s - %s', $provider->get_label(), wp_date( 'Y-m-d' ) )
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

    // ─── Import ──────────────────────────────────────────────────────

    /**
     * Import data from a Google Sheet.
     *
     * @param array $profile Sync profile configuration.
     * @return array
     */
    public function import( array $profile ): array {
        $start_time = microtime( true );

        try {
            $provider = $this->get_provider( $profile['provider_id'] );
            if ( ! $provider ) {
                throw new \Exception( sprintf( 'Provider "%s" not found.', $profile['provider_id'] ) );
            }

            if ( ! $this->client->is_connected() ) {
                throw new \Exception( 'Google Sheets is not connected.' );
            }

            $spreadsheet_id = $profile['spreadsheet_id'];
            $sheet_title    = $profile['sheet_title'] ?? 'Sheet1';

            // Read all data from sheet.
            $values = $this->client->get_all_values( $spreadsheet_id, $sheet_title );

            if ( empty( $values ) || count( $values ) < 2 ) {
                throw new \Exception( 'Sheet is empty or has no data rows.' );
            }

            // First row = headers.
            $headers   = array_shift( $values );
            $field_map = $profile['field_map'] ?? $this->auto_map_fields( $headers, $provider );

            $imported = 0;
            $errors   = 0;

            foreach ( $values as $row ) {
                // Build associative array from row.
                $row_data = [];
                foreach ( $field_map as $col_index => $field_key ) {
                    if ( ! empty( $field_key ) && isset( $row[ $col_index ] ) ) {
                        $row_data[ $field_key ] = $row[ $col_index ];
                    }
                }

                if ( empty( $row_data ) ) {
                    continue;
                }

                $result = $provider->import_item( $row_data, $field_map );
                if ( $result ) {
                    $imported++;
                } else {
                    $errors++;
                }
            }

            $elapsed = round( microtime( true ) - $start_time, 2 );

            $this->logger->log( [
                'type'           => 'import',
                'job_id'         => $profile['job_id'] ?? 0,
                'provider_id'    => $profile['provider_id'],
                'spreadsheet_id' => $spreadsheet_id,
                'rows'           => $imported,
                'errors'         => $errors,
                'status'         => 'success',
                'duration'       => $elapsed,
                'message'        => sprintf(
                    'Import completed: %d items imported (%d errors) from sheet "%s" into "%s" in %ss.',
                    $imported,
                    $errors,
                    $sheet_title,
                    $provider->get_label(),
                    $elapsed
                ),
            ] );

            return [
                'success'       => true,
                'message'       => sprintf( 'Imported %d items (%d errors) in %ss.', $imported, $errors, $elapsed ),
                'rows_imported' => $imported,
                'errors'        => $errors,
            ];

        } catch ( \Exception $e ) {
            $error_context = sprintf(
                'Import failed for provider "%s" (job #%d). Spreadsheet: %s, Sheet: "%s". Error: %s',
                $profile['provider_id'] ?? 'unknown',
                $profile['job_id'] ?? 0,
                $profile['spreadsheet_id'] ?? 'none',
                $profile['sheet_title'] ?? 'N/A',
                $e->getMessage()
            );

            $this->logger->log( [
                'type'           => 'import',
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
     * Run a sync job. Routes to export() or import() based on direction.
     *
     * @param Job  $job
     * @param int  $row_limit  0 = no limit (full sync), >0 = test run with N rows.
     * @return array
     */
    public function run_job( Job $job, int $row_limit = 0 ): array {
        $profile = $job->to_sync_profile();

        if ( $row_limit > 0 ) {
            $profile['per_page'] = $row_limit;
            $profile['test_run'] = true;
        }

        if ( $job->is_export() ) {
            $result = $this->export( $profile );
        } else {
            $result = $this->import( $profile );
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

    // ─── Utility ─────────────────────────────────────────────────────

    /**
     * Auto-map sheet column headers to provider field keys.
     */
    private function auto_map_fields( array $headers, Providers\Data_Provider $provider ): array {
        $provider_fields = $provider->get_fields();
        $map             = [];

        foreach ( $headers as $index => $header ) {
            $header_lower = strtolower( trim( $header ) );
            $matched      = false;

            foreach ( $provider_fields as $field ) {
                if (
                    strtolower( $field['label'] ) === $header_lower ||
                    strtolower( $field['key'] ) === $header_lower
                ) {
                    $map[ $index ] = $field['key'];
                    $matched       = true;
                    break;
                }
            }

            if ( ! $matched ) {
                $map[ $index ] = '';
            }
        }

        return $map;
    }

    /**
     * Get the logger instance.
     */
    public function logger(): Sync_Logger {
        return $this->logger;
    }
}
