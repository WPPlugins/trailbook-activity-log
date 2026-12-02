<?php
/**
 * Plugin Name:       TrailBook - Activity Log
 * Plugin URI:        https://quietplugins.com/trailbook/
 * Description:       A calm, readable activity log: who changed which page, which plugins were updated or removed, and which settings changed.
 * Version:           0.1.2
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Quiet Plugins
 * Author URI:        https://quietplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trailbook-activity-log
 */

defined( 'ABSPATH' ) || exit;

define( 'TRAILBOOK_VERSION', '0.1.2' );
define( 'TRAILBOOK_FILE', __FILE__ );
define( 'TRAILBOOK_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRAILBOOK_URL', plugin_dir_url( __FILE__ ) );

// The shared Quiet Plugins menu and admin look. Only the newest copy across all
// Quiet Plugins is loaded, see quiet-core/load.php.
require_once TRAILBOOK_DIR . 'quiet-core/load.php';

require_once TRAILBOOK_DIR . 'includes/class-db.php';
require_once TRAILBOOK_DIR . 'includes/class-settings.php';
require_once TRAILBOOK_DIR . 'includes/class-logger.php';
require_once TRAILBOOK_DIR . 'includes/class-events.php';
require_once TRAILBOOK_DIR . 'includes/class-describer.php';
require_once TRAILBOOK_DIR . 'includes/class-peckorder.php';
require_once TRAILBOOK_DIR . 'includes/class-links.php';
require_once TRAILBOOK_DIR . 'includes/class-meerscout.php';
require_once TRAILBOOK_DIR . 'includes/class-goosewatch.php';
require_once TRAILBOOK_DIR . 'includes/class-export.php';
require_once TRAILBOOK_DIR . 'includes/class-privacy.php';

// Always loaded (only Admin::init() is admin-only): add-ons use its filter helpers from cron too.
require_once TRAILBOOK_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'Trailbook\\DB', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Trailbook\\DB', 'deactivate' ) );

// Events are hooked right away (not on init), because some of them, like plugin
// activation and updates, can happen before init on the same request.
Trailbook\Events::init();
Trailbook\PeckOrder::init();
Trailbook\Links::init();
Trailbook\MeerScout::init();
Trailbook\GooseWatch::init();
Trailbook\Settings::init();
Trailbook\Privacy::init();
// Our entry in the shared Quiet Plugins menu, on every request: the shared reports also run from cron.
add_filter( 'quiet_plugins_products', array( 'Trailbook\\Admin', 'product' ) );
// Read on every page view: load it with WordPress's own options (see Core::repair_autoload()).
add_filter( 'quiet_plugins_autoload', static fn( $o ) => $o + array( 'trailbook_db_version' => null ) );

add_action(
	'init',
	static function () {
		Trailbook\DB::maybe_upgrade();
		if ( ! wp_next_scheduled( Trailbook\DB::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Trailbook\DB::PRUNE_HOOK );
		}
		if ( is_admin() ) {
			Trailbook\Admin::init();
			Trailbook\Export::init();
		}
	}
);

add_action( Trailbook\DB::PRUNE_HOOK, array( 'Trailbook\\DB', 'prune' ) );
