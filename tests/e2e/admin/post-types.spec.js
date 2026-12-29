const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { login } = require( '../login' );

/**
 * Post types: add a type in the admin, see it in the admin menu, add and edit a post of that type,
 * deactivate it, and check the list screen and the editor with axe (WCAG 2.1 A and AA rules).
 */

const RUN = Date.now();
const KEY = `e2e_pt_${ String( RUN ).slice( -9 ) }`;
const SINGULAR = `E2E Gadget ${ RUN }`;
const PLURAL = `E2E Gadgets ${ RUN }`;
const SCREEN = '/wp-admin/admin.php?page=nfields&tab=post-types';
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
 * The row of a type in the list, found by its key.
 *
 * @param {import('@playwright/test').Page} page Post types screen.
 * @return {import('@playwright/test').Locator} The row.
 */
function row( page ) {
	return page
		.getByRole( 'row' )
		.filter( { has: page.getByText( KEY, { exact: true } ) } );
}

test.describe( 'post types', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test.afterAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		await rest( page, `/nfields/v1/admin/post-types/${ KEY }`, 'DELETE', {
			posts: 'trash',
		} ).catch( () => {} );
		await page.close();
	} );

	test( 'add a type, find it in the menu, add and edit a post, deactivate it', async ( {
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
			.getByRole( 'button', { name: 'Add post type' } )
			.first()
			.click();
		const dialog = page.getByRole( 'dialog' );
		await dialog.getByLabel( 'Singular label' ).fill( SINGULAR );
		await dialog.getByLabel( 'Plural label' ).fill( PLURAL );
		await dialog.getByLabel( 'Key' ).fill( KEY );
		expect( await violations( page ) ).toEqual( [] );
		await dialog.getByRole( 'button', { name: 'Add post type' } ).click();
		await expect( page.locator( '.nfields-toast__text' ).last() ).toContainText(
			`Added “${ PLURAL }”`
		);
		await expect( row( page ) ).toContainText( PLURAL );
		await expect( row( page ) ).toContainText( 'Active' );

		// The list screen has no axe violations.
		expect( await violations( page ) ).toEqual( [] );

		// The type shows in the admin menu after a page load.
		await page.goto( '/wp-admin/index.php' );
		await expect(
			page
				.locator( '#adminmenu' )
				.getByRole( 'link', {
					name: PLURAL,
					exact: true,
				} )
				.first()
		).toBeVisible();

		// Add a post of the type.
		await page.goto( `/wp-admin/post-new.php?post_type=${ KEY }` );
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
		await page.evaluate( () => {
			window.wp.data
				.dispatch( 'core/preferences' )
				.set( 'core/edit-post', 'welcomeGuide', false );
		} );
		const title = page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'textbox', { name: 'Add title' } );
		await title.fill( 'First gadget' );
		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect(
			page.getByRole( 'button', { name: 'Saved' } )
		).toBeVisible();
		const postId = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getCurrentPostId()
		);

		// Edit it.
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
		await page.evaluate( () => {
			window.wp.data
				.dispatch( 'core/preferences' )
				.set( 'core/edit-post', 'welcomeGuide', false );
		} );
		const edited = page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'textbox', { name: 'Add title' } );
		await expect( edited ).toHaveText( 'First gadget' );
		await edited.fill( 'Renamed gadget' );
		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect(
			page.getByRole( 'button', { name: 'Saved' } )
		).toBeVisible();
		await page.goto( `/wp-admin/edit.php?post_type=${ KEY }` );
		await expect(
			page.getByRole( 'link', { name: /Renamed gadget/ } ).first()
		).toBeVisible();

		// The editor screen has no axe violations.
		await page.goto( `${ SCREEN }&nfields_post_type=${ KEY }` );
		await expect( page.getByLabel( 'Singular label' ) ).toHaveValue(
			SINGULAR
		);
		expect( await violations( page ) ).toEqual( [] );

		// Deactivate: the menu entry goes away and the list shows the state.
		await page.goto( SCREEN );
		await row( page ).getByRole( 'button', { name: 'Deactivate' } ).click();
		await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
			'Deactivated.'
		);
		await expect( row( page ) ).toContainText( 'Inactive' );
		await page.goto( '/wp-admin/index.php' );
		await expect(
			page.locator( '#adminmenu' ).getByRole( 'link', {
				name: PLURAL,
				exact: true,
			} )
		).toHaveCount( 0 );
		expect( errors ).toEqual( [] );
	} );
} );
