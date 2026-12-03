<?php
/**
 * Strict check of a ticket sent by the widget. Everything here is untrusted.
 *
 * A port of the hosted Worker's checks (worker/src/validate.ts + ticket-types.ts), same field names,
 * limits and error codes (docs/widget-api.md). Unknown fields are rejected, every string has a length
 * limit, every number a range. WordPress additions: `form_token` and `hp` (the guest spam checks, see
 * Eh_Feedback_Guard) and PNG screenshots.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ticket validation.
 */
class Eh_Feedback_Intake {

	const MAX_JSON_BYTES          = 262144;   // 256 KB, as hosted.
	const MAX_CONSOLE_ENTRIES     = 50;
	const MAX_CONSOLE_JSON_BYTES  = 49152;    // 48 KB.
	const MAX_CUSTOM_JSON_BYTES   = 24576;    // 24 KB.
	const MAX_CUSTOM_FIELDS       = 30;
	const DEFAULT_FIELD_MAX       = 2000;
	const HARD_FIELD_MAX          = 5000;
	const MAX_SCHEMA_FIELDS       = 20;
	const COORD                   = 10000000;
	const KEY_PATTERN             = '/^[a-z][a-z0-9_]{0,31}$/';
	const EMAIL_PATTERN           = '/^[^@\s]{1,64}@[^@\s.]+(\.[^@\s.]+)+$/u';
	const CONTROL_CHARS           = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

	/**
	 * Ticket type keys (same five as hosted).
	 *
	 * @return string[]
	 */
	public static function type_keys() {
		return array( 'general', 'bug', 'content_change', 'design_tweak', 'question' );
	}

	/**
	 * Capture results the widget may report.
	 *
	 * @return string[]
	 */
	public static function capture_statuses() {
		return array( 'ok', 'failed', 'timed_out', 'manual_screen_share', 'skipped' );
	}

	/**
	 * Refuse with 400 invalid_<field>.
	 *
	 * @param string $field Field path.
	 * @throws Eh_Feedback_Http_Error Always.
	 */
	private static function bad( $field ) {
		throw new Eh_Feedback_Http_Error( 400, 'invalid_' . $field ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed error code, never shown as HTML.
	}

	/**
	 * Decodes the raw JSON body: valid UTF-8 JSON whose top level is an object.
	 * Objects stay objects (stdClass) so {} and [] can be told apart.
	 *
	 * @param string $body Raw body.
	 * @return stdClass
	 * @throws Eh_Feedback_Http_Error On bad JSON or a body that is too big.
	 */
	public static function decode( $body ) {
		if ( ! is_string( $body ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_json' );
		}
		if ( strlen( $body ) > self::MAX_JSON_BYTES ) {
			throw new Eh_Feedback_Http_Error( 413, 'too_large' );
		}
		$data = json_decode( $body, false, 32 );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_json' );
		}
		if ( ! $data instanceof stdClass ) {
			self::bad( 'ticket' );
		}
		return $data;
	}

	/**
	 * An object with only the allowed keys, as an array.
	 *
	 * @param mixed    $v       Value.
	 * @param string   $field   Field path.
	 * @param string[] $allowed Allowed keys.
	 * @return array<string,mixed>
	 */
	private static function obj( $v, $field, array $allowed ) {
		if ( ! $v instanceof stdClass ) {
			self::bad( $field );
		}
		$arr = get_object_vars( $v );
		foreach ( array_keys( $arr ) as $k ) {
			if ( ! in_array( (string) $k, $allowed, true ) ) {
				self::bad( $field . '.' . $k );
			}
		}
		return $arr;
	}

	/**
	 * A value from an array, null if missing.
	 *
	 * @param array<string,mixed> $arr Array.
	 * @param string              $key Key.
	 * @return mixed
	 */
	private static function pick( array $arr, $key ) {
		return array_key_exists( $key, $arr ) ? $arr[ $key ] : null;
	}

	/**
	 * A string within limits, without control characters other than tab/newline. Null if missing.
	 *
	 * @param mixed  $v        Value.
	 * @param string $field    Field path.
	 * @param int    $max      Longest allowed (characters).
	 * @param bool   $required Must be present.
	 * @return string|null
	 */
	private static function str( $v, $field, $max, $required = false ) {
		if ( null === $v ) {
			if ( $required ) {
				self::bad( $field );
			}
			return null;
		}
		if ( ! is_string( $v ) || mb_strlen( $v, 'UTF-8' ) > $max || preg_match( self::CONTROL_CHARS, $v ) ) {
			self::bad( $field );
		}
		return $v;
	}

	/**
	 * A finite number within a range (whole if $int). Null if missing.
	 *
	 * @param mixed  $v     Value.
	 * @param string $field Field path.
	 * @param float  $min   Smallest.
	 * @param float  $max   Largest.
	 * @param bool   $whole Must be a whole number.
	 * @return int|float|null
	 */
	private static function num( $v, $field, $min, $max, $whole = false ) {
		if ( null === $v ) {
			return null;
		}
		if ( ( ! is_int( $v ) && ! is_float( $v ) ) || ( is_float( $v ) && ! is_finite( $v ) ) || $v < $min || $v > $max ) {
			self::bad( $field );
		}
		if ( $whole ) {
			if ( is_float( $v ) && floor( $v ) !== $v ) {
				self::bad( $field );
			}
			return (int) $v;
		}
		return $v;
	}

	/**
	 * One of a list of strings. Null if missing.
	 *
	 * @param mixed    $v      Value.
	 * @param string   $field  Field path.
	 * @param string[] $values Allowed values.
	 * @return string|null
	 */
	private static function one_of( $v, $field, array $values ) {
		if ( null === $v ) {
			return null;
		}
		if ( ! is_string( $v ) || ! in_array( $v, $values, true ) ) {
			self::bad( $field );
		}
		return $v;
	}

	/**
	 * Size of a value as JSON, in bytes.
	 *
	 * @param mixed $v Value.
	 * @return int
	 */
	private static function json_bytes( $v ) {
		return strlen( (string) wp_json_encode( $v ) );
	}

	/**
	 * Origin (scheme://host[:port]) of an address, lower case, default ports left out. '' if none.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function origin_of( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		$port = isset( $p['port'] ) ? (int) $p['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		return $scheme . '://' . strtolower( $p['host'] ) . ( $port ? ':' . $port : '' );
	}

	/**
	 * The console errors list, scrubbed, newest kept if too big.
	 *
	 * @param mixed $v Value.
	 * @return array<int,array<string,mixed>>
	 */
	private static function console_errors( $v ) {
		if ( null === $v ) {
			return array();
		}
		if ( ! is_array( $v ) || count( $v ) > self::MAX_CONSOLE_ENTRIES ) {
			self::bad( 'console_errors' );
		}
		$out = array();
		foreach ( $v as $e ) {
			$o     = self::obj( $e, 'console_errors', array( 'message', 'source', 'line', 'col', 'at' ) );
			$entry = array( 'message' => Eh_Feedback_Scrub::text( (string) self::str( self::pick( $o, 'message' ), 'console_errors.message', 2000, true ) ) );
			$src   = self::str( self::pick( $o, 'source' ), 'console_errors.source', 2048 );
			if ( null !== $src ) {
				$entry['source'] = Eh_Feedback_Scrub::url( $src );
			}
			foreach ( array( 'line', 'col' ) as $k ) {
				$n = self::num( self::pick( $o, $k ), 'console_errors.' . $k, 0, 10000000, true );
				if ( null !== $n ) {
					$entry[ $k ] = $n;
				}
			}
			$at = self::str( self::pick( $o, 'at' ), 'console_errors.at', 40 );
			if ( null !== $at ) {
				if ( false === strtotime( $at ) ) {
					self::bad( 'console_errors.at' );
				}
				$entry['at'] = $at;
			}
			$out[] = $entry;
		}
		while ( ! empty( $out ) && self::json_bytes( $out ) > self::MAX_CONSOLE_JSON_BYTES ) {
			array_shift( $out );
		}
		return $out;
	}

	/**
	 * Checks a decoded ticket. Returns clean values; throws on anything not allowed.
	 *
	 * @param stdClass $raw    Decoded JSON body.
	 * @param string   $origin The request's origin (already checked to be this site).
	 * @param string   $home   The site's home address (pages must be under it).
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error On anything not allowed.
	 */
	public static function validate( $raw, $origin, $home ) {
		$o = self::obj( $raw, 'ticket', array( 'type', 'title', 'body', 'custom_fields', 'guest', 'turnstile_token', 'capture', 'screenshot', 'form_token', 'hp', 'recording', 'team' ) );

		// 0.13.3: the team's extras (priority, who can see it, who it is for and what to do). Only the
		// shape is checked here; that the sender is on the team and the person is too is checked when
		// saving (Eh_Feedback_Rest::intake).
		$team = null;
		$tm   = self::pick( $o, 'team' );
		if ( null !== $tm ) {
			$ta       = self::obj( $tm, 'team', array( 'priority', 'visibility', 'assignee_id', 'next_action', 'column_id', 'due_date' ) );
			$assignee = self::pick( $ta, 'assignee_id' );
			if ( null !== $assignee && ! is_string( $assignee ) && ! is_int( $assignee ) ) {
				self::bad( 'team.assignee_id' );
			}
			$team = array(
				'priority'    => self::one_of( self::pick( $ta, 'priority' ), 'team.priority', Eh_Feedback_Board::PRIORITIES ),
				'visibility'  => self::one_of( self::pick( $ta, 'visibility' ), 'team.visibility', array( Eh_Feedback_Permissions::VIS_MEMBERS, Eh_Feedback_Permissions::VIS_CLIENT ) ),
				'assignee_id' => $assignee,
				'next_action' => self::one_of( self::pick( $ta, 'next_action' ), 'team.next_action', Eh_Feedback_Board::NEXT_ACTIONS ),
				// 0.14.3: the same fields as the ticket view (Status and Due). The column is checked to be
				// one of this board's when saving.
				'column_id'   => self::str( self::pick( $ta, 'column_id' ), 'team.column_id', 36 ),
				'due_date'    => self::str( self::pick( $ta, 'due_date' ), 'team.due_date', 10 ),
			);
			if ( null !== $team['column_id'] && 1 !== preg_match( '/^[0-9a-f-]{36}$/', $team['column_id'] ) ) {
				self::bad( 'team.column_id' );
			}
			if ( null !== $team['due_date'] && ! ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $team['due_date'], $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) ) {
				self::bad( 'team.due_date' );
			}
			if ( ( null === $team['assignee_id'] ) !== ( null === $team['next_action'] ) ) {
				self::bad( 'team.assignee_id' ); // Who and what go together.
			}
		}

		$custom = array();
		$cf     = self::pick( $o, 'custom_fields' );
		if ( null !== $cf ) {
			if ( ! $cf instanceof stdClass ) {
				self::bad( 'custom_fields' );
			}
			$entries = get_object_vars( $cf );
			if ( count( $entries ) > self::MAX_CUSTOM_FIELDS ) {
				self::bad( 'custom_fields' );
			}
			foreach ( $entries as $k => $val ) {
				if ( ! preg_match( self::KEY_PATTERN, (string) $k ) ) {
					self::bad( 'custom_fields' );
				}
				$custom[ (string) $k ] = (string) self::str( $val, 'custom_fields', self::HARD_FIELD_MAX, true );
			}
			if ( self::json_bytes( (object) $custom ) > self::MAX_CUSTOM_JSON_BYTES ) {
				self::bad( 'custom_fields' );
			}
		}

		$guest = null;
		$g     = self::pick( $o, 'guest' );
		if ( null !== $g ) {
			$ga    = self::obj( $g, 'guest', array( 'name', 'email' ) );
			$name  = trim( (string) self::str( self::pick( $ga, 'name' ), 'guest.name', 120, true ) );
			$email = strtolower( trim( (string) self::str( self::pick( $ga, 'email' ), 'guest.email', 320, true ) ) );
			if ( '' === $name ) {
				self::bad( 'guest.name' );
			}
			if ( ! preg_match( self::EMAIL_PATTERN, $email ) ) {
				self::bad( 'guest.email' );
			}
			$guest = array(
				'name'  => $name,
				'email' => $email,
			);
		}

		$c = self::obj(
			self::pick( $o, 'capture' ),
			'capture',
			array( 'page_url', 'element_selector', 'pin_x', 'pin_y', 'element_offset_x', 'element_offset_y', 'viewport_w', 'viewport_h', 'screen_w', 'screen_h', 'device_pixel_ratio', 'browser', 'browser_version', 'os', 'device', 'console_errors', 'capture_status', 'capture_reason', 'content_before', 'content_after', 'content_dynamic' )
		);

		// The page must be on this site, and on the same address the request came from.
		$page = (string) self::str( self::pick( $c, 'page_url' ), 'capture.page_url', 2048, true );
		if ( '' === self::origin_of( $page ) || self::origin_of( $page ) !== $origin || ! self::under_home( $page, $home ) ) {
			self::bad( 'capture.page_url' );
		}

		$dynamic = self::pick( $c, 'content_dynamic' );
		if ( null !== $dynamic && ! is_bool( $dynamic ) ) {
			self::bad( 'capture.content_dynamic' );
		}

		$screenshot = null;
		$s          = self::pick( $o, 'screenshot' );
		if ( null !== $s ) {
			$sa   = self::obj( $s, 'screenshot', array( 'content_type', 'size' ) );
			$ct   = self::one_of( self::pick( $sa, 'content_type' ), 'screenshot.content_type', array_keys( Eh_Feedback_Files::types() ) );
			$size = self::num( self::pick( $sa, 'size' ), 'screenshot.size', 1, Eh_Feedback_Files::MAX_BYTES, true );
			if ( null === $ct || null === $size ) {
				self::bad( 'screenshot' );
			}
			$screenshot = array(
				'content_type' => $ct,
				'size'         => $size,
			);
		}

		// W4b: the screen recording is announced like the screenshot (type + size), uploaded afterwards.
		$recording = null;
		$r         = self::pick( $o, 'recording' );
		if ( null !== $r ) {
			$ra   = self::obj( $r, 'recording', array( 'content_type', 'size' ) );
			$rct  = self::one_of( self::pick( $ra, 'content_type' ), 'recording.content_type', array( Eh_Feedback_Files::RECORDING_TYPE ) );
			$rsiz = self::num( self::pick( $ra, 'size' ), 'recording.size', 1, Eh_Feedback_Recordings::MAX_BYTES, true );
			if ( null === $rct || null === $rsiz ) {
				self::bad( 'recording' );
			}
			$recording = array(
				'content_type' => $rct,
				'size'         => (int) $rsiz,
			);
		}

		$status = self::one_of( self::pick( $c, 'capture_status' ), 'capture.capture_status', self::capture_statuses() );
		if ( null === $status ) {
			$status = null !== $screenshot ? 'ok' : 'skipped';
		}
		$has_shot = 'ok' === $status || 'manual_screen_share' === $status;
		if ( ( null !== $screenshot ) !== $has_shot ) {
			self::bad( 'screenshot' ); // A screenshot exactly when the capture says so.
		}

		$reason  = self::str( self::pick( $c, 'capture_reason' ), 'capture.capture_reason', 500 );
		$body    = (string) self::str( self::pick( $o, 'body' ), 'body', 20000 );
		$type    = self::one_of( self::pick( $o, 'type' ), 'type', self::type_keys() );
		$before  = self::str( self::pick( $c, 'content_before' ), 'capture.content_before', 20000 );
		$after   = self::str( self::pick( $c, 'content_after' ), 'capture.content_after', 20000 );
		// "Before -> after" belongs to Content change tickets only, and a real change needs both sides.
		if ( 'content_change' === $type ) {
			if ( null === $before || '' === trim( (string) $after ) || $before === $after ) {
				self::bad( 'capture.content_after' );
			}
		} elseif ( null !== $before || null !== $after || true === $dynamic ) {
			self::bad( 'capture.content_after' );
		}
		// Something must be said: a comment, a text change or at least one answered question.
		$answered = false;
		foreach ( $custom as $val ) {
			if ( '' !== trim( $val ) ) {
				$answered = true;
				break;
			}
		}
		if ( '' === trim( $body ) && '' === trim( (string) $after ) && ! $answered ) {
			self::bad( 'body' );
		}

		$int   = function ( $k ) use ( $c ) {
			return self::num( self::pick( $c, $k ), 'capture.' . $k, 0, 100000, true );
		};
		$coord = function ( $k ) use ( $c ) {
			return self::num( self::pick( $c, $k ), 'capture.' . $k, -self::COORD, self::COORD );
		};

		return array(
			'type'          => $type,
			'title'         => self::str( self::pick( $o, 'title' ), 'title', 200 ),
			'body'          => $body,
			'custom_fields' => $custom,
			'guest'         => $guest,
			'team'          => $team,
			// Hosted only (Turnstile): accepted so a hosted-style widget is not refused, never used here.
			'turnstile'     => self::str( self::pick( $o, 'turnstile_token' ), 'turnstile_token', 2048 ),
			'form_token'    => self::str( self::pick( $o, 'form_token' ), 'form_token', 512 ),
			'hp'            => self::str( self::pick( $o, 'hp' ), 'hp', 200 ),
			'capture'       => array(
				'page_url'           => Eh_Feedback_Scrub::url( $page ),
				'element_selector'   => self::str( self::pick( $c, 'element_selector' ), 'capture.element_selector', 2048 ),
				'pin_x'              => $coord( 'pin_x' ),
				'pin_y'              => $coord( 'pin_y' ),
				'element_offset_x'   => $coord( 'element_offset_x' ),
				'element_offset_y'   => $coord( 'element_offset_y' ),
				'viewport_w'         => $int( 'viewport_w' ),
				'viewport_h'         => $int( 'viewport_h' ),
				'screen_w'           => $int( 'screen_w' ),
				'screen_h'           => $int( 'screen_h' ),
				'device_pixel_ratio' => self::num( self::pick( $c, 'device_pixel_ratio' ), 'capture.device_pixel_ratio', 0, 20 ),
				'browser'            => self::str( self::pick( $c, 'browser' ), 'capture.browser', 80 ),
				'browser_version'    => self::str( self::pick( $c, 'browser_version' ), 'capture.browser_version', 40 ),
				'os'                 => self::str( self::pick( $c, 'os' ), 'capture.os', 80 ),
				'device'             => self::str( self::pick( $c, 'device' ), 'capture.device', 80 ),
				'console_errors'     => self::console_errors( self::pick( $c, 'console_errors' ) ),
				'capture_status'     => $status,
				'capture_reason'     => null === $reason ? null : mb_substr( Eh_Feedback_Scrub::text( $reason ), 0, 500 ),
				'content_before'     => $before,
				'content_after'      => $after,
				'content_dynamic'    => true === $dynamic,
			),
			'screenshot'    => $screenshot,
			'recording'     => $recording,
		);
	}

	/**
	 * Whether an address is on this site: below the home address' path (a multisite network in
	 * folders shares one host, so the path tells the sites apart).
	 *
	 * @param string $url  Address (origin already checked).
	 * @param string $home Home address.
	 * @return bool
	 */
	public static function under_home( $url, $home ) {
		$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home_path = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		if ( '' === $home_path ) {
			return true;
		}
		return $path === $home_path || 0 === strpos( $path, $home_path . '/' );
	}

	/**
	 * The questions of a ticket type, read defensively (an owner can edit them later, so skip
	 * anything malformed instead of trusting it).
	 *
	 * @param mixed $raw Stored JSON text or a decoded list.
	 * @return array<int,array{key:string,label:string,hint:string|null,max:int}>
	 */
	public static function field_schema( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( array_slice( $raw, 0, self::MAX_SCHEMA_FIELDS ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['key'], $item['label'] ) || ! is_string( $item['key'] ) || ! is_string( $item['label'] ) ) {
				continue;
			}
			if ( ! preg_match( self::KEY_PATTERN, $item['key'] ) || isset( $seen[ $item['key'] ] ) || '' === $item['label'] ) {
				continue;
			}
			$max                  = isset( $item['max'] ) && is_int( $item['max'] ) && $item['max'] >= 1 ? min( $item['max'], self::HARD_FIELD_MAX ) : self::DEFAULT_FIELD_MAX;
			$seen[ $item['key'] ] = true;
			$out[]                = array(
				'key'   => $item['key'],
				'label' => mb_substr( $item['label'], 0, 120 ),
				'hint'  => isset( $item['hint'] ) && is_string( $item['hint'] ) && '' !== $item['hint'] ? mb_substr( $item['hint'], 0, 200 ) : null,
				'max'   => $max,
			);
		}
		return $out;
	}

	/**
	 * Only the keys the type defines, each within its length limit. Blank answers are dropped.
	 *
	 * @param array<string,string>           $values Answers.
	 * @param array<int,array<string,mixed>> $schema Questions (field_schema()).
	 * @return array<string,string>
	 * @throws Eh_Feedback_Http_Error On an unknown key or an over-long answer.
	 */
	public static function check_custom_fields( array $values, array $schema ) {
		$by_key = array();
		foreach ( $schema as $f ) {
			$by_key[ $f['key'] ] = $f;
		}
		$clean = array();
		foreach ( $values as $key => $value ) {
			if ( ! isset( $by_key[ $key ] ) || mb_strlen( $value, 'UTF-8' ) > $by_key[ $key ]['max'] ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_custom_fields.' . $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed error code, never shown as HTML.
			}
			if ( '' !== trim( $value ) ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}
}
