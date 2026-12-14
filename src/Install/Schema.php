<?php
/**
 * Database schema.
 *
 * @package RentPilot
 */

namespace RentPilot\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Custom tables owned by the plugin.
 *
 * Bookings live in their own table rather than in post meta: availability checks
 * run date-range overlap queries per product on every product page and add to cart,
 * which need a composite index on (product, start, end) that post meta cannot offer.
 *
 * The `source` and `source_uid` columns (since schema 6, plugin 1.0.1) mark rows that do not come
 * from an order: a cart hold has the source `cart` and the owner key of the shopper's session as
 * its source UID, so the holds of one cart can be counted and released. Add-ons use them for other
 * rows too, such as dates blocked by an imported calendar, so a later sync can update or remove them.
 *
 * The `extras` column (since schema 7, plugin 1.1.0) holds the keys of the rental extras booked with
 * the items, as a JSON list, so their stock is checked with the same overlap query.
 */
final class Schema {

	/**
	 * Bump when the table definitions below change; the installer then runs dbDelta again.
	 */
	const DB_VERSION = '7';

	/**
	 * Option holding the installed schema version.
	 */
	const DB_VERSION_OPTION = 'rentpilot_db_version';

	/**
	 * Bookings table name, with the site prefix.
	 *
	 * @return string
	 */
	public static function bookings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'rentpilot_bookings';
	}

	/**
	 * Whether the stored schema is older than the code.
	 *
	 * @return bool
	 */
	public static function needs_update(): bool {
		return (string) get_option( self::DB_VERSION_OPTION, '0' ) !== self::DB_VERSION;
	}

	/**
	 * Create or update the tables.
	 */
	public static function update(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::bookings_table();
		$collate = $wpdb->get_charset_collate();

		// dbDelta needs this exact layout: one column per line, two spaces after PRIMARY KEY.
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			unit_id bigint(20) unsigned DEFAULT NULL,
			qty int(10) unsigned NOT NULL DEFAULT 1,
			status varchar(20) NOT NULL DEFAULT 'reserved',
			start_gmt datetime NOT NULL,
			end_gmt datetime NOT NULL,
			blocked_until_gmt datetime NOT NULL,
			hold_expires_gmt datetime DEFAULT NULL,
			picked_up_gmt datetime DEFAULT NULL,
			returned_gmt datetime DEFAULT NULL,
			created_gmt datetime NOT NULL,
			updated_gmt datetime NOT NULL,
			extras text DEFAULT NULL,
			source varchar(20) NOT NULL DEFAULT '',
			source_uid varchar(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY product_period (product_id,start_gmt,blocked_until_gmt),
			KEY product_blocked (product_id,blocked_until_gmt),
			KEY order_id (order_id),
			KEY status_hold (status,hold_expires_gmt),
			KEY status_end (status,end_gmt),
			KEY status_start (status,start_gmt),
			KEY start_blocked (start_gmt,blocked_until_gmt),
			KEY blocked_start (blocked_until_gmt,start_gmt),
			KEY status_order (status,order_id),
			KEY source_product (source,product_id)
			) {$collate};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Drop the tables. Only called from uninstall.php when the merchant opted in.
	 */
	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::bookings_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dropping our own table on opted-in uninstall.
	}
}
