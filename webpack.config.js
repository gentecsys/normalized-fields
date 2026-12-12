/**
 * The admin bundles @wordpress/dataviews (its WordPress build, as the package
 * requires), which alone is about 1.7 MiB minified. The bundle loads only on the
 * plugin's own admin page, so it gets a budget instead of the 244 KiB default.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const MIB = 1024 * 1024;

module.exports = {
	...defaultConfig,
	performance: {
		...defaultConfig.performance,
		hints: 'warning',
		maxAssetSize: 2 * MIB,
		maxEntrypointSize: 2 * MIB,
	},
};
