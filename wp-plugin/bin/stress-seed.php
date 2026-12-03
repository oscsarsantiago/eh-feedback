<?php
/**
 * Stress-test data for Eh? Feedback: N fake tickets with comments, replies, steps, tags, history and
 * a few screenshots, and a cleanup that removes exactly what it made. Test sites only.
 * Not part of the plugin zip (bin/ is outside wp-plugin/eh-feedback).
 *
 * Run with WP-CLI from the site's folder (the plugin must be active):
 *   wp eval-file <path>/stress-seed.php seed 200        200 tickets (+1 ticket with many comments)
 *   wp eval-file <path>/stress-seed.php seed 300 600    300 tickets, the "heavy" one gets 600 comments
 *   wp eval-file <path>/stress-seed.php status          how much seeded data there is
 *   wp eval-file <path>/stress-seed.php cleanup         remove all of it (rows and files)
 *
 * Safety: only runs on a local site (localhost, *.test, *.local, *.localhost) unless the environment
 * variable EH_STRESS_ANY_SITE=1 is set. Every seeded ticket's title starts with "[stress]" and its ID
 * is listed in the option `eh_feedback_stress_seed`; cleanup deletes only tickets that are both.
 * Seeding again adds more (the list grows); cleanup always removes everything seeded so far.
 *
 * @package EhFeedback
 */

// phpcs:disable -- A developer tool, not shipped.

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Eh_Feedback_Store' ) ) {
	fwrite( STDERR, "Run this with: wp eval-file stress-seed.php seed 200 (the Eh? Feedback plugin must be active)\n" );
	return;
}

const EH_STRESS_OPTION = 'eh_feedback_stress_seed';
const EH_STRESS_PREFIX = '[stress] ';

/** Stop with a message. */
function eh_stress_fail( $msg ) {
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::error( $msg );
	}
	fwrite( STDERR, $msg . "\n" );
	exit( 1 );
}

/** Print a line. */
function eh_stress_say( $msg ) {
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::log( $msg );
	} else {
		echo $msg, "\n";
	}
}

/** The list of what was seeded. */
function eh_stress_manifest() {
	$m = get_option( EH_STRESS_OPTION );
	if ( ! is_array( $m ) ) {
		$m = array();
	}
	return array_merge(
		array(
			'tickets'      => array(),
			'tags'         => array(),
			'files'        => array(),
			'counter_from' => null,
		),
		$m
	);
}

/** Saves the list (never autoloaded). */
function eh_stress_save( $m ) {
	update_option( EH_STRESS_OPTION, $m, false );
}

/** A MySQL UTC time $seconds ago. */
function eh_stress_ago( $seconds ) {
	return gmdate( 'Y-m-d H:i:s', time() - max( 0, (int) $seconds ) );
}

/** Some fake sentences. */
function eh_stress_text( $min_words, $max_words ) {
	static $words = null;
	if ( null === $words ) {
		$words = explode( ' ', 'the button on this page does not line up with the heading and the text looks too small on my phone can we make it bigger please also the menu jumps when I scroll down a little and the footer link goes to an old page I think the photo should be swapped for the new one from the shoot last week thanks a lot this looks great otherwise' );
	}
	$n   = wp_rand( $min_words, $max_words );
	$out = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$out[] = $words[ wp_rand( 0, count( $words ) - 1 ) ];
	}
	return ucfirst( implode( ' ', $out ) ) . '.';
}

/** A fake screenshot (a JPEG of about 1280x800 with some noise, so the size is realistic). */
function eh_stress_picture() {
	static $bytes = null;
	if ( null !== $bytes ) {
		return $bytes;
	}
	if ( function_exists( 'imagecreatetruecolor' ) ) {
		$im = imagecreatetruecolor( 1280, 800 );
		for ( $y = 0; $y < 800; $y += 4 ) {
			for ( $x = 0; $x < 1280; $x += 4 ) {
				$c = imagecolorallocate( $im, ( $x / 5 ) % 256, ( $y / 4 ) % 256, wp_rand( 100, 255 ) );
				imagefilledrectangle( $im, $x, $y, $x + 3, $y + 3, $c );
			}
		}
		ob_start();
		imagejpeg( $im, null, 80 );
		$bytes = (string) ob_get_clean();
		imagedestroy( $im );
		return $bytes;
	}
	// No GD: a 1x1 PNG (pages will be lighter than real life; the report should say so).
	$bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );
	return $bytes;
}

/** Inserts a row with our own times (Eh_Feedback_Store::insert() always uses "now"). */
function eh_stress_row( $table, array $data, $created ) {
	global $wpdb;
	$data['id']         = Eh_Feedback_Store::new_id();
	$data['created_at'] = $created;
	$data['updated_at'] = $created;
	if ( false === $wpdb->insert( Eh_Feedback_Schema::table( $table ), $data ) ) {
		eh_stress_fail( "Could not insert into $table: " . $wpdb->last_error );
	}
	return $data['id'];
}

/** Refuses anything but a local test site. */
function eh_stress_check_site() {
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$ok   = in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || 1 === preg_match( '/\.(test|local|localhost)$/', $host );
	if ( ! $ok && '1' !== getenv( 'EH_STRESS_ANY_SITE' ) ) {
		eh_stress_fail( "This site ($host) does not look like a local test site. Refusing." );
	}
}

/** seed <count> [heavy]. */
function eh_stress_seed( $count, $heavy ) {
	global $wpdb;
	eh_stress_check_site();
	$project = Eh_Feedback_Store::default_project();
	if ( null === $project ) {
		eh_stress_fail( 'No project: is the plugin set up?' );
	}
	$pid     = $project['id'];
	$columns = $wpdb->get_results( $wpdb->prepare( 'SELECT id, is_done FROM %i WHERE project_id = %s ORDER BY position', Eh_Feedback_Schema::table( 'columns' ), $pid ), ARRAY_A );
	$team    = Eh_Feedback_Board::team_user_ids();
	if ( array() === $columns || array() === $team ) {
		eh_stress_fail( 'The board needs at least one column and one team member.' );
	}
	// Clients report some tickets (so the client's board can be measured too).
	$clients = array();
	foreach ( get_users( array( 'number' => 200, 'fields' => 'ID' ) ) as $u ) {
		if ( Eh_Feedback_Permissions::can_use_dashboard( (int) $u ) && ! Eh_Feedback_Permissions::is_team( (int) $u ) ) {
			$clients[] = (int) $u;
		}
	}
	$reporters = array_merge( $team, $clients, $clients );
	$done      = array();
	foreach ( $columns as $c ) {
		if ( ! empty( $c['is_done'] ) ) {
			$done[] = $c['id'];
		}
	}

	$m = eh_stress_manifest();
	if ( null === $m['counter_from'] ) {
		$m['counter_from'] = (int) $project['next_ticket_number'];
	}
	// Five fake tags (made once).
	if ( array() === $m['tags'] ) {
		foreach ( array( 'stress-copy', 'stress-mobile', 'stress-layout', 'stress-images', 'stress-urgent' ) as $i => $name ) {
			$m['tags'][] = eh_stress_row(
				'tags',
				array(
					'project_id' => $pid,
					'name'       => $name,
					'color'      => array( '#e11d48', '#2563eb', '#16a34a', '#d97706', '#7c3aed' )[ $i ],
				),
				eh_stress_ago( 0 )
			);
		}
		eh_stress_save( $m );
	}

	$priorities = Eh_Feedback_Board::PRIORITIES;
	$actions    = Eh_Feedback_Board::NEXT_ACTIONS;
	$browsers   = array( array( 'Chrome', 'Windows' ), array( 'Safari', 'iOS' ), array( 'Firefox', 'macOS' ), array( 'Edge', 'Windows' ) );
	$start      = microtime( true );
	$made       = 0;
	for ( $i = 0; $i <= $count; $i++ ) {
		$is_heavy = ( 0 === $i );
		if ( $is_heavy && $heavy <= 0 ) {
			continue;
		}
		$age     = wp_rand( 3600, 120 * DAY_IN_SECONDS );
		$created = eh_stress_ago( $age );
		$col     = $columns[ wp_rand( 0, count( $columns ) - 1 ) ];
		$b       = $browsers[ wp_rand( 0, count( $browsers ) - 1 ) ];
		$shot    = '';
		if ( 0 === $i % 3 ) {
			$shot = Eh_Feedback_Files::store( eh_stress_picture(), function_exists( 'imagecreatetruecolor' ) ? 'image/jpeg' : 'image/png' );
			$m['files'][] = $shot;
		}
		$assignee = wp_rand( 0, 3 ) > 0 ? $team[ wp_rand( 0, count( $team ) - 1 ) ] : null;
		$id       = Eh_Feedback_Store::create_ticket(
			array(
				'project_id'      => $pid,
				'column_id'       => $col['id'],
				'position'        => wp_rand( 0, 1000000 ),
				'title'           => EH_STRESS_PREFIX . ( $is_heavy ? 'Ticket with many comments' : eh_stress_text( 3, 9 ) ),
				'body'            => eh_stress_text( 10, 120 ),
				'priority'        => $priorities[ wp_rand( 0, count( $priorities ) - 1 ) ],
				'assignee_id'     => $assignee,
				'next_action'     => null !== $assignee ? $actions[ wp_rand( 0, count( $actions ) - 1 ) ] : '',
				'reporter_id'     => $reporters[ wp_rand( 0, count( $reporters ) - 1 ) ],
				'visibility'      => wp_rand( 0, 4 ) > 0 ? 'client' : 'members',
				'page_url'        => home_url( '/stress-page-' . wp_rand( 1, 25 ) . '/' ),
				'element_selector' => 'main > section:nth-of-type(' . wp_rand( 1, 6 ) . ') h2',
				'pin_x'           => wp_rand( 0, 1000 ) / 1000,
				'pin_y'           => wp_rand( 0, 1000 ) / 1000,
				'viewport_w'      => 1280,
				'viewport_h'      => 800,
				'browser'         => $b[0],
				'browser_version' => '120',
				'os'              => $b[1],
				'device'          => 'desktop',
				'console_errors'  => wp_json_encode( wp_rand( 0, 4 ) ? array() : array( array( 'message' => 'TypeError: x is undefined', 'source' => 'app.js:12' ) ) ),
				'screenshot_file' => $shot,
				'due_date'        => wp_rand( 0, 4 ) ? null : gmdate( 'Y-m-d', time() + wp_rand( -10, 30 ) * DAY_IN_SECONDS ),
			)
		);
		$m['tickets'][] = $id;
		$wpdb->update( Eh_Feedback_Schema::table( 'tickets' ), array( 'created_at' => $created, 'updated_at' => $created ), array( 'id' => $id ) );

		// Tags: 0-3.
		$tag_keys = (array) array_rand( array_flip( $m['tags'] ), wp_rand( 1, 3 ) );
		if ( wp_rand( 0, 3 ) > 0 ) {
			foreach ( $tag_keys as $tag ) {
				eh_stress_row( 'ticket_tags', array( 'ticket_id' => $id, 'tag_id' => $tag ), $created );
			}
		}

		// History: created, a move or two (some into Done this week).
		eh_stress_row( 'activity', array( 'ticket_id' => $id, 'actor_id' => $team[0], 'action' => 'created', 'from_value' => null, 'to_value' => null ), $created );
		if ( in_array( $col['id'], $done, true ) ) {
			eh_stress_row( 'activity', array( 'ticket_id' => $id, 'actor_id' => $team[0], 'action' => 'column_id', 'from_value' => $columns[0]['id'], 'to_value' => $col['id'] ), eh_stress_ago( wp_rand( 0, min( $age, 14 * DAY_IN_SECONDS ) ) ) );
		}

		// Comments: most tickets 0-12, the heavy one $heavy. Some are replies, some are steps, some team-only.
		$n         = $is_heavy ? $heavy : wp_rand( 0, 12 );
		$top       = array();
		$comment_t = time() - $age;
		for ( $k = 0; $k < $n; $k++ ) {
			$comment_t += wp_rand( 60, max( 120, (int) ( $age / max( 1, $n ) ) ) );
			$when       = gmdate( 'Y-m-d H:i:s', min( time(), $comment_t ) );
			$author     = $team[ wp_rand( 0, count( $team ) - 1 ) ];
			$row        = array(
				'ticket_id'   => $id,
				'author_id'   => $author,
				'body'        => eh_stress_text( 4, 60 ),
				'visibility'  => wp_rand( 0, 3 ) ? 'client' : 'members',
				'parent_id'   => '',
			);
			$roll = wp_rand( 0, 9 );
			if ( $roll < 2 && array() !== $top ) {
				$row['parent_id'] = $top[ wp_rand( 0, count( $top ) - 1 ) ]; // A reply.
			} elseif ( 2 === $roll ) {
				$row['marker']        = 'handoff'; // A step.
				$row['marker_to']     = $team[ wp_rand( 0, count( $team ) - 1 ) ];
				$row['marker_action'] = $actions[ wp_rand( 0, count( $actions ) - 1 ) ];
				$row['visibility']    = 'client';
			}
			$cid = eh_stress_row( 'comments', $row, $when );
			if ( '' === $row['parent_id'] && empty( $row['marker'] ) ) {
				$top[] = $cid;
			}
			// Every 15th comment has a small picture attached.
			if ( 0 === wp_rand( 0, 14 ) ) {
				$file         = Eh_Feedback_Files::store_attachment( eh_stress_picture(), function_exists( 'imagecreatetruecolor' ) ? 'image/jpeg' : 'image/png' );
				$m['files'][] = $file;
				eh_stress_row(
					'attachments',
					array(
						'ticket_id'   => $id,
						'comment_id'  => $cid,
						'state'       => 'comment',
						'uploader_id' => $author,
						'file'        => $file,
						'name'        => 'screenshot.jpg',
						'mime'        => function_exists( 'imagecreatetruecolor' ) ? 'image/jpeg' : 'image/png',
						'bytes'       => strlen( eh_stress_picture() ),
					),
					$when
				);
			}
		}
		++$made;
		if ( 0 === $made % 50 ) {
			eh_stress_save( $m ); // Progress is never lost: cleanup works even after a crash.
			eh_stress_say( sprintf( '%d tickets... (%.1fs)', $made, microtime( true ) - $start ) );
		}
	}
	eh_stress_save( $m );
	eh_stress_say( sprintf( 'Done: %d tickets in %.1fs. Seeded so far: %d tickets, %d files.', $made, microtime( true ) - $start, count( $m['tickets'] ), count( $m['files'] ) ) );
}

/** status. */
function eh_stress_status() {
	global $wpdb;
	$m      = eh_stress_manifest();
	$all    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'tickets' ) ) );
	$open   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE archived_at IS NULL', Eh_Feedback_Schema::table( 'tickets' ) ) );
	$cmts   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'comments' ) ) );
	eh_stress_say( sprintf( 'Seeded: %d tickets, %d tags, %d files. Whole site: %d tickets (%d not archived), %d comments.', count( $m['tickets'] ), count( $m['tags'] ), count( $m['files'] ), $all, $open, $cmts ) );
}

/** cleanup. */
function eh_stress_cleanup() {
	global $wpdb;
	eh_stress_check_site();
	$m       = eh_stress_manifest();
	$removed = 0;
	$skipped = 0;
	foreach ( $m['tickets'] as $id ) {
		$t = Eh_Feedback_Store::get( 'tickets', (string) $id );
		if ( null === $t ) {
			continue; // Already gone (deleted on the board).
		}
		if ( 0 !== strpos( (string) $t['title'], EH_STRESS_PREFIX ) && 0 !== strpos( (string) $t['title'], trim( EH_STRESS_PREFIX ) ) ) {
			++$skipped; // Someone renamed it: maybe it is real now. Leave it.
			continue;
		}
		// The same order as the board's own delete (Eh_Feedback_Features::route_delete_ticket).
		$wpdb->query( $wpdb->prepare( 'DELETE m FROM %i m INNER JOIN %i c ON c.id = m.comment_id WHERE c.ticket_id = %s', Eh_Feedback_Schema::table( 'mentions' ), Eh_Feedback_Schema::table( 'comments' ), $id ) );
		foreach ( array( 'comments', 'ticket_tags', 'activity', 'ticket_contacts', 'notifications', 'ticket_reads' ) as $table ) {
			$wpdb->delete( Eh_Feedback_Schema::table( $table ), array( 'ticket_id' => $id ) );
		}
		Eh_Feedback_Attachments::delete_for_ticket( $id );
		foreach ( array( 'screenshot_file', 'recording_file' ) as $col ) {
			if ( '' !== (string) $t[ $col ] ) {
				Eh_Feedback_Files::delete( (string) $t[ $col ] );
			}
		}
		Eh_Feedback_Store::delete( 'tickets', $id );
		++$removed;
	}
	foreach ( $m['tags'] as $tag ) {
		$wpdb->delete( Eh_Feedback_Schema::table( 'ticket_tags' ), array( 'tag_id' => $tag ) );
		Eh_Feedback_Store::delete( 'tags', $tag );
	}
	foreach ( $m['files'] as $file ) {
		Eh_Feedback_Files::delete( (string) $file ); // Already gone with its ticket in most cases.
	}
	// Ticket numbers: put the counter back if no real ticket was made since seeding.
	if ( null !== $m['counter_from'] ) {
		$project = Eh_Feedback_Store::default_project();
		$higher  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE project_id = %s AND number >= %d', Eh_Feedback_Schema::table( 'tickets' ), $project['id'], (int) $m['counter_from'] ) );
		if ( 0 === $higher ) {
			$wpdb->update( Eh_Feedback_Schema::table( 'projects' ), array( 'next_ticket_number' => (int) $m['counter_from'] ), array( 'id' => $project['id'] ) );
		} else {
			eh_stress_say( 'Real tickets were made after seeding: ticket numbers keep counting from where they are.' );
		}
	}
	delete_option( EH_STRESS_OPTION );
	eh_stress_say( sprintf( 'Removed %d tickets, %d tags, %d files.%s', $removed, count( $m['tags'] ), count( $m['files'] ), $skipped ? " Left $skipped renamed tickets alone." : '' ) );
}

$eh_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$eh_cmd  = isset( $eh_args[0] ) ? $eh_args[0] : '';
if ( 'seed' === $eh_cmd ) {
	$eh_n = isset( $eh_args[1] ) ? (int) $eh_args[1] : 200;
	$eh_h = isset( $eh_args[2] ) ? (int) $eh_args[2] : 300;
	if ( $eh_n < 1 || $eh_n > 5000 || $eh_h < 0 || $eh_h > 5000 ) {
		eh_stress_fail( 'Use: seed <1-5000> [comments on the heavy ticket, 0-5000]' );
	}
	eh_stress_seed( $eh_n, $eh_h );
} elseif ( 'cleanup' === $eh_cmd ) {
	eh_stress_cleanup();
} elseif ( 'status' === $eh_cmd ) {
	eh_stress_status();
} else {
	eh_stress_fail( 'Use: seed <count> [heavy] | status | cleanup' );
}
