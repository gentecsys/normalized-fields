/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { rowLimitSummary } from './rowLimitSummary.js';

describe( 'rowLimitSummary', () => {
	it( 'says any number when unlimited', () => {
		assert.equal(
			rowLimitSummary( {} ),
			'Editors can add any number of rows'
		);
		assert.equal(
			rowLimitSummary( { min: '', max: 0 } ),
			'Editors can add any number of rows'
		);
	} );
	it( 'reads a range', () => {
		assert.equal(
			rowLimitSummary( { min: 1, max: 3 } ),
			'Editors can add 1 to 3 rows'
		);
	} );
	it( 'reads a maximum only', () => {
		assert.equal(
			rowLimitSummary( { max: '3' } ),
			'Editors can add up to 3 rows'
		);
		assert.equal(
			rowLimitSummary( { max: 1 } ),
			'Editors can add up to 1 row'
		);
	} );
	it( 'reads a minimum only and an exact count', () => {
		assert.equal(
			rowLimitSummary( { min: 2 } ),
			'Editors must add at least 2 rows'
		);
		assert.equal(
			rowLimitSummary( { min: 2, max: 2 } ),
			'Editors must add exactly 2 rows'
		);
	} );
} );
