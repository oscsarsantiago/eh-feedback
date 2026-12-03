<?php
/**
 * The ONE place that answers "may this person do this to this ticket?".
 *
 * Ports the rules of docs/permissions.md (hosted: supabase/migrations, row-level security) to
 * the WordPress edition. Every REST route and screen must ask here; hiding a button is never the
 * security. Deny by default: anything unknown (no user, no role, no ticket, odd values) = no.
 *
 * In short:
 * - Team (owner + team member): sees every ticket and comment, guest emails; moves, assigns,
 *   edits the board, deletes tickets.
 * - Client: sees only tickets marked "Team and client" ('client'), and only their OWN unless the
 *   project shows all clients' feedback; sees only 'client' comments on those; comments as
 *   themselves (always 'client'); approves/reopens tickets in a Done column; changes nothing else.
 * - Guest (logged out) / no Eh? role: sees nothing. Guests may only send feedback, if switched on.
 *
 * Rows are plain arrays as read from our tables (Eh_Feedback_Store). User IDs are ints; 0 = guest.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Permission checks.
 */
class Eh_Feedback_Permissions {

	const VIS_MEMBERS = 'members';
	const VIS_CLIENT  = 'client';

	/** Ticket roles returned by ticket_role(). */
	const AS_TEAM   = 'team';
	const AS_CLIENT = 'client';

	/**
	 * Per-request memo of project rows (client_visibility).
	 *
	 * @var array<string,array<string,mixed>|null>
	 */
	private static $projects = array();

	/**
	 * Forget memoised project rows (after a settings change, and in tests).
	 */
	public static function flush() {
		self::$projects = array();
	}

	/**
	 * Eh? role of a user (owner/team/client/none).
	 *
	 * @param int $user_id User ID (0 = guest).
	 * @return string
	 */
	public static function role( $user_id ) {
		return Eh_Feedback_Roles::for_user( (int) $user_id );
	}

	/**
	 * Owner or team member.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_team( $user_id ) {
		return Eh_Feedback_Roles::rank( self::role( $user_id ) ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::TEAM );
	}

	/**
	 * Exactly a client (not team, not none).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_client( $user_id ) {
		return Eh_Feedback_Roles::CLIENT === self::role( $user_id );
	}

	/**
	 * Plugin settings (role mapping, guests, uninstall clean-up, client visibility): owners only.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function can_manage_settings( $user_id ) {
		return Eh_Feedback_Roles::OWNER === self::role( $user_id );
	}

	/**
	 * Send feedback through the widget. Clients and team; guests only when switched on.
	 *
	 * @param int $user_id User ID (0 = guest).
	 * @return bool
	 */
	public static function can_submit( $user_id ) {
		if ( (int) $user_id <= 0 ) {
			return (bool) Eh_Feedback_Settings::get( 'guests_enabled' );
		}
		return Eh_Feedback_Roles::rank( self::role( $user_id ) ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::CLIENT );
	}

	/**
	 * Open the dashboard at all (board, own tickets).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function can_use_dashboard( $user_id ) {
		return (int) $user_id > 0
			&& Eh_Feedback_Roles::rank( self::role( $user_id ) ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::CLIENT );
	}

	/**
	 * Columns, groups, ticket types, tags: create/rename/reorder/delete. Team only.
	 * (Clients read the board layout through can_use_dashboard.)
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function can_edit_board( $user_id ) {
		return self::is_team( $user_id );
	}

	/**
	 * Project row for a ticket's project (memoised).
	 *
	 * @param string $project_id Project UUID.
	 * @return array<string,mixed>|null
	 */
	private static function project( $project_id ) {
		$project_id = (string) $project_id;
		if ( ! array_key_exists( $project_id, self::$projects ) ) {
			self::$projects[ $project_id ] = Eh_Feedback_Store::get( 'projects', $project_id );
		}
		return self::$projects[ $project_id ];
	}

	/**
	 * Whether clients of this project see every client's feedback (else only their own).
	 *
	 * @param string $project_id Project UUID.
	 * @return bool
	 */
	public static function clients_see_all( $project_id ) {
		$project = self::project( $project_id );
		return is_array( $project ) && 'all_clients' === $project['client_visibility'];
	}

	/**
	 * How this user may see this ticket: 'team', 'client' or null (not at all).
	 * Mirrors the hosted private.ticket_role() / can_see_ticket().
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return string|null
	 */
	public static function ticket_role( $user_id, $ticket ) {
		if ( ! is_array( $ticket ) || empty( $ticket['id'] ) || empty( $ticket['project_id'] ) ) {
			return null;
		}
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return null;
		}
		$role = self::role( $user_id );
		if ( Eh_Feedback_Roles::rank( $role ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::TEAM ) ) {
			return self::AS_TEAM;
		}
		if ( Eh_Feedback_Roles::CLIENT !== $role ) {
			return null;
		}
		if ( ! isset( $ticket['visibility'] ) || self::VIS_CLIENT !== $ticket['visibility'] ) {
			return null; // Team-only ticket, or an unknown value.
		}
		$own = isset( $ticket['reporter_id'] ) && (int) $ticket['reporter_id'] === $user_id;
		if ( $own || self::clients_see_all( $ticket['project_id'] ) ) {
			return self::AS_CLIENT;
		}
		return null;
	}

	/**
	 * See the ticket (and its screenshot, recording, history, tags).
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return bool
	 */
	public static function can_view_ticket( $user_id, $ticket ) {
		return null !== self::ticket_role( $user_id, $ticket );
	}

	/**
	 * Same as can_view_ticket, by ID. Missing and forbidden look the same (no probing).
	 *
	 * @param int    $user_id   User ID.
	 * @param string $ticket_id Ticket UUID.
	 * @return bool
	 */
	public static function can_view_ticket_id( $user_id, $ticket_id ) {
		return self::can_view_ticket( $user_id, Eh_Feedback_Store::get( 'tickets', $ticket_id ) );
	}

	/**
	 * Move, assign, set reviewer/deadline/priority/visibility, edit text, tag, archive: team only.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return bool
	 */
	public static function can_edit_ticket( $user_id, $ticket ) {
		return self::AS_TEAM === self::ticket_role( $user_id, $ticket );
	}

	/**
	 * Delete a ticket (and its files): team only.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return bool
	 */
	public static function can_delete_ticket( $user_id, $ticket ) {
		return self::can_edit_ticket( $user_id, $ticket );
	}

	/**
	 * Guest name + email and other people's emails: team only. Clients never see emails.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return bool
	 */
	public static function can_see_contact( $user_id, $ticket ) {
		return self::AS_TEAM === self::ticket_role( $user_id, $ticket );
	}

	/**
	 * Approve or reopen. Anyone who can see the ticket, only while it is in a Done column.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @param array<string,mixed>|null $column  The ticket's current column row.
	 * @return bool
	 */
	public static function can_sign_off( $user_id, $ticket, $column ) {
		if ( null === self::ticket_role( $user_id, $ticket ) || ! is_array( $column ) ) {
			return false;
		}
		return isset( $column['id'], $ticket['column_id'] )
			&& (string) $column['id'] === (string) $ticket['column_id']
			&& ! empty( $column['is_done'] );
	}

	/**
	 * See a comment: team sees all; a client sees 'client' comments on tickets they can see.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $comment Comment row.
	 * @param array<string,mixed>|null $ticket  The comment's ticket row.
	 * @return bool
	 */
	public static function can_view_comment( $user_id, $comment, $ticket ) {
		if ( ! is_array( $comment ) || ! is_array( $ticket ) || ! isset( $comment['ticket_id'], $ticket['id'] )
			|| (string) $comment['ticket_id'] !== (string) $ticket['id'] ) {
			return false;
		}
		$as = self::ticket_role( $user_id, $ticket );
		if ( self::AS_TEAM === $as ) {
			return true;
		}
		return self::AS_CLIENT === $as && isset( $comment['visibility'] ) && self::VIS_CLIENT === $comment['visibility'];
	}

	/**
	 * Post a comment with this visibility. Team: either. Client: only 'client'.
	 *
	 * @param int                      $user_id    User ID.
	 * @param array<string,mixed>|null $ticket     Ticket row.
	 * @param string                   $visibility 'members' or 'client'.
	 * @return bool
	 */
	public static function can_post_comment( $user_id, $ticket, $visibility ) {
		$as = self::ticket_role( $user_id, $ticket );
		if ( self::AS_TEAM === $as ) {
			return in_array( $visibility, array( self::VIS_MEMBERS, self::VIS_CLIENT ), true );
		}
		return self::AS_CLIENT === $as && self::VIS_CLIENT === $visibility;
	}

	/**
	 * Reply to a comment (0.14.0): the comment must be on this ticket, the person must be able to
	 * see it (so a client can never reply to, or learn about, a team-only comment), and it must be
	 * an ordinary comment (not a step marker). The caller turns a "no" into the same answer as a
	 * comment that does not exist.
	 *
	 * @param int                      $user_id        User ID.
	 * @param array<string,mixed>|null $parent_comment The comment being replied to.
	 * @param array<string,mixed>|null $ticket         Ticket row.
	 * @return bool
	 */
	public static function can_reply_to( $user_id, $parent_comment, $ticket ) {
		// 0.14.1: step markers can be answered too (the owner wants replies under each step).
		return self::can_view_comment( $user_id, $parent_comment, $ticket );
	}

	/**
	 * Who may see a reply: never more people than see its parent. A reply to a team-only comment
	 * is team-only, whatever was asked for.
	 *
	 * @param array<string,mixed> $parent_comment The comment being replied to.
	 * @param string              $visibility     The visibility asked for.
	 * @return string
	 */
	public static function reply_visibility( $parent_comment, $visibility ) {
		return self::VIS_CLIENT === ( isset( $parent_comment['visibility'] ) ? $parent_comment['visibility'] : '' ) ? $visibility : self::VIS_MEMBERS;
	}

	/**
	 * Edit an own comment (text and, for team, visibility). Only the author, only while they
	 * can still see the ticket, with the same visibility rule as posting.
	 *
	 * @param int                      $user_id        User ID.
	 * @param array<string,mixed>|null $comment        Comment row.
	 * @param array<string,mixed>|null $ticket         Ticket row.
	 * @param string                   $new_visibility Visibility after the edit.
	 * @return bool
	 */
	public static function can_edit_comment( $user_id, $comment, $ticket, $new_visibility ) {
		if ( ! self::can_view_comment( $user_id, $comment, $ticket ) ) {
			return false;
		}
		if ( empty( $comment['author_id'] ) || (int) $comment['author_id'] !== (int) $user_id ) {
			return false;
		}
		return self::can_post_comment( $user_id, $ticket, $new_visibility );
	}

	/**
	 * Edit a ticket's text (the request). The team: any ticket they can see. A client: only a
	 * ticket they reported themselves, and only while they can still see it (a ticket made team
	 * only is gone for them). Guests' tickets have no reporter, so no client can edit them.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $ticket  Ticket row.
	 * @return bool
	 */
	public static function can_edit_ticket_text( $user_id, $ticket ) {
		$as = self::ticket_role( $user_id, $ticket );
		if ( self::AS_TEAM === $as ) {
			return true;
		}
		return self::AS_CLIENT === $as && ! empty( $ticket['reporter_id'] ) && (int) $ticket['reporter_id'] === (int) $user_id;
	}

	/**
	 * Edit a comment's text (its visibility stays). The author, while they can still see the
	 * comment; owners may edit any comment. A client never reaches a team-only comment, because
	 * they cannot see it in the first place.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $comment Comment row.
	 * @param array<string,mixed>|null $ticket  The comment's ticket row.
	 * @return bool
	 */
	public static function can_edit_comment_text( $user_id, $comment, $ticket ) {
		if ( ! self::can_view_comment( $user_id, $comment, $ticket ) ) {
			return false;
		}
		if ( ! empty( $comment['author_id'] ) && (int) $comment['author_id'] === (int) $user_id ) {
			return true;
		}
		return self::can_manage_settings( $user_id ) && self::AS_TEAM === self::ticket_role( $user_id, $ticket );
	}

	/**
	 * Delete a comment (0.13.3): the same people who may edit its text. A step marker ("Ryan
	 * assigned this to Mia") is the ticket's record and stays; its note can still be edited.
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $comment Comment row.
	 * @param array<string,mixed>|null $ticket  The comment's ticket row.
	 * @return bool
	 */
	public static function can_delete_comment( $user_id, $comment, $ticket ) {
		return self::can_edit_comment_text( $user_id, $comment, $ticket ) && '' === (string) ( isset( $comment['marker'] ) ? $comment['marker'] : '' );
	}

	/**
	 * Who checks the fix (0.11.0): the chosen reviewer, else the person who reported it, else the
	 * assignee. 0 when there is nobody.
	 *
	 * @param array<string,mixed>|null $ticket Ticket row.
	 * @return int
	 */
	public static function reviewer_of( $ticket ) {
		if ( ! is_array( $ticket ) ) {
			return 0;
		}
		foreach ( array( 'reviewer_id', 'reporter_id', 'assignee_id' ) as $key ) {
			if ( ! empty( $ticket[ $key ] ) && (int) $ticket[ $key ] > 0 ) {
				return (int) $ticket[ $key ];
			}
		}
		return 0;
	}

	/**
	 * Make a new ticket from a comment ("this is a new request"). The team, on any comment they see;
	 * a client only from their own comment, and only if they may send feedback at all. The new
	 * ticket's visibility is decided by the route (never wider than the comment or the ticket).
	 *
	 * @param int                      $user_id User ID.
	 * @param array<string,mixed>|null $comment Comment row.
	 * @param array<string,mixed>|null $ticket  The comment's ticket row.
	 * @return bool
	 */
	public static function can_split_comment( $user_id, $comment, $ticket ) {
		if ( ! self::can_view_comment( $user_id, $comment, $ticket ) ) {
			return false;
		}
		if ( self::AS_TEAM === self::ticket_role( $user_id, $ticket ) ) {
			return true;
		}
		return ! empty( $comment['author_id'] ) && (int) $comment['author_id'] === (int) $user_id && self::can_submit( $user_id );
	}

	/**
	 * May this person be @mentioned in a comment with this visibility on this ticket?
	 * Only people who could read that comment (no using mentions to reveal a ticket).
	 *
	 * @param int                      $author_id  Comment author (must be able to post it).
	 * @param int                      $target_id  Person to mention.
	 * @param array<string,mixed>|null $ticket     Ticket row.
	 * @param string                   $visibility Comment visibility.
	 * @return bool
	 */
	public static function can_mention( $author_id, $target_id, $ticket, $visibility ) {
		if ( ! self::can_post_comment( $author_id, $ticket, $visibility ) ) {
			return false;
		}
		$as = self::ticket_role( $target_id, $ticket );
		if ( self::AS_TEAM === $as ) {
			return true;
		}
		return self::AS_CLIENT === $as && self::VIS_CLIENT === $visibility;
	}

	/**
	 * See a notification: only your own, and only while you can still see its ticket.
	 *
	 * @param int                      $user_id      User ID.
	 * @param array<string,mixed>|null $notification Notification row.
	 * @param array<string,mixed>|null $ticket       Its ticket row (null if none / deleted).
	 * @return bool
	 */
	public static function can_view_notification( $user_id, $notification, $ticket ) {
		if ( ! is_array( $notification ) || (int) $user_id <= 0 || empty( $notification['user_id'] )
			|| (int) $notification['user_id'] !== (int) $user_id ) {
			return false;
		}
		if ( empty( $notification['ticket_id'] ) ) {
			return true;
		}
		return is_array( $ticket ) && isset( $ticket['id'] )
			&& (string) $ticket['id'] === (string) $notification['ticket_id']
			&& self::can_view_ticket( $user_id, $ticket );
	}

	/**
	 * SQL condition (prepared) that limits a tickets query to what this user may see. Uses the
	 * same rules as ticket_role(); a test checks both always agree. Table alias must be `t`.
	 *
	 * @param int $user_id User ID.
	 * @return string For example "1=1", "1=0" or a prepared condition.
	 */
	public static function ticket_where( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return '1=0';
		}
		$role = self::role( $user_id );
		if ( Eh_Feedback_Roles::rank( $role ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::TEAM ) ) {
			return '1=1';
		}
		if ( Eh_Feedback_Roles::CLIENT !== $role ) {
			return '1=0';
		}
		return $wpdb->prepare(
			"(t.visibility = 'client' AND (t.reporter_id = %d OR t.project_id IN (SELECT p.id FROM %i p WHERE p.client_visibility = 'all_clients')))",
			$user_id,
			Eh_Feedback_Schema::table( 'projects' )
		);
	}
}
