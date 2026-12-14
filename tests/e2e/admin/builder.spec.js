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
	await expect( row.getByLabel( 'Name', { exact: true } ) ).toHaveValue( 'subtitle' );

	await page.getByText( /Settings for Subtitle/ ).click();
	const show = page.getByLabel( 'Show in REST' );
	const filterable = page.getByLabel( 'Filterable in REST' );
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
	await page.getByRole( 'button', { name: 'Save collection' } ).click();
	await saved;
	await expect( page.getByRole( 'status' ).first() ).toContainText(
		'All changes saved'
	);
	expect( errors ).toEqual( [] );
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
