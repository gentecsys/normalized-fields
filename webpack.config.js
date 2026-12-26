/**
 * The admin bundles @wordpress/dataviews (its WordPress build, as the package
 * requires), which alone is about 1.7 MiB minified. The bundle loads only on the
 * plugin's own admin page, so it gets a budget instead of the 244 KiB default.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const MIB = 1024 * 1024;

/*
 * Seven entries: the admin page app (index), the edit form on the post edit screen (edit-form), the block editor's Block Bindings source (bindings-editor), the SEO content-analysis feed (seo-analysis) the Query Loop variations and inspector (query-loop) the ACF-style block inspector and preview (acf-blocks) and the network admin sync screen (network-sync).
 */
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		index: path.resolve( __dirname, 'admin/src/index.js' ),
		'edit-form': path.resolve( __dirname, 'admin/src/edit-form.js' ),
		'bindings-editor': path.resolve( __dirname, 'admin/src/bindings/editor.js' ),
		'seo-analysis': path.resolve( __dirname, 'admin/src/seoAnalysis/index.js' ),
		'query-loop': path.resolve( __dirname, 'admin/src/queryLoop/index.js' ),
		'acf-blocks': path.resolve( __dirname, 'admin/src/acfBlocks/index.js' ),
		'network-sync': path.resolve( __dirname, 'admin/src/networkSync/index.js' ),
	},
	performance: {
		...defaultConfig.performance,
		hints: 'warning',
		maxAssetSize: 2.25 * MIB,
		maxEntrypointSize: 2.25 * MIB,
	},
};
