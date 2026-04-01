<?php
/**
 * Contact Form 7 integration for Google Sheets.
 *
 * Adds a "Google Sheets" tab to the CF7 form editor,
 * allowing per-form spreadsheet connection and field mapping.
 *
 * @package Pushrow\Integrations
 */

namespace Pushrow\Integrations;

use Pushrow\Google_Sheets_Client;

defined( 'ABSPATH' ) || exit;

class CF7_Sheets {

	/** Post meta key for storing settings. */
	const META_KEY = '_pushrow_settings';

	/**
	 * Initialize hooks.
	 */
	public function init(): void {
		// Register shared AJAX handlers (idempotent).
		Form_Integration_Ajax::register();

		// Editor panel.
		add_filter( 'wpcf7_editor_panels', [ $this, 'add_editor_panel' ] );

		// Save settings.
		add_action( 'wpcf7_after_save', [ $this, 'save_settings' ] );

		// Admin assets.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );

		// Use wpcf7_submit (2 args) so we can capture submissions regardless of
		// whether CF7 mail delivery succeeded. wpcf7_mail_sent only fires when
		// the email is sent — which breaks Sheets sync in environments where mail
		// is not configured (e.g. local dev). We filter to valid statuses below.
		add_action( 'wpcf7_submit', [ $this, 'process_submission' ], 10, 2 );

		// Skip CF7 email for forms that have "skip_mail" enabled.
		// wpcf7_skip_mail returning true causes CF7 to treat the submission as
		// mail_sent (success) without attempting email delivery.
		add_filter( 'wpcf7_skip_mail', [ $this, 'maybe_skip_mail' ], 10, 2 );
	}

	/**
	 * Skip CF7 email notification when the per-form "skip_mail" setting is on.
	 *
	 * @param bool               $skip         Current skip value.
	 * @param \WPCF7_ContactForm $contact_form CF7 form.
	 * @return bool
	 */
	public function maybe_skip_mail( $skip, $contact_form ): bool {
		if ( $skip ) {
			return true; // Already skipped by something else.
		}
		$settings = $this->get_settings( $contact_form->id() );
		return ! empty( $settings['enable'] ) && ! empty( $settings['skip_mail'] );
	}

	/**
	 * Add "Google Sheets" tab to CF7 editor.
	 *
	 * @param array $panels Existing panels.
	 * @return array
	 */
	public function add_editor_panel( $panels ): array {
		$panels['pushrow-for-google-sheets'] = [
			'title'    => esc_html__( 'Google Sheets', 'pushrow-for-google-sheets' ),
			'callback' => [ $this, 'render_panel' ],
		];
		return $panels;
	}

	/**
	 * Render the Google Sheets panel in CF7 editor.
	 *
	 * @param \WPCF7_ContactForm $contact_form CF7 form object.
	 */
	public function render_panel( $contact_form ): void {
		$post_id  = $contact_form->id();
		$settings = $this->get_settings( $post_id );
		$client   = new Google_Sheets_Client();

		echo '<h2>' . esc_html__( 'Google Sheets', 'pushrow-for-google-sheets' ) . '</h2>';

		if ( ! $client->is_connected() ) {
			printf(
				'<div class="notice notice-warning inline" style="padding:12px"><p><strong>%s</strong></p><p><a href="%s" class="button">%s</a></p></div>',
				esc_html__( 'Google account not connected. Connect your Google account in Pushrow settings first.', 'pushrow-for-google-sheets' ),
				esc_url( admin_url( 'admin.php?page=pushrow-for-google-sheets#/settings' ) ),
				esc_html__( 'Go to Pushrow Settings', 'pushrow-for-google-sheets' )
			);
			return;
		}

		echo '<fieldset>';

		// Enable toggle.
		printf(
			'<p><label><input type="checkbox" name="pushrow[enable]" value="1" %s /> %s</label></p>',
			checked( $settings['enable'] ?? '', '1', false ),
			esc_html__( 'Enable Google Sheets Sync', 'pushrow-for-google-sheets' )
		);

		// Spreadsheet/Tab picker.
		echo '<div style="margin-top:15px">';
		Form_Integration_Ajax::render_picker_html(
			$settings['spreadsheet_id'] ?? '',
			$settings['spreadsheet_name'] ?? '',
			$settings['sheet_tab_name'] ?? 'Sheet1',
			'pushrow-for-google-sheets'
		);
		echo '</div>';

		// Field mapping.
		echo '<div style="margin-top:20px">';
		echo '<h3>' . esc_html__( 'Field Mapping', 'pushrow-for-google-sheets' ) . '</h3>';
		echo '<p class="description">';
		echo esc_html__( 'Map your form mail-tags to Google Sheet columns. The column header name is customizable.', 'pushrow-for-google-sheets' );
		echo '</p>';

		$this->render_field_mapping( $contact_form, $settings );

		echo '</div>';

		// Include metadata.
		printf(
			'<p style="margin-top:15px"><label><input type="checkbox" name="pushrow[include_meta]" value="1" %s /> %s</label></p>',
			checked( $settings['include_meta'] ?? '', '1', false ),
			esc_html__( 'Include Entry Date and IP Address', 'pushrow-for-google-sheets' )
		);

		// Skip mail option.
		printf(
			'<p style="margin-top:8px"><label><input type="checkbox" name="pushrow[skip_mail]" value="1" %s /> %s</label></p>',
			checked( $settings['skip_mail'] ?? '', '1', false ),
			esc_html__( 'Skip CF7 email notification (show success message even without email)', 'pushrow-for-google-sheets' )
		);
		echo '<p class="description" style="margin-top:4px">' . esc_html__( 'Use this when Google Sheets is your only destination and email delivery is not needed or not configured.', 'pushrow-for-google-sheets' ) . '</p>';

		echo '</fieldset>';
	}

	/**
	 * Render field mapping table.
	 *
	 * @param \WPCF7_ContactForm $contact_form CF7 form.
	 * @param array              $settings     Saved settings.
	 */
	private function render_field_mapping( $contact_form, array $settings ): void {
		$tags    = $contact_form->scan_form_tags();
		$mapping = $settings['field_map'] ?? [];

		if ( empty( $tags ) ) {
			echo '<p><em>' . esc_html__( 'Add fields to your form first.', 'pushrow-for-google-sheets' ) . '</em></p>';
			return;
		}

		echo '<table class="widefat" style="max-width:600px;margin-top:10px">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Form Tag', 'pushrow-for-google-sheets' ) . '</th>';
		echo '<th>' . esc_html__( 'Sheet Column Header', 'pushrow-for-google-sheets' ) . '</th>';
		echo '<th>' . esc_html__( 'Sync', 'pushrow-for-google-sheets' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $tags as $tag ) {
			// Skip non-input tags (submit buttons, etc.).
			if ( empty( $tag->name ) ) {
				continue;
			}

			$tag_name   = $tag->name;
			$saved_col  = $mapping[ $tag_name ]['column'] ?? $tag_name;
			$saved_on   = $mapping[ $tag_name ]['enabled'] ?? '1';

			echo '<tr>';
			echo '<td><code>[' . esc_html( $tag_name ) . ']</code></td>';
			printf(
				'<td><input type="text" name="pushrow[field_map][%s][column]" value="%s" class="regular-text" style="width:100%%"></td>',
				esc_attr( $tag_name ),
				esc_attr( $saved_col )
			);
			printf(
				'<td><input type="checkbox" name="pushrow[field_map][%s][enabled]" value="1" %s></td>',
				esc_attr( $tag_name ),
				checked( $saved_on, '1', false )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Save settings when CF7 form is saved.
	 *
	 * @param \WPCF7_ContactForm $contact_form CF7 form object.
	 */
	public function save_settings( $contact_form ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- CF7 handles nonce.
		if ( ! isset( $_POST['pushrow-for-google-sheets'] ) || ! is_array( $_POST['pushrow-for-google-sheets'] ) ) {
			return;
		}

		$raw      = wp_unslash( $_POST['pushrow-for-google-sheets'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$settings = [];

		$settings['enable']           = ! empty( $raw['enable'] ) ? '1' : '';
		$settings['spreadsheet_id']   = sanitize_text_field( $raw['spreadsheet_id'] ?? '' );
		$settings['spreadsheet_name'] = sanitize_text_field( $raw['spreadsheet_name'] ?? '' );
		$settings['sheet_tab_name']   = sanitize_text_field( $raw['sheet_tab_name'] ?? '' );
		$settings['include_meta']     = ! empty( $raw['include_meta'] ) ? '1' : '';
		$settings['skip_mail']        = ! empty( $raw['skip_mail'] ) ? '1' : '';

		// Sanitize field mapping.
		$field_map = [];
		if ( ! empty( $raw['field_map'] ) && is_array( $raw['field_map'] ) ) {
			foreach ( $raw['field_map'] as $tag_name => $map ) {
				$field_map[ sanitize_text_field( $tag_name ) ] = [
					'column'  => sanitize_text_field( $map['column'] ?? '' ),
					'enabled' => ! empty( $map['enabled'] ) ? '1' : '',
				];
			}
		}
		$settings['field_map'] = $field_map;

		// phpcs:enable

		update_post_meta( $contact_form->id(), self::META_KEY, $settings );
	}

	/**
	 * Enqueue admin assets on CF7 pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ): void {
		// CF7 editor pages: toplevel_page_wpcf7 and wpcf7_page_wpcf7-new.
		if ( ! in_array( $hook, [ 'toplevel_page_wpcf7', 'contact_page_wpcf7-new' ], true ) ) {
			return;
		}

		wp_enqueue_script(
			'pushrow_form_integration',
			PUSHROW_PLUGIN_URL . 'assets/js/pushrow-form-integration.js',
			[ 'jquery' ],
			PUSHROW_VERSION . '.' . time(),
			true
		);
	}

	/**
	 * Process form submission — send data to Google Sheet.
	 *
	 * Hooked to `wpcf7_submit` (2 args). We accept both `mail_sent` and
	 * `mail_failed` statuses so that Sheets sync works even when CF7 cannot
	 * deliver the notification email (e.g. local environments without SMTP).
	 * Spam, validation failures, and aborted submissions are excluded.
	 *
	 * @param \WPCF7_ContactForm $contact_form CF7 form.
	 * @param array              $result       Submission result with 'status' key.
	 */
	public function process_submission( $contact_form, array $result = [] ): void {
		// Only process genuinely submitted forms — not spam or validation failures.
		$valid_statuses = [ 'mail_sent', 'mail_failed' ];
		if ( ! in_array( $result['status'] ?? '', $valid_statuses, true ) ) {
			return;
		}

		try {
			$settings = $this->get_settings( $contact_form->id() );

			if ( empty( $settings['enable'] ) ) {
				return;
			}

			$spreadsheet_id = $settings['spreadsheet_id'] ?? '';
			$sheet_tab      = $settings['sheet_tab_name'] ?? '';
			$field_map      = $settings['field_map'] ?? [];

			if ( empty( $spreadsheet_id ) || empty( $sheet_tab ) ) {
				return;
			}

			$submission = \WPCF7_Submission::get_instance();

			if ( ! $submission ) {
				return;
			}

			$posted_data = $submission->get_posted_data();
			$headers     = [];
			$row         = [];

			foreach ( $field_map as $tag_name => $map ) {
				if ( empty( $map['enabled'] ) ) {
					continue;
				}

				$col_name = ! empty( $map['column'] ) ? $map['column'] : $tag_name;
				$value    = $posted_data[ $tag_name ] ?? '';

				// CF7 may return arrays for checkboxes/multi-selects.
				if ( is_array( $value ) ) {
					$value = implode( ', ', $value );
				}

				$headers[] = $col_name;
				$row[]     = $value;
			}

			// Include metadata if enabled.
			if ( ! empty( $settings['include_meta'] ) ) {
				$headers = array_merge( $headers, [ 'Date', 'IP' ] );
				$row     = array_merge( $row, [
					current_time( 'mysql' ),
					isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				] );
			}

			if ( empty( $row ) ) {
				return;
			}

			Form_Sheets_Handler::send_to_sheet( $spreadsheet_id, $sheet_tab, $headers, $row );

		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Silently fail — CF7 form submission should not be interrupted by sync errors.
		}
	}

	/**
	 * Get saved settings for a CF7 form.
	 *
	 * @param int $post_id CF7 form post ID.
	 * @return array
	 */
	private function get_settings( int $post_id ): array {
		$settings = get_post_meta( $post_id, self::META_KEY, true );
		return is_array( $settings ) ? $settings : [];
	}
}
