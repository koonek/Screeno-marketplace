<?php
/**
 * Redesign – nový vzhled detailu produktu, košíku, pokladny a obchodu
 * (schválený klientem 12/2026).
 *
 * Obsah se přeskládává na serveru přes háčky WooCommerce (ne skriptem), ať
 * stránka při načítání neposkočí. Styly jsou v assets/redesign.css a platí jen
 * pod třídou `nkzmp-rd` na <body> – vypnutím se vrátí původní vzhled.
 *
 * Vypnutí: Storefront → nastavení „Nový vzhled obchodu", nebo
 *          add_filter( 'nkzmp/v1/storefront/redesign', '__return_false' );
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class Redesign {

	private static ?Redesign $instance = null;

	/** Řádek o skladu už stav zásob říká – nevypisovat ho podruhé. */
	private int $stock_said_for = 0;

	private bool $row_open = false;

	public static function instance(): Redesign {
		return self::$instance ??= new self();
	}

	public static function enabled(): bool {
		$on = ! class_exists( Settings::class ) || ( Settings::get()['redesign'] ?? 'yes' ) === 'yes';
		return (bool) apply_filters( 'nkzmp/v1/storefront/redesign', $on );
	}

	public function init(): void {
		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 1000 );

		add_action( 'wp', [ $this, 'product_hooks' ], 20 );

		// Košík a pokladna: stránky neměly nadpis.
		add_action( 'woocommerce_before_cart', [ $this, 'cart_title' ], 1 );
		add_action( 'woocommerce_before_checkout_form', [ $this, 'checkout_title' ], 1 );

		// Obchod: jedno hledání vedle nadpisu, nejvýš jeden štítek na fotce.
		add_action( 'woocommerce_archive_description', [ ShopDiscovery::instance(), 'render_search_in_header' ], 1 );
		add_filter( 'nkzmp/v1/storefront/card_badges', [ $this, 'one_badge' ], 99 );
	}

	/** @param string[] $classes */
	public function body_class( $classes ): array {
		$classes   = (array) $classes;
		$classes[] = 'nkzmp-rd';
		return $classes;
	}

	public function enqueue(): void {
		if ( ! wp_style_is( 'nkz-mp-storefront-wc', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'nkzmp-redesign', NKZMP_STOREFRONT_URL . 'assets/redesign.css', [ 'nkz-mp-storefront-wc' ], NKZMP_STOREFRONT_VERSION );
	}

	/** @param array $badges */
	public function one_badge( $badges ): array {
		return array_slice( (array) $badges, 0, 1 );
	}

	/* ============================================================ nadpisy */

	public function cart_title(): void {
		echo '<h1 class="nkzmp-rd-title">' . esc_html__( 'Košík', 'nkz-mp-storefront' ) . '</h1>';
	}

	public function checkout_title(): void {
		echo '<h1 class="nkzmp-rd-title">' . esc_html__( 'Pokladna', 'nkz-mp-storefront' ) . '</h1>';
	}

	/* ===================================================== detail produktu */

	public function product_hooks(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$h    = 'woocommerce_single_product_summary';
		$loop = ShopLoop::instance();

		// Tvůrce: jméno nad názvem, karta s představením až pod popisem.
		remove_action( $h, [ $loop, 'single_vendor_badge' ], 6 );
		add_action( $h, [ $loop, 'single_vendor_line' ], 4 );
		add_action( $h, [ $loop, 'single_vendor_badge' ], 37 );

		// Sklad a dodání v jednom řádku těsně nad tlačítkem.
		remove_action( $h, [ $loop, 'delivery_promise' ], 11 );
		add_action( $h, [ $this, 'stock_line' ], 28 );
		add_filter( 'woocommerce_get_stock_html', [ $this, 'mute_stock' ], 20, 2 );

		// Tlačítko a srdíčko v jedné řadě.
		add_action( $h, [ $this, 'open_row' ], 29 );
		add_action( $h, [ $this, 'close_row' ], 32 );

		// Popis vedle fotky místo záložky dole.
		add_action( $h, [ $this, 'description' ], 36 );
		add_filter( 'woocommerce_product_tabs', [ $this, 'drop_description_tab' ], 98 );
	}

	/** Jednoduchý produkt, který jde koupit (řada tlačítko + srdíčko). */
	private static function is_simple_buy( $product ): bool {
		return $product instanceof \WC_Product && $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock();
	}

	public function stock_line(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! $product->is_in_stock() || ! ShopLoop::product_needs_shipping( $product ) ) {
			return; // vyprodáno / elektronické zboží: zůstává hláška WooCommerce
		}
		[ $text, $preorder ] = ShopLoop::instance()->delivery_text( (int) $product->get_id() );
		if ( $text === '' ) {
			return;
		}
		// Počet kusů známe jen u jednoduchého produktu s hlídaným skladem
		// (u variant ho WooCommerce ukáže po výběru varianty).
		$qty = $product->is_type( 'simple' ) && $product->managing_stock() ? (int) $product->get_stock_quantity() : 0;
		if ( ! $preorder && $qty > 0 && get_option( 'woocommerce_stock_format' ) !== 'no_amount' ) {
			$days = \NKZMP\Dashboard\ShipDeadline::product_days( (int) $product->get_id() );
			$text = $qty === 1
				/* translators: %d: počet dní */
				? sprintf( __( 'Poslední kus skladem, odeslání nejpozději do %d dnů', 'nkz-mp-storefront' ), $days )
				/* translators: 1: počet kusů, 2: počet dní */
				: sprintf( __( 'Skladem %1$d ks, odeslání nejpozději do %2$d dnů', 'nkz-mp-storefront' ), $qty, $days );
			$this->stock_said_for = (int) $product->get_id();
		}
		printf( '<p class="nkzmp-delivery %s">%s</p>', $preorder ? 'is-preorder' : 'is-instock', esc_html( $text ) );
	}

	/**
	 * @param string $html
	 * @param mixed  $product
	 */
	public function mute_stock( $html, $product ) {
		return $product instanceof \WC_Product && $this->stock_said_for > 0 && (int) $product->get_id() === $this->stock_said_for ? '' : $html;
	}

	public function open_row(): void {
		global $product;
		if ( self::is_simple_buy( $product ) ) {
			$this->row_open = true;
			echo '<div class="nkzmp-rd-buy">';
		}
	}

	public function close_row(): void {
		if ( $this->row_open ) {
			$this->row_open = false;
			echo '</div>';
		}
	}

	private static function has_description(): bool {
		$post = get_post( get_queried_object_id() );
		return $post instanceof \WP_Post && trim( $post->post_content ) !== '';
	}

	public function description(): void {
		if ( ! self::has_description() ) {
			return;
		}
		echo '<section class="nkzmp-rd-desc"><h2>' . esc_html__( 'Popis', 'nkz-mp-storefront' ) . '</h2><div class="nkzmp-rd-desc__body">';
		the_content();
		echo '</div></section>';
	}

	/** @param array $tabs */
	public function drop_description_tab( $tabs ): array {
		$tabs = (array) $tabs;
		if ( self::has_description() ) {
			unset( $tabs['description'] );
		}
		return $tabs;
	}
}
