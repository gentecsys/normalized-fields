/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	blockMode,
	newBlockId,
	splitFields,
	valueOf,
	withValue,
} from './blockHelpers.js';

const field = { key: 'field_a', name: 'headline', type: 'text' };

describe( 'block helpers', () => {
	it( 'sets a value and keeps the field key beside it', () => {
		const old = { x: 1 };
		assert.deepEqual( withValue( old, field, 'Hi' ), {
			x: 1,
			headline: 'Hi',
			_headline: 'field_a',
		} );
		assert.deepEqual( old, { x: 1 } );
	} );

	it( 'reads a value', () => {
		assert.equal( valueOf( field, { headline: 'Yo' } ), 'Yo' );
		assert.equal( valueOf( field, undefined ), undefined );
	} );

	it( 'leaves Series and Group fields out of the editable list', () => {
		const { editable, skipped } = splitFields( [
			{
				fields: [
					field,
					{
						key: 'field_s',
						name: 's',
						type: 'repeater',
						sub_fields: [],
					},
				],
			},
			{
				fields: [
					{
						key: 'field_g',
						name: 'g',
						type: 'group',
						sub_fields: [],
					},
				],
			},
		] );
		assert.equal( editable.length, 1 );
		assert.equal( skipped.length, 2 );
	} );

	it( 'resolves the mode', () => {
		assert.equal( blockMode( { mode: 'edit' }, 'preview' ), 'edit' );
		assert.equal( blockMode( {}, 'auto' ), 'auto' );
		assert.equal( blockMode( { mode: 'bad' }, 'x' ), 'preview' );
	} );

	it( 'makes a block-shaped id', () => {
		assert.equal( newBlockId( 'ab-12-cd' ), 'block_ab12cd' );
	} );
} );
