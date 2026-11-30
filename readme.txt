=== RentPilot – Rental System for WooCommerce ===
Contributors: minhhung2202
Tags: rental, rent, hire, equipment rental, woocommerce
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 11.2
WC tested up to: 11.3
Stable tag: 0.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Rent products by the hour, day, week or month with availability calendar, security deposits and late fees.

== Description ==

RentPilot turns WooCommerce products into rentable items. Customers pick a rental period, see the price update instantly and check out with the regular WooCommerce cart and checkout, including the Cart and Checkout blocks.

Planned for 1.0:

* Hourly, daily, weekly and monthly pricing, including "first N hours, then per extra hour" and duration tiers.
* Availability by quantity, with buffer time between rentals, store closed days and advance booking limits.
* Security deposits, late fees and damage fees.
* Rental lifecycle: reserved, picked up, returned, overdue.
* Admin availability calendar and rental list under the WooCommerce menu.
* Reminder emails and a "My Rentals" tab in My Account.

== Installation ==

1. Make sure WooCommerce is installed and active.
2. Upload the `rentpilot` folder to `/wp-content/plugins/`, or install the zip from Plugins › Add New › Upload Plugin.
3. Activate RentPilot from the Plugins screen.

== Frequently Asked Questions ==

= Does RentPilot work with the Cart and Checkout blocks? =

Yes. RentPilot declares compatibility with the Cart and Checkout blocks and with High-Performance Order Storage (HPOS).

= What happens to my data if I delete the plugin? =

Rental data is kept unless you enable data removal on uninstall in the settings.

== Changelog ==

= 0.1.0 =
* Added - Plugin foundation with HPOS and Cart/Checkout Blocks compatibility.
* Added - Rental product type with hourly, daily, weekly and monthly prices, first-hours pricing and duration discounts.
* Added - Booking rules, units available, security deposit and late fee settings per product.
