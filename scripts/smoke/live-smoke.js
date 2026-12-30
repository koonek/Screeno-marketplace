#!/usr/bin/env node
/**
 * Kontrola živého webu po nasazení nové verze (AoZ).
 *
 *   node scripts/smoke/live-smoke.js [https://artofzivot.cz] [--expect-version 1.10.2]
 *
 * Projde v prohlížeči (Playwright / Chromium) místa, kde se v minulosti
 * opakovaně objevovaly chyby – hlavně stránkování – a skončí kódem 1,
 * když cokoli selže. Nic neobjednává: do košíku vloží jeden produkt a na
 * konci ho zase odebere.
 *
 * Co kontroluje:
 *  - verze balíku na webu (parametr nkzv=…)
 *  - obchod: produkty, srdíčka, řazení Mix značek / Nejoblíbenější
 *  - stránkování: obchod, kategorie, hledání, profil značky, seznam značek
 *    (stránka 2 musí mít jiné produkty než 1 a žádné přesměrování zpět)
 *  - filtr podle značky přepočítá počet
 *  - profil značky: srdíčka u všech produktů
 *  - detail produktu: lhůta odeslání
 *  - přepínač Kč / €, košík, pokladna se SK adresou (Zásilkovna, widget)
 *  - blog, registrace (roční členství), oblíbené, dárkový poukaz
 *  - mobil: nic nepřetéká do strany, přepínač vidět
 *  - chyby JavaScriptu
 */
'use strict';

let playwright;
try { playwright = require( 'playwright' ); } catch ( e ) { playwright = require( '/opt/node22/lib/node_modules/playwright' ); }
const { chromium, devices } = playwright;

const args = process.argv.slice( 2 );
const B = ( args.find( ( a ) => /^https?:\/\//.test( a ) ) || 'https://artofzivot.cz' ).replace( /\/$/, '' );
const expectIdx = args.indexOf( '--expect-version' );
const EXPECT = expectIdx !== -1 ? args[ expectIdx + 1 ] : null;

const results = [];
const ok = ( cond, name, detail = '' ) => { results.push( { pass: !! cond, name, detail } ); };
const fresh = ( u ) => u + ( u.includes( '?' ) ? '&' : '?' ) + 'n=' + Date.now();

( async () => {
	const browser = await chromium.launch( { args: [ '--ignore-certificate-errors' ] } );
	const ctx = await browser.newContext( { ignoreHTTPSErrors: true, locale: 'cs-CZ', viewport: { width: 1300, height: 900 } } );
	const p = await ctx.newPage();
	const jsErrors = [];
	p.on( 'pageerror', ( e ) => jsErrors.push( p.url() + ' :: ' + e.message ) );

	const go = async ( u, wait = 2000 ) => { const r = await p.goto( fresh( B + u ), { waitUntil: 'domcontentloaded', timeout: 60000 } ); await p.waitForTimeout( wait ); return r ? r.status() : 0; };
	const titles = () => p.$$eval( 'ul.products li.product .woocommerce-loop-product__title', ( a ) => a.map( ( x ) => x.textContent.trim() ) );
	const vendorsOnPage = () => p.$$eval( 'ul.products li.product', ( a ) => a.map( ( li ) => ( ( li.querySelector( '.nkzmp-shop-vendor' ) || {} ).textContent || '' ).replace( /^\s*od\s*/i, '' ).trim() ) );
	// Stránka 2 přes HTTP: bez přesměrování zpět a s jinými produkty než 1.
	const httpPage2 = async ( name, url1, url2, itemRe ) => {
		const r1 = await ctx.request.get( fresh( url1 ) );
		const r2 = await ctx.request.get( fresh( url2 ), { maxRedirects: 0 } );
		const t1 = [ ...( await r1.text() ).matchAll( itemRe ) ].map( ( m ) => m[ 1 ] );
		const t2 = r2.status() === 200 ? [ ...( await r2.text() ).matchAll( itemRe ) ].map( ( m ) => m[ 1 ] ) : [];
		const overlap = t2.filter( ( t ) => t1.includes( t ) ).length;
		ok( r2.status() === 200 && t2.length > 0 && overlap < t2.length, name, `HTTP ${ r2.status() }${ r2.headers().location ? ' → ' + r2.headers().location : '' }, str.1 ${ t1.length } / str.2 ${ t2.length } položek, společných ${ overlap }` );
	};

	// --- Verze a obchod
	let st = await go( '/obchod/', 2500 );
	const ver = await p.evaluate( () => [ ...new Set( [ ...document.querySelectorAll( '[src*="nkzv="],[href*="nkzv="]' ) ].map( ( e ) => ( e.src || e.href ).match( /nkzv=([\d.]+)/ )[ 1 ] ) ) ] );
	ok( ! EXPECT || ver.includes( EXPECT ), 'Verze na webu', ver.join( ',' ) + ( EXPECT ? ` (očekáváno ${ EXPECT })` : '' ) );
	const t1 = await titles();
	ok( st === 200 && t1.length >= 8, 'Obchod se načte', `${ t1.length } produktů` );
	ok( ( await p.$$eval( 'ul.products .nkzmp-fav', ( a ) => a.length ) ) >= t1.length, 'Srdíčka na kartách' );
	const sort = await p.$eval( 'select.orderby', ( s ) => s.value ).catch( () => '' );
	ok( sort === 'mix' || sort === 'date', 'Výchozí řazení', sort );
	const v1 = await vendorsOnPage();
	let runs = 0; for ( let i = 1; i < v1.length; i++ ) { if ( v1[ i ] && v1[ i ] === v1[ i - 1 ] ) { runs++; } }
	ok( sort !== 'mix' || runs === 0, 'Mix značek – stejná značka za sebou', `${ runs }×, ${ new Set( v1 ).size } značek na 1. stránce` );

	// --- Stránkování obchodu (AJAX klik)
	const l2 = await p.$( 'a.page-numbers:text-is("2")' );
	if ( l2 ) {
		await l2.click(); await p.waitForTimeout( 4500 );
		const t2 = await titles();
		ok( /\/page\/2\//.test( p.url() ) && t2.length > 0 && t2.filter( ( t ) => t1.includes( t ) ).length === 0, 'Obchod – 2. stránka (klik)', p.url().replace( B, '' ) );
	} else { ok( false, 'Obchod – odkaz na 2. stránku' ); }

	// --- Kategorie (první s víc stránkami)
	await go( '/obchod/', 1200 );
	const cats = await p.$$eval( '.nkzmp-catpills li:not(.nkzmp-catpills__gift) a', ( a ) => a.map( ( x ) => x.href ) );
	let catDone = false;
	for ( const c of cats ) {
		const html = await ( await ctx.request.get( fresh( c ) ) ).text();
		if ( /class="page-numbers"[^>]*>2</.test( html ) || />2<\/a>/.test( html ) && /page-numbers/.test( html ) ) {
			const base = c.replace( /\/$/, '' );
			await httpPage2( 'Kategorie – 2. stránka (' + c.replace( B, '' ) + ')', c, base + '/page/2/', /woocommerce-loop-product__title">([^<]*)/g );
			catDone = true; break;
		}
	}
	if ( ! catDone ) { ok( true, 'Kategorie – žádná nemá 2. stránku' ); }

	// --- Hledání (klik na 2. stránku musí zůstat u hledaného slova)
	await go( '/?s=%C5%A1perky&post_type=product', 2500 );
	const s2link = await p.$( 'a.page-numbers:text-is("2")' );
	if ( s2link ) {
		await s2link.click(); await p.waitForTimeout( 4500 );
		const got = await titles();
		const ref = [ ...( await ( await ctx.request.get( fresh( B + '/page/2/?s=%C5%A1perky&post_type=product' ) ) ).text() ).matchAll( /woocommerce-loop-product__title">([^<]*)/g ) ].map( ( m ) => m[ 1 ].trim() );
		const match = ref.filter( ( t ) => got.includes( t ) ).length;
		ok( got.length > 0 && match >= ref.length - 1, 'Hledání „šperky“ – 2. stránka', `${ match }/${ ref.length }, ${ p.url().replace( B, '' ) }` );
	} else { ok( true, 'Hledání – jen 1 stránka' ); }

	// --- Řazení Nejoblíbenější
	await go( '/obchod/?orderby=favorites', 2000 );
	const favs = await p.$$eval( 'ul.products .nkzmp-fav', ( a ) => a.map( ( x ) => parseInt( ( x.querySelector( '[data-nkzmp-fav-n]' ) || {} ).textContent || '0', 10 ) || 0 ) );
	ok( favs.every( ( v, i ) => i === 0 || favs[ i - 1 ] >= v ), 'Řazení Nejoblíbenější', favs.slice( 0, 8 ).join( ',' ) );

	// --- Filtr značky
	await go( '/obchod/', 2000 );
	if ( await p.$( '[data-nkzmp-vendorwrap] input' ) ) {
		await p.evaluate( () => { const i = document.querySelector( '[data-nkzmp-vendorwrap] input' ); i.checked = true; i.dispatchEvent( new Event( 'change', { bubbles: true } ) ); } );
		await p.waitForTimeout( 5000 );
		const txt = await p.$eval( '[data-nkzmp-done]', ( e ) => e.textContent.trim() ).catch( () => '' );
		ok( /\d/.test( txt ) && ! /Počítám/.test( txt ), 'Filtr značky přepočítá počet', txt );
	}

	// --- Profil značky: srdíčka + stránkování (značka s nejvíc produkty)
	const vendorLinks = [ ...new Set( ( await ( await ctx.request.get( fresh( B + '/vendors/' ) ) ).text() ).match( new RegExp( B.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + '/vendor/[a-z0-9-]+', 'g' ) ) || [] ) ];
	let biggest = null, most = 0;
	for ( const v of vendorLinks.slice( 0, 60 ) ) {
		const h = await ( await ctx.request.get( fresh( v + '/' ) ) ).text();
		const n = ( h.match( /class="nkzmp-vendor-product"/g ) || [] ).length;
		const paged = /nkzmp-pagination/.test( h );
		if ( paged ) { biggest = v; break; }
		if ( n > most ) { most = n; biggest = v; }
	}
	if ( biggest ) {
		await p.goto( fresh( biggest + '/' ), { waitUntil: 'domcontentloaded' } ); await p.waitForTimeout( 1500 );
		const wraps = await p.$$eval( '.nkzmp-vendor-product-wrap', ( a ) => a.length );
		const hearts = await p.$$eval( '.nkzmp-vendor-product-wrap .nkzmp-fav', ( a ) => a.filter( ( x ) => x.offsetWidth > 0 ).length );
		ok( wraps > 0 && hearts === wraps, 'Profil značky – srdíčka', `${ hearts }/${ wraps } (${ biggest.replace( B, '' ) })` );
		if ( await p.$( '.nkzmp-pagination a' ) ) {
			await httpPage2( 'Profil značky – 2. stránka', biggest + '/', biggest + '/page/2/', /class="nkzmp-vendor-product" href="([^"]+)"/g );
		} else { ok( true, 'Profil značky – žádná značka nemá 2. stránku', biggest.replace( B, '' ) ); }
	}

	// --- Seznam značek (stránka 2, pokud existuje)
	const vh = await ( await ctx.request.get( fresh( B + '/vendors/' ) ) ).text();
	if ( /\/vendors\/page\/2/.test( vh ) ) {
		await httpPage2( 'Seznam značek – 2. stránka', B + '/vendors/', B + '/vendors/page/2/', /\/vendor\/([a-z0-9-]+)/g );
	}

	// --- Detail produktu
	const prods = [ ...new Set( ( await ( await ctx.request.get( fresh( B + '/obchod/' ) ) ).text() ).match( /https:\/\/[^"]+\/produkt\/[^"]+/g ) || [] ) ].slice( 0, 8 );
	// Vyprodané a elektronické zboží (poukaz, vstupenka) lhůtu nemá mít.
	let withDel = 0, shippable = 0;
	for ( const u of prods ) { await p.goto( u, { waitUntil: 'domcontentloaded' } ); await p.waitForTimeout( 700 ); const d = await p.evaluate( () => ( { del: !! document.querySelector( '.summary .nkzmp-delivery' ), out: !! document.querySelector( 'div.product.outofstock' ), el: /poukaz|vstupenk/.test( location.pathname ) || !! document.querySelector( '.nkzmp-tickets' ) } ) ); if ( d.out || d.el ) { continue; } shippable++; if ( d.del ) { withDel++; } }
	ok( shippable > 0 && withDel === shippable, 'Detail produktu – lhůta odeslání', `${ withDel }/${ shippable } produktů, které se posílají` );

	// --- Stránky (adresu výpisu článků si správce může změnit – vzít ji z homepage)
	const blogUrl = ( ( await ( await ctx.request.get( fresh( B + '/marketplace/' ) ) ).text() ).match( /nkzmp-blog__all"><a href="([^"]+)"/ ) || [] )[ 1 ] || B + '/blog/';
	const BLOG = new URL( blogUrl ).pathname;
	for ( const [ path, name, sel ] of [ [ BLOG, 'Blog', '.nkzmp-blog' ], [ '/registrace/', 'Registrace', '.nkzmp-steps' ], [ '/oblibene/', 'Oblíbené', null ] ] ) {
		st = await go( path, 1000 );
		ok( st === 200 && ( ! sel || ( await p.$( sel ) ) ), name, 'HTTP ' + st );
	}

	if ( BLOG !== '/blog/' ) {
		const old = await ctx.request.get( fresh( B + '/blog/' ) );
		ok( old.status() === 200 && new URL( old.url() ).pathname === BLOG, 'Stará adresa /blog/ vede na výpis článků', old.url() );
	}

	// --- Blog: všechny fotky v poměru 3:2 (výpis i náhled článku)
	await go( BLOG, 1500 );
	const noPhoto = await p.$$eval( '.nkzmp-blog__card', ( a ) => a.filter( ( c ) => { const i = c.querySelector( '.nkzmp-blog__img img' ); return ! i || ! i.naturalWidth; } ).map( ( c ) => c.querySelector( '.nkzmp-blog__title' ).textContent.trim().slice( 0, 40 ) ) );
	ok( noPhoto.length === 0, 'Blog – každá karta má fotku', noPhoto.join( ' | ' ) );
	const blogRatios = await p.$$eval( '.nkzmp-blog__img img', ( a ) => a.map( ( i ) => { const r = i.getBoundingClientRect(); return r.height ? +( r.width / r.height ).toFixed( 2 ) : 0; } ) );
	const firstPost = await p.$eval( '.nkzmp-blog__title a', ( a ) => a.href ).catch( () => null );
	if ( firstPost ) {
		await p.goto( fresh( firstPost ), { waitUntil: 'load' } ); await p.waitForTimeout( 1000 );
		const head = await p.evaluate( () => ( { h1: [ ...document.querySelectorAll( 'h1' ) ].filter( ( h ) => h.offsetWidth > 0 ).length, byline: !! document.querySelector( '.nkzmp-post__byline' ), up: !! document.querySelector( '.nkzmp-post__up' ) } ) );
		ok( head.h1 === 1 && head.byline && head.up, 'Blog – hlavička článku (jeden nadpis, autor, zpět)', JSON.stringify( head ) );
		const cr = await p.$eval( '.nkzmp-post__cover img', ( i ) => { const r = i.getBoundingClientRect(); return +( r.width / r.height ).toFixed( 2 ); } ).catch( () => null );
		if ( cr ) { blogRatios.push( cr ); }
	}
	ok( blogRatios.every( ( r ) => Math.abs( r - 1.5 ) < 0.04 ), 'Blog – fotky v poměru 3:2', blogRatios.join( ', ' ) || 'bez fotek' );

	// --- Blog: odkazy v článcích (dřív „http://https://…" → chyba po kliknutí)
	{
		const posts = [ ...new Set( ( await ( await ctx.request.get( fresh( B + BLOG ) ) ).text() ).match( /https?:\/\/[^"]+\/blog\/[a-z0-9-]+\//g ) || [] ) ].slice( 0, 5 );
		const broken = [];
		for ( const post of posts ) {
			await p.goto( fresh( post ), { waitUntil: 'domcontentloaded' } );
			const hrefs = await p.$$eval( '.nkzmp-post__text a[href]', ( a ) => a.map( ( x ) => x.getAttribute( 'href' ) ) ).catch( () => [] );
			for ( const h of [ ...new Set( hrefs ) ] ) {
				if ( /^https?:\/\/+https?:\/\//i.test( h ) ) { broken.push( h ); continue; }
				if ( h.startsWith( B ) ) {
					const r = await ctx.request.get( h, { maxRedirects: 5 } ).catch( () => null );
					if ( ! r || r.status() >= 400 ) { broken.push( ( r ? r.status() : 'ERR' ) + ' ' + h ); }
				}
			}
		}
		ok( broken.length === 0, 'Blog – odkazy v článcích fungují', broken.length ? broken.slice( 0, 3 ).join( ' | ' ) : `${ posts.length } článků` );
	}

	// --- Měna, košík, pokladna SK (nic se neobjedná)
	await go( '/obchod/', 2000 );
	const eurBtn = [];
	for ( const e of await p.$$( '.nkzmp-cur button[data-cur="EUR"]' ) ) { if ( await e.isVisible() ) { eurBtn.push( e ); } }
	ok( eurBtn.length === 1, 'Přepínač Kč / € v hlavičce' );
	if ( eurBtn[ 0 ] ) {
		await eurBtn[ 0 ].click(); await p.waitForTimeout( 600 );
		const pe = await p.$$eval( 'ul.products .price', ( a ) => a.slice( 0, 2 ).map( ( x ) => x.textContent.replace( /\s+/g, ' ' ).trim() ) );
		ok( pe.every( ( x ) => /€/.test( x ) ), 'Ceny v €', pe.join( ' | ' ) );
	}
	// Produkty od dvou různých prodejců – balíčky po prodejcích se v košíku
	// ukazují jen při víc prodejcích.
	const cards = await p.$$eval( 'ul.products li.product', ( a ) => a.map( ( li ) => [ ( li.querySelector( 'a.woocommerce-LoopProduct-link' ) || {} ).href, ( ( li.querySelector( '.nkzmp-shop-vendor' ) || {} ).textContent || '' ).trim() ] ) );
	const usedVendors = new Set();
	for ( const [ u, vname ] of cards ) {
		if ( ! u || usedVendors.has( vname ) || usedVendors.size >= 2 ) { continue; }
		await p.goto( u, { waitUntil: 'domcontentloaded' } ); await p.waitForTimeout( 700 );
		const bt = await p.$( 'form.cart:not(.variations_form) button[type=submit]' );
		if ( bt ) { await bt.click(); await p.waitForTimeout( 2500 ); usedVendors.add( vname ); }
	}
	await go( '/kosik/', 2500 );
	const rows = await p.$$eval( '.nkzmp-group-sub__row', ( a ) => a.map( ( x ) => x.textContent.replace( /\s+/g, ' ' ).trim() ) );
	ok( rows.length > 0 && rows.every( ( r ) => /€/.test( r ) ), 'Košík – mezisoučet a poštovné v €', rows.join( ' | ' ) );
	ok( ! ( await p.$( '#coupon_code' ) ) && !! ( await p.$( '[data-nkzmp-voucher-apply]' ) ), 'Košík – jen pole dárkového poukazu' );
	await go( '/pokladna/', 3500 );
	if ( await p.$( '#billing_country' ) ) {
		const phoneReq = await p.$eval( '#billing_phone_field', ( e ) => e.classList.contains( 'validate-required' ) ).catch( () => false );
		ok( phoneReq, 'Pokladna – telefon povinný' );
		await p.selectOption( '#billing_country', 'SK' ); await p.dispatchEvent( '#billing_country', 'change' ); await p.waitForTimeout( 1200 );
		await p.fill( '#billing_address_1', 'Obchodná 1' ); await p.fill( '#billing_city', 'Bratislava' ); await p.fill( '#billing_postcode', '81106' );
		await p.evaluate( () => window.jQuery && jQuery( document.body ).trigger( 'update_checkout' ) ); await p.waitForTimeout( 5000 );
		const ship = await p.$$eval( '#shipping_method li', ( a ) => a.map( ( x ) => x.textContent.replace( /\s+/g, ' ' ).trim() ) );
		ok( ship.some( ( x ) => /Zásilkovna/.test( x ) ), 'Pokladna SK – Zásilkovna', ship.join( ' | ' ) );
		let opts = null;
		await p.exposeBinding( '__pk', ( s, o ) => { opts = o; } );
		await p.evaluate( () => { if ( window.Packeta ) { Packeta.Widget.pick = function ( k, cb, o ) { window.__pk( o ); }; } } );
		const pk = await p.$( '#nkzmp-packeta-pick' );
		if ( pk && await pk.isVisible() ) { await pk.click(); await p.waitForTimeout( 600 ); }
		ok( opts && opts.country === 'sk', 'Widget výdejen pro SK', JSON.stringify( opts ) );
	}
	await go( '/kosik/', 1500 );
	for ( const r of await p.$$( 'a.remove' ) ) { await r.click().catch( () => {} ); await p.waitForTimeout( 1800 ); }

	// --- Obchod nesmí při načítání poskočit (filtry dřív naskočily jako
	// sloupec vlevo a až skript je přeskládal do řady nahoře). Skript
	// filtrů zdržíme a porovnáme polohu prvního produktu před a po.
	{
		const sc = await browser.newContext( { ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } } );
		await sc.route( '**/shop-filters.js*', async ( r ) => { await new Promise( ( s ) => setTimeout( s, 3000 ) ); r.continue(); } );
		const sp = await sc.newPage();
		await sp.goto( fresh( B + '/obchod/' ), { waitUntil: 'commit', timeout: 60000 } );
		await sp.waitForSelector( 'ul.products li.product', { timeout: 30000 } ); await sp.waitForTimeout( 800 );
		const pos = () => sp.evaluate( () => { const r = document.querySelector( 'ul.products li.product' ).getBoundingClientRect(); return [ Math.round( r.left ), Math.round( r.top + scrollY ) ]; } );
		const before = await pos();
		await sp.waitForFunction( () => document.querySelector( '.nkzmp-bar-btn' ), { timeout: 20000 } ).catch( () => {} );
		await sp.waitForTimeout( 600 );
		const after = await pos();
		const shift = Math.abs( after[ 0 ] - before[ 0 ] ) + Math.abs( after[ 1 ] - before[ 1 ] );
		ok( shift <= 8, 'Obchod při načítání neposkočí', `posun prvního produktu ${ shift } px` );
		await sc.close();
	}

	// --- Mobil
	const m = await browser.newContext( { ...devices[ 'iPhone 13' ], ignoreHTTPSErrors: true } );
	const mp = await m.newPage();
	for ( const path of [ '/obchod/', '/marketplace/' ] ) {
		await mp.goto( fresh( B + path ), { waitUntil: 'load', timeout: 60000 } ); await mp.waitForTimeout( 2000 );
		const r = await mp.evaluate( () => ( { over: document.documentElement.scrollWidth > innerWidth, sw: [ ...document.querySelectorAll( '.nkzmp-cur' ) ].filter( ( x ) => x.offsetWidth > 0 ).length } ) );
		ok( ! r.over && r.sw === 1, 'Mobil ' + path + ' – nepřetéká, přepínač vidět', JSON.stringify( r ) );
	}
	// Rozbalovací košík na mobilu se musí vejít na obrazovku (dřív vyjížděl vlevo).
	{
		await mp.goto( fresh( B + '/obchod/' ), { waitUntil: 'load', timeout: 60000 } ); await mp.waitForTimeout( 1200 );
		// Produkt bez variant (ty jdou přidat jedním klikem).
		const prodLinks = await mp.$$eval( 'ul.products li.product a.woocommerce-LoopProduct-link', ( as ) => as.slice( 0, 8 ).map( ( a ) => a.href ) ).catch( () => [] );
		let add = null;
		for ( const u of prodLinks ) {
			await mp.goto( fresh( u ), { waitUntil: 'load' } ); await mp.waitForTimeout( 1000 );
			add = await mp.$( 'form.cart:not(.variations_form) button[type=submit]' );
			if ( add ) { break; }
		}
		ok( !! add, 'Mobil – produkt bez variant pro test košíku', add ? '' : 'žádný z prvních 8 produktů' );
		{
			await mp.evaluate( () => document.querySelectorAll( '#cmplz-cookiebanner-container,.cmplz-cookiebanner' ).forEach( ( e ) => e.remove() ) );
			if ( add ) {
				await add.click( { timeout: 8000 } ).catch( () => {} ); await mp.waitForTimeout( 3000 );
				const mc = await mp.evaluate( () => { const e = document.querySelector( '.elementor-menu-cart__main' ); if ( ! e || ! document.querySelector( '.elementor-menu-cart--shown' ) ) { return null; } const r = e.getBoundingClientRect(); return { left: Math.round( r.left ), right: Math.round( r.right ), vw: document.documentElement.clientWidth }; } );
				ok( ! mc || ( mc.left >= 0 && mc.right <= mc.vw ), 'Mobil – rozbalovací košík se vejde na obrazovku', mc ? JSON.stringify( mc ) : 'košík se po přidání neotevřel' );
				await mp.goto( fresh( B + '/kosik/' ), { waitUntil: 'domcontentloaded' } );
				await mp.evaluate( () => document.querySelectorAll( '#cmplz-cookiebanner-container,.cmplz-cookiebanner' ).forEach( ( e ) => e.remove() ) );
				for ( const r of await mp.$$( 'a.remove' ) ) { await r.click( { timeout: 5000 } ).catch( () => {} ); await mp.waitForTimeout( 1500 ); }
			}
		}
	}
	// Nový vzhled (1.10.13): nadpisy, jedno hledání, řádek o skladu, menu na mobilu.
	{
		const one = async ( u ) => { await mp.goto( fresh( B + u ), { waitUntil: 'load', timeout: 60000 } ); await mp.waitForTimeout( 900 ); };
		await one( '/obchod/' );
		const sh = await mp.evaluate( () => ( { hledani: [ ...document.querySelectorAll( '.nkzmp-discover__search,.nkzmp-filters__group--search' ) ].filter( ( e ) => e.offsetWidth > 0 ).length, vHlavicce: !! document.querySelector( '.woocommerce-products-header .nkzmp-discover__search' ), stitky: Math.max( 0, ...[ ...document.querySelectorAll( 'ul.products .nkzmp-card-badges' ) ].map( ( e ) => e.children.length ) ) } ) );
		ok( sh.hledani === 1 && sh.vHlavicce && sh.stitky <= 1, 'Nový vzhled – obchod: jedno hledání u nadpisu, nejvýš jeden štítek', JSON.stringify( sh ) );
		await one( '/produkt/cerne-opium-sojova-svicka/' );
		const pr = await mp.evaluate( () => ( { sklad: document.querySelector( '.summary .nkzmp-delivery' )?.textContent || '', stitek: !! document.querySelector( '.summary > p.stock.in-stock' ), popis: !! document.querySelector( '.summary .nkzmp-rd-desc' ), tvurce: !! document.querySelector( '.summary .nkzmp-rd-by' ) } ) );
		ok( ! pr.stitek && pr.popis && pr.tvurce, 'Nový vzhled – produkt: jeden řádek o skladu, popis u fotky', JSON.stringify( pr ) );
		await one( '/?add-to-cart=4107' ); await one( '/kosik/' );
		const ca = await mp.evaluate( () => { const r = [ ...document.querySelectorAll( '.elementor-element.e-n-menu-mobile' ) ].map( ( e ) => e.getBoundingClientRect() ).filter( ( x ) => x.width > 0 ).pop(); return { h1: [ ...document.querySelectorAll( 'h1' ) ].filter( ( e ) => e.offsetWidth > 0 ).map( ( e ) => e.textContent.trim() ), menuRight: r ? Math.round( r.right ) : 0, vw: document.documentElement.clientWidth }; } );
		ok( ca.h1.length === 1 && ca.h1[ 0 ] === 'Košík', 'Nový vzhled – košík má jeden nadpis', JSON.stringify( ca.h1 ) );
		ok( ca.menuRight <= ca.vw, 'Mobil – ikona menu se vejde i s plným košíkem', JSON.stringify( ca ) );
		await one( '/pokladna/' );
		const ch = await mp.evaluate( () => [ ...document.querySelectorAll( 'h1' ) ].filter( ( e ) => e.offsetWidth > 0 ).map( ( e ) => e.textContent.trim() ) );
		ok( ch.length === 1 && ch[ 0 ] === 'Pokladna', 'Nový vzhled – pokladna má jeden nadpis', JSON.stringify( ch ) );
		await one( '/kosik/' ); const rm = await mp.$( 'a.remove' ); if ( rm ) { await mp.goto( await rm.evaluate( ( x ) => x.href ) ); }
	}
	await m.close();

	ok( jsErrors.length === 0, 'Chyby JavaScriptu', jsErrors.slice( 0, 3 ).join( ' || ' ) );
	await browser.close();

	const failed = results.filter( ( r ) => ! r.pass );
	for ( const r of results ) { console.log( ( r.pass ? 'OK   ' : 'FAIL ' ) + r.name + ( r.detail ? ' — ' + r.detail : '' ) ); }
	console.log( `\n${ results.length - failed.length }/${ results.length } v pořádku` + ( failed.length ? `, ${ failed.length } selhalo` : '' ) );
	process.exit( failed.length ? 1 : 0 );
} )().catch( ( e ) => { console.error( e ); process.exit( 2 ); } );
