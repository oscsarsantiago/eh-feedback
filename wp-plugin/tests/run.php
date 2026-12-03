<?php
/**
 * Plain-PHP tests (no WordPress needed): who sees the widget, and "no outside connections".
 * Run: php tests/run.php   (exit code 1 on failure)
 *
 * @package EhFeedback
 */

define( 'ABSPATH', __DIR__ . '/' );


require_once dirname( __DIR__ ) . '/eh-feedback/includes/class-eh-feedback-visibility.php';

$failures = 0;
$count    = 0;

/**
 * Compare and report.
 *
 * @param mixed  $expected Expected value.
 * @param mixed  $actual   Actual value.
 * @param string $label    What is checked.
 */
function check( $expected, $actual, $label ) {
	global $failures, $count;
	++$count;
	if ( $expected !== $actual ) {
		++$failures;
		echo 'FAIL: ' . $label . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ")\n";
	}
}

$V = 'Eh_Feedback_Visibility';

// Nothing is added without a key, in every mode.
foreach ( array( 'everyone', 'logged_in', 'link', 'nonsense' ) as $mode ) {
	check( 'none', $V::plan( false, $mode, true ), "no key, $mode" );
}
check( 'script', $V::plan( true, 'everyone', false ), 'everyone sees it (visitor)' );
check( 'script', $V::plan( true, 'everyone', true ), 'everyone sees it (member)' );
check( 'none', $V::plan( true, 'logged_in', false ), 'logged-in only hides from visitors' );
check( 'script', $V::plan( true, 'logged_in', true ), 'logged-in only shows to members' );
check( 'loader', $V::plan( true, 'link', false ), 'link mode decides in the browser (visitor)' );
check( 'loader', $V::plan( true, 'link', true ), 'link mode decides in the browser (member)' );
// An unknown mode falls back to the safest one.
check( 'none', $V::plan( true, 'nonsense', false ), 'unknown mode hides from visitors' );
check( 'none', $V::plan( true, null, false ), 'null mode hides from visitors' );
check( 'logged_in', $V::clean_mode( array( 'everyone' ) ), 'array mode is rejected' );

require __DIR__ . '/no-outside-connections.php';

// The admin-only classes are loaded only inside wp-admin (eh-feedback.php): code that also runs on
// the site's pages (the board's shortcode, the widget, REST) must never use them, or the page crashes.
$admin_only = array( 'Eh_Feedback_Admin' );
foreach ( glob( dirname( __DIR__ ) . '/eh-feedback/includes/*.php' ) as $file ) {
	if ( 'class-eh-feedback-admin.php' === basename( $file ) ) {
		continue;
	}
	$code = (string) file_get_contents( $file );
	foreach ( $admin_only as $class ) {
		check( false, (bool) preg_match( '/\b' . $class . '::/', $code ), basename( $file ) . " does not use the admin-only $class" );
	}
}

// uninstall.php runs without the plugin loaded: every class it uses must load from its own list
// (W6 recheck: the trait split had broken "delete all data" with a fatal error).
$uninstall_out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/uninstall-loads.php' ) . ' 2>&1' );
check( 'OK', trim( $uninstall_out ), 'uninstall.php loads every class it needs on its own' );

echo $count . ' checks, ' . $failures . " failed\n";
exit( $failures > 0 ? 1 : 0 );
