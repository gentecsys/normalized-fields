/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	canAdd,
	fromIds,
	holdsList,
	isBlank,
	linkKind,
	linkKinds,
	linkValue,
	switchLinkKind,
	mapValue,
	mediaLimitError,
	moveId,
	searchPath,
	startIds,
	toIds,
	toOption,
} from './controlHelpers.js';
import { dirtyValues, initialValue, isSupported } from './formHelpers.js';

describe( 'controlHelpers', () => {
	it( 'reads IDs from any stored shape', () => {
		assert.deepEqual( toIds( '12' ), [ 12 ] );
		assert.deepEqual(
			toIds( [ 3, '4', { ID: 5 }, 3, 0, 'x' ] ),
			[ 3, 4, 5 ]
		);
		assert.deepEqual( toIds( '' ), [] );
		assert.deepEqual( toIds( null ), [] );
	} );

	it( 'knows which fields hold a list', () => {
		assert.equal( holdsList( { type: 'gallery' } ), true );
		assert.equal( holdsList( { type: 'relationship' } ), true );
		assert.equal( holdsList( { type: 'post_object', multiple: 1 } ), true );
		assert.equal(
			holdsList( { type: 'post_object', multiple: 0 } ),
			false
		);
		assert.equal( holdsList( { type: 'image' } ), false );
	} );

	it( 'starts and stores single and list values', () => {
		const one = { type: 'image' };
		assert.equal( startIds( one, '7' ), 7 );
		assert.equal( startIds( one, '' ), '' );
		assert.equal( fromIds( one, [] ), '' );
		assert.equal( fromIds( one, [ 9, 10 ] ), 9 );
		const gallery = { type: 'gallery', max: 2 };
		assert.deepEqual( startIds( gallery, [ 1, 2 ] ), [ 1, 2 ] );
		assert.deepEqual( fromIds( gallery, [ 1, 2, 3 ] ), [ 1, 2 ] );
	} );

	it( 'stops adding at the maximum', () => {
		assert.equal( canAdd( { type: 'image' }, [ 1 ] ), false );
		assert.equal( canAdd( { type: 'image' }, [] ), true );
		assert.equal( canAdd( { type: 'gallery', max: 2 }, [ 1, 2 ] ), false );
		assert.equal(
			canAdd( { type: 'gallery', max: '' }, [ 1, 2, 3 ] ),
			true
		);
	} );

	it( 'moves an ID within range only', () => {
		assert.deepEqual( moveId( [ 1, 2, 3 ], 0, 1 ), [ 2, 1, 3 ] );
		const same = [ 1, 2 ];
		assert.equal( moveId( same, 0, -1 ), same );
	} );

	it( 'builds search paths per relation type', () => {
		assert.match(
			searchPath( { type: 'user' }, 'a b' ),
			/^\/wp\/v2\/users.*search=a%20b/
		);
		assert.match(
			searchPath(
				{ type: 'post_object', post_type: [ 'page', 'post' ] },
				'x'
			),
			/subtype=page,post/
		);
		// No post type limit (missing or empty): no subtype, which the REST search would reject.
		for ( const types of [ undefined, null, '', [] ] ) {
			assert.doesNotMatch(
				searchPath( { type: 'post_object', post_type: types }, 'x' ),
				/subtype/
			);
		}
		assert.match(
			searchPath( { type: 'taxonomy' }, 'x', 'tags' ),
			/^\/wp\/v2\/tags\?/
		);
	} );

	it( 'turns REST items into options', () => {
		assert.deepEqual( toOption( { id: 4, title: 'Hello' } ), {
			value: 4,
			label: 'Hello',
		} );
		assert.deepEqual( toOption( { id: 4, title: { rendered: 'T' } } ), {
			value: 4,
			label: 'T',
		} );
		assert.deepEqual( toOption( { id: 5, name: 'Ann' } ), {
			value: 5,
			label: 'Ann',
		} );
		assert.equal( toOption( {} ), null );
	} );

	it( 'fills missing link and map parts', () => {
		assert.deepEqual( linkValue( '' ), {
			url: '',
			title: '',
			target: '',
			type: 'external',
			post_id: 0,
		} );
		assert.equal( linkValue( { target: '_blank' } ).target, '_blank' );
		assert.equal( mapValue( { lat: 1.5 } ).lat, '1.5' );
		assert.equal( isBlank( linkValue( { title: 'only' } ) ), true );
		assert.equal( isBlank( mapValue( { address: 'x' } ) ), false );
	} );

	it( 'supports the new types and sends them back as the controls shape them', () => {
		for ( const type of [
			'image',
			'file',
			'gallery',
			'post_object',
			'page_link',
			'relationship',
			'user',
			'taxonomy',
			'link',
			'google_map',
			'wysiwyg',
		] ) {
			assert.equal( isSupported( type ), true, type );
		}
		assert.equal( initialValue( { type: 'image' }, '5' ), 5 );
		assert.deepEqual(
			initialValue( { type: 'gallery' }, [ '1', '2' ] ),
			[ 1, 2 ]
		);
		assert.equal( initialValue( { type: 'link' }, '' ).url, '' );
		assert.equal(
			initialValue( { type: 'wysiwyg' }, '<p>x</p>' ),
			'<p>x</p>'
		);
	} );

	it( 'stores an empty link or map as empty and sends only what changed', () => {
		const fields = [
			{ key: 'f_link', type: 'link' },
			{ key: 'f_map', type: 'google_map' },
			{ key: 'f_img', type: 'image' },
		];
		const initial = {
			f_link: linkValue( { url: 'https://a.test' } ),
			f_map: mapValue( '' ),
			f_img: 3,
		};
		const current = {
			f_link: linkValue( { title: 'only title' } ),
			f_map: mapValue( '' ),
			f_img: 3,
		};
		assert.deepEqual( dirtyValues( fields, initial, current ), {
			f_link: '',
		} );
		current.f_img = 8;
		assert.equal( dirtyValues( fields, initial, current ).f_img, 8 );
	} );
} );

describe( 'mediaLimitError', () => {
	const file = {
		filename: 'a.jpg',
		filesizeInBytes: 2 * 1048576,
		width: 800,
		height: 600,
	};
	it( 'accepts a file inside every limit', () => {
		assert.equal(
			mediaLimitError(
				{
					type: 'image',
					min_width: '800',
					max_width: 800,
					min_height: '600',
					max_height: '600',
					min_size: '2',
					max_size: '2',
					mime_types: 'jpg, .png',
				},
				file
			),
			''
		);
		assert.equal( mediaLimitError( { type: 'image' }, file ), '' );
	} );
	it( 'names the first broken limit and the file', () => {
		const image = { type: 'image' };
		assert.equal(
			mediaLimitError( { ...image, min_width: '801' }, file ),
			'a.jpg is narrower than the minimum width of 801 px.'
		);
		assert.equal(
			mediaLimitError( { ...image, max_width: '799' }, file ),
			'a.jpg is wider than the maximum width of 799 px.'
		);
		assert.equal(
			mediaLimitError( { ...image, min_height: '601' }, file ),
			'a.jpg is shorter than the minimum height of 601 px.'
		);
		assert.equal(
			mediaLimitError( { ...image, max_height: '599' }, file ),
			'a.jpg is taller than the maximum height of 599 px.'
		);
		assert.equal(
			mediaLimitError( { ...image, max_size: '1' }, file ),
			'a.jpg is larger than the maximum file size of 1 MB.'
		);
		assert.equal(
			mediaLimitError( { ...image, min_size: '3' }, file ),
			'a.jpg is smaller than the minimum file size of 3 MB.'
		);
		assert.equal(
			mediaLimitError( { ...image, mime_types: 'png, gif' }, file ),
			'a.jpg is not an allowed file type (png, gif).'
		);
	} );
	it( 'ignores pixels for a plain file', () => {
		assert.equal(
			mediaLimitError( { type: 'file', max_width: '1' }, file ),
			''
		);
	} );
} );

describe( 'link kinds', () => {
	it( 'follows the Link to setting', () => {
		assert.deepEqual( linkKinds( {} ), [ 'internal', 'external' ] );
		assert.deepEqual( linkKinds( { link_to: 'both' } ), [
			'internal',
			'external',
		] );
		assert.deepEqual( linkKinds( { link_to: 'internal' } ), [
			'internal',
		] );
		assert.deepEqual( linkKinds( { link_to: 'external' } ), [
			'external',
		] );
	} );

	it( 'shows the saved kind when the field allows it', () => {
		const internal = { type: 'internal', post_id: 7, url: 'x' };
		assert.equal( linkKind( {}, internal ), 'internal' );
		assert.equal( linkKind( {}, { url: 'https://a.test' } ), 'external' );
		assert.equal(
			linkKind( { link_to: 'external' }, internal ),
			'external'
		);
		assert.equal( linkKind( { link_to: 'internal' }, {} ), 'internal' );
		// A switch to internal clears the URL before a post is picked; the editor's pick keeps the kind.
		const switched = switchLinkKind(
			{ url: 'https://a.test' },
			'internal'
		);
		assert.equal( linkKind( {}, switched ), 'external' );
		assert.equal( linkKind( {}, switched, 'internal' ), 'internal' );
		assert.equal(
			linkKind( { link_to: 'external' }, {}, 'internal' ),
			'external'
		);
	} );

	it( 'treats an internal type without a post as external', () => {
		assert.equal( linkValue( { type: 'internal' } ).type, 'external' );
	} );

	it( 'clears the other kind when switching, keeping text and tab', () => {
		const out = switchLinkKind(
			{ url: 'https://a.test', title: 'T', target: '_blank' },
			'internal'
		);
		assert.equal( out.url, '' );
		assert.equal( out.title, 'T' );
		assert.equal( out.target, '_blank' );
		assert.equal( out.type, 'internal' );
		assert.equal( isBlank( out ), true );
		assert.equal( isBlank( { ...out, post_id: 5 } ), false );
	} );
} );
