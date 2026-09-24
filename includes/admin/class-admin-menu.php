<?php
/**
 * Admin Menu.
 *
 * Registers the admin menu page and enqueues the admin app assets.
 *
 * @package PushRowPro\Admin
 */

namespace PushRowPro\Admin;

use PushRowPro\Edition;

defined( 'ABSPATH' ) || exit;

class Admin_Menu {

    public function init(): void {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_head', [ $this, 'menu_icon_css' ] );
    }

    public function register_menu(): void {
        add_menu_page(
            Edition::label(),
            Edition::label(),
            'manage_options',
            'pushrow-pro',
            [ $this, 'render_page' ],
            $this->get_menu_icon(),
            30
        );

        add_submenu_page(
            'pushrow-pro',
            __( 'Dashboard', 'pushrow-for-google-sheets' ),
            __( 'Dashboard', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-pro',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-pro',
            __( 'Sync Jobs', 'pushrow-for-google-sheets' ),
            __( 'Sync Jobs', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-pro#/jobs',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-pro',
            __( 'Automation', 'pushrow-for-google-sheets' ),
            __( 'Automation', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-pro#/automation',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-pro',
            __( 'Logs', 'pushrow-for-google-sheets' ),
            __( 'Logs', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-pro#/logs',
            [ $this, 'render_page' ]
        );

        add_submenu_page(
            'pushrow-pro',
            __( 'Settings', 'pushrow-for-google-sheets' ),
            __( 'Settings', 'pushrow-for-google-sheets' ),
            'manage_options',
            'pushrow-pro#/settings',
            [ $this, 'render_page' ]
        );
    }

    public function render_page(): void {
        echo '<div id="pushrow-pro-admin-app"></div>';
    }

    public function enqueue_assets( string $hook ): void {
        if ( strpos( $hook, 'pushrow-pro' ) === false ) {
            return;
        }

        // The admin app is dependency-free vanilla JS using fetch(), so no
        // wp-element / wp-components / wp-api-fetch handles are declared —
        // enqueuing them pulled React and the full components bundle onto
        // every plugin screen for nothing.
        // wp-hooks (a small script, no React) carries the filters the Pro half
        // of the app (pro/assets/js/admin-pro.js) plugs into.
        $asset_file = PUSHROW_PRO_PLUGIN_DIR . 'assets/js/admin-app.asset.php';
        $deps       = [ 'wp-hooks' ];
        $version    = PUSHROW_PRO_VERSION;

        if ( file_exists( $asset_file ) ) {
            $asset   = require $asset_file;
            $deps    = array_unique( array_merge( $deps, $asset['dependencies'] ?? [] ) );
            $version = $asset['version'] ?? $version;
        }

        // Append file modification time for aggressive cache busting.
        $js_file  = PUSHROW_PRO_PLUGIN_DIR . 'assets/js/admin-app.js';
        $css_file = PUSHROW_PRO_PLUGIN_DIR . 'assets/css/admin-app.css';
        $js_ver   = $version . '.' . ( file_exists( $js_file ) ? filemtime( $js_file ) : '' );
        $css_ver  = $version . '.' . ( file_exists( $css_file ) ? filemtime( $css_file ) : '' );

        wp_enqueue_script(
            'pushrow-pro-admin-app',
            PUSHROW_PRO_PLUGIN_URL . 'assets/js/admin-app.js',
            $deps,
            $js_ver,
            true
        );

        // Only dashicons are needed; the stylesheet is fully self-contained.
        wp_enqueue_style(
            'pushrow-pro-admin-app',
            PUSHROW_PRO_PLUGIN_URL . 'assets/css/admin-app.css',
            [ 'dashicons' ],
            $css_ver
        );

        wp_localize_script( 'pushrow-pro-admin-app', 'pushRowProData', [
            'restUrl'   => rest_url( 'pushrow/v1/' ),
            'nonce'     => wp_create_nonce( 'wp_rest' ),
            'adminUrl'  => admin_url(),
            'pluginUrl' => PUSHROW_PRO_PLUGIN_URL,
            'version'   => PUSHROW_PRO_VERSION,
            'edition'   => Edition::name(),
            'features'  => Edition::features(),
            'upgradeUrl' => Edition::upgrade_url(),
            'accountUrl' => $this->account_url(),
            'authQuery' => [
                // Read-only status flags echoed back from the OAuth redirect.
                'auth'    => sanitize_key( wp_unslash( $_GET['auth'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'message' => sanitize_text_field( wp_unslash( $_GET['message'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            ],
        ] );

        /**
         * Fires after the admin app's script and styles are enqueued. PushRow
         * Pro loads its half of the app here, with the core handle as a
         * dependency.
         *
         * @param string $handle Script handle of the core admin app.
         */
        do_action( 'pushrow_pro_enqueue_admin_assets', 'pushrow-pro-admin-app' );
    }

    public function menu_icon_css(): void {
        // The pricing rule applies on every screen (the sidebar is global),
        // but the app-container rule must not be: `#app ~ *` on a shared
        // selector risked hiding sibling markup on other plugins' pages.
        $css = '#adminmenu .toplevel_page_pushrow-pro a[href*="-pricing"]{display:none !important}';

        if ( $this->is_plugin_screen() ) {
            $css .= '#pushrow-pro-admin-app ~ *{display:none !important}';
        }

        printf( '<style id="pushrow-pro-admin-inline">%s</style>', $css ); // phpcs:ignore WordPress.Security.EscapeOutput
    }

    /**
     * Whether the current admin screen belongs to this plugin.
     */
    private function is_plugin_screen(): bool {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return false;
        }

        $screen = get_current_screen();

        return $screen && false !== strpos( (string) $screen->id, 'pushrow-pro' );
    }

    /**
     * Menu icon as a base64 SVG data URI, so WordPress recolours it to match
     * the admin colour scheme (like the core menu icons).
     */
    private function get_menu_icon(): string {
        $file = PUSHROW_PRO_PLUGIN_DIR . 'assets/img/menu-icon.svg';
        $svg  = file_exists( $file ) ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.

        return $svg ? 'data:image/svg+xml;base64,' . base64_encode( $svg ) : 'dashicons-media-spreadsheet'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the menu icon.
    }

    /**
     * Freemius account page for the License card, once the site is registered.
     */
    private function account_url(): string {
        if ( ! function_exists( 'pushrow_pro_fs' ) ) {
            return '';
        }

        $fs = pushrow_pro_fs();
        if ( ! method_exists( $fs, 'is_registered' ) || ! method_exists( $fs, 'get_account_url' ) || ! $fs->is_registered() ) {
            return '';
        }

        return (string) $fs->get_account_url();
    }
}
