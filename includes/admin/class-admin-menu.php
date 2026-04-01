<?php
/**
 * Admin Menu (Lite).
 *
 * Registers the admin menu page and enqueues the admin app assets.
 * Adds Lite-specific upgrade CTAs.
 *
 * @package Pushrow\Admin
 */

namespace Pushrow\Admin;

defined( 'ABSPATH' ) || exit;

class Admin_Menu {

    public function init(): void {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_head', [ $this, 'menu_icon_style' ] );
    }

    public function register_menu(): void {
        add_menu_page(
            __( 'Pushrow', 'pushrow-for-google-sheets' ),
            __( 'Pushrow', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-for-google-sheets',
            [ $this, 'render_page' ],
            $this->get_menu_icon(),
            30
        );

        add_submenu_page(
            'pushrow-for-google-sheets',
            __( 'Dashboard', 'pushrow-for-google-sheets' ),
            __( 'Dashboard', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-for-google-sheets',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-for-google-sheets',
            __( 'Sync Jobs', 'pushrow-for-google-sheets' ),
            __( 'Sync Jobs', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-for-google-sheets#/jobs',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-for-google-sheets',
            __( 'Logs', 'pushrow-for-google-sheets' ),
            __( 'Logs', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-for-google-sheets#/logs',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-for-google-sheets',
            __( 'Settings', 'pushrow-for-google-sheets' ),
            __( 'Settings', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-for-google-sheets#/settings',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-for-google-sheets',
            __( 'Upgrade to Pro', 'pushrow-for-google-sheets' ),
            '<span style="color:#f18500;font-weight:700;">' . __( 'Upgrade to Pro', 'pushrow-for-google-sheets' ) . '</span>',
            'manage_options',
            'pushrow-upgrade',
            [ Upgrade_Page::class, 'render' ]
        );
    }

    public function render_page(): void {
        echo '<div id="pushrow-admin-app"><div style="display:flex;align-items:center;justify-content:center;min-height:400px"><span class="spinner is-active" style="float:none"></span></div></div>';
    }

    public function enqueue_assets( string $hook ): void {
        if ( strpos( $hook, 'pushrow-for-google-sheets' ) === false ) {
            return;
        }

        $asset_file = PUSHROW_PLUGIN_DIR . 'assets/js/admin-app.asset.php';
        $deps       = [ 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ];
        $version    = PUSHROW_VERSION;

        if ( file_exists( $asset_file ) ) {
            $asset   = require $asset_file;
            $deps    = $asset['dependencies'] ?? $deps;
            $version = $asset['version'] ?? $version;
        }

        // Append file modification time for aggressive cache busting.
        $js_file  = PUSHROW_PLUGIN_DIR . 'assets/js/admin-app.js';
        $css_file = PUSHROW_PLUGIN_DIR . 'assets/css/admin-app.css';
        $js_ver   = $version . '.' . ( file_exists( $js_file ) ? filemtime( $js_file ) : '' );
        $css_ver  = $version . '.' . ( file_exists( $css_file ) ? filemtime( $css_file ) : '' );

        wp_enqueue_script(
            'pushrow-admin-app',
            PUSHROW_PLUGIN_URL . 'assets/js/admin-app.js',
            $deps,
            $js_ver,
            true
        );

        wp_enqueue_style(
            'pushrow-admin-app',
            PUSHROW_PLUGIN_URL . 'assets/css/admin-app.css',
            [ 'wp-components' ],
            $css_ver
        );

        wp_localize_script( 'pushrow-admin-app', 'pushrowData', [
            'restUrl'      => rest_url( 'pushrow/v1/' ),
            'nonce'        => wp_create_nonce( 'wp_rest' ),
            'adminUrl'     => admin_url(),
            'pluginUrl'    => PUSHROW_PLUGIN_URL,
            'version'      => PUSHROW_VERSION,
            'isLite'       => true,
            'authQuery'    => [
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of auth status from OAuth redirect.
                'auth'    => isset( $_GET['auth'] ) ? sanitize_text_field( wp_unslash( $_GET['auth'] ) ) : '',
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of auth message from OAuth redirect.
                'message' => isset( $_GET['message'] ) ? sanitize_text_field( wp_unslash( $_GET['message'] ) ) : '',
            ],
        ] );
    }

    public function menu_icon_style(): void {
        echo '<style>
            #adminmenu .toplevel_page_pushrow-for-google-sheets .wp-menu-image img {
                width: 20px;
                height: 20px;
                padding: 7px 0;
            }
        </style>';
    }

    private function get_menu_icon(): string {
        return PUSHROW_PLUGIN_URL . 'assets/images/menu-icon.svg';
    }
}
