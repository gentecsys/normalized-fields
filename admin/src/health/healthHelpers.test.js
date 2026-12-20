/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './healthHelpers.js';

const base = () => ( {
	schema: { installed: 12, current: 12, up_to_date: true, resync: null },
	cron: { disabled: false, next: null, late: false },
	jobs: [],
	cache: { counters: true, object_cache: true, apcu: false },
	slots: { count: { size: 2, share: 1 }, list: { size: 4, share: 2 } },
} );

const tone = ( checks, id ) => checks.find( ( c ) => c.id === id )?.tone;

test( 'nothing to show before the answer arrives', () => {
	assert.deepEqual( h.buildChecks( null ), [] );
} );

test( 'a healthy site has only green checks', () => {
	const checks = h.buildChecks( base() );
	assert.deepEqual(
		checks.map( ( c ) => c.id ),
		[ 'schema', 'jobs', 'cron', 'cache', 'slots' ]
	);
	assert.ok( checks.every( ( c ) => c.tone === 'success' ) );
} );

test( 'a schema that is behind is an error, and a failed upgrade says so', () => {
	const data = base();
	data.schema = { installed: 11, current: 12, up_to_date: false };
	assert.equal( tone( h.buildChecks( data ), 'schema' ), 'error' );
	data.schema.failed = true;
	const check = h.buildChecks( data ).find( ( c ) => c.id === 'schema' );
	assert.match( check.label, /failed/i );
} );

test( 'skipped saves add a re-sync check', () => {
	const data = base();
	data.schema.resync = { count: 3, all: false };
	assert.equal( tone( h.buildChecks( data ), 'resync' ), 'warning' );
} );

test( 'failed jobs are errors and running jobs are warnings', () => {
	const data = base();
	data.jobs = [ { status: 'done' }, { status: 'queued' } ];
	assert.equal( tone( h.buildChecks( data ), 'jobs' ), 'warning' );
	data.jobs.push( { status: 'failed' } );
	assert.equal( tone( h.buildChecks( data ), 'jobs' ), 'error' );
	assert.deepEqual( h.jobCounts( data.jobs ), {
		active: 1,
		failed: 1,
		done: 1,
	} );
} );

test( 'cron that runs late and a missing counter store are warnings', () => {
	const data = base();
	data.cron = { disabled: false, next: 1000, late: true };
	data.cache = { counters: false };
	const checks = h.buildChecks( data );
	assert.equal( tone( checks, 'cron' ), 'warning' );
	assert.equal( tone( checks, 'cache' ), 'warning' );
} );

test( 'timestamps are in seconds', () => {
	assert.equal( h.whenSeconds( 0 ), '' );
	assert.notEqual( h.whenSeconds( 1766000000 ), '' );
} );

test( 'a slot count of zero is a warning', () => {
	const data = base();
	data.slots.list.size = 0;
	assert.equal( tone( h.buildChecks( data ), 'slots' ), 'warning' );
} );
