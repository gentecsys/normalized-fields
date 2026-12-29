const { defineConfig } = require( '@playwright/test' );

// Compatibility run against wp-env (`npm run env:start`): one free plugin at a time, five site scenarios.
module.exports = defineConfig( {
	testDir: './tests/compat/e2e',
	timeout: 180000,
	retries: 0,
	workers: 1,
	fullyParallel: true, // With one worker the tests still run in turn; this lets --shard split the file.
	reporter: 'list',
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
		trace: 'off',
	},
} );
