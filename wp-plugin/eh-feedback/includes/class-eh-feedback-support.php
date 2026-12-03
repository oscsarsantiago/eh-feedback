<?php
/**
 * The small "support the developer" note (W5; since 0.11.0 the orange card at the bottom of the
 * board's sidebar: Eh_Feedback_Dashboard::config() hands it to the board, see for_board()).
 *
 * - Shown only in our own dashboard (wp-admin "Feedback" page and the [eh_feedback] shortcode),
 *   only to owners and team members. Never to clients or guests, never in the feedback button,
 *   never on other wp-admin pages or the public site.
 * - Dismissing hides it for ONE HOUR (a per-person, per-site time stored in user meta), then it comes back.
 * - The texts come from messages.php inside the plugin: nothing is fetched from anywhere. The
 *   link is a plain https link (no tracking, no remote pictures or scripts).
 * - Dismiss is a normal form post to admin-post.php with a nonce and a capability check (no
 *   JavaScript needed).
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Support banner.
 */
class Eh_Feedback_Support {

	const ACTION       = 'eh_feedback_support_dismiss';
	const DISMISS_META = 'eh_feedback_support_hidden_until';
	const HIDE_SECONDS = HOUR_IN_SECONDS;
	const MESSAGES     = 'messages.php';

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Who may see the banner: owners and team members. Everyone else (clients, guests, no access) never.
	 *
	 * @param int $user_id User ID (0 = guest).
	 * @return bool
	 */
	public static function can_see( $user_id ) {
		return (int) $user_id > 0 && Eh_Feedback_Permissions::is_team( $user_id );
	}

	/**
	 * Whether this person dismissed the banner less than an hour ago.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $now     Time (tests); default now.
	 * @return bool
	 */
	public static function is_hidden( $user_id, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$until = get_user_option( self::DISMISS_META, (int) $user_id );
		if ( ! is_scalar( $until ) || 1 !== preg_match( '/^[0-9]{1,12}$/', (string) $until ) ) {
			return false;
		}
		$until = (int) $until;
		// A value more than one hour ahead is not ours (damaged): ignore it, the banner shows again.
		return $until > $now && $until <= $now + self::HIDE_SECONDS;
	}

	/**
	 * Hides the banner for this person for one hour.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $now     Time (tests); default now.
	 */
	public static function dismiss( $user_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( (int) $user_id > 0 ) {
			update_user_option( (int) $user_id, self::DISMISS_META, $now + self::HIDE_SECONDS );
		}
	}

	/**
	 * The messages from messages.php, cleaned: wrong entries are skipped.
	 *
	 * @return array<int,array{id:string,text:string,label:string,url:string}>
	 */
	public static function messages() {
		$file = plugin_dir_path( EH_FEEDBACK_FILE ) . self::MESSAGES;
		$list = file_exists( $file ) ? include $file : array();
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id    = isset( $item['id'] ) && is_string( $item['id'] ) ? sanitize_key( $item['id'] ) : '';
			$text  = isset( $item['text'] ) && is_string( $item['text'] ) ? trim( wp_strip_all_tags( $item['text'] ) ) : '';
			$label = isset( $item['label'] ) && is_string( $item['label'] ) ? trim( wp_strip_all_tags( $item['label'] ) ) : '';
			$url   = isset( $item['url'] ) && is_string( $item['url'] ) ? esc_url_raw( $item['url'], array( 'https' ) ) : '';
			if ( '' === $id || '' === $text || '' === $label || '' === $url ) {
				continue;
			}
			$out[] = array(
				'id'    => $id,
				'text'  => $text,
				'label' => $label,
				'url'   => $url,
			);
		}
		return $out;
	}

	/**
	 * The message to show now: they take turns, a different one each hour.
	 *
	 * @param int|null $now Time (tests); default now.
	 * @return array{id:string,text:string,label:string,url:string}|null
	 */
	public static function current_message( $now = null ) {
		$list = self::messages();
		if ( array() === $list ) {
			return null;
		}
		$now = null === $now ? time() : (int) $now;
		return $list[ (int) floor( $now / HOUR_IN_SECONDS ) % count( $list ) ];
	}

	/**
	 * The banner's HTML for this person ('' when they should not see one right now).
	 *
	 * @param int      $user_id  User ID.
	 * @param string   $back_url Where to return after "Dismiss" (the page they are on).
	 * @param int|null $now      Time (tests).
	 * @return string Escaped HTML.
	 */
	public static function render( $user_id, $back_url, $now = null ) {
		if ( ! self::can_see( $user_id ) || self::is_hidden( $user_id, $now ) ) {
			return '';
		}
		$message = self::current_message( $now );
		if ( null === $message ) {
			return '';
		}
		$style  = 'display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:0 0 12px;padding:8px 12px;border:1px solid #c3c4c7;border-left:4px solid #2271b1;background:#fff;color:#1d2327;font-size:14px;line-height:1.5;';
		$button = 'margin-left:auto;cursor:pointer;';
		return '<div class="eh-feedback-support" role="note" style="' . esc_attr( $style ) . '">'
			. '<span>' . esc_html( $message['text'] ) . ' <a href="' . esc_url( $message['url'], array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $message['label'] ) . '</a></span>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. '<input type="hidden" name="redirect_to" value="' . esc_attr( esc_url_raw( $back_url ) ) . '" />'
			. wp_nonce_field( self::ACTION, '_wpnonce', false, false )
			. '<button type="submit" class="button-link" style="' . esc_attr( $button ) . '" title="' . esc_attr__( 'Hide this for one hour', 'eh-feedback' ) . '">' . esc_html__( 'Dismiss', 'eh-feedback' ) . '</button>'
			. '</form>'
			. '</div>';
	}

	/**
	 * The note as data for the board (0.11.0: the small coffee card at the bottom of the sidebar),
	 * or null when this person should not see one now. The board shows the words as text and the
	 * link only as an https link; "Dismiss" is the same nonce-protected form post as before.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $now     Time (tests).
	 * @return array{text:string,label:string,url:string,dismiss:array{url:string,action:string,nonce:string}}|null
	 */
	public static function for_board( $user_id, $now = null ) {
		if ( ! self::can_see( $user_id ) || self::is_hidden( $user_id, $now ) ) {
			return null;
		}
		$message = self::current_message( $now );
		if ( null === $message ) {
			return null;
		}
		return array(
			'text'    => $message['text'],
			'label'   => $message['label'],
			'url'     => $message['url'],
			'dismiss' => array(
				'url'    => admin_url( 'admin-post.php' ),
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
			),
		);
	}

	/**
	 * "Dismiss": nonce, then capability, then one hour of quiet. Goes back to the page it came from.
	 */
	public static function handle_dismiss() {
		check_admin_referer( self::ACTION );
		if ( ! self::can_see( get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'eh-feedback' ), 403 );
		}
		self::dismiss( get_current_user_id() );
		$back = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
		wp_safe_redirect( '' !== $back ? $back : Eh_Feedback_Dashboard::admin_url() );
		exit;
	}
}
