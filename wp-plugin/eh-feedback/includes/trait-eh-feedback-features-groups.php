<?php
/**
 * Dashboard routes for column groups: add, rename, delete, reorder, put a column in a group, fold.
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for column groups: add, rename, delete, reorder, put a column in a group, fold.
 */
trait Eh_Feedback_Features_Groups {
	/**
	 * Name of a group from a request.
	 *
	 * @param mixed $value Value.
	 * @return string
	 * @throws Eh_Feedback_Http_Error 400.
	 */
	private static function group_name( $value ) {
		$name = Eh_Feedback_Board::clean_text( $value, 80 );
		if ( '' === $name ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_name' );
		}
		return $name;
	}

	/**
	 * POST /groups/create: { name, position }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_create_group( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array() !== array_diff( array_keys( $data ), array( 'name', 'position' ) ) || ! isset( $data['name'], $data['position'] ) || ! Eh_Feedback_Board::is_position( $data['position'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$name    = self::group_name( $data['name'] );
				$project = Eh_Feedback_Board::project();
				$count   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE project_id = %s', Eh_Feedback_Schema::table( 'column_groups' ), $project['id'] ) );
				if ( $count >= self::MAX_GROUPS ) {
					throw new Eh_Feedback_Http_Error( 409, 'too_many_groups' );
				}
				$id = Eh_Feedback_Store::insert(
					'column_groups',
					array(
						'project_id' => $project['id'],
						'name'       => $name,
						'position'   => (int) round( (float) $data['position'] ),
					)
				);
				return array( self::group_shape( Eh_Feedback_Store::get( 'column_groups', $id ) ), 201 );
			}
		);
	}

	/**
	 * POST /groups/<id>/update: { name }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_update_group( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'name' ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$group = self::group( $request->get_param( 'id' ) );
				Eh_Feedback_Store::update( 'column_groups', $group['id'], array( 'name' => self::group_name( $data['name'] ) ) );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /groups/<id>/delete. Its columns are kept, just not grouped any more.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete_group( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				Eh_Feedback_Board::require_team( $uid );
				$group = self::group( $request->get_param( 'id' ) );
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET group_id = NULL, updated_at = %s WHERE group_id = %s', Eh_Feedback_Schema::table( 'columns' ), Eh_Feedback_Store::now(), $group['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
				$wpdb->delete( Eh_Feedback_Schema::table( 'column_group_prefs' ), array( 'group_id' => $group['id'] ) );
				Eh_Feedback_Store::delete( 'column_groups', $group['id'] );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /group-moves: { moves: [ { id, position } ] }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_group_moves( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'moves' ) || ! is_array( $data['moves'] ) || array() === $data['moves'] || count( $data['moves'] ) > Eh_Feedback_Board::MAX_MOVES ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$plan = array();
				foreach ( array_values( $data['moves'] ) as $move ) {
					if ( ! is_array( $move ) || array() !== array_diff( array_keys( $move ), array( 'id', 'position' ) ) || ! isset( $move['id'], $move['position'] ) || ! Eh_Feedback_Board::is_position( $move['position'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					$plan[] = array( self::group( $move['id'] ), (int) round( (float) $move['position'] ) );
				}
				foreach ( $plan as $step ) {
					Eh_Feedback_Store::update( 'column_groups', $step[0]['id'], array( 'position' => $step[1] ) );
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /columns/<id>/group: { group_id: uuid|null }. Team only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_column_group( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'group_id' ) || ( null !== $data['group_id'] && ! is_string( $data['group_id'] ) ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$column = Eh_Feedback_Board::column( $request->get_param( 'id' ) );
				$gid    = null === $data['group_id'] ? null : self::group( $data['group_id'] )['id'];
				if ( null !== $gid && 'work' !== Eh_Feedback_Board::stage_of( $column ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'fixed_column' ); // 0.15.0: groups live inside In progress only.
				}
				Eh_Feedback_Store::update( 'columns', $column['id'], array( 'group_id' => $gid ) );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /groups/<id>/pref: { collapsed: bool }. Your own folded state, and "I just looked".
	 * Allowed for clients too; it only ever touches the caller's own row.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_group_pref( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'collapsed' ) || ! is_bool( $data['collapsed'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$group = self::group( $request->get_param( 'id' ) );
				self::upsert_own( 'column_group_prefs', 'group_id', $uid, $group['id'], array( 'collapsed' => $data['collapsed'] ? 1 : 0 ) );
				return array( array( 'ok' => true ), 200 );
			},
			false
		);
	}
}
