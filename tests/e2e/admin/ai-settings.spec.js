const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * AI settings card: turn the features on, allow a post type, keep a field name out, save and reload.
 */

const SETTINGS = '/wp-admin/admin.php?page=nfields&tab=settings';

test( 'AI settings save and load again', async ( { page } ) => {
	await login( page );
	await page.goto( SETTINGS );
	const card = page.locator( '#nfields-ai-settings' );
	await expect(
		card.getByRole( 'heading', { name: 'AI', exact: true } )
	).toBeVisible();

	await card.getByLabel( 'Turn on AI features' ).check();
	await card.getByLabel( 'Posts', { exact: true } ).check();
	await card.getByLabel( 'Field names kept from AI' ).fill( 'salary' );
	await card.getByRole( 'button', { name: 'Save AI settings' } ).click();
	await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
		'AI settings saved.'
	);

	await page.reload();
	await expect( card.getByLabel( 'Turn on AI features' ) ).toBeChecked();
	await expect( card.getByLabel( 'Posts', { exact: true } ) ).toBeChecked();
	await expect( card.getByLabel( 'Field names kept from AI' ) ).toHaveValue(
		'salary'
	);

	// Put it back.
	await card.getByLabel( 'Turn on AI features' ).uncheck();
	await card.getByLabel( 'Posts', { exact: true } ).uncheck();
	await card.getByLabel( 'Field names kept from AI' ).fill( '' );
	await card.getByRole( 'button', { name: 'Save AI settings' } ).click();
	await expect( page.locator( '.nfields-toast__text' ).last() ).toHaveText(
		'AI settings saved.'
	);
} );
