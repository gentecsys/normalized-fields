// The pages in reading order, for the sitemap and the files for AI agents.
import { getCollection } from 'astro:content';
import site from './generated/site.json';

/** Groups of pages as in the sidebar: [ { label, pages } ]. The start page comes first, without a label. */
export async function groups() {
	const all = ( await getCollection( 'docs' ) ).filter( ( p ) => ! p.data.draft && p.id !== '404' );
	const order = ( p ) => p.data.sidebar?.order ?? Infinity;
	const under = ( directory ) =>
		all
			.filter( ( p ) => p.id === directory || p.id.startsWith( `${ directory }/` ) )
			.sort( ( a, b ) => ( order( a ) === order( b ) ? a.id.localeCompare( b.id ) : order( a ) - order( b ) ) );
	const list = [
		{ label: '', pages: all.filter( ( p ) => p.id === 'index' ) },
		...site.groups.map( ( g ) => ( { label: g.label, pages: g.pages.map( ( id ) => all.find( ( p ) => p.id === id ) ) } ) ),
		{ label: 'Examples', pages: under( 'examples' ) },
		{ label: 'Articles', pages: under( 'articles' ) },
	];
	const listed = new Set( list.flatMap( ( g ) => g.pages ) );
	const missing = all.filter( ( p ) => ! listed.has( p ) );
	if ( missing.length ) {
		throw new Error( `Pages in no group: ${ missing.map( ( p ) => p.id ).join( ', ' ) }` );
	}
	return list;
}

export const pages = async () => ( await groups() ).flatMap( ( g ) => g.pages );

export const source = ( p ) => ( { id: p.id, title: p.data.title, description: p.data.description, body: p.body } );
