/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { displayFormat, displayText } from './dateDisplay.js';

describe( 'date display format', () => {
	it( 'resolves field, then global, then ACF default', () => {
		assert.equal( displayFormat( { type: 'text' } ), '' );
		assert.equal( displayFormat( { type: 'date_picker' } ), 'd/m/Y' );
		globalThis.window = {
			nfieldsAdmin: {
				site: { dateFormats: { date: { display: 'Y-m-d' } } },
			},
		};
		try {
			assert.equal( displayFormat( { type: 'date_picker' } ), 'Y-m-d' );
			assert.equal(
				displayFormat( {
					type: 'date_picker',
					display_format: 'j.n.Y',
				} ),
				'j.n.Y'
			);
		} finally {
			delete globalThis.window;
		}
	} );

	it( 'formats stored values and ignores empty ones', () => {
		assert.equal(
			displayText( { type: 'date_picker' }, '20261215' ),
			'15/12/2026'
		);
		assert.equal(
			displayText(
				{ type: 'time_picker', display_format: 'H:i' },
				'14:05:00'
			),
			'14:05'
		);
		assert.equal( displayText( { type: 'date_picker' }, '' ), '' );
		assert.equal( displayText( { type: 'time_picker' }, '' ), '' );
	} );
} );
