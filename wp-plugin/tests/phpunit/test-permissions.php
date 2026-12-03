<?php
/**
 * Permission rules (port of docs/permissions.md and the hosted pgTAP tests).
 *
 * @package EhFeedback
 */

/**
 * Who can see and do what with tickets and comments.
 */
class Test_Eh_Permissions extends Eh_Test_Case {

	/**
	 * Client A cannot see client B's ticket (default: clients see only their own).
	 */
	public function test_client_cannot_see_another_clients_ticket() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $b ) );

		$this->assertTrue( Eh_Feedback_Permissions::can_view_ticket( $b, $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket( $a, $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket_id( $a, $ticket['id'] ) );
		$this->assertNotContains( $ticket['id'], $this->listed( $a ) );
		$this->assertContains( $ticket['id'], $this->listed( $b ) );
	}

	/**
	 * "All clients" lets clients see each other's feedback, but never team-only tickets.
	 */
	public function test_all_clients_setting_never_shows_team_only() {
		$a         = $this->user( 'subscriber' );
		$b         = $this->user( 'subscriber' );
		$shared    = $this->ticket( array( 'reporter_id' => $b ) );
		$team_only = $this->ticket(
			array(
				'reporter_id' => $b,
				'visibility'  => 'members',
			)
		);
		$this->set_client_visibility( 'all_clients' );

		$this->assertTrue( Eh_Feedback_Permissions::can_view_ticket( $a, $shared ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket( $a, $team_only ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_edit_ticket( $a, $shared ), 'seeing is not editing' );
		$this->assertSame( array( $shared['id'] ), $this->listed( $a ) );
	}

	/**
	 * A team-only ticket is hidden from clients, even from the client who reported it.
	 */
	public function test_team_only_ticket_hidden_from_its_own_reporter() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket(
			array(
				'reporter_id' => $client,
				'visibility'  => 'members',
			)
		);
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket( $client, $ticket ) );
		$this->assertSame( array(), $this->listed( $client ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_view_ticket( $this->user( 'editor' ), $ticket ) );
	}

	/**
	 * Team members and owners see and manage everything.
	 */
	public function test_team_and_owner_see_and_manage_everything() {
		$ticket = $this->ticket(
			array(
				'reporter_id' => $this->user( 'subscriber' ),
				'visibility'  => 'members',
			)
		);
		foreach ( array( 'editor', 'administrator' ) as $role ) {
			$u = $this->user( $role );
			$this->assertSame( 'team', Eh_Feedback_Permissions::ticket_role( $u, $ticket ), $role );
			$this->assertTrue( Eh_Feedback_Permissions::can_edit_ticket( $u, $ticket ), $role );
			$this->assertTrue( Eh_Feedback_Permissions::can_delete_ticket( $u, $ticket ), $role );
			$this->assertTrue( Eh_Feedback_Permissions::can_see_contact( $u, $ticket ), $role );
			$this->assertTrue( Eh_Feedback_Permissions::can_edit_board( $u ), $role );
		}
		$this->assertTrue( Eh_Feedback_Permissions::can_manage_settings( $this->user( 'administrator' ) ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_manage_settings( $this->user( 'editor' ) ), 'team is not owner' );
	}

	/**
	 * Logged-out visitors, users without a role, and users whose role no longer exists see nothing.
	 */
	public function test_guest_and_unknown_role_see_nothing() {
		$ticket = $this->ticket( array( 'reporter_id' => 0 ) );
		$this->add_test_role( 'eh_temp', array( 'read' => true ) );
		$gone = $this->user( 'eh_temp' );
		remove_role( 'eh_temp' );
		$gone_user = get_userdata( $gone ); // Still holds the deleted role slug.

		foreach ( array(
			'guest'      => 0,
			'no role'    => $this->user( '' ),
			'gone role'  => $gone,
			'no such id' => 987654,
		) as $label => $u ) {
			$this->assertNull( Eh_Feedback_Permissions::ticket_role( $u, $ticket ), $label );
			$this->assertSame( array(), $this->listed( $u ), $label );
			$this->assertFalse( Eh_Feedback_Permissions::can_use_dashboard( $u ), $label );
			$this->assertFalse( Eh_Feedback_Permissions::can_post_comment( $u, $ticket, 'client' ), $label );
		}
		$this->assertArrayHasKey( 'eh_temp', $gone_user->caps );
		$this->assertFalse( user_can( $gone, Eh_Feedback_Roles::CAP_CLIENT ) );
	}

	/**
	 * A client the owner removes (role set to no access) loses even their own tickets at once.
	 */
	public function test_removed_client_loses_access_immediately() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_view_ticket( $client, $ticket ) );

		$this->map_roles( array( 'subscriber' => 'none' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket( $client, $ticket ) );
		$this->assertSame( array(), $this->listed( $client ) );
	}

	/**
	 * Clients see only "Team and client" comments; team sees all.
	 */
	public function test_comment_visibility() {
		$client  = $this->user( 'subscriber' );
		$editor  = $this->user( 'editor' );
		$ticket  = $this->ticket( array( 'reporter_id' => $client ) );
		$private = array(
			'id'         => wp_generate_uuid4(),
			'ticket_id'  => $ticket['id'],
			'author_id'  => $editor,
			'visibility' => 'members',
		);
		$shared  = array( 'visibility' => 'client' ) + $private;

		$this->assertFalse( Eh_Feedback_Permissions::can_view_comment( $client, $private, $ticket ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_view_comment( $client, $shared, $ticket ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_view_comment( $editor, $private, $ticket ) );

		// A comment checked against the wrong ticket is refused (no mixing up rows).
		$other = $this->ticket( array( 'reporter_id' => $client ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_comment( $client, $shared, $other ) );
		// Another client cannot see comments on a ticket they cannot see.
		$this->assertFalse( Eh_Feedback_Permissions::can_view_comment( $this->user( 'subscriber' ), $shared, $ticket ) );
	}

	/**
	 * Posting and editing comments.
	 */
	public function test_comment_posting_and_editing() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );

		$this->assertTrue( Eh_Feedback_Permissions::can_post_comment( $client, $ticket, 'client' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_post_comment( $client, $ticket, 'members' ), 'clients cannot post team-only' );
		$this->assertFalse( Eh_Feedback_Permissions::can_post_comment( $client, $ticket, 'nonsense' ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_post_comment( $editor, $ticket, 'members' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_post_comment( $editor, $ticket, 'public' ) );

		$own = array(
			'id'         => wp_generate_uuid4(),
			'ticket_id'  => $ticket['id'],
			'author_id'  => $client,
			'visibility' => 'client',
		);
		$this->assertTrue( Eh_Feedback_Permissions::can_edit_comment( $client, $own, $ticket, 'client' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_edit_comment( $client, $own, $ticket, 'members' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_edit_comment( $editor, $own, $ticket, 'client' ), 'only the author edits' );
	}

	/**
	 * Only the team moves, edits and deletes tickets.
	 */
	public function test_clients_cannot_edit_or_delete() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_edit_ticket( $client, $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_delete_ticket( $client, $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_see_contact( $client, $ticket ), 'clients never see emails' );
		$this->assertFalse( Eh_Feedback_Permissions::can_edit_board( $client ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_use_dashboard( $client ) );
	}

	/**
	 * Approve / reopen: anyone who can see the ticket, only in a Done column.
	 */
	public function test_sign_off_rules() {
		$client = $this->user( 'subscriber' );
		$done   = $this->column( true );
		$open   = $this->column( false );
		$in_done = $this->ticket(
			array(
				'reporter_id' => $client,
				'column_id'   => $done['id'],
			)
		);
		$in_open = $this->ticket( array( 'reporter_id' => $client ) );

		$this->assertTrue( Eh_Feedback_Permissions::can_sign_off( $client, $in_done, $done ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_sign_off( $client, $in_open, $open ), 'not in a Done column' );
		$this->assertFalse( Eh_Feedback_Permissions::can_sign_off( $client, $in_open, $done ), 'column must be the ticket\'s own' );
		$this->assertFalse( Eh_Feedback_Permissions::can_sign_off( $this->user( 'subscriber' ), $in_done, $done ), 'other client' );
		$this->assertTrue( Eh_Feedback_Permissions::can_sign_off( $this->user( 'editor' ), $in_done, $done ) );
	}

	/**
	 * Mentions only of people who could read the comment.
	 */
	public function test_mentions() {
		$client = $this->user( 'subscriber' );
		$other  = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );

		$this->assertTrue( Eh_Feedback_Permissions::can_mention( $editor, $client, $ticket, 'client' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_mention( $editor, $client, $ticket, 'members' ), 'team-only comment mentions team only' );
		$this->assertFalse( Eh_Feedback_Permissions::can_mention( $editor, $other, $ticket, 'client' ), 'would reveal the ticket' );
		$this->assertTrue( Eh_Feedback_Permissions::can_mention( $client, $editor, $ticket, 'client' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_mention( $other, $editor, $ticket, 'client' ), 'author cannot see the ticket' );
	}

	/**
	 * Notifications: only your own, and gone when you lose access to the ticket.
	 */
	public function test_notifications() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$note   = array(
			'user_id'   => $client,
			'ticket_id' => $ticket['id'],
		);
		$this->assertTrue( Eh_Feedback_Permissions::can_view_notification( $client, $note, $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_notification( $this->user( 'editor' ), $note, $ticket ), 'not someone else\'s' );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_notification( $client, $note, null ), 'ticket deleted' );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'members' ) );
		$ticket = Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_notification( $client, $note, $ticket ), 'lost access' );
	}

	/**
	 * Sending feedback: guests only when switched on (off by default).
	 */
	public function test_who_can_send_feedback() {
		$this->assertFalse( Eh_Feedback_Permissions::can_submit( 0 ), 'guests off by default' );
		$this->assertTrue( Eh_Feedback_Permissions::can_submit( $this->user( 'subscriber' ) ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_submit( $this->user( '' ) ) );
		update_option( Eh_Feedback_Settings::OPTION, array( 'guests_enabled' => true ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_submit( 0 ) );
	}

	/**
	 * Odd or missing values are refused.
	 */
	public function test_odd_values_are_refused() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$this->assertNull( Eh_Feedback_Permissions::ticket_role( $client, null ) );
		$this->assertNull( Eh_Feedback_Permissions::ticket_role( $client, array( 'visibility' => 'client' ) ) );
		$this->assertNull( Eh_Feedback_Permissions::ticket_role( $client, array( 'visibility' => 'CLIENT' ) + $ticket ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket_id( $client, 'not-a-uuid' ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_view_ticket_id( $client, "' OR 1=1 -- " ) );
	}

	/**
	 * The list query and the one-ticket check always agree, for every kind of person and setting.
	 */
	public function test_list_query_matches_single_checks() {
		$people  = array(
			$this->user( 'administrator' ),
			$this->user( 'editor' ),
			$this->user( 'author' ),
			$this->user( 'subscriber' ),
			$this->user( 'subscriber' ),
			$this->user( '' ),
			0,
		);
		$tickets = array();
		foreach ( array( $people[2], $people[3], $people[4], 0 ) as $reporter ) {
			foreach ( array( 'client', 'members' ) as $vis ) {
				$tickets[] = $this->ticket(
					array(
						'reporter_id' => $reporter,
						'visibility'  => $vis,
					)
				);
			}
		}
		foreach ( array( 'own', 'all_clients' ) as $setting ) {
			$this->set_client_visibility( $setting );
			foreach ( $people as $u ) {
				$expected = array();
				foreach ( $tickets as $t ) {
					if ( Eh_Feedback_Permissions::can_view_ticket( $u, $t ) ) {
						$expected[] = $t['id'];
					}
				}
				sort( $expected );
				$this->assertSame( $expected, $this->listed( $u ), "user $u, $setting" );
			}
		}
	}
}
