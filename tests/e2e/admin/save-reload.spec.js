const { test, expect } = require( '@playwright/test' );
const { login } = require( '../login' );

/**
 * Save and reload on every location that carries the NF edit form: post, term, user profile, options page
 * and comment. One collection per location holds the same set of field types; each test fills the form,
 * saves it the way an editor does, reloads, and expects the same values back.
 */

const RUN = Date.now();

const FIELDS = [
	{ type: 'text', label: 'Text field' },
	{ type: 'textarea', label: 'Textarea field' },
	{ type: 'number', label: 'Number field' },
	{ type: 'email', label: 'Email field' },
	{ type: 'url', label: 'Url field' },
	{
		type: 'select',
		label: 'Select field',
		choices: { one: 'One', two: 'Two' },
	},
	{
		type: 'radio',
		label: 'Radio field',
		choices: { red: 'Red', blue: 'Blue' },
	},
	{
		type: 'checkbox',
		label: 'Checkbox field',
		choices: { a: 'Alpha', b: 'Beta' },
	},
	{ type: 'true_false', label: 'Switch field' },
	{ type: 'range', label: 'Range field', min: 0, max: 100, step: 1 },
	{
		type: 'button_group',
		label: 'Buttons field',
		choices: { left: 'Left', right: 'Right' },
	},
	{ type: 'password', label: 'Password field' },
	{ type: 'date_picker', label: 'Date field' },
	{ type: 'date_time_picker', label: 'Date time field' },
	{ type: 'time_picker', label: 'Time field' },
	{ type: 'link', label: 'Link field' },
	{ type: 'google_map', label: 'Map field' },
	{ type: 'post_object', label: 'Post object field' },
	{ type: 'relationship', label: 'Relationship field' },
	{ type: 'page_link', label: 'Page link field' },
	{ type: 'taxonomy', label: 'Taxonomy field', taxonomy: 'category' },
	{ type: 'user', label: 'User field' },
	{ type: 'wysiwyg', label: 'Editor field', tabs: 'text' },
	{ type: 'image', label: 'Image field' },
	{ type: 'file', label: 'File field' },
	{ type: 'gallery', label: 'Gallery field' },
	{
		type: 'group',
		label: 'Group field',
		sub_fields: [ { key: 'grp', label: 'Group text', type: 'text' } ],
	},
	{
		type: 'repeater',
		label: 'Series field',
		sub_fields: [ { key: 'item', label: 'Item', type: 'text' } ],
	},
];

// Values that change on every run, so a re-run on a reused site cannot pass on stale data.
const RANGE = 10 + ( RUN % 80 );
const DAY = String( 1 + ( RUN % 27 ) ).padStart( 2, '0' );
const HOUR = String( RUN % 24 ).padStart( 2, '0' );
const MINUTE = String( RUN % 60 ).padStart( 2, '0' );
const DATE = `2026-12-${ DAY }`;
const DATE_TIME = `${ DATE }T${ HOUR }:${ MINUTE }`;
const TIME = `${ HOUR }:${ MINUTE }`;
const LINK_URL = `https://example.com/link-${ RUN }`;
const LINK_TEXT = `Link ${ RUN }`;
const MAP_ADDRESS = `E2E street ${ RUN }`;
// Digits 1 to 9 only, so no trailing zero is trimmed on the way back.
const digit = ( shift ) => 1 + ( Math.floor( RUN / 2 ** shift ) % 9 );
const MAP_LAT = `${ 10 + ( RUN % 60 ) }.${ digit( 0 ) }${ digit( 3 ) }${ digit( 5 ) }`;
const MAP_LNG = `${ 20 + ( RUN % 90 ) }.${ digit( 2 ) }${ digit( 4 ) }${ digit( 6 ) }`;
// Backslashes and quotes must survive the save.
const GROUP_TEXT = `Group C:\\dir "${ RUN }"`;
// Series rows as saved: three are added, the second moves up, the third is removed.
const ROW_A = `Row A C:\\dir "${ RUN }"`;
const ROW_B = `Row B ${ RUN }`;
const SECRET = `e2e-secret-${ RUN }`;
// Titles of the posts and the category the relation fields pick; created in beforeAll.
const TARGETS = {
	post_object: `E2E object ${ RUN }`,
	relationship: `E2E related ${ RUN }`,
	page_link: `E2E page ${ RUN }`,
	taxonomy: `E2E category ${ RUN }`,
	user: 'admin',
};

const EDITOR_TEXT = `<p>Editor ${ RUN }</p>`;
// Titles of the attachments the media fields pick; uploaded in beforeAll.
const MEDIA = {
	image: `E2E image ${ RUN }`,
	file: `E2E file ${ RUN }`,
	gallery: `E2E gallery ${ RUN }`,
};
const PNG =
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

const LOCATIONS = [
	{ id: 'post', rule: { param: 'post_type', value: 'post' } },
	{ id: 'term', rule: { param: 'taxonomy', value: 'category' } },
	{ id: 'user', rule: { param: 'user_form', value: 'all' } },
	{ id: 'comment', rule: { param: 'comment', value: 'comment' } },
	{ id: 'options', rule: { param: 'options_page', value: 'acf-options' } },
	{ id: 'menu', rule: { param: 'nav_menu', value: 'all' } },
];

/**
 * Wait for WordPress's message after a save. The address is no guide: WordPress removes `updated=1` and the like from
 * it while the page loads.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          text Message.
 */
async function expectMessage( page, text ) {
	await expect( page.locator( '#message' ) ).toContainText( text );
}

/**
 * Call a REST route from the logged-in admin page, with the cookie nonce.
 *
 * @param {import('@playwright/test').Page} page   Page on a wp-admin screen.
 * @param {string}                          path   Route, for example `/wp/v2/posts`.
 * @param {string}                          method HTTP method.
 * @param {Object}                          data   JSON body.
 * @return {Promise<Object>} Decoded response.
 */
function rest( page, path, method, data ) {
	return page.evaluate(
		async ( [ p, m, d ] ) => {
			// parse: false hands back the raw response, so a body that is not JSON (PHP output printed into the
			// response, for example) shows up in the failure instead of apiFetch's bare invalid_json.
			let res;
			try {
				res = await window.wp.apiFetch( {
					path: p,
					method: m,
					data: d,
					parse: false,
				} );
			} catch ( e ) {
				res = e;
			}
			if ( ! ( res instanceof window.Response ) ) {
				throw new Error(
					`${ m } ${ p } failed: ${ JSON.stringify( res ) }`
				);
			}
			const text = await res.text();
			let body;
			try {
				body = JSON.parse( text );
			} catch {
				throw new Error(
					`${ m } ${ p } returned ${ res.status } with a body that is not JSON (${ text.length } characters), ending: ${ text.slice( -1500 ) }`
				);
			}
			if ( ! res.ok ) {
				throw new Error(
					`${ m } ${ p } returned ${ res.status }: ${ text.slice( 0, 1000 ) }`
				);
			}
			return body;
		},
		[ path, method, data ]
	);
}

/**
 * Create the collection for one location through the admin REST route.
 *
 * @param {import('@playwright/test').Page} page     Page on the NF admin screen.
 * @param {Object}                          location One of LOCATIONS.
 * @return {Promise<string>} The collection key.
 */
async function createCollection( page, location ) {
	const key = `group_e2e_${ location.id }`;
	const fields = FIELDS.map( ( f, i ) => ( {
		key: `field_e2e_${ location.id }_${ i }`,
		label: f.label,
		name: `e2e_${ location.id }_${ f.type }`,
		type: f.type,
		...( f.choices ? { choices: f.choices } : {} ),
		...( f.taxonomy ? { taxonomy: f.taxonomy } : {} ),
		...( f.tabs ? { tabs: f.tabs } : {} ),
		...( f.sub_fields
			? {
					sub_fields: f.sub_fields.map( ( sub ) => ( {
						...sub,
						key: `field_e2e_${ location.id }_${ sub.key }`,
						name: sub.key,
					} ) ),
				}
			: {} ),
		...( f.type === 'range'
			? { min: f.min, max: f.max, step: f.step }
			: {} ),
	} ) );
	const body = {
		key,
		title: `E2E ${ location.id }`,
		fields,
		location: [
			[
				{
					param: location.rule.param,
					operator: '==',
					value: location.rule.value,
				},
			],
		],
		active: true,
	};
	// Re-runs on a used site: update when the collection exists, create otherwise.
	try {
		await rest( page, `/nfields/v1/admin/collections/${ key }`, 'PUT', body );
	} catch {
		await rest( page, '/nfields/v1/admin/collections', 'POST', body );
	}
	return key;
}

/**
 * The NF edit form mount holding the e2e fields.
 *
 * @param {import('@playwright/test').Page} page Page showing the form.
 * @return {import('@playwright/test').Locator} The mount.
 */
function nfieldsForm( page ) {
	return page
		.locator( '.nfields-edit-form-mount' )
		.filter( { hasText: 'Text field' } );
}

/**
 * Whether a response is the NF values save for an object type. `apiFetch` sends PUT as POST with
 * `X-HTTP-Method-Override: PUT`.
 *
 * @param {import('@playwright/test').Response} r    Response.
 * @param {string}                              type Object type in the route.
 * @return {boolean} Whether it is a successful save.
 */
function isSave( r, type ) {
	const req = r.request();
	const put =
		req.method() === 'PUT' ||
		req.headers()[ 'x-http-method-override' ] === 'PUT';
	return (
		put &&
		r.ok() &&
		new RegExp(
			`nfields(/|%2F)v1(/|%2F)admin(/|%2F)objects(/|%2F)${ type }.*values`
		).test( r.url() )
	);
}

/**
 * Search a relation field and pick the first matching option.
 *
 * @param {import('@playwright/test').Locator} form   The NF form.
 * @param {string}                             label  Field label.
 * @param {string}                             search Text to search for.
 */
async function pick( form, label, search ) {
	const box = form.getByRole( 'combobox', { name: label, exact: true } );
	await box.fill( search );
	// Look in the open list only: core selects on the term and profile screens have options with the same names.
	// Choose with the keyboard: the list can move while the page re-renders, which makes a click unstable.
	await expect(
		form
			.page()
			.getByRole( 'listbox' )
			.getByRole( 'option', { name: search } )
			.first()
	).toBeVisible();
	await box.press( 'ArrowDown' );
	await box.press( 'Enter' );
	await expect(
		form.locator( '.nfields-picked__label', { hasText: search } ).first()
	).toBeVisible();
}

/**
 * Upload one attachment from the logged-in admin page.
 *
 * @param {import('@playwright/test').Page} page  Page on a wp-admin screen.
 * @param {string}                          title Attachment title.
 * @param {string}                          kind  `image` or `file`.
 */
function upload( page, title, kind ) {
	return page.evaluate(
		async ( [ t, k, png ] ) => {
			const bytes =
				k === 'image'
					? Uint8Array.from( atob( png ), ( c ) => c.charCodeAt( 0 ) )
					: new TextEncoder().encode( t );
			const type = k === 'image' ? 'image/png' : 'text/plain';
			const name = `${ t.replace( /\W+/g, '-' ) }.${
				k === 'image' ? 'png' : 'txt'
			}`;
			const body = new FormData();
			body.append( 'file', new Blob( [ bytes ], { type } ), name );
			body.append( 'title', t );
			const res = await window.wp.apiFetch( {
				path: '/wp/v2/media',
				method: 'POST',
				body,
			} );
			if ( ! res?.id ) {
				throw new Error( `Upload failed for ${ t }` );
			}
			return res.id;
		},
		[ title, kind, PNG ]
	);
}

/**
 * Open a media field's library, find the attachment by title and select it.
 *
 * @param {import('@playwright/test').Locator} form   The NF form.
 * @param {string}                             label  Field label.
 * @param {string}                             button Name of the field's add button.
 * @param {string}                             title  Attachment title.
 */
async function chooseMedia( form, label, button, title ) {
	const page = form.page();
	const field = form.getByRole( 'group', { name: label, exact: true } );
	await field.getByRole( 'button', { name: button } ).click();
	const modal = page.locator( '.media-modal:visible' );
	await modal.getByRole( 'tab', { name: 'Media Library' } ).click();
	await modal.getByRole( 'searchbox' ).fill( title );
	// Core labels each tile with the attachment title; image tiles hold no text.
	const tile = modal.locator( `.attachment[aria-label="${ title }"]` );
	await expect( tile ).toBeVisible();
	await tile.click();
	await modal.locator( '.media-toolbar-primary .button-primary' ).click();
	await expect( modal ).toBeHidden();
	await expect(
		field.locator( '.nfields-picked__label', { hasText: title } ).first()
	).toBeVisible();
}

/**
 * Fill every field of the form with a fixed value.
 *
 * @param {import('@playwright/test').Page} page Page showing the form.
 */
async function fill( page ) {
	const form = nfieldsForm( page );
	const text = form.getByLabel( 'Text field', { exact: true } );
	await text.fill( `Hello ${ RUN }` );
	// Typed text goes to whichever element has focus; check it reached the field.
	await expect( text ).toHaveValue( `Hello ${ RUN }` );
	await form
		.getByLabel( 'Textarea field', { exact: true } )
		.fill( 'Line one\nLine two' );
	await form
		.getByLabel( 'Number field', { exact: true } )
		.fill( String( 40 + ( RUN % 50 ) ) );
	await form
		.getByLabel( 'Email field', { exact: true } )
		.fill( 'e2e@example.com' );
	await form
		.getByLabel( 'Url field', { exact: true } )
		.fill( `https://example.com/${ RUN }` );
	await form
		.getByLabel( 'Select field', { exact: true } )
		.selectOption( 'two' );
	await form.getByRole( 'radio', { name: 'Blue' } ).check();
	await form.getByRole( 'checkbox', { name: 'Alpha' } ).check();
	await form.getByRole( 'checkbox', { name: 'Beta' } ).check();
	await form.getByLabel( 'Switch field', { exact: true } ).check();
	// The range control has a slider and a number box with the same name; use the number box.
	await form
		.getByRole( 'spinbutton', { name: 'Range field', exact: true } )
		.fill( String( RANGE ) );
	await form.getByRole( 'radio', { name: 'Right' } ).check();
	await form.getByLabel( 'Password field', { exact: true } ).fill( SECRET );
	await form.getByLabel( 'Date field', { exact: true } ).fill( DATE );
	await form
		.getByLabel( 'Date time field', { exact: true } )
		.fill( DATE_TIME );
	await form.getByLabel( 'Time field', { exact: true } ).fill( TIME );
	const link = form.getByRole( 'group', { name: 'Link field', exact: true } );
	await link.getByLabel( 'URL', { exact: true } ).fill( LINK_URL );
	await link.getByLabel( 'Link text', { exact: true } ).fill( LINK_TEXT );
	await link.getByLabel( 'Open in a new tab' ).check();
	const map = form.getByRole( 'group', { name: 'Map field', exact: true } );
	await map.getByLabel( 'Address', { exact: true } ).fill( MAP_ADDRESS );
	await map.getByLabel( 'Latitude', { exact: true } ).fill( MAP_LAT );
	await map.getByLabel( 'Longitude', { exact: true } ).fill( MAP_LNG );
	await pick( form, 'Post object field', TARGETS.post_object );
	await pick( form, 'Relationship field', TARGETS.relationship );
	await pick( form, 'Page link field', TARGETS.page_link );
	await pick( form, 'Taxonomy field', TARGETS.taxonomy );
	await pick( form, 'User field', TARGETS.user );
	await form
		.getByLabel( 'Editor field', { exact: true } )
		.fill( EDITOR_TEXT );
	await chooseMedia( form, 'Image field', 'Select image', MEDIA.image );
	await chooseMedia( form, 'File field', 'Select file', MEDIA.file );
	await chooseMedia( form, 'Gallery field', 'Add images', MEDIA.gallery );
	const group = form.getByRole( 'group', {
		name: 'Group field',
		exact: true,
	} );
	await group.getByLabel( 'Group text', { exact: true } ).fill( GROUP_TEXT );
	const series = form.getByRole( 'group', {
		name: 'Series field',
		exact: true,
	} );
	const rows = series.locator( '.nfields-series__row' );
	const add = series.getByRole( 'button', { name: 'Add row' } );
	await add.click();
	await rows.nth( 0 ).getByLabel( 'Item', { exact: true } ).fill( ROW_B );
	await add.click();
	await rows.nth( 1 ).getByLabel( 'Item', { exact: true } ).fill( ROW_A );
	await add.click();
	await rows.nth( 2 ).getByLabel( 'Item', { exact: true } ).fill( 'Gone' );
	// Reorder: the second row moves up. Then drop the third.
	await rows.nth( 1 ).getByRole( 'button', { name: 'Move up' } ).click();
	await rows.nth( 2 ).getByRole( 'button', { name: 'Remove row' } ).click();
	await expect( rows ).toHaveCount( 2 );
	await expect(
		rows.nth( 0 ).getByLabel( 'Item', { exact: true } )
	).toHaveValue( ROW_A );
}

/**
 * Expect every field of the form to hold the values `fill()` set.
 *
 * @param {import('@playwright/test').Page} page Page showing the form.
 */
async function expectFilled( page ) {
	const form = nfieldsForm( page );
	await expect(
		form.getByLabel( 'Text field', { exact: true } )
	).toHaveValue( `Hello ${ RUN }`, { timeout: 15000 } );
	await expect(
		form.getByLabel( 'Textarea field', { exact: true } )
	).toHaveValue( 'Line one\nLine two' );
	await expect(
		form.getByLabel( 'Number field', { exact: true } )
	).toHaveValue( String( 40 + ( RUN % 50 ) ) );
	await expect(
		form.getByLabel( 'Email field', { exact: true } )
	).toHaveValue( 'e2e@example.com' );
	await expect( form.getByLabel( 'Url field', { exact: true } ) ).toHaveValue(
		`https://example.com/${ RUN }`
	);
	await expect(
		form.getByLabel( 'Select field', { exact: true } )
	).toHaveValue( 'two' );
	await expect( form.getByRole( 'radio', { name: 'Blue' } ) ).toBeChecked();
	await expect(
		form.getByRole( 'checkbox', { name: 'Alpha' } )
	).toBeChecked();
	await expect(
		form.getByRole( 'checkbox', { name: 'Beta' } )
	).toBeChecked();
	await expect(
		form.getByLabel( 'Switch field', { exact: true } )
	).toBeChecked();
	await expect(
		form.getByRole( 'spinbutton', { name: 'Range field', exact: true } )
	).toHaveValue( String( RANGE ) );
	await expect( form.getByRole( 'radio', { name: 'Right' } ) ).toBeChecked();
	await expect(
		form.getByLabel( 'Password field', { exact: true } )
	).toHaveValue( SECRET );
	await expect(
		form.getByLabel( 'Date field', { exact: true } )
	).toHaveValue( DATE );
	await expect(
		form.getByLabel( 'Date time field', { exact: true } )
	).toHaveValue( DATE_TIME );
	await expect(
		form.getByLabel( 'Time field', { exact: true } )
	).toHaveValue( TIME );
	const link = form.getByRole( 'group', { name: 'Link field', exact: true } );
	await expect( link.getByLabel( 'URL', { exact: true } ) ).toHaveValue(
		LINK_URL
	);
	await expect( link.getByLabel( 'Link text', { exact: true } ) ).toHaveValue(
		LINK_TEXT
	);
	await expect( link.getByLabel( 'Open in a new tab' ) ).toBeChecked();
	const map = form.getByRole( 'group', { name: 'Map field', exact: true } );
	await expect( map.getByLabel( 'Address', { exact: true } ) ).toHaveValue(
		MAP_ADDRESS
	);
	await expect( map.getByLabel( 'Latitude', { exact: true } ) ).toHaveValue(
		MAP_LAT
	);
	await expect( map.getByLabel( 'Longitude', { exact: true } ) ).toHaveValue(
		MAP_LNG
	);
	await expect(
		form
			.getByRole( 'group', { name: 'Group field', exact: true } )
			.getByLabel( 'Group text', { exact: true } )
	).toHaveValue( GROUP_TEXT );
	const rows = form
		.getByRole( 'group', { name: 'Series field', exact: true } )
		.locator( '.nfields-series__row' );
	await expect( rows ).toHaveCount( 2 );
	await expect(
		rows.nth( 0 ).getByLabel( 'Item', { exact: true } )
	).toHaveValue( ROW_A );
	await expect(
		rows.nth( 1 ).getByLabel( 'Item', { exact: true } )
	).toHaveValue( ROW_B );
	await expect(
		form.getByLabel( 'Editor field', { exact: true } )
	).toHaveValue( EDITOR_TEXT );
	for ( const [ label, title ] of [
		[ 'Image field', MEDIA.image ],
		[ 'File field', MEDIA.file ],
		[ 'Gallery field', MEDIA.gallery ],
	] ) {
		await expect(
			form
				.getByRole( 'group', { name: label, exact: true } )
				.locator( '.nfields-picked__label', { hasText: title } )
		).toBeVisible();
	}
	for ( const name of Object.values( TARGETS ) ) {
		await expect(
			form.locator( '.nfields-picked__label', { hasText: name } ).first()
		).toBeVisible();
	}
}

test.describe( 'save and reload on every location', () => {
	const keys = {};

	test.beforeAll( async ( { browser } ) => {
		const page = await browser.newPage();
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		for ( const location of LOCATIONS ) {
			keys[ location.id ] = await createCollection( page, location );
		}
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		for ( const type of [ 'post_object', 'relationship', 'page_link' ] ) {
			await rest( page, '/wp/v2/posts', 'POST', {
				title: TARGETS[ type ],
				status: 'publish',
			} );
		}
		await upload( page, MEDIA.image, 'image' );
		await upload( page, MEDIA.file, 'file' );
		await upload( page, MEDIA.gallery, 'image' );
		await rest( page, '/wp/v2/categories', 'POST', {
			name: TARGETS.taxonomy,
		} );
		await page.close();
	} );

	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test( 'post edit screen', async ( { page } ) => {
		const errors = [];
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const post = await rest( page, '/wp/v2/posts', 'POST', {
			title: 'E2E save reload',
			status: 'draft',
		} );
		const url = `/wp-admin/post.php?post=${ post.id }&action=edit`;
		await page.goto( url );
		// The block editor may greet with the welcome guide.
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/preferences' )
				.set( 'core/edit-post', 'welcomeGuide', false )
		);
		// A fresh site opens the meta box pane collapsed; open it.
		const pane = page.getByRole( 'button', {
			name: 'Meta Boxes',
			exact: true,
		} );
		const mount = page
			.locator( '.nfields-edit-form-mount' )
			.filter( { hasText: 'Text field' } );
		if ( ! ( await mount.isVisible() ) ) {
			await pane.dispatchEvent( 'click' );
		}
		await fill( page );
		// The title sits in the editor canvas iframe; edit it through the store and save like the Save button.
		const saved = page.waitForResponse( ( r ) => isSave( r, 'post' ) );
		await page.evaluate( ( title ) => {
			window.wp.data.dispatch( 'core/editor' ).editPost( { title } );
			return window.wp.data.dispatch( 'core/editor' ).savePost();
		}, `E2E save reload ${ RUN }` );
		await saved;
		await page.goto( url );
		await expectFilled( page );
		expect( errors ).toEqual( [] );
		await rest( page, `/wp/v2/posts/${ post.id }`, 'DELETE', {
			force: true,
		} );
	} );

	test( 'term edit screen', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const term = await rest( page, '/wp/v2/categories', 'POST', {
			name: `E2E term ${ Date.now() }`,
		} );
		const url = `/wp-admin/term.php?taxonomy=category&tag_ID=${ term.id }&post_type=post`;
		await page.goto( url );
		await fill( page );
		await page.getByRole( 'button', { name: 'Update' } ).click();
		await expectMessage( page, 'Category updated.' );
		await page.goto( url );
		await expectFilled( page );
		await rest( page, `/wp/v2/categories/${ term.id }`, 'DELETE', {
			force: true,
		} );
	} );

	test( 'term add screen', async ( { page } ) => {
		const name = `E2E added term ${ Date.now() }`;
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		await fill( page );
		await page.locator( '#tag-name' ).fill( name );
		await page.locator( '#addtag #submit' ).click();
		await expect(
			page.locator( '#the-list' ).getByRole( 'link', {
				name,
				exact: true,
			} )
		).toBeVisible();
		// The screen stays open for the next term, with empty fields.
		await expect(
			page
				.locator( '.nfields-edit-form-mount' )
				.getByLabel( 'Text field', { exact: true } )
		).toHaveValue( '' );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const [ term ] = await rest(
			page,
			`/wp/v2/categories?search=${ encodeURIComponent( name ) }`,
			'GET'
		);
		await page.goto(
			`/wp-admin/term.php?taxonomy=category&tag_ID=${ term.id }&post_type=post`
		);
		await expectFilled( page );
		await rest( page, `/wp/v2/categories/${ term.id }`, 'DELETE', {
			force: true,
		} );
	} );

	test( 'menu screen', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const menu = await rest( page, '/wp/v2/menus', 'POST', {
			name: `E2E menu ${ Date.now() }`,
		} );
		const url = `/wp-admin/nav-menus.php?action=edit&menu=${ menu.id }`;
		await page.goto( url );
		await fill( page );
		const saved = page.waitForResponse( ( r ) => isSave( r, 'term' ) );
		await page.locator( '#save_menu_footer' ).click();
		await saved;
		await expectMessage( page, 'has been updated.' );
		await page.goto( url );
		await expectFilled( page );
		await rest( page, `/wp/v2/menus/${ menu.id }`, 'DELETE', {
			force: true,
		} );
	} );

	test( 'menu item fields', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const body = {
			key: 'group_e2e_menu_item',
			title: 'E2E menu item',
			fields: [
				{
					key: 'field_e2e_menu_item_note',
					label: 'Item note',
					name: 'e2e_item_note',
					type: 'text',
				},
				{
					key: 'field_e2e_menu_item_rows',
					label: 'Item rows',
					name: 'e2e_item_rows',
					type: 'repeater',
					sub_fields: [
						{
							key: 'field_e2e_menu_item_row_text',
							label: 'Item row text',
							name: 'text',
							type: 'text',
						},
						{
							key: 'field_e2e_menu_item_row_body',
							label: 'Item row body',
							name: 'body',
							type: 'wysiwyg',
						},
					],
				},
			],
			location: [
				[ { param: 'nav_menu_item', operator: '==', value: 'all' } ],
			],
			active: true,
		};
		try {
			await rest(
				page,
				'/nfields/v1/admin/collections/group_e2e_menu_item',
				'PUT',
				body
			);
		} catch {
			await rest( page, '/nfields/v1/admin/collections', 'POST', body );
		}
		const menu = await rest( page, '/wp/v2/menus', 'POST', {
			name: `E2E item menu ${ Date.now() }`,
		} );
		const ids = [];
		for ( const title of [ 'First', 'Second' ] ) {
			const item = await rest( page, '/wp/v2/menu-items', 'POST', {
				title,
				url: 'https://example.com/',
				status: 'publish',
				menus: menu.id,
				menu_order: ids.length + 1,
			} );
			ids.push( item.id );
		}
		const url = `/wp-admin/nav-menus.php?action=edit&menu=${ menu.id }`;
		const items = ids.map( ( id ) => page.locator( `#menu-item-${ id }` ) );
		const note = ( item ) =>
			item.getByLabel( 'Item note', { exact: true } );
		const open = async () => {
			await page.goto( url );
			for ( const item of items ) {
				await item.locator( '.item-edit' ).click();
				await expect( note( item ) ).toBeVisible();
			}
		};
		await open();
		for ( const [ n, item ] of items.entries() ) {
			// Labels point to the field of their own item.
			await item.getByText( 'Item note', { exact: true } ).click();
			await expect( note( item ) ).toBeFocused();
			await note( item ).fill( `Item ${ n } ${ RUN }` );
			await item.getByRole( 'button', { name: 'Add row' } ).click();
			await item.getByLabel( 'Item row text' ).fill( `Row ${ n }` );
		}
		// Rows inside an item are not menu items: core still moves the item by one.
		await items[ 0 ].locator( '.menus-move-down' ).click();
		await expect( page.locator( '#menu-to-edit > li' ).first() ).toHaveId(
			`menu-item-${ ids[ 1 ] }`
		);
		// Moving reloads an editor's iframe empty; it is built again, for the item and for a row.
		const editors = items[ 0 ].locator( '.mce-edit-area iframe' );
		const ready = ( n ) =>
			expect(
				editors.nth( n ).contentFrame().locator( 'body#tinymce' )
			).toBeVisible();
		await ready( 0 );
		await items[ 0 ].getByRole( 'button', { name: 'Add row' } ).click();
		await ready( 1 );
		await items[ 0 ]
			.locator( '.nfields-series__row' )
			.nth( 0 )
			.getByRole( 'button', { name: 'Move down' } )
			.click();
		await expect( editors ).toHaveCount( 2 );
		await ready( 0 );
		await ready( 1 );
		await items[ 0 ]
			.locator( '.nfields-series__row' )
			.nth( 1 )
			.getByRole( 'button', { name: 'Move up' } )
			.click();
		await page.locator( '#save_menu_footer' ).click();
		await expectMessage( page, 'has been updated.' );
		await open();
		await expect( page.locator( '#menu-to-edit > li' ).first() ).toHaveId(
			`menu-item-${ ids[ 1 ] }`
		);
		for ( const [ n, item ] of items.entries() ) {
			await expect( note( item ) ).toHaveValue( `Item ${ n } ${ RUN }` );
			await expect(
				item.locator( '.nfields-series__row' ).first()
			).toContainText( `Row ${ n }` );
		}
		await rest( page, `/wp/v2/menus/${ menu.id }`, 'DELETE', {
			force: true,
		} );
		await rest(
			page,
			'/nfields/v1/admin/collections/group_e2e_menu_item',
			'DELETE'
		).catch( () => {} );
	} );

	test( 'user profile screen', async ( { page } ) => {
		const url = '/wp-admin/profile.php';
		await page.goto( url );
		await fill( page );
		await page.getByRole( 'button', { name: 'Update Profile' } ).click();
		await expectMessage( page, 'Profile updated.' );
		await page.goto( url );
		await expectFilled( page );
	} );

	test( 'user add screen', async ( { page } ) => {
		const loginName = `e2e_user_${ Date.now() }`;
		await page.goto( '/wp-admin/user-new.php' );
		// WordPress fills in a generated password once its strength meter has loaded, and on some versions moves
		// focus to that field; typing before then can land in the password field instead of NF's.
		await expect( page.locator( '#pass1' ) ).not.toHaveValue( '' );
		await fill( page );
		await page.locator( '#user_login' ).fill( loginName );
		await page.locator( '#email' ).fill( `${ loginName }@example.com` );
		await page.locator( '#send_user_notification' ).uncheck();
		// Record what the form posts, so a failure tells a client loss (value missing from the post) from a server one.
		const posted = page.waitForRequest(
			( r ) => r.method() === 'POST' && r.url().includes( 'user-new.php' )
		);
		await page.locator( '#createusersub' ).click();
		const body = new URLSearchParams( ( await posted ).postData() ?? '' );
		expect(
			body.has( 'nfields_new_values' ),
			'the form posts nfields_new_values'
		).toBe( true );
		expect(
			body.get( 'nfields_new_values' ),
			'text value is in the posted nfields_new_values'
		).toContain( `Hello ${ RUN }` );
		await page.waitForURL( /users\.php\?.*id=\d+/ );
		const id = new URL( page.url() ).searchParams.get( 'id' );
		await page.goto( `/wp-admin/user-edit.php?user_id=${ id }` );
		await expectFilled( page );
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		await rest( page, `/wp/v2/users/${ id }`, 'DELETE', {
			force: true,
			reassign: 1,
		} );
	} );

	test( 'user profile saves on the first click with no field changed', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/profile.php' );
		await expect(
			page
				.locator( '.nfields-edit-form-mount' )
				.getByLabel( 'Text field', { exact: true } )
		).toBeVisible();
		await page.getByRole( 'button', { name: 'Update Profile' } ).click();
		await expectMessage( page, 'Profile updated.' );
	} );

	test( 'options page', async ( { page } ) => {
		const url = '/wp-admin/admin.php?page=nfields-options-acf-options';
		await page.goto( url );
		await expect(
			page.locator( '.nfields-options-card .nfields-edit-form' ).first()
		).toBeVisible();
		await fill( page );
		const saved = page.waitForResponse( ( r ) => isSave( r, 'options' ) );
		// After the fields save, the page's own form submits and reloads the page.
		const reloaded = page.waitForResponse(
			( r ) =>
				r.request().resourceType() === 'document' &&
				r.request().method() === 'POST' &&
				r.url().includes( 'page=nfields-options-acf-options' )
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await saved;
		await reloaded;
		await page.waitForLoadState( 'load' );
		await expect( page.locator( '#nfields-options-saved' ) ).toBeVisible();
		await page.goto( url );
		await expectFilled( page );
	} );

	test( 'comment edit screen', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=nfields' );
		const post = await rest( page, '/wp/v2/posts', 'POST', {
			title: 'E2E comment host',
			status: 'publish',
			comment_status: 'open',
		} );
		const comment = await rest( page, '/wp/v2/comments', 'POST', {
			post: post.id,
			content: 'E2E comment',
			author_name: 'E2E',
			author_email: 'e2e@example.com',
			status: 'approved',
		} );
		const url = `/wp-admin/comment.php?action=editcomment&c=${ comment.id }`;
		await page.goto( url );
		await fill( page );
		const saved = page.waitForResponse( ( r ) => isSave( r, 'comment' ) );
		await page.getByRole( 'button', { name: 'Update' } ).click();
		await saved;
		// WordPress then sends the editor to the comments list.
		await page.waitForURL( /edit-comments\.php/ );
		await page.goto( url );
		await expectFilled( page );
		await rest( page, `/wp/v2/comments/${ comment.id }`, 'DELETE', {
			force: true,
		} );
		await rest( page, `/wp/v2/posts/${ post.id }`, 'DELETE', {
			force: true,
		} );
	} );
} );
