<?php
/**
 * Plugin Name:       Brightfix – AI Site Agent
 * Description:       An AI agent in your WordPress admin (Claude or Gemini). It audits, debugs and improves your site, proposes every change, and applies nothing until you say OK.
 * Version:           2.7.9
 * Author:            Brightfix
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       brightfix
 *
 * NOTE: this file must stay parseable on old PHP versions (no modern syntax here)
 * so that an unsupported server gets an admin notice instead of a fatal error.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BRIGHTFIX_VERSION', '2.7.9' );
define( 'BRIGHTFIX_FILE', __FILE__ );
define( 'BRIGHTFIX_PATH', plugin_dir_path( __FILE__ ) );
define( 'BRIGHTFIX_URL', plugin_dir_url( __FILE__ ) );
define( 'BRIGHTFIX_MIN_PHP', '8.1' );
define( 'BRIGHTFIX_MIN_WP', '6.5' );

// wp-config.php constants from the plugin's previous names keep working:
// "OkayAgent" (OKAYAGENT_*) first, then "AI Site Assistant" (CSA_*).
foreach ( array( 'API_KEY', 'GEMINI_API_KEY', 'PROXY_URL', 'PROXY_TOKEN', 'WORKSPACE_ID' ) as $brightfix_c ) {
	foreach ( array( 'OKAYAGENT_', 'CSA_' ) as $brightfix_old ) {
		if ( defined( $brightfix_old . $brightfix_c ) && ! defined( 'BRIGHTFIX_' . $brightfix_c ) ) {
			define( 'BRIGHTFIX_' . $brightfix_c, constant( $brightfix_old . $brightfix_c ) );
		}
	}
}
unset( $brightfix_c, $brightfix_old );

function brightfix_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, BRIGHTFIX_MIN_PHP, '>=' ) && version_compare( $wp_version, BRIGHTFIX_MIN_WP, '>=' );
}

if ( ! brightfix_requirements_met() ) {
	add_action(
		'admin_notices',
		function () {
			// Only on the Plugins screen, only for people who can act on it (Guideline 11: no notices across the admin).
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: PHP version, 2: WordPress version */
					__( 'Brightfix is inactive: it needs PHP %1$s+ and WordPress %2$s+.', 'brightfix' ),
					BRIGHTFIX_MIN_PHP,
					BRIGHTFIX_MIN_WP
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

require_once BRIGHTFIX_PATH . 'includes/class-brightfix-util.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-lang.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-seo-store.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-consent.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-settings.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-privacy.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-install.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-usage.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-api.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-gemini.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-audit.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-proposals.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-threads.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-suggestions.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-tools.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-comment-rules.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-chat.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-rest.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-donate.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-admin.php';
require_once BRIGHTFIX_PATH . 'includes/class-brightfix-seo-output.php';

register_activation_hook( __FILE__, array( 'Brightfix_Install', 'activate' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'brightfix_daily' );
	}
);

add_action(
	'plugins_loaded',
	function () {
		try {
			Brightfix_Settings::init();
			Brightfix_Privacy::init();
			Brightfix_Install::init();
			Brightfix_Admin::init();
			Brightfix_REST::init();
			Brightfix_SEO_Output::init();
			Brightfix_Comment_Rules::init();
		} catch ( \Throwable $e ) {
			// Never take the site down because of this plugin.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Brightfix failed to initialise: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug only.
			}
		}
	}
);
