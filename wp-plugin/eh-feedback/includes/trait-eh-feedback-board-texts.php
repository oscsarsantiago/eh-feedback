<?php
/**
 * Dashboard routes for text: edit a ticket's text and title, add, edit, reply to, split and delete comments.
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for text: edit a ticket's text and title, add, edit, reply to, split and delete comments.
 */
trait Eh_Feedback_Board_Texts {
	/**
	 * The new text of an edit: the request must be { body, format } and, since 0.13.0, may add
	 * `attachments` (IDs of the editor's own pending files to add).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $max     Longest allowed.
	 * @return array{0:string,1:string,2:string[]} Text, format and attachment IDs.
	 * @throws Eh_Feedback_Http_Error 400 for anything else.
	 */
	private static function edited_text( $request, $max ) {
		$data = self::body( $request );
		if ( ! isset( $data['body'] ) || array() !== array_diff( array_keys( $data ), array( 'body', 'format', 'attachments' ) ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
		}
		$text = self::clean_text( $data['body'], $max );
		if ( '' === $text ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_body' );
		}
		return array( $text, self::format_from( $data ), Eh_Feedback_Attachments::ids_from( $data ) );
	}

	/**
	 * POST /tickets/<id>/text: edit the ticket's text. The team, or the client who reported it
	 * (Eh_Feedback_Permissions::can_edit_ticket_text). The old and new text go into the history,
	 * so nothing is lost silently.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_edit_ticket_text( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket = self::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket_text( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				list( $text, $format, $files ) = self::edited_text( $request, self::MAX_TICKET_CHARS );
				Eh_Feedback_Attachments::check_claim( $files, $uid, $ticket );
				$old_format = self::format_of( $ticket );
				if ( $text !== (string) $ticket['body'] || $format !== $old_format ) {
					$saved = Eh_Feedback_Store::update(
						'tickets',
						$ticket['id'],
						array(
							'body'        => $text,
							'body_format' => $format,
							'edited_at'   => Eh_Feedback_Store::now(),
						)
					);
					if ( ! $saved ) {
						throw new RuntimeException( 'Could not save the ticket.' );
					}
					self::log(
						$ticket['id'],
						$uid,
						'text_edit',
						wp_json_encode(
							array(
								'text'   => (string) $ticket['body'],
								'format' => $old_format,
							)
						),
						wp_json_encode(
							array(
								'text'   => $text,
								'format' => $format,
							)
						)
					);
				}
				Eh_Feedback_Attachments::claim( $files, $uid, $ticket );
				return array( self::detail( (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] ), $uid ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/comments/<cid>/update: edit a comment's text (not who can see it, and no
	 * new mentions). Its author, or an owner (Eh_Feedback_Permissions::can_edit_comment_text). A
	 * comment you cannot see answers 404, like one that does not exist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_edit_comment( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket  = self::visible_ticket( $uid, $request );
				$comment = Eh_Feedback_Store::get( 'comments', strtolower( (string) $request->get_param( 'cid' ) ) );
				if ( ! Eh_Feedback_Permissions::can_view_comment( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 404, 'not_found' );
				}
				if ( ! Eh_Feedback_Permissions::can_edit_comment_text( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				list( $text, $format, $files ) = self::edited_text( $request, self::MAX_COMMENT_CHARS );
				Eh_Feedback_Attachments::check_claim( $files, $uid, $ticket );
				$old_format = self::format_of( $comment );
				if ( $text !== (string) $comment['body'] || $format !== $old_format ) {
					$saved = Eh_Feedback_Store::update(
						'comments',
						$comment['id'],
						array(
							'body'        => $text,
							'body_format' => $format,
							'edited_at'   => Eh_Feedback_Store::now(),
						)
					);
					if ( ! $saved ) {
						throw new RuntimeException( 'Could not save the comment.' );
					}
					$side = static function ( $t, $f ) use ( $comment ) {
						return wp_json_encode(
							array(
								'comment' => $comment['id'],
								'text'    => $t,
								'format'  => $f,
							)
						);
					};
					self::log( $ticket['id'], $uid, 'comment_edit', $side( (string) $comment['body'], $old_format ), $side( $text, $format ) );
					Eh_Feedback_Store::update( 'tickets', $ticket['id'], array() ); // Touch "last changed" for the later sync.
				}
				Eh_Feedback_Attachments::claim( $files, $uid, $ticket, (string) $comment['id'] );
				return array( self::comment_shape( (array) Eh_Feedback_Store::get( 'comments', $comment['id'] ), $uid, $ticket ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/comments/<cid>/delete: removes a comment for good, with its files, its
	 * mentions and the old versions of its text in the history (0.13.3). The people who may edit
	 * it (Eh_Feedback_Permissions::can_delete_comment); step markers stay. A comment you cannot
	 * see answers 404, like one that does not exist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete_comment( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket  = self::visible_ticket( $uid, $request );
				$comment = Eh_Feedback_Store::get( 'comments', strtolower( (string) $request->get_param( 'cid' ) ) );
				if ( ! Eh_Feedback_Permissions::can_view_comment( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 404, 'not_found' );
				}
				if ( ! Eh_Feedback_Permissions::can_delete_comment( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$cid = (string) $comment['id'];
				if ( ! Eh_Feedback_Store::delete( 'comments', $cid ) ) {
					throw new RuntimeException( 'Could not delete the comment.' );
				}
				$wpdb->delete( Eh_Feedback_Schema::table( 'mentions' ), array( 'comment_id' => $cid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables.
				// The old versions of its text go too: deleted means gone.
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables.
					$wpdb->prepare(
						'DELETE FROM %i WHERE ticket_id = %s AND action = %s AND to_value LIKE %s',
						Eh_Feedback_Schema::table( 'activity' ),
						$ticket['id'],
						'comment_edit',
						'%' . $wpdb->esc_like( '"comment":"' . $cid . '"' ) . '%'
					)
				);
				Eh_Feedback_Attachments::delete_for_comment( $cid );
				self::log( $ticket['id'], $uid, 'comment_delete', Eh_Feedback_Permissions::VIS_CLIENT === $comment['visibility'] ? Eh_Feedback_Permissions::VIS_CLIENT : Eh_Feedback_Permissions::VIS_MEMBERS, null );
				Eh_Feedback_Store::update( 'tickets', $ticket['id'], array() ); // Touch "last changed" for the later sync.
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/title: edit the title, the same people as the text. Plain text, one line,
	 * at most 200 characters; empty is allowed (the board then shows the first line of the text).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_edit_title( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket = self::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket_text( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$data = self::body( $request );
				if ( ! array_key_exists( 'title', $data ) || array( 'title' ) !== array_keys( $data ) || ! is_string( $data['title'] ) || 1 !== preg_match( '//u', $data['title'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$title = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( Eh_Feedback_Intake::CONTROL_CHARS, '', $data['title'] ) ) );
				if ( mb_strlen( $title ) > self::MAX_TITLE_CHARS ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_title' );
				}
				if ( $title !== (string) $ticket['title'] ) {
					$saved = Eh_Feedback_Store::update(
						'tickets',
						$ticket['id'],
						array(
							'title'     => $title,
							'edited_at' => Eh_Feedback_Store::now(),
						)
					);
					if ( ! $saved ) {
						throw new RuntimeException( 'Could not save the ticket.' );
					}
					self::log(
						$ticket['id'],
						$uid,
						'title_edit',
						wp_json_encode(
							array(
								'text'   => (string) $ticket['title'],
								'format' => 'text',
							)
						),
						wp_json_encode(
							array(
								'text'   => $title,
								'format' => 'text',
							)
						)
					);
				}
				return array( self::detail( (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] ), $uid ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/comments/<cid>/split: "this is a new request". Makes a new ticket in the
	 * first open column with the comment's text, the same page, and the person who clicked as the
	 * reporter. Its visibility is never wider than the old ticket's or the comment's (a team-only
	 * comment makes a team-only ticket). Both tickets are linked (split_from, history), and the old
	 * thread gets a note pointing to the new ticket, as visible as the new ticket itself.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_split_comment( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket  = self::visible_ticket( $uid, $request );
				$comment = Eh_Feedback_Store::get( 'comments', strtolower( (string) $request->get_param( 'cid' ) ) );
				if ( ! Eh_Feedback_Permissions::can_view_comment( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 404, 'not_found' );
				}
				if ( ! Eh_Feedback_Permissions::can_split_comment( $uid, $comment, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$data = self::body( $request );
				if ( array() !== $data ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$members    = Eh_Feedback_Permissions::VIS_MEMBERS;
				$visibility = ( $members === $ticket['visibility'] || $members === $comment['visibility'] ) ? $members : Eh_Feedback_Permissions::VIS_CLIENT;
				$new_id     = Eh_Feedback_Store::create_ticket(
					array(
						'project_id'  => $ticket['project_id'],
						'title'       => '',
						'body'        => (string) $comment['body'],
						'body_format' => self::format_of( $comment ),
						'reporter_id' => (int) $uid,
						'visibility'  => $visibility,
						'page_url'    => (string) $ticket['page_url'],
						'split_from'  => $ticket['id'],
					)
				);
				$new = Eh_Feedback_Store::get( 'tickets', $new_id );
				if ( null === $new ) {
					throw new RuntimeException( 'Could not save the ticket.' );
				}
				// 0.13.0: the comment's files go along (copies), and its pictures point at the copies.
				$body = Eh_Feedback_Attachments::copy_to_ticket( (string) $comment['id'], $new_id, $uid, (string) $new['body'] );
				if ( $body !== (string) $new['body'] ) {
					Eh_Feedback_Store::update( 'tickets', $new_id, array( 'body' => $body ) );
					$new = (array) Eh_Feedback_Store::get( 'tickets', $new_id );
				}
				$code     = Eh_Feedback_Links::ticket_code( $new );
				$old_code = Eh_Feedback_Links::ticket_code( $ticket );
				self::log( $new_id, $uid, 'created', null, null );
				self::log(
					$new_id,
					$uid,
					'split_from',
					null,
					wp_json_encode(
						array(
							'ticket' => $ticket['id'],
							'code'   => $old_code,
						)
					)
				);
				self::log(
					$ticket['id'],
					$uid,
					'split_into',
					null,
					wp_json_encode(
						array(
							'ticket' => $new_id,
							'code'   => $code,
						)
					)
				);
				// The note in the old thread: as visible as the new ticket (never names a team-only
				// ticket to a client). Plain words plus the short link, written in the board's format.
				$link = Eh_Feedback_Links::ticket_link( $new );
				$note = '' !== $link && '' !== $code
					? 'Split into [' . $code . '](' . str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $link ) . '): a new ticket for this request.'
					: 'Split into a new ticket.';
				Eh_Feedback_Store::insert(
					'comments',
					array(
						'ticket_id'   => $ticket['id'],
						'author_id'   => (int) $uid,
						'body'        => $note,
						'body_format' => 'md',
						'visibility'  => $visibility,
						// 0.14.1: the note is a reply to the comment that was split (its thread). Safe:
						// the note is never more visible than that comment (see $visibility above).
						'parent_id'   => self::reply_thread( $comment ),
					)
				);
				Eh_Feedback_Store::update( 'tickets', $ticket['id'], array() ); // Touch "last changed" for the later sync.
				if ( ! Eh_Feedback_Permissions::is_team( $uid ) ) {
					Eh_Feedback_Features::notify_new_ticket( $new, $uid ); // A client's new request: tell the team, as for the widget.
				}
				return array( self::detail( $new, $uid ), 201 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/comments/add: { body, visibility, mentions?, parent_id? }. Team: either visibility.
	 * Client: only "client" (everyone who can see the ticket). Plain text.
	 *
	 * 0.14.0 replies: `parent_id` is a comment on the same ticket that this person can see (else
	 * 400 invalid_parent, the same answer for a comment that is missing, on another ticket, a step
	 * marker or team-only for a client). A reply to a reply hangs under the same top comment (one
	 * level deep). A reply is never more visible than its parent: under a team-only comment it is
	 * team-only, whatever was asked for.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_add_comment( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$data = self::body( $request );
				if ( array() !== array_diff( array_keys( $data ), array( 'body', 'visibility', 'mentions', 'format', 'attachments', 'parent_id' ) ) || ! isset( $data['body'], $data['visibility'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$ticket = self::visible_ticket( $uid, $request );
				$parent = self::reply_parent( $uid, $ticket, isset( $data['parent_id'] ) ? $data['parent_id'] : null );
				$text   = self::clean_text( $data['body'], self::MAX_COMMENT_CHARS );
				$files  = Eh_Feedback_Attachments::ids_from( $data );
				// 0.13.0: a comment may be just files (no words), but never nothing at all.
				$no_words = is_string( $data['body'] ) && '' === trim( $data['body'] ) && array() !== $files;
				if ( '' === $text && ! $no_words ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_body' );
				}
				if ( ! is_string( $data['visibility'] ) || ! Eh_Feedback_Permissions::can_post_comment( $uid, $ticket, $data['visibility'] ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$visibility = null === $parent ? $data['visibility'] : Eh_Feedback_Permissions::reply_visibility( $parent, $data['visibility'] );
				$format     = self::format_from( $data );
				$mentioned  = Eh_Feedback_Features::check_mentions( $uid, $ticket, $visibility, isset( $data['mentions'] ) ? $data['mentions'] : array() );
				Eh_Feedback_Attachments::check_claim( $files, $uid, $ticket );
				$id        = Eh_Feedback_Store::insert(
					'comments',
					array(
						'ticket_id'   => $ticket['id'],
						'parent_id'   => null === $parent ? '' : self::reply_thread( $parent ),
						'author_id'   => (int) $uid,
						'body'        => $text,
						'body_format' => $format,
						'visibility'  => $visibility,
					)
				);
				$row = Eh_Feedback_Store::get( 'comments', $id );
				if ( null === $row ) {
					throw new RuntimeException( 'Could not save the comment.' );
				}
				try {
					// 0.13.0: the files become the comment's (and as private as it is).
					Eh_Feedback_Attachments::claim( $files, $uid, $ticket, $id );
					Eh_Feedback_Features::save_mentions( $row, $ticket, $mentioned, $uid );
				} catch ( RuntimeException | Eh_Feedback_Http_Error $e ) {
					// All or nothing, like the hosted version: the mentions saved before the failure go too
					// (W6: they were left behind, pointing at a comment that no longer exists). The files
					// go back to waiting, so the same comment can be posted again.
					global $wpdb;
					$wpdb->delete( Eh_Feedback_Schema::table( 'mentions' ), array( 'comment_id' => $id ) );
					Eh_Feedback_Attachments::unclaim_comment( $id );
					Eh_Feedback_Store::delete( 'comments', $id );
					throw $e;
				}
				Eh_Feedback_Store::update( 'tickets', $ticket['id'], array() ); // Touch "last changed" for the later sync.
				return array( self::comment_shape( $row, $uid, $ticket ), 201 );
			}
		);
	}

	/**
	 * The comment a new reply answers (0.14.0), or null for an ordinary comment. The caller stores
	 * the top comment's ID (`reply_thread()`), so threads stay one level deep.
	 *
	 * @param int                 $uid    Poster.
	 * @param array<string,mixed> $ticket The ticket.
	 * @param mixed               $raw    `parent_id` from the request (null or '' = not a reply).
	 * @return array<string,mixed>|null
	 * @throws Eh_Feedback_Http_Error 400 invalid_parent: missing, other ticket, a step marker, or not visible to this person.
	 */
	private static function reply_parent( $uid, $ticket, $raw ) {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		$parent = is_string( $raw ) ? Eh_Feedback_Store::get( 'comments', strtolower( $raw ) ) : null;
		// The same answer whatever the reason, so a client learns nothing about team-only comments.
		if ( ! Eh_Feedback_Permissions::can_reply_to( $uid, $parent, $ticket ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_parent' );
		}
		return $parent;
	}

	/**
	 * The thread a reply joins: the answered comment's own top comment when that is a reply too
	 * (even if the top was deleted since; it then shows as "deleted comment"), else the comment.
	 *
	 * @param array<string,mixed> $parent_comment The comment being replied to.
	 * @return string
	 */
	private static function reply_thread( $parent_comment ) {
		$top = isset( $parent_comment['parent_id'] ) ? (string) $parent_comment['parent_id'] : '';
		return '' !== $top ? $top : (string) $parent_comment['id'];
	}
}
