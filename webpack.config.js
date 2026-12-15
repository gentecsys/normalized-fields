/**
 * The admin bundles @wordpress/dataviews (its WordPress build, as the package
 * requires), which alone is about 1.7 MiB minified. The bundle loads only on the
 * plugin's own admin page, so it gets a budget instead of the 244 KiB default.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const MIB = 1024 * 1024;

/*
 * Two entries: the admin page app (index) and the edit form mounted on the post edit screen (edit-form).
 */
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		index: path.resolve( __dirname, 'admin/src/index.js' ),
		'edit-form': path.resolve( __dirname, 'admin/src/edit-form.js' ),
	},
	performance: {
		...defaultConfig.performance,
		hints: 'warning',
		maxAssetSize: 2 * MIB,
		maxEntrypointSize: 2 * MIB,
	},
};
