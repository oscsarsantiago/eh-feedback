<?php
/**
 * Adds the feedback button to the public side of the site, and to wp-admin when the owner turns on
 * "widget_in_admin" (off by default; never on the Eh? board page itself).
 *
 * The widget file is shipped inside the plugin (assets/eh-widget.js, built from widget/ with
 * `vite build --mode wp`); nothing is loaded from anywhere else. Its settings are printed as a JSON
 * block (not code): the site's own REST addresses, a REST nonce for logged-in visitors, the login
 * page. Who gets the button follows Eh_Feedback_Visibility (setting "widget_mode"), and logged-in
 * people whose role may not send feedback never get it.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Front-end output.
 */
class Eh_Feedback_Frontend {

	const HANDLE    = 'eh-feedback-widget';
	const CONFIG_ID = 'eh-feedback-config';
	const FILE      = 'assets/eh-widget.js';

	/**
	 * Whether this wp-admin page got the button (set by admin_enqueue()).
	 *
	 * @var bool
	 */
	private static $in_admin = false;

	/**
	 * Hook up. The wp_ hooks are the public side; the admin_ ones only act when the owner turned on
	 * the button in wp-admin.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Settings first (priority 1), then WordPress prints footer scripts (20), then the loader (99).
		add_action( 'wp_footer', array( __CLASS__, 'print_config' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_loader' ), 99 );
		// admin_footer runs before wp-admin prints its footer scripts, so the settings come first there too.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_enqueue' ) );
		add_action( 'admin_footer', array( __CLASS__, 'admin_print_config' ), 1 );
	}

	/**
	 * Whether a wp-admin page gets the button: only when the owner turned it on, only for logged-in
	 * people who may send feedback (the "who sees the button" mode is for the public side; everyone in
	 * wp-admin is logged in), and never on the Eh? board page itself.
	 *
	 * @param string $hook The admin page's hook suffix.
	 * @return string An Eh_Feedback_Visibility::PLAN_ constant (none or script).
	 */
	public static function admin_plan( $hook ) {
		if ( ! Eh_Feedback_Settings::get( 'widget_in_admin' ) || ! self::has_widget() || Eh_Feedback_Dashboard::is_board_hook( (string) $hook ) ) {
			return Eh_Feedback_Visibility::PLAN_NONE;
		}
		$uid = get_current_user_id();
		return ( $uid > 0 && Eh_Feedback_Permissions::can_submit( $uid ) ) ? Eh_Feedback_Visibility::PLAN_SCRIPT : Eh_Feedback_Visibility::PLAN_NONE;
	}

	/**
	 * The widget file on wp-admin pages (when admin_plan() says so).
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function admin_enqueue( $hook ) {
		if ( Eh_Feedback_Visibility::PLAN_SCRIPT !== self::admin_plan( $hook ) ) {
			return;
		}
		self::enqueue_widget();
		self::$in_admin = true;
	}

	/**
	 * The settings block on wp-admin pages that got the button.
	 */
	public static function admin_print_config() {
		if ( self::$in_admin ) {
			self::print_json();
		}
	}

	/**
	 * Whether the built widget file is there (a plugin built without it adds nothing).
	 *
	 * @return bool
	 */
	public static function has_widget() {
		return file_exists( plugin_dir_path( EH_FEEDBACK_FILE ) . self::FILE );
	}

	/**
	 * What to add on this request.
	 *
	 * @return string An Eh_Feedback_Visibility::PLAN_ constant.
	 */
	public static function plan() {
		if ( is_admin() || is_feed() || is_embed() || is_customize_preview() ) {
			return Eh_Feedback_Visibility::PLAN_NONE;
		}
		$uid = get_current_user_id();
		if ( $uid > 0 && ! Eh_Feedback_Permissions::can_submit( $uid ) ) {
			return Eh_Feedback_Visibility::PLAN_NONE; // Logged in with "No access".
		}
		return Eh_Feedback_Visibility::plan( self::has_widget(), Eh_Feedback_Settings::get( 'widget_mode' ), $uid > 0 );
	}

	/**
	 * Address of the widget file, with the plugin version so browsers pick up updates.
	 *
	 * @return string
	 */
	public static function widget_url() {
		return add_query_arg( 'ver', EH_FEEDBACK_VERSION, plugins_url( self::FILE, EH_FEEDBACK_FILE ) );
	}

	/**
	 * The widget's settings. Only this site's own addresses; the nonce only for logged-in visitors.
	 * "recorder" + "record" (W4b) only for people who may have a recording
	 * (Eh_Feedback_Recordings::may_record()). "record" is the owner's mode: "link" = the widget loads
	 * the recorder only after a ?feedback=1 link (or its 1-hour cookie), "everyone" = always.
	 *
	 * @return array<string,string>
	 */
	public static function config() {
		$config   = array(
			'session' => rest_url( Eh_Feedback_Rest::NS . '/session' ),
			'tickets' => rest_url( Eh_Feedback_Rest::NS . '/tickets' ),
			'nonce'   => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'login'   => wp_login_url(),
			'ajax'    => admin_url( 'admin-ajax.php' ),
		);
		$recorder = Eh_Feedback_Recordings::may_record( get_current_user_id() ) ? Eh_Feedback_Recordings::recorder_url() : '';
		if ( '' !== $recorder ) {
			$config['recorder'] = $recorder;
			$config['record']   = Eh_Feedback_Recordings::mode();
		}
		return $config;
	}

	/**
	 * Normal case: the widget file, async in the footer (does not slow the page down).
	 */
	public static function enqueue() {
		if ( Eh_Feedback_Visibility::PLAN_SCRIPT !== self::plan() ) {
			return;
		}
		self::enqueue_widget();
	}

	/**
	 * Adds the widget file: async in the footer.
	 */
	private static function enqueue_widget() {
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( self::FILE, EH_FEEDBACK_FILE ),
			array(),
			EH_FEEDBACK_VERSION,
			array(
				'strategy'  => 'async',
				'in_footer' => true,
			)
		);
	}

	/**
	 * The settings block (JSON, not code), before the widget file runs.
	 */
	public static function print_config() {
		if ( Eh_Feedback_Visibility::PLAN_NONE === self::plan() ) {
			return;
		}
		self::print_json();
	}

	/**
	 * Prints the settings block.
	 */
	private static function print_json() {
		$json = wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES );
		printf(
			'<script type="application/json" id="%s">%s</script>' . "\n",
			esc_attr( self::CONFIG_ID ),
			$json // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, &, quotes hex-escaped: cannot end the tag.
		);
	}

	/**
	 * "Only with ?feedback=1" mode: decided in the visitor's browser and remembered for an hour in a
	 * cookie, so page caches (one copy for everyone) can't show or hide it for the wrong people.
	 */
	public static function print_loader() {
		if ( Eh_Feedback_Visibility::PLAN_LOADER !== self::plan() ) {
			return;
		}
		$js = '(function(src){'
			. 'var q=/[?&]feedback=1(&|$)/.test(location.search),h=/(^|;\\s*)eh_feedback=1/.test(document.cookie);'
			. 'if(!q&&!h)return;'
			. 'if(q)document.cookie="eh_feedback=1; max-age=3600; path=/; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"");'
			. 'var s=document.createElement("script");s.src=src;s.async=true;document.head.appendChild(s);'
			. '})(' . wp_json_encode( self::widget_url(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES ) . ');';
		wp_print_inline_script_tag( $js, array( 'id' => 'eh-feedback-loader' ) );
	}
}
