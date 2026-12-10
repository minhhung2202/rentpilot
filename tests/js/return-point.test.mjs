/**
 * Tests for the hourly return point (run with `npm run test:js`).
 */
// eslint-disable-next-line vitest/no-import-node-test -- Runs on Node's own test runner: no test framework is installed.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { returnPoint } from '../../client/booking-form/return-point.js';

test( 'a time within the day stays on that day', () => {
	assert.deepEqual( returnPoint( '2027-01-13', 720 ), {
		day: '2027-01-13',
		minutes: 720,
		stamp: '2027-01-13 12:00',
	} );
} );

test( '24:00 is midnight starting the next day', () => {
	// Pickup Tue 12/01 10:00, return listed on Wed 13/01 at 24:00: 38 hours, back Thu 14/01.
	assert.deepEqual( returnPoint( '2027-01-13', 1440 ), {
		day: '2027-01-14',
		minutes: 0,
		stamp: '2027-01-14 00:00',
	} );
} );

test( 'midnight at the start of the day stays on that day', () => {
	assert.equal( returnPoint( '2027-01-13', 0 ).stamp, '2027-01-13 00:00' );
} );

test( 'month and year ends roll over', () => {
	assert.equal( returnPoint( '2027-01-31', 1440 ).day, '2027-02-01' );
	assert.equal(
		returnPoint( '2026-12-31', 1440 + 90 ).stamp,
		'2027-01-01 01:30'
	);
} );
