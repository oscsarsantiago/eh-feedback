<?php
/**
 * Who gets the widget. Pure logic, no WordPress calls, so it can be tested on its own.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides how (and whether) the widget is added to a page.
 */
class Eh_Feedback_Visibility {

	const MODE_EVERYONE  = 'everyone';
	const MODE_LOGGED_IN = 'logged_in';
	const MODE_LINK      = 'link';

	const PLAN_NONE   = 'none';   // Add nothing.
	const PLAN_SCRIPT = 'script'; // Add the normal script tag.
	const PLAN_LOADER = 'loader'; // Add a tiny loader that checks ?feedback=1 in the visitor's browser.

	/**
	 * The allowed modes.
	 *
	 * @return string[]
	 */
	public static function modes() {
		return array( self::MODE_EVERYONE, self::MODE_LOGGED_IN, self::MODE_LINK );
	}

	/**
	 * Anything unknown becomes the safest choice (logged-in users only).
	 *
	 * @param mixed $mode Raw value.
	 * @return string
	 */
	public static function clean_mode( $mode ) {
		return is_string( $mode ) && in_array( $mode, self::modes(), true ) ? $mode : self::MODE_LOGGED_IN;
	}

	/**
	 * What to add to the page.
	 *
	 * The "link" mode is decided in the visitor's browser (not here) so that page caches,
	 * which keep one copy of the page for everyone, cannot show or hide it for the wrong people.
	 *
	 * @param bool   $has_key      Whether a project key is saved.
	 * @param string $mode         One of the modes.
	 * @param bool   $is_logged_in Whether the visitor is logged in.
	 * @return string One of the PLAN_ constants.
	 */
	public static function plan( $has_key, $mode, $is_logged_in ) {
		if ( ! $has_key ) {
			return self::PLAN_NONE;
		}
		switch ( self::clean_mode( $mode ) ) {
			case self::MODE_EVERYONE:
				return self::PLAN_SCRIPT;
			case self::MODE_LINK:
				return self::PLAN_LOADER;
			default:
				return $is_logged_in ? self::PLAN_SCRIPT : self::PLAN_NONE;
		}
	}
}
