/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	emptyForm,
	formFromPage,
	isValidPostId,
	isValidSlug,
	parentChoices,
	parentLabel,
	payloadFromForm,
	slugFromTitle,
	validateForm,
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
		{ value: 'site', label: 'Site', kind: 'nf' },
	];
	assert.equal( parentLabel( '', parents ), '' );
	assert.equal( parentLabel( 'options-general.php', parents ), 'Settings' );
	assert.equal( parentLabel( 'gone', parents ), 'gone' );
	assert.deepEqual(
		parentChoices( parents, 'site' ).map( ( p ) => p.value ),
		[ 'options-general.php' ]
	);
} );
