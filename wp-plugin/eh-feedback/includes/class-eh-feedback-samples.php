<?php
/**
 * Example tickets on a fresh install (0.15.2): one in each stage, each explaining a bit of how
 * the board works. Team only (clients never see them), marked "Example:", plain to delete.
 *
 * Added once per site, only from the activation hook (and when a network adds a site), only when
 * the site has no tickets at all. The option remembers it was done, so deleting the examples and
 * re-activating does not bring them back. No notifications are sent.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Example tickets.
 */
class Eh_Feedback_Samples {

	/** Option: the example tickets' IDs (set once they were added, kept even if they are deleted). */
	const OPTION = 'eh_feedback_samples';

	/** Set once the starter columns were checked on this site (never again after that). */
	const STARTER_OPTION = 'eh_feedback_starter';

	/**
	 * Starter columns (owner, 2026-12-02), once per site, on activation and on the first wp-admin
	 * load after an update (WordPress runs no activation hook when a plugin is replaced):
	 * - In progress starts with "General" and "Development": a board whose only In progress column
	 *   is still called "In progress" gets it renamed to General, plus Development after it.
	 * - Every board gets a "Notes" column (No action needed) when it has none, so the Notes area shows.
	 * Boards the team already changed keep their own In progress columns. Never adds anything twice.
	 */
	public static function starter_columns() {
		global $wpdb;
		if ( false !== get_option( self::STARTER_OPTION ) ) {
			return;
		}
		$project = Eh_Feedback_Store::default_project();
		if ( null === $project ) {
			return;
		}
		update_option( self::STARTER_OPTION, 1, false );
		$pid  = (string) $project['id'];
		$cols = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC', Eh_Feedback_Schema::table( 'columns' ), $pid ), ARRAY_A );
		$work = array();
		$note = false;
		foreach ( $cols as $c ) {
			if ( ! empty( $c['is_done'] ) ) {
				continue;
			}
			if ( ! empty( $c['no_action'] ) ) {
				$note = true;
			} elseif ( 'work' === (string) $c['stage'] ) {
				$work[] = $c;
			}
		}
		if ( 1 === count( $work ) && 'In progress' === (string) $work[0]['name'] ) {
			Eh_Feedback_Store::update( 'columns', $work[0]['id'], array( 'name' => 'General' ) );
			Eh_Feedback_Store::insert(
				'columns',
				array(
					'project_id' => $pid,
					'group_id'   => '' !== (string) $work[0]['group_id'] ? $work[0]['group_id'] : null,
					'name'       => 'Development',
					'position'   => (int) $work[0]['position'],
					'stage'      => 'work',
				)
			);
		}
		if ( ! $note ) {
			Eh_Feedback_Store::insert(
				'columns',
				array(
					'project_id' => $pid,
					'name'       => 'Notes',
					'position'   => 100000,
					'stage'      => 'work',
					'no_action'  => 1,
				)
			);
		}
		Eh_Feedback_Board::order_stages( $pid );
	}

	/**
	 * Hook: the first wp-admin load after an update adds the starter columns (and, on a site with
	 * no tickets yet, the examples), since replacing a plugin runs no activation hook.
	 */
	public static function on_admin_init() {
		if ( false === get_option( self::STARTER_OPTION ) ) {
			self::starter_columns();
			self::maybe_add();
		}
	}

	/**
	 * Adds the examples if this site never had any and has no tickets.
	 *
	 * @return string[] IDs of the tickets added (empty when nothing was added).
	 */
	public static function maybe_add() {
		global $wpdb;
		if ( false !== get_option( self::OPTION ) ) {
			return array();
		}
		$project = Eh_Feedback_Store::default_project();
		if ( null === $project ) {
			return array();
		}
		$tickets = Eh_Feedback_Schema::table( 'tickets' );
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $tickets ) ) ) {
			update_option( self::OPTION, array(), false ); // Not a fresh site: never add them later.
			return array();
		}
		$uid  = get_current_user_id();
		$team = $uid > 0 && Eh_Feedback_Permissions::is_team( $uid );
		$ids  = array();
		foreach ( self::examples() as $i => $ex ) {
			$column = self::column_of( (string) $project['id'], $ex['stage'] );
			if ( null === $column ) {
				continue;
			}
			$data = array(
				'project_id'  => $project['id'],
				'column_id'   => $column,
				'position'    => $i,
				'title'       => $ex['title'],
				'body'        => $ex['body'],
				'body_format' => 'md',
				'visibility'  => Eh_Feedback_Permissions::VIS_MEMBERS,
				'reporter_id' => $uid > 0 ? $uid : null,
				'priority'    => $ex['priority'],
			);
			$type = self::type_of( (string) $project['id'], $ex['type'] );
			if ( null !== $type ) {
				$data['type_id'] = $type;
			}
			if ( '' !== $ex['page'] ) {
				$data['page_url'] = home_url( $ex['page'] );
			}
			// Assigned to whoever installed it, when that is a team member (no email is sent).
			if ( $team && '' !== $ex['action'] ) {
				$data['assignee_id'] = $uid;
				$data['next_action'] = $ex['action'];
				$data['step_by']     = $uid;
			}
			try {
				$ids[] = Eh_Feedback_Store::create_ticket( $data );
			} catch ( RuntimeException $e ) {
				break; // A broken board: no examples rather than half a mess.
			}
		}
		update_option( self::OPTION, $ids, false );
		return $ids;
	}

	/**
	 * The first column of a stage.
	 *
	 * @param string $project_id Project UUID.
	 * @param string $stage      new | work | review | done.
	 * @return string|null Column UUID.
	 */
	private static function column_of( $project_id, $stage ) {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE project_id = %s AND stage = %s ORDER BY position ASC LIMIT 1',
				Eh_Feedback_Schema::table( 'columns' ),
				$project_id,
				$stage
			)
		);
		return null === $id ? null : (string) $id;
	}

	/**
	 * A ticket type by its key.
	 *
	 * @param string $project_id Project UUID.
	 * @param string $key        Type key ('' for the default).
	 * @return string|null Type UUID.
	 */
	private static function type_of( $project_id, $key ) {
		global $wpdb;
		if ( '' === $key ) {
			return null;
		}
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE project_id = %s AND type_key = %s LIMIT 1',
				Eh_Feedback_Schema::table( 'ticket_types' ),
				$project_id,
				$key
			)
		);
		return null === $id ? null : (string) $id;
	}

	/**
	 * The examples, in board order. Body: the board's small Markdown subset (see richtext.ts).
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function examples() {
		return array(
			array(
				'stage'    => 'new',
				'type'     => '',
				'priority' => 'normal',
				'page'     => '',
				'action'   => '',
				'title'    => 'Example: Start here',
				'body'     => "Welcome to Eh? Feedback! These **Example** tickets show how the board works. Only your team can see them; delete them when you are ready.\n\n"
					. "**How feedback arrives**\n"
					. "- On your website, a client clicks the **Eh?** button, points at the spot and types what is wrong.\n"
					. "- A ticket lands here in **New**, with a picture of the page and details like the browser.\n\n"
					. "**What to do with it**\n"
					. '- Open it, pick **Assign to** and **To do**. It moves to **In progress** by itself.',
			),
			array(
				'stage'    => 'new',
				'type'     => 'bug',
				'priority' => 'high',
				'page'     => '/',
				'action'   => '',
				'title'    => 'Example: The menu button does nothing on my phone',
				'body'     => "This is what a client's message looks like. Real ones also have a screenshot and a pin on the exact spot.\n\n"
					. 'Try it: open this ticket, set **Assign to** to yourself and **To do** to **Fix**.',
			),
			array(
				'stage'    => 'work',
				'type'     => 'design_tweak',
				'priority' => 'normal',
				'page'     => '',
				'action'   => 'fix',
				'title'    => 'Example: Assigned work waits in In progress',
				'body'     => "Tickets someone is working on wait in **In progress**.\n\n"
					. "- Finished? Press **Ready for review** on the ticket: it moves there for someone to check.\n"
					. "- Want more steps, like Design or Development? Use **+ Add column**; they all sit inside In progress.\n"
					. '- Things that need no action (logins, brand files, ideas for later)? In a column\'s **⋯** menu pick **Move to Notes**.',
			),
			array(
				'stage'    => 'review',
				'type'     => 'content_change',
				'priority' => 'normal',
				'page'     => '',
				'action'   => 'review',
				'title'    => 'Example: Check the work, then close it',
				'body'     => "Tickets wait in **Ready for review** until someone checks the work.\n\n"
					. "- All good? **Close ticket** sends it to **Done**.\n"
					. '- Not quite? **Reassign** it with a note: it goes back to **In progress**. (A client gets a **Needs changes** button instead.)',
			),
			array(
				'stage'    => 'done',
				'type'     => 'question',
				'priority' => 'low',
				'page'     => '',
				'action'   => '',
				'title'    => 'Example: Finished tickets end up in Done',
				'body'     => "**Done** keeps the finished work, so the client can see it was handled.\n\n"
					. 'Tidy up with **Archive** on a ticket. Delete these examples whenever you like.',
			),
		);
	}
}
