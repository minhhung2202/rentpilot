/**
 * Playwright config for the RentPilot end-to-end flow on the local site.
 *
 * Run: npx playwright test -c tests/e2e
 */
const { defineConfig } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: __dirname,
	outputDir: __dirname + '/.results',
	timeout: 120000,
	workers: 1,
	retries: 0,
	reporter: [ [ 'list' ] ],
	globalSetup: require.resolve( './global-setup.js' ),
	globalTeardown: require.resolve( './global-teardown.js' ),
	use: {
		baseURL: process.env.RENTPILOT_E2E_URL || 'https://my.market.local',
		ignoreHTTPSErrors: true,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		locale: 'en-GB',
	},
} );
