import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import * as lib from '../scripts/lib.mjs';

const fixture = ( name ) => readFileSync( new URL( `./fixtures/${ name }`, import.meta.url ), 'utf8' );
const known = new Set( [ 'home', 'query-builder', 'wp-query-and-timber' ] );

test( 'page names become site paths', () => {
	assert.equal( lib.slugOf( 'WP_Query-and-Timber' ), 'wp-query-and-timber' );
	assert.equal( lib.slugOf( 'WP_Query and Timber' ), 'wp-query-and-timber' );
} );

test( 'wiki links point at site pages, code is left alone', () => {
	const out = lib.links( fixture( 'page.md' ), known );
	assert.match( out, /\[Query Builder\]\(\/query-builder\/#paging\)/ );
	assert.match( out, /\[the start\]\(\/\)/ );
	assert.match( out, /`\[\[not a link\]\]`/ );
	assert.match( out, /\$a = \[\[1\]\];/ );
	assert.throws( () => lib.links( '[[Nowhere]]', known ), /not in the wiki/ );
} );

test( 'callouts become asides', () => {
	assert.match( lib.callouts( fixture( 'page.md' ) ), /:::caution\nBack up first\.\nThen go on\.\n:::/ );
} );

test( 'heading and description', () => {
	const { title, body } = lib.heading( lib.links( fixture( 'page.md' ), known ), 'x' );
	assert.equal( title, 'A page' );
	assert.equal( lib.description( body ), 'See Query Builder first. Back to the start. Not this: [[not a link]].' );
	assert.ok( lib.description( `A${ 'bcd '.repeat( 80 ) }` ).length <= 160 );
} );

test( 'sidebar groups', () => {
	assert.deepEqual( lib.sidebar( '**[[Home]]**\n\n**Start**\n- [[WP_Query and Timber]]\n- [[Query Builder]]\n' ), [
		{ label: 'Start', pages: [ 'wp-query-and-timber', 'query-builder' ] },
	] );
} );

test( 'different requirements stop the build', () => {
	const header = lib.pluginHeader( '/**\n * Version:           1.2.0\n * Requires at least: 7.0\n * Requires PHP:      8.2\n */' );
	assert.deepEqual( header, { version: '1.2.0', wordpress: '7.0', php: '8.2' } );
	const rows = lib.requirements( '## Requirements\n\n| Part | Needs |\n| --- | --- |\n| WordPress | 7.0 or later |\n| PHP | 8.2 or later |\n\n## Next\n| PHP | 9 |' );
	lib.sameRequirements( rows, header );
	assert.throws( () => lib.sameRequirements( rows, { ...header, php: '8.3' } ), /PHP 8\.2/ );
} );

test( 'only full releases are stable', () => {
	assert.deepEqual( [ '1.0.0', '1.0.0-rc.1', '0.9.0' ].map( lib.isStable ), [ true, false, false ] );
} );

test( 'names used by code blocks', () => {
	const [ php, bash ] = lib.blocks( "```php\n<?php\nadd_filter( 'nfields/jobs/budget', fn() => 8 );\nnfields_query( 'event' )->whereAny( 'a', [] );\n```\n\n```bash title=\"x\"\nwp nfields upgrade\n```" );
	assert.deepEqual( lib.names( php ), [ [ 'function', 'nfields_query' ], [ 'hook', 'nfields/jobs/budget' ], [ 'method', 'whereAny' ] ] );
	assert.deepEqual( lib.names( bash ), [ [ 'command', 'upgrade' ] ] );
	assert.equal( bash.line, 7 );
} );

test( 'screenshots become local files', () => {
	const url = 'https://raw.githubusercontent.com/gentecsys/normalized-fields/main/.wordpress-org/screenshot-1.png';
	const out = lib.screenshots( `[![The list](${ url })](${ url })`, ( f ) => f === 'screenshot-1.png' );
	assert.equal( out, `[![The list](../../generated/screenshots/screenshot-1.png)](${ url })` );
	assert.throws( () => lib.screenshots( `![x](${ url })`, () => false ), /not in \.wordpress-org/ );
} );
