<?php
/**
 * Google Sheets API Client.
 *
 * Handles OAuth 2.0 authentication, token management, and all
 * Sheets API operations (read, write, append, batch update, create).
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Google_Sheets_Client {

    /** Option keys for storing credentials and tokens. */
    const OPTION_CREDENTIALS = 'pushrow_pro_google_credentials';
    const OPTION_ACCESS_TOKEN = 'pushrow_pro_google_access_token';

    /** Transient key holding the pending OAuth state token. */
    const TRANSIENT_OAUTH_STATE = 'pushrow_pro_oauth_state';

    /** How long a pending OAuth state stays valid. */
    const OAUTH_STATE_TTL = 900; // 15 minutes.

    /** Google API scopes. */
    const SCOPES = [
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/drive.metadata.readonly',
    ];

    /** Max retry attempts for API calls. */
    const MAX_RETRIES = 3;

    /** @var \Google\Client|null */
    private $client = null;

    /** @var \Google\Service\Sheets|null */
    private $sheets_service = null;

    /** @var \Google\Service\Drive|null */
    private $drive_service = null;

    // ─── Configuration ───────────────────────────────────────────────

    /**
     * Save Google API credentials (Client ID, Client Secret).
     *
     * @param string $client_id     Google OAuth Client ID.
     * @param string $client_secret Google OAuth Client Secret.
     * @return bool
     */
    public function save_credentials( string $client_id, string $client_secret ): bool {
        $credentials = [
            'client_id'     => sanitize_text_field( $client_id ),
            'client_secret' => sanitize_text_field( $client_secret ),
        ];

        return update_option( self::OPTION_CREDENTIALS, $credentials );
    }

    /**
     * Get stored credentials.
     *
     * @return array|false
     */
    public function get_credentials() {
        return get_option( self::OPTION_CREDENTIALS, false );
    }

    /**
     * Check if credentials are configured.
     *
     * @return bool
     */
    public function has_credentials(): bool {
        $creds = $this->get_credentials();
        return ! empty( $creds['client_id'] ) && ! empty( $creds['client_secret'] );
    }

    /**
     * Check if we have a valid (or refreshable) access token.
     *
     * @return bool
     */
    public function is_connected(): bool {
        $token = $this->load_access_token();
        if ( empty( $token ) ) {
            return false;
        }

        // Try to build the client — it will refresh if needed.
        try {
            $client = $this->get_client();
            return ! $client->isAccessTokenExpired() || ! empty( $client->getRefreshToken() );
        } catch ( \Exception $e ) {
            return false;
        }
    }

    // ─── OAuth Flow ──────────────────────────────────────────────────

    /**
     * Build the Google Client instance.
     *
     * @return \Google\Client
     * @throws \Exception If credentials are not configured.
     */
    public function get_client(): \Google\Client {
        if ( $this->client ) {
            return $this->client;
        }

        if ( ! class_exists( '\Google\Client' ) ) {
            throw new \Exception(
                __( 'Google API Client library is not installed. Please run composer install.', 'pushrow-for-google-sheets' )
            );
        }

        $creds = $this->get_credentials();
        if ( empty( $creds['client_id'] ) || empty( $creds['client_secret'] ) ) {
            throw new \Exception(
                __( 'Google API credentials are not configured.', 'pushrow-for-google-sheets' )
            );
        }

        $this->client = new \Google\Client();
        $this->client->setApplicationName( 'PushRow for Google Sheets Pro' );
        $this->client->setClientId( $creds['client_id'] );
        $this->client->setClientSecret( $creds['client_secret'] );
        $this->client->setRedirectUri( $this->get_redirect_uri() );
        $this->client->setScopes( self::SCOPES );
        $this->client->setAccessType( 'offline' );
        $this->client->setPrompt( 'consent' );

        // Load stored token (decrypted).
        $token = $this->load_access_token();
        if ( ! empty( $token ) ) {
            $this->client->setAccessToken( $token );

            // Refresh if expired.
            if ( $this->client->isAccessTokenExpired() && $this->client->getRefreshToken() ) {
                $this->client->fetchAccessTokenWithRefreshToken( $this->client->getRefreshToken() );
                $this->save_access_token( $this->client->getAccessToken() );
            }
        }

        return $this->client;
    }

    /**
     * Get the OAuth redirect URI (points to our REST API callback endpoint).
     *
     * @return string
     */
    public function get_redirect_uri(): string {
        return rest_url( 'pushrow/v1/auth/callback' );
    }

    /**
     * Generate the Google OAuth authorization URL.
     *
     * A single-use `state` token is generated and stored server-side. Google
     * echoes it back to the callback, which is a public endpoint (the browser
     * arrives from Google without our REST nonce). Verifying the state is what
     * proves the callback belongs to an authorization this site actually
     * started — without it, anyone could POST an attacker-owned auth code to
     * the callback and bind the site to their Google account.
     *
     * @return string
     * @throws \Exception
     */
    public function get_auth_url(): string {
        $client = $this->get_client();
        $client->setState( $this->create_oauth_state() );

        return $client->createAuthUrl();
    }

    /**
     * Create and persist a single-use OAuth state token.
     *
     * @return string The raw token to send to Google.
     */
    private function create_oauth_state(): string {
        $token = wp_generate_password( 40, false );

        set_transient(
            self::TRANSIENT_OAUTH_STATE,
            [
                'hash'    => hash( 'sha256', $token ),
                'user_id' => get_current_user_id(),
            ],
            self::OAUTH_STATE_TTL
        );

        return $token;
    }

    /**
     * Verify the `state` value returned by Google against the stored token.
     *
     * The state is consumed on the first check, so a replayed callback fails.
     *
     * @param string $state State value from the callback request.
     * @return bool
     */
    public function verify_oauth_state( string $state ): bool {
        $stored = get_transient( self::TRANSIENT_OAUTH_STATE );
        delete_transient( self::TRANSIENT_OAUTH_STATE );

        if ( empty( $stored['hash'] ) || '' === $state ) {
            return false;
        }

        if ( ! hash_equals( $stored['hash'], hash( 'sha256', $state ) ) ) {
            return false;
        }

        // The administrator who started the flow must still be allowed to connect.
        return ! empty( $stored['user_id'] )
            && user_can( (int) $stored['user_id'], 'manage_options' );
    }

    /**
     * Handle the OAuth callback — exchange code for tokens.
     *
     * @param string $auth_code Authorization code from Google.
     * @return bool
     * @throws \Exception
     */
    public function handle_auth_callback( string $auth_code ): bool {
        $client = $this->get_client();
        $token  = $client->fetchAccessTokenWithAuthCode( $auth_code );

        if ( isset( $token['error'] ) ) {
            throw new \Exception(
                sprintf( 'Google OAuth error: %s', $token['error_description'] ?? $token['error'] )
            );
        }

        $this->save_access_token( $token );
        $client->setAccessToken( $token );

        return true;
    }

    /**
     * Save the access token to the database (encrypted).
     *
     * @param array $token
     * @return bool
     */
    private function save_access_token( array $token ): bool {
        $encrypted = self::encrypt_data( wp_json_encode( $token ) );
        return update_option( self::OPTION_ACCESS_TOKEN, $encrypted );
    }

    /**
     * Load the access token from the database (decrypted).
     *
     * @return array|null
     */
    private function load_access_token(): ?array {
        $stored = get_option( self::OPTION_ACCESS_TOKEN );
        if ( empty( $stored ) ) {
            return null;
        }

        // Handle legacy unencrypted tokens (plain array).
        if ( is_array( $stored ) ) {
            // Re-save encrypted for future loads.
            $this->save_access_token( $stored );
            return $stored;
        }

        $decrypted = self::decrypt_data( $stored );
        if ( ! $decrypted ) {
            return null;
        }

        $token = json_decode( $decrypted, true );
        if ( ! is_array( $token ) ) {
            return null;
        }

        // Transparently upgrade tokens stored in the pre-HMAC format.
        if ( 0 !== strpos( (string) $stored, 'v2|' ) ) {
            $this->save_access_token( $token );
        }

        return $token;
    }

    /**
     * Derive the encryption key from the site's auth salt.
     */
    private static function encryption_key(): string {
        return hash( 'sha256', wp_salt( 'auth' ), true );
    }

    /**
     * Derive a separate key for the integrity tag.
     *
     * Signing and encrypting with the same key is avoidable, so the MAC key is
     * derived from a different salt.
     */
    private static function mac_key(): string {
        return hash( 'sha256', wp_salt( 'secure_auth' ) . '|pushrow-token-mac', true );
    }

    /**
     * Encrypt data using AES-256-CBC with an appended HMAC.
     *
     * The tag lets decrypt_data() reject modified ciphertext instead of
     * returning attacker-influenced plaintext (CBC alone is malleable).
     *
     * @param string $data
     * @return string Base64-encoded encrypted string.
     */
    private static function encrypt_data( string $data ): string {
        $iv      = openssl_random_pseudo_bytes( 16 );
        $cipher  = openssl_encrypt( $data, 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );
        $payload = $iv . $cipher;
        $mac     = hash_hmac( 'sha256', $payload, self::mac_key(), true );

        // 'v2|' marks the authenticated format; older values decrypt via the
        // legacy path below so existing connections keep working.
        return 'v2|' . base64_encode( $payload . $mac );
    }

    /**
     * Decrypt data encrypted with encrypt_data().
     *
     * @param string $data Base64-encoded encrypted string.
     * @return string|false
     */
    private static function decrypt_data( string $data ) {
        $is_v2 = 0 === strpos( $data, 'v2|' );
        $raw   = base64_decode( $is_v2 ? substr( $data, 3 ) : $data, true );

        if ( false === $raw || strlen( $raw ) < 17 ) {
            return false;
        }

        if ( $is_v2 ) {
            if ( strlen( $raw ) < 49 ) { // 16 IV + 1 block + 32 MAC.
                return false;
            }

            $mac     = substr( $raw, -32 );
            $payload = substr( $raw, 0, -32 );

            if ( ! hash_equals( hash_hmac( 'sha256', $payload, self::mac_key(), true ), $mac ) ) {
                return false;
            }

            $raw = $payload;
        }

        $iv     = substr( $raw, 0, 16 );
        $cipher = substr( $raw, 16 );

        return openssl_decrypt( $cipher, 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );
    }

    /**
     * Disconnect — remove stored tokens.
     *
     * @return bool
     */
    public function disconnect(): bool {
        // Delete the local token FIRST so disconnect always succeeds,
        // even if the Google revocation call hangs or fails.
        $token = $this->load_access_token();

        delete_option( self::OPTION_ACCESS_TOKEN );
        $this->client         = null;
        $this->sheets_service = null;
        $this->drive_service  = null;

        // Best-effort: revoke the token at Google (non-blocking failure is OK).
        if ( ! empty( $token['access_token'] ) ) {
            wp_remote_post( 'https://oauth2.googleapis.com/revoke', [
                'body'    => [ 'token' => $token['access_token'] ],
                'timeout' => 5,
            ] );
        }

        return true;
    }

    // ─── Service Instances ───────────────────────────────────────────

    /**
     * Get Google Sheets service.
     *
     * @return \Google\Service\Sheets
     * @throws \Exception
     */
    public function sheets(): \Google\Service\Sheets {
        if ( ! $this->sheets_service ) {
            $this->sheets_service = new \Google\Service\Sheets( $this->get_client() );
        }
        return $this->sheets_service;
    }

    /**
     * Get Google Drive service (for creating spreadsheets in specific folders).
     *
     * @return \Google\Service\Drive
     * @throws \Exception
     */
    public function drive(): \Google\Service\Drive {
        if ( ! $this->drive_service ) {
            $this->drive_service = new \Google\Service\Drive( $this->get_client() );
        }
        return $this->drive_service;
    }

    // ─── Retry Wrapper ────────────────────────────────────────────────

    /**
     * Execute a callable with exponential backoff retry on transient errors.
     *
     * Retries on 429 (rate limit), 500, and 503 errors from Google.
     *
     * @param callable $fn
     * @return mixed
     * @throws \Exception
     */
    private function retry( callable $fn ) {
        $last_exception = null;

        for ( $attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++ ) {
            try {
                return $fn();
            } catch ( \Google\Service\Exception $e ) {
                $last_exception = $e;
                $code = $e->getCode();

                // Only retry on rate limit or server errors.
                if ( ! in_array( $code, [ 429, 500, 503 ], true ) || $attempt >= self::MAX_RETRIES ) {
                    throw $e;
                }

                // Exponential backoff: 1s, 2s, 4s.
                $delay = (int) pow( 2, $attempt );
                sleep( $delay );
            }
        }

        throw $last_exception;
    }

    // ─── Spreadsheet Operations ──────────────────────────────────────

    /**
     * Create a new spreadsheet.
     *
     * @param string $title Spreadsheet title.
     * @return string Spreadsheet ID.
     * @throws \Exception
     */
    public function create_spreadsheet( string $title ): string {
        return $this->retry( function () use ( $title ) {
            $spreadsheet = new \Google\Service\Sheets\Spreadsheet( [
                'properties' => [
                    'title' => $title,
                ],
            ] );

            $result = $this->sheets()->spreadsheets->create( $spreadsheet );

            return $result->getSpreadsheetId();
        } );
    }

    /**
     * Get spreadsheet metadata.
     *
     * @param string $spreadsheet_id
     * @return \Google\Service\Sheets\Spreadsheet
     * @throws \Exception
     */
    public function get_spreadsheet( string $spreadsheet_id ): \Google\Service\Sheets\Spreadsheet {
        return $this->retry( function () use ( $spreadsheet_id ) {
            return $this->sheets()->spreadsheets->get( $spreadsheet_id );
        } );
    }

    /**
     * List all sheet tabs in a spreadsheet.
     *
     * @param string $spreadsheet_id
     * @return array Array of [ 'id' => int, 'title' => string ]
     * @throws \Exception
     */
    public function get_sheet_tabs( string $spreadsheet_id ): array {
        $spreadsheet = $this->get_spreadsheet( $spreadsheet_id );
        $tabs        = [];

        foreach ( $spreadsheet->getSheets() as $sheet ) {
            $props  = $sheet->getProperties();
            $tabs[] = [
                'id'    => $props->getSheetId(),
                'title' => $props->getTitle(),
            ];
        }

        return $tabs;
    }

    /**
     * Add a new sheet tab.
     *
     * @param string $spreadsheet_id
     * @param string $title Tab title.
     * @return int New sheet ID.
     * @throws \Exception
     */
    public function add_sheet_tab( string $spreadsheet_id, string $title ): int {
        return $this->retry( function () use ( $spreadsheet_id, $title ) {
            $request = new \Google\Service\Sheets\Request( [
                'addSheet' => [
                    'properties' => [
                        'title' => $title,
                    ],
                ],
            ] );

            $batch = new \Google\Service\Sheets\BatchUpdateSpreadsheetRequest( [
                'requests' => [ $request ],
            ] );

            $response = $this->sheets()->spreadsheets->batchUpdate( $spreadsheet_id, $batch );
            $replies  = $response->getReplies();

            return $replies[0]->getAddSheet()->getProperties()->getSheetId();
        } );
    }

    // ─── Read Operations ─────────────────────────────────────────────

    /**
     * Read values from a range.
     *
     * @param string $spreadsheet_id
     * @param string $range          A1 notation (e.g., "Sheet1!A1:Z100").
     * @return array 2D array of cell values.
     * @throws \Exception
     */
    public function get_values( string $spreadsheet_id, string $range ): array {
        return $this->retry( function () use ( $spreadsheet_id, $range ) {
            $response = $this->sheets()->spreadsheets_values->get(
                $spreadsheet_id,
                $range,
                [ 'valueRenderOption' => 'UNFORMATTED_VALUE' ]
            );

            return $response->getValues() ?? [];
        } );
    }

    /**
     * Read all values from a sheet tab.
     *
     * @param string $spreadsheet_id
     * @param string $sheet_title Tab name.
     * @return array
     * @throws \Exception
     */
    public function get_all_values( string $spreadsheet_id, string $sheet_title = 'Sheet1' ): array {
        return $this->get_values( $spreadsheet_id, $sheet_title );
    }

    // ─── Write Operations ────────────────────────────────────────────

    /**
     * Write values to a range (overwrites existing data).
     *
     * @param string $spreadsheet_id
     * @param string $range          A1 notation.
     * @param array  $values         2D array of values.
     * @return int Number of updated cells.
     * @throws \Exception
     */
    public function update_values( string $spreadsheet_id, string $range, array $values ): int {
        return $this->retry( function () use ( $spreadsheet_id, $range, $values ) {
            $body = new \Google\Service\Sheets\ValueRange( [
                'values' => self::sanitize_rows( $values ),
            ] );

            $result = $this->sheets()->spreadsheets_values->update(
                $spreadsheet_id,
                $range,
                $body,
                [ 'valueInputOption' => 'USER_ENTERED' ]
            );

            return $result->getUpdatedCells();
        } );
    }

    /**
     * Append rows to the end of a sheet.
     *
     * @param string $spreadsheet_id
     * @param string $range          A1 notation (e.g., "Sheet1!A:Z").
     * @param array  $rows           2D array of row data.
     * @return int Number of updated cells.
     * @throws \Exception
     */
    public function append_rows( string $spreadsheet_id, string $range, array $rows ): int {
        return $this->retry( function () use ( $spreadsheet_id, $range, $rows ) {
            $body = new \Google\Service\Sheets\ValueRange( [
                'values' => self::sanitize_rows( $rows ),
            ] );

            $result = $this->sheets()->spreadsheets_values->append(
                $spreadsheet_id,
                $range,
                $body,
                [
                    'valueInputOption' => 'USER_ENTERED',
                    'insertDataOption' => 'INSERT_ROWS',
                ]
            );

            return $result->getUpdates()->getUpdatedCells();
        } );
    }

    /**
     * Clear all values in a range.
     *
     * @param string $spreadsheet_id
     * @param string $range
     * @return bool
     * @throws \Exception
     */
    public function clear_values( string $spreadsheet_id, string $range ): bool {
        return $this->retry( function () use ( $spreadsheet_id, $range ) {
            $this->sheets()->spreadsheets_values->clear(
                $spreadsheet_id,
                $range,
                new \Google\Service\Sheets\ClearValuesRequest()
            );

            return true;
        } );
    }

    /**
     * Delete a single row from a sheet by row index.
     *
     * @param string $spreadsheet_id
     * @param int    $sheet_id  Numeric sheet/tab ID.
     * @param int    $row_index 0-based row index to delete.
     * @return void
     * @throws \Exception
     */
    public function delete_row( string $spreadsheet_id, int $sheet_id, int $row_index ): void {
        $this->retry( function () use ( $spreadsheet_id, $sheet_id, $row_index ) {
            $request = new \Google\Service\Sheets\Request( [
                'deleteDimension' => [
                    'range' => [
                        'sheetId'    => $sheet_id,
                        'dimension'  => 'ROWS',
                        'startIndex' => $row_index,
                        'endIndex'   => $row_index + 1,
                    ],
                ],
            ] );

            $batch = new \Google\Service\Sheets\BatchUpdateSpreadsheetRequest( [
                'requests' => [ $request ],
            ] );

            $this->sheets()->spreadsheets->batchUpdate( $spreadsheet_id, $batch );
        } );
    }

    // ─── Batch Operations ────────────────────────────────────────────

    /**
     * Batch update multiple ranges at once.
     *
     * @param string $spreadsheet_id
     * @param array  $data Array of [ 'range' => string, 'values' => array ].
     * @return int Total updated cells.
     * @throws \Exception
     */
    public function batch_update_values( string $spreadsheet_id, array $data ): int {
        return $this->retry( function () use ( $spreadsheet_id, $data ) {
            $value_ranges = [];
            foreach ( $data as $item ) {
                $value_ranges[] = new \Google\Service\Sheets\ValueRange( [
                    'range'  => $item['range'],
                    'values' => self::sanitize_rows( $item['values'] ),
                ] );
            }

            $body = new \Google\Service\Sheets\BatchUpdateValuesRequest( [
                'valueInputOption' => 'USER_ENTERED',
                'data'             => $value_ranges,
            ] );

            $result = $this->sheets()->spreadsheets_values->batchUpdate( $spreadsheet_id, $body );

            return $result->getTotalUpdatedCells();
        } );
    }

    // ─── Formatting ──────────────────────────────────────────────────

    /**
     * Format header row (bold, background color, freeze).
     *
     * @param string $spreadsheet_id
     * @param int    $sheet_id       Numeric sheet/tab ID.
     * @param int    $column_count   Number of columns.
     * @return void
     * @throws \Exception
     */
    public function format_header_row( string $spreadsheet_id, int $sheet_id, int $column_count ): void {
        $requests = [
            // Bold header.
            new \Google\Service\Sheets\Request( [
                'repeatCell' => [
                    'range'  => [
                        'sheetId'          => $sheet_id,
                        'startRowIndex'    => 0,
                        'endRowIndex'      => 1,
                        'startColumnIndex' => 0,
                        'endColumnIndex'   => $column_count,
                    ],
                    'cell'   => [
                        'userEnteredFormat' => [
                            'textFormat'      => [ 'bold' => true ],
                            'backgroundColor' => [
                                'red'   => 0.9,
                                'green' => 0.93,
                                'blue'  => 0.98,
                            ],
                        ],
                    ],
                    'fields' => 'userEnteredFormat(textFormat,backgroundColor)',
                ],
            ] ),
            // Freeze header row.
            new \Google\Service\Sheets\Request( [
                'updateSheetProperties' => [
                    'properties' => [
                        'sheetId'        => $sheet_id,
                        'gridProperties' => [
                            'frozenRowCount' => 1,
                        ],
                    ],
                    'fields'     => 'gridProperties.frozenRowCount',
                ],
            ] ),
        ];

        $batch = new \Google\Service\Sheets\BatchUpdateSpreadsheetRequest( [
            'requests' => $requests,
        ] );

        $this->retry( function () use ( $spreadsheet_id, $batch ) {
            $this->sheets()->spreadsheets->batchUpdate( $spreadsheet_id, $batch );
        } );
    }

    // ─── Utility ─────────────────────────────────────────────────────

    /**
     * List spreadsheets accessible by the authenticated user.
     * Uses Drive API to search for spreadsheets.
     *
     * @param int $limit Max results.
     * @return array Array of [ 'id' => string, 'name' => string ].
     * @throws \Exception
     */
    public function list_spreadsheets( int $limit = 50 ): array {
        return $this->retry( function () use ( $limit ) {
            $results = $this->drive()->files->listFiles( [
                'q'        => "mimeType='application/vnd.google-apps.spreadsheet' and trashed=false",
                'pageSize' => $limit,
                'fields'   => 'files(id, name, modifiedTime)',
                'orderBy'  => 'modifiedTime desc',
            ] );

            $sheets = [];
            foreach ( $results->getFiles() as $file ) {
                $sheets[] = [
                    'id'            => $file->getId(),
                    'name'          => $file->getName(),
                    'modified_time' => $file->getModifiedTime(),
                ];
            }

            return $sheets;
        } );
    }

    /**
     * Convert a column index (0-based) to a letter (A, B, ... Z, AA, AB...).
     *
     * @param int $index
     * @return string
     */
    public static function column_letter( int $index ): string {
        $letter = '';
        while ( $index >= 0 ) {
            $letter = chr( $index % 26 + 65 ) . $letter;
            $index  = intval( $index / 26 ) - 1;
        }
        return $letter;
    }

    /**
     * Sanitize a cell value to prevent CSV/formula injection.
     *
     * Cells starting with =, +, -, @, tab, or CR are prefixed with an apostrophe
     * so spreadsheet applications treat them as plain text.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function sanitize_cell_value( $value ) {
        // Convert non-string values to strings so Sheets doesn't misinterpret them.
        if ( null === $value ) {
            return '';
        }
        if ( is_bool( $value ) ) {
            return $value ? 'Yes' : 'No';
        }
        if ( ! is_string( $value ) ) {
            $value = (string) $value;
        }
        if ( '' === $value ) {
            return '';
        }

        // A plain number cannot be a formula, so negative and signed numeric
        // values stay numeric. Without this, every "-12.50" in an export
        // arrived in the sheet as the text "'-12.50" and stopped summing.
        if ( is_numeric( $value ) ) {
            return $value;
        }

        $first_char = $value[0];
        if ( in_array( $first_char, [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Sanitize all cell values in a 2D array for safe export.
     *
     * @param array $rows 2D array of rows.
     * @return array Sanitized rows.
     */
    public static function sanitize_rows( array $rows ): array {
        return array_map( function ( $row ) {
            return array_map( [ self::class, 'sanitize_cell_value' ], $row );
        }, $rows );
    }

    /**
     * Get the email address of the connected Google account.
     *
     * @return string|null
     */
    public function get_connected_email(): ?string {
        try {
            $client = $this->get_client();
            $token  = $client->getAccessToken();

            if ( empty( $token['access_token'] ) ) {
                return null;
            }

            $response = wp_remote_get( 'https://www.googleapis.com/oauth2/v3/userinfo', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token['access_token'],
                ],
            ] );

            if ( is_wp_error( $response ) ) {
                return null;
            }

            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            return $body['email'] ?? null;
        } catch ( \Exception $e ) {
            return null;
        }
    }
}
