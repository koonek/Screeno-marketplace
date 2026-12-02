<?php
/**
 * Checkout – vytvoří Stripe Checkout subscription session pro vendora
 * a přesměruje. admin-post.php akce nkzmp_billing_start.
 *
 * @package NKZMP\Billing
 */

namespace NKZMP\Billing;

defined( 'ABSPATH' ) || exit;

final class Checkout {

	public const ACTION_START  = 'nkzmp_billing_start';
	public const ACTION_PORTAL = 'nkzmp_billing_portal';
	public const ACTION_YEAR   = 'nkzmp_billing_to_year';
	public const INTERVAL_META = '_nkzmp_billing_interval'; // month|year (cache ze Stripe)

	private static ?Checkout $instance = null;

	public static function instance(): Checkout {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( 'admin_post_' . self::ACTION_START, [ $this, 'start' ] );
		add_action( 'admin_post_' . self::ACTION_PORTAL, [ $this, 'portal' ] );
		add_action( 'admin_post_' . self::ACTION_YEAR, [ $this, 'switch_to_year' ] );
	}

	/** Odkaz na aktivaci předplatného (plán month|year). */
	public static function start_url( string $plan = 'month' ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_START . '&plan=' . ( $plan === 'year' ? 'year' : 'month' ) ), self::ACTION_START );
	}

	/**
	 * Interval aktuálního předplatného (month|year). Uložený v meta; když
	 * chybí (starší předplatné), zjistí se jednou ze Stripe.
	 */
	public static function interval( int $vendor_id ): string {
		$cached = (string) get_post_meta( $vendor_id, self::INTERVAL_META, true );
		if ( $cached === 'month' || $cached === 'year' ) {
			return $cached;
		}
		$sub_id = (string) get_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, true );
		if ( $sub_id === '' || get_transient( 'nkzmp_bill_interval_' . $vendor_id ) ) {
			return 'month';
		}
		set_transient( 'nkzmp_bill_interval_' . $vendor_id, 1, 10 * MINUTE_IN_SECONDS );
		$api = new StripeApi();
		$sub = $api->is_ready() ? $api->get_subscription( $sub_id ) : null;
		$iv  = (string) ( $sub['items']['data'][0]['price']['recurring']['interval'] ?? '' );
		if ( $iv === 'month' || $iv === 'year' ) {
			update_post_meta( $vendor_id, self::INTERVAL_META, $iv );
			return $iv;
		}
		return 'month';
	}

	/** Zapomene uložený interval (nové předplatné / změna). */
	public static function forget_interval( int $vendor_id ): void {
		delete_post_meta( $vendor_id, self::INTERVAL_META );
		delete_transient( 'nkzmp_bill_interval_' . $vendor_id );
	}

	/**
	 * Aktivní měsíční předplatné → roční. Nevyčerpaná část měsíce se odečte,
	 * zbytek se strhne z uložené karty hned; nové roční období začíná dnes.
	 */
	public function switch_to_year(): void {
		check_admin_referer( self::ACTION_YEAR );
		[ $vendor_id ] = $this->require_vendor();

		$year = Settings::year_amount_for_vendor( $vendor_id );
		if ( $year <= 0 || Settings::is_exempt( $vendor_id ) ) {
			$this->bail( __( 'Roční členství teď nenabízíme.', 'nkz-mp-vendor-billing' ) );
		}
		$sub_id = (string) get_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, true );
		$status = (string) get_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, true );
		if ( $sub_id === '' || $status !== 'active' ) {
			$this->bail( __( 'Přejít na roční jde jen s aktivním předplatným.', 'nkz-mp-vendor-billing' ) );
		}

		$api = new StripeApi();
		if ( ! $api->is_ready() ) {
			$this->bail( __( 'Platba není nakonfigurovaná. Ozvi se provozovateli.', 'nkz-mp-vendor-billing' ) );
		}
		$sub  = $api->get_subscription( $sub_id );
		$item = (array) ( $sub['items']['data'][0] ?? [] );
		if ( empty( $item['id'] ) ) {
			$this->bail( __( 'Předplatné se nepodařilo načíst. Zkus to prosím znovu.', 'nkz-mp-vendor-billing' ) );
		}
		if ( ( $item['price']['recurring']['interval'] ?? '' ) === 'year' ) {
			update_post_meta( $vendor_id, self::INTERVAL_META, 'year' );
			wp_safe_redirect( add_query_arg( 'nkzmp_billing', 'year', wc_get_account_endpoint_url( AccountSection::SLUG ) ) );
			exit;
		}

		$s        = Settings::get();
		$price_id = $api->ensure_price( $year, (string) $s['currency'], (string) $s['product_name'], 'year' );
		if ( ! $price_id ) {
			$this->bail( __( 'Nepodařilo se připravit roční předplatné.', 'nkz-mp-vendor-billing' ) );
		}
		$res = $api->switch_subscription_price( $sub_id, (string) $item['id'], $price_id, [ 'vendor_id' => (string) $vendor_id ] );
		if ( ! is_array( $res ) || ! empty( $res['error'] ) || empty( $res['id'] ) ) {
			$this->bail( __( 'Platba neprošla, předplatné zůstává měsíční. Zkontroluj kartu ve „Spravovat předplatné" a zkus to znovu.', 'nkz-mp-vendor-billing' ) );
		}

		update_post_meta( $vendor_id, self::INTERVAL_META, 'year' );
		if ( class_exists( \NKZMP\Audit\Recorder::class ) ) {
			( new \NKZMP\Audit\Recorder() )->record(
				action:      'billing.switched_to_year',
				entity_type: 'vendor',
				entity_id:   $vendor_id,
				summary:     sprintf( 'Monthly → yearly (%d %s)', $year, (string) $s['currency'] ),
				actor_label: 'vendor',
			);
		}
		wp_safe_redirect( add_query_arg( 'nkzmp_billing', 'year', wc_get_account_endpoint_url( AccountSection::SLUG ) ) );
		exit;
	}

	public function start(): void {
		check_admin_referer( self::ACTION_START );
		[ $vendor_id, $vendor ] = $this->require_vendor();

		// Členství zdarma (částka 0) – Stripe vůbec nevoláme. Předplatné by
		// jinak spadlo na minimální částku (1 Kč), což nikdo nechce.
		if ( Settings::is_exempt( $vendor_id ) ) {
			update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'active' );
			wp_safe_redirect( add_query_arg(
				[ 'nkzmp_billing' => 'free' ],
				wc_get_account_endpoint_url( \NKZMP\Billing\AccountSection::SLUG )
			) );
			exit;
		}

		$api = new StripeApi();
		if ( ! $api->is_ready() ) {
			$this->bail( __( 'Platba není nakonfigurovaná. Ozvi se provozovateli.', 'nkz-mp-vendor-billing' ) );
		}

		$s        = Settings::get();
		$plan     = isset( $_GET['plan'] ) && $_GET['plan'] === 'year' ? 'year' : 'month'; // phpcs:ignore WordPress.Security.NonceVerification
		$amount   = Settings::amount_for_vendor( $vendor_id );
		if ( $plan === 'year' ) {
			$amount = Settings::year_amount_for_vendor( $vendor_id );
			if ( $amount <= 0 ) {
				$plan   = 'month';
				$amount = Settings::amount_for_vendor( $vendor_id );
			}
		}
		$customer = $this->ensure_customer( $api, $vendor_id, $vendor );
		if ( ! $customer ) {
			$this->bail( __( 'Nepodařilo se založit zákazníka u Stripe.', 'nkz-mp-vendor-billing' ) );
		}

		$price_id = $api->ensure_price( $amount, (string) $s['currency'], (string) $s['product_name'], $plan );
		if ( ! $price_id ) {
			$this->bail( __( 'Nepodařilo se připravit předplatné.', 'nkz-mp-vendor-billing' ) );
		}

		$return  = wc_get_account_endpoint_url( 'vendor-billing' );
		// {CHECKOUT_SESSION_ID} doplní Stripe; na návratu ho ověříme přímo
		// (nezávisle na webhooku, který nemusí být ještě nastavený).
		$success = add_query_arg( 'nkzmp_billing', 'success', $return );
		$success .= ( strpos( $success, '?' ) !== false ? '&' : '?' ) . 'session_id={CHECKOUT_SESSION_ID}';
		$session = $api->create_subscription_checkout(
			$customer,
			$price_id,
			$success,
			add_query_arg( 'nkzmp_billing', 'cancel', $return ),
			[ 'vendor_id' => (string) $vendor_id ]
		);

		if ( ! $session || empty( $session['url'] ) ) {
			$this->bail( __( 'Stripe nevrátil platební odkaz.', 'nkz-mp-vendor-billing' ) );
		}

		self::forget_interval( $vendor_id );
		update_post_meta( $vendor_id, self::INTERVAL_META, $plan );
		wp_redirect( esc_url_raw( $session['url'] ) );
		exit;
	}

	public function portal(): void {
		check_admin_referer( self::ACTION_PORTAL );
		[ $vendor_id ] = $this->require_vendor();

		$customer = (string) get_post_meta( $vendor_id, NKZMP_BILLING_CUSTOMER_META, true );
		if ( ! $customer ) {
			$this->bail( __( 'Zatím nemáš předplatné.', 'nkz-mp-vendor-billing' ) );
		}
		$api = new StripeApi();
		$session = $api->create_portal_session( $customer, wc_get_account_endpoint_url( 'vendor-billing' ) );
		if ( ! $session || empty( $session['url'] ) ) {
			$this->bail( __( 'Portál se nepodařilo otevřít.', 'nkz-mp-vendor-billing' ) );
		}
		wp_redirect( esc_url_raw( $session['url'] ) );
		exit;
	}

	private function ensure_customer( StripeApi $api, int $vendor_id, array $vendor ): ?string {
		$existing = (string) get_post_meta( $vendor_id, NKZMP_BILLING_CUSTOMER_META, true );
		if ( $existing ) {
			return $existing;
		}
		$res = $api->create_customer(
			(string) ( $vendor['email'] ?? '' ),
			(string) ( $vendor['name'] ?? ( 'Vendor #' . $vendor_id ) ),
			[ 'vendor_id' => (string) $vendor_id ]
		);
		if ( ! $res || empty( $res['id'] ) ) {
			return null;
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_CUSTOMER_META, $res['id'] );
		return (string) $res['id'];
	}

	/**
	 * @return array{0:int,1:array}
	 */
	private function require_vendor(): array {
		if ( ! is_user_logged_in() || ! \NKZMP\Dashboard\VendorContext::user_is_vendor() ) {
			$this->bail( __( 'Nepřihlášený prodejce.', 'nkz-mp-vendor-billing' ) );
		}
		$vendor_id = \NKZMP\Dashboard\VendorContext::current_vendor_id();
		$vendor    = ( new \NKZMP\Vendor\Repository() )->find( $vendor_id );
		if ( $vendor_id <= 0 || ! $vendor ) {
			$this->bail( __( 'Účet není propojený s prodejcem.', 'nkz-mp-vendor-billing' ) );
		}
		return [ $vendor_id, $vendor ];
	}

	private function bail( string $msg ): void {
		wp_safe_redirect( add_query_arg( 'nkzmp_billing_err', rawurlencode( $msg ), wc_get_account_endpoint_url( 'vendor-billing' ) ) );
		exit;
	}
}
