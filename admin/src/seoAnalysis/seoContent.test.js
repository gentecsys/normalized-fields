/* eslint-disable vitest/no-import-node-test, camelcase -- plain node:test, no extra dev dependency; field definitions use snake_case keys. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fieldHtml, withFieldContent } from './seoContent.js';

test( 'text is escaped and wrapped, wysiwyg is kept', () => {
	assert.equal(
		fieldHtml( { type: 'text' }, 'a <b> & c' ),
		'<p>a &lt;b&gt; &amp; c</p>'
	);
	assert.equal( fieldHtml( { type: 'wysiwyg' }, '<p>Hi</p>' ), '<p>Hi</p>' );
	assert.equal( fieldHtml( { type: 'text' }, '  ' ), '' );
	assert.equal( fieldHtml( { type: 'number' }, 5 ), '' );
} );

test( 'series rows and group values are walked', () => {
	const subs = [
		{ key: 'f_a', type: 'text' },
		{ key: 'f_n', type: 'number' },
	];
	assert.equal(
		fieldHtml( { type: 'repeater', sub_fields: subs }, [
			{ f_a: 'one' },
			{ f_a: 'two', f_n: 3 },
			null,
		] ),
		'<p>one</p><p>two</p>'
	);
	assert.equal(
		fieldHtml( { type: 'group', sub_fields: subs }, { f_a: 'g' } ),
		'<p>g</p>'
	);
	assert.equal(
		fieldHtml( { type: 'repeater', sub_fields: subs }, false ),
		''
	);
} );

test( 'withFieldContent appends fields to existing content', () => {
	const f = ( type, v, sub_fields ) => ( {
		get: ( n ) => ( n === 'type' ? type : sub_fields ),
		val: () => v,
	} );
	assert.equal(
		withFieldContent( '<p>x</p>', [ f( 'text', 'y' ), f( 'url', 'z' ) ] ),
		'<p>x</p><p>y</p>'
	);
	assert.equal( withFieldContent( 'x', [] ), 'x' );
} );
