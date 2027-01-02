// Conversion of the GitHub wiki to Starlight pages. No file or network access here, so the tests can call it directly.

/** Site path of a wiki page: "WP_Query-and-Timber" and "WP_Query and Timber" give "wp-query-and-timber". */
export const slugOf = ( page ) =>
	page
		.trim()
		.toLowerCase()
		.replace( /[\s_]+/g, '-' );

export const titleOf = ( page ) => page.trim().replace( /-/g, ' ' );

/** Run a function on the text outside fenced code blocks and inline code. */
export function outsideCode( markdown, change ) {
	return markdown
		.split( /(^```[\s\S]*?^```[^\n]*$|`[^`\n]+`)/m )
		.map( ( part, i ) => ( i % 2 ? part : change( part ) ) )
		.join( '' );
}

const ASIDES = {
	NOTE: 'note',
	TIP: 'tip',
	IMPORTANT: 'note',
	WARNING: 'caution',
	CAUTION: 'danger',
};

/** GitHub callouts (`> [!NOTE]`) to Starlight asides. */
export function callouts( markdown ) {
	return markdown.replace(
		/^> \[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\][ \t]*\n((?:^>.*(?:\n|$))*)/gm,
		( all, kind, body ) =>
			`:::${ ASIDES[ kind ] }\n${ body.replace( /^> ?/gm, '' ).trim() }\n:::\n`
	);
}

/** Wiki links to site links. `known` holds the site path of every page; an unknown page is an error. */
export function links( markdown, known ) {
	return outsideCode( markdown, ( text ) =>
		text.replace( /\[\[([^\]]+)\]\]/g, ( all, inner ) => {
			const parts = inner.split( /\\?\|/ );
			const [ page, anchor ] = parts.at( -1 ).split( '#' );
			const slug = slugOf( page );
			if ( ! known.has( slug ) ) {
				throw new Error( `Link to a page that is not in the wiki: ${ all }` );
			}
			const label = parts.length > 1 ? parts[ 0 ] : titleOf( page );
			const path = slug === 'home' ? '/' : `/${ slug }/`;
			return `[${ label }](${ path }${ anchor ? `#${ anchor }` : '' })`;
		} )
	);
}

/**
 * Pictures the wiki takes from the repository's .wordpress-org folder, as local files, which Astro resizes. `has` tells
 * whether a file exists; a missing one is an error. Links to the full picture stay.
 */
export function screenshots( markdown, has ) {
	return markdown.replace(
		/(!\[[^\]]*\]\()https:\/\/raw\.githubusercontent\.com\/gentecsys\/normalized-fields\/main\/\.wordpress-org\/([\w.-]+)\)/g,
		( all, start, file ) => {
			if ( ! has( file ) ) {
				throw new Error( `The wiki shows a picture that is not in .wordpress-org: ${ file }` );
			}
			return `${ start }../../generated/screenshots/${ file })`;
		}
	);
}

/** Split off the first `# Heading`, which Starlight takes from the frontmatter. */
export function heading( markdown, fallback ) {
	const found = markdown.match( /^\s*# (.+)\n+/ );
	return found
		? { title: found[ 1 ].trim(), body: markdown.slice( found[ 0 ].length ) }
		: { title: fallback, body: markdown };
}

/** First sentence of the page as its description. */
export function description( body ) {
	const line = body
		.split( '\n' )
		.find( ( l ) => /^[A-Z*`]/.test( l ) && ! l.startsWith( '```' ) && ! l.startsWith( '**Status' ) );
	const plain = ( line ?? '' )
		.replace( /\[([^\]]+)\]\([^)]*\)/g, '$1' )
		.replace( /[*`]/g, '' );
	return plain.length > 160 ? `${ plain.slice( 0, 157 ).replace( /\s\S*$/, '' ) }…` : plain;
}

/** Sidebar groups from _Sidebar.md: a bold line starts a group, list items are its pages. */
export function sidebar( markdown ) {
	const groups = [];
	for ( const line of markdown.split( '\n' ) ) {
		const group = line.match( /^\*\*([^*[\]]+)\*\*/ );
		const item = line.match( /^- \[\[([^\]|#]+)\]\]/ );
		if ( group ) {
			groups.push( { label: group[ 1 ].trim(), pages: [] } );
		} else if ( item && groups.length ) {
			groups.at( -1 ).pages.push( slugOf( item[ 1 ] ) );
		}
	}
	return groups;
}

/** Version and requirements from the plugin's main file. */
export function pluginHeader( php ) {
	const read = ( name ) => php.match( new RegExp( `^ \\* ${ name }:\\s*(.+)$`, 'm' ) )?.[ 1 ].trim() ?? '';
	return {
		version: read( 'Version' ),
		wordpress: read( 'Requires at least' ),
		php: read( 'Requires PHP' ),
	};
}

/** Rows of the wiki's requirements table, by first column. */
export function requirements( markdown ) {
	const section = markdown.split( /^## Requirements$/m )[ 1 ]?.split( /^## /m )[ 0 ] ?? '';
	const rows = {};
	for ( const m of section.matchAll( /^\| ([A-Z][^|]*) \| (.+) \|$/gm ) ) {
		rows[ m[ 1 ].trim() ] = m[ 2 ].trim();
	}
	return rows;
}

/** Stop when the wiki and the plugin header name different minimums. */
export function sameRequirements( rows, header ) {
	for ( const [ row, want ] of [ [ 'WordPress', header.wordpress ], [ 'PHP', header.php ] ] ) {
		const has = rows[ row ]?.match( /\d+(\.\d+)*/ )?.[ 0 ];
		if ( ! want || has !== want ) {
			throw new Error( `The wiki says ${ row } ${ has ?? '(nothing)' }, the plugin header ${ want || '(nothing)' }.` );
		}
	}
}

export const isStable = ( version ) => ! version.includes( '-' ) && ! version.startsWith( '0.' );

/** Entries of KnownIntegrations::all(). */
export function integrations( php ) {
	return [ ...php.matchAll( /self::entry\( '([^']+)', self::AREA_(\w+), array\( ([^)]*) \), array\( ([^)]*) \), '([^']*)' \)/g ) ].map(
		( m ) => ( { label: m[ 1 ], area: m[ 2 ].toLowerCase(), cover: m[ 4 ].match( /[a-z]+/g ), adapter: m[ 5 ] } )
	);
}

/** Fenced code blocks with their language and line. */
export function blocks( markdown ) {
	return [ ...markdown.matchAll( /^```(\w+)[^\n]*\n([\s\S]*?)^```$/gm ) ].map( ( m ) => ( {
		lang: m[ 1 ],
		code: m[ 2 ],
		line: markdown.slice( 0, m.index ).split( '\n' ).length,
	} ) );
}

/** Names a code block takes from the plugin: [ kind, name ] pairs. */
export function names( { lang, code } ) {
	const found = [];
	const add = ( kind, pattern ) => {
		for ( const m of code.matchAll( pattern ) ) {
			found.push( [ kind, m[ 1 ] ] );
		}
	};
	if ( lang === 'php' ) {
		add( 'function', /(?<![\w>$:'])((?:nfields|acf)_\w+)\s*\(/g );
		add( 'hook', /add_(?:action|filter)\(\s*'(nfields(?:\/|_)[^']+)'/g );
		if ( code.includes( 'nfields_query(' ) ) {
			add( 'method', /->((?:where|orderBy|limit|offset|paginate|after|cursor|chunk|facets|values|ids|count|toSql|wp_query|posts)\w*)\s*\(/g );
		}
	}
	if ( lang === 'bash' ) {
		add( 'command', /\bwp nfields ([a-z-]+)/g );
	}
	return found;
}

/** Address of a page (`examples/hooks`), and of its Markdown copy. */
export const pageUrl = ( id, site ) => `${ site }/${ id === 'index' ? '' : `${ id }/` }`;
export const markdownUrl = ( id, site ) => `${ site }/${ id }.md`;

/** Starlight asides back to quotes, which any Markdown reader knows. */
export function quotes( markdown ) {
	let fence = false;
	let aside = false;
	const out = [];
	for ( const line of markdown.split( '\n' ) ) {
		const start = ! fence && line.match( /^:::(\w+)(?:\[(.+)\])?\s*$/ );
		if ( start ) {
			aside = true;
			out.push( `> **${ start[ 2 ] ?? start[ 1 ][ 0 ].toUpperCase() + start[ 1 ].slice( 1 ) }**`, '>' );
		} else if ( aside && ! fence && /^:::\s*$/.test( line ) ) {
			aside = false;
		} else {
			fence = /^```/.test( line ) ? ! fence : fence;
			out.push( aside ? `> ${ line }`.trimEnd() : line );
		}
	}
	return out.join( '\n' );
}

/** A page as plain Markdown: full addresses, links to the other Markdown copies, no Starlight syntax. */
export function plainPage( { id, title, description: summary, body }, site ) {
	const text = outsideCode( quotes( body ), ( part ) =>
		part
			.replace( /\]\((?:\.\.\/)+generated\/screenshots\//g, '](https://raw.githubusercontent.com/gentecsys/normalized-fields/main/.wordpress-org/' )
			.replaceAll( `](${ site }/`, '](/' )
			.replace( /\]\(\/(?:([\w/-]+)\/)?(#[^)]*)?\)/g, ( all, page, anchor ) => `](${ markdownUrl( page ?? 'index', site ) }${ anchor ?? '' })` )
			.replace( /\]\(\//g, `](${ site }/` )
	);
	return `# ${ title }\n\n${ summary ? `> ${ summary }\n\n` : '' }Source: ${ pageUrl( id, site ) }\n\n${ text.trim() }\n`;
}

/** The `## headings` of a page, or else its `### headings`, on one line: a wiki page has no description of its own, and its first sentence says too little. */
export function topics( markdown ) {
	const text = markdown.replace( /^```[\s\S]*?^```[^\n]*$/gm, '' );
	const found = [ /^## (.+)$/gm, /^### (.+)$/gm ].map( ( level ) => [ ...text.matchAll( level ) ] ).find( ( list ) => list.length ) ?? [];
	return found.map( ( m ) => m[ 1 ].replace( /\[([^\]]+)\]\([^)]*\)/g, '$1' ).trim() ).join( '; ' );
}
