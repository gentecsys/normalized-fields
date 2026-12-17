const { test, expect } = require( '@playwright/test' );

const ADMIN = '/wp-admin/admin.php?page=nf';

test.beforeEach( async ( { page } ) => {
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'password' );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
} );

test( 'builds a collection with a field and REST profile, and saves it', async ( {
	page,
} ) => {
	const errors = [];
	page.on( 'console', ( m ) => {
		if ( m.type() === 'error' ) {
			errors.push( m.text() );
		}
	} );

	await page.goto( ADMIN );
	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByLabel( 'Collection title' ).fill( 'E2E collection' );
	await page.getByRole( 'button', { name: 'Add field' } ).first().click();

	const row = page.locator( '.nf-field__row' ).first();
	await row.getByLabel( 'Label', { exact: true } ).fill( 'Subtitle' );
	await expect( row.getByLabel( 'Name', { exact: true } ) ).toHaveValue(
		'subtitle'
	);

	// The REST switches live in the side card, one pair per field.
	const show = page.getByLabel( 'Show Subtitle in REST' );
	const filterable = page.getByLabel( 'Subtitle filterable in REST' );
	await expect( filterable ).toBeDisabled();
	await show.check();
	await expect( filterable ).toBeEnabled();
	await filterable.check();
	await show.uncheck();
	await expect( filterable ).not.toBeChecked();

	await show.check();
	await filterable.check();
	const saved = page.waitForResponse(
		( r ) =>
			/nf\/v1\/admin\/collections/.test( r.url() ) &&
			r.request().method() !== 'GET' &&
			r.ok()
	);
	// Save sits in the header and again in the footer.
	await page
		.getByRole( 'button', { name: 'Save collection' } )
		.first()
		.click();
	await saved;
	await expect( page.getByRole( 'status' ).first() ).toContainText(
		'All changes saved'
	);
	expect( errors ).toEqual( [] );
} );

test( 'field settings open from the Settings button and save from the footer', async ( {
	page,
} ) => {
	await page.goto( ADMIN );
	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByLabel( 'Collection title' ).fill( 'E2E footer save' );
	await page.getByRole( 'button', { name: 'Add field' } ).first().click();
	const row = page.locator( '.nf-field__row' ).first();
	await row.getByLabel( 'Label', { exact: true } ).fill( 'Notes' );

	const toggle = page.getByRole( 'button', { name: /Settings for Notes/ } );
	await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
	await toggle.click();
	await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
	const options = page.getByRole( 'group', { name: 'Options' } );
	await expect( options.getByLabel( 'Required' ) ).toBeVisible();

	const saved = page.waitForResponse(
		( r ) =>
			/nf\/v1\/admin\/collections/.test( r.url() ) &&
			r.request().method() !== 'GET' &&
			r.ok()
	);
	await page
		.getByRole( 'button', { name: 'Save collection' } )
		.last()
		.click();
	await saved;
	await expect( page.getByRole( 'status' ).first() ).toContainText(
		'All changes saved'
	);
} );

test( 'field settings describe the field type and follow a type change', async ( {
	page,
} ) => {
	await page.goto( ADMIN );
	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByRole( 'button', { name: 'Add field' } ).first().click();
	const row = page.locator( '.nf-field__row' ).first();
	await row.getByLabel( 'Label', { exact: true } ).fill( 'Items' );
	await page.getByRole( 'button', { name: /Settings for Items/ } ).click();
	const desc = page.locator( '.nf-settings__type-desc' ).first();
	await expect( desc ).toContainText( 'A single line of text' );
	await row.getByLabel( 'Type', { exact: true } ).selectOption( 'repeater' );
	await expect( desc ).toContainText( 'A list of rows' );
} );

test( 'every control in the builder has an accessible name', async ( {
	page,
} ) => {
	await page.goto( ADMIN );
	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByRole( 'button', { name: 'Add field' } ).first().click();
	const unlabelled = await page
		.locator( '.nf-builder input, .nf-builder select, .nf-builder button' )
		.evaluateAll( ( els ) =>
			els
				.filter(
					( el ) =>
						! el.getAttribute( 'aria-label' ) &&
						! el.getAttribute( 'aria-labelledby' ) &&
						! el.labels?.length &&
						! el.textContent.trim()
				)
				.map( ( el ) => el.outerHTML.slice( 0, 80 ) )
		);
	expect( unlabelled ).toEqual( [] );
} );

test( 'saving shows a toast that can be closed and dismisses on its own', async ( {
	page,
} ) => {
	await page.goto( ADMIN );
	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByLabel( 'Collection title' ).fill( 'E2E toast' );
	await page
		.getByRole( 'button', { name: 'Save collection' } )
		.first()
		.click();

	const toast = page.locator( '.nf-toast.is-success' );
	await expect( toast ).toContainText( 'Collection saved.' );
	await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
		'Collection saved.'
	);
	// Icon, first line of text and close button share one centre line.
	const middles = await toast.evaluate( ( el ) => {
		const mid = ( r ) => r.top + r.height / 2;
		const range = document.createRange();
		range.selectNodeContents( el.querySelector( '.nf-toast__text' ) );
		return [
			mid(
				el.querySelector( '.nf-toast__icon' ).getBoundingClientRect()
			),
			mid( range.getClientRects()[ 0 ] ),
			mid(
				el.querySelector( '.nf-toast__close' ).getBoundingClientRect()
			),
		];
	} );
	expect( Math.max( ...middles ) - Math.min( ...middles ) ).toBeLessThan( 2 );
	await toast.getByRole( 'button', { name: 'Dismiss notification' } ).click();
	await expect( toast ).toHaveCount( 0 );

	await page.getByLabel( 'Collection title' ).fill( 'E2E toast again' );
	await page
		.getByRole( 'button', { name: 'Save collection' } )
		.first()
		.click();
	await expect( toast ).toBeVisible();
	await expect( toast ).toHaveCount( 0, { timeout: 8000 } );
} );

test( 'nav order, type badge on the key line, and no page overflow at 390px', async ( {
	page,
} ) => {
	await page.goto( ADMIN );
	const nav = await page.locator( '.nf-nav__item' ).allTextContents();
	const order = nav.map( ( t ) => t.trim() );
	expect( order.indexOf( 'Settings' ) ).toBeGreaterThan(
		order.indexOf( 'Tools' )
	);
	expect( order.indexOf( 'Settings' ) ).toBeLessThan(
		order.indexOf( 'Health' )
	);

	await page.getByRole( 'button', { name: 'Add collection' } ).click();
	await page.getByRole( 'button', { name: 'Add field' } ).first().click();
	const row = page.locator( '.nf-field__row' ).first();
	await row.getByLabel( 'Label', { exact: true } ).fill( 'Items' );
	await row.getByLabel( 'Type', { exact: true } ).selectOption( 'repeater' );
	await expect( page.locator( '.nf-field__rows' ).first() ).toHaveText(
		'Editors can add any number of rows'
	);
	await page.getByRole( 'button', { name: /Settings for Items/ } ).click();
	await page.getByLabel( 'Minimum rows on a post' ).fill( '1' );
	await page.getByLabel( 'Maximum rows on a post' ).fill( '3' );
	await expect( page.locator( '.nf-field__rows' ).first() ).toHaveText(
		'Editors can add 1 to 3 rows'
	);
	await page.getByRole( 'button', { name: /Settings for Items/ } ).click();

	for ( const width of [ 1600, 390 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		const badge = page.locator( '.nf-type-badge--layout' ).first();
		await expect( badge ).toHaveText( 'Series' );
		const key = page.locator( '.nf-field__meta code' ).first();
		const b = await badge.boundingBox();
		const k = await key.boundingBox();
		// Same line: vertical centres within a few pixels.
		expect(
			Math.abs( b.y + b.height / 2 - ( k.y + k.height / 2 ) )
		).toBeLessThan( 6 );
	}

	await page.setViewportSize( { width: 390, height: 900 } );
	await page.getByRole( 'button', { name: /Settings for Items/ } ).click();
	const overflow = await page.evaluate(
		() =>
			document.documentElement.scrollWidth -
			document.documentElement.clientWidth
	);
	expect( overflow ).toBeLessThanOrEqual( 0 );

	// A sub-field's settings panel is narrower still: its inputs stay inside it.
	await page.getByRole( 'button', { name: 'Add sub-field' } ).first().click();
	const sub = page.locator( '.nf-field__children .nf-field__row' ).first();
	await sub.getByLabel( 'Label', { exact: true } ).fill( 'Inner' );
	await page.getByRole( 'button', { name: /Settings for Inner/ } ).click();
	const spill = await page
		.locator( '.nf-field__settings' )
		.evaluateAll( ( panels ) =>
			panels.map( ( p ) => p.scrollWidth - p.clientWidth )
		);
	expect( spill.length ).toBeGreaterThan( 1 );
	expect( Math.max( ...spill ) ).toBeLessThanOrEqual( 0 );
} );
