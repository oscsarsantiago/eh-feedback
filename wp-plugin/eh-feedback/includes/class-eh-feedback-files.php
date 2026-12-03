<?php
/**
 * The private screenshot folder: wp-content/uploads/eh-feedback/ (on multisite each site has its
 * own, uploads/sites/<id>/eh-feedback/, because wp_upload_dir() is per site).
 *
 * - The folder gets a "deny all" .htaccess (Apache), a web.config (IIS) and an empty index.php.
 * - File names are random and unguessable: shot-<32 hex>.<webp|png|jpg>. Names are made here,
 *   never taken from a request, and every name read back from the database is checked again.
 * - The real file type is read from the file's first bytes and checked by PHP's image reader;
 *   what the browser claims is never trusted. WebP, PNG and JPEG only, 2 MB at most.
 * - Files are only ever served by Eh_Feedback_Rest after Eh_Feedback_Permissions said yes.
 * - nginx ignores .htaccess, so check_reachable() asks the site itself (a "loopback" request,
 *   the same thing WordPress' Site Health does) whether a test file in the folder can be opened
 *   from outside, and the settings page warns the owner if it can. That request only ever goes to
 *   this site's own address (never anywhere else; see DECISIONS.md W2).
 *
 * Screen recordings (W4b) use the same folder and rules: rec-<32 hex>.json.gz, gzip-compressed page
 * changes (rrweb events), checked by Eh_Feedback_Recordings::check() before they are stored.
 *
 * Attachments (0.13.0) too: att-<32 hex>.<png|jpg|webp|gif|pdf|txt>, checked by
 * Eh_Feedback_Attachments::sniff() before they are stored.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Private files.
 */
class Eh_Feedback_Files {

	/** Largest screenshot (bytes). The hosted version uses the same limit. */
	const MAX_BYTES = 2097152;

	/**
	 * Most pixels in one screenshot (W6). The widget takes the visible part of the page at scale 1
	 * (an 8K screen is 33 million pixels). A 2 MB PNG can claim 20000 x 20000 pixels (1.6 GB once
	 * drawn) and freeze the browser of the team member who opens the ticket.
	 */
	const MAX_PIXELS = 50000000;

	/** Names we make: kind prefix, 32 random hex characters, extension. */
	const NAME_PATTERN = '/^(?:shot-[0-9a-f]{32}\.(?:webp|png|jpg)|rec-[0-9a-f]{32}\.json\.gz|att-[0-9a-f]{32}\.(?:png|jpg|webp|gif|pdf|txt))$/';

	/** The one type a recording file has (gzip-compressed JSON). */
	const RECORDING_TYPE = 'application/gzip';

	/** Option with the last "reachable from outside?" result. */
	const CHECK_OPTION = 'eh_feedback_folder_check';

	/**
	 * Allowed screenshot types: MIME type => file extension.
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		return array(
			'image/webp' => 'webp',
			'image/png'  => 'png',
			'image/jpeg' => 'jpg',
		);
	}

	/**
	 * The folder's path for the current site ('' if uploads are unavailable).
	 *
	 * @return string
	 */
	public static function dir() {
		return Eh_Feedback_Schema::upload_dir();
	}

	/**
	 * The folder's web address for the current site ('' if unavailable). Only used for the
	 * reachability check: files are never linked to directly.
	 *
	 * @return string
	 */
	public static function url() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}
		return trailingslashit( $uploads['baseurl'] ) . Eh_Feedback_Schema::UPLOAD_DIR . '/';
	}

	/**
	 * The guard files and their contents.
	 *
	 * @return array<string,string>
	 */
	public static function guard_files() {
		return array(
			'.htaccess'  => "# Eh? Feedback: private files. They are served only by the plugin, after a permission check.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Eh? Feedback: private files (IIS). -->\n"
				. "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
	}

	/**
	 * Creates the folder and its guard files if needed. Refuses a folder that is a link
	 * (it could point anywhere).
	 *
	 * @return bool True if the folder exists, is protected as far as we can tell, and is writable.
	 */
	public static function ensure_dir() {
		$dir = self::dir();
		if ( '' === $dir || is_link( $dir ) ) {
			return false;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		foreach ( self::guard_files() as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem may need FTP details in a REST request; this is our own private folder.
				file_put_contents( $path, $content );
			}
		}
		return file_exists( $dir . '/.htaccess' ) && file_exists( $dir . '/index.php' ) && wp_is_writable( $dir );
	}

	/**
	 * The real type of an image from its bytes ('' if it is not a WebP, PNG or JPEG image).
	 * Two checks: the file signature, and PHP's image reader must agree and find a sane size.
	 *
	 * @param string $bytes File contents.
	 * @return string MIME type or ''.
	 */
	public static function sniff( $bytes ) {
		if ( ! is_string( $bytes ) || strlen( $bytes ) < 12 ) {
			return '';
		}
		if ( 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			$type     = 'image/webp';
			$expected = defined( 'IMAGETYPE_WEBP' ) ? IMAGETYPE_WEBP : 18;
		} elseif ( "\x89PNG\r\n\x1a\n" === substr( $bytes, 0, 8 ) ) {
			$type     = 'image/png';
			$expected = IMAGETYPE_PNG;
		} elseif ( "\xFF\xD8\xFF" === substr( $bytes, 0, 3 ) ) {
			$type     = 'image/jpeg';
			$expected = IMAGETYPE_JPEG;
		} else {
			return '';
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken image must give "no", not a PHP warning.
		$info = @getimagesizefromstring( $bytes );
		if ( ! is_array( $info ) || ! isset( $info[0], $info[1], $info[2] ) || (int) $info[2] !== $expected ) {
			return '';
		}
		if ( $info[0] < 1 || $info[1] < 1 || $info[0] > 20000 || $info[1] > 20000 || $info[0] * $info[1] > self::MAX_PIXELS ) {
			return '';
		}
		return $type;
	}

	/**
	 * Saves a screenshot under a new random name. Callers have checked type and size.
	 *
	 * @param string $bytes        File contents.
	 * @param string $content_type One of types().
	 * @return string The new file name.
	 * @throws RuntimeException If the folder or the file cannot be written.
	 */
	public static function store( $bytes, $content_type ) {
		$types = self::types();
		if ( ! isset( $types[ $content_type ] ) ) {
			throw new RuntimeException( 'Unknown file type.' );
		}
		if ( ! self::ensure_dir() ) {
			throw new RuntimeException( 'The private folder is not available.' );
		}
		$name = 'shot-' . bin2hex( random_bytes( 16 ) ) . '.' . $types[ $content_type ];
		$path = self::dir() . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See ensure_dir().
		$written = file_put_contents( $path, $bytes, LOCK_EX );
		if ( strlen( $bytes ) !== $written ) {
			wp_delete_file( $path );
			throw new RuntimeException( 'Could not save the file.' );
		}
		return $name;
	}

	/**
	 * Saves a recording under a new random name. Callers have checked it (Eh_Feedback_Recordings::check()).
	 *
	 * @param string $bytes Gzip file contents.
	 * @return string The new file name.
	 * @throws RuntimeException If the folder or the file cannot be written.
	 */
	public static function store_recording( $bytes ) {
		if ( ! self::ensure_dir() ) {
			throw new RuntimeException( 'The private folder is not available.' );
		}
		$name = 'rec-' . bin2hex( random_bytes( 16 ) ) . '.json.gz';
		$path = self::dir() . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See ensure_dir().
		$written = file_put_contents( $path, $bytes, LOCK_EX );
		if ( strlen( $bytes ) !== $written ) {
			wp_delete_file( $path );
			throw new RuntimeException( 'Could not save the file.' );
		}
		return $name;
	}

	/**
	 * Saves an attachment under a new random name. Callers have checked it (Eh_Feedback_Attachments::sniff()).
	 *
	 * @param string $bytes        File contents.
	 * @param string $content_type One of Eh_Feedback_Attachments::types().
	 * @return string The new file name.
	 * @throws RuntimeException If the type is unknown or the folder or the file cannot be written.
	 */
	public static function store_attachment( $bytes, $content_type ) {
		$types = Eh_Feedback_Attachments::types();
		if ( ! isset( $types[ $content_type ] ) ) {
			throw new RuntimeException( 'Unknown file type.' );
		}
		if ( ! self::ensure_dir() ) {
			throw new RuntimeException( 'The private folder is not available.' );
		}
		$name = 'att-' . bin2hex( random_bytes( 16 ) ) . '.' . $types[ $content_type ];
		$path = self::dir() . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See ensure_dir().
		$written = file_put_contents( $path, $bytes, LOCK_EX );
		if ( strlen( $bytes ) !== $written ) {
			wp_delete_file( $path );
			throw new RuntimeException( 'Could not save the file.' );
		}
		return $name;
	}

	/**
	 * How much room our files take: number and bytes of screenshots and recordings. Reads the
	 * folder itself (only names of ours count), so it is right even for files the database forgot.
	 *
	 * @return array{shots:int,shot_bytes:int,recordings:int,recording_bytes:int,attachments:int,attachment_bytes:int}
	 */
	public static function usage() {
		$out = array(
			'shots'            => 0,
			'shot_bytes'       => 0,
			'recordings'       => 0,
			'recording_bytes'  => 0,
			'attachments'      => 0,
			'attachment_bytes' => 0,
		);
		$dir = self::dir();
		if ( '' === $dir || is_link( $dir ) || ! is_dir( $dir ) ) {
			return $out;
		}
		$names = scandir( $dir );
		foreach ( false === $names ? array() : $names as $name ) {
			if ( ! preg_match( self::NAME_PATTERN, $name ) || is_link( $dir . '/' . $name ) ) {
				continue;
			}
			$size = (int) filesize( $dir . '/' . $name );
			if ( 0 === strpos( $name, 'rec-' ) ) {
				++$out['recordings'];
				$out['recording_bytes'] += $size;
			} elseif ( 0 === strpos( $name, 'att-' ) ) {
				++$out['attachments'];
				$out['attachment_bytes'] += $size;
			} else {
				++$out['shots'];
				$out['shot_bytes'] += $size;
			}
		}
		return $out;
	}

	/**
	 * Full path of a stored file, or '' if the name is not one of ours or the file is missing.
	 * The name is checked against NAME_PATTERN (no slashes, no dots before the extension), and
	 * the resolved path must still be inside the folder, so a tampered database value can never
	 * reach another file.
	 *
	 * @param mixed $name Stored file name.
	 * @return string
	 */
	public static function path( $name ) {
		if ( ! is_string( $name ) || ! preg_match( self::NAME_PATTERN, $name ) ) {
			return '';
		}
		$dir = self::dir();
		if ( '' === $dir || is_link( $dir ) ) {
			return '';
		}
		$real_dir  = realpath( $dir );
		$real_path = realpath( $dir . '/' . $name );
		if ( false === $real_dir || false === $real_path || is_link( $dir . '/' . $name ) || ! is_file( $real_path ) ) {
			return '';
		}
		return dirname( $real_path ) === $real_dir ? $real_path : '';
	}

	/**
	 * MIME type of a stored file from its extension (names are ours; the bytes were checked).
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function type_of( $name ) {
		if ( '.json.gz' === substr( (string) $name, -8 ) ) {
			return self::RECORDING_TYPE;
		}
		if ( 0 !== strpos( (string) $name, 'shot-' ) ) {
			return ''; // Only screenshots are served by type here (attachments: Eh_Feedback_Attachments).
		}
		$ext = strtolower( (string) pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		$map = array_flip( self::types() );
		return isset( $map[ $ext ] ) ? $map[ $ext ] : '';
	}

	/**
	 * Deletes a stored file (only one of ours, inside the folder).
	 *
	 * @param string $name File name.
	 */
	public static function delete( $name ) {
		$path = self::path( $name );
		if ( '' !== $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Hosts that count as "this site" for the loopback check.
	 *
	 * @return string[]
	 */
	private static function own_hosts() {
		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $u ) {
			$h = wp_parse_url( $u, PHP_URL_HOST );
			if ( is_string( $h ) && '' !== $h ) {
				$hosts[] = strtolower( $h );
			}
		}
		return array_unique( $hosts );
	}

	/**
	 * Is the folder reachable from outside? Writes a test file with a random marker, asks the
	 * site itself for it, deletes it again. Result:
	 *   'protected' the web server clearly refused it (401, 403, 404 or 410),
	 *   'exposed'   the file could be opened: the owner must block the folder (nginx: see settings),
	 *   'unknown'   anything else: no folder, uploads on another host such as a CDN, the site cannot
	 *               call itself, a redirect to another host, a server error, a firewall challenge.
	 *               Never shown as "private": only a clear refusal counts.
	 * Only ever requests this site's own address (redirects are followed only on the same host).
	 *
	 * @return array{status:string,checked_at:int}
	 */
	public static function check_reachable() {
		$result = array(
			'status'     => 'unknown',
			'checked_at' => time(),
		);
		$base   = self::url();
		$host   = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		if ( '' === $base || '' === $host || ! in_array( $host, self::own_hosts(), true ) || ! self::ensure_dir() ) {
			update_option( self::CHECK_OPTION, $result, false );
			return $result;
		}
		$marker = wp_generate_password( 32, false, false );
		$name   = 'probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$path   = self::dir() . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See ensure_dir().
		if ( false !== file_put_contents( $path, $marker ) ) {
			$result['status'] = self::probe( $base . $name, $marker );
			wp_delete_file( $path );
		}
		update_option( self::CHECK_OPTION, $result, false );
		return $result;
	}

	/** Statuses that mean "the web server refused the file". */
	const REFUSED_STATUSES = array( 401, 403, 404, 410 );

	/** At most this many same-host redirects (for example http -> https, or a trailing slash). */
	const MAX_REDIRECTS = 3;

	/**
	 * Asks the site itself for the test file and reads the answer. Redirects are followed by hand,
	 * and only while they stay on this site's own host.
	 *
	 * @param string $url    Test file address.
	 * @param string $marker Its contents.
	 * @return string 'protected', 'exposed' or 'unknown'.
	 */
	private static function probe( $url, $marker ) {
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			// The one network request in the plugin: to this site itself (allowed in tests/no-outside-connections.php).
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'     => 5,
					'redirection' => 0,
					// WordPress core filter for requests to the site itself (Site Health uses it too).
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return 'unknown';
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				// 200 without the marker: some other page (a login wall, a CDN page). Can't tell.
				return false !== strpos( (string) wp_remote_retrieve_body( $response ), $marker ) ? 'exposed' : 'unknown';
			}
			if ( in_array( $code, self::REFUSED_STATUSES, true ) ) {
				return 'protected';
			}
			if ( $code < 300 || $code > 399 ) {
				return 'unknown'; // Server error, firewall challenge, anything unexpected.
			}
			$next = (string) wp_remote_retrieve_header( $response, 'location' );
			if ( '' === $next ) {
				return 'unknown';
			}
			$next = WP_Http::make_absolute_url( $next, $url );
			$host = strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) );
			if ( ! in_array( $host, self::own_hosts(), true ) ) {
				return 'unknown'; // Never follow a redirect to another host.
			}
			$url = $next;
		}
		return 'unknown';
	}

	/**
	 * The last check result, or null if never checked.
	 *
	 * @return array{status:string,checked_at:int}|null
	 */
	public static function last_check() {
		$r = get_option( self::CHECK_OPTION );
		return is_array( $r ) && isset( $r['status'], $r['checked_at'] ) ? $r : null;
	}
}
