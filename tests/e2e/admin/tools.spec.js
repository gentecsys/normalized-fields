const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Tools screen. The test site has no ACF, so the port itself is answered here; the PHP tests run it against a real ACF.
 */

const TOOLS = '/wp-admin/admin.php?page=nf&tab=tools';

const collection = ( key, title, rest = {} ) => ( {
	key,
	title,
	status: 'portable',
	fields: 1,
	unknown: [],
	flexible: [],
	series: 0,
	...rest,
} );

const SCAN = {
	collections: [
		collection( 'group_a', 'Product details', { fields: 12, series: 2 } ),
		collection( 'group_b', 'Page sections', {
			status: 'skipped',
			flexible: [ 'sections' ],
		} ),
		collection( 'group_c', 'Opening hours', { unknown: [ 'stars' ] } ),
	],
	totals: { collections: 3, portable: 2, skipped: 1, fields: 14 },
	offtype: [ { name: 'colours', type: 'text', arrays: 4, capped: false } ],
};

/**
 * Answer the tools routes.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {Object}                          state `job` is what the job route answers; `started` lists the actions.
 */
async function answer( page, state ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.href ).includes( '/nf/v1/admin/tools/' ),
		( route ) => {
			const url = decodeURIComponent( route.request().url() );
			if ( url.includes( '/tools/scan' ) ) {
				return route.fulfill( { json: SCAN } );
			}
			if ( url.includes( '/tools/port' ) ) {
				const { action, group } = route.request().postDataJSON();
				state.started.push( `${ action } ${ group }` );
				return route.fulfill( {
					status: 202,
					json: { id: `job-${ action }` },
				} );
			}
			return state.job
				? route.fulfill( { json: state.job } )
				: route.fulfill( {
						status: 500,
						json: { code: 'broken', message: 'Broken' },
					} );
		}
	);
}

test( 'the Tools screen explains itself without ACF', async ( { page } ) => {
	await login( page );
	await page.goto( TOOLS );
	await expect(
		page.getByRole( 'heading', { name: 'ACF is not active' } )
	).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Port' } ) ).toHaveCount(
		0
	);
} );

test( 'scan, port, reload while it runs, verify', async ( { page } ) => {
	test.setTimeout( 60000 );
	const state = {
		started: [],
		job: {
			status: 'queued',
			error: '',
			state: { objects: 50, counts: { post: 50 } },
		},
	};
	await login( page );
	await answer( page, state );
	await page.goto( TOOLS );
	const port = page.getByRole( 'button', { name: 'Port', exact: true } );
	const verify = page.getByRole( 'button', { name: 'Verify', exact: true } );
	const panel = page.locator( '.nf-tools__job' );

	const cards = page.locator( '.nf-tools__card' );
	await expect( cards ).toHaveCount( 3 );
	await expect( cards.nth( 0 ) ).toContainText( '12 fields · 2 Series' );
	await expect( cards.nth( 1 ) ).toContainText( 'sections' );
	await expect( cards.nth( 2 ) ).toContainText( 'stars' );

	// Field groups are offered, never post types; a group that cannot be ported is left out.
	const select = page.getByRole( 'combobox', {
		name: 'ACF field group',
	} );
	await expect( select.locator( 'option' ) ).toHaveText( [
		'All field groups',
		'Product details',
		'Opening hours',
	] );
	await select.selectOption( 'group_a' );

	await port.click();
	await expect( panel ).toContainText( 'Porting: 50 posts so far.' );
	await expect( port ).toHaveAttribute( 'aria-disabled', 'true' );

	await page.reload();
	await expect( select ).toHaveValue( 'group_a' );
	await expect( panel ).toContainText( 'Porting: 50 posts so far.' );
	state.job = {
		status: 'done',
		error: '',
		state: {
			objects: 123,
			counts: { post: 120, user: 3 },
			values: 1,
		},
	};
	await expect( panel ).toContainText(
		'Ported 1 value from 120 posts, 3 users. Verify it next.'
	);

	state.job = {
		status: 'done',
		error: '',
		state: {
			objects: 120,
			counts: { post: 120 },
			mismatches: 101,
			list: [
				{ object: 7, field: 'price', paths: [ 'price' ] },
				{ object: 'term_5', field: 'price', paths: [ 'price' ] },
				{ object: 'options', field: 'price', paths: [ 'price' ] },
			],
		},
	};
	await verify.click();
	await expect( panel ).toContainText( '101 values differ from ACF' );
	await expect( panel ).toContainText( 'Showing the first 3 of 101.' );
	await expect(
		panel.getByRole( 'link', { name: 'Post 7' } )
	).toHaveAttribute( 'href', 'post.php?action=edit&post=7' );

	await expect( panel.getByRole( 'link', { name: 'Term 5' } ) ).toHaveCount(
		1
	);
	await expect( panel ).toContainText( 'Options page (options)' );

	// A job that ended with an error of its own is a failure.
	state.job = {
		status: 'done',
		error: 'acf_unavailable',
		state: { objects: 1, counts: { post: 1 } },
	};
	await verify.click();
	await expect( panel ).toContainText(
		'Stopped after 1 post. ACF was switched off while the job ran.'
	);

	// No status: the screen stops asking, without a pile of messages.
	state.job = null;
	await verify.click();
	await expect( panel ).toContainText( 'The status could not be read.', {
		timeout: 25000,
	} );
	await expect( page.locator( '.nf-toast__text' ) ).toHaveCount( 0 );
	expect( state.started ).toEqual( [
		'port group_a',
		'verify group_a',
		'verify group_a',
		'verify group_a',
	] );
} );
