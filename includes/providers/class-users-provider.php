<?php
/**
 * Users Data Provider.
 *
 * Exports WordPress users and their profile data to Google Sheets.
 *
 * @package PushRowPro\Providers
 */

namespace PushRowPro\Providers;

defined( 'ABSPATH' ) || exit;

class Users_Provider implements Data_Provider {

	public function get_id(): string {
		return 'users';
	}

	public function get_label(): string {
		return __( 'Users', 'pushrow-for-google-sheets' );
	}

	public function get_description(): string {
		return __( 'Sync WordPress users, roles, and profile data with Google Sheets.', 'pushrow-for-google-sheets' );
	}

	public function get_icon(): string {
		return 'dashicons-admin-users';
	}

	public function is_available(): bool {
		return true; // Always available.
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_fields(): array {
		$fields = [
			[ 'key' => 'ID',              'label' => __( 'User ID', 'pushrow-for-google-sheets' ),        'type' => 'number', 'group' => 'Core',    'default' => true ],
			[ 'key' => 'user_login',       'label' => __( 'Username', 'pushrow-for-google-sheets' ),       'type' => 'text',   'group' => 'Core',    'default' => true ],
			[ 'key' => 'user_email',       'label' => __( 'Email', 'pushrow-for-google-sheets' ),          'type' => 'email',  'group' => 'Core',    'default' => true ],
			[ 'key' => 'display_name',     'label' => __( 'Display Name', 'pushrow-for-google-sheets' ),   'type' => 'text',   'group' => 'Core',    'default' => true ],
			[ 'key' => 'first_name',       'label' => __( 'First Name', 'pushrow-for-google-sheets' ),     'type' => 'text',   'group' => 'Core',    'default' => true ],
			[ 'key' => 'last_name',        'label' => __( 'Last Name', 'pushrow-for-google-sheets' ),      'type' => 'text',   'group' => 'Core',    'default' => true ],
			[ 'key' => 'user_nicename',    'label' => __( 'Nicename / Slug', 'pushrow-for-google-sheets' ),'type' => 'text',   'group' => 'Core',    'default' => false ],
			[ 'key' => 'user_url',         'label' => __( 'Website URL', 'pushrow-for-google-sheets' ),    'type' => 'url',    'group' => 'Core',    'default' => false ],
			[ 'key' => 'user_registered',  'label' => __( 'Registration Date', 'pushrow-for-google-sheets' ), 'type' => 'date', 'group' => 'Core',  'default' => true ],
			[ 'key' => 'role',             'label' => __( 'Role', 'pushrow-for-google-sheets' ),           'type' => 'text',   'group' => 'Core',    'default' => true ],
			[ 'key' => 'description',      'label' => __( 'Bio / Description', 'pushrow-for-google-sheets' ), 'type' => 'text', 'group' => 'Profile', 'default' => false ],
			[ 'key' => 'locale',           'label' => __( 'Locale', 'pushrow-for-google-sheets' ),         'type' => 'text',   'group' => 'Profile', 'default' => false ],
		];

		/**
		 * Filter the available fields for the Users provider.
		 *
		 * @param array $fields
		 */
		return apply_filters( 'pushrow_pro_users_provider_fields', $fields );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_filters(): array {
		global $wp_roles;
		$roles   = $wp_roles->get_names();
		$options = [ [ 'value' => '', 'label' => __( 'All Roles', 'pushrow-for-google-sheets' ) ] ];

		foreach ( $roles as $slug => $label ) {
			$options[] = [ 'value' => $slug, 'label' => translate_user_role( $label ) ];
		}

		return [
			[ 'key' => 'role',      'label' => __( 'Role', 'pushrow-for-google-sheets' ),            'type' => 'select', 'options' => $options, 'required' => false ],
			[ 'key' => 'date_from', 'label' => __( 'Registered From', 'pushrow-for-google-sheets' ), 'type' => 'date',   'options' => [],       'required' => false ],
			[ 'key' => 'date_to',   'label' => __( 'Registered To', 'pushrow-for-google-sheets' ),   'type' => 'date',   'options' => [],       'required' => false ],
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_data( array $args = [] ): array {
		$fields   = $args['fields'] ?? array_column( $this->get_fields(), 'key' );
		$per_page = $args['per_page'] ?? 50;
		$page     = $args['page'] ?? 1;
		$order_by = $args['order_by'] ?? 'ID';
		$order    = $args['order'] ?? 'ASC';
		$filters  = $args['filters'] ?? [];

		$query_args = [
			'number'  => $per_page,
			'paged'   => $page,
			'orderby' => $order_by,
			'order'   => $order,
		];

		// Apply role filter.
		if ( ! empty( $filters['role'] ) ) {
			$query_args['role'] = sanitize_text_field( $filters['role'] );
		}

		// Apply search filter.
		if ( ! empty( $filters['search'] ) ) {
			$query_args['search']         = '*' . sanitize_text_field( $filters['search'] ) . '*';
			$query_args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
		}

		// Apply date filters on user_registered.
		$date_query = [];
		if ( ! empty( $filters['date_from'] ) ) {
			$date_query[] = [
				'after'     => sanitize_text_field( $filters['date_from'] ),
				'inclusive' => true,
			];
		}
		if ( ! empty( $filters['date_to'] ) ) {
			$date_query[] = [
				'before'    => sanitize_text_field( $filters['date_to'] ),
				'inclusive' => true,
			];
		}
		if ( ! empty( $date_query ) ) {
			$query_args['date_query'] = $date_query;
		}

		$query   = new \WP_User_Query( $query_args );
		$users   = $query->get_results();
		$total   = $query->get_total();
		$headers = [];
		$rows    = [];

		// Build headers from selected fields.
		$all_fields = $this->get_fields();
		$field_map  = [];
		foreach ( $all_fields as $f ) {
			$field_map[ $f['key'] ] = $f['label'];
		}
		foreach ( $fields as $key ) {
			$headers[] = $field_map[ $key ] ?? $key;
		}

		// Build rows.
		foreach ( $users as $user ) {
			$row = [];
			foreach ( $fields as $key ) {
				$row[] = $this->get_field_value( $user, $key );
			}
			$rows[] = $row;
		}

		return [
			'headers' => $headers,
			'rows'    => $rows,
			'total'   => $total,
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function import_item( array $row_data, array $field_map ) {
		// Import not supported yet.
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_sync_hooks(): array {
		return [
			[
				'hook'     => 'user_register',
				'args'     => 1,
				'trigger'  => 'create',
				'callback' => function ( $user_id ) {
					return $user_id;
				},
			],
			[
				'hook'     => 'profile_update',
				'args'     => 1,
				'trigger'  => 'update',
				'callback' => function ( $user_id ) {
					return $user_id;
				},
			],
			[
				'hook'     => 'delete_user',
				'args'     => 1,
				'trigger'  => 'delete',
				'callback' => function ( $user_id ) {
					return $user_id;
				},
			],
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_available_triggers(): array {
		return [
			[ 'key' => 'create', 'label' => __( 'When a user is registered', 'pushrow-for-google-sheets' ) ],
			[ 'key' => 'update', 'label' => __( 'When a user profile is updated', 'pushrow-for-google-sheets' ) ],
			[ 'key' => 'delete', 'label' => __( 'When a user is deleted', 'pushrow-for-google-sheets' ) ],
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_item_data( int $item_id, array $fields = [] ): array {
		$user = get_userdata( $item_id );
		if ( ! $user ) {
			return [];
		}

		if ( empty( $fields ) ) {
			$fields = array_column( $this->get_fields(), 'key' );
		}

		$row = [];
		foreach ( $fields as $key ) {
			$row[] = $this->get_field_value( $user, $key );
		}

		return $row;
	}

	/**
	 * Extract a field value from a WP_User object.
	 *
	 * @param \WP_User $user  User object.
	 * @param string   $key   Field key.
	 * @return mixed
	 */
	private function get_field_value( \WP_User $user, string $key ) {
		switch ( $key ) {
			case 'ID':
				return $user->ID;

			case 'user_login':
				return $user->user_login;

			case 'user_email':
				return $user->user_email;

			case 'display_name':
				return $user->display_name;

			case 'first_name':
				return get_user_meta( $user->ID, 'first_name', true );

			case 'last_name':
				return get_user_meta( $user->ID, 'last_name', true );

			case 'user_nicename':
				return $user->user_nicename;

			case 'user_url':
				return $user->user_url;

			case 'user_registered':
				return $user->user_registered;

			case 'role':
				return implode( ', ', $user->roles );

			case 'description':
				return get_user_meta( $user->ID, 'description', true );

			case 'locale':
				return get_user_locale( $user->ID );

			default:
				// Try user meta as fallback.
				$meta = get_user_meta( $user->ID, $key, true );
				return is_array( $meta ) ? wp_json_encode( $meta ) : $meta;
		}
	}
}
