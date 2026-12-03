<?php
/**
 * "Zero outside connections by default" (PLAN.md section W): scans every file that ships in the
 * plugin for code that talks to other servers and for web addresses that are not on the list.
 * Included from tests/run.php (uses its check() helper).
 *
 * Allowed addresses are metadata only (plugin header / readme links a person may click), never
 * loaded by the plugin. Add an address here only with a reason, and if the plugin really
 * connects to it, it must be opt-in and listed under "External services" in readme.txt.
 *
 * @package EhFeedback
 */

$eh_allowed_hosts = array(
	'www.gnu.org', // License URI (plugin header, readme.txt).
	'github.com',  // Plugin URI (plugin header): a link, never fetched.
	'osantiago.ca', // messages.php: the support note's plain link (opens only if a person clicks it, never fetched).
	'www.w3.org',  // assets/eh-widget.js: the SVG namespace name "http://www.w3.org/2000/svg", an identifier, never fetched.
);

// Network calls that are allowed in ONE file each, with the reason. Everything else stays forbidden.
$eh_allowed_calls = array(
	// The bundled widget (built from widget/, WordPress mode). Its own requests go only to this
	// site's REST routes: it refuses any address that is not on the page's own site (widget/src/wp.ts).
	// The screenshot copier (modern-screenshot) re-reads the pictures and fonts the page itself
	// already shows, in the visitor's browser, to draw the picture. No address of ours or anyone
	// else's is in the file (the address scan below still applies to it).
	'assets/eh-widget.js'                  => array(
		'network call fetch',
		// modern-screenshot can use web workers only when given a worker file; we never give one.
		'network call new Worker',
	),
	// The bundled dashboard (built from dashboard/, WordPress mode): its calls go only to this site's
	// own REST routes (dashboard/src/api-wp.ts, addresses made from the root the plugin printed and
	// checked to be on the page's own origin), plus a fresh-nonce request to the site's own
	// admin-ajax.php. Since W6 React is not bundled (WordPress' own copy is used), so React's
	// error-message address is no longer in the file. The address scan applies to everything else.
	'assets/eh-dashboard.js'               => array(
		'network call fetch',
	),
	// The 15 s screen recorder (W4b, rrweb, built from widget/src/recorder). It sends nothing itself:
	// the widget uploads the recording to this site's own REST route. "new Worker" is rrweb's helper
	// for recording <canvas> pixels, made from code inside this same file (a blob: address, no
	// download) and only used when canvas recording is on, which we never switch on. The two
	// addresses are the text of a deprecation warning in the bundled CSS reader (postcss), shown to
	// a developer and never opened.
	'assets/eh-recorder.js'                => array(
		'network call new Worker',
		'address evilmartians.com',
		'address www.w3ctech.com',
	),
	// The recording player (W4b, rrweb, built from dashboard/src/player). Runs only in the ticket's
	// sandboxed frame, whose security policy forbids every request except pictures and fonts from
	// this site (connect-src, worker-src, frame-src 'none'). It gets the recording handed over by
	// the board and fetches nothing itself. "new Worker" and the two addresses: as for the recorder
	// (the same rrweb + postcss code, never used / never opened).
	'assets/eh-player.js'                  => array(
		'network call new Worker',
		'address evilmartians.com',
		'address www.w3ctech.com',
	),
	// The "is the screenshot folder reachable from outside?" self-check (W2): one request to this
	// site's own uploads address, only when the uploads host is the site's own host.
	'includes/class-eh-feedback-files.php' => array( 'network call wp_safe_remote_get' ),
);

// Code that opens a network connection: PHP (server side) and browser (bundled JS from W3 on).
// "fetch(" counts unless it is a PHP method call (->fetch / ::fetch); "window.fetch(" counts.
$eh_network_calls = '/(?<![\w$>:])(wp_remote_(?:get|post|head|request)|wp_safe_remote_(?:get|post|head|request)|download_url|curl_init|curl_exec|fsockopen|pfsockopen|stream_socket_client|fetch_feed|wp_oembed_get|ftp_connect|get_headers|fetch|import|importScripts|navigator\s*\.\s*sendBeacon)\s*\(|\b(new\s+(?:WP_Http|WebSocket|EventSource|XMLHttpRequest|Worker|SharedWorker)\b|XMLHttpRequest)/i';

/**
 * Problems found in one file's text.
 *
 * @param string   $text  File contents.
 * @param string[] $hosts Allowed hosts.
 * @param string   $calls Regex of network functions.
 * @return string[]
 */
function eh_outside_problems( $text, $hosts, $calls ) {
	$found = array();
	if ( preg_match_all( $calls, $text, $m ) ) {
		foreach ( $m[0] as $i => $whole ) {
			$found[] = 'network call ' . ( '' !== $m[1][ $i ] ? $m[1][ $i ] : $m[2][ $i ] );
		}
	}
	$hosts_found = array();
	// Full addresses (https://host, also localhost).
	if ( preg_match_all( '#\b(?:https?|wss?|ftp)://([a-z0-9.\-]+)#i', $text, $m ) ) {
		$hosts_found = array_merge( $hosts_found, $m[1] );
	}
	// Protocol-relative addresses (//host.tld, also in CSS url(//...)). A "//" right after a
	// letter, ":", "/" or "\" is part of a full address, a path or a regex, not one of these.
	if ( preg_match_all( '#(?<![\w:/\\\\])//([a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,})#i', $text, $m ) ) {
		$hosts_found = array_merge( $hosts_found, $m[1] );
	}
	foreach ( $hosts_found as $host ) {
		if ( ! in_array( strtolower( rtrim( $host, '.' ) ), $hosts, true ) ) {
			$found[] = 'address ' . $host;
		}
	}
	return $found;
}

/**
 * Problems left after removing the ones allowed for this one file.
 *
 * @param string                  $rel      File path inside the plugin (forward slashes).
 * @param string[]                $problems Problems found.
 * @param array<string,string[]>  $allowed  File => allowed problems.
 * @return string[]
 */
function eh_not_allowed( $rel, $problems, $allowed ) {
	$ok = isset( $allowed[ $rel ] ) ? $allowed[ $rel ] : array();
	return array_values( array_diff( $problems, $ok ) );
}

// The scanner itself must catch these (so a broken regex cannot pass silently).
check( array( 'network call wp_remote_get' ), eh_outside_problems( '$r = wp_remote_get( $u );', $eh_allowed_hosts, $eh_network_calls ), 'scanner finds wp_remote_get' );
check( array( 'address cdn.example.com' ), eh_outside_problems( '<script src="https://cdn.example.com/x.js">', $eh_allowed_hosts, $eh_network_calls ), 'scanner finds a script address' );
check( array(), eh_outside_problems( 'License URI: https://www.gnu.org/licenses/gpl-2.0.html', $eh_allowed_hosts, $eh_network_calls ), 'license link allowed' );
$eh_bad_js = array(
	'fetch("/x")'                          => 'network call fetch',
	'window.fetch(u)'                      => 'network call fetch',
	'navigator.sendBeacon(u, d)'           => 'network call navigator.sendBeacon',
	'var x = new XMLHttpRequest();'        => 'network call new XMLHttpRequest',
	'new WebSocket(u)'                     => 'network call new WebSocket',
	'new EventSource(u)'                   => 'network call new EventSource',
	'import("./chunk.js")'                 => 'network call import',
	'importScripts(u)'                     => 'network call importScripts',
	'<script src="//cdn.example.com/a.js">' => 'address cdn.example.com',
	'background:url(//img.example.net/a.png)' => 'address img.example.net',
	"s.src='//evil.example.org'"           => 'address evil.example.org',
);
foreach ( $eh_bad_js as $eh_text => $eh_expected ) {
	check( array( $eh_expected ), eh_outside_problems( $eh_text, $eh_allowed_hosts, $eh_network_calls ), 'scanner finds: ' . $eh_text );
}
$eh_fine = array(
	'$row = $stmt->fetch( PDO::FETCH_ASSOC );',
	'// Comment about example.com, no address.',
	'//phpcs:ignore WordPress.Security',
	'url(/images/a.png)',
	'a = b // c.d',
	'$x = "http:" . "//";',
);
check( array( 'address localhost' ), eh_outside_problems( 'http://localhost:8787/widget.js', $eh_allowed_hosts, $eh_network_calls ), 'scanner finds localhost' );
foreach ( $eh_fine as $eh_text ) {
	check( array(), eh_outside_problems( $eh_text, $eh_allowed_hosts, $eh_network_calls ), 'scanner allows: ' . $eh_text );
}

$eh_root  = dirname( __DIR__ ) . '/eh-feedback';
$eh_files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $eh_root, FilesystemIterator::SKIP_DOTS ) );
$eh_seen  = 0;
foreach ( $eh_files as $eh_file ) {
	++$eh_seen;
	$eh_rel = str_replace( DIRECTORY_SEPARATOR, '/', substr( $eh_file->getPathname(), strlen( $eh_root ) + 1 ) );
	$eh_found = eh_outside_problems( (string) file_get_contents( $eh_file->getPathname() ), $eh_allowed_hosts, $eh_network_calls );
	check( array(), eh_not_allowed( $eh_rel, $eh_found, $eh_allowed_calls ), 'no outside connection in ' . $eh_rel );
}
check( true, $eh_seen > 5, 'scanned the plugin files' );
// The widget must really be there and scanned (built by `npm run build -w widget`, CI does it first).
check( true, file_exists( $eh_root . '/assets/eh-widget.js' ), 'the built widget is in the plugin' );
check( true, file_exists( $eh_root . '/assets/eh-dashboard.js' ), 'the built dashboard is in the plugin' );
check( true, file_exists( $eh_root . '/assets/eh-recorder.js' ), 'the built screen recorder is in the plugin' );
check( true, file_exists( $eh_root . '/assets/eh-player.js' ), 'the built recording player is in the plugin' );
// 0.11.0: the board's fonts are inside the plugin, and the font file names only those.
check( true, file_exists( $eh_root . '/assets/fonts/inter-latin-wght.woff2' ) && file_exists( $eh_root . '/assets/fonts/jetbrains-mono-latin-wght.woff2' ), 'the fonts are in the plugin' );
preg_match_all( '/url\(\s*["\']?([^"\')]+)/',(string) file_get_contents( $eh_root . '/assets/eh-fonts.css' ), $eh_font_urls );
check( array( 'fonts/inter-latin-wght.woff2', 'fonts/jetbrains-mono-latin-wght.woff2' ), array_values( array_unique( $eh_font_urls[1] ) ), 'the font file loads only the bundled fonts' );
check( array( 'network call fetch' ), eh_not_allowed( 'assets/eh-recorder.js', array( 'network call fetch' ), $eh_allowed_calls ), 'the recorder may not fetch anything' );
check( array( 'network call fetch' ), eh_not_allowed( 'assets/eh-player.js', array( 'network call fetch' ), $eh_allowed_calls ), 'the player may not fetch anything' );
// An allowance is for its own file only.
check( array( 'network call fetch' ), eh_not_allowed( 'includes/x.php', array( 'network call fetch' ), $eh_allowed_calls ), 'fetch elsewhere is still refused' );
check( array( 'address cdn.example.com' ), eh_not_allowed( 'assets/eh-widget.js', array( 'network call fetch', 'address cdn.example.com' ), $eh_allowed_calls ), 'the widget may not contain outside addresses' );
check( array( 'address cdn.example.com' ), eh_not_allowed( 'assets/eh-dashboard.js', array( 'network call fetch', 'address cdn.example.com' ), $eh_allowed_calls ), 'the dashboard may not contain other outside addresses' );
check( array( 'address react.dev' ), eh_not_allowed( 'assets/eh-dashboard.js', array( 'address react.dev' ), $eh_allowed_calls ), 'W6: React is not bundled, so react.dev is no longer allowed in the dashboard file' );
check( array( 'network call new WebSocket' ), eh_not_allowed( 'assets/eh-dashboard.js', array( 'network call new WebSocket' ), $eh_allowed_calls ), 'the dashboard may not open a socket' );
