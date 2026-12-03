<?php
/**
 * Where the dashboard shows (W3): a wp-admin page (menu item "Feedback", for anyone with the
 * plugin's client capability) and the shortcode [eh_feedback] on any page, so clients never need
 * to see wp-admin.
 *
 * The page only holds an empty box plus a JSON block with this site's own REST address, the REST
 * nonce and the person's display name. The dashboard itself (assets/eh-dashboard.js, built from
 * dashboard/ with `vite build --mode wp`) is shipped inside the plugin, runs inside a Shadow DOM
 * (so the theme's CSS and ours never touch each other) and loads nothing from anywhere else.
 * All data comes through Eh_Feedback_Board's routes, which check permissions on every row.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard page, shortcode and assets.
 */
class Eh_Feedback_Dashboard {

	const PAGE        = 'eh-feedback-board';
	/**
	 * The settings page's slug (the same as PAGE in class-eh-feedback-admin.php). Written out here because the admin class
	 * is only loaded inside wp-admin, and the board also runs on a page of the site (the shortcode).
	 */
	const SETTINGS_PAGE = 'eh-feedback';
	const SHORTCODE   = 'eh_feedback';
	const HANDLE      = 'eh-feedback-dashboard';
	const FILE        = 'assets/eh-dashboard.js';
	const CONFIG_ID   = 'eh-feedback-dashboard-config';
	const ROOT_ID     = 'eh-feedback-root';

	/**
	 * The wp-admin page's hook suffix (set by menu()).
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Whether this request already has a dashboard box (one per page; a second shortcode adds nothing).
	 *
	 * @var bool
	 */
	private static $mounted = false;

	/**
	 * Hook up.
	 */
	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ), 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_enqueue' ) );
		add_action( 'admin_footer', array( __CLASS__, 'print_config' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_config' ), 1 );
	}

	/**
	 * Whether a wp-admin hook suffix is the Eh? board page.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	public static function is_board_hook( $hook ) {
		return '' !== self::$hook && self::$hook === $hook;
	}

	/**
	 * Whether the built dashboard file is there (a plugin built without it shows a notice instead).
	 *
	 * @return bool
	 */
	public static function has_build() {
		return file_exists( plugin_dir_path( EH_FEEDBACK_FILE ) . self::FILE );
	}

	/**
	 * Address of the wp-admin page.
	 *
	 * @return string
	 */
	public static function admin_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Address of the board page the owner chose in the settings ("Board page"), if it is still a
	 * published page. Never guessed from where the shortcode happens to appear: anyone who can
	 * publish a post could otherwise put their own page behind every ticket link.
	 *
	 * @return string '' if none.
	 */
	public static function front_url() {
		$id = (int) Eh_Feedback_Settings::get( 'board_page' );
		if ( $id <= 0 || 'page' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
			return '';
		}
		$url = get_permalink( $id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Where a ticket opens: clients on the page with the shortcode when there is one (some sites
	 * keep clients out of wp-admin), the team in wp-admin. The ticket is opened by the address
	 * "fragment" (#/t/<number>; older #/p/<project>/t/<ticket> still works), which the dashboard reads.
	 *
	 * @param array<string,mixed> $ticket  Ticket row.
	 * @param int                 $user_id Who will open it.
	 * @return string
	 */
	public static function ticket_url( $ticket, $user_id ) {
		$front = Eh_Feedback_Permissions::is_team( $user_id ) ? '' : self::front_url();
		$base  = '' !== $front ? $front : self::admin_url();
		if ( ! is_array( $ticket ) || ! Eh_Feedback_Store::is_uuid( isset( $ticket['id'] ) ? $ticket['id'] : '' ) || ! Eh_Feedback_Store::is_uuid( isset( $ticket['project_id'] ) ? $ticket['project_id'] : '' ) ) {
			return $base;
		}
		$number = Eh_Feedback_Links::ticket_number( $ticket );
		if ( $number > 0 ) {
			return $base . '#/t/' . $number; // The board looks the number up (GET tickets/number/<n>).
		}
		return $base . '#/p/' . strtolower( $ticket['project_id'] ) . '/t/' . strtolower( $ticket['id'] );
	}

	/**
	 * The dashboard's settings. Only this site's own addresses; the nonce proves the request comes
	 * from a page this person is looking at.
	 *
	 * @return array<string,mixed>
	 */
	public static function config() {
		$user = wp_get_current_user();
		return array(
			'root'     => rest_url( Eh_Feedback_Rest::NS . '/' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'user'     => array(
				'id'   => (string) (int) $user->ID,
				'name' => (string) $user->display_name,
			),
			'login'    => wp_login_url(),
			'ajax'     => admin_url( 'admin-ajax.php' ),
			// 0.11.0: the support note lives in the board's sidebar (team and owners only, null otherwise).
			'support'  => Eh_Feedback_Support::for_board( (int) $user->ID ),
			// The board's "Settings" link: only for the people who may change the settings.
			'settings' => Eh_Feedback_Permissions::can_manage_settings( (int) $user->ID ) ? admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE ) : '',
		);
	}

	/**
	 * Pages with the shortcode depend on who is looking: never let a page cache keep them.
	 */
	public static function no_cache() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof WP_Post && has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
			if ( ! headers_sent() ) {
				nocache_headers();
			}
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The shared signal page-cache plugins read; it must have this name.
			}
		}
	}

	/**
	 * The "Feedback" menu item (anyone with the plugin's client capability: clients, team, owners).
	 */
	public static function menu() {
		self::$hook = (string) add_menu_page(
			__( 'Feedback', 'eh-feedback' ),
			__( 'Feedback', 'eh-feedback' ),
			Eh_Feedback_Roles::CAP_CLIENT,
			self::PAGE,
			array( __CLASS__, 'render_admin' ),
			'dashicons-format-chat',
			58
		);
		// Under it: "Board" (the page itself) and, for people who may change settings, a "Settings"
		// link to Settings > Eh? Feedback (0.13.1), so it is found next to the board.
		add_submenu_page( self::PAGE, __( 'Feedback', 'eh-feedback' ), __( 'Board', 'eh-feedback' ), Eh_Feedback_Roles::CAP_CLIENT, self::PAGE, array( __CLASS__, 'render_admin' ) );
		add_submenu_page( self::PAGE, __( 'Eh? Feedback settings', 'eh-feedback' ), __( 'Settings', 'eh-feedback' ), Eh_Feedback_Roles::CAP_MANAGE, 'options-general.php?page=' . self::SETTINGS_PAGE );
	}

	/**
	 * Loads the dashboard file on our wp-admin page only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function admin_enqueue( $hook ) {
		if ( '' !== self::$hook && self::$hook === $hook && self::has_build() && Eh_Feedback_Permissions::can_use_dashboard( get_current_user_id() ) ) {
			self::enqueue();
			self::$mounted = true;
		}
	}

	/**
	 * React from WordPress itself (W6): the board file does not bundle React (wordpress.org's Plugin
	 * Check asks plugins to use WordPress' copy). Script handles of WordPress core, shipped with
	 * WordPress (never loaded from anywhere else).
	 */
	const REACT_DEPS = array( 'react', 'react-dom' );

	/**
	 * The dashboard file, deferred, in the footer, after WordPress' React.
	 */
	private static function enqueue() {
		// The board's two fonts (0.11.0), from the plugin's own folder: never from a font service.
		wp_enqueue_style( self::HANDLE . '-fonts', plugins_url( 'assets/eh-fonts.css', EH_FEEDBACK_FILE ), array(), EH_FEEDBACK_VERSION );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( self::FILE, EH_FEEDBACK_FILE ),
			self::REACT_DEPS,
			EH_FEEDBACK_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * The settings block (JSON, not code), before the dashboard file runs. Only when a box exists.
	 */
	public static function print_config() {
		if ( ! self::$mounted || get_current_user_id() <= 0 ) {
			return;
		}
		$json = wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES );
		printf(
			'<script type="application/json" id="%s">%s</script>' . "\n",
			esc_attr( self::CONFIG_ID ),
			$json // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, &, quotes hex-escaped: cannot end the tag.
		);
	}

	/**
	 * The empty box the dashboard draws into.
	 *
	 * @return string
	 */
	private static function box() {
		return '<div id="' . esc_attr( self::ROOT_ID ) . '" class="eh-feedback-root"><noscript>' . esc_html__( 'The feedback board needs JavaScript.', 'eh-feedback' ) . '</noscript></div>';
	}

	/**
	 * Notice text in a plain paragraph.
	 *
	 * @param string $text Already translated text (plain).
	 * @return string
	 */
	private static function notice( $text ) {
		return '<p class="eh-feedback-notice">' . esc_html( $text ) . '</p>';
	}

	/**
	 * [eh_feedback]: the board on any page. Logged out: a "Log in" link that comes back to this page.
	 *
	 * @return string
	 */
	public static function shortcode() {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			$page = is_singular() ? (int) get_queried_object_id() : 0;
			$back = $page > 0 ? get_permalink( $page ) : home_url( '/' );
			return '<p class="eh-feedback-login"><a href="' . esc_url( wp_login_url( is_string( $back ) ? $back : home_url( '/' ) ) ) . '">' . esc_html__( 'Log in', 'eh-feedback' ) . '</a> ' . esc_html__( 'to see your feedback.', 'eh-feedback' ) . '</p>';
		}
		if ( ! Eh_Feedback_Permissions::can_use_dashboard( $uid ) ) {
			return self::notice( __( 'Your account does not have access to the feedback board.', 'eh-feedback' ) );
		}
		if ( ! self::has_build() ) {
			return self::notice( __( 'The feedback board is not available: this copy of the plugin was installed without its dashboard file.', 'eh-feedback' ) );
		}
		if ( self::$mounted ) {
			return ''; // One board per page.
		}
		self::$mounted = true;
		self::enqueue();
		return self::box(); // The support note is inside the board now (its sidebar), see config().
	}

	/**
	 * The wp-admin page.
	 */
	public static function render_admin() {
		if ( ! Eh_Feedback_Permissions::can_use_dashboard( get_current_user_id() ) ) {
			wp_die( esc_html__( 'You do not have permission to open this page.', 'eh-feedback' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap">';
		if ( self::has_build() ) {
			echo self::box(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped pieces.
		} else {
			echo self::notice( __( 'The feedback board is not available: this copy of the plugin was installed without its dashboard file.', 'eh-feedback' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		}
		echo '</div>';
	}
}
