<?php
/**
 * Plugin Name:       Open Concierge
 * Description:       A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents. Install, paste an API key, done.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Arnaud Budkiewicz and contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       open-concierge
 *
 * @package OpenConcierge
 */

defined( 'ABSPATH' ) || exit;

define( 'OPEN_CONCIERGE_VERSION', '0.1.0' );
define( 'OPEN_CONCIERGE_FILE', __FILE__ );

if ( PHP_VERSION_ID < 80100 ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Open Concierge needs PHP 8.1 or later.', 'open-concierge' ) . '</p></div>';
		}
	);
	return;
}

require_once __DIR__ . '/src/autoload.php';

register_activation_hook( __FILE__, array( \OpenConcierge\WordPress\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \OpenConcierge\WordPress\Plugin::class, 'deactivate' ) );

\OpenConcierge\WordPress\Plugin::instance()->boot();
