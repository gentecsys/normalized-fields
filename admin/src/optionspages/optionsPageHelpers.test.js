/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	capabilityChoices,
	emptyForm,
	formFromPage,
	isValidPostId,
	isValidSlug,
	parentChoices,
	parentCycles,
	parentLabel,
	payloadFromForm,
	slugFromTitle,
	validateForm,
	withAdminMenus,
} from './optionsPageHelpers.js';

test( 'slugFromTitle lower-cases, strips accents and dashes', () => {
	assert.equal( slugFromTitle( 'Theme Settings' ), 'theme-settings' );
	assert.equal(
		slugFromTitle( '  Ajustes de Visión!  ' ),
		'ajustes-de-vision'
	);
	assert.equal( slugFromTitle( '2026' ), '2026' );
	assert.equal( slugFromTitle( '***' ), '' );
} );

test( 'slug and value location checks', () => {
	assert.equal( isValidSlug( '' ), true );
	assert.equal( isValidSlug( 'my-page_2' ), true );
	assert.equal( isValidSlug( 'My Page' ), false );
	assert.equal( isValidPostId( '' ), true );
	assert.equal( isValidPostId( 'term_5' ), true );
	assert.equal( isValidPostId( 'bad id' ), false );
} );

test( 'validateForm reports each problem', () => {
	assert.deepEqual( validateForm( { ...emptyForm(), title: 'A' } ), {} );
	const errors = validateForm( {
		...emptyForm(),
		title: ' ',
		slug: 'A B',
		post_id: '!',
		position: 'x',
	} );
	assert.deepEqual( Object.keys( errors ).sort(), [
		'position',
		'post_id',
		'slug',
		'title',
	] );
	assert.ok(
		validateForm( { ...emptyForm(), title: 'A', slug: 'a', parent: 'a' } )
			.parent
	);
} );

test( 'payloadFromForm trims, types the position and omits an empty slug', () => {
	const body = payloadFromForm( {
		...emptyForm(),
		title: ' Site ',
		position: '81',
	} );
	assert.equal( body.title, 'Site' );
	assert.equal( body.position, 81 );
	assert.equal( 'slug' in body, false );
	assert.equal(
		payloadFromForm( { ...emptyForm(), title: 'A', slug: 'a' } ).slug,
		'a'
	);
	assert.equal(
		payloadFromForm( { ...emptyForm(), title: 'A' } ).position,
		null
	);
} );

test( 'formFromPage hides a menu title that repeats the title', () => {
	const form = formFromPage( {
		title: 'Site',
		menu_title: 'Site',
		slug: 'site',
		position: null,
		redirect: false,
	} );
	assert.equal( form.menu_title, '' );
	assert.equal( form.position, '' );
	assert.equal( form.redirect, false );
	assert.equal(
		formFromPage( { title: 'S', menu_title: 'M' } ).menu_title,
		'M'
	);
} );

test( 'parent label and choices', () => {
	const parents = [
		{ value: 'options-general.php', label: 'Settings', kind: 'core' },
		{ value: 'site', label: 'Site', kind: 'nfields' },
	];
	assert.equal( parentLabel( '', parents ), '' );
	assert.equal( parentLabel( 'options-general.php', parents ), 'Settings' );
	assert.equal( parentLabel( 'gone', parents ), 'gone' );
	assert.deepEqual(
		parentChoices( parents, 'site' ).map( ( p ) => p.value ),
		[ 'options-general.php' ]
	);
} );

test( 'a saved parent that is gone stays in the choices', () => {
	const parents = [ { value: 'site', label: 'Site', kind: 'nfields' } ];
	assert.deepEqual( parentChoices( parents, 'a', 'gone' )[ 1 ], {
		value: 'gone',
		label: 'gone',
		kind: 'missing',
	} );
	assert.equal( parentChoices( parents, 'a', 'site' ).length, 1 );
} );

test( 'admin menus replace the core menus and keep the options pages', () => {
	const parents = [
		{ value: 'options-general.php', label: 'Settings', kind: 'core' },
		{ value: 'site', label: 'Site', kind: 'nfields' },
	];
	assert.equal( withAdminMenus( parents, undefined ), parents );
	assert.deepEqual(
		withAdminMenus( parents, [ { value: 'shop', label: 'Shop' } ] ).map(
			( p ) => p.value
		),
		[ 'shop', 'site' ]
	);
} );

test( 'capabilities: usual ones first, each once, the page’s own kept', () => {
	const all = capabilityChoices(
		[ 'edit_posts', 'manage_shop' ],
		'custom_cap'
	);
	assert.equal( all[ 0 ], 'manage_options' );
	assert.equal( all.filter( ( c ) => c === 'edit_posts' ).length, 1 );
	assert.ok( all.includes( 'manage_shop' ) && all.includes( 'custom_cap' ) );
	assert.ok( capabilityChoices( undefined, 'x' ).includes( 'x' ) );
} );

test( 'parentCycles finds parents that run in a circle', () => {
	const pages = [
		{ slug: 'a', parent: 'b' },
		{ slug: 'b', parent: '' },
		{ slug: 'c', parent: 'a' },
	];
	assert.equal( parentCycles( 'b', 'c', pages ), true );
	assert.equal( parentCycles( 'b', 'a', pages ), true );
	assert.equal( parentCycles( 'a', 'tools.php', pages ), false );
	assert.equal( parentCycles( 'c', 'b', pages ), false );
	assert.equal( parentCycles( '', 'a', pages ), false );
	const errors = validateForm(
		{ ...emptyForm(), title: 'B', slug: 'b', parent: 'c' },
		{ slug: 'b', pages }
	);
	assert.equal( errors.parent, 'parent_cycle' );
} );
