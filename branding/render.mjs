import assert from 'node:assert/strict';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { chromium } = require( process.env.CRW_PLAYWRIGHT );
const root = new URL( '../', import.meta.url );
const file = ( name ) => new URL( name, root );
const png = async ( name ) => 'data:image/png;base64,' + ( await readFile( file( name ) ) ).toString( 'base64' );
const catalog = 'wordpress-org/assets';
const github = 'branding/github';
const style = `
	* { box-sizing: border-box }
	body { margin: 0; font-family: "Segoe UI", Arial, sans-serif }
	.banner { --icon: 152px; --inset: 39px; display: flex; align-items: center; gap: 29px; width: 100%; height: 100%; overflow: hidden; position: relative; padding-inline: var(--inset); color: #f7fafc; background: radial-gradient(ellipse at 2% 20%, #193a54 0%, transparent 55%), linear-gradient(116deg, #102637, #091824 62%, #101f2f) }
	.banner::before { content: ""; position: absolute; inset: 14px; border: 1px solid #9cc0d72e; border-radius: 17px; pointer-events: none }
	.banner::after { content: ""; position: absolute; width: 72%; height: 192%; border-left: 1px solid #8eafc72a; background: linear-gradient(125deg,#294b6334,transparent 58%); transform: rotate(27deg); top: 26%; left: 83% }
	.mark, .type { position: relative; z-index: 1 }
	.mark { width: var(--icon); height: var(--icon); flex: 0 0 auto; filter: drop-shadow(0 8px 18px #030e1780) }
	.type h1 { margin: 0; font-size: 41px; font-weight: 700; line-height: 1.06; letter-spacing: -.025em }
	.type h1 span { display: block; margin-top: 3px; font-size: .73em; font-weight: 600; letter-spacing: -.015em }
	.type p { margin: 15px 0 0; font-size: 20px; color: #d7e5ef; line-height: 1.25 }
	.type p::before { display: inline-block; vertical-align: middle; content: ""; width: 18px; height: 2px; margin-right: 10px; background: #29dc83 }
	.social { --icon: 290px; --inset: 84px; gap: 52px }
	.social::before { inset: 30px; border-radius: 26px }
	.social .type h1 { font-size: 62px }
	.social .type p { font-size: 29px; margin-top: 25px }
	.readme { --icon: 208px; --inset: 65px; gap: 42px }
	.readme .type h1 { font-size: 56px }
	.readme .type p { font-size: 25px }
`;

const browser = await chromium.launch( { executablePath: process.env.CRW_EDGE, args: [ '--disable-background-networking', '--no-first-run' ] } );
try {
	await mkdir( file( catalog ), { recursive: true } );
	await mkdir( file( github ), { recursive: true } );
	const page = await browser.newPage();
	const source = await png( 'branding/reference/icon.png' );
	const icons = await page.evaluate( async ( source ) => {
		const image = new Image();
		image.src = source;
		await image.decode();
		const canvas = document.createElement( 'canvas' );
		canvas.width = image.width;
		canvas.height = image.height;
		const context = canvas.getContext( '2d', { willReadFrequently: true } );
		context.drawImage( image, 0, 0 );
		const crop = context.getImageData( 118, 116, 1018, 1020 );
		for ( let y = 0; y < crop.height; y++ ) {
			let left = crop.width, right = -1;
			for ( let x = 0; x < crop.width; x++ ) {
				const i = 4 * ( x + y * crop.width );
				const [r, g, b] = [crop.data[i], crop.data[i + 1], crop.data[i + 2]];
				if ( r < 104 && b - r > 20 && b >= g ) {
					left = Math.min( x, left );
					right = x;
				}
			}
			for ( let x = 0; x < crop.width; x++ ) {
				if ( x < left || x > right ) {
					crop.data[4 * ( x + y * crop.width ) + 3] = 0;
				}
			}
		}
		canvas.width = crop.width;
		canvas.height = crop.height;
		context.putImageData( crop, 0, 0 );
		return [ 128, 256, 1024 ].map( ( size ) => {
			const output = document.createElement( 'canvas' );
			output.width = output.height = size;
			const render = output.getContext( '2d' );
			render.imageSmoothingQuality = 'high';
			const scale = ( size - size / 32 ) / crop.height;
			render.drawImage( canvas, ( size - crop.width * scale ) / 2, size / 64, crop.width * scale, crop.height * scale );
			return output.toDataURL();
		} );
	}, source );
	for ( const [ index, filename ] of [ catalog + '/icon-128x128.png', catalog + '/icon-256x256.png', github + '/icon-1024.png' ].entries() ) {
		await writeFile( file( filename ), Buffer.from( icons[index].split( ',' )[1], 'base64' ) );
	}
	await page.close();

	for ( const [ filename, width, height, scale, variant ] of [
		[ catalog + '/banner-772x250.png', 772, 250, 1, '' ],
		[ catalog + '/banner-1544x500.png', 772, 250, 2, '' ],
		[ github + '/social-preview.png', 1280, 640, 1, 'social' ],
		[ github + '/readme-banner.png', 1200, 340, 1, 'readme' ],
	] ) {
		const page = await browser.newPage( { viewport: { width, height }, deviceScaleFactor: scale } );
		await page.setContent( `<style>${style}</style><main class="banner ${variant}" style="height:${height}px"><img class="mark" src="${icons[2]}" alt=""><div class="type"><h1>Customer Reliability<span>for WooCommerce</span></h1><p>Know your customers before you ship.</p></div></main>` );
		await page.locator( '.mark' ).evaluate( ( image ) => image.decode() );
		assert.ok( await page.locator( '.type' ).evaluate( ( element ) => element.getBoundingClientRect().right < innerWidth - 25 ) );
		await writeFile( file( filename ), await page.screenshot() );
		await page.close();
	}

	if ( process.argv.includes( '--preview' ) ) {
		const [ base, retina, social, readme ] = await Promise.all( [
			png( catalog + '/banner-772x250.png' ), png( catalog + '/banner-1544x500.png' ),
			png( github + '/social-preview.png' ), png( github + '/readme-banner.png' ),
		] );
		const captions = [ 'Order list', 'Positive history', 'Full and partial refunds', 'Issue and private note', 'Record an issue', 'Subsequent orders', 'Indexing in progress', 'History and privacy' ];
		const screenshots = await Promise.all( captions.map( async ( label, index ) => `<figure><img src="${await png( catalog + '/screenshot-' + ( index + 1 ) + '.png' )}" alt=""><figcaption>${index + 1}. ${label}</figcaption></figure>` ) );
		const page = await browser.newPage( { viewport: { width: 1256, height: 900 } } );
		await page.setContent( `<style>${style}
			body { padding: 38px; background: #f0f4f8; color: #152b3c }
			h1 { margin: 0 0 6px; font-size: 30px } h2 { font-size: 21px; margin: 24px 0 12px }
			figure { margin: 0; border-radius: 12px; overflow: hidden; background: white; border: 1px solid #d6e0e9 }
			figure img { display: block; margin: auto; max-width: 100%; }
			figcaption { padding: 10px 14px; font-size: 15px; font-weight: 600 }
			.row { display: grid; gap: 14px; grid-template-columns: repeat(2, 1fr) }
			.icon-sample { display: flex; align-items: center; justify-content: center; gap: 25px; padding: 12px }
			.dark { background: #0c1926 }
			.grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px }
			.grid img { width: 100%; height: 214px; object-fit: contain; background: #e8eef4 }
		</style>
		<h1>Customer Reliability for WooCommerce</h1><p>Visual review · WordPress.org and GitHub</p>
		<h2>Icons at 128 and 256 px</h2><div class="row"><figure><div class="icon-sample"><img src="${icons[0]}" alt=""><img src="${icons[1]}" alt=""></div><figcaption>Light background</figcaption></figure><figure><div class="icon-sample dark"><img src="${icons[0]}" alt=""><img src="${icons[1]}" alt=""></div><figcaption>Dark background</figcaption></figure></div>
		<h2>WordPress.org banners</h2><div class="row"><figure><img src="${base}" alt=""><figcaption>Standard · 772 × 250</figcaption></figure><figure><img src="${retina}" alt=""><figcaption>Retina · 1544 × 500</figcaption></figure></div>
		<h2>GitHub</h2><div class="row"><figure><img src="${social}" alt=""><figcaption>Social Preview · 1280 × 640</figcaption></figure><figure><img src="${readme}" alt=""><figcaption>README · 1200 × 340</figcaption></figure></div>
		<h2>WordPress.org screenshots</h2><div class="grid">${screenshots.join( '' )}</div>` );
		await page.locator( 'img' ).evaluateAll( ( images ) => Promise.all( images.map( ( image ) => image.decode() ) ) );
		await writeFile( file( 'branding/visual-review.png' ), await page.screenshot( { fullPage: true } ) );
	}
} finally {
	await browser.close();
}
