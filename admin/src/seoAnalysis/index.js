/**
 * Feeds NF text fields into Yoast SEO's and Rank Math's content analysis on the post edit screen.
 * Reads the fields through the `window.acf` compatibility object the edit form publishes.
 */
import { withFieldContent } from './seoContent';
import { installAcfCompat } from '../acfCompat/acfCompat';

// Install the compatibility object now, so this script can subscribe before the edit form mounts. ACF's own object
// stays in charge when it is there (its fields reach the SEO plugins through ACF's own integration).
installAcfCompat( window );
const own = window.acf?.compat === 'nfields';
const config = own ? window.nfieldsSeoAnalysis || {} : {};
const fields = () => ( own ? window.acf.getFields() : [] );

if ( config.yoast ) {
	const register = () => {
		const yoast = window.YoastSEO;
		if ( ! yoast?.app?.registerPlugin ) {
			return false;
		}
		yoast.app.registerPlugin( 'nfieldsSeoAnalysis', { status: 'ready' } );
		yoast.app.registerModification(
			'content',
			( content ) => withFieldContent( content, fields() ),
			'nfieldsSeoAnalysis',
			10
		);
		return true;
	};
	const refresh = () =>
		window.YoastSEO?.app?.pluginReloaded?.( 'nfieldsSeoAnalysis' );
	let started = false;
	const start = () => {
		if ( started ) {
			return;
		}
		if ( register() ) {
			started = true;
			window.acf?.addAction?.( 'change', refresh );
		}
	};
	if ( window.YoastSEO?.app ) {
		start();
	} else {
		window.jQuery?.( window ).on( 'YoastSEO:ready', start );
		window.addEventListener( 'YoastSEO:ready', start );
	}
}

if ( config.rankMath ) {
	window.wp?.hooks?.addFilter?.(
		'rank_math_content',
		'nfields/seo-analysis',
		( content ) => withFieldContent( content, fields() )
	);
	window.acf?.addAction?.( 'change', () =>
		window.rankMathEditor?.refresh?.( 'content' )
	);
}
