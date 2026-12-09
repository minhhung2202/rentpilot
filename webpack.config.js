/**
 * Build config: every client/<name>/index.(js|jsx|ts|tsx) becomes build/<name>.js
 * with a matching build/<name>.asset.php listing its WordPress and WooCommerce dependencies.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

const clientDir = path.resolve( __dirname, 'client' );
const extensions = [ 'js', 'jsx', 'ts', 'tsx' ];

const entry = {};
for ( const dirent of fs.readdirSync( clientDir, { withFileTypes: true } ) ) {
	if ( ! dirent.isDirectory() ) {
		continue;
	}
	const file = extensions
		.map( ( ext ) => path.join( clientDir, dirent.name, `index.${ ext }` ) )
		.find( ( candidate ) => fs.existsSync( candidate ) );
	if ( file ) {
		entry[ dirent.name ] = file;
	}
}

module.exports = {
	...defaultConfig,
	entry,
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) => plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new WooCommerceDependencyExtractionWebpackPlugin(),
	],
};
