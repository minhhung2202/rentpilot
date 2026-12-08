<?php
/**
 * Rental return summary email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Sent when a returned rental is settled: the deposit, the late and damage fees taken from
 * it, what was refunded and what is still owed. It replaces WooCommerce's refund email for
 * the deposit refund, so the customer gets one email. When the last rental of an order is
 * settled or cancelled and RentPilot completes the order, a final summary of every rental is
 * sent in place of WooCommerce's "Completed order" email.
 */
final class ReturnSummary extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_return_summary';
		$this->title          = __( 'Rental return summary', 'rentpilot' );
		$this->description    = __( 'Sent to customers when a returned rental is settled: deposit refunded, fees and any amount still due. Replaces the refund email for the deposit refund.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-return-summary.php';
		$this->template_plain = 'emails/plain/rentpilot-return-summary.php';

		parent::__construct();
	}

	/**
	 * Default subject of a return summary.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your rental return at {site_title}', 'rentpilot' );
	}

	/**
	 * Default heading of a return summary.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Thanks for returning your rental', 'rentpilot' );
	}

	/**
	 * Default subject of the final summary.
	 *
	 * @return string
	 */
	public function get_default_final_subject(): string {
		return __( 'Your rental at {site_title} is complete', 'rentpilot' );
	}

	/**
	 * Default heading of the final summary.
	 *
	 * @return string
	 */
	public function get_default_final_heading(): string {
		return __( 'Your rental is complete', 'rentpilot' );
	}

	/**
	 * Subject: the final summary has its own setting, like WooCommerce's full and partial
	 * refund emails, so a custom return subject never replaces the "complete" wording.
	 *
	 * @return string
	 */
	public function get_subject() {
		if ( ! $this->is_final() ) {
			return parent::get_subject();
		}
		$subject = $this->format_string( $this->get_option( 'subject_final', $this->get_default_final_subject() ) );
		/**
		 * WooCommerce's filter of this email's subject (see WC_Email::get_subject()).
		 *
		 * @since 0.1.0
		 *
		 * @param string    $subject Subject.
		 * @param \WC_Order $order   Order.
		 * @param \WC_Email $email   Email.
		 */
		return apply_filters( 'woocommerce_email_subject_' . $this->id, $subject, $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email filter.
	}

	/**
	 * Heading, with its own setting for the final summary.
	 *
	 * @return string
	 */
	public function get_heading() {
		if ( ! $this->is_final() ) {
			return parent::get_heading();
		}
		$heading = $this->format_string( $this->get_option( 'heading_final', $this->get_default_final_heading() ) );
		/**
		 * WooCommerce's filter of this email's heading (see WC_Email::get_heading()).
		 *
		 * @since 0.1.0
		 *
		 * @param string    $heading Heading.
		 * @param \WC_Order $order   Order.
		 * @param \WC_Email $email   Email.
		 */
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $heading, $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email filter.
	}

	/**
	 * Settings fields: WooCommerce's, plus the subject and heading of the final summary right
	 * after the heading.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		/* translators: %s: list of placeholders. */
		$placeholders = sprintf( __( 'Available placeholders: %s', 'rentpilot' ), '<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_keys( $this->placeholders ) ) ) . '</code>' );
		$final        = array(
			'subject_final' => array(
				'title'       => __( 'Final summary subject', 'rentpilot' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => __( 'Sent in place of the "Completed order" email when RentPilot completes an order.', 'rentpilot' ) . ' ' . $placeholders,
				'placeholder' => $this->get_default_final_subject(),
				'default'     => '',
			),
			'heading_final' => array(
				'title'       => __( 'Final summary email heading', 'rentpilot' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholders,
				'placeholder' => $this->get_default_final_heading(),
				'default'     => '',
			),
		);
		$fields       = array();
		foreach ( $this->form_fields as $key => $field ) {
			$fields[ $key ] = $field;
			if ( 'heading' === $key ) {
				$fields += $final;
			}
		}
		$this->form_fields = $fields + $final;
	}

	/**
	 * Whether this is the final summary of an order, sent in place of WooCommerce's
	 * "Completed order" email.
	 *
	 * @return bool
	 */
	private function is_final(): bool {
		return ! empty( $this->details['final'] );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'If you have any questions about this summary, please contact us at {store_email}.', 'rentpilot' );
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array(
			'deposit'     => 100.0,
			'late_fee'    => 15.0,
			'damage_fee'  => 0.0,
			'damage_note' => '',
			'refund'      => 85.0,
			'owed'        => 0.0,
			'currency'    => get_woocommerce_currency(),
		);
	}
}
