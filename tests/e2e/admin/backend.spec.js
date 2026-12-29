const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { login } = require( '../login' );

/**
 * Backend screen: read-only status, provider picker, wp-config snippet and connection test. The routes are answered
 * here so each state can be shown; the PHP tests run the real routes.
 */

const SCREEN = '/wp-admin/admin.php?page=nfields&tab=backend';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

const PROVIDERS = {
	mysql: {
		label: 'MySQL / MariaDB',
		pgsql: false,
		host: '',
		port: 0,
		dbname: '',
		user: '',
		sslmode: 'none',
		sslrootcert: '',
		hint: 'The default.',
	},
	neon: {
		label: 'Neon',
		pgsql: true,
		host: 'ep-x-pooler.eu.aws.neon.tech',
		port: 5432,
		dbname: 'neondb',
		user: 'role',
		sslmode: 'verify-full',
		sslrootcert: '',
		hint: 'Use the pooled host.',
	},
};

const status = ( over = {} ) => ( {
	backend: 'mysql',
	configured: false,
	error: '',
	settings: {},
	breaker: null,
	copy_state: 'ok',
	fpm_note: 'NF reads the environment with getenv().',
	...over,
} );

const RUNNING = {
	status: 'queued',
	phase: 'copy',
	table: 2,
	tables: 12,
	rows: 40,
	mismatches: 0,
	list: [],
	error: '',
	ok: false,
};

const readiness = ( copies = {}, over = {} ) => ( {
	configured: true,
	paused: true,
	outbox: 0,
	multisite: false,
	copies: { 'from-mysql': null, 'to-mysql': null, ...copies },
	...over,
} );

async function answer( page, body, state = {} ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.href ).includes( '/nfields/v1/admin/backend' ),
		( route ) => {
			const url = decodeURIComponent( route.request().url() );
			if ( url.includes( '/backend/copy' ) ) {
				if ( route.request().method() === 'POST' ) {
					state.copyStarted = route.request().postDataJSON();
					state.copy = {
						...( state.copy ?? {} ),
						'from-mysql': RUNNING,
					};
				}
				return route.fulfill( { json: readiness( state.copy ) } );
			}
			if ( url.includes( '/backend/snippet' ) ) {
				state.snippetBody = route.request().postDataJSON();
				return route.fulfill( {
					json: { snippet: "define( 'NFIELDS_PGSQL_HOST', 'h' );" },
				} );
			}
			if ( url.includes( '/backend/test' ) ) {
				state.tested = true;
				return route.fulfill( {
					json: { ok: true, latency_ms: 4.2, message: 'Connected.' },
				} );
			}
			return route.fulfill( { json: body } );
		}
	);
}

test( 'MySQL shows no connection settings and a clean audit', async ( {
	page,
} ) => {
	await login( page );
	await answer( page, { status: status(), providers: PROVIDERS } );
	const errors = [];
	page.on( 'console', ( m ) => m.type() === 'error' && errors.push( m ) );
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { name: 'Active backend' } )
	).toBeVisible();
	await expect(
		page.getByText( 'No connection settings are needed' )
	).toBeVisible();
	await expect( page.getByRole( 'table' ) ).toHaveCount( 0 );
	const results = await new AxeBuilder( { page } )
		.withTags( WCAG )
		.exclude( '#adminmenumain' )
		.exclude( '#wpadminbar' )
		.exclude( '.update-nag' )
		.analyze();
	expect( results.violations ).toEqual( [] );
	expect( errors ).toHaveLength( 0 );
} );

test( 'PostgreSQL settings show their source and never the password', async ( {
	page,
} ) => {
	await login( page );
	await answer( page, {
		status: status( {
			backend: 'pgsql',
			configured: true,
			settings: {
				host: { source: 'constant', value: 'db.example.com' },
				password: { source: 'environment', value: null },
			},
			breaker: { open: true, failures: 5, retry_in: 30 },
		} ),
		providers: PROVIDERS,
	} );
	await page.goto( SCREEN );
	await expect( page.getByRole( 'row', { name: /Host/ } ) ).toContainText(
		'db.example.com'
	);
	await expect( page.getByRole( 'row', { name: /Password/ } ) ).toContainText(
		'Set (hidden)'
	);
	await expect(
		page.getByText( 'stopped trying the database' )
	).toBeVisible();
	const results = await new AxeBuilder( { page } )
		.withTags( WCAG )
		.exclude( '#adminmenumain' )
		.exclude( '#wpadminbar' )
		.exclude( '.update-nag' )
		.analyze();
	expect( results.violations ).toEqual( [] );
} );

test( 'the provider picker fills the form and makes a snippet', async ( {
	page,
} ) => {
	await login( page );
	const state = {};
	await answer( page, { status: status(), providers: PROVIDERS }, state );
	await page.goto( SCREEN );
	await page.getByLabel( 'Provider' ).selectOption( 'neon' );
	await expect( page.getByLabel( 'Host' ) ).toHaveValue(
		'ep-x-pooler.eu.aws.neon.tech'
	);
	await page.getByRole( 'button', { name: 'Make the snippet' } ).click();
	await expect( page.getByLabel( 'Lines for wp-config.php' ) ).toHaveValue(
		/NFIELDS_PGSQL_HOST/
	);
	expect( state.snippetBody.provider ).toBe( 'neon' );
	expect( state.snippetBody.dbname ).toBe( 'neondb' );
} );

test( 'Test connection reports the latency', async ( { page } ) => {
	await login( page );
	const state = {};
	await answer( page, { status: status(), providers: PROVIDERS }, state );
	await page.goto( SCREEN );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.getByText( 'Connected in 4.2 ms.' ) ).toBeVisible();
	expect( state.tested ).toBe( true );
} );

test( 'the copy starts, shows progress and ends with the cutover steps', async ( {
	page,
} ) => {
	await login( page );
	const state = {};
	await answer( page, { status: status(), providers: PROVIDERS }, state );
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { name: 'Copy the data' } )
	).toBeVisible();
	await page
		.getByRole( 'button', { name: 'Start the copy' } )
		.first()
		.click();
	await expect(
		page.getByText( 'Copying: table 3 of 12, 40 rows copied so far.' )
	).toBeVisible();
	expect( state.copyStarted ).toEqual( { direction: 'from-mysql' } );
	state.copy = {
		'from-mysql': {
			...RUNNING,
			status: 'done',
			table: 12,
			ok: true,
			rows: 900,
		},
	};
	await expect(
		page.getByText( 'Copied 900 rows and compared every one' )
	).toBeVisible( { timeout: 10000 } );
	await expect( page.getByText( 'Cutover', { exact: true } ) ).toBeVisible();
	const results = await new AxeBuilder( { page } )
		.include( '.nfields-backend__copies' )
		.withTags( WCAG )
		.analyze();
	expect( results.violations ).toEqual( [] );
} );

test( 'the copy buttons are disabled with the reason while writes are not paused', async ( {
	page,
} ) => {
	await login( page );
	const state = { copy: {} };
	await answer( page, { status: status(), providers: PROVIDERS }, state );
	await page.route(
		( url ) =>
			/\/nfields\/v1\/admin\/backend\/copy(\?|$)/.test(
				decodeURIComponent( url.href ).replace( 'rest_route=', '' )
			),
		( route ) =>
			route.fulfill( { json: readiness( {}, { paused: false } ) } )
	);
	await page.goto( SCREEN );
	await expect( page.getByText( 'Writes are not paused.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Start the copy' } ).first()
	).toBeDisabled();
} );
