<?php
/**
 * Field Mapper.
 *
 * Manages the mapping between Google Sheet columns and WordPress data fields.
 * Supports auto-detection, custom mapping profiles, and field transformations.
 *
 * @package Pushrow
 */

namespace Pushrow;

defined( 'ABSPATH' ) || exit;

class Field_Mapper {

    /**
     * Auto-map sheet headers to provider fields using fuzzy matching.
     *
     * @param array                       $headers  Sheet column headers.
     * @param Providers\Data_Provider     $provider The data provider.
     * @return array Map of column_index => field_key.
     */
    public function auto_map( array $headers, Providers\Data_Provider $provider ): array {
        $fields    = $provider->get_fields();
        $map       = [];
        $used_keys = [];

        foreach ( $headers as $index => $header ) {
            $header_clean = $this->normalize( $header );
            $best_match   = null;
            $best_score   = 0;

            foreach ( $fields as $field ) {
                // Skip already-mapped fields for 1:1 mapping.
                if ( in_array( $field['key'], $used_keys, true ) ) {
                    continue;
                }

                $score = $this->match_score( $header_clean, $field );

                if ( $score > $best_score ) {
                    $best_score = $score;
                    $best_match = $field['key'];
                }
            }

            // Only map if confidence is high enough.
            if ( $best_score >= 70 ) {
                $map[ $index ] = $best_match;
                $used_keys[]   = $best_match;
            } else {
                $map[ $index ] = ''; // Unmapped.
            }
        }

        return $map;
    }

    /**
     * Calculate a match score (0-100) between a header and a field.
     *
     * @param string $header_clean Normalized header string.
     * @param array  $field        Field definition array.
     * @return int
     */
    private function match_score( string $header_clean, array $field ): int {
        $key_clean   = $this->normalize( $field['key'] );
        $label_clean = $this->normalize( $field['label'] );

        // Exact match on key.
        if ( $header_clean === $key_clean ) {
            return 100;
        }

        // Exact match on label.
        if ( $header_clean === $label_clean ) {
            return 100;
        }

        // Key contains header or vice versa.
        if ( strpos( $key_clean, $header_clean ) !== false || strpos( $header_clean, $key_clean ) !== false ) {
            return 85;
        }

        // Label contains header or vice versa.
        if ( strpos( $label_clean, $header_clean ) !== false || strpos( $header_clean, $label_clean ) !== false ) {
            return 85;
        }

        // Levenshtein distance on label (for typos / close matches).
        $distance = levenshtein( $header_clean, $label_clean );
        $max_len  = max( strlen( $header_clean ), strlen( $label_clean ) );
        if ( $max_len > 0 ) {
            $similarity = ( 1 - ( $distance / $max_len ) ) * 100;
            if ( $similarity >= 70 ) {
                return (int) $similarity;
            }
        }

        // Common synonyms / aliases.
        $aliases = $this->get_aliases();
        if ( isset( $aliases[ $header_clean ] ) && $aliases[ $header_clean ] === $key_clean ) {
            return 90;
        }

        return 0;
    }

    /**
     * Normalize a string for comparison.
     *
     * @param string $str
     * @return string
     */
    private function normalize( string $str ): string {
        $str = strtolower( trim( $str ) );
        $str = preg_replace( '/[^a-z0-9]/', '', $str );
        return $str;
    }

    /**
     * Get common header aliases that map to field keys.
     *
     * @return array
     */
    private function get_aliases(): array {
        return [
            // Posts.
            'title'       => 'posttitle',
            'content'     => 'postcontent',
            'body'        => 'postcontent',
            'slug'        => 'postname',
            'url'         => 'permalink',
            'link'        => 'permalink',
            'author'      => 'postauthor',
            'date'        => 'postdate',
            'published'   => 'postdate',
            'status'      => 'poststatus',
            'type'        => 'posttype',
            'excerpt'     => 'postexcerpt',
            'summary'     => 'postexcerpt',
            'category'    => 'categories',
            'tag'         => 'tags',

            // WooCommerce Orders.
            'orderid'     => 'orderid',
            'ordernumber' => 'ordernumber',
            'ordertotal'  => 'ordertotal',
            'total'       => 'ordertotal',
            'subtotal'    => 'ordersubtotal',
            'discount'    => 'orderdiscount',
            'shipping'    => 'ordershipping',
            'tax'         => 'ordertax',
            'email'       => 'billingemail',
            'phone'       => 'billingphone',
            'firstname'   => 'billingfirstname',
            'lastname'    => 'billinglastname',
            'name'        => 'productname',

            // WooCommerce Products.
            'productname' => 'productname',
            'sku'         => 'productsku',
            'price'       => 'regularprice',
            'stock'       => 'stockquantity',
            'quantity'    => 'stockquantity',
            'weight'      => 'weight',
            'image'       => 'imageurl',
        ];
    }

    /**
     * Validate a field mapping — check all required fields are present.
     *
     * @param array                   $map       Column-to-field mapping.
     * @param Providers\Data_Provider $provider  The data provider.
     * @param string                  $direction 'import' or 'export'.
     * @return array {
     *     @type bool   $valid
     *     @type array  $warnings  Non-critical issues.
     *     @type array  $errors    Critical issues.
     * }
     */
    public function validate_mapping( array $map, Providers\Data_Provider $provider, string $direction = 'import' ): array {
        $mapped_fields = array_filter( array_values( $map ) );
        $warnings      = [];
        $errors        = [];

        if ( empty( $mapped_fields ) ) {
            $errors[] = __( 'No fields are mapped. Please map at least one column.', 'pushrow-for-google-sheets' );
        }

        // For imports, check that we have enough fields to identify or create items.
        if ( 'import' === $direction ) {
            $provider_id = $provider->get_id();

            switch ( $provider_id ) {
                case 'posts':
                    if ( ! in_array( 'post_title', $mapped_fields, true ) && ! in_array( 'ID', $mapped_fields, true ) ) {
                        $errors[] = __( 'Posts import requires either "Post ID" or "Title" to be mapped.', 'pushrow-for-google-sheets' );
                    }
                    break;

                case 'wc_orders':
                    if ( ! in_array( 'order_id', $mapped_fields, true ) ) {
                        $warnings[] = __( 'Order ID is not mapped. Only existing orders can be updated during import.', 'pushrow-for-google-sheets' );
                    }
                    break;

                case 'wc_products':
                    if ( ! in_array( 'product_id', $mapped_fields, true ) && ! in_array( 'product_sku', $mapped_fields, true ) ) {
                        $warnings[] = __( 'Neither Product ID nor SKU is mapped. New products will be created for every row.', 'pushrow-for-google-sheets' );
                    }
                    break;

                case 'wc_customers':
                    if ( ! in_array( 'customer_id', $mapped_fields, true ) && ! in_array( 'email', $mapped_fields, true ) ) {
                        $errors[] = __( 'Customer import requires either "Customer ID" or "Email" to be mapped.', 'pushrow-for-google-sheets' );
                    }
                    break;
            }
        }

        // Check for duplicate mappings.
        $dupes = array_filter( array_count_values( $mapped_fields ), fn( $count ) => $count > 1 );
        if ( ! empty( $dupes ) ) {
            $warnings[] = sprintf(
                /* translators: %s: comma-separated list of duplicate field names */
                __( 'Duplicate field mappings detected: %s. Only the last column will be used.', 'pushrow-for-google-sheets' ),
                implode( ', ', array_keys( $dupes ) )
            );
        }

        return [
            'valid'    => empty( $errors ),
            'warnings' => $warnings,
            'errors'   => $errors,
        ];
    }

    /**
     * Apply field transformations during import.
     *
     * @param mixed  $value      The raw cell value.
     * @param array  $field      Field definition.
     * @param string $direction  'import' or 'export'.
     * @return mixed Transformed value.
     */
    public function transform_value( $value, array $field, string $direction = 'import' ) {
        if ( 'import' !== $direction ) {
            return $value;
        }

        switch ( $field['type'] ?? 'text' ) {
            case 'number':
                return is_numeric( $value ) ? floatval( $value ) : 0;

            case 'boolean':
                $truthy = [ '1', 'true', 'yes', 'on', 'y' ];
                return in_array( strtolower( trim( (string) $value ) ), $truthy, true );

            case 'date':
                // Handle various date formats.
                if ( is_numeric( $value ) ) {
                    // Google Sheets serial date number.
                    return $this->serial_date_to_mysql( $value );
                }
                $timestamp = strtotime( $value );
                return $timestamp ? wp_date( 'Y-m-d H:i:s', $timestamp ) : $value;

            case 'email':
                return sanitize_email( $value );

            case 'url':
                return esc_url_raw( $value );

            case 'text':
            default:
                return sanitize_text_field( $value );
        }
    }

    /**
     * Convert a Google Sheets serial date number to MySQL datetime.
     *
     * Google Sheets uses a serial number where 1 = Jan 1, 1900.
     *
     * @param float $serial
     * @return string MySQL datetime.
     */
    private function serial_date_to_mysql( float $serial ): string {
        // Google Sheets epoch: December 30, 1899.
        $unix_epoch = mktime( 0, 0, 0, 12, 30, 1899 );
        $timestamp  = $unix_epoch + ( $serial * 86400 );

        return wp_date( 'Y-m-d H:i:s', (int) $timestamp );
    }
}
