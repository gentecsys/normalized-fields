/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './backendHelpers.js';

test( 'the password row never shows a value', () => {
	const rows = h.settingRows( {
		password: { source: 'environment', value: 'secret' },
		host: { source: 'constant', value: 'db.example.com' },
	} );
	assert.equal(
		rows.find( ( r ) => r.key === 'password' ).value,
		'Set (hidden)'
	);
	assert.ok( ! JSON.stringify( rows ).includes( 'secret' ) );
	assert.equal(
		rows.find( ( r ) => r.key === 'host' ).value,
		'db.example.com'
	);
} );

test( 'settingRows copes with an empty answer', () => {
	const rows = h.settingRows( undefined );
	assert.equal( rows.length, 8 );
	assert.ok( rows.every( ( r ) => r.source === 'Default' ) );
	assert.equal( rows.find( ( r ) => r.key === 'password' ).value, 'Not set' );
} );

test( 'sourceLabel falls back to the default label', () => {
	assert.equal( h.sourceLabel( 'nope' ), 'Default' );
	assert.equal( h.sourceLabel( 'url' ), 'NFIELDS_PGSQL_URL' );
} );

test( 'backendBadge tells backends and problems apart', () => {
	assert.equal( h.backendBadge( { backend: 'mysql' } ).tone, 'success' );
	assert.equal(
		h.backendBadge( { error: 'x', backend: 'mysql' } ).tone,
		'error'
	);
	assert.equal(
		h.backendBadge( { backend: 'pgsql', breaker: { open: true } } ).tone,
		'error'
	);
	assert.equal(
		h.backendBadge( { backend: 'pgsql', breaker: { open: false } } ).label,
		'PostgreSQL'
	);
} );

test( 'breakerText describes each state', () => {
	assert.equal( h.breakerText( null ), '' );
	assert.equal(
		h.breakerText( { open: false, failures: 0, retry_in: 0 } ),
		'No recent failures.'
	);
	assert.ok(
		h
			.breakerText( { open: false, failures: 2, retry_in: 0 } )
			.includes( '2' )
	);
	assert.ok(
		h
			.breakerText( { open: true, failures: 5, retry_in: 30 } )
			.includes( '30 seconds' )
	);
} );

test( 'copyStateText names the three states', () => {
	assert.ok( h.copyStateText( 'ok' ).includes( 'read from the database' ) );
	assert.ok( h.copyStateText( 'snapshot' ).includes( 'last saved copy' ) );
	assert.ok( h.copyStateText( 'none' ).includes( 'no saved copy' ) );
} );

test( 'testText shows latency or the message', () => {
	assert.equal(
		h.testText( { ok: true, latency_ms: 4.2, message: '' } ),
		'Connected in 4.2 ms.'
	);
	assert.equal(
		h.testText( { ok: false, latency_ms: null, message: 'No answer.' } ),
		'No answer.'
	);
	assert.equal( h.testText( null ), '' );
} );

test( 'snippetBody sends only typed values', () => {
	assert.deepEqual(
		h.snippetBody( { provider: 'neon', host: ' h ', port: '', user: 'u' } ),
		{ provider: 'neon', host: 'h', user: 'u' }
	);
} );

test( 'copy progress reads clearly in each state', () => {
	assert.equal( h.copyBadge( null ).tone, 'neutral' );
	assert.equal( h.copyBadge( { ok: true } ).tone, 'success' );
	assert.equal( h.copyBadge( { status: 'done', ok: false } ).tone, 'error' );
	assert.equal( h.copyBadge( { status: 'queued' } ).tone, 'info' );
	const running = {
		status: 'queued',
		phase: 'verify',
		table: 3,
		tables: 10,
		rows: 120,
	};
	assert.match( h.copyProgressText( running ), /Comparing: table 4 of 10/ );
	assert.equal( h.copyPercent( running ), 65 );
	assert.equal( h.copyPercent( { status: 'done', tables: 10 } ), 100 );
	assert.equal( h.copyActive( running ), true );
	assert.equal( h.copyActive( { status: 'done' } ), false );
	assert.match(
		h.copyProgressText( { ok: true, rows: 7, status: 'done' } ),
		/zero mismatches/
	);
	assert.equal(
		h.copyProgressText( { error: 'Writes are not paused.' } ),
		'Writes are not paused.'
	);
} );

test( 'a copy is blocked until PostgreSQL is set and writes are paused', () => {
	assert.match(
		h.copyBlocker( { configured: false, paused: true, outbox: 0 } ),
		/not configured/
	);
	assert.match(
		h.copyBlocker( { configured: true, paused: false, outbox: 0 } ),
		/not paused/
	);
	assert.match(
		h.copyBlocker( { configured: true, paused: true, outbox: 2 } ),
		/outbox/
	);
	assert.equal(
		h.copyBlocker( { configured: true, paused: true, outbox: 0 } ),
		''
	);
	assert.equal( h.cutoverSteps( 'to-mysql' ).length, 3 );
	assert.notDeepEqual(
		h.cutoverSteps( 'to-mysql' ),
		h.cutoverSteps( 'from-mysql' )
	);
} );
