=== RentPilot – Rental System for WooCommerce ===
Contributors: minhhung2202
Tags: rental, rent, hire, equipment rental, woocommerce
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 11.2
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Rent products by the hour, day, week or month with availability calendar, security deposits and late fees.

== Description ==

RentPilot turns WooCommerce products into rentable items. Customers pick a rental period, see the price update instantly and check out with the regular WooCommerce cart and checkout, including the Cart and Checkout blocks. The store then follows each rental from pickup to return and settles late fees, damage fees and the deposit in one step.

**Pricing**

* Hourly, daily, weekly and monthly prices in one product.
* A starting package ("first 3 hours for £12, then £5 per hour"), billed to the minute.
* Long rental discounts; the customer always pays the cheapest valid price.

**Availability**

* Units available per product, with buffer time between rentals.
* Minimum and maximum rental length, minimum notice and how far ahead customers can book.
* Store opening days and hours, and closed dates, under WooCommerce › Settings › Products › Rentals.
* Items are held while they are in the cart and reserved when the order is placed, so the same item is never booked twice.

**Return and settlement**

* Rental statuses: reserved, picked up, returned, overdue, completed, plus missed pickups flagged for the store.
* Mark rentals as picked up or returned from the order screen.
* Late fee worked out from the actual return time, plus an optional damage fee.
* Security deposit charged as its own line and refunded in full or in part through a WooCommerce refund.

**Store and customer screens**

* WooCommerce › Rentals: list of rentals with filters, a month and week calendar, and a dashboard widget for today's pickups and returns.
* Customer emails: pickup and return reminders, overdue notice, rental cancelled and return summary. Store emails: rental pickup not recorded, rental missed pickup.
* A "Rentals" tab in My Account.
* Booking form as a block and as the `[rentpilot_booking_form]` shortcode for classic themes; templates can be overridden in the theme.

== Installation ==

1. Make sure WooCommerce is installed and active.
2. Upload the `rentpilot` folder to `/wp-content/plugins/`, or install the zip from Plugins › Add New › Upload Plugin.
3. Activate RentPilot from the Plugins screen.

= Getting started =

1. Go to Products › Add New and choose "Rental product" as the product type.
2. In the Rental tab, set the prices, the number of units and the booking rules.
3. Optional: set your opening days, hours and closed dates under WooCommerce › Settings › Products › Rentals.
4. Follow your rentals under WooCommerce › Rentals.

== Frequently Asked Questions ==

= Does RentPilot work with the Cart and Checkout blocks? =

Yes. RentPilot declares compatibility with the Cart and Checkout blocks and with High-Performance Order Storage (HPOS).

= How long does a cart keep a rental? =

As long as WooCommerce's "Hold stock (minutes)" setting under WooCommerce › Settings › Products › Inventory, or 60 minutes when it is empty. Developers can change it with the `rentpilot_hold_minutes` filter.

= When is the deposit refunded? =

When you mark the rental as returned, RentPilot shows the late fee and lets you add a damage fee. The rest of the deposit is refunded through a regular WooCommerce refund, and the customer gets a return summary email.

= What if a pickup is not recorded? =

When the pickup time of a rental has passed and no pickup was recorded while the rental is still running, the order screen shows a warning and the store gets the "Rental pickup not recorded" email. The email is sent at most once per hourly check and lists every order with such rentals, and each rental is listed once. For rentals booked with times this happens one hour after the pickup time (developers can change it with the `rentpilot_pickup_late_minutes` filter), or at opening time on the next open day when that is after closing time (if an opening time is set); rentals shorter than that delay are not listed. For rentals booked by the day, it happens at closing time on the pickup day; when no closing time is set, at 18:00, or one hour after opening time when the store opens later. Record the pickup if the customer has the items: they then stay blocked until they are back, and the customer gets the return reminder and, if late, the overdue notice. Rentals listed in a sent email get no "Rental missed pickup" email later; with this email turned off, the store still gets the "Rental missed pickup" email.

= What is a missed pickup? =

A rental whose end has passed while no pickup was recorded, in an order that is still processing or on hold. RentPilot adds an order note and sends the "Rental missed pickup" email to the store once per rental. Open the order to record the real pickup and return times, or cancel the rental. Completed orders are never flagged. If you do not record pickups, turn off both store emails under WooCommerce › Settings › Emails: "Rental pickup not recorded" and "Rental missed pickup".

= How are weeks and months counted? =

A week is 7 days and a month is 30 days. A week or month that has started is charged in full at the weekly or monthly price, when that is cheaper than the daily price.

= When does RentPilot complete an order? =

Only orders that contain rentals and nothing else. Once every rental of the order is settled or cancelled, with at least one settled, RentPilot moves the order from Processing to Completed. The customer then gets one final rental summary in place of WooCommerce's "Completed order" email; if the Rental return summary email is turned off, WooCommerce's email is sent as usual. Orders that also sell other products, and orders whose rentals were all cancelled, are left for you to complete. Developers can change this with the `rentpilot_complete_order` and `rentpilot_send_wc_completed_email` filters.

= What happens to my data if I delete the plugin? =

Rental data is kept unless you enable data removal on uninstall in the settings.

== Changelog ==

= 1.0.0 =
* Added - Rental product type with hourly, daily, weekly and monthly prices, a starting package and long rental discounts.
* Added - Availability by units with buffer time, booking limits, opening hours and closed dates.
* Added - Booking form block and shortcode with live prices.
* Added - Cart holds, reservations at checkout and deposit fees, in classic and block cart and checkout.
* Added - Pickup, return, overdue and completed statuses with late fee, damage fee and deposit refund.
* Added - Rentals list, calendar and dashboard widget under the WooCommerce menu.
* Added - Pickup and return reminders, overdue notice, rental cancelled and return summary emails.
* Added - Rentals tab in My Account.
* Added - Missed pickup status with an order note and a store email; pickup and return times can be entered after the fact.
* Added - Rental pickup not recorded email to the store, one digest per hourly check, and the rentpilot_pickups_not_recorded action.
* Added - Orders whose rentals are all settled or cancelled are completed automatically, with one final rental summary email in place of WooCommerce's completed order email.
