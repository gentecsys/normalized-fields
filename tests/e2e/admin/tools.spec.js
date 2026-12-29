const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Tools screen. The test site has no ACF, so the port itself is answered here; the PHP tests run it against a real ACF.
 */

const TOOLS = '/wp-admin/admin.php?page=nfields&tab=tools';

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

const switchDoc = () => ( {
	collections: [
		{
			key: 'group_a',
			title: 'Product details',
			flexible: false,
			stage: 'read-nf',
			blockers: [ 'undecided' ],
			fields: [
				{
					key: 'field_price',
					name: 'price',
					label: 'Price',
					type: 'stars',
					reasons: [ 'type', 'sql' ],
					places: [ 'themes/shop/functions.php:42' ],
					decision: '',
					decided_by: '',
					decided_at: '',
				},
			],
		},
		{
			key: 'group_b',
			title: 'Page sections',
			flexible: true,
			stage: 'shadow',
			blockers: [ 'flexible' ],
			fields: [],
		},
		{
			key: 'group_c',
			title: 'Opening hours',
			flexible: false,
			stage: 'shadow',
			blockers: [],
			fields: [],
		},
	],
	other: [ 'plugins/legacy/report.php' ],
	other_total: 1,
} );

/**
 * The scanner report for the given plugins; after the approve POST every available adapter is on.
 *
 * @param {Object[]} plugins  Plugins.
 * @param {boolean}  approved Whether the admin approved.
 * @return {Object} Report.
 */
const integrations = ( plugins, approved ) => {
	const list = plugins.map( ( plugin ) => ( {
		...plugin,
		enabled: plugin.available && ( approved || plugin.enabled ),
	} ) );
	return {
		plugins: list,
		suggested: {
			shim: false,
			adapters_enable: list
				.filter( ( plugin ) => plugin.available && ! plugin.enabled )
				.map( ( plugin ) => plugin.adapter ),
			mirror_fields: [],
			unsupported: [],
		},
	};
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
			decodeURIComponent( url.href ).includes( '/nfields/v1/admin/tools/' ),
		( route ) => {
			const url = decodeURIComponent( route.request().url() );
			if ( url.includes( '/tools/scan' ) ) {
				return route.fulfill( { json: SCAN } );
			}
			if ( url.includes( '/tools/switch' ) ) {
				if ( state.refuse ) {
					return route.fulfill( {
						status: 500,
						json: { code: 'broken', message: 'Broken' },
					} );
				}
				if ( route.request().method() === 'POST' ) {
					const { field_key: key, decision } = route
						.request()
						.postDataJSON();
					state.decided = { key, decision };
					state.switchDoc.collections[ 0 ].fields[ 0 ].decision =
						decision;
					state.switchDoc.collections[ 0 ].fields[ 0 ].decided_by =
						'Admin';
					state.switchDoc.collections[ 0 ].fields[ 0 ].decided_at =
						'2026-12-20T10:00:00+00:00';
					state.switchDoc.collections[ 0 ].blockers = [];
				}
				return route.fulfill( { json: state.switchDoc } );
			}
			if ( url.includes( '/tools/integrations' ) ) {
				if ( route.request().method() === 'POST' ) {
					state.approved = true;
				}
				return route.fulfill( {
					json: integrations( state.plugins ?? [], state.approved ),
				} );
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
		switchDoc: switchDoc(),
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
	const panel = page.locator( '.nfields-tools__job' );

	const cards = page.locator( '.nfields-tools__card' );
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
	await expect( page.locator( '.nfields-toast__text' ) ).toHaveCount( 0 );
	expect( state.started ).toEqual( [
		'port group_a',
		'verify group_a',
		'verify group_a',
		'verify group_a',
	] );
} );

test( 'the switch panel shows blockers and stores a decision', async ( {
	page,
} ) => {
	const state = { started: [], job: null, switchDoc: switchDoc() };
	await answer( page, state );
	await login( page );
	await page.goto( TOOLS );
	await expect(
		page.getByRole( 'heading', { name: 'Before going standalone' } )
	).toBeVisible();
	const cards = page.locator( '.nfields-switch__list > li' );
	await expect( cards ).toHaveCount( 2 );
	await expect( cards.nth( 0 ) ).toContainText(
		'1 field still needs a decision.'
	);
	await expect( cards.nth( 1 ) ).toContainText( 'Holds flexible content' );
	await expect(
		page.getByText( 'Nothing to decide for: Opening hours' )
	).toBeVisible();
	await expect( page.getByText( 'themes/shop/functions.php' ) ).toBeVisible();
	await expect( page.getByText( 'plugins/legacy/report.php' ) ).toBeVisible();

	const decision = page.getByRole( 'combobox', {
		name: 'Decision for Price',
	} );
	await decision.focus();
	await decision.selectOption( 'unsupported' );
	await expect( cards.nth( 0 ) ).toContainText( 'Can go standalone' );
	// The card stays where it is, the focus too, and the date is readable.
	await expect( cards.nth( 0 ) ).toContainText(
		/Decided by Admin on (?!2026-12-20T)/
	);
	await expect( cards.nth( 0 ) ).toContainText(
		'wp nfields stage group_a standalone'
	);
	await expect( decision ).toBeFocused();
	expect( state.decided ).toEqual( {
		key: 'field_price',
		decision: 'unsupported',
	} );

	// A failed save goes back to the stored decision and says so.
	state.refuse = true;
	await decision.selectOption( 'adapter' );
	await expect( page.locator( '.nfields-toast__text' ) ).toHaveText(
		'The decision could not be saved.'
	);
	await expect( decision ).toHaveValue( 'unsupported' );
} );

test( 'the plugin panel lists known plugins and switches adapters on', async ( {
	page,
} ) => {
	const plugin = ( key, label, area, rest ) => ( {
		key,
		label,
		area,
		cover: [ 'meta', 'adapter' ],
		adapter: '',
		available: false,
		enabled: false,
		...rest,
	} );
	const state = {
		switchDoc: switchDoc(),
		started: [],
		plugins: [
			plugin( 'relevanssi', 'Relevanssi', 'search', {
				adapter: 'search-index',
				available: true,
			} ),
			plugin( 'elasticpress', 'ElasticPress', 'search', {
				adapter: 'elasticpress',
			} ),
			plugin( 'yoast', 'Yoast SEO', 'seo', {
				adapter: 'seo-analysis',
				available: true,
				enabled: true,
			} ),
		],
	};
	await login( page );
	await answer( page, state );
	await page.goto( TOOLS );

	const panel = page.getByRole( 'region', {
		name: 'Other plugins on this site',
	} );
	const cards = panel.locator( '.nfields-integrations__card' );
	await expect( cards ).toHaveCount( 3 );
	// SEO comes before search, whatever the order of the answer.
	await expect( cards.nth( 0 ) ).toContainText( 'Yoast SEO' );
	await expect( cards.nth( 0 ) ).toContainText( 'Adapter on' );
	await expect( cards.nth( 1 ) ).toContainText( 'Adapter off' );
	await expect( cards.nth( 2 ) ).toContainText( 'No adapter yet' );

	await panel.getByRole( 'button', { name: 'Switch it on' } ).click();
	await expect( cards.nth( 1 ) ).toContainText( 'Adapter on' );
	await expect(
		panel.getByRole( 'button', { name: 'Switch it on' } )
	).toHaveCount( 0 );
	expect( state.approved ).toBe( true );
} );
