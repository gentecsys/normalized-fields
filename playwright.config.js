const { defineConfig } = require( '@playwright/test' );

// Admin e2e tests run against wp-env (`npm run env:start`, site on port 8888).
module.exports = defineConfig( {
	testDir: './tests/e2e/admin',
	timeout: 60000,
	retries: 0,
	reporter: 'list',
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
		trace: 'off',
	},
} );
