const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Options pages: add a page in the admin, target it with a collection rule, save and reload its values,
 * rename it, put it under another menu, open it, delete it, and adopt a page only a rule names.
 */

const RUN = Date.now();
const TITLE = `E2E Pages ${ RUN }`;
const SLUG = `e2e-pages-${ RUN }`;
const RENAMED = `e2e-moved-${ RUN }`;
const KEY = `group_e2e_options_pages_${ RUN }`;
const RULE_ONLY = `e2e-rule-only-${ RUN }`;
const RULE_KEY = `group_e2e_rule_only_${ RUN }`;
const VALUE = `Value ${ RUN }`;
const SCREEN = '/wp-admin/admin.php?page=nf&tab=options-pages';

/**
 * Call a REST route from the logged-in admin page, with the cookie nonce.
 *
 * @param {import('@playwright/test').Page} page   Page on a wp-admin screen.
 * @param {string}                          path   Route.
 * @param {string}                          method HTTP method.
 * @param {Object}                          data   JSON body.
 * @return {Promise<Object>} Decoded response.
 */
function rest( page, path, method, data ) {
	return page.evaluate(
		( [ p, m, d ] ) =>
			window.wp.apiFetch( { path: p, method: m, data: d } ),
		[ path, method, data ]
	);
}

/**
 * Create a collection with one text field shown on the options page `slug`.
 *
 * @param {import('@playwright/test').Page} page  Page on an NF admin screen.
 * @param {string}                          key   Collection key.
 * @param {string}                          title Collection title.
 * @param {string}                          slug  Options page slug.
 */
function createCollection( page, key, title, slug ) {
	return rest( page, '/nf/v1/admin/collections', 'POST', {
		key,
		title,
		fields: [
			{
				key: key.replace( /^group_/, 'field_' ),
				label: 'Page note',
				name: `note_${ RUN }`,
				type: 'text',
			},
		],
		location: [
			[ { param: 'options_page', operator: '==', value: slug } ],
		],
		active: true,
	} );
}

/**
 * The row of a page in the list. The slug is matched whole: titles also show in the Parent column of sub pages.
 *
 * @param {import('@playwright/test').Page} page Options pages screen.
 * @param {string}                          slug Menu slug.
 * @return {import('@playwright/test').Locator} The row.
 */
function row( page, slug ) {
	return page
		.getByRole( 'row' )
		.filter( { has: page.getByText( slug, { exact: true } ) } );
}

/**
 * Press an action shown in the row.
 *
 * @param {import('@playwright/test').Page} page   Options pages screen.
 * @param {string}                          slug   Menu slug.
 * @param {string}                          action Action label.
 */
async function pickAction( page, slug, action ) {
	await row( page, slug )
		.getByRole( 'button', { name: action, exact: true } )
		.click();
}

test.describe( 'options pages', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test.afterAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nf' );
		for ( const key of [ KEY, RULE_KEY ] ) {
			await rest(
				page,
				`/nf/v1/admin/collections/${ key }`,
				'DELETE',
				{}
			).catch( () => {} );
		}
		for ( const slug of [
			SLUG,
			RENAMED,
			`${ RENAMED }-child`,
			RULE_ONLY,
		] ) {
			await rest(
				page,
				`/nf/v1/admin/options-pages/${ slug }`,
				'DELETE',
				{}
			).catch( () => {} );
		}
		await page.close();
	} );

	test( 'add a page, target it with a rule, save, rename and open it', async ( {
		page,
	} ) => {
		const errors = [];
		page.on( 'pageerror', ( e ) => {
			// WordPress animates between admin screens; leaving one early ends that with this error.
			if ( ! e.message.startsWith( 'Transition was skipped' ) ) {
				errors.push( e.message );
			}
		} );
		await page.goto( SCREEN );
		await page
			.getByRole( 'button', { name: 'Add options page' } )
			.first()
			.click();
		const dialog = page.getByRole( 'dialog' );
		await dialog.getByLabel( 'Page title' ).fill( TITLE );
		await expect( dialog.getByLabel( 'Menu slug' ) ).toHaveValue( SLUG );
		await dialog.getByRole( 'button', { name: 'Add page' } ).click();
		await expect( row( page, SLUG ) ).toContainText( TITLE );

		// A collection targets the new page by its slug.
		await createCollection( page, KEY, 'E2E page values', SLUG );
		const url = `/wp-admin/admin.php?page=nf-options-${ SLUG }`;
		await page.goto( url );
		const note = page
			.locator( '.nf-options-card .nf-edit-form' )
			.first()
			.getByLabel( 'Page note', { exact: true } );
		await note.fill( VALUE );
		const reloaded = page.waitForResponse(
			( r ) =>
				r.request().resourceType() === 'document' &&
				r.request().method() === 'POST' &&
				r.url().includes( `page=nf-options-${ SLUG }` )
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await reloaded;
		await page.goto( url );
		await expect(
			page
				.locator( '.nf-options-card .nf-edit-form' )
				.first()
				.getByLabel( 'Page note', { exact: true } )
		).toHaveValue( VALUE );

		// Rename: the slug changes, the rule follows, the value stays.
		await page.goto( SCREEN );
		await pickAction( page, SLUG, 'Edit' );
		await page
			.getByRole( 'dialog' )
			.getByLabel( 'Menu slug' )
			.fill( RENAMED );
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Save page' } )
			.click();
		await expect( row( page, RENAMED ) ).toBeVisible();
		await page.goto( `/wp-admin/admin.php?page=nf-options-${ RENAMED }` );
		await expect(
			page
				.locator( '.nf-options-card .nf-edit-form' )
				.first()
				.getByLabel( 'Page note', { exact: true } )
		).toHaveValue( VALUE );

		// The Open action goes to the page.
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Open' );
		await expect( page ).toHaveURL(
			new RegExp( `page=nf-options-${ RENAMED }` )
		);
		expect( errors ).toEqual( [] );
	} );

	test( 'a parent from a plugin menu and a parent circle', async ( {
		page,
	} ) => {
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Edit' );
		const dialog = page.getByRole( 'dialog' );
		// The page can sit under a plugin's menu.
		await dialog
			.getByLabel( 'Parent' )
			.selectOption( { label: 'N Fields' } );
		await dialog.getByRole( 'button', { name: 'Save page' } ).click();
		await expect( row( page, RENAMED ) ).toContainText( 'N Fields' );
		await page.goto( `/wp-admin/admin.php?page=nf-options-${ RENAMED }` );
		await expect( page.locator( '.nf-options-card' ) ).toBeVisible();

		// Two pages cannot be each other's parent.
		await rest( page, '/nf/v1/admin/options-pages', 'POST', {
			title: `${ TITLE } child`,
			slug: `${ RENAMED }-child`,
			parent: RENAMED,
		} );
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Edit' );
		await page
			.getByRole( 'dialog' )
			.getByLabel( 'Parent' )
			.selectOption( { value: `${ RENAMED }-child` } );
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Save page' } )
			.click();
		await expect( page.getByRole( 'dialog' ) ).toContainText(
			'already has this page above it'
		);
		await rest(
			page,
			`/nf/v1/admin/options-pages/${ RENAMED }-child`,
			'DELETE',
			{}
		);
	} );

	test( 'a page named only by a rule is listed and can be adopted', async ( {
		page,
	} ) => {
		await page.goto( SCREEN );
		await createCollection( page, RULE_KEY, 'E2E rule only', RULE_ONLY );
		await page.goto( SCREEN );
		await expect( row( page, RULE_ONLY ) ).toContainText(
			'Named by a rule'
		);
		await pickAction( page, RULE_ONLY, 'Add as page' );
		await expect( page.locator( '.nf-toast__text' ) ).toHaveText(
			'Added as an options page.'
		);
		await expect( row( page, RULE_ONLY ) ).toContainText( 'Admin' );
		await pickAction( page, RULE_ONLY, 'Edit' );
		await expect(
			page.getByRole( 'dialog' ).getByLabel( 'Menu slug' )
		).toHaveValue( RULE_ONLY );
	} );

	test( 'deleting a page named by a collection warns first', async ( {
		page,
	} ) => {
		await page.goto( SCREEN );
		await row( page, RENAMED )
			.getByRole( 'button', { name: 'Actions' } )
			.click();
		await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
		await expect( page.getByRole( 'dialog' ) ).toContainText(
			'E2E page values'
		);
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Delete' } )
			.click();
		// The collection still names it, so the list shows it as such.
		await expect( row( page, RENAMED ) ).toContainText( 'Named by a rule' );
	} );
} );
