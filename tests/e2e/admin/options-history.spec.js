const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Options page history: turn it on, change a value, restore it, turn it off and delete the saves.
 */

const RUN = Date.now();
const KEY = `group_e2e_history_${ RUN }`;
const SLUG = `e2e-history-${ RUN }`;
const PAGE = `/wp-admin/admin.php?page=nfields-options-${ SLUG }`;
const SETTINGS = '/wp-admin/admin.php?page=nfields&tab=settings';

const rest = ( page, path, method, data ) =>
	page.evaluate(
		( [ p, m, d ] ) =>
			window.wp.apiFetch( { path: p, method: m, data: d } ),
		[ path, method, data ]
	);

const note = ( page ) => page.getByLabel( 'History note', { exact: true } );

/**
 * Type a value and save the options page.
 *
 * @param {import('@playwright/test').Page} page  Options page.
 * @param {string}                          value Value.
 */
async function saveNote( page, value ) {
	await note( page ).fill( value );
	// The form saves over REST first, then submits and the page loads again.
	const loaded = page.waitForEvent( 'load' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await loaded;
	await expect( note( page ) ).toHaveValue( value );
}

async function saveSettings( page ) {
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
		'Settings saved.'
	);
}

test.afterAll( async ( { browser } ) => {
	const page = await browser.newPage();
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=nfields' );
	await rest( page, '/nfields/v1/admin/settings', 'PUT', {
		options_history: '0',
	} ).catch( () => {} );
	await rest( page, `/nfields/v1/admin/collections/${ KEY }`, 'DELETE', {} ).catch(
		() => {}
	);
	await page.close();
} );

test( 'options page history: turn on, change, restore, turn off, delete', async ( {
	page,
} ) => {
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=nfields' );
	await rest( page, '/nfields/v1/admin/collections', 'POST', {
		key: KEY,
		title: 'E2E history',
		fields: [
			{
				key: KEY.replace( /^group_/, 'field_' ),
				label: 'History note',
				name: `history_note_${ RUN }`,
				type: 'text',
			},
		],
		location: [
			[ { param: 'options_page', operator: '==', value: SLUG } ],
		],
		active: true,
	} );
	await page.goto( PAGE );
	await expect( note( page ) ).toBeVisible();
	await expect( page.locator( '.nfields-history' ) ).toHaveCount( 0 );

	await page.goto( SETTINGS );
	await page.getByLabel( 'Keep a history of options page changes' ).check();
	await expect(
		page.getByLabel( 'Saves to keep per options page' )
	).toHaveValue( '50' );
	await saveSettings( page );

	await page.goto( PAGE );
	const history = page.locator( '.nfields-history' );
	await expect( history ).toContainText( 'No changes recorded yet' );
	await saveNote( page, 'First value' );
	await saveNote( page, 'Second value' );
	const entries = history.locator( '.nfields-history__entry' );
	await expect( entries ).toHaveCount( 2 );
	await expect( entries.first().locator( 'td' ) ).toHaveText( [
		'First value',
		'Second value',
	] );

	await entries
		.first()
		.getByRole( 'button', { name: /^Restore the values/ } )
		.click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( 'Fields: History note.' );
	await dialog.getByRole( 'button', { name: 'Restore values' } ).click();
	await expect( history ).toContainText( 'The earlier values are back.' );
	await expect( note( page ) ).toHaveValue( 'First value' );
	await expect( entries ).toHaveCount( 3 );

	await page.goto( SETTINGS );
	await page.getByLabel( 'Keep a history of options page changes' ).uncheck();
	await saveSettings( page );
	await page.getByRole( 'button', { name: 'Delete the history' } ).click();
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Delete', exact: true } )
		.click();
	await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
		'The history was deleted.'
	);
	await expect(
		page.getByRole( 'button', { name: 'Delete the history' } )
	).toHaveCount( 0 );
	await page.goto( PAGE );
	await expect( note( page ) ).toHaveValue( 'First value' );
	await expect( page.locator( '.nfields-history' ) ).toHaveCount( 0 );
} );
