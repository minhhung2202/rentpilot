<?php
/**
 * Rentals list table.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Rental\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * The rentals list, built like WooCommerce › Orders: views by status and by today's work,
 * filters by product and pickup day, search by order or customer, sorting and paging.
 */
final class RentalsListTable extends \WP_List_Table {

	/**
	 * Queries.
	 *
	 * @var RentalsQuery
	 */
	private $query;

	/**
	 * Current filters.
	 *
	 * @var array{view: string, product: int, from: string, to: string, search: string, orderby: string, order: string}
	 */
	private $filters;

	/**
	 * Create the table.
	 *
	 * @param RentalsQuery                                                                                                $query   Queries.
	 * @param array{view: string, product: int, from: string, to: string, search: string, orderby: string, order: string} $filters Current filters.
	 */
	public function __construct( RentalsQuery $query, array $filters ) {
		parent::__construct(
			array(
				'singular' => 'rental',
				'plural'   => 'rentals',
				'ajax'     => false,
			)
		);
		$this->query   = $query;
		$this->filters = $filters;
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		$columns = array(
			'order'    => __( 'Order', 'rentpilot' ),
			'product'  => __( 'Product', 'rentpilot' ),
			'quantity' => __( 'Qty', 'rentpilot' ),
			'start'    => __( 'Pickup', 'rentpilot' ),
			'end'      => __( 'Return', 'rentpilot' ),
			'status'   => __( 'Status', 'rentpilot' ),
		);

		/**
		 * Filters the columns of the Rentals list.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $columns Columns.
		 */
		return (array) apply_filters( 'rentpilot_rentals_list_columns', $columns );
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		$columns = array(
			'order' => array( 'order', true ),
			'start' => array( 'start', false ),
			'end'   => array( 'end', false ),
		);
		// Mark the view's default sort as the initial one (see RentalsQuery::default_sort()).
		$sort                        = RentalsQuery::default_sort( $this->filters['view'] );
		$label                       = array(
			'order' => __( 'Table ordered by Order.', 'rentpilot' ),
			'start' => __( 'Table ordered by Pickup.', 'rentpilot' ),
			'end'   => __( 'Table ordered by Return.', 'rentpilot' ),
		);
		$columns[ $sort['orderby'] ] = array( $sort['orderby'], 'desc' === $sort['order'], '', $label[ $sort['orderby'] ], $sort['order'] );
		return $columns;
	}

	/**
	 * Primary column (holds the row actions).
	 *
	 * @return string
	 */
	protected function get_primary_column_name() {
		return 'order';
	}

	/**
	 * Load the rows of the current page.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = $this->get_items_per_page( RentalsPage::PER_PAGE_OPTION, 20 );
		$result   = $this->query->rentals(
			array_merge(
				$this->filters,
				array(
					'page'     => $this->get_pagenum(),
					'per_page' => $per_page,
				)
			)
		);

		$this->items = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			)
		);
	}

	/**
	 * Views: all, today's work and each status, with counts.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$counts = $this->query->view_counts();
		$labels = array_merge(
			array(
				'all'           => __( 'All', 'rentpilot' ),
				'handout_today' => __( 'To hand out today', 'rentpilot' ),
				'collect_today' => __( 'To collect today', 'rentpilot' ),
			),
			array_intersect_key( OrderRentalsView::status_labels(), array_flip( array_merge( array( Booking::MISSED_PICKUP ), RentalsQuery::statuses() ) ) )
		);

		$views = array();
		foreach ( $labels as $view => $label ) {
			$count = (int) ( $counts[ $view ] ?? 0 );
			// Like Woo's order statuses, hide empty status views; keep All and the today views.
			if ( 0 === $count && ! in_array( $view, array( 'all', 'handout_today', 'collect_today' ), true ) ) {
				continue;
			}
			$current        = $view === $this->filters['view'];
			$views[ $view ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( RentalsPage::url( 'all' === $view ? '' : $view ) ),
				$current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		return $views;
	}

	/**
	 * Filters above the table: product and pickup days.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';

		echo '<label for="rentpilot-filter-product" class="screen-reader-text">' . esc_html__( 'Filter by product', 'rentpilot' ) . '</label>';
		echo '<select name="product" id="rentpilot-filter-product">';
		echo '<option value="0">' . esc_html__( 'All products', 'rentpilot' ) . '</option>';
		foreach ( RentalsPage::products() as $id => $name ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $id, selected( $this->filters['product'], $id, false ), esc_html( $name ) );
		}
		echo '</select>';

		printf(
			'<label for="rentpilot-filter-from" class="screen-reader-text">%1$s</label><input type="date" name="from" id="rentpilot-filter-from" value="%2$s" title="%1$s" />',
			esc_attr__( 'Pickup from', 'rentpilot' ),
			esc_attr( $this->filters['from'] )
		);
		printf(
			'<label for="rentpilot-filter-to" class="screen-reader-text">%1$s</label><input type="date" name="to" id="rentpilot-filter-to" value="%2$s" title="%1$s" />',
			esc_attr__( 'Pickup to', 'rentpilot' ),
			esc_attr( $this->filters['to'] )
		);

		submit_button( __( 'Filter', 'rentpilot' ), '', 'filter_action', false, array( 'id' => 'rentpilot-filter-submit' ) );
		echo '</div>';
	}

	/**
	 * Message when there are no rentals.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( array() === RentalsPage::products() ) {
			printf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'No rentals yet. Create a product with the "Rental" product type to start taking bookings.', 'rentpilot' ),
				esc_url( admin_url( 'post-new.php?post_type=product' ) ),
				esc_html__( 'Add a rental product', 'rentpilot' )
			);
			return;
		}
		esc_html_e( 'No rentals found.', 'rentpilot' );
	}

	/**
	 * Order column: "#number Customer", linked to the order, as on WooCommerce › Orders.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_order( $item ) {
		if ( '' !== (string) ( $item['source'] ?? '' ) ) {
			return '<strong>' . esc_html( (string) $item['source_label'] ) . '</strong>';
		}
		if ( '' === (string) $item['order_url'] ) {
			return esc_html__( '(deleted order)', 'rentpilot' );
		}
		/* translators: 1: order number, 2: customer name. */
		$title = sprintf( __( '#%1$s %2$s', 'rentpilot' ), $item['order_number'], $item['customer'] );
		return sprintf(
			'<a href="%1$s" class="row-title"><strong>%2$s</strong></a>',
			esc_url( (string) $item['order_url'] ),
			esc_html( trim( $title ) )
		);
	}

	/**
	 * Product column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_product( $item ) {
		$link = get_edit_post_link( (int) $item['product_id'] );
		$html = $link
			? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( (string) $item['product'] ) )
			: esc_html( (string) $item['product'] );

		$extras = array_filter(
			array_map( 'strval', array_filter( (array) ( $item['extras'] ?? array() ), 'is_scalar' ) ),
			static function ( string $name ): bool {
				return '' !== $name;
			}
		);
		if ( array() !== $extras ) {
			/* translators: %s: names of the extras rented with the item, such as "Helmet, Spare battery". */
			$html .= '<br /><small>' . esc_html( sprintf( __( 'With: %s', 'rentpilot' ), implode( ', ', $extras ) ) ) . '</small>';
		}
		return $html;
	}

	/**
	 * Quantity column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_quantity( $item ) {
		return esc_html( number_format_i18n( (int) $item['qty'] ) );
	}

	/**
	 * Pickup column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_start( $item ) {
		return esc_html( BookingRows::display_time( (string) $item['start'], (bool) $item['uses_time'] ) );
	}

	/**
	 * Return column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_end( $item ) {
		return esc_html( BookingRows::display_time( (string) $item['end'], (bool) $item['uses_time'] ) );
	}

	/**
	 * Status column: a WooCommerce order-status badge, plus a warning when items are short.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		$html = self::badge( empty( $item['missed'] ) ? (string) $item['status'] : Booking::MISSED_PICKUP );
		if ( ! empty( $item['conflict'] ) ) {
			$html .= '<p class="rentpilot-rentals-conflict">' . esc_html__( 'Not enough items: an earlier rental is overdue.', 'rentpilot' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Other columns (added through the filter).
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		/**
		 * Filters the content of an added Rentals list column. Return HTML; it is passed through
		 * wp_kses_post().
		 *
		 * @since 1.0.0
		 *
		 * @param string               $html        Cell HTML.
		 * @param string               $column_name Column.
		 * @param array<string, mixed> $item        Row.
		 */
		return wp_kses_post( (string) apply_filters( 'rentpilot_rentals_list_column', '', $column_name, $item ) );
	}

	/**
	 * Row actions under the order.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @param string               $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary || '' === (string) $item['order_url'] ) {
			return '';
		}
		return $this->row_actions(
			array(
				'view' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( (string) $item['order_url'] ), esc_html__( 'View order', 'rentpilot' ) ),
			)
		);
	}

	/**
	 * A rental status as a WooCommerce order-status badge.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function badge( string $status ): string {
		$marks  = OrderRentalsView::status_marks();
		$labels = OrderRentalsView::status_labels();
		return sprintf(
			'<mark class="order-status status-%1$s"><span>%2$s</span></mark>',
			esc_attr( $marks[ $status ] ?? 'on-hold' ),
			esc_html( $labels[ $status ] ?? $status )
		);
	}
}
