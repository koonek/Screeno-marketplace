<?php
/**
 * Frontend CSS pro storefront + WC stránky (single product, košík, pokladna,
 * thank-you). Tokeny se inlinují přes `nkzmp/v1/storefront/tokens` filter,
 * aby Screeno mohlo přebít branding bez editace kódu / CSS.
 *
 * Vypnutí WC stylingu: add_filter( 'nkzmp/v1/storefront/style_wc', '__return_false' );
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class Assets {

	private static ?Assets $instance = null;

	public static function instance(): Assets {
		return self::$instance ??= new self();
	}

	public function init(): void {
		// Priorita 999: naše styly (a hlavně @font-face) musí jít až ZA Elementor.
		// Když dvě @font-face pravidla popisují stejnou rodinu, platí to pozdější
		// – jen tak dokážeme přebít Elementorův variabilní Fabio XM.
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 999 );
		// Rozbalovací košík v hlavičce (Elementor) na mobilu vyjížděl levou
		// částí mimo obrazovku – ukotvíme ho k okrajům, pod ikonu košíku.
		add_action( 'wp_head', [ $this, 'mini_cart_mobile_css' ], 20 );
		add_action( 'wp_footer', [ $this, 'mini_cart_mobile_js' ], 20 );
	}

	public function mini_cart_mobile_css(): void {
		if ( is_admin() ) {
			return;
		}
		// Rozbalovací košík (všechny šířky): údaje o položce pod sebou místo
		// dvou úzkých sloupců, název se zalamuje; podmínky poukazu jen
		// v košíku a pokladně (v rozbalovacím košíku jen překážely).
		echo '<style id="nkzmp-minicart">'
			. 'html body .elementor-menu-cart__main .elementor-menu-cart__product-name{white-space:normal!important;overflow:visible!important;overflow-wrap:anywhere;min-width:0}'
			. 'html body .elementor-menu-cart__main .elementor-menu-cart__product-name a{white-space:normal!important;overflow:visible!important;text-overflow:clip!important}'
			. 'html body .elementor-menu-cart__main dl.variation{display:block!important;margin:4px 0 0!important;font-size:13px;line-height:1.4}'
			. 'html body .elementor-menu-cart__main dl.variation dt,html body .elementor-menu-cart__main dl.variation dd{display:inline!important;float:none!important;width:auto!important;margin:0!important;padding:0!important}'
			. 'html body .elementor-menu-cart__main dl.variation dd p{display:inline;margin:0}'
			. 'html body .elementor-menu-cart__main dl.variation dd::after{content:"";display:block}'
			. 'html body .elementor-menu-cart__main dl.variation .variation-Podmnkypoukazu{display:none!important}'
			. '</style>' . "\n";
		echo '<style id="nkzmp-minicart-mobile">@media (max-width:767px){'
			. 'html body .elementor-menu-cart__container{position:fixed!important;left:12px!important;right:12px!important;top:var(--nkzmp-mc-top,90px)!important;width:auto!important;max-width:none!important;z-index:9999!important}'
			. 'html body .elementor-menu-cart__container .elementor-menu-cart__main{width:100%!important;max-width:100%!important;left:auto!important;right:auto!important;margin:0!important;box-sizing:border-box}'
			// Částka vedle ikony košíku odsouvala na telefonu ikonu menu za okraj
			// obrazovky. Počet kusů u ikony zůstává.
			. '}@media (max-width:480px){html body .elementor-menu-cart__toggle .elementor-button-text{display:none!important}'
			. '}</style>' . "\n";
	}

	public function mini_cart_mobile_js(): void {
		if ( is_admin() ) {
			return;
		}
		echo "<script>(function(){function s(){var t=document.querySelector('.elementor-menu-cart__toggle');if(!t)return;var b=t.getBoundingClientRect().bottom;document.documentElement.style.setProperty('--nkzmp-mc-top',Math.max(8,Math.round(b+8))+'px');}s();addEventListener('resize',s);addEventListener('scroll',s,{passive:true});document.addEventListener('click',function(e){if(e.target.closest&&e.target.closest('.elementor-menu-cart__toggle'))setTimeout(s,0);},true);if(window.jQuery){jQuery(document.body).on('added_to_cart wc_fragments_refreshed',s);}})();</script>\n";
	}

	public function enqueue(): void {
		$on_vendor = self::is_vendor_page();
		$on_wc     = function_exists( 'is_woocommerce' ) && (
			is_shop() || is_product_taxonomy()
			|| is_product() || is_cart() || is_checkout() || is_account_page()
			|| self::is_order_received()
			|| ( class_exists( Favorites::class ) && is_page( (int) get_option( Favorites::PAGE_FLAG, 0 ) ) )
			|| ( class_exists( GiftGuide::class ) && is_page( (int) get_option( GiftGuide::PAGE_FLAG, 0 ) ) )
		);

		if ( ! $on_vendor && ! $on_wc ) {
			// I mimo obchod potřebujeme opravený font – Elementor (a tím pádem
			// rozbitá diakritika) je na celém webu. Pošleme jen @font-face,
			// nic víc, ať ostatní stránky nezatěžujeme.
			self::ensure_font_faces();
			return;
		}

		self::ensure_storefront_css();
		if ( $on_wc && apply_filters( 'nkzmp/v1/storefront/style_wc', true ) ) {
			self::ensure_wc_css();
		}
	}

	/**
	 * Samostatné @font-face pro stránky mimo obchod (landing, blog, …).
	 * Bez nich by na nich Elementor dál kreslil rozbité háčky.
	 */
	public static function ensure_font_faces(): void {
		if ( wp_style_is( 'nkzmp-fontfix', 'enqueued' ) || wp_style_is( 'nkz-mp-storefront', 'enqueued' ) ) {
			return;
		}
		$css = self::font_faces_css();
		if ( $css === '' ) {
			return;
		}
		wp_register_style( 'nkzmp-fontfix', false, [], NKZMP_STOREFRONT_VERSION );
		wp_enqueue_style( 'nkzmp-fontfix' );
		wp_add_inline_style( 'nkzmp-fontfix', $css );
	}

	/** Vynutí storefront CSS – idempotentní. Volá se i mimo WC stránky (shortcode). */
	public static function ensure_storefront_css(): void {
		if ( wp_style_is( 'nkz-mp-storefront', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style(
			'nkz-mp-storefront',
			NKZMP_STOREFRONT_URL . 'assets/storefront.css',
			[],
			NKZMP_STOREFRONT_VERSION
		);
		$inline = self::tokens_css();
		$font   = self::font_face_css();
		if ( $font !== '' ) {
			$inline = $font . $inline;
		}
		if ( $inline !== '' ) {
			wp_add_inline_style( 'nkz-mp-storefront', $inline );
		}
	}

	/**
	 * @font-face pro brand font na WC/storefront stránkách.
	 *
	 * Proč: Elementor aplikuje brand font (Fabio XM) jen na svůj obsah.
	 * WooCommerce a plugin-renderované stránky (produkt, košík, vendor)
	 * font nedostanou → fallback komolí české háčky (č š ž ř ě).
	 * Načteme stejný font pod vlastním názvem a aplikujeme ho tady.
	 *
	 * URL přes content_url() → přežije migraci domény. Cesta i celý blok
	 * je filtrovatelný. Prázdná URL = vypnuto.
	 */
	/** Zdroje statického fontu + název rodiny. Prázdné pole = vypnuto. */
	private static function font_sources(): array {
		$base   = content_url( '/uploads/2026/03/' );
		$woff2  = (string) apply_filters( 'nkzmp/v1/storefront/font_woff2', $base . 'FabioXM-Regular.woff2' );
		$woff   = (string) apply_filters( 'nkzmp/v1/storefront/font_woff', $base . 'FabioXM-Regular.woff' );
		$family = (string) apply_filters( 'nkzmp/v1/storefront/font_family', 'Fabio XM AOZ' );
		if ( ( $woff2 === '' && $woff === '' ) || $family === '' ) {
			return [];
		}
		$srcs = [];
		if ( $woff2 !== '' ) {
			$srcs[] = "url('" . esc_url( $woff2 ) . "') format('woff2')";
		}
		if ( $woff !== '' ) {
			$srcs[] = "url('" . esc_url( $woff ) . "') format('woff')";
		}
		return [ 'family' => $family, 'src' => implode( ',', $srcs ) ];
	}

	/**
	 * Jen @font-face deklarace – načítáme je na CELÉM webu, ne jen na WC
	 * stránkách. Diakritika se lámala i mimo obchod (Elementor je všude).
	 */
	public static function font_faces_css(): string {
		$f = self::font_sources();
		if ( empty( $f ) ) {
			return '';
		}
		$family = $f['family'];
		$src    = $f['src'];

		$css = "@font-face{font-family:'" . $family . "';src:" . $src . ";font-weight:400 700;font-display:swap;}";

		// KLÍČOVÉ: předefinujeme i rodinu, kterou používá Elementor („Fabio XM").
		// Ta míří na variabilní soubor s rozbitými háčky (č š ž ř ě se kreslí
		// jako ć ś ż ŕ ė). Deklarace se stejným názvem rodiny, ale statickým
		// souborem – protože náš styl jde až za Elementorem (priorita 999),
		// vyhrává ta naše a háčky jsou správně VŠUDE, bez honění selektorů.
		$broken = (array) apply_filters( 'nkzmp/v1/storefront/font_override_families', [ 'Fabio XM' ] );
		foreach ( $broken as $bf ) {
			$bf = trim( (string) $bf );
			if ( $bf === '' || $bf === $family ) {
				continue;
			}
			$css .= "@font-face{font-family:'" . $bf . "';src:" . $src . ";font-weight:400;font-style:normal;font-display:swap;}";
			$css .= "@font-face{font-family:'" . $bf . "';src:" . $src . ";font-weight:500 900;font-style:normal;font-display:swap;}";
		}
		return $css;
	}

	private static function font_face_css(): string {
		$f = self::font_sources();
		if ( empty( $f ) ) {
			return '';
		}
		$family = $f['family'];
		$stack  = "'" . $family . "', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";
		$css    = self::font_faces_css();
		// Kontejnery – dedena zakladni sazba.
		$css .= 'body.woocommerce,body.woocommerce-page,'
			. '.nkzmp-single-vendor,.nkzmp-vendor-header,.nkzmp-vendor-card,'
			. '.nkzmp-latest-products,.nkzmp-product-categories,'
			. '.nkzmp-steps,.nkzmp-rm,.nkzmp-filters,'
			. '.woocommerce-page .product,.woocommerce div.product,'
			. '.woocommerce-cart,.woocommerce-checkout,.woocommerce-account'
			. '{font-family:' . $stack . ';}';
		// Konkretni textove prvky s !important – prebiji rozbity variable font
		// z tematu/Elementoru (jen text, NE ikony/i/svg).
		$css .= '.woocommerce div.product .product_title,'
			. '.woocommerce div.product p.price,.woocommerce div.product span.price,'
			. '.woocommerce div.product .woocommerce-product-details__short-description,'
			. '.woocommerce ul.products li.product .woocommerce-loop-product__title,'
			. '.woocommerce ul.products li.product .price,'
			. '.nkzmp-latest-products .woocommerce-loop-product__title,'
			. '.nkzmp-latest-products .price,'
			. '.nkzmp-shop-vendor__name,.nkzmp-single-vendor__name,.nkzmp-single-vendor__bio,'
			. '.nkzmp-product-categories .woocommerce-loop-category__title,'
			. '.nkzmp-rm__inner,.nkzmp-filters__group'
			. '{font-family:' . $stack . ' !important;}';
		// Portál prodejce (/muj-ucet/…) + registrace. Dashboard.css si drzi
		// vlastni font-family s !important a byva agresivne cachovany – tenhle
		// blok jde inline v HTML (vzdy cerstve), takze prebije i starou CSS.
		// Bez toho se v portalu komoli diakritika (Nez zacnes → „Neż zaćneś").
		$css .= 'body.woocommerce-account,body.nkzmp-account,'
			. 'body.woocommerce-account .woocommerce,body.nkzmp-account .woocommerce,'
			. '.nkzmp-vd,.nkzmp-vd *,'
			. '.woocommerce-MyAccount-navigation,.woocommerce-MyAccount-navigation a,'
			. '.woocommerce-MyAccount-content,'
			. '.nkzmp-reg-form-wrap,.nkzmp-reg-form-wrap *,'
			. '.nkzmp-reg-success,.nkzmp-reg-success *'
			. '{font-family:' . $stack . ' !important;}';
		// Vyjimka: ikony (svg/i) font nededi – at nerozbijeme ikonove fonty.
		$css .= '.nkzmp-vd i,.nkzmp-vd svg,.nkzmp-vd [class*="icon"],'
			. '.nkzmp-reg-form-wrap i,.nkzmp-reg-form-wrap svg'
			. '{font-family:inherit;}';
		// Elementor Theme Builder – single product widgety (titulek, cena,
		// popis, breadcrumb, add-to-cart) renderuji vlastni markup a dedi
		// rozbity variable font. Prebijeme jen textem.
		$css .= '.elementor-widget-woocommerce-product-title,'
			. '.elementor-widget-woocommerce-product-title h1,'
			. '.elementor-widget-woocommerce-product-title h2,'
			. '.elementor-widget-woocommerce-product-price,'
			. '.elementor-widget-woocommerce-product-price .price,'
			. '.elementor-widget-woocommerce-product-short-description,'
			. '.elementor-widget-wc-breadcrumb,.elementor-widget-woocommerce-breadcrumb,'
			. '.woocommerce-breadcrumb,'
			. '.elementor-widget-woocommerce-product-add-to-cart .button,'
			. '.elementor-widget-woocommerce-product-content'
			. '{font-family:' . $stack . ' !important;}';
		// Tlacitka – WC + Elementor + moje. Vlastni typografie tema/Elementoru
		// je muze drzet na jinem (rozbitem/fallback) fontu.
		$css .= '.woocommerce button.button,.woocommerce a.button,.woocommerce input.button,'
			. '.woocommerce .single_add_to_cart_button,.single_add_to_cart_button,'
			. 'button.single_add_to_cart_button,.woocommerce div.product form.cart button,'
			. '.woocommerce #respond input#submit,.woocommerce a.added_to_cart,'
			. '.elementor-widget-woocommerce-product-add-to-cart button,'
			. '.elementor-widget-woocommerce-product-add-to-cart .elementor-button,'
			. '.elementor-button,.elementor-button .elementor-button-text,'
			. '.nkzmp-rm__toggle,.nkzmp-filters__search,.nkzmp-filters__submit'
			. '{font-family:' . $stack . ' !important;}';
		// Breadcrumb (DOMŮ / KATEGORIE / NÁZEV) – WC i Elementor varianta.
		$css .= '.woocommerce-breadcrumb,.woocommerce-breadcrumb a,'
			. '.elementor-widget-woocommerce-breadcrumb,.elementor-widget-woocommerce-breadcrumb a,'
			. 'nav.woocommerce-breadcrumb,nav.woocommerce-breadcrumb a'
			. '{font-family:' . $stack . ' !important;}';
		// Product meta – „Kategorie: …" (posted_in) + SKU/tagy + Elementor varianta.
		$css .= '.woocommerce div.product .product_meta,.product_meta,.product_meta a,'
			. '.product_meta .posted_in,.product_meta .posted_in a,.posted_in,.posted_in a,'
			. '.elementor-widget-woocommerce-product-meta,'
			. '.elementor-widget-woocommerce-product-meta .product_meta,'
			. '.elementor-widget-woocommerce-product-meta a'
			. '{font-family:' . $stack . ' !important;}';

		return (string) apply_filters( 'nkzmp/v1/storefront/font_face_css', $css, (string) ( $f['src'] ?? '' ), $family );
	}

	/** Vynutí WC styling – idempotentní. */
	public static function ensure_wc_css(): void {
		if ( wp_style_is( 'nkz-mp-storefront-wc', 'enqueued' ) ) {
			return;
		}
		self::ensure_storefront_css();
		wp_enqueue_style(
			'nkz-mp-storefront-wc',
			NKZMP_STOREFRONT_URL . 'assets/wc-frontend.css',
			[ 'nkz-mp-storefront' ],
			NKZMP_STOREFRONT_VERSION
		);
	}

	/**
	 * Inline CSS proměnné přebíjející defaulty v storefront.css :root.
	 * Pro Screeno: filtr vrátí jiné hodnoty, žádná editace kódu nutná.
	 */
	private static function tokens_css(): string {
		$tokens = (array) apply_filters( 'nkzmp/v1/storefront/tokens', [] );
		if ( empty( $tokens ) ) {
			return '';
		}
		$map = [
			'accent'      => '--nkzmp-color-accent',
			'accent_hover' => '--nkzmp-color-accent-hover',
			'accent_soft' => '--nkzmp-color-accent-soft',
			'bg'          => '--nkzmp-color-bg',
			'bg_warm'     => '--nkzmp-color-bg-warm',
			'surface'     => '--nkzmp-color-surface',
			'text'        => '--nkzmp-color-text',
			'text_muted'  => '--nkzmp-color-text-muted',
			'border'      => '--nkzmp-color-border',
			'border_soft' => '--nkzmp-color-border-soft',
			'radius'      => '--nkzmp-radius',
			'radius_soft' => '--nkzmp-radius-soft',
			'shadow'      => '--nkzmp-shadow',
			'font'        => '--nkzmp-font-family',
		];
		$css = '';
		foreach ( $map as $key => $var ) {
			if ( isset( $tokens[ $key ] ) && $tokens[ $key ] !== '' ) {
				$css .= sprintf( '%s:%s;', $var, esc_attr( (string) $tokens[ $key ] ) );
			}
		}
		return $css !== '' ? ':root{' . $css . '}' : '';
	}

	private static function is_order_received(): bool {
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' );
	}

	/**
	 * Vendor page detekce robustně:
	 *  - query vars (po flush permalinks – standardní cesta)
	 *  - is_singular pro vendor post type (Dokan/náš)
	 *  - URL path fallback (pre-flush nebo když rewrite hooky padly)
	 */
	private static function is_vendor_page(): bool {
		if ( get_query_var( 'nkzmp_vendor_slug' ) || get_query_var( 'nkzmp_vendor_archive' ) ) {
			return true;
		}
		if ( function_exists( 'is_singular' ) && is_singular( [ 'nkzmp_vendor', 'nkv_vendor' ] ) ) {
			return true;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
		if ( is_string( $path ) && preg_match( '#/vendor(/|s/?$|/?$)#', (string) $path ) ) {
			return true;
		}
		return false;
	}
}
