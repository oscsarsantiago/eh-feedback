<?php
/**
 * Dashboard routes for columns: add, rename, delete and reorder them (team only).
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for columns: add, rename, delete and reorder them (team only).
 */
trait Eh_Feedback_Board_Columns {
	/**
	 * Name of a column or group from a request.
	 *
	 * @param mixed $value Value.
	 * @return string
	 * @throws Eh_Feedback_Http_Error 400.
	 */
	private static function column_name( $value ) {
		$name = self::clean_text( $value, 80 );
		if ( '' === $name ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_name' );
		}
		return $name;
	}

	/**
	 * POST /columns/create: { name, position }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_create_column( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				self::require_team( $uid );
				$data = self::body( $request );
				if ( array() !== array_diff( array_keys( $data ), array( 'name', 'position' ) ) || ! isset( $data['name'], $data['position'] ) || ! self::is_position( $data['position'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$name    = self::column_name( $data['name'] );
				$project = self::project();
				$count   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE project_id = %s', Eh_Feedback_Schema::table( 'columns' ), $project['id'] ) );
				if ( $count >= self::MAX_COLUMNS ) {
					throw new Eh_Feedback_Http_Error( 409, 'too_many_columns' );
				}
				$id = Eh_Feedback_Store::insert(
					'columns',
					array(
						'project_id' => $project['id'],
						'name'       => $name,
						'position'   => (int) round( (float) $data['position'] ),
						'is_done'    => 0,
						'stage'      => 'work', // 0.15.0: the team's own columns live in In progress.
					)
				);
				self::order_stages( $project['id'] );
				return array( self::column_shape( Eh_Feedback_Store::get( 'columns', $id ) ), 201 );
			}
		);
	}

	/**
	 * POST /columns/<id>/update: { name }, { is_done } and/or { no_action }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_update_column( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				self::require_team( $uid );
				$data = self::body( $request );
				if ( array() === $data || array() !== array_diff( array_keys( $data ), array( 'name', 'is_done', 'no_action' ) ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$column = self::column( $request->get_param( 'id' ) );
				$set    = array();
				if ( isset( $data['name'] ) ) {
					$set['name'] = self::column_name( $data['name'] );
				}
				if ( array_key_exists( 'is_done', $data ) ) {
					if ( ! is_bool( $data['is_done'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					if ( $data['is_done'] && 0 === self::open_columns( $column['project_id'], $column['id'] ) ) {
						throw new Eh_Feedback_Http_Error( 409, 'last_open_column' ); // New feedback needs an open column to land in.
					}
					// 0.15.0: only In progress columns may become Done (and back); New and Ready for review are fixed.
					$stage = self::stage_of( $column );
					if ( ( 'done' === $stage ) !== $data['is_done'] ) {
						if ( 'new' === $stage || 'review' === $stage ) {
							throw new Eh_Feedback_Http_Error( 409, 'fixed_column' );
						}
						$left = $data['is_done'] ? 'work' : 'done';
						if ( 'notes' !== $stage && 0 === self::stage_count( $column['project_id'], $left, $column['id'] ) ) {
							throw new Eh_Feedback_Http_Error( 409, $data['is_done'] ? 'last_work_column' : 'last_done_column' );
						}
						$set['stage'] = $data['is_done'] ? 'done' : 'work';
						if ( $data['is_done'] ) {
							$set['group_id']  = null; // Groups live inside In progress only.
							$set['no_action'] = 0; // 0.15.1: a Done column is never "No action needed".
						}
					}
					$set['is_done'] = $data['is_done'] ? 1 : 0;
				}
				if ( array_key_exists( 'no_action', $data ) ) {
					if ( ! is_bool( $data['no_action'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					// 0.15.1: "No action needed" moves an In progress column to Notes & resources (and back).
					// New, Ready for review and Done columns can't have it; one In progress column stays.
					$done_now = isset( $set['is_done'] ) ? 1 === $set['is_done'] : ! empty( $column['is_done'] );
					if ( $data['no_action'] && empty( $column['no_action'] ) ) {
						$stage = self::stage_of( $column );
						if ( 'new' === $stage || 'review' === $stage || $done_now ) {
							throw new Eh_Feedback_Http_Error( 409, 'fixed_column' );
						}
						if ( 0 === self::stage_count( $column['project_id'], 'work', $column['id'] ) ) {
							throw new Eh_Feedback_Http_Error( 409, 'last_work_column' );
						}
						$set['group_id'] = null; // Groups live inside In progress only.
					}
					if ( ! isset( $set['no_action'] ) ) {
						$set['no_action'] = $data['no_action'] ? 1 : 0;
					}
				}
				Eh_Feedback_Store::update( 'columns', $column['id'], $set );
				if ( isset( $set['is_done'] ) && (int) $set['is_done'] !== (int) $column['is_done'] ) {
					self::resync_signoff( $column, 1 === $set['is_done'], $uid );
				}
				if ( isset( $set['stage'] ) || ( isset( $set['no_action'] ) && (int) $set['no_action'] !== (int) $column['no_action'] ) ) {
					self::order_stages( $column['project_id'] ); // 0.15.1: Notes & resources sits after Done.
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * The column became a Done column or stopped being one: its tickets' sign-off follows, the same
	 * way apply_move() does for a ticket that moves (entering Done asks for sign-off; leaving clears
	 * a waiting or given one). Each change is written to the history.
	 *
	 * @param array<string,mixed> $column  Column row (before the change).
	 * @param bool                $is_done Whether it is a Done column now.
	 * @param int                 $uid     Who changed it.
	 */
	private static function resync_signoff( $column, $is_done, $uid ) {
		global $wpdb;
		$tickets = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, signoff FROM %i WHERE column_id = %s LIMIT 5000', Eh_Feedback_Schema::table( 'tickets' ), $column['id'] ),
			ARRAY_A
		);
		foreach ( (array) $tickets as $t ) {
			$new = null;
			if ( $is_done && ! in_array( $t['signoff'], array( 'pending', 'approved' ), true ) ) {
				$new = 'pending';
			} elseif ( ! $is_done && in_array( $t['signoff'], array( 'pending', 'approved' ), true ) ) {
				$new = '';
			}
			if ( null === $new ) {
				continue;
			}
			Eh_Feedback_Store::update( 'tickets', $t['id'], array( 'signoff' => '' === $new ? null : $new ) );
			self::log( $t['id'], $uid, 'signoff', $t['signoff'], '' === $new ? null : $new );
		}
	}

	/**
	 * POST /columns/<id>/delete. Only an empty column, never New or Ready for review, and never the
	 * last open, In progress or Done one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete_column( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				self::require_team( $uid );
				$column = self::column( $request->get_param( 'id' ) );
				$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE column_id = %s', Eh_Feedback_Schema::table( 'tickets' ), $column['id'] ) );
				if ( $tickets > 0 ) {
					throw new Eh_Feedback_Http_Error( 409, 'column_not_empty' );
				}
				if ( empty( $column['is_done'] ) && 0 === self::open_columns( $column['project_id'], $column['id'] ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'last_open_column' );
				}
				// 0.15.0: New and Ready for review always exist, and at least one In progress and one Done column.
				$stage = self::stage_of( $column );
				if ( 'new' === $stage || 'review' === $stage ) {
					throw new Eh_Feedback_Http_Error( 409, 'fixed_column' );
				}
				if ( 'notes' !== $stage && 0 === self::stage_count( $column['project_id'], $stage, $column['id'] ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'work' === $stage ? 'last_work_column' : 'last_done_column' );
				}
				Eh_Feedback_Store::delete( 'columns', $column['id'] );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /column-moves: { moves: [ { id, position } ] }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_column_moves( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				self::require_team( $uid );
				$data = self::body( $request );
				if ( array_keys( $data ) !== array( 'moves' ) || ! is_array( $data['moves'] ) || array() === $data['moves'] || count( $data['moves'] ) > self::MAX_MOVES ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$plan = array();
				foreach ( array_values( $data['moves'] ) as $move ) {
					if ( ! is_array( $move ) || array() !== array_diff( array_keys( $move ), array( 'id', 'position' ) ) || ! isset( $move['id'], $move['position'] ) || ! self::is_position( $move['position'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					$plan[] = array( self::column( $move['id'] ), (int) round( (float) $move['position'] ) );
				}
				foreach ( $plan as $step ) {
					Eh_Feedback_Store::update( 'columns', $step[0]['id'], array( 'position' => $step[1] ) );
				}
				self::order_stages( self::project()['id'] ); // 0.15.0: a column can only move within its stage.
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
