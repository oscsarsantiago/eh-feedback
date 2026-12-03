<?php
/**
 * Measures the dashboard's REST answers inside WordPress (no network): time, database queries and
 * size per route, as a team member (the first administrator) and, if one exists, as a client.
 * Read-only, except that opening the board stores the viewer's "unread since" once (as the board does).
 * Not part of the plugin zip.
 *
 *   wp eval-file <path>/stress-measure.php [runs=5]
 *
 * @package EhFeedback
 */

// phpcs:disable -- A developer tool, not shipped.

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Eh_Feedback_Store' ) ) {
	fwrite( STDERR, "Run this with: wp eval-file stress-measure.php (the Eh? Feedback plugin must be active)\n" );
	return;
}

$eh_runs = isset( $args[0] ) ? max( 1, (int) $args[0] ) : 5;

/** Median. */
function eh_measure_median( array $v ) {
	sort( $v );
	$n = count( $v );
	return $n % 2 ? $v[ intdiv( $n, 2 ) ] : ( $v[ $n / 2 - 1 ] + $v[ $n / 2 ] ) / 2;
}

/** One route, $runs times: [median ms, queries, KB, status, items]. */
function eh_measure( $path, array $query, $runs ) {
	global $wpdb;
	$times = array();
	$out   = array();
	for ( $i = 0; $i < $runs; $i++ ) {
		$req = new WP_REST_Request( 'GET', '/eh-feedback/v1' . $path );
		$req->set_query_params( $query );
		$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		wp_cache_flush(); // Cold-ish: no object cache help between runs (like a site without one).
		$q0    = $wpdb->num_queries;
		$t0    = microtime( true );
		$res   = rest_do_request( $req );
		$data  = rest_get_server()->response_to_data( $res, false );
		$json  = wp_json_encode( $data );
		$times[] = ( microtime( true ) - $t0 ) * 1000;
		$out   = array(
			'queries' => $wpdb->num_queries - $q0,
			'kb'      => strlen( (string) $json ) / 1024,
			'status'  => $res->get_status(),
			'items'   => is_array( $data ) ? ( isset( $data['tickets'] ) ? count( $data['tickets'] ) : count( $data ) ) : 0,
		);
	}
	$out['ms'] = eh_measure_median( $times );
	return $out;
}

global $wpdb;
$eh_t     = Eh_Feedback_Schema::table( 'tickets' );
$eh_heavy = $wpdb->get_var( $wpdb->prepare( "SELECT t.id FROM %i t JOIN %i c ON c.ticket_id = t.id GROUP BY t.id ORDER BY COUNT(*) DESC LIMIT 1", $eh_t, Eh_Feedback_Schema::table( 'comments' ) ) );
$eh_comments = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'comments' ), (string) $eh_heavy ) );
$eh_open  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE archived_at IS NULL', $eh_t ) );
$eh_all_c = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'comments' ) ) );

$eh_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID' ) );
$eh_viewers = array( 'team' => (int) $eh_admins[0] );
foreach ( get_users( array( 'number' => 200, 'fields' => 'ID' ) ) as $eh_u ) {
	if ( Eh_Feedback_Permissions::can_use_dashboard( (int) $eh_u ) && ! Eh_Feedback_Permissions::is_team( (int) $eh_u ) ) {
		$eh_viewers['client'] = (int) $eh_u;
		break;
	}
}

$eh_routes = array(
	'board'            => array( '/board', array() ),
	'people'           => array( '/people', array() ),
	'project'          => array( '/project', array() ),
	'ticket (heavy)'   => array( '/tickets/' . $eh_heavy, array() ),
	'comments (heavy)' => array( '/tickets/' . $eh_heavy . '/comments', array() ),
	'activity (heavy)' => array( '/tickets/' . $eh_heavy . '/activity', array() ),
	'search "button"'  => array( '/search', array( 'q' => 'button' ) ),
	'search "zzzz"'    => array( '/search', array( 'q' => 'zzzz' ) ),
	'archived'         => array( '/archived', array() ),
	'notifications'    => array( '/notifications', array() ),
);

WP_CLI::log( sprintf( 'Site: %d open tickets, %d comments in all; heaviest ticket has %d comments. %d runs each (median).', $eh_open, $eh_all_c, $eh_comments, $eh_runs ) );
foreach ( $eh_viewers as $eh_who => $eh_uid ) {
	wp_set_current_user( $eh_uid );
	WP_CLI::log( "\n" . strtoupper( $eh_who ) . " (user $eh_uid)" );
	WP_CLI::log( str_pad( 'route', 20 ) . str_pad( 'ms', 9, ' ', STR_PAD_LEFT ) . str_pad( 'queries', 9, ' ', STR_PAD_LEFT ) . str_pad( 'KB', 9, ' ', STR_PAD_LEFT ) . str_pad( 'items', 7, ' ', STR_PAD_LEFT ) . '  status' );
	foreach ( $eh_routes as $eh_name => $eh_r ) {
		$eh_m = eh_measure( $eh_r[0], $eh_r[1], $eh_runs );
		WP_CLI::log( str_pad( $eh_name, 20 ) . str_pad( number_format( $eh_m['ms'], 1 ), 9, ' ', STR_PAD_LEFT ) . str_pad( (string) $eh_m['queries'], 9, ' ', STR_PAD_LEFT ) . str_pad( number_format( $eh_m['kb'], 1 ), 9, ' ', STR_PAD_LEFT ) . str_pad( (string) $eh_m['items'], 7, ' ', STR_PAD_LEFT ) . '  ' . $eh_m['status'] );
	}
}
