const path = require( 'path' );
const fs = require( 'fs' );
const os = require( 'os' );
const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Tools screen: importing a full file (collections, definitions and values). The import route is answered here;
 * the PHP tests run the real importer.
 */

const TOOLS = '/wp-admin/admin.php?page=nfields&tab=tools';

test( 'full file: preview and import with collections and definitions', async ( {
	page,
} ) => {
	test.setTimeout( 60000 );
	const bodies = [];
	await page.route( '**/nfields/v1/admin/tools/content/import*', ( route ) => {
		const body = route.request().postData() || '';
		bodies.push( body );
		const dry = body.includes( 'name="dry_run"\r\n\r\n1' );
		return route.fulfill( {
			json: {
				dry_run: dry,
				written: dry ? 15 : 15,
				matched: { post: 4 },
				unmatched: {},
				skipped_fields: [],
				unresolved: [],
				unresolved_total: 0,
				collections: { created: 3, updated: 0 },
				definitions: { created: 3, replaced: 0 },
			},
		} );
	} );
	await login( page );
	await page.goto( TOOLS );
	await page.waitForFunction( () => !! window.nfieldsAdmin );
	const available = await page.evaluate(
		() => !! window.nfieldsAdmin.contentFull
	);
	test.skip( ! available, 'Needs a standalone site with a full-file right.' );

	const file = path.join( os.tmpdir(), 'nfields-full-file.zip' );
	fs.writeFileSync( file, 'PK' );
	const section = page.locator( '#nfields-tools-content' ).locator( '..' );
	const box = section.getByRole( 'checkbox', { name: /^Full file/ } );
	await expect( box ).not.toBeChecked();
	await box.check();
	await section.locator( 'input[type=file]' ).setInputFiles( file );
	await expect(
		section.getByText( 'Collections to create or update' )
	).toBeVisible();
	await section.getByRole( 'button', { name: 'Import everything' } ).click();
	await expect(
		section.getByText( 'Collections created or updated' )
	).toBeVisible();
	expect( bodies.length ).toBe( 2 );
	expect( bodies.every( ( b ) => b.includes( 'name="definitions"' ) ) ).toBe(
		true
	);
} );
