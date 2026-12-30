<?php
/**
 * Currency – ceny v eurech (zobrazení) a ceny slovenských značek v eurech.
 *
 * 1) Přepínač Kč / € pro zákazníky. Obchod dál počítá a platí v Kč – eura
 *    jsou jen zobrazení podle denního kurzu ČNB. Přepočet dělá prohlížeč
 *    (každá částka nese data-nkzmp-czk), takže funguje i s cache stránek,
 *    filtry obchodu a košíkem načítaným AJAXem. Volba se pamatuje v cookie,
 *    slovensky nastavený prohlížeč dostane eura sám.
 *    V pokladně zákazník vidí, kolik zaplatí v Kč.
 *
 * 2) Prodejci ze Slovenska (země Stripe účtu SK, jde přebít u prodejce
 *    v administraci) zadávají ceny v eurech. Eurová cena se uloží k produktu
 *    (meta _nkzmp_price_eur / _nkzmp_sale_price_eur) a cena v Kč se z ní
 *    přepočítá – při uložení i každý den po novém kurzu. Zákazník v eurech
 *    pak vidí přesně cenu, kterou prodejce zadal.
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class Currency {

	public const RATE_OPTION     = 'nkzmp_cnb_eur';
	public const CRON            = 'nkzmp_cnb_rate_refresh';
	public const COOKIE          = 'nkzmp_cur';
	public const PRICE_EUR       = '_nkzmp_price_eur';
	public const SALE_EUR        = '_nkzmp_sale_price_eur';
	public const VENDOR_CURRENCY = '_nkzmp_price_currency'; // EUR|CZK – přebití u prodejce
	private const CNB_URL        = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt';
	private const FALLBACK_RATE  = 25.0;

	private static ?Currency $instance = null;
	private bool $printed = false;

	public static function instance(): Currency {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( self::CRON, [ self::class, 'refresh' ] );
		add_action( 'init', [ $this, 'schedule' ] );
		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'wc_price', [ $this, 'tag_price' ], 20, 4 );
		add_shortcode( 'nkzmp_currency', [ $this, 'switcher' ] );
		add_action( 'woocommerce_review_order_before_payment', [ $this, 'pay_note' ] );
		add_action( 'woocommerce_before_cart_totals', [ $this, 'pay_note' ] );
		// Styl a volba měny hned v <head>: přepínač i ceny se vykreslí rovnou
		// správně. Dřív přišel styl i zvýraznění až z patičky a přepínač při
		// přechodu mezi stránkami blikal (a ceny v € se ukázaly nejdřív v Kč).
		add_action( 'wp_head', [ $this, 'head' ], 1 );
		add_action( 'wp_footer', [ $this, 'script' ], 30 );
	}

	/* ============================================================ kurz */

	public static function enabled(): bool {
		return class_exists( Settings::class ) && ( Settings::get()['eur_switch'] ?? 'yes' ) === 'yes';
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			// ČNB vyhlašuje kurz po 14:30 – stahujeme v 15:00 našeho času.
			$ts = strtotime( 'today 15:00 ' . wp_timezone_string() );
			wp_schedule_event( $ts && $ts > time() ? $ts : $ts + DAY_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/** Kč za 1 € (ruční kurz z nastavení, jinak ČNB, jinak poslední známý). */
	public static function rate(): float {
		$manual = class_exists( Settings::class ) ? (string) ( Settings::get()['eur_rate'] ?? '' ) : '';
		$manual = (float) str_replace( ',', '.', $manual );
		if ( $manual > 0 ) {
			return $manual;
		}
		$saved = get_option( self::RATE_OPTION );
		if ( is_array( $saved ) && (float) ( $saved['rate'] ?? 0 ) > 0 ) {
			// Kurz starší než 2 dny → zkusit stáhnout (max. 1× za hodinu).
			if ( time() - (int) ( $saved['fetched'] ?? 0 ) > 2 * DAY_IN_SECONDS && ! get_transient( 'nkzmp_cnb_try' ) ) {
				set_transient( 'nkzmp_cnb_try', 1, HOUR_IN_SECONDS );
				self::refresh();
				$saved = get_option( self::RATE_OPTION );
			}
			return (float) $saved['rate'];
		}
		if ( ! get_transient( 'nkzmp_cnb_try' ) ) {
			set_transient( 'nkzmp_cnb_try', 1, HOUR_IN_SECONDS );
			$r = self::refresh();
			if ( $r > 0 ) {
				return $r;
			}
		}
		return self::FALLBACK_RATE;
	}

	/** Datum kurzu ČNB (např. „4. 12. 2026"), nebo ''. */
	public static function rate_date(): string {
		$saved = get_option( self::RATE_OPTION );
		return is_array( $saved ) ? (string) ( $saved['date'] ?? '' ) : '';
	}

	/**
	 * Stáhne kurz EUR z ČNB. Když se změnil, přepočítá ceny v Kč u produktů
	 * zadaných v eurech. Vrací kurz, nebo 0 při chybě.
	 */
	public static function refresh(): float {
		$res = wp_remote_get( self::CNB_URL, [ 'timeout' => 10 ] );
		if ( is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) !== 200 ) {
			return 0.0;
		}
		$parsed = self::parse_cnb( (string) wp_remote_retrieve_body( $res ) );
		if ( ! $parsed ) {
			return 0.0;
		}
		$old = get_option( self::RATE_OPTION );
		update_option( self::RATE_OPTION, [ 'rate' => $parsed['rate'], 'date' => $parsed['date'], 'fetched' => time() ], false );
		if ( ! is_array( $old ) || abs( (float) ( $old['rate'] ?? 0 ) - $parsed['rate'] ) > 0.0001 ) {
			self::reprice_all();
		}
		return $parsed['rate'];
	}

	/**
	 * Formát ČNB: první řádek „04.12.2026 #235", pak „země|měna|množství|kód|kurz".
	 *
	 * @return array{rate:float,date:string}|null
	 */
	public static function parse_cnb( string $txt ): ?array {
		$lines = preg_split( '/\R/', trim( $txt ) );
		if ( ! $lines ) {
			return null;
		}
		$date = '';
		if ( preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})/', (string) $lines[0], $m ) ) {
			$date = (int) $m[1] . '. ' . (int) $m[2] . '. ' . $m[3];
		}
		foreach ( $lines as $line ) {
			$p = explode( '|', (string) $line );
			if ( count( $p ) >= 5 && strtoupper( trim( $p[3] ) ) === 'EUR' ) {
				$amount = max( 1, (int) $p[2] );
				$rate   = (float) str_replace( ',', '.', trim( $p[4] ) ) / $amount;
				return $rate > 0 ? [ 'rate' => $rate, 'date' => $date ] : null;
			}
		}
		return null;
	}

	/** € → Kč (2 desetinná místa; zobrazení v Kč zaokrouhlí WooCommerce). */
	public static function to_czk( float $eur ): float {
		return round( $eur * self::rate(), 2 );
	}

	/** Kč → € (pro předvyplnění formuláře u starších produktů). */
	public static function to_eur( float $czk ): float {
		return round( $czk / self::rate(), 2 );
	}

	/* ============================================================ prodejci */

	/** Měna, ve které prodejce zadává ceny: EUR|CZK. */
	public static function vendor_currency( int $vendor_id ): string {
		if ( $vendor_id <= 0 ) {
			return 'CZK';
		}
		$forced = strtoupper( (string) get_post_meta( $vendor_id, self::VENDOR_CURRENCY, true ) );
		if ( $forced === 'EUR' || $forced === 'CZK' ) {
			$cur = $forced;
		} else {
			$cur = strtoupper( (string) get_post_meta( $vendor_id, '_nkv_stripe_country', true ) ) === 'SK' ? 'EUR' : 'CZK';
		}
		return (string) apply_filters( 'nkzmp/v1/storefront/vendor_price_currency', $cur, $vendor_id );
	}

	/**
	 * Uloží eurovou cenu k produktu / variantě a nastaví z ní cenu v Kč.
	 * Volá se před $product->save(). Prázdná akční cena = bez akce.
	 */
	public static function apply_eur( \WC_Product $product, string $regular_eur, string $sale_eur ): void {
		$reg  = is_numeric( $regular_eur ) ? max( 0.0, (float) $regular_eur ) : null;
		$sale = is_numeric( $sale_eur ) && $sale_eur !== '' ? max( 0.0, (float) $sale_eur ) : null;
		if ( $reg === null ) {
			return;
		}
		$product->update_meta_data( self::PRICE_EUR, (string) $reg );
		$product->set_regular_price( (string) self::to_czk( $reg ) );
		if ( $sale !== null ) {
			$product->update_meta_data( self::SALE_EUR, (string) $sale );
			$product->set_sale_price( (string) self::to_czk( $sale ) );
		} else {
			$product->delete_meta_data( self::SALE_EUR );
			$product->set_sale_price( '' );
		}
	}

	/** Eurová cena produktu pro formulář (uložená, jinak přepočet z Kč). */
	public static function eur_of( \WC_Product $product, bool $sale = false ): string {
		$stored = (string) $product->get_meta( $sale ? self::SALE_EUR : self::PRICE_EUR );
		if ( $stored !== '' ) {
			return $stored;
		}
		$czk = $sale ? $product->get_sale_price() : $product->get_regular_price();
		return $czk === '' ? '' : (string) self::to_eur( (float) $czk );
	}

	/** Po změně kurzu: přepočítat Kč u všech produktů a variant zadaných v eurech. */
	public static function reprice_all(): int {
		$ids = get_posts( [
			'post_type'      => [ 'product', 'product_variation' ],
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'meta_key'       => self::PRICE_EUR, // phpcs:ignore WordPress.DB.SlowDBQuery
		] );
		$parents = [];
		$n       = 0;
		foreach ( $ids as $id ) {
			$p = wc_get_product( (int) $id );
			if ( ! $p ) {
				continue;
			}
			self::apply_eur( $p, (string) $p->get_meta( self::PRICE_EUR ), (string) $p->get_meta( self::SALE_EUR ) );
			$p->save();
			++$n;
			if ( $p->is_type( 'variation' ) ) {
				$parents[ $p->get_parent_id() ] = true;
			}
		}
		foreach ( array_keys( $parents ) as $pid ) {
			\WC_Product_Variable::sync( (int) $pid );
		}
		return $n;
	}

	/* ============================================================ web */

	/**
	 * Každá částka na webu dostane svou hodnotu v Kč – prohlížeč ji pak
	 * přepíše na eura.
	 *
	 * @param string $html
	 * @param mixed  $price
	 * @param array  $args
	 * @param mixed  $unformatted
	 */
	public function tag_price( $html, $price, $args = [], $unformatted = null ): string {
		$html = (string) $html;
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $html;
		}
		$cur = is_array( $args ) && ! empty( $args['currency'] ) ? (string) $args['currency'] : get_woocommerce_currency();
		if ( strtoupper( $cur ) !== 'CZK' ) {
			return $html;
		}
		$value = is_numeric( $unformatted ) ? (float) $unformatted : (float) $price;
		return preg_replace(
			'/class="woocommerce-Price-amount amount"/',
			'class="woocommerce-Price-amount amount" data-nkzmp-czk="' . esc_attr( (string) round( $value, 2 ) ) . '"',
			$html,
			1
		) ?? $html;
	}

	/** [nkzmp_currency] – přepínač Kč / € (do hlavičky webu). */
	public function switcher(): string {
		return '<span class="nkzmp-cur" data-nkzmp-cur role="group" aria-label="' . esc_attr__( 'Měna', 'nkz-mp-storefront' ) . '">'
			. '<button type="button" data-cur="CZK">Kč</button><button type="button" data-cur="EUR">€</button></span>';
	}

	/** V košíku a pokladně: platí se v Kč (vidět jen při eurech). */
	public function pay_note(): void {
		$total = function_exists( 'WC' ) && WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0;
		printf(
			'<p class="nkzmp-cur-note" data-nkzmp-cur-note hidden>%s</p>',
			wp_kses_post( sprintf(
				/* translators: 1: částka v Kč, 2: kurz */
				__( 'Ceny v eurech jsou orientační. Platba proběhne v Kč: <strong>%1$s</strong> (kurz ČNB 1 € = %2$s Kč).', 'nkz-mp-storefront' ),
				wp_strip_all_tags( wc_price( $total ) ),
				number_format( self::rate(), 3, ',', ' ' )
			) )
		);
	}

	/** Hned v <head>: styl přepínače a zvolená měna (cookie / slovenský prohlížeč). */
	public function head(): void {
		if ( is_admin() ) {
			return;
		}
		?>
		<style>
		/* Pevné rozměry – v hlavičce Elementoru by se jinak přepínač zvětšil
		   podle písma hlavičky a přetékal přes sousední tlačítka. */
		html body .nkzmp-cur{display:inline-flex!important;flex:0 0 auto;align-items:center;box-sizing:border-box;width:auto!important;height:22px;margin:0 4px;padding:1.5px!important;gap:0;border:1.5px solid #0060FF;border-radius:999px;background:#fff;vertical-align:middle;white-space:nowrap;font-size:12px!important;line-height:1!important;letter-spacing:0}
		html body .nkzmp-cur button,html body .nkzmp-cur button:hover,html body .nkzmp-cur button:focus{all:unset;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;width:26px;min-width:26px;height:16px;padding:0;text-align:center;border-radius:999px;cursor:pointer;font-family:inherit;font-size:11px!important;font-weight:600;line-height:1!important;color:#0060FF!important;-webkit-text-fill-color:currentColor}
		html body .nkzmp-cur button.is-on,
		html:not([data-nkzmp-currency]) body .nkzmp-cur button[data-cur="CZK"],
		html[data-nkzmp-currency="CZK"] body .nkzmp-cur button[data-cur="CZK"],
		html[data-nkzmp-currency="EUR"] body .nkzmp-cur button[data-cur="EUR"]{background:#0060FF!important;color:#fff!important}
		/* Ceny v € schované, dokud je skript nepřepočítá (bez probliknutí Kč). */
		html.nkzmp-cur-wait [data-nkzmp-czk]{visibility:hidden}
		html body .nkzmp-cur button:focus-visible{outline:2px solid #0060FF;outline-offset:1px}
		.elementor-widget-shortcode:has(.nkzmp-cur){width:auto;flex:0 0 auto}
		.nkzmp-cur-note{margin:10px 0;padding:10px 14px;border-radius:10px;background:#eef4ff;font-size:14px;line-height:1.45}
		.nkzmp-cur-note[hidden]{display:none}
		</style>
		<script>
		(function () {
			var d = document.documentElement, m = document.cookie.match( /(?:^|; )<?php echo esc_js( self::COOKIE ); ?>=([^;]*)/ ), cur = m ? m[1] : '';
			if ( cur !== 'EUR' && cur !== 'CZK' ) {
				var l = ( navigator.languages || [ navigator.language || '' ] ).join( ',' ).toLowerCase();
				cur = /(^|,)sk/.test( l ) ? 'EUR' : 'CZK';
				document.cookie = '<?php echo esc_js( self::COOKIE ); ?>=' + cur + ';path=/;max-age=31536000;samesite=lax';
			}
			d.setAttribute( 'data-nkzmp-currency', cur );
			if ( cur === 'EUR' ) {
				d.classList.add( 'nkzmp-cur-wait' );
				setTimeout( function () { d.classList.remove( 'nkzmp-cur-wait' ); }, 3000 ); // pojistka
			}
		})();
		</script>
		<?php
	}

	public function script(): void {
		if ( $this->printed || is_admin() ) {
			return;
		}
		$this->printed = true;
		$cfg = [
			'rate'   => self::rate(),
			'cookie' => self::COOKIE,
			'shop'   => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '',
		];
		?>
		<script>
		(function () {
			var C = <?php echo wp_json_encode( $cfg ); ?>;
			function getCookie() { var m = document.cookie.match( new RegExp( '(?:^|; )' + C.cookie + '=([^;]*)' ) ); return m ? m[1] : ''; }
			var cur = document.documentElement.getAttribute( 'data-nkzmp-currency' ) || getCookie();
			if ( cur !== 'EUR' && cur !== 'CZK' ) {
				var langs = ( navigator.languages || [ navigator.language || '' ] ).join( ',' ).toLowerCase();
				cur = /(^|,)sk/.test( langs ) ? 'EUR' : 'CZK';
			}
			var fmt = window.Intl ? new Intl.NumberFormat( 'sk-SK', { style: 'currency', currency: 'EUR' } ) : null;
			function eur( czk ) { var v = czk / C.rate; return fmt ? fmt.format( v ) : v.toFixed( 2 ).replace( '.', ',' ) + ' €'; }
			function apply( root ) {
				( root || document ).querySelectorAll( '[data-nkzmp-czk]' ).forEach( function ( el ) {
					var bdi = el.querySelector( 'bdi' ) || el;
					if ( el.dataset.nkzmpOrig === undefined ) { el.dataset.nkzmpOrig = bdi.innerHTML; }
					if ( cur === 'EUR' ) {
						var t = eur( parseFloat( el.getAttribute( 'data-nkzmp-czk' ) ) || 0 );
						if ( bdi.textContent !== t ) { bdi.textContent = t; }
					} else if ( bdi.innerHTML !== el.dataset.nkzmpOrig ) {
						bdi.innerHTML = el.dataset.nkzmpOrig;
					}
				} );
				document.querySelectorAll( '[data-nkzmp-cur] button' ).forEach( function ( b ) {
					b.classList.toggle( 'is-on', b.getAttribute( 'data-cur' ) === cur );
					b.setAttribute( 'aria-pressed', b.getAttribute( 'data-cur' ) === cur ? 'true' : 'false' );
				} );
				document.querySelectorAll( '[data-nkzmp-cur-note]' ).forEach( function ( n ) { n.hidden = cur !== 'EUR'; } );
				document.documentElement.setAttribute( 'data-nkzmp-currency', cur );
				document.documentElement.classList.remove( 'nkzmp-cur-wait' );
			}
			document.addEventListener( 'click', function ( e ) {
				var b = e.target.closest && e.target.closest( '[data-nkzmp-cur] button' );
				if ( ! b ) { return; }
				cur = b.getAttribute( 'data-cur' );
				document.cookie = C.cookie + '=' + cur + ';path=/;max-age=31536000;samesite=lax';
				apply();
			} );
			apply();
			// Obsah načtený později (filtry, košík, pokladna) – přepočítat.
			if ( window.MutationObserver ) {
				var t = null;
				new MutationObserver( function () { clearTimeout( t ); t = setTimeout( apply, 30 ); } )
					.observe( document.body, { childList: true, subtree: true } );
			}
		})();
		</script>
		<?php
	}
}
