const { test, expect } = require( '@playwright/test' );

/**
 * Visitors are refused on the Abilities REST routes. The `mcp` meta stays on the abilities for sites that add an MCP
 * adapter themselves; NF does not test one.
 */

test( 'visitors are refused on every ability route', async ( { request } ) => {
	for ( const name of [
		'describe-schema',
		'health',
		'get-fields',
		'query',
		'count',
	] ) {
		const input = {
			'get-fields': { type: 'post', id: '1' },
			query: { post_type: 'post' },
			count: { post_type: 'post' },
		}[ name ];
		const params = {};
		for ( const [ k, v ] of Object.entries( input ?? {} ) ) {
			params[ `input[${ k }]` ] = v;
		}
		const response = await request.get(
			`/wp-json/wp-abilities/v1/abilities/nfields/${ name }/run`,
			{ params }
		);
		expect( [ 401, 403 ] ).toContain( response.status() );
	}
	const write = await request.post(
		'/wp-json/wp-abilities/v1/abilities/nfields/update-fields/run',
		{
			data: {
				input: { type: 'post', id: '1', fields: { title: 'x' } },
			},
		}
	);
	expect( [ 401, 403 ] ).toContain( write.status() );
} );
