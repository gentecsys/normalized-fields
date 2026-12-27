/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './metaBackupHelpers.js';

test( 'accepts only a list of backups', () => {
	assert.equal( h.isBackupList( [] ), true );
	assert.equal( h.isBackupList( [ { collection: 'g', rows: 2 } ] ), true );
	assert.equal( h.isBackupList( [ { collection: 'g' } ] ), false );
	assert.equal( h.isBackupList( { code: 'x' } ), false );
} );

test( 'names the reasons, with a fallback', () => {
	assert.match( h.reasonText( 'has_value' ), /value again/ );
	assert.match( h.reasonText( 'id_taken' ), /ID is taken/ );
	assert.match( h.reasonText( 'other' ), /could not be restored/ );
} );

test( 'says what a restore did', () => {
	assert.equal(
		h.restoreText( { restored: 1, skipped_total: 0 } ),
		'Restored 1 row.'
	);
	assert.equal(
		h.restoreText( { restored: 8, skipped_total: 2 } ),
		'Restored 8 rows. 2 rows were skipped and stay in the backup.'
	);
} );

test( 'says when and by whom', () => {
	assert.equal(
		h.takenText( { taken: '2026-12-27 09:01:02', taken_by: 'Ada' } ),
		'Taken 2026-12-27 09:01 UTC by Ada'
	);
	assert.equal(
		h.takenText( { taken: '2026-12-27 09:01:02', taken_by: '' } ),
		'Taken 2026-12-27 09:01 UTC'
	);
	assert.equal( h.takenText( { taken: '', taken_by: '' } ), '' );
} );
