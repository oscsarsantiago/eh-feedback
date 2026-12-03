<?php
/**
 * A refused request (HTTP status + stable error code), thrown by the intake checks and turned
 * into a WordPress REST error by Eh_Feedback_Rest.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * A refused request: HTTP status + a stable error code (the widget shows plain words for it).
 */
class Eh_Feedback_Http_Error extends Exception {

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Stable error code, for example "invalid_capture.page_url".
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * New error.
	 *
	 * @param int    $status     HTTP status.
	 * @param string $error_code Error code.
	 */
	public function __construct( $status, $error_code ) {
		parent::__construct( $error_code );
		$this->status     = (int) $status;
		$this->error_code = (string) $error_code;
	}
}
