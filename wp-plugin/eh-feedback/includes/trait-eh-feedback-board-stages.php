<?php
/**
 * Fixed stages (0.15.0): every board runs New → In progress → Ready for review → Done.
 *
 * Each column has a stage: 'new' (exactly one), 'work' (one or more, the team's own columns, the
 * "In progress" stage), 'review' (exactly one) and 'done' (one or more, is_done = 1). The stages
 * always sit in that order on the board. Tickets move between stages on their own when their next
 * step changes (see auto_move()); within In progress the team moves them by hand.
 *
 * 0.15.1: an open column marked "No action needed" (no_action = 1, e.g. "Resources" or "Notes") is
 * in a fifth area, 'notes', after Done. It is derived from the flag (stored stage stays 'work'), never
 * counts as In progress, and its tickets never move on their own.
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Fixed stages: New, In progress (the team's columns), Ready for review, Done.
 */
trait Eh_Feedback_Board_Stages {
	/**
	 * Stages in board order.
	 *
	 * @var string[]
	 */
	public static $stages = array( 'new', 'work', 'review', 'done', 'notes' );

	/**
	 * Next-step actions that mean "look at the result" (the ticket waits in Ready for review).
	 * Every other action is work (the ticket waits in In progress).
	 *
	 * @var string[]
	 */
	public static $review_actions = array( 'review', 'check' );

	/**
	 * Where a column sits in board order (0 = New ... 3 = Done, 4 = Notes & resources).
	 *
	 * @param array<string,mixed> $c Column row.
	 * @return int
	 */
	public static function stage_rank( $c ) {
		$i = array_search( self::stage_of( $c ), self::$stages, true );
		return false === $i ? 1 : (int) $i;
	}

	/**
	 * A column's stage. A Done column is always 'done'; an open one without a stage counts as work;
	 * a work column marked "No action needed" is 'notes' (0.15.1). New and Ready for review stay
	 * themselves even if an older board flagged them (fix_stages() clears that).
	 *
	 * @param array<string,mixed> $c Column row.
	 * @return string
	 */
	public static function stage_of( $c ) {
		if ( ! empty( $c['is_done'] ) ) {
			return 'done';
		}
		$s = isset( $c['stage'] ) ? (string) $c['stage'] : '';
		if ( 'new' === $s || 'review' === $s ) {
			return $s;
		}
		return empty( $c['no_action'] ) ? 'work' : 'notes';
	}

	/**
	 * The first column of a stage, in board order, or null.
	 *
	 * @param string $project_id Project UUID.
	 * @param string $stage      One of $stages.
	 * @return array<string,mixed>|null
	 */
	public static function stage_column( $project_id, $stage ) {
		foreach ( self::columns_of( $project_id ) as $c ) {
			if ( self::stage_of( $c ) === $stage ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * How many columns of a stage the project has.
	 *
	 * @param string $project_id Project UUID.
	 * @param string $stage      One of $stages.
	 * @param string $except_id  A column to leave out.
	 * @return int
	 */
	private static function stage_count( $project_id, $stage, $except_id = '' ) {
		$n = 0;
		foreach ( self::columns_of( $project_id ) as $c ) {
			if ( $c['id'] !== $except_id && self::stage_of( $c ) === $stage ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Gives every project of this site its fixed stages (run on install / upgrade; cheap and safe to
	 * repeat). See fix_stages().
	 */
	public static function ensure_stages() {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1000', Eh_Feedback_Schema::table( 'projects' ) ) ) as $pid ) {
			self::fix_stages( (string) $pid );
		}
	}

	/**
	 * Makes one project's board follow the stages, keeping every column and ticket:
	 * - Done columns are 'done'; one is added ("Done") if there is none.
	 * - The open column whose name has "review" becomes the review stage; else "Ready for review" is added.
	 * - The first other open column becomes New (older boards: "New"); else "New" is added.
	 * - Every other open column is In progress; "In progress" is added if there is none.
	 * - Only In progress columns stay in a column group.
	 * - 0.15.1: an open "No action needed" column is never picked as New or review; it sits in Notes &
	 *   resources (stored as 'work'). A Done column loses the flag.
	 * Then the columns are put in stage order (order_stages()). A board that already has its stages
	 * is left as it is.
	 *
	 * @param string $project_id Project UUID.
	 */
	public static function fix_stages( $project_id ) {
		$cols = self::columns_of( $project_id );
		$set  = array();
		$has  = array(
			'new'    => false,
			'review' => false,
		);
		// Columns that already have a stage keep it (one New and one review at most).
		foreach ( $cols as $c ) {
			$s = (string) $c['stage'];
			if ( ! empty( $c['is_done'] ) ) {
				$set[ $c['id'] ] = 'done';
			} elseif ( ! empty( $c['no_action'] ) ) {
				$set[ $c['id'] ] = 'work'; // Notes & resources (0.15.1).
			} elseif ( isset( $has[ $s ] ) && ! $has[ $s ] ) {
				$has[ $s ]       = true;
				$set[ $c['id'] ] = $s;
			} elseif ( 'work' === $s ) {
				$set[ $c['id'] ] = 'work';
			}
		}
		if ( ! $has['review'] ) {
			foreach ( $cols as $c ) {
				if ( ! isset( $set[ $c['id'] ] ) && false !== stripos( (string) $c['name'], 'review' ) ) { // Notes columns are set already.
					$set[ $c['id'] ] = 'review';
					$has['review']   = true;
					break;
				}
			}
		}
		if ( ! $has['new'] ) {
			foreach ( $cols as $c ) {
				if ( ! isset( $set[ $c['id'] ] ) ) {
					$set[ $c['id'] ] = 'new';
					$has['new']      = true;
					break;
				}
			}
		}
		foreach ( $cols as $c ) {
			if ( ! isset( $set[ $c['id'] ] ) ) {
				$set[ $c['id'] ] = 'work';
			}
		}
		foreach ( $cols as $c ) {
			$change = array();
			if ( (string) $c['stage'] !== $set[ $c['id'] ] ) {
				$change['stage'] = $set[ $c['id'] ];
			}
			$notes = 'work' === $set[ $c['id'] ] && ! empty( $c['no_action'] );
			if ( ( 'work' !== $set[ $c['id'] ] || $notes ) && '' !== (string) $c['group_id'] ) {
				$change['group_id'] = null; // Groups live inside In progress only.
			}
			if ( 'done' === $set[ $c['id'] ] && ! empty( $c['no_action'] ) ) {
				$change['no_action'] = 0; // A Done column is never "No action needed" (0.15.1).
			}
			if ( array() !== $change ) {
				Eh_Feedback_Store::update( 'columns', $c['id'], $change );
			}
		}
		$work = false;
		foreach ( $cols as $c ) {
			$work = $work || ( 'work' === $set[ $c['id'] ] && empty( $c['no_action'] ) );
		}
		$missing = array(
			'new'    => $has['new'] ? null : 'New',
			'work'   => $work ? null : 'In progress',
			'review' => $has['review'] ? null : 'Ready for review',
			'done'   => in_array( 'done', $set, true ) ? null : 'Done',
		);
		foreach ( $missing as $stage => $name ) {
			if ( null !== $name ) {
				Eh_Feedback_Store::insert(
					'columns',
					array(
						'project_id' => $project_id,
						'name'       => $name,
						'position'   => 'new' === $stage ? -1 : 100000,
						'is_done'    => 'done' === $stage ? 1 : 0,
						'stage'      => $stage,
					)
				);
			}
		}
		self::order_stages( $project_id );
	}

	/**
	 * Puts the columns in stage order (New, In progress, Ready for review, Done, Notes & resources), keeping the
	 * order within a stage, and numbers them 0, 1, 2... Only writes what changed.
	 *
	 * @param string $project_id Project UUID.
	 */
	public static function order_stages( $project_id ) {
		$cols  = self::columns_of( $project_id );
		$keyed = array();
		foreach ( $cols as $i => $c ) {
			$keyed[] = array( self::stage_rank( $c ), $i, $c );
		}
		usort(
			$keyed,
			static function ( $a, $b ) {
				return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
			}
		);
		foreach ( $keyed as $pos => $k ) {
			if ( (int) $k[2]['position'] !== $pos ) {
				Eh_Feedback_Store::update( 'columns', $k[2]['id'], array( 'position' => $pos ) );
			}
		}
	}

	/**
	 * Moves a ticket to the stage its next step belongs to (0.15.0), when it is not there yet:
	 * - assigned work (fix, write, ...): out of New, Ready for review or Done into In progress
	 *   (the first In progress column; a ticket already in an In progress column stays put);
	 * - assigned a look (review, check), or work handed back as done: into Ready for review;
	 * - "Needs changes": out of Ready for review back into In progress.
	 * Done is only reached by Close (or by hand). Writes history like a drag on the board.
	 * 0.15.1: a ticket in a Notes & resources column ("No action needed") is never moved, and no
	 * ticket is ever moved into one (stage_column( …, 'work' ) skips them).
	 *
	 * @param array<string,mixed> $ticket Ticket row (fresh).
	 * @param string              $to     'work' or 'review'.
	 * @param int                 $uid    Who acts.
	 */
	private static function auto_move( $ticket, $to, $uid ) {
		$col = Eh_Feedback_Store::get( 'columns', (string) $ticket['column_id'] );
		$now = is_array( $col ) ? self::stage_of( $col ) : '';
		if ( $now === $to || 'notes' === $now ) {
			return;
		}
		$target = self::stage_column( (string) $ticket['project_id'], $to );
		if ( null === $target ) {
			return; // A board without that stage (should not happen after fix_stages): leave it.
		}
		self::apply_move( $ticket, $target, self::end_of( $target ), $uid );
	}

	/**
	 * The stage a next-step action belongs to.
	 *
	 * @param string $action One of NEXT_ACTIONS.
	 * @return string 'work' or 'review'.
	 */
	private static function action_stage( $action ) {
		return in_array( $action, self::$review_actions, true ) ? 'review' : 'work';
	}
}
