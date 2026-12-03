<?php
/**
 * Small, safe helpers for reading and writing our own tables.
 *
 * Every write sets `id` (new rows), `created_at` and `updated_at` itself, so no caller can
 * forget the "last changed" time the later sync needs. Table names only come from
 * Eh_Feedback_Schema::table() (a fixed list); values always go through $wpdb placeholders.
 * These helpers do NO permission checks: callers ask Eh_Feedback_Permissions first.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Row helpers.
 */
class Eh_Feedback_Store {

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Last millisecond and counter used by new_id() in this request.
	 *
	 * @var array{0:int,1:int}
	 */
	private static $id_clock = array( 0, 0 );

	/**
	 * A new row ID that sorts in the order rows are written (0.11.0): a UUID version 7 (RFC 9562),
	 * i.e. the time in milliseconds first, then a counter that goes up within the same millisecond
	 * (and carries into the time if it runs out), then random bits. Rows written in the same second
	 * (history lines, comments, notifications) therefore list as "ORDER BY created_at, id" in the
	 * exact order they were made; random v4 IDs gave them a random order. Same shape as before
	 * (36 characters, lowercase hex), so is_uuid() and every route accept it.
	 *
	 * @return string
	 */
	public static function new_id() {
		$ms                 = (int) floor( microtime( true ) * 1000 );
		list( $last, $seq ) = self::$id_clock;
		if ( $ms <= $last ) {
			$ms = $last; // Never go back in time within a request (clock steps, same millisecond).
			++$seq;
			if ( $seq > 0xFFF ) {
				++$ms; // 4096 rows in one millisecond: borrow the next one.
				$seq = 0;
			}
		} else {
			$seq = 0;
		}
		self::$id_clock = array( $ms, $seq );
		$time           = str_pad( dechex( $ms ), 12, '0', STR_PAD_LEFT );
		$rand           = bin2hex( random_bytes( 8 ) );
		$variant        = dechex( 8 | ( hexdec( $rand[0] ) & 3 ) ); // 10xx: the RFC 4122/9562 variant.
		return substr( $time, 0, 8 ) . '-' . substr( $time, 8, 4 ) . '-7' . str_pad( dechex( $seq ), 3, '0', STR_PAD_LEFT )
			. '-' . $variant . substr( $rand, 1, 3 ) . '-' . substr( $rand, 4, 12 );
	}

	/**
	 * Inserts a row. Returns the new row's UUID.
	 *
	 * @param string              $table Table key (Eh_Feedback_Schema::table_keys()).
	 * @param array<string,mixed> $data  Column => value. `id`, `created_at`, `updated_at` are set here.
	 * @return string
	 * @throws RuntimeException If the database refuses the row.
	 */
	public static function insert( $table, array $data ) {
		global $wpdb;
		$now                = self::now();
		$data['id']         = self::new_id();
		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		if ( false === $wpdb->insert( Eh_Feedback_Schema::table( $table ), $data ) ) {
			throw new RuntimeException( 'Could not save the row.' );
		}
		return $data['id'];
	}

	/**
	 * Updates one row by id and refreshes `updated_at`.
	 *
	 * @param string              $table Table key.
	 * @param string              $id    Row UUID.
	 * @param array<string,mixed> $data  Column => value (id/created_at are ignored).
	 * @return bool True if a row was changed.
	 */
	public static function update( $table, $id, array $data ) {
		global $wpdb;
		unset( $data['id'], $data['created_at'] );
		$data['updated_at'] = self::now();
		return (bool) $wpdb->update( Eh_Feedback_Schema::table( $table ), $data, array( 'id' => (string) $id ) );
	}

	/**
	 * One row by id, or null.
	 *
	 * @param string $table Table key.
	 * @param string $id    Row UUID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $table, $id ) {
		global $wpdb;
		if ( ! self::is_uuid( $id ) ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', Eh_Feedback_Schema::table( $table ), $id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Deletes one row by id.
	 *
	 * @param string $table Table key.
	 * @param string $id    Row UUID.
	 * @return bool
	 */
	public static function delete( $table, $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( Eh_Feedback_Schema::table( $table ), array( 'id' => (string) $id ) );
	}

	/**
	 * Shape check for a UUID (any version, lowercase or uppercase hex).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}

	/**
	 * The site's project (the MVP has one). Null only if the tables are missing.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function default_project() {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at ASC, id ASC LIMIT 1', Eh_Feedback_Schema::table( 'projects' ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Creates a ticket with the next number of its project, and the project's default type and
	 * first open column unless given. No checks of the content here: intake (W2) validates first.
	 *
	 * @param array<string,mixed> $data Ticket columns; `project_id` defaults to the site's project.
	 * @return string New ticket UUID.
	 * @throws RuntimeException If the project or its board is missing.
	 */
	public static function create_ticket( array $data ) {
		global $wpdb;
		if ( empty( $data['project_id'] ) ) {
			$project = self::default_project();
			if ( null === $project ) {
				throw new RuntimeException( 'No project.' );
			}
			$data['project_id'] = $project['id'];
		}
		$project_id = (string) $data['project_id'];

		if ( empty( $data['type_id'] ) ) {
			$data['type_id'] = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE project_id = %s ORDER BY is_default DESC, position ASC LIMIT 1',
					Eh_Feedback_Schema::table( 'ticket_types' ),
					$project_id
				)
			);
		}
		if ( empty( $data['column_id'] ) ) {
			$data['column_id'] = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE project_id = %s AND is_done = 0 ORDER BY position ASC LIMIT 1',
					Eh_Feedback_Schema::table( 'columns' ),
					$project_id
				)
			);
		}
		if ( empty( $data['type_id'] ) || empty( $data['column_id'] ) ) {
			throw new RuntimeException( 'The board has no ticket type or open column.' );
		}
		// longtext columns have no default in MySQL strict mode.
		foreach ( array( 'body', 'page_url', 'element_selector', 'content_before', 'content_after' ) as $text ) {
			if ( ! isset( $data[ $text ] ) ) {
				$data[ $text ] = '';
			}
		}
		$json_defaults = array(
			'custom_fields'  => '{}',
			'console_errors' => '[]',
		);
		foreach ( $json_defaults as $json => $empty ) {
			if ( ! isset( $data[ $json ] ) ) {
				$data[ $json ] = $empty;
			}
		}
		// Number + insert. The UNIQUE KEY (project_id, number) is the real guarantee: if two
		// tickets ever end up with the same number, the second insert fails and is retried with
		// a fresh number (the counter is first moved past the highest number in use).
		for ( $attempt = 0; $attempt < self::NUMBER_ATTEMPTS; $attempt++ ) {
			$data['number'] = self::next_number( $project_id );
			$now            = self::now();
			$row            = array_merge(
				$data,
				array(
					'id'         => self::new_id(),
					'created_at' => $now,
					'updated_at' => $now,
				)
			);
			$suppress = $wpdb->suppress_errors( true );
			$ok       = $wpdb->insert( Eh_Feedback_Schema::table( 'tickets' ), $row );
			$wpdb->suppress_errors( $suppress );
			if ( false !== $ok ) {
				return $row['id'];
			}
			if ( false === stripos( (string) $wpdb->last_error, 'Duplicate' ) ) {
				throw new RuntimeException( 'Could not save the ticket.' );
			}
			self::repair_counter( $project_id );
		}
		throw new RuntimeException( 'Could not find a free ticket number.' );
	}

	/** How often create_ticket() tries a new number after a clash. */
	const NUMBER_ATTEMPTS = 5;

	/**
	 * Reserves the project's next ticket number (always 1 or more).
	 *
	 * The UPDATE is atomic and goes to the primary database. The read that follows uses
	 * FOR UPDATE and targets the table just written, which replica plugins (HyperDB, LudicrousDB)
	 * also send to the primary. No LAST_INSERT_ID(): it can be answered by a replica as 0.
	 *
	 * @param string $project_id Project UUID.
	 * @return int
	 * @throws RuntimeException If the project does not exist.
	 */
	private static function next_number( $project_id ) {
		global $wpdb;
		$table   = Eh_Feedback_Schema::table( 'projects' );
		$changed = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET next_ticket_number = GREATEST(next_ticket_number, 1) + 1 WHERE id = %s', $table, $project_id )
		);
		if ( 1 !== $changed ) {
			throw new RuntimeException( 'No project.' );
		}
		$number = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT next_ticket_number - 1 FROM %i WHERE id = %s FOR UPDATE', $table, $project_id )
		);
		if ( $number < 1 ) {
			throw new RuntimeException( 'Could not read the ticket number.' );
		}
		return $number;
	}

	/**
	 * Moves the project's counter past the highest ticket number in use (after a clash, or if
	 * the counter was set back by hand or a restore).
	 *
	 * @param string $project_id Project UUID.
	 */
	public static function repair_counter( $project_id ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET next_ticket_number = GREATEST(next_ticket_number, 1, (SELECT COALESCE(MAX(t.number), 0) + 1 FROM %i t WHERE t.project_id = %s)) WHERE id = %s',
				Eh_Feedback_Schema::table( 'projects' ),
				Eh_Feedback_Schema::table( 'tickets' ),
				$project_id,
				$project_id
			)
		);
	}
}
