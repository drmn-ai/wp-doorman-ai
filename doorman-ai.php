<?php
/**
 * Plugin Name:       Doorman.ai
 * Description:       A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents. Install, paste an API key, done.
 * Version:           0.3.4
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Arnaud C. Budkiewicz
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/drmn-ai/wp-doorman-ai/
 * Text Domain:       doorman-ai
 *
 * Copyright (C) 2026 Arnaud C. Budkiewicz
 *
 * @package DoormanAi
 */

defined( 'ABSPATH' ) || exit;

define( 'DOORMAN_AI_VERSION', '0.3.4' );
define( 'DOORMAN_AI_FILE', __FILE__ );

if ( PHP_VERSION_ID < 80100 ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Doorman.ai needs PHP 8.1 or later.', 'doorman-ai' ) . '</p></div>';
		}
	);
	return;
}

require_once __DIR__ . '/src/autoload.php';

register_activation_hook( __FILE__, array( \DoormanAi\WordPress\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \DoormanAi\WordPress\Plugin::class, 'deactivate' ) );

\DoormanAi\WordPress\Plugin::instance()->boot();
