<?php
/**
 * CartGrouping – Flér-style seskupení košíku/pokladny po prodejcích.
 *
 * Vizuální vrstva (nemění checkout logiku ani výpočet dopravy):
 *  - na každý cart/review řádek přidá třídu `nkzmp-vrow nkzmp-vrow-<id>`
 *  - do JS localizuje mapu { vendorId: name } pro prodejce v košíku
 *  - JS vloží hlavičku „Balíček od <name>" před první řádek skupiny
 *    a per-vendor mezisoučet za poslední; znovu se spustí na WC eventech
 *    (updated_cart_totals / updated_checkout).
 *
 * Vypnutí: add_filter( 'nkzmp/v1/storefront/cart_grouping', '__return_false' );
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class CartGrouping {

	private static ?CartGrouping $instance = null;

	public static function instance(): CartGrouping {
		return self::$instance ??= new self();
	}

	public function init(): void {
		if ( ! apply_filters( 'nkzmp/v1/storefront/cart_grouping', true ) ) {
			return;
		}
		add_filter( 'woocommerce_cart_item_class', [ $this, 'row_class' ], 10, 3 );
		add_filter( 'woocommerce_cart_item_name', [ $this, 'tag_name' ], 10, 3 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 20 );
		add_action( 'woocommerce_review_order_after_order_total', [ $this, 'data_row' ] );
		add_action( 'woocommerce_cart_totals_after_order_total', [ $this, 'data_row' ] );

		// Skryj WC kalkulačku dopravy v košíku ("Změnit adresu" / Země /
		// Město / PSČ). AOZ jede výhradně Zásilkovnu – výdejnu vybírá widget
		// Packety, takže adresní kalkulačka je zbytečná a matoucí.
		// Vypnutí: add_filter( 'nkzmp/v1/cart/hide_shipping_calc', '__return_false' );
		if ( apply_filters( 'nkzmp/v1/cart/hide_shipping_calc', true ) ) {
			add_filter( 'pre_option_woocommerce_enable_shipping_calc', static fn() => 'no' );
			add_filter( 'woocommerce_shipping_calculator_enable_country', '__return_false' );
			add_filter( 'woocommerce_shipping_calculator_enable_state', '__return_false' );
			add_filter( 'woocommerce_shipping_calculator_enable_city', '__return_false' );
			add_filter( 'woocommerce_shipping_calculator_enable_postcode', '__return_false' );
		}
	}

	/**
	 * Přidá vendor třídu na <tr> řádku košíku (funguje i v review-order tabulce).
	 *
	 * @param string $class
	 * @param array  $cart_item
	 * @param string $cart_item_key
	 */
	public function row_class( $class, $cart_item, $cart_item_key ): string {
		$vid = self::item_vendor_id( $cart_item );
		return trim( $class . ' nkzmp-vrow nkzmp-vrow-' . $vid );
	}

	/**
	 * Do jména produktu přidá neviditelný marker s vendor ID – review-order
	 * tabulka v pokladně nepoužívá woocommerce_cart_item_class, takže potřebujeme
	 * fallback čitelný z DOM i tam.
	 *
	 * @param string $name
	 * @param array  $cart_item
	 * @param string $cart_item_key
	 */
	public function tag_name( $name, $cart_item, $cart_item_key ): string {
		$vid = self::item_vendor_id( $cart_item );
		return '<span class="nkzmp-vtag" data-vendor="' . esc_attr( (string) $vid ) . '" style="display:none"></span>' . $name;
	}

	public function enqueue(): void {
		if ( ! function_exists( 'is_cart' ) || ( ! is_cart() && ! is_checkout() ) ) {
			return;
		}
		if ( ! WC()->cart ) {
			return;
		}

		wp_register_script( 'nkz-mp-cart-grouping', NKZMP_STOREFRONT_URL . 'assets/cart-grouping.js', [], NKZMP_STOREFRONT_VERSION, true );
		wp_localize_script( 'nkz-mp-cart-grouping', 'nkzmpCartGroups', self::data() );
		wp_enqueue_script( 'nkz-mp-cart-grouping' );
	}


	/**
	 * Data pro seskupení (názvy prodejců, poštovné po balíčcích, poznámka
	 * k zásilce přes hranice). Posílá se při načtení stránky a znovu
	 * v obnovovaném souhrnu košíku / pokladny – po změně země nebo dopravy
	 * se tak přepočítá i poštovné u jednotlivých balíčků.
	 */
	public static function data(): array {
		// Mapa vendorId → název + fyzické produkty per vendor (pro výpočet dopravy).
		$names           = [ '0' => (string) apply_filters( 'nkzmp/v1/storefront/platform_label', __( 'Obchod', 'nkz-mp-storefront' ) ) ];
		$vendor_products = [];
		$oversized_vendors = [];
		$has_shipping_mod = class_exists( \NKZMP\Shipping\Rate::class );
		foreach ( WC()->cart->get_cart() as $item ) {
			$vid = self::item_vendor_id( $item );
			if ( ! isset( $names[ (string) $vid ] ) && $vid > 0 ) {
				$title = get_the_title( $vid );
				$names[ (string) $vid ] = $title ?: ( '#' . $vid );
			}
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$needs = $has_shipping_mod ? \NKZMP\Shipping\Rate::product_requires_shipping( $product ) : true;
			// Nadrozměr jde mimo Zásilkovnu („Doprava dohodou"), takže do
			// paušálu prodejce nepatří.
			if ( $needs && class_exists( \NKZMP\Shipping\Oversized::class ) && \NKZMP\Shipping\Oversized::is_oversized( $product ) ) {
				$oversized_vendors[ (string) $vid ] = true;
				$needs = false;
			}
			if ( $needs ) {
				$vendor_products[ (string) $vid ][] = $product;
			}
		}

		// Per-vendor poštovné v kartách. AOZ: každý vendor posílá svůj
		// balíček přes Zásilkovnu samostatně, takže každá karta má vlastní
		// sazbu (vendor flat + případný product override, MAX strategie).
		// Souhrn vpravo navíc přepisuje cenu Packety na součet těchto sazeb
		// (viz shipping/Plugin::override_packetery_cost), takže UI sedí.
		// Vypnutí: add_filter( 'nkzmp/v1/cart/show_per_vendor_shipping', '__return_false' );
		$shipping     = [];
		$shipping_czk = []; // číselně – v eurech je přepočítá přepínač měny
		$ship_note    = []; // vendor => [ příplatek Kč, text ] u zásilky přes hranice
		if ( $has_shipping_mod && apply_filters( 'nkzmp/v1/cart/show_per_vendor_shipping', true ) ) {
			// Cílová země kvůli příplatku do zahraničí – musí sedět s tím,
			// co spočítá doprava v souhrnu, jinak se karty a celkem rozjedou.
			$pseudo_package = [
				'destination' => [
					'country' => WC()->customer ? (string) WC()->customer->get_shipping_country() : '',
				],
			];
			foreach ( $vendor_products as $vid_str => $products ) {
				$cost = method_exists( \NKZMP\Shipping\Rate::class, 'vendor_cost_for_package' )
					? \NKZMP\Shipping\Rate::vendor_cost_for_package( (int) $vid_str, $products, $pseudo_package )
					: \NKZMP\Shipping\Rate::vendor_package_cost( (int) $vid_str, $products );
				if ( $cost > 0 ) {
					$shipping[ $vid_str ]     = trim( html_entity_decode( wp_strip_all_tags( wc_price( $cost ) ), ENT_QUOTES, 'UTF-8' ) );
					$shipping_czk[ $vid_str ] = round( (float) $cost, 2 );
					// Zásilka přes hranice – zákazník má vědět, proč je doprava dražší.
					$dest  = (string) ( $pseudo_package['destination']['country'] ?? '' );
					$extra = method_exists( \NKZMP\Shipping\Rate::class, 'cross_border_surcharge' ) ? (float) \NKZMP\Shipping\Rate::cross_border_surcharge( (int) $vid_str, $dest ) : 0.0;
					if ( $extra > 0 ) {
						$from = \NKZMP\Shipping\Rate::vendor_country( (int) $vid_str );
						$ship_note[ $vid_str ] = [
							round( $extra, 2 ),
							$from === 'SK'
								? __( 'Dražší doprava: zásilka jede ze Slovenska. Příplatek', 'nkz-mp-storefront' )
								: __( 'Dražší doprava: zásilka jede do zahraničí. Příplatek', 'nkz-mp-storefront' ),
						];
					}
				} else {
					$shipping[ $vid_str ] = (string) __( 'zdarma', 'nkz-mp-storefront' );
				}
			}
			// Prodejci, kteří mají v košíku jen nadrozměr.
			foreach ( array_keys( $oversized_vendors ) as $vid_str ) {
				if ( ! isset( $shipping[ $vid_str ] ) ) {
					$shipping[ $vid_str ] = (string) __( 'dohodou s prodejcem', 'nkz-mp-storefront' );
				}
			}
		}

		return [
			'names'    => $names,
			'shipping' => $shipping,
			'shipCzk'  => (object) $shipping_czk,
			'shipNote' => (object) $ship_note,
			'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'i18n'     => [
				'package'  => __( 'Balíček od %s', 'nkz-mp-storefront' ),
				'subtotal' => __( 'Mezisoučet prodejce', 'nkz-mp-storefront' ),
				'shipping' => __( '+ Poštovné', 'nkz-mp-storefront' ),
			],
		];
	}

	/** Aktuální data do obnovovaného souhrnu (košík i pokladna). */
	public function data_row(): void {
		if ( ! WC()->cart ) {
			return;
		}
		echo '<tr class="nkzmp-cartgroups-data" hidden><td colspan="2"><script type="application/json" data-nkzmp-cartgroups>' . wp_json_encode( self::data() ) . '</script></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Vendor ID z cart item (přes produkt meta, variace → parent).
	 *
	 * @param array $cart_item
	 */
	private static function item_vendor_id( $cart_item ): int {
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product ) {
			return 0;
		}
		$pid = $product->get_parent_id() ?: $product->get_id();
		$vid = (int) get_post_meta( $pid, '_nkzmp_vendor_id', true );
		if ( $vid <= 0 ) {
			$vid = (int) get_post_meta( $pid, '_nkv_vendor_id', true );
		}
		if ( $vid <= 0 && $product->get_id() !== $pid ) {
			$vid = (int) get_post_meta( $product->get_id(), '_nkzmp_vendor_id', true );
			if ( $vid <= 0 ) {
				$vid = (int) get_post_meta( $product->get_id(), '_nkv_vendor_id', true );
			}
		}
		return max( 0, $vid );
	}
}
