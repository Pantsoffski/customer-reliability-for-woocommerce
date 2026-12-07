/** Check the scope of review-related notices on an isolated WordPress site. */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { chromium } = require( process.env.CRW_PLAYWRIGHT );
const base = new URL( process.argv[2] );
const missing = process.argv[3] === 'missing';
assert.equal( base.hostname, '127.0.0.1' );
assert.ok( [ '8092', '8095' ].includes( base.port ) );
const browser = await chromium.launch( {
	executablePath: process.env.CRW_EDGE,
	headless: true,
	args: [ '--disable-background-networking', '--no-first-run', '--disable-gpu' ],
} );
try {
	const page = await browser.newPage();
	await page.route( '**/*', ( route ) => (
		new URL( route.request().url() ).origin === base.origin ? route.continue() : route.fulfill( { status: 204 } )
	) );
	await page.goto( new URL( '/wp-login.php', base ).href );
	await page.locator( '#user_login' ).fill( 'synthetic_admin' );
	await page.locator( '#user_pass' ).fill( 'synthetic-local' );
	await Promise.all( [ page.waitForURL( /\/wp-admin\// ), page.locator( '#wp-submit' ).click() ] );
	for ( const route of [ 'index.php', 'edit.php?post_type=page', 'plugins.php', ...( missing ? [] : [ 'admin.php?page=wc-settings', 'admin.php?page=wc-settings&tab=custrefo_history' ] ) ] ) {
		await page.goto( new URL( '/wp-admin/' + route, base ).href );
		const relevant = route.endsWith( 'tab=custrefo_history' );
		const notices = page.locator( '.notice' ).filter( { hasText: 'Customer Reliability for WooCommerce needs WordPress' } );
		assert.equal( await notices.count(), missing && route === 'plugins.php' ? 1 : 0, 'requirements notice on ' + route );
		assert.equal( await page.locator( '#custrefo-admin-css' ).count(), relevant ? 1 : 0, 'styles on ' + route );
		assert.equal( await page.locator( '#custrefo-admin-js' ).count(), relevant ? 1 : 0, 'script on ' + route );
	}
	console.log( 'PASS reviewed admin screens', JSON.stringify( { PASS: 1, FAIL: 0, SKIP: 0 } ) );
} finally {
	await browser.close();
}
