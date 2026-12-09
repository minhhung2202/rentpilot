/**
 * Blocks every email the site sends while the end-to-end tests run (a must-use plugin that is
 * written before the run and removed after it), so test orders never email real addresses.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const MU_DIR = process.env.RENTPILOT_MU_DIR || '/var/www/html/my-market/wp-content/mu-plugins';
const FILE = path.join( MU_DIR, 'rentpilot-e2e-mail-guard.php' );

const GUARD = `<?php
/**
 * Plugin Name: RentPilot e2e mail guard
 * Description: Written by the RentPilot end-to-end tests; blocks all email during the run. Safe to delete.
 */
defined( 'ABSPATH' ) || exit;
add_filter( 'pre_wp_mail', '__return_false', 1 );
`;

module.exports = {
	FILE,
	add() {
		fs.mkdirSync( MU_DIR, { recursive: true } );
		fs.writeFileSync( FILE, GUARD );
	},
	remove() {
		if ( fs.existsSync( FILE ) ) {
			fs.unlinkSync( FILE );
		}
		if ( fs.existsSync( MU_DIR ) && 0 === fs.readdirSync( MU_DIR ).length ) {
			fs.rmdirSync( MU_DIR );
		}
	},
};
