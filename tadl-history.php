<?php
/**
 * Plugin Name:       TADL History
 * Description:       See and manage your WordPress activity log.
 * Version:           0.3.2
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Traverse Area District Library
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-history
 * Update URI:        https://wordpress.tools.tadl.org/plugins/tadl-history
 */

namespace TADL\WPHistory;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.3.2';

require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-capture.php';
require_once __DIR__ . '/includes/class-update-discovery.php';
require_once __DIR__ . '/includes/class-importer.php';
require_once __DIR__ . '/includes/class-widget.php';
require_once __DIR__ . '/includes/class-insights-data.php';
require_once __DIR__ . '/includes/class-insights.php';
require_once __DIR__ . '/includes/class-admin.php';

register_activation_hook( __FILE__, [ Store::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Store::class, 'deactivate' ] );
add_action( Store::PURGE_HOOK, [ Store::class, 'purge' ] );
add_action( Store::PURGE_CONTINUATION, [ Store::class, 'purge' ] );

add_action( 'plugins_loaded', static function (): void {
	Store::upgrade();
	Capture::register();
	UpdateDiscovery::register();
	if ( is_admin() ) {
		Admin::register();
	}
} );

( require __DIR__ . '/includes/tadl-plugin-updates.php' )( __FILE__ );
