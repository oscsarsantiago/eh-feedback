<?php
/**
 * Test data for the real-WordPress browser checks (dashboard/e2e/wp-live.e2e.mjs). CI only:
 *   wp eval-file wp-plugin/tests/e2e/seed.php --path=<throwaway WordPress>
 * Passwords come from the environment (EH_E2E_PASS, random per CI run). Never run on a real site.
 *
 * Makes: a team member (Editor role) and a client (Subscriber role), one ticket the client sent,
 * and team tickets up to #15 (for the ?eh=15 link). Three are handed to the team member:
 * #2 and #3 "fix", #4 "review" (for the "Fix 2" / "Review 1" buttons on the board).
 *
 * @package EhFeedback
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Eh_Feedback_Store' ) ) {
	fwrite( STDERR, "Run with wp eval-file, with the plugin active.\n" );
	exit( 1 );
}
$pass = getenv( 'EH_E2E_PASS' );
if ( ! is_string( $pass ) || strlen( $pass ) < 12 ) {
	fwrite( STDERR, "Set EH_E2E_PASS (12+ characters).\n" );
	exit( 1 );
}

/**
 * Makes a user (or returns the existing one).
 *
 * @param string $login Login.
 * @param string $name  Display name.
 * @param string $role  WordPress role.
 * @param string $pass  Password.
 * @return int
 */
function eh_e2e_user( $login, $name, $role, $pass ) {
	$found = get_user_by( 'login', $login );
	if ( $found ) {
		return (int) $found->ID;
	}
	$id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_pass'    => $pass,
			'user_email'   => $login . '@example.invalid',
			'display_name' => $name,
			'role'         => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() . "\n" );
		exit( 1 );
	}
	return (int) $id;
}

Eh_Feedback_Schema::ensure_default_project();
$owner  = (int) get_user_by( 'login', 'owner' )->ID;
$team   = eh_e2e_user( 'tara', 'Tara Team', 'editor', $pass );
$client = eh_e2e_user( 'cleo', 'Cleo Client', 'subscriber', $pass );

global $wpdb;
// 0.15.2: activation added the example tickets; the click-through expects its own #1-#15 only.
$eh_examples = get_option( Eh_Feedback_Samples::OPTION );
if ( is_array( $eh_examples ) && array() !== $eh_examples ) {
	foreach ( $eh_examples as $eh_id ) {
		$wpdb->delete( Eh_Feedback_Schema::table( 'tickets' ), array( 'id' => $eh_id ) );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_ticket_number = 1', Eh_Feedback_Schema::table( 'projects' ) ) );
	update_option( Eh_Feedback_Samples::OPTION, array(), false );
}
if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'tickets' ) ) ) > 0 ) {
	echo "Already seeded.\n";
	return;
}

// #1: sent by the client (as the feedback button would), visible to the client.
Eh_Feedback_Store::create_ticket(
	array(
		'title'       => 'Client: the banner is blurry',
		'body'        => 'On the home page the big picture looks fuzzy on my laptop.',
		'reporter_id' => $client,
		'visibility'  => Eh_Feedback_Permissions::VIS_CLIENT,
		'priority'    => 'normal',
		'page_url'    => home_url( '/' ),
		'browser'     => 'Chrome',
		'os'          => 'Windows',
	)
);
// #2-#15: the team's own tickets (team only).
for ( $n = 2; $n <= 15; $n++ ) {
	$id = Eh_Feedback_Store::create_ticket(
		array(
			'title'       => 'Seed ticket ' . $n,
			'body'        => 'Made by the test seed.',
			'reporter_id' => $owner,
			'visibility'  => Eh_Feedback_Permissions::VIS_MEMBERS,
			'priority'    => 2 === $n ? 'high' : 'normal',
		)
	);
	if ( $n <= 4 ) {
		$row = Eh_Feedback_Store::get( 'tickets', $id );
		Eh_Feedback_Board::hand_new_ticket( $row, $owner, $team, 4 === $n ? 'review' : 'fix' );
	}
}
echo "Seeded: owner {$owner}, team {$team}, client {$client}.\n";
