<?php
/**
 * Rentals settings section.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Rental\StoreSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * The store-wide rental settings, as a "Rentals" section of WooCommerce › Settings › Products,
 * built with the WooCommerce Settings API. Few fields: the days and hours rentals can be picked
 * up and returned, and the opt-in data removal on uninstall (last).
 */
final class SettingsSection {

	/**
	 * Section ID.
	 */
	const SECTION = 'rentpilot';

	/**
	 * Option: delete all rental data when the plugin is deleted ("yes"/"no").
	 */
	const OPTION_REMOVE_DATA = 'rentpilot_remove_data_on_uninstall';

	/**
	 * Errors of the current save, by option name, shown under their fields.
	 *
	 * @var array<string, string>
	 */
	private $errors = array();

	/**
	 * Opening time accepted in the current save. WooCommerce stores the options only after
	 * every field is sanitized, so the closing-time check cannot read it from the database.
	 *
	 * @var string|null
	 */
	private $opens = null;

	/**
	 * Whether the posted opening and closing times do not fit together.
	 *
	 * @var bool
	 */
	private $bad_hours = false;

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_sections_products', array( $this, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_products', array( $this, 'settings' ), 10, 2 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . StoreSchedule::OPTION_CLOSED_DATES, array( $this, 'sanitize_dates' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . StoreSchedule::OPTION_OPENS, array( $this, 'sanitize_opens' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . StoreSchedule::OPTION_CLOSES, array( $this, 'sanitize_closes' ), 10, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( RENTPILOT_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * URL of the section.
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=products&section=' . self::SECTION );
	}

	/**
	 * Add the section to the Products tab.
	 *
	 * @param array<string, string> $sections Sections.
	 * @return array<string, string>
	 */
	public function add_section( $sections ) {
		$sections                  = (array) $sections;
		$sections[ self::SECTION ] = __( 'Rentals', 'rentpilot' );
		return $sections;
	}

	/**
	 * Fields of the section.
	 *
	 * @param array<int, array<string, mixed>> $settings Settings of the current section.
	 * @param string                           $section  Section ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function settings( $settings, $section = '' ) {
		if ( self::SECTION !== $section ) {
			return $settings;
		}

		$fields = array(
			array(
				'title' => __( 'Pickup and return', 'rentpilot' ),
				'type'  => 'title',
				'desc'  => __( 'When customers can pick up and bring back rentals. A rental can run through closed days; only its pickup and return must fall on open days and hours.', 'rentpilot' ),
				'id'    => 'rentpilot_schedule',
			),
			array(
				'title'   => __( 'Closed weekdays', 'rentpilot' ),
				'id'      => StoreSchedule::OPTION_CLOSED_WEEKDAYS,
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'css'     => 'min-width: 350px;',
				'default' => array(),
				'options' => self::weekday_names(),
				'desc'    => __( 'Leave empty if you are open every day.', 'rentpilot' ),
			),
			array(
				'title'       => __( 'Closed dates', 'rentpilot' ),
				'id'          => StoreSchedule::OPTION_CLOSED_DATES,
				'type'        => 'textarea',
				'css'         => 'min-width: 350px; height: 7em;',
				'default'     => '',
				'placeholder' => '2026-12-25',
				'desc'        => $this->with_error(
					StoreSchedule::OPTION_CLOSED_DATES,
					__( 'Holidays and other closed days, one date per line as YYYY-MM-DD.', 'rentpilot' )
				),
			),
			array(
				'title'   => __( 'Opens at', 'rentpilot' ),
				'id'      => StoreSchedule::OPTION_OPENS,
				'type'    => 'time',
				'default' => '',
				'desc'    => $this->with_error( StoreSchedule::OPTION_OPENS, __( 'Earliest pickup or return time for rentals booked by the hour. Leave empty for midnight.', 'rentpilot' ) ),
			),
			array(
				'title'   => __( 'Closes at', 'rentpilot' ),
				'id'      => StoreSchedule::OPTION_CLOSES,
				'type'    => 'time',
				'default' => '',
				'desc'    => $this->with_error( StoreSchedule::OPTION_CLOSES, __( 'Latest pickup or return time. Leave empty for the end of the day.', 'rentpilot' ) ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'rentpilot_schedule',
			),
			array(
				'title' => __( 'Data', 'rentpilot' ),
				'type'  => 'title',
				'id'    => 'rentpilot_data',
			),
			array(
				'title'   => __( 'Remove data on deletion', 'rentpilot' ),
				'id'      => self::OPTION_REMOVE_DATA,
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Delete all bookings, rental settings and the rental details stored on orders when RentPilot is deleted. Also applies to RentPilot Pro data when Pro is deleted. This cannot be undone.', 'rentpilot' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'rentpilot_data',
			),
		);

		if ( ! ProLink::pro_active() ) {
			$fields[] = array(
				'type' => 'title',
				'desc' => ProLink::settings_note(),
				'id'   => 'rentpilot_pro',
			);
			$fields[] = array(
				'type' => 'sectionend',
				'id'   => 'rentpilot_pro',
			);
		}

		/**
		 * Filters the fields of the Rentals settings section.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $fields Settings API fields.
		 */
		return (array) apply_filters( 'rentpilot_settings_fields', $fields );
	}

	/**
	 * Keep only valid dates. When some lines are not dates, nothing is saved, so the merchant's
	 * input is not lost silently, and the error is shown under the field.
	 *
	 * @param mixed                $value     Sanitized value.
	 * @param array<string, mixed> $option    Field.
	 * @param mixed                $raw_value Posted value.
	 * @return string|null Null skips saving.
	 */
	public function sanitize_dates( $value, $option, $raw_value ) {
		unset( $value, $option );
		$parsed = StoreSchedule::parse_dates( is_string( $raw_value ) ? sanitize_textarea_field( $raw_value ) : '' );
		if ( array() !== $parsed['invalid'] ) {
			$this->error(
				StoreSchedule::OPTION_CLOSED_DATES,
				sprintf(
					/* translators: %s: list of invalid values. */
					__( 'Closed dates were not saved. These are not dates in the YYYY-MM-DD format: %s', 'rentpilot' ),
					implode( ', ', $parsed['invalid'] )
				)
			);
			return null;
		}
		return implode( "\n", $parsed['dates'] );
	}

	/**
	 * Opening time: empty or `H:i`.
	 *
	 * @param mixed                $value     Sanitized value.
	 * @param array<string, mixed> $option    Field.
	 * @param mixed                $raw_value Posted value.
	 * @return string|null
	 */
	public function sanitize_opens( $value, $option, $raw_value ) {
		unset( $value, $option );
		$opens = $this->time( StoreSchedule::OPTION_OPENS, $raw_value );

		// Check the pair here too, so a valid opening time is not stored next to an older closing
		// time it does not fit (the store would then fall back to open all day). The closing time
		// posted with the same form is read only from a verified WooCommerce settings request;
		// otherwise the stored one is used.
		$posted = (string) get_option( StoreSchedule::OPTION_CLOSES, '' );
		$nonce  = isset( $_REQUEST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( wp_verify_nonce( $nonce, 'woocommerce-settings' ) && current_user_can( 'manage_woocommerce' ) && isset( $_POST[ StoreSchedule::OPTION_CLOSES ] ) ) {
			$posted = substr( sanitize_text_field( wp_unslash( $_POST[ StoreSchedule::OPTION_CLOSES ] ) ), 0, 5 );
		}
		if ( null !== $opens && '' !== $opens && StoreSchedule::is_time( $posted ) && $posted <= $opens ) {
			$this->bad_hours = true;
			$this->error( StoreSchedule::OPTION_OPENS, self::hours_error() );
			return null;
		}
		$this->opens = $opens;
		return $opens;
	}

	/**
	 * Closing time: empty or `H:i`, after the opening time.
	 *
	 * @param mixed                $value     Sanitized value.
	 * @param array<string, mixed> $option    Field.
	 * @param mixed                $raw_value Posted value.
	 * @return string|null
	 */
	public function sanitize_closes( $value, $option, $raw_value ) {
		unset( $value, $option );
		$closes = $this->time( StoreSchedule::OPTION_CLOSES, $raw_value );
		$opens  = null !== $this->opens ? $this->opens : (string) get_option( StoreSchedule::OPTION_OPENS, '' );
		if ( $this->bad_hours || ( null !== $closes && '' !== $closes && StoreSchedule::is_time( $opens ) && $closes <= $opens ) ) {
			$this->error( StoreSchedule::OPTION_CLOSES, self::hours_error() );
			return null;
		}
		return $closes;
	}

	/**
	 * Error for an opening time that is not before the closing time.
	 *
	 * @return string
	 */
	private static function hours_error(): string {
		return __( 'Opening and closing times were not saved: the store must close after it opens.', 'rentpilot' );
	}

	/**
	 * Add a "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		$settings = sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'rentpilot' ) );
		return array_merge( array( 'settings' => $settings ), (array) $links );
	}

	/**
	 * Weekday names by settings key, starting with the site's first day of the week.
	 *
	 * @return array<string, string>
	 */
	private static function weekday_names(): array {
		global $wp_locale;

		$names = array();
		foreach ( StoreSchedule::WEEKDAYS as $key => $number ) {
			$names[ $key ] = $wp_locale instanceof \WP_Locale ? $wp_locale->get_weekday( $number ) : $key;
		}
		$first = (int) get_option( 'start_of_week', 1 );
		$keys  = array_keys( $names );
		$order = array_merge( array_slice( $keys, $first ), array_slice( $keys, 0, $first ) );
		return array_merge( array_flip( $order ), $names );
	}

	/**
	 * A posted time: empty, or `H:i`; otherwise not saved, with an error under the field.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $raw_value Posted value.
	 * @return string|null
	 */
	private function time( string $option, $raw_value ): ?string {
		$time = is_string( $raw_value ) ? substr( sanitize_text_field( $raw_value ), 0, 5 ) : '';
		if ( '' === $time || StoreSchedule::is_time( $time ) ) {
			return $time;
		}
		$this->error( $option, __( 'This time was not saved: enter it as HH:MM.', 'rentpilot' ) );
		return null;
	}

	/**
	 * Record an error for a field, also listed at the top of the page.
	 *
	 * @param string $option  Option name.
	 * @param string $message Message.
	 */
	private function error( string $option, string $message ): void {
		if ( ! in_array( $message, $this->errors, true ) ) {
			\WC_Admin_Settings::add_error( $message );
		}
		$this->errors[ $option ] = $message;
	}

	/**
	 * A field description, followed by its error from this save, if any.
	 *
	 * @param string $option Option name.
	 * @param string $desc   Description.
	 * @return string HTML.
	 */
	private function with_error( string $option, string $desc ): string {
		if ( ! isset( $this->errors[ $option ] ) ) {
			return esc_html( $desc );
		}
		return esc_html( $desc ) . '<br><strong class="rentpilot-field-error" role="alert">' . esc_html( $this->errors[ $option ] ) . '</strong>';
	}
}
