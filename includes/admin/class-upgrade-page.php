<?php
/**
 * Upgrade to Pro page.
 *
 * @package Pushrow\Admin
 */

namespace Pushrow\Admin;

defined( 'ABSPATH' ) || exit;

class Upgrade_Page {

    /**
     * Pro purchase URL.
     */
    const PRO_URL = 'https://pluginstack.dev/plugins/pushrow-for-google-sheets/';

    /**
     * Render the upgrade page.
     */
    public static function render(): void {
        ?>
        <style>
            .pushrow-upgrade-wrap {
                max-width: 1100px;
                margin: 20px auto;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
                color: #1d2327;
            }
            .pushrow-upgrade-wrap * {
                box-sizing: border-box;
            }

            /* Hero */
            .pushrow-hero {
                background: linear-gradient(135deg, #0F9D58 0%, #1EB615 50%, #34A853 100%);
                border-radius: 12px;
                padding: 60px 40px;
                text-align: center;
                color: #fff;
                margin-bottom: 40px;
                position: relative;
                overflow: hidden;
            }
            .pushrow-hero::before {
                content: '';
                position: absolute;
                top: -50%;
                right: -20%;
                width: 400px;
                height: 400px;
                background: rgba(255,255,255,0.05);
                border-radius: 50%;
            }
            .pushrow-hero::after {
                content: '';
                position: absolute;
                bottom: -30%;
                left: -10%;
                width: 300px;
                height: 300px;
                background: rgba(255,255,255,0.05);
                border-radius: 50%;
            }
            .pushrow-hero h1 {
                font-size: 36px;
                font-weight: 700;
                margin: 0 0 12px;
                color: #fff;
                position: relative;
                z-index: 1;
            }
            .pushrow-hero p {
                font-size: 18px;
                opacity: 0.95;
                margin: 0 0 30px;
                max-width: 600px;
                margin-left: auto;
                margin-right: auto;
                position: relative;
                z-index: 1;
                line-height: 1.6;
            }
            .pushrow-hero-badge {
                display: inline-block;
                background: rgba(255,255,255,0.2);
                backdrop-filter: blur(10px);
                border: 1px solid rgba(255,255,255,0.3);
                padding: 6px 16px;
                border-radius: 20px;
                font-size: 13px;
                font-weight: 600;
                margin-bottom: 20px;
                position: relative;
                z-index: 1;
            }

            /* Buttons */
            .pushrow-btn {
                display: inline-block;
                padding: 16px 40px;
                border-radius: 8px;
                font-size: 16px;
                font-weight: 700;
                text-decoration: none;
                transition: all 0.2s ease;
                position: relative;
                z-index: 1;
                cursor: pointer;
                border: none;
            }
            .pushrow-btn-primary {
                background: #fff;
                color: #0F9D58;
                box-shadow: 0 4px 14px rgba(0,0,0,0.15);
            }
            .pushrow-btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 6px 20px rgba(0,0,0,0.2);
                color: #0a7a42;
            }
            .pushrow-btn-green {
                background: #0F9D58;
                color: #fff;
                box-shadow: 0 4px 14px rgba(15,157,88,0.3);
            }
            .pushrow-btn-green:hover {
                background: #0a7a42;
                transform: translateY(-2px);
                box-shadow: 0 6px 20px rgba(15,157,88,0.4);
                color: #fff;
            }

            /* Section titles */
            .pushrow-section-title {
                text-align: center;
                margin-bottom: 40px;
            }
            .pushrow-section-title h2 {
                font-size: 28px;
                font-weight: 700;
                margin: 0 0 10px;
                color: #1d2327;
            }
            .pushrow-section-title p {
                font-size: 16px;
                color: #646970;
                margin: 0;
                max-width: 550px;
                margin-left: auto;
                margin-right: auto;
            }

            /* Integration grid */
            .pushrow-integrations {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 24px;
                margin-bottom: 50px;
            }
            .pushrow-integration-card {
                background: #fff;
                border: 1px solid #e0e0e0;
                border-radius: 10px;
                padding: 30px 24px;
                text-align: center;
                transition: all 0.2s ease;
            }
            .pushrow-integration-card:hover {
                border-color: #0F9D58;
                box-shadow: 0 4px 16px rgba(15,157,88,0.12);
                transform: translateY(-2px);
            }
            .pushrow-integration-card .card-icon {
                font-size: 36px;
                margin-bottom: 14px;
                display: block;
            }
            .pushrow-integration-card h3 {
                font-size: 17px;
                font-weight: 600;
                margin: 0 0 8px;
                color: #1d2327;
            }
            .pushrow-integration-card p {
                font-size: 13px;
                color: #646970;
                margin: 0;
                line-height: 1.5;
            }
            .pushrow-integration-card .card-badge {
                display: inline-block;
                background: #fef3cd;
                color: #856404;
                font-size: 11px;
                font-weight: 600;
                padding: 3px 10px;
                border-radius: 10px;
                margin-top: 12px;
            }
            .pushrow-integration-card .card-badge-free {
                background: #d4edda;
                color: #155724;
            }

            /* Comparison table */
            .pushrow-comparison {
                background: #fff;
                border: 1px solid #e0e0e0;
                border-radius: 12px;
                overflow: hidden;
                margin-bottom: 50px;
            }
            .pushrow-comparison table {
                width: 100%;
                border-collapse: collapse;
            }
            .pushrow-comparison thead th {
                padding: 20px 24px;
                font-size: 15px;
                font-weight: 700;
                text-align: center;
                border-bottom: 2px solid #e0e0e0;
                background: #fafafa;
            }
            .pushrow-comparison thead th:first-child {
                text-align: left;
                width: 45%;
            }
            .pushrow-comparison thead th.pro-col {
                background: #e8f5e9;
                color: #0F9D58;
            }
            .pushrow-comparison tbody td {
                padding: 16px 24px;
                border-bottom: 1px solid #f0f0f0;
                text-align: center;
                font-size: 14px;
            }
            .pushrow-comparison tbody td:first-child {
                text-align: left;
                font-weight: 500;
                color: #1d2327;
            }
            .pushrow-comparison tbody tr:last-child td {
                border-bottom: none;
            }
            .pushrow-comparison tbody tr:hover {
                background: #fafffe;
            }
            .pushrow-check {
                color: #0F9D58;
                font-size: 18px;
                font-weight: bold;
            }
            .pushrow-cross {
                color: #ccc;
                font-size: 18px;
            }

            /* Features grid */
            .pushrow-features {
                display: grid;
                grid-template-columns: repeat(2, 1fr);
                gap: 20px;
                margin-bottom: 50px;
            }
            .pushrow-feature-item {
                background: #fff;
                border: 1px solid #e0e0e0;
                border-radius: 10px;
                padding: 24px;
                display: flex;
                gap: 16px;
                align-items: flex-start;
            }
            .pushrow-feature-item .feature-icon {
                flex-shrink: 0;
                width: 44px;
                height: 44px;
                background: #e8f5e9;
                border-radius: 10px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 20px;
            }
            .pushrow-feature-item h4 {
                font-size: 15px;
                font-weight: 600;
                margin: 0 0 6px;
                color: #1d2327;
            }
            .pushrow-feature-item p {
                font-size: 13px;
                color: #646970;
                margin: 0;
                line-height: 1.5;
            }

            /* CTA banner */
            .pushrow-cta-banner {
                background: linear-gradient(135deg, #1d2327 0%, #2c3338 100%);
                border-radius: 12px;
                padding: 50px 40px;
                text-align: center;
                color: #fff;
                margin-bottom: 30px;
            }
            .pushrow-cta-banner h2 {
                font-size: 28px;
                font-weight: 700;
                margin: 0 0 12px;
                color: #fff;
            }
            .pushrow-cta-banner p {
                font-size: 16px;
                opacity: 0.8;
                margin: 0 0 24px;
                max-width: 500px;
                margin-left: auto;
                margin-right: auto;
            }
            .pushrow-cta-banner .pushrow-guarantee {
                margin-top: 16px;
                font-size: 13px;
                opacity: 0.6;
            }

            /* Responsive */
            @media (max-width: 782px) {
                .pushrow-integrations {
                    grid-template-columns: repeat(2, 1fr);
                }
                .pushrow-features,
                .pushrow-pricing {
                    grid-template-columns: 1fr;
                }
                .pushrow-hero {
                    padding: 40px 24px;
                }
                .pushrow-hero h1 {
                    font-size: 26px;
                }
            }
        </style>

        <div class="pushrow-upgrade-wrap">

            <!-- Hero Section -->
            <div class="pushrow-hero">
                <span class="pushrow-hero-badge">&#9889; PUSHROW PRO</span>
                <h1>Unlock the Full Power of Pushrow</h1>
                <p>Two-way sync for WordPress & WooCommerce, 5+ form plugins, bookings, courses, and more — all in real-time to Google Sheets.</p>
                <a href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" class="pushrow-btn pushrow-btn-primary">
                    Upgrade to Pro Now &rarr;
                </a>
            </div>

            <!-- Integrations Grid -->
            <div class="pushrow-section-title">
                <h2>15+ Data Types Across 6 Integration Categories</h2>
                <p>Everything you need to sync your WordPress data to Google Sheets — automatically.</p>
            </div>

            <div class="pushrow-integrations">
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128221;</span>
                    <h3>WordPress Core</h3>
                    <p>Posts, Pages & Users — sync your core WordPress data effortlessly.</p>
                    <span class="card-badge card-badge-free">Included in Free</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128176;</span>
                    <h3>WooCommerce</h3>
                    <p>Orders, Products & Customers — real-time sync on every new order and customer.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128233;</span>
                    <h3>Contact Form 7</h3>
                    <p>Auto-sync CF7 submissions to Google Sheets with per-form field mapping.</p>
                    <span class="card-badge card-badge-free">Included in Free</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128203;</span>
                    <h3>Gravity Forms</h3>
                    <p>Sync Gravity Forms entries to Google Sheets automatically on submission.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128196;</span>
                    <h3>WPForms</h3>
                    <p>Push WPForms entries directly to your Google Sheets in real time.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#9889;</span>
                    <h3>Ninja Forms</h3>
                    <p>Ninja Forms submissions synced to Google Sheets the moment they arrive.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128466;</span>
                    <h3>Fluent Forms</h3>
                    <p>Seamlessly push Fluent Forms entries to any Google Spreadsheet.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128197;</span>
                    <h3>Amelia Bookings</h3>
                    <p>Sync appointment bookings directly to Google Sheets as they happen.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#127891;</span>
                    <h3>LearnDash</h3>
                    <p>Enrollments and quiz results — track your learners' progress in Sheets.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128722;</span>
                    <h3>Easy Digital Downloads</h3>
                    <p>Orders and customers from EDD pushed to Sheets in real time.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128295;</span>
                    <h3>Formidable Forms</h3>
                    <p>Advanced form data from Formidable Forms synced directly to Sheets.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128260;</span>
                    <h3>Two-Way Sync</h3>
                    <p>Edit data in Google Sheets and sync it back to WordPress & WooCommerce automatically.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
                <div class="pushrow-integration-card">
                    <span class="card-icon">&#128640;</span>
                    <h3>More Coming Soon</h3>
                    <p>New integrations added regularly at no extra cost to existing customers.</p>
                    <span class="card-badge">Pro Only</span>
                </div>
            </div>

            <!-- Comparison Table -->
            <div class="pushrow-section-title">
                <h2>Free vs Pro</h2>
                <p>See what you're missing out on.</p>
            </div>

            <div class="pushrow-comparison">
                <table>
                    <thead>
                        <tr>
                            <th>Feature</th>
                            <th>Free</th>
                            <th class="pro-col">Pro</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Posts, Pages & Users Sync</td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Contact Form 7 Integration</td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Manual Sync & Sync Logs</td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Field Mapping</td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>WooCommerce (Orders, Products, Customers)</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Gravity Forms</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>WPForms</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Ninja Forms</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Fluent Forms</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Formidable Forms</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Amelia Bookings</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>LearnDash (Enrollments & Quizzes)</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Easy Digital Downloads</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Two-Way Sync (WordPress & WooCommerce)</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Real-Time Auto Sync</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                        <tr>
                            <td>Priority Support</td>
                            <td><span class="pushrow-cross">&mdash;</span></td>
                            <td><span class="pushrow-check">&#10003;</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Key Features -->
            <div class="pushrow-section-title">
                <h2>Why Go Pro?</h2>
                <p>Built by a WordPress Core Contributor. Lightweight, reliable, and blazing fast.</p>
            </div>

            <div class="pushrow-features">
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#9889;</div>
                    <div>
                        <h4>Real-Time Sync</h4>
                        <p>Data is pushed to your Google Sheet the moment an event happens — no cron delays, no manual triggers.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128260;</div>
                    <div>
                        <h4>Two-Way Sync</h4>
                        <p>Edit posts, pages, products, or orders in Google Sheets and push changes back to WordPress & WooCommerce.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128736;</div>
                    <div>
                        <h4>Flexible Field Mapping</h4>
                        <p>Complete control over which fields sync to which columns. Map exactly the data you need.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128274;</div>
                    <div>
                        <h4>Secure OAuth Connection</h4>
                        <p>Uses your own Google Cloud credentials. No data passes through third-party servers — ever.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128171;</div>
                    <div>
                        <h4>Lightweight Architecture</h4>
                        <p>No background bloat or heavy processes. Works seamlessly without slowing down your site.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128218;</div>
                    <div>
                        <h4>Unlimited Sync Jobs</h4>
                        <p>Create as many sync jobs as you need. No artificial limits on connections or sheets.</p>
                    </div>
                </div>
                <div class="pushrow-feature-item">
                    <div class="feature-icon">&#128232;</div>
                    <div>
                        <h4>Priority Support</h4>
                        <p>Get fast, dedicated support from the developer. Your issues get resolved quickly.</p>
                    </div>
                </div>
            </div>

            <!-- Bottom CTA -->
            <div class="pushrow-cta-banner">
                <h2>Ready to Supercharge Your Google Sheets Workflow?</h2>
                <p>Join hundreds of WordPress professionals who trust Pushrow to keep their data in sync.</p>
                <a href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" class="pushrow-btn pushrow-btn-primary">
                    Upgrade to Pro Now &rarr;
                </a>
                <p class="pushrow-guarantee">Visit <a href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" style="color:#0F9D58;">pluginstack.dev</a> for latest offers &bull; 14-day money-back guarantee</p>
            </div>

        </div>
        <?php
    }
}
