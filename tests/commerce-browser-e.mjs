/** Run actual WooCommerce checkout and admin operations against an isolated site. */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { chromium } = require( process.env.CRW_PLAYWRIGHT );
const fixture = JSON.parse( await readFile( process.argv[2], 'utf8' ) );
const base = new URL( fixture.base );
assert.equal( base.hostname, '127.0.0.1' );
const browser = await chromium.launch( {
	executablePath: process.env.CRW_EDGE,
	headless: true,
	args: [ '--disable-background-networking', '--disable-component-update', '--no-first-run', '--disable-gpu' ],
} );
const count = { PASS: 0, FAIL: 0, SKIP: 0 };
const email = ( flow ) => 'crw-e-checkout-' + flow + '-' + fixture.tag + '@example.invalid';

async function exercise( flow, fault, action ) {
	const session = await browser.newContext( { extraHTTPHeaders: { 'X-CRW-Synthetic-Failure': fault } } );
	await session.route( '**/*', ( route ) => (
		new URL( route.request().url() ).origin === base.origin ? route.continue() : route.fulfill( { status: 204 } )
	) );
	const page = await session.newPage();
	page.setDefaultTimeout( 18000 );
	try {
		await action( page );
		++count.PASS;
		console.log( 'PASS', flow, 'native HTTP transaction' );
	} catch ( error ) {
		++count.FAIL;
		console.log( 'FAIL', flow, error.message );
		console.log( 'Visible controls', await page.locator( 'input:visible,select:visible' ).evaluateAll( ( elements ) => elements.map( ( node ) => node.id || node.name ).filter( Boolean ) ) );
		console.log( 'Page messages', ( await page.locator( 'body' ).innerText() ).slice( -1400 ) );
	} finally {
		await session.close();
	}
}

async function addToCheckout( page, flow ) {
	const url = new URL( fixture.pages[ flow ] );
	assert.equal( url.origin, base.origin );
	const response = await page.request.post( new URL( '/?wc-ajax=add_to_cart', base ).href, {
		form: { product_id: fixture.product, quantity: 1 },
	} );
	assert.ok( response.ok() && ( await response.json() ).cart_hash, 'native AJAX adds one item' );
	await page.goto( url.href );
}

const names = { first_name: 'Ewa', last_name: 'Syntetyczna', address_1: 'Testowa 5', city: 'Warszawa', postcode: '01-234', phone: '501222333' };
try {
	await exercise( 'classic', 'write', async ( page ) => {
		await addToCheckout( page, 'classic' );
		for ( const [ key, value ] of Object.entries( { ...names, email: email( 'classic' ) } ) ) {
			await page.locator( '#billing_' + key ).fill( value );
		}
		const request = page.waitForResponse( ( response ) => response.url().includes( 'wc-ajax=checkout' ) && response.request().method() === 'POST' );
		await page.locator( '#place_order' ).click();
		const response = await request;
		assert.ok( response.ok(), 'native checkout AJAX succeeded' );
		await page.waitForURL( ( url ) => url.origin === base.origin && url.href.includes( 'order-received' ) && url.searchParams.get( 'key' )?.startsWith( 'wc_order_' ) );
		await page.getByText( email( 'classic' ), { exact: true } ).waitFor();
	} );
	await exercise( 'blocks', 'both', async ( page ) => {
		await addToCheckout( page, 'blocks' );
		await page.waitForLoadState( 'networkidle' );
		await page.locator( '#email' ).fill( email( 'blocks' ) );
		for ( const [ key, value ] of Object.entries( names ) ) {
			const field = page.locator( '#billing-' + key );
			if ( key !== 'phone' || await field.count() ) {
				await field.fill( value );
			}
		}
		// Commit the last field and let the Store API finish updating the cart session.
		await page.locator( '#email' ).focus();
		await page.waitForLoadState( 'networkidle' );
		const request = page.waitForResponse( ( response ) => decodeURIComponent( response.url() ).includes( '/wc/store/v1/checkout' ) && response.request().method() === 'POST' );
		await page.locator( '.wc-block-components-checkout-place-order-button' ).click();
		const response = await request;
		const data = await response.json();
		assert.equal( response.status(), 200, JSON.stringify( data ) );
		assert.equal( data.payment_result.payment_status, 'success' );
		assert.ok( data.order_id > 0 );
	} );
	await exercise( 'rest', 'write', async ( page ) => {
		const endpoint = new URL( '/?rest_route=/wc/v3/orders', base );
		const reply = await page.request.post( endpoint.href, {
			headers: { Authorization: 'Basic ' + fixture.credentials },
			data: {
				payment_method: 'cod',
				payment_method_title: 'Cash on delivery',
				set_paid: true,
				billing: { ...names, email: email( 'rest' ), country: 'PL' },
				line_items: [ { product_id: fixture.product, quantity: 1 } ],
			},
		} );
		const order = await reply.json();
		assert.equal( reply.status(), 201, order.message );
		assert.ok( order.id > 0 && order.date_paid );
	} );
	await exercise( 'manual', 'both', async ( page ) => {
		await page.goto( new URL( '/wp-login.php', base ).href );
		await page.locator( '#user_login' ).fill( 'synthetic_admin' );
		await page.locator( '#user_pass' ).fill( 'synthetic-local' );
		await page.locator( '#wp-submit' ).click();
		const route = fixture.mode === 'hpos' ? '/wp-admin/admin.php?page=wc-orders&action=new' : '/wp-admin/post-new.php?post_type=shop_order';
		await page.goto( new URL( route, base ).href );
		await page.locator( '#order_data a.edit_address' ).first().click();
		await page.locator( '#_billing_email' ).fill( email( 'manual' ) );
		await page.locator( '#_billing_first_name' ).fill( names.first_name );
		await page.locator( '#_billing_last_name' ).fill( names.last_name );
		await page.locator( '#order_status' ).evaluate( ( select ) => window.jQuery( select ).val( 'wc-processing' ).trigger( 'change' ) );
		const save = page.locator( 'button.save_order, #publish' ).first();
		await Promise.all( [
			page.waitForResponse( ( response ) => response.request().method() === 'POST' && response.request().isNavigationRequest() ),
			save.click(),
		] );
		await page.waitForLoadState( 'domcontentloaded' );
		assert.match( page.url(), /action=edit/ );
	} );
} finally {
	await browser.close();
}
console.log( JSON.stringify( count ) );
process.exitCode = count.FAIL ? 1 : 0;
