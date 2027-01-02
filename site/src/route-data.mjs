// Tells AI agents where the Markdown copy of a page is.
import { defineRouteMiddleware } from '@astrojs/starlight/route-data';
import { markdownUrl } from '../scripts/lib.mjs';

export const onRequest = defineRouteMiddleware( ( { locals, site } ) => {
	const { entry, head } = locals.starlightRoute;
	if ( entry.id !== '404' ) {
		const href = markdownUrl( entry.id || 'index', site.origin );
		head.push( { tag: 'link', attrs: { rel: 'alternate', type: 'text/markdown', href }, content: '' } );
	}
} );
