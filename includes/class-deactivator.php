<?php
/**
 * Plugin Deactivator (Lite).
 *
 * @package Pushrow
 */

namespace Pushrow;

defined( 'ABSPATH' ) || exit;

class Deactivator {

    /**
     * Run deactivation tasks.
     */
    public static function deactivate(): void {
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
}
