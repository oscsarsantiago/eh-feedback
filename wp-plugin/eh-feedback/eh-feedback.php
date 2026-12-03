<?php
/**
 * Plugin Name:       Eh? Feedback
 * Plugin URI:        https://github.com/oscsarsantiago/feedback-app
 * Description:       Website feedback that stays on your own site: clients click anywhere, leave a comment, and a ticket lands on your board. No outside service needed.
 * Version:           0.15.4
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Eh? Feedback
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       eh-feedback
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

define( 'EH_FEEDBACK_VERSION', '0.15.4' );
define( 'EH_FEEDBACK_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-eh-feedback-visibility.php';
require_once __DIR__ . '/includes/class-eh-feedback-schema.php';
require_once __DIR__ . '/includes/class-eh-feedback-samples.php';
require_once __DIR__ . '/includes/class-eh-feedback-store.php';
require_once __DIR__ . '/includes/class-eh-feedback-settings.php';
require_once __DIR__ . '/includes/class-eh-feedback-roles.php';
require_once __DIR__ . '/includes/class-eh-feedback-permissions.php';
require_once __DIR__ . '/includes/class-eh-feedback-links.php';
require_once __DIR__ . '/includes/class-eh-feedback-http-error.php';
require_once __DIR__ . '/includes/class-eh-feedback-scrub.php';
require_once __DIR__ . '/includes/class-eh-feedback-files.php';
require_once __DIR__ . '/includes/class-eh-feedback-recordings.php';
require_once __DIR__ . '/includes/class-eh-feedback-guard.php';
require_once __DIR__ . '/includes/class-eh-feedback-intake.php';
require_once __DIR__ . '/includes/class-eh-feedback-file-response.php';
require_once __DIR__ . '/includes/class-eh-feedback-rest.php';
// Eh_Feedback_Board is split by topic into traits (loaded first).
require_once __DIR__ . '/includes/trait-eh-feedback-board-reading.php';
require_once __DIR__ . '/includes/trait-eh-feedback-board-texts.php';
require_once __DIR__ . '/includes/trait-eh-feedback-board-tickets.php';
require_once __DIR__ . '/includes/trait-eh-feedback-board-steps.php';
require_once __DIR__ . '/includes/trait-eh-feedback-board-columns.php';
require_once __DIR__ . '/includes/trait-eh-feedback-board-stages.php';
require_once __DIR__ . '/includes/class-eh-feedback-board.php';
// Eh_Feedback_Features is split the same way.
require_once __DIR__ . '/includes/trait-eh-feedback-features-unread.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-groups.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-tags.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-archive.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-mentions.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-notifications.php';
require_once __DIR__ . '/includes/class-eh-feedback-features.php';
require_once __DIR__ . '/includes/class-eh-feedback-attachments.php';
require_once __DIR__ . '/includes/class-eh-feedback-dashboard.php';
require_once __DIR__ . '/includes/class-eh-feedback-support.php';
require_once __DIR__ . '/includes/class-eh-feedback-accounts.php';
require_once __DIR__ . '/includes/class-eh-feedback-frontend.php';

register_activation_hook( __FILE__, array( 'Eh_Feedback_Schema', 'activate' ) );
add_action( 'plugins_loaded', array( 'Eh_Feedback_Schema', 'maybe_upgrade' ) );
add_action( 'wp_initialize_site', array( 'Eh_Feedback_Schema', 'on_new_site' ), 200 );
add_action( 'admin_init', array( 'Eh_Feedback_Samples', 'on_admin_init' ) ); // 0.15.4: starter columns after an update.
Eh_Feedback_Roles::init();
Eh_Feedback_Links::init();
Eh_Feedback_Rest::init();
Eh_Feedback_Board::init();
Eh_Feedback_Features::init();
Eh_Feedback_Attachments::init();
Eh_Feedback_Dashboard::init();
Eh_Feedback_Support::init();
Eh_Feedback_Accounts::init();
Eh_Feedback_Frontend::init();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-eh-feedback-admin.php';
	Eh_Feedback_Admin::init();
}
