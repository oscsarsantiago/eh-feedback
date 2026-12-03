<?php
/**
 * Loads exactly the files uninstall.php loads, alone (the plugin itself is not loaded when
 * WordPress runs uninstall.php). Prints "OK" when every class could be declared. Run by run.php in
 * its own PHP process, because a missing file or trait is a fatal error.
 *
 * @package EhFeedback
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_UNINSTALL_PLUGIN', 'eh-feedback/eh-feedback.php' );

$eh_dir = dirname( __DIR__ ) . '/eh-feedback';
$eh_src = (string) file_get_contents( $eh_dir . '/uninstall.php' );
preg_match_all( "#require_once __DIR__ \. '([^']+)';#", $eh_src, $eh_files );
foreach ( $eh_files[1] as $eh_file ) {
	require_once $eh_dir . $eh_file;
}
echo class_exists( 'Eh_Feedback_Schema' ) && class_exists( 'Eh_Feedback_Features' ) && is_callable( array( 'Eh_Feedback_Schema', 'uninstall_all' ) ) ? 'OK' : 'MISSING';
