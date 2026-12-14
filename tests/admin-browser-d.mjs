/** Integration and screenshots in a real headless browser, using synthetic data only. */
import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import path from 'node:path';

const require = createRequire( import.meta.url );
const { chromium } = require( process.env.CRW_PLAYWRIGHT );
const fixture = JSON.parse( ( await readFile( process.argv[2], 'utf8' ) ).replace( /^\uFEFF/, '' ) );
const origin = new URL( fixture.base );
const base = origin.origin;
assert.equal( origin.hostname, '127.0.0.1' );
assert.ok( [ 'hpos', 'cpt' ].includes( fixture.mode ) );
const args = [ '--disable-background-networking', '--disable-component-update', '--no-first-run', '--disable-gpu' ];
const browser = await chromium.launch( { executablePath: process.env.CRW_EDGE, args, headless: true } );
const counts = { PASS: 0, FAIL: 0, SKIP: 0 };
const errors = [];
const screenshotDir = path.resolve( 'docs', 'screenshots', 'f3' );
const takeShots = process.env.CRW_SCREENSHOTS === '1';
const locales = process.env.CRW_LOCALES === '1';
const ajax = base + '/wp-admin/admin-ajax.php';
const settings = base + '/wp-admin/admin.php?page=wc-settings&tab=custrefo_history';
const list = base + ( fixture.mode === 'hpos' ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order' );
const editUrl = ( id ) => base + ( fixture.mode === 'hpos' ? '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + id : '/wp-admin/post.php?post=' + id + '&action=edit' );

function workerArgs( code ) {
	assert.ok( [ 'crw-f3-wp', 'crw-f4-wp' ].includes( process.env.CRW_F3_LAB ) );
	return [ 'exec', '-e', 'CRW_TEST_LOCAL=1', process.env.CRW_F3_LAB, 'php', '-d', 'memory_limit=512M', '/tmp/wp-cli.phar', '--allow-root', 'eval', code ];
}

function worker( code ) {
	execFileSync( 'docker', workerArgs( code ), { timeout: 24000 } );
}

async function check( label, test ) {
	try {
		await test();
		++counts.PASS;
		console.log( 'PASS', label );
	} catch ( error ) {
		++counts.FAIL;
		console.log( 'FAIL', label, error.message );
	}
}

async function context( login ) {
	const instance = await browser.newContext( { viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' } );
	await instance.route( '**/*', ( route ) => {
		const url = new URL( route.request().url() );
		return url.origin === origin.origin || [ 'data:', 'blob:' ].includes( url.protocol )
			? route.continue()
			: route.fulfill( { status: 204, body: '' } );
	} );
	const page = await instance.newPage();
	page.on( 'pageerror', ( error ) => errors.push( page.url() + '\n' + ( error.stack || error.message ) ) );
	page.on( 'console', ( message ) => {
		if ( message.type() === 'error' ) {
			errors.push( message.location().url + ' ' + message.text() );
		}
	} );
	page.setDefaultTimeout( 12000 );
	if ( login ) {
		await page.goto( base + '/wp-login.php' );
		await page.locator( '#user_login' ).fill( login );
		await page.locator( '#user_pass' ).fill( 'synthetic-local' );
		await Promise.all( [
			page.waitForURL( /\/wp-admin\// ),
			page.locator( '#wp-submit' ).click(),
		] );
	}
	return [ instance, page ];
}

async function ready( page, id ) {
	await page.goto( editUrl( id ) );
	const panel = page.locator( '.custrefo-panel' );
	await panel.locator( '.custrefo-context' ).waitFor( { state: 'visible' } );
	await finished( page );
	return panel;
}

async function finished( page ) {
	await page.locator( '.custrefo-panel.custrefo-busy' ).waitFor( { state: 'hidden' } );
}

async function nonce( page, group ) {
	return page.locator( '.custrefo-panel' ).getAttribute( 'data-custrefo-' + group );
}

async function post( page, id, operation, fields = {}, group = 'read' ) {
	return page.request.post( ajax, { form: { action: 'custrefo_panel', order: id, operation, nonce: await nonce( page, group ), ...fields } } );
}

async function setLocale( page, locale ) {
	await page.goto( base + '/wp-admin/profile.php' );
	// WordPress registers the profile's unload guard before initializing its form on jQuery ready.
	await page.evaluate( () => new Promise( ( resolve ) => window.jQuery( () => resolve() ) ) );
	const options = await page.locator( '#locale option' ).evaluateAll( ( elements ) => elements.map( ( option ) => option.value ) );
	const choice = locale === 'en_US' && ! options.includes( locale ) ? 'site-default' : locale;
	assert.ok( options.includes( choice ), 'Locale unavailable: ' + choice + '. Installed choices: ' + options.join( ', ' ) );
	await page.locator( '#locale' ).selectOption( choice );
	await Promise.all( [
		page.waitForNavigation(),
		page.locator( '#submit' ).click(),
	] );
	await page.evaluate( () => new Promise( ( resolve ) => window.jQuery( () => resolve() ) ) );
}

async function shots( page ) {
	await mkdir( screenshotDir, { recursive: true } );
	await page.setViewportSize( { width: 1440, height: 2280 } );
	await page.emulateMedia( { reducedMotion: 'reduce' } );
	const options = ( name ) => ( { path: path.join( screenshotDir, name + '.png' ), animations: 'disabled' } );
	await page.goto( list );
	await page.locator( '[data-custrefo-list-order] a' ).first().waitFor();
	await page.waitForLoadState( 'networkidle' );
	await page.locator( '#wpbody-content' ).screenshot( options( '01-lista-zamowien' ) );
	for ( const [ id, name ] of [
		[ fixture.empty, '02-brak-wczesniejszej-historii' ],
		[ fixture.plain, '03-powracajacy-klient' ],
		[ fixture.return, '04-odnotowany-problem' ],
	] ) {
		await ready( page, id );
		await page.locator( '#custrefo_history' ).screenshot( options( name ) );
	}
	const historical = page.locator( '.custrefo-order' ).filter( { has: page.getByRole( 'link', { name: 'Zamówienie #' + fixture.legacy, exact: true } ) } );
	await historical.screenshot( options( '09-notatki-prywatne-i-systemowe' ) );
	const issue = page.locator( '.custrefo-order' ).filter( { has: page.getByRole( 'link', { name: 'Zamówienie #' + fixture.recorded, exact: true } ) } );
	await issue.screenshot( options( '05-opis-zdarzenia' ) );
	await page.getByText( 'Odnotuj problem', { exact: true } ).click();
	await page.locator( '.custrefo-add-event select' ).selectOption( 'cancelled_after_confirmation' );
	await page.locator( '.custrefo-current' ).screenshot( options( '06-formularz-zdarzenia' ) );
	await ready( page, fixture.recorded );
	await page.getByText( 'Edytuj zdarzenie', { exact: true } ).click();
	await page.locator( '.custrefo-current' ).screenshot( options( '07-edycja-opisu' ) );
	await ready( page, fixture.legacy );
	await page.getByText( 'Późniejsze zamówienia', { exact: true } ).click();
	await page.locator( '[data-custrefo-subsequent] .custrefo-order' ).first().waitFor();
	await page.locator( '.custrefo-subsequent' ).screenshot( options( '08-pozniejsze-zamowienia' ) );
	await page.goto( list + ( fixture.mode === 'hpos' ? '&status=wc-processing' : '&post_status=wc-processing' ) + '&s=' + encodeURIComponent( fixture.remote_email ) );
	await page.locator( '[data-custrefo-list-order="' + fixture.remote + '"] a.custrefo-badge-issue' ).waitFor();
	await page.waitForLoadState( 'networkidle' );
	await page.locator( '#wpbody-content' ).screenshot( options( '14-problem-poza-strona-listy' ) );
	await page.setViewportSize( { width: 390, height: 2400 } );
	await ready( page, fixture.return );
	await page.locator( '#custrefo_history' ).screenshot( options( '12-panel-mobilny' ) );
	await page.setViewportSize( { width: 1440, height: 2280 } );
	await setLocale( page, 'ar' );
	await ready( page, fixture.return );
	await page.locator( '#custrefo_history' ).screenshot( options( '13-panel-rtl' ) );
	await setLocale( page, 'pl_PL' );
	await page.goto( settings );
	await page.locator( '.custrefo-settings-retention summary' ).click();
	await page.locator( '.custrefo-settings' ).screenshot( options( '11-ustawienia-gotowe' ) );
	await page.getByRole( 'checkbox', { name: 'Potwierdzam przebudowę indeksu' } ).check();
	await page.getByRole( 'button', { name: 'Przebuduj indeks' } ).click();
	await page.getByText( 'Przebudowa indeksu oczekuje w kolejce.' ).waitFor();
	worker( '\\CustomerReliabilityForWooCommerce\\Worker::tick( 3 );' );
	const active = promisify( execFile )( 'docker', workerArgs( `
		add_filter( 'query', static function ( $sql ) {
			if ( str_starts_with( $sql, 'SELECT order_id FROM' ) && str_contains( $sql, 'WHERE phase=' ) ) {
				sleep( 12 );
			}
			return $sql;
		} );
		\\CustomerReliabilityForWooCommerce\\Worker::tick( 3 );
	` ), { timeout: 24000 } );
	try {
		const progress = page.locator( '[data-custrefo-progress]' );
		for ( let attempt = 0; attempt < 8; ++attempt ) {
			await page.reload( { waitUntil: 'domcontentloaded' } );
			if ( ( await progress.locator( 'strong' ).innerText() ) === 'Indeksowanie zamówień' ) {
				break;
			}
		}
		assert.equal( await progress.locator( 'strong' ).innerText(), 'Indeksowanie zamówień' );
		assert.equal( await progress.locator( 'progress' ).getAttribute( 'value' ), '3' );
		await page.locator( '.custrefo-settings-index' ).screenshot( options( '10-stan-indeksowania' ) );
	} finally {
		await active;
	}
}

async function exercise( page ) {
	await check( 'Native order list, authorized scope, status labels and Screen Options', async () => {
		await page.goto( list );
		await page.locator( '[data-custrefo-list-order="' + fixture.return + '"] a' ).waitFor();
		assert.deepEqual( await page.evaluate( () => [
			typeof window.custrefoAdmin, typeof window.custrefoList, typeof window.crwAdmin, typeof window.crwList,
		] ), [ 'object', 'object', 'undefined', 'undefined' ] );
		assert.match( await page.locator( '[data-custrefo-list-order="' + fixture.return + '"]' ).innerText(), /Issue in history/ );
		assert.match( await page.locator( '[data-custrefo-list-order="' + fixture.plain + '"]' ).innerText(), /Returning/ );
		assert.match( await page.locator( '[data-custrefo-list-order="' + fixture.empty + '"]' ).innerText(), /No history/ );
		await page.locator( '#show-settings-link' ).press( 'Enter' );
		const choice = page.locator( '#custrefo_history-hide' );
		assert.ok( await choice.isChecked() );
		// WordPress persists both changes asynchronously. Wait for the first
		// write before restoring the column, and for the second before navigation.
		for ( const checked of [ false, true ] ) {
			const saved = page.waitForResponse( ( response ) => response.url().includes( 'admin-ajax.php' )
				&& response.request().postData()?.includes( 'action=hidden-columns' ) );
			await choice.setChecked( checked );
			assert.ok( ( await saved ).ok() );
			assert.equal( await choice.isChecked(), checked );
		}
	} );
	await check( 'Native edit metabox for an order without prior history', async () => {
		const panel = await ready( page, fixture.empty );
		assert.match( await panel.innerText(), /No earlier orders to show on this page/ );
		assert.match( await panel.innerText(), /History ready/ );
		await page.locator( '#woocommerce-order-notes' ).waitFor( { state: 'attached' } );
	} );
	await check( 'Three confidence classes, #7966, provenance, keyboard and safe notes', async () => {
		const panel = await ready( page, fixture.return );
		for ( const group of [ '.custrefo-strong', '.custrefo-probable', '.custrefo-possible' ] ) {
			await panel.locator( group ).waitFor();
		}
		const old = panel.locator( '.custrefo-order' ).filter( { has: page.getByRole( 'link', { name: 'Order #' + fixture.legacy, exact: true } ) } );
		assert.equal( await old.locator( '.custrefo-note:visible' ).count(), 5 );
		assert.equal( await old.locator( '.custrefo-possible-notes .custrefo-note' ).count(), 4 );
		const collapse = panel.getByRole( 'checkbox', { name: 'Collapse possible system messages' } );
		await collapse.focus();
		await page.keyboard.press( 'Space' );
		assert.equal( await old.locator( '.custrefo-note:visible' ).count(), 1 );
		await panel.getByText( 'Private note', { exact: true } ).waitFor();
		await old.locator( '.custrefo-possible-notes summary' ).press( 'Enter' );
		assert.equal( await old.locator( '.custrefo-note:visible' ).count(), 5 );
		await collapse.uncheck();
		await panel.getByText( 'Private note', { exact: true } ).waitFor();
		const routine = panel.locator( '.custrefo-routine summary' ).first();
		assert.equal( await routine.locator( '..' ).getAttribute( 'open' ), null );
		await routine.focus();
		await page.keyboard.press( 'Enter' );
		assert.notEqual( await routine.locator( '..' ).getAttribute( 'open' ), null );
		assert.ok( ! ( await panel.innerText() ).includes( 'Public note must stay' ) );
		assert.equal( await panel.locator( '.custrefo-note img, .custrefo-note script, .custrefo-note a' ).count(), 0 );
		assert.equal( await page.evaluate( () => window.crwExecuted ), undefined );
	} );
	await check( 'Off-page recorded issue survives native filters and sorting', async () => {
		const statusFilter = fixture.mode === 'hpos' ? '&status=wc-processing' : '&post_status=wc-processing';
		for ( const query of [ '', statusFilter + '&s=' + encodeURIComponent( fixture.remote_email ) + '&orderby=date&order=asc' ] ) {
			await page.goto( list + query );
			const badge = page.locator( '[data-custrefo-list-order="' + fixture.remote + '"] a.custrefo-badge-issue' );
			await badge.waitFor();
			assert.equal( await badge.innerText(), 'Issue in history' );
			assert.equal( await page.locator( '[data-custrefo-list-order="' + fixture.remote_earlier + '"]' ).count(), 0 );
		}
		const view = await ready( page, fixture.remote );
		await view.locator( '.custrefo-metrics div' ).filter( { hasText: 'With a recorded issue' } ).getByText( '1', { exact: true } ).waitFor();
		await view.getByRole( 'link', { name: 'Order #' + fixture.remote_earlier, exact: true } ).waitFor();
		assert.equal( await view.evaluate( ( el ) => Boolean( el.querySelector( '.custrefo-history' ).compareDocumentPosition( el.querySelector( '.custrefo-current' ) ) & Node.DOCUMENT_POSITION_FOLLOWING ) ), true );
	} );
	await check( 'Subsequent orders load on demand and remain independent of earlier metrics', async () => {
		const requests = [];
		const monitor = ( req ) => {
			if ( req.url() === ajax && new URLSearchParams( req.postData() ).get( 'operation' ) === 'subsequent' ) {
				requests.push( req );
			}
		};
		page.on( 'request', monitor );
		try {
			const view = await ready( page, fixture.legacy );
			assert.equal( requests.length, 0 );
			assert.equal( await view.locator( '[data-custrefo-history] .custrefo-metrics' ).count(), 0 );
			await view.getByText( 'Subsequent orders', { exact: true } ).press( 'Enter' );
			const later = view.locator( '[data-custrefo-subsequent]' );
			await later.getByRole( 'link', { name: 'Order #' + fixture.recorded, exact: true } ).waitFor();
			assert.equal( requests.length, 1 );
			assert.equal( await later.locator( '.custrefo-metrics' ).count(), 0 );
			assert.match( await later.locator( '.custrefo-event-description' ).first().innerText(), /Przesyłka wróciła/ );
		} finally {
			page.off( 'request', monitor );
		}
	} );
	let continuation;
	await check( 'Independent note and order pagination, including an empty first note page', async () => {
		const panel = await ready( page, fixture.paging );
		assert.equal( await panel.locator( '.custrefo-note' ).count(), 0 );
		assert.equal( await panel.locator( '.custrefo-order' ).count(), 20 );
		continuation = ( await ( await post( page, fixture.paging, 'history' ) ).json() ).data.next_note;
		assert.match( continuation, /^v1\.[\w-]+$/ );
		await panel.locator( '[data-custrefo-page="note-next"]' ).click();
		await panel.getByText( 'Private note reached after the first empty notes page.' ).waitFor();
		await finished( page );
		await panel.locator( '[data-custrefo-page="note-previous"]' ).click();
		await finished( page );
		assert.equal( await panel.locator( '.custrefo-note' ).count(), 0 );
		await panel.locator( '[data-custrefo-page="order-next"]' ).click();
		await finished( page );
		assert.equal( await panel.locator( '.custrefo-order' ).count(), 5 );
		await panel.locator( '[data-custrefo-page="order-previous"]' ).click();
		await finished( page );
		assert.equal( await panel.locator( '.custrefo-order' ).count(), 20 );
	} );
	await check( 'Event add, edit and delete preserve unsaved native order fields', async () => {
		const panel = await ready( page, fixture.return );
		const date = page.locator( 'input[name="order_date"]' ).first();
		await date.fill( '2026-01-10' );
		assert.equal( await panel.locator( '.custrefo-add-event' ).getAttribute( 'open' ), null );
		await panel.getByText( 'Record an issue', { exact: true } ).click();
		const add = panel.locator( '.custrefo-add-event' );
		await add.locator( '[data-custrefo-event-type]' ).selectOption( 'no_contact' );
		assert.match( await add.locator( '[data-custrefo-event-help]' ).innerText(), /did not respond/ );
		const description = add.locator( '[data-custrefo-description]' );
		await description.fill( '<b>Text</b> 😀\nSecond line' );
		assert.equal( await add.locator( '[data-custrefo-character-count]' ).innerText(), '25 / 1000' );
		await panel.getByRole( 'button', { name: 'Add event' } ).click();
		await panel.locator( '[data-custrefo-code="no_contact"]' ).waitFor();
		await panel.getByText( 'Edit event', { exact: true } ).click();
		assert.equal( await panel.locator( '.custrefo-current .custrefo-event-description b' ).count(), 0 );
		const displayed = await panel.locator( '.custrefo-current .custrefo-event-description' ).evaluate( ( element ) => {
			const text = element.cloneNode( true );
			for ( const emoji of text.querySelectorAll( 'img.emoji[alt]' ) ) {
				emoji.replaceWith( document.createTextNode( emoji.alt ) );
			}
			return text.textContent;
		} );
		assert.equal( displayed, 'Text 😀\nSecond line' );
		await panel.locator( '[data-custrefo-code="no_contact"] select' ).selectOption( 'other_issue' );
		await panel.getByRole( 'button', { name: 'Save change' } ).click();
		await panel.locator( '[data-custrefo-code="other_issue"]' ).waitFor();
		await panel.getByText( 'Edit event', { exact: true } ).click();
		await panel.getByRole( 'button', { name: 'Remove event' } ).click();
		await panel.locator( '[data-custrefo-code="other_issue"]' ).waitFor( { state: 'detached' } );
		assert.equal( await date.inputValue(), '2026-01-10' );
		assert.equal( page.url(), editUrl( fixture.return ) );
	} );
	await check( 'Exclude one pair and restore it from an independent list', async () => {
		const view = await ready( page, fixture.return );
		const card = view.locator( '.custrefo-order' ).filter( { has: page.getByRole( 'link', { name: 'Order #' + fixture.recorded, exact: true } ) } );
		await card.getByRole( 'button', { name: 'Exclude match' } ).click();
		await card.waitFor( { state: 'detached' } );
		await finished( page );
		await view.getByText( 'Excluded order pairs', { exact: true } ).click();
		await view.getByRole( 'button', { name: 'Restore matching' } ).click();
		await card.waitFor();
		await finished( page );
		assert.equal( await view.getByRole( 'button', { name: 'Restore matching' } ).count(), 0 );
	} );
	await check( 'POST, operation nonce, anchor and opaque continuation are enforced', async () => {
		await ready( page, fixture.paging );
		assert.ok( continuation );
		const wrong = continuation.slice( 0, 15 ) + ( continuation[15] === 'A' ? 'B' : 'A' ) + continuation.slice( 16 );
		for ( const cursor of [ wrong, 'v1.invalid' ] ) {
			const response = await post( page, fixture.paging, 'history', { cursor } );
			assert.ok( [ 400, 409 ].includes( response.status() ) );
		}
		assert.equal( ( await post( page, fixture.paging, 'history', { 'cursor[]': 'invalid' } ) ).status(), 409 );
		assert.equal( ( await post( page, fixture.return, 'history' ) ).status(), 403 );
		assert.equal( ( await post( page, fixture.paging, 'add_event', { code: 'other_issue' } ) ).status(), 403 );
		assert.equal( ( await post( page, fixture.paging, 'history', { nonce: 'invalid' } ) ).status(), 403 );
		assert.equal( ( await page.request.get( ajax + '?action=custrefo_panel' ) ).status(), 405 );
		const response = await post( page, fixture.paging, 'history' );
		assert.match( response.headers()['cache-control'], /private/ );
		assert.match( response.headers()['cache-control'], /no-store/ );
		await ready( page, fixture.return );
		assert.equal( ( await post( page, fixture.return, 'history', { cursor: continuation } ) ).status(), 409 );
	} );
	await check( 'Unauthorized visitor, Shop Manager and restricted order capabilities', async () => {
		const [ guest ] = await context();
		assert.ok( ( await guest.request.post( ajax, { form: { action: 'custrefo_panel', operation: 'history', order: fixture.return } } ) ).status() >= 400 );
		await guest.close();
		const [ manager, wp ] = await context( 'synthetic_shop' );
		const panel = await ready( wp, fixture.paging );
		await panel.getByText( 'Strong matches', { exact: true } ).waitFor();
		assert.equal( ( await post( wp, fixture.paging, 'history', { cursor: continuation } ) ).status(), 409 );
		await wp.goto( settings );
		assert.equal( await wp.getByRole( 'button', { name: 'Rebuild index' } ).count(), 0 );
		await manager.close();
		const [ limited, restricted ] = await context( 'synthetic_limited' );
		const limitedPanel = await ready( restricted, fixture.return );
		for ( const id of fixture.denied ) {
			assert.equal( await limitedPanel.getByRole( 'link', { name: 'Order #' + id, exact: true } ).count(), 0 );
		}
		await restricted.goto( list );
		const summary = restricted.locator( '[data-custrefo-list-order="' + fixture.return + '"] a' );
		await summary.waitFor();
		assert.ok( ! ( await summary.innerText() ).includes( 'Issue in history' ) );
		const neutral = restricted.locator( '[data-custrefo-list-order="' + fixture.remote + '"] a' );
		await neutral.waitFor();
		assert.equal( await neutral.innerText(), 'Check details' );
		assert.equal( await neutral.getAttribute( 'class' ), 'custrefo-history-badge custrefo-badge-neutral' );
		assert.equal( await restricted.locator( '[data-custrefo-list-order="' + fixture.recorded + '"] a' ).count(), 0 );
		const emptyPage = await ready( restricted, fixture.limited_paging );
		assert.equal( await emptyPage.locator( '.custrefo-order' ).count(), 0 );
		await emptyPage.locator( '[data-custrefo-page="order-next"]' ).click();
		await finished( restricted );
		assert.equal( await emptyPage.locator( '.custrefo-order' ).count(), 4 );
		await limited.close();
	} );
	await check( 'Native retention settings, confirmation and stale generation handling', async () => {
		await page.goto( settings );
		await page.getByText( 'Advanced retention settings', { exact: true } ).click();
		await page.locator( '#custrefo-history_months' ).selectOption( '12' );
		await page.locator( '#custrefo-note_origin_months' ).selectOption( '36' );
		await page.getByRole( 'button', { name: 'Save changes', exact: true } ).click();
		assert.equal( await page.locator( '#custrefo-history_months' ).inputValue(), '12' );
		assert.equal( await page.locator( '#custrefo-note_origin_months' ).inputValue(), '36' );
		await ready( page, fixture.paging );
		continuation = ( await ( await post( page, fixture.paging, 'history' ) ).json() ).data.next_note;
		await page.goto( settings );
		await page.getByRole( 'button', { name: 'Rebuild index', exact: true } ).click();
		await page.getByText( 'Confirm the rebuild using an administrator account.' ).waitFor();
		await page.getByRole( 'checkbox', { name: 'Confirm index rebuild' } ).check();
		await page.getByRole( 'button', { name: 'Rebuild index', exact: true } ).click();
		await page.getByText( 'An index rebuild is queued.' ).waitFor();
		const panel = await ready( page, fixture.paging );
		assert.match( await panel.innerText(), /Indexing in progress/ );
		assert.equal( ( await post( page, fixture.paging, 'history', { cursor: continuation } ) ).status(), 409 );
	} );
	if ( process.env.CRW_F3_LAB ) {
		await check( 'Visible settings update through an authorized poll and stop after completion', async () => {
			await page.goto( settings );
			const view = page.locator( '[data-custrefo-progress]' );
			worker( '\\CustomerReliabilityForWooCommerce\\Worker::tick( 3 );' );
			await view.locator( 'progress' ).waitFor( { timeout: 24000 } );
			assert.equal( await view.locator( 'progress' ).getAttribute( 'value' ), '3' );
			worker( 'require "/crw/tests/bootstrap.php"; crw_drain();' );
			await view.getByText( 'History ready', { exact: true } ).waitFor( { timeout: 24000 } );
		} );
	}
	await check( 'Compact layout at a 390 px viewport', async () => {
		await page.setViewportSize( { width: 390, height: 844 } );
		const panel = await ready( page, fixture.return );
		const bounds = await panel.boundingBox();
		assert.ok( bounds.x >= 0 && bounds.width + bounds.x <= 390 );
		await page.setViewportSize( { width: 1440, height: 1000 } );
	} );
	await check( 'Accessibility tree exposes the timeline control and labels the private editor', async () => {
		const panel = await ready( page, fixture.return );
		await panel.getByText( 'Record an issue', { exact: true } ).press( 'Enter' );
		const client = await page.context().newCDPSession( page );
		try {
			const { root } = await client.send( 'DOM.getDocument' );
			for ( const [ selector, name, property ] of [
				[ '.custrefo-subsequent > summary', 'Subsequent orders', 'expanded' ],
				[ '.custrefo-add-event textarea', 'Event description (optional)', 'multiline' ],
			] ) {
				const { nodeId } = await client.send( 'DOM.querySelector', { nodeId: root.nodeId, selector } );
				const { nodes } = await client.send( 'Accessibility.getPartialAXTree', { nodeId, fetchRelatives: false } );
				const node = nodes[ 0 ];
				assert.equal( node.ignored, false, selector );
				assert.equal( node.name.value.trim().replace( /\s+/g, ' ' ), name );
				assert.ok( node.properties.some( ( item ) => item.name === property ), JSON.stringify( node ) );
			}
		} finally {
			await client.detach();
		}
	} );
	if ( locales ) {
		await check( 'Polish translations and plural forms in the real admin', async () => {
			await setLocale( page, 'pl_PL' );
			const panel = await ready( page, fixture.return );
			await panel.getByRole( 'heading', { name: 'Wcześniejsze zamówienia i prywatne notatki' } ).waitFor();
			await page.goto( settings );
			assert.match( await page.locator( '#custrefo-history_months option[value="12"]' ).innerText(), /12 miesięcy/ );
		} );
		await check( 'RTL direction and controls in the real admin', async () => {
			await setLocale( page, 'ar' );
			const panel = await ready( page, fixture.return );
			assert.equal( await panel.evaluate( ( el ) => getComputedStyle( el ).direction ), 'rtl' );
			await setLocale( page, 'en_US' );
		} );
	}
}

try {
	const [ admin, page ] = await context( 'synthetic_admin' );
	if ( takeShots ) {
		await setLocale( page, 'pl_PL' );
		await check( 'Requested screenshots taken on real synthetic admin screens', () => shots( page ) );
		await setLocale( page, 'en_US' );
	} else {
		await exercise( page );
		await check( 'No JavaScript errors in the browser console', async () => assert.deepEqual( errors, [] ) );
	}
	await admin.close();
} finally {
	await browser.close();
}
console.log( JSON.stringify( counts ) );
process.exitCode = counts.FAIL ? 1 : 0;
