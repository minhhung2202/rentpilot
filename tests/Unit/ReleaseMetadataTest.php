<?php
/**
 * Release metadata consistency (rules WM2, WM4, WM5).
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Checks that the plugin header, readme.txt and the version constant agree.
 */
final class ReleaseMetadataTest extends TestCase {

	/**
	 * Read a "Key: value" header line from a file.
	 *
	 * @param string $file File name relative to the plugin root.
	 * @param string $key  Header key.
	 * @return string
	 */
	private function header( string $file, string $key ): string {
		$contents = (string) file_get_contents( RENTPILOT_PATH . $file );
		$this->assertMatchesRegularExpression( '/^[\s*]*' . preg_quote( $key, '/' ) . ':\s*(.+)$/mi', $contents, "{$key} missing in {$file}" );
		preg_match( '/^[\s*]*' . preg_quote( $key, '/' ) . ':\s*(.+)$/mi', $contents, $matches );
		return trim( $matches[1] );
	}

	/**
	 * Header Version, the RENTPILOT_VERSION constant and readme Stable tag must match.
	 */
	public function test_versions_match(): void {
		$version = $this->header( 'rentpilot.php', 'Version' );

		$this->assertMatchesRegularExpression( "/define\\(\\s*'RENTPILOT_VERSION',\\s*'" . preg_quote( $version, '/' ) . "'\\s*\\)/", (string) file_get_contents( RENTPILOT_PATH . 'rentpilot.php' ) );
		$this->assertSame( $version, $this->header( 'readme.txt', 'Stable tag' ) );
	}

	/**
	 * The latest changelog.txt entry must be the current version (WM5).
	 */
	public function test_changelog_latest_entry_matches_version(): void {
		$changelog = (string) file_get_contents( RENTPILOT_PATH . 'changelog.txt' );

		$this->assertStringStartsWith( '*** RentPilot Changelog ***', $changelog );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} - version (\S+)$/m', $changelog );
		preg_match( '/^\d{4}-\d{2}-\d{2} - version (\S+)$/m', $changelog, $matches );
		$this->assertSame( $this->header( 'rentpilot.php', 'Version' ), $matches[1] );
	}

	/**
	 * Every required header field is present and not empty (WM2). "Tested up to" lives only in
	 * readme.txt: Plugin Check rejects it in the plugin header for wordpress.org.
	 */
	public function test_required_header_fields(): void {
		$this->assertDoesNotMatchRegularExpression( '/^[\s*]*Tested up to:/mi', (string) file_get_contents( RENTPILOT_PATH . 'rentpilot.php' ), 'Tested up to must be only in readme.txt' );
		$this->assertNotSame( '', $this->header( 'readme.txt', 'Tested up to' ), 'Tested up to in readme.txt' );

		$fields = array( 'Plugin Name', 'Plugin URI', 'Description', 'Version', 'Author', 'Author URI', 'Developer', 'Developer URI', 'Text Domain', 'Domain Path', 'Requires at least', 'Requires PHP', 'Requires Plugins', 'WC requires at least', 'WC tested up to', 'License', 'License URI' );

		foreach ( $fields as $field ) {
			$this->assertNotSame( '', $this->header( 'rentpilot.php', $field ), $field );
		}
	}

	/**
	 * Requirements in the plugin header and readme.txt must match.
	 */
	public function test_requirements_match(): void {
		foreach ( array( 'Requires at least', 'Requires PHP', 'WC requires at least', 'WC tested up to' ) as $key ) {
			$this->assertSame( $this->header( 'rentpilot.php', $key ), $this->header( 'readme.txt', $key ), $key );
		}
	}

	/**
	 * Woo inserts the Woo: header itself; adding it by hand is rejected (WM3).
	 */
	public function test_no_woo_header(): void {
		$this->assertDoesNotMatchRegularExpression( '/^[\s*]*Woo:/mi', (string) file_get_contents( RENTPILOT_PATH . 'rentpilot.php' ) );
	}
}
