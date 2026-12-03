<?php
/**
 * Ticket codes (#142) and short links (?eh=142; the older ?eh=EH-142 still works).
 *
 * @package EhFeedback
 */

/**
 * Links.
 */
class Test_Eh_Links extends Eh_Test_Case {

	/**
	 * Code, link and lookup: the plain number, with the older "EH-" form still accepted.
	 */
	public function test_code_link_and_lookup() {
		$ticket = $this->ticket();
		$n      = (string) $ticket['number'];
		$this->assertSame( '#' . $n, Eh_Feedback_Links::ticket_code( $ticket ) );
		$this->assertSame( home_url( '/' ) . '?eh=' . $n, Eh_Feedback_Links::ticket_link( $ticket ) );
		foreach ( array( $n, '#' . $n, 'EH-' . $n, ' eh-' . $n . ' ', 'ACME-' . $n ) as $code ) {
			$this->assertSame( $ticket['id'], Eh_Feedback_Links::find_ticket_by_code( $code )['id'], $code );
		}
		$this->assertSame( '', Eh_Feedback_Links::ticket_link( null ) );
		$this->assertSame( '', Eh_Feedback_Links::ticket_code( array( 'number' => 0 ) ) );
	}

	/**
	 * Only the board's own tickets: a ticket of another project is never found by its number.
	 */
	public function test_lookup_stays_on_the_sites_board() {
		$this->ticket(); // The site's board gets ticket 1.
		$other = Eh_Feedback_Store::insert(
			'projects',
			array(
				'name'          => 'Other',
				'ticket_prefix' => 'OTH',
			)
		);
		global $wpdb;
		$wpdb->update( Eh_Feedback_Schema::table( 'projects' ), array( 'created_at' => '2099-01-01 00:00:00' ), array( 'id' => $other ) ); // Surely the newer one.
		$id    = Eh_Feedback_Store::create_ticket(
			array(
				'project_id' => $other,
				'type_id'    => wp_generate_uuid4(),
				'column_id'  => wp_generate_uuid4(),
			)
		);
		$found = Eh_Feedback_Links::find_ticket_by_code( '1' );
		$this->assertNotNull( $found );
		$this->assertNotSame( $id, $found['id'] );
		$this->assertSame( Eh_Feedback_Store::default_project()['id'], $found['project_id'] );
	}

	/**
	 * Only the exact shape is accepted.
	 */
	public function test_malformed_codes_are_refused() {
		$this->ticket();
		foreach ( array( '0', '01', '#0', 'EH-0', 'EH-01', 'EH-1-2', 'E-1', 'EH 1', '# 1', '##1', "1' OR 1=1", "EH-1' OR 1=1", 'EH-1%', '1.0', '-1', '', '99999999999', 'EH-99999999999', array( 'EH-1' ), null, 12 ) as $bad ) {
			$this->assertSame( '', Eh_Feedback_Links::clean_code( $bad ), var_export( $bad, true ) );
			$this->assertNull( Eh_Feedback_Links::find_ticket_by_code( $bad ), var_export( $bad, true ) );
		}
		$this->assertNull( Eh_Feedback_Links::find_ticket_by_code( '999999' ), 'no such ticket' );
	}

	/**
	 * Logged out: always the login page, then back to the same link (no hint whether it exists).
	 */
	public function test_logged_out_goes_to_login_and_back() {
		$ticket = $this->ticket();
		$code   = Eh_Feedback_Links::ticket_code( $ticket );
		$res    = Eh_Feedback_Links::resolve( $code, 0 );
		$this->assertSame( 'login', $res['action'] );
		$this->assertSame( wp_login_url( Eh_Feedback_Links::ticket_link( $ticket ) ), $res['url'] );

		$missing = Eh_Feedback_Links::resolve( '999999', 0 );
		$this->assertSame( 'login', $missing['action'], 'a missing ticket looks the same when logged out' );
		$this->assertSame( 'login', Eh_Feedback_Links::resolve( '<script>', 0 )['action'] );
	}

	/**
	 * Logged in without access, missing, or malformed: the same "not found".
	 */
	public function test_not_allowed_and_missing_look_the_same() {
		$owner  = $this->user( 'subscriber' );
		$other  = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $owner ) );
		$code   = Eh_Feedback_Links::ticket_code( $ticket );
		$none   = array(
			'action' => 'not_found',
			'url'    => '',
		);
		$this->assertSame( $none, Eh_Feedback_Links::resolve( $code, $other ) );
		$this->assertSame( $none, Eh_Feedback_Links::resolve( '999999', $other ) );
		$this->assertSame( $none, Eh_Feedback_Links::resolve( 'nonsense', $other ) );
		$this->assertSame( $none, Eh_Feedback_Links::resolve( $code, $this->user( '' ) ), 'no role' );

		// Through the real request handler: a 404 page, nothing about the ticket.
		wp_set_current_user( $other );
		$_GET['eh'] = $code;
		try {
			Eh_Feedback_Links::handle_request();
			$this->fail( 'Expected "not found".' );
		} catch ( WPDieException $e ) {
			$this->assertStringNotContainsString( (string) $ticket['id'], $e->getMessage() );
		} finally {
			unset( $_GET['eh'] );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Allowed: sent on to the ticket view.
	 */
	public function test_allowed_people_are_sent_to_the_ticket() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$code   = Eh_Feedback_Links::ticket_code( $ticket );
		foreach ( array( $client, $this->user( 'editor' ) ) as $u ) {
			$res = Eh_Feedback_Links::resolve( $code, $u );
			$this->assertSame( 'redirect', $res['action'] );
			$this->assertSame( Eh_Feedback_Links::view_url( $ticket ), $res['url'] );
			$this->assertStringEndsWith( '#/t/' . $ticket['number'], $res['url'] );
			$this->assertStringStartsWith( admin_url(), $res['url'], 'stays on this site' );
		}
	}

	/**
	 * Requests without ?eh= are left alone.
	 */
	public function test_other_requests_untouched() {
		unset( $_GET['eh'] );
		Eh_Feedback_Links::handle_request();
		$this->assertTrue( true, 'returned without stopping the request' );
	}
}
