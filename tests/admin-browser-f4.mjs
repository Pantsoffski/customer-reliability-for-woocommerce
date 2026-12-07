/** Inspect the native admin with isolated synthetic refunds in a real browser. */
import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import path from 'node:path';

const require = createRequire( import.meta.url );
const { chromium } = require( process.env.CRW_PLAYWRIGHT );
const fixture = JSON.parse( ( await readFile( process.argv[2], 'utf8' ) ).replace( /^\uFEFF/, '' ) );
const base = new URL( fixture.base );
assert.equal( base.hostname, '127.0.0.1' );
assert.ok( [ 'hpos', 'cpt' ].includes( fixture.mode ) );
const browser = await chromium.launch( { executablePath: process.env.CRW_EDGE, args: [ '--disable-background-networking', '--no-first-run', '--disable-gpu' ], headless: true } );
const context = await browser.newContext( { viewport: { width: 1440, height: 1300 }, serviceWorkers: 'block' } );
await context.route( '**/*', ( route ) => (
	new URL( route.request().url() ).origin === base.origin ? route.continue() : route.fulfill( { status: 204 } )
) );
const page = await context.newPage();
const errors = [];
page.on( 'pageerror', ( error ) => errors.push( error.message ) );
page.on( 'console', ( error ) => { if ( error.type() === 'error' ) errors.push( error.text() ); } );
page.setDefaultTimeout( 12000 );
const captureG1 = process.env.CRW_G1_SCREENSHOTS === '1';
const captureG2 = process.env.CRW_G2_SCREENSHOTS === '1';
const folder = captureG2 ? path.resolve( 'wordpress-org', 'assets' ) : path.resolve( 'docs', 'screenshots', captureG1 ? 'g1' : 'f4' );
const capture = process.env.CRW_F4_SCREENSHOTS === '1';
const counts = { PASS: 0, FAIL: 0, SKIP: 0 };
const hpos = fixture.mode === 'hpos';
const list = hpos ? '/wp-admin/admin.php?page=wc-orders&status=wc-processing' : '/wp-admin/edit.php?post_type=shop_order&post_status=wc-processing';
const editUrl = ( id ) => hpos ? '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + id : '/wp-admin/post.php?action=edit&post=' + id;
const english = 'update_option("WPLANG", "en_US"); update_user_meta(get_user_by("login", "synthetic_admin")->ID, "locale", "en_US");';

async function check( label, run ) {
	try {
		await run();
		counts.PASS++;
		console.log( 'PASS', label );
	} catch ( error ) {
		counts.FAIL++;
		console.log( 'FAIL', label, error.message );
	}
}

async function locale( name ) {
	await page.goto( new URL( '/wp-admin/profile.php', base ).href );
	await page.evaluate( () => new Promise( ( resolve ) => window.jQuery( () => resolve() ) ) );
	const options = await page.locator( '#locale option' ).evaluateAll( ( items ) => items.map( ( node ) => node.value ) );
	await page.locator( '#locale' ).selectOption( name === 'en_US' && ! options.includes( name ) ? 'site-default' : name );
	await Promise.all( [ page.waitForNavigation(), page.locator( '#submit' ).click() ] );
	await page.evaluate( () => new Promise( ( resolve ) => window.jQuery( () => resolve() ) ) );
}

async function badge( type ) {
	const entry = fixture[ type ];
	await page.goto( new URL( list + '&s=' + encodeURIComponent( entry.email ), base ).href );
	const slot = page.locator( '[data-custrefo-list-order="' + entry.anchor + '"]' );
	await slot.locator( 'a' ).waitFor();
	return slot;
}

async function details( id ) {
	await page.goto( new URL( editUrl( id ), base ).href );
	const panel = page.locator( '.custrefo-panel' );
	await panel.locator( '.custrefo-context' ).waitFor();
	await panel.locator( '[data-custrefo-events] .custrefo-add-event' ).waitFor();
	return panel;
}

async function shot( target, name ) {
	await target.screenshot( { path: path.join( folder, name + '.png' ), animations: 'disabled' } );
}

function workerArgs( source ) {
	const lab = process.env.CRW_G1_SCREENSHOT_LAB ?? '';
	assert.match( lab, /^crw-[a-z0-9][a-z0-9-]*$/ );
	const guard = 'if (DB_NAME !== "crw_b" || wp_parse_url(home_url(), PHP_URL_HOST) !== "127.0.0.1" || getenv("CRW_TEST_LOCAL") !== "1") { exit(1); } ';
	return [ '-e', 'CRW_TEST_LOCAL=1', lab, 'php', '-d', 'memory_limit=512M', '/tmp/wp-cli.phar', '--allow-root', 'eval', guard + source ];
}

function worker( source ) {
	execFileSync( 'docker', [ 'exec', ...workerArgs( source ) ] );
}

async function shotWhileIndexing( settings, filename = '08-indexing-in-progress' ) {
	const source = String.raw`
		add_action("updated_option", static function ($option, $previous, $state) {
			static $signaled = false;
			if ($signaled || $option !== CustomerReliabilityForWooCommerce\Resources::STATE || ($state["checked"] ?? 0) <= 3 || !empty($state["finished"])) {
				return;
			}
			$signaled = true;
			WP_CLI::line("CRW_G1_RUNNING");
			$read = [STDIN];
			$write = $except = [];
			if (stream_select($read, $write, $except, 20) !== 1) {
				exit(1);
			}
		}, 10, 3);
		if (!CustomerReliabilityForWooCommerce\Worker::tick()) {
			exit(1);
		}
	`;
	const indexer = spawn( 'docker', [ 'exec', '-i', ...workerArgs( source ) ], { stdio: [ 'pipe', 'pipe', 'inherit' ] } );
	const exited = once( indexer, 'exit' );
	try {
		const signal = await Promise.race( [ once( indexer.stdout, 'data' ).then( ( [ data ] ) => data.toString() ), exited.then( () => '' ) ] );
		assert.match( signal, /CRW_G1_RUNNING/ );
		await page.goto( settings );
		const progress = page.locator( '[data-custrefo-progress][data-custrefo-complete="0"]' );
		assert.equal( ( await progress.locator( '.custrefo-progress-title' ).innerText() ).trim(), 'Indexing orders' );
		await shot( progress, filename );
	} finally {
		indexer.stdin.end();
		const [ status ] = await exited;
		assert.equal( status, 0 );
	}
}

async function screenshotsG2() {
	await mkdir( folder, { recursive: true } );
	assert.match( fixture.group, /^g2-/ );
	const search = new URL( list + '&s=' + encodeURIComponent( fixture.group ), base );
	await page.goto( search.href );
	assert.match( await page.locator( 'html' ).getAttribute( 'lang' ), /^en(?:-|$)/i );
	for ( const [ type, tone ] of [ [ 'positive', 'positive' ], [ 'mixed', 'returning' ], [ 'full', 'review' ], [ 'issues', 'issue' ] ] ) {
		await page.locator( '[data-custrefo-list-order="' + fixture[ type ].anchor + '"] a.custrefo-badge-' + tone ).waitFor();
	}
	await shot( page.locator( '#wpbody-content' ), 'screenshot-1' );
	await details( fixture.positive.anchor );
	await shot( page.locator( '#custrefo_history' ), 'screenshot-2' );
	const mixed = await details( fixture.mixed.anchor );
	const amounts = ( await mixed.locator( '.custrefo-refund' ).allTextContents() ).join( '\n' );
	assert.ok( amounts.includes( '$25.00' ) && amounts.includes( '$100.00' ) );
	await shot( page.locator( '#custrefo_history' ), 'screenshot-3' );
	const issues = await details( fixture.issues.anchor );
	assert.match( await issues.innerText(), /Support confirmed the delivery window/ );
	assert.match( await issues.innerText(), /two attempts to confirm/ );
	await shot( page.locator( '#custrefo_history' ), 'screenshot-4' );
	await issues.locator( '.custrefo-add-event > summary' ).click();
	await issues.locator( '.custrefo-add-event select' ).selectOption( 'return_issue' );
	await shot( issues.locator( '.custrefo-add-event' ), 'screenshot-5' );
	await details( fixture.mixed.history[4] );
	await page.locator( '[data-custrefo-later] > summary' ).click();
	await page.locator( '[data-custrefo-subsequent] .custrefo-order' ).first().waitFor();
	await shot( page.locator( '.custrefo-subsequent' ), 'screenshot-6' );
	const settings = new URL( '/wp-admin/admin.php?page=wc-settings&tab=custrefo_history', base ).href;
	worker( 'if (!CustomerReliabilityForWooCommerce\\Worker::request_rebuild() || !CustomerReliabilityForWooCommerce\\Worker::tick(3) || CustomerReliabilityForWooCommerce\\Worker::status()["complete"]) { exit(1); }' );
	await shotWhileIndexing( settings, 'screenshot-7' );
	worker( 'for ($i=0; $i<100; $i++) { wp_cache_flush_runtime(); CustomerReliabilityForWooCommerce\\Worker::tick(); if (CustomerReliabilityForWooCommerce\\Worker::status()["complete"]) { return; } } exit(1);' );
	await page.goto( settings );
	await page.getByText( 'Advanced retention settings', { exact: true } ).click();
	await shot( page.locator( '#mainform' ), 'screenshot-8' );
}

async function currencySettings() {
	await page.goto( new URL( '/wp-admin/admin.php?page=wc-settings&tab=general', base ).href );
	await page.locator( '#woocommerce_currency' ).selectOption( 'PLN', { force: true } );
	await page.locator( '#woocommerce_currency_pos' ).selectOption( 'left' );
	await page.locator( '#woocommerce_currency_pos' ).selectOption( 'right_space' );
	await page.locator( '#woocommerce_price_thousand_sep' ).fill( ' ' );
	await page.locator( '#woocommerce_price_decimal_sep' ).fill( ',' );
	await page.locator( '#woocommerce_price_num_decimals' ).fill( '2' );
	await Promise.all( [ page.waitForNavigation(), page.locator( 'button[name=save]' ).click() ] );
	assert.equal( await page.locator( '#woocommerce_currency_pos' ).inputValue(), 'right_space' );
	assert.equal( await page.locator( '#woocommerce_price_decimal_sep' ).inputValue(), ',' );
}

async function screenshotsG1() {
	await mkdir( folder, { recursive: true } );
	worker( english );
	await currencySettings();
	await page.goto( new URL( list + '&s=' + encodeURIComponent( fixture.group ), base ).href );
	assert.match( await page.locator( 'html' ).getAttribute( 'lang' ), /^en(?:-|$)/i );
	for ( const name of [ 'positive', 'mixed', 'full', 'issues' ] ) {
		await page.locator( '[data-custrefo-list-order="' + fixture[ name ].anchor + '"] a' ).waitFor();
	}
	await shot( page.locator( '#wpbody-content' ), '01-order-list' );
	await details( fixture.positive.anchor );
	await shot( page.locator( '#custrefo_history' ), '02-positive-history' );
	await details( fixture.mixed.anchor );
	await shot( page.locator( '#custrefo_history' ), '03-history-with-refunds' );
	const issues = await details( fixture.issues.anchor );
	assert.match( await issues.locator( '.custrefo-current .custrefo-event-description' ).first().innerText(), /two attempts to confirm/ );
	await shot( issues.locator( '.custrefo-current' ), '04-recorded-issue-with-description' );
	const mixed = await details( fixture.mixed.anchor );
	const privateNotes = mixed.locator( '.custrefo-order' ).filter( { hasText: 'Support confirmed the delivery window' } );
	await shot( privateNotes, '05-private-order-notes' );
	await details( fixture.mixed.history[4] );
	await page.locator( '[data-custrefo-later] > summary' ).click();
	await page.locator( '[data-custrefo-subsequent] .custrefo-order' ).first().waitFor();
	await shot( page.locator( '.custrefo-subsequent' ), '06-subsequent-orders' );
	await details( fixture.mixed.anchor );
	await page.locator( '.custrefo-add-event > summary' ).click();
	await page.locator( '.custrefo-add-event select' ).selectOption( 'return_issue' );
	await shot( page.locator( '.custrefo-current' ), '07-event-editor' );
	const settings = new URL( '/wp-admin/admin.php?page=wc-settings&tab=custrefo_history', base ).href;
	worker( 'if (!CustomerReliabilityForWooCommerce\\Worker::request_rebuild() || !CustomerReliabilityForWooCommerce\\Worker::tick(3) || CustomerReliabilityForWooCommerce\\Worker::status()["complete"]) { exit(1); }' );
	await shotWhileIndexing( settings );
	worker( 'for ($i=0; $i<100; $i++) { wp_cache_flush_runtime(); CustomerReliabilityForWooCommerce\\Worker::tick(); if (CustomerReliabilityForWooCommerce\\Worker::status()["complete"]) { return; } } exit(1);' );
	await page.goto( settings );
	await shot( page.locator( '[data-custrefo-progress]' ), '09-indexing-complete' );
	await page.getByText( 'Advanced retention settings', { exact: true } ).click();
	await shot( page.locator( '#mainform' ), '10-retention-settings' );
	await locale( 'pl_PL' );
	const polish = await details( fixture.mixed.anchor );
	const amount = polish.locator( '.custrefo-order' ).filter( { hasText: 'Częściowy zwrot środków' } ).locator( '.custrefo-refund' );
	assert.match( await amount.innerText(), /Zwrócono\s+25,00\s+zł\s+z\s+100,00\s+zł/ );
	assert.equal( await amount.locator( '.custrefo-refund-currency' ).count(), 0 );
	await shot( amount, '11-kwota-zwrotu-format-pl' );
	worker( english );
	await page.setViewportSize( { width: 390, height: 2400 } );
	await details( fixture.mixed.anchor );
	await shot( page.locator( '#custrefo_history' ), '12-mobile' );
	await page.setViewportSize( { width: 1440, height: 1400 } );
	await locale( 'ar' );
	const rtl = await details( fixture.mixed.anchor );
	assert.equal( await rtl.evaluate( ( node ) => getComputedStyle( node ).direction ), 'rtl' );
	await shot( page.locator( '#custrefo_history' ), '13-rtl' );
	await locale( 'en_US' );
}

async function regression() {
	await check( 'Native list shows four distinct priorities and accessible checked counts', async () => {
		for ( const [ type, tone, expected ] of [ [ 'positive', 'positive', [ '5', '0' ] ], [ 'mixed', 'returning', [ '3', '2' ] ], [ 'full', 'review', [ '0', '2' ] ], [ 'issues', 'issue', [] ], [ 'large', 'positive', [ '17', '0' ] ] ] ) {
			const slot = await badge( type );
			assert.ok( await slot.locator( 'a.custrefo-badge-' + tone ).count(), type + ' badge tone' );
			assert.deepEqual( await slot.locator( '.custrefo-list-count' ).evaluateAll( ( items ) => items.map( ( item ) => item.lastChild.textContent ) ), expected );
			if ( expected.length ) {
				assert.equal( await slot.locator( '.custrefo-list-count [aria-hidden=true]' ).count(), 2 );
				assert.ok( await slot.locator( '.custrefo-list-count[title]' ).count() );
			}
			if ( type === 'issues' ) {
				assert.match( await slot.locator( 'a' ).getAttribute( 'title' ), /also has a recorded issue/ );
			}
		}
	} );
	await check( 'Four metrics, native amounts and lazy later refunds preserve scope', async () => {
		const panel = await details( fixture.mixed.anchor );
		assert.equal( await panel.locator( '.custrefo-metric' ).count(), 4 );
		assert.deepEqual( await panel.locator( '.custrefo-metric dd:not(.custrefo-metric-detail)' ).allTextContents(), [ '5', '3', '2', '0' ] );
		assert.equal( await panel.locator( '.custrefo-refund' ).count(), 2 );
		assert.match( await panel.locator( '.custrefo-refund' ).first().innerText(), /PLN|zł/ );
		assert.ok( ! ( await panel.innerText() ).includes( 'Synthetic private reason' ) );
		const older = await details( fixture.mixed.history[4] );
		assert.equal( await older.locator( '[data-custrefo-subsequent] .custrefo-refund' ).count(), 0 );
		await older.getByText( 'Subsequent orders', { exact: true } ).press( 'Enter' );
		await older.locator( '[data-custrefo-subsequent] .custrefo-refund' ).first().waitFor();
	} );
	await check( 'Polish, mobile, RTL and a real manual return-event editor', async () => {
		await locale( 'pl_PL' );
		const panel = await details( fixture.mixed.anchor );
		await panel.getByText( 'Odnotuj problem', { exact: true } ).press( 'Enter' );
		await panel.locator( '.custrefo-add-event select' ).selectOption( 'return_issue' );
		assert.match( await panel.locator( '.custrefo-add-event [data-custrefo-event-help]' ).innerText(), /nieprawidłowość/ );
		await page.setViewportSize( { width: 390, height: 844 } );
		const bounds = await panel.boundingBox();
		assert.ok( bounds.x >= 0 && bounds.x + bounds.width <= 390 );
		await page.setViewportSize( { width: 1440, height: 1300 } );
		await locale( 'ar' );
		assert.equal( await ( await details( fixture.mixed.anchor ) ).evaluate( ( node ) => getComputedStyle( node ).direction ), 'rtl' );
		await locale( 'en_US' );
	} );
	if ( capture && ! captureG1 ) {
		await check( 'Eleven requested screenshots in the real WooCommerce admin', async () => {
			await mkdir( folder, { recursive: true } );
			await locale( 'pl_PL' );
			for ( const [ type, name ] of [ [ 'positive', '01-lista-zielona' ], [ 'mixed', '02-lista-mieszana' ], [ 'full', '03-lista-pelne-zwroty' ], [ 'issues', '04-lista-problemy' ] ] ) {
				await badge( type );
				await shot( page.locator( '#wpbody-content' ), name );
			}
			await details( fixture.positive.anchor );
			await shot( page.locator( '#custrefo_history' ), '05-cztery-kafelki-bez-zwrotow' );
			const mixed = await details( fixture.mixed.anchor );
			await shot( page.locator( '#custrefo_history' ), '06-historia-mieszana' );
			await shot( mixed.locator( '.custrefo-order' ).filter( { hasText: 'Pełny zwrot środków' } ), '07-pelny-zwrot' );
			await shot( mixed.locator( '.custrefo-order' ).filter( { hasText: 'Częściowy zwrot środków' } ), '08-czesciowy-zwrot' );
			await mixed.getByText( 'Odnotuj problem', { exact: true } ).click();
			await mixed.locator( '.custrefo-add-event select' ).selectOption( 'return_issue' );
			await shot( mixed.locator( '.custrefo-current' ), '09-problematyczny-zwrot' );
			await page.setViewportSize( { width: 390, height: 2400 } );
			await details( fixture.mixed.anchor );
			await shot( page.locator( '#custrefo_history' ), '10-widok-mobilny' );
			await page.setViewportSize( { width: 1440, height: 1300 } );
			await locale( 'ar' );
			await details( fixture.mixed.anchor );
			await shot( page.locator( '#custrefo_history' ), '11-rtl' );
		} );
	}
	if ( captureG1 ) {
		await check( 'Version 1.0.0 screenshots, real WooCommerce settings and Polish money formatting', screenshotsG1 );
	}
	await check( 'No JavaScript errors in the browser console', async () => assert.deepEqual( errors, [] ) );
}

try {
	if ( captureG1 || captureG2 ) {
		worker( english );
	}
	await page.goto( new URL( '/wp-login.php', base ).href );
	await page.locator( '#user_login' ).fill( 'synthetic_admin' );
	await page.locator( '#user_pass' ).fill( 'synthetic-local' );
	await Promise.all( [ page.waitForURL( /\/wp-admin\// ), page.locator( '#wp-submit' ).click() ] );
	if ( captureG2 ) {
		await screenshotsG2();
		assert.deepEqual( errors, [] );
		counts.PASS++;
		console.log( 'PASS eight English WooCommerce screenshots in USD' );
	} else {
		await regression();
	}
} finally {
	await browser.close();
}
console.log( JSON.stringify( counts ) );
process.exitCode = counts.FAIL ? 1 : 0;
