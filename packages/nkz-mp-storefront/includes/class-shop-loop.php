<?php
/**
 * ShopLoop – vizuální tuning archive-product stránky (/obchod/, taxonomy
 * archivy, related products loop) pro marketplace kontext.
 *
 * Tři vrstvy přes WC hooky (žádný template override):
 *  1) Intro řádek nad gridem („Tvorby od X prodejců · Y produktů")
 *  2) Vendor badge pod titulem každé karty produktu („od Jan Tvůrce")
 *  3) CTA „Chceš taky prodávat?" pod gridem (cross-link na /registrace/)
 *
 * Vypnutí: add_filter( 'nkzmp/v1/storefront/shop_loop', '__return_false' );
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class ShopLoop {

	private const COUNT_CACHE_KEY = 'nkzmp_active_vendor_count';
	private const COUNT_CACHE_TTL = HOUR_IN_SECONDS;

	private static ?ShopLoop $instance = null;

	public static function instance(): ShopLoop {
		return self::$instance ??= new self();
	}

	/**
	 * Vlastní „SLEVA!" badge. Vrací vždy neprázdný text, aby se nestalo, že
	 * šablona vyrenderuje prázdnou pilulku.
	 *
	 * @param string $html    Původní HTML badge.
	 * @param mixed  $post    WP_Post.
	 * @param mixed  $product WC_Product.
	 */
	public function sale_flash( $html, $post = null, $product = null ): string {
		$label = (string) apply_filters(
			'nkzmp/v1/storefront/sale_label',
			__( 'Sleva!', 'nkz-mp-storefront' ),
			$product
		);
		if ( '' === trim( $label ) ) {
			return (string) $html;
		}
		// Barvy píšeme inline s !important. Inline `!important` má nejvyšší
		// prioritu v kaskádě, takže badge zůstane čitelný i když ho přebíjí
		// jiná (klidně cachovaná) vrstva stylů nebo Elementor.
		// Pozadí = AOZ brand modrá, filtrovatelné.
		$bg    = (string) apply_filters( 'nkzmp/v1/storefront/sale_badge_bg', '#0060FF' );
		$style = 'color:#fff !important;-webkit-text-fill-color:#fff !important;'
			. 'background:' . $bg . ' !important;';
		return '<span class="onsale nkzmp-onsale" style="' . esc_attr( $style ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Potřebuje produkt reálně dopravu?
	 *
	 * U variabilního produktu se NELZE ptát rodiče – ten hlásí „ano" i když
	 * jsou všechny varianty virtuální (typicky vstupenky s výběrem typu).
	 * Ptáme se proto variant a bereme i náš vlastní příznak z formuláře.
	 */
	private function needs_shipping( \WC_Product $product ): bool {
		return self::product_needs_shipping( $product );
	}

	/**
	 * Totéž, dostupné i mimo tuhle třídu (thank-you stránka, e-maily).
	 *
	 * Držíme to na jednom místě – pravidla pro „co je fyzické zboží" se
	 * jinak rozejdou a každé místo bude tvrdit něco jiného.
	 */
	public static function product_needs_shipping( \WC_Product $product ): bool {
		// Ruční vypnutí u produktu (admin) – když automatika netrefí.
		if ( get_post_meta( $product->get_id(), '_nkzmp_hide_delivery', true ) === 'yes' ) {
			return false;
		}
		if ( get_post_meta( $product->get_id(), '_nkzmp_requires_shipping', true ) === 'no' ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && $child->needs_shipping() ) {
					return true; // aspoň jedna varianta se posílá
				}
			}
			return false; // všechny varianty virtuální → žádná doprava
		}
		return $product->needs_shipping();
	}

	/**
	 * Text dodací lhůty pro produkt, nebo '' když modul lhůt není aktivní.
	 *
	 * @return array{0:string,1:bool} [text, je na objednávku]
	 */
	public function delivery_text( int $product_id ): array {
		if ( ! class_exists( \NKZMP\Dashboard\ShipDeadline::class ) ) {
			return [ '', false ];
		}
		$days     = \NKZMP\Dashboard\ShipDeadline::product_days( $product_id );
		$preorder = \NKZMP\Dashboard\ShipDeadline::is_preorder( $product_id );
		if ( $days <= 0 ) {
			return [ '', false ];
		}
		$text = $preorder
			/* translators: %d: počet dní */
			? sprintf( __( 'Na objednávku – odeslání nejpozději do %d dnů', 'nkz-mp-storefront' ), $days )
			/* translators: %d: počet dní */
			: sprintf( __( 'Skladem – odeslání nejpozději do %d dnů', 'nkz-mp-storefront' ), $days );

		return [ (string) apply_filters( 'nkzmp/v1/storefront/delivery_text', $text, $product_id, $days, $preorder ), $preorder ];
	}

	/** Dodací lhůta na detailu produktu. */
	public function delivery_promise(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! $this->needs_shipping( $product ) ) {
			return;
		}
		[ $text, $preorder ] = $this->delivery_text( (int) $product->get_id() );
		if ( $text === '' ) {
			return;
		}
		printf(
			'<p class="nkzmp-delivery %s" style="display:inline-flex;align-items:center;margin:0 0 18px;padding:9px 16px;border-radius:999px;font-size:14px;background:%s;color:%s;">%s</p>',
			esc_attr( $preorder ? 'is-preorder' : 'is-instock' ),
			esc_attr( $preorder ? '#fff7e6' : '#eef4ff' ),
			esc_attr( $preorder ? '#7a4b00' : '#0060FF' ),
			esc_html( $text )
		);
	}

	/** Drobný štítek s lhůtou v katalogu (jen u „na objednávku"). */
	public function loop_delivery_badge(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! $this->needs_shipping( $product ) ) {
			return;
		}
		[ $text, $preorder ] = $this->delivery_text( (int) $product->get_id() );
		// V katalogu ukazujeme jen výjimku – „skladem do 5 dnů" je standard
		// a u každé dlaždice by jen přidával šum.
		if ( $text === '' || ! $preorder ) {
			return;
		}
		printf(
			'<span class="nkzmp-delivery-badge" style="display:inline-block;margin-top:4px;font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:#7a4b00;">%s</span>',
			esc_html( $text )
		);
	}

	public function init(): void {
		if ( ! apply_filters( 'nkzmp/v1/storefront/shop_loop', true ) ) {
			return;
		}
		// Default WC sort dropdown + result count odstranit – nahrazujeme je
		// naším intro toolbarem ('Tvorby od X prodejců' + custom sort vpravo).
		// Deferred na 'wp', aby v té době už WC mělo akce přidané.
		add_action( 'wp', static function (): void {
			remove_action( 'woocommerce_before_shop_loop', 'woocommerce_catalog_ordering', 30 );
			remove_action( 'woocommerce_before_shop_loop', 'woocommerce_result_count', 20 );
		} );

		add_action( 'woocommerce_before_shop_loop', [ $this, 'intro_row' ], 5 );
		add_action( 'woocommerce_after_shop_loop_item_title', [ $this, 'vendor_badge' ], 8 );
		add_action( 'woocommerce_after_main_content', [ $this, 'become_vendor_cta' ], 5 );

		// Sale badge vlastní. Některé šablony renderují prázdný/špatně obarvený
		// `.onsale` (v obchodě z něj byla jen černá pilulka bez textu), proto si
		// obsah i markup určíme sami – text je pak vždy vidět a shodný s tím,
		// co ukazuje landing page. Text: filtr `nkzmp/v1/storefront/sale_label`.
		add_filter( 'woocommerce_sale_flash', [ $this, 'sale_flash' ], 20, 3 );

		// Ruční přepínač u produktu: skrýt informaci o dodací lhůtě.
		add_action( 'woocommerce_product_options_shipping_product_data', [ $this, 'hide_delivery_field' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_hide_delivery_field' ] );

		// Single product page: vendor badge hned pod titulem (priority 6,
		// mezi title @5 a price @10). Větší varianta s 36px avatarem.
		add_action( 'woocommerce_single_product_summary', [ $this, 'single_vendor_badge' ], 6 );

		// Dodací lhůta u produktu – zákazník musí vědět, na co čeká, ještě
		// před koupí (jinak si objedná „na objednávku" a diví se, že to není
		// za tři dny). Za cenou, před tlačítkem do košíku.
		add_action( 'woocommerce_single_product_summary', [ $this, 'delivery_promise' ], 11 );
		// V katalogu jako drobný štítek pod cenou.
		add_action( 'woocommerce_after_shop_loop_item_title', [ $this, 'loop_delivery_badge' ], 12 );

		// Breadcrumb „Domů" na WC stránkách vede na marketplace landing
		// místo rootu webu – obchod je sekce marketplace, ne celého webu.
		// Override: add_filter( 'nkzmp/v1/storefront/breadcrumb_home_url', ... )
		// Méně čísel ve stránkování. Default WC vypisuje široký rozsah, což se
		// na mobilu nevejde na řádek a tlačí layout. end_size/mid_size = 1 dá
		// kompaktní „1 … 4 [5] 6 … 9" místo devíti čísel vedle sebe.
		add_filter( 'woocommerce_pagination_args', static function ( array $args ): array {
			$args['end_size'] = (int) apply_filters( 'nkzmp/v1/storefront/pagination_end_size', 1 );
			$args['mid_size'] = (int) apply_filters( 'nkzmp/v1/storefront/pagination_mid_size', 1 );
			return $args;
		} );

		add_filter( 'woocommerce_breadcrumb_home_url', static function ( $url ) {
			return (string) apply_filters(
				'nkzmp/v1/storefront/breadcrumb_home_url',
				home_url( '/marketplace/' ),
				$url
			);
		} );

		// Invalidace seznamu prodávajících prodejců (počty, filtr, seznam prodejců).
		add_action( 'save_post_nkzmp_vendor', [ __CLASS__, 'forget_count' ] );
		add_action( 'save_post_nkv_vendor', [ __CLASS__, 'forget_count' ] );
		add_action( 'deleted_post', [ __CLASS__, 'forget_count' ] );
		add_action( 'added_post_meta', [ __CLASS__, 'maybe_forget_count' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'maybe_forget_count' ], 10, 3 );
	}

	/** Pouze nad hlavním shop / category archivem produktů. */
	private static function applicable(): bool {
		if ( ! function_exists( 'is_shop' ) ) {
			return false;
		}
		// Shortcode [nkzmp_latest_products] může vynutit shop-loop chování i mimo /obchod/.
		if ( ! empty( $GLOBALS['nkzmp_force_shop_loop'] ) ) {
			return true;
		}
		return is_shop() || is_product_taxonomy();
	}

	public function intro_row(): void {
		if ( ! self::applicable() ) {
			return;
		}
		global $wp_query;
		$total       = isset( $wp_query->found_posts ) ? (int) $wp_query->found_posts : 0;
		// Stejné číslo jako filtr „Prodejce": jen prodejci se zveřejněnými produkty.
		$vendor_n    = count( ShopFilters::product_vendors() );

		echo '<div class="nkzmp-shop-intro">';
		echo '<div class="nkzmp-shop-intro__left">';
		if ( $vendor_n > 0 ) {
			printf(
				'<span class="nkzmp-shop-intro__lead">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: number of active vendors, 2: number of products */
						_n(
							'Tvorby od %1$d prodejce · %2$d produktů',
							'Tvorby od %1$d prodejců · %2$d produktů',
							$vendor_n,
							'nkz-mp-storefront'
						),
						$vendor_n,
						$total
					)
				)
			);
		} elseif ( $total > 0 ) {
			printf(
				'<span class="nkzmp-shop-intro__lead">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of products */
						_n( '%d produkt', '%d produktů', $total, 'nkz-mp-storefront' ),
						$total
					)
				)
			);
		}
		echo '</div>'; // .nkzmp-shop-intro__left

		// Sort dropdown přesuneme do toolbaru (vpravo) – default WC ho
		// vykresluje samostatně přes woocommerce_catalog_ordering, my ho
		// tady duplikujeme do toolbaru a default skryjeme přes CSS níž.
		echo '<div class="nkzmp-shop-intro__right">';
		if ( function_exists( 'woocommerce_catalog_ordering' ) ) {
			woocommerce_catalog_ordering();
		}
		echo '</div>';

		echo '</div>'; // .nkzmp-shop-intro
	}

	public function vendor_badge(): void {
		if ( ! self::applicable() ) {
			return;
		}
		$vendor = self::resolve_current_product_vendor();
		if ( $vendor === null ) {
			return;
		}
		self::render_vendor_badge( $vendor, 'shop' );
	}

	/** Single product summary: vendor badge pod titulem produktu. */
	public function single_vendor_badge(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$vendor = self::resolve_current_product_vendor();
		if ( $vendor === null ) {
			return;
		}
		self::render_vendor_badge( $vendor, 'single' );
	}

	/**
	 * @return array{id:int,name:string,url:string,avatar_id:int}|null
	 */
	private static function resolve_current_product_vendor(): ?array {
		global $product;
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$pid = $product->get_parent_id() ?: $product->get_id();
		$vid = (int) get_post_meta( $pid, '_nkzmp_vendor_id', true );
		if ( $vid <= 0 ) {
			$vid = (int) get_post_meta( $pid, '_nkv_vendor_id', true );
		}
		if ( $vid <= 0 ) {
			return null;
		}
		$post = get_post( $vid );
		if ( ! $post ) {
			return null;
		}
		$bio = (string) get_post_meta( $vid, '_nkzmp_vendor_bio', true );
		if ( $bio === '' ) {
			$bio = (string) get_post_meta( $vid, '_nkv_vendor_bio', true );
		}

		$name = (string) $post->post_title;
		if ( class_exists( TextNormalize::class ) ) {
			$name = (string) TextNormalize::instance()->nfc( $name );
			$bio  = (string) TextNormalize::instance()->nfc( $bio );
		}

		return [
			'id'        => $vid,
			'name'      => $name,
			'url'       => $post->post_name !== '' ? home_url( '/vendor/' . $post->post_name ) : '',
			'avatar_id' => (int) get_post_thumbnail_id( $vid ),
			'bio'       => $bio,
		];
	}

	/** Avatar a jméno tvůrce nad názvem produktu (nový vzhled). */
	public function single_vendor_line(): void {
		$vendor = self::resolve_current_product_vendor();
		if ( ! $vendor ) {
			return;
		}
		$avatar = $vendor['avatar_id'] ? wp_get_attachment_image( $vendor['avatar_id'], [ 80, 80 ], false, [ 'class' => 'nkzmp-rd-by__img', 'alt' => '' ] ) : '';
		echo '<a class="nkzmp-rd-by" href="' . esc_url( $vendor['url'] ) . '" rel="author">' . $avatar . '<span>' . esc_html( $vendor['name'] ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP vrací escapované HTML.
	}

	/** Render badge ve 2 variantách: 'shop' (uppercase mini) nebo 'single' (větší pod titulem). */
	private static function render_vendor_badge( array $vendor, string $context ): void {
		$class    = $context === 'single' ? 'nkzmp-single-vendor' : 'nkzmp-shop-vendor';
		$avatar_size = $context === 'single' ? [ 80, 80 ] : [ 48, 48 ];
		$avatar = $vendor['avatar_id']
			? wp_get_attachment_image( $vendor['avatar_id'], $avatar_size, false, [
				'class' => $class . '__avatar',
				'alt'   => esc_attr( $vendor['name'] ),
			] )
			: '';

		// Single product: jedna sjednocena karta (avatar + jmeno + bio), cela klikatelna.
		if ( $context === 'single' ) {
			echo '<a class="nkzmp-single-vendor" href="' . esc_url( $vendor['url'] ) . '" rel="author">';
			echo $avatar; // already escaped by wp_get_attachment_image
			echo '<div class="nkzmp-single-vendor__body">';
			echo '<div class="nkzmp-single-vendor__head">';
			echo '<span class="nkzmp-single-vendor__by">' . esc_html__( 'od', 'nkz-mp-storefront' ) . '</span> ';
			echo '<span class="nkzmp-single-vendor__name">' . esc_html( $vendor['name'] ) . '</span>';
			echo '</div>';
			if ( ! empty( $vendor['bio'] ) ) {
				$bio = wp_trim_words( wp_strip_all_tags( (string) $vendor['bio'] ), 28, '…' );
				echo '<p class="nkzmp-single-vendor__bio">' . esc_html( $bio ) . '</p>';
			}
			echo '</div>';
			echo '</a>';
			return;
		}

		echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $vendor['url'] ) . '" rel="author">';
		echo $avatar; // already escaped by wp_get_attachment_image
		echo '<span class="' . esc_attr( $class ) . '__by">' . esc_html__( 'od', 'nkz-mp-storefront' ) . '</span> ';
		echo '<span class="' . esc_attr( $class ) . '__name">' . esc_html( $vendor['name'] ) . '</span>';
		echo '</a>';
	}

	public function become_vendor_cta(): void {
		if ( ! self::applicable() ) {
			return;
		}
		// Konfigurovatelný cíl – default /registrace/. Screeno si přebije.
		$url = (string) apply_filters( 'nkzmp/v1/storefront/become_vendor_url', home_url( '/registrace/' ) );
		if ( $url === '' ) {
			return;
		}
		echo '<aside class="nkzmp-shop-promo">';
		echo '<div class="nkzmp-shop-promo__body">';
		echo '<h3 class="nkzmp-shop-promo__h">' . esc_html__( 'Tvoříš taky?', 'nkz-mp-storefront' ) . '</h3>';
		echo '<p class="nkzmp-shop-promo__d">' . esc_html__( 'Art of život je kurátorský marketplace. Pošli nám svoji tvorbu k posouzení a staň se jedním z prodejců.', 'nkz-mp-storefront' ) . '</p>';
		echo '</div>';
		echo '<a class="nkzmp-shop-promo__cta" href="' . esc_url( $url ) . '">' . esc_html__( 'Stát se prodejcem →', 'nkz-mp-storefront' ) . '</a>';
		echo '</aside>';
	}

	public static function forget_count(): void {
		delete_transient( self::COUNT_CACHE_KEY );
		ShopFilters::forget_cache();
	}

	/** Invalidace pouze když se mění status meta. */
	public static function maybe_forget_count( $meta_id, $post_id, $meta_key ): void {
		if ( in_array( $meta_key, [ '_nkzmp_vendor_status', '_nkv_vendor_status', '_nkzmp_billing_status' ], true ) ) {
			self::forget_count();
		}
	}

	/** Zaškrtávátko v adminu (Údaje o produktu → Doprava). */
	public function hide_delivery_field(): void {
		woocommerce_wp_checkbox( [
			'id'          => '_nkzmp_hide_delivery',
			'label'       => __( 'Skrýt dodací lhůtu', 'nkz-mp-storefront' ),
			'description' => __( 'Nezobrazovat u produktu „Skladem – odeslání nejpozději do X dnů". Hodí se u vstupenek, poukazů a dalších věcí, které se nikam neposílají.', 'nkz-mp-storefront' ),
			'desc_tip'    => false,
		] );
	}

	/** @param mixed $product */
	public function save_hide_delivery_field( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce řeší WC.
		$product->update_meta_data( '_nkzmp_hide_delivery', isset( $_POST['_nkzmp_hide_delivery'] ) ? 'yes' : 'no' );
	}
}