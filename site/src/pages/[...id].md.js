// Every page as plain Markdown, at its own address with .md: /query-builder.md.
import { plainPage } from '../../scripts/lib.mjs';
import { pages, source } from '../pages.mjs';

export const getStaticPaths = async () => ( await pages() ).map( ( p ) => ( { params: { id: p.id }, props: source( p ) } ) );

export const GET = ( { props, site } ) => new Response( plainPage( props, site.origin ) );
