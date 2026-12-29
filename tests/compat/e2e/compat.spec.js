const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'child_process' );
const fs = require( 'fs' );
const { login } = require( '../../e2e/login' );

/**
 * Compatibility run for free plugins (SEO, search and filtering), driven by the manifest in tests/compat/lib.
 * Per plugin and scenario: install, write and read a value, check the front end, open and save the editor, and
 * check the console, the PHP log and the query log. Results go to test-results/compat-results.json.
 */

const AREAS = (
	process.env.NFIELDS_COMPAT_AREAS ||
	'SEO|Search and filtering|Translation|Forms|Admin and editing|Import, export and migration|Backup|Caching|Templating and debugging'
).split( '|' );
const ONLY = process.env.NFIELDS_COMPAT_ONLY
	? process.env.NFIELDS_COMPAT_ONLY.split( ',' )
	: null;
const PHP_ERROR = /(Fatal error|Parse error|Warning|Notice|Deprecated):/;

// Site scenarios, in the order they run: ACF (Secure Custom Fields) active or not, and the NF stage. The stage only
// moves forward: shadow (ACF is the source), verify, read-nf (NF is the source, ACF stays), standalone with ACF still
// active, then ACF switched off.
const SCENARIOS = {
	'acf-stage': { acf: true, stage: 'shadow' },
	'acf-verify': { acf: true, stage: 'verify' },
	'long-term-bridge': { acf: true, stage: 'read-nf' },
	'bridge-standalone': { acf: true, stage: 'standalone' },
	'nfields-only': { acf: false, stage: null },
};

const HELPERS = 'wp-content/plugins/normalized-fields/tests/compat/bin';

// A dropped connection between wp-env and its container says nothing about the plugin under test: retry once.
const TRANSIENT = /Socket closed|ECONNRESET|ECONNREFUSED|ETIMEDOUT|EAI_AGAIN/;

function wp( ...args ) {
	const run = () =>
		execFileSync( 'npx', [ 'wp-env', 'run', 'cli', 'wp', ...args ], {
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} );
	try {
		return run();
	} catch ( error ) {
		if (
			! TRANSIENT.test( `${ error.message } ${ error.stderr || '' }` )
		) {
			throw error;
		}
		return run();
	}
}

function tryWp( ...args ) {
	try {
		return wp( ...args );
	} catch ( error ) {
		return `ERROR ${ error.message }`;
	}
}

function logLines() {
	const out = wp( 'eval-file', `${ HELPERS }/php-log.php` );
	return out.split( '\n' ).filter( ( line ) => PHP_ERROR.test( line ) );
}

const plugins = JSON.parse(
	execFileSync( 'php', [ 'tests/compat/bin/runnable.php', ...AREAS ], {
		encoding: 'utf8',
	} )
);
const results = [];

test.beforeAll( () => {
	wp( 'eval-file', `${ HELPERS }/install-probe.php` );
	wp( 'plugin', 'install', 'secure-custom-fields' );
} );

test.afterAll( () => {
	tryWp( 'eval-file', `${ HELPERS }/install-probe.php`, 'remove' );
	fs.mkdirSync( 'test-results', { recursive: true } );
	fs.writeFileSync(
		'test-results/compat-results.json',
		JSON.stringify( results, null, 2 )
	);
} );

// Scenarios in the outer loop, so the NF stage only ever moves forward (shadow, verify, read-nf, standalone, then NF only).
for ( const [ scenario, config ] of Object.entries( SCENARIOS ) ) {
	for ( const [ id, slug ] of Object.entries( plugins ) ) {
		if ( ONLY && ! ONLY.includes( id ) ) {
			continue;
		}
		test( `${ id } / ${ scenario }`, async ( { page } ) => {
			const row = {
				plugin: id,
				scenario,
				version: '',
				status: 'fail',
				note: '',
			};
			results.push( row );

			// Set the scenario, then add the plugin.
			if ( config.acf ) {
				wp( 'plugin', 'activate', 'secure-custom-fields' );
				// A failing stage change fails the test: the scenario must run at the stage its name says.
				wp( 'nfields', 'stage', '--all', config.stage );
			} else {
				tryWp( 'plugin', 'deactivate', 'secure-custom-fields' );
			}
			wp( 'plugin', 'install', slug, '--activate' );
			row.version = wp( 'plugin', 'get', slug, '--field=version' ).trim();
			const phpBefore = logLines().length;

			try {
				await login( page );
				const consoleErrors = [];
				const pageErrors = [];
				page.on( 'pageerror', ( error ) =>
					pageErrors.push( error.message )
				);
				page.on( 'console', ( message ) => {
					if ( 'error' === message.type() ) {
						consoleErrors.push( message.text().slice( 0, 200 ) );
					}
				} );

				// Write and read a value in one request, with the query log audited.
				const probe = await (
					await page.request.get(
						'/wp-admin/admin-ajax.php?action=nfields_compat_probe&mode=create'
					)
				).json();
				expect( probe.value ).toBe( 'hello compat' );
				expect( probe.acf ).toBe( config.acf );
				// While ACF is still the source (shadow and verify stages) it reads post meta by design.
				const audited = ! [ 'shadow', 'verify' ].includes(
					config.stage
				);
				if ( audited ) {
					expect( probe.violations ).toEqual( [] );
				}

				// Front end.
				const front = await page.request.get( probe.link );
				expect( front.status() ).toBe( 200 );
				expect( await front.text() ).not.toMatch( PHP_ERROR );

				// Editor: open, save, and check the value after the save. Some plugins send the first admin page
				// after activation to a setup wizard (Polylang does); that redirect happens once, so open the
				// editor again.
				const editor = `/wp-admin/post.php?post=${ probe.post }&action=edit`;
				await page.goto( editor );
				if ( ! page.url().includes( 'post.php' ) ) {
					row.redirectedTo = new URL( page.url() ).pathname;
					await page.goto( editor );
				}
				expect( page.url() ).toContain( 'post.php' );
				await page.waitForFunction( () =>
					window.wp?.data
						?.select( 'core/editor' )
						?.getCurrentPostId?.()
				);
				await page.evaluate( () =>
					window.wp.data
						.dispatch( 'core/editor' )
						.editPost( { title: 'Compat probe saved' } )
				);
				await page.evaluate( () =>
					window.wp.data.dispatch( 'core/editor' ).savePost()
				);
				await page.waitForFunction(
					() =>
						! window.wp.data.select( 'core/editor' ).isSavingPost()
				);
				const after = await (
					await page.request.get(
						`/wp-admin/admin-ajax.php?action=nfields_compat_probe&mode=read&post=${ probe.post }`
					)
				).json();
				expect( after.value ).toBe( 'hello compat' );
				if ( audited ) {
					expect( after.violations ).toEqual( [] );
				}

				// Uncaught page errors fail the run; console errors (resource 404s, deprecations) are kept in the results.
				row.consoleErrors = consoleErrors;
				expect( pageErrors ).toEqual( [] );
				expect( logLines().length ).toBe( phpBefore );
				row.status = 'pass';
			} catch ( error ) {
				row.note = String( error.message )
					.split( '\n' )[ 0 ]
					.slice( 0, 200 );
				throw error;
			} finally {
				tryWp( 'plugin', 'deactivate', slug );
				tryWp( 'plugin', 'delete', slug );
			}
		} );
	}
}
