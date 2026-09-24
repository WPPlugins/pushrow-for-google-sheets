<?php
/**
 * Shared form submission handler.
 *
 * Provides a single static method to write a form submission row
 * to a Google Sheet — used by all form integrations (GF, WPForms,
 * CF7, Elementor).
 *
 * @package PushRowPro\Integrations
 */

namespace PushRowPro\Integrations;

use PushRowPro\Google_Sheets_Client;

defined( 'ABSPATH' ) || exit;

class Form_Sheets_Handler {

	/**
	 * Send a single form submission row to a Google Sheet.
	 *
	 * Writes headers on first use, formats the header row,
	 * sanitizes cell values, and appends the data row.
	 *
	 * @param string $spreadsheet_id Google Spreadsheet ID.
	 * @param string $sheet_tab      Sheet tab name.
	 * @param array  $headers        Column headers (e.g. ['Name', 'Email', 'Message']).
	 * @param array  $row            Row values in same order as headers.
	 * @return bool True on success.
	 * @throws \Exception On API failure.
	 */
	public static function send_to_sheet( string $spreadsheet_id, string $sheet_tab, array $headers, array $row ): bool {
		if ( empty( $spreadsheet_id ) || empty( $sheet_tab ) || empty( $headers ) || empty( $row ) ) {
			return false;
		}

		$client = new Google_Sheets_Client();

		if ( ! $client->is_connected() ) {
			throw new \Exception( 'Google account is not connected.' );
		}

		// Write headers on first use.
		$existing = $client->get_values( $spreadsheet_id, $sheet_tab . '!1:1' );

		if ( empty( $existing ) || empty( $existing[0] ) ) {
			$col_letter = Google_Sheets_Client::column_letter( count( $headers ) - 1 );
			$client->update_values(
				$spreadsheet_id,
				$sheet_tab . '!A1:' . $col_letter . '1',
				[ $headers ]
			);

			// Format header row (bold, background, freeze).
			try {
				$spreadsheet = $client->get_spreadsheet( $spreadsheet_id );
				$sheet_id    = 0;

				foreach ( $spreadsheet->getSheets() as $s ) {
					if ( $s->getProperties()->getTitle() === $sheet_tab ) {
						$sheet_id = $s->getProperties()->getSheetId();
						break;
					}
				}

				$client->format_header_row( $spreadsheet_id, $sheet_id, count( $headers ) );
			} catch ( \Exception $e ) {
				// Non-critical — formatting failure shouldn't block data write.
			}
		}

		// Sanitize and append the row.
		$sanitized  = Google_Sheets_Client::sanitize_rows( [ $row ] );
		$col_letter = Google_Sheets_Client::column_letter( count( $headers ) - 1 );
		$client->append_rows( $spreadsheet_id, $sheet_tab . '!A:' . $col_letter, $sanitized );

		return true;
	}
}
