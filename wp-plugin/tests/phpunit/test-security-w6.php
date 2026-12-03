<?php
/**
 * W6 security review fixes (docs/security-review-w6.md). The tag, mention and player fixes are
 * tested next to their features (test-features.php, dashboard/test/recording.test.tsx).
 *
 * @package EhFeedback
 */

/**
 * W6 fixes.
 */
class Test_Eh_Security_W6 extends Eh_Rest_Test_Case {

	/**
	 * "Delete all data" with WordPress' own file system: a link inside our folder is never followed
	 * (WordPress' recursive delete would treat a link to a folder as a folder and empty its target).
	 */
	public function test_uninstall_never_empties_a_linked_folder() {
		$dir = Eh_Feedback_Schema::upload_dir();
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/shot-' . str_repeat( 'a', 32 ) . '.png', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$outside = trailingslashit( get_temp_dir() ) . 'eh-outside-' . wp_generate_password( 8, false );
		wp_mkdir_p( $outside . '/sub' );
		file_put_contents( $outside . '/keep.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $outside . '/sub/keep.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertTrue( symlink( $outside, $dir . '/link-out' ) );
		$this->assertTrue( Eh_Feedback_Schema::has_links( $dir ) );

		Eh_Feedback_Schema::delete_upload_dir(); // WordPress' file system is allowed here (the default).

		$this->assertFalse( file_exists( $dir ), 'folder removed' );
		$this->assertFileExists( $outside . '/keep.txt', 'link target untouched' );
		$this->assertFileExists( $outside . '/sub/keep.txt', 'link target untouched, also deeper down' );
		Eh_Feedback_Schema::delete_tree( $outside );
	}

	/**
	 * A folder without links still goes through WordPress' file system, and is removed.
	 */
	public function test_uninstall_without_links_still_works() {
		$dir = Eh_Feedback_Schema::upload_dir();
		wp_mkdir_p( $dir . '/old' );
		file_put_contents( $dir . '/old/a.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertFalse( Eh_Feedback_Schema::has_links( $dir ) );
		Eh_Feedback_Schema::delete_upload_dir();
		$this->assertFalse( file_exists( $dir ) );
	}

	/**
	 * A PNG header claiming a huge picture.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return string
	 */
	private function png_header( $w, $h ) {
		$ihdr = pack( 'NNCCCCC', $w, $h, 8, 6, 0, 0, 0 );
		$png  = "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . $ihdr . pack( 'N', crc32( 'IHDR' . $ihdr ) );
		return $png . pack( 'N', 0 ) . 'IEND' . pack( 'N', crc32( 'IEND' ) );
	}

	/**
	 * A small file that claims an enormous picture (it would freeze the viewer's browser) is refused.
	 */
	public function test_picture_with_too_many_pixels_is_refused() {
		$this->assertSame( 'image/png', Eh_Feedback_Files::sniff( $this->png_header( 7680, 4320 ) ), 'an 8K screen is fine' );
		$this->assertSame( '', Eh_Feedback_Files::sniff( $this->png_header( 20000, 20000 ) ), '400 million pixels' );
		$this->assertSame( '', Eh_Feedback_Files::sniff( $this->png_header( 10000, 6000 ) ), 'just over the limit' );
		$this->assertSame( '', Eh_Feedback_Files::sniff( $this->png_header( 20001, 10 ) ), 'too wide' );
	}
}
