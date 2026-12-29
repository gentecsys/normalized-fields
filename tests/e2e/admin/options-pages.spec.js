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
const SCREEN = '/wp-admin/admin.php?page=nfields&tab=options-pages';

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
	return rest( page, '/nfields/v1/admin/collections', 'POST', {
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

/**
 * Save the edit page and wait for its notice.
 *
 * @param {import('@playwright/test').Page} page   Edit page of an options page.
 * @param {string}                          button Button label.
 */
async function savePage( page, button = 'Save page' ) {
	await page.getByRole( 'button', { name: button } ).first().click();
	await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
		/^(Added|Saved) “/
	);
}

test.describe( 'options pages', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test.afterAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		for ( const key of [ KEY, RULE_KEY ] ) {
			await rest(
				page,
				`/nfields/v1/admin/collections/${ key }`,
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
				`/nfields/v1/admin/options-pages/${ slug }`,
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
		// The edit page is a page of the plugin: the header with its nav stays.
		await expect( page.locator( '.nfields-nav' ) ).toBeVisible();
		await page.getByLabel( 'Page title' ).fill( TITLE );
		await expect( page.getByLabel( 'Menu slug' ) ).toHaveValue( SLUG );
		await savePage( page, 'Add page' );
		await expect( page ).toHaveURL(
			new RegExp( `options_page=${ SLUG }$` )
		);
		await page.getByRole( 'button', { name: '← Options pages' } ).click();
		await expect( row( page, SLUG ) ).toContainText( TITLE );
		// The same row actions as a collection.
		await expect( row( page, SLUG ).getByRole( 'button' ) ).toHaveText( [
			'Edit',
			'Duplicate',
			'Delete',
		] );

		// A collection targets the new page by its slug.
		await createCollection( page, KEY, 'E2E page values', SLUG );
		const url = `/wp-admin/admin.php?page=nfields-options-${ SLUG }`;
		await page.goto( url );
		const note = page
			.locator( '.nfields-options-card .nfields-edit-form' )
			.first()
			.getByLabel( 'Page note', { exact: true } );
		await note.fill( VALUE );
		// The form saves over REST first, then submits and the page loads again.
		const loaded = page.waitForEvent( 'load' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await loaded;
		await expect( page.locator( '#nfields-options-saved' ) ).toBeVisible();
		await page.goto( url );
		await expect(
			page
				.locator( '.nfields-options-card .nfields-edit-form' )
				.first()
				.getByLabel( 'Page note', { exact: true } )
		).toHaveValue( VALUE );

		// Rename: the slug changes, the rule follows, the value stays.
		await page.goto( SCREEN );
		await row( page, SLUG ).getByRole( 'link', { name: TITLE } ).click();
		await expect( page.locator( '.nfields-nav' ) ).toBeVisible();
		await page.getByLabel( 'Menu slug' ).fill( RENAMED );
		await savePage( page );
		await expect( page ).toHaveURL(
			new RegExp( `options_page=${ RENAMED }$` )
		);
		await page.goto( `/wp-admin/admin.php?page=nfields-options-${ RENAMED }` );
		await expect(
			page
				.locator( '.nfields-options-card .nfields-edit-form' )
				.first()
				.getByLabel( 'Page note', { exact: true } )
		).toHaveValue( VALUE );

		// Leaving with unsaved changes asks first; the Open page button goes to the page.
		await page.goto( `${ SCREEN }&options_page=${ RENAMED }` );
		await page.getByLabel( 'Page title' ).fill( `${ TITLE } changed` );
		let asked = '';
		page.once( 'dialog', ( d ) => {
			asked = d.message();
			d.dismiss();
		} );
		await page.getByRole( 'button', { name: '← Options pages' } ).click();
		expect( asked ).toContain( 'unsaved changes' );
		await page.getByLabel( 'Page title' ).fill( TITLE );
		await page.getByRole( 'link', { name: 'Open page' } ).click();
		await expect( page ).toHaveURL(
			new RegExp( `page=nfields-options-${ RENAMED }` )
		);
		expect( errors ).toEqual( [] );
	} );

	test( 'a parent from a plugin menu and a parent circle', async ( {
		page,
	} ) => {
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Edit' );
		// The page can sit under a plugin's menu.
		await page
			.getByLabel( 'Parent', { exact: true } )
			.selectOption( { label: 'N Fields' } );
		await savePage( page );
		await page.goto( SCREEN );
		await expect( row( page, RENAMED ) ).toContainText( 'N Fields' );
		await page.goto( `/wp-admin/admin.php?page=nfields-options-${ RENAMED }` );
		await expect( page.locator( '.nfields-options-card' ) ).toBeVisible();

		// Two pages cannot be each other's parent.
		await rest( page, '/nfields/v1/admin/options-pages', 'POST', {
			title: `${ TITLE } child`,
			slug: `${ RENAMED }-child`,
			parent: RENAMED,
		} );
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Edit' );
		const parent = page.getByLabel( 'Parent', { exact: true } );
		await parent.selectOption( { value: `${ RENAMED }-child` } );
		await page.getByRole( 'button', { name: 'Save page' } ).first().click();
		await expect(
			page.getByText( 'already has this page above it' )
		).toBeVisible();
		await expect( parent ).toBeFocused();
		await rest(
			page,
			`/nfields/v1/admin/options-pages/${ RENAMED }-child`,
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
		await expect( page.locator( '.nfields-toast__text' ) ).toHaveText(
			'Added as an options page.'
		);
		await expect( row( page, RULE_ONLY ) ).toContainText( 'Admin' );
		await pickAction( page, RULE_ONLY, 'Edit' );
		await expect( page.getByLabel( 'Menu slug' ) ).toHaveValue( RULE_ONLY );

		// Switched off on its edit page, it leaves the menu.
		await page.getByLabel( 'Active' ).uncheck();
		await savePage( page );
		await expect(
			page.getByRole( 'link', { name: 'Open page' } )
		).toHaveCount( 0 );
		await page.goto( SCREEN );
		await expect( row( page, RULE_ONLY ) ).toContainText( 'Inactive' );
	} );

	test( 'deleting a page named by a collection warns first', async ( {
		page,
	} ) => {
		await page.goto( SCREEN );
		await pickAction( page, RENAMED, 'Delete' );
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

test( 'the collections list fits its card when titles are long', async ( {
	page,
} ) => {
	const base = {
		active: true,
		source: 'database',
		owner: 'nfields',
		field_count: 12,
		location: [
			'post_type == page && page_template != template-landing-regional.php',
			'options_page == site-settings',
		],
	};
	await page.route( /nfields(\/|%2F)v1(\/|%2F)admin(\/|%2F)collections/, ( r ) =>
		r.fulfill( {
			json: {
				collections: [
					{
						...base,
						key: 'group_homepage_hero_featured_stories_regional',
						title: 'Homepage hero, featured stories and newsletter settings for the regional landing pages',
					},
					{
						...base,
						key: 'group_long_word',
						title: 'A_very_long_collection_title_without_any_spaces_in_it_at_all',
					},
				],
			},
		} )
	);
	await login( page );
	for ( const width of [ 1100, 1280, 1440, 1920 ] ) {
		await page.setViewportSize( { width, height: 800 } );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		await expect( page.locator( '.nfields-collection-title' ) ).toHaveCount( 2 );
		const extra = await page
			.locator( '.dataviews-layout__container' )
			.evaluate( ( el ) => el.scrollWidth - el.clientWidth );
		expect( extra, `at ${ width }px` ).toBeLessThanOrEqual( 1 );
	}
} );
