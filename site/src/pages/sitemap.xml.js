import { pageUrl } from '../../scripts/lib.mjs';
import { pages } from '../pages.mjs';

export async function GET( { site } ) {
	const urls = ( await pages() ).map( ( p ) => `\t<url><loc>${ pageUrl( p.id, site.origin ) }</loc></url>\n` ).join( '' );
	return new Response( `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${ urls }</urlset>\n` );
}
