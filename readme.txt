=== RentPilot – Rental System for WooCommerce ===
Contributors: minhhung
Tags: rental, rent, hire, equipment rental, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 11.2
WC tested up to: 11.3
Stable tag: 1.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Rent products by the hour, day, week or month, with live prices, availability by units and pickup and return tracking.

== Description ==

Run a rental shop on WooCommerce: cameras, bikes, tools, camping gear, party equipment or anything else you hire out by the hour, day, week or month.

RentPilot turns WooCommerce products into rentable items. Customers pick a rental period, see the price update instantly and check out with the regular WooCommerce cart and checkout, including the Cart and Checkout blocks. The store then follows each rental from pickup to return in the order screen.

Documentation: https://opalshelf.com/rentpilot/docs/

**Pricing**

* Hourly, daily, weekly and monthly prices in one product.
* A starting package ("first 3 hours for £12, then £5 per hour"), billed to the minute.
* The customer always pays the cheapest valid price.

**Availability**

* Units available per product, with buffer time between rentals.
* Minimum and maximum rental length, minimum notice and how far ahead customers can book.
* Store opening days and hours, and closed dates, under WooCommerce › Settings › Products › Rentals.
* Items are held while they are in the cart and reserved when the order is placed, so the same item is never booked twice.
* Rental extras (such as a helmet or insurance) need an add-on such as RentPilot Pro: RentPilot provides the hooks, and holds and reserves extras with limited stock together with the rental.

**Calendar sync**

* Each rental product has a private calendar address (iCal) to add to Google Calendar, Outlook, Apple Calendar or another booking site such as Airbnb, so they show when the item is booked. It lists the booked dates and the product name only, never customer details. This is an export feed only: blocking dates from other calendars (import) needs an add-on such as RentPilot Pro. Dates blocked by an imported calendar are left out of the feed, so they are not sent back to the calendar they came from (the `rentpilot_ical_feed_include_blocked` filter adds them).
* The "Reset address" button in the product's Rental tab makes a new address at any time; the old one then stops working.

**Pickup and return**

* Rental statuses: reserved, picked up, overdue, returned, completed and cancelled, plus missed pickups flagged for the store.
* Mark rentals as picked up, returned and completed from the order screen, with the real pickup and return times.
* Items that are not back after the rental end are shown as overdue.

**Store and customer screens**

* WooCommerce › Rentals: list of rentals with filters and today's pickups, returns and missed pickups.
* Pickup and return times and opening hours in the customer's order emails.
* A "Rentals" tab in My Account.
* Booking form as a block and as the `[rentpilot_booking_form]` shortcode for classic themes; templates can be overridden in the theme.
* Actions and filters to extend prices, settings, the product panel, the order screen and the rentals screen.

**Source code**

The booking form scripts in the `build/` folder are compiled from the JavaScript sources in the `client/` folder of the public repository: https://github.com/minhhung2202/rentpilot. To build them, run `npm ci` and then `npm run build` in the repository root (Node.js 20 or later).

= RentPilot Pro =

RentPilot works on its own. RentPilot Pro is a separate add-on for stores that need more: seasonal and weekend prices, long rental discounts, rental extras, security deposits, late and damage fees with deposit refunds, calendar import from Airbnb, Booking.com or Google Calendar, reminder and overdue emails, a rentals calendar and dashboard widget, and orders completed automatically.

Features and pricing: https://opalshelf.com/rentpilot/pro/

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

As long as WooCommerce's "Hold stock (minutes)" setting under WooCommerce › Settings › Products › Inventory, or 60 minutes when it is empty, counted from the customer's last visit. Developers can change it with the `rentpilot_hold_minutes` filter.

= How many rentals can one cart hold? =

Five at a time. Each rental in a cart keeps its items from other customers while the cart holds it, so a sixth rental is refused with a message until the customer checks out or removes one. Developers can change the number with the `rentpilot_max_holds_per_session` filter, for example `add_filter( 'rentpilot_max_holds_per_session', function () { return 10; } );`.

= What is a missed pickup? =

A rental whose end has passed while no pickup was recorded, in an order that is still processing or on hold. It is listed under WooCommerce › Rentals › Missed pickup and marked in the order screen. Open the order to record the real pickup and return times, or cancel the rental. Completed orders are never flagged.

= How are weeks and months counted? =

A week is 7 days and a month is 30 days. A week or month that has started is charged in full at the weekly or monthly price, when that is cheaper than the daily price.

= How are hours counted when the clocks change? =

Hourly rentals are charged by the clock times shown in the booking, in your store's time zone. A rental from 00:00 to 03:00 is charged as 3 hours, also on the night the clocks go forward or back.

= How do I see my rentals in Google Calendar? =

Edit the rental product and copy the "Calendar address (iCal)" from the Calendar sync group of the Rental tab with the "Copy address" button. In Google Calendar, open Other calendars › + › From URL and paste it. Google refreshes subscribed calendars on its own schedule, often every few hours, so new rentals can take a while to show there. Keep the address private: anyone who has it can see the booked dates.

= What happens to my data if I delete the plugin? =

Rental data is kept unless you enable "Remove data on deletion" under WooCommerce › Settings › Products › Rentals. Then deleting the plugin removes all bookings, the rental settings of products, the rental details stored on orders and the RentPilot settings.

= Where can I get help? =

Read the documentation at https://opalshelf.com/rentpilot/docs/ or ask in the RentPilot support forum on WordPress.org.

== Screenshots ==

1. Hourly rental: a starting package and the cheapest price for each length.
2. Daily rental: pick the dates and see the price at once.
3. The rental period in the cart; works with the Cart and Checkout blocks.
4. Rental tab of the product: prices and booking rules.
5. Store opening days, hours and closed dates.
6. WooCommerce › Rentals: every rental with status filters and today's pickups and returns.
7. Mark a rental as picked up from the order screen.
8. A missed pickup, with the choice to record it or cancel the rental.
9. An overdue rental, ready to be marked as returned.
10. The Rentals tab in My Account.

== Upgrade Notice ==

= 1.1.0 =
Adds a database column for rental extras; backing up your site first is recommended.

== Changelog ==

= 1.1.0 =
* Added - `rentpilot_price_adjustments` filter for price changes by rental dates; the rental period is passed to `rentpilot_rental_price`.
* Added - Price adjustments and the long rental discount are shown with the item in orders and emails.
* Fix - Text in rental settings keeps its commas when the store uses a comma as decimal separator.
* Added - `rentpilot_rental_extras` and `rentpilot_extra_lines` filters for optional or required extras rented with an item, priced in the booking form, cart, checkout, order and emails, with stock checked for the rental dates.
* Added - The `rentpilot_deposit` filter gets the extras price per item.
* Added - Extras are a step of the booking form, opened once the rental length is confirmed, with the price of each extra for the chosen rental.
* Added - Extras rented with an item are listed in My Account › Rentals and in the Rentals list under the WooCommerce menu.
* Added - The quantity in the booking form and Cart block allows no more items than a required extra has free for the chosen rental.
* Fix - The booking form shows the right return day for an hourly rental that ends at midnight after a later return day.
* Added - A private iCal calendar address per rental product, with the booked dates and no customer details, that can be renewed from the Rental tab.
* Added - Blocked dates without an order (status "Blocked", with a source) in the bookings table, shown in the Rentals list, and the `rentpilot_product_panel_calendar` action, `rentpilot_booking_source_label` and `rentpilot_ical_feed_events` filters.
* Added - "Copy address" and "Reset address" buttons next to the product's calendar address in the Rental tab; a new address works right away, without updating the product.
* Added - The calendar address leaves out dates blocked by imported calendars, so they are not sent back to where they came from (the `rentpilot_ical_feed_include_blocked` filter adds them), and answers "not found" while the product is in the trash.
* Fix - Imported calendar rows are read without a row limit and written in a few statements (`find_all_by_source()`, `insert_many()`, `delete_many()` and `transaction()` in the bookings repository).
* Fix - A duplicated rental product gets its own calendar address instead of sharing the original's.
* Dev - Bookings table schema 7 adds the `extras` column.

= 1.0.1 =
* Security - A rental period far longer than the product can be rented for is refused at once with an error, before it is checked or priced.
* Security - A cart holds at most 5 rentals at a time (`rentpilot_max_holds_per_session` filter), so one shopper cannot block a whole stock, also when one session adds rentals in parallel requests; holds no cart line refers to are released.
* Fix - A rental period that breaks the booking rules is no longer priced.
* Tweak - The Rentals list counts its rows from the status indexes, and the all-products calendar window no longer reads the whole booking history.
* Tweak - The plugin folder has an index.php like its subfolders.
* Dev - Bookings table schema 6: `source` and `source_uid` columns mark cart holds of a shopper's session.

= 1.0.0 =
* Added - Rental product type with hourly, daily, weekly and monthly prices and a starting package.
* Added - Availability by units with buffer time, booking limits, opening hours and closed dates.
* Added - Booking form block and shortcode with live prices.
* Added - Cart holds and reservations at checkout, in classic and block cart and checkout.
* Added - Pickup, return, overdue, completed and cancelled statuses, recorded from the order screen.
* Added - Rentals list with today's pickups, returns and missed pickups under the WooCommerce menu.
* Added - Pickup and return times and opening hours in customer order emails.
* Added - Rentals tab in My Account.
* Added - Missed pickup status; pickup and return times can be entered after the fact.
* Added - Actions and filters for add-ons.
