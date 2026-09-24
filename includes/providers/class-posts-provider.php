<?php
/**
 * Posts & Pages Data Provider.
 *
 * Exports and imports WordPress posts, pages, and custom post types
 * including their meta fields, taxonomies, and ACF fields.
 *
 * @package PushRowPro\Providers
 */

namespace PushRowPro\Providers;

defined( 'ABSPATH' ) || exit;

class Posts_Provider implements Data_Provider {

    public function get_id(): string {
        return 'posts';
    }

    public function get_label(): string {
        return __( 'Posts & Pages', 'pushrow-for-google-sheets' );
    }

    public function get_description(): string {
        return __( 'Sync WordPress posts, pages, and custom post types with Google Sheets.', 'pushrow-for-google-sheets' );
    }

    public function get_icon(): string {
        return 'dashicons-admin-post';
    }

    public function is_available(): bool {
        return true; // Always available.
    }

    /**
     * {@inheritDoc}
     */
    public function get_fields(): array {
        $fields = [
            // Core fields.
            [ 'key' => 'ID',             'label' => __( 'Post ID', 'pushrow-for-google-sheets' ),       'type' => 'number', 'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_title',     'label' => __( 'Title', 'pushrow-for-google-sheets' ),         'type' => 'text',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_content',   'label' => __( 'Content', 'pushrow-for-google-sheets' ),       'type' => 'text',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_excerpt',   'label' => __( 'Excerpt', 'pushrow-for-google-sheets' ),       'type' => 'text',   'group' => 'Core', 'default' => false ],
            [ 'key' => 'post_status',    'label' => __( 'Status', 'pushrow-for-google-sheets' ),        'type' => 'text',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_type',      'label' => __( 'Post Type', 'pushrow-for-google-sheets' ),     'type' => 'text',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_date',      'label' => __( 'Publish Date', 'pushrow-for-google-sheets' ),  'type' => 'date',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_modified',  'label' => __( 'Modified Date', 'pushrow-for-google-sheets' ), 'type' => 'date',   'group' => 'Core', 'default' => false ],
            [ 'key' => 'post_author',    'label' => __( 'Author', 'pushrow-for-google-sheets' ),        'type' => 'text',   'group' => 'Core', 'default' => true ],
            [ 'key' => 'post_name',      'label' => __( 'Slug', 'pushrow-for-google-sheets' ),          'type' => 'text',   'group' => 'Core', 'default' => false ],
            [ 'key' => 'post_parent',    'label' => __( 'Parent ID', 'pushrow-for-google-sheets' ),     'type' => 'number', 'group' => 'Core', 'default' => false ],
            [ 'key' => 'menu_order',     'label' => __( 'Menu Order', 'pushrow-for-google-sheets' ),    'type' => 'number', 'group' => 'Core', 'default' => false ],
            [ 'key' => 'comment_status', 'label' => __( 'Comment Status', 'pushrow-for-google-sheets' ),'type' => 'text',   'group' => 'Core', 'default' => false ],
            [ 'key' => 'permalink',      'label' => __( 'Permalink', 'pushrow-for-google-sheets' ),     'type' => 'url',    'group' => 'Core', 'default' => false ],

            // Taxonomy fields.
            [ 'key' => 'categories',     'label' => __( 'Categories', 'pushrow-for-google-sheets' ),    'type' => 'text', 'group' => 'Taxonomy', 'default' => true ],
            [ 'key' => 'tags',           'label' => __( 'Tags', 'pushrow-for-google-sheets' ),          'type' => 'text', 'group' => 'Taxonomy', 'default' => true ],

            // SEO fields (if Yoast or RankMath active).
            [ 'key' => 'seo_title',       'label' => __( 'SEO Title', 'pushrow-for-google-sheets' ),       'type' => 'text', 'group' => 'SEO', 'default' => false ],
            [ 'key' => 'seo_description', 'label' => __( 'SEO Description', 'pushrow-for-google-sheets' ), 'type' => 'text', 'group' => 'SEO', 'default' => false ],

            // Media fields.
            [ 'key' => 'featured_image_url', 'label' => __( 'Featured Image URL', 'pushrow-for-google-sheets' ),  'type' => 'url',  'group' => 'Media', 'default' => false ],
            [ 'key' => 'attachment_url',     'label' => __( 'Attachment File URL', 'pushrow-for-google-sheets' ),  'type' => 'url',  'group' => 'Media', 'default' => false ],
            [ 'key' => 'post_mime_type',     'label' => __( 'MIME Type', 'pushrow-for-google-sheets' ),            'type' => 'text', 'group' => 'Media', 'default' => false ],
            [ 'key' => 'alt_text',           'label' => __( 'Alt Text', 'pushrow-for-google-sheets' ),             'type' => 'text', 'group' => 'Media', 'default' => false ],
            [ 'key' => 'file_size',          'label' => __( 'File Size', 'pushrow-for-google-sheets' ),            'type' => 'text', 'group' => 'Media', 'default' => false ],
        ];

        // Add ACF fields if available.
        if ( function_exists( 'acf_get_field_groups' ) ) {
            $acf_fields = $this->get_acf_fields();
            $fields     = array_merge( $fields, $acf_fields );
        }

        /**
         * Filter the available fields for the Posts provider.
         *
         * @param array $fields
         */
        return apply_filters( 'pushrow_pro_posts_fields', $fields );
    }

    /**
     * Retrieve ACF field definitions.
     *
     * @return array
     */
    private function get_acf_fields(): array {
        $fields = [];
        $groups = acf_get_field_groups();

        foreach ( $groups as $group ) {
            $group_fields = acf_get_fields( $group['key'] );
            if ( ! $group_fields ) {
                continue;
            }

            foreach ( $group_fields as $field ) {
                $fields[] = [
                    'key'     => 'acf_' . $field['name'],
                    'label'   => $field['label'],
                    'type'    => $this->map_acf_type( $field['type'] ),
                    'group'   => 'ACF: ' . $group['title'],
                    'default' => false,
                ];
            }
        }

        return $fields;
    }

    /**
     * Map ACF field types to our simple types.
     */
    private function map_acf_type( string $acf_type ): string {
        $map = [
            'text'     => 'text',
            'textarea' => 'text',
            'number'   => 'number',
            'email'    => 'email',
            'url'      => 'url',
            'date_picker' => 'date',
            'true_false'  => 'boolean',
        ];

        return $map[ $acf_type ] ?? 'text';
    }

    /**
     * Post types this provider reads: posts and pages, plus every public type
     * once PushRow Pro adds them through the `pushrow_pro_post_types` filter.
     *
     * @return string[]
     */
    public static function allowed_post_types(): array {
        /**
         * Filters the post types the Posts provider can export.
         *
         * @param string[] $post_types Post type names. Default post and page.
         */
        $types = apply_filters( 'pushrow_pro_post_types', [ 'post', 'page' ] );

        return array_values( array_unique( array_filter( (array) $types, 'is_string' ) ) );
    }

    /**
     * {@inheritDoc}
     */
    public function get_filters(): array {
        $pt_options = [ [ 'value' => '', 'label' => __( 'All Post Types', 'pushrow-for-google-sheets' ) ] ];

        foreach ( self::allowed_post_types() as $name ) {
            $pt = get_post_type_object( $name );
            // Skip attachment and product (handled by dedicated WC Products provider).
            if ( ! $pt || in_array( $pt->name, [ 'attachment', 'product' ], true ) ) {
                continue;
            }
            $pt_options[] = [ 'value' => $pt->name, 'label' => $pt->label ];
        }

        $statuses   = [
            [ 'value' => '',          'label' => __( 'Any Status', 'pushrow-for-google-sheets' ) ],
            [ 'value' => 'publish',   'label' => __( 'Published', 'pushrow-for-google-sheets' ) ],
            [ 'value' => 'draft',     'label' => __( 'Draft', 'pushrow-for-google-sheets' ) ],
            [ 'value' => 'pending',   'label' => __( 'Pending Review', 'pushrow-for-google-sheets' ) ],
            [ 'value' => 'private',   'label' => __( 'Private', 'pushrow-for-google-sheets' ) ],
            [ 'value' => 'inherit',   'label' => __( 'Inherit (Media)', 'pushrow-for-google-sheets' ) ],
        ];

        return [
            [ 'key' => 'post_type',   'label' => __( 'Post Type', 'pushrow-for-google-sheets' ),   'type' => 'select', 'options' => $pt_options, 'required' => false ],
            [ 'key' => 'post_status', 'label' => __( 'Status', 'pushrow-for-google-sheets' ),       'type' => 'select', 'options' => $statuses,   'required' => false ],
            [ 'key' => 'date_from',   'label' => __( 'Date From', 'pushrow-for-google-sheets' ),    'type' => 'date',   'options' => [],          'required' => false ],
            [ 'key' => 'date_to',     'label' => __( 'Date To', 'pushrow-for-google-sheets' ),      'type' => 'date',   'options' => [],          'required' => false ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function get_data( array $args = [] ): array {
        $defaults = [
            'fields'    => [],
            'per_page'  => 100,
            'page'      => 1,
            'order_by'  => 'ID',
            'order'     => 'DESC',
            'filters'   => [],
        ];

        $args = wp_parse_args( $args, $defaults );

        // Use all default fields if none specified.
        if ( empty( $args['fields'] ) ) {
            $args['fields'] = array_column(
                array_filter( $this->get_fields(), fn( $f ) => $f['default'] ),
                'key'
            );
        }

        // Build WP_Query args. Only allowed post types are ever queried, so a
        // job can't reach a type this edition doesn't offer.
        $allowed   = self::allowed_post_types();
        $post_type = $args['filters']['post_type'] ?? '';
        $post_type = array_values( array_intersect( (array) ( '' === $post_type ? [ 'post', 'page' ] : $post_type ), $allowed ) );
        if ( empty( $post_type ) ) {
            $post_type = array_values( array_intersect( [ 'post', 'page' ], $allowed ) );
        }
        if ( 1 === count( $post_type ) ) {
            $post_type = $post_type[0];
        }
        $post_status = $args['filters']['post_status'] ?? [ 'publish', 'pending', 'draft', 'future', 'private' ];

        // Attachments use 'inherit' status — include it when querying media.
        if ( 'attachment' === $post_type || ( is_array( $post_type ) && in_array( 'attachment', $post_type, true ) ) ) {
            $statuses = is_array( $post_status ) ? $post_status : [ $post_status ];
            if ( ! in_array( 'inherit', $statuses, true ) ) {
                $statuses[]  = 'inherit';
                $post_status = $statuses;
            }
        }

        $query_args = [
            'post_type'      => $post_type,
            'post_status'    => $post_status,
            'posts_per_page' => $args['per_page'],
            'paged'          => $args['page'],
            'orderby'        => $args['order_by'],
            'order'          => $args['order'],
        ];

        // Apply search filter.
        if ( ! empty( $args['filters']['search'] ) ) {
            $query_args['s'] = $args['filters']['search'];
        }

        // Apply date range filter.
        if ( ! empty( $args['filters']['date_from'] ) || ! empty( $args['filters']['date_to'] ) ) {
            $query_args['date_query'] = [];
            if ( ! empty( $args['filters']['date_from'] ) ) {
                $query_args['date_query']['after'] = $args['filters']['date_from'];
            }
            if ( ! empty( $args['filters']['date_to'] ) ) {
                $query_args['date_query']['before'] = $args['filters']['date_to'];
            }
        }

        $query = new \WP_Query( $query_args );

        // Build headers.
        $all_fields = $this->get_fields();
        $field_map  = array_column( $all_fields, null, 'key' );
        $headers    = [];
        foreach ( $args['fields'] as $key ) {
            $headers[] = $field_map[ $key ]['label'] ?? $key;
        }

        // Build rows.
        $rows = [];
        foreach ( $query->posts as $post ) {
            $row = [];
            foreach ( $args['fields'] as $key ) {
                $row[] = $this->get_field_value( $post, $key );
            }
            $rows[] = $row;
        }

        return [
            'headers' => $headers,
            'rows'    => $rows,
            'total'   => (int) $query->found_posts,
        ];
    }

    /**
     * Get a single field's value from a post.
     *
     * @param \WP_Post $post
     * @param string   $key
     * @return mixed
     */
    private function get_field_value( \WP_Post $post, string $key ) {
        // ACF fields.
        if ( strpos( $key, 'acf_' ) === 0 && function_exists( 'get_field' ) ) {
            $acf_key = substr( $key, 4 );
            $value   = get_field( $acf_key, $post->ID );
            return is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
        }

        switch ( $key ) {
            case 'ID':
                return $post->ID;

            case 'post_parent':
                $parent_id = (int) $post->post_parent;
                return $parent_id > 0 ? (string) $parent_id : 'No Parent';

            case 'post_author':
                $user = get_userdata( $post->post_author );
                return $user ? $user->display_name : $post->post_author;

            case 'permalink':
                return get_permalink( $post->ID );

            case 'categories':
                $terms = get_the_terms( $post->ID, 'category' );
                return $terms && ! is_wp_error( $terms )
                    ? implode( ', ', wp_list_pluck( $terms, 'name' ) )
                    : '';

            case 'tags':
                $terms = get_the_terms( $post->ID, 'post_tag' );
                return $terms && ! is_wp_error( $terms )
                    ? implode( ', ', wp_list_pluck( $terms, 'name' ) )
                    : '';

            case 'featured_image_url':
                return get_the_post_thumbnail_url( $post->ID, 'full' ) ?: '';

            case 'attachment_url':
                return wp_get_attachment_url( $post->ID ) ?: '';

            case 'alt_text':
                return get_post_meta( $post->ID, '_wp_attachment_image_alt', true ) ?: '';

            case 'file_size':
                $file = get_attached_file( $post->ID );
                if ( $file && file_exists( $file ) ) {
                    return size_format( filesize( $file ) );
                }
                return '';

            case 'seo_title':
                return get_post_meta( $post->ID, '_yoast_wpseo_title', true )
                    ?: get_post_meta( $post->ID, 'rank_math_title', true )
                    ?: '';

            case 'seo_description':
                return get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true )
                    ?: get_post_meta( $post->ID, 'rank_math_description', true )
                    ?: '';

            default:
                // Core WP_Post properties.
                if ( isset( $post->$key ) ) {
                    return $post->$key;
                }
                // Fallback to post meta.
                return get_post_meta( $post->ID, $key, true );
        }
    }

    /**
     * {@inheritDoc}
     */
    public function import_item( array $row_data, array $field_map ) {
        $post_data = [];
        $meta_data = [];
        $tax_data  = [];
        $acf_data  = [];

        $core_fields = [
            'ID', 'post_title', 'post_content', 'post_excerpt', 'post_status',
            'post_type', 'post_date', 'post_name', 'post_parent', 'menu_order',
            'comment_status', 'post_author',
        ];

        foreach ( $row_data as $key => $value ) {
            if ( in_array( $key, $core_fields, true ) ) {
                if ( 'post_author' === $key && ! is_numeric( $value ) ) {
                    $user = get_user_by( 'login', $value ) ?: get_user_by( 'display_name', $value );
                    $value = $user ? $user->ID : get_current_user_id();
                }
                $post_data[ $key ] = $value;
            } elseif ( 'categories' === $key ) {
                $tax_data['category'] = array_map( 'trim', explode( ',', $value ) );
            } elseif ( 'tags' === $key ) {
                $tax_data['post_tag'] = array_map( 'trim', explode( ',', $value ) );
            } elseif ( strpos( $key, 'acf_' ) === 0 ) {
                $acf_data[ substr( $key, 4 ) ] = $value;
            } else {
                $meta_data[ $key ] = $value;
            }
        }

        // Ensure we have at minimum a title or content.
        if ( empty( $post_data['post_title'] ) && empty( $post_data['post_content'] ) ) {
            return false;
        }

        // Default post type.
        if ( empty( $post_data['post_type'] ) ) {
            $post_data['post_type'] = 'post';
        }

        // Insert or update.
        if ( ! empty( $post_data['ID'] ) ) {
            $post_id = wp_update_post( $post_data, true );
        } else {
            unset( $post_data['ID'] );
            $post_id = wp_insert_post( $post_data, true );
        }

        if ( is_wp_error( $post_id ) ) {
            return false;
        }

        // Set taxonomies.
        foreach ( $tax_data as $taxonomy => $terms ) {
            wp_set_object_terms( $post_id, $terms, $taxonomy );
        }

        // Set meta.
        foreach ( $meta_data as $meta_key => $meta_value ) {
            update_post_meta( $post_id, $meta_key, $meta_value );
        }

        // Set ACF fields.
        if ( function_exists( 'update_field' ) ) {
            foreach ( $acf_data as $acf_key => $acf_value ) {
                update_field( $acf_key, $acf_value, $post_id );
            }
        }

        return $post_id;
    }

    /**
     * {@inheritDoc}
     */
    public function get_sync_hooks(): array {
        return [
            // ── Generic post hooks (posts, pages, CPTs) ──
            [
                'hook'     => 'save_post',
                'args'     => 3,
                'trigger'  => 'create',
                'callback' => function ( $post_id, $post, $update ) {
                    if ( $update || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
                        return null;
                    }
                    return $post_id;
                },
            ],
            [
                'hook'     => 'post_updated',
                'args'     => 3,
                'trigger'  => 'update',
                'callback' => function ( $post_id, $post_after, $post_before ) {
                    if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
                        return null;
                    }
                    // Skip if this is a creation event (auto-draft/new → any status).
                    if ( in_array( $post_before->post_status, [ 'new', 'auto-draft' ], true ) ) {
                        return null;
                    }
                    return $post_id;
                },
            ],
            [
                'hook'     => 'before_delete_post',
                'args'     => 2,
                'trigger'  => 'delete',
                'callback' => function ( $post_id ) {
                    if ( wp_is_post_revision( $post_id ) ) {
                        return null;
                    }
                    return $post_id;
                },
            ],
            [
                'hook'     => 'transition_post_status',
                'args'     => 3,
                'trigger'  => 'status_change',
                'callback' => function ( $new_status, $old_status, $post ) {
                    if ( $new_status === $old_status || wp_is_post_revision( $post->ID ) ) {
                        return null;
                    }
                    // Skip creation events — old status is 'new' or 'auto-draft'.
                    if ( in_array( $old_status, [ 'new', 'auto-draft' ], true ) ) {
                        return null;
                    }
                    // Skip trash/delete transitions — handled by the 'delete' trigger.
                    if ( in_array( $new_status, [ 'trash', 'deleted' ], true ) ) {
                        return null;
                    }
                    return $post->ID;
                },
            ],
            // ── Attachment-specific hooks (media) ──
            [
                'hook'     => 'add_attachment',
                'args'     => 1,
                'trigger'  => 'create',
                'callback' => function ( $post_id ) {
                    return $post_id;
                },
            ],
            [
                'hook'     => 'edit_attachment',
                'args'     => 1,
                'trigger'  => 'update',
                'callback' => function ( $post_id ) {
                    return $post_id;
                },
            ],
            [
                'hook'     => 'delete_attachment',
                'args'     => 1,
                'trigger'  => 'delete',
                'callback' => function ( $post_id ) {
                    return $post_id;
                },
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function get_available_triggers(): array {
        return [
            [ 'key' => 'create',        'label' => __( 'When a post is created/published', 'pushrow-for-google-sheets' ) ],
            [ 'key' => 'update',        'label' => __( 'When a post is updated', 'pushrow-for-google-sheets' ) ],
            [ 'key' => 'delete',        'label' => __( 'When a post is trashed or deleted', 'pushrow-for-google-sheets' ) ],
            [ 'key' => 'status_change', 'label' => __( 'When post status changes', 'pushrow-for-google-sheets' ) ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function get_item_data( int $item_id, array $fields = [] ): array {
        $post = get_post( $item_id );
        if ( ! $post ) {
            return [];
        }

        if ( empty( $fields ) ) {
            $fields = array_column(
                array_filter( $this->get_fields(), fn( $f ) => $f['default'] ),
                'key'
            );
        }

        $row = [];
        foreach ( $fields as $key ) {
            $row[] = $this->get_field_value( $post, $key );
        }

        return $row;
    }
}
