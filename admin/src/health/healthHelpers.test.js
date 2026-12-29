/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './healthHelpers.js';

const slot = ( over = {} ) => ( {
	label: 'Products',
	used: 3,
	missing: [],
	full: [],
	filled: 0,
	...over,
} );

const base = () => ( {
	schema: { installed: 12, current: 12, up_to_date: true, resync: null },
	cron: { disabled: false, next: null, late: false },
	jobs: [],
	cache: { counters: true, object_cache: true, apcu: false },
	limits: { count: 2, list: 4 },
	slots: [ slot() ],
} );

const tone = ( checks, id ) => checks.find( ( c ) => c.id === id )?.tone;

test( 'nothing to show before the answer arrives', () => {
	assert.deepEqual( h.buildChecks( null ), [] );
} );

test( 'a healthy site has only green checks', () => {
	const checks = h.buildChecks( base() );
	assert.deepEqual(
		checks.map( ( c ) => c.id ),
		[ 'schema', 'jobs', 'cron', 'limits', 'slots' ]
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

test( 'failed jobs are errors, running jobs are normal', () => {
	const data = base();
	data.jobs = [ { status: 'done' }, { status: 'queued' } ];
	assert.equal( tone( h.buildChecks( data ), 'jobs' ), 'neutral' );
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
	assert.equal( tone( checks, 'limits' ), 'warning' );
} );

test( 'timestamps are in seconds', () => {
	assert.equal( h.whenSeconds( 0 ), '' );
	assert.notEqual( h.whenSeconds( 1766000000 ), '' );
} );

test( 'no expensive queries at all is a warning', () => {
	const data = base();
	data.limits.list = 0;
	assert.equal( tone( h.buildChecks( data ), 'limits' ), 'warning' );
} );

test( 'late jobs show although WP-Cron is switched off for visitors', () => {
	const data = base();
	data.cron = { disabled: true, next: null, late: false };
	assert.equal( tone( h.buildChecks( data ), 'cron' ), 'neutral' );
	data.cron = { disabled: true, next: 1000, late: true };
	const check = h.buildChecks( data ).find( ( c ) => c.id === 'cron' );
	assert.equal( check.tone, 'warning' );
	assert.match( check.text, /no system cron/ );
} );

test( 'query columns', () => {
	const check = ( ...slots ) =>
		h.buildChecks( { ...base(), slots } ).find( ( c ) => c.id === 'slots' );
	assert.equal( check().label, 'None needed' );
	assert.match( check( slot(), slot() ).text, /^6 fields/ );
	assert.equal( check( slot( { filled: 2 } ) ).tone, 'neutral' );
	assert.match(
		check( slot(), slot( { label: 'Pages', full: [ 'a', 'b' ] } ) ).text,
		/\(Pages: a, b\)/
	);
	const missing = check( slot( { missing: [ 'a' ], full: [ 'b' ] } ) );
	assert.equal( missing.command, 'wp nfields pivot sync' );
	assert.equal( missing.tone, 'warning' );
} );

test( 'no mirror check when no field is mirrored', () => {
	assert.equal(
		h
			.buildChecks( { ...base(), mirror: {} } )
			.some( ( c ) => c.id === 'mirror' ),
		false
	);
} );

test( 'mirror check lists fields with rows and warns on drift', () => {
	const fields = [ { key: 'field_a', name: 'book_title', rows: 12 } ];
	const check = ( last ) =>
		h
			.buildChecks( { ...base(), mirror: { fields, last } } )
			.find( ( c ) => c.id === 'mirror' );
	assert.match( check( null ).text, /book_title \(12 copies\)/ );
	assert.equal( check( null ).tone, 'neutral' );
	const clean = { time: 1, fix: false, checked: 12, drifted: 0, fixed: 0 };
	assert.equal( check( clean ).tone, 'success' );
	assert.equal( check( clean ).command, undefined );
	const drift = check( { ...clean, drifted: 2 } );
	assert.equal( drift.tone, 'warning' );
	assert.match( drift.text, /2 copies differ/ );
	assert.match( drift.command, /mirror_drift --args='\{"fix":true\}'/ );
} );

test( 'mirror check counts one copy in the singular', () => {
	const fields = [ { key: 'field_a', name: 'book_title', rows: 1 } ];
	const last = { time: 1, fix: false, checked: 1, drifted: 1, fixed: 0 };
	const c = h
		.buildChecks( { ...base(), mirror: { fields, last } } )
		.find( ( x ) => x.id === 'mirror' );
	assert.match( c.text, /book_title \(1 copy\)/ );
	assert.match( c.text, /1 copy differs/ );
} );

test( 'mirror check is in step after a run that rewrote the copies', () => {
	const fields = [ { key: 'field_a', name: 'book_title', rows: 3 } ];
	const last = { time: 1, fix: true, checked: 3, drifted: 2, fixed: 2 };
	const c = h
		.buildChecks( { ...base(), mirror: { fields, last } } )
		.find( ( x ) => x.id === 'mirror' );
	assert.equal( c.tone, 'success' );
	assert.match( c.text, /2 copies that differed were rewritten/ );
} );

test( 'the schema check says where definitions are stored', () => {
	const data = base();
	data.definitions = { table: [ 'post_type' ], options: [] };
	let text = h.buildChecks( data ).find( ( c ) => c.id === 'schema' ).text;
	assert.match( text, /definitions table/ );
	data.definitions = { table: [], options: [ 'nfields_post_types' ] };
	text = h.buildChecks( data ).find( ( c ) => c.id === 'schema' ).text;
	assert.match( text, /nfields_post_types/ );
} );

test( 'no reconcile check unless data is on PostgreSQL', () => {
	assert.equal(
		h
			.buildChecks( { ...base(), reconcile: { enabled: false } } )
			.some( ( c ) => c.id === 'reconcile' ),
		false
	);
} );

test( 'reconcile check reports drift, waiting writes and a clean run', () => {
	const check = ( reconcile ) =>
		h
			.buildChecks( { ...base(), reconcile } )
			.find( ( c ) => c.id === 'reconcile' );
	assert.equal(
		check( { enabled: true, waiting: 0, last: null } ).tone,
		'neutral'
	);
	const clean = {
		time: 1,
		fix: true,
		checked: 40,
		orphans: 3,
		removed: 3,
		waiting: 0,
		failed: 0,
	};
	const ok = check( { enabled: true, waiting: 0, last: clean } );
	assert.equal( ok.tone, 'success' );
	assert.equal( ok.command, undefined );
	const queued = check( { enabled: true, waiting: 2, last: clean } );
	assert.match( queued.text, /2 saved changes are waiting/ );
	const failed = check( {
		enabled: true,
		waiting: 0,
		last: { ...clean, failed: 1 },
	} );
	assert.equal( failed.tone, 'warning' );
	assert.match( failed.command, /pgsql_reconcile/ );
	const reportOnly = check( {
		enabled: true,
		waiting: 0,
		last: { ...clean, fix: false },
	} );
	assert.equal( reportOnly.tone, 'warning' );
	assert.match( reportOnly.text, /3 deleted objects still have values/ );
} );
