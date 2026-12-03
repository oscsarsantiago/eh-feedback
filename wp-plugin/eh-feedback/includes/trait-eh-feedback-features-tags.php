<?php
/**
 * Dashboard routes for tags: add, rename, delete, and put on or take off a ticket.
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for tags: add, rename, delete, and put on or take off a ticket.
 */
trait Eh_Feedback_Features_Tags {
	/**
	 * Name of a tag from a request.
	 *
	 * @param mixed $value Value.
	 * @return string
	 * @throws Eh_Feedback_Http_Error 400.
	 */
	private static function tag_name( $value ) {
		$name = Eh_Feedback_Board::clean_text( $value, 40 );
		if ( '' === $name ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_name' );
		}
		return $name;
	}

	/**
	 * POST /tags/create: { name }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_create_tag( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'name' ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$name = self::tag_name( $data['name'] );
				if ( count( self::all_tags() ) >= self::MAX_TAGS ) {
					throw new Eh_Feedback_Http_Error( 409, 'too_many_tags' );
				}
				if ( self::tag_name_taken( $name ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'tag_exists' );
				}
				$id = Eh_Feedback_Store::insert(
					'tags',
					array(
						'project_id' => Eh_Feedback_Board::project()['id'],
						'name'       => $name,
					)
				);
				return array( self::tag_shape( Eh_Feedback_Store::get( 'tags', $id ) ), 201 );
			}
		);
	}

	/**
	 * POST /tags/<id>/update: { name }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_update_tag( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				Eh_Feedback_Board::require_team( $uid );
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'name' ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$tag  = self::tag( $request->get_param( 'id' ) );
				$name = self::tag_name( $data['name'] );
				if ( self::tag_name_taken( $name, $tag['id'] ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'tag_exists' );
				}
				Eh_Feedback_Store::update( 'tags', $tag['id'], array( 'name' => $name ) );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /tags/<id>/delete. Removes it from every ticket (each ticket's history says so).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete_tag( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				Eh_Feedback_Board::require_team( $uid );
				$tag     = self::tag( $request->get_param( 'id' ) );
				$tickets = $wpdb->get_col( $wpdb->prepare( 'SELECT ticket_id FROM %i WHERE tag_id = %s LIMIT 5000', Eh_Feedback_Schema::table( 'ticket_tags' ), $tag['id'] ) );
				foreach ( (array) $tickets as $ticket_id ) {
					Eh_Feedback_Board::log( (string) $ticket_id, $uid, 'tag_removed', $tag['name'], null );
				}
				$wpdb->delete( Eh_Feedback_Schema::table( 'ticket_tags' ), array( 'tag_id' => $tag['id'] ) );
				Eh_Feedback_Store::delete( 'tags', $tag['id'] );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * Body of a tag-a-ticket request: the tag.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed> The tag row.
	 * @throws Eh_Feedback_Http_Error 400 / 404.
	 */
	private static function tag_from_body( $request ) {
		$data = Eh_Feedback_Board::body( $request );
		if ( array_keys( $data ) !== array( 'tag_id' ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
		}
		return self::tag( $data['tag_id'] );
	}

	/**
	 * POST /tickets/<id>/tags/add: { tag_id }. Team only. Adding twice is fine.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_add_ticket_tag( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$tag    = self::tag_from_body( $request );
				$exists = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s AND tag_id = %s', Eh_Feedback_Schema::table( 'ticket_tags' ), $ticket['id'], $tag['id'] ) );
				if ( 0 === $exists ) {
					$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'ticket_tags' ), $ticket['id'] ) );
					if ( $count >= self::MAX_TAGS_PER_TICKET ) {
						throw new Eh_Feedback_Http_Error( 409, 'too_many_tags' );
					}
					Eh_Feedback_Store::insert(
						'ticket_tags',
						array(
							'ticket_id' => $ticket['id'],
							'tag_id'    => $tag['id'],
						)
					);
					Eh_Feedback_Board::log( $ticket['id'], $uid, 'tag_added', null, $tag['name'] );
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/tags/remove: { tag_id }. Team only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_remove_ticket_tag( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$tag     = self::tag_from_body( $request );
				$removed = $wpdb->delete(
					Eh_Feedback_Schema::table( 'ticket_tags' ),
					array(
						'ticket_id' => $ticket['id'],
						'tag_id'    => $tag['id'],
					)
				);
				if ( $removed ) {
					Eh_Feedback_Board::log( $ticket['id'], $uid, 'tag_removed', $tag['name'], null );
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
