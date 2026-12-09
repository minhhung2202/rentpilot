/**
 * Writes an admin storage state with WordPress auth cookies made by PHP, so no password is needed.
 */
const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const path = require( 'path' );

const WP_LOAD = process.env.RENTPILOT_WP_LOAD || '/var/www/html/my-market/wp-load.php';

module.exports = async () => {
	// Block all site email first, so a failing run cannot email real addresses.
	require( './mail-guard' ).add();
	const php = `
		require ${ JSON.stringify( WP_LOAD ) };
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID' ) );
		$id = $admins[0]->ID;
		$exp = time() + DAY_IN_SECONDS;
		echo json_encode( array(
			'domain' => wp_parse_url( home_url(), PHP_URL_HOST ),
			'cookies' => array(
				SECURE_AUTH_COOKIE => wp_generate_auth_cookie( $id, $exp, 'secure_auth' ),
				AUTH_COOKIE => wp_generate_auth_cookie( $id, $exp, 'auth' ),
				LOGGED_IN_COOKIE => wp_generate_auth_cookie( $id, $exp, 'logged_in' ),
			),
			'exp' => $exp,
		) );
	`;
	const out = execFileSync( 'php', [ '-r', php ], { encoding: 'utf8' } );
	const data = JSON.parse( out.slice( out.indexOf( '{' ) ) );
	const cookies = Object.entries( data.cookies ).map( ( [ name, value ] ) => ( {
		name,
		value,
		domain: data.domain,
		path: '/',
		expires: data.exp,
		httpOnly: true,
		secure: true,
		sameSite: 'Lax',
	} ) );
	fs.writeFileSync(
		path.join( __dirname, '.admin-state.json' ),
		JSON.stringify( { cookies, origins: [] } )
	);
};
