const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

const ADMIN = '/wp-admin/admin.php?page=nf';

// A model answer, stubbed at the REST route: no provider is needed.
const collection = ( extra = [] ) => ( {
	key: 'group_ai_event',
	title: 'Event details',
	active: true,
	fields: [
		{
			key: 'field_ai_venue',
			label: 'Venue',
			name: 'venue',
			type: 'text',
		},
		...extra,
	],
	location: [ [ { param: 'post_type', operator: '==', value: 'post' } ] ],
} );

const ai = ( enabled ) => ( {
	enabled,
	client: true,
} );

async function setAi( page, value ) {
	// The page script assigns window.nfAdmin; add the AI state to whatever it assigns.
	await page.addInitScript( ( state ) => {
		let held;
		Object.defineProperty( window, 'nfAdmin', {
			configurable: true,
			get: () => held,
			set: ( v ) => {
				held = { ...v, ai: state };
			},
		} );
	}, value );
}

test.beforeEach( async ( { page } ) => {
	await login( page );
} );

test( 'a generated collection opens unsaved in the builder, and a follow-up changes the draft only', async ( {
	page,
} ) => {
	await setAi( page, ai( true ) );
	const writes = [];
	page.on( 'request', ( r ) => {
		if (
			/nf\/v1\/admin\/collections/.test( r.url() ) &&
			r.method() !== 'GET'
		) {
			writes.push( r.method() );
		}
	} );
	const prompts = [];
	await page.route( /nf\/v1\/admin\/ai\/collection/, async ( route ) => {
		const body = route.request().postDataJSON();
		prompts.push( body );
		const followUp = Boolean( body.current );
		await route.fulfill( {
			json: {
				ok: true,
				collection: followUp
					? collection( [
							{
								key: 'field_ai_price',
								label: 'Price',
								name: 'price',
								type: 'number',
							},
						] )
					: collection(),
				changes: followUp
					? { added: [ 'price' ], removed: [], changed: [] }
					: { added: [ 'venue' ], removed: [], changed: [] },
				errors: [],
				warnings: [],
				plan: [],
				diff: [],
				saved: false,
			},
		} );
	} );

	await page.goto( ADMIN );
	await page.getByLabel( 'Describe the collection' ).fill( 'an event' );
	await page.getByRole( 'button', { name: 'Create with AI' } ).click();

	await expect( page.getByLabel( 'Collection title' ) ).toHaveValue(
		'Event details'
	);
	await expect(
		page.getByText( 'made by AI and is not saved' )
	).toBeVisible();
	await expect( page.getByText( 'Unsaved changes' ).first() ).toBeVisible();
	expect( writes ).toEqual( [] );

	await page.getByLabel( 'What should change?' ).fill( 'add a price' );
	await page.getByRole( 'button', { name: 'Apply to the draft' } ).click();
	await expect( page.getByText( 'Added: price' ) ).toBeVisible();
	expect( prompts[ 1 ].current.title ).toBe( 'Event details' );
	expect( writes ).toEqual( [] );
} );

test( 'with AI off the box explains how to turn it on and sends nothing', async ( {
	page,
} ) => {
	await setAi( page, ai( false ) );
	let sent = 0;
	await page.route( /nf\/v1\/admin\/ai\/collection/, ( route ) => {
		sent++;
		return route.abort();
	} );
	await page.goto( ADMIN );
	await expect( page.getByText( 'AI features are off.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Open Settings' } )
	).toBeVisible();
	await expect( page.getByLabel( 'Describe the collection' ) ).toHaveCount(
		0
	);
	expect( sent ).toBe( 0 );
} );

test( 'a refused answer shows the message and leaves the list as it was', async ( {
	page,
} ) => {
	await setAi( page, ai( true ) );
	await page.route( /nf\/v1\/admin\/ai\/collection/, ( route ) =>
		route.fulfill( {
			status: 422,
			json: {
				code: 'nf_ai_invalid_output',
				message: 'The answer used a field type that is not supported.',
			},
		} )
	);
	await page.goto( ADMIN );
	await page.getByLabel( 'Describe the collection' ).fill( 'flexible' );
	await page.getByRole( 'button', { name: 'Create with AI' } ).click();
	await expect(
		page.getByText( 'field type that is not supported' )
	).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Add collection' } )
	).toBeVisible();
} );
