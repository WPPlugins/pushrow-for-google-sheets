<?php
/**
 * Edition: which build of PushRow is running.
 *
 * One codebase ships as two plugins. Freemius builds the free plugin by
 * stripping pro/ (see @fs_premium_only in the main file), so the premium
 * build is simply "the pro/ module is loaded". Core code asks this class
 * instead of checking licenses or Pro classes itself.
 *
 * @package PushRowPro
 */

namespace PushRowPro;

defined( 'ABSPATH' ) || exit;

final class Edition {

    /** Where the free plugin sends people who want Pro. */
    const UPGRADE_URL = 'https://getpushrow.com/pricing/';

    /**
     * Whether the Pro module is loaded. pro/bootstrap.php defines the constant.
     */
    public static function is_pro(): bool {
        return defined( 'PUSHROW_PRO_PREMIUM' ) && PUSHROW_PRO_PREMIUM;
    }

    /**
     * Short machine name for the admin app: "free" or "pro".
     */
    public static function name(): string {
        return self::is_pro() ? 'pro' : 'free';
    }

    /**
     * Product name for menus and screens.
     */
    public static function label(): string {
        return self::is_pro()
            ? __( 'PushRow Pro', 'pushrow-for-google-sheets' )
            : __( 'PushRow', 'pushrow-for-google-sheets' );
    }

    /**
     * Features beyond the free plugin, and whether this site has them.
     *
     * The free plugin reports all of them as off, and the admin app shows
     * those as upgrade prompts. The Pro module switches on what it provides.
     *
     * @return array<string, bool>
     */
    public static function features(): array {
        $features = [
            'import'          => false, // Sheet → WordPress jobs.
            'schedules'       => false, // Scheduled runs.
            'realtime'        => false, // Real-time sync on WordPress events.
            'more_data_types' => false, // WooCommerce, more forms, EDD, LearnDash, Amelia, CPTs, tables.
            'bulk'            => false, // Background processing for large datasets.
            'sheet_push'      => false, // Rows pushed from Google Sheets via Apps Script.
        ];

        /**
         * Filters the feature flags the admin app receives.
         *
         * @param array<string, bool> $features
         */
        $features = apply_filters( 'pushrow_pro_features', $features );

        return array_map( 'boolval', (array) $features );
    }

    /**
     * Upgrade link for Pro prompts in the free plugin.
     */
    public static function upgrade_url(): string {
        return (string) apply_filters( 'pushrow_pro_upgrade_url', self::UPGRADE_URL );
    }
}
