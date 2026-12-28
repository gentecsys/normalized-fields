const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const { login } = require( '../../e2e/login' );

/**
 * Compatibility run for free plugins (SEO, search and filtering), driven by the manifest in tests/compat/lib.
 * Per plugin and scenario: install, write and read a value, check the front end, open and save the editor, and
 * check the console, the PHP log and the query log. Results go to test-results/compat-results.json.
 */

const AREAS = ( process.env.NF_COMPAT_AREAS || 'SEO,Search and filtering' ).split( ',' );
const ONLY = process.env.NF_COMPAT_ONLY ? process.env.NF_COMPAT_ONLY.split( ',' ) : null;
const PHP_ERROR = /(Fatal error|Parse error|Warning|Notice|Deprecated):/;

// Site scenarios: ACF (Secure Custom Fields) active or not, and the NF stage.
const SCENARIOS = {
	'acf-stage': { acf: true, stage: 'shadow' },
	'nf-only': { acf: false, stage: null },
	'long-term-bridge': { acf: true, stage: 'read-nf' },
};

function wp( ...args ) {
	return execFileSync( 'npx', [ 'wp-env', 'run', 'cli', 'wp', ...args ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} );
}

function tryWp( ...args ) {
	try {
		return wp( ...args );
	} catch ( error ) {
		return `ERROR ${ error.message }`;
	}
}

function logLines() {
	const out = tryWp( 'eval', 'echo file_exists( WP_CONTENT_DIR . "/debug.log" ) ? file_get_contents( WP_CONTENT_DIR . "/debug.log" ) : "";' );
	return out.split( '\n' ).filter( ( line ) => PHP_ERROR.test( line ) );
}

const plugins = JSON.parse(
	execFileSync( 'php', [ 'tests/compat/bin/runnable.php', ...AREAS ], { encoding: 'utf8' } )
);
const results = [];

test.beforeAll( () => {
	wp( 'eval', '$d = WP_CONTENT_DIR . "/mu-plugins"; @mkdir( $d ); copy( WP_PLUGIN_DIR . "/normalized-fields/tests/compat/mu-plugins/nf-compat-probe.php", $d . "/nf-compat-probe.php" );' );
} );

test.afterAll( () => {
	fs.mkdirSync( 'test-results', { recursive: true } );
	fs.writeFileSync( 'test-results/compat-results.json', JSON.stringify( results, null, 2 ) );
} );

for ( const [ id, slug ] of Object.entries( plugins ) ) {
	if ( ONLY && ! ONLY.includes( id ) ) {
		continue;
	}
	for ( const [ scenario, config ] of Object.entries( SCENARIOS ) ) {
		test( `${ id } / ${ scenario }`, async ( { page } ) => {
			const row = { plugin: id, scenario, version: '', status: 'fail', note: '' };
			results.push( row );

			// Set the scenario, then add the plugin.
			if ( config.acf ) {
				wp( 'plugin', 'install', 'secure-custom-fields', '--activate' );
				if ( config.stage ) {
					tryWp( 'nf', 'stage', '--all', config.stage );
				}
			} else {
				tryWp( 'plugin', 'deactivate', 'secure-custom-fields' );
			}
			wp( 'plugin', 'install', slug, '--activate' );
			row.version = wp( 'plugin', 'get', slug, '--field=version' ).trim();
			const phpBefore = logLines().length;

			try {
				await login( page );
				const consoleErrors = [];
				page.on( 'pageerror', ( error ) => consoleErrors.push( error.message ) );
				page.on( 'console', ( message ) => {
					if ( 'error' === message.type() ) {
						consoleErrors.push( message.text() );
					}
				} );

				// Write and read a value in one request, with the query log audited.
				const probe = await ( await page.request.get( '/wp-admin/admin-ajax.php?action=nf_compat_probe&mode=create' ) ).json();
				expect( probe.value ).toBe( 'hello compat' );
				expect( probe.violations ).toEqual( [] );

				// Front end.
				const front = await page.request.get( probe.link );
				expect( front.status() ).toBe( 200 );
				expect( await front.text() ).not.toMatch( PHP_ERROR );

				// Editor: open, save, and check the value after the save.
				await page.goto( `/wp-admin/post.php?post=${ probe.post }&action=edit` );
				await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId?.() );
				await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Compat probe saved' } ) );
				await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).savePost() );
				await page.waitForFunction( () => ! window.wp.data.select( 'core/editor' ).isSavingPost() );
				const after = await ( await page.request.get( `/wp-admin/admin-ajax.php?action=nf_compat_probe&mode=read&post=${ probe.post }` ) ).json();
				expect( after.value ).toBe( 'hello compat' );
				expect( after.violations ).toEqual( [] );

				expect( consoleErrors ).toEqual( [] );
				expect( logLines().length ).toBe( phpBefore );
				row.status = 'pass';
			} catch ( error ) {
				row.note = String( error.message ).split( '\n' )[ 0 ].slice( 0, 200 );
				throw error;
			} finally {
				tryWp( 'plugin', 'deactivate', slug );
				tryWp( 'plugin', 'delete', slug );
			}
		} );
	}
}
