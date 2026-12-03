<?php
/**
 * Removes things that look like secrets or personal data from captured technical details
 * (console errors, page addresses) before they are saved. Better to over-redact than to store a key.
 *
 * A port of the hosted Worker's worker/src/scrub.ts: same patterns, same results for the same input.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scrubbing of captured text and addresses.
 */
class Eh_Feedback_Scrub {

	const R = '[redacted]';

	/** Query parameter names that may hold secrets or personal data. */
	const SENSITIVE_PARAM = '/key|token|secret|pass|pwd|auth|session|code|sig|signature|credential|otp|email|e-mail|mail|nonce|state|ticket/i';

	/**
	 * Pattern => replacement, applied in this order.
	 *
	 * @return array<string,string>
	 */
	private static function patterns() {
		return array(
			// JSON Web Tokens (sessions of most login providers).
			'/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/' => self::R,
			// "Bearer xyz" / "Basic xyz" headers.
			'/\b(Bearer|Basic|Token)\s+[A-Za-z0-9._~+\/=-]{8,}/i'          => '$1 ' . self::R,
			// Well-known key formats (Stripe, AWS, GitHub, Slack, Google, Supabase, generic sk-).
			'/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}/'                => self::R,
			'/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/'                                => self::R,
			'/\bgh[pousr]_[A-Za-z0-9]{20,}/'                                 => self::R,
			'/\bgithub_pat_[A-Za-z0-9_]{20,}/'                               => self::R,
			'/\bxox[abposr]-[A-Za-z0-9-]{10,}/'                              => self::R,
			'/\bAIza[0-9A-Za-z_-]{30,}/'                                     => self::R,
			'/\bsb_(?:secret|publishable)_[A-Za-z0-9_-]{10,}/'               => self::R,
			'/\bsk-[A-Za-z0-9_-]{20,}/'                                      => self::R,
			// name=value / "name": "value" where the name sounds secret.
			'/\b([A-Za-z0-9_-]*(?:key|token|secret|passw(?:or)?d|pwd|auth|session|cookie|signature|credential|otp|sig)[A-Za-z0-9_-]*)(["\']?\s*[:=]\s*["\']?)([^\s"\'&,;)}\]]{3,})/i' => '$1$2' . self::R,
			// Email addresses.
			'/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/' => '[redacted-email]',
		);
	}

	/**
	 * Scrubs free text (console messages, capture notes).
	 *
	 * @param string $input Text.
	 * @return string
	 */
	public static function text( $input ) {
		$out = (string) $input;
		foreach ( self::patterns() as $pattern => $replacement ) {
			$next = preg_replace( $pattern, $replacement, $out );
			$out  = null === $next ? self::R : $next; // A regex failure must never let the text through unscrubbed.
		}
		// Long random-looking strings (32+ letters and digits mixed): probably a key or session id.
		$out = (string) preg_replace_callback(
			'/[A-Za-z0-9_+-]{32,}={0,2}/',
			static function ( $m ) {
				return preg_match( '/[0-9]/', $m[0] ) && preg_match( '/[A-Za-z]/', $m[0] ) ? self::R : $m[0];
			},
			$out
		);
		// Card-like numbers (13-19 digits, passing the Luhn check).
		$out = (string) preg_replace_callback(
			'/\b\d(?:[ -]?\d){12,18}\b/',
			static function ( $m ) {
				return self::luhn( str_replace( array( ' ', '-' ), '', $m[0] ) ) ? '[redacted-number]' : $m[0];
			},
			$out
		);
		return $out;
	}

	/**
	 * Luhn check digit test.
	 *
	 * @param string $digits Digits only.
	 * @return bool
	 */
	public static function luhn( $digits ) {
		$sum    = 0;
		$double = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$d = ord( $digits[ $i ] ) - 48;
			if ( $double ) {
				$d *= 2;
				if ( $d > 9 ) {
					$d -= 9;
				}
			}
			$sum   += $d;
			$double = ! $double;
		}
		return 0 === $sum % 10;
	}

	/**
	 * Page addresses: drops user:password, redacts sensitive query values and a #fragment that holds
	 * a secret (login links often carry tokens there), then runs the general scrubber.
	 *
	 * @param string $input Address.
	 * @return string
	 */
	public static function url( $input ) {
		$input = (string) $input;
		$parts = wp_parse_url( $input );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return self::text( $input );
		}
		$out = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] )
			. ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' )
			. ( isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$pairs = explode( '&', $parts['query'] );
			foreach ( $pairs as $i => $pair ) {
				$eq   = strpos( $pair, '=' );
				$name = false === $eq ? $pair : substr( $pair, 0, $eq );
				if ( preg_match( self::SENSITIVE_PARAM, rawurldecode( $name ) ) ) {
					$pairs[ $i ] = $name . '=redacted';
				}
			}
			$out .= '?' . implode( '&', $pairs );
		}
		if ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] ) {
			$out .= '#' . ( self::text( $parts['fragment'] ) === $parts['fragment'] ? $parts['fragment'] : 'redacted' );
		}
		return self::text( $out );
	}
}
