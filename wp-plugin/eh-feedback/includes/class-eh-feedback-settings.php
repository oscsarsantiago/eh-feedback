<?php
/**
 * Plugin settings (one option per site) and their cleaning.
 *
 * Who-is-what (role mapping) lives in Eh_Feedback_Roles; "clients see own or all clients'
 * feedback" lives on the project row. Everything here is a plain on/off or a role name.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings option.
 */
class Eh_Feedback_Settings {

	const OPTION = 'eh_feedback_settings';

	/**
	 * Defaults. Guests are off until the owner turns them on (decision 2026-11-30).
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'guests_enabled'      => false,
			// Guests get an account + one-time login link (W2b). On unless the owner turns it off;
			// only matters while guests are on.
			'guest_accounts'      => true,
			'guest_account_role'  => 'subscriber',
			// Who sees the feedback button (Eh_Feedback_Visibility): logged-in people by default.
			'widget_mode'         => Eh_Feedback_Visibility::MODE_LOGGED_IN,
			// Also show the button inside wp-admin (to logged-in people who may send feedback). Off by default.
			'widget_in_admin'     => false,
			// The page that holds [eh_feedback] (0 = none: ticket links open wp-admin). Owner's choice only.
			'board_page'          => 0,
			'delete_on_uninstall' => false,
			// The 15 s screen recording (W4b): off, only after a ?feedback=1 link (default), or everyone.
			'recording_mode'      => 'link',
			// Delete recordings older than this many months; 0 keeps them (see the recordings class).
			'recording_months'    => 0,
		);
	}

	/**
	 * All settings, cleaned.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Cleans submitted or stored values. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();
		foreach ( array( 'guests_enabled', 'delete_on_uninstall', 'widget_in_admin' ) as $flag ) {
			$out[ $flag ] = ! empty( $input[ $flag ] ) && '0' !== $input[ $flag ];
		}
		// Missing = the default (on), so sites updated from 0.3.0 get it; the form always sends it.
		if ( array_key_exists( 'guest_accounts', $input ) ) {
			$out['guest_accounts'] = ! empty( $input['guest_accounts'] ) && '0' !== $input['guest_accounts'];
		}
		if ( isset( $input['guest_account_role'] ) && is_string( $input['guest_account_role'] ) ) {
			$role                      = sanitize_key( $input['guest_account_role'] );
			$out['guest_account_role'] = '' !== $role ? $role : $out['guest_account_role']; // Empty = the default.
		}
		if ( isset( $input['widget_mode'] ) ) {
			$out['widget_mode'] = Eh_Feedback_Visibility::clean_mode( $input['widget_mode'] );
		}
		if ( isset( $input['board_page'] ) && is_scalar( $input['board_page'] ) ) {
			$out['board_page'] = absint( $input['board_page'] );
		}
		if ( isset( $input['recording_mode'] ) && in_array( $input['recording_mode'], array( 'off', 'link', 'everyone' ), true ) ) {
			$out['recording_mode'] = $input['recording_mode'];
		} elseif ( array_key_exists( 'recording_enabled', $input ) && ( empty( $input['recording_enabled'] ) || '0' === $input['recording_enabled'] ) ) {
			$out['recording_mode'] = 'off'; // Saved by a 0.7.0 test build as an on/off switch.
		}
		if ( isset( $input['recording_months'] ) && is_scalar( $input['recording_months'] ) && 1 === preg_match( '/^\s*[0-9]{1,4}\s*$/', (string) $input['recording_months'] ) ) {
			$months                  = (int) $input['recording_months'];
			$out['recording_months'] = ( $months >= 1 && $months <= Eh_Feedback_Recordings::MAX_MONTHS ) ? $months : 0;
		}
		return $out;
	}
}
