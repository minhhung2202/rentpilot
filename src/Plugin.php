<?php
/**
 * Main plugin class.
 *
 * @package RentPilot
 */

namespace RentPilot;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the plugin once WooCommerce is available.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get (and boot) the single instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		Install\Installer::maybe_upgrade();
		add_filter( 'plugin_action_links_' . plugin_basename( RENTPILOT_FILE ), array( $this, 'action_links' ) );

		/**
		 * Fires after RentPilot has loaded. Modules (product type, pricing, availability…) hook in here.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'rentpilot_loaded', $this );
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'rentpilot', false, dirname( plugin_basename( RENTPILOT_FILE ) ) . '/languages' );
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	public function notice_missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'RentPilot requires WooCommerce to be installed and active.', 'rentpilot' ) . '</p></div>';
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=rentpilot' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'rentpilot' ) . '</a>' );
		return $links;
	}
}
