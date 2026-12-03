<?php
/**
 * A REST answer that is a file (a screenshot, a recording) or the recording player page, not JSON.
 * Eh_Feedback_Rest::serve_file() sends the bytes instead of the usual JSON. Only ever made after a
 * permission check.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * File response.
 */
class Eh_Feedback_File_Response extends WP_REST_Response {

	/**
	 * Full path of the file to send (checked by Eh_Feedback_Files::path()).
	 *
	 * @var string
	 */
	public $file = '';

	/**
	 * A page to send instead of a file (the recording player, W4b). Null = send $file.
	 *
	 * @var string|null
	 */
	public $body = null;
}
