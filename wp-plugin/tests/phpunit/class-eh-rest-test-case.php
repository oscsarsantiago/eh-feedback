<?php
/**
 * Helpers for the REST route tests (W2): requests as the widget sends them.
 *
 * @package EhFeedback
 */

/**
 * Base for REST tests.
 */
abstract class Eh_Rest_Test_Case extends Eh_Test_Case {

	/** The test site's address (WordPress test suite default). */
	const ORIGIN = 'http://example.org';

	/** A real 1x1 PNG. */
	const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/**
	 * Files made by a test (removed afterwards).
	 *
	 * @var string[]
	 */
	protected $made_files = array();

	/**
	 * Fresh visitor address and no filters left over.
	 */
	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
		wp_set_current_user( 0 );
		rest_get_server();
	}

	/**
	 * Remove files.
	 */
	public function tear_down() {
		foreach ( $this->made_files as $name ) {
			Eh_Feedback_Files::delete( $name );
		}
		$this->made_files = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * PNG bytes.
	 *
	 * @return string
	 */
	protected function png() {
		return (string) base64_decode( self::PNG_B64 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test image.
	}

	/**
	 * Switches guests on or off.
	 *
	 * @param bool $on On.
	 */
	protected function guests( $on ) {
		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), array( 'guests_enabled' => $on ) ) );
	}

	/**
	 * A valid ticket body (logged-in shape: no guest).
	 *
	 * @param array<string,mixed> $over Fields to replace.
	 * @return array<string,mixed>
	 */
	protected function body( array $over = array() ) {
		return array_merge(
			array(
				'type'          => 'general',
				'title'         => 'The button is broken',
				'body'          => 'The button is broken on this page.',
				'custom_fields' => (object) array(),
				'capture'       => array(
					'page_url'       => self::ORIGIN . '/shop/?color=red',
					'pin_x'          => 10,
					'pin_y'          => 20.5,
					'viewport_w'     => 1280,
					'viewport_h'     => 800,
					'browser'        => 'Chrome',
					'console_errors' => array(),
					'capture_status' => 'skipped',
				),
			),
			$over
		);
	}

	/**
	 * A valid guest ticket body (form opened 10 s ago).
	 *
	 * @param array<string,mixed> $over Fields to replace.
	 * @return array<string,mixed>
	 */
	protected function guest_body( array $over = array() ) {
		return $this->body(
			array_merge(
				array(
					'guest'      => array(
						'name'  => 'Gina Guest',
						'email' => 'Gina@Example.com',
					),
					'form_token' => Eh_Feedback_Guard::issue_form_token( time() - 10 ),
					'hp'         => '',
				),
				$over
			)
		);
	}

	/**
	 * Sends a request through the REST server (permission callbacks included).
	 *
	 * @param string               $method  Method.
	 * @param string               $route   Route.
	 * @param string|null          $body    Raw body.
	 * @param array<string,string> $headers Headers (Origin and, when logged in, X-WP-Nonce are added unless given as '').
	 * @return WP_REST_Response
	 */
	protected function request( $method, $route, $body = null, array $headers = array() ) {
		$req      = new WP_REST_Request( $method, $route );
		$defaults = array( 'Origin' => self::ORIGIN );
		if ( get_current_user_id() > 0 ) {
			$defaults['X-WP-Nonce'] = wp_create_nonce( 'wp_rest' );
		}
		foreach ( array_merge( $defaults, $headers ) as $name => $value ) {
			if ( '' !== $value ) {
				$req->set_header( $name, $value );
			}
		}
		if ( null !== $body ) {
			$req->set_body( $body );
		}
		return rest_get_server()->dispatch( $req );
	}

	/**
	 * POSTs a ticket.
	 *
	 * @param mixed                $body    Array (JSON-encoded here) or raw string.
	 * @param array<string,string> $headers Extra headers.
	 * @return WP_REST_Response
	 */
	protected function post_ticket( $body, array $headers = array() ) {
		return $this->request(
			'POST',
			'/eh-feedback/v1/tickets',
			is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			array_merge( array( 'Content-Type' => 'application/json' ), $headers )
		);
	}

	/**
	 * Error code of a response ('' if none).
	 *
	 * @param WP_REST_Response $res Response.
	 * @return string
	 */
	protected function code( $res ) {
		$data = $res->get_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}

	/**
	 * Asserts a refusal.
	 *
	 * @param int              $status Status.
	 * @param string           $code   Code.
	 * @param WP_REST_Response $res    Response.
	 * @param string           $msg    Message.
	 */
	protected function assertRefused( $status, $code, $res, $msg = '' ) {
		$this->assertSame( array( $status, $code ), array( $res->get_status(), $this->code( $res ) ), $msg );
	}

	/**
	 * Number of tickets.
	 *
	 * @return int
	 */
	protected function ticket_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'tickets' ) ) );
	}

	/**
	 * Ticket by its number.
	 *
	 * @param int $number Number.
	 * @return array<string,mixed>
	 */
	protected function ticket_by_number( $number ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE number = %d', Eh_Feedback_Schema::table( 'tickets' ), $number ), ARRAY_A );
	}

	/**
	 * Upload token from an upload address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	protected function token_of( $url ) {
		$this->assertSame( 1, preg_match( '#uploads/([0-9a-f]+\.[0-9a-f]{64})#', (string) $url, $m ), 'upload address has a token' );
		return $m[1];
	}

	/**
	 * Sends a file to an upload token.
	 *
	 * @param string $token Token.
	 * @param string $bytes File.
	 * @param string $type  Content-Type.
	 * @param array  $extra Extra headers.
	 * @return WP_REST_Response
	 */
	protected function upload( $token, $bytes, $type = 'image/png', array $extra = array() ) {
		return $this->request( 'POST', '/eh-feedback/v1/uploads/' . $token, $bytes, array_merge( array( 'Content-Type' => $type ), $extra ) );
	}
}
