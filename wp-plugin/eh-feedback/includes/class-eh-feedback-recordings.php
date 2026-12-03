<?php
/**
 * The 15-second screen recording (W4b).
 *
 * What it is: the page changes of the last ~15 seconds before someone pressed the feedback button,
 * recorded in their browser by rrweb (not a video), gzip-compressed by the browser, stored next to
 * the screenshots as rec-<random>.json.gz (Eh_Feedback_Files) and played back on the ticket in a
 * locked-down sandbox (player_html(), served by Eh_Feedback_Rest).
 *
 * Rules:
 * - Owner setting "Screen recording" (mode()): off / only for people who opened a "?feedback=1"
 *   link (the default; the widget checks the link or its 1-hour cookie in the browser) / everyone
 *   who sees the feedback button. Even then only people who may send feedback (may_record()):
 *   logged-in people who may send, logged-out visitors only while guests are on. Recording costs
 *   the visitor a 59 KB download and a page copy every 7.5 s, so it is not on for every page view
 *   by default.
 * - Everything sent is untrusted: check() looks at the real bytes (gzip, a size cap before and
 *   after unpacking, so a small file cannot unpack into gigabytes, and JSON of the expected shape).
 * - Played back only in a sandboxed frame without "allow-same-origin" (its own opaque origin, so
 *   it can never read the site, the login or the nonce), with a Content-Security-Policy that blocks
 *   every request except pictures and fonts from this site itself (see DECISIONS.md W4b).
 * - Optional "delete recordings older than N months" (off by default), run by cleanup_old() when
 *   a team member opens the board, like auto-archive.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Recordings.
 */
class Eh_Feedback_Recordings {

	/** Largest recording file (compressed bytes). Bigger ones are dropped by the widget. */
	const MAX_BYTES = 2097152;

	/** Largest recording once unpacked (gzip bomb guard). The widget uses the same limit. */
	const MAX_EXPANDED = 10485760;

	/** Most page-change events in one recording. */
	const MAX_EVENTS = 50000;

	/** Longest time span of one recording (the widget keeps 10-20 s; generous on purpose). */
	const MAX_SPAN_MS = 120000;

	/** Most recordings removed by one cleanup run (it runs again on the next board load). */
	const MAX_CLEANUP = 200;

	/** Longest "delete after" setting, in months. */
	const MAX_MONTHS = 120;

	/** The player's code, shipped inside the plugin (built from dashboard/player). */
	const PLAYER_FILE = 'assets/eh-player.js';

	/** The recorder's code, shipped inside the plugin (built from widget/src/recorder). */
	const RECORDER_FILE = 'assets/eh-recorder.js';

	/** Setting values of "Screen recording". */
	const MODE_OFF      = 'off';
	const MODE_LINK     = 'link';
	const MODE_EVERYONE = 'everyone';

	/**
	 * The setting's possible values.
	 *
	 * @return string[]
	 */
	public static function modes() {
		return array( self::MODE_OFF, self::MODE_LINK, self::MODE_EVERYONE );
	}

	/**
	 * The owner's choice: off, "link" (only after a ?feedback=1 link; the default) or "everyone"
	 * (everyone who sees the feedback button).
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = Eh_Feedback_Settings::get( 'recording_mode' );
		return in_array( $mode, self::modes(), true ) ? $mode : self::MODE_LINK;
	}

	/**
	 * Whether the owner allows recordings at all.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::MODE_OFF !== self::mode();
	}

	/**
	 * Whether this person may have a recording at all: recordings are on, and they may send
	 * feedback (logged in with a role that may send; logged out only while guests are on). In the
	 * default "link" mode the widget additionally records only after a ?feedback=1 link (decided in
	 * the browser, which page caches can't get wrong). The server can't see that link reliably, so
	 * its upload-link check uses this rule, plus the size and content checks.
	 *
	 * @param int $uid User ID (0 = logged out).
	 * @return bool
	 */
	public static function may_record( $uid ) {
		if ( ! self::enabled() ) {
			return false;
		}
		if ( $uid > 0 ) {
			return Eh_Feedback_Permissions::can_submit( $uid );
		}
		return (bool) Eh_Feedback_Settings::get( 'guests_enabled' );
	}

	/**
	 * Address of the recorder file ('' if the plugin was built without it).
	 *
	 * @return string
	 */
	public static function recorder_url() {
		if ( ! file_exists( plugin_dir_path( EH_FEEDBACK_FILE ) . self::RECORDER_FILE ) ) {
			return '';
		}
		return add_query_arg( 'ver', EH_FEEDBACK_VERSION, plugins_url( self::RECORDER_FILE, EH_FEEDBACK_FILE ) );
	}

	/**
	 * Is this a recording we made? The real bytes decide, never the label:
	 *  1. gzip signature and at most MAX_BYTES;
	 *  2. unpacks to at most MAX_EXPANDED bytes (PHP stops unpacking at the limit: a "gzip bomb"
	 *     that would unpack into gigabytes is refused without ever being unpacked in full);
	 *  3. JSON exactly of the shape { "v": 1, "events": [ { type, data, timestamp }, ... ] } with
	 *     only the rrweb event kinds we record (0-4), a Meta event first, a full page snapshot,
	 *     at most MAX_EVENTS events over at most MAX_SPAN_MS.
	 * The player checks the contents again (it treats them as hostile anyway).
	 *
	 * @param mixed $bytes Uploaded file.
	 * @return bool
	 */
	public static function check( $bytes ) {
		if ( ! is_string( $bytes ) || strlen( $bytes ) < 18 || strlen( $bytes ) > self::MAX_BYTES || "\x1f\x8b\x08" !== substr( $bytes, 0, 3 ) ) {
			return false;
		}
		if ( ! function_exists( 'gzdecode' ) ) {
			return false;
		}
		wp_raise_memory_limit( 'eh_feedback_recording' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Broken or too big must give "no", not a PHP warning.
		$json = @gzdecode( $bytes, self::MAX_EXPANDED );
		if ( ! is_string( $json ) || '' === $json || strlen( $json ) >= self::MAX_EXPANDED ) {
			return false;
		}
		// A cheap look at the start before the JSON reader builds anything.
		if ( 1 !== preg_match( '/^\{"v":1,"events":\[\{/', $json ) ) {
			return false;
		}
		$data = json_decode( $json, true, 512 );
		unset( $json );
		if ( ! is_array( $data ) || array( 'v', 'events' ) !== array_keys( $data ) || 1 !== $data['v'] || ! is_array( $data['events'] ) ) {
			return false;
		}
		$events = $data['events'];
		$count  = count( $events );
		if ( $count < 2 || $count > self::MAX_EVENTS ) {
			return false;
		}
		$first = null;
		$last  = null;
		$full  = false;
		foreach ( $events as $i => $e ) {
			if ( ! is_array( $e ) || 3 !== count( $e ) || ! isset( $e['type'], $e['timestamp'] ) || ! array_key_exists( 'data', $e ) ) {
				return false;
			}
			if ( ! is_int( $e['type'] ) || $e['type'] < 0 || $e['type'] > 4 || ! is_array( $e['data'] ) ) {
				return false;
			}
			$ts = $e['timestamp'];
			if ( ( ! is_int( $ts ) && ! is_float( $ts ) ) || ! is_finite( (float) $ts ) || $ts <= 0 ) {
				return false;
			}
			if ( 0 === $i && 4 !== $e['type'] ) {
				return false; // Starts with the page's Meta event (address and size).
			}
			if ( 2 === $e['type'] ) {
				$full = true;
			}
			$first = null === $first ? $ts : min( $first, $ts );
			$last  = null === $last ? $ts : max( $last, $ts );
		}
		return $full && ( $last - $first ) <= self::MAX_SPAN_MS;
	}

	/**
	 * "Delete recordings older than N months" (setting, 0 = keep them). Removes the file and
	 * empties the ticket's recording columns; the ticket and its screenshot stay. At most
	 * MAX_CLEANUP per run.
	 *
	 * @return int Recordings deleted.
	 */
	public static function cleanup_old() {
		global $wpdb;
		$months = (int) Eh_Feedback_Settings::get( 'recording_months' );
		if ( $months <= 0 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $months * 30 * DAY_IN_SECONDS );
		$table  = Eh_Feedback_Schema::table( 'tickets' );
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, recording_file FROM %i WHERE recording_file <> '' AND created_at < %s LIMIT %d", $table, $cutoff, self::MAX_CLEANUP ),
			ARRAY_A
		);
		$done   = 0;
		foreach ( $rows as $row ) {
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET recording_file = '', recording_bytes = 0, updated_at = %s WHERE id = %s AND recording_file = %s",
					$table,
					Eh_Feedback_Store::now(),
					$row['id'],
					$row['recording_file']
				)
			);
			if ( 1 === $changed ) {
				Eh_Feedback_Files::delete( (string) $row['recording_file'] ); // Only ever one of our own files (re-checked inside).
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Address of the player's code, without the version (the security policy names this exact file).
	 *
	 * @return string
	 */
	private static function player_script_url() {
		return plugins_url( self::PLAYER_FILE, EH_FEEDBACK_FILE );
	}

	/**
	 * The player page shown inside the ticket's sandboxed frame. No data in it: the dashboard
	 * hands the recording over with postMessage after fetching it from the protected route.
	 *
	 * @return string HTML.
	 */
	public static function player_html() {
		$script = add_query_arg( 'ver', EH_FEEDBACK_VERSION, self::player_script_url() );
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- A stand-alone page served by our REST route, not a WordPress page: there is no enqueue system here, and its policy allows only this one file.
		return '<!doctype html><html lang="en" data-origins="' . esc_attr( (string) wp_json_encode( Eh_Feedback_Rest::site_origins() ) ) . '" data-paths="' . esc_attr( (string) wp_json_encode( self::media_paths() ) ) . '">'
			. '<head><meta charset="utf-8"><meta name="referrer" content="no-referrer"><title>' . esc_html__( 'Screen recording', 'eh-feedback' ) . '</title></head>'
			. '<body><div id="eh-player"></div><script src="' . esc_url( $script ) . '"></script></body></html>';
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	/**
	 * Folders a replay may load pictures and fonts from: the content folder (themes, plugins,
	 * uploads), the uploads folder if it lives elsewhere, and wp-includes. Paths only, each ending
	 * with "/". Nothing else on the site (no wp-admin, no pages, no REST routes, no ?eh-login links),
	 * so a crafted recording can't make the viewer's browser call other addresses of the site.
	 *
	 * @return string[]
	 */
	public static function media_paths() {
		$urls    = array( content_url( '/' ), includes_url( '/' ) );
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['error'] ) && ! empty( $uploads['baseurl'] ) ) {
			$urls[] = trailingslashit( $uploads['baseurl'] );
		}
		$paths = array();
		foreach ( $urls as $url ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			// Only plain folder paths (no "..", no quotes, spaces or semicolons that could bend the policy).
			if ( 1 === preg_match( '#^/[A-Za-z0-9._~/%-]*/$#', $path ) && false === strpos( $path, '..' ) ) {
				$paths[] = $path;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Policy sources for pictures and fonts: each site address with each media folder.
	 *
	 * @return string
	 */
	private static function media_sources() {
		$out = array();
		foreach ( Eh_Feedback_Rest::site_origins() as $origin ) {
			foreach ( self::media_paths() as $path ) {
				$out[] = $origin . $path;
			}
		}
		return implode( ' ', $out );
	}

	/**
	 * The player page's security policy:
	 * - sandbox allow-scripts: even when opened on its own (not in our frame) the page runs in an
	 *   opaque origin: it can never read this site, its cookies or the WordPress nonce;
	 * - only our player file may run; replayed pages never run scripts (their frame has no
	 *   allow-scripts either);
	 * - no requests at all (connect, frames, workers, forms, media) except pictures and fonts from
	 *   this site's media folders (media_paths(), so the replay looks like the page), inline styles
	 *   (the page's recorded CSS) and data:/blob: pictures;
	 * - only this site may show it in a frame.
	 *
	 * @return string
	 */
	public static function player_csp() {
		$origins = implode( ' ', Eh_Feedback_Rest::site_origins() );
		return "default-src 'none'; script-src " . esc_url_raw( self::player_script_url() )
			. "; style-src 'unsafe-inline'; img-src data: blob: " . self::media_sources() . '; font-src data: ' . self::media_sources()
			. "; media-src 'none'; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; object-src 'none'; manifest-src 'none'"
			. "; base-uri 'none'; form-action 'none'; frame-ancestors " . $origins . '; sandbox allow-scripts';
	}
}
