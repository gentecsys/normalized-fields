const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Health screen. The route is answered here so every state can be shown.
 */

const HEALTH = '/wp-admin/admin.php?page=nfields&tab=health';

const doc = ( over = {} ) => ( {
	schema: { installed: 12, current: 12, up_to_date: true, failed: false },
	cron: { disabled: false, next: null, late: false },
	jobs: [],
	cache: { object_cache: false, apcu: false, counters: false },
	limits: { count: 2, list: 4 },
	slots: [
		{
			post_type: 'product',
			label: 'Products',
			used: 8,
			missing: [],
			full: [ 'price' ],
			filled: 0,
		},
	],
	...over,
} );

async function answer( page, body ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.href ).includes( '/nfields/v1/admin/health' ),
		( route ) => route.fulfill( { json: body } )
	);
}

test( 'the Health screen shows one card per area and the jobs', async ( {
	page,
} ) => {
	await login( page );
	await answer(
		page,
		doc( {
			jobs: [
				{
					id: 'port_group-abc',
					key: 'port_group',
					about: 'group_a',
					status: 'failed',
					steps: 3,
					started: 1766000000,
					updated: 1766000100,
					error: 'acf_unavailable',
				},
			],
		} )
	);
	const errors = [];
	page.on( 'console', ( m ) => m.type() === 'error' && errors.push( m ) );
	await page.goto( HEALTH );

	const cards = page.locator( '.nfields-health__checks > li' );
	await expect( cards ).toHaveCount( 5 );
	await expect( cards.nth( 0 ) ).toContainText( 'Database schema' );
	await expect( cards.nth( 0 ) ).toContainText( 'Up to date' );
	await expect( cards.nth( 1 ) ).toContainText( 'Failed jobs' );
	await expect( cards.nth( 3 ) ).toContainText( 'Partly active' );
	await expect( cards.nth( 4 ) ).toContainText( 'Products: price' );
	await expect(
		page.getByRole( 'row', { name: /Port from ACF group_a/ } )
	).toContainText( 'Error: ACF was switched off while the job ran.' );
	expect( errors ).toHaveLength( 0 );
} );

test( 'a schema that is behind is an error', async ( { page } ) => {
	await login( page );
	await answer(
		page,
		doc( {
			schema: {
				installed: 11,
				current: 12,
				up_to_date: false,
				failed: false,
			},
		} )
	);
	await page.goto( HEALTH );
	await expect(
		page.locator( '.nfields-health__checks > li' ).first()
	).toContainText( 'Update needed' );
} );

test( 'the real report loads and refreshes', async ( { page } ) => {
	await login( page );
	await page.goto( HEALTH );
	const cards = page.locator( '.nfields-health__checks > li' );
	await expect( cards.first() ).toContainText( 'Database schema' );
	const answered = page.waitForResponse( ( response ) =>
		decodeURIComponent( response.url() ).includes( '/nfields/v1/admin/health' )
	);
	await page.getByRole( 'button', { name: 'Refresh' } ).click();
	expect( ( await answered ).status() ).toBe( 200 );
	await expect( cards ).not.toHaveCount( 0 );
} );
