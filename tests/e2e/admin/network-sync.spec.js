const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { login } = require( '../login' );

/**
 * Network admin screen for pushing definitions to other sites. The page exists on a multisite network only, so the
 * test skips on the single-site wp-env; the routes are answered here, the PHP tests run them against real sites.
 */

const PAGE = '/wp-admin/network/settings.php?page=nfields-network-sync';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

const OVERVIEW = {
	source: { id: 1, name: 'Main', url: 'http://localhost:8888' },
	items: [
		{ kind: 'post_types', key: 'car', label: 'Cars' },
		{ kind: 'taxonomies', key: 'make', label: 'Makes' },
	],
	sites: [
		{
			id: 2,
			name: 'Shop',
			url: 'http://localhost:8888/shop',
			current: true,
		},
		{
			id: 3,
			name: 'Old',
			url: 'http://localhost:8888/old',
			current: false,
		},
	],
};

/**
 * Answer the network-sync routes.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {Object}                          state Records what the page sent.
 */
async function answer( page, state ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.href ).includes(
				'/nfields/v1/admin/network-sync'
			),
		( route ) => {
			const url = decodeURIComponent( route.request().url() );
			const body = route.request().postDataJSON?.() ?? {};
			if ( url.includes( '/network-sync/preview' ) ) {
				state.preview = body;
				return route.fulfill( {
					json: {
						reports: [
							{
								site: 2,
								status: 'dry_run',
								message: '',
								result: {
									valid: true,
									items: [
										{
											kind: 'post_types',
											key: 'car',
											status: 'new',
											errors: [],
										},
									],
								},
							},
						],
					},
				} );
			}
			if ( url.includes( '/network-sync/push' ) ) {
				state.push = body;
				return route.fulfill( {
					json: {
						reports: [
							{
								site: 2,
								status: 'ok',
								message: '',
								result: {
									saved: [ 'post_types:car' ],
									skipped: [],
									errors: {},
								},
							},
						],
					},
				} );
			}
			return route.fulfill( { json: OVERVIEW } );
		}
	);
}

test( 'network sync: choose items and sites, preview, push', async ( {
	page,
} ) => {
	await login( page );
	const probe = await page.request.get( '/wp-admin/network/', {
		maxRedirects: 0,
	} );
	test.skip( probe.status() !== 200, 'Needs a multisite network.' );
	const state = {};
	await answer( page, state );
	await page.goto( PAGE );

	await expect(
		page.getByRole( 'heading', { name: 'What to push' } )
	).toBeVisible();
	await expect( page.getByLabel( /Old/ ) ).toBeDisabled();
	const preview = page.getByRole( 'button', { name: 'Preview' } );
	await expect( preview ).toBeDisabled();

	await page.getByLabel( /Cars/ ).check();
	await page.getByLabel( /Shop/ ).check();
	await expect( preview ).toBeEnabled();
	await preview.click();
	await expect(
		page.getByText( 'Preview: 1 of 1 sites can take' )
	).toBeVisible();
	await expect( page.getByText( 'new: 1' ) ).toBeVisible();
	expect( state.preview.selection ).toEqual( { post_types: [ 'car' ] } );
	expect( state.preview.sites ).toEqual( [ 2 ] );

	await page.getByLabel( /Replace it/ ).check();
	await page.getByRole( 'button', { name: 'Push' } ).click();
	await expect( page.getByText( 'Pushed to 1 of 1 sites.' ) ).toBeVisible();
	expect( state.push.on_conflict ).toBe( 'replace' );

	const results = await new AxeBuilder( { page } )
		.withTags( WCAG )
		.include( '#nfields-network-sync-root' )
		.analyze();
	expect( results.violations ).toEqual( [] );
} );
