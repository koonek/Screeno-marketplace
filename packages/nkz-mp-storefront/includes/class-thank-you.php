<?php
/**
 * ThankYou – tuning order-received stránky pro marketplace kontext.
 *
 * Tři vrstvy přes WC hooky (žádný template override):
 *  1) Personalizovaný headline s vokativem („Děkujeme, Ondřeji.")
 *  2) „Co se stane teď" 3-step strip nad order details
 *  3) „Od koho jsi nakoupil/a" karta(y) per vendor pod order details
 *  4) Continue shopping CTA na konec
 *
 * Bez přihlášení kupujícího – platforma je guest-checkout.
 *
 * Vypnutí: add_filter( 'nkzmp/v1/storefront/thankyou', '__return_false' );
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class ThankYou {

	private static ?ThankYou $instance = null;

	public static function instance(): ThankYou {
		return self::$instance ??= new self();
	}

	public function init(): void {
		if ( ! apply_filters( 'nkzmp/v1/storefront/thankyou', true ) ) {
			return;
		}
		add_filter( 'woocommerce_thankyou_order_received_text', [ $this, 'headline' ], 10, 2 );
		// „Mastercard ending in 0025" (platební brána ukládá anglicky) → česky.
		add_filter( 'woocommerce_order_get_payment_method_title', [ self::class, 'czech_card_title' ], 20 );
		add_action( 'woocommerce_thankyou', [ $this, 'next_steps' ], 5 );
		add_filter( 'woocommerce_order_item_name', [ $this, 'item_thumb' ], 20, 2 );
		add_action( 'woocommerce_thankyou', [ $this, 'vendor_cards' ], 20 );
		add_action( 'woocommerce_thankyou', [ $this, 'continue_shopping' ], 30 );
	}

	/**
	 * Headline → „Děkujeme, Ondřeji. Objednávka #1007 dorazila."
	 *
	 * @param string                $text
	 * @param \WC_Order|false|null  $order
	 */
	public function headline( $text, $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return (string) $text;
		}
		$first = trim( (string) $order->get_billing_first_name() );
		$voc   = '';
		if ( $first !== '' && class_exists( \NKZMP\Services\VocativeService::class ) ) {
			$voc = \NKZMP\Services\VocativeService::get( $first );
		}
		$number = (string) $order->get_order_number();

		unset( $number ); // číslo je v souhrnu hned pod nadpisem
		$title = $voc !== ''
			/* translators: %s: customer first name in vocative */
			? sprintf( __( 'Děkujeme, %s. Objednávka je přijatá.', 'nkz-mp-storefront' ), esc_html( $voc ) )
			: esc_html__( 'Děkujeme. Objednávka je přijatá.', 'nkz-mp-storefront' );
		$email = (string) $order->get_billing_email();
		$sub   = $email !== ''
			/* translators: %s: customer e-mail */
			? sprintf( __( 'Potvrzení jsme poslali na %s.', 'nkz-mp-storefront' ), '<b>' . esc_html( $email ) . '</b>' )
			: '';
		// Uvnitř <p> od WooCommerce, proto jen inline prvky.
		return '<span class="nkzmp-thx-title">' . $title . '</span>'
			. ( $sub !== '' ? '<span class="nkzmp-thx-sub">' . $sub . '</span>' : '' );
	}

	/**
	 * Obrázek produktu u položky v podrobnostech objednávky (jen děkovací stránka).
	 *
	 * @param string $name
	 * @param mixed  $item
	 */
	public function item_thumb( $name, $item ) {
		if ( ! $item instanceof \WC_Order_Item_Product || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return $name;
		}
		$product = $item->get_product();
		$img     = $product ? $product->get_image( 'woocommerce_gallery_thumbnail', [ 'class' => 'nkzmp-thx-thumb', 'loading' => 'lazy' ] ) : '';
		return $img !== '' ? '<span class="nkzmp-thx-item">' . $img . '<span class="nkzmp-thx-item__name">' . $name . '</span></span>' : $name;
	}

	/** „Co se stane teď" 3-step strip. */
	public function next_steps( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$email = $order->get_billing_email();
		$steps = [
			[
				'n'    => '1',
				'h'    => __( 'Potvrzení e-mailem', 'nkz-mp-storefront' ),
				'd'    => $email !== ''
					? sprintf(
						/* translators: %s: email */
						__( 'Posíláme na %s. Pokud nedorazí během pár minut, mrkni do spamu.', 'nkz-mp-storefront' ),
						esc_html( $email )
					)
					: __( 'Posíláme shrnutí na tvůj e-mail.', 'nkz-mp-storefront' ),
			],
		];

		// Kroky o balení a Zásilkovně dávají smysl jen u fyzického zboží.
		// U vstupenek a digitálních produktů by zákazník marně čekal na balík.
		if ( self::order_needs_shipping( $order ) ) {
			$steps[] = [
				'n' => '2',
				'h' => __( 'Prodejce balí', 'nkz-mp-storefront' ),
				'd' => __( 'Tvorba se balí ručně. Typicky 1–3 pracovní dny, u větších kusů déle.', 'nkz-mp-storefront' ),
			];
			$steps[] = [
				'n' => '3',
				'h' => __( 'Odesíláme přes Zásilkovnu', 'nkz-mp-storefront' ),
				'd' => __( 'Až prodejce zásilku podá, přijde ti tracking e-mail s odkazem na sledování.', 'nkz-mp-storefront' ),
			];
		} else {
			$steps[] = [
				'n' => '2',
				'h' => __( 'Nic se nikam neposílá', 'nkz-mp-storefront' ),
				'd' => __( 'Tvoje objednávka je elektronická — žádný balík ani doprava. Vše potřebné máš v e-mailu.', 'nkz-mp-storefront' ),
			];
		}

		/**
		 * Kroky „Co se stane teď" na děkovací stránce.
		 *
		 * @param array     $steps
		 * @param \WC_Order $order
		 */
		$steps = (array) apply_filters( 'nkzmp/v1/storefront/thankyou_steps', $steps, $order );
		if ( ! $steps ) {
			return;
		}

		echo '<section class="nkzmp-thx-steps" aria-label="' . esc_attr__( 'Co se stane teď', 'nkz-mp-storefront' ) . '">';
		echo '<h2 class="nkzmp-thx-steps__title">' . esc_html__( 'Co se stane teď', 'nkz-mp-storefront' ) . '</h2>';
		echo '<ol class="nkzmp-thx-steps__list">';
		foreach ( $steps as $i => $s ) {
			// První krok (potvrzení e-mailem) už proběhl – fajfka.
			echo '<li class="nkzmp-thx-step' . ( $i === 0 ? ' is-done' : '' ) . '">';
			echo '<span class="nkzmp-thx-step__num">' . esc_html( $s['n'] ) . '</span>';
			echo '<div class="nkzmp-thx-step__body">';
			echo '<h3 class="nkzmp-thx-step__h">' . esc_html( $s['h'] ) . '</h3>';
			echo '<p class="nkzmp-thx-step__d">' . esc_html( $s['d'] ) . '</p>';
			echo '</div></li>';
		}
		echo '</ol></section>';
	}

	/**
	 * Posílá se z téhle objednávky vůbec něco fyzicky?
	 *
	 * Stačí jedna fyzická položka – smíšená objednávka (vstupenka + miska)
	 * se balí a posílá jako každá jiná.
	 */
	/** @param string $title */
	public static function czech_card_title( $title ) {
		return is_string( $title ) ? (string) preg_replace( '/\s+ending in\s+/i', ' končící na ', $title ) : $title;
	}

	public static function order_needs_shipping( \WC_Order $order ): bool {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			// U položky známe konkrétní variantu, takže se ptáme přímo jí –
			// u variabilního rodiče by odpověď byla nespolehlivá.
			$variation_id = (int) $item->get_variation_id();
			if ( $variation_id > 0 ) {
				$parent_id = (int) $item->get_product_id();
				// Ruční přepínače u produktu platí i pro jeho varianty.
				if ( get_post_meta( $parent_id, '_nkzmp_hide_delivery', true ) === 'yes'
					|| get_post_meta( $parent_id, '_nkzmp_requires_shipping', true ) === 'no' ) {
					continue;
				}
				$variation = wc_get_product( $variation_id );
				if ( $variation && $variation->needs_shipping() ) {
					return true;
				}
				continue;
			}
			$product = $item->get_product();
			if ( $product && ShopLoop::product_needs_shipping( $product ) ) {
				return true;
			}
		}
		return false;
	}

	/** „Od koho jsi nakoupil/a" – karta pro každého unikátního vendora v objednávce. */
	public function vendor_cards( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! class_exists( \NKZMP\Vendor\Repository::class ) ) {
			return;
		}

		$seen    = [];
		$vendors = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$pid = $item->get_product_id();
			$vid = (int) get_post_meta( $pid, '_nkzmp_vendor_id', true );
			if ( $vid <= 0 ) {
				$vid = (int) get_post_meta( $pid, '_nkv_vendor_id', true );
			}
			if ( $vid <= 0 || isset( $seen[ $vid ] ) ) {
				continue;
			}
			$seen[ $vid ] = true;

			$v = ( new \NKZMP\Vendor\Repository() )->find( $vid );
			if ( ! $v ) {
				continue;
			}
			$post  = get_post( $vid );
			$slug  = $post ? $post->post_name : '';
			$url   = $slug !== '' ? home_url( '/vendor/' . $slug ) : '';
			$image = get_the_post_thumbnail_url( $vid, 'thumbnail' );

			$vendors[] = [
				'name'  => (string) $v['name'],
				'bio'   => (string) $v['bio'],
				'url'   => $url,
				'image' => $image ?: '',
			];
		}
		if ( empty( $vendors ) ) {
			return;
		}

		$title = count( $vendors ) === 1
			? __( 'Od koho jsi nakoupil/a', 'nkz-mp-storefront' )
			: __( 'Od koho jsi nakoupil/a', 'nkz-mp-storefront' );

		echo '<section class="nkzmp-thx-vendors">';
		echo '<h2 class="nkzmp-thx-vendors__title">' . esc_html( $title ) . '</h2>';
		echo '<div class="nkzmp-thx-vendors__grid">';
		foreach ( $vendors as $v ) {
			echo '<article class="nkzmp-thx-vendor">';
			if ( $v['image'] !== '' ) {
				printf(
					'<div class="nkzmp-thx-vendor__img" style="background-image:url(%s);"></div>',
					esc_url( $v['image'] )
				);
			} else {
				echo '<div class="nkzmp-thx-vendor__img nkzmp-thx-vendor__img--placeholder" aria-hidden="true">'
					. esc_html( mb_substr( $v['name'], 0, 1, 'UTF-8' ) )
					. '</div>';
			}
			echo '<div class="nkzmp-thx-vendor__body">';
			echo '<h3 class="nkzmp-thx-vendor__name">' . esc_html( $v['name'] ) . '</h3>';
			if ( $v['bio'] !== '' ) {
				echo '<p class="nkzmp-thx-vendor__bio">' . esc_html( wp_trim_words( $v['bio'], 22, '…' ) ) . '</p>';
			}
			if ( $v['url'] !== '' ) {
				echo '<a class="nkzmp-thx-vendor__link" href="' . esc_url( $v['url'] ) . '">'
					. esc_html__( 'Profil prodejce →', 'nkz-mp-storefront' )
					. '</a>';
			}
			echo '</div></article>';
		}
		echo '</div></section>';
	}

	/** CTA na konec – zpět do obchodu. */
	public function continue_shopping( $order_id ): void {
		$shop = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' );
		if ( $shop === '' ) {
			$shop = home_url( '/' );
		}
		echo '<div class="nkzmp-thx-cta">';
		echo '<a class="nkzmp-thx-cta__btn" href="' . esc_url( $shop ) . '">'
			. esc_html__( 'Pokračovat v nákupu', 'nkz-mp-storefront' )
			. '</a>';
		// Přihlášený zákazník má objednávky v účtu; host účet nemá.
		if ( is_user_logged_in() && function_exists( 'wc_get_account_endpoint_url' ) ) {
			echo '<a class="nkzmp-thx-cta__btn nkzmp-thx-cta__btn--sec" href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">'
				. esc_html__( 'Moje objednávky', 'nkz-mp-storefront' )
				. '</a>';
		}
		echo '</div>';
	}
}
