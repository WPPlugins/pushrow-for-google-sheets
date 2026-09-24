<?php
/**
 * Job Model.
 *
 * Value object representing a single sync job. Provides typed access
 * to all job properties, validation, and serialization helpers.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Job {

    /** Direction constants. */
    const DIR_WP_TO_SHEET = 'wp_to_sheet';
    const DIR_SHEET_TO_WP = 'sheet_to_wp';

    /** Sync behavior constants. */
    const BEHAVIOR_CREATE_ONLY  = 'create_only';
    const BEHAVIOR_UPDATE_ONLY  = 'update_only';
    const BEHAVIOR_CREATE_UPDATE = 'create_update';

    /** Status constants. */
    const STATUS_ACTIVE = 'active';
    const STATUS_PAUSED = 'paused';
    const STATUS_DRAFT  = 'draft';

    /** @var int */
    private $id = 0;

    /** @var string */
    private $name = '';

    /** @var string wp_to_sheet|sheet_to_wp */
    private $direction = self::DIR_WP_TO_SHEET;

    /** @var string */
    private $provider_id = '';

    /** @var string */
    private $spreadsheet_id = '';

    /** @var string */
    private $spreadsheet_name = '';

    /** @var int */
    private $sheet_tab_id = 0;

    /** @var string */
    private $sheet_tab_name = 'Sheet1';

    /** @var array JSON-decoded mapping: [ { wp_field, sheet_column } ] */
    private $field_mapping = [];

    /** @var string Field key used as unique identifier for update-vs-create. */
    private $unique_key = '';

    /** @var string create_only|update_only|create_update */
    private $sync_behavior = self::BEHAVIOR_CREATE_UPDATE;

    /** @var string */
    private $schedule_interval = 'none';

    /** @var int */
    private $chunk_size = 100;

    /** @var string active|paused|draft */
    private $status = self::STATUS_ACTIVE;

    /** @var bool */
    private $clear_before_sync = false;

    /** @var bool Whether real-time sync is enabled for this job. */
    private $realtime_enabled = false;

    /** @var array Trigger types enabled for real-time sync (e.g., ['create', 'update', 'delete']). */
    private $realtime_triggers = [];

    /** @var string Target ID for Sheet→WP imports (e.g., 'wp_posts', 'wp_users', 'db_table'). */
    private $target_id = '';

    /** @var array Target-specific settings (e.g., default_post_type, default_role). */
    private $target_settings = [];

    /** @var string Secret key for Mode 3 webhook authentication. */
    private $webhook_secret = '';

    /** @var array Key-value filter pairs (e.g., form_id, date_from, date_to). */
    private $filters = [];

    /** @var string|null */
    private $last_run_at = null;

    /** @var string */
    private $last_run_status = '';

    /** @var string */
    private $last_run_message = '';

    /** @var int */
    private $rows_synced = 0;

    /** @var string */
    private $created_at = '';

    /** @var string */
    private $updated_at = '';

    /**
     * Create a Job instance from a database row (associative array).
     *
     * @param array|object $row
     * @return self
     */
    public static function from_row( $row ): self {
        $row = (array) $row;
        $job = new self();

        $job->id                = (int) ( $row['id'] ?? 0 );
        $job->name              = $row['name'] ?? '';
        $job->direction         = $row['direction'] ?? self::DIR_WP_TO_SHEET;
        $job->provider_id       = $row['provider_id'] ?? '';
        $job->spreadsheet_id    = $row['spreadsheet_id'] ?? '';
        $job->spreadsheet_name  = $row['spreadsheet_name'] ?? '';
        $job->sheet_tab_id      = (int) ( $row['sheet_tab_id'] ?? 0 );
        $job->sheet_tab_name    = $row['sheet_tab_name'] ?? 'Sheet1';
        $job->unique_key        = $row['unique_key'] ?? '';
        $job->sync_behavior     = $row['sync_behavior'] ?? self::BEHAVIOR_CREATE_UPDATE;
        $job->schedule_interval = $row['schedule_interval'] ?? 'none';
        $job->chunk_size        = (int) ( $row['chunk_size'] ?? 100 );
        $job->status            = $row['status'] ?? self::STATUS_ACTIVE;
        $job->clear_before_sync = (bool) ( $row['clear_before_sync'] ?? false );
        $job->realtime_enabled  = (bool) ( $row['realtime_enabled'] ?? false );
        $job->target_id         = $row['target_id'] ?? '';
        $job->webhook_secret    = $row['webhook_secret'] ?? '';
        $job->last_run_at       = $row['last_run_at'] ?? null;
        $job->last_run_status   = $row['last_run_status'] ?? '';
        $job->last_run_message  = $row['last_run_message'] ?? '';
        $job->rows_synced       = (int) ( $row['rows_synced'] ?? 0 );
        $job->created_at        = $row['created_at'] ?? '';
        $job->updated_at        = $row['updated_at'] ?? '';

        // Decode field_mapping from JSON string.
        $mapping = $row['field_mapping'] ?? '[]';
        if ( is_string( $mapping ) ) {
            $job->field_mapping = json_decode( $mapping, true ) ?: [];
        } else {
            $job->field_mapping = is_array( $mapping ) ? $mapping : [];
        }

        // Decode filters from JSON string.
        $filters = $row['filters'] ?? '{}';
        if ( is_string( $filters ) ) {
            $job->filters = json_decode( $filters, true ) ?: [];
        } else {
            $job->filters = is_array( $filters ) ? $filters : [];
        }

        // Decode realtime_triggers from JSON string.
        $triggers = $row['realtime_triggers'] ?? '[]';
        if ( is_string( $triggers ) ) {
            $job->realtime_triggers = json_decode( $triggers, true ) ?: [];
        } else {
            $job->realtime_triggers = is_array( $triggers ) ? $triggers : [];
        }

        // Decode target_settings from JSON string.
        $target_settings = $row['target_settings'] ?? '{}';
        if ( is_string( $target_settings ) ) {
            $job->target_settings = json_decode( $target_settings, true ) ?: [];
        } else {
            $job->target_settings = is_array( $target_settings ) ? $target_settings : [];
        }

        return $job;
    }

    /**
     * Convert the job to an associative array (for DB insertion or REST response).
     *
     * @return array
     */
    public function to_array(): array {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'direction'         => $this->direction,
            'provider_id'       => $this->provider_id,
            'spreadsheet_id'    => $this->spreadsheet_id,
            'spreadsheet_name'  => $this->spreadsheet_name,
            'sheet_tab_id'      => $this->sheet_tab_id,
            'sheet_tab_name'    => $this->sheet_tab_name,
            'field_mapping'     => $this->field_mapping,
            'unique_key'        => $this->unique_key,
            'sync_behavior'     => $this->sync_behavior,
            'schedule_interval' => $this->schedule_interval,
            'chunk_size'        => $this->chunk_size,
            'status'            => $this->status,
            'clear_before_sync'  => $this->clear_before_sync,
            'realtime_enabled'   => $this->realtime_enabled,
            'realtime_triggers'  => $this->realtime_triggers,
            'target_id'          => $this->target_id,
            'target_settings'    => $this->target_settings,
            'webhook_secret'     => $this->webhook_secret,
            'filters'            => $this->filters,
            'last_run_at'       => $this->last_run_at,
            'last_run_status'   => $this->last_run_status,
            'last_run_message'  => $this->last_run_message,
            'rows_synced'       => $this->rows_synced,
            'created_at'        => $this->created_at,
            'updated_at'        => $this->updated_at,
        ];
    }

    /**
     * Validate the job data. Returns an array of error messages (empty = valid).
     *
     * @return string[]
     */
    public function validate(): array {
        $errors = [];

        if ( empty( $this->name ) ) {
            $errors[] = __( 'Job name is required.', 'pushrow-for-google-sheets' );
        }

        if ( ! in_array( $this->direction, [ self::DIR_WP_TO_SHEET, self::DIR_SHEET_TO_WP ], true ) ) {
            $errors[] = __( 'Invalid sync direction.', 'pushrow-for-google-sheets' );
        }

        if ( empty( $this->provider_id ) && empty( $this->target_id ) ) {
            $errors[] = __( 'Data type (provider or import target) is required.', 'pushrow-for-google-sheets' );
        }

        if ( ! in_array( $this->status, [ self::STATUS_ACTIVE, self::STATUS_PAUSED, self::STATUS_DRAFT ], true ) ) {
            $errors[] = __( 'Invalid job status.', 'pushrow-for-google-sheets' );
        }

        if ( ! in_array( $this->sync_behavior, [ self::BEHAVIOR_CREATE_ONLY, self::BEHAVIOR_UPDATE_ONLY, self::BEHAVIOR_CREATE_UPDATE ], true ) ) {
            $errors[] = __( 'Invalid sync behavior.', 'pushrow-for-google-sheets' );
        }

        return $errors;
    }

    // ─── Convenience Methods ────────────────────────────────────────

    public function is_export(): bool {
        return self::DIR_WP_TO_SHEET === $this->direction;
    }

    public function is_import(): bool {
        return self::DIR_SHEET_TO_WP === $this->direction;
    }

    public function is_active(): bool {
        return self::STATUS_ACTIVE === $this->status;
    }

    public function is_paused(): bool {
        return self::STATUS_PAUSED === $this->status;
    }

    public function is_draft(): bool {
        return self::STATUS_DRAFT === $this->status;
    }

    public function has_schedule(): bool {
        return ! empty( $this->schedule_interval ) && 'none' !== $this->schedule_interval;
    }

    /**
     * Build a profile-compatible array for the sync engine.
     *
     * @return array
     */
    public function to_sync_profile(): array {
        return [
            'job_id'              => $this->id,
            'provider_id'         => $this->provider_id,
            'target_id'           => $this->target_id,
            'target_settings'     => $this->target_settings,
            'spreadsheet_id'      => $this->spreadsheet_id,
            'sheet_title'         => $this->sheet_tab_name,
            'fields'              => $this->get_wp_fields(),
            'field_map'           => $this->get_column_index_map(),
            'unique_key'          => $this->unique_key,
            'sync_behavior'       => $this->sync_behavior,
            'per_page'            => $this->chunk_size,
            'clear_before_export' => $this->clear_before_sync,
            'realtime_enabled'    => $this->realtime_enabled,
            'realtime_triggers'   => $this->realtime_triggers,
            'webhook_secret'      => $this->webhook_secret,
            'filters'             => $this->filters,
        ];
    }

    /**
     * Extract WP field keys from the mapping.
     *
     * @return string[]
     */
    public function get_wp_fields(): array {
        return array_filter( array_map( function ( $m ) {
            return $m['wp_field'] ?? '';
        }, $this->field_mapping ) );
    }

    /**
     * Build a column-index-to-field-key map for import.
     *
     * @return array
     */
    public function get_column_index_map(): array {
        $map = [];
        foreach ( $this->field_mapping as $index => $m ) {
            if ( ! empty( $m['wp_field'] ) ) {
                $map[ $index ] = $m['wp_field'];
            }
        }
        return $map;
    }

    // ─── Getters ────────────────────────────────────────────────────

    public function get_id(): int {
        return $this->id;
    }

    public function get_name(): string {
        return $this->name;
    }

    public function get_direction(): string {
        return $this->direction;
    }

    public function get_direction_label(): string {
        return $this->is_export()
            ? __( 'WordPress → Sheet', 'pushrow-for-google-sheets' )
            : __( 'Sheet → WordPress', 'pushrow-for-google-sheets' );
    }

    public function get_provider_id(): string {
        return $this->provider_id;
    }

    public function get_spreadsheet_id(): string {
        return $this->spreadsheet_id;
    }

    public function get_spreadsheet_name(): string {
        return $this->spreadsheet_name;
    }

    public function get_sheet_tab_id(): int {
        return $this->sheet_tab_id;
    }

    public function get_sheet_tab_name(): string {
        return $this->sheet_tab_name;
    }

    public function get_field_mapping(): array {
        return $this->field_mapping;
    }

    public function get_unique_key(): string {
        return $this->unique_key;
    }

    public function get_sync_behavior(): string {
        return $this->sync_behavior;
    }

    public function get_schedule_interval(): string {
        return $this->schedule_interval;
    }

    public function get_chunk_size(): int {
        return $this->chunk_size;
    }

    public function get_status(): string {
        return $this->status;
    }

    public function get_clear_before_sync(): bool {
        return $this->clear_before_sync;
    }

    public function get_realtime_enabled(): bool {
        return $this->realtime_enabled;
    }

    public function get_realtime_triggers(): array {
        return $this->realtime_triggers;
    }

    public function has_realtime_trigger( string $trigger ): bool {
        return in_array( $trigger, $this->realtime_triggers, true );
    }

    public function get_filters(): array {
        return $this->filters;
    }

    public function get_last_run_at(): ?string {
        return $this->last_run_at;
    }

    public function get_last_run_status(): string {
        return $this->last_run_status;
    }

    public function get_last_run_message(): string {
        return $this->last_run_message;
    }

    public function get_rows_synced(): int {
        return $this->rows_synced;
    }

    public function get_created_at(): string {
        return $this->created_at;
    }

    public function get_updated_at(): string {
        return $this->updated_at;
    }

    // ─── Setters ────────────────────────────────────────────────────

    public function set_id( int $id ): self {
        $this->id = $id;
        return $this;
    }

    public function set_name( string $name ): self {
        $this->name = $name;
        return $this;
    }

    public function set_direction( string $direction ): self {
        $this->direction = $direction;
        return $this;
    }

    public function set_provider_id( string $provider_id ): self {
        $this->provider_id = $provider_id;
        return $this;
    }

    public function set_spreadsheet_id( string $id ): self {
        $this->spreadsheet_id = $id;
        return $this;
    }

    public function set_spreadsheet_name( string $name ): self {
        $this->spreadsheet_name = $name;
        return $this;
    }

    public function set_sheet_tab_id( int $id ): self {
        $this->sheet_tab_id = $id;
        return $this;
    }

    public function set_sheet_tab_name( string $name ): self {
        $this->sheet_tab_name = $name;
        return $this;
    }

    public function set_field_mapping( array $mapping ): self {
        $this->field_mapping = $mapping;
        return $this;
    }

    public function set_unique_key( string $key ): self {
        $this->unique_key = $key;
        return $this;
    }

    public function set_sync_behavior( string $behavior ): self {
        $this->sync_behavior = $behavior;
        return $this;
    }

    public function set_schedule_interval( string $interval ): self {
        $this->schedule_interval = $interval;
        return $this;
    }

    public function set_chunk_size( int $size ): self {
        $this->chunk_size = max( 1, $size );
        return $this;
    }

    public function set_status( string $status ): self {
        $this->status = $status;
        return $this;
    }

    public function set_clear_before_sync( bool $clear ): self {
        $this->clear_before_sync = $clear;
        return $this;
    }

    public function set_realtime_enabled( bool $enabled ): self {
        $this->realtime_enabled = $enabled;
        return $this;
    }

    public function set_realtime_triggers( array $triggers ): self {
        $this->realtime_triggers = $triggers;
        return $this;
    }

    public function set_filters( array $filters ): self {
        $this->filters = $filters;
        return $this;
    }

    public function get_target_id(): string {
        return $this->target_id;
    }

    public function set_target_id( string $target_id ): self {
        $this->target_id = $target_id;
        return $this;
    }

    public function get_target_settings(): array {
        return $this->target_settings;
    }

    public function set_target_settings( array $settings ): self {
        $this->target_settings = $settings;
        return $this;
    }

    public function get_webhook_secret(): string {
        return $this->webhook_secret;
    }

    public function set_webhook_secret( string $secret ): self {
        $this->webhook_secret = $secret;
        return $this;
    }

    /**
     * Whether this job uses the target-based import system.
     *
     * @return bool
     */
    public function has_target(): bool {
        return ! empty( $this->target_id );
    }

    /**
     * Generate a new webhook secret for Mode 3 real-time push.
     *
     * @return string The generated secret.
     */
    public function generate_webhook_secret(): string {
        $this->webhook_secret = wp_generate_password( 32, false );
        return $this->webhook_secret;
    }
}
