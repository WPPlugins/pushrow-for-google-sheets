<?php
/**
 * Shared AJAX handlers for all form integrations.
 *
 * Registers AJAX endpoints for loading spreadsheets, loading tabs,
 * creating spreadsheets, and creating tabs — shared across GF, WPForms,
 * CF7, and Elementor integrations.
 *
 * @package PushRowPro\Integrations
 */

namespace PushRowPro\Integrations;

use PushRowPro\Google_Sheets_Client;

defined( 'ABSPATH' ) || exit;

class Form_Integration_Ajax {

	const NONCE_ACTION = 'pushrow_pro_form_ajax';

	/** @var bool */
	private static $registered = false;

	/**
	 * Register shared AJAX hooks (idempotent).
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		add_action( 'wp_ajax_pushrow_pro_form_get_sheets', [ __CLASS__, 'ajax_get_sheets' ] );
		add_action( 'wp_ajax_pushrow_pro_form_get_tabs', [ __CLASS__, 'ajax_get_tabs' ] );
		add_action( 'wp_ajax_pushrow_pro_form_create_spreadsheet', [ __CLASS__, 'ajax_create_spreadsheet' ] );
		add_action( 'wp_ajax_pushrow_pro_form_create_tab', [ __CLASS__, 'ajax_create_tab' ] );
	}

	/**
	 * Get a Google_Sheets_Client instance.
	 */
	private static function get_client(): Google_Sheets_Client {
		return new Google_Sheets_Client();
	}

	/**
	 * List spreadsheets from Google Drive.
	 */
	public static function ajax_get_sheets(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		$client = self::get_client();

		if ( ! $client->is_connected() ) {
			wp_send_json_error( [ 'message' => 'Google account is not connected. Please connect in PushRow Pro Settings.' ] );
		}

		try {
			$sheets = $client->list_spreadsheets( 50 );
			wp_send_json_success( [ 'sheets' => $sheets ] );
		} catch ( \Exception $e ) {
			wp_send_json_error( [ 'message' => 'Failed to load spreadsheets: ' . $e->getMessage() ] );
		}
	}

	/**
	 * Get tabs for a spreadsheet.
	 */
	public static function ajax_get_tabs(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		$spreadsheet_id = sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ?? '' ) );

		if ( empty( $spreadsheet_id ) ) {
			wp_send_json_error( [ 'message' => 'No spreadsheet ID provided.' ] );
		}

		$client = self::get_client();

		if ( ! $client->is_connected() ) {
			wp_send_json_error( [ 'message' => 'Google account is not connected. Please connect in PushRow Pro Settings.' ] );
		}

		try {
			$tabs = $client->get_sheet_tabs( $spreadsheet_id );
			wp_send_json_success( [ 'tabs' => $tabs ] );
		} catch ( \Exception $e ) {
			wp_send_json_error( [ 'message' => 'Failed to load tabs: ' . $e->getMessage() ] );
		}
	}

	/**
	 * Create a new spreadsheet.
	 */
	public static function ajax_create_spreadsheet(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );

		if ( empty( $name ) ) {
			wp_send_json_error( [ 'message' => 'Please enter a name.' ] );
		}

		$client = self::get_client();

		try {
			$id = $client->create_spreadsheet( $name );
			wp_send_json_success( [ 'id' => $id, 'name' => $name ] );
		} catch ( \Exception $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
	}

	/**
	 * Create a new tab in a spreadsheet.
	 */
	public static function ajax_create_tab(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ] );
		}

		$spreadsheet_id = sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ?? '' ) );
		$tab_name       = sanitize_text_field( wp_unslash( $_POST['tab_name'] ?? '' ) );

		if ( empty( $spreadsheet_id ) || empty( $tab_name ) ) {
			wp_send_json_error( [ 'message' => 'Spreadsheet ID and tab name are required.' ] );
		}

		$client = self::get_client();

		try {
			$client->add_sheet_tab( $spreadsheet_id, $tab_name );
			wp_send_json_success( [ 'title' => $tab_name ] );
		} catch ( \Exception $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
	}

	/**
	 * Render the spreadsheet/tab picker HTML (reusable across all integrations).
	 *
	 * @param string $spreadsheet_id Saved spreadsheet ID.
	 * @param string $spreadsheet_name Saved spreadsheet name.
	 * @param string $tab_name Saved tab name.
	 * @param string $input_prefix Prefix for hidden input name attributes.
	 */
	public static function render_picker_html( string $spreadsheet_id = '', string $spreadsheet_name = '', string $tab_name = 'Sheet1', string $input_prefix = 'pushrow-pro' ): void {
		$client    = self::get_client();
		$connected = $client->is_connected();

		if ( ! $connected ) {
			printf(
				'<div class="notice notice-warning inline" style="padding:12px"><p><strong>%s</strong></p><p><a href="%s" class="button">%s</a></p></div>',
				esc_html__( 'Google account not connected.', 'pushrow-for-google-sheets' ),
				esc_url( admin_url( 'admin.php?page=pushrow-pro#/settings' ) ),
				esc_html__( 'Go to PushRow Pro Settings', 'pushrow-for-google-sheets' )
			);
			return;
		}
		?>
		<div class="pushrow-pro-picker-wrap"
			data-ajax-url="<?php echo esc_attr( admin_url( 'admin-ajax.php' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">

			<!-- Hidden fields for form persistence -->
			<input type="hidden" class="pushrow-pro-hidden-ss-id"
				name="<?php echo esc_attr( $input_prefix ); ?>[spreadsheet_id]"
				value="<?php echo esc_attr( $spreadsheet_id ); ?>" />
			<input type="hidden" class="pushrow-pro-hidden-ss-name"
				name="<?php echo esc_attr( $input_prefix ); ?>[spreadsheet_name]"
				value="<?php echo esc_attr( $spreadsheet_name ); ?>" />
			<input type="hidden" class="pushrow-pro-hidden-tab"
				name="<?php echo esc_attr( $input_prefix ); ?>[sheet_tab_name]"
				value="<?php echo esc_attr( $tab_name ); ?>" />

			<!-- Spreadsheet Picker -->
			<div style="margin-bottom:16px">
				<label style="display:block;font-weight:600;margin-bottom:4px">
					<?php esc_html_e( 'Google Spreadsheet', 'pushrow-for-google-sheets' ); ?>
				</label>
				<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
					<select class="pushrow-pro-sheet-select" style="min-width:280px">
						<option value="">— <?php esc_html_e( 'Select a Spreadsheet', 'pushrow-for-google-sheets' ); ?> —</option>
						<option value="__new__">+ <?php esc_html_e( 'Create New Spreadsheet', 'pushrow-for-google-sheets' ); ?></option>
						<?php if ( $spreadsheet_id ) : ?>
							<option value="<?php echo esc_attr( $spreadsheet_id ); ?>" selected>
								<?php echo esc_html( $spreadsheet_name ?: $spreadsheet_id ); ?>
							</option>
						<?php endif; ?>
					</select>
					<button type="button" class="button pushrow-pro-load-sheets">
						<?php esc_html_e( 'Load Sheets', 'pushrow-for-google-sheets' ); ?>
					</button>
				</div>
				<p class="description" style="margin-top:6px">
					<?php esc_html_e( 'Or paste a spreadsheet URL or ID:', 'pushrow-for-google-sheets' ); ?>
				</p>
				<input type="text" class="pushrow-pro-sheet-url regular-text"
					value="<?php echo esc_attr( $spreadsheet_id ); ?>"
					placeholder="https://docs.google.com/spreadsheets/d/xxxxx/edit"
					style="width:100%;max-width:500px;margin-top:4px">
				<div class="pushrow-pro-sheet-status" style="margin-top:6px"></div>
			</div>

			<!-- Tab Picker -->
			<div>
				<label style="display:block;font-weight:600;margin-bottom:4px">
					<?php esc_html_e( 'Sheet Tab', 'pushrow-for-google-sheets' ); ?>
				</label>
				<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
					<select class="pushrow-pro-tab-select" style="min-width:200px">
						<option value="<?php echo esc_attr( $tab_name ); ?>" selected>
							<?php echo esc_html( $tab_name ); ?>
						</option>
					</select>
					<button type="button" class="button pushrow-pro-load-tabs">
						<?php esc_html_e( 'Load Tabs', 'pushrow-for-google-sheets' ); ?>
					</button>
					<button type="button" class="button pushrow-pro-create-tab">
						+ <?php esc_html_e( 'New Tab', 'pushrow-for-google-sheets' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}
}
