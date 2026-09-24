<?php
/**
 * Plugin Deactivator.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

class Deactivator {

    /**
     * Run deactivation tasks.
     */
    public static function deactivate(): void {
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

        flush_rewrite_rules();
    }
}
