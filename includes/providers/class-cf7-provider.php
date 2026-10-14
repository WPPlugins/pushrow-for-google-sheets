<?php
/**
 * Contact Form 7 Data Provider.
 *
 * Captures CF7 form submissions and syncs them to Google Sheets.
 * Also supports reading back submission data.
 *
 * @package PushRowPro\Providers
 */

namespace PushRowPro\Providers;

defined( 'ABSPATH' ) || exit;

class CF7_Provider implements Data_Provider {

    public function get_id(): string {
        return 'cf7';
    }

    public function get_label(): string {
        return __( 'Contact Form 7', 'pushrow-for-google-sheets' );
    }

    public function get_description(): string {
        return __( 'Export Contact Form 7 submissions to Google Sheets in real-time.', 'pushrow-for-google-sheets' );
    }

    public function get_icon(): string {
        return 'dashicons-email-alt';
    }

    public function is_available(): bool {
        return defined( 'WPCF7_VERSION' );
    }

    /**
     * {@inheritDoc}
     *
     * For CF7 we dynamically detect fields from the form template.
     * We also include system fields (submission date, IP, etc.).
     */
    public function get_fields(): array {
        $fields = [
            // System fields always available.
            [ 'key' => 'submission_date', 'label' => __( 'Submission Date', 'pushrow-for-google-sheets' ), 'type' => 'date',   'group' => 'System', 'default' => true ],
            [ 'key' => 'form_id',         'label' => __( 'Form ID', 'pushrow-for-google-sheets' ),         'type' => 'number', 'group' => 'System', 'default' => true ],
            [ 'key' => 'form_title',      'label' => __( 'Form Title', 'pushrow-for-google-sheets' ),      'type' => 'text',   'group' => 'System', 'default' => true ],
            [ 'key' => 'submitter_ip',    'label' => __( 'IP Address', 'pushrow-for-google-sheets' ),      'type' => 'text',   'group' => 'System', 'default' => false ],
            [ 'key' => 'page_url',        'label' => __( 'Page URL', 'pushrow-for-google-sheets' ),        'type' => 'url',    'group' => 'System', 'default' => false ],
            [ 'key' => 'user_agent',      'label' => __( 'User Agent', 'pushrow-for-google-sheets' ),      'type' => 'text',   'group' => 'System', 'default' => false ],
        ];

        // Detect fields from all CF7 forms.
        $form_fields = $this->detect_form_fields();
        $fields      = array_merge( $fields, $form_fields );

        return apply_filters( 'pushrow_pro_cf7_fields', $fields );
    }

    /**
     * Scan all CF7 forms and extract their field tags.
     *
     * @return array
     */
    private function detect_form_fields(): array {
        $fields = [];
        $seen   = [];

        $forms = get_posts( [
            'post_type'      => 'wpcf7_contact_form',
            'posts_per_page' => -1,
            'post_status'    => 'publish',
        ] );

        foreach ( $forms as $form_post ) {
            $cf7_form = \WPCF7_ContactForm::get_instance( $form_post->ID );
            if ( ! $cf7_form ) {
                continue;
            }

            $tags = $cf7_form->scan_form_tags();
            foreach ( $tags as $tag ) {
                // Deduplicate per form so common names appear in each form's group.
                $seen_key = $form_post->ID . ':' . $tag->name;
                if ( empty( $tag->name ) || isset( $seen[ $seen_key ] ) ) {
                    continue;
                }

                // Skip submit buttons and hidden system tags.
                if ( in_array( $tag->basetype, [ 'submit', 'acceptance', 'quiz', 'recaptcha' ], true ) ) {
                    continue;
                }

                $fields[] = [
                    'key'     => 'cf7_' . $tag->name,
                    'label'   => $this->tag_to_label( $tag->name ),
                    'type'    => $this->tag_to_type( $tag->basetype ),
                    'group'   => sprintf( 'Form: %s', $form_post->post_title ),
                    'default' => true,
                ];

                $seen[ $seen_key ] = true;
            }
        }

        return $fields;
    }

    /**
     * Convert a CF7 tag name to a human label.
     */
    private function tag_to_label( string $name ): string {
        $name = str_replace( [ '-', '_' ], ' ', $name );
        return ucwords( $name );
    }

    /**
     * Map CF7 base type to our field type.
     */
    private function tag_to_type( string $basetype ): string {
        $map = [
            'text'     => 'text',
            'email'    => 'email',
            'url'      => 'url',
            'tel'      => 'text',
            'number'   => 'number',
            'date'     => 'date',
            'textarea' => 'text',
            'select'   => 'text',
            'checkbox' => 'text',
            'radio'    => 'text',
            'file'     => 'text',
        ];

        return $map[ $basetype ] ?? 'text';
    }

    /**
     * {@inheritDoc}
     */
    public function get_filters(): array {
        $forms   = get_posts( [
            'post_type'      => 'wpcf7_contact_form',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ] );
        $options = [ [ 'value' => '', 'label' => __( 'All Forms', 'pushrow-for-google-sheets' ) ] ];

        foreach ( $forms as $form ) {
            $options[] = [ 'value' => (string) $form->ID, 'label' => $form->post_title ];
        }

        return [
            [ 'key' => 'form_id',   'label' => __( 'Form', 'pushrow-for-google-sheets' ),      'type' => 'select', 'options' => $options, 'required' => false ],
            [ 'key' => 'date_from', 'label' => __( 'Date From', 'pushrow-for-google-sheets' ),  'type' => 'date',   'options' => [],       'required' => false ],
            [ 'key' => 'date_to',   'label' => __( 'Date To', 'pushrow-for-google-sheets' ),    'type' => 'date',   'options' => [],       'required' => false ],
        ];
    }

    /**
     * {@inheritDoc}
     *
     * CF7 doesn't store submissions natively, so we read from our own log
     * or from Flamingo if available.
     */
    public function get_data( array $args = [] ): array {
        $defaults = [
            'fields'   => [],
            'per_page' => 100,
            'page'     => 1,
            'filters'  => [],
        ];

        $args = wp_parse_args( $args, $defaults );

        // Try Flamingo (popular CF7 submission storage plugin).
        if ( class_exists( 'Flamingo_Inbound_Message' ) ) {
            return $this->get_flamingo_data( $args );
        }

        // Fallback: read from our own submissions table.
        return $this->get_stored_submissions( $args );
    }

    /**
     * Get data from Flamingo plugin.
     */
    private function get_flamingo_data( array $args ): array {
        $messages = \Flamingo_Inbound_Message::find( $this->flamingo_query_args( $args ) );
        $total    = \Flamingo_Inbound_Message::count(); // found_posts of the find() above.

        if ( empty( $args['fields'] ) ) {
            $args['fields'] = array_column(
                array_filter( $this->get_fields(), fn( $f ) => $f['default'] ),
                'key'
            );
        }

        $all_fields = $this->get_fields();
        $field_map  = array_column( $all_fields, null, 'key' );
        $headers    = array_map( fn( $k ) => $field_map[ $k ]['label'] ?? $k, $args['fields'] );

        $rows = [];
        foreach ( $messages as $message ) {
            $meta = $message->fields ?? [];
            $row  = [];

            foreach ( $args['fields'] as $key ) {
                switch ( $key ) {
                    case 'submission_date':
                        $row[] = $message->date ?? '';
                        break;
                    case 'form_id':
                        $row[] = $message->channel ?? '';
                        break;
                    case 'form_title':
                        $row[] = $message->subject ?? '';
                        break;
                    case 'submitter_ip':
                        $row[] = $message->meta['remote_ip'] ?? '';
                        break;
                    case 'page_url':
                        $row[] = $message->meta['url'] ?? '';
                        break;
                    case 'user_agent':
                        $row[] = $message->meta['user_agent'] ?? '';
                        break;
                    default:
                        // Strip cf7_ prefix to match Flamingo field names.
                        $field_name = preg_replace( '/^cf7_/', '', $key );
                        $value      = $meta[ $field_name ] ?? '';
                        $row[]      = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
                }
            }

            $rows[] = $row;
        }

        return compact( 'headers', 'rows', 'total' );
    }

    /**
     * Build the Flamingo_Inbound_Message::find() arguments, which Flamingo
     * passes on to WP_Query.
     */
    private function flamingo_query_args( array $args ): array {
        $query_args = [
            'posts_per_page' => $args['per_page'],
            'offset'         => ( $args['page'] - 1 ) * $args['per_page'],
        ];

        // CF7 keeps each form's Flamingo channel term ID in the form's _flamingo meta.
        if ( ! empty( $args['filters']['form_id'] ) ) {
            $flamingo   = get_post_meta( (int) $args['filters']['form_id'], '_flamingo', true );
            $channel_id = (int) ( $flamingo['channel'] ?? 0 );
            if ( $channel_id ) {
                $query_args['channel_id'] = $channel_id;
            } else {
                $query_args['post__in'] = [ 0 ]; // The form has no Flamingo messages yet.
            }
        }

        $date_query = [];
        if ( ! empty( $args['filters']['date_from'] ) ) {
            $date_query[] = [ 'after' => sanitize_text_field( $args['filters']['date_from'] ), 'inclusive' => true ];
        }
        if ( ! empty( $args['filters']['date_to'] ) ) {
            $date_query[] = [ 'before' => sanitize_text_field( $args['filters']['date_to'] ), 'inclusive' => true ];
        }
        if ( ! empty( $date_query ) ) {
            $query_args['date_query'] = $date_query;
        }

        return $query_args;
    }

    /**
     * Get data from our own stored submissions.
     */
    private function get_stored_submissions( array $args ): array {
        global $wpdb;

        $table  = $wpdb->prefix . 'pushrow_pro_cf7_submissions';
        $offset = ( $args['page'] - 1 ) * $args['per_page'];

        // Check if table exists.
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
            return [ 'headers' => [], 'rows' => [], 'total' => 0 ];
        }

        // Filters. submitted_at is stored in site time, like the filter dates.
        $where  = [];
        $values = [];
        if ( ! empty( $args['filters']['form_id'] ) ) {
            $where[]  = 'form_id = %d';
            $values[] = (int) $args['filters']['form_id'];
        }
        if ( ! empty( $args['filters']['date_from'] ) ) {
            $where[]  = 'submitted_at >= %s';
            $values[] = $args['filters']['date_from'] . ' 00:00:00';
        }
        if ( ! empty( $args['filters']['date_to'] ) ) {
            $where[]  = 'submitted_at <= %s';
            $values[] = $args['filters']['date_to'] . ' 23:59:59';
        }
        $where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';

        // phpcs:disable WordPress.DB.PreparedSQL
        $sql      = "SELECT * FROM {$table} {$where_sql} ORDER BY submitted_at DESC LIMIT %d OFFSET %d";
        $rows_raw = $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( $values, [ $args['per_page'], $offset ] ) ), ARRAY_A );
        $count    = "SELECT COUNT(*) FROM {$table} {$where_sql}";
        $total    = (int) ( $values ? $wpdb->get_var( $wpdb->prepare( $count, ...$values ) ) : $wpdb->get_var( $count ) );
        // phpcs:enable WordPress.DB.PreparedSQL

        if ( empty( $args['fields'] ) ) {
            $args['fields'] = array_column(
                array_filter( $this->get_fields(), fn( $f ) => $f['default'] ),
                'key'
            );
        }

        $all_fields = $this->get_fields();
        $field_map  = array_column( $all_fields, null, 'key' );
        $headers    = array_map( fn( $k ) => $field_map[ $k ]['label'] ?? $k, $args['fields'] );

        $rows = [];
        foreach ( $rows_raw as $submission ) {
            $data = json_decode( $submission['form_data'] ?? '{}', true ) ?: [];
            $row  = [];

            foreach ( $args['fields'] as $key ) {
                switch ( $key ) {
                    case 'submission_date': $row[] = $submission['submitted_at'] ?? ''; break;
                    case 'form_id':        $row[] = $submission['form_id'] ?? ''; break;
                    case 'form_title':     $row[] = $submission['form_title'] ?? ''; break;
                    case 'submitter_ip':   $row[] = $submission['ip_address'] ?? ''; break;
                    case 'page_url':       $row[] = $submission['page_url'] ?? ''; break;
                    case 'user_agent':     $row[] = $submission['user_agent'] ?? ''; break;
                    default:
                        $field_name = preg_replace( '/^cf7_/', '', $key );
                        $value      = $data[ $field_name ] ?? '';
                        $row[]      = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
                }
            }

            $rows[] = $row;
        }

        return compact( 'headers', 'rows', 'total' );
    }

    /**
     * {@inheritDoc}
     * CF7 submissions are read-only — import not supported.
     */
    public function import_item( array $row_data, array $field_map ) {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function get_sync_hooks(): array {
        return [
            [
                'hook'     => 'wpcf7_submit',
                'args'     => 2,
                'trigger'  => 'create',
                'callback' => function ( $contact_form, $result ) {
                    // Accept mail_sent AND mail_failed — a valid form submission
                    // regardless of email delivery. This ensures Sheets sync works
                    // in environments where SMTP/mail is not configured.
                    $valid_statuses = [ 'mail_sent', 'mail_failed' ];
                    if ( ! in_array( $result['status'] ?? '', $valid_statuses, true ) ) {
                        return null;
                    }
                    $this->store_submission( $contact_form );
                    return [
                        'item_id' => $contact_form->id(),
                        'form_id' => $contact_form->id(),
                    ];
                },
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function get_available_triggers(): array {
        return [
            [ 'key' => 'create', 'label' => __( 'When a form is submitted', 'pushrow-for-google-sheets' ) ],
        ];
    }

    /**
     * Store a CF7 submission in our custom table and prepare for sync.
     *
     * @param \WPCF7_ContactForm $form
     * @param \WPCF7_Submission|null $submission
     */
    private function store_submission( $form, $submission = null ): void {
        if ( ! $submission ) {
            $submission = \WPCF7_Submission::get_instance();
        }

        if ( ! $submission ) {
            return;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'pushrow_pro_cf7_submissions';

        // Ensure table exists.
        $this->maybe_create_table();

        $posted_data = $submission->get_posted_data();

        // Remove internal CF7 fields.
        unset(
            $posted_data['_wpcf7'],
            $posted_data['_wpcf7_version'],
            $posted_data['_wpcf7_locale'],
            $posted_data['_wpcf7_unit_tag'],
            $posted_data['_wpcf7_container_post'],
            $posted_data['_wpcf7_posted_data_hash']
        );

        $wpdb->insert( $table, [
            'form_id'      => $form->id(),
            'form_title'   => $form->title(),
            'form_data'    => wp_json_encode( $posted_data ),
            'ip_address'   => $this->get_client_ip(),
            'page_url'     => $submission->get_meta( 'url' ) ?: '',
            'user_agent'   => $submission->get_meta( 'user_agent' ) ?: '',
            'submitted_at' => current_time( 'mysql' ),
        ] );
    }

    /**
     * Create the submissions table if it doesn't exist.
     */
    private function maybe_create_table(): void {
        global $wpdb;

        $table   = $wpdb->prefix . 'pushrow_pro_cf7_submissions';
        $charset = $wpdb->get_charset_collate();

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table ) {
            return;
        }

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

    /**
     * Get client IP address.
     */
    private function get_client_ip(): string {
        $ip_keys = [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ];
        foreach ( $ip_keys as $key ) {
            if ( ! empty( $_SERVER[ $key ] ) ) {
                $ip = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
                return trim( $ip[0] );
            }
        }
        return '0.0.0.0';
    }

    /**
     * {@inheritDoc}
     */
    public function get_item_data( int $item_id, array $fields = [] ): array {
        // For CF7, item_id is the form ID — get the latest submission.
        global $wpdb;
        $table = $wpdb->prefix . 'pushrow_pro_cf7_submissions';

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
            return [];
        }

        $submission = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE form_id = %d ORDER BY submitted_at DESC LIMIT 1",
                $item_id
            ),
            ARRAY_A
        );

        if ( ! $submission ) {
            return [];
        }

        $data = json_decode( $submission['form_data'] ?? '{}', true ) ?: [];

        if ( empty( $fields ) ) {
            $fields = array_column(
                array_filter( $this->get_fields(), fn( $f ) => $f['default'] ),
                'key'
            );
        }

        $row = [];
        foreach ( $fields as $key ) {
            switch ( $key ) {
                case 'submission_date': $row[] = $submission['submitted_at']; break;
                case 'form_id':        $row[] = $submission['form_id']; break;
                case 'form_title':     $row[] = $submission['form_title']; break;
                case 'submitter_ip':   $row[] = $submission['ip_address']; break;
                case 'page_url':       $row[] = $submission['page_url']; break;
                case 'user_agent':     $row[] = $submission['user_agent']; break;
                default:
                    $field_name = preg_replace( '/^cf7_/', '', $key );
                    $value      = $data[ $field_name ] ?? '';
                    $row[]      = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
            }
        }

        return $row;
    }
}
