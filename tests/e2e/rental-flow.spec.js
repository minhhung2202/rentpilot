/**
 * End-to-end: rent a daily product as a guest, pay through the Checkout block, then hand it
 * out, take it back and complete the rental in the order screen. When an add-on settles
 * returns (deposit and fees), the deposit line is checked and the return is settled instead.
 */
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'child_process' );
const path = require( 'path' );

const WP_LOAD = process.env.RENTPILOT_WP_LOAD || '/var/www/html/my-market/wp-load.php';
const PRODUCT_ID = Number( process.env.RENTPILOT_E2E_PRODUCT || 86 );

/**
 * Runs PHP with WordPress loaded and returns the decoded JSON it echoes.
 *
 * @param {string} code PHP code that echoes JSON.
 */
function wp( code ) {
	const out = execFileSync( 'php', [ '-r', `require ${ JSON.stringify( WP_LOAD ) }; ${ code }` ], {
		encoding: 'utf8',
	} );
	return JSON.parse( out.slice( out.search( /[[{]/ ) ) );
}

/**
 * Picks a free pickup day and a return day two days later, some months ahead so runs do not collide.
 *
 * @param {import('@playwright/test').Page} page Product page.
 */
async function chooseDays( page ) {
	const calendar = page.locator( '.rentpilot-calendar' );
	await expect( calendar ).toBeVisible();
	const months = 2 + Math.floor( Math.random() * 8 );
	for ( let i = 0; i < months; i++ ) {
		await page.getByRole( 'button', { name: 'Next month' } ).click();
	}
	const free = calendar.locator( '.rentpilot-calendar__grid button[data-date]:not([aria-disabled="true"])' );
	await expect( free.first() ).toBeVisible();
	const dates = await free.evaluateAll( ( buttons ) => buttons.map( ( b ) => b.dataset.date ) );
	const day = 86400000;
	for ( const start of dates ) {
		const end = new Date( Date.parse( start ) + 2 * day ).toISOString().slice( 0, 10 );
		const middle = new Date( Date.parse( start ) + day ).toISOString().slice( 0, 10 );
		if ( dates.includes( end ) && dates.includes( middle ) ) {
			await calendar.locator( `button[data-date="${ start }"]` ).click();
			// The return day is a rental length: pick "3 days" in the "Or return on" select.
			const select = page.locator( '.rentpilot-length__other select' );
			await expect( select.locator( 'option', { hasText: /· 3 days$/ } ) ).toHaveCount( 1 );
			const value = await select.evaluate( ( element ) =>
				[ ...element.options ].find( ( option ) => /· 3 days$/.test( option.text ) ).value
			);
			await select.selectOption( value );
			return { start, end };
		}
	}
	throw new Error( 'No three free days in a row in the chosen month.' );
}

test( 'guest rents, pays with the Checkout block, admin hands out, takes back and completes', async ( { page, browser } ) => {
	const errors = [];
	// An add-on that settles returns replaces the "Complete rental" step (same check as the order screen).
	const settles = wp( `echo json_encode( array( (bool) has_action( 'rentpilot_order_rental_returned' ) ) );` )[ 0 ];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );

	// 1. Product page: choose the period and add to cart.
	await page.goto( `/?p=${ PRODUCT_ID }` );
	const { start, end } = await chooseDays( page );
	await expect( page.locator( '.rentpilot-summary__total' ) ).toBeVisible();
	await expect( page.locator( 'input[name="rentpilot_start"]' ) ).not.toHaveValue( '' );
	await page.locator( 'button.single_add_to_cart_button' ).click();
	await expect( page.locator( '.woocommerce-message' ) ).toContainText( 'added to your cart' );

	// 2. Checkout block: the rental period (and the add-on's deposit line) is shown, then place the order.
	await page.goto( '/checkout/' );
	const summary = page.locator( '.wc-block-components-order-summary' );
	await expect( summary.first() ).toBeVisible();
	await expect( page.locator( '.wp-block-woocommerce-checkout' ) ).toContainText( /Rental period/i );
	if ( settles ) {
		await expect( page.locator( '.wp-block-woocommerce-checkout' ) ).toContainText( /deposit/i );
	}

	await page.getByLabel( 'Email address' ).fill( 'rentpilot-e2e@example.com' );
	const billing = page.locator( '#billing, #shipping' ).first();
	await billing.getByLabel( 'First name' ).fill( 'Erin' );
	await billing.getByLabel( 'Last name' ).fill( 'Tester' );
	await billing.getByLabel( 'Address', { exact: true } ).fill( '1 Test Street' );
	await billing.getByLabel( 'City' ).fill( 'London' );
	const postcode = billing.getByLabel( /Postcode|ZIP/ );
	if ( await postcode.count() ) {
		await postcode.fill( 'SW1A 1AA' );
	}
	const cod = page.getByLabel( 'Cash on delivery' );
	if ( await cod.count() ) {
		await cod.check();
	}
	await page.getByRole( 'button', { name: /Place order/i } ).click();
	await page.waitForURL( /order-received\/(\d+)/, { timeout: 60000 } );
	const orderId = Number( page.url().match( /order-received\/(\d+)/ )[ 1 ] );

	const booked = wp( `
		$o = wc_get_order( ${ orderId } );
		$rows = $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( "SELECT status, start_gmt, end_gmt FROM {$GLOBALS['wpdb']->prefix}rentpilot_bookings WHERE order_id = %d", ${ orderId } ), ARRAY_A );
		echo json_encode( array( 'status' => $o->get_status(), 'bookings' => $rows, 'fees' => count( $o->get_fees() ) ) );
	` );
	expect( booked.status ).toBe( 'processing' );
	expect( booked.bookings ).toHaveLength( 1 );
	expect( booked.bookings[ 0 ].status ).toBe( 'reserved' );
	expect( booked.fees ).toBe( settles ? 1 : 0 );

	// 3. Admin: rentals box on the order screen.
	const admin = await browser.newContext( {
		storageState: path.join( __dirname, '.admin-state.json' ),
		ignoreHTTPSErrors: true,
	} );
	const adminPage = await admin.newPage();
	adminPage.on( 'pageerror', ( e ) => errors.push( e.message ) );
	adminPage.on( 'dialog', ( d ) => d.accept() );
	const editUrl = wp( `echo json_encode( array( \\Automattic\\WooCommerce\\Utilities\\OrderUtil::get_order_admin_edit_url( ${ orderId } ) ) );` )[ 0 ];
	await adminPage.goto( editUrl );

	await expect( adminPage.locator( '#rentpilot-order-rentals' ) ).toHaveCount( 0 );
	const box = adminPage.locator( '#woocommerce-order-items .rentpilot-rental' ).first();
	await expect( box ).toBeVisible();

	// The rental starts months ahead: no pickup before it starts.
	await expect( box.locator( 'button[data-op="pick_up"]' ) ).toBeDisabled();
	wp( `
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}rentpilot_bookings SET start_gmt = %s WHERE order_id = %d", gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), ${ orderId } ) );
		echo json_encode( array( true ) );
	` );
	await adminPage.reload();
	await expect( box.locator( 'button[data-op="pick_up"]' ) ).toBeEnabled();
	await box.locator( 'button[data-op="pick_up"]' ).click();
	await expect( box.locator( 'button[data-op="return"]' ) ).toBeVisible( { timeout: 30000 } );
	await box.locator( 'button[data-op="return"]' ).click();
	if ( settles ) {
		await expect( box.locator( 'button[data-toggle][aria-expanded]' ) ).toBeVisible( { timeout: 30000 } );
		await expect( box.locator( 'button[data-op="settle"]' ) ).toBeHidden();
		await box.locator( 'button[data-toggle][aria-expanded]' ).click();
		await box.locator( 'button[data-op="settle"]' ).click();
		await expect( box.locator( 'button[data-op="settle"]' ) ).toHaveCount( 0, { timeout: 30000 } );
	} else {
		await expect( box.locator( 'button[data-op="complete"]' ) ).toBeVisible( { timeout: 30000 } );
		await box.locator( 'button[data-op="complete"]' ).click();
		await expect( box.locator( 'button[data-op="complete"]' ) ).toHaveCount( 0, { timeout: 30000 } );
	}

	const settled = wp( `
		$o = wc_get_order( ${ orderId } );
		$rows = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT status FROM {$GLOBALS['wpdb']->prefix}rentpilot_bookings WHERE order_id = %d", ${ orderId } ) );
		echo json_encode( array( 'bookings' => $rows, 'refunded' => (float) $o->get_total_refunded() ) );
	` );
	expect( settled.bookings ).toEqual( [ 'completed' ] );
	expect( settled.refunded ).toBe( settles ? 10 : 0 );

	expect( errors, `JS errors: ${ errors.join( ' | ' ) }` ).toEqual( [] );
	test.info().annotations.push( { type: 'order', description: `#${ orderId } ${ start } → ${ end }` } );
	await admin.close();
} );
