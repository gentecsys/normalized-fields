/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './aiBulkHelpers.js';

const view = ( extra = {} ) => ( {
	id: 'abc',
	status: 'running',
	paused: false,
	progress: {},
	stopped: '',
	can_undo: false,
	...extra,
} );

test( 'accepts only a run view', () => {
	assert.equal( h.isRunView( view() ), true );
	assert.equal( h.isRunView( { code: 'x' } ), false );
	assert.equal( h.isRunView( { ...view(), progress: null } ), false );
} );

test( 'keeps checking only while a run is working', () => {
	assert.equal( h.isWorking( view() ), true );
	assert.equal( h.isWorking( view( { paused: true } ) ), false );
	assert.equal( h.isWorking( view( { status: 'done' } ) ), false );
	assert.equal( h.isWorking( null ), false );
} );

test( 'offers the right buttons', () => {
	assert.deepEqual( h.actionsFor( view() ), {
		pause: true,
		resume: false,
		undo: false,
	} );
	assert.equal( h.actionsFor( view( { paused: true } ) ).resume, true );
	const off = view( {
		status: 'done',
		stopped: 'nfields_ai_unavailable',
		can_undo: true,
	} );
	assert.deepEqual( h.actionsFor( off ), {
		pause: false,
		resume: true,
		undo: true,
	} );
	const done = view( { status: 'done', stopped: 'complete' } );
	assert.equal( h.actionsFor( done ).resume, false );
	assert.equal( h.actionsFor( done ).undo, false );
} );

test( 'builds the request body', () => {
	const body = h.runBody( {
		postType: 'post',
		fields: [ 'summary' ],
		template: 'x',
		limit: '12',
		budget: '',
		overwrite: false,
	} );
	assert.equal( body.limit, 12 );
	assert.equal( body.token_budget, 0 );
	assert.equal( body.overwrite, false );
} );

test( 'needs a post type, a field and a template', () => {
	const form = { postType: 'post', fields: [ 'a' ], template: ' t ' };
	assert.equal( h.canSend( form ), true );
	assert.equal( h.canSend( { ...form, fields: [] } ), false );
	assert.equal( h.canSend( { ...form, template: '  ' } ), false );
	assert.equal( h.canSend( { ...form, postType: '' } ), false );
} );

test( 'adds placeholders and shows values', () => {
	assert.equal( h.addPlaceholder( '', 'a' ), '{a}' );
	assert.equal( h.addPlaceholder( 'Sum', 'a' ), 'Sum {a}' );
	assert.equal( h.addPlaceholder( 'Sum ', 'a' ), 'Sum {a}' );
	assert.equal( h.valueText( 'x' ), 'x' );
	assert.equal( h.valueText( 5 ), '5' );
} );
