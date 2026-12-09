/**
 * ESLint config: the @wordpress/scripts defaults, plus the fact that
 * @wordpress/* and @woocommerce/* packages are provided by WordPress at runtime
 * (externals, see webpack.config.js), so they are not installed dependencies.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaultConfig,
	{
		ignores: [ 'webpack.config.js', 'eslint.config.cjs' ],
	},
	{
		settings: {
			'import/core-modules': [ '@woocommerce/blocks-checkout', '@woocommerce/settings', '@woocommerce/price-format', '@woocommerce/components' ],
			'import/internal-regex': '^@(wordpress|woocommerce)/',
		},
		rules: {
			'import/no-extraneous-dependencies': [ 'error', { packageDir: __dirname } ],
			'import/no-unresolved': [ 'error', { ignore: [ '^@wordpress/', '^@woocommerce/' ] } ],
		},
	},
];
