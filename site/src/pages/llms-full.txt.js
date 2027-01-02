// All pages in one file, for AI agents.
import { plainPage } from '../../scripts/lib.mjs';
import { pages, source } from '../pages.mjs';

export const GET = async ( { site } ) =>
	new Response( ( await pages() ).map( ( p ) => plainPage( source( p ), site.origin ) ).join( '\n---\n\n' ) );
