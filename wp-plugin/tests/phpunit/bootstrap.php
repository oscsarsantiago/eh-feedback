<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (installed by bin/install-wp-tests.sh) and
 * our plugin. Runs in CI only (needs MySQL); see wp-plugin/README.md.
 *
 * @package EhFeedback
 */

$eh_plugin_root = dirname( __DIR__, 2 );
$eh_tests_dir   = getenv( 'WP_TESTS_DIR' );
if ( ! $eh_tests_dir ) {
	$eh_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}
if ( ! file_exists( $eh_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress test suite not found in $eh_tests_dir. Run bin/install-wp-tests.sh first.\n";
	exit( 1 );
}

// The WordPress test suite needs these polyfills (installed by Composer).
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $eh_plugin_root . '/vendor/yoast/phpunit-polyfills' );
require_once $eh_plugin_root . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

require_once $eh_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () use ( $eh_plugin_root ) {
		require $eh_plugin_root . '/eh-feedback/eh-feedback.php';
	}
);

require $eh_tests_dir . '/includes/bootstrap.php';

// The settings page class is normally loaded in wp-admin only.
require_once $eh_plugin_root . '/eh-feedback/includes/class-eh-feedback-admin.php';
require_once __DIR__ . '/class-eh-test-case.php';
require_once __DIR__ . '/class-eh-rest-test-case.php';
