/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { TYPE_DESCRIPTIONS, typeDescription } from './typeDescriptions.js';

// Type keys listed in TYPE_OPTIONS of CollectionBuilder.js.
const source = readFileSync(
	new URL( '../CollectionBuilder.js', import.meta.url ),
	'utf8'
);
const block = source.match( /const TYPE_OPTIONS = \[([\s\S]*?)\]\.map/ )[ 1 ];
const types = [ ...block.matchAll( /\[ '([a-z_]+)',/g ) ].map(
	( m ) => m[ 1 ]
);

describe( 'type descriptions', () => {
	it( 'finds the builder types', () => {
		assert.ok( types.length >= 30 );
		assert.ok( types.includes( 'repeater' ) && types.includes( 'group' ) );
	} );

	it( 'has a description for every builder type', () => {
		for ( const type of types ) {
			assert.ok( typeDescription( type ), `missing: ${ type }` );
		}
	} );

	it( 'has no description for a type the builder lacks', () => {
		for ( const key of Object.keys( TYPE_DESCRIPTIONS ) ) {
			assert.ok( types.includes( key ), `unknown: ${ key }` );
		}
		assert.equal( typeDescription( 'nope' ), '' );
	} );
} );
