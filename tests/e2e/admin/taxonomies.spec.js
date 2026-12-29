const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { login } = require( '../login' );

/**
 * Taxonomies: add a taxonomy in the admin, attach it to posts, add a term and set it on a post,
 * edit it, deactivate it, and check the list screen and the editor with axe (WCAG 2.1 A and AA rules).
 */

const RUN = Date.now();
const KEY = `e2e_tx_${ String( RUN ).slice( -9 ) }`;
const SINGULAR = `E2E Genre ${ RUN }`;
const PLURAL = `E2E Genres ${ RUN }`;
const SCREEN = '/wp-admin/admin.php?page=nfields&tab=taxonomies';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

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
 * Violations axe finds on the page, as a short readable list.
 *
 * @param {import('@playwright/test').Page} page Page to scan.
 * @return {Promise<string[]>} One entry per violation: rule id and the first target.
 */
async function violations( page ) {
	// WordPress core's own admin menu, toolbar and update notice are not NF's to fix.
	const results = await new AxeBuilder( { page } )
		.withTags( WCAG )
		.exclude( '#adminmenumain' )
		.exclude( '#wpadminbar' )
		.exclude( '.update-nag' )
		.analyze();
	return results.violations.map(
		( v ) => `${ v.id }: ${ v.nodes[ 0 ].target.join( ' ' ) }`
	);
}

/**
 * The row of a taxonomy in the list, found by its key.
 *
 * @param {import('@playwright/test').Page} page Taxonomies screen.
 * @return {import('@playwright/test').Locator} The row.
 */
function row( page ) {
	return page
		.getByRole( 'row' )
		.filter( { has: page.getByText( KEY, { exact: true } ) } );
}

test.describe( 'taxonomies', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test.afterAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		await rest( page, `/nfields/v1/admin/taxonomies/${ KEY }`, 'DELETE' ).catch(
			() => {}
		);
		await page.close();
	} );

	test( 'add a taxonomy, attach it, add a term to a post, edit and deactivate it', async ( {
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
			.getByRole( 'button', { name: 'Add taxonomy' } )
			.first()
			.click();
		const dialog = page.getByRole( 'dialog' );
		await dialog.getByLabel( 'Singular label' ).fill( SINGULAR );
		await dialog.getByLabel( 'Plural label' ).fill( PLURAL );
		await dialog.getByLabel( 'Key' ).fill( KEY );
		await dialog.getByLabel( 'Posts', { exact: true } ).check();
		expect( await violations( page ) ).toEqual( [] );
		await dialog.getByRole( 'button', { name: 'Add taxonomy' } ).click();
		await expect( page.locator( '.nfields-toast__text' ).last() ).toContainText(
			`Added “${ PLURAL }”`
		);
		await expect( row( page ) ).toContainText( PLURAL );
		await expect( row( page ) ).toContainText( 'Active' );

		// The list screen has no axe violations.
		expect( await violations( page ) ).toEqual( [] );

		// The editor opens, shows the attached post type and has no axe violations.
		await page.goto( `${ SCREEN }&nfields_taxonomy=${ KEY }` );
		await expect( page.getByLabel( 'Singular label' ) ).toHaveValue(
			SINGULAR
		);
		await expect(
			page.getByLabel( 'Posts', { exact: true } )
		).toBeChecked();
		expect( await violations( page ) ).toEqual( [] );

		// Edit: change the description and save.
		await page.getByLabel( 'Description' ).fill( 'Made by the e2e test' );
		await page
			.getByRole( 'button', { name: 'Save taxonomy' } )
			.first()
			.click();
		await expect( page.locator( '.nfields-toast__text' ).last() ).toContainText(
			'Saved'
		);

		// The taxonomy is registered on the next request: add a term and set it on a post over REST.
		await page.goto( '/wp-admin/index.php' );
		const post = await rest( page, '/wp/v2/posts', 'POST', {
			title: 'E2E genre post',
			status: 'draft',
		} );
		const term = await rest( page, `/wp/v2/${ KEY }`, 'POST', {
			name: 'E2E term',
		} );
		const saved = await rest( page, `/wp/v2/posts/${ post.id }`, 'POST', {
			[ KEY ]: [ term.id ],
		} );
		expect( saved[ KEY ] ).toEqual( [ term.id ] );
		await rest( page, `/wp/v2/posts/${ post.id }?force=true`, 'DELETE' );

		// Deactivate: the list shows the state.
		await page.goto( SCREEN );
		await row( page ).getByRole( 'button', { name: 'Deactivate' } ).click();
		await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
			'Deactivated.'
		);
		await expect( row( page ) ).toContainText( 'Inactive' );
		expect( errors ).toEqual( [] );
	} );
} );
