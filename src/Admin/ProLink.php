<?php
/**
 * Link to RentPilot Pro.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One plain link to the RentPilot Pro add-on: in this plugin's row on the Plugins screen and in a
 * sentence at the end of the Rentals settings section. Neither is shown once Pro is active.
 */
final class ProLink {

	/**
	 * Address of the RentPilot Pro page.
	 */
	const URL = 'https://wordpress.org/plugins/rentpilot/';

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
	}

	/**
	 * Address of the RentPilot Pro page.
	 *
	 * @return string
	 */
	public static function url(): string {
		/**
		 * Filters the address the RentPilot Pro links point to.
		 *
		 * @since 1.1.0
		 *
		 * @param string $url Address.
		 */
		return (string) apply_filters( 'rentpilot_pro_url', self::URL );
	}

	/**
	 * Whether RentPilot Pro is active.
	 *
	 * @return bool
	 */
	public static function pro_active(): bool {
		return defined( 'RENTPILOT_PRO_VERSION' );
	}

	/**
	 * The link, as HTML.
	 *
	 * @return string
	 */
	public static function link(): string {
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'RentPilot Pro', 'rentpilot' ) );
	}

	/**
	 * Add the link to this plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Row meta links.
	 * @param string   $file  Plugin file, relative to the plugins folder.
	 * @return string[]
	 */
	public function row_meta( $links, $file ) {
		$links = (array) $links;
		if ( plugin_basename( RENTPILOT_FILE ) === $file && ! self::pro_active() ) {
			$links['rentpilot_pro'] = self::link();
		}
		return $links;
	}

	/**
	 * Sentence for the end of the Rentals settings section, as HTML.
	 *
	 * @return string
	 */
	public static function settings_note(): string {
		return sprintf(
			/* translators: %s: link to RentPilot Pro. */
			esc_html__( 'Seasonal pricing, rental extras, deposits and calendar import are available in %s.', 'rentpilot' ),
			self::link()
		);
	}
}
