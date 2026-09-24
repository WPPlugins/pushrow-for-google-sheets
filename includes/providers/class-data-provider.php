<?php
/**
 * Data Provider Interface.
 *
 * Every data type (posts, WC orders, forms, etc.) implements this
 * interface so the Sync Engine can work with them uniformly.
 *
 * @package PushRowPro\Providers
 */

namespace PushRowPro\Providers;

defined( 'ABSPATH' ) || exit;

interface Data_Provider {

    /**
     * Unique identifier for this provider (e.g., 'posts', 'wc_orders').
     *
     * @return string
     */
    public function get_id(): string;

    /**
     * Human-readable label (e.g., "WordPress Posts & Pages").
     *
     * @return string
     */
    public function get_label(): string;

    /**
     * Description of what this provider syncs.
     *
     * @return string
     */
    public function get_description(): string;

    /**
     * Icon identifier (dashicon or custom SVG).
     *
     * @return string
     */
    public function get_icon(): string;

    /**
     * Whether this provider is available (e.g., WooCommerce must be active).
     *
     * @return bool
     */
    public function is_available(): bool;

    /**
     * Get all exportable fields and their metadata.
     *
     * @return array Array of [
     *     'key'      => string,   // Field key (e.g., 'post_title', 'order_total')
     *     'label'    => string,   // Human label
     *     'type'     => string,   // text, number, date, email, url, etc.
     *     'group'    => string,   // Grouping label (e.g., 'Basic', 'Meta', 'Custom Fields')
     *     'default'  => bool,     // Whether it's selected by default
     * ]
     */
    public function get_fields(): array;

    /**
     * Get available filter definitions for this provider.
     *
     * @return array Array of [
     *     'key'      => string,   // Filter key (e.g., 'form_id', 'date_from')
     *     'label'    => string,   // Human label
     *     'type'     => string,   // select, date, multiselect, text
     *     'options'  => array,    // For select/multiselect: [ ['value' => '', 'label' => ''] ]
     *     'required' => bool,     // Whether this filter must be set
     * ]
     */
    public function get_filters(): array;

    /**
     * Fetch data for export.
     *
     * @param array $args {
     *     Optional. Query arguments.
     *
     *     @type array  $fields    Field keys to include.
     *     @type int    $per_page  Items per page.
     *     @type int    $page      Page number.
     *     @type string $order_by  Field to order by.
     *     @type string $order     ASC or DESC.
     *     @type array  $filters   Key-value filter pairs.
     * }
     * @return array {
     *     @type array $headers  Ordered header labels.
     *     @type array $rows     2D array of row values.
     *     @type int   $total    Total items (for pagination).
     * }
     */
    public function get_data( array $args = [] ): array;

    /**
     * Import/update a single item from sheet row data.
     *
     * @param array $row_data   Associative array of field_key => value.
     * @param array $field_map  Mapping of sheet columns to field keys.
     * @return int|false        Item ID on success, false on failure.
     */
    public function import_item( array $row_data, array $field_map );

    /**
     * Get the WordPress hooks that should trigger a real-time export.
     *
     * @return array Array of [
     *     'hook'     => string,     // WordPress action/filter name
     *     'args'     => int,        // Number of arguments
     *     'trigger'  => string,     // Trigger type: create, update, delete, status_change
     *     'callback' => callable,   // Method to extract item ID from hook args
     * ]
     */
    public function get_sync_hooks(): array;

    /**
     * Get available trigger types for the real-time automation UI.
     *
     * @return array Array of [
     *     'key'   => string,  // Trigger key: create, update, delete, status_change
     *     'label' => string,  // Human-readable label
     * ]
     */
    public function get_available_triggers(): array;

    /**
     * Get a single item's data by ID (for real-time sync).
     *
     * @param int   $item_id
     * @param array $fields  Field keys to include.
     * @return array Single row of values.
     */
    public function get_item_data( int $item_id, array $fields = [] ): array;
}
