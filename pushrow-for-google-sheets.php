<?php

/**
 * Plugin Name:       PushRow for Google Sheets
 * Plugin URI:        https://getpushrow.com/
 * Description:       Send WordPress posts, pages, users and Contact Form 7 entries to Google Sheets. PushRow Pro adds WooCommerce and other plugins' data, imports, schedules and real-time sync.
 * Version:           0.0.6
 * Author:            WPAnkit
 * Author URI:        https://wpankit.com/
 * Text Domain:       pushrow-for-google-sheets
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * One codebase builds both editions. Freemius generates the free plugin for
 * WordPress.org by removing everything listed under  * is__premium_only() block; see README.md → Free and Pro.
 *
 *
 * @package PushRowPro
 */
defined( 'ABSPATH' ) || exit;
// PushRow reads and writes orders only through WooCommerce's order API, so it
// works with HPOS (custom order tables), and it doesn't touch cart or checkout.
add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );
if ( function_exists( 'pushrow_pro_fs' ) ) {
    // The free plugin and PushRow Pro are both active. The one that loaded
    // first already booted, so only tell Freemius which file this is.
    pushrow_pro_fs()->set_basename( false, __FILE__ );
} else {
    /**
     * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
     */
    if ( !function_exists( 'pushrow_pro_fs' ) ) {
        // Create a helper function for easy SDK access.
        function pushrow_pro_fs() {
            global $pushrow_pro_fs;
            if ( !isset( $pushrow_pro_fs ) ) {
                // Include Freemius SDK (bundled here, not in vendor/).
                require_once dirname( __FILE__ ) . '/includes/freemius/start.php';
                $pushrow_pro_fs = fs_dynamic_init( array(
                    'id'               => '26868',
                    'slug'             => 'pushrow-for-google-sheets',
                    'premium_slug'     => 'pushrow-for-google-sheets-pro',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_4307c2d0f913a6ab89dc56ba563c9',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Pro',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'is_org_compliant' => true,
                    'navigation'       => 'tabs',
                    'menu'             => array(
                        'slug'       => 'pushrow-pro',
                        'first-path' => 'admin.php?page=pushrow-pro',
                        'pricing'    => false,
                        'support'    => false,
                    ),
                    'is_live'          => true,
                ) );
            }
            return $pushrow_pro_fs;
        }

        // Init Freemius.
        pushrow_pro_fs();
        // Signal that SDK was initiated.
        do_action( 'pushrow_pro_fs_loaded' );
    }
    pushrow_pro_fs()->add_action( 'after_uninstall', function () {
        // Clear all pushrow_pro cron events.
        $crons = _get_cron_array();
        if ( $crons ) {
            foreach ( $crons as $timestamp => $hooks ) {
                foreach ( $hooks as $hook => $events ) {
                    if ( strpos( $hook, 'pushrow_pro_' ) === 0 ) {
                        wp_clear_scheduled_hook( $hook );
                    }
                }
            }
        }
        // Unschedule Action Scheduler tasks if available.
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( '', [], 'pushrow-pro' );
        }
        // Flush rewrite rules.
        flush_rewrite_rules();
    } );
    // Plugin constants.
    define( 'PUSHROW_PRO_VERSION', '0.0.6' );
    define( 'PUSHROW_PRO_PLUGIN_FILE', __FILE__ );
    define( 'PUSHROW_PRO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
    define( 'PUSHROW_PRO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
    define( 'PUSHROW_PRO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
    define( 'PUSHROW_PRO_MIN_PHP_VERSION', '7.4' );
    define( 'PUSHROW_PRO_MIN_WP_VERSION', '6.0' );
    /**
     * Autoloader for the core classes in includes/.
     */
    spl_autoload_register( function ( $class ) {
        $prefix = 'PushRowPro\\';
        $base_dir = PUSHROW_PRO_PLUGIN_DIR . 'includes/';
        if ( strpos( $class, $prefix ) !== 0 ) {
            return;
        }
        $relative_class = substr( $class, strlen( $prefix ) );
        $parts = explode( '\\', $relative_class );
        $class_name = array_pop( $parts );
        $filename = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
        $sub_dir = '';
        if ( !empty( $parts ) ) {
            $sub_dir = strtolower( implode( '/', $parts ) ) . '/';
        }
        $file = $base_dir . $sub_dir . $filename;
        if ( file_exists( $file ) ) {
            require_once $file;
        }
    } );
    /**
     * Check minimum requirements.
     */
    function pushrow_pro_check_requirements() {
        $errors = [];
        if ( version_compare( PHP_VERSION, PUSHROW_PRO_MIN_PHP_VERSION, '<' ) ) {
            $errors[] = sprintf( 
                /* translators: 1: required PHP version, 2: current PHP version. */
                __( 'PushRow for Google Sheets requires PHP %1$s or higher. You are running PHP %2$s.', 'pushrow-for-google-sheets' ),
                PUSHROW_PRO_MIN_PHP_VERSION,
                PHP_VERSION
             );
        }
        if ( !empty( $errors ) ) {
            add_action( 'admin_notices', function () use($errors) {
                foreach ( $errors as $error ) {
                    printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );
                }
            } );
            return false;
        }
        return true;
    }

    /**
     * Initialize the plugin.
     */
    function pushrow_pro_init() {
        if ( !pushrow_pro_check_requirements() ) {
            return;
        }
        // Load Composer autoloader (Google API Client).
        $composer_autoload = PUSHROW_PRO_PLUGIN_DIR . 'vendor/autoload.php';
        if ( file_exists( $composer_autoload ) ) {
            require_once $composer_autoload;
        }
        load_plugin_textdomain( 'pushrow-for-google-sheets', false, dirname( PUSHROW_PRO_PLUGIN_BASENAME ) . '/languages' );
        PushRowPro\Plugin::get_instance()->init();
    }

    add_action( 'plugins_loaded', 'pushrow_pro_init' );
    /**
     * Register Contact Form 7 integration.
     */
    add_action( 'plugins_loaded', function () {
        if ( !class_exists( 'WPCF7' ) && !defined( 'WPCF7_VERSION' ) ) {
            return;
        }
        $cf7 = new PushRowPro\Integrations\CF7_Sheets();
        $cf7->init();
    }, 20 );
    /**
     * Activation hook.
     */
    function pushrow_pro_activate() {
        require_once PUSHROW_PRO_PLUGIN_DIR . 'includes/class-activator.php';
        PushRowPro\Activator::activate();
    }

    register_activation_hook( __FILE__, 'pushrow_pro_activate' );
    /**
     * Deactivation hook.
     */
    function pushrow_pro_deactivate() {
        require_once PUSHROW_PRO_PLUGIN_DIR . 'includes/class-deactivator.php';
        PushRowPro\Deactivator::deactivate();
    }

    register_deactivation_hook( __FILE__, 'pushrow_pro_deactivate' );
}