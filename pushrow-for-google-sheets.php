<?php
/**
 * Plugin Name: Pushrow for Google Sheets
 * Plugin URI:  https://pluginstack.dev/plugins/pushrow-for-google-sheets/
 * Description: Push WordPress data to Google Sheets in real time. Sync posts, pages, users & Contact Form 7 entries — no coding required.
 * Version:     0.0.2
 * Author:      Ankit Panchal
 * Author URI:  https://pluginstack.dev
 * Text Domain: pushrow-for-google-sheets
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 7.0
 * Requires PHP: 7.4
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Pushrow
 */

defined( 'ABSPATH' ) || exit;

// Plugin constants.
define( 'PUSHROW_VERSION', '0.0.2' );
define( 'PUSHROW_PLUGIN_FILE', __FILE__ );
define( 'PUSHROW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PUSHROW_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PUSHROW_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'PUSHROW_MIN_PHP_VERSION', '7.4' );
define( 'PUSHROW_MIN_WP_VERSION', '5.0' );
define( 'PUSHROW_IS_LITE', true );

/**
 * Autoloader for plugin classes.
 */
spl_autoload_register( function ( $class ) {
    $prefix   = 'Pushrow\\';
    $base_dir = PUSHROW_PLUGIN_DIR . 'includes/';

    if ( strpos( $class, $prefix ) !== 0 ) {
        return;
    }

    $relative_class = substr( $class, strlen( $prefix ) );
    $parts          = explode( '\\', $relative_class );
    $class_name     = array_pop( $parts );

    $filename = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

    $sub_dir = '';
    if ( ! empty( $parts ) ) {
        $sub_dir = strtolower( implode( '/', $parts ) ) . '/';
    }

    $file = $base_dir . $sub_dir . $filename;

    if ( file_exists( $file ) ) {
        require_once $file;
    }
});

/**
 * Check minimum requirements.
 */
function pushrow_check_requirements() {
    $errors = [];

    if ( version_compare( PHP_VERSION, PUSHROW_MIN_PHP_VERSION, '<' ) ) {
        $errors[] = sprintf(
            /* translators: %1$s: required PHP version, %2$s: current PHP version */
            __( 'Pushrow for Google Sheets requires PHP %1$s or higher. You are running PHP %2$s.', 'pushrow-for-google-sheets' ),
            PUSHROW_MIN_PHP_VERSION,
            PHP_VERSION
        );
    }

    if ( ! empty( $errors ) ) {
        add_action( 'admin_notices', function () use ( $errors ) {
            foreach ( $errors as $error ) {
                printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );
            }
        });
        return false;
    }

    return true;
}

/**
 * Initialize the plugin.
 */
function pushrow_init() {
    if ( ! pushrow_check_requirements() ) {
        return;
    }

    // Load Composer autoloader (Google API Client).
    $composer_autoload = PUSHROW_PLUGIN_DIR . 'vendor/autoload.php';
    if ( file_exists( $composer_autoload ) ) {
        require_once $composer_autoload;
    }

    Pushrow\Plugin::get_instance()->init();
}
add_action( 'plugins_loaded', 'pushrow_init' );

/**
 * Register Contact Form 7 integration.
 */
add_action( 'plugins_loaded', function () {
    if ( ! class_exists( 'WPCF7' ) && ! defined( 'WPCF7_VERSION' ) ) {
        return;
    }

    // Ensure Composer autoloader is loaded.
    $composer_autoload = PUSHROW_PLUGIN_DIR . 'vendor/autoload.php';
    if ( ! class_exists( '\Google\Client' ) && file_exists( $composer_autoload ) ) {
        require_once $composer_autoload;
    }

    $cf7 = new Pushrow\Integrations\CF7_Sheets();
    $cf7->init();
}, 20 );

/**
 * Activation hook.
 */
function pushrow_activate() {
    require_once PUSHROW_PLUGIN_DIR . 'includes/class-activator.php';
    Pushrow\Activator::activate();
}
register_activation_hook( __FILE__, 'pushrow_activate' );

/**
 * Deactivation hook.
 */
function pushrow_deactivate() {
    require_once PUSHROW_PLUGIN_DIR . 'includes/class-deactivator.php';
    Pushrow\Deactivator::deactivate();
}
register_deactivation_hook( __FILE__, 'pushrow_deactivate' );

/**
 * Uninstall cleanup.
 */
register_uninstall_hook( __FILE__, 'pushrow_uninstall' );
function pushrow_uninstall() {
    // Clear all pushrow cron events.
    $crons = _get_cron_array();
    if ( $crons ) {
        foreach ( $crons as $timestamp => $hooks ) {
            foreach ( $hooks as $hook => $events ) {
                if ( strpos( $hook, 'pushrow_' ) === 0 ) {
                    wp_clear_scheduled_hook( $hook );
                }
            }
        }
    }

    flush_rewrite_rules();
}
