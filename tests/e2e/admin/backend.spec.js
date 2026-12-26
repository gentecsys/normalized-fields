const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { login } = require( '../login' );

/**
 * Backend screen: read-only status, provider picker, wp-config snippet and connection test. The routes are answered
 * here so each state can be shown; the PHP tests run the real routes.
 */

const SCREEN = '/wp-admin/admin.php?page=nf&tab=backend';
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

async function answer( page, body, state = {} ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.href ).includes( '/nf/v1/admin/backend' ),
		( route ) => {
			const url = decodeURIComponent( route.request().url() );
			if ( url.includes( '/backend/snippet' ) ) {
				state.snippetBody = route.request().postDataJSON();
				return route.fulfill( {
					json: { snippet: "define( 'NF_PGSQL_HOST', 'h' );" },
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
		/NF_PGSQL_HOST/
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
