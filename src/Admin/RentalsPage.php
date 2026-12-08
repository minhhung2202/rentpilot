<?php
/**
 * WooCommerce › Rentals screen.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds "Rentals" under the WooCommerce menu (no top-level menu), built like WooCommerce ›
 * Orders: a list table of rentals; add-ons can add tabs.
 */
final class RentalsPage {

	/**
	 * Page slug.
	 */
	const SLUG = 'rentpilot-rentals';

	/**
	 * Screen option holding the number of rentals per page. Kept here: the list table class can
	 * only load once WP_List_Table is available.
	 */
	const PER_PAGE_OPTION = 'rentpilot_rentals_per_page';

	/**
	 * Queries.
	 *
	 * @var RentalsQuery
	 */
	private $query;

	/**
	 * Screen hook suffix returned by add_submenu_page().
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * List table, created when the screen loads.
	 *
	 * @var RentalsListTable|null
	 */
	private $table = null;

	/**
	 * Create the page.
	 *
	 * @param RentalsQuery $query Queries.
	 */
	public function __construct( RentalsQuery $query ) {
		$this->query = $query;
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( $this, 'save_per_page' ), 10, 3 );
	}

	/**
	 * URL of the page, optionally opening a view of the list.
	 *
	 * @param string $view View: a today view, a status or empty for all.
	 * @return string
	 */
	public static function url( string $view = '' ): string {
		$args = array( 'page' => self::SLUG );
		if ( '' !== $view ) {
			$args['view'] = $view;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Add the submenu page.
	 */
	public function add_page(): void {
		$hook       = add_submenu_page(
			'woocommerce',
			__( 'Rentals', 'rentpilot' ),
			__( 'Rentals', 'rentpilot' ),
			'edit_shop_orders',
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook = is_string( $hook ) ? $hook : '';
		if ( '' === $this->hook ) {
			return;
		}
		add_action( 'load-' . $this->hook, array( $this, 'load' ) );

		// Show the WooCommerce admin header on the page, like Woo's own screens.
		if ( function_exists( 'wc_admin_connect_page' ) ) {
			wc_admin_connect_page(
				array(
					'id'        => self::SLUG,
					'screen_id' => $this->hook,
					'title'     => __( 'Rentals', 'rentpilot' ),
				)
			);
		}
	}

	/**
	 * Before the screen prints: screen options and the list table.
	 */
	public function load(): void {
		$tab = self::tab();
		if ( 'list' !== $tab ) {
			/**
			 * Fires when a Rentals screen tab added by an add-on loads, before any output.
			 *
			 * @since 1.0.0
			 *
			 * @param string $tab Tab key.
			 */
			do_action( 'rentpilot_rentals_page_load', $tab );
			return;
		}
		// Like core list screens: drop the list form's nonce fields from the address.
		if ( '' !== self::arg( '_wp_http_referer' ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
			exit;
		}
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => self::PER_PAGE_OPTION,
			)
		);
		if ( ! class_exists( '\WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		$this->table = new RentalsListTable( $this->query, self::filters() );
		// Before any output, so a page past the end can redirect to the last one.
		$this->table->prepare_items();
	}

	/**
	 * Save the "per page" screen option.
	 *
	 * @param mixed  $screen_option Value to save, false to skip.
	 * @param string $option        Option name.
	 * @param mixed  $value         Posted value.
	 * @return int
	 */
	public function save_per_page( $screen_option, $option, $value ) {
		unset( $screen_option, $option );
		return max( 1, min( 100, (int) $value ) );
	}

	/**
	 * Print the page.
	 */
	public function render(): void {
		$tab  = self::tab();
		$tabs = self::tabs();

		echo '<div class="wrap rentpilot-rentals">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Rentals', 'rentpilot' ) . '</h1>';
		echo '<hr class="wp-header-end" />';

		if ( count( $tabs ) > 1 ) {
			echo '<nav class="nav-tab-wrapper woo-nav-tab-wrapper" aria-label="' . esc_attr__( 'Rentals screens', 'rentpilot' ) . '">';
			foreach ( $tabs as $key => $label ) {
				printf(
					'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
					esc_url( 'list' === $key ? self::url() : add_query_arg( 'tab', $key, self::url() ) ),
					$key === $tab ? ' nav-tab-active' : '',
					$key === $tab ? ' aria-current="page"' : '',
					esc_html( $label )
				);
			}
			echo '</nav>';
		}

		if ( 'list' !== $tab ) {
			/**
			 * Prints a Rentals screen tab added by an add-on.
			 *
			 * @since 1.0.0
			 *
			 * @param string $tab Tab key.
			 */
			do_action( 'rentpilot_rentals_page_tab', $tab );
		} elseif ( null !== $this->table ) {
			$this->table->views();
			echo '<form method="get">';
			echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
			if ( 'all' !== self::filters()['view'] ) {
				echo '<input type="hidden" name="view" value="' . esc_attr( self::filters()['view'] ) . '" />';
			}
			$this->table->search_box( __( 'Search rentals', 'rentpilot' ), 'rentpilot-rentals' );
			$this->table->display();
			echo '</form>';
		}
		echo '</div>';

		/**
		 * Fires after the Rentals screen is printed.
		 *
		 * @since 1.0.0
		 *
		 * @param string $tab Current tab: list, or a tab added by an add-on.
		 */
		do_action( 'rentpilot_rentals_page', $tab );
	}

	/**
	 * Load the screen styles on this page only.
	 *
	 * @param string $hook_suffix Current screen hook suffix.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		// WooCommerce admin styles hold the order-status badges reused for rental statuses.
		wp_enqueue_style( 'rentpilot-admin-rentals', RENTPILOT_URL . 'assets/css/admin-rentals.css', array( 'woocommerce_admin_styles' ), RENTPILOT_VERSION );
	}

	/**
	 * Tabs of the Rentals screen: key => label. "list" always comes first.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		/**
		 * Filters the tabs of the Rentals screen. Add-ons add theirs and print them on
		 * `rentpilot_rentals_page_tab`.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $tabs Tab key => label.
		 */
		$tabs = (array) apply_filters( 'rentpilot_rentals_page_tabs', array() );
		$list = array( 'list' => __( 'List', 'rentpilot' ) );
		foreach ( $tabs as $key => $label ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && ! isset( $list[ $key ] ) ) {
				$list[ $key ] = (string) $label;
			}
		}
		return $list;
	}

	/**
	 * Current tab, "list" when unknown.
	 *
	 * @return string
	 */
	private static function tab(): string {
		$tab = sanitize_key( self::arg( 'tab' ) );
		return isset( self::tabs()[ $tab ] ) ? $tab : 'list';
	}

	/**
	 * Rental products for the product filters (at most 200, by name).
	 *
	 * @return array<int, string> Names by product ID.
	 */
	public static function products(): array {
		static $list = null;
		if ( null !== $list ) {
			return $list;
		}
		$products = wc_get_products(
			array(
				'type'    => 'rental',
				'status'  => array( 'publish', 'private', 'draft' ),
				'limit'   => 200,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		$list     = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			if ( $product instanceof \WC_Product ) {
				$list[ $product->get_id() ] = $product->get_name();
			}
		}
		return $list;
	}

	/**
	 * The list filters from the address.
	 *
	 * @return array{view: string, product: int, from: string, to: string, search: string, orderby: string, order: string}
	 */
	private static function filters(): array {
		$view    = self::arg( 'view' );
		$views   = array_merge( RentalsQuery::TODAY_VIEWS, RentalsQuery::statuses() );
		$view    = in_array( $view, $views, true ) ? $view : 'all';
		$sort    = RentalsQuery::default_sort( $view );
		$orderby = self::arg( 'orderby' );
		$order   = strtolower( self::arg( 'order' ) );
		return array(
			'view'    => $view,
			'product' => absint( self::arg( 'product' ) ),
			'from'    => RentalsQuery::is_date( self::arg( 'from' ) ) ? self::arg( 'from' ) : '',
			'to'      => RentalsQuery::is_date( self::arg( 'to' ) ) ? self::arg( 'to' ) : '',
			'search'  => mb_substr( self::arg( 's' ), 0, 100 ),
			'orderby' => in_array( $orderby, array( 'order', 'start', 'end' ), true ) ? $orderby : $sort['orderby'],
			'order'   => in_array( $order, array( 'asc', 'desc' ), true ) ? $order : $sort['order'],
		);
	}

	/**
	 * A query argument of the screen address. These only choose what to show, so they carry no
	 * nonce (like the filters of WooCommerce › Orders).
	 *
	 * @param string $key Argument.
	 * @return string Sanitized value, empty when missing.
	 */
	private static function arg( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen filters.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
