const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Block bindings in the block editor: a paragraph bound to an NF field shows its value, follows edits made in the NF
 * panel, writes text typed into it back to the field, and the saved value survives a reload and renders on the page.
 */

const RUN = Date.now();
const KEY = 'group_e2e_bindings';
const MAKE = 'e2e_bind_make';
const MODEL = 'e2e_bind_model';

/**
 * Call a REST route from the page through apiFetch (cookie and nonce of the logged-in editor).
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
 * A paragraph block bound to one NF field.
 *
 * @param {string} name Field name.
 * @return {string} Block markup.
 */
function bound( name ) {
	const attrs = {
		metadata: {
			bindings: {
				content: {
					source: 'nfields/field',
					args: { key: name, object: 'current' },
				},
			},
		},
	};
	return `<!-- wp:paragraph ${ JSON.stringify(
		attrs
	) } --><p></p><!-- /wp:paragraph -->`;
}

/**
 * The editor canvas: an iframe when the editor uses one, the page otherwise.
 *
 * @param {import('@playwright/test').Page} page Editor page.
 * @return {Promise<Object>} Frame locator or page.
 */
async function canvas( page ) {
	const frame = page.locator( 'iframe[name="editor-canvas"]' );
	return ( await frame.count() ) > 0
		? page.frameLocator( 'iframe[name="editor-canvas"]' )
		: page;
}

/**
 * Open the page in the block editor with the NF panel visible.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {number}                          id   Page ID.
 */
async function openEditor( page, id ) {
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	await page.evaluate( () =>
		window.wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false )
	);
	const make = page.getByLabel( 'Bound make', { exact: true } );
	// The drawer's open state is a stored preference that may apply after the first look: toggle until the panel shows.
	await expect( async () => {
		if ( ! ( await make.isVisible() ) ) {
			await page
				.getByRole( 'button', { name: 'Meta Boxes', exact: true } )
				.dispatchEvent( 'click' );
		}
		await expect( make ).toBeVisible( { timeout: 1500 } );
	} ).toPass( { timeout: 20000 } );
}

test.describe( 'block bindings in the editor', () => {
	let id = 0;

	test.beforeEach( async ( { page } ) => {
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const body = {
			key: KEY,
			title: 'E2E bindings',
			fields: [
				{
					key: 'field_e2e_bind_make',
					name: MAKE,
					label: 'Bound make',
					type: 'text',
					show_in_rest: 1,
				},
				{
					key: 'field_e2e_bind_model',
					name: MODEL,
					label: 'Bound model',
					type: 'text',
					show_in_rest: 1,
				},
			],
			location: [
				[ { param: 'post_type', operator: '==', value: 'page' } ],
			],
			active: true,
		};
		try {
			await rest(
				page,
				`/nfields/v1/admin/collections/${ KEY }`,
				'PUT',
				body
			);
		} catch {
			await rest( page, '/nfields/v1/admin/collections', 'POST', body );
		}
		const created = await rest( page, '/wp/v2/pages', 'POST', {
			title: `E2E bindings ${ RUN }`,
			status: 'draft',
			content: `${ bound( MAKE ) }\n${ bound( MODEL ) }`,
		} );
		id = created.id;
		await rest( page, `/nfields/v1/admin/objects/post/${ id }/values`, 'PUT', {
			values: {
				field_e2e_bind_make: 'Toyota',
				field_e2e_bind_model: 'Corolla',
			},
		} );
	} );

	test.afterEach( async ( { page } ) => {
		if ( id ) {
			await page.goto( '/wp-admin/admin.php?page=nfields' );
			await rest( page, `/wp/v2/pages/${ id }`, 'DELETE', {
				force: true,
			} );
		}
	} );

	test( 'bound paragraphs follow the panel and write back', async ( {
		page,
	} ) => {
		const errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await openEditor( page, id );
		const c = await canvas( page );
		const make = c.locator( '[data-type="core/paragraph"]' ).nth( 0 );
		const model = c.locator( '[data-type="core/paragraph"]' ).nth( 1 );
		await expect( make ).toHaveText( 'Toyota' );
		await expect( model ).toHaveText( 'Corolla' );

		// A value typed in the panel shows in the bound block before any save.
		await page.getByLabel( 'Bound make', { exact: true } ).fill( 'Kia' );
		await expect( make ).toHaveText( 'Kia' );

		// Text typed into a bound block shows in the panel.
		await model.click();
		await page.keyboard.press( 'End' );
		await page.keyboard.type( ' Sportage' );
		await expect(
			page.getByLabel( 'Bound model', { exact: true } )
		).toHaveValue( 'Corolla Sportage' );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).savePost()
		);
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).isSavingPost()
				)
			)
			.toBe( false );
		await expect( page.getByText( 'Fields saved.' ) ).toBeVisible();

		await openEditor( page, id );
		const again = await canvas( page );
		await expect(
			again.locator( '[data-type="core/paragraph"]' ).nth( 0 )
		).toHaveText( 'Kia' );
		await expect(
			again.locator( '[data-type="core/paragraph"]' ).nth( 1 )
		).toHaveText( 'Corolla Sportage' );

		await page.goto( `/?page_id=${ id }&preview=true` );
		await expect(
			page.locator(
				'.wp-block-post-content p.wp-block-paragraph, .entry-content p.wp-block-paragraph'
			)
		).toHaveText( [ 'Kia', 'Corolla Sportage' ] );
		expect( errors ).toEqual( [] );
	} );

	test( 'an undone block edit goes back to the stored value', async ( {
		page,
	} ) => {
		await openEditor( page, id );
		const c = await canvas( page );
		const model = c.locator( '[data-type="core/paragraph"]' ).nth( 1 );
		const panel = page.getByLabel( 'Bound model', { exact: true } );
		await expect( model ).toHaveText( 'Corolla' );

		// A panel change made before the block edit is kept by the undo.
		await panel.fill( 'Yaris' );
		await expect( model ).toHaveText( 'Yaris' );
		await model.click();
		await page.keyboard.press( 'End' );
		await page.keyboard.type( 'XY' );
		await expect( panel ).toHaveValue( 'YarisXY' );

		await expect( async () => {
			await page.evaluate( () =>
				window.wp.data.dispatch( 'core/editor' ).undo()
			);
			expect(
				await page.evaluate(
					( post ) =>
						window.wp.data
							.select( 'core' )
							.getEntityRecordEdits( 'postType', 'page', post )
							?.nfields ?? null,
					id
				)
			).toBeNull();
		} ).toPass();
		await expect( panel ).toHaveValue( 'Yaris' );
		await expect( model ).toHaveText( 'Yaris' );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).savePost()
		);
		await expect( page.getByText( 'Fields saved.' ) ).toBeVisible();
		await openEditor( page, id );
		await expect( panel ).toHaveValue( 'Yaris' );
	} );
} );
