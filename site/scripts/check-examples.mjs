// Check the code in the examples: PHP parses, and every NF or ACF function, builder method, hook and command exists in the plugin.
import { spawnSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { blocks, names } from './lib.mjs';

const SITE = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const SRC = join( SITE, '../src' );
const DIR = join( SITE, 'src/content/docs/examples' );

const source = readdirSync( SRC, { recursive: true } )
	.filter( ( f ) => f.endsWith( '.php' ) )
	.map( ( f ) => readFileSync( join( SRC, f ), 'utf8' ) )
	.join( '\n' );
const builder = readFileSync( join( SRC, 'Query/Builder.php' ), 'utf8' ) + readFileSync( join( SRC, 'Query/RowBuilder.php' ), 'utf8' );

const exists = {
	function: ( n ) => source.includes( `function ${ n }(` ),
	method: ( n ) => builder.includes( `public function ${ n }(` ),
	hook: ( n ) => source.includes( `'${ n }'` ) || source.includes( `"${ n }"` ),
	command: ( n ) => source.includes( `'nfields ${ n }'` ),
};

let count = 0;
const problems = [];
for ( const file of readdirSync( DIR ).filter( ( f ) => f.endsWith( '.md' ) ) ) {
	for ( const block of blocks( readFileSync( join( DIR, file ), 'utf8' ) ) ) {
		count++;
		if ( block.lang === 'php' ) {
			const run = spawnSync( 'php', [ '-l' ], { input: block.code, encoding: 'utf8' } );
			if ( run.error ) {
				throw run.error;
			}
			if ( run.status !== 0 ) {
				problems.push( `${ file }:${ block.line } ${ ( run.stdout + run.stderr ).trim() }` );
			}
		}
		for ( const [ kind, name ] of names( block ) ) {
			if ( ! exists[ kind ]( name ) ) {
				problems.push( `${ file }:${ block.line } unknown ${ kind } ${ name }` );
			}
		}
	}
}
if ( problems.length ) {
	console.error( problems.join( '\n' ) );
	process.exit( 1 );
}
console.log( `${ count } code blocks in the examples are valid.` );
