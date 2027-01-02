// The list of pages for AI agents, in the format of https://llmstxt.org.
import { markdownUrl, topics } from '../../scripts/lib.mjs';
import current from '../generated/site.json';
import { groups } from '../pages.mjs';

const wiki = new Set( current.groups.flatMap( ( g ) => g.pages ) );
const about = ( p ) => ( wiki.has( p.id ) && topics( p.body ) ) || p.data.description;

export async function GET( { site } ) {
	const [ start, ...rest ] = await groups();
	const home = start.pages[ 0 ];
	const lists = rest.map(
		( g ) => `## ${ g.label }\n\n${ g.pages.map( ( p ) => `- [${ p.data.title }](${ markdownUrl( p.id, site.origin ) }): ${ about( p ) }` ).join( '\n' ) }\n`
	);
	return new Response( `# ${ home.data.title }

> ${ home.data.description }

Current version: ${ current.version }. Source code: https://github.com/gentecsys/normalized-fields

Every page of this site is also plain Markdown: replace the last slash of its address with \`.md\`. All pages in one file: ${ site.origin }/llms-full.txt

${ lists.join( '\n' ) }` );
}
