// Write the wiki pages, the version and the sidebar into the site. Runs before every build.
// NFIELDS_WIKI_DIR: use this copy of the wiki instead of cloning it. GITHUB_TOKEN: optional, for the releases request.
import { execFileSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import * as lib from './lib.mjs';

const SITE = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const REPO = 'gentecsys/normalized-fields';
const DOCS = join( SITE, 'src/content/docs' );
const GENERATED = join( SITE, 'src/generated' );
const PICTURES = join( SITE, '../.wordpress-org' );

function wiki() {
	if ( process.env.NFIELDS_WIKI_DIR ) {
		return process.env.NFIELDS_WIKI_DIR;
	}
	const dir = join( SITE, '.cache/wiki' );
	rmSync( dir, { recursive: true, force: true } );
	mkdirSync( dirname( dir ), { recursive: true } );
	execFileSync( 'git', [ 'clone', '--quiet', '--depth=1', `https://github.com/${ REPO }.wiki.git`, dir ], { stdio: 'inherit' } );
	return dir;
}

/** The newest published release; without one, or without network outside CI, the plugin header's version. */
async function release( header ) {
	const none = { version: header.version, date: '', url: `https://github.com/${ REPO }/releases`, released: false };
	try {
		const token = process.env.GITHUB_TOKEN;
		const response = await fetch( `https://api.github.com/repos/${ REPO }/releases?per_page=10`, {
			headers: { Accept: 'application/vnd.github+json', ...( token ? { Authorization: `Bearer ${ token }` } : {} ) },
			signal: AbortSignal.timeout( 15000 ),
		} );
		if ( ! response.ok ) {
			throw new Error( `GitHub answered ${ response.status }` );
		}
		const newest = ( await response.json() ).find( ( r ) => ! r.draft );
		return newest
			? { version: newest.tag_name.replace( /^v/, '' ), date: newest.published_at.slice( 0, 10 ), url: newest.html_url, released: true }
			: none;
	} catch ( error ) {
		if ( process.env.CI ) {
			throw error; // A deploy must not show a wrong version.
		}
		console.warn( `Releases not read (${ error.message }); using the plugin header.` );
		return none;
	}
}

const page = ( data, body ) =>
	`---\n${ Object.entries( data ).map( ( [ k, v ] ) => `${ k }: ${ JSON.stringify( v ) }` ).join( '\n' ) }\n---\n\n${ body.trim() }\n`;

const dir = wiki();
const names = readdirSync( dir ).filter( ( f ) => f.endsWith( '.md' ) && ! f.startsWith( '_' ) ).map( ( f ) => f.slice( 0, -3 ) );
const known = new Set( names.map( lib.slugOf ) );
const read = ( name ) => readFileSync( join( dir, `${ name }.md` ), 'utf8' ).replace( /\r\n/g, '\n' );
const header = lib.pluginHeader( readFileSync( join( SITE, '../normalized-fields.php' ), 'utf8' ) );
const current = await release( header );
const rows = lib.requirements( read( 'Installation-and-Requirements' ) );
lib.sameRequirements( rows, header );

// Only what an earlier run wrote is removed; the examples stay.
mkdirSync( DOCS, { recursive: true } );
for ( const f of readdirSync( DOCS ) ) {
	if ( f.endsWith( '.md' ) ) {
		rmSync( join( DOCS, f ) );
	}
}
rmSync( GENERATED, { recursive: true, force: true } );
mkdirSync( join( GENERATED, 'screenshots' ), { recursive: true } );
const pictures = readdirSync( PICTURES ).filter( ( f ) => f.endsWith( '.png' ) );
for ( const f of pictures ) {
	copyFileSync( join( PICTURES, f ), join( GENERATED, 'screenshots', f ) );
}

for ( const name of names ) {
	const slug = lib.slugOf( name );
	const { title, body } = lib.heading( read( name ), lib.titleOf( name ) );
	let text = lib.screenshots( lib.links( lib.callouts( body ), known ), ( f ) => pictures.includes( f ) );
	const editUrl = `https://github.com/${ REPO }/wiki/${ name }/_edit`;
	if ( slug === 'home' ) {
		// The banner says what the callout says; the hero says what the first paragraph says.
		text = text.replace( /^[\s\S]*?(?=^## )/m, '' );
		writeFileSync(
			join( DOCS, 'index.md' ),
			page(
				{
					title: 'Normalized Fields',
					description: 'ACF-compatible custom fields for WordPress, kept in typed and indexed tables, so filtered and sorted lists stay fast on large sites.',
					template: 'splash',
					head: [ { tag: 'title', content: 'Normalized Fields: ACF-compatible custom fields that stay fast' } ],
					editUrl,
					hero: {
						title: 'Custom fields that stay fast',
						tagline: 'Keep your ACF templates. Normalized Fields stores the values in typed, indexed tables, so lists, filters and relationships answer in milliseconds, at a million posts too.',
						actions: [
							{ text: 'Install', link: '/installation-and-requirements/', icon: 'right-arrow' },
							{ text: 'See examples', link: '/examples/', variant: 'secondary' },
							{ text: `${ current.released ? 'Release notes' : 'Releases' }`, link: current.url, variant: 'minimal', icon: 'external' },
						],
					},
				},
				text
			)
		);
		continue;
	}
	if ( name === 'Installation-and-Requirements' ) {
		const box = Object.entries( rows ).slice( 0, 3 ).map( ( [ k, v ] ) => `- **${ k }:** ${ v }` ).join( '\n' );
		text = `:::note[Requirements of ${ current.version }]\n${ box }\n:::\n\n${ text }`;
	}
	writeFileSync( join( DOCS, `${ slug }.md` ), page( { title, description: lib.description( text ), editUrl }, text ) );
}

const groups = lib.sidebar( read( '_Sidebar' ) );
const listed = new Set( groups.flatMap( ( g ) => g.pages ) );
const missing = [ ...listed ].filter( ( s ) => ! known.has( s ) );
if ( missing.length ) {
	throw new Error( `_Sidebar.md lists pages that do not exist: ${ missing.join( ', ' ) }` );
}
const more = [ ...known ].filter( ( s ) => s !== 'home' && ! listed.has( s ) ).sort();
if ( more.length ) {
	groups.push( { label: 'More', pages: more } );
}
writeFileSync(
	join( GENERATED, 'site.json' ),
	JSON.stringify( { ...current, stable: lib.isStable( current.version ), groups, footer: existsSync( join( dir, '_Footer.md' ) ) ? read( '_Footer' ).trim() : '' }, null, '\t' )
);
console.log( `${ names.length } wiki pages, version ${ current.version }${ current.released ? '' : ' (not released)' }.` );
